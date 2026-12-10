<?php

declare(strict_types=1);

namespace RefinePhp\LaravelAiSandbox\Drivers\AgentCore;

use Aws\BedrockAgentCore\BedrockAgentCoreClient;
use Illuminate\Support\Str;
use RefinePhp\LaravelAiSandbox\Contracts\Sandbox;
use RefinePhp\LaravelAiSandbox\Data\CommandResult;
use RefinePhp\LaravelAiSandbox\Data\SessionKey;
use RefinePhp\LaravelAiSandbox\Exceptions\SandboxException;
use RefinePhp\LaravelAiSandbox\Exceptions\SandboxUnavailableException;
use RefinePhp\LaravelAiSandbox\Support\OutputBuffer;
use RefinePhp\LaravelAiSandbox\Support\Shell;
use RuntimeException;
use Throwable;

/**
 * One Amazon Bedrock AgentCore Code Interpreter session.
 *
 * The session is started on first use. Commands run through the service's
 * `executeCommand` tool and files move through its `writeFiles`, `readFiles`
 * and `removeFiles` tools, all inside a directory of the session's own
 * filesystem. Nothing on this host is executed or shared.
 */
final class AgentCoreSandbox implements Sandbox
{
    /**
     * Seconds allowed for copying files and other housekeeping calls.
     */
    private const CONTROL_TIMEOUT = 120;

    /**
     * Seconds a command may overrun its limit before the whole session is stopped.
     */
    private const GRACE = 15;

    private ?string $sessionId = null;

    private bool $stopped = false;

    public function __construct(
        private readonly BedrockAgentCoreClient $client,
        private readonly AgentCoreOptions $options,
        private readonly SessionKey $key,
        private readonly int $outputLimit,
    ) {}

    public function __destruct()
    {
        try {
            $this->stop();
        } catch (Throwable) {
            // A destructor must not throw; the session ends by itself at its timeout.
        }
    }

    public function run(string $command, int $timeout): CommandResult
    {
        $script = $this->inWorkspace(Shell::timed($command, $timeout, $this->options->shell));
        $started = hrtime(true);

        try {
            $result = $this->invoke('executeCommand', ['command' => $script], $timeout + self::GRACE);
        } catch (SandboxException $exception) {
            $durationMs = self::elapsedMs($started);

            if ($durationMs < $timeout * 1000) {
                throw $exception;
            }

            // The call outlived the command's limit, so the command ignored it.
            // Stopping the session is the only way left to be sure it is dead.
            $this->stop();

            return new CommandResult(
                exitCode: CommandResult::TIMEOUT_EXIT_CODE,
                durationMs: $durationMs,
                timedOut: true,
            );
        }

        $durationMs = self::elapsedMs($started);
        $structured = $result['structured'];

        $stdout = OutputBuffer::cap(self::text($structured['stdout'] ?? null) ?? implode("\n", $result['texts']), $this->outputLimit);
        $stderr = OutputBuffer::cap(self::text($structured['stderr'] ?? null) ?? '', $this->outputLimit);

        $exitCode = isset($structured['exitCode']) && is_numeric($structured['exitCode'])
            ? (int) $structured['exitCode']
            : ($result['isError'] ? 1 : 0);

        $timedOut = Shell::timedOut($exitCode, $durationMs, $timeout);

        return new CommandResult(
            stdout: $stdout->toString(),
            stderr: $stderr->toString(),
            exitCode: $timedOut ? CommandResult::TIMEOUT_EXIT_CODE : $exitCode,
            durationMs: $durationMs,
            truncated: $stdout->truncated() || $stderr->truncated(),
            timedOut: $timedOut,
        );
    }

    public function writeFiles(array $files): void
    {
        if ($files === []) {
            return;
        }

        $content = [];

        foreach ($files as $path => $contents) {
            // Text is sent as text; anything that is not clean UTF-8 goes as bytes.
            $content[] = mb_check_encoding($contents, 'UTF-8') && ! str_contains($contents, "\0")
                ? ['path' => $this->remotePath((string) $path), 'text' => $contents]
                : ['path' => $this->remotePath((string) $path), 'blob' => $contents];
        }

        $result = $this->invoke('writeFiles', ['content' => $content], self::CONTROL_TIMEOUT);

        if ($result['isError']) {
            throw new SandboxException('Files could not be copied into the sandbox.', previous: new RuntimeException(
                'writeFiles reported an error: '.substr(implode("\n", $result['texts']), 0, 2000),
            ));
        }
    }

