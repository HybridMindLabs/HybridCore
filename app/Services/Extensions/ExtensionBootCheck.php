<?php

namespace App\Services\Extensions;

use App\Models\Extension;
use App\Services\CoreUpdater;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Starts a fresh PHP process to see whether an extension still boots.
 *
 * The request that swaps the files already has the old classes loaded, so it
 * cannot tell on its own that the new version is broken.
 */
class ExtensionBootCheck
{
    /** The reason the extension does not boot, or null when it does or cannot be checked. */
    public function failure(Extension $extension): ?string
    {
        if (app()->runningUnitTests()) {
            return null;
        }

        try {
            $process = new Process(
                [CoreUpdater::phpBinary(), 'artisan', 'hybridcore:extensions:boot-check', $extension->slug, '--no-ansi'],
                base_path(), null, null, 60,
            );
            $process->run();
        } catch (Throwable) {
            return null; // The host does not allow processes.
        }

        return $this->interpret($extension, (int) $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
    }

    /**
     * Only clear evidence against this extension counts. A CLI that fails for
     * its own reasons (other PHP version, no permissions) must not undo a good
     * update.
     */
    public function interpret(Extension $extension, int $exitCode, string $output): ?string
    {
        if (preg_match('/BOOT_FAILED: (.+)/', $output, $m)) {
            return trim($m[1]);
        }

        if ($exitCode !== 0 && preg_match('#^.*Fatal error.*extensions/'.preg_quote($extension->path, '#').'/.*$#m', $output, $m)) {
            return trim($m[0]);
        }

        return null;
    }
}
