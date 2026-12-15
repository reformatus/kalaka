<?php

declare(strict_types=1);

namespace Kalaka\Registrations\Api;

use Kalaka\Forms\Api\AnswerSet;
use Kalaka\Forms\Api\DraftClaimChoice;
use Kalaka\Forms\Api\FormDraft;
use Kalaka\Forms\Api\Forms;
use Kalaka\Foundation\Api\Actor\Actor;
use Kalaka\Foundation\Api\Actor\AccountActor;
use Kalaka\Foundation\Api\Actor\GuestActor;
use Kalaka\Foundation\Api\Error\PermissionDenied;
use Kalaka\Foundation\Api\UseCase\Runner;
use Kalaka\Registrations\Draft\ClaimDraft;
use Kalaka\Registrations\Draft\Draft;
use Kalaka\Registrations\Draft\DraftRepository;
use Kalaka\Registrations\Draft\HandOverPrefill;
use Kalaka\Registrations\Draft\ResolveDraftClaim;
use Kalaka\Registrations\Draft\ResolveGuestHandoff;
use Kalaka\Registrations\Draft\SaveDraft;
use Kalaka\Registrations\Draft\SettleHandoff;

/**
 * Drafts of registration forms (S74, owner ruling 2026-11-14), for the event form's host and the handoff:
 * what a form opens with, the autosave, a link's or the quiz's handoff as a guest draft, its claim by a
 * logged-in person and the person's choice when it meets their own draft. Reads run outside any
 * transaction; every write is a use case.
 */
final class Drafts
{
    /** @param ?Forms $forms made when first needed: `Forms`' own default host makes a `Drafts` */
    public function __construct(
        private readonly ?Runner $runner = null,
        private readonly DraftRepository $drafts = new DraftRepository(),
        private ?Forms $forms = null,
    ) {
    }

    /**
     * What the form opens with for the person: a logged-in person's own draft (saved as they go), with a
     * guest draft of the form under the cookie's token waiting for their choice; a guest's guest draft (the
     * one a link's handoff wrote or their own typing was saved into). An empty one when there is none, and
     * for a guest then `$guestStart`: their first answer gets the cookie.
     *
     * The guest draft waits for the person's choice (`claimConflict`) only when it sets a value their draft
     * does not hold (`linkChanges()`); the `wp` request's claim settles it otherwise, before the render. A
     * guest's draft is met in the same way by the handoff that waits in the handoff cookie (N1106): the
     * guest's own draft opens, and `claimConflict` says the handoff would change it.
     * `claims` is the draft's claim count, which the autosave carries back (`SaveDraft`). The opening page
     * (`FormDraft::$page`) is the draft's saved page against the form's current version, the guest draft's
     * while it waits for the person's choice.
     *
     * @param ?string $claimToken the token of the request's cookie
     * @param ?string $handoffToken the token of the request's handoff cookie
     */
    public function opening(
        int $eventId,
        int $formId,
        ?int $userId,
        ?string $claimToken,
        ?string $handoffToken = null
    ): FormDraft {
        $guest = $claimToken === null ? null : $this->guest($formId, $claimToken);
        if ($userId === null) {
            $waiting = $guest === null || $handoffToken === null ? null : $this->guest($formId, $handoffToken);
            $changes = $waiting === null ? 0 : count($this->changedKeys($formId, $guest, $waiting));

            return new FormDraft(
                $guest === null ? new AnswerSet() : $guest->answers,
                true,
                $changes > 0,
                $guest === null ? 0 : $guest->claims,
                $changes,
                guestStart: $guest === null,
                guestChoice: $changes > 0,
                page: $this->openingPage($formId, $guest)
            );
        }
        $own = $this->drafts->ofUser($eventId, $formId, $userId);
        if ($own === null) {
            return new FormDraft(
                $guest === null ? new AnswerSet() : $guest->answers,
                true,
                false,
                page: $this->openingPage($formId, $guest)
            );
        }
        $changes = $guest === null ? 0 : count($this->changedKeys($formId, $own, $guest));

        // While the guest draft waits for the person's choice, its page is the opening one: that is where
        // the login started. Once settled, the kept draft holds that page itself when the choice took the
        // guest answers; keep_draft keeps its own page (the claim paths).
        return new FormDraft(
            $own->answers,
            true,
            $changes > 0,
            $own->claims,
            $changes,
            page: $changes > 0 ? $this->openingPage($formId, $guest) : $this->openingPage($formId, $own)
        );
    }

