<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Tools\Request;
use RefinePhp\LaravelAiSandbox\Data\SessionKey;
use RefinePhp\LaravelAiSandbox\Drivers\Docker\DockerDriver;
use RefinePhp\LaravelAiSandbox\Drivers\Docker\DockerOptions;
use RefinePhp\LaravelAiSandbox\Drivers\Docker\DockerSandbox;
use RefinePhp\LaravelAiSandbox\Exceptions\SandboxUnavailableException;
use RefinePhp\LaravelAiSandbox\Facades\Sandbox;
use RefinePhp\LaravelAiSandbox\SandboxTools;
use Symfony\Component\Process\Process;

/*
 * These tests start real containers. They are skipped unless
 * AI_SANDBOX_DOCKER_TESTS=1 is set: run them with `composer test:docker`.
 */

beforeEach(function (): void {
    requiresDocker();

    Storage::fake('workspaces');

    config()->set('ai-sandbox.default', 'docker');
    config()->set('ai-sandbox.drivers.docker.image', getenv('AI_SANDBOX_DOCKER_TEST_IMAGE') ?: 'alpine:3.24');
});

afterEach(function (): void {
    foreach (startedDockerSandboxes() as $sandbox) {
        $sandbox->stop();
    }

    Sandbox::stopAll();
});

/**
 * @return list<DockerSandbox>
 */
function startedDockerSandboxes(?DockerSandbox $started = null): array
{
    static $sandboxes = [];

    if ($started !== null) {
        $sandboxes[] = $started;

        return $sandboxes;
    }

    [$all, $sandboxes] = [$sandboxes, []];

    return $all;
}

function dockerSandbox(array $options = [], int $outputLimit = 20_000): DockerSandbox
{
    $options['image'] ??= getenv('AI_SANDBOX_DOCKER_TEST_IMAGE') ?: 'alpine:3.24';

    $sandbox = (new DockerDriver(new DockerOptions(...$options), $outputLimit))->start(SessionKey::strict('docker-test'));

    startedDockerSandboxes($sandbox);

    return $sandbox;
}

it('runs a command and reports its exit code, stdout and stderr', function (): void {
    $result = dockerSandbox()->run('echo out; echo err >&2; exit 3', 10);

    expect($result->exitCode)->toBe(3)
        ->and($result->stdout)->toBe("out\n")
        ->and($result->stderr)->toBe("err\n")
        ->and($result->timedOut)->toBeFalse()
        ->and($result->truncated)->toBeFalse();
})->group('docker');

it('runs as an unprivileged user with no network, a read-only root and no host environment', function (): void {
    putenv('AI_SANDBOX_TEST_SECRET=leaked');

    $sandbox = dockerSandbox();

    expect($sandbox->run('id -u', 10)->stdout)->toBe("65534\n")
        ->and($sandbox->run('pwd', 10)->stdout)->toBe("/workspace\n")
        ->and($sandbox->run('touch /etc/x', 10)->exitCode)->not->toBe(0)
        ->and($sandbox->run('touch /workspace/ok /tmp/ok', 10)->exitCode)->toBe(0)
        ->and($sandbox->run('env', 10)->stdout)->not->toContain('AI_SANDBOX_TEST_SECRET')
        ->and($sandbox->run('wget -q -T 3 -O - http://1.1.1.1 2>&1; echo "wget=$?"', 15)->stdout)->not->toContain('wget=0')
        ->and($sandbox->run('ls /sys/class/net', 10)->stdout)->not->toContain('eth')
        ->and($sandbox->run('grep -c "^CapEff:\s*0000000000000000$" /proc/self/status', 10)->stdout)->toBe("1\n");

    putenv('AI_SANDBOX_TEST_SECRET');
})->group('docker');

it('kills a command that runs past its time limit and keeps the sandbox usable', function (): void {
    $sandbox = dockerSandbox();

    $result = $sandbox->run('echo started; sleep 30; echo finished', 2);

    expect($result->timedOut)->toBeTrue()
        ->and($result->exitCode)->toBe(124)
        ->and($result->stdout)->toBe("started\n")
        ->and($result->durationMs)->toBeLessThan(8000)
        ->and($sandbox->isRunning())->toBeTrue()
        ->and($sandbox->run('echo again', 10)->stdout)->toBe("again\n");
})->group('docker');

