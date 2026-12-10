<?php

declare(strict_types=1);

namespace RefinePhp\LaravelAiSandbox\Data;

use RefinePhp\LaravelAiSandbox\Exceptions\InvalidSessionKeyException;
use Stringable;

/**
 * The identifier that ties a sandbox and a workspace to one conversation.
 *
 * A key ends up inside storage paths and container names, so it is reduced to
 * a single safe path segment before anything else sees it.
 */
final readonly class SessionKey implements Stringable
{
    /**
     * One path segment: starts with a letter or digit, then letters, digits, dot, underscore or dash.
     */
    private const SAFE_SEGMENT = '/\A[A-Za-z0-9][A-Za-z0-9._-]{0,127}\z/';

    private function __construct(
        public string $value,
        public string $segment,
    ) {}

    /**
     * Accept a key only when it is already a safe path segment.
     *
     * @throws InvalidSessionKeyException
     */
    public static function strict(string|int|Stringable $key): self
    {
        $value = self::stringify($key);

        if (preg_match(self::SAFE_SEGMENT, $value) !== 1) {
            throw new InvalidSessionKeyException(
                'A sandbox session key must be 1 to 128 characters, start with a letter or digit, and contain '.
                'only letters, digits, dots, underscores and dashes. Enable key hashing to use other keys.',
            );
        }

        return new self($value, $value);
    }

    /**
     * Accept any non-empty key and use its SHA-256 digest as the path segment.
     *
     * @throws InvalidSessionKeyException
     */
    public static function hashed(string|int|Stringable $key): self
    {
        $value = self::stringify($key);

        if ($value === '') {
            throw new InvalidSessionKeyException('A sandbox session key cannot be empty.');
        }

        return new self($value, hash('sha256', $value));
    }

    public function __toString(): string
    {
        return $this->value;
    }

    private static function stringify(string|int|Stringable $key): string
    {
        return $key instanceof self ? $key->value : (string) $key;
    }
}