    public function readFiles(array $paths): array
    {
        if ($paths === []) {
            return [];
        }

        $files = $this->readBatch($paths);

        if ($files !== null) {
            return $files;
        }

        // The batch failed or could not be matched to the request, which is
        // what happens when one file vanished. Reading one at a time skips it.
        $files = [];

        foreach ($paths as $path) {
            $files += $this->readBatch([$path]) ?? [];
        }

        return $files;
    }

    public function listFiles(): array
    {
        $result = $this->invoke('executeCommand', ['command' => $this->inWorkspace(Shell::listing())], self::CONTROL_TIMEOUT);

        $exitCode = $result['structured']['exitCode'] ?? ($result['isError'] ? 1 : 0);

        if ($exitCode !== 0) {
            throw new SandboxException('The files in the sandbox could not be listed.');
        }

        return Shell::parseListing(self::text($result['structured']['stdout'] ?? null) ?? implode("\n", $result['texts']));
    }

    public function deleteFiles(array $paths): void
    {
        if ($paths === []) {
            return;
        }

        $this->invoke('removeFiles', ['paths' => array_map($this->remotePath(...), $paths)], self::CONTROL_TIMEOUT);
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
        $sessionId = $this->sessionId;

        $this->stopped = true;
        $this->sessionId = null;

        if ($sessionId === null) {
            return;
        }

        try {
            $this->client->stopCodeInterpreterSession([
                'codeInterpreterIdentifier' => $this->options->interpreter,
                'sessionId' => $sessionId,
            ]);
        } catch (Throwable) {
            // The session ends by itself when its timeout passes.
        }
    }

    /**
     * The service's identifier for the running session, or null before the first use.
     */
    public function sessionId(): ?string
    {
        return $this->sessionId;
    }

    /**
     * Read several files in one call.
     *
     * @param  list<string>  $paths
     * @return array<string, string>|null Null when the response could not be matched to the request.
     */
    private function readBatch(array $paths): ?array
    {
        $result = $this->invoke('readFiles', ['paths' => array_map($this->remotePath(...), $paths)], self::CONTROL_TIMEOUT);

        if ($result['isError']) {
            return count($paths) === 1 ? [] : null;
        }

        $files = [];
        $unmatched = [];

        foreach ($result['files'] as $file) {
            $path = $file['uri'] === null ? null : $this->matchPath($file['uri'], $paths);

            if ($path === null) {
                $unmatched[] = $file['contents'];

                continue;
            }

            $files[$path] = $file['contents'];
        }

        if ($unmatched === []) {
            return $files;
        }

        // Without usable locations, contents can only be matched by position.
        if ($files === [] && count($unmatched) === count($paths)) {
            return array_combine($paths, $unmatched);
        }

        return count($paths) === 1 ? [] : null;
    }

    /**
     * Find which requested path a returned file location refers to.
     *
     * @param  list<string>  $paths
     */
    private function matchPath(string $uri, array $paths): ?string
    {
        $location = '/'.ltrim(rawurldecode((string) preg_replace('/\Afile:\/\//', '', $uri)), '/');
        $match = null;

        foreach ($paths as $path) {
            if (str_ends_with($location, '/'.$this->remotePath($path)) && strlen($path) > strlen($match ?? '')) {
                $match = $path;
            }
        }

        return $match;
    }

    /**
     * Call one of the code interpreter's tools and collect what it streams back.
     *
     * @param  'executeCommand'|'readFiles'|'removeFiles'|'writeFiles'  $tool
     * @param  array<string, mixed>  $arguments
     * @return array{isError: bool, structured: array<string, mixed>, texts: list<string>, files: list<array{uri: ?string, contents: string}>}
     *
     * @throws SandboxUnavailableException
     */
    private function invoke(string $tool, array $arguments, int $timeout): array
    {
        $sessionId = $this->session();

        $collected = ['isError' => false, 'structured' => [], 'texts' => [], 'files' => []];

        try {
            $response = $this->client->invokeCodeInterpreter([
                'codeInterpreterIdentifier' => $this->options->interpreter,
                'sessionId' => $sessionId,
                'name' => $tool,
                'arguments' => $arguments,
                '@http' => ['timeout' => $timeout, 'read_timeout' => $timeout],
            ]);

            foreach ($response['stream'] ?? [] as $event) {
                if (! is_array($event)) {
                    continue;
                }

                if (! isset($event['result']) || ! is_array($event['result'])) {
                    throw new RuntimeException('The code interpreter reported ['.implode(', ', array_keys($event)).'].');
                }

                $collected = self::collect($collected, $event['result']);
            }
        } catch (Throwable $exception) {
            $this->stopIfSessionEnded();

            throw new SandboxUnavailableException('The sandbox could not complete the request.', previous: $exception);
        }

        return $collected;
    }

