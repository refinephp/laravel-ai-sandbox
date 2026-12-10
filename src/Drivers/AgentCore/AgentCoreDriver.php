<?php

declare(strict_types=1);

namespace RefinePhp\LaravelAiSandbox\Drivers\AgentCore;

use Aws\BedrockAgentCore\BedrockAgentCoreClient;
use Illuminate\Contracts\Container\Container;
use RefinePhp\LaravelAiSandbox\Contracts\Sandbox;
use RefinePhp\LaravelAiSandbox\Contracts\SandboxDriver;
use RefinePhp\LaravelAiSandbox\Data\SessionKey;
use RefinePhp\LaravelAiSandbox\Exceptions\SandboxConfigurationException;

/**
 * Runs each session in an Amazon Bedrock AgentCore Code Interpreter session,
 * a sandbox AWS manages and this host reaches over the AWS API.
 */
final readonly class AgentCoreDriver implements SandboxDriver
{
    public function __construct(
        private BedrockAgentCoreClient $client,
        private AgentCoreOptions $options,
        private int $outputLimit,
    ) {}

    /**
     * Build the driver from its configuration array.
     *
     * A `BedrockAgentCoreClient` bound in the container is used when there is
     * one; otherwise a client is created from the `region` and `client` options
     * and the AWS SDK's default credential chain.
     *
     * @param  array<string, mixed>  $config
     *
     * @throws SandboxConfigurationException
     */
    public static function fromConfig(Container $container, array $config, int $outputLimit): self
    {
        if (! class_exists(BedrockAgentCoreClient::class)) {
            throw new SandboxConfigurationException('The agentcore sandbox driver requires the AWS SDK. Run "composer require aws/aws-sdk-php".');
        }

        if ($container->bound(BedrockAgentCoreClient::class)) {
            $client = $container->make(BedrockAgentCoreClient::class);
        } else {
            $arguments = isset($config['client']) && is_array($config['client']) ? $config['client'] : [];

            if (isset($config['region']) && is_string($config['region']) && $config['region'] !== '') {
                $arguments['region'] ??= $config['region'];
            }

            $client = new BedrockAgentCoreClient($arguments);
        }

        return new self($client, AgentCoreOptions::fromConfig($config), $outputLimit);
    }

    public function start(SessionKey $key): Sandbox
    {
        return new AgentCoreSandbox($this->client, $this->options, $key, $this->outputLimit);
    }
}
