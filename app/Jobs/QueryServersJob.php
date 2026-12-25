<?php

namespace App\Jobs;

use App\Games\Concurrent\A2SBatch;
use App\Games\Data\QueryResult;
use App\Games\Drivers\SourceDriver;
use App\Models\Server;
use App\Services\ServerQueryService;
use App\Support\HostSafety;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;

/**
 * Queries every active server each cycle.
 *
 * The Source/GoldSource servers — the large majority — go through A2SBatch,
 * which drives all their sockets at once, so the sweep finishes in about one
 * timeout no matter how many are down. Games that need a stateful protocol
 * (Minecraft, FiveM) are dispatched as individual jobs to run on the queue.
 */
class QueryServersJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // The batch itself does the waiting; give it room over the query timeout.
    public int $timeout = 30;

    public int $tries = 1;

    public function handle(A2SBatch $batch, ServerQueryService $service): void
    {
        $servers = Server::active()
            ->with(['game', 'latestSnapshot'])
            ->get()
            ->filter(fn (Server $s) => $s->shouldQueryNow());

        // A2SBatch talks straight to the host over raw sockets, bypassing the
        // per-driver guard in ServerQueryService::run() — so unsafe hosts must
        // be filtered out here instead, before a single packet is sent.
        [$safe, $unsafe] = $servers->partition(fn (Server $s) => HostSafety::isSafePublicHost($s->ip));

        foreach ($unsafe as $server) {
            $service->record($server, QueryResult::offline('Host resolves to a private or reserved address'));
            Cache::forget('server.snapshot.'.$server->id);
        }

        $a2sSlugs = SourceDriver::handles();

        [$a2s, $other] = $safe->partition(
            fn (Server $s) => in_array((string) $s->game?->query_driver, $a2sSlugs, true),
        );

        // Concurrent path: one batch for every A2S server.
        if ($a2s->isNotEmpty()) {
            $a2sById = $a2s->keyBy('id');
            $targets = $a2s->mapWithKeys(fn (Server $s) => [
                $s->id => ['host' => $s->ip, 'port' => (int) ($s->query_port ?: $s->port)],
            ])->all();

            foreach ($batch->run($targets) as $serverId => $result) {
                $server = $a2sById->get($serverId);
                if ($server !== null) {
                    $service->record($server, $result);
                    Cache::forget('server.snapshot.'.$serverId);
                }
            }
        }

        // Everything else keeps its own stateful driver (and player list).
        // Chunked and staggered so a large server list doesn't land as one
        // burst of jobs — each chunk is delayed a little past the last,
        // spreading the work instead of dispatching it all in the same instant.
        $other->chunk(25)->each(fn ($chunk, $i) => $chunk->each(
            fn (Server $s) => QueryServerJob::dispatch($s)->delay(now()->addSeconds($i * 2)),
        ));
    }
}
