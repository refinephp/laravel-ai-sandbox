<?php

declare(strict_types=1);

use RefinePhp\LaravelAiSandbox\Exceptions\WorkspacePathException;
use RefinePhp\LaravelAiSandbox\Workspace\WorkspacePath;

it('normalises paths so they stay below the workspace root', function (string $path, string $expected): void {
    expect(WorkspacePath::normalize($path))->toBe($expected);
})->with([
    'plain' => ['a/b.txt', 'a/b.txt'],
    'root' => ['', ''],
    'slash is the root' => ['/', ''],
    'dot is the root' => ['.', ''],
    'leading slash' => ['/a/b.txt', 'a/b.txt'],
    'repeated slashes' => ['a//b///c.txt', 'a/b/c.txt'],
    'trailing slash' => ['a/b/', 'a/b'],
    'current directory' => ['./a/./b.txt', 'a/b.txt'],
    'parent inside the root' => ['a/b/../c.txt', 'a/c.txt'],
    'parent above the root' => ['../secret.txt', 'secret.txt'],
    'many parents above the root' => ['../../../../etc/passwd', 'etc/passwd'],
    'parents interleaved' => ['a/../../b/../../c', 'c'],
    'absolute traversal' => ['/../../etc/passwd', 'etc/passwd'],
    'dots in names are kept' => ['a..b/...', 'a..b/...'],
    'unicode' => ['reports/résumé.pdf', 'reports/résumé.pdf'],
    'spaces' => ['my file.txt', 'my file.txt'],
]);

it('rejects paths that cannot be made safe', function (string $path): void {
    WorkspacePath::normalize($path);
})->with([
    'null byte' => "a\0b.txt",
    'null byte before traversal' => "safe.txt\0/../../etc/passwd",
    'newline' => "a\nb.txt",
    'carriage return' => "a\rb.txt",
    'tab' => "a\tb.txt",
    'delete character' => "a\x7Fb.txt",
    'backslash' => 'a\\b.txt',
    'backslash traversal' => '..\\..\\windows\\system32',
    'invalid utf-8' => "a\xC3\x28.txt",
    'too long' => str_repeat('a/', 600),
])->throws(WorkspacePathException::class);

it('requires a file path to name something below the root', function (string $path): void {
    WorkspacePath::file($path);
})->with(['', '/', '.', '..', '../..', 'a/..'])->throws(WorkspacePathException::class);

it('returns the normalised file path', function (): void {
    expect(WorkspacePath::file('/a/../b/c.txt'))->toBe('b/c.txt');
});