    /**
     * What a link's or the quiz's answers (the guest draft under the token) would change in the person's own
     * draft of the form: each key whose value they set differently, with the link's answer as sent. Empty
     * when there is nothing to choose: no own draft, no guest draft, or no value changed. Ready for
     * the claim popup (S74, pass 2), but not in the page's context yet: what the popup shows is the owner's.
     *
     * @return array<string, mixed> field key → the link's answer
     */
    public function linkChanges(int $eventId, int $formId, int $userId, string $claimToken): array
    {
        $guest = $this->guest($formId, $claimToken);
        $own = $guest === null ? null : $this->drafts->ofUser($eventId, $formId, $userId);
        if ($guest === null || $own === null) {
            return [];
        }
        $changes = [];
        foreach ($this->changedKeys($formId, $own, $guest) as $key) {
            $changes[$key] = $guest->answers->answers[$key] ?? null;
        }

        return $changes;
    }

    /**
     * The choice that settled the claim under the token into the person's draft, through the claim route
     * (`ResolveDraftClaim`); null when there is none, or it was settled on the form's page with no choice.
     * A plain read, for the notice on the page that loads after the choice (S74, pass 2).
     */
    public function settledChoice(int $eventId, int $formId, int $userId, string $claimToken): ?DraftClaimChoice
    {
        $own = $this->drafts->ofUser($eventId, $formId, $userId);
        if ($own === null || $own->resolvedClaim !== DraftClaim::hash($claimToken)) {
            return null;
        }

        return $own->resolvedChoice === null ? null : DraftClaimChoice::tryFrom($own->resolvedChoice);
    }

    /**
     * The choice that settled the handoff under `$handoffToken` into the guest's draft under `$claimToken`
     * (`resolveGuest()`); null when there is none. A plain read, for the notice on the page that loads after
     * the choice (N1106).
     */
    public function settledGuestChoice(int $formId, string $claimToken, string $handoffToken): ?DraftClaimChoice
    {
        $own = $this->guest($formId, $claimToken);
        if ($own === null || $own->resolvedClaim !== DraftClaim::hash($handoffToken)) {
            return null;
        }

        return $own->resolvedChoice === null ? null : DraftClaimChoice::tryFrom($own->resolvedChoice);
    }

    /**
     * The page the form should open on for a draft: the page it was left on, but only against the form's
     * current version (a saved page names pages of the version it was saved against); 0 when there is no
     * draft, the form is gone, or the versions differ.
     */
    private function openingPage(int $formId, ?Draft $draft): int
    {
        if ($draft === null) {
            return 0;
        }
        $form = $this->forms()->form($formId);

        return $form !== null && $draft->formVersion === $form->version ? $draft->page : 0;
    }

    /** The guest draft of the form under the token: not claimed; a plain read. */
    private function guest(int $formId, string $claimToken): ?Draft
    {
        $found = $this->drafts->ofClaim(DraftClaim::hash($claimToken));

        return $found !== null && $found->isGuestOf($formId) ? $found : null;
    }

    /**
     * The keys whose value the guest draft sets differently from the person's own draft, compared as the
     * form's latest version would store them (`Forms::changedKeys()`); every key of the guest draft when the
     * form is gone.
     *
     * @return list<string>
     */
    private function changedKeys(int $formId, Draft $own, Draft $guest): array
    {
        $form = $this->forms()->form($formId);
        if ($form === null) {
            return array_map('strval', array_keys($guest->answers->answers));
        }

        return $this->forms()->changedKeys($this->forms()->definition($form), $own->answers, $guest->answers);
    }

    /** Whether a guest draft is kept under the token. */
    public function holds(string $claimToken): bool
    {
        $found = $this->drafts->ofClaim(DraftClaim::hash($claimToken));

        return $found !== null && $found->userId === null;
    }

