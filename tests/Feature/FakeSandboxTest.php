<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\AssertionFailedError;
use RefinePhp\LaravelAiSandbox\Data\CommandResult;
use RefinePhp\LaravelAiSandbox\Exceptions\SandboxException;
use RefinePhp\LaravelAiSandbox\Exceptions\SandboxUnavailableException;
use RefinePhp\LaravelAiSandbox\Facades\Sandbox;
use RefinePhp\LaravelAiSandbox\Testing\FakeSandbox;
use RefinePhp\LaravelAiSandbox\Testing\FakeSandboxDriver;
use RefinePhp\LaravelAiSandbox\Testing\RecordedCommand;

beforeEach(function (): void {
    Storage::fake('workspaces');
});

it('replaces the configured driver and runs nothing', function (): void {
    $fake = Sandbox::fake();

    $result = Sandbox::for('chat-1')->run('rm -rf /');

    expect($fake)->toBeInstanceOf(FakeSandboxDriver::class)
        ->and(Sandbox::driver())->toBe($fake)
        ->and(Sandbox::driver('docker'))->toBe($fake)
        ->and($result->successful())->toBeTrue()
        ->and($result->stdout)->toBe('');
});

it('answers commands from a script', function (): void {
    Sandbox::fake([
        'python compare.py' => 'matched 12 rows',
        'ls *' => new CommandResult(stdout: "a.txt\n", durationMs: 3),
        'false' => 1,
        'cat *' => fn (string $command): string => "contents of {$command}",
        '*' => new CommandResult(stderr: 'unknown command', exitCode: 127),
    ]);

    $session = Sandbox::for('chat-1');

    expect($session->run('python compare.py')->stdout)->toBe('matched 12 rows')
        ->and($session->run('ls -la')->stdout)->toBe("a.txt\n")
        ->and($session->run('false')->exitCode)->toBe(1)
        ->and($session->run('cat notes.txt')->stdout)->toBe('contents of cat notes.txt')
        ->and($session->run('whoami')->exitCode)->toBe(127);
});

it('returns a list of results one after another and repeats the last', function (): void {
    Sandbox::fake(['make' => [2, 'built', 'still built']]);

    $session = Sandbox::for('chat-1');

    expect($session->run('make')->exitCode)->toBe(2)
        ->and($session->run('make')->stdout)->toBe('built')
        ->and($session->run('make')->stdout)->toBe('still built')
        ->and($session->run('make')->stdout)->toBe('still built');
});

it('throws scripted infrastructure failures', function (): void {
    Sandbox::fake(['*' => new SandboxUnavailableException('The sandbox is down.')]);

    Sandbox::for('chat-1')->run('ls');
})->throws(SandboxUnavailableException::class, 'The sandbox is down.');

it('lets a scripted command read and write workspace files', function (): void {
    Sandbox::fake([
        'python report.py' => function (string $command, FakeSandbox $sandbox): string {
            $sandbox->put('report.txt', strtoupper((string) $sandbox->get('input.txt')));
            $sandbox->delete('input.txt');

            return 'report written';
        },
    ]);

    $session = Sandbox::for('chat-1');
    $session->workspace()->disk()->put('input.txt', 'quarterly numbers');

    $session->run('python report.py');

    expect($session->workspace()->disk()->get('report.txt'))->toBe('QUARTERLY NUMBERS')
        ->and($session->workspace()->disk()->exists('input.txt'))->toBeFalse();
});

it('records commands with their timeout and session', function (): void {
    $fake = Sandbox::fake();

    Sandbox::for('chat-1')->run('first', 5);
    Sandbox::for('chat-2')->run('second');

    expect($fake->recorded())->toHaveCount(2)
        ->and($fake->recorded()[0])->toBeInstanceOf(RecordedCommand::class)
        ->and($fake->recorded()[0]->command)->toBe('first')
        ->and($fake->recorded()[0]->timeout)->toBe(5)
        ->and($fake->recorded()[1]->sessionKey->value)->toBe('chat-2')
        ->and($fake->recorded()[1]->timeout)->toBe(30)
        ->and($fake->sandboxes())->toHaveCount(2);
});

it('passes its assertions when they hold', function (): void {
    $fake = Sandbox::fake();

    $fake->assertNothingRan();

    Sandbox::for('chat-1')->run('python compare.py --fast');
    Sandbox::for('chat-1')->run('python compare.py --fast');
    Sandbox::for('chat-2')->run('ls');

    $fake->assertRan('python compare.py --fast')
        ->assertRan('python *')
        ->assertRan('ls', 'chat-2')
        ->assertRan(fn (RecordedCommand $command): bool => str_contains($command->command, '--fast') && $command->timeout === 30)
        ->assertNotRan('rm *')
        ->assertNotRan('ls', 'chat-1')
        ->assertRanTimes('python *', 2)
        ->assertRanTimes('ls', 0, 'chat-1')
        ->assertRanCount(3);
});

it('fails its assertions when they do not hold', function (Closure $assertion): void {
    $fake = Sandbox::fake();
    Sandbox::for('chat-1')->run('ls');

    expect(fn () => $assertion($fake))->toThrow(AssertionFailedError::class);
})->with([
    'assertRan' => [fn (FakeSandboxDriver $fake) => $fake->assertRan('python *')],
    'assertRan for another session' => [fn (FakeSandboxDriver $fake) => $fake->assertRan('ls', 'chat-2')],
    'assertRan with a truth test' => [fn (FakeSandboxDriver $fake) => $fake->assertRan(fn (): bool => false)],
    'assertNotRan' => [fn (FakeSandboxDriver $fake) => $fake->assertNotRan('ls')],
    'assertRanTimes' => [fn (FakeSandboxDriver $fake) => $fake->assertRanTimes('ls', 2)],
    'assertNothingRan' => [fn (FakeSandboxDriver $fake) => $fake->assertNothingRan()],
    'assertRanCount' => [fn (FakeSandboxDriver $fake) => $fake->assertRanCount(2)],
]);

it('can fail commands the script does not answer', function (): void {
    Sandbox::fake(['ls' => 'ok'])->preventStrayCommands();

    expect(Sandbox::for('chat-1')->run('ls')->stdout)->toBe('ok');

    Sandbox::for('chat-1')->run('curl example.com');
})->throws(SandboxException::class, 'without a scripted result');
