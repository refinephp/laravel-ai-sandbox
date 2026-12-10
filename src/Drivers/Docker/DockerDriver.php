<?php

declare(strict_types=1);

namespace RefinePhp\LaravelAiSandbox\Drivers\Docker;

use RefinePhp\LaravelAiSandbox\Contracts\Sandbox;
use RefinePhp\LaravelAiSandbox\Contracts\SandboxDriver;
use RefinePhp\LaravelAiSandbox\Data\SessionKey;

/**
 * Runs each session in its own locked-down Docker container on this host's
 * Docker daemon.
 */
final readonly class DockerDriver implements SandboxDriver
{
    public function __construct(
        private DockerOptions $options,
        private int $outputLimit,
    ) {}

    public function start(SessionKey $key): Sandbox
    {
        return new DockerSandbox($this->options, $key, $this->outputLimit);
    }
}
