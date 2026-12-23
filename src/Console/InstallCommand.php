<?php

namespace Hamzi\Anchor\Console;

use Illuminate\Console\Command;

class InstallCommand extends Command
{
    protected $signature = 'anchor:install {--views : Also publish the offline fallback Blade view} {--force : Overwrite existing files}';

    protected $description = 'Publish the Anchor configuration file (and optionally the offline view).';

    public function handle(): int
    {
        $this->call('vendor:publish', [
            '--tag' => 'anchor-config',
            '--force' => (bool) $this->option('force'),
        ]);

        if ($this->option('views')) {
            $this->call('vendor:publish', [
                '--tag' => 'anchor-views',
                '--force' => (bool) $this->option('force'),
            ]);
        }

        $this->newLine();
        $this->components->info('Anchor installed.');
        $this->line('  Config:         <comment>config/anchor.php</comment>');
        $this->line('  Service Worker: <comment>/'.trim((string) config('anchor.prefix', '_anchor'), '/').'/sw.js</comment>');
        $this->line('  Offline Page:   <comment>/'.trim((string) config('anchor.prefix', '_anchor'), '/').'/offline</comment>');

        return self::SUCCESS;
    }
}
