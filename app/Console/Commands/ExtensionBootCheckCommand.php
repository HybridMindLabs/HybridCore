<?php

namespace App\Console\Commands;

use App\Models\Extension;
use App\Providers\ExtensionServiceProvider;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/** Booting artisan boots every enabled extension; this reports how one of them did. */
class ExtensionBootCheckCommand extends Command
{
    protected $signature = 'hybridcore:extensions:boot-check {slug : Extension slug}';

    protected $description = 'Report whether an enabled extension boots';

    public function handle(): int
    {
        $extension = Extension::where('slug', $this->argument('slug'))->first();

        if ($extension === null) {
            $this->error('Extension not found.');

            return self::INVALID;
        }

        $error = Cache::get(ExtensionServiceProvider::BOOT_ERRORS_KEY, [])[$extension->path] ?? null;

        if ($error !== null) {
            $this->line('BOOT_FAILED: '.str_replace(["\r", "\n"], ' ', $error['message']));

            return self::FAILURE;
        }

        $this->info('BOOT_OK');

        return self::SUCCESS;
    }
}
