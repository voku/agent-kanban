<?php

declare(strict_types=1);

namespace voku\AgentKanban\Domain;

use voku\AgentKanban\Exception\ValidationException;

/**
 * A card identifier such as `ITPNG-123`: an uppercase alphanumeric project
 * prefix, a dash, and a positive integer number.
 *
 * Format validation only; whether a given prefix belongs to a specific board
 * is a {@see \voku\AgentKanban\Config\BoardConfig} / verifier concern, not
 * something CardId itself can know.
 */
final readonly class CardId
{
    private const string PATTERN = '/^([A-Z][A-Z0-9]*)-([1-9][0-9]*)$/';

    private function __construct(
        private string $value,
        public string $prefix,
        public int $number,
    ) {
    }

    public static function fromString(string $value): self
    {
        $id = self::parse($value);
        if (is_string($id)) {
            throw new ValidationException($id, field: 'id');
        }

        return $id;
    }

    /**
     * Like {@see self::fromString()}, for callers where a value that is no card ID is an expected answer
     * (for example, a task id that may or may not name a card): null instead of an exception.
     */
    public static function tryFromString(string $value): ?self
    {
        $id = self::parse($value);

        return $id instanceof self ? $id : null;
    }

    /** The one validation behind both entry points: the card ID, or why the value is none. */
    private static function parse(string $value): self|string
    {
        if (str_contains($value, "\0")) {
            return 'Card ID must not contain NUL bytes.';
        }

        $normalized = strtoupper(trim($value));
        if (preg_match(self::PATTERN, $normalized, $matches) !== 1) {
            return sprintf('Invalid card ID "%s": expected format PREFIX-NUMBER (e.g. ABC-123).', $value);
        }

        // The pattern forbids leading zeros, so a round trip through int is exact
        // unless the number exceeds PHP_INT_MAX (which `(int)` would saturate).
        $number = (int) $matches[2];
        if ((string) $number !== $matches[2]) {
            return sprintf('Invalid card ID "%s": the number must not exceed %d.', $value, PHP_INT_MAX);
        }

        return new self($normalized, $matches[1], $number);
    }

    public static function of(string $prefix, int $number): self
    {
        if ($number <= 0) {
            throw new ValidationException('Card number must be a positive integer.', field: 'id');
        }

        return self::fromString($prefix . '-' . $number);
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    public function toString(): string
    {
        return $this->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
