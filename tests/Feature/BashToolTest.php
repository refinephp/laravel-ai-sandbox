<?php

declare(strict_types=1);

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Filesystem\DeleteFile;
use Laravel\Ai\Tools\Filesystem\ListFiles;
use Laravel\Ai\Tools\Filesystem\ReadFile;
use Laravel\Ai\Tools\Filesystem\WriteFile;
use Laravel\Ai\Tools\Request;
use Laravel\Ai\Tools\ToolNameResolver;
use RefinePhp\LaravelAiSandbox\Data\CommandResult;
use RefinePhp\LaravelAiSandbox\Exceptions\SandboxUnavailableException;
use RefinePhp\LaravelAiSandbox\Facades\Sandbox;
use RefinePhp\LaravelAiSandbox\SandboxTools;
use RefinePhp\LaravelAiSandbox\Testing\FakeSandbox;
use RefinePhp\LaravelAiSandbox\Tools\BashTool;

beforeEach(function (): void {
    Storage::fake('workspaces');
});

function bashTool(string $key = 'chat-1'): BashTool
{
    return SandboxTools::for($key)->bash();
}

it('is a Laravel AI tool the model calls as bash', function (): void {
    Sandbox::fake();
    $tool = bashTool();

    expect($tool)->toBeInstanceOf(Tool::class)
        ->and($tool)->toBeInstanceOf(Approvable::class)
        ->and(ToolNameResolver::resolve($tool))->toBe('bash')
        ->and((string) $tool->description())->toContain('isolated sandbox')->toContain('30 seconds')->toContain('at most 120');
});

it('describes a required command and a required but nullable timeout', function (): void {
    Sandbox::fake();

    $schema = array_map(fn ($type): array => $type->toArray(), bashTool()->schema(new JsonSchemaTypeFactory));
    $object = (new JsonSchemaTypeFactory)->object(bashTool()->schema(new JsonSchemaTypeFactory))->toArray();

    expect(array_keys($schema))->toBe(['command', 'timeout_seconds'])
        ->and($schema['command']['type'])->toBe('string')
        ->and($schema['timeout_seconds']['type'])->toBe(['integer', 'null'])
        ->and($schema['timeout_seconds']['minimum'])->toBe(1)
        ->and($schema['timeout_seconds']['description'])->toContain('null for the default of 30')
        ->and($object['required'])->toBe(['command', 'timeout_seconds']);
});

it('treats a missing timeout and a null timeout the same', function (): void {
    $fake = Sandbox::fake();

    bashTool()->handle(new Request(['command' => 'ls']));
    bashTool()->handle(new Request(['command' => 'ls', 'timeout_seconds' => null]));

    expect(array_map(fn ($command): int => $command->timeout, $fake->recorded()))->toBe([30, 30]);
});

it('gives every tool a schema that OpenAI strict function calling accepts', function (): void {
    Sandbox::fake();

    // Strict mode requires every property of every object to be listed in
    // "required" (optional values are expressed as nullable instead), and
    // additional properties to be disallowed wherever the builder states them.
    $assertStrict = function (array $node, string $path) use (&$assertStrict): void {
        $types = (array) ($node['type'] ?? []);

        if (in_array('object', $types, true) && isset($node['properties'])) {
            $properties = array_keys($node['properties']);

            expect($node['required'] ?? [])->toEqualCanonicalizing($properties, "{$path} must list every property in required");

            if (array_key_exists('additionalProperties', $node)) {
                expect($node['additionalProperties'])->toBeFalse("{$path} must not allow additional properties");
            }

            foreach ($node['properties'] as $name => $property) {
                $assertStrict($property, "{$path}.{$name}");
            }
        }

        if (is_array($node['items'] ?? null)) {
            $assertStrict($node['items'], "{$path}[]");
        }

        foreach ($node['anyOf'] ?? [] as $index => $branch) {
            $assertStrict($branch, "{$path}|{$index}");
        }
    };

    $tools = SandboxTools::for('chat-1')->writableFiles()->toArray();

    expect($tools)->not->toBeEmpty();

    foreach ($tools as $tool) {
        $schema = (new JsonSchemaTypeFactory)->object($tool->schema(new JsonSchemaTypeFactory))->toArray();

        $assertStrict($schema, ToolNameResolver::resolve($tool));
    }
});

it('runs the command in the session sandbox and returns exit code, stdout and stderr', function (): void {
    $fake = Sandbox::fake(['python compare.py' => new CommandResult(stdout: "12 rows\n", stderr: "1 warning\n", exitCode: 2)]);

    $output = bashTool()->handle(new Request(['command' => 'python compare.py']));

    expect($output)->toBe("exit_code: 2\nstdout:\n12 rows\nstderr:\n1 warning");
    $fake->assertRan('python compare.py', 'chat-1');
});

