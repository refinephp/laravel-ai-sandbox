<?php

declare(strict_types=1);

namespace RefinePhp\LaravelAiSandbox;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Filesystem\FilesystemAdapter;
use RefinePhp\LaravelAiSandbox\Contracts\SandboxDriver;
use RefinePhp\LaravelAiSandbox\Data\SessionKey;
use RefinePhp\LaravelAiSandbox\Drivers\AgentCore\AgentCoreDriver;
use RefinePhp\LaravelAiSandbox\Drivers\Docker\DockerDriver;
use RefinePhp\LaravelAiSandbox\Drivers\Docker\DockerOptions;
use RefinePhp\LaravelAiSandbox\Exceptions\InvalidSessionKeyException;
use RefinePhp\LaravelAiSandbox\Exceptions\SandboxConfigurationException;
use RefinePhp\LaravelAiSandbox\Testing\FakeSandboxDriver;
use RefinePhp\LaravelAiSandbox\Workspace\Workspace;
use RefinePhp\LaravelAiSandbox\Workspace\WorkspaceDisk;
use Stringable;

/**
 * Finds or starts the sandbox for a session key, and resolves sandbox drivers.
 */
final class SandboxManager
{
    /** @var array<string, SandboxDriver> */
    private array $drivers = [];

    /** @var array<string, Closure(Container, array<string, mixed>): SandboxDriver> */
    private array $creators = [];

    /** @var array<string, SandboxSession> */
    private array $sessions = [];

    private ?FakeSandboxDriver $fake = null;

    public function __construct(private readonly Container $container) {}

    /**
     * Get the session for a key such as a chat or conversation id.
     *
     * The same session, and so the same running sandbox, is returned for the
     * same key for the rest of the PHP process.
     *
     * @param  string|null  $driver  The driver to use instead of the default.
     *
     * @throws InvalidSessionKeyException
     * @throws SandboxConfigurationException
     */
    public function for(string|int|Stringable $sessionKey, ?string $driver = null): SandboxSession
    {
        $key = $this->key($sessionKey);
        $driver ??= $this->getDefaultDriver();

        return $this->sessions[$driver."\0".$key->segment] ??= new SandboxSession(
            driver: $this->driver($driver),
            workspace: $this->workspace($key),
            defaultTimeout: max(1, (int) $this->config('timeout.default', 30)),
            maxTimeout: max(1, (int) $this->config('timeout.max', 120)),
        );
    }

    /**
     * Get a session's workspace without touching a sandbox, for example to
     * store an uploaded file before the agent runs.
     *
     * @throws InvalidSessionKeyException
     * @throws SandboxConfigurationException
     */
    public function workspace(string|int|Stringable $sessionKey): Workspace
    {
        $key = $this->key($sessionKey);
        $name = $this->config('workspace.disk');

        $disk = $this->container->make(FilesystemFactory::class)->disk(is_string($name) && $name !== '' ? $name : null);

        if (! $disk instanceof FilesystemAdapter) {
            throw new SandboxConfigurationException('The sandbox workspace disk must be a Laravel filesystem disk.');
        }

        $prefix = trim((string) $this->config('workspace.prefix', 'ai-sandbox/workspaces'), '/');

        return new Workspace(
            key: $key,
            disk: new WorkspaceDisk($disk, ($prefix === '' ? '' : $prefix.'/').$key->segment),
            maxFileSize: max(1, (int) $this->config('workspace.max_file_size', 25 * 1024 * 1024)),
            maxFiles: max(1, (int) $this->config('workspace.max_files', 1000)),
        );
    }

    /**
     * Turn a caller's key into a validated session key.
     *
     * @throws InvalidSessionKeyException
     */
    public function key(string|int|Stringable $sessionKey): SessionKey
    {
        if ($sessionKey instanceof SessionKey) {
            return $sessionKey;
        }

        return $this->config('workspace.hash_keys', false)
            ? SessionKey::hashed($sessionKey)
            : SessionKey::strict($sessionKey);
    }

    /**
     * Resolve a sandbox driver by its configured name.
     *
     * @throws SandboxConfigurationException
     */
    public function driver(?string $name = null): SandboxDriver
    {
        if ($this->fake !== null) {
            return $this->fake;
        }

        $name ??= $this->getDefaultDriver();

        return $this->drivers[$name] ??= $this->resolve($name);
    }

    /**
     * Register a custom driver.
     *
     * The creator receives the container and the driver's configuration array.
     *
     * @param  Closure(Container, array<string, mixed>): SandboxDriver  $creator
     */
    public function extend(string $name, Closure $creator): static
    {
        $this->creators[$name] = $creator;

        unset($this->drivers[$name]);

        return $this;
    }

    /**
     * Replace every driver with a fake that runs nothing and records commands.
     *
     * @param  array<array-key, mixed>  $script  Results keyed by command pattern.
     */
    public function fake(array $script = []): FakeSandboxDriver
    {
        $this->stopAll();

        return $this->fake = new FakeSandboxDriver($script);
    }

    public function getDefaultDriver(): string
    {
        $name = $this->config('default', 'docker');

        if (! is_string($name) || $name === '') {
            throw new SandboxConfigurationException('The default sandbox driver is not configured.');
        }

        return $name;
    }

    /**
     * Stop every sandbox started in this process and forget the sessions.
     *
     * Workspaces are not affected. This runs automatically when a request or
     * queued job finishes.
     */
    public function stopAll(): void
    {
        $sessions = $this->sessions;
        $this->sessions = [];

        foreach ($sessions as $session) {
            $session->stop();
        }
    }

    /**
     * @throws SandboxConfigurationException
     */
    private function resolve(string $name): SandboxDriver
    {
        $config = $this->config("drivers.{$name}");

        if (! is_array($config)) {
            if (! isset($this->creators[$name])) {
                throw new SandboxConfigurationException("The sandbox driver [{$name}] is not configured.");
            }

            $config = [];
        }

        /** @var array<string, mixed> $config */
        $type = isset($config['driver']) && is_string($config['driver']) ? $config['driver'] : $name;
        $outputLimit = max(256, (int) $this->config('output_limit', 20_000));

        if (isset($this->creators[$type])) {
            return $this->creators[$type]($this->container, $config);
        }

        return match ($type) {
            'docker' => new DockerDriver(DockerOptions::fromConfig($config), $outputLimit),
            'agentcore' => AgentCoreDriver::fromConfig($this->container, $config, $outputLimit),
            default => throw new SandboxConfigurationException("The sandbox driver type [{$type}] is not supported."),
        };
    }

    private function config(string $key, mixed $default = null): mixed
    {
        return $this->container->make(Repository::class)->get("ai-sandbox.{$key}", $default);
    }
}
