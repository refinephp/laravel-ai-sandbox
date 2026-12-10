<?php

declare(strict_types=1);

use Aws\BedrockAgentCore\BedrockAgentCoreClient;
use Aws\CommandInterface;
use Aws\Exception\AwsException;
use Aws\Result;
use Illuminate\Support\Facades\Storage;
use RefinePhp\LaravelAiSandbox\Data\SessionKey;
use RefinePhp\LaravelAiSandbox\Drivers\AgentCore\AgentCoreDriver;
use RefinePhp\LaravelAiSandbox\Drivers\AgentCore\AgentCoreOptions;
use RefinePhp\LaravelAiSandbox\Drivers\AgentCore\AgentCoreSandbox;
use RefinePhp\LaravelAiSandbox\Exceptions\SandboxConfigurationException;
use RefinePhp\LaravelAiSandbox\Exceptions\SandboxException;
use RefinePhp\LaravelAiSandbox\Exceptions\SandboxUnavailableException;
use RefinePhp\LaravelAiSandbox\Facades\Sandbox;
use RefinePhp\LaravelAiSandbox\Tests\Fixtures\AgentCoreMock;

/*
 * Every test here talks to a mocked client. No request reaches AWS.
 */

function agentCoreSandbox(AgentCoreMock $mock, array $options = [], int $outputLimit = 20_000): AgentCoreSandbox
{
    return (new AgentCoreDriver($mock->client, new AgentCoreOptions(...$options), $outputLimit))->start(SessionKey::strict('chat-1'));
}

it('starts a session on first use and runs the command inside the workspace directory', function (): void {
    $mock = (new AgentCoreMock)->startsSession('SESSION1')->commandResult("out\n", "err\n", 3);
    $sandbox = agentCoreSandbox($mock);

    expect($mock->calls)->toBe([]);

    $result = $sandbox->run('echo out; exit 3', 20);
    $start = $mock->calls[0];
    $invocations = $mock->invocations();

    expect($result->exitCode)->toBe(3)
        ->and($result->stdout)->toBe("out\n")
        ->and($result->stderr)->toBe("err\n")
        ->and($result->timedOut)->toBeFalse()
        ->and($start['name'])->toBe('StartCodeInterpreterSession')
        ->and($start['input']['codeInterpreterIdentifier'])->toBe('aws.codeinterpreter.v1')
        ->and($start['input']['name'])->toBe('ai-sandbox-chat-1')
        ->and($start['input']['sessionTimeoutSeconds'])->toBe(900)
        ->and(strlen($start['input']['clientToken']))->toBeGreaterThanOrEqual(33)
        ->and($invocations[0])->toBe(['tool' => 'executeCommand', 'arguments' => ['command' => "mkdir -p 'workspace'"], 'sessionId' => 'SESSION1'])
        ->and($invocations[1]['tool'])->toBe('executeCommand')
        ->and($invocations[1]['sessionId'])->toBe('SESSION1')
        ->and($invocations[1]['arguments']['command'])->toStartWith("cd 'workspace' && if command -v timeout")
        ->and($invocations[1]['arguments']['command'])->toContain("timeout -k 2 20 sh -c 'echo out; exit 3'")
        ->and($sandbox->sessionId())->toBe('SESSION1')
        ->and($mock->remaining())->toBe(0);
});

it('reuses the session for later commands', function (): void {
    $mock = (new AgentCoreMock)->startsSession()->commandResult('one')->commandResult('two');
    $sandbox = agentCoreSandbox($mock);

    $sandbox->run('first', 10);
    $sandbox->run('second', 10);

    expect(array_count_values(array_column($mock->calls, 'name')))->toBe(['StartCodeInterpreterSession' => 1, 'InvokeCodeInterpreter' => 3]);
});

