<?php

declare(strict_types=1);

use RefinePhp\LaravelAiSandbox\Support\Shell;

it('quotes values so the shell reads one literal word', function (string $value): void {
    $output = shell_exec('printf %s '.Shell::quote($value));

    expect((string) $output)->toBe($value);
})->with([
    'plain' => 'hello',
    'spaces' => 'two words',
    'single quote' => "it's",
    'many quotes' => "'''",
    'substitution' => '$(echo injected) `echo injected` $HOME',
    'operators' => 'a; echo b && echo c | cat > /dev/null',
    'newline' => "line one\nline two",
    'empty' => '',
])->skip(PHP_OS_FAMILY === 'Windows', 'Needs a POSIX shell.');

it('wraps a command in the sandbox time limit', function (): void {
    $script = Shell::timed("echo 'hi'", 7, 'bash');

    expect($script)->toContain("timeout -k 2 7 bash -c 'echo '\\''hi'\\'''")
        ->and($script)->toContain('command -v timeout');
});

it('runs the wrapped command and passes its exit code through', function (): void {
    exec('sh -c '.escapeshellarg(Shell::timed('echo out; exit 5', 10)), $output, $code);

    expect($output)->toBe(['out'])->and($code)->toBe(5);
})->skip(PHP_OS_FAMILY === 'Windows', 'Needs a POSIX shell.');

it('recognises a command the time limit stopped', function (int $exitCode, int $durationMs, bool $expected): void {
    expect(Shell::timedOut($exitCode, $durationMs, 5))->toBe($expected);
})->with([
    'gnu timeout' => [124, 5010, true],
    'killed' => [137, 7000, true],
    'terminated' => [143, 5001, true],
    'killed early, for another reason' => [137, 800, false],
    'ordinary failure after a long run' => [1, 9000, false],
    'success' => [0, 9000, false],
]);

it('lists regular files with a checksum and a size', function (): void {
    $directory = sys_get_temp_dir().'/ai-sandbox-shell-'.bin2hex(random_bytes(4));
    mkdir($directory.'/sub dir', recursive: true);
    file_put_contents($directory.'/a.txt', 'hello');
    file_put_contents($directory.'/sub dir/b\'q".bin', "\0\1");
    file_put_contents($directory."/new\nline.txt", 'skipped');
    symlink('/etc/passwd', $directory.'/link');

    $output = (string) shell_exec('cd '.escapeshellarg($directory).' && sh -c '.escapeshellarg(Shell::listing()));
    $files = Shell::parseListing($output);

    expect(array_keys($files))->toBe(['a.txt', 'sub dir/b\'q".bin'])
        ->and($files['a.txt']->size)->toBe(5)
        ->and($files['a.txt']->fingerprint)->toMatch('/\A\d+:5\z/');

    file_put_contents($directory.'/a.txt', 'HELLO');
    $changed = Shell::parseListing((string) shell_exec('cd '.escapeshellarg($directory).' && sh -c '.escapeshellarg(Shell::listing())));

    expect($changed['a.txt']->fingerprint)->not->toBe($files['a.txt']->fingerprint);

    exec('rm -rf '.escapeshellarg($directory));
})->skip(PHP_OS_FAMILY === 'Windows', 'Needs a POSIX shell.');

it('ignores listing lines that are malformed or name unsafe paths', function (): void {
    $files = Shell::parseListing(implode("\n", [
        '123 5 ./ok.txt',
        '123 5 ./../escape.txt',
        '123 5 ./a/../../b.txt',
        '123 5 /etc/passwd',
        '123 5 ./back\\slash.txt',
        'not a listing line',
        '123 ./missing-size.txt',
        '',
        '9 0 ./dir/empty',
    ]));

    expect(array_keys($files))->toBe(['dir/empty', 'ok.txt']);
});

it('builds removal scripts that cannot be read as options or expansions', function (): void {
    expect(Shell::remove(['a.txt', '-rf', "it's $(x).txt"]))
        ->toBe(["rm -f -- './a.txt' './-rf' './it'\\''s $(x).txt'"]);
});

it('splits long argument lists into several command lines', function (): void {
    $words = array_fill(0, 100, str_repeat('x', 999));

    $chunks = Shell::chunk($words, 10_000);

    expect(count($chunks))->toBe(10)
        ->and(array_merge(...$chunks))->toBe($words)
        ->and(Shell::chunk([]))->toBe([]);
});
