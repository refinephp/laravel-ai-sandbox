<?php

declare(strict_types=1);

namespace RefinePhp\LaravelAiSandbox;

use RefinePhp\LaravelAiSandbox\Contracts\MountsWorkspace;
use RefinePhp\LaravelAiSandbox\Contracts\Sandbox;
use RefinePhp\LaravelAiSandbox\Contracts\SandboxDriver;
use RefinePhp\LaravelAiSandbox\Data\CommandResult;
use RefinePhp\LaravelAiSandbox\Data\SessionKey;
use RefinePhp\LaravelAiSandbox\Exceptions\SandboxException;
use RefinePhp\LaravelAiSandbox\Workspace\Workspace;
use Throwable;

/**
 * A session's sandbox together with its workspace.
 *
 * The sandbox is started the first time a command runs and is reused for the
 * rest of the PHP process. It is disposable: stopping it, or losing it, never
 * loses files, because the workspace is saved to its disk after every command.
 */
final class SandboxSession
{
    private ?Sandbox $sandbox = null;

    public function __construct(
        private readonly SandboxDriver $driver,
        private readonly Workspace $workspace,
        private readonly int $defaultTimeout,
        private readonly int $maxTimeout,
    ) {}

    public function key(): SessionKey
    {
        return $this->workspace->key();
    }

    public function workspace(): Workspace
    {
        return $this->workspace;
    }

    /**
     * The longest a command in this session may run, in seconds.
     */
    public function maxTimeout(): int
    {
        return $this->maxTimeout;
    }

    /**
     * The time limit applied to a command that does not ask for one, in seconds.
     */
    public function defaultTimeout(): int
    {
        return min($this->defaultTimeout, $this->maxTimeout);
    }

    /**
     * Run a shell command in the sandbox, with the workspace as its working directory.
     *
     * The workspace is copied into the sandbox first and the files the command
     * changed are saved afterwards. A command that fails or runs out of time is
     * returned as a result; an exception means the sandbox could not be used.
     *
     * @param  int|null  $timeout  Seconds, clamped to the configured maximum.
     *
     * @throws SandboxException
     */
    public function run(string $command, ?int $timeout = null): CommandResult
    {
        $timeout = max(1, min($timeout ?? $this->defaultTimeout(), $this->maxTimeout));

        $sandbox = $this->sandbox();
        $mounted = $sandbox instanceof MountsWorkspace;
        $notes = [];

        if (! $mounted) {
            $notes = $this->workspace->copyInto($sandbox)->warnings;
        }

        $result = $sandbox->run($command, $timeout);

        if (! $sandbox->isRunning()) {
            $this->sandbox = null;

            return $result->withNotes([
                ...$notes,
                'The sandbox was reset. Files this command created or changed were not saved; files saved by earlier commands are intact.',
            ]);
        }

        if (! $mounted) {
            try {
                $notes = [...$notes, ...$this->workspace->copyBackFrom($sandbox)->warnings];
            } catch (Throwable $exception) {
                self::report($exception);

                $notes[] = 'Files this command created or changed could not be saved to the workspace.';
            }
        }

        return $result->withNotes($notes);
    }

    /**
     * The running sandbox for this session, started if necessary.
     *
     * @throws SandboxException
     */
    public function sandbox(): Sandbox
    {
        if ($this->sandbox !== null && ! $this->sandbox->isRunning()) {
            $this->sandbox = null;
        }

        return $this->sandbox ??= $this->driver->start($this->key());
    }

    /**
     * Destroy the sandbox, if one is running. The workspace is kept.
     */
    public function stop(): void
    {
        $sandbox = $this->sandbox;
        $this->sandbox = null;

        try {
            $sandbox?->stop();
        } catch (Throwable $exception) {
            self::report($exception);
        }
    }

    private static function report(Throwable $exception): void
    {
        try {
            report($exception);
        } catch (Throwable) {
            // Reporting is best effort; it must never replace the original outcome.
        }
    }
}
