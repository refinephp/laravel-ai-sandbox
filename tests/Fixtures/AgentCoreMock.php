<?php

declare(strict_types=1);

namespace RefinePhp\LaravelAiSandbox\Tests\Fixtures;

use Aws\BedrockAgentCore\BedrockAgentCoreClient;
use Aws\CommandInterface;
use Aws\Exception\AwsException;
use Aws\MockHandler;
use Aws\Result;
use Closure;
use Throwable;

/**
 * A real `BedrockAgentCoreClient` whose HTTP layer is replaced by a queue of
 * canned responses. Requests still pass through the SDK's own validation
 * against the service model, so a wrong field name fails the test, and no
 * request ever leaves the process.
 */
final class AgentCoreMock
{
    /** @var list<array{name: string, input: array<string, mixed>}> */
    public array $calls = [];

    public readonly BedrockAgentCoreClient $client;

    private readonly MockHandler $handler;

    public function __construct()
    {
        $this->handler = new MockHandler;

        $this->client = new BedrockAgentCoreClient([
            'region' => 'us-east-1',
            'version' => 'latest',
            'credentials' => ['key' => 'test-key', 'secret' => 'test-secret'],
            'handler' => $this->handler,
            'retries' => 0,
        ]);
    }

    /**
     * Queue the response to starting a session.
     */
    public function startsSession(string $sessionId = 'SESSION1'): self
    {
        return $this->respond(['sessionId' => $sessionId, 'codeInterpreterIdentifier' => 'aws.codeinterpreter.v1'])
            ->commandResult();
    }

    /**
     * Queue the response to an `executeCommand` call.
     */
    public function commandResult(string $stdout = '', string $stderr = '', int $exitCode = 0): self
    {
        return $this->result([
            'content' => [['type' => 'text', 'text' => $stdout]],
            'structuredContent' => ['stdout' => $stdout, 'stderr' => $stderr, 'exitCode' => $exitCode, 'executionTime' => 0.01],
            'isError' => $exitCode !== 0,
        ]);
    }

    /**
     * Queue a tool result delivered through the event stream.
     *
     * @param  array<string, mixed>  $result
     */
    public function result(array $result): self
    {
        return $this->respond(['stream' => [['result' => $result]]]);
    }

    /**
     * Queue any response, or a closure that builds one from the command.
     *
     * @param  array<string, mixed>|Closure(CommandInterface): (Result|Throwable)  $response
     */
    public function respond(array|Closure $response): self
    {
        $this->handler->append(function (CommandInterface $command) use ($response): Result|Throwable {
            $this->calls[] = ['name' => $command->getName(), 'input' => $command->toArray()];

            return $response instanceof Closure ? $response($command) : new Result($response);
        });

        return $this;
    }

    /**
     * Queue a service error.
     */
    public function fails(string $code, string $message = 'The request failed.'): self
    {
        return $this->respond(fn (CommandInterface $command): Throwable => new AwsException($message, $command, ['code' => $code]));
    }

    /**
     * The tool calls made through `InvokeCodeInterpreter`, in order.
     *
     * @return list<array{tool: string, arguments: array<string, mixed>, sessionId: ?string}>
     */
    public function invocations(): array
    {
        $invocations = [];

        foreach ($this->calls as $call) {
            if ($call['name'] === 'InvokeCodeInterpreter') {
                $invocations[] = [
                    'tool' => $call['input']['name'],
                    'arguments' => $call['input']['arguments'] ?? [],
                    'sessionId' => $call['input']['sessionId'] ?? null,
                ];
            }
        }

        return $invocations;
    }

    /**
     * How many queued responses were never requested.
     */
    public function remaining(): int
    {
        return count($this->handler);
    }
}
