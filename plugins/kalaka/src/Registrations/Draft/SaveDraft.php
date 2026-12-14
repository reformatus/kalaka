<?php

declare(strict_types=1);

namespace Kalaka\Registrations\Draft;

use Kalaka\Forms\Api\AnswerSet;
use Kalaka\Foundation\Api\Actor\AccountActor;
use Kalaka\Foundation\Api\Actor\GuestActor;
use Kalaka\Foundation\Api\Error\PermissionDenied;
use Kalaka\Foundation\Api\Error\VersionConflict;
use Kalaka\Foundation\Api\UseCase\Context;
use Kalaka\Foundation\Api\UseCase\PublicUseCase;

/**
 * The autosave (S74): keeps the answers as the logged-in person's draft of the form, one per event, form
 * and person, created at the first answer; or, for a guest (owner ruling 2026-11-26), as the guest draft under
 * the claim token's hash (`claim_hash`), the one a link's or the quiz's handoff writes: the first save creates
 * it (and deletes the guest draft of another form the same browser held, `replaces`: one browser holds one),
 * a later one updates it. The
 * answers come through the constructor, already reduced to the form's own keys by the route; they are
 * never input, so they never reach a failed run's audit entry.
 *
 * A save carries the draft's `claims` count its page opened with. When a claim changed the draft since
 * (`ClaimDraft`, `ResolveDraftClaim`), the count differs and the save is refused as a `VersionConflict`:
 * the answers of a page from before the claim never write over what the claim brought. Saves alone never
 * change the count, so two tabs' saves still both go in, the last one winning. A first save, with no draft
 * yet, starts the draft at the count it carries. A guest's draft has a count too (N1106): a guest's choice on a
 * link's answers that changed it (`ResolveGuestHandoff`) raises it, and a save from the page before it is refused.
 *
 * A logged-in person's save also carries the browser's claim token when the cookie holds one, and is refused
 * as a `VersionConflict` while that token names an unclaimed guest draft of the form (`DraftClaim::current()`
 * through `Drafts::save()`): a claim waits for the person's choice, so the page was opened before it, and
 * the count alone cannot tell (a claim that changed nothing keeps it).
 *
 * A save with no answers (a bare page move, #400) is page-only: it changes only the page of a draft that
 * already exists (the person's own, or the guest draft the cookie names), and only when that draft's
 * `claims` count and `form_version` still match the save's. It never creates a draft, never touches the
 * answers, and when it would change nothing (no draft, a mismatch, or a guest draft still waiting for a
 * logged-in person's choice) it answers quietly: no `VersionConflict`, so the page never reloads for a
 * move that stored nothing.
 */
final class SaveDraft implements PublicUseCase
{
    /** @param ?AnswerSet $answers null for a page-only save (#400): the draft's answers are never touched */
    public function __construct(
        private readonly ?AnswerSet $answers,
        private readonly DraftRepository $drafts = new DraftRepository(),
    ) {
    }

    public static function name(): string
    {
        return 'kalaka-portal/save-draft';
    }

