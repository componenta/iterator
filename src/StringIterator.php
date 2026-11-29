<?php

declare(strict_types=1);

namespace Componenta\Stdlib;

use InvalidArgumentException;
use OutOfRangeException;

/**
 * Iterator for traversing a string character by character.
 *
 * Supports multibyte strings (UTF-8).
 */
final class StringIterator implements \Iterator, \Stringable, \Countable
{
    /** @var int Length of the string in characters. */
    private(set) int $length;

    /** @var int Current position in the string. */
    private(set) int $position;

    private readonly bool $validUtf8;
    private readonly bool $ascii;
    private int $cachedPosition = 0;
    private int $cachedByteOffset = 0;

    /**
     * @param string $string The string to iterate over.
     * @param string $encoding Character encoding (default: UTF-8).
     */
    public function __construct(
        private(set) readonly string $string,
        private readonly string $encoding = 'UTF-8'
    ) {
        $this->length = mb_strlen($string, $this->encoding);
        $this->position = 0;
        $this->validUtf8 = strcasecmp($encoding, 'UTF-8') === 0 && mb_check_encoding($string, 'UTF-8');
        $this->ascii = $this->validUtf8 && $this->length === strlen($string);
    }

    /**
     * Keep the native layout used before the offset cache was introduced.
     * Derived encoding flags and byte offsets are not persistent state.
     *
     * @return array<string, int|string>
     */
    public function __serialize(): array
    {
        return [
            'length' => $this->length,
            'position' => $this->position,
            'string' => $this->string,
            "\0" . self::class . "\0encoding" => $this->encoding,
        ];
    }

    /** @param array<array-key, mixed> $data */
    public function __unserialize(array $data): void
    {
        $string = $data['string'] ?? null;
        $encoding = $data["\0" . self::class . "\0encoding"] ?? null;
        $position = $data['position'] ?? null;

        if (!is_string($string) || !is_string($encoding) || !is_int($position) || $position < 0) {
            throw new InvalidArgumentException('Invalid serialized string iterator state.');
        }

        // Both older native snapshots and current snapshots are accepted.
        // Length, UTF-8 flags and byte offsets are derived from the source,
        // never taken from serialized cache fields.
        $this->__construct($string, $encoding);
        $this->cachedPosition = 0;
        $this->cachedByteOffset = 0;
        $this->position = $position;
    }

    /**
     * Returns the string.
     */
    public function __toString(): string
    {
        return $this->string;
    }

    /**
     * Returns the character encoding.
     */
    public function getEncoding(): string
    {
        return $this->encoding;
    }

    /**
     * Returns the number of characters.
     */
    public function count(): int
    {
        return $this->length;
    }

    /**
     * Creates a new instance with a different string.
     *
     * @param string $string The new string.
     * @return self
     */
    public function withString(string $string): self
    {
        return new self($string, $this->encoding);
    }

    /**
     * Returns the current character.
     *
     * @return string|null Current character or null if position is invalid.
     */
    public function current(): ?string
    {
        if (!$this->valid()) {
            return null;
        }

        return $this->characterAt($this->position, remember: true);
    }

    /**
     * Moves to the next character.
     */
    public function next(): void
    {
        $this->position++;
    }

    /**
     * Returns the current position.
     */
    public function key(): int
    {
        return $this->position;
    }

    /**
     * Checks if the current position is valid.
     */
    public function valid(): bool
    {
        return $this->position < $this->length;
    }

    /**
     * Resets to the beginning.
     */
    public function rewind(): void
    {
        $this->position = 0;
    }

    /**
     * Checks if at the end of the string.
     */
    public function isEnd(): bool
    {
        return $this->position >= $this->length;
    }

    /**
     * Checks if at the beginning of the string.
     */
    public function isStart(): bool
    {
        return $this->position <= 0;
    }

    /**
     * Moves to a specific position.
     *
     * @param int $position The new position (0-indexed).
     * @return $this
     * @throws OutOfRangeException If position is out of bounds.
     */
    public function moveTo(int $position): self
    {
        if ($position < 0 || $position >= $this->length) {
            throw new OutOfRangeException(
                sprintf('Position %d is out of range [0, %d)', $position, $this->length)
            );
        }

        $this->position = $position;
        return $this;
    }

