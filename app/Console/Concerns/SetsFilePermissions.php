<?php

namespace App\Console\Concerns;

use Illuminate\Support\Facades\Process;

trait SetsFilePermissions
{
    /**
     * Run the set_permissions script. It says itself what is left to do if it can't finish.
     *
     * @param  bool  $fresh  Remove access for other accounts even if the web server has no other access yet.
     * @param  bool  $unattended  Never ask for a sudo password.
     */
    protected function setFilePermissions(bool $fresh, bool $unattended): bool
    {
        $command = ['bash', base_path('set_permissions')];

        if ($fresh) {
            $command[] = '--fresh';
        }

        if ($unattended) {
            $command[] = '--non-interactive';
        }

        return Process::path(base_path())
            ->forever()
            ->run($command, fn (string $type, string $output) => $this->output->write($output, false, $this->output::OUTPUT_RAW))
            ->successful();
    }
}