    /**
     * @param  array{isError: bool, structured: array<string, mixed>, texts: list<string>, files: list<array{uri: ?string, contents: string}>}  $collected
     * @param  array<array-key, mixed>  $result
     * @return array{isError: bool, structured: array<string, mixed>, texts: list<string>, files: list<array{uri: ?string, contents: string}>}
     */
    private static function collect(array $collected, array $result): array
    {
        $collected['isError'] = $collected['isError'] || (bool) ($result['isError'] ?? false);

        if (isset($result['structuredContent']) && is_array($result['structuredContent'])) {
            /** @var array<string, mixed> $structured */
            $structured = $result['structuredContent'];
            $collected['structured'] = [...$collected['structured'], ...$structured];
        }

        foreach (is_array($result['content'] ?? null) ? $result['content'] : [] as $block) {
            if (! is_array($block)) {
                continue;
            }

            $resource = is_array($block['resource'] ?? null) ? $block['resource'] : null;

            if ($resource !== null) {
                $contents = self::text($resource['text'] ?? null) ?? self::text($resource['blob'] ?? null);

                if ($contents !== null) {
                    $collected['files'][] = ['uri' => self::text($resource['uri'] ?? null), 'contents' => $contents];
                }

                continue;
            }

            $text = self::text($block['text'] ?? null);

            if ($text !== null) {
                $collected['texts'][] = $text;
            }
        }

        return $collected;
    }

    /**
     * The running session's identifier, starting a session if needed.
     *
     * @throws SandboxUnavailableException
     */
    private function session(): string
    {
        if ($this->stopped) {
            throw new SandboxUnavailableException('The sandbox has been stopped.');
        }

        if ($this->sessionId !== null) {
            return $this->sessionId;
        }

        try {
            $response = $this->client->startCodeInterpreterSession([
                'codeInterpreterIdentifier' => $this->options->interpreter,
                'name' => 'ai-sandbox-'.substr($this->key->segment, 0, 64),
                'sessionTimeoutSeconds' => $this->options->sessionTimeout,
                'clientToken' => (string) Str::uuid(),
            ]);
        } catch (Throwable $exception) {
            throw new SandboxUnavailableException('The sandbox session could not be started.', previous: $exception);
        }

        $sessionId = $response['sessionId'] ?? null;

        if (! is_string($sessionId) || $sessionId === '') {
            throw new SandboxUnavailableException('The sandbox session could not be started.');
        }

        $this->sessionId = $sessionId;

        $created = $this->invoke('executeCommand', ['command' => 'mkdir -p '.Shell::quote($this->options->workspacePath)], self::CONTROL_TIMEOUT);

        if (($created['structured']['exitCode'] ?? ($created['isError'] ? 1 : 0)) !== 0) {
            $this->stop();

            throw new SandboxUnavailableException('The sandbox workspace directory could not be created.');
        }

        return $sessionId;
    }

    /**
     * After a failed call, find out whether the session is still usable, so a
     * session that expired is replaced on the next run instead of failing forever.
     */
    private function stopIfSessionEnded(): void
    {
        if ($this->sessionId === null) {
            return;
        }

        try {
            $session = $this->client->getCodeInterpreterSession([
                'codeInterpreterIdentifier' => $this->options->interpreter,
                'sessionId' => $this->sessionId,
            ]);

            $ready = ($session['status'] ?? null) === 'READY';
        } catch (Throwable) {
            $ready = false;
        }

        if (! $ready) {
            $this->stop();
        }
    }

    private function inWorkspace(string $script): string
    {
        return 'cd '.Shell::quote($this->options->workspacePath).' && '.$script;
    }

    private function remotePath(string $path): string
    {
        return $this->options->workspacePath.'/'.$path;
    }

    private static function text(mixed $value): ?string
    {
        if (is_string($value)) {
            return $value;
        }

        return is_object($value) && method_exists($value, '__toString') ? (string) $value : null;
    }

    private static function elapsedMs(int $started): int
    {
        return (int) ((hrtime(true) - $started) / 1_000_000);
    }
}
