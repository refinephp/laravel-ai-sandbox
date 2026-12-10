# Security Policy

## Reporting a vulnerability

Do not report security vulnerabilities through public GitHub issues. Use GitHub's private security advisory flow for this repository.

Include a minimal reproduction, affected versions, and impact, without production credentials, prompts, workspace files or command output.

## What this package is for

It lets a language model run shell commands. Treat every command as hostile: a model can be steered by a prompt, by a file a user uploaded, or by the output of an earlier command. The package's job is to keep those commands away from the application and its host. It does not make the commands themselves safe.

## What holds for every driver

- **Nothing from the host is passed in by default.** No environment variables, credentials, application secrets or host files reach a sandbox. The only data that enters is the command and the session's own workspace files.
- **Commands never run in the application's process or on its filesystem.** The command string goes to the sandbox as data. It is never interpolated into a host shell command: the Docker driver passes arguments as an array to `symfony/process`, and anything placed inside a sandbox-side script is quoted.
- **Limits are enforced by the driver, not requested from the model.** The time limit is clamped to `timeout.max`. Output is capped to `output_limit` bytes per stream before it is returned. Files over `workspace.max_file_size` are not copied.
- **Output is untrusted text.** It is size-capped and made valid UTF-8, and nothing else. It can contain instructions aimed at the model. Do not give the same agent tools that act on that text with more privilege than the sandbox has.
- **Workspace paths are confined to the session's folder.** Every path is normalised before it reaches the disk: `..` cannot climb above the workspace root, a leading slash means the workspace root, and paths with null bytes, control characters, backslashes or invalid UTF-8 are rejected. This applies to the SDK's file tools as well, because they are given the confined disk.
- **Session keys cannot escape the workspace prefix.** A key must be a single safe path segment, or is replaced by its SHA-256 digest when hashing is enabled.
- **Errors shown to the model carry no host details.** The underlying exception goes to Laravel's exception handler.

## What the package does not do

- **It does not authorise session keys.** Whoever can make the application call `Sandbox::for($key)` can read and change that key's workspace. Checking that the current user owns the chat is the application's job.
- **It does not vet workspace files.** Files written by a command are whatever the command produced. Treat them like user uploads: do not execute them on the host, and do not serve them from your application's origin as HTML.
- **It does not limit how many commands run**, how many sessions exist, or what they cost. Rate limiting belongs to the application.
- **It does not stop the model sharing files.** The default tool set includes the SDK's `GetFileUrl`, which returns a public or temporary URL for a workspace file when the disk supports it. Use `->withoutFileTools()` if that is not wanted.
- **It does not coordinate concurrent runs.** Two processes using the same session key at once each get a sandbox; the last one to save a file wins.

## Docker driver

What it isolates, with the default options:

- Separate process, mount, network, IPC and hostname namespaces from the host.
- No network at all (`--network none`).
- A read-only root filesystem. The only writable places are two in-memory filesystems, the workspace and `/tmp`, both size-limited and both counted against the memory limit.
- **Nothing is mounted from the host**, not even the workspace. Files move in and out as tar streams over `docker exec`.
- All Linux capabilities dropped, `no-new-privileges` set, and an unprivileged user (`65534:65534`).
- Memory, swap, CPU and process-count limits.
- A bounded lifetime: a container that is not cleaned up exits after `max_lifetime` seconds and is removed.
- Archives read back from the container are parsed as untrusted input: only regular files are accepted, and entry names go through the same path confinement as everything else.

What it does not isolate:

- **A container shares the host's kernel.** It is not a virtual machine. A kernel vulnerability, or a vulnerability in the container runtime, can let a command escape to the host. Docker's default seccomp and AppArmor or SELinux profiles reduce that risk; they do not remove it.
- **Access to the Docker daemon is root on the host.** The application needs that access to use this driver, so a compromise of the application is a compromise of the host. Prefer a dedicated host or VM for sandboxes over the machine that holds your data.
- User namespaces are not remapped unless the daemon is configured for it. Inside the container the user is unprivileged, but uid 65534 is the same uid on the host.
- A command can use all of its CPU and memory allowance for as long as its time limit lasts, and a process it leaves in the background keeps running, inside the same limits, until the container is removed at the end of the request or job.
- Changing `network` to anything but `none` lets commands reach whatever that network reaches, which can include the host, internal services and cloud metadata endpoints.

For workloads where a kernel boundary is not enough, set `runtime` to a sandboxed runtime such as gVisor's `runsc`, run the daemon inside a dedicated virtual machine, or use a driver that provides hardware virtualisation.

## AgentCore driver

What it isolates:

- Commands run in Amazon Bedrock AgentCore Code Interpreter sessions, on AWS infrastructure, not on the application's host. The isolation between sessions and from AWS's hosts is provided and documented by AWS; this package adds nothing to it and has not assessed it.
- The application needs no container runtime and no privileged access to its own host.
- The driver sends the command and the session's workspace files, nothing else. The AWS credentials the application uses to call the API are not sent into the session.

What it does not isolate:

- **Network access is decided by the interpreter you point it at, not by this package.** AWS documents `SANDBOX` mode as limited access to AWS services including Amazon S3, which is not an air gap. `PUBLIC` mode has internet access. The network mode of the AWS-managed default interpreter has not been verified here; create your own interpreter to be sure of it.
- **The interpreter's execution role is available to every command.** Anything the role may do, the model may do.
- Workspace files leave your storage and are sent to AWS for the life of the session.
- If the application dies without stopping a session, the session keeps running, and is billed, until `session_timeout` passes.
- The in-sandbox time limit depends on a `timeout` program in the interpreter's image. Without one, the only limit is the driver's deadline on the API call, after which the session is stopped.

This driver has been tested against a mocked client only. It has not been run against the live service.

## Fake driver

`Sandbox::fake()` executes nothing. It is for tests and isolates nothing, because there is nothing to isolate.
