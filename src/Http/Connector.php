<?php

namespace EzHr\Laravel\Http;

use Closure;
use EzHr\Laravel\Auth\TokenManager;
use EzHr\Laravel\Events\RequestSending;
use EzHr\Laravel\Events\ResponseReceived;
use EzHr\Laravel\Exceptions\ConnectionException;
use EzHr\Laravel\Exceptions\EzHrException;
use EzHr\Laravel\Support\CursorPage;
use EzHr\Laravel\Support\Download;
use EzHr\Laravel\Support\ErrorMapper;
use EzHr\Laravel\Support\Settings;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Client\ConnectionException as HttpConnectionException;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Http\Client\Response;

/**
 * Every request to EZ HR goes through here: the token, the headers, retries, errors and events.
 */
class Connector
{
    /** @var Closure(int): void */
    private Closure $sleeper;

    /** @var array{status: int, etag: ?string, requestId: string}|null */
    private ?array $last = null;

    public function __construct(
        private readonly Http $http,
        private readonly Settings $settings,
        private readonly TokenManager $tokens,
        private readonly ?Dispatcher $events = null,
        ?Closure $sleeper = null,
    ) {
        $this->sleeper = $sleeper ?? static function (int $ms): void {
            usleep($ms * 1000);
        };
    }

    /**
     * Status, ETag and request id of the latest answer. Use the ETag with RequestOptions::ifMatch().
     *
     * @return array{status: int, etag: ?string, requestId: string}|null
     */
    public function lastResponse(): ?array
    {
        return $this->last;
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<mixed>|null  $body
     * @return array<mixed>|Download
     */
    public function request(string $method, string $path, array $query = [], ?array $body = null, ?RequestOptions $options = null): array|Download
    {
        $method = strtoupper($method);
        $settings = $this->settings->validated();
        $refreshed = false;
        $attempt = 0;

        while (true) {
            $token = $this->tokens->token();
            $this->events?->dispatch(new RequestSending($method, $path));
            $start = hrtime(true);

            try {
                $response = $this->send($method, $path, $query, $body, $options, $token);
            } catch (HttpConnectionException $e) {
                if ($attempt < $settings->retries && $this->safeToRepeat($method, $options)) {
                    $this->wait($attempt++, null);

                    continue;
                }
                throw new ConnectionException('Could not reach EZ HR at '.$settings->baseUrl.': '.$e->getMessage(), 0, '', [], '', $e);
            }

            $status = $response->status();
            $requestId = $response->header('X-Request-Id');
            $this->last = ['status' => $status, 'etag' => $response->header('ETag') ?: null, 'requestId' => $requestId];
            $this->events?->dispatch(new ResponseReceived($method, $path, $status, (int) ((hrtime(true) - $start) / 1_000_000), $requestId));

            if ($status === 401 && ! $refreshed) {
                $refreshed = true; // the token was cut (regenerated, edited or expired): get a new one, once
                $this->tokens->forget();

                continue;
            }
            if (in_array($status, [429, 502, 503, 504], true) && $attempt < $settings->retries && $this->safeToRepeat($method, $options)) {
                $this->wait($attempt++, $status === 429 ? ErrorMapper::retryAfter($response) : null);

                continue;
            }
            if ($status >= 400) {
                throw ErrorMapper::fromResponse($response);
            }

            return $this->decode($response);
        }
    }

    /** Waits, through the same sleeper the retries use (so tests do not really sleep). */
    public function pause(int $milliseconds): void
    {
        ($this->sleeper)($milliseconds);
    }

    /**
     * A list that may have more pages. The next page repeats the request with the cursor.
     *
     * @param  array<string, mixed>  $query
     */
    public function page(string $path, array $query = [], ?RequestOptions $options = null): CursorPage
    {
        $data = $this->request('GET', $path, $query, null, $options);
        if ($data instanceof Download) {
            throw new EzHrException('Expected a list from '.$path.' but got a file.');
        }
        $items = isset($data['data']) && is_array($data['data']) ? array_values($data['data']) : (array_is_list($data) ? $data : []);
        $cursor = isset($data['nextCursor']) && is_string($data['nextCursor']) && $data['nextCursor'] !== '' ? $data['nextCursor'] : null;

        return new CursorPage($items, $cursor, fn (string $c): CursorPage => $this->page($path, array_merge($query, ['cursor' => $c]), $options));
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<mixed>|null  $body
     */
    private function send(string $method, string $path, array $query, ?array $body, ?RequestOptions $options, string $token): Response
    {
        $headers = ['X-EzHr-App-Host' => (string) $this->settings->appHost, 'User-Agent' => $this->tokens->userAgent()];
        if ($options !== null) {
            if ($options->idempotencyKey !== null) {
                $headers['Idempotency-Key'] = $options->idempotencyKey;
            }
            if ($options->ifMatch !== null) {
                $headers['If-Match'] = $options->ifMatch;
            }
            foreach ($options->headers as $k => $v) {
                $headers[$k] = $v;
            }
        }

        $pending = $this->http->baseUrl((string) $this->settings->baseUrl)
            ->withToken($token)
            ->acceptJson()
            ->withHeaders($headers)
            ->timeout($options !== null && $options->timeout !== null ? $options->timeout : $this->settings->timeout)
            ->connectTimeout($this->settings->connectTimeout);

        $url = $path.($query !== [] ? '?'.http_build_query($this->query($query), '', '&', PHP_QUERY_RFC3986) : '');
        if ($body !== null) {
            // an empty body is {} (the API reads JSON objects), never []
            $pending = $pending->withBody($body === [] ? '{}' : (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'application/json');
        }

        return $pending->send($method, $url);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function query(array $query): array
    {
        $out = [];
        foreach ($query as $k => $v) {
            if ($v === null) {
                continue;
            }
            $out[$k] = is_bool($v) ? ($v ? 'true' : 'false') : $v; // the API reads "true", not 1
        }

        return $out;
    }

    /** @return array<mixed>|Download */
    private function decode(Response $response): array|Download
    {
        $type = strtolower($response->header('Content-Type'));
        $body = $response->body();
        if ($body === '' || $response->status() === 204) {
            return [];
        }
        if ($type === '' || str_contains($type, 'json')) {
            $json = json_decode($body, true);

            return is_array($json) ? $json : [];
        }

        return new Download($body, $type, Download::filenameFrom($response->header('Content-Disposition')));
    }

    private function safeToRepeat(string $method, ?RequestOptions $options): bool
    {
        return in_array($method, ['GET', 'HEAD', 'PUT', 'DELETE'], true) || ($method === 'POST' && $options?->idempotencyKey !== null);
    }

    private function wait(int $attempt, ?int $retryAfter): void
    {
        $ms = $retryAfter !== null ? min(30, $retryAfter) * 1000 : (int) (200 * (2 ** $attempt) + random_int(0, 100));
        ($this->sleeper)($ms);
    }
}
