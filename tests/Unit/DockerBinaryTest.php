<?php

declare(strict_types=1);

use RefinePhp\LaravelAiSandbox\Data\SessionKey;
use RefinePhp\LaravelAiSandbox\Drivers\Docker\DockerBinary;
use RefinePhp\LaravelAiSandbox\Drivers\Docker\DockerDriver;
use RefinePhp\LaravelAiSandbox\Drivers\Docker\DockerOptions;
use RefinePhp\LaravelAiSandbox\Drivers\Docker\DockerSandbox;
use RefinePhp\LaravelAiSandbox\Exceptions\SandboxUnavailableException;
use Symfony\Component\Process\ExecutableFinder;

/*
 * None of these tests need Docker. The finder is mocked, or searches a
 * temporary directory holding a fake `docker` script.
 */

beforeEach(function (): void {
    $this->directory = sys_get_temp_dir().'/ai-sandbox-docker-binary-'.bin2hex(random_bytes(6));
    mkdir($this->directory);
    $this->path = getenv('PATH');
});

afterEach(function (): void {
    putenv($this->path === false ? 'PATH' : 'PATH='.$this->path);

    foreach (glob($this->directory.'/*') ?: [] as $file) {
        unlink($file);
    }

    rmdir($this->directory);
});

/**
 * Write an executable shell script and return its path.
 */
function fakeDockerScript(string $directory, string $body, string $name = 'docker'): string
{
    $path = $directory.'/'.$name;
    file_put_contents($path, "#!/bin/sh\n{$body}\n");
    chmod($path, 0755);

    return $path;
}

function catchSandboxFailure(Closure $callback): SandboxUnavailableException
{
    try {
        $callback();
    } catch (SandboxUnavailableException $exception) {
        return $exception;
    }

    throw new RuntimeException('Expected a SandboxUnavailableException.');
}

it('searches the usual Docker install locations after PATH', function (): void {
    expect(DockerBinary::defaultDirectories('/Users/dev'))->toBe([
        '/usr/local/bin',
        '/opt/homebrew/bin',
        '/Applications/Docker.app/Contents/Resources/bin',
        '/Users/dev/.docker/bin',
    ])
        ->and(DockerBinary::defaultDirectories('/home/dev/'))->toContain('/home/dev/.docker/bin')
        ->and(DockerBinary::defaultDirectories(null))->not->toContain('/.docker/bin')->toHaveCount(3)
        ->and(DockerBinary::defaultDirectories(''))->toHaveCount(3);
});

it('resolves a bare command name through the finder with the fallback directories', function (): void {
    $finder = Mockery::mock(ExecutableFinder::class);
    $finder->shouldReceive('find')->once()->with('docker', null, ['/first', '/second'])->andReturn('/second/docker');

    expect((new DockerBinary($finder, ['/first', '/second']))->resolve('docker'))->toBe('/second/docker');
});

it('uses a path as given without searching', function (string $binary): void {
    $finder = Mockery::mock(ExecutableFinder::class);
    $finder->shouldNotReceive('find');

    expect((new DockerBinary($finder, ['/first']))->resolve($binary))->toBe($binary);
})->with([
    'absolute path' => ['/usr/local/bin/docker'],
    'missing absolute path' => ['/nowhere/docker'],
    'relative path' => ['bin/docker'],
]);

it('finds docker in a fallback directory when PATH leaves it out', function (): void {
    $docker = fakeDockerScript($this->directory, 'exit 0');
    mkdir($empty = $this->directory.'/empty-path');

    // The minimal PATH a web server might run PHP with.
    putenv("PATH={$empty}");

    try {
        expect((new DockerBinary(new ExecutableFinder, [$this->directory]))->resolve('docker'))->toBe($docker);
    } finally {
        rmdir($empty);
    }
});

it('explains how to configure the binary when it cannot be found', function (): void {
    $finder = Mockery::mock(ExecutableFinder::class);
    $finder->shouldReceive('find')->andReturnNull();

    $exception = catchSandboxFailure(fn () => (new DockerBinary($finder, []))->resolve('docker'));

    expect($exception->getMessage())
        ->toContain('docker executable [docker] was not found or could not be run')
        ->toContain('ai-sandbox.drivers.docker.binary')
        ->toContain('AI_SANDBOX_DOCKER_BINARY')
        ->not->toBe('The Docker sandbox could not be started.');
});

it('reports a missing binary when the driver starts a sandbox', function (): void {
    $finder = Mockery::mock(ExecutableFinder::class);
    $finder->shouldReceive('find')->andReturnNull();

    $driver = new DockerDriver(new DockerOptions, 20_000, new DockerBinary($finder, []));

    expect(catchSandboxFailure(fn () => $driver->start(SessionKey::strict('chat-1')))->getMessage())
        ->toContain('AI_SANDBOX_DOCKER_BINARY');
});

it('resolves the binary once per driver and runs the resolved path', function (): void {
    $docker = fakeDockerScript($this->directory, 'echo "Error response from daemon: fake docker ran" >&2; exit 1');

    $finder = Mockery::mock(ExecutableFinder::class);
    $finder->shouldReceive('find')->once()->with('docker', null, [$this->directory])->andReturn($docker);

    $driver = new DockerDriver(new DockerOptions, 20_000, new DockerBinary($finder, [$this->directory]));

    $driver->start(SessionKey::strict('chat-1'));
    $sandbox = $driver->start(SessionKey::strict('chat-2'));

    $exception = catchSandboxFailure(fn () => $sandbox->run('ls', 5));

    expect($exception->getMessage())->toBe('The Docker sandbox could not be started.')
        ->and($exception->getPrevious()?->getMessage())->toContain('fake docker ran');
});

it('explains how to configure the binary when running it fails with command not found', function (): void {
    $sandbox = new DockerSandbox(new DockerOptions(binary: $this->directory.'/missing-docker'), SessionKey::strict('chat-1'), 20_000);

    $exception = catchSandboxFailure(fn () => $sandbox->run('ls', 5));

    expect($exception->getMessage())
        ->toContain("docker executable [{$this->directory}/missing-docker] was not found or could not be run")
        ->toContain('ai-sandbox.drivers.docker.binary')
        ->toContain('AI_SANDBOX_DOCKER_BINARY')
        ->and($exception->getPrevious()?->getMessage())->toMatch('/exited with code 12[67]/');
});

it('keeps the generic failure when the daemon itself answers 127', function (): void {
    $docker = fakeDockerScript($this->directory, 'echo \'docker: Error response from daemon: exec: "sleep": executable file not found in $PATH\' >&2; exit 127');

    $sandbox = new DockerSandbox(new DockerOptions(binary: $docker), SessionKey::strict('chat-1'), 20_000);

    $exception = catchSandboxFailure(fn () => $sandbox->run('ls', 5));

    expect($exception->getMessage())->toBe('The Docker sandbox could not be started.')
        ->and($exception->getPrevious()?->getMessage())->toContain('exited with code 127');
});

it('explains how to configure the binary when the shell answers command not found', function (): void {
    $docker = fakeDockerScript($this->directory, 'echo "sh: line 0: exec: docker: not found" >&2; exit 127');

    $sandbox = new DockerSandbox(new DockerOptions(binary: $docker), SessionKey::strict('chat-1'), 20_000);

    expect(catchSandboxFailure(fn () => $sandbox->run('ls', 5))->getMessage())
        ->toContain('ai-sandbox.drivers.docker.binary')
        ->toContain('AI_SANDBOX_DOCKER_BINARY');
});
