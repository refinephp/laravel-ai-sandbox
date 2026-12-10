<?php

declare(strict_types=1);

use Illuminate\Support\Env;

return [

    /*
    |--------------------------------------------------------------------------
    | Default Sandbox Driver
    |--------------------------------------------------------------------------
    |
    | The driver used when a sandbox is requested without naming one. It must
    | match a key of the "drivers" array below.
    |
    */

    'default' => Env::get('AI_SANDBOX_DRIVER', 'docker'),

    /*
    |--------------------------------------------------------------------------
    | Workspace
    |--------------------------------------------------------------------------
    |
    | Each session's files are kept on a Laravel filesystem disk under
    | "{prefix}/{session key}". A null disk means the default filesystem disk.
    |
    | Session keys must be safe path segments (letters, digits, dots,
    | underscores and dashes). Turn "hash_keys" on to accept any key and store
    | the workspace under the key's SHA-256 digest instead.
    |
    | Files larger than "max_file_size" bytes are not copied into or out of a
    | sandbox, and a workspace with more than "max_files" files is not copied.
    |
    */

    'workspace' => [
        'disk' => Env::get('AI_SANDBOX_DISK'),
        'prefix' => Env::get('AI_SANDBOX_PREFIX', 'ai-sandbox/workspaces'),
        'hash_keys' => false,
        'max_file_size' => 25 * 1024 * 1024,
        'max_files' => 1000,
    ],

    /*
    |--------------------------------------------------------------------------
    | Limits
    |--------------------------------------------------------------------------
    |
    | "timeout.default" is how many seconds a command may run when the model
    | does not ask for a limit, and "timeout.max" is the most it can ask for.
    | "output_limit" is how many bytes of stdout, and of stderr, are returned
    | to the model; the middle of longer output is replaced by a marker.
    |
    */

    'timeout' => [
        'default' => 30,
        'max' => 120,
    ],

    'output_limit' => 20_000,

    /*
    |--------------------------------------------------------------------------
    | Bash Tool
    |--------------------------------------------------------------------------
    |
    | When "require_approval" is true the bash tool asks for human approval
    | before every command, using the Laravel AI SDK's approval flow.
    |
    */

    'tool' => [
        'require_approval' => false,
    ],

    /*
    |--------------------------------------------------------------------------
    | Sandbox Drivers
    |--------------------------------------------------------------------------
    |
    | Each entry is one way to run a sandbox. The "driver" key picks the
    | implementation, so the same implementation can be configured more than
    | once under different names, for example with different images.
    |
    */

    'drivers' => [

        'docker' => [
            'driver' => 'docker',
            'binary' => Env::get('AI_SANDBOX_DOCKER_BINARY', 'docker'),
            'image' => Env::get('AI_SANDBOX_DOCKER_IMAGE', 'alpine:3.24'),
            'network' => Env::get('AI_SANDBOX_DOCKER_NETWORK', 'none'),
            'memory' => Env::get('AI_SANDBOX_DOCKER_MEMORY', '256m'),
            'cpus' => Env::get('AI_SANDBOX_DOCKER_CPUS', '1'),
            'pids_limit' => 64,
            'user' => '65534:65534',
            'workspace_path' => '/workspace',
            'workspace_size' => Env::get('AI_SANDBOX_DOCKER_WORKSPACE_SIZE', '64m'),
            'tmp_size' => '16m',
            'shell' => 'sh',
            'runtime' => Env::get('AI_SANDBOX_DOCKER_RUNTIME'),
            'start_timeout' => 120,
            'max_lifetime' => 3600,
        ],

        'agentcore' => [
            'driver' => 'agentcore',
            'region' => Env::get('AI_SANDBOX_AGENTCORE_REGION', Env::get('AWS_DEFAULT_REGION')),
            'interpreter' => Env::get('AI_SANDBOX_AGENTCORE_INTERPRETER', 'aws.codeinterpreter.v1'),
            'session_timeout' => 900,
            'workspace_path' => 'workspace',
            'shell' => 'sh',
            'client' => [],
        ],

    ],

];
