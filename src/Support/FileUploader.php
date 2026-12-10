<?php

namespace EzHr\Laravel\Support;

use EzHr\Laravel\Exceptions\ConnectionException;
use EzHr\Laravel\Exceptions\EzHrException;
use EzHr\Laravel\Http\Connector;
use Illuminate\Http\Client\ConnectionException as HttpConnectionException;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Http\UploadedFile;
use SplFileInfo;

/**
 * Uploads a file the way EZ HR wants it: ask for an upload URL, PUT the bytes there, confirm.
 */
class FileUploader
{
    public function __construct(private readonly Connector $connector, private readonly Http $http, private readonly Settings $settings) {}

    /**
     * @param  string|SplFileInfo|UploadedFile  $file  a local path, a file or an uploaded file
     * @param  string  $kind  what the file is for, for example "document"
     * @return array<mixed> the confirmed file
     */
    public function upload(string|SplFileInfo|UploadedFile $file, string $kind = 'document', ?string $filename = null, ?string $contentType = null): array
    {
        if ($file instanceof UploadedFile) {
            $path = (string) $file->getRealPath();
            $filename ??= $file->getClientOriginalName();
            $contentType ??= $file->getClientMimeType();
        } else {
            $path = $file instanceof SplFileInfo ? (string) $file->getRealPath() : $file;
        }
        if ($path === '' || ! is_file($path) || ! is_readable($path)) {
            throw new EzHrException('The file to upload does not exist or cannot be read.');
        }
        $bytes = file_get_contents($path);
        if ($bytes === false) {
            throw new EzHrException("Could not read {$path}.");
        }
        $filename ??= basename($path);
        $contentType ??= $this->detectType($path, $filename);

        $created = $this->connector->request('POST', '/v1/files', [], ['kind' => $kind, 'filename' => $filename, 'contentType' => $contentType, 'sizeBytes' => strlen($bytes)]);
        if ($created instanceof Download || ! is_string($created['fileId'] ?? null) || ! is_string($created['uploadUrl'] ?? null)) {
            throw new EzHrException('EZ HR did not return an upload URL.');
        }

        // The bytes go to object storage, not to EZ HR: no token, no SDK headers.
        $headers = [];
        foreach (is_array($created['headers'] ?? null) ? $created['headers'] : [] as $k => $v) {
            $headers[(string) $k] = (string) $v;
        }
        $headers += ['Content-Type' => $contentType];
        try {
            $put = $this->http->withHeaders($headers)->withBody($bytes, $contentType)->timeout(max($this->settings->timeout, 120))
                ->connectTimeout($this->settings->connectTimeout)->put($created['uploadUrl']);
        } catch (HttpConnectionException $e) {
            throw new ConnectionException('Could not upload the file: '.$e->getMessage(), 0, '', [], '', $e);
        }
        if ($put->failed()) {
            throw new EzHrException('The file store refused the upload (HTTP '.$put->status().').', $put->status());
        }

        $confirmed = $this->connector->request('POST', '/v1/files/'.rawurlencode($created['fileId']).'/confirm', [], []);
        if ($confirmed instanceof Download) {
            throw new EzHrException('Unexpected answer when confirming the upload.');
        }

        return $confirmed;
    }

    /**
     * The content type of a local file. Content sniffing calls a CSV "text/plain" (or "application/csv") and an Excel
     * file "application/zip" on some systems, and EZ HR only takes the real spreadsheet types, so for those the extension decides.
     */
    private function detectType(string $path, string $filename): string
    {
        $sniffed = (function_exists('mime_content_type') ? mime_content_type($path) : false) ?: 'application/octet-stream';
        $byExtension = [
            'csv' => 'text/csv',
            'xls' => 'application/vnd.ms-excel',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ];
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $generic = ['text/plain', 'application/csv', 'application/zip', 'application/octet-stream', 'application/x-empty', 'inode/x-empty'];
        if (isset($byExtension[$ext]) && in_array($sniffed, $generic, true)) {
            return $byExtension[$ext];
        }

        return $sniffed;
    }
}