it('destroys the container when a command outlives the in-sandbox time limit', function (): void {
    $sandbox = dockerSandbox();
    $sandbox->run('true', 10);
    $name = (string) $sandbox->containerName();

    // Freezing the container stops the in-sandbox timer too, so only the
    // driver's own hard deadline is left to end the command.
    $pause = new Process(['sh', '-c', 'sleep 1; docker pause '.escapeshellarg($name)]);
    $pause->start();

    $result = $sandbox->run('sleep 20; echo finished', 2);
    $pause->wait();

    exec('docker inspect '.escapeshellarg($name).' 2>&1', $output, $code);

    expect($result->timedOut)->toBeTrue()
        ->and($result->exitCode)->toBe(124)
        ->and($result->stdout)->not->toContain('finished')
        ->and($sandbox->isRunning())->toBeFalse()
        ->and($code)->not->toBe(0);
})->group('docker');

it('leaves a background process no way to outlive the sandbox', function (): void {
    $sandbox = dockerSandbox();

    $result = $sandbox->run('(trap "" TERM; while :; do sleep 1; done) & wait', 1);

    expect($result->timedOut)->toBeTrue()
        ->and($sandbox->run('echo still-usable', 10)->stdout)->toBe("still-usable\n");

    $name = (string) $sandbox->containerName();
    $sandbox->stop();
    exec('docker inspect '.escapeshellarg($name).' 2>&1', $output, $code);

    expect($code)->not->toBe(0);
})->group('docker');

it('caps output and marks the result as truncated', function (): void {
    $result = dockerSandbox(outputLimit: 1000)->run('i=0; while [ $i -lt 2000 ]; do echo "line $i"; i=$((i+1)); done', 20);

    expect($result->truncated)->toBeTrue()
        ->and(strlen($result->stdout))->toBeLessThan(1200)
        ->and($result->stdout)->toStartWith("line 0\n")
        ->and($result->stdout)->toEndWith("line 1999\n")
        ->and($result->stdout)->toContain('output truncated');
})->group('docker');

it('limits how much the workspace directory can hold', function (): void {
    $result = dockerSandbox(['workspaceSize' => '8m'])
        ->run('dd if=/dev/zero of=/workspace/big bs=1M count=64 2>&1; echo "dd=$?"', 30);

    expect($result->stdout)->not->toContain('dd=0');
})->group('docker');

it('enforces the memory limit', function (): void {
    // tail has to hold 150 MB in memory, which a 64 MB container cannot do.
    $result = dockerSandbox(['memory' => '64m'])
        ->run('head -c 200000000 /dev/zero | tail -c 150000000 | wc -c', 30);

    expect(trim($result->stdout))->not->toBe('150000000');
})->group('docker');

it('moves text, binary, nested and oddly named files in and out', function (): void {
    $sandbox = dockerSandbox();
    $binary = random_bytes(70_000);
    $long = str_repeat('deep/', 30).'file.txt';

    $sandbox->writeFiles([
        'a.txt' => "hello\n",
        'dir/sub/b.bin' => $binary,
        'we ird\'name "q" $x.txt' => 'odd',
        '-dash.txt' => 'dash',
        $long => 'long',
        'empty' => '',
    ]);

    $listed = $sandbox->listFiles();

    expect(array_keys($listed))->toEqualCanonicalizing(['a.txt', 'dir/sub/b.bin', 'we ird\'name "q" $x.txt', '-dash.txt', $long, 'empty'])
        ->and($listed['dir/sub/b.bin']->size)->toBe(70_000)
        ->and($sandbox->run('cat a.txt', 10)->stdout)->toBe("hello\n");

    $read = $sandbox->readFiles([...array_keys($listed), 'missing.txt']);

    expect($read['dir/sub/b.bin'])->toBe($binary)
        ->and($read['we ird\'name "q" $x.txt'])->toBe('odd')
        ->and($read['-dash.txt'])->toBe('dash')
        ->and($read[$long])->toBe('long')
        ->and($read['empty'])->toBe('')
        ->and($read)->not->toHaveKey('missing.txt');

    $before = $listed['a.txt']->fingerprint;
    $sandbox->run('printf "HELLO\n" > a.txt', 10);
    expect($sandbox->listFiles()['a.txt']->fingerprint)->not->toBe($before);

    $sandbox->deleteFiles(['a.txt', '-dash.txt', 'missing.txt']);
    expect($sandbox->listFiles())->not->toHaveKey('a.txt')->not->toHaveKey('-dash.txt');
})->group('docker');

