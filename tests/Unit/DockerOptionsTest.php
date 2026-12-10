<?php

declare(strict_types=1);

use RefinePhp\LaravelAiSandbox\Drivers\Docker\DockerOptions;
use RefinePhp\LaravelAiSandbox\Exceptions\SandboxConfigurationException;

it('starts containers locked down by default', function (): void {
    $command = (new DockerOptions)->runCommand('ai-sandbox-test');
    $line = implode(' ', $command);

    expect($command[0])->toBe('docker')
        ->and($line)->toContain('--network none')
        ->and($line)->toContain('--read-only')
        ->and($line)->toContain('--cap-drop ALL')
        ->and($line)->toContain('--security-opt no-new-privileges')
        ->and($line)->toContain('--user 65534:65534')
        ->and($line)->toContain('--memory 256m')
        ->and($line)->toContain('--memory-swap 256m')
        ->and($line)->toContain('--cpus 1')
        ->and($line)->toContain('--pids-limit 64')
        ->and($line)->toContain('--tmpfs /workspace:rw,exec,nosuid,nodev,size=64m,mode=1777')
        ->and($line)->toContain('--workdir /workspace')
        ->and($line)->toContain('--rm')
        ->and($line)->toEndWith('--entrypoint sleep alpine:3.24 3600');
});

it('never mounts anything from the host or passes host environment in', function (): void {
    putenv('AI_SANDBOX_TEST_SECRET=leaked');

    $command = (new DockerOptions)->runCommand('ai-sandbox-test');

    expect($command)->not->toContain('--volume')
        ->not->toContain('-v')
        ->not->toContain('--mount')
        ->not->toContain('--env-file')
        ->not->toContain('--privileged')
        ->and(implode(' ', $command))->not->toContain('leaked')
        ->and(array_values(array_filter($command, fn (string $argument): bool => str_contains($argument, '='))))->toBe([
            'ai-sandbox=1',
            '/workspace:rw,exec,nosuid,nodev,size=64m,mode=1777',
            '/tmp:rw,noexec,nosuid,nodev,size=16m,mode=1777',
            'HOME=/tmp',
        ]);

    putenv('AI_SANDBOX_TEST_SECRET');
});

it('reads its options from configuration', function (): void {
    $options = DockerOptions::fromConfig([
        'image' => 'python:3.13-alpine',
        'network' => 'bridge',
        'memory' => '1g',
        'cpus' => 0.5,
        'pids_limit' => '128',
        'runtime' => 'runsc',
        'workspace_size' => '512m',
        'shell' => 'bash',
        'binary' => null,
    ]);

    $line = implode(' ', $options->runCommand('name'));

    expect($options->binary)->toBe('docker')
        ->and($options->shell)->toBe('bash')
        ->and($line)->toContain('--network bridge')
        ->and($line)->toContain('--memory 1g --memory-swap 1g')
        ->and($line)->toContain('--cpus 0.5')
        ->and($line)->toContain('--pids-limit 128')
        ->and($line)->toContain('--runtime runsc')
        ->and($line)->toContain('size=512m')
        ->and($line)->toContain('python:3.13-alpine');
});

it('copies every option except the binary', function (): void {
    $options = new DockerOptions(image: 'python:3.13-alpine', network: 'bridge', memory: '1g', runtime: 'runsc', maxLifetime: 600);
    $copy = $options->withBinary('/usr/local/bin/docker');

    expect($copy->binary)->toBe('/usr/local/bin/docker')
        ->and($options->binary)->toBe('docker')
        ->and(array_slice($copy->runCommand('name'), 1))->toBe(array_slice($options->runCommand('name'), 1));
});

it('rejects options that could change what the command line means', function (array $options): void {
    new DockerOptions(...$options);
})->with([
    'image that is an option' => [['image' => '--privileged']],
    'empty image' => [['image' => '']],
    'network that is an option' => [['network' => '-v=/:/host']],
    'user that is an option' => [['user' => '--volume=/:/host']],
    'relative workspace path' => [['workspacePath' => 'workspace']],
    'workspace path with mount options' => [['workspacePath' => '/workspace:exec,/host']],
    'workspace path with traversal' => [['workspacePath' => '/workspace/../etc']],
    'memory with options' => [['memory' => '256m --privileged']],
    'workspace size with options' => [['workspaceSize' => '64m,exec,suid']],
    'cpus' => [['cpus' => 'all']],
    'shell with arguments' => [['shell' => 'sh -c evil']],
    'pids limit' => [['pidsLimit' => 0]],
])->throws(SandboxConfigurationException::class);
