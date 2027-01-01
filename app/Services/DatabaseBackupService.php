<?php

namespace App\Services;

use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;

class DatabaseBackupService
{
    private const FILENAME_PREFIX = 'hybridcore-db-';

    /** Tables backed up as structure only: their rows are telemetry or transient state. */
    private const STRUCTURE_ONLY_TABLES = [
        'pulse_entries', 'pulse_aggregates', 'pulse_values',
        'cache', 'cache_locks', 'sessions', 'jobs', 'job_batches',
    ];

    public function findMysqldump(): ?string
    {
        // Honour explicit override. Read via config, not env(): env() returns
        // null once `config:cache` has run, silently ignoring the operator's
        // setting on exactly the production hosts that need it.
        if ($override = config('hybridcore.mysqldump_path')) {
            return is_executable($override) ? $override : null;
        }

        foreach (['/usr/bin/mysqldump', '/usr/local/bin/mysqldump', '/bin/mysqldump'] as $path) {
            if (is_executable($path)) {
                return $path;
            }
        }

        $found = trim((string) shell_exec('which mysqldump 2>/dev/null'));

        return ($found && is_executable($found)) ? $found : null;
    }

    /**
     * Run mysqldump and save to storage/app/backups/. Shared by the manual button and the scheduled job.
     *
     * @return array{ok: bool, filename?: string, error?: string}
     */
    public function create(): array
    {
        $mysqldump = $this->findMysqldump();
        if ($mysqldump === null) {
            return ['ok' => false, 'error' => 'mysqldump not found on this server.'];
        }

        $connection = (string) config('database.default', 'mysql');
        $db = (array) (config("database.connections.{$connection}") ?? config('database.connections.mysql', []));
        $host = (string) ($db['host'] ?? '127.0.0.1');
        $port = (int) ($db['port'] ?? 3306);
        $dbname = (string) ($db['database'] ?? '');
        $user = (string) ($db['username'] ?? 'root');
        $password = (string) ($db['password'] ?? '');

        $dir = storage_path('app/backups');
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $filename = self::FILENAME_PREFIX.now()->format('Y-m-d-His').'.sql';
        $filepath = $dir.'/'.$filename;

        $prefix = (string) ($db['prefix'] ?? '');
        $structureOnly = array_values(array_filter(
            array_map(fn (string $table) => $prefix.$table, self::STRUCTURE_ONLY_TABLES),
            fn (string $table) => Schema::hasTable(substr($table, strlen($prefix))),
        ));

        // Pass MYSQL_PWD in the child process environment so the password never
        // appears in argv/ps output and never needs a temporary .cnf file on disk.
        $base = [$mysqldump, '-h', $host, '-P', (string) $port, '-u', $user, '--single-transaction'];
        $result = Process::env(['MYSQL_PWD' => $password])
            ->timeout(600)
            ->run([
                ...$base,
                '--routines',
                '--triggers',
                ...array_map(fn (string $table) => "--ignore-table={$dbname}.{$table}", $structureOnly),
                '--result-file='.$filepath,
                $dbname,
            ]);

        // Second pass appends empty CREATE TABLEs for the skipped tables, so a
        // restore still has them. --ignore-table-data would do this in one
        // pass but MySQL's mysqldump lacks it (MariaDB only).
        if ($result->successful() && $structureOnly !== []) {
            $result = Process::env(['MYSQL_PWD' => $password])
                ->timeout(120)
                ->run([...$base, '--no-data', '--skip-triggers', $dbname, ...$structureOnly]);
            if ($result->successful()) {
                file_put_contents($filepath, $result->output(), FILE_APPEND);
            }
        }

        if (! $result->successful() || ! file_exists($filepath) || filesize($filepath) === 0) {
            @unlink($filepath);

            return ['ok' => false, 'error' => 'mysqldump failed. Check server logs.'];
        }

        if (! $this->gzip($filepath)) {
            return ['ok' => false, 'error' => 'Could not compress the database backup.'];
        }

        return ['ok' => true, 'filename' => $filename.'.gz'];
    }

    /** Replace $path with $path.gz, streamed in chunks so a large dump never sits in memory. */
    private function gzip(string $path): bool
    {
        $in = fopen($path, 'rb');
        $out = gzopen($path.'.gz', 'wb6');
        if ($in === false || $out === false) {
            return false;
        }

        try {
            while (! feof($in)) {
                if (gzwrite($out, (string) fread($in, 1024 * 1024)) === false) {
                    return false;
                }
            }
        } finally {
            fclose($in);
            gzclose($out);
        }

        unlink($path);

        return true;
    }

    /**
     * Load a backup made by create() back into the database. Only file names
     * from storage/app/backups are accepted.
     *
     * @return array{ok: bool, error?: string}
     */
    public function restore(string $filename): array
    {
        if (! preg_match('/^'.preg_quote(self::FILENAME_PREFIX, '/').'[\d-]+\.sql(\.gz)?$/', $filename)) {
            return ['ok' => false, 'error' => 'That is not a database backup file.'];
        }

        $filepath = storage_path('app/backups/'.$filename);
        if (! is_file($filepath)) {
            return ['ok' => false, 'error' => "The backup {$filename} no longer exists."];
        }

        $mysqldump = $this->findMysqldump();
        $mysql = $mysqldump ? dirname($mysqldump).'/mysql' : null;
        if ($mysql === null || ! is_executable($mysql)) {
            $mysql = trim((string) shell_exec('which mysql 2>/dev/null')) ?: null;
        }
        if ($mysql === null) {
            return ['ok' => false, 'error' => 'The mysql client was not found on this server.'];
        }

        $db = (array) config('database.connections.'.config('database.default'));

        $input = fopen((str_ends_with($filename, '.gz') ? 'compress.zlib://' : '').$filepath, 'rb');
        if ($input === false) {
            return ['ok' => false, 'error' => 'Could not open backup file for reading.'];
        }

        try {
            $result = Process::env(['MYSQL_PWD' => (string) ($db['password'] ?? '')])
                ->input($input)
                ->timeout(600)
                ->run([
                    $mysql,
                    '-h', (string) ($db['host'] ?? '127.0.0.1'),
                    '-P', (string) ((int) ($db['port'] ?? 3306)),
                    '-u', (string) ($db['username'] ?? 'root'),
                    (string) ($db['database'] ?? ''),
                ]);
        } finally {
            fclose($input);
        }

        return $result->successful()
            ? ['ok' => true]
            : ['ok' => false, 'error' => 'mysql could not load the backup: '.mb_substr(trim($result->errorOutput() ?: $result->output()), 0, 500)];
    }

    public function prune(int $keep): int
    {
        $dir = storage_path('app/backups');
        if (! is_dir($dir)) {
            return 0;
        }

        $files = [...(glob($dir.'/'.self::FILENAME_PREFIX.'*.sql') ?: []), ...(glob($dir.'/'.self::FILENAME_PREFIX.'*.sql.gz') ?: [])];
        if (count($files) <= $keep) {
            return 0;
        }

        // Filenames carry a sortable timestamp (Y-m-d-His), so lexical sort
        // is chronological sort — no need to stat() every file.
        rsort($files);

        $deleted = 0;
        foreach (array_slice($files, $keep) as $file) {
            @unlink($file);
            $deleted++;
        }

        return $deleted;
    }
}
