<?php

namespace EzHr\Laravel\Support;

use EzHr\Laravel\Exceptions\EzHrException;

/**
 * A file answer: a payslip PDF, a report export, an import template.
 */
final class Download
{
    public function __construct(
        public readonly string $body,
        public readonly string $contentType,
        public readonly ?string $filename = null,
    ) {}

    public function size(): int
    {
        return strlen($this->body);
    }

    /** Writes the file. A directory keeps the name EZ HR gave it. Returns the path written. */
    public function saveTo(string $path): string
    {
        if (is_dir($path)) {
            $path = rtrim($path, '/\\').DIRECTORY_SEPARATOR.($this->filename !== null ? basename($this->filename) : 'download');
        }
        if (@file_put_contents($path, $this->body) === false) {
            throw new EzHrException("Could not write the file to {$path}.");
        }

        return $path;
    }

    public static function filenameFrom(string $contentDisposition): ?string
    {
        if (preg_match('/filename\*=(?:UTF-8\'\')?([^;]+)/i', $contentDisposition, $m)) {
            return rawurldecode(trim($m[1], " \"'"));
        }
        if (preg_match('/filename="?([^";]+)"?/i', $contentDisposition, $m)) {
            return trim($m[1]);
        }

        return null;
    }
}
