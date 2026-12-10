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
final class DockerDriver implements SandboxDriver
{
    /**
     * The options with the docker binary resolved to a path, once it has been.
     */
    private ?DockerOptions $resolved = null;

    public function __construct(
        private readonly DockerOptions $options,
        private readonly int $outputLimit,
        private readonly DockerBinary $binary = new DockerBinary,
    ) {}

    public function start(SessionKey $key): Sandbox
    {
        $this->resolved ??= $this->options->withBinary($this->binary->resolve($this->options->binary));

        return new DockerSandbox($this->resolved, $key, $this->outputLimit);
    }
}
