<?php

declare(strict_types=1);

namespace RefinePhp\LaravelAiSandbox\Support;

use RefinePhp\LaravelAiSandbox\Data\SandboxFile;
use RefinePhp\LaravelAiSandbox\Exceptions\WorkspacePathException;
use RefinePhp\LaravelAiSandbox\Workspace\WorkspacePath;

/**
 * Builds the small POSIX shell scripts the drivers run inside a sandbox, and
 * reads what they print. Only `sh`, `find`, `cksum` and `rm` are relied on.
 *
 * @internal
 */
final class Shell
{
    /**
     * Exit codes a command can end with after `timeout` stopped it: 124 from
     * GNU timeout, 137 after SIGKILL and 143 after SIGTERM.
     */
    private const TIMEOUT_EXIT_CODES = [124, 137, 143];

    /**
     * Quote a value so the shell reads it as one literal word.
     */
    public static function quote(string $value): string
    {
        return "'".str_replace("'", "'\\''", $value)."'";
    }

    /**
     * Wrap a command so the sandbox itself kills it after the time limit.
     *
     * When the sandbox has no `timeout` program the command runs unwrapped and
     * the driver's own deadline is the only limit.
     */
    public static function timed(string $command, int $timeout, string $shell = 'sh'): string
    {
        $invocation = $shell.' -c '.self::quote($command);

        return "if command -v timeout >/dev/null 2>&1; then timeout -k 2 {$timeout} {$invocation}; else {$invocation}; fi";
    }

    /**
     * Whether an exit code and duration mean the time limit stopped the command.
     */
    public static function timedOut(int $exitCode, int $durationMs, int $timeout): bool
    {
        return in_array($exitCode, self::TIMEOUT_EXIT_CODES, true) && $durationMs >= $timeout * 1000;
    }

    /**
     * A script that prints one `<checksum> <size> ./<path>` line for every
     * regular file below the current directory.
     *
     * Files whose path contains a newline are left out, because they could not
     * be told apart from two separate lines.
     */
    public static function listing(): string
    {
        return <<<'SH'
        nl='
        '
        find . -type f ! -path "*${nl}*" -exec sh -c 'for f do c=$(cksum < "$f") && printf "%s %s\n" "$c" "$f"; done' sh {} +
        SH;
    }

    /**
     * Read the output of the listing script.
     *
     * Lines that are malformed, or that name a path the workspace would not
     * accept, are ignored.
     *
     * @return array<string, SandboxFile>
     */
    public static function parseListing(string $output): array
    {
        $files = [];

        foreach (explode("\n", $output) as $line) {
            if (preg_match('/\A(\d+) (\d+) \.\/(.+)\z/', $line, $matches) !== 1) {
                continue;
            }

            try {
                $path = WorkspacePath::file($matches[3]);
            } catch (WorkspacePathException) {
                continue;
            }

            if ($path !== $matches[3]) {
                continue;
            }

            $files[$path] = new SandboxFile($path, (int) $matches[2], $matches[1].':'.$matches[2]);
        }

        ksort($files);

        return $files;
    }

    /**
     * Scripts that remove the given files below the current directory.
     *
     * The paths are split over several scripts so no single command line grows
     * past what a shell accepts.
     *
     * @param  list<string>  $paths
     * @return list<string>
     */
    public static function remove(array $paths): array
    {
        return array_map(
            static fn (array $chunk): string => 'rm -f -- '.implode(' ', $chunk),
            self::chunk(array_map(static fn (string $path): string => self::quote('./'.$path), $paths)),
        );
    }

    /**
     * Split words into groups that each stay well below the command line limit.
     *
     * @param  list<string>  $words
     * @return list<list<string>>
     */
    public static function chunk(array $words, int $maxBytes = 32 * 1024): array
    {
        $chunks = [];
        $chunk = [];
        $bytes = 0;

        foreach ($words as $word) {
            if ($chunk !== [] && $bytes + strlen($word) + 1 > $maxBytes) {
                $chunks[] = $chunk;
                $chunk = [];
                $bytes = 0;
            }

            $chunk[] = $word;
            $bytes += strlen($word) + 1;
        }

        if ($chunk !== []) {
            $chunks[] = $chunk;
        }

        return $chunks;
    }
}