it('uses the configured interpreter, session timeout, directory and shell', function (): void {
    $mock = (new AgentCoreMock)->startsSession()->commandResult();

    agentCoreSandbox($mock, ['interpreter' => 'my_interpreter-AbC123', 'sessionTimeout' => 99_999, 'workspacePath' => 'data/work', 'shell' => 'bash'])->run('ls', 5);

    expect($mock->calls[0]['input']['codeInterpreterIdentifier'])->toBe('my_interpreter-AbC123')
        ->and($mock->calls[0]['input']['sessionTimeoutSeconds'])->toBe(28_800)
        ->and($mock->invocations()[0]['arguments']['command'])->toBe("mkdir -p 'data/work'")
        ->and($mock->invocations()[1]['arguments']['command'])->toContain("cd 'data/work' && ")->toContain("bash -c 'ls'");
});

it('quotes the command so it cannot break out of the wrapper', function (): void {
    $mock = (new AgentCoreMock)->startsSession()->commandResult();

    agentCoreSandbox($mock)->run("echo 'a'; rm -rf / #", 5);

    expect($mock->invocations()[1]['arguments']['command'])->toContain("sh -c 'echo '\\''a'\\''; rm -rf / #'");
});

it('caps output from the service', function (): void {
    $mock = (new AgentCoreMock)->startsSession()->commandResult(str_repeat('a', 500).str_repeat('b', 5000).str_repeat('c', 500), str_repeat('e', 5000));

    $result = agentCoreSandbox($mock, outputLimit: 1000)->run('yes', 5);

    expect($result->truncated)->toBeTrue()
        ->and(strlen($result->stdout))->toBeLessThan(1100)
        ->and($result->stdout)->toStartWith(str_repeat('a', 500))->toEndWith(str_repeat('c', 500))->toContain('output truncated')
        ->and(strlen($result->stderr))->toBeLessThan(1100);
});

it('falls back to text content when the service returns no structured result', function (): void {
    $mock = (new AgentCoreMock)->startsSession()
        ->result(['content' => [['type' => 'text', 'text' => 'plain output']], 'isError' => true]);

    $result = agentCoreSandbox($mock)->run('ls', 5);

    expect($result->stdout)->toBe('plain output')
        ->and($result->exitCode)->toBe(1);
});

it('reports a command the in-sandbox time limit stopped', function (): void {
    $mock = (new AgentCoreMock)->startsSession()->respond(function () {
        usleep(1_050_000);

        return new Result(['stream' => [['result' => ['content' => [], 'structuredContent' => ['stdout' => 'partial', 'stderr' => '', 'exitCode' => 143]]]]]);
    });
    $sandbox = agentCoreSandbox($mock);

    $result = $sandbox->run('sleep 60', 1);

    expect($result->timedOut)->toBeTrue()
        ->and($result->exitCode)->toBe(124)
        ->and($result->stdout)->toBe('partial')
        ->and($sandbox->isRunning())->toBeTrue();
});

it('stops the session when a command outlives its time limit', function (): void {
    $mock = (new AgentCoreMock)->startsSession()
        ->respond(function (CommandInterface $command) {
            usleep(1_050_000);

            return new AwsException('cURL error 28: Operation timed out', $command);
        })
        ->respond(['status' => 'READY'])
        ->respond([]);
    $sandbox = agentCoreSandbox($mock);

    $result = $sandbox->run('sleep 600', 1);

    expect($result->timedOut)->toBeTrue()
        ->and($result->exitCode)->toBe(124)
        ->and($sandbox->isRunning())->toBeFalse()
        ->and(array_column($mock->calls, 'name'))->toBe([
            'StartCodeInterpreterSession', 'InvokeCodeInterpreter', 'InvokeCodeInterpreter', 'GetCodeInterpreterSession', 'StopCodeInterpreterSession',
        ])
        ->and($mock->calls[4]['input']['sessionId'])->toBe('SESSION1');
});

it('sets an http deadline a little beyond the command time limit', function (): void {
    $mock = (new AgentCoreMock)->startsSession()->commandResult();

    agentCoreSandbox($mock)->run('ls', 30);

    expect($mock->calls[2]['input']['@http'])->toMatchArray(['timeout' => 45, 'read_timeout' => 45]);
});

