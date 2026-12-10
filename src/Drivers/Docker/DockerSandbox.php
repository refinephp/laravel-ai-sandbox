<?php

declare(strict_types=1);

namespace RefinePhp\LaravelAiSandbox\Drivers\Docker;

use RefinePhp\LaravelAiSandbox\Contracts\Sandbox;
use RefinePhp\LaravelAiSandbox\Data\CommandResult;
use RefinePhp\LaravelAiSandbox\Data\SessionKey;
use RefinePhp\LaravelAiSandbox\Exceptions\SandboxException;
use RefinePhp\LaravelAiSandbox\Exceptions\SandboxUnavailableException;
use RefinePhp\LaravelAiSandbox\Support\OutputBuffer;
use RefinePhp\LaravelAiSandbox\Support\Shell;
use RefinePhp\LaravelAiSandbox\Support\Tar;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * One Docker container that lives for as long as this object is in use.
 *
 * The container is started on first use and idles until it is stopped or its
 * maximum lifetime passes. Commands run through `docker exec`, and files move
 * in and out as tar streams over the same channel, so nothing from the host is
 * ever mounted into the container.
 */
final class DockerSandbox implements Sandbox
{
    /**
     * Seconds allowed for copying files and other housekeeping calls.
     */
    private const CONTROL_TIMEOUT = 60;

    /**
     * Seconds a command may overrun its limit before the whole container is destroyed.
     */
    private const GRACE = 5;

    private ?string $container = null;

    private bool $stopped = false;

    public function __construct(
        private readonly DockerOptions $options,
        private readonly SessionKey $key,
        private readonly int $outputLimit,
    ) {}

    public function __destruct()
    {
        try {
            $this->stop();
        } catch (Throwable) {
            // A destructor must not throw; the container removes itself when its lifetime ends.
        }
    }

    public function run(string $command, int $timeout): CommandResult
    {
        $script = Shell::timed($command, $timeout, $this->options->shell);

        $execution = $this->exec(['sh', '-c', $script], null, $timeout + self::GRACE, $this->outputLimit);

        if ($execution['timedOut']) {
            $this->stop();

            return new CommandResult(
                stdout: $execution['stdout']->toString(),
                stderr: $execution['stderr']->toString(),
                exitCode: CommandResult::TIMEOUT_EXIT_CODE,
                durationMs: $execution['durationMs'],
                truncated: $execution['stdout']->truncated() || $execution['stderr']->truncated(),
                timedOut: true,
            );
        }

        $timedOut = Shell::timedOut($execution['exitCode'], $execution['durationMs'], $timeout);

        return new CommandResult(
            stdout: $execution['stdout']->toString(),
            stderr: $execution['stderr']->toString(),
            exitCode: $timedOut ? CommandResult::TIMEOUT_EXIT_CODE : $execution['exitCode'],
            durationMs: $execution['durationMs'],
            truncated: $execution['stdout']->truncated() || $execution['stderr']->truncated(),
            timedOut: $timedOut,
        );
    }

    public function writeFiles(array $files): void
    {
        if ($files === []) {
            return;
        }

        $this->control(['tar', '-xf', '-'], Tar::write($files), 'Files could not be copied into the sandbox.');
    }

    public function readFiles(array $paths): array
    {
        $files = [];
        $names = array_map(static fn (string $path): string => './'.$path, $paths);

        foreach (Shell::chunk($names) as $chunk) {
            // tar exits non-zero when a file vanished after it was listed, but
            // still archives the rest, so the exit code is not treated as fatal.
            $execution = $this->exec(['tar', '-cf', '-', ...$chunk], null, self::CONTROL_TIMEOUT, null);

            if ($execution['timedOut']) {
                throw new SandboxException('Files could not be copied out of the sandbox in time.');
            }

            $files += Tar::read($execution['stdout']->toString());
        }

        $files = array_intersect_key($files, array_flip($paths));

        // tar stores a second hard link to a file as a link, without contents.
        // Anything the archive did not carry is read directly, if it is still
        // a regular file.
        foreach (array_diff($paths, array_keys($files)) as $path) {
            $execution = $this->exec(
                ['sh', '-c', '[ -f "$1" ] && [ ! -L "$1" ] && cat -- "$1"', 'sh', './'.$path],
                null,
                self::CONTROL_TIMEOUT,
                null,
            );

            if (! $execution['timedOut'] && $execution['exitCode'] === 0) {
                $files[$path] = $execution['stdout']->toString();
            }
        }

        return $files;
    }

    public function listFiles(): array
    {
        return Shell::parseListing(
            $this->control(['sh', '-c', Shell::listing()], null, 'The files in the sandbox could not be listed.'),
        );
    }

    public function deleteFiles(array $paths): void
    {
        foreach (Shell::remove($paths) as $script) {
            $this->control(['sh', '-c', $script], null, 'Files could not be removed from the sandbox.');
        }
    }

    public function workspacePath(): string
    {
        return $this->options->workspacePath;
    }

    public function isRunning(): bool
    {
        return ! $this->stopped;
    }

    public function stop(): void
    {
        $container = $this->container;

        $this->stopped = true;
        $this->container = null;

        if ($container === null) {
            return;
        }

        try {
            $process = new Process([$this->options->binary, 'rm', '--force', $container]);
            $process->setTimeout(self::CONTROL_TIMEOUT);
            $process->disableOutput();
            $process->run();
        } catch (Throwable) {
            // The container was started with --rm and a bounded lifetime, so it cannot outlive that.
        }
    }

