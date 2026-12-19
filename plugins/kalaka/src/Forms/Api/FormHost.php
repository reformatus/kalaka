<?php

declare(strict_types=1);

namespace Kalaka\Forms\Api;

use Kalaka\Foundation\Api\Actor\Actor;

/**
 * What the form engine (`Forms\Engine`) asks the thing a form belongs to: everything about it that the
 * engine does not know itself. Kaláka's event form (`Forms\EventFormHost`) is the first host. The engine
 * never imports Events, Registrations, ParticipantFields or Admin; it asks here (deptrac: the
 * `Forms Engine` layer). Like `BlockHost`, it lets the engine work without knowing the module behind it.
 *
 * The nine ways in: the facts a condition reads besides the answers (`factTypes()`, `facts()`), the
 * access refusals (`refusals()`, `window()`), the scope a field key must be unique in (`keyProblem()`),
 * the values the form opens with (`prefill()`), the person's draft (`draft()`, `saveDraft()`,
 * `resolveDraftClaim()`), the options of the set a request field names (`requestOptions()`), what a submit
 * does (`submitToken()`, `submit()`), what the after-submit section reads (`afterSubmitTypes()`), whether
 * the form needs an account (`accountStep()`), and the texts it shows where a form leaves a label empty
 * (`labelFallbacks()`).
 */
interface FormHost
{
    /**
     * The keys besides its answers that a form's conditions may read, and their types: the parse checks
     * every condition against them. Asked for the form, so a host may declare keys that only some forms have.
     *
     * @return array<string, ValueType>
     */
    public function factTypes(Form $form): array;

    /**
     * Of the keys that the conditions of any revision of the form read and `factTypes()` does not declare, the
     * ones that were valid once and are gone now (e.g. a custom point staff removed), with their types. A
     * revision that reads one still parses, and the key reads as empty (none), so the condition is unknown and
     * its branch does not hold. Asked only when a definition is read, never when it is saved.
     *
     * @param list<string> $keys
     * @return array<string, ValueType>
     */
    public function goneTypes(Form $form, array $keys): array;

    /**
     * The values of `factTypes()` for the form, as of `$now` (the request's moment, the one the page's refusals
     * read); null when what the form belongs to is gone (the form's page then shows it unavailable, and its
     * routes answer `NotFound`).
     */
    public function facts(Form $form, \DateTimeImmutable $now): ?ValueContext;

    /**
     * What keeps the form from being used now, in the order the page shows them (the first one). It reads the
     * request's active registration (an additional form acts on it) and the logged-in user, and nothing else
     * from the request: no other cookie or request state; the caller passes the moment, the person's roles and
     * whether the form's password was given.
     *
     * @param list<string> $roles
     * @return list<AccessRefusal>
     */
    public function refusals(Form $form, \DateTimeImmutable $now, array $roles, bool $passwordGiven): array;

    /**
     * The window the form takes answers in, from its opening to its closing instant: for the page's
     * text when `refusals()` gives `OutsideRegistrationWindow`. Either is null when it is not set.
     *
     * @return array{opens: ?\DateTimeImmutable, closes: ?\DateTimeImmutable}
     */
    public function window(Form $form): array;

    /**
     * The first problem of the content of the form's current version against the keys beyond the form
     * that its field keys must agree with; null when there is none.
     *
     * @return array{string, string}|null the problem code and the field key
     */
    public function keyProblem(Form $form, string $content): ?array;

    /**
     * The stored values the form opens with, by field key (events-and-forms.md, "Prefill from a link"),
     * e.g. for an additional form the current field values of the registration it writes to. The engine turns
     * each into its field's answer (`FieldType::prefill()`) and renders the form for those answers. Read
     * when the page renders, outside any transaction.
     *
     * @return array<string, string>
     */
    public function prefill(Form $form): array;

    /**
     * The person's draft the form opens with (S74), read when the page renders, outside any transaction:
     * its answers are laid over `prefill()`'s. An empty `FormDraft` when there is none.
     */
    public function draft(Form $form): FormDraft;

    /**
     * Keeps the answers as the person's draft of the form (S74, the autosave), as a use case: a logged-in
     * person's draft, or a guest's guest draft under the claim token of the request's cookie, which the host
     * sets (owner ruling 2026-11-26). Any other actor is refused.
     *
     * @param int $version the form version the answers were given against
     * @param ?AnswerSet $answers the answers to keep, or null for a page-only save (#400): only the page of
     *        a draft that already exists is stored (and only while it still carries the save's claims count
     *        and form version); no draft is created, no cookie set, and nothing changes, quietly, when there
     *        is no such draft
     * @param int $claims the draft's claim count the page opened with (`FormDraft::$claims`)
     * @throws \Kalaka\Foundation\Api\Error\VersionConflict when a claim changed the draft since (never for a
     *        page-only save)
     * @throws \Kalaka\Foundation\Api\Error\KalakaException
     */
    public function saveDraft(
        Form $form,
        int $version,
        ?AnswerSet $answers,
        int $page,
        int $claims,
        Actor $actor
    ): void;

