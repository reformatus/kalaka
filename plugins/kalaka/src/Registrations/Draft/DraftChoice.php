<?php

declare(strict_types=1);

namespace Kalaka\Registrations\Draft;

use Kalaka\Forms\Api\DraftClaimChoice;

/**
 * What a person's choice does to the draft that stays (S74): shared by the logged-in person's choice
 * (`ResolveDraftClaim`) and a guest's, on their own guest draft (`ResolveGuestHandoff`, N1106). The incoming
 * answers are the link's or the quiz's.
 */
final class DraftChoice
{
    /**
     * merge writes the incoming answers over the kept draft's and keeps the rest; keep_link replaces the
     * answers with the incoming ones; keep_draft changes nothing. A choice that changes the answers raises the
     * draft's `claims` count (a save from before it is refused, `SaveDraft`). Every choice records the claim and
     * the choice on the kept draft, for a repeat.
     *
     * On a logged-in person's own draft (`ResolveDraftClaim`), the page follows the choice (#400): merge
     * and keep_link also take the incoming guest draft's page and the form version that page belongs to
     * (that is the page the login started on), while keep_draft keeps its own page and form version, and
     * nothing about page or version changes. A guest's own draft (`ResolveGuestHandoff`) keeps its page:
     * the incoming handoff was never opened in the browser, so its page (0) is not where the guest is.
     * [UNAPPROVED N2145]
     */
    public static function apply(
        Draft $kept,
        Draft $incoming,
        DraftClaimChoice $choice,
        string $claimHash,
        \DateTimeImmutable $now
    ): void {
        if ($choice !== DraftClaimChoice::KeepDraft) {
            $kept->answers = $choice === DraftClaimChoice::Merge
                ? $kept->answers->overwrittenBy($incoming->answers)
                : $incoming->answers;
            $kept->updatedAt = $now;
            ++$kept->claims;
        }
        if ($kept->userId !== null && $choice !== DraftClaimChoice::KeepDraft) {
            $kept->page = $incoming->page;
            $kept->formVersion = $incoming->formVersion;
        } elseif ($choice !== DraftClaimChoice::KeepDraft) {
            $kept->formVersion = max($kept->formVersion, $incoming->formVersion);
        }
        $kept->resolvedClaim = $claimHash;
        $kept->resolvedChoice = $choice->value;
    }
}
