<?php

declare(strict_types=1);

namespace RefinePhp\LaravelAiSandbox\Drivers\AgentCore;

use RefinePhp\LaravelAiSandbox\Exceptions\SandboxConfigurationException;

/**
 * How Amazon Bedrock AgentCore Code Interpreter sessions are started and used.
 */
final readonly class AgentCoreOptions
{
    /**
     * The identifier of the code interpreter that AWS manages for every account.
     */
    public const DEFAULT_INTERPRETER = 'aws.codeinterpreter.v1';

    /**
     * The longest session the service allows, in seconds.
     */
    private const MAX_SESSION_TIMEOUT = 28_800;

    public int $sessionTimeout;

    public function __construct(
        public string $interpreter = self::DEFAULT_INTERPRETER,
        int $sessionTimeout = 900,
        public string $workspacePath = 'workspace',
        public string $shell = 'sh',
    ) {
        if ($this->interpreter === '') {
            throw new SandboxConfigurationException('The AgentCore [interpreter] option cannot be empty.');
        }

        if (preg_match('/\A[A-Za-z0-9._-]+(\/[A-Za-z0-9._-]+)*\z/', $this->workspacePath) !== 1 || str_contains($this->workspacePath, '..')) {
            throw new SandboxConfigurationException('The AgentCore [workspace_path] option must be a relative directory made of letters, digits, dots, underscores and dashes.');
        }

        if (preg_match('/\A[A-Za-z0-9_-]+\z/', $this->shell) !== 1) {
            throw new SandboxConfigurationException('The AgentCore [shell] option must be a program name such as sh or bash.');
        }

        $this->sessionTimeout = max(60, min($sessionTimeout, self::MAX_SESSION_TIMEOUT));
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public static function fromConfig(array $config): self
    {
        $string = static fn (string $key, string $default): string => isset($config[$key]) && is_string($config[$key]) && $config[$key] !== ''
            ? $config[$key]
            : $default;

        return new self(
            interpreter: $string('interpreter', self::DEFAULT_INTERPRETER),
            sessionTimeout: isset($config['session_timeout']) && is_numeric($config['session_timeout']) ? (int) $config['session_timeout'] : 900,
            workspacePath: $string('workspace_path', 'workspace'),
            shell: $string('shell', 'sh'),
        );
    }
}
