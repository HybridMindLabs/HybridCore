<?php

namespace App\Services\Diagnostics;

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Reads the application's log files as entries instead of lines: a message
 * with its level, time, origin and stack trace.
 *
 * Only the newest part of a file is read, so a huge log cannot exhaust the
 * request's memory. Callers get told when that happened.
 */
class LogReader
{
    public const DEFAULT_FILE = 'laravel.log';

    private const MAX_BYTES = 5 * 1024 * 1024;

    private const MAX_TRACE_FRAMES = 40;

    private const LEVELS = [
        'EMERGENCY' => 'error', 'ALERT' => 'error', 'CRITICAL' => 'error', 'ERROR' => 'error',
        'WARNING' => 'warning',
        'NOTICE' => 'info', 'INFO' => 'info',
        'DEBUG' => 'debug',
    ];

    private readonly string $directory;

    public function __construct(?string $directory = null)
    {
        $this->directory = $directory ?? storage_path('logs');
    }

    /** @return array<int, array{name: string, size: int, modified_at: string}> Newest first. */
    public function files(): array
    {
        $files = array_map(fn (string $path): array => [
            'name' => basename($path),
            'size' => (int) filesize($path),
            'modified_at' => Carbon::createFromTimestamp((int) filemtime($path), config('app.timezone'))->toIso8601String(),
        ], glob($this->directory.'/*.log') ?: []);

        usort($files, fn (array $a, array $b): int => strcmp($b['modified_at'], $a['modified_at']));

        return $files;
    }

    /** Absolute path of a log file, or null when the name is not one of files(). */
    public function path(string $name): ?string
    {
        return in_array($name, array_column($this->files(), 'name'), true) ? $this->directory.'/'.$name : null;
    }

    /**
     * Entries of one file, newest first.
     *
     * @return array{entries: array<int, array<string, mixed>>, truncated: bool}
     */
    public function read(string $name): array
    {
        $path = $this->path($name);
        $handle = $path === null ? false : @fopen($path, 'rb');

        if ($handle === false) {
            return ['entries' => [], 'truncated' => false];
        }

        $size = (int) (fstat($handle)['size'] ?? 0);
        $truncated = $size > self::MAX_BYTES;

        if ($truncated) {
            fseek($handle, -self::MAX_BYTES, SEEK_END);
            fgets($handle);
        }

        $entries = [];
        $current = null;

        while (($line = fgets($handle)) !== false) {
            $line = rtrim(mb_scrub($line, 'UTF-8'), "\r\n");

            if (preg_match('/^\[(\d{4}-\d{2}-\d{2}[T ][^\]]+)\] [\w-]+\.([A-Z]+): (.*)$/', $line, $match)) {
                if ($current !== null) {
                    $entries[] = $this->entry($current);
                }
                $current = ['time' => $match[1], 'level' => $match[2], 'text' => $match[3], 'rest' => []];
            } elseif ($current !== null) {
                $current['rest'][] = $line;
            } elseif ($line !== '' && ! $truncated) {
                // Output without a Laravel header, for example from a PHP fatal error.
                $current = ['time' => null, 'level' => 'ERROR', 'text' => $line, 'rest' => []];
            }
        }

        fclose($handle);

        if ($current !== null) {
            $entries[] = $this->entry($current);
        }

        return ['entries' => array_reverse($entries), 'truncated' => $truncated];
    }

    /**
     * Repeats of the same problem folded into its newest entry.
     *
     * @param  array<int, array<string, mixed>>  $entries  Newest first.
     * @return array<int, array<string, mixed>>
     */
    public function group(array $entries): array
    {
        $groups = [];

        foreach ($entries as $entry) {
            $key = $entry['fingerprint'];
            $groups[$key] ??= [...$entry, 'count' => 0];
            $groups[$key]['count']++;
            $groups[$key]['first_at'] = $entry['at'] ?? $groups[$key]['first_at'];
        }

        return array_values($groups);
    }

    /** Errors written to the main log since the given moment. */
    public function errorsSince(Carbon $since): int
    {
        return count(array_filter(
            $this->read(self::DEFAULT_FILE)['entries'],
            fn (array $entry): bool => $entry['level'] === 'error' && $entry['at'] !== null && $since->lte($entry['at']),
        ));
    }

    /**
     * @param  array{time: ?string, level: string, text: string, rest: array<int, string>}  $raw
     * @return array<string, mixed>
     */
    private function entry(array $raw): array
    {
        $body = implode("\n", [$raw['text'], ...$raw['rest']]);

        // Laravel appends the context as JSON right after the message.
        $split = strpos($body, ' {"');
        $message = trim($split === false ? $body : substr($body, 0, $split));
        $context = $split === false ? '' : substr($body, $split + 1);

        [$exception, $origin] = $this->exception($context);
        $trace = $this->trace($context);
        $where = $origin !== null && ! str_contains($origin, 'vendor/')
            ? $origin
            : (collect($trace)->first(fn (string $frame): bool => ! str_contains($frame, 'vendor/') && preg_match('/\.php:\d+/', $frame) === 1) ?? $origin);
        $where = $where === null ? null : Str::before($where, ' ');

        preg_match('/"error_id":"([A-Z0-9]+)"/', $context, $reference);
        preg_match('#extensions/([\w-]+/[\w-]+)/#', (string) $where, $extension);

        $message = $message === '' ? ($exception ?? 'Empty message') : $message;

        return [
            'at' => rescue(fn () => $raw['time'] === null ? null : Carbon::parse($raw['time'])->toIso8601String(), null, report: false),
            'first_at' => null,
            'level' => self::LEVELS[$raw['level']] ?? 'debug',
            'message' => Str::limit($message, 2000),
            'exception' => $exception,
            'where' => $where,
            'extension' => $extension[1] ?? null,
            'reference' => $reference[1] ?? null,
            'trace' => $trace,
            'context' => $trace === [] ? Str::limit($context, 4000) : '',
            'count' => 1,
            // Ids, hashes and quoted values differ between repeats of one problem.
            'fingerprint' => md5($raw['level'].$exception.$where.preg_replace(['/([\'"]).*?\1/', '/\b[0-9a-f-]{8,}\b/i', '/\d+/'], '?', Str::limit($message, 300))),
        ];
    }

    /** @return array{0: ?string, 1: ?string} Class name, and file:line it was thrown from. */
    private function exception(string $context): array
    {
        if (! preg_match('/\[object\] \(([\w\\\\]+)\(code: /', $context, $class)) {
            return [null, null];
        }

        // Greedy up to the last ":line)" before the trace: the message itself may contain " at ".
        $head = Str::before($context, '[stacktrace]');
        preg_match('/.* at (\S+?\.php):(\d+)\)/s', $head, $origin);

        return [
            str_replace('\\\\', '\\', $class[1]),
            isset($origin[1]) ? $this->relative($origin[1]).':'.$origin[2] : null,
        ];
    }

    /** @return array<int, string> */
    private function trace(string $context): array
    {
        preg_match_all('/^#\d+ (.+)$/m', Str::after($context, '[stacktrace]'), $frames);

        return array_map(
            fn (string $frame): string => Str::limit((string) preg_replace('/^(\S+\.php)\((\d+)\): /', '$1:$2 ', $this->relative(str_replace('\\\\', '\\', $frame))), 400),
            array_slice($frames[1], 0, self::MAX_TRACE_FRAMES),
        );
    }

    private function relative(string $path): string
    {
        return str_replace(base_path().'/', '', $path);
    }
}
