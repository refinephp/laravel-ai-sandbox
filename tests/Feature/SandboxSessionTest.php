<?php

declare(strict_types=1);

use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\Storage;
use RefinePhp\LaravelAiSandbox\Contracts\Sandbox as SandboxContract;
use RefinePhp\LaravelAiSandbox\Contracts\SandboxDriver;
use RefinePhp\LaravelAiSandbox\Data\CommandResult;
use RefinePhp\LaravelAiSandbox\Data\SessionKey;
use RefinePhp\LaravelAiSandbox\Drivers\Docker\DockerDriver;
use RefinePhp\LaravelAiSandbox\Exceptions\InvalidSessionKeyException;
use RefinePhp\LaravelAiSandbox\Exceptions\SandboxConfigurationException;
use RefinePhp\LaravelAiSandbox\Facades\Sandbox;
use RefinePhp\LaravelAiSandbox\SandboxManager;
use RefinePhp\LaravelAiSandbox\Testing\FakeSandbox;
use RefinePhp\LaravelAiSandbox\Testing\FakeSandboxDriver;
use RefinePhp\LaravelAiSandbox\Tests\Fixtures\MountedSandbox;
use RefinePhp\LaravelAiSandbox\Tests\Fixtures\RecordingSandbox;

beforeEach(function (): void {
    Storage::fake('workspaces');
});

it('copies the workspace in before a command and saves changes after it', function (): void {
    Sandbox::fake([
        'process' => function (string $command, FakeSandbox $sandbox): string {
            $sandbox->put('out.txt', 'processed '.$sandbox->get('uploads/in.txt'));

            return 'ok';
        },
    ]);

    Sandbox::for('chat-1')->workspace()->disk()->put('uploads/in.txt', 'data');
    $result = Sandbox::for('chat-1')->run('process');

    expect($result->stdout)->toBe('ok')
        ->and($result->notes)->toBe([])
        ->and(Sandbox::for('chat-1')->workspace()->disk()->get('out.txt'))->toBe('processed data');
});

it('gives a new sandbox for the same key the same files', function (): void {
    $fake = Sandbox::fake(['write' => fn (string $command, FakeSandbox $sandbox) => $sandbox->put('kept.txt', 'kept')->get('x') ?? '']);

    Sandbox::for('chat-1')->run('write');
    Sandbox::stopAll();
    Sandbox::for('chat-1')->run('read');

    expect($fake->sandboxes())->toHaveCount(2)
        ->and($fake->sandboxes()[0]->isRunning())->toBeFalse()
        ->and($fake->sandboxes()[1]->get('kept.txt'))->toBe('kept');
});

it('keeps sessions apart', function (): void {
    $fake = Sandbox::fake();

    Sandbox::for('chat-1')->workspace()->disk()->put('private.txt', 'one');
    Sandbox::for('chat-1')->run('ls');
    Sandbox::for('chat-2')->run('ls');

    expect($fake->sandboxes()[0]->files())->toBe(['private.txt' => 'one'])
        ->and($fake->sandboxes()[1]->files())->toBe([]);
});

it('reuses one session and one sandbox per key within a process', function (): void {
    $fake = Sandbox::fake();

    $session = Sandbox::for('chat-1');
    $session->run('one');
    Sandbox::for('chat-1')->run('two');

    expect(Sandbox::for('chat-1'))->toBe($session)
        ->and(Sandbox::for(SessionKey::strict('chat-1')))->toBe($session)
        ->and(Sandbox::for('chat-2'))->not->toBe($session)
        ->and($fake->sandboxes())->toHaveCount(1);
});

it('does not start a sandbox until a command runs', function (): void {
    $fake = Sandbox::fake();

    Sandbox::for('chat-1')->workspace()->disk()->put('a.txt', 'x');

    expect($fake->sandboxes())->toBe([]);
});