it('passes the requested timeout through, clamped to the maximum', function (mixed $requested, int $expected): void {
    $fake = Sandbox::fake();

    bashTool()->handle(new Request(['command' => 'ls', 'timeout_seconds' => $requested]));

    expect($fake->recorded()[0]->timeout)->toBe($expected);
})->with([
    'integer' => [60, 60],
    'numeric string' => ['45', 45],
    'above the maximum' => [99_999, 120],
    'not a number' => ['soon', 30],
    'null' => [null, 30],
    'array' => [[10], 30],
]);

it('returns bad arguments as text', function (array $arguments): void {
    $fake = Sandbox::fake();

    $output = bashTool()->handle(new Request($arguments));

    expect($output)->toStartWith('Error: ');
    $fake->assertNothingRan();
})->with([
    'missing command' => [[]],
    'empty command' => [['command' => '']],
    'blank command' => [['command' => "  \n "]],
    'null command' => [['command' => null]],
    'array command' => [['command' => ['ls']]],
    'integer command' => [['command' => 7]],
    'oversized command' => [['command' => str_repeat('a', 70_000)]],
]);

it('returns sandbox failures as text and reports them', function (Throwable $failure, string $expected): void {
    Sandbox::fake(['*' => $failure]);

    $reported = [];
    app(ExceptionHandler::class)->reportable(function (Throwable $exception) use (&$reported): bool {
        $reported[] = $exception;

        return false;
    });

    $output = bashTool()->handle(new Request(['command' => 'ls']));

    expect($output)->toBe($expected)
        ->and($reported)->toBe([$failure]);
})->with([
    'package failure' => [
        new SandboxUnavailableException('The Docker sandbox could not be started.'),
        'Error: The Docker sandbox could not be started.',
    ],
    'unexpected failure' => [
        new RuntimeException('SQLSTATE[HY000] connection to 10.0.0.5 refused, password=hunter2'),
        'Error: the sandbox could not run the command. The failure was logged. Try again, or tell the user the sandbox is unavailable.',
    ],
    'php error' => [
        new TypeError('Argument #1 must be of type string'),
        'Error: the sandbox could not run the command. The failure was logged. Try again, or tell the user the sandbox is unavailable.',
    ],
]);

it('never throws, even when reporting the failure fails too', function (): void {
    Sandbox::fake(['*' => new RuntimeException('first failure')]);

    app()->instance(ExceptionHandler::class, new class implements ExceptionHandler
    {
        public function report(Throwable $e): void
        {
            throw new LogicException('the reporter is broken');
        }

        public function shouldReport(Throwable $e): bool
        {
            return true;
        }

        public function render($request, Throwable $e): never
        {
            throw $e;
        }

        public function renderForConsole($output, Throwable $e): void {}
    });

    expect(bashTool()->handle(new Request(['command' => 'ls'])))->toStartWith('Error: ');
});

it('returns text when the workspace disk fails', function (): void {
    Sandbox::fake();
    config()->set('ai-sandbox.workspace.max_files', 1);

    $tool = bashTool();
    Sandbox::for('chat-1')->workspace()->disk()->put('a.txt', '1');
    Sandbox::for('chat-1')->workspace()->disk()->put('b.txt', '2');

    expect($tool->handle(new Request(['command' => 'ls'])))->toStartWith('Error: The workspace holds 2 files');
});

it('returns capped, valid utf-8 whatever the command printed', function (): void {
    Sandbox::fake(['*' => new CommandResult(stdout: random_bytes(4096)."\0\xFF", stderr: "\xC3\x28", truncated: true)]);

    $output = bashTool()->handle(new Request(['command' => 'cat image.png']));

    expect(mb_check_encoding($output, 'UTF-8'))->toBeTrue()
        ->and(json_encode(['result' => $output]))->toBeString()
        ->and($output)->toContain('truncated: true');
});

it('does not ask for approval unless told to', function (): void {
    Sandbox::fake();
    $request = new Request(['command' => 'ls']);

    expect(bashTool()->shouldRequestApproval($request))->toBeNull()
        ->and(SandboxTools::for('chat-1')->requireApproval('Shell access')->bash()->shouldRequestApproval($request)?->reason)->toBe('Shell access');

    config()->set('ai-sandbox.tool.require_approval', true);

    expect(bashTool()->shouldRequestApproval($request))->not->toBeNull()
        ->and(SandboxTools::for('chat-1')->withoutApproval()->bash()->shouldRequestApproval($request))->toBeNull();
});

