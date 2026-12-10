<?php

declare(strict_types=1);

use RefinePhp\LaravelAiSandbox\Support\Tar;

function tarEntry(string $name, string $contents, string $type = '0'): string
{
    $header = pack('a100a8a8a8a12a12a8a1a100a8a32a32a8a8a155a12', $name, '0000644', '0', '0', sprintf('%011o', strlen($contents)), '0', '        ', $type, '', "ustar\00000", '', '', '', '', '', '');
    $header = substr_replace($header, sprintf("%06o\0 ", array_sum(array_map(ord(...), str_split($header)))), 148, 8);

    return $header.$contents.str_repeat("\0", (512 - strlen($contents) % 512) % 512);
}

it('round-trips text, binary, empty and deeply nested files', function (): void {
    $files = [
        'a.txt' => "hello\n",
        'dir/sub/b.bin' => random_bytes(3000),
        'exactly-one-block' => str_repeat('x', 512),
        'empty' => '',
        str_repeat('deep/', 40).'file with spaces.txt' => 'long name',
        'ünïcode/naïve.txt' => 'utf-8 name',
    ];

    expect(Tar::read(Tar::write($files)))->toBe($files);
});

it('writes archives the system tar can read', function (): void {
    $directory = sys_get_temp_dir().'/ai-sandbox-tar-'.bin2hex(random_bytes(4));
    mkdir($directory);

    $long = str_repeat('deep/', 30).'file.txt';
    file_put_contents($directory.'/archive.tar', Tar::write(['a.txt' => 'hello', 'dir/b.bin' => "\0\1\2", $long => 'long']));
    exec('tar -xf '.escapeshellarg($directory.'/archive.tar').' -C '.escapeshellarg($directory).' 2>&1', $output, $code);

    expect($code)->toBe(0)
        ->and(file_get_contents($directory.'/a.txt'))->toBe('hello')
        ->and(file_get_contents($directory.'/dir/b.bin'))->toBe("\0\1\2")
        ->and(file_get_contents($directory.'/'.$long))->toBe('long');

    exec('rm -rf '.escapeshellarg($directory));
})->skip(fn (): bool => PHP_OS_FAMILY === 'Windows' || trim((string) shell_exec('command -v tar')) === '', 'Needs a tar program.');

it('reads archives the system tar wrote', function (): void {
    $directory = sys_get_temp_dir().'/ai-sandbox-tar-'.bin2hex(random_bytes(4));
    $long = str_repeat('deep/', 30).'file.txt';
    mkdir($directory.'/'.dirname($long), recursive: true);
    file_put_contents($directory.'/a.txt', 'hello');
    file_put_contents($directory.'/'.$long, 'long');
    symlink('/etc/passwd', $directory.'/link');

    // COPYFILE_DISABLE stops macOS tar adding "._" companion entries for extended attributes.
    exec('COPYFILE_DISABLE=1 tar -cf '.escapeshellarg($directory.'.tar').' -C '.escapeshellarg($directory).' . 2>&1', $output, $code);

    $files = array_filter(
        Tar::read((string) file_get_contents($directory.'.tar')),
        fn (string $path): bool => ! str_starts_with(basename($path), '._'),
        ARRAY_FILTER_USE_KEY,
    );

    expect($code)->toBe(0)
        ->and($files)->toEqualCanonicalizing(['a.txt' => 'hello', $long => 'long']);

    exec('rm -rf '.escapeshellarg($directory).' '.escapeshellarg($directory.'.tar'));
})->skip(fn (): bool => PHP_OS_FAMILY === 'Windows' || trim((string) shell_exec('command -v tar')) === '', 'Needs a tar program.');

it('only reads regular files', function (): void {
    $archive = tarEntry('dir/', '', '5')
        .tarEntry('link', '', '2')
        .tarEntry('hard', '', '1')
        .tarEntry('fifo', '', '6')
        .tarEntry('real.txt', 'real')
        .str_repeat("\0", 1024);

    expect(Tar::read($archive))->toBe(['real.txt' => 'real']);
});

it('confines entry names from an untrusted archive to the workspace', function (): void {
    $archive = tarEntry('../../etc/passwd', 'one')
        .tarEntry('/abs/olute.txt', 'two')
        .tarEntry("bad\nname", 'dropped')
        .tarEntry('back\\slash', 'dropped')
        .tarEntry('./ok.txt', 'three')
        .str_repeat("\0", 1024);

    expect(Tar::read($archive))->toBe([
        'etc/passwd' => 'one',
        'abs/olute.txt' => 'two',
        'ok.txt' => 'three',
    ]);
});

it('stops at a truncated or corrupt archive instead of failing', function (): void {
    $archive = tarEntry('first.txt', 'first').tarEntry('second.txt', str_repeat('x', 2000));

    expect(Tar::read(substr($archive, 0, 1024 + 700)))->toBe(['first.txt' => 'first'])
        ->and(Tar::read('not a tar archive'))->toBe([])
        ->and(Tar::read(''))->toBe([])
        ->and(Tar::read(str_repeat('z', 2048)))->toBe([]);
});

it('reads long names from pax headers', function (): void {
    $path = str_repeat('p/', 70).'pax.txt';
    $record = ' path='.$path."\n";
    $record = (strlen($record) + strlen((string) (strlen($record) + 3))).$record;

    $archive = tarEntry('PaxHeader/pax.txt', $record, 'x').tarEntry('truncated-name', 'pax contents').str_repeat("\0", 1024);

    expect(Tar::read($archive))->toBe([$path => 'pax contents']);
});
