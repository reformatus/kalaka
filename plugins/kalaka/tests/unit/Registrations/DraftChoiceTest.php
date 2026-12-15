<?php

declare(strict_types=1);

namespace Kalaka\Tests\Unit\Registrations;

use Kalaka\Forms\Api\AnswerSet;
use Kalaka\Forms\Api\DraftClaimChoice;
use Kalaka\Registrations\Draft\Draft;
use Kalaka\Registrations\Draft\DraftChoice;
use PHPUnit\Framework\TestCase;

/** What a choice does to the draft that stays (S74, N1106): shared by a person's and a guest's. */
final class DraftChoiceTest extends TestCase
{
    private const HASH = 'ab12';

    /** @param array<string, string> $answers */
    private function draft(array $answers, int $version = 3, int $page = 0, ?int $userId = null): Draft
    {
        $at = new \DateTimeImmutable('2026-11-20 10:00:00', new \DateTimeZone('UTC'));

        return new Draft(1, 7, $version, $userId, 'hash', new AnswerSet($answers), $page, $at, $at, claims: 2);
    }

    private function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-11-27 10:00:00', new \DateTimeZone('UTC'));
    }

    public function testMergeWritesTheIncomingAnswersOverTheKeptAndKeepsTheRest(): void
    {
        $kept = $this->draft(['name' => 'a', 'note' => 'régi']);

        $incoming = $this->draft(['note' => 'új', 'email' => 'e'], 5);
        DraftChoice::apply($kept, $incoming, DraftClaimChoice::Merge, self::HASH, $this->now());

        self::assertSame(['name' => 'a', 'note' => 'új', 'email' => 'e'], $kept->answers->answers);
        self::assertSame(5, $kept->formVersion);
        self::assertSame(3, $kept->claims);
        self::assertSame(self::HASH, $kept->resolvedClaim);
        self::assertSame('merge', $kept->resolvedChoice);
        self::assertEquals($this->now(), $kept->updatedAt);
    }

    public function testKeepLinkReplacesTheAnswersWithTheIncomingAndRaisesTheCount(): void
    {
        $kept = $this->draft(['name' => 'a']);

        $incoming = $this->draft(['note' => 'új'], 1);
        DraftChoice::apply($kept, $incoming, DraftClaimChoice::KeepLink, self::HASH, $this->now());

        self::assertSame(['note' => 'új'], $kept->answers->answers);
        self::assertSame(3, $kept->formVersion);
        self::assertSame(3, $kept->claims);
        self::assertSame('keep_link', $kept->resolvedChoice);
    }

    public function testKeepDraftChangesNothingButRecordsTheClaim(): void
    {
        $kept = $this->draft(['name' => 'a']);
        $updated = $kept->updatedAt;

        $incoming = $this->draft(['note' => 'új']);
        DraftChoice::apply($kept, $incoming, DraftClaimChoice::KeepDraft, self::HASH, $this->now());

        self::assertSame(['name' => 'a'], $kept->answers->answers);
        self::assertSame(2, $kept->claims);
        self::assertSame($updated, $kept->updatedAt);
        self::assertSame(self::HASH, $kept->resolvedClaim);
        self::assertSame('keep_draft', $kept->resolvedChoice);
    }

    /** #400: on a person's own draft the page follows the choice: merge and keep_link take the guest page and its form version; keep_draft keeps its own. */
    public function testOnAPersonsDraftThePageFollowsTheChoice(): void
    {
        $expected = [
            DraftClaimChoice::Merge->value => [2, 1],
            DraftClaimChoice::KeepLink->value => [2, 1],
            DraftClaimChoice::KeepDraft->value => [0, 3],
        ];
        foreach ([DraftClaimChoice::Merge, DraftClaimChoice::KeepLink, DraftClaimChoice::KeepDraft] as $choice) {
            $kept = $this->draft(['name' => 'a'], 3, 0, 9);
            $incoming = $this->draft(['note' => 'új'], 1, 2);

            DraftChoice::apply($kept, $incoming, $choice, self::HASH, $this->now());

            [$page, $version] = $expected[$choice->value];
            self::assertSame($page, $kept->page, $choice->value);
            self::assertSame($version, $kept->formVersion, $choice->value);
        }
    }

    /** #400: a guest's own draft keeps its page for every choice: the incoming handoff was never opened in the browser. */
    public function testAChoiceOnAGuestsDraftKeepsItsPage(): void
    {
        foreach ([DraftClaimChoice::Merge, DraftClaimChoice::KeepLink, DraftClaimChoice::KeepDraft] as $choice) {
            $kept = $this->draft(['name' => 'a'], 3, 2);
            $incoming = $this->draft(['note' => 'új'], 1, 0);

            DraftChoice::apply($kept, $incoming, $choice, self::HASH, $this->now());

            self::assertSame(2, $kept->page, $choice->value);
            self::assertSame(3, $kept->formVersion, $choice->value);
        }
    }
}
