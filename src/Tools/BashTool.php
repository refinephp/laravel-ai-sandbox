<?php

declare(strict_types=1);

namespace RefinePhp\LaravelAiSandbox\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Concerns\InteractsWithApprovals;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use RefinePhp\LaravelAiSandbox\Exceptions\SandboxException;
use RefinePhp\LaravelAiSandbox\SandboxSession;
use Throwable;

/**
 * Lets a model run shell commands in a session's sandbox.
 *
 * Every failure is returned to the model as text. Nothing is ever thrown from
 * `handle()`, because an exception escaping a tool ends the whole agent run.
 */
final class BashTool implements Approvable, Tool
{
    use InteractsWithApprovals;

    /**
     * The longest command accepted, in bytes.
     */
    private const MAX_COMMAND_BYTES = 64 * 1024;

    public function __construct(
        private readonly SandboxSession $session,
        private readonly bool $approvalByDefault = false,
    ) {}

    /**
     * The name the model calls the tool by.
     */
    public function name(): string
    {
        return 'bash';
    }

    public function description(): string
    {
        return sprintf(
            'Run a shell command in an isolated sandbox and get back its exit code, stdout and stderr. '.
            'The command starts in the workspace directory: use relative paths, and expect files written there to '.
            'be saved and still present on later calls. Anything written outside the workspace directory may be lost. '.
            'Every call is a new shell, so environment variables and directory changes do not carry over, and the '.
            'sandbox may have no network access. A command is killed after %d seconds unless timeout_seconds asks '.
            'for longer (at most %d); pass null for timeout_seconds to use the default. Long output is truncated.',
            $this->session->defaultTimeout(),
            $this->session->maxTimeout(),
        );
    }

    public function handle(Request $request): string
    {
        try {
            $arguments = $request->all();
            $command = $arguments['command'] ?? null;

            if (! is_string($command) || trim($command) === '') {
                return 'Error: the "command" argument is required and must be a non-empty string.';
            }

            if (strlen($command) > self::MAX_COMMAND_BYTES) {
                return 'Error: the command is longer than '.self::MAX_COMMAND_BYTES.' bytes. Write a script to a file in the workspace and run that instead.';
            }

            $timeout = $arguments['timeout_seconds'] ?? null;

            return $this->session
                ->run($command, is_numeric($timeout) ? (int) $timeout : null)
                ->toToolOutput();
        } catch (SandboxException $exception) {
            self::report($exception);

            return 'Error: '.$exception->getMessage();
        } catch (Throwable $exception) {
            self::report($exception);

            return 'Error: the sandbox could not run the command. The failure was logged. Try again, or tell the user the sandbox is unavailable.';
        }
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'command' => $schema->string()
                ->description('The shell command to run. It is passed to the shell as written, so pipes, redirects and several commands joined with && or ; all work.')
                ->required(),
            // Required but nullable rather than optional: OpenAI's strict function
            // calling needs every property listed in "required". Null and a
            // missing value both mean the default timeout.
            'timeout_seconds' => $schema->integer()
                ->description(sprintf(
                    'How many seconds the command may run before it is killed, or null for the default of %d. Values above %d are lowered to %d.',
                    $this->session->defaultTimeout(),
                    $this->session->maxTimeout(),
                    $this->session->maxTimeout(),
                ))
                ->min(1)
                ->nullable()
                ->required(),
        ];
    }

    protected function needsApproval(Request $request): bool
    {
        return $this->approvalByDefault;
    }

    private static function report(Throwable $exception): void
    {
        try {
            report($exception);
        } catch (Throwable) {
            // Reporting is best effort; the tool still has to return text.
        }
    }
}