it('clamps timeouts to the configured range', function (?int $requested, int $expected): void {
    config()->set('ai-sandbox.timeout', ['default' => 20, 'max' => 60]);
    $fake = Sandbox::fake();

    Sandbox::for('chat-1')->run('sleep', $requested);

    expect($fake->recorded()[0]->timeout)->toBe($expected);
})->with([
    'default' => [null, 20],
    'within range' => [45, 45],
    'above the maximum' => [86_400, 60],
    'zero' => [0, 1],
    'negative' => [-5, 1],
]);

it('never lets the default timeout exceed the maximum', function (): void {
    config()->set('ai-sandbox.timeout', ['default' => 500, 'max' => 60]);
    $fake = Sandbox::fake();

    Sandbox::for('chat-1')->run('sleep');

    expect($fake->recorded()[0]->timeout)->toBe(60);
});

it('skips copying when the sandbox mounts the workspace itself', function (): void {
    $mounted = null;

    Sandbox::extend('mounted', function () use (&$mounted): SandboxDriver {
        return new class($mounted) implements SandboxDriver
        {
            public function __construct(private ?MountedSandbox &$sandbox) {}

            public function start(SessionKey $key): SandboxContract
            {
                return $this->sandbox = new MountedSandbox(new FakeSandbox(new FakeSandboxDriver(['*' => 'ran']), $key));
            }
        };
    });

    $session = Sandbox::for('chat-1', 'mounted');
    $session->workspace()->disk()->put('a.txt', 'stored');

    $result = $session->run('ls');

    expect($result->stdout)->toBe('ran')
        ->and($mounted->writes)->toBe([])
        ->and($mounted->reads)->toBe([])
        ->and($mounted->listings)->toBe(0);
});

it('replaces a sandbox that had to be destroyed and says files were not saved', function (): void {
    $fake = Sandbox::fake([
        'hang' => function (string $command, FakeSandbox $sandbox): CommandResult {
            $sandbox->put('partial.txt', 'partial');
            $sandbox->crash();

            return new CommandResult(exitCode: 124, timedOut: true);
        },
    ]);

    $session = Sandbox::for('chat-1');
    $session->workspace()->disk()->put('kept.txt', 'kept');

    $result = $session->run('hang');
    $next = $session->run('ls');

    expect($result->timedOut)->toBeTrue()
        ->and($result->notes)->toHaveCount(1)
        ->and($result->notes[0])->toContain('The sandbox was reset')
        ->and($session->workspace()->disk()->allFiles())->toBe(['kept.txt'])
        ->and($next->successful())->toBeTrue()
        ->and($fake->sandboxes())->toHaveCount(2)
        ->and($fake->sandboxes()[1]->files())->toBe(['kept.txt' => 'kept']);
});

it('still returns the command result when saving files fails', function (): void {
    Sandbox::extend('broken', fn (): SandboxDriver => new class implements SandboxDriver
    {
        public function start(SessionKey $key): SandboxContract
        {
            return new class(new FakeSandbox(new FakeSandboxDriver(['*' => 'the output']), $key)) extends RecordingSandbox
            {
                public function listFiles(): array
                {
                    throw new RuntimeException('listing failed at /host/secret/path');
                }
            };
        }
    });

    $result = Sandbox::for('chat-1', 'broken')->run('ls');

    expect($result->stdout)->toBe('the output')
        ->and($result->notes)->toBe(['Files this command created or changed could not be saved to the workspace.'])
        ->and($result->toToolOutput())->not->toContain('/host/secret/path');
});

it('passes workspace warnings on as notes', function (): void {
    config()->set('ai-sandbox.workspace.max_file_size', 4);
    Sandbox::fake(['make' => fn (string $command, FakeSandbox $sandbox) => $sandbox->put('big.bin', 'too large')->get('none') ?? 'done']);

    $result = Sandbox::for('chat-1')->run('make');

    expect($result->notes)->toHaveCount(1)
        ->and($result->toToolOutput())->toContain('note: [big.bin] is 9 bytes');
});

