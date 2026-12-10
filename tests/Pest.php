<?php

declare(strict_types=1);

use RefinePhp\LaravelAiSandbox\Tests\TestCase;

pest()->extend(TestCase::class)->in('Feature', 'Unit');

/**
 * Tests that start real containers only run when asked to, so the suite stays
 * green on machines and CI runners without a Docker daemon.
 */
function requiresDocker(): void
{
    if (! filter_var(getenv('AI_SANDBOX_DOCKER_TESTS'), FILTER_VALIDATE_BOOLEAN)) {
        test()->markTestSkipped('Set AI_SANDBOX_DOCKER_TESTS=1 to run tests that need a Docker daemon.');
    }
}
