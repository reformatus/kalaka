<?php

declare(strict_types=1);

namespace Kalaka\Registrations\Api;

use Kalaka\Events\Api\Event;
use Kalaka\Forms\Api\Forms;
use Kalaka\Foundation\Api\Error\SystemFailure;
use Kalaka\Foundation\Api\Time\Instant;
use Kalaka\Foundation\Api\UseCase\Context;
use Kalaka\ParticipantFields\Api\ParticipantField;
use Kalaka\ParticipantFields\Api\ParticipantFields;
use Kalaka\Registrations\Answer\AnswerRepository;
use Kalaka\Registrations\FieldValue\FieldValue;
use Kalaka\Registrations\FieldValue\FieldValueRepository;
use Kalaka\Registrations\RegistrationList;
use Kalaka\Registrations\RegistrationRepository;
use Kalaka\Registrations\Submission\SubmissionRepository;

/**
 * What other modules may do with a registration: read it (the row, its first submission's form and version,
 * its field values, its facts, an event's open ones), or lock it. Never the secret.
 */
final class Registrations
{
    public function __construct(
        private readonly RegistrationRepository $repository = new RegistrationRepository(),
        private readonly SubmissionRepository $submissions = new SubmissionRepository(),
        private readonly FieldValueRepository $values = new FieldValueRepository(),
        private readonly RegistrationList $list = new RegistrationList(),
        private readonly Requests $requests = new Requests(),
        private readonly ParticipantFields $participantFields = new ParticipantFields(),
        private readonly Forms $forms = new Forms(),
        private readonly AnswerRepository $answers = new AnswerRepository(),
    ) {
    }

    /** A plain read, without a lock; null when there is no such registration. */
    public function find(RegistrationKey $key): ?RegistrationRead
    {
        $registration = $this->repository->find($key);

        return $registration === null
            ? null
            : new RegistrationRead(
                $registration->key,
                $registration->status,
                $registration->registeredAt,
                $registration->ownerUserId,
                $registration->registeredBy,
            );
    }

    /**
     * The newest registration the account owns that is `registered` or `waitlisted`, by creation time; null when
     * it owns none. A plain read.
     */
    public function newestOwned(int $userId): ?RegistrationKey
    {
        return $this->list->newestOwned($userId);
    }

    /**
     * The form and the form version of the registration's first submission (the registration slot's form, as
     * it was submitted); null when it has none. A plain read.
     *
     * @return array{form_id: int, form_version: int}|null
     */
    public function firstSubmission(RegistrationKey $key): ?array
    {
        $first = $this->submissions->find(['eventId' => $key->eventId, 'code' => $key->code, 'number' => 1]);

        return $first === null ? null : ['form_id' => $first->formId, 'form_version' => $first->formVersion];
    }

    /**
     * The registration's current field values, as the field types stored them. A plain read.
     *
     * @return array<string, string> field key → the stored value
     */
    public function values(RegistrationKey $key): array
    {
        $values = [];
        foreach ($this->values->forRegistration($key) as $value) {
            /** @var FieldValue $value */
            $values[$value->fieldKey] = $value->value;
        }

        return $values;
    }

    /**
     * The registration's fact source, from plain reads without a lock (inside the evaluation the run already
     * holds the row): the row, its field values (`values()`, one statement) typed over the event's participant
     * fields (`Forms::participantFacts()`: one statement and the block registry, no post). Null when there is
     * no such registration. `$now` is the moment of the act that reads (`time.now`): the caller's one clock.
     */
    public function factsOf(RegistrationKey $key, Event $event, \DateTimeImmutable $now): ?RegistrationFacts
    {
        $registration = $this->repository->find($key);
        if ($registration === null) {
            return null;
        }

        $fields = $this->forms->participantFacts($key->eventId, $this->values($key));

        return new RegistrationFacts(
            $key,
            $registration->status,
            $registration->registeredAt,
            $event,
            $now,
            $fields->values,
            [],
            $fields->kinds,
            $this->requests->awaits($key, $registration->status),
            $this->requests->lastAnsweredAt($key),
        );
    }

