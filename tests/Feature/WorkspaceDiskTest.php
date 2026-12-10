<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RefinePhp\LaravelAiSandbox\Exceptions\WorkspacePathException;
use RefinePhp\LaravelAiSandbox\Facades\Sandbox;
use RefinePhp\LaravelAiSandbox\Workspace\WorkspaceDisk;

beforeEach(function (): void {
    $this->root = Storage::fake('workspaces');
    $this->disk = Sandbox::workspace('chat-1')->disk();
});

it('stores files under the session prefix on the configured disk', function (): void {
    $this->disk->put('uploads/jobs.csv', 'a,b');

    expect($this->disk->prefix())->toBe('ai-sandbox/workspaces/chat-1')
        ->and($this->root->get('ai-sandbox/workspaces/chat-1/uploads/jobs.csv'))->toBe('a,b')
        ->and($this->disk->get('uploads/jobs.csv'))->toBe('a,b')
        ->and($this->disk->exists('uploads/jobs.csv'))->toBeTrue()
        ->and($this->disk->fileExists('uploads/jobs.csv'))->toBeTrue()
        ->and($this->disk->missing('nope.txt'))->toBeTrue()
        ->and($this->disk->size('uploads/jobs.csv'))->toBe(3)
        ->and($this->disk->lastModified('uploads/jobs.csv'))->toBeGreaterThan(0);
});

it('follows the configured disk and prefix', function (): void {
    $other = Storage::fake('other');
    config()->set('ai-sandbox.workspace.disk', 'other');
    config()->set('ai-sandbox.workspace.prefix', '/tenants/acme/');

    Sandbox::workspace('chat-9')->disk()->put('a.txt', 'x');

    expect($other->get('tenants/acme/chat-9/a.txt'))->toBe('x');
});

it('keeps every write inside the session prefix', function (string $path, string $landsAt): void {
    $this->root->put('ai-sandbox/workspaces/chat-2/secret.txt', 'other session');
    $this->root->put('outside.txt', 'outside');

    $this->disk->put($path, 'written');

    expect($this->root->get('ai-sandbox/workspaces/chat-1/'.$landsAt))->toBe('written')
        ->and($this->root->get('ai-sandbox/workspaces/chat-2/secret.txt'))->toBe('other session')
        ->and($this->root->get('outside.txt'))->toBe('outside')
        ->and($this->root->allFiles())->toHaveCount(3);
})->with([
    'parent directory' => ['../chat-2/secret.txt', 'chat-2/secret.txt'],
    'deep traversal' => ['../../../../outside.txt', 'outside.txt'],
    'absolute path' => ['/outside.txt', 'outside.txt'],
    'absolute traversal' => ['/../../outside.txt', 'outside.txt'],
    'hidden traversal' => ['a/b/../../../../outside.txt', 'outside.txt'],
]);

it('cannot read, list or delete another session\'s files', function (): void {
    $this->root->put('ai-sandbox/workspaces/chat-2/secret.txt', 'other session');
    $this->root->put('outside.txt', 'outside');

    expect($this->disk->get('../chat-2/secret.txt'))->toBeNull()
        ->and($this->disk->get('../../../outside.txt'))->toBeNull()
        ->and($this->disk->exists('../chat-2/secret.txt'))->toBeFalse()
        ->and($this->disk->allFiles('..'))->toBe([])
        ->and($this->disk->allFiles('../chat-2'))->toBe([])
        ->and($this->disk->directories('/..'))->toBe([]);

    $this->disk->delete('../chat-2/secret.txt');
    $this->disk->deleteDirectory('..');
    $this->disk->deleteDirectory('../chat-2');

    expect($this->root->get('ai-sandbox/workspaces/chat-2/secret.txt'))->toBe('other session')
        ->and($this->root->get('outside.txt'))->toBe('outside');
});

it('rejects paths with null bytes, control characters and backslashes', function (string $path): void {
    $this->disk->put($path, 'x');
})->with([
    'null byte' => "a.txt\0.png",
    'null byte traversal' => "a\0/../../outside.txt",
    'newline' => "a\nb",
    'backslash traversal' => '..\\..\\outside.txt',
])->throws(WorkspacePathException::class);