    /**
     * The autosave: the answers as the logged-in person's draft of the form; or, for a guest (owner ruling
     * 2026-11-26), as the guest draft under the cookie's token, created at the first save. A guest draft is
     * found again only by the token's hash, which is never stored: a guest with no draft of this form under
     * their token gets a new token (the cookie's other-form draft, if any, is deleted: one browser holds one).
     *
     * A logged-in person's save is refused as a `VersionConflict` while the cookie's token names an
     * unclaimed guest draft of the form (`SaveDraft`): the page was opened before the person chose on that
     * guest draft (`ClaimDraft`'s Conflict), and its answers are never written over the draft the choice
     * may bring (S74).
     *
     * With no answers (`null`, a bare page move, #400) the save is page-only (`SaveDraft::movePage()`): it
     * stores only the page of a draft that already exists and that still carries the save's claims count and
     * form version; it never creates a draft and never issues a token, and it changes nothing, quietly, when
     * there is no such draft to move.
     *
     * @param ?AnswerSet $answers the answers to keep, or null for a page-only save
     * @param int $claims the draft's claim count the page opened with (`FormDraft::$claims`)
     * @param ?string $claimToken the token of the request's cookie
     * @return ?string the claim token for the cookie when the actor is a guest and the save is not page-only;
     *                 null for a logged-in person and for every page-only save
     * @throws PermissionDenied for any other actor
     * @throws \Kalaka\Foundation\Api\Error\VersionConflict when a claim changed the draft since the page opened,
     *                                                      or waits for the person's choice on it (never for a
     *                                                      page-only save)
     * @throws \Kalaka\Foundation\Api\Error\KalakaException
     */
    public function save(
        int $eventId,
        int $formId,
        int $version,
        ?AnswerSet $answers,
        int $page,
        int $claims,
        Actor $actor,
        ?string $claimToken = null
    ): ?string {
        $input = [
            'event_id' => $eventId,
            'form_id' => $formId,
            'form_version' => $version,
            'page' => min($page, 65535),
            'claims' => $claims,
        ];
        if ($actor instanceof GuestActor) {
            if ($answers === null) {
                // Page-only: the guest draft the cookie names, if any; no token is generated for a move.
                if ($claimToken !== null) {
                    $input['claim_hash'] = DraftClaim::hash($claimToken);
                }
                $this->runner()->run(new SaveDraft(null), $input, $actor);

                return null;
            }
            $held = $claimToken !== null && $this->holdsOf($formId, $claimToken);
            $token = $held ? $claimToken : DraftClaim::generate();
            $input['claim_hash'] = DraftClaim::hash($token);
            if (!$held && $claimToken !== null) {
                $input['replaces'] = DraftClaim::hash($claimToken);
            }
            $this->runner()->run(new SaveDraft($answers), $input, $actor);

            return $token;
        }
        if (!$actor instanceof AccountActor) {
            $error = new PermissionDenied();
            throw $error;
        }
        if ($claimToken !== null) {
            // The browser's cookie: `SaveDraft` refuses the save while it names an unclaimed guest draft of the
            // form (a claim waits for the person's choice), as it refuses one from before a claim.
            $input['claim_hash'] = DraftClaim::hash($claimToken);
        }
        $this->runner()->run(new SaveDraft($answers), $input, $actor);

        return null;
    }

    /** Whether a guest draft of the form is kept under the token: a save of it updates, any other creates. */
    public function holdsOf(int $formId, string $claimToken): bool
    {
        return $this->guest($formId, $claimToken) !== null;
    }

    /**
     * Keeps a link's or the quiz's answers as a guest draft under a new claim token, and returns the token for
     * the handoff cookie. It waits there for the next page load to settle it against the draft the browser
     * already holds (`settleHandoff()`; N1106): the draft cookie's draft is never read or changed here, since
     * the quiz's cross-site POST does not carry that cookie. The draft has no expiry of its own: it lives until
     * the form is sent or the registration has closed (owner ruling 2026-11-26).
     *
     * @param ?string $earlierToken the token of the request's handoff cookie: a handoff left waiting is replaced
     * @return string the claim token
     * @throws \Kalaka\Foundation\Api\Error\KalakaException
     */
    public function handOver(
        int $eventId,
        int $formId,
        int $version,
        AnswerSet $answers,
        ?string $earlierToken,
        Actor $actor
    ): string {
        $token = DraftClaim::generate();
        $input = [
            'event_id' => $eventId,
            'form_id' => $formId,
            'form_version' => $version,
            'claim_hash' => DraftClaim::hash($token),
        ];
        if ($earlierToken !== null) {
            $input['replaces'] = DraftClaim::hash($earlierToken);
        }
        $this->runner()->run(new HandOverPrefill($answers), $input, $actor);

        return $token;
    }

