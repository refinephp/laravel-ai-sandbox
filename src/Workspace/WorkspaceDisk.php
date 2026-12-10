<?php

declare(strict_types=1);

namespace RefinePhp\LaravelAiSandbox\Workspace;

use DateTimeInterface;
use Illuminate\Contracts\Filesystem\Cloud;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\File;
use Illuminate\Http\UploadedFile;
use League\Flysystem\FileAttributes;
use League\Flysystem\StorageAttributes;
use Psr\Http\Message\StreamInterface;
use RefinePhp\LaravelAiSandbox\Exceptions\WorkspacePathException;
use Stringable;

/**
 * A view of one session's folder on a Laravel filesystem disk.
 *
 * Every path is resolved with {@see WorkspacePath} and then placed under the
 * session prefix before it reaches the underlying disk, so nothing passed to
 * this class can read or write outside the session's folder. Paths returned
 * from listings are relative to the session's folder.
 *
 * It wraps the resolved disk instance rather than building a new one from
 * configuration, so `Storage::fake()` and disks registered at runtime work.
 */
final class WorkspaceDisk implements Cloud
{
    private readonly string $prefix;

    public function __construct(
        private readonly FilesystemAdapter $parent,
        string $prefix,
    ) {
        $this->prefix = WorkspacePath::file($prefix);
    }

    /**
     * The session's folder, relative to the root of the underlying disk.
     */
    public function prefix(): string
    {
        return $this->prefix;
    }

    /**
     * Every file in the workspace, with its size and a signature that changes
     * when the stored file does.
     *
     * The signature is built from what the storage reports in a listing: size,
     * modification time and, where the storage has one, an entity tag. One
     * listing call is made, so this stays cheap on object stores where
     * per-file metadata would cost a request each.
     *
     * @return array<string, array{size: int, signature: string}>
     */
    public function listing(): array
    {
        $files = [];

        /** @var StorageAttributes $entry */
        foreach ($this->parent->getDriver()->listContents($this->prefix, true) as $entry) {
            if (! $entry instanceof FileAttributes) {
                continue;
            }

            $relative = $this->relative($entry->path());

            if ($relative === null) {
                continue;
            }

            $size = $entry->fileSize() ?? (int) $this->parent->size($entry->path());
            $lastModified = $entry->lastModified() ?? (int) $this->parent->lastModified($entry->path());
            $tag = $entry->extraMetadata()['ETag'] ?? '';

            $files[$relative] = [
                'size' => $size,
                'signature' => $size.':'.$lastModified.':'.(is_scalar($tag) ? $tag : ''),
            ];
        }

        ksort($files);

        return $files;
    }

    /**
     * @param  string  $path
     */
    public function url($path): string
    {
        return $this->parent->url($this->file($path));
    }

    /**
     * @param  string  $path
     * @param  DateTimeInterface  $expiration
     * @param  array<string, mixed>  $options
     */
    public function temporaryUrl($path, $expiration, array $options = []): string
    {
        return $this->parent->temporaryUrl($this->file($path), $expiration, $options);
    }

    public function providesTemporaryUrls(): bool
    {
        return $this->parent->providesTemporaryUrls();
    }

    /**
     * @param  string  $path
     */
    public function path($path): string
    {
        return $this->parent->path($this->directory($path));
    }

    /**
     * @param  string  $path
     */
    public function exists($path): bool
    {
        return $this->parent->exists($this->directory($path));
    }

    /**
     * @param  string  $path
     */
    public function missing($path): bool
    {
        return ! $this->exists($path);
    }

    /**
     * @param  string  $path
     */
    public function fileExists($path): bool
    {
        return $this->parent->fileExists($this->file($path));
    }

    /**
     * @param  string  $path
     */
    public function directoryExists($path): bool
    {
        return $this->parent->directoryExists($this->directory($path));
    }

    /**
     * @param  string  $path
     */
    public function get($path): ?string
    {
        return $this->parent->get($this->file($path));
    }

    /**
     * @param  string  $path
     * @return resource|null
     */
    public function readStream($path)
    {
        return $this->parent->readStream($this->file($path));
    }

    /**
     * @param  string  $path
     * @param  StreamInterface|File|UploadedFile|string|resource  $contents
     * @param  mixed  $options
     */
    public function put($path, $contents, $options = []): bool
    {
        return (bool) $this->parent->put($this->file($path), $contents, $options);
    }

    /**
     * @param  File|UploadedFile|string  $path
     * @param  File|UploadedFile|string|array<string, mixed>|null  $file
     * @param  mixed  $options
     */
    public function putFile($path, $file = null, $options = []): string|false
    {
        if ($file === null || is_array($file)) {
            [$path, $file, $options] = ['', $path, $file ?? []];
        }

        if (! is_string($path)) {
            throw new WorkspacePathException('The directory to store a file in must be a string.');
        }

        return $this->stored($this->parent->putFile($this->directory($path), $file, $options));
    }

    /**
     * @param  File|UploadedFile|string  $path
     * @param  File|UploadedFile|string|array<string, mixed>|null  $file
     * @param  string|array<string, mixed>|null  $name
     * @param  mixed  $options
     */
    public function putFileAs($path, $file, $name = null, $options = []): string|false
    {
        if ($name === null || is_array($name)) {
            [$path, $file, $name, $options] = ['', $path, $file, $name ?? []];
        }

        if (! is_string($path) || ! is_string($name)) {
            throw new WorkspacePathException('The directory and name to store a file under must be strings.');
        }

        $target = $this->file($path.'/'.$name);

        return $this->stored($this->parent->putFileAs(dirname($target), $file, basename($target), $options));
    }

