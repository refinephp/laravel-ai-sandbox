<?php

declare(strict_types=1);

namespace RefinePhp\LaravelAiSandbox\Workspace;

use RefinePhp\LaravelAiSandbox\Contracts\Sandbox;
use RefinePhp\LaravelAiSandbox\Data\SandboxFile;
use RefinePhp\LaravelAiSandbox\Data\SessionKey;
use RefinePhp\LaravelAiSandbox\Data\SyncReport;
use RefinePhp\LaravelAiSandbox\Exceptions\SandboxException;
use RefinePhp\LaravelAiSandbox\Exceptions\WorkspacePathException;
use WeakMap;

/**
 * One session's folder: the files live on a Laravel disk and are copied into
 * a sandbox before a command and back out after it.
 *
 * The disk is the source of truth. A sandbox only ever holds a copy, so it can
 * be thrown away at any time without losing files.
 */
final class Workspace
{
    /**
     * The most file content, in bytes, moved to or from a sandbox in one call.
     */
    private const BATCH_BYTES = 8 * 1024 * 1024;

    /**
     * The most warnings one copy reports before summarising the rest.
     */
    private const MAX_WARNINGS = 10;

    /**
     * What each sandbox held when it was last in step with the disk.
     *
     * `disk` is the signature the disk reported for the file, or null when the
     * file was just written to the disk and its signature is not known yet. `stored` says whether the disk has the file at all.
     *
     * @var WeakMap<Sandbox, array<string, array{sandbox: SandboxFile, disk: ?string, stored: bool}>>
     */
    private WeakMap $manifests;

    public function __construct(
        private readonly SessionKey $key,
        private readonly WorkspaceDisk $disk,
        private readonly int $maxFileSize,
        private readonly int $maxFiles,
    ) {
        $this->manifests = new WeakMap;
    }

    public function key(): SessionKey
    {
        return $this->key;
    }

    /**
     * The session's folder as a Laravel filesystem disk.
     *
     * Use it to add input files before a run, read results afterwards, or hand
     * to anything else that accepts a disk.
     */
    public function disk(): WorkspaceDisk
    {
        return $this->disk;
    }

    /**
     * Make the sandbox's workspace directory reflect the disk.
     *
     * Files that are new or changed on the disk since the last copy are written
     * to the sandbox, and files that were removed from the disk are removed
     * from the sandbox. Files that only exist in the sandbox are left alone.
     *
     * @throws SandboxException
     */
    public function copyInto(Sandbox $sandbox): SyncReport
    {
        $stored = $this->disk->listing();

        if (count($stored) > $this->maxFiles) {
            throw new SandboxException(sprintf(
                'The workspace holds %d files, more than the limit of %d. Remove files from the workspace before running commands.',
                count($stored),
                $this->maxFiles,
            ));
        }

        $manifest = $this->manifests[$sandbox] ?? [];
        $write = [];
        $warnings = [];

        foreach ($stored as $path => $attributes) {
            $signature = $attributes['signature'];
            $known = $manifest[$path] ?? null;

            if ($known !== null && $known['disk'] === $signature) {
                continue;
            }

            if ($known !== null && $known['disk'] === null && $known['sandbox']->size === $attributes['size']) {
                $manifest[$path]['disk'] = $signature;

                continue;
            }

            if ($attributes['size'] > $this->maxFileSize) {
                $warnings[] = $this->tooLarge($path, $attributes['size'], 'copied into the sandbox');

                continue;
            }

            $write[$path] = $signature;
        }

        $delete = [];

        foreach ($manifest as $path => $known) {
            if ($known['stored'] && ! isset($stored[$path])) {
                $delete[] = $path;
            }
        }

        $written = $this->writeToSandbox($sandbox, array_keys($write));

        if ($delete !== []) {
            $sandbox->deleteFiles($delete);

            foreach ($delete as $path) {
                unset($manifest[$path]);
            }
        }

        if ($written !== []) {
            $current = $sandbox->listFiles();

            foreach ($written as $path) {
                if (isset($current[$path])) {
                    $manifest[$path] = ['sandbox' => $current[$path], 'disk' => $write[$path], 'stored' => true];
                }
            }
        }

        $this->manifests[$sandbox] = $manifest;

        return new SyncReport($written, $delete, $this->limited($warnings));
    }