it('throws when the service fails and keeps a session that is still ready', function (): void {
    $mock = (new AgentCoreMock)->startsSession()->fails('ThrottlingException')->respond(['status' => 'READY']);
    $sandbox = agentCoreSandbox($mock);

    expect(fn () => $sandbox->run('ls', 30))->toThrow(SandboxUnavailableException::class, 'The sandbox could not complete the request.')
        ->and($sandbox->isRunning())->toBeTrue();
});

it('marks the sandbox as gone when its session ended', function (array|string $sessionState): void {
    $mock = (new AgentCoreMock)->startsSession()->fails('ResourceNotFoundException');
    is_array($sessionState) ? $mock->respond($sessionState) : $mock->fails($sessionState);
    $mock->respond([]);

    $sandbox = agentCoreSandbox($mock);

    expect(fn () => $sandbox->run('ls', 30))->toThrow(SandboxUnavailableException::class)
        ->and($sandbox->isRunning())->toBeFalse();
})->with([
    'terminated' => [['status' => 'TERMINATED']],
    'not found' => ['ResourceNotFoundException'],
]);

it('treats an exception event in the stream as a failure', function (): void {
    $mock = (new AgentCoreMock)->startsSession()
        ->respond(['stream' => [['throttlingException' => ['message' => 'slow down']]]])
        ->respond(['status' => 'READY']);

    agentCoreSandbox($mock)->run('ls', 30);
})->throws(SandboxUnavailableException::class);

it('fails clearly when a session cannot be started', function (Closure $prepare): void {
    $mock = new AgentCoreMock;
    $prepare($mock);
    $sandbox = agentCoreSandbox($mock);

    expect(fn () => $sandbox->run('ls', 5))->toThrow(SandboxUnavailableException::class);
})->with([
    'access denied' => [fn (AgentCoreMock $mock) => $mock->fails('AccessDeniedException', 'User arn:aws:iam::000000000000:user/x is not authorized')],
    'no session id' => [fn (AgentCoreMock $mock) => $mock->respond([])],
    'workspace directory cannot be created' => [fn (AgentCoreMock $mock) => $mock->respond(['sessionId' => 'S1'])->commandResult('', 'read-only', 1)->respond([])],
]);

it('does not show service error details to the model', function (): void {
    $mock = (new AgentCoreMock)->fails('AccessDeniedException', 'User arn:aws:iam::000000000000:user/x is not authorized');

    try {
        agentCoreSandbox($mock)->run('ls', 5);
    } catch (SandboxUnavailableException $exception) {
        expect($exception->getMessage())->toBe('The sandbox session could not be started.')
            ->and($exception->getPrevious()?->getMessage())->toContain('not authorized');
    }
});

it('writes text files as text and everything else as bytes', function (): void {
    $mock = (new AgentCoreMock)->startsSession()->result(['content' => [['type' => 'text', 'text' => 'ok']], 'isError' => false]);
    $binary = "\x89PNG\0\xFF";

    agentCoreSandbox($mock)->writeFiles(['notes/a.txt' => 'héllo', 'image.png' => $binary, 'nul.txt' => "a\0b"]);

    expect($mock->invocations()[1])->toBe([
        'tool' => 'writeFiles',
        'arguments' => ['content' => [
            ['path' => 'workspace/notes/a.txt', 'text' => 'héllo'],
            ['path' => 'workspace/image.png', 'blob' => $binary],
            ['path' => 'workspace/nul.txt', 'blob' => "a\0b"],
        ]],
        'sessionId' => 'SESSION1',
    ]);
});

it('makes no call to write nothing, and fails when writing reports an error', function (): void {
    $mock = (new AgentCoreMock)->startsSession()->result(['content' => [['type' => 'text', 'text' => 'disk full']], 'isError' => true]);
    $sandbox = agentCoreSandbox($mock);

    $sandbox->writeFiles([]);
    expect($mock->calls)->toBe([]);

    $sandbox->writeFiles(['a.txt' => 'x']);
})->throws(SandboxException::class, 'Files could not be copied into the sandbox.');