it('builds the bash tool plus read-only file tools by default', function (): void {
    Sandbox::fake();

    $tools = SandboxTools::for('chat-1');
    $names = array_map(ToolNameResolver::resolve(...), $tools->toArray());

    expect($names)->toBe(['bash', 'ListFiles', 'ReadFile', 'FileExists', 'GetFileMetadata', 'GetFileUrl'])
        ->and([...$tools])->toHaveCount(6)
        ->and(iterator_to_array($tools))->each->toBeInstanceOf(Tool::class);
});

it('lets the caller choose writable file tools or none', function (): void {
    Sandbox::fake();

    $writable = array_map(ToolNameResolver::resolve(...), SandboxTools::for('chat-1')->writableFiles()->toArray());
    $none = array_map(ToolNameResolver::resolve(...), SandboxTools::for('chat-1')->withoutFileTools()->toArray());
    $readOnly = array_map(ToolNameResolver::resolve(...), SandboxTools::for('chat-1')->writableFiles()->readOnlyFiles()->toArray());

    // Newer SDK releases add more write tools, such as MoveFile, to the same set.
    expect(array_slice($writable, 0, 9))->toBe(['bash', 'ListFiles', 'ReadFile', 'FileExists', 'GetFileMetadata', 'GetFileUrl', 'WriteFile', 'DeleteFile', 'CopyFile'])
        ->and($none)->toBe(['bash'])
        ->and($readOnly)->toHaveCount(6);
});

it('accepts an existing session and a named driver', function (): void {
    Sandbox::fake();
    $session = Sandbox::for('chat-1');

    expect(SandboxTools::for($session)->session())->toBe($session)
        ->and(SandboxTools::for('chat-1', 'docker')->session()->key()->value)->toBe('chat-1');
});

it('binds the file tools to the session workspace and nothing else', function (): void {
    Sandbox::fake(['build' => fn (string $command, FakeSandbox $sandbox) => $sandbox->put('out/result.txt', 'built')->get('none') ?? 'ok']);

    Storage::disk('workspaces')->put('ai-sandbox/workspaces/chat-2/secret.txt', 'another session');
    Storage::disk('workspaces')->put('outside.txt', 'outside');

    $tools = collect(SandboxTools::for('chat-1')->writableFiles()->toArray())->keyBy(fn (Tool $tool): string => ToolNameResolver::resolve($tool));

    $tools['WriteFile']->handle(new Request(['path' => 'notes.txt', 'contents' => 'from the model']));
    $tools['bash']->handle(new Request(['command' => 'build']));

    $listing = json_decode((string) $tools['ListFiles']->handle(new Request(['path' => '', 'recursive' => true])), true);

    expect($tools['WriteFile'])->toBeInstanceOf(WriteFile::class)
        ->and($tools['ListFiles'])->toBeInstanceOf(ListFiles::class)
        ->and($listing['files'])->toBe(['notes.txt', 'out/result.txt'])
        ->and((string) $tools['ReadFile']->handle(new Request(['path' => 'out/result.txt'])))->toBe('built')
        ->and((string) $tools['ReadFile']->handle(new Request(['path' => '../chat-2/secret.txt'])))->toContain('does not exist')
        ->and((string) $tools['ReadFile']->handle(new Request(['path' => '../../../outside.txt'])))->toContain('does not exist')
        ->and(json_decode((string) $tools['ListFiles']->handle(new Request(['path' => '..', 'recursive' => true])), true)['files'])->toBe(['notes.txt', 'out/result.txt']);

    $tools['DeleteFile']->handle(new Request(['path' => '../chat-2/secret.txt']));
    $tools['WriteFile']->handle(new Request(['path' => '/../../outside.txt', 'contents' => 'confined']));

    expect($tools['DeleteFile'])->toBeInstanceOf(DeleteFile::class)
        ->and($tools['ReadFile'])->toBeInstanceOf(ReadFile::class)
        ->and(Storage::disk('workspaces')->get('ai-sandbox/workspaces/chat-2/secret.txt'))->toBe('another session')
        ->and(Storage::disk('workspaces')->get('outside.txt'))->toBe('outside')
        ->and(Storage::disk('workspaces')->get('ai-sandbox/workspaces/chat-1/outside.txt'))->toBe('confined');
});

it('shows files written by a file tool to the next bash command', function (): void {
    $fake = Sandbox::fake();
    $tools = collect(SandboxTools::for('chat-1')->writableFiles()->toArray())->keyBy(fn (Tool $tool): string => ToolNameResolver::resolve($tool));

    $tools['bash']->handle(new Request(['command' => 'ls']));
    $tools['WriteFile']->handle(new Request(['path' => 'script.py', 'contents' => 'print(1)']));
    $tools['bash']->handle(new Request(['command' => 'python script.py']));

    expect($fake->sandboxes()[0]->get('script.py'))->toBe('print(1)');
});
