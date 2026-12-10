<p align="center">
  <img src="art/logo.svg" alt="Laravel AI Sandbox" width="720">
</p>

<p align="center">
  <a href="https://packagist.org/packages/refinephp/laravel-ai-sandbox"><img src="https://img.shields.io/packagist/v/refinephp/laravel-ai-sandbox.svg?style=flat-square" alt="Latest version on Packagist"></a>
  <a href="https://github.com/refinephp/laravel-ai-sandbox/actions/workflows/tests.yml"><img src="https://img.shields.io/github/actions/workflow/status/refinephp/laravel-ai-sandbox/tests.yml?branch=main&label=tests&style=flat-square" alt="Tests"></a>
  <a href="https://packagist.org/packages/refinephp/laravel-ai-sandbox"><img src="https://img.shields.io/packagist/dt/refinephp/laravel-ai-sandbox.svg?style=flat-square" alt="Total downloads"></a>
  <a href="https://packagist.org/packages/refinephp/laravel-ai-sandbox"><img src="https://img.shields.io/packagist/php-v/refinephp/laravel-ai-sandbox.svg?style=flat-square" alt="PHP version"></a>
  <a href="LICENSE.md"><img src="https://img.shields.io/packagist/l/refinephp/laravel-ai-sandbox.svg?style=flat-square" alt="License"></a>
</p>

# Laravel AI Sandbox

