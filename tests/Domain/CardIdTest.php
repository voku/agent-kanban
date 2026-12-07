<?php

declare(strict_types=1);

namespace voku\AgentKanban\Tests\Domain;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use voku\AgentKanban\Domain\CardId;
use voku\AgentKanban\Exception\ValidationException;

final class CardIdTest extends TestCase
{
    /** @return iterable<string, array{string, string, string, int}> */
    public static function validIds(): iterable
    {
        yield 'plain' => ['ABC-123', 'ABC-123', 'ABC', 123];
        yield 'normalised' => ['  abc-7 ', 'ABC-7', 'ABC', 7];
        yield 'digits in prefix' => ['K8S-1', 'K8S-1', 'K8S', 1];
        yield 'largest number' => ['ABC-' . PHP_INT_MAX, 'ABC-' . PHP_INT_MAX, 'ABC', PHP_INT_MAX];
    }

    #[DataProvider('validIds')]
    public function testBothEntryPointsAcceptAValidIdTheSameWay(string $input, string $id, string $prefix, int $number): void
    {
        foreach ([CardId::fromString($input), CardId::tryFromString($input)] as $cardId) {
            self::assertNotNull($cardId);
            self::assertSame($id, $cardId->toString());
            self::assertSame($prefix, $cardId->prefix);
            self::assertSame($number, $cardId->number);
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidIds(): iterable
    {
        yield 'empty' => ['', 'expected format PREFIX-NUMBER'];
        yield 'ad-hoc task id' => ['adhoc-task', 'expected format PREFIX-NUMBER'];
        yield 'leading zero' => ['ABC-01', 'expected format PREFIX-NUMBER'];
        yield 'zero' => ['ABC-0', 'expected format PREFIX-NUMBER'];
        yield 'digit-first prefix' => ['1ABC-1', 'expected format PREFIX-NUMBER'];
        yield 'NUL byte' => ["ABC-1\0", 'must not contain NUL bytes'];
        yield 'integer overflow' => ['ABC-99999999999999999999', 'the number must not exceed ' . PHP_INT_MAX];
        yield 'one above PHP_INT_MAX' => ['ABC-9223372036854775808', 'the number must not exceed ' . PHP_INT_MAX];
    }

    #[DataProvider('invalidIds')]
    public function testTryFromStringReturnsNullWhereFromStringThrows(string $input, string $reason): void
    {
        self::assertNull(CardId::tryFromString($input));

        try {
            CardId::fromString($input);
            self::fail('fromString() accepted ' . json_encode($input));
        } catch (ValidationException $exception) {
            self::assertStringContainsString($reason, $exception->getMessage());
            self::assertSame('id', $exception->field);
        }
    }
}
