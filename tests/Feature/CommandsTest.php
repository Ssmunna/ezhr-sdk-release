<?php

namespace EzHr\Laravel\Tests\Feature;

use EzHr\Laravel\Tests\TestCase;
use Illuminate\Support\Facades\Http;

class CommandsTest extends TestCase
{
    public function test_test_connection_shows_the_organization(): void
    {
        Http::fake([
            'ezhr.test/v1/sdk/token' => Http::response($this->token()),
            'ezhr.test/v1/sdk/whoami' => Http::response([
                'organization' => ['id' => 'o1', 'name' => 'Acme Group', 'slug' => 'acme'],
                'key' => ['id' => 'k1', 'name' => 'Payroll sync', 'domain' => 'app.example.com'],
                'permissions' => ['payroll.manage' => 'all', 'employee.view' => 'all'],
            ]),
        ]);
        $this->artisan('ezhr:test-connection')
            ->expectsOutputToContain('Connected.')
            ->expectsOutputToContain('Acme Group (acme)')
            ->expectsOutputToContain('Payroll sync')
            ->assertExitCode(0);
    }

    public function test_test_connection_reports_a_refusal_with_its_code(): void
    {
        Http::fake(['ezhr.test/v1/sdk/token' => Http::response($this->error('sdk_disabled', 'The SDK is not enabled for your organization. Contact support.'), 403)]);
        $this->artisan('ezhr:test-connection')
            ->expectsOutputToContain('not enabled')
            ->expectsOutputToContain('sdk_disabled')
            ->assertExitCode(1);
    }

    public function test_test_connection_names_the_missing_setting(): void
    {
        config(['ezhr.secret_key' => null]);
        $this->artisan('ezhr:test-connection')->expectsOutputToContain('EZHR_SECRET_KEY')->assertExitCode(1);
    }

    public function test_install_prints_the_env_lines(): void
    {
        $this->artisan('ezhr:install')
            ->expectsOutputToContain('EZHR_CLIENT_KEY=ezk_...')
            ->expectsOutputToContain('EZHR_SECRET_KEY=ezs_...')
            ->assertExitCode(0);
        @unlink($this->app->configPath('ezhr.php'));
    }
}