    public function inputSchema(): array
    {
        $hash = ['type' => 'string', 'pattern' => '^[0-9a-f]{64}$'];

        return [
            'type' => 'object',
            'properties' => [
                'claim_hash' => $hash,
                'replaces' => $hash,
                'event_id' => ['type' => 'integer', 'minimum' => 1],
                'form_id' => ['type' => 'integer', 'minimum' => 1],
                'form_version' => ['type' => 'integer', 'minimum' => 1],
                'page' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 65535],
                'claims' => ['type' => 'integer', 'minimum' => 0],
            ],
            'required' => ['event_id', 'form_id', 'form_version', 'page', 'claims'],
            'additionalProperties' => false,
        ];
    }

    public function registrations(array $input): array
    {
        return [];
    }

    public function execute(array $input, Context $context): null
    {
        $answers = $this->answers;
        if ($answers === null) {
            return $this->movePage($input, $context);
        }
        $actor = $context->actor();
        if ($actor instanceof GuestActor && isset($input['claim_hash'])) {
            return $this->executeGuest($input, $context, $answers);
        }
        if (!$actor instanceof AccountActor) {
            $error = new PermissionDenied();
            throw $error;
        }
        $eventId = (int) $input['event_id'];
        $formId = (int) $input['form_id'];
        $claims = (int) $input['claims'];
        $now = $context->now();

        $claimHash = $input['claim_hash'] ?? null;
        if ($claimHash !== null) {
            $guest = $this->drafts->ofClaim($claimHash);
            if ($guest !== null && $guest->isGuestOf($formId)) {
                // The browser's cookie names an unclaimed guest draft of this form: the page was opened before
                // the person chose on it (`ClaimDraft`'s Conflict), or before they logged in on it. Its answers
                // are never written over the draft that choice may bring, whatever counts the two carry.
                $error = new VersionConflict();
                throw $error;
            }
        }

        $draft = $this->drafts->ofUser($eventId, $formId, $actor->userId, $context);
        if ($draft === null) {
            $new = new Draft(
                $eventId,
                $formId,
                (int) $input['form_version'],
                $actor->userId,
                null,
                $answers,
                (int) $input['page'],
                $now,
                $now,
                null,
                claims: $claims
            );
            if ($this->drafts->insertNew($new, $context) !== null) {
                return null;
            }
            // Another tab's first save came first: this one updates it.
            $draft = $this->drafts->ofUser($eventId, $formId, $actor->userId, $context);
            if ($draft === null) {
                return null;
            }
        }
        if ($draft->claims !== $claims) {
            // A page from before a claim that changed the draft (S74, pass 2): its answers are not kept.
            $error = new VersionConflict();
            throw $error;
        }
        $draft->formVersion = (int) $input['form_version'];
        $draft->answers = $answers;
        $draft->page = (int) $input['page'];
        $draft->updatedAt = $now;
        $this->drafts->upsert($draft, $context);

        return null;
    }

    /**
     * A page-only save (#400): the page of the draft that already exists, nothing else. It changes nothing,
     * quietly, when there is no such draft, when the draft's claims count or form version is not the save's,
     * or (for a logged-in person) while the cookie's guest draft still waits for their choice.
     *
     * @param array<string, mixed> $input
     */
    private function movePage(array $input, Context $context): null
    {
        $actor = $context->actor();
        $eventId = (int) $input['event_id'];
        $formId = (int) $input['form_id'];
        $claims = (int) $input['claims'];
        $version = (int) $input['form_version'];

        if ($actor instanceof GuestActor) {
            if (!isset($input['claim_hash'])) {
                return null;
            }
            $draft = $this->drafts->ofClaim((string) $input['claim_hash'], $context);
            if ($draft === null || !$draft->isGuestOf($formId)) {
                return null;
            }
        } elseif ($actor instanceof AccountActor) {
            if (isset($input['claim_hash'])) {
                $guest = $this->drafts->ofClaim((string) $input['claim_hash']);
                if ($guest !== null && $guest->isGuestOf($formId)) {
                    // A claim still waits for the person's choice: a move changes nothing, quietly.
                    return null;
                }
            }
            $draft = $this->drafts->ofUser($eventId, $formId, $actor->userId, $context);
            if ($draft === null) {
                return null;
            }
        } else {
            $error = new PermissionDenied();
            throw $error;
        }
        if ($draft->claims !== $claims || $draft->formVersion !== $version) {
            return null;
        }
        $draft->page = (int) $input['page'];
        $draft->updatedAt = $context->now();
        $this->drafts->upsert($draft, $context);

        return null;
    }

    /**
     * A guest's save: the guest draft of the form under the hash is updated, or created when there is none
     * (the first answer, or one swept or deleted since).
     *
     * @param array<string, mixed> $input
     */
    private function executeGuest(array $input, Context $context, AnswerSet $answers): null
    {
        $eventId = (int) $input['event_id'];
        $formId = (int) $input['form_id'];
        if (isset($input['replaces'])) {
            $earlier = $this->drafts->ofClaim((string) $input['replaces'], $context);
            if ($earlier !== null && $earlier->userId === null) {
                $this->drafts->delete($earlier, $context);
            }
        }
        $now = $context->now();
        $draft = $this->drafts->ofClaim((string) $input['claim_hash'], $context);
        if ($draft === null || !$draft->isGuestOf($formId)) {
            $this->drafts->upsert(new Draft(
                $eventId,
                $formId,
                (int) $input['form_version'],
                null,
                (string) $input['claim_hash'],
                $answers,
                (int) $input['page'],
                $now,
                $now,
                claims: (int) $input['claims'],
            ), $context);

            return null;
        }
        if ($draft->claims !== (int) $input['claims']) {
            // A page from before a choice that changed the guest's draft (N1106): its answers are not kept.
            $error = new VersionConflict();
            throw $error;
        }
        $draft->formVersion = (int) $input['form_version'];
        $draft->answers = $answers;
        $draft->page = (int) $input['page'];
        $draft->updatedAt = $now;
        $this->drafts->upsert($draft, $context);

        return null;
    }
}