    /**
     * @param  string  $path
     * @param  resource  $resource
     * @param  array<string, mixed>  $options
     */
    public function writeStream($path, $resource, array $options = []): bool
    {
        return (bool) $this->parent->writeStream($this->file($path), $resource, $options);
    }

    /**
     * @param  string  $path
     */
    public function getVisibility($path): string
    {
        return $this->parent->getVisibility($this->file($path));
    }

    /**
     * @param  string  $path
     * @param  string  $visibility
     */
    public function setVisibility($path, $visibility): bool
    {
        return (bool) $this->parent->setVisibility($this->file($path), $visibility);
    }

    /**
     * @param  string  $path
     * @param  string  $data
     */
    public function prepend($path, $data): bool
    {
        return (bool) $this->parent->prepend($this->file($path), $data);
    }

    /**
     * @param  string  $path
     * @param  string  $data
     */
    public function append($path, $data): bool
    {
        return (bool) $this->parent->append($this->file($path), $data);
    }

    /**
     * @param  string|array<int, string>  $paths
     */
    public function delete($paths): bool
    {
        $paths = is_array($paths) ? $paths : func_get_args();

        if ($paths === []) {
            return true;
        }

        return (bool) $this->parent->delete(array_map(fn (mixed $path): string => $this->file($path), array_values($paths)));
    }

    /**
     * @param  string  $from
     * @param  string  $to
     */
    public function copy($from, $to): bool
    {
        return (bool) $this->parent->copy($this->file($from), $this->file($to));
    }

    /**
     * @param  string  $from
     * @param  string  $to
     */
    public function move($from, $to): bool
    {
        return (bool) $this->parent->move($this->file($from), $this->file($to));
    }

    /**
     * @param  string  $path
     */
    public function size($path): int
    {
        return (int) $this->parent->size($this->file($path));
    }

    /**
     * @param  string  $path
     */
    public function lastModified($path): int
    {
        return (int) $this->parent->lastModified($this->file($path));
    }

    /**
     * @param  string  $path
     */
    public function mimeType($path): string|false
    {
        return $this->parent->mimeType($this->file($path));
    }

    /**
     * @param  string|null  $directory
     * @param  bool  $recursive
     * @return list<string>
     */
    public function files($directory = null, $recursive = false): array
    {
        return $this->relativeAll($this->parent->files($this->directory($directory), $recursive));
    }

    /**
     * @param  string|null  $directory
     * @return list<string>
     */
    public function allFiles($directory = null): array
    {
        return $this->files($directory, true);
    }

    /**
     * @param  string|null  $directory
     * @param  bool  $recursive
     * @return list<string>
     */
    public function directories($directory = null, $recursive = false): array
    {
        return $this->relativeAll($this->parent->directories($this->directory($directory), $recursive));
    }

    /**
     * @param  string|null  $directory
     * @return list<string>
     */
    public function allDirectories($directory = null): array
    {
        return $this->directories($directory, true);
    }

    /**
     * @param  string  $path
     */
    public function makeDirectory($path): bool
    {
        return (bool) $this->parent->makeDirectory($this->file($path));
    }

    /**
     * Delete a directory. Passing the workspace root deletes the whole workspace.
     *
     * @param  string  $directory
     */
    public function deleteDirectory($directory): bool
    {
        return (bool) $this->parent->deleteDirectory($this->directory($directory));
    }

    /**
     * Resolve a path that must name a file or directory below the workspace root.
     */
    private function file(mixed $path): string
    {
        return $this->prefix.'/'.WorkspacePath::file(self::stringify($path));
    }

    /**
     * Resolve a path that may be the workspace root.
     */
    private function directory(mixed $path): string
    {
        $relative = WorkspacePath::normalize($path === null ? '' : self::stringify($path));

        return $relative === '' ? $this->prefix : $this->prefix.'/'.$relative;
    }

    /**
     * Accept the string-like values callers pass as paths, such as the
     * stringable objects the Laravel AI SDK's file tools hand over.
     */
    private static function stringify(mixed $path): string
    {
        if (is_string($path)) {
            return $path;
        }

        if ($path instanceof Stringable) {
            return (string) $path;
        }

        throw new WorkspacePathException('A workspace path must be a string.');
    }

    /**
     * Strip the session prefix from a path the underlying disk returned.
     */
    private function relative(string $path): ?string
    {
        $path = ltrim(str_replace('\\', '/', $path), '/');

        if (! str_starts_with($path, $this->prefix.'/')) {
            return null;
        }

        return substr($path, strlen($this->prefix) + 1);
    }

    /**
     * @param  array<array-key, string>  $paths
     * @return list<string>
     */
    private function relativeAll(array $paths): array
    {
        $relative = [];

        foreach ($paths as $path) {
            $stripped = $this->relative($path);

            if ($stripped !== null && $stripped !== '') {
                $relative[] = $stripped;
            }
        }

        return $relative;
    }

    private function stored(string|false $path): string|false
    {
        if ($path === false) {
            return false;
        }

        return $this->relative($path) ?? false;
    }
}