    /**
     * The name of the running container, or null before the first use.
     */
    public function containerName(): ?string
    {
        return $this->container;
    }

    /**
     * Run a housekeeping command that has to succeed, and return its output.
     *
     * @param  list<string>  $command
     *
     * @throws SandboxException
     */
    private function control(array $command, ?string $input, string $failure): string
    {
        $execution = $this->exec($command, $input, self::CONTROL_TIMEOUT, null);

        if ($execution['timedOut'] || $execution['exitCode'] !== 0) {
            throw new SandboxException($failure, previous: new RuntimeException(
                "docker exec exited with code {$execution['exitCode']}: ".substr($execution['stderr']->toString(), 0, 2000),
            ));
        }

        return $execution['stdout']->toString();
    }

    /**
     * Run a command inside the container.
     *
     * @param  list<string>  $command
     * @param  int|null  $outputLimit  Bytes kept per stream; null keeps all of stdout.
     * @return array{exitCode: int, stdout: OutputBuffer, stderr: OutputBuffer, durationMs: int, timedOut: bool}
     *
     * @throws SandboxUnavailableException
     */
    private function exec(array $command, ?string $input, int $timeout, ?int $outputLimit): array
    {
        $container = $this->container();

        $stdout = new OutputBuffer($outputLimit ?? PHP_INT_MAX);
        $stderr = new OutputBuffer($outputLimit ?? 64 * 1024);

        $process = new Process([
            $this->options->binary, 'exec',
            ...($input === null ? [] : ['--interactive']),
            '--workdir', $this->options->workspacePath,
            $container,
            ...$command,
        ]);

        $process->setTimeout($timeout);
        $process->setInput($input);
        $process->disableOutput();

        $started = hrtime(true);
        $timedOut = false;

        try {
            $process->run(static function (string $type, string $chunk) use ($stdout, $stderr): void {
                $type === Process::OUT ? $stdout->append($chunk) : $stderr->append($chunk);
            });
        } catch (ProcessTimedOutException) {
            $timedOut = true;
        } catch (Throwable $exception) {
            throw new SandboxUnavailableException('The Docker sandbox could not be reached.', previous: $exception);
        }

        if (! $timedOut && $process->getExitCode() !== 0 && $this->containerIsGone($stderr->toString())) {
            $this->stop();

            throw new SandboxUnavailableException('The sandbox stopped unexpectedly, most likely because it ran out of memory or reached its maximum lifetime.');
        }

        return [
            'exitCode' => $process->getExitCode() ?? -1,
            'stdout' => $stdout,
            'stderr' => $stderr,
            'durationMs' => (int) ((hrtime(true) - $started) / 1_000_000),
            'timedOut' => $timedOut,
        ];
    }

    /**
     * The running container's name, starting the container if needed.
     *
     * @throws SandboxUnavailableException
     */
    private function container(): string
    {
        if ($this->stopped) {
            throw new SandboxUnavailableException('The sandbox has been stopped.');
        }

        if ($this->container !== null) {
            return $this->container;
        }

        $name = 'ai-sandbox-'.substr($this->key->segment, 0, 32).'-'.bin2hex(random_bytes(6));

        $process = new Process($this->options->runCommand($name));
        $process->setTimeout($this->options->startTimeout);

        try {
            $process->run();
        } catch (Throwable $exception) {
            $this->remove($name);

            throw new SandboxUnavailableException('The Docker sandbox could not be started in time.', previous: $exception);
        }

        if (! $process->isSuccessful()) {
            $failure = new RuntimeException(
                "docker run exited with code {$process->getExitCode()}: ".substr($process->getErrorOutput(), 0, 2000),
            );

            // 127 is the shell's "command not found" (macOS's sh answers 126
            // for a missing path). The daemon uses the same codes when the
            // image cannot run `sleep`, but then it says so itself.
            if (in_array($process->getExitCode(), [126, 127], true) && ! str_contains($process->getErrorOutput(), 'Error response from daemon')) {
                throw DockerBinary::notFound($this->options->binary, $failure);
            }

            throw new SandboxUnavailableException('The Docker sandbox could not be started.', previous: $failure);
        }

        return $this->container = $name;
    }

    /**
     * Whether a failed exec failed because the container no longer exists.
     *
     * The daemon's wording is only a hint, since a command could print the
     * same text, so the container's real state is checked before concluding.
     */
    private function containerIsGone(string $stderr): bool
    {
        if ($this->container === null) {
            return true;
        }

        if (! str_contains($stderr, 'No such container') && ! str_contains($stderr, 'is not running') && ! str_contains($stderr, 'Error response from daemon')) {
            return false;
        }

        try {
            $process = new Process([$this->options->binary, 'inspect', '--format', '{{.State.Running}}', $this->container]);
            $process->setTimeout(self::CONTROL_TIMEOUT);
            $process->run();

            return trim($process->getOutput()) !== 'true';
        } catch (Throwable) {
            return true;
        }
    }

    private function remove(string $name): void
    {
        try {
            $process = new Process([$this->options->binary, 'rm', '--force', $name]);
            $process->setTimeout(self::CONTROL_TIMEOUT);
            $process->disableOutput();
            $process->run();
        } catch (Throwable) {
            // Best effort.
        }
    }
}
