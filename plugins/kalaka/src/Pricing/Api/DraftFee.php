<?php

declare(strict_types=1);

namespace Kalaka\Pricing\Api;

use Kalaka\Events\Api\Events;
use Kalaka\Foundation\Api\Money\Money;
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
 * calls no materializer and reads no ledger line for an amount; the blocked check reads which components have a
 * charge line. A component gets `draft: true`, so it reads nothing a real
 * registration stored (the manual fees, the seats it holds). The registration is a placeholder with a fixed
 * valid code, `registered` from now, no answer awaited. A pending aid request is composed as if granted, like
 * a selected offer awaiting its request: the amount asked for, with the line it moves noted and the total as
 * if granted. A full event is still composed as `registered`; a limited offer reads the form's places left,
 * which read 0 while the event is full.
 *
 * An unanswered request (a selected offer, an aid request) is composed as if it were granted, and a second
 * composition without it (as after a submit today) decides which lines depend on the answer, so the preview
 * notes exactly those
 * (`ComposedFee::$linesDependOnAnswer`; `::$dependsOnAnswer` keeps each payer's moved target).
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
     * @param array<string, Value> $computed the form's values a draft component reads besides the answers, e.g.
     *     the places left of a pool (`seats_left.<field key>.<option value>`, dotted keys the facts do not have)
     * @throws FeeComponentFailed when a component throws, returns something invalid, or the event's money is blocked
     */
    public function of(
        int $eventId,
        array $fieldValues,
        array $fieldKinds,
        \DateTimeImmutable $now,
        array $computed = [],
    ): ?ComposedFee {
        $event = $this->events->find($eventId);
        if ($event === null) {
            return null;
        }
        $components = $this->components ?? new CoreFeeComponents();
        // A blocked event's money cannot be composed: the preview says it cannot say, never a price without it.
        $missing = (new BlockedMoney(components: $components))->missingComponents($eventId);
        if ($missing !== []) {
            $error = new FeeComponentFailed($missing[0]);
            throw $error;
        }
        $facts = new RegistrationFacts(
            new RegistrationKey($eventId, self::PLACEHOLDER_CODE),
            RegistrationStatus::Registered,
            $now,
            $event,
            $now,
            $fieldValues,
            $computed,
            $fieldKinds,
            false,
            null,
        );
        $components = $components->list();
        $asGranted = $this->composer->compose($facts, $event->currency, $now, $components, true, true);
        // Without an unanswered request this is the same composition; the difference is what the answer decides.
        $withoutGrant = $this->composer->compose($facts, $event->currency, $now, $components, true, false);

        return new ComposedFee(
            $facts,
            $event->currency,
            $asGranted,
            self::stagesOf($components),
            self::dependingPayers($asGranted, $withoutGrant),
            self::dependingLines($asGranted, $withoutGrant),
        );
    }

    /**
     * The payers whose target moves when the unanswered requests are not granted, each kept in
     * `ComposedFee::$dependsOnAnswer` (the preview notes the moved lines instead: `dependingLines()`).
     *
     * @param array<string, array<string, Money>> $asGranted
     * @param array<string, array<string, Money>> $withoutGrant
     * @return list<string>
     */
    private static function dependingPayers(array $asGranted, array $withoutGrant): array
    {
        $granted = self::targetsOf($asGranted);
        $without = self::targetsOf($withoutGrant);
        $payers = array_keys($granted + $without);
        sort($payers, SORT_STRING);
        $depending = [];
        foreach ($payers as $payer) {
            $payer = (string) $payer;
            $a = $granted[$payer] ?? null;
            $b = $without[$payer] ?? null;
            if ($a === null || $b === null || !$a->isEqualTo($b)) {
                $depending[] = $payer;
            }
        }

        return $depending;
    }

    /**
     * The lines whose amount for any payer moves when the unanswered requests are not granted: each one the
     * preview notes. A source present in only one of the compositions counts.
     *
     * @param array<string, array<string, Money>> $asGranted
     * @param array<string, array<string, Money>> $withoutGrant
     * @return list<string>
     */
    private static function dependingLines(array $asGranted, array $withoutGrant): array
    {
        $sources = array_map(
            static fn (int|string $key): string => (string) $key,
            array_keys($asGranted + $withoutGrant)
        );
        sort($sources, SORT_STRING);
        $depending = [];
        foreach ($sources as $source) {
            if (!self::sameAmounts($asGranted[$source] ?? [], $withoutGrant[$source] ?? [])) {
                $depending[] = $source;
            }
        }

        return $depending;
    }

    /**
     * @param array<string, Money> $a
     * @param array<string, Money> $b
     */
    private static function sameAmounts(array $a, array $b): bool
    {
        $payers = array_map(static fn (int|string $key): string => (string) $key, array_keys($a + $b));
        foreach ($payers as $payer) {
            $x = $a[$payer] ?? null;
            $y = $b[$payer] ?? null;
            if ($x === null || $y === null || !$x->isEqualTo($y)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, array<string, Money>> $byComponent
     * @return array<string, Money>
     */
    private static function targetsOf(array $byComponent): array
    {
        $targets = [];
        foreach ($byComponent as $owed) {
            foreach ($owed as $payer => $amount) {
                $targets[$payer] = isset($targets[$payer]) ? $targets[$payer]->plus($amount) : $amount;
            }
        }

        return $targets;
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