    /**
     * Writes one field value from the extension that declared the field (events-and-forms.md, "Fields": the source
     * "extension"; foundation.md: a field value is a fact whatever writes it), e.g. the answer to a request.
     * Inside a use case's run, with the registration locked by it; the value is the field type's stored form.
     * `$declarer` is the writing module's ID, the one it declared the field with (`aid`, `support`):
     * one writer rule, a field is written by its declarer's own code only. The field must be one the event
     * declares, and not a "system" field, which stores nothing (foundation.md, "Facts, decisions and computed
     * values"). The caller owns the field's type: this does not check it.
     * A field another declarer holds (`declared_by`, CF3) is refused: a field is written by its declarer's own code
     * only. [UNAPPROVED N357]
     *
     * @throws SystemFailure when the run does not hold the registration, the declarer is empty, the event has no
     *                       such active field, the field is a "system" one, or another declarer holds it
     */
    public function writeValue(
        RegistrationKey $key,
        string $fieldKey,
        string $value,
        Context $context,
        string $declarer,
    ): void {
        if (!$context->holdsRegistration($key)) {
            $error = new SystemFailure(null, new \LogicException('The run does not hold the registration.'));
            throw $error;
        }
        if ($declarer === '') {
            $error = new SystemFailure(null, new \LogicException('A field value is written for a declarer.'));
            throw $error;
        }
        $declared = null;
        foreach ($this->participantFields->of($key->eventId) as $field) {
            if ($field->key === $fieldKey) {
                $declared = $field;
                break;
            }
        }
        if ($declared === null) {
            $error = new SystemFailure(null, new \LogicException('The event declares no such participant field.'));
            throw $error;
        }
        if ($declared->source === ParticipantField::SOURCE_SYSTEM) {
            $error = new SystemFailure(null, new \LogicException('A system field stores no value.'));
            throw $error;
        }
        if ($declared->declaredBy !== null && $declared->declaredBy !== $declarer) {
            $error = new SystemFailure(null, new \LogicException('Another declarer holds the participant field.'));
            throw $error;
        }
        $stored = $this->values->findForUpdate(
            ['eventId' => $key->eventId, 'code' => $key->code, 'fieldKey' => $fieldKey],
            $context
        );
        if ($stored === null) {
            $this->values->upsert(new FieldValue($key, $fieldKey, $value), $context);

            return;
        }
        /** @var FieldValue $stored */
        $stored->value = $value;
        $this->values->upsert($stored, $context);
    }

    /**
     * The event's `registered` and `waitlisted` registrations, in the list's order: the ones a money settings
     * apply re-evaluates (withdrawn and removed are left out). One statement.
     *
     * @return list<RegistrationKey>
     */
    public function openOf(int $eventId): array
    {
        $keys = [];
        foreach ($this->list->forEvent($eventId) as $row) {
            $status = $row['status'];
            if ($status === RegistrationStatus::Registered || $status === RegistrationStatus::Waitlisted) {
                $keys[] = new RegistrationKey($eventId, $row['code']);
            }
        }

        return $keys;
    }

    /**
     * The event's `registered` registrations whose payment due falls in (`$from`, `$to`], in code order: the
     * window a time rule sweeps (foundation.md, "Deferred work"). `$from` null means everything due up to `$to`.
     * Payment due is the event's own date type over the registration's facts (money.md, "Core money scope"): it
     * counts from the later of `registered_at` and the last changed answer, and has none while a request awaits
     * an answer, so those are left out. Free of any caller's terms, so the deposit reminder and the late fee
     * share it. Two statements, whatever the number of registrations: the candidates (with the awaiting rule in
     * SQL) and the event's answers; nothing is written.
     *
     * @return list<RegistrationKey>
     */
    public function paymentDueBetween(
        Event $event,
        ?\DateTimeImmutable $from,
        \DateTimeImmutable $to,
    ): array {
        if ($event->paymentDueDays === null) {
            return [];
        }
        $answers = $this->lastChangedAnswers($event->id);
        $keys = [];
        foreach ($this->list->registeredForDue($event->id) as $row) {
            $due = $event->paymentDue(
                Instant::fromStorage($row['registered_at']),
                $answers[$row['code']] ?? null,
                false
            );
            if ($due === null || ($from !== null && $due <= $from) || $due > $to) {
                continue;
            }
            $keys[] = new RegistrationKey($event->id, $row['code']);
        }

        return $keys;
    }