    /**
     * The page load after a handoff (N1106): the handoff that waits under `$handoffToken` meets the guest draft
     * under `$claimToken`, if any. `Claimed`: it is the browser's draft now, to be moved into the draft cookie;
     * `Settled`: the link changes none of the guest's values, so it is dropped (keep_draft); `Conflict`: it
     * would change one, and waits for the choice (`resolveGuest()`); `Gone` and `OtherForm` as `claim()`.
     *
     * @throws \Kalaka\Foundation\Api\Error\KalakaException
     */
    public function settleHandoff(
        int $formId,
        string $handoffToken,
        ?string $claimToken,
        Actor $actor
    ): DraftClaimOutcome {
        // The form is read before the run (`Forms` reads posts, never inside a transaction).
        $form = $this->forms()->form($formId);
        $definition = $form === null ? null : $this->forms()->definition($form);
        $input = ['form_id' => $formId, 'handoff_hash' => DraftClaim::hash($handoffToken)];
        if ($claimToken !== null) {
            $input['claim_hash'] = DraftClaim::hash($claimToken);
        }
        $outcome = $this->runner()->run(new SettleHandoff($definition, $this->forms()), $input, $actor);

        return $outcome instanceof DraftClaimOutcome ? $outcome : DraftClaimOutcome::Gone;
    }

    /**
     * The guest's choice between the handoff under `$handoffToken` and their own draft under `$claimToken`
     * (N1106): settled on their draft, which keeps its token. Safe to repeat as `resolve()` is.
     *
     * @throws DraftClaimRefused the handoff or the draft is gone or of another form, or settled with another choice
     * @throws \Kalaka\Foundation\Api\Error\KalakaException
     */
    public function resolveGuest(
        int $formId,
        string $claimToken,
        string $handoffToken,
        DraftClaimChoice $choice,
        GuestActor $actor
    ): void {
        $this->runner()->run(new ResolveGuestHandoff(), [
            'form_id' => $formId,
            'handoff_hash' => DraftClaim::hash($handoffToken),
            'claim_hash' => DraftClaim::hash($claimToken),
            'choice' => $choice->value,
        ], $actor);
    }

    /**
     * The logged-in person claims the guest draft under the token: it becomes their draft, or, against their
     * own, waits for their choice when it changes a value (`Conflict`) and is dropped when it does not
     * (`Settled`, keep_draft).
     *
     * @throws \Kalaka\Foundation\Api\Error\KalakaException
     */
    public function claim(int $formId, string $token, AccountActor $actor): DraftClaimOutcome
    {
        // The form is read before the run (`Forms` reads posts, never inside a transaction).
        $form = $this->forms()->form($formId);
        $definition = $form === null ? null : $this->forms()->definition($form);
        $outcome = $this->runner()->run(
            new ClaimDraft($definition, $this->forms()),
            ['form_id' => $formId, 'claim_hash' => DraftClaim::hash($token)],
            $actor
        );

        return $outcome instanceof DraftClaimOutcome ? $outcome : DraftClaimOutcome::Gone;
    }

    /**
     * The person's choice between the guest draft under the token and their own draft. Safe to repeat: the
     * same choice again answers as the first did.
     *
     * @throws PermissionDenied for anyone not logged in
     * @throws DraftClaimRefused the claim is gone (deleted on send or swept after the close), of another form,
     *                           or settled with another choice
     * @throws \Kalaka\Foundation\Api\Error\KalakaException
     */
    public function resolve(int $eventId, int $formId, string $token, DraftClaimChoice $choice, Actor $actor): void
    {
        if (!$actor instanceof AccountActor) {
            $error = new PermissionDenied();
            throw $error;
        }
        $this->runner()->run(new ResolveDraftClaim(), [
            'event_id' => $eventId,
            'form_id' => $formId,
            'claim_hash' => DraftClaim::hash($token),
            'choice' => $choice->value,
        ], $actor);
    }

    private function forms(): Forms
    {
        return $this->forms ??= new Forms();
    }

    private function runner(): Runner
    {
        return $this->runner ?? Runner::current();
    }
}
