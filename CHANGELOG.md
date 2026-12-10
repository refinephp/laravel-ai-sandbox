# Changelog

All notable changes to Laravel AI Sandbox will be documented in this file.

## [Unreleased]

## [0.1.1] - 2026-12-10

### Fixed

- The bash tool's `timeout_seconds` argument is now required and nullable instead of optional, so the tool schema is accepted by OpenAI strict function calling. `null` and a missing value both use the default timeout.
- The Docker driver now finds `docker` when PHP runs with a minimal `PATH`, as under PHP-FPM, Laravel Herd or Valet. When the `binary` option is a bare command name, it is resolved once to a full path by searching `PATH` and then `/usr/local/bin`, `/opt/homebrew/bin`, `/Applications/Docker.app/Contents/Resources/bin` and `~/.docker/bin`. A configured path is used as given.
- When the docker executable cannot be found or run, the Docker driver throws a `SandboxUnavailableException` that names the `ai-sandbox.drivers.docker.binary` option and the `AI_SANDBOX_DOCKER_BINARY` variable. It no longer gives only a generic "could not be started" message.

## [0.1.0] - 2026-12-09

### Added

- `BashTool`, a Laravel AI SDK tool named `bash` that runs a shell command in a sandbox and returns the exit code, stdout and stderr as text. It never throws, caps its output, and supports the SDK's approval flow.
- `SandboxTools::for($sessionKey)`, which returns the bash tool together with the SDK's read-only or writable file tools bound to the session's workspace.
- A workspace per session key, stored on a Laravel filesystem disk and copied into and out of the sandbox around every command, including binary files and deletions.
- A path-confined workspace disk and validated or hashed session keys.
- The `Sandbox` facade and `SandboxManager`, with `for()`, `workspace()`, `driver()`, `extend()`, `fake()` and `stopAll()`.
- A `docker` driver that runs each session in a locked-down container with nothing mounted from the host.
- An `agentcore` driver for Amazon Bedrock AgentCore Code Interpreter, tested against a mocked client.
- `Sandbox::fake()` with scripted results, recorded commands and assertions.
- The `MountsWorkspace` contract, so a future driver can declare that its workspace is already mounted and skip copying.
- Publishable configuration, package discovery, and security documentation describing what each driver does and does not isolate.
- Pest, PHPStan, Pint, and a GitHub Actions matrix covering PHP, Laravel and `laravel/ai` versions plus an opt-in Docker job.
