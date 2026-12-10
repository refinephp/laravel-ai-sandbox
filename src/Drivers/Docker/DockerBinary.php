<?php

declare(strict_types=1);

namespace RefinePhp\LaravelAiSandbox\Drivers\Docker;

use RefinePhp\LaravelAiSandbox\Exceptions\SandboxUnavailableException;
use Symfony\Component\Process\ExecutableFinder;
use Throwable;

/**
 * Turns the configured docker binary into a path that can be executed.
 *
 * PHP-FPM and other web servers often run PHP with a minimal PATH that leaves
 * out the directories Docker installs into, so a bare `docker` that works in a
 * terminal is not found in a web request. A bare command name is therefore
 * looked up on PATH and then in the usual install locations. A path, absolute
 * or relative, is used as given.
 */
final readonly class DockerBinary
{
    /**
     * @var list<string>
     */
    private array $directories;

    /**
     * @param  list<string>|null  $directories  Searched after PATH. Defaults to the usual Docker install locations.
     */
    public function __construct(
        private ExecutableFinder $finder = new ExecutableFinder,
        ?array $directories = null,
    ) {
        $this->directories = $directories ?? self::defaultDirectories(self::home());
    }

    /**
     * The directories searched after PATH when none are given.
     *
     * @return list<string>
     */
    public static function defaultDirectories(?string $home): array
    {
        $directories = [
            '/usr/local/bin',
            '/opt/homebrew/bin',
            '/Applications/Docker.app/Contents/Resources/bin',
        ];

        if ($home !== null && $home !== '') {
            $directories[] = rtrim($home, '/').'/.docker/bin';
        }

        return $directories;
    }

    /**
     * The path to run for the given binary.
     *
     * @throws SandboxUnavailableException
     */
    public function resolve(string $binary): string
    {
        if (str_contains($binary, '/') || str_contains($binary, DIRECTORY_SEPARATOR)) {
            return $binary;
        }

        $path = $this->finder->find($binary, null, $this->directories);

        if ($path === null || $path === '') {
            throw self::notFound($binary);
        }

        return $path;
    }

    /**
     * The failure reported when the docker executable cannot be run.
     */
    public static function notFound(string $binary, ?Throwable $previous = null): SandboxUnavailableException
    {
        return new SandboxUnavailableException(
            "The Docker sandbox could not be started because the docker executable [{$binary}] was not found or could not be run. ".
            'PHP-FPM and other web servers often run PHP with a minimal PATH. Set the docker driver\'s [binary] option '.
            '(ai-sandbox.drivers.docker.binary, or the AI_SANDBOX_DOCKER_BINARY environment variable) to the full path '.
            'of the docker executable, such as /usr/local/bin/docker.',
            previous: $previous,
        );
    }

    /**
     * The home directory of the user PHP runs as. PHP-FPM clears the
     * environment by default, so HOME may be missing even when it exists.
     */
    private static function home(): ?string
    {
        $home = getenv('HOME');

        if (is_string($home) && $home !== '') {
            return $home;
        }

        if (function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
            $user = posix_getpwuid(posix_geteuid());

            if (is_array($user) && $user['dir'] !== '') {
                return $user['dir'];
            }
        }

        return null;
    }
}