A sandboxed bash tool and a persistent per-conversation workspace for [Laravel AI SDK](https://laravel.com/docs/13.x/ai-sdk) agents.

It gives an agent two things:

1. **A `bash` tool.** The model sends a shell command. The command runs in an isolated sandbox, never in your application's process, and the tool returns the exit code, stdout and stderr.
2. **A workspace folder per conversation.** Commands start in a workspace directory. The files in it are stored on a Laravel filesystem disk (S3 in production, for example) under a prefix tied to a session key such as a chat id. The sandbox is disposable; the folder is not. A new sandbox for the same key sees the same files.

```php
use RefinePhp\LaravelAiSandbox\SandboxTools;

public function tools(): iterable
{
    return SandboxTools::for($this->chat->id);
}
```

## Requirements and compatibility

- PHP 8.3 or newer
- Laravel 12 or 13
- `laravel/ai` 0.10.0 or newer, below 2.0
- For the `docker` driver: a Docker daemon the application can reach through the `docker` command
- For the `agentcore` driver: `aws/aws-sdk-php` and an AWS account with Amazon Bedrock AgentCore

The package only uses public Laravel AI contracts: `Tool`, `Approvable` and the `FileStorage` file tools. 0.10.0 is the floor because that release added `Approvable`.

## Installation

```bash
composer require refinephp/laravel-ai-sandbox
php artisan vendor:publish --tag=ai-sandbox-config
```

The service provider and the `Sandbox` facade are discovered automatically.

Pick the disk that stores workspaces in `.env`. Without it, the default filesystem disk is used:

```dotenv
AI_SANDBOX_DRIVER=docker
AI_SANDBOX_DISK=s3
```

## Give an agent a sandbox

`SandboxTools::for($sessionKey)` returns the `bash` tool plus the Laravel AI SDK's own read-only file tools (`ListFiles`, `ReadFile`, `FileExists`, `GetFileMetadata`, `GetFileUrl`), bound to that session's workspace.

```php
<?php

declare(strict_types=1);

namespace App\Ai\Agents;

use App\Models\Chat;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Promptable;
use RefinePhp\LaravelAiSandbox\SandboxTools;

final class DataAnalyst implements Agent, HasTools
{
    use Promptable;

    public function __construct(private readonly Chat $chat) {}

    public function instructions(): string
    {
        return 'You analyse the files in your workspace. Use the bash tool to run commands.';
    }

    public function tools(): iterable
    {
        return SandboxTools::for($this->chat->id);
    }
}
```

Choose which file tools come with it:

```php
SandboxTools::for($chat->id);                      // bash + read-only file tools
SandboxTools::for($chat->id)->writableFiles();     // bash + every file tool (write, delete, copy, ...)
SandboxTools::for($chat->id)->withoutFileTools();  // bash only
SandboxTools::for($chat->id)->bash();              // the BashTool instance itself
```

Combine it with your own tools by spreading it:

```php
return [...SandboxTools::for($this->chat->id), new LookupOrder];
```

Ask a human before every command runs, using the SDK's approval flow:

```php
SandboxTools::for($chat->id)->requireApproval('Runs a shell command');
```

Set `ai-sandbox.tool.require_approval` to `true` to make that the default, and call `->withoutApproval()` to opt a single agent out.

## The workspace

Put files in before the agent runs and read results afterwards. `disk()` is a Laravel filesystem disk scoped to the session's folder:

```php
use RefinePhp\LaravelAiSandbox\Facades\Sandbox;

Sandbox::workspace($chat->id)->disk()->put('uploads/data.xlsx', $contents);

// ... the agent runs ...

$report = Sandbox::workspace($chat->id)->disk()->get('report.csv');
$files = Sandbox::workspace($chat->id)->disk()->allFiles();
```

`Sandbox::workspace()` never starts a sandbox, so it is safe to call from a controller. You can also run commands yourself, without a model:

```php
$result = Sandbox::for($chat->id)->run('python compare.py', timeout: 60);

$result->exitCode;   // 0
$result->stdout;     // "12 rows differ\n"
$result->stderr;
$result->durationMs;
$result->truncated;  // true when output was cut to the size limit
$result->timedOut;   // true when the command was killed for running too long
```

### How files move

Files are copied, not mounted.

- **Before a command**, files that are new or changed on the disk are written into the sandbox's workspace directory, and files deleted from the disk are removed from it.
- **After a command**, files the command created or changed are written back to the disk, and files it deleted are deleted from the disk.

Things worth knowing:

- Only regular files are copied. Symbolic links, empty directories and special files stay in the sandbox.
- A file changed in both places during one command ends up with the sandbox's version.
- Files larger than `workspace.max_file_size` (25 MB by default) are skipped in both directions, and the model is told which ones. A workspace with more than `workspace.max_files` files (1000 by default) is not copied at all.
- File names containing control characters or backslashes are not copied.
- Change detection on the disk uses size, modification time and, on stores that report one, the entity tag. A file rewritten on a local disk with the same size within the same second as the previous copy can be missed.
- Two processes running commands for the same session key at the same time each have their own sandbox. The last one to save a file wins.

The seam for mounted storage is already there: a driver whose sandbox implements `RefinePhp\LaravelAiSandbox\Contracts\MountsWorkspace` declares that its workspace directory is the stored workspace, and all copying is skipped. No built-in driver does this yet.

### Session keys

The key ends up in storage paths and container names, so it is validated before anything is created. By default a key must be 1 to 128 characters, start with a letter or digit, and contain only letters, digits, dots, underscores and dashes. Integer ids, UUIDs and ULIDs all qualify. Anything else throws `InvalidSessionKeyException`.

To use arbitrary keys, set `ai-sandbox.workspace.hash_keys` to `true`. Workspaces are then stored under the SHA-256 digest of the key.

The package does not check who is allowed to use a key. Deciding that the current user may use a given chat's sandbox is your application's job.

## The bash tool

| Argument | Type | Notes |
|---|---|---|
| `command` | string, required | Passed to the shell as written. |
| `timeout_seconds` | integer or null, required | `null` (or a missing value) uses `timeout.default` (30). Clamped to `timeout.max` (120). |

Every argument is listed as required, and optional values are expressed as nullable, so the schema works with OpenAI's strict function calling.

The model receives plain text:

```text
exit_code: 1
stdout:
12 rows compared
stderr:
Traceback (most recent call last): ...
```

Extra lines appear when they apply: `timed_out: true`, `truncated: true`, and `note:` lines from the package, for example a file that was too large to save.

- **The tool never throws.** A command that fails, times out or cannot be started comes back as text, because an exception escaping a tool ends the whole agent run. Infrastructure failures are passed to Laravel's exception handler with `report()` and the model gets a short, generic message without host details.
- **Output is capped.** stdout and stderr are each limited to `output_limit` bytes (20,000 by default). The start and the end are kept and the middle is replaced by a marker that says how many bytes were omitted.
- **Output is always valid UTF-8**, whatever the command printed.
- Each call is a new shell. Environment variables and `cd` do not carry over between calls; files in the workspace do.

The Laravel AI SDK already dispatches `InvokingTool`, `ToolInvoked` and `ToolFailed` around every tool call, so listen to those for auditing. This package adds no events of its own.

## Drivers

### Docker

Each session gets its own container on the Docker daemon the application can reach. The defaults are the locked-down ones:

```bash
docker run --detach --rm --init --name ai-sandbox-<key>-<random> --label ai-sandbox=1 \
  --network none --read-only \
  --tmpfs /workspace:rw,exec,nosuid,nodev,size=64m,mode=1777 \
  --tmpfs /tmp:rw,noexec,nosuid,nodev,size=16m,mode=1777 \
  --cap-drop ALL --security-opt no-new-privileges \
  --user 65534:65534 --memory 256m --memory-swap 256m --cpus 1 --pids-limit 64 \
  --workdir /workspace --env HOME=/tmp \
  --entrypoint sleep alpine:3.24 3600
```

**One container per session, not one per command.** The container is started the first time a command runs, reused for the rest of the request or queued job, and removed when that work ends. The reasons:

- Nothing has to be mounted from the host. Files travel in and out as tar streams over `docker exec`, so the workspace lives in a size-limited in-memory filesystem inside the container. That also works when the application itself runs in a container or talks to a remote daemon, where bind-mount paths would not line up.
- Starting a container costs a few hundred milliseconds. An agent usually runs several commands per turn.
- Only changed files are copied on later commands.

A sandbox is never shared between sessions, and a container that is not cleaned up (a crashed worker, for example) exits by itself after `max_lifetime` seconds and is removed by `--rm`.

**Time limits are enforced twice.** Inside the container the command runs under `timeout`, which leaves the container usable for the next command. If the command is still running a few seconds after that, the driver removes the whole container; files that command wrote are then lost, files saved by earlier commands are not.

Options (`config/ai-sandbox.php`, `drivers.docker`):

| Option | Default | |
|---|---|---|
| `image` | `alpine:3.24` | Needs `sh`, `tar`, `find`, `cksum`, `cat`, `rm` and `sleep`. `timeout` is used when present. |
| `network` | `none` | Any Docker network mode. Anything but `none` gives commands network access. |
| `memory` | `256m` | Also the swap limit, so swap is not used. The workspace and `/tmp` count against it. |
| `cpus` | `1` | |
| `pids_limit` | `64` | |
| `user` | `65534:65534` | |
| `workspace_path` | `/workspace` | |
| `workspace_size` | `64m` | Size of the in-memory workspace. |
| `tmp_size` | `16m` | |
| `shell` | `sh` | Use `bash` for images that have it. |
| `runtime` | none | For example `runsc` to run under gVisor. |
| `start_timeout` | `120` | Seconds allowed for `docker run`, including a first image pull. |
| `max_lifetime` | `3600` | Seconds before an idle container exits by itself. |
| `binary` | `docker` | `AI_SANDBOX_DOCKER_BINARY`. A bare name is looked up on `PATH` and then in the usual install locations. A path is used as given. See [Docker under PHP-FPM](#docker-under-php-fpm-and-web-servers). |

The default image is small and has no Python. For a data-analysis agent, point `image` at one that has what you need. Configure the same driver more than once to offer several images:

```php
'drivers' => [
    'docker' => ['driver' => 'docker', /* ... */],
    'python' => ['driver' => 'docker', 'image' => 'python:3.13-alpine', 'memory' => '1g', 'workspace_size' => '256m'],
],
```

```php
SandboxTools::for($chat->id, driver: 'python');
```

With the default `network` of `none`, commands cannot install packages. Build an image that already contains them.

#### Docker under PHP-FPM and web servers

PHP-FPM and other web servers often run PHP with a minimal `PATH`. Laravel Herd and Valet on macOS are common examples. That `PATH` can leave out the directory `docker` is installed in, so the bash tool fails in a web request even though the same code works from a terminal or a queue worker started from one.

When `binary` is a bare command name such as the default `docker`, the driver resolves it to a full path once, the first time it starts a sandbox. It searches `PATH` and then these directories:

- `/usr/local/bin`
- `/opt/homebrew/bin`
- `/Applications/Docker.app/Contents/Resources/bin`
- `~/.docker/bin`

If docker is installed somewhere else, or cannot be found, starting a sandbox throws a `SandboxUnavailableException` that names this option, and the bash tool returns that message to the model. Set the full path to fix it:

```dotenv
AI_SANDBOX_DOCKER_BINARY=/usr/local/bin/docker
```

Run `which docker` in a terminal to find the path.

### AgentCore

The `agentcore` driver runs commands in [Amazon Bedrock AgentCore Code Interpreter](https://docs.aws.amazon.com/bedrock-agentcore/latest/devguide/code-interpreter-tool.html), a sandbox AWS manages and the application reaches over the AWS API. It needs no container runtime on the host, so it works from places such as ECS Fargate.

```bash
composer require aws/aws-sdk-php
```

```dotenv
AI_SANDBOX_DRIVER=agentcore
AI_SANDBOX_AGENTCORE_REGION=us-east-1
AI_SANDBOX_AGENTCORE_INTERPRETER=aws.codeinterpreter.v1
```

The client uses the AWS SDK's default credential chain. To supply your own client, bind `Aws\BedrockAgentCore\BedrockAgentCoreClient` in the container, or put client constructor arguments in `drivers.agentcore.client`. The credentials need permission for the four operations the driver calls: `StartCodeInterpreterSession`, `InvokeCodeInterpreter`, `GetCodeInterpreterSession` and `StopCodeInterpreterSession`.

A session is started on the first command, reused for the rest of the request or queued job, and stopped when that work ends. If the application dies first, AWS ends the session after `session_timeout` seconds (900 by default, 28,800 at most).

`aws.codeinterpreter.v1` is the interpreter AWS manages for every account. For production, create your own interpreter with `CreateCodeInterpreter` so that you choose its network mode and execution role:

- `SANDBOX` is the recommended network mode. AWS documents it as limited network access to AWS services, including Amazon S3. It is not the same as no network at all.
- `PUBLIC` gives commands internet access.
- `VPC` attaches the sandbox to your VPC.
- Whatever the execution role allows, commands in the sandbox can do. Give it nothing you would not give the model.

Options (`drivers.agentcore`):

| Option | Default | |
|---|---|---|
| `region` | `AWS_DEFAULT_REGION` | |
| `interpreter` | `aws.codeinterpreter.v1` | The code interpreter identifier. |
| `session_timeout` | `900` | Seconds, between 60 and 28,800. |
| `workspace_path` | `workspace` | A directory relative to the session's starting directory. |
| `shell` | `sh` | |
| `client` | `[]` | Extra arguments for the `BedrockAgentCoreClient` constructor. |

> **Status:** this driver is built and tested against a mocked AWS client, with requests validated against the service model that ships in the AWS SDK. It has not been run against the live service. The shape of the `readFiles` response and the starting directory shared by commands and file operations are the two assumptions to confirm first. See [SECURITY.md](SECURITY.md) for what the driver does and does not isolate.

### Your own driver

A driver starts sandboxes; a sandbox runs commands and moves files. Implement the two contracts and register the driver:

```php
use RefinePhp\LaravelAiSandbox\Contracts\Sandbox as SandboxContract;
use RefinePhp\LaravelAiSandbox\Contracts\SandboxDriver;
use RefinePhp\LaravelAiSandbox\Facades\Sandbox;

Sandbox::extend('my-vendor', fn ($app, array $config): SandboxDriver => new MyVendorDriver($config));
```

```php
'drivers' => [
    'hosted' => ['driver' => 'my-vendor', 'api_key' => env('MY_VENDOR_KEY')],
],
```

`Contracts\Sandbox` has eight methods: `run`, `writeFiles`, `readFiles`, `listFiles`, `deleteFiles`, `workspacePath`, `isRunning` and `stop`. The driver, not the caller, enforces the time limit passed to `run` and caps the output it returns.

## Testing

`Sandbox::fake()` replaces every driver with one that runs nothing, answers from a script and records what was asked. Fake the workspace disk as well, so tests do not write to real storage.

```php
use Illuminate\Support\Facades\Storage;
use RefinePhp\LaravelAiSandbox\Data\CommandResult;
use RefinePhp\LaravelAiSandbox\Facades\Sandbox;
use RefinePhp\LaravelAiSandbox\Testing\FakeSandbox;

Storage::fake('s3');

$sandbox = Sandbox::fake([
    'python compare.py' => '12 rows differ',                               // stdout of a successful command
    'pytest *' => new CommandResult(stderr: '1 failed', exitCode: 1),      // * is a wildcard
    'make' => [2, 'built'],                                                // one result per call, the last repeats
    'python report.py' => function (string $command, FakeSandbox $sandbox) {
        $sandbox->put('report.csv', "id,total\n1,10\n");                   // what the command "wrote"

        return 'report written';
    },
]);

// ... run the code under test ...

$sandbox->assertRan('python compare.py');
$sandbox->assertRan('pytest *', sessionKey: $chat->id);
$sandbox->assertRan(fn ($command) => $command->timeout === 60);
$sandbox->assertNotRan('rm *');
$sandbox->assertRanTimes('make', 2);
$sandbox->assertRanCount(5);
$sandbox->assertNothingRan();

expect(Sandbox::workspace($chat->id)->disk()->get('report.csv'))->toContain('1,10');
```

Commands the script does not answer succeed with empty output. Call `->preventStrayCommands()` to make them fail instead. A `Throwable` in the script is thrown, which is how to test an unavailable sandbox.

## Lifecycle

Sandboxes started during a request are stopped when the application terminates, and sandboxes started in a queued job are stopped when the job is processed or fails. Call `Sandbox::stopAll()` or `Sandbox::for($key)->stop()` to stop them earlier. Stopping a sandbox never removes workspace files.

To delete a workspace, delete its folder: `Sandbox::workspace($key)->disk()->deleteDirectory('')`.

## Configuration reference

| Key | Default | |
|---|---|---|
| `default` | `docker` | `AI_SANDBOX_DRIVER` |
| `workspace.disk` | default disk | `AI_SANDBOX_DISK` |
| `workspace.prefix` | `ai-sandbox/workspaces` | `AI_SANDBOX_PREFIX` |
| `workspace.hash_keys` | `false` | Store workspaces under the SHA-256 digest of the key. |
| `workspace.max_file_size` | `26214400` | Bytes. Larger files are not copied. |
| `workspace.max_files` | `1000` | |
| `timeout.default` | `30` | Seconds. |
| `timeout.max` | `120` | Seconds. |
| `output_limit` | `20000` | Bytes of stdout, and of stderr, returned to the model. |
| `tool.require_approval` | `false` | |
| `drivers.*` | | See [Drivers](#drivers). |

## Security

Read [SECURITY.md](SECURITY.md) before running untrusted workloads. In short: no host credentials, environment variables or secrets are passed into a sandbox; time, memory and output limits are enforced by the driver; workspace paths cannot leave the session's folder; and a Docker container shares the host's kernel, so it is a weaker boundary than a virtual machine.

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md).

## License

The MIT License. See [LICENSE.md](LICENSE.md).
