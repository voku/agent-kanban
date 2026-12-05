<?php

declare(strict_types=1);

namespace voku\AgentKanban\Tests\ExternalIssue;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentKanban\Domain\ExternalIssueRef;
use voku\AgentKanban\ExternalIssue\CardIssueObservation;
use voku\AgentKanban\ExternalIssue\CardIssueObserver;
use voku\AgentKanban\ExternalIssue\ExternalIssueStatus;
use voku\AgentKanban\Tests\Support\CardFactory;

final class CardIssueObserverTest extends TestCase
{
    public function testAKeyInTheActiveQueryIsActive(): void
    {
        $observation = (new CardIssueObserver())->observe(CardFactory::make('ABC-1'), self::listing(['ABC-1']), 'q');

        self::assertSame(ExternalIssueStatus::Active, $observation->status);
        self::assertSame(CardIssueObservation::BASIS_CARD_ID, $observation->basis);
        self::assertSame(CardIssueObservation::SOURCE_ACTIVE_QUERY, $observation->source);
    }

    public function testAbsenceFromTheActiveQueryIsUnknownNotClosure(): void
    {
        foreach ([
            'card id' => [CardFactory::make('ABC-1'), CardIssueObservation::BASIS_CARD_ID, 'ABC-1'],
            'explicit reference' => [CardFactory::make('ABC-1', externalIssue: new ExternalIssueRef('jira', 'PROJ-9')), CardIssueObservation::BASIS_EXPLICIT_REFERENCE, 'PROJ-9'],
        ] as $label => [$card, $basis, $key]) {
            $observation = (new CardIssueObserver())->observe($card, self::listing(['OTHER-1']), 'q');

            self::assertSame(ExternalIssueStatus::Unknown, $observation->status, $label);
            self::assertSame(CardIssueObservation::SOURCE_ABSENT_FROM_QUERY, $observation->source, $label);
            self::assertSame($basis, $observation->basis, $label);
            self::assertSame($key, $observation->key, $label);
        }
    }

    public function testAnExplicitLookupAnswerDecidesAndTheQueryIsNotAsked(): void
    {
        foreach (ExternalIssueStatus::cases() as $status) {
            $provider = self::lookup(['PROJ-9' => $status]);
            $card = CardFactory::make('ABC-1', externalIssue: new ExternalIssueRef('jira', 'PROJ-9'));

            $observation = (new CardIssueObserver())->observe($card, $provider, 'q');

            self::assertSame($status, $observation->status);
            self::assertSame(CardIssueObservation::SOURCE_STATUS_LOOKUP, $observation->source);
            self::assertSame(['PROJ-9'], $provider->asked);
            self::assertSame(0, $provider->queries);
        }
    }

    public function testACardPointingAtAnotherSystemIsNotObserved(): void
    {
        $provider = self::lookup([]);
        $card = CardFactory::make('ABC-1', externalIssue: new ExternalIssueRef('github', '42'));

        $observation = (new CardIssueObserver())->observe($card, $provider, 'q');

        self::assertNull($observation->status);
        self::assertNull($observation->source);
        self::assertSame(CardIssueObservation::BASIS_OTHER_SYSTEM, $observation->basis);
        self::assertSame([], $provider->asked);
    }

    public function testAnActiveListingTheCallerAlreadyFetchedIsReused(): void
    {
        $provider = self::listing(['ABC-1']);

        $observation = (new CardIssueObserver())->observe(CardFactory::make('ABC-1'), $provider, 'q', []);

        self::assertSame(ExternalIssueStatus::Unknown, $observation->status);
        self::assertSame(0, $provider->queries);
    }

    public function testProviderFailuresReachTheCaller(): void
    {
        $this->expectException(RuntimeException::class);

        (new CardIssueObserver())->observe(CardFactory::make('ABC-1'), self::listing([], fail: true), 'q');
    }

    /** @param list<string> $keys */
    private static function listing(array $keys, bool $fail = false): ListingIssueProvider
    {
        return new ListingIssueProvider($keys, $fail);
    }

    /** @param array<string, ExternalIssueStatus> $statuses */
    private static function lookup(array $statuses): LookupIssueProvider
    {
        return new LookupIssueProvider($statuses);
    }
}