it('refuses to treat the workspace root as a file', function (string $path): void {
    $this->disk->put($path, 'x');
})->with(['', '/', '..', '.'])->throws(WorkspacePathException::class);

it('lists paths relative to the session', function (): void {
    $this->disk->put('a.txt', '1');
    $this->disk->put('dir/b.txt', '22');
    $this->disk->put('dir/sub/c.txt', '333');
    $this->root->put('ai-sandbox/workspaces/chat-10/x.txt', 'similar prefix');

    expect($this->disk->files())->toBe(['a.txt'])
        ->and($this->disk->allFiles())->toBe(['a.txt', 'dir/b.txt', 'dir/sub/c.txt'])
        ->and($this->disk->files('dir'))->toBe(['dir/b.txt'])
        ->and($this->disk->directories())->toBe(['dir'])
        ->and($this->disk->allDirectories())->toBe(['dir', 'dir/sub'])
        ->and(array_keys($this->disk->listing()))->toBe(['a.txt', 'dir/b.txt', 'dir/sub/c.txt'])
        ->and($this->disk->listing()['dir/sub/c.txt']['size'])->toBe(3)
        ->and($this->disk->listing()['a.txt']['signature'])->toStartWith('1:');
});

it('lists an empty workspace without failing', function (): void {
    expect($this->disk->listing())->toBe([])
        ->and($this->disk->allFiles())->toBe([])
        ->and($this->disk->directoryExists(''))->toBeFalse();
});

it('copies, moves, appends and deletes inside the session', function (): void {
    $this->disk->put('a.txt', 'one');
    $this->disk->copy('a.txt', 'copies/b.txt');
    $this->disk->move('a.txt', '../moved.txt');
    $this->disk->append('copies/b.txt', 'two');
    $this->disk->prepend('copies/b.txt', 'zero');

    expect($this->disk->allFiles())->toBe(['copies/b.txt', 'moved.txt'])
        ->and($this->disk->get('copies/b.txt'))->toBe("zero\none\ntwo");

    $this->disk->delete(['copies/b.txt', 'moved.txt']);

    expect($this->disk->allFiles())->toBe([]);
});

it('stores uploaded files and streams inside the session', function (): void {
    $upload = UploadedFile::fake()->createWithContent('report.txt', 'uploaded');

    $generated = $this->disk->putFile('uploads', $upload);
    $named = $this->disk->putFileAs('uploads', $upload, '../../named.txt');

    $stream = fopen('php://memory', 'w+');
    fwrite($stream, 'streamed');
    rewind($stream);
    $this->disk->writeStream('stream.txt', $stream);

    expect($generated)->toStartWith('uploads/')
        ->and($this->disk->get((string) $generated))->toBe('uploaded')
        ->and($named)->toBe('named.txt')
        ->and($this->disk->get('named.txt'))->toBe('uploaded')
        ->and(stream_get_contents($this->disk->readStream('stream.txt')))->toBe('streamed')
        ->and($this->root->allFiles())->each->toStartWith('ai-sandbox/workspaces/chat-1/');
});

it('generates urls for files in the session only', function (): void {
    $this->disk->put('a.txt', 'x');

    expect($this->disk->url('a.txt'))->toContain('ai-sandbox/workspaces/chat-1/a.txt')
        ->and($this->disk->providesTemporaryUrls())->toBeTrue()
        ->and($this->disk->temporaryUrl('../../a.txt', now()->addMinute()))->toContain('ai-sandbox/workspaces/chat-1/a.txt');
});

it('deletes the whole workspace when asked to delete its root', function (): void {
    $this->disk->put('a.txt', 'x');
    $this->root->put('ai-sandbox/workspaces/chat-2/keep.txt', 'keep');

    $this->disk->deleteDirectory('');

    expect($this->disk->allFiles())->toBe([])
        ->and($this->root->exists('ai-sandbox/workspaces/chat-2/keep.txt'))->toBeTrue();
});

it('requires a non-empty prefix', function (): void {
    new WorkspaceDisk(Storage::disk('workspaces'), '/');
})->throws(WorkspacePathException::class);