    /**
     * Moves forward by a number of characters.
     *
     * Stops just past the last character, where isEnd() is true.
     *
     * @param int $steps Number of characters to move forward.
     * @return $this
     * @throws InvalidArgumentException If steps is negative.
     */
    public function forward(int $steps = 1): self
    {
        if ($steps < 0) {
            throw new InvalidArgumentException('Forward steps must be non-negative');
        }

        if ($this->position >= $this->length) {
            return $this;
        }

        $this->position += min($steps, $this->length - $this->position);

        return $this;
    }

    /**
     * Moves backward by a number of characters.
     *
     * Stops at the beginning of the string.
     *
     * @param int $steps Number of characters to move backward.
     * @return $this
     * @throws InvalidArgumentException If steps is negative.
     */
    public function backward(int $steps = 1): self
    {
        if ($steps < 0) {
            throw new InvalidArgumentException('Backward steps must be non-negative');
        }

        $this->position = max($this->position - $steps, 0);
        return $this;
    }

    /**
     * Reads characters from the current position.
     *
     * @param int|null $length Number of characters to read, or null for rest of string.
     * @return string The substring.
     */
    public function read(?int $length = null): string
    {
        if ($length === 1 && $this->validUtf8) {
            return $this->current() ?? '';
        }

        return mb_substr($this->string, $this->position, $length, $this->encoding);
    }

    /**
     * Returns remaining characters from current position.
     */
    public function remaining(): string
    {
        return $this->read();
    }

    /**
     * Peeks at a character without moving position.
     *
     * @param int $offset Offset from current position (default: 1).
     * @return string|null The character or null if out of bounds.
     */
    public function peek(int $offset = 1): ?string
    {
        // Check the relative bounds before adding an arbitrary integer offset.
        if ($offset < -$this->position || $offset >= $this->length - $this->position) {
            return null;
        }

        // Common parser lookahead/lookbehind participates in the offset cache.
        // Distant peeks must not displace the sequential traversal anchor.
        return $this->characterAt($this->position + $offset, remember: $offset >= -1 && $offset <= 1);
    }

    /**
     * A valid UTF-8 sequence has at most four bytes per code point. Keep the
     * last nearby character offset so sequential reads never rescan the prefix.
     * Other encodings and malformed input retain mbstring's exact behavior.
     */
    private function characterAt(int $position, bool $remember): string
    {
        if (!$this->validUtf8) {
            return mb_substr($this->string, $position, 1, $this->encoding);
        }

        if ($this->ascii) {
            return $this->string[$position];
        }

        $byteOffset = $this->cachedByteOffset;
        $distance = $position - $this->cachedPosition;

        if ($position === 0) {
            $byteOffset = 0;
        } elseif ($distance === 1) {
            $byteOffset += $this->utf8Width($byteOffset);
        } elseif ($distance === -1) {
            do {
                --$byteOffset;
            } while ((ord($this->string[$byteOffset]) & 0xc0) === 0x80);
        } elseif ($distance >= 2 && $distance <= 3) {
            // Alternating current(), peek(-1) and peek(1) may shift the
            // anchor by two or three characters between adjacent positions.
            for ($step = 0; $step < $distance; ++$step) {
                $byteOffset += $this->utf8Width($byteOffset);
            }
        } elseif ($distance <= -2 && $distance >= -3) {
            for ($step = 0; $step > $distance; --$step) {
                do {
                    --$byteOffset;
                } while ((ord($this->string[$byteOffset]) & 0xc0) === 0x80);
            }
        } elseif ($distance !== 0) {
            if (!$remember) {
                // A distant peek must not invalidate the sequential cache.
                return mb_substr($this->string, $position, 1, $this->encoding);
            }

            $byteOffset = strlen(mb_substr($this->string, 0, $position, $this->encoding));
        }

        if ($remember) {
            $this->cachedPosition = $position;
            $this->cachedByteOffset = $byteOffset;
        }

        return substr($this->string, $byteOffset, $this->utf8Width($byteOffset));
    }

    /** Width of the code point at a known boundary in valid UTF-8. */
    private function utf8Width(int $offset): int
    {
        $byte = ord($this->string[$offset]);

        return match (true) {
            $byte < 0x80 => 1,
            $byte < 0xe0 => 2,
            $byte < 0xf0 => 3,
            default => 4,
        };
    }
}