it('reads files and matches them to the requested paths by location', function (): void {
    $binary = "\0\1\2\xFF";
    $mock = (new AgentCoreMock)->startsSession()->result(['content' => [
        ['type' => 'resource', 'resource' => ['type' => 'blob', 'uri' => 'file:///opt/session/workspace/dir/b.bin', 'blob' => $binary]],
        ['type' => 'resource', 'resource' => ['type' => 'text', 'uri' => 'file:///opt/session/workspace/a.txt', 'text' => 'hello']],
        ['type' => 'resource', 'resource' => ['type' => 'text', 'uri' => 'file:///opt/session/workspace/dir/a.txt', 'text' => 'nested']],
        ['type' => 'resource', 'resource' => ['type' => 'text', 'uri' => 'file:///opt/session/workspace/my%20file.txt', 'text' => 'spaced']],
    ]]);

    $files = agentCoreSandbox($mock)->readFiles(['a.txt', 'dir/a.txt', 'dir/b.bin', 'my file.txt']);

    expect($files)->toEqualCanonicalizing(['a.txt' => 'hello', 'dir/a.txt' => 'nested', 'dir/b.bin' => $binary, 'my file.txt' => 'spaced'])
        ->and($mock->invocations()[1]['tool'])->toBe('readFiles')
        ->and($mock->invocations()[1]['arguments'])->toBe(['paths' => ['workspace/a.txt', 'workspace/dir/a.txt', 'workspace/dir/b.bin', 'workspace/my file.txt']]);
});

it('matches files by position when the service returns no locations', function (): void {
    $mock = (new AgentCoreMock)->startsSession()->result(['content' => [
        ['type' => 'resource', 'resource' => ['type' => 'text', 'text' => 'first']],
        ['type' => 'resource', 'resource' => ['type' => 'text', 'text' => 'second']],
    ]]);

    expect(agentCoreSandbox($mock)->readFiles(['a.txt', 'b.txt']))->toBe(['a.txt' => 'first', 'b.txt' => 'second']);
});

it('reads files one at a time when a batch fails, leaving out the missing one', function (): void {
    $mock = (new AgentCoreMock)->startsSession()
        ->result(['content' => [['type' => 'text', 'text' => 'No such file: workspace/gone.txt']], 'isError' => true])
        ->result(['content' => [['type' => 'resource', 'resource' => ['type' => 'text', 'uri' => 'file:///workspace/a.txt', 'text' => 'still here']]]])
        ->result(['content' => [['type' => 'text', 'text' => 'No such file']], 'isError' => true]);

    $files = agentCoreSandbox($mock)->readFiles(['a.txt', 'gone.txt']);

    expect($files)->toBe(['a.txt' => 'still here'])
        ->and(array_column($mock->invocations(), 'tool'))->toBe(['executeCommand', 'readFiles', 'readFiles', 'readFiles']);
});

it('lists files with the shell and ignores unsafe names', function (): void {
    $mock = (new AgentCoreMock)->startsSession()->commandResult("111 5 ./a.txt\n222 9 ./dir/b.bin\n333 1 ./../escape\n");

    $files = agentCoreSandbox($mock)->listFiles();

    expect(array_keys($files))->toBe(['a.txt', 'dir/b.bin'])
        ->and($files['dir/b.bin']->size)->toBe(9)
        ->and($files['a.txt']->fingerprint)->toBe('111:5')
        ->and($mock->invocations()[1]['arguments']['command'])->toStartWith("cd 'workspace' && ")->toContain('find . -type f');
});

it('fails when the listing command fails', function (): void {
    $mock = (new AgentCoreMock)->startsSession()->commandResult('', 'find: not found', 127);

    agentCoreSandbox($mock)->listFiles();
})->throws(SandboxException::class, 'could not be listed');

