<?php

declare(strict_types=1);

namespace Kalaka\Registrations\Api;

use Kalaka\Events\Api\AccountMode;
use Kalaka\Events\Api\Event;
use Kalaka\Events\Api\Events;
use Kalaka\Forms\Api\AccessRefusal;
use Kalaka\Forms\Api\AfterSubmit;
use Kalaka\Forms\Api\Form;
use Kalaka\Forms\Api\FormDefinition;
use Kalaka\Forms\Api\FormPlacement;
use Kalaka\Forms\Api\FormRefused;
use Kalaka\Forms\Api\Forms;
use Kalaka\Foundation\Api\Actor\AccountActor;
use Kalaka\Foundation\Api\Actor\Actor;
use Kalaka\Foundation\Api\Entry\Boundary;
use Kalaka\Foundation\Api\Error\InvalidInput;
use Kalaka\Foundation\Api\Error\NotFound;
use Kalaka\Foundation\Api\Error\RuleViolation;
use Kalaka\Foundation\Api\Error\SystemFailure;
use Kalaka\Foundation\Api\Error\VersionConflict;
use Kalaka\Foundation\Api\Module\Contributions;
use Kalaka\Foundation\Api\UseCase\Runner;
use Kalaka\ParticipantFields\Api\ParticipantFields;
use Kalaka\Registrations\Account\AccountOutcome;
use Kalaka\Registrations\FieldValue\FieldValueRepository;
use Kalaka\Registrations\SubmitAdditionalForm;
use Kalaka\Forms\Api\FormTerminal;
use Kalaka\Forms\Api\InvalidAnswers;
use Kalaka\Forms\Api\ValidatedAnswers;
use Kalaka\Registrations\SubmitRegistration;

/**
 * The submit of a form, as the form page's entry point calls it. Before the transaction
 * it reads the form, its definition and the event, and checks the answers with the event's values
 * (`Forms::validate()`, the walk every render uses: answers whose conditions do not hold are dropped);
 * then it runs `kalaka-portal/submit-registration` for a registration form, which decides the rest under
 * the event's lock, or `kalaka-portal/submit-additional-form` for an additional form (S60), which writes to
 * the active registration the request names (`SubmitRequest::$target`) and asks the field types what a blank
 * answer clears before its transaction opens.
 * When the event changed between the two, the answers are checked again, up to `ATTEMPTS` times.
 *
 * Accounts (S15, by the event's account mode): before any transaction it decides what the submit does about
 * accounts (`accountOutcome()`): a logged-in person owns the registration, and someone not logged in may
 * submit only in `optional` mode. The account itself was created earlier, on WordPress's registration page
 * (`Account\SignUpPage`).
 *
 * Seat claims (N8): the limited choices of the answers come from the contributed `SeatClaimSource`s (none on
 * main until a module builds a limited choice), asked on every attempt for the answers as checked then, and
 * go to the use case, which locks the pools and takes the seats.
 */
final class RegistrationSubmit
{
    public const ATTEMPTS = 3;

    /**
     * @param list<SeatClaimSource>|null $seatClaimSources null: the contributed ones; a test passes its own
     */
    public function __construct(
        private readonly ?Runner $runner = null,
        private readonly Forms $forms = new Forms(),
        private readonly Events $events = new Events(),
        private readonly ParticipantFields $participantFields = new ParticipantFields(),
        private readonly FieldValueRepository $values = new FieldValueRepository(),
        private readonly Registrations $registrations = new Registrations(),
        private readonly ?array $seatClaimSources = null,
        private readonly SecretLinks $links = new SecretLinks(),
    ) {
    }

    /**
     * The default after-submit text of each status, shown when the form has no after-submit section or it
     * fails to render (#161 N14; the waitlisted text owner 2026-11-13).
     */
    public const DEFAULT_REGISTERED = 'Köszönjük a jelentkezésedet! A további tudnivalókat e-mailben küldjük el.';

    public const DEFAULT_WAITLISTED = 'Köszönjük a jelentkezésedet! Jelenleg nincs szabad hely, ezért várólistára '
        . 'kerültél. Figyeld az e-maileidet: értesítünk, ha be tudunk hívni az eseményre.';

    /** The default after-submit text of an additional form's submission (S60), whatever the status. */
    public const DEFAULT_SUPPLEMENT = 'Köszönjük, a válaszaidat elmentettük.';

