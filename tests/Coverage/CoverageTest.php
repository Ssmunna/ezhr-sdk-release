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
    public const EXPECTED = 261;

    /** Out of scope: not tenant level, not the SDK's job, or the SDK's own plumbing. */
    private const EXCLUDED = ['/v1/me', '/v1/auth', '/v1/platform', '/v1/webhooks', '/v1/org/sdk', '/v1/sdk', '/healthz', '/readyz'];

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
                if (isset($item[$m])) {
                    $ops[strtoupper($m).' '.$path] = ['tag' => $item[$m]['tags'][0] ?? '?'];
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
        $this->assertCount(self::EXPECTED, $this->operations(), 'The OpenAPI file changed: run bin/sync-spec, then add or remove SDK methods and update sdk/COVERAGE.md.');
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
