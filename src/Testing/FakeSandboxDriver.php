<?php

declare(strict_types=1);

namespace RefinePhp\LaravelAiSandbox\Testing;

use Closure;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;
use RefinePhp\LaravelAiSandbox\Contracts\Sandbox;
use RefinePhp\LaravelAiSandbox\Contracts\SandboxDriver;
use RefinePhp\LaravelAiSandbox\Data\CommandResult;
use RefinePhp\LaravelAiSandbox\Data\SessionKey;
use RefinePhp\LaravelAiSandbox\Exceptions\SandboxException;
use Stringable;
use Throwable;

/**
 * A sandbox driver for tests: it runs nothing, answers commands from a script
 * and records what it was asked to run.
 *
 * A script maps command patterns (`*` is a wildcard) to results. A result can
 * be a `CommandResult`, a string (stdout of a successful command), an integer
 * (an exit code), a `Throwable` (thrown, as an infrastructure failure would
 * be), a closure, or a list of those to return one after another.
 */
final class FakeSandboxDriver implements SandboxDriver
{
    /** @var array<string, mixed> */
    private array $script = [];

    /** @var list<RecordedCommand> */
    private array $recorded = [];

    /** @var list<FakeSandbox> */
    private array $sandboxes = [];

    private bool $preventStrayCommands = false;

    /**
     * @param  array<array-key, mixed>  $script
     */
    public function __construct(array $script = [])
    {
        $this->script($script);
    }

    /**
     * Add results to the script. Earlier patterns win over later ones.
     *
     * @param  array<array-key, mixed>  $script
     */
    public function script(array $script): static
    {
        foreach ($script as $pattern => $result) {
            $this->script[is_int($pattern) ? '*' : $pattern] ??= $result;
        }

        return $this;
    }

    /**
     * Fail any command that the script does not answer.
     */
    public function preventStrayCommands(bool $prevent = true): static
    {
        $this->preventStrayCommands = $prevent;

        return $this;
    }

    public function start(SessionKey $key): Sandbox
    {
        return $this->sandboxes[] = new FakeSandbox($this, $key);
    }

    /**
     * Record a command and work out its scripted result.
     *
     * @internal
     */
    public function resolve(FakeSandbox $sandbox, string $command, int $timeout): CommandResult
    {
        $this->recorded[] = new RecordedCommand($command, $timeout, $sandbox->key());

        foreach ($this->script as $pattern => $result) {
            if (! Str::is($pattern, $command)) {
                continue;
            }

            if (is_array($result) && array_is_list($result)) {
                $result = count($result) > 1 ? array_shift($this->script[$pattern]) : ($result[0] ?? null);
            }

            return $this->toResult($result, $sandbox, $command, $timeout);
        }

        if ($this->preventStrayCommands) {
            throw new SandboxException("Attempted to run the command [{$command}] in a fake sandbox without a scripted result.");
        }

        return new CommandResult;
    }

    /**
     * Every command that was run, in order.
     *
     * @return list<RecordedCommand>
     */
    public function recorded(): array
    {
        return $this->recorded;
    }

    /**
     * Every sandbox this driver started, in order.
     *
     * @return list<FakeSandbox>
     */
    public function sandboxes(): array
    {
        return $this->sandboxes;
    }

    /**
     * Assert that a command was run.
     *
     * @param  string|Closure(RecordedCommand): bool  $command  A pattern (`*` is a wildcard) or a truth test.
     * @param  string|int|Stringable|null  $sessionKey  Only count commands run for this session.
     */
    public function assertRan(string|Closure $command, string|int|Stringable|null $sessionKey = null): static
    {
        Assert::assertNotEmpty(
            $this->matching($command, $sessionKey),
            is_string($command)
                ? "The expected command [{$command}] was not run in the sandbox."
                : 'No command run in the sandbox passed the truth test.',
        );

        return $this;
    }

    /**
     * Assert that a command was not run.
     *
     * @param  string|Closure(RecordedCommand): bool  $command
     */
    public function assertNotRan(string|Closure $command, string|int|Stringable|null $sessionKey = null): static
    {
        Assert::assertEmpty(
            $this->matching($command, $sessionKey),
            is_string($command)
                ? "The unexpected command [{$command}] was run in the sandbox."
                : 'A command run in the sandbox passed the truth test.',
        );

        return $this;
    }

    /**
     * Assert that a command was run an exact number of times.
     *
     * @param  string|Closure(RecordedCommand): bool  $command
     */
    public function assertRanTimes(string|Closure $command, int $times, string|int|Stringable|null $sessionKey = null): static
    {
        $count = count($this->matching($command, $sessionKey));

        Assert::assertSame(
            $times,
            $count,
            is_string($command)
                ? "The command [{$command}] was run {$count} times instead of {$times} times."
                : "{$count} commands passed the truth test instead of {$times}.",
        );

        return $this;
    }

    /**
     * Assert that no command was run at all.
     */
    public function assertNothingRan(): static
    {
        $commands = implode(', ', array_map(fn (RecordedCommand $recorded): string => "[{$recorded->command}]", $this->recorded));

        Assert::assertEmpty($this->recorded, "Commands were run in the sandbox unexpectedly: {$commands}.");

        return $this;
    }

    /**
     * Assert how many commands were run in total.
     */
    public function assertRanCount(int $count): static
    {
        Assert::assertCount($count, $this->recorded, 'The number of commands run in the sandbox did not match.');

        return $this;
    }

    /**
     * @param  string|Closure(RecordedCommand): bool  $command
     * @return list<RecordedCommand>
     */
    private function matching(string|Closure $command, string|int|Stringable|null $sessionKey): array
    {
        return array_values(array_filter($this->recorded, function (RecordedCommand $recorded) use ($command, $sessionKey): bool {
            if ($sessionKey !== null && $recorded->sessionKey->value !== (string) $sessionKey) {
                return false;
            }

            return is_string($command)
                ? Str::is($command, $recorded->command)
                : (bool) $command($recorded);
        }));
    }

    private function toResult(mixed $result, FakeSandbox $sandbox, string $command, int $timeout): CommandResult
    {
        if ($result instanceof Closure) {
            $result = $result($command, $sandbox, $timeout);
        }

        if ($result instanceof Throwable) {
            throw $result;
        }

        return match (true) {
            $result instanceof CommandResult => $result,
            is_int($result) => new CommandResult(exitCode: $result),
            is_string($result), $result instanceof Stringable => new CommandResult(stdout: (string) $result),
            default => new CommandResult,
        };
    }
}
