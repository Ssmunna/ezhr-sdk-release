<?php

namespace EzHr\Laravel\Console;

use Illuminate\Console\Command;

class InstallCommand extends Command
{
    protected $signature = 'ezhr:install {--force : Overwrite config/ezhr.php}';

    protected $description = 'Publish the EZ HR config and show the .env lines to fill in';

    public function handle(): int
    {
        $this->call('vendor:publish', ['--tag' => 'ezhr-config', '--force' => (bool) $this->option('force')]);
        $this->newLine();
        $this->line('Add these to your .env file. Get the keys in EZ HR: Organization panel, SDK.');
        $this->newLine();
        $this->line('EZHR_BASE_URL=https://your-ezhr-address');
        $this->line('EZHR_CLIENT_KEY=ezk_...');
        $this->line('EZHR_SECRET_KEY=ezs_...');
        $this->newLine();
        $this->line('Keep the secret key on the server only. Then run: php artisan ezhr:test-connection');

        return self::SUCCESS;
    }
}
