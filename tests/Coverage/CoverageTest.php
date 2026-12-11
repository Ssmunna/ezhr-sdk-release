<?php

namespace EzHr\Laravel\Tests\Coverage;

use EzHr\Laravel\Http\Endpoint;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\Yaml\Yaml;

/**
 * The guarantee that no function is skipped: every organization-level operation in the OpenAPI file has exactly one
 * SDK method with #[Endpoint('METHOD /path')]. The rules for "organization-level" are the same as in sdk/scripts/coverage.py.
 */
class CoverageTest extends TestCase
{
    /** 272 organization operations, 58 employee self-service operations (`me()`), 21 partner operations (`partner()`). */
    public const EXPECTED = 351;

    /** Out of scope: not tenant level, not the SDK's job, or the SDK's own plumbing. */
    private const EXCLUDED = ['/v1/auth', '/v1/platform', '/v1/webhooks', '/v1/public', '/v1/org/sdk', '/v1/sdk', '/healthz', '/readyz'];

    /** Sign-in and device routes: a person the partner signs in has no password, 2FA, session list or push device. */
    private const ME_OUT = ['POST /v1/me/password', 'POST /v1/me/2fa/setup', 'POST /v1/me/2fa/enable', 'POST /v1/me/2fa/disable', 'POST /v1/me/2fa/backup-codes',
        'GET /v1/me/sessions', 'DELETE /v1/me/sessions/{id}', 'PUT /v1/me/devices/push-token', 'POST /v1/me/devices/push-token/remove'];

    /** The package makes these token exchanges itself. */
    private const PARTNER_OUT = ['POST /v1/partner/token', 'POST /v1/partner/tenants/{externalId}/token', 'POST /v1/partner/tenants/{externalId}/users/{userExternalId}/token'];

    /**
     * @return array<string, array{tag: string}> "METHOD /path" => info
     */
    private function operations(): array
    {
        $spec = Yaml::parseFile(__DIR__.'/../fixtures/openapi.yaml');
        $ops = [];
        foreach ($spec['paths'] as $path => $item) {
            if ($this->excluded($path)) {
                continue;
            }
            foreach (['get', 'post', 'put', 'patch', 'delete'] as $m) {
                $route = strtoupper($m).' '.$path;
                if (isset($item[$m]) && ! in_array($route, [...self::ME_OUT, ...self::PARTNER_OUT], true)) {
                    $ops[$route] = ['tag' => $item[$m]['tags'][0] ?? '?'];
                }
            }
        }

        return $ops;
    }

    private function excluded(string $path): bool
    {
        foreach (self::EXCLUDED as $p) {
            if ($path === $p || str_starts_with($path, $p.'/') || ($p === '/v1/org/sdk' && str_starts_with($path, '/v1/org/sdk-keys'))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, array<int, string>> "METHOD /path" => ["Class::method", ...]
     */
    private function implemented(): array
    {
        $found = [];
        $dir = (string) realpath(__DIR__.'/../../src/Resources');
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $rel = substr($file->getPathname(), strlen($dir) + 1, -4);
            $class = 'EzHr\\Laravel\\Resources\\'.str_replace('/', '\\', $rel);
            if (! class_exists($class)) {
                continue;
            }
            foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->getDeclaringClass()->getName() !== $class) {
                    continue;
                }
                foreach ($method->getAttributes(Endpoint::class) as $attr) {
                    $found[$attr->newInstance()->route][] = $class.'::'.$method->getName();
                }
            }
        }

        return $found;
    }

    public function test_the_spec_snapshot_has_the_expected_operations(): void
    {
        $ops = array_keys($this->operations());
        $this->assertCount(self::EXPECTED, $ops, 'The OpenAPI file changed: run bin/sync-spec, then add or remove SDK methods and update sdk/COVERAGE.md.');
        $this->assertCount(58, array_filter($ops, fn ($r) => str_contains($r, ' /v1/me')), 'employee self-service');
        $this->assertCount(21, array_filter($ops, fn ($r) => str_contains($r, ' /v1/partner')), 'partner');
    }

    public function test_no_method_names_an_operation_that_does_not_exist_and_none_is_used_twice(): void
    {
        $ops = $this->operations();
        $problems = [];
        foreach ($this->implemented() as $route => $methods) {
            if (! isset($ops[$route])) {
                $problems[] = "unknown operation {$route} in ".implode(', ', $methods);
            }
            if (count($methods) > 1) {
                $problems[] = "{$route} has more than one method: ".implode(', ', $methods);
            }
        }
        $this->assertSame([], $problems);
    }

    #[Group('coverage')]
    public function test_every_operation_has_a_method(): void
    {
        $have = $this->implemented();
        $missing = [];
        foreach ($this->operations() as $route => $info) {
            if (! isset($have[$route])) {
                $missing[$info['tag']][] = $route;
            }
        }
        ksort($missing);
        $report = [];
        $total = 0;
        foreach ($missing as $tag => $routes) {
            $total += count($routes);
            $report[] = "{$tag} (".count($routes).")\n    ".implode("\n    ", $routes);
        }
        $this->assertSame(0, $total, "{$total} of ".self::EXPECTED." operations have no SDK method:\n".implode("\n", $report));
    }
}
