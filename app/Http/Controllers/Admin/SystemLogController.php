<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\ActivityLogService;
use App\Services\Diagnostics\LogReader;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class SystemLogController extends Controller
{
    private const PER_PAGE = 30;

    public function __construct(
        private readonly LogReader $logs,
        private readonly ActivityLogService $activity,
    ) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'file' => ['nullable', 'string', 'max:255'],
            'level' => ['nullable', 'in:error,warning,info,debug'],
            'search' => ['nullable', 'string', 'max:200'],
            'group' => ['nullable', 'boolean'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $files = $this->logs->files();
        $file = $this->logs->path($filters['file'] ?? '') !== null
            ? (string) $filters['file']
            : ($this->logs->path(LogReader::DEFAULT_FILE) !== null ? LogReader::DEFAULT_FILE : ($files[0]['name'] ?? LogReader::DEFAULT_FILE));
        $grouped = (bool) ($filters['group'] ?? true);
        $search = trim($filters['search'] ?? '');

        ['entries' => $entries, 'truncated' => $truncated] = $this->logs->read($file);
        $activity = $this->lastDay($entries);

        if ($search !== '') {
            $entries = array_values(array_filter($entries, fn (array $entry): bool => mb_stripos(
                implode("\n", [$entry['message'], $entry['exception'], $entry['where'], $entry['reference'], $entry['context'], ...$entry['trace']]),
                $search,
            ) !== false));
        }

        $entries = $grouped ? $this->logs->group($entries) : $entries;
        $counts = array_count_values(array_column($entries, 'level'));

        if ($level = $filters['level'] ?? null) {
            $entries = array_values(array_filter($entries, fn (array $entry): bool => $entry['level'] === $level));
        }

        $page = min((int) ($filters['page'] ?? 1), max(1, (int) ceil(count($entries) / self::PER_PAGE)));

        return Inertia::render('Admin/SystemLogs/Index', [
            'files' => $files,
            'file' => $file,
            'truncated' => $truncated,
            'counts' => $counts,
            'activity' => $activity,
            'entries' => (new LengthAwarePaginator(
                array_slice($entries, ($page - 1) * self::PER_PAGE, self::PER_PAGE),
                count($entries), self::PER_PAGE, $page, ['path' => $request->url()],
            ))->withQueryString(),
            'filters' => ['level' => $level, 'search' => $search, 'group' => $grouped],
            'canClear' => $request->user()->hasPermission('system.manage'),
        ]);
    }

    public function download(Request $request): BinaryFileResponse
    {
        $name = $request->string('file', LogReader::DEFAULT_FILE)->toString();
        $path = $this->logs->path($name);
        abort_if($path === null, 404);

        return response()->download($path, pathinfo($name, PATHINFO_FILENAME).'-'.now()->format('Y-m-d').'.log');
    }

    public function clear(Request $request): RedirectResponse
    {
        $name = $request->string('file', LogReader::DEFAULT_FILE)->toString();
        $path = $this->logs->path($name);
        abort_if($path === null, 404);

        file_put_contents($path, '');
        $this->activity->log('system.log-cleared', "Log file {$name} cleared");

        return back()->with('success', "{$name} cleared.");
    }

    /**
     * Errors and warnings for each of the last 24 hours, oldest first.
     *
     * @param  array<int, array<string, mixed>>  $entries
     * @return array<int, array{hour: string, errors: int, warnings: int}>
     */
    private function lastDay(array $entries): array
    {
        $start = now()->startOfHour()->subHours(23);
        $hours = [];

        for ($i = 0; $i < 24; $i++) {
            $hours[] = ['hour' => $start->copy()->addHours($i)->toIso8601String(), 'errors' => 0, 'warnings' => 0];
        }

        foreach ($entries as $entry) {
            $key = ['error' => 'errors', 'warning' => 'warnings'][$entry['level']] ?? null;

            if ($key === null || $entry['at'] === null) {
                continue;
            }

            $index = (int) floor($start->diffInHours(Carbon::parse($entry['at'])));

            if (isset($hours[$index])) {
                $hours[$index][$key]++;
            }
        }

        return $hours;
    }
}