it('does not list symbolic links or follow them out of the workspace', function (): void {
    $sandbox = dockerSandbox();
    $sandbox->run('ln -s /etc/passwd link; ln -s /etc etcdir; echo real > real.txt', 10);

    expect(array_keys($sandbox->listFiles()))->toBe(['real.txt']);
})->group('docker');

it('reads both names of a hard-linked file', function (): void {
    $sandbox = dockerSandbox();
    $sandbox->run('echo shared > first.txt; ln first.txt second.txt', 10);

    expect($sandbox->readFiles(['first.txt', 'second.txt', 'missing.txt']))
        ->toEqualCanonicalizing(['first.txt' => "shared\n", 'second.txt' => "shared\n"]);
})->group('docker');

it('removes the container when stopped', function (): void {
    $sandbox = dockerSandbox();
    $sandbox->run('true', 10);
    $name = $sandbox->containerName();

    expect($name)->toStartWith('ai-sandbox-docker-test-');

    $sandbox->stop();
    exec('docker inspect '.escapeshellarg((string) $name).' 2>&1', $output, $code);

    expect($code)->not->toBe(0)
        ->and($sandbox->isRunning())->toBeFalse();
})->group('docker');

it('reports an unavailable sandbox when the image cannot be started', function (): void {
    dockerSandbox(['image' => 'ai-sandbox-test/does-not-exist:0', 'startTimeout' => 60])->run('true', 5);
})->throws(SandboxUnavailableException::class)->group('docker');

it('keeps a workspace across sandboxes through the facade', function (): void {
    $disk = Sandbox::for('chat-1')->workspace()->disk();
    $disk->put('input/data.csv', "a,b\n1,2\n");
    $disk->put('image.bin', $binary = random_bytes(5000));

    $first = Sandbox::for('chat-1')->run('wc -l < input/data.csv; cp image.bin copy.bin; echo done > out/result.txt 2>/dev/null || (mkdir out && echo done > out/result.txt); rm input/data.csv');

    expect($first->exitCode)->toBe(0)
        ->and(trim($first->stdout))->toBe('2')
        ->and($disk->get('out/result.txt'))->toBe("done\n")
        ->and($disk->get('copy.bin'))->toBe($binary)
        ->and($disk->exists('input/data.csv'))->toBeFalse();

    // A brand new sandbox for the same key sees the same files.
    Sandbox::stopAll();

    $second = Sandbox::for('chat-1')->run('cat out/result.txt; ls');

    expect($second->stdout)->toContain('done')
        ->and($second->stdout)->toContain('copy.bin')
        ->and($second->stdout)->not->toContain('input');

    // Another session never sees them.
    expect(trim(Sandbox::for('chat-2')->run('ls -A | wc -l')->stdout))->toBe('0');
})->group('docker');

it('runs the bash tool end to end and saves what the command wrote', function (): void {
    $tool = SandboxTools::for('chat-3')->bash();

    $output = $tool->handle(new Request([
        'command' => 'echo hello > note.txt; cat note.txt; echo oops >&2; exit 2',
        'timeout_seconds' => 20,
    ]));

    expect($output)->toBe("exit_code: 2\nstdout:\nhello\nstderr:\noops")
        ->and(Sandbox::workspace('chat-3')->disk()->get('note.txt'))->toBe("hello\n");

    $timedOut = $tool->handle(new Request(['command' => 'sleep 30', 'timeout_seconds' => 1]));

    expect($timedOut)->toContain('exit_code: 124')->toContain('timed_out: true');
})->group('docker');
