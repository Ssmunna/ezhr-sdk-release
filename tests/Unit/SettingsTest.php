<?php

namespace EzHr\Laravel\Tests\Unit;

use EzHr\Laravel\Exceptions\EzHrException;
use EzHr\Laravel\Support\Settings;
use PHPUnit\Framework\TestCase;

class SettingsTest extends TestCase
{
    public function test_each_missing_value_names_its_env_var(): void
    {
        $full = ['base_url' => 'https://x.test/', 'client_key' => 'ezk_a', 'secret_key' => 'ezs_b'];
        foreach (['base_url' => 'EZHR_BASE_URL', 'client_key' => 'EZHR_CLIENT_KEY', 'secret_key' => 'EZHR_SECRET_KEY'] as $key => $env) {
            $c = $full;
            $c[$key] = '  ';
            try {
                Settings::fromConfig($c, 'https://app.example.com')->validated();
                $this->fail("{$env} was not required");
            } catch (EzHrException $e) {
                $this->assertStringContainsString($env, $e->getMessage());
            }
        }
    }

    public function test_the_app_host_comes_from_app_url_unless_set(): void
    {
        $c = ['base_url' => 'https://x.test/', 'client_key' => 'ezk_a', 'secret_key' => 'ezs_b'];
        $this->assertSame('app.example.com', Settings::fromConfig($c, 'https://app.example.com:8443/path')->appHost);
        $this->assertSame('other.example.com', Settings::fromConfig($c + ['app_host' => 'other.example.com'], 'https://app.example.com')->appHost);
        $this->assertSame('https://x.test', Settings::fromConfig($c)->baseUrl, 'a trailing slash is dropped');

        $this->expectException(EzHrException::class);
        $this->expectExceptionMessage('EZHR_APP_HOST');
        Settings::fromConfig($c)->validated();
    }
}
