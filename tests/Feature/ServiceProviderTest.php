<?php

declare(strict_types=1);

use Illuminate\Support\ServiceProvider;
use RefinePhp\LaravelAiSandbox\Facades\Sandbox;
use RefinePhp\LaravelAiSandbox\LaravelAiSandboxServiceProvider;
use RefinePhp\LaravelAiSandbox\SandboxManager;

it('publishes its configuration file', function (): void {
    $paths = ServiceProvider::pathsToPublish(LaravelAiSandboxServiceProvider::class, 'ai-sandbox-config');

    expect($paths)->toHaveCount(1)
        ->and(array_key_first($paths))->toBeFile()
        ->and(array_values($paths)[0])->toBe(config_path('ai-sandbox.php'));
});

it('ships locked-down defaults', function (): void {
    $config = require __DIR__.'/../../config/ai-sandbox.php';

    expect($config['default'])->toBe('docker')
        ->and($config['workspace']['hash_keys'])->toBeFalse()
        ->and($config['timeout'])->toBe(['default' => 30, 'max' => 120])
        ->and($config['tool']['require_approval'])->toBeFalse()
        ->and($config['drivers']['docker'])->toMatchArray([
            'network' => 'none',
            'user' => '65534:65534',
            'memory' => '256m',
            'cpus' => '1',
            'pids_limit' => 64,
        ])
        ->and($config['drivers']['agentcore']['interpreter'])->toBe('aws.codeinterpreter.v1');
});

it('does not resolve the manager until it is needed', function (): void {
    expect(app()->resolved(SandboxManager::class))->toBeFalse();

    app()->terminate();

    expect(app()->resolved(SandboxManager::class))->toBeFalse()
        ->and(Sandbox::getDefaultDriver())->toBe('docker');
});
