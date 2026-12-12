<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Extras;

use Kalaka\Extras\Api\ExtraChargeCaller;
use Kalaka\Foundation\Api\Audit\Subject;
use Kalaka\Foundation\Api\Module\Contributions;
use Kalaka\Pricing\Api\LineNames;
use Kalaka\Pricing\Api\Materializer;
use Kalaka\Pricing\Cli\SettingsDocument;
use Kalaka\Registrations\Api\RegistrationFacts;
use Kalaka\Registrations\Api\RegistrationKey;

/**
 * D7 and D10: a contributed caller is its own fee component under its id, with the charge's amount, label,
 * payer and shareable rule, and a form field that calls the same charge wins: the line stays `extras:<key>` and
 * the caller adds nothing. The blocked check follows the caller's id with no change.
 */
final class ExtraChargeCallerTest extends ExtrasTestCase
{
    private function useCaller(string $id, string ...$keys): void
    {
        $with = clone Contributions::current();
        $with->extraChargeCaller(new TestExtraChargeCaller($id, $keys));
        Contributions::record($with);
    }

    public function testACalledChargeIsItsOwnComponentUnderTheCallersId(): void
    {
        $this->useCaller('test_caller', 'penalty');
        $this->applyCharges([self::item('penalty', 'Büntetés', '5000')]);

        $key = $this->registerWith('00A0', []);

        self::assertSame(
            ['test_caller:penalty participant 5000 charge:test_caller:penalty:participant:1'],
            $this->charges($key)
        );
        self::assertSame('5000', $this->balance($key));
    }

    public function testAFormFieldThatCallsTheSameChargeWinsAndTheCallerAddsNothing(): void
    {
        $this->useCaller('test_caller', 'penalty');
        $this->applyCharges([self::item('penalty', 'Büntetés', '5000')]);

        // The value is in place before the first evaluation, as a submit writes it: no transient caller line.
        global $wpdb;
        $wpdb->insert($wpdb->prefix . 'kalaka_registrations', [
            'event_id' => $this->event,
            'code' => '00A0',
            'version' => 1,
            'status' => 'registered',
            'secret' => 'secret-of-00A0',
            'created_at' => '2026-11-30 08:00:00.000000',
            'registered_at' => '2026-11-30 08:00:00.000000',
        ]);
        $key = new RegistrationKey($this->event, '00A0');
        $this->writeValue($key, 'penalty', '1');
        $this->evaluate($key);

        self::assertSame(
            ['extras:penalty participant 5000 charge:extras:penalty:participant:1'],
            $this->charges($key)
        );
        self::assertSame('5000', $this->balance($key));
    }



    public function testASettingslessCallerIsNotInTheMoneySettingsFileAndShowRoundTrips(): void
    {
        $this->useCaller('test_caller', 'penalty');
        $this->applyCharges([self::item('penalty', 'Büntetés', '5000')]);

        $document = (new SettingsDocument())->show($this->event);
        self::assertArrayNotHasKey('test_caller', $document['components']);
        $roundTrip = (new SettingsDocument())->proposed($this->event, $document);
        self::assertSame([], array_filter(
            $roundTrip->components,
            static fn ($settings): bool => $settings->componentId() === 'test_caller'
        ));
    }

    public function testALineKeepsItsLabelAfterTheCallerIsSwitchedOff(): void
    {
        $caller = new TestExtraChargeCaller('test_caller', ['penalty']);
        $with = clone Contributions::current();
        $with->extraChargeCaller($caller);
        Contributions::record($with);
        $this->applyCharges([self::item('penalty', 'Büntetés', '5000')]);
        $key = $this->registerWith('00A0', []);
        self::assertSame(
            ['test_caller:penalty participant 5000 charge:test_caller:penalty:participant:1'],
            $this->charges($key)
        );

        $caller->keys = [];
        $names = (new LineNames())->of($key, [
            new Subject(Materializer::SOURCE, null, 'test_caller:penalty'),
        ]);
        self::assertSame('Büntetés', $names['test_caller:penalty']->label);
    }

    public function testTheChargeKeepsItsOwnPayer(): void
    {
        $this->usePayerKind(new TestPayerKindSource());
        $this->useCaller('test_caller', 'penalty');
        $this->applyCharges([self::item('penalty', 'Büntetés', '5000', payer: TestPayerKindSource::ID)]);

        $key = $this->registerWith('00A0', []);

        self::assertSame(
            ['test_caller:penalty congregation 5000 charge:test_caller:penalty:congregation:1'],
            $this->charges($key)
        );
        self::assertSame('5000', $this->balance($key, TestPayerKindSource::ID));
    }
}
