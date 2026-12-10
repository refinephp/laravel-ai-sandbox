<?php

declare(strict_types=1);

namespace RefinePhp\LaravelAiSandbox\Support;

use RefinePhp\LaravelAiSandbox\Exceptions\WorkspacePathException;
use RefinePhp\LaravelAiSandbox\Workspace\WorkspacePath;

/**
 * Writes and reads tar archives held in memory.
 *
 * Archives are how files travel to and from a container without anything
 * being mounted from the host. Only regular files are written or read; an
 * archive read here comes from a sandbox and is treated as untrusted.
 *
 * @internal
 */
final class Tar
{
    private const BLOCK = 512;

    /**
     * Build an archive of regular files.
     *
     * @param  array<string, string>  $files  Contents keyed by relative path.
     */
    public static function write(array $files): string
    {
        $archive = '';
        $time = time();

        foreach ($files as $path => $contents) {
            $path = (string) $path;

            if (strlen($path) > 100) {
                $archive .= self::header('././@LongLink', strlen($path) + 1, 'L', $time);
                $archive .= self::pad($path."\0");
            }

            $archive .= self::header(substr($path, 0, 100), strlen($contents), '0', $time);
            $archive .= self::pad($contents);
        }

        return $archive.str_repeat("\0", self::BLOCK * 2);
    }

    /**
     * Read the regular files out of an archive.
     *
     * Directories, links and special entries are skipped, as are entries whose
     * path the workspace would not accept. A truncated archive yields the
     * entries that were complete.
     *
     * @return array<string, string> Contents keyed by relative path.
     */
    public static function read(string $archive): array
    {
        $files = [];
        $offset = 0;
        $length = strlen($archive);
        $longName = null;

        while ($offset + self::BLOCK <= $length) {
            $header = substr($archive, $offset, self::BLOCK);
            $offset += self::BLOCK;

            if (trim($header, "\0") === '') {
                break;
            }

            $size = self::size(substr($header, 124, 12));
            $type = $header[156];

            if ($size < 0 || $offset + $size > $length) {
                break;
            }

            $body = substr($archive, $offset, $size);
            $offset += intdiv($size + self::BLOCK - 1, self::BLOCK) * self::BLOCK;

            if ($type === 'L') {
                $longName = rtrim($body, "\0");

                continue;
            }

            if ($type === 'x') {
                $longName = self::paxPath($body) ?? $longName;

                continue;
            }

            $name = $longName ?? self::name($header);
            $longName = null;

            if ($type !== '0' && $type !== "\0" && $type !== '7') {
                continue;
            }

            try {
                $files[WorkspacePath::file($name)] = $body;
            } catch (WorkspacePathException) {
                continue;
            }
        }

        return $files;
    }

    private static function header(string $name, int $size, string $type, int $time): string
    {
        $header = pack(
            'a100a8a8a8a12a12a8a1a100a8a32a32a8a8a155a12',
            $name,
            '0000644',
            '0000000',
            '0000000',
            sprintf('%011o', $size),
            sprintf('%011o', $time),
            '        ',
            $type,
            '',
            "ustar  \0",
            '',
            '',
            '',
            '',
            '',
            '',
        );

        $checksum = array_sum(array_map(ord(...), str_split($header)));

        return substr_replace($header, sprintf("%06o\0 ", $checksum), 148, 8);
    }

    private static function pad(string $contents): string
    {
        $remainder = strlen($contents) % self::BLOCK;

        return $remainder === 0 ? $contents : $contents.str_repeat("\0", self::BLOCK - $remainder);
    }

    private static function size(string $field): int
    {
        $field = trim($field, " \0");

        if ($field === '' || preg_match('/\A[0-7]+\z/', $field) !== 1) {
            return $field === '' ? 0 : -1;
        }

        return (int) octdec($field);
    }

    private static function name(string $header): string
    {
        $name = rtrim(substr($header, 0, 100), "\0");
        $prefix = substr($header, 257, 6) === "ustar\0" ? rtrim(substr($header, 345, 155), "\0") : '';

        return $prefix === '' ? $name : $prefix.'/'.$name;
    }

    /**
     * Find the `path` record in a pax extended header.
     */
    private static function paxPath(string $body): ?string
    {
        $offset = 0;
        $length = strlen($body);

        while ($offset < $length) {
            $space = strpos($body, ' ', $offset);

            if ($space === false) {
                break;
            }

            $recordLength = (int) substr($body, $offset, $space - $offset);

            if ($recordLength <= 0 || $offset + $recordLength > $length) {
                break;
            }

            $record = substr($body, $space + 1, $offset + $recordLength - $space - 2);
            $offset += $recordLength;

            if (str_starts_with($record, 'path=')) {
                return substr($record, 5);
            }
        }

        return null;
    }
}
