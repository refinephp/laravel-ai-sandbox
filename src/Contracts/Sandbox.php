<?php

declare(strict_types=1);

namespace RefinePhp\LaravelAiSandbox\Contracts;

use RefinePhp\LaravelAiSandbox\Data\CommandResult;
use RefinePhp\LaravelAiSandbox\Data\SandboxFile;
use RefinePhp\LaravelAiSandbox\Exceptions\SandboxException;

/**
 * One running sandbox: an isolated place to run shell commands, with a
 * workspace directory the commands start in.
 *
 * File paths are always relative to the workspace directory and have already
 * been normalised by the caller. Implementations enforce the time, memory and
 * output limits themselves; none of them is left to the command.
 */
interface Sandbox
{
    /**
     * Run a shell command with the workspace directory as its working directory.
     *
     * A command that exits non-zero or runs out of time is a normal result, not
     * an exception. An exception means the sandbox itself could not do the work.
     *
     * @param  int  $timeout  Seconds the command may run before it is killed.
     *
     * @throws SandboxException
     */
    public function run(string $command, int $timeout): CommandResult;

    /**
     * Create or replace files in the workspace directory.
     *
     * @param  array<string, string>  $files  Contents keyed by relative path.
     *
     * @throws SandboxException
     */
    public function writeFiles(array $files): void;

    /**
     * Read files from the workspace directory.
     *
     * A path that no longer exists is left out of the result.
     *
     * @param  list<string>  $paths
     * @return array<string, string> Contents keyed by relative path.
     *
     * @throws SandboxException
     */
    public function readFiles(array $paths): array;

    /**
     * List every regular file in the workspace directory, recursively.
     *
     * Symbolic links, empty directories and special files are not listed.
     *
     * @return array<string, SandboxFile> Keyed by relative path.
     *
     * @throws SandboxException
     */
    public function listFiles(): array;

    /**
     * Remove files from the workspace directory. Missing files are ignored.
     *
     * @param  list<string>  $paths
     *
     * @throws SandboxException
     */
    public function deleteFiles(array $paths): void;

    /**
     * The workspace directory as commands inside the sandbox see it.
     */
    public function workspacePath(): string;

    /**
     * Whether the sandbox can still run commands.
     *
     * A sandbox that had to be destroyed, for example to stop a command that
     * ignored its time limit, reports false and is replaced on the next run.
     */
    public function isRunning(): bool;

    /**
     * Destroy the sandbox and everything in it. Safe to call more than once.
     */
    public function stop(): void;
}
