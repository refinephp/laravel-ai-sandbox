<?php

declare(strict_types=1);

namespace RefinePhp\LaravelAiSandbox\Drivers\Docker;

use RefinePhp\LaravelAiSandbox\Exceptions\SandboxConfigurationException;

/**
 * How Docker sandboxes are started. The defaults are the locked-down ones.
 */
final readonly class DockerOptions
{
    public function __construct(
        public string $image = 'alpine:3.24',
        public string $binary = 'docker',
        public string $network = 'none',
        public string $memory = '256m',
        public string $cpus = '1',
        public int $pidsLimit = 64,
        public string $user = '65534:65534',
        public string $workspacePath = '/workspace',
        public string $workspaceSize = '64m',
        public string $tmpSize = '16m',
        public string $shell = 'sh',
        public ?string $runtime = null,
        public int $startTimeout = 120,
        public int $maxLifetime = 3600,
    ) {
        if (preg_match('/\A\/[A-Za-z0-9._\/-]+\z/', $this->workspacePath) !== 1 || str_contains($this->workspacePath, '..')) {
            throw new SandboxConfigurationException('The Docker workspace path must be an absolute path made of letters, digits, dots, underscores and dashes.');
        }

        foreach (['image' => $this->image, 'binary' => $this->binary, 'network' => $this->network, 'user' => $this->user, 'shell' => $this->shell] as $name => $value) {
            if ($value === '' || str_starts_with($value, '-')) {
                throw new SandboxConfigurationException("The Docker [{$name}] option cannot be empty or start with a dash.");
            }
        }

        foreach (['memory' => $this->memory, 'workspace_size' => $this->workspaceSize, 'tmp_size' => $this->tmpSize] as $name => $value) {
            if (preg_match('/\A\d+[bkmg]?\z/i', $value) !== 1) {
                throw new SandboxConfigurationException("The Docker [{$name}] option must be a size such as 256m.");
            }
        }

        if (preg_match('/\A\d+(\.\d+)?\z/', $this->cpus) !== 1) {
            throw new SandboxConfigurationException('The Docker [cpus] option must be a number such as 1 or 0.5.');
        }

        if (preg_match('/\A[A-Za-z0-9_-]+\z/', $this->shell) !== 1) {
            throw new SandboxConfigurationException('The Docker [shell] option must be a program name such as sh or bash.');
        }

        if ($this->pidsLimit < 1 || $this->startTimeout < 1 || $this->maxLifetime < 1) {
            throw new SandboxConfigurationException('The Docker [pids_limit], [start_timeout] and [max_lifetime] options must be positive.');
        }
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public static function fromConfig(array $config): self
    {
        $defaults = new self;

        $string = static fn (string $key, string $default): string => isset($config[$key]) && is_scalar($config[$key]) && (string) $config[$key] !== ''
            ? (string) $config[$key]
            : $default;

        $integer = static fn (string $key, int $default): int => isset($config[$key]) && is_numeric($config[$key])
            ? (int) $config[$key]
            : $default;

        return new self(
            image: $string('image', $defaults->image),
            binary: $string('binary', $defaults->binary),
            network: $string('network', $defaults->network),
            memory: $string('memory', $defaults->memory),
            cpus: $string('cpus', $defaults->cpus),
            pidsLimit: $integer('pids_limit', $defaults->pidsLimit),
            user: $string('user', $defaults->user),
            workspacePath: $string('workspace_path', $defaults->workspacePath),
            workspaceSize: $string('workspace_size', $defaults->workspaceSize),
            tmpSize: $string('tmp_size', $defaults->tmpSize),
            shell: $string('shell', $defaults->shell),
            runtime: isset($config['runtime']) && is_string($config['runtime']) && $config['runtime'] !== '' ? $config['runtime'] : null,
            startTimeout: $integer('start_timeout', $defaults->startTimeout),
            maxLifetime: $integer('max_lifetime', $defaults->maxLifetime),
        );
    }

    /**
     * A copy of these options that runs the given docker binary.
     */
    public function withBinary(string $binary): self
    {
        return new self(
            image: $this->image,
            binary: $binary,
            network: $this->network,
            memory: $this->memory,
            cpus: $this->cpus,
            pidsLimit: $this->pidsLimit,
            user: $this->user,
            workspacePath: $this->workspacePath,
            workspaceSize: $this->workspaceSize,
            tmpSize: $this->tmpSize,
            shell: $this->shell,
            runtime: $this->runtime,
            startTimeout: $this->startTimeout,
            maxLifetime: $this->maxLifetime,
        );
    }

    /**
     * The `docker run` command line that starts a sandbox container.
     *
     * Nothing from the host is mounted and no host environment variable is
     * passed in. The container's only writable places are two in-memory
     * filesystems: the workspace directory and `/tmp`.
     *
     * @return list<string>
     */
    public function runCommand(string $name): array
    {
        return [
            $this->binary, 'run',
            '--detach',
            '--rm',
            '--init',
            '--name', $name,
            '--label', 'ai-sandbox=1',
            '--network', $this->network,
            '--read-only',
            '--tmpfs', "{$this->workspacePath}:rw,exec,nosuid,nodev,size={$this->workspaceSize},mode=1777",
            '--tmpfs', "/tmp:rw,noexec,nosuid,nodev,size={$this->tmpSize},mode=1777",
            '--cap-drop', 'ALL',
            '--security-opt', 'no-new-privileges',
            '--user', $this->user,
            '--memory', $this->memory,
            '--memory-swap', $this->memory,
            '--cpus', $this->cpus,
            '--pids-limit', (string) $this->pidsLimit,
            '--workdir', $this->workspacePath,
            '--env', 'HOME=/tmp',
            ...($this->runtime === null ? [] : ['--runtime', $this->runtime]),
            '--entrypoint', 'sleep',
            $this->image,
            (string) $this->maxLifetime,
        ];
    }
}
