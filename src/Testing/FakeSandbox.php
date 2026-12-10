<?php

declare(strict_types=1);

namespace RefinePhp\LaravelAiSandbox\Testing;

use RefinePhp\LaravelAiSandbox\Contracts\Sandbox;
use RefinePhp\LaravelAiSandbox\Data\CommandResult;
use RefinePhp\LaravelAiSandbox\Data\SandboxFile;
use RefinePhp\LaravelAiSandbox\Data\SessionKey;
use RefinePhp\LaravelAiSandbox\Workspace\WorkspacePath;

/**
 * An in-memory sandbox. Commands are answered by the fake driver's script and
 * the workspace directory is an array, so nothing is executed anywhere.
 */
final class FakeSandbox implements Sandbox
{
    /** @var array<string, string> */
    private array $files = [];

    private bool $running = true;

    public function __construct(
        private readonly FakeSandboxDriver $driver,
        private readonly SessionKey $key,
    ) {}

    public function key(): SessionKey
    {
        return $this->key;
    }

    public function run(string $command, int $timeout): CommandResult
    {
        return $this->driver->resolve($this, $command, $timeout);
    }

    /**
     * Put a file in the workspace directory, as a command would.
     */
    public function put(string $path, string $contents): static
    {
        $this->files[WorkspacePath::file($path)] = $contents;

        return $this;
    }

    /**
     * Remove a file from the workspace directory, as a command would.
     */
    public function delete(string $path): static
    {
        unset($this->files[WorkspacePath::file($path)]);

        return $this;
    }

    public function get(string $path): ?string
    {
        return $this->files[WorkspacePath::file($path)] ?? null;
    }

    public function has(string $path): bool
    {
        return isset($this->files[WorkspacePath::file($path)]);
    }

    /**
     * Every file in the workspace directory, keyed by relative path.
     *
     * @return array<string, string>
     */
    public function files(): array
    {
        return $this->files;
    }

    public function writeFiles(array $files): void
    {
        foreach ($files as $path => $contents) {
            $this->put($path, $contents);
        }
    }

    public function readFiles(array $paths): array
    {
        $contents = [];

        foreach ($paths as $path) {
            if (isset($this->files[$path])) {
                $contents[$path] = $this->files[$path];
            }
        }

        return $contents;
    }

    public function listFiles(): array
    {
        $files = [];

        foreach ($this->files as $path => $contents) {
            $files[$path] = new SandboxFile($path, strlen($contents), hash('sha256', $contents));
        }

        return $files;
    }

    public function deleteFiles(array $paths): void
    {
        foreach ($paths as $path) {
            unset($this->files[$path]);
        }
    }

    public function workspacePath(): string
    {
        return '/workspace';
    }

    public function isRunning(): bool
    {
        return $this->running;
    }

    /**
     * Simulate a sandbox that had to be destroyed while running a command.
     */
    public function crash(): static
    {
        $this->running = false;

        return $this;
    }

    public function stop(): void
    {
        $this->running = false;
        $this->files = [];
    }
}