it('removes files through the service', function (): void {
    $mock = (new AgentCoreMock)->startsSession()->result(['content' => [], 'isError' => false]);
    $sandbox = agentCoreSandbox($mock);

    $sandbox->deleteFiles([]);
    $sandbox->deleteFiles(['a.txt', 'dir/b.bin']);

    expect($mock->invocations()[1])->toBe(['tool' => 'removeFiles', 'arguments' => ['paths' => ['workspace/a.txt', 'workspace/dir/b.bin']], 'sessionId' => 'SESSION1']);
});

it('stops the session once and tolerates a failing stop', function (): void {
    $mock = (new AgentCoreMock)->startsSession()->commandResult()->fails('InternalServerException');
    $sandbox = agentCoreSandbox($mock);
    $sandbox->run('ls', 5);

    $sandbox->stop();
    $sandbox->stop();

    expect($sandbox->isRunning())->toBeFalse()
        ->and($sandbox->sessionId())->toBeNull()
        ->and(array_column($mock->calls, 'name'))->toBe(['StartCodeInterpreterSession', 'InvokeCodeInterpreter', 'InvokeCodeInterpreter', 'StopCodeInterpreterSession'])
        ->and(fn () => $sandbox->run('ls', 5))->toThrow(SandboxUnavailableException::class);
});

it('makes no call when stopped before first use', function (): void {
    $mock = new AgentCoreMock;

    agentCoreSandbox($mock)->stop();

    expect($mock->calls)->toBe([]);
});

it('validates its options', function (array $options): void {
    new AgentCoreOptions(...$options);
})->with([
    'empty interpreter' => [['interpreter' => '']],
    'absolute workspace path' => [['workspacePath' => '/workspace']],
    'traversal' => [['workspacePath' => 'a/../..']],
    'shell with arguments' => [['shell' => 'sh -c evil']],
])->throws(SandboxConfigurationException::class);

it('copies a workspace in and out through the manager', function (): void {
    Storage::fake('workspaces');

    $mock = (new AgentCoreMock)
        ->startsSession()
        ->result(['content' => [], 'isError' => false])                              // writeFiles
        ->commandResult("111 3 ./in.txt\n")                                         // listing after the copy in
        ->commandResult("done\n")                                                   // the command
        ->commandResult("111 3 ./in.txt\n999 7 ./out/result.txt\n")                  // listing after the command
        ->result(['content' => [['type' => 'resource', 'resource' => ['type' => 'text', 'uri' => 'file:///workspace/out/result.txt', 'text' => 'results']]]])
        ->respond([]);                                                              // stop

    app()->instance(BedrockAgentCoreClient::class, $mock->client);
    config()->set('ai-sandbox.default', 'agentcore');

    $session = Sandbox::for('chat-1');
    $session->workspace()->disk()->put('in.txt', 'abc');

    $result = $session->run('python job.py');
    Sandbox::stopAll();

    expect($result->stdout)->toBe("done\n")
        ->and($result->notes)->toBe([])
        ->and($session->workspace()->disk()->get('out/result.txt'))->toBe('results')
        ->and(array_column($mock->invocations(), 'tool'))->toBe(['executeCommand', 'writeFiles', 'executeCommand', 'executeCommand', 'executeCommand', 'readFiles'])
        ->and($mock->invocations()[1]['arguments']['content'])->toBe([['path' => 'workspace/in.txt', 'text' => 'abc']])
        ->and($mock->calls[array_key_last($mock->calls)]['name'])->toBe('StopCodeInterpreterSession')
        ->and($mock->remaining())->toBe(0);
});

it('builds a client from configuration without contacting aws', function (): void {
    config()->set('ai-sandbox.drivers.agentcore.region', 'eu-west-1');
    config()->set('ai-sandbox.drivers.agentcore.client', ['credentials' => ['key' => 'k', 'secret' => 's']]);

    expect(Sandbox::driver('agentcore'))->toBeInstanceOf(AgentCoreDriver::class);
});