    /**
     * Save what a command changed in the sandbox's workspace directory to the disk.
     *
     * Files that are new or changed since the last copy are written to the
     * disk, and files that were removed in the sandbox are removed from the
     * disk. When a file changed in both places, the sandbox's version wins.
     *
     * @throws SandboxException
     */
    public function copyBackFrom(Sandbox $sandbox): SyncReport
    {
        $manifest = $this->manifests[$sandbox] ?? [];
        $current = $sandbox->listFiles();

        if (count($current) > $this->maxFiles) {
            return new SyncReport(warnings: [sprintf(
                'The workspace directory holds %d files, more than the limit of %d, so no file changes were saved. Remove files and run a command again to save.',
                count($current),
                $this->maxFiles,
            )]);
        }

        $changed = [];
        $warnings = [];

        foreach ($current as $path => $file) {
            $known = $manifest[$path] ?? null;

            if ($known !== null && $known['sandbox']->fingerprint === $file->fingerprint) {
                continue;
            }

            try {
                WorkspacePath::file($path);
            } catch (WorkspacePathException) {
                $warnings[] = 'A file whose name contains unsupported characters was not saved.';

                continue;
            }

            if ($file->size > $this->maxFileSize) {
                $warnings[] = $this->tooLarge($path, $file->size, 'saved');
                $manifest[$path] = ['sandbox' => $file, 'disk' => $known['disk'] ?? null, 'stored' => $known['stored'] ?? false];

                continue;
            }

            $changed[$path] = $file;
        }

        $written = [];

        foreach ($this->batches($changed) as $batch) {
            foreach ($sandbox->readFiles($batch) as $path => $contents) {
                if (! isset($changed[$path])) {
                    continue;
                }

                if (! $this->disk->put($path, $contents)) {
                    $warnings[] = "[{$path}] could not be saved to the workspace.";

                    continue;
                }

                $manifest[$path] = ['sandbox' => $changed[$path], 'disk' => null, 'stored' => true];
                $written[] = $path;
            }
        }

        $deleted = [];

        foreach ($manifest as $path => $known) {
            if (isset($current[$path])) {
                continue;
            }

            if ($known['stored']) {
                $this->disk->delete($path);
                $deleted[] = $path;
            }

            unset($manifest[$path]);
        }

        $this->manifests[$sandbox] = $manifest;

        return new SyncReport($written, $deleted, $this->limited($warnings));
    }

    /**
     * @param  list<string>  $paths
     * @return list<string> The paths that were written.
     */
    private function writeToSandbox(Sandbox $sandbox, array $paths): array
    {
        $written = [];
        $batch = [];
        $bytes = 0;

        foreach ($paths as $path) {
            $contents = $this->disk->get($path);

            if ($contents === null) {
                continue;
            }

            if ($batch !== [] && $bytes + strlen($contents) > self::BATCH_BYTES) {
                $sandbox->writeFiles($batch);
                $batch = [];
                $bytes = 0;
            }

            $batch[$path] = $contents;
            $bytes += strlen($contents);
            $written[] = $path;
        }

        if ($batch !== []) {
            $sandbox->writeFiles($batch);
        }

        return $written;
    }

    /**
     * Group files so that no group holds more than the batch size, where possible.
     *
     * @param  array<string, SandboxFile>  $files
     * @return list<list<string>>
     */
    private function batches(array $files): array
    {
        $batches = [];
        $batch = [];
        $bytes = 0;

        foreach ($files as $path => $file) {
            if ($batch !== [] && $bytes + $file->size > self::BATCH_BYTES) {
                $batches[] = $batch;
                $batch = [];
                $bytes = 0;
            }

            $batch[] = $path;
            $bytes += $file->size;
        }

        if ($batch !== []) {
            $batches[] = $batch;
        }

        return $batches;
    }

    private function tooLarge(string $path, int $size, string $action): string
    {
        return "[{$path}] is {$size} bytes, larger than the {$this->maxFileSize} byte workspace file limit, and was not {$action}.";
    }

    /**
     * @param  list<string>  $warnings
     * @return list<string>
     */
    private function limited(array $warnings): array
    {
        $warnings = array_values(array_unique($warnings));

        if (count($warnings) <= self::MAX_WARNINGS) {
            return $warnings;
        }

        $extra = count($warnings) - self::MAX_WARNINGS;

        return [...array_slice($warnings, 0, self::MAX_WARNINGS), "{$extra} more files were skipped."];
    }
}
