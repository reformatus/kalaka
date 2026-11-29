<?php

declare(strict_types=1);

namespace Kalaka\Pricing\Api;

use Kalaka\Events\Api\Events;
use Kalaka\Forms\Api\FieldKind;
use Kalaka\Forms\Api\Value;
use Kalaka\Pricing\CoreFeeComponents;
use Kalaka\Pricing\FeeComposer;
use Kalaka\Registrations\Api\RegistrationFacts;
use Kalaka\Registrations\Api\RegistrationKey;
use Kalaka\Registrations\Api\RegistrationStatus;

/**
 * What a registration would owe if the form with these answers were submitted now (S75): the same composition
 * the materializer records, run read-only over the draft's typed answers. It writes nothing, takes no lock,
 * calls no materializer and reads no ledger line; a component gets `draft: true`, so it reads nothing a real
 * registration stored (the manual fees, the seats it holds). The registration is a placeholder with a fixed
 * valid code, `registered` from now, no answer awaited. An aid request shows nothing special: its award is not
 * a form answer. A full event is still composed as `registered`. [UNAPPROVED N1602, N1604, N1605, N1609]
 */
final class DraftFee
{
    /**
     * The placeholder code of a draft: the longest valid reference code, so no read that a component makes by
     * key can meet a real registration by accident (and a draft component reads none by key anyway).
     */
    public const PLACEHOLDER_CODE = '00A0000000000000';

    public function __construct(
        private readonly Events $events = new Events(),
        private readonly ?CoreFeeComponents $components = null,
        private readonly FeeComposer $composer = new FeeComposer(),
    ) {
    }

    /**
     * The composition of the answers, or null when the event is gone.
     *
     * @param array<string, Value> $fieldValues field key → its typed value (`Forms::participantFacts()`)
     * @param array<string, FieldKind> $fieldKinds field key → its kind (the same call)
     * @throws FeeComponentFailed when a component throws or returns something invalid
     */
    public function of(
        int $eventId,
        array $fieldValues,
        array $fieldKinds,
        \DateTimeImmutable $now,
    ): ?ComposedFee {
        $event = $this->events->find($eventId);
        if ($event === null) {
            return null;
        }
        $facts = new RegistrationFacts(
            new RegistrationKey($eventId, self::PLACEHOLDER_CODE),
            RegistrationStatus::Registered,
            $now,
            $event,
            $now,
            $fieldValues,
            [],
            $fieldKinds,
            false,
            null,
        );
        $components = ($this->components ?? new CoreFeeComponents())->list();
        $composition = $this->composer->composeWithPending($facts, $event->currency, $now, $components, true);

        return new ComposedFee(
            $facts,
            $event->currency,
            $composition['composed'],
            self::stagesOf($components),
            $composition['pending'],
        );
    }

    /**
     * @param list<FeeComponent> $components
     * @return array<string, FeeStage>
     */
    private static function stagesOf(array $components): array
    {
        $stages = [];
        foreach ($components as $component) {
            $stages[$component->id()] = $component->stage();
        }

        return $stages;
    }
}