    /**
     * Settles a link's answers against the person's own draft with the person's choice (S74); for a guest, the
     * handoff that waits against their own guest draft (N1106). Safe to repeat: the same choice again answers as
     * the first did; a claim that cannot be applied is refused.
     *
     * @throws \Kalaka\Foundation\Api\Error\KalakaException
     */
    public function resolveDraftClaim(Form $form, DraftClaimChoice $choice, Actor $actor): void;

    /**
     * The options of the set a request field names (`RequestFieldType`), for the
     * form: null when the form's event has no such set in request mode (the form is then unusable). Read
     * when the definition is parsed, outside any transaction.
     */
    public function requestOptions(Form $form, int $setId): ?RequestOptions;

    /** A new submit token, issued on every render of the form's page into its hidden field. */
    public function submitToken(): string;

    /**
     * What a submit does: it checks the answers again, stores them, and gives the submit route's answer.
     *
     * @param array<array-key, mixed> $answers field key → the answer as sent
     * @param list<string> $roles
     * @return array<string, mixed> the submit route's answer
     * @throws \Kalaka\Foundation\Api\Error\KalakaException
     */
    public function submit(
        int $formId,
        int $version,
        array $answers,
        string $token,
        array $roles,
        bool $passwordGiven,
        Actor $actor
    ): array;

    /**
     * The keys the after-submit section's conditions and values may read, and their types.
     *
     * @return array<string, ValueType>
     */
    public function afterSubmitTypes(): array;

    /**
     * Whether the form needs an account for someone not logged in (`Required`), or offers one
     * (`Offered`); null when the form has no accounts (then a logged-in person is not the owner either).
     * Reads no current user: the form page, its re-fetch and the account block ask it for anyone.
     */
    public function accountStep(Form $form): ?AccountStep;

    /**
     * The participant field keys the host's current state requires a registration form to hold, required and
     * outside any condition (`Engine\SlotRules::requiredFieldProblem()`); none for another placement. A form
     * being served that lacks one is closed, like one without the account block.
     *
     * @return list<string>
     */
    public function slotRequiredKeys(Form $form): array;

    /**
     * The extra-charge keys an extra-charge caller points at for the form's event (the late fee's charge): a
     * form of the event must not hold a field with such a key, anywhere in it, because the charge is set by the
     * system, not answered (`Engine\SlotRules::pointedFieldProblem()`). A form being served that holds one is
     * closed, like one without the account block; a published save holding one is refused.
     *
     * @return list<string>
     */
    public function pointedChargeKeys(Form $form): array;

    /**
     * The event's extra charges with a payer question, as the charge's field key and its payer question's key
     * (`Engine\SlotRules::payerQuestionProblem()`): a form holding a charge's key must hold that charge's payer
     * question too, and not as a multi-select choice. A form being served that breaks the rule is closed, like
     * one without the account block; a published save breaking it is refused.
     *
     * @return list<array{charge: string, payer: string}>
     */
    public function payerQuestions(Form $form): array;

    /**
     * The field keys of the event that drive money: extension-declared fields and money-relevant ones (the
     * price tier, the share's two answers, offer consents, extra charges, the donation, the congregation
     * field), and the keys a fee component charges whatever the event's settings say
     * (`Pricing\Api\ChargesFixedKeys`), whether or not a field holds them yet. The keys a form holds join its
     * triggers while it holds the price preview block (S75), from these declarations, never a hand list.
     *
     * @return list<string>
     */
    public function moneyRelevantKeys(Form $form): array;

    /**
     * The price preview block's markup for the answers as they stand (S75): per payer, each line and the total it
     * would owe if the form were submitted now, computed read-only over the walk's stored values; null for a form
     * without the block, an additional form, or a form whose host is gone. A refused or failed composition gives
     * the block's one fixed text, except no tier chosen yet, which gives the empty element — never a failed
     * answer.
     *
     * @param array<array-key, mixed> $answers field key → the answer as sent
     */
    public function pricePreview(
        Form $form,
        FormDefinition $definition,
        array $answers,
        Facts $facts,
        \DateTimeImmutable $now
    ): ?string;

    /**
     * The participant fields' own texts by field key, which a form shows where it leaves a label empty
     * (events-and-forms.md, "Fields"): `title` for a field block's empty question title, and each option's label by
     * its value (retired options included, so a stored value still reads) for a choice option's empty label. Asked
     * only when a form's field block has an empty label, and read when the definition is parsed or the blocks are
     * rendered, outside any transaction. A key the host has no field for is left out.
     *
     * @return array<string, array{title: string, options: array<string, string>}>
     */
    public function labelFallbacks(Form $form): array;
}
