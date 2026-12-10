<?php

declare(strict_types=1);

namespace RefinePhp\LaravelAiSandbox\Workspace;

use RefinePhp\LaravelAiSandbox\Exceptions\WorkspacePathException;

/**
 * Turns a path supplied by a model, a sandbox or an application into a path
 * that is guaranteed to stay inside the workspace root.
 *
 * The workspace root behaves like the root of a filesystem: a leading slash
 * means the workspace root, and `..` can never climb above it. Paths that
 * cannot be made safe by normalising them are rejected.
 */
final class WorkspacePath
{
    /**
     * The longest object key the common storage services accept, in bytes.
     */
    private const MAX_BYTES = 1024;

    /**
     * Normalise a path that may refer to the workspace root itself.
     *
     * Returns an empty string for the root, otherwise a relative path without
     * leading, trailing or repeated slashes and without `.` or `..` segments.
     *
     * @throws WorkspacePathException
     */
    public static function normalize(string $path): string
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $path) === 1) {
            throw new WorkspacePathException('A workspace path cannot contain control characters or null bytes.');
        }

        if (str_contains($path, '\\')) {
            throw new WorkspacePathException('A workspace path cannot contain backslashes.');
        }

        if (! mb_check_encoding($path, 'UTF-8')) {
            throw new WorkspacePathException('A workspace path must be valid UTF-8.');
        }

        $segments = [];

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                array_pop($segments);

                continue;
            }

            $segments[] = $segment;
        }

        $normalized = implode('/', $segments);

        if (strlen($normalized) > self::MAX_BYTES) {
            throw new WorkspacePathException('A workspace path cannot be longer than '.self::MAX_BYTES.' bytes.');
        }

        return $normalized;
    }

    /**
     * Normalise a path that must name something below the workspace root.
     *
     * @throws WorkspacePathException
     */
    public static function file(string $path): string
    {
        $normalized = self::normalize($path);

        if ($normalized === '') {
            throw new WorkspacePathException('A workspace file path cannot be empty or refer to the workspace root.');
        }

        return $normalized;
    }
}