it('stops every sandbox and forgets the sessions', function (): void {
    $fake = Sandbox::fake();
    $session = Sandbox::for('chat-1');
    $session->run('ls');

    Sandbox::stopAll();

    expect($fake->sandboxes()[0]->isRunning())->toBeFalse()
        ->and(Sandbox::for('chat-1'))->not->toBe($session);
});

it('validates session keys before anything is created', function (string $key): void {
    Sandbox::fake();

    Sandbox::for($key);
})->with(['../other', '/etc', "a\0b", 'a/b', ''])->throws(InvalidSessionKeyException::class);

it('accepts any key when hashing is enabled and stores it under its digest', function (): void {
    config()->set('ai-sandbox.workspace.hash_keys', true);
    Sandbox::fake();

    $session = Sandbox::for('user:42/chat:../../7');
    $session->workspace()->disk()->put('a.txt', 'x');

    expect($session->key()->value)->toBe('user:42/chat:../../7')
        ->and($session->workspace()->disk()->prefix())->toBe('ai-sandbox/workspaces/'.hash('sha256', 'user:42/chat:../../7'))
        ->and(Storage::disk('workspaces')->allFiles())->toBe(['ai-sandbox/workspaces/'.hash('sha256', 'user:42/chat:../../7').'/a.txt']);
});

it('resolves the built-in drivers from configuration', function (): void {
    config()->set('ai-sandbox.drivers.python', ['driver' => 'docker', 'image' => 'python:3.13-alpine']);

    expect(Sandbox::getDefaultDriver())->toBe('docker')
        ->and(Sandbox::driver())->toBeInstanceOf(DockerDriver::class)
        ->and(Sandbox::driver('python'))->toBeInstanceOf(DockerDriver::class)
        ->and(Sandbox::driver('python'))->not->toBe(Sandbox::driver('docker'))
        ->and(Sandbox::driver('docker'))->toBe(Sandbox::driver());
});

it('supports custom drivers', function (): void {
    $custom = new FakeSandboxDriver(['*' => 'from the custom driver']);
    config()->set('ai-sandbox.drivers.remote', ['driver' => 'vendor', 'token' => 'abc']);

    $received = null;
    Sandbox::extend('vendor', function (Container $app, array $config) use ($custom, &$received): SandboxDriver {
        $received = $config;

        return $custom;
    });

    expect(Sandbox::for('chat-1', 'remote')->run('ls')->stdout)->toBe('from the custom driver')
        ->and($received)->toBe(['driver' => 'vendor', 'token' => 'abc']);
});

it('fails clearly for drivers that are not configured', function (Closure $use): void {
    $use();
})->with([
    'unknown name' => [fn () => Sandbox::driver('missing')],
    'unknown type' => [function (): void {
        config()->set('ai-sandbox.drivers.odd', ['driver' => 'nope']);
        Sandbox::driver('odd');
    }],
    'no default' => [function (): void {
        config()->set('ai-sandbox.default', null);
        Sandbox::driver();
    }],
])->throws(SandboxConfigurationException::class);

it('registers the manager as a singleton behind the facade', function (): void {
    expect(app(SandboxManager::class))->toBe(app('ai-sandbox'))
        ->and(Sandbox::getFacadeRoot())->toBe(app(SandboxManager::class))
        ->and(config('ai-sandbox.drivers.docker.network'))->toBe('none')
        ->and(config('ai-sandbox.default'))->toBe('docker');
});

it('stops sandboxes when the application terminates and when a queued job ends', function (string $trigger): void {
    $fake = Sandbox::fake();
    Sandbox::for('chat-1')->run('ls');

    match ($trigger) {
        'terminate' => app()->terminate(),
        'processed' => event(new JobProcessed('sync', Mockery::mock(Job::class))),
        'failed' => event(new JobFailed('sync', Mockery::mock(Job::class), new RuntimeException('x'))),
    };

    expect($fake->sandboxes()[0]->isRunning())->toBeFalse();
})->with(['terminate', 'processed', 'failed']);
