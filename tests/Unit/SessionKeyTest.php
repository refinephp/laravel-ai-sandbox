<?php

declare(strict_types=1);

use RefinePhp\LaravelAiSandbox\Data\SessionKey;
use RefinePhp\LaravelAiSandbox\Exceptions\InvalidSessionKeyException;

it('accepts keys that are already safe path segments', function (string|int $key): void {
    $sessionKey = SessionKey::strict($key);

    expect($sessionKey->segment)->toBe((string) $key)
        ->and((string) $sessionKey)->toBe((string) $key);
})->with([
    'integer id' => 42,
    'numeric string' => '42',
    'uuid' => '9f1c7a52-8f0b-4f6e-9a55-0d6f1b2c3d4e',
    'ulid' => '01JABCDEFGHJKMNPQRSTVWXYZ0',
    'dotted' => 'chat.v2_final-1',
]);

it('rejects keys that could leave the workspace prefix', function (string $key): void {
    SessionKey::strict($key);
})->with([
    'parent directory' => '..',
    'traversal' => '../other',
    'nested traversal' => 'a/../../b',
    'absolute path' => '/etc/passwd',
    'nested path' => 'a/b',
    'backslash path' => 'a\\b',
    'null byte' => "chat\0../../x",
    'newline' => "chat\n1",
    'leading dot' => '.hidden',
    'leading dash' => '-rf',
    'empty' => '',
    'space' => 'chat 1',
    'unicode' => 'chát',
    'too long' => str_repeat('a', 129),
])->throws(InvalidSessionKeyException::class);

it('does not accept a trailing newline', function (): void {
    SessionKey::strict("chat-1\n");
})->throws(InvalidSessionKeyException::class);

it('hashes any key into a fixed safe segment', function (string $key): void {
    $sessionKey = SessionKey::hashed($key);

    expect($sessionKey->segment)->toMatch('/\A[a-f0-9]{64}\z/')
        ->and($sessionKey->segment)->toBe(hash('sha256', $key))
        ->and($sessionKey->value)->toBe($key);
})->with([
    'traversal' => '../../etc/passwd',
    'absolute path' => '/etc/passwd',
    'null byte' => "a\0b",
    'composite' => 'user:42/chat:7',
]);

it('gives different hashed keys different segments', function (): void {
    expect(SessionKey::hashed('a/b')->segment)->not->toBe(SessionKey::hashed('a_b')->segment);
});

it('rejects an empty hashed key', function (): void {
    SessionKey::hashed('');
})->throws(InvalidSessionKeyException::class);

it('accepts stringable keys', function (): void {
    $key = new class implements Stringable
    {
        public function __toString(): string
        {
            return 'chat-7';
        }
    };

    expect(SessionKey::strict($key)->segment)->toBe('chat-7');
});
