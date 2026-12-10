<?php

declare(strict_types=1);

namespace RefinePhp\LaravelAiSandbox\Tests\Fixtures;

use RefinePhp\LaravelAiSandbox\Contracts\Sandbox;
use RefinePhp\LaravelAiSandbox\Data\CommandResult;
use RefinePhp\LaravelAiSandbox\Testing\FakeSandbox;

/**
 * Wraps a fake sandbox and remembers which files were copied in, read back
 * and deleted, so tests can check that only the necessary copies were made.
 */
class RecordingSandbox implements Sandbox
{
    /** @var list<list<string>> */
    public array $writes = [];

    /** @var list<list<string>> */
    public array $reads = [];

    /** @var list<list<string>> */
    public array $deletes = [];

    public int $listings = 0;

    public function __construct(public readonly FakeSandbox $inner) {}

    public function run(string $command, int $timeout): CommandResult
    {
        return $this->inner->run($command, $timeout);
    }

    public function writeFiles(array $files): void
    {
        $this->writes[] = array_keys($files);
        $this->inner->writeFiles($files);
    }

    public function readFiles(array $paths): array
    {
        $this->reads[] = $paths;

        return $this->inner->readFiles($paths);
    }

    public function listFiles(): array
    {
        $this->listings++;

        return $this->inner->listFiles();
    }

    public function deleteFiles(array $paths): void
    {
        $this->deletes[] = $paths;
        $this->inner->deleteFiles($paths);
    }

    public function workspacePath(): string
    {
        return $this->inner->workspacePath();
    }

    public function isRunning(): bool
    {
        return $this->inner->isRunning();
    }

    public function stop(): void
    {
        $this->inner->stop();
    }
}
