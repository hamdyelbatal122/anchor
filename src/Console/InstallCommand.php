<?php

namespace Hamzi\Mooring\Console;

use Illuminate\Console\Command;

class InstallCommand extends Command
{
    protected $signature = 'mooring:install {--views : Also publish the offline fallback Blade view} {--force : Overwrite existing files}';

    protected $description = 'Publish the Mooring configuration file (and optionally the offline view).';

    public function handle(): int
    {
        $this->call('vendor:publish', [
            '--tag' => 'mooring-config',
            '--force' => (bool) $this->option('force'),
        ]);

        if ($this->option('views')) {
            $this->call('vendor:publish', [
                '--tag' => 'mooring-views',
                '--force' => (bool) $this->option('force'),
            ]);
        }

        $this->newLine();
        $this->components->info('Mooring installed.');
        $this->line('  Config:         <comment>config/mooring.php</comment>');
        $this->line('  Service Worker: <comment>/'.trim((string) config('mooring.prefix', '_mooring'), '/').'/sw.js</comment>');
        $this->line('  Offline Page:   <comment>/'.trim((string) config('mooring.prefix', '_mooring'), '/').'/offline</comment>');

        return self::SUCCESS;
    }
}