    /**
     * @param Actor $actor the person: `GuestActor`, or `AccountActor` when logged in
     * @throws NotFound no published form with that ID, or its event is gone
     * @throws \Kalaka\Forms\Api\FormOutdated the page was built from a version that is not the latest
     * @throws SubmitTokenReused the token was spent on other answers
     * @throws InvalidInput a malformed token, an undeclared field, a value of the wrong JSON type
     * @throws \Kalaka\Forms\Api\InvalidAnswers missing or wrong answers, per field
     * @throws \Kalaka\Forms\Api\FormTerminal a terminal page shows for the answers
     * @throws \Kalaka\Forms\Api\FormRefused the form cannot be used now (event not open, outside the
     *     registration window, password, role), with the codes
     * @throws RuleViolation a locked field's value would be overwritten
     * @throws FormRefused also `account_required`: someone not logged in, in `mandatory` mode (from the use case)
     * @throws \Kalaka\Foundation\Api\Error\KalakaException anything the run throws
     */
    public function submit(SubmitRequest $request, Actor $actor): SubmitResult
    {
        if (!SubmitToken::isValid($request->token)) {
            $error = new InvalidInput();
            throw $error;
        }
        $form = $this->forms->form($request->formId) ?? throw new NotFound();
        if ($form->placement === FormPlacement::Additional && $request->target === null) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an enum case, no input
            throw new FormRefused([AccessRefusal::NoActiveRegistration]);
        }
        $definition = $this->forms->latestDefinition($form, $request->version);
        $runner = $this->runner ?? Runner::current();
        $fingerprint = SubmitRegistration::fingerprint($form->id, $request->answers);