    /**
     * When each of an event's registrations was last answered by an answer that changed its yes or no, or amount,
     * from the request's answer before it; a note added alone changes nothing (`Requests::lastAnsweredAt()`'s
     * rule, over the event's answers in one read).
     *
     * @return array<string, \DateTimeImmutable> code → the last changed answer's time
     */
    private function lastChangedAnswers(int $eventId): array
    {
        $before = [];
        $last = [];
        foreach ($this->answers->forEvent($eventId) as $answer) {
            $code = $answer->registration->code;
            $previous = $before[$code][$answer->request] ?? null;
            $before[$code][$answer->request] = $answer;
            $changed = $previous === null
                || $previous->approved !== $answer->approved
                || ($previous->amount === null || $answer->amount === null
                    ? $previous->amount !== $answer->amount
                    : !$previous->amount->isEqualTo($answer->amount));
            if ($changed && (!isset($last[$code]) || $answer->answeredAt > $last[$code])) {
                $last[$code] = $answer->answeredAt;
            }
        }

        return $last;
    }

    /**
     * The event's `withdrawn` and `removed` registrations, in the list's order: the ones a money settings change of
     * the retention rule re-evaluates besides `openOf()`'s. One statement.
     *
     * @return list<RegistrationKey>
     */
    public function leftOf(int $eventId): array
    {
        $keys = [];
        foreach ($this->list->forEvent($eventId) as $row) {
            if ($row['status'] === RegistrationStatus::Withdrawn || $row['status'] === RegistrationStatus::Removed) {
                $keys[] = new RegistrationKey($eventId, $row['code']);
            }
        }

        return $keys;
    }

    /**
     * The statuses of some of an event's registrations, in one statement and without a lock; a code that is no
     * registration of the event is absent from the result. A plain read.
     *
     * @param list<string> $codes
     * @return array<string, RegistrationStatus> code → status
     */
    public function statusesOf(int $eventId, array $codes): array
    {
        return $this->list->statusesOf($eventId, $codes);
    }

    /**
     * Whether an open (`registered` or `waitlisted`) registration of the event holds the value in the field: two
     * statements however many registrations there are. A plain read.
     */
    public function openHolds(int $eventId, string $fieldKey, string $value): bool
    {
        $rows = $this->values->withValue($eventId, $fieldKey, $value);
        if ($rows === []) {
            return false;
        }
        $open = [];
        foreach ($this->openOf($eventId) as $key) {
            $open[$key->code] = true;
        }
        foreach ($rows as $row) {
            if (isset($open[$row->registration->code])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Refuses removing a chosen item: `ItemChosen` when an open registration of the event holds the value in the
     * field, or, with no value, has chosen the field at all (a positive number: a charge's consent or quantity,
     * `openChose()`). Staff and settings saves that remove a tier, an option, an offer or a charge call it, so one
     * refusal and one code reach every surface. A plain read.
     */
    public function refuseRemovingChosen(int $eventId, string $fieldKey, ?string $value): void
    {
        $chosen = $value === null
            ? $this->openChose($eventId, $fieldKey)
            : $this->openHolds($eventId, $fieldKey, $value);
        if ($chosen) {
            throw new ItemChosen();
        }
    }

    /**
     * Whether an open (`registered` or `waitlisted`) registration of the event chose the field: holds a positive
     * number in it, which is a consent's `1` and a quantity of one or more (an unticked consent is `0`). The read
     * for a charge, whose "yes" is any positive value where `openHolds()` names one value; two statements however
     * many registrations there are. A plain read. [UNAPPROVED N307]
     */
    public function openChose(int $eventId, string $fieldKey): bool
    {
        $rows = $this->values->ofField($eventId, $fieldKey);
        $chosen = [];
        foreach ($rows as $row) {
            if (is_numeric($row->value) && (float) $row->value > 0) {
                $chosen[$row->registration->code] = true;
            }
        }
        if ($chosen === []) {
            return false;
        }
        foreach ($this->openOf($eventId) as $key) {
            if (isset($chosen[$key->code])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Reads the registration `FOR UPDATE` at `LockLevel::Registration`, so the run holds it
     * (`Context::holdsRegistration()`).
     *
     * @return bool false when there is no such registration
     * @throws \Kalaka\Foundation\Api\Error\SystemFailure when the lock order forbids the lock now
     */
    public function lock(RegistrationKey $key, Context $context): bool
    {
        return $this->repository->findForUpdate($key, $context) !== null;
    }
}
