<?php

namespace EzHr\Laravel\Resources;

use EzHr\Laravel\Http\Connector;
use EzHr\Laravel\Http\RequestOptions;
use EzHr\Laravel\Support\CursorPage;
use EzHr\Laravel\Support\Download;
use EzHr\Laravel\Support\FileUploader;
use Illuminate\Support\Str;
use SplFileInfo;

/**
 * Base of every resource. A resource method names its EZ HR operation with #[Endpoint(...)] and does nothing
 * else: it sends what it is given and returns what EZ HR answers.
 */
abstract class Resource
{
    public function __construct(protected readonly Connector $http, protected readonly FileUploader $uploader) {}

    /**
     * Fills {placeholders} with URL-encoded values: makePath('/v1/employees/{id}', ['id' => $id]).
     *
     * @param  array<string, string>  $params
     */
    protected function makePath(string $template, array $params = []): string
    {
        foreach ($params as $name => $value) {
            $template = str_replace('{'.$name.'}', rawurlencode($value), $template);
        }

        return $template;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<mixed>|Download
     */
    protected function doGet(string $path, array $query = [], ?RequestOptions $options = null): array|Download
    {
        return $this->http->request('GET', $path, $query, null, $options);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<mixed>
     */
    protected function doRead(string $path, array $query = [], ?RequestOptions $options = null): array
    {
        return $this->json($this->http->request('GET', $path, $query, null, $options));
    }

    /**
     * @param  array<string, mixed>  $query
     */
    protected function doPage(string $path, array $query = [], ?RequestOptions $options = null): CursorPage
    {
        return $this->http->page($path, $query, $options);
    }

    /**
     * @param  array<mixed>  $body
     * @return array<mixed>
     */
    protected function doPost(string $path, array $body = [], ?RequestOptions $options = null): array
    {
        return $this->json($this->http->request('POST', $path, [], $body, $options));
    }

    /**
     * @param  array<mixed>  $body
     * @return array<mixed>
     */
    protected function doPut(string $path, array $body = [], ?RequestOptions $options = null): array
    {
        return $this->json($this->http->request('PUT', $path, [], $body, $options));
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<mixed>
     */
    protected function doDelete(string $path, array $query = [], ?RequestOptions $options = null): array
    {
        return $this->json($this->http->request('DELETE', $path, $query, null, $options));
    }

    /**
     * A body value that names a file may be a local path, a file or an uploaded file (an UploadedFile is a file): it is uploaded first and the
     * body gets the file id. A value that already is an id (or is empty) is left alone.
     *
     * @param  array<mixed>  $body
     * @return array<mixed>
     */
    protected function withFile(array $body, string $key = 'fileId', string $kind = 'document'): array
    {
        $v = $body[$key] ?? null;
        if ($v instanceof SplFileInfo || (is_string($v) && $v !== '' && ! Str::isUuid($v) && is_file($v))) {
            $body[$key] = $this->uploader->upload($v, $kind)['id'] ?? null;
        }

        return $body;
    }

    /**
     * Like withFile(), for a body that holds a list of file ids.
     *
     * @param  array<mixed>  $body
     * @return array<mixed>
     */
    protected function withFiles(array $body, string $key = 'fileIds', string $kind = 'receipt'): array
    {
        if (isset($body[$key]) && is_array($body[$key])) {
            $body[$key] = array_map(fn ($v) => $this->withFile(['f' => $v], 'f', $kind)['f'], array_values($body[$key]));
        }

        return $body;
    }

    /**
     * @param  array<mixed>|Download  $r
     * @return array<mixed>
     */
    private function json(array|Download $r): array
    {
        return $r instanceof Download ? [] : $r;
    }
}