        for ($attempt = 1;; $attempt++) {
            $event = $this->events->find($form->eventId) ?? throw new NotFound();
            // Decided on every attempt: a retry reads the event again, and its account mode may have changed.
            $account = $this->accountOutcome($event, $actor);
            // `account.logged_in`: yes or no where the form has an account step (an account submits), none
            // where it has none: an additional form and mode `off` alike.
            $loggedIn = $form->placement === FormPlacement::Additional || $event->accountMode === AccountMode::Off
                ? null
                : $actor instanceof AccountActor;
            // One moment for the attempt's form facts and its after-submit section (`time.now`).
            $now = $runner->clock()->now();
            $target = $request->target;
            // One read of the registration's facts and values, per attempt: the walk's facts are built from it,
            // and an additional form's submit compares it with a new read under the registration lock.
            $registration = null;
            $read = null;
            if ($form->placement === FormPlacement::Additional && $target !== null) {
                $registration = $this->registrations->factsOf($target, $event, $now);
                $read = $registration === null ? null : $this->readOf($target, $registration);
            }
            // A hidden field's value comes only from the host's stored values or the person's draft, never from the
            // request (events-and-forms.md, "Fields"); the fingerprint stays the request's, as sent. Taken on every
            // attempt after the read, so a retry after a changed read writes the current value, never a stale one.
            $sent = $this->forms->withHidden($form, $definition, $request->answers);
            // The walk's failure is not acted on here: the use case checks the token's repeat rule first, under
            // the lock (the one owner of that rule), and only then throws it. A resend whose walk now fails or
            // keeps other answers (the places left changed since) is still a repeat.
            $failure = null;
            try {
                $answers = $this->forms->validate(
                    $definition,
                    $sent,
                    $this->forms->submitFacts(
                        $form,
                        $event,
                        $loggedIn,
                        $now,
                        $registration
                    )
                );
            } catch (InvalidAnswers | FormTerminal $walk) {
                $failure = $walk;
                $answers = new ValidatedAnswers([], []);
            }
            $fieldTypes = self::fieldTypes($definition);
            if ($form->placement === FormPlacement::Additional && $target !== null) {
                // An additional form writes a supplementary submission to the registration (S60). What its
                // blank fields clear depends on the field types, which run here, outside the transaction.
                $current = [];
                foreach ($this->values->forRegistration($target) as $value) {
                    $current[$value->fieldKey] = $value;
                }
                $clearable = SubmitAdditionalForm::clearable($definition, $answers, $current);
                $useCase = new SubmitAdditionalForm(
                    $form,
                    $definition,
                    $answers,
                    $event->version,
                    $request->roles,
                    $request->passwordGiven,
                    $fieldTypes,
                    $this->participantFields->of($form->eventId),
                    $clearable,
                    $read,
                    $failure,
                    seatMove: SubmitAdditionalForm::seatMove(
                        $this->seatClaimSources ?? Contributions::current()->seatClaimSources(),
                        $event,
                        $answers,
                        $current,
                        $clearable
                    ),
                    fingerprint: $fingerprint,
                );
                $input = [
                    'form' => $form->id,
                    'token' => $request->token,
                    'event' => $target->eventId,
                    'code' => $target->code,
                ];
            } else {
                $useCase = new SubmitRegistration(
                    $form,
                    $definition->version,
                    $answers,
                    $event->version,
                    $request->roles,
                    $request->passwordGiven,
                    $fieldTypes,
                    $this->participantFields->of($form->eventId),
                    account: $account,
                    walkFailure: $failure,
                    fingerprint: $fingerprint,
                    draftClaimHash: $request->draftClaim === null ? null : DraftClaim::hash($request->draftClaim),
                    seatClaims: $this->seatClaims($event, $answers),
                );
                $input = ['form' => $form->id, 'token' => $request->token];
            }
            try {
                $result = $runner->run($useCase, $input, $actor);
            } catch (VersionConflict $conflict) {
                if ($attempt >= self::ATTEMPTS) {
                    throw $conflict;
                }
                continue;
            }
            if (!$result instanceof SubmitResult) {
                $error = new SystemFailure(null, new \LogicException('The submit returned no result.'));
                throw $error;
            }

            // After the transaction: the after-submit content reads the form's post.
            return $result->withAfterSubmit($this->afterSubmit($form, $definition->version, $event, $result, $now));
        }
    }

    /**
     * What an additional form's submit checks again under the registration lock: the registration's stored field
     * values and the facts its conditions read (`RegistrationFacts::formRead()`: the `registration.*` keys, the
     * status among them). The places left of any pool are not in it: a seat count moving is not a changed read.
     *
     * @return array{values: array<string, string>, facts: array<string, string>}
     */
    private function readOf(RegistrationKey $target, RegistrationFacts $registration): array
    {
        return ['values' => $this->registrations->values($target), 'facts' => $registration->formRead()];
    }

    /**
     * The seat claims of the validated answers, asked of every contributed `SeatClaimSource` (N8): one list in
     * contribution order, empty while no module builds a limited choice.
     *
     * @return list<SeatClaim>
     */
    private function seatClaims(Event $event, ValidatedAnswers $answers): array
    {
        $sources = $this->seatClaimSources ?? Contributions::current()->seatClaimSources();

        return SeatClaims::of($sources, $event, $answers);
    }

    /**
     * What the submit does about accounts (registrations-and-identity.md, "Accounts on the registration
     * form"; owner ruling 2026-11-14, S15-6 approved 2026-11-16):
     *
     * - mode `off`: nothing, as before accounts, logged in or not;
     * - logged in: the person's account owns the registration;
     * - not logged in: nothing. In `mandatory` mode the submit refuses it as one of the form's refusals
     *   (`account_required`, `EventFormHost::refusalsOf()`), under the lock with the others.
     */
    private function accountOutcome(Event $event, Actor $actor): AccountOutcome
    {
        if ($event->accountMode === AccountMode::Off) {
            return AccountOutcome::none();
        }
        if ($actor instanceof AccountActor) {
            return AccountOutcome::loggedIn($actor->userId);
        }
        return AccountOutcome::none();
    }

    /**
     * @return array<string, string> field key → the field block's name
     */
    private static function fieldTypes(FormDefinition $definition): array
    {
        $types = [];
        foreach ($definition->fields as $field) {
            $types[$field->key] = $field->blockName;
        }

        return $types;
    }

    /**
     * The form's after-submit section rendered for the registration (#156 N12; for a repeat the original
     * one, N13), or the status's default text when there is none. The registration is committed by now,
     * so a section that fails to render is logged and the default shows instead of an error.
     */
    private function afterSubmit(
        Form $form,
        int $version,
        Event $event,
        SubmitResult $result,
        \DateTimeImmutable $now
    ): string {
        $html = null;
        Boundary::background('after-submit section of form ' . $form->id, function () use (
            &$html,
            $form,
            $version,
            $event,
            $result,
            $now
        ): void {
            // The registration's secret link, as a mail's `registration.link` is made (#416): the one
            // builder, on the event's status page (home when it has none that is published); null (no
            // such registration) reads as none there.
            $link = $this->links->url($result->registration, $event->statusPageUrl());
            $context = AfterSubmit::context(
                $event,
                $result->registration->code,
                $result->status->value,
                $now,
                $link
            );
            $html = $this->forms->afterSubmit($form, $version, $context);
        });
        if (is_string($html)) {
            return $html;
        }
        $text = match (true) {
            $result->supplementary => self::DEFAULT_SUPPLEMENT,
            $result->status === RegistrationStatus::Waitlisted => self::DEFAULT_WAITLISTED,
            default => self::DEFAULT_REGISTERED,
        };

        return '<p>' . esc_html($text) . '</p>';
    }
}
