<?php

namespace EzHr\Laravel\Tests\E2E;

use EzHr\Laravel\Exceptions\EzHrException;
use EzHr\Laravel\Http\Connector;
use EzHr\Laravel\Http\Endpoint;
use EzHr\Laravel\Support\FileUploader;
use PHPUnit\Framework\Attributes\Group;
use ReflectionClass;
use ReflectionMethod;

/**
 * Calls every SDK method once against the real backend with ids that do not exist and empty bodies. The answer does
 * not matter (404, 409 and 422 are all fine): what matters is that the route is there, the key is let in and the
 * backend does not fall over. A 401, a 403 or a 5xx means the SDK cannot do what the organization can, or the backend
 * has a bug, and the test names the method.
 */
#[Group('e2e')]
class SweepTest extends E2ETestCase
{
    private const GHOST = '00000000-0000-4000-8000-00000000dead';

    /** @return list<array{class-string, string}> */
    private function methods(): array
    {
        $dir = (string) realpath(__DIR__.'/../../src/Resources');
        $out = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php' || $file->getFilename() === 'Resource.php') {
                continue;
            }
            $class = 'EzHr\\Laravel\\Resources\\'.str_replace('/', '\\', substr($file->getPathname(), strlen($dir) + 1, -4));
            if (preg_match('/\\\\Resources\\\\(Me|Partner)(\\\\|$)/', $class)) {
                continue; // a person's own routes and the partner API need a partner token: the partner e2e tests cover them
            }
            foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
                if ($m->getDeclaringClass()->getName() === $class && $m->getAttributes(Endpoint::class) !== []) {
                    $out[] = [$class, $m->getName()];
                }
            }
        }

        return $out;
    }

    public function test_every_operation_is_reachable_with_a_key_and_none_of_them_crashes_the_backend(): void
    {
        $this->useKey($this->env('EZHR_E2E2_CLIENT_KEY'), $this->env('EZHR_E2E2_SECRET_KEY'));
        $connector = $this->app->make(Connector::class);
        $uploader = $this->app->make(FileUploader::class);

        $methods = $this->methods();
        $this->assertGreaterThanOrEqual(260, count($methods));
        $bad = [];
        $seen = [];
        foreach ($methods as [$class, $name]) {
            $ref = new ReflectionMethod($class, $name);
            $args = [];
            foreach ($ref->getParameters() as $p) {
                if ($p->isOptional()) {
                    break;
                }
                $args[] = match ((string) $p->getType()) {
                    'array' => [],
                    default => self::GHOST,
                };
            }
            $label = substr($class, strlen('EzHr\\Laravel\\Resources\\')).'::'.$name;
            try {
                (new $class($connector, $uploader))->{$name}(...$args);
                $status = 200;
            } catch (EzHrException $e) {
                $status = $e->status();
                // Fiber answers a route that does not exist with the generic code "http_error"; every handler has its own.
                if ($e->errorCode() === '' || $e->errorCode() === 'http_error') {
                    $bad[] = sprintf('%s -> %d "%s": no route', $label, $status, $e->getMessage());
                }
                if ($status === 401 || $status === 403 || $status >= 500 || $status === 0) {
                    $bad[] = sprintf('%s -> %d %s %s (request %s)', $label, $status, $e->errorCode(), $e->getMessage(), $e->requestId());
                }
            }
            $seen[$label] = $status;
        }

        $this->assertCount(count($methods), $seen);
        $this->assertSame([], $bad, "These operations are not usable with an SDK key:\n".implode("\n", $bad));
    }
}
