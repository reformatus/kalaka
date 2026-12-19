<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Extras;

use Kalaka\Foundation\Api\Module\Contributions;
use Kalaka\Pricing\Cli\MoneySettingsCommand;
use Kalaka\Pricing\Cli\SettingsDocument;

/** `wp kalaka money-settings` with the fixed price and the extra charges; the donation (the key `adomany`) has no setting (G3). */
final class MoneySettingsCommandTest extends ExtrasTestCase
{
    /** @var list<string> */
    private array $files = [];

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- the WordPress test case and WP-CLI name this hook in snake case
    public function set_up(): void
    {
        require_once __DIR__ . '/../Foundation/Seed/WpCliDouble.php';
        parent::set_up();
        if (!defined('WP_CLI::IS_TEST_DOUBLE')) {
            self::markTestSkipped('The real WP-CLI is loaded; the recording double is not in use.');
        }
        \WP_CLI::reset();
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- the WordPress test case and WP-CLI name this hook in snake case
    public function tear_down(): void
    {
        array_map('wp_delete_file', $this->files);
        parent::tear_down();
    }

    private function command(): MoneySettingsCommand
    {
        $document = new SettingsDocument($this->settings);

        return new MoneySettingsCommand($this->settings, $document, static function (): void {
        });
    }

    /** @param array<string, mixed> $content */
    private function file(array $content): string
    {
        $path = (string) wp_tempnam('kalaka-money-');
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a temp file
        file_put_contents($path, (string) wp_json_encode($content));
        $this->files[] = $path;

        return $path;
    }

    public function testApplyEntersThePriceAndChargesAndShowPrintsThemBackWithNoDonationSetting(): void
    {
        $file = $this->file([
            'fixed_price' => '30000',
            'components' => [
                'extras' => ['charges' => [
                    self::item('ebed', 'Ebéd', '2000'),
                    self::item('emp', 'ÉMP', '20000', shareable: true),
                ]],
            ],
        ]);

        $this->command()->apply([(string) $this->event], ['file' => $file, 'yes' => true]);
        $key = $this->registerWith('00A0', ['ebed' => '1', 'emp' => '1', 'adomany' => '5000']);

        $charges = $this->charges($key);
        sort($charges);
        self::assertSame(
            [
                'donation participant 5000 charge:donation:participant:1',
                'extras:ebed participant 2000 charge:extras:ebed:participant:1',
                'extras:emp participant 20000 charge:extras:emp:participant:1',
                'fixed_price participant 30000 charge:fixed_price:participant:1',
            ],
            $charges
        );

        \WP_CLI::reset();
        $this->command()->show([(string) $this->event], []);
        $shown = json_decode(\WP_CLI::$calls[0][1], true);
        self::assertSame('30000', $shown['fixed_price']);
        self::assertSame('ebed', $shown['components']['extras']['charges'][0]['key']);
        self::assertSame('2000', $shown['components']['extras']['charges'][0]['amount']);
        self::assertSame(
            ['key', 'label', 'amount', 'type', 'shareable', 'payer'],
            array_keys($shown['components']['extras']['charges'][0])
        );
        self::assertFalse($shown['components']['extras']['charges'][0]['shareable']);
        self::assertSame('participant', $shown['components']['extras']['charges'][0]['payer']);
        self::assertTrue($shown['components']['extras']['charges'][1]['shareable']);
        self::assertArrayNotHasKey('donation', $shown['components']);

        $lines = $this->lineCount();
        $this->command()->apply([(string) $this->event], ['file' => $this->file($shown), 'yes' => true]);
        self::assertSame($lines, $this->lineCount());
        self::assertTrue($this->extras->charges($this->event)[1]->shareable);
    }

    public function testPreviewOfChargesWritesNothingAndABadChargeIsRefused(): void
    {
        $this->setPrice('1000');
        $key = $this->registerWith('00A0', ['ebed' => '1']);
        $lines = $this->lineCount();

        $this->command()->preview([(string) $this->event], [
            'file' => $this->file([
                'components' => ['extras' => ['charges' => [self::item('a', 'Ebéd', '500')]]],
            ]),
        ]);
        self::assertSame($lines, $this->lineCount());
        self::assertSame([], $this->extras->charges($this->event));

        \WP_CLI::reset();
        $bad = $this->file(['components' => ['extras' => ['charges' => [['key' => 'a']]]]]);
        try {
            $this->command()->preview([(string) $this->event], ['file' => $bad]);
            self::fail('A charge without a label was taken.');
        } catch (\RuntimeException $e) {
            self::assertSame('WP_CLI::error', $e->getMessage());
        }
        self::assertSame(['error', ['The settings of "extras" are not valid.', 1]], \WP_CLI::$calls[0]);
        self::assertSame($lines, $this->lineCount());
        self::assertNotSame('', $key->code);
    }

    public function testShowPrintsEveryChargesPayerAfterShareableAndApplyingItChangesNothing(): void
    {
        $this->usePayerKind(new TestPayerKindSource());
        $this->applyCharges([
            self::item('emp', 'ÉMP', '20000', payer: TestPayerKindSource::ID),
        ]);
        $key = $this->registerWith('00A0', ['emp' => '1']);
        $before = $this->charges($key);
        $lines = $this->lineCount();

        \WP_CLI::reset();
        $this->command()->show([(string) $this->event], []);
        $shown = json_decode(\WP_CLI::$calls[0][1], true);
        $charge = $shown['components']['extras']['charges'][0];
        self::assertSame(['key', 'label', 'amount', 'type', 'shareable', 'payer'], array_keys($charge));
        self::assertSame(TestPayerKindSource::ID, $charge['payer']);

        $this->command()->apply([(string) $this->event], ['file' => $this->file($shown), 'yes' => true]);

        self::assertSame($before, $this->charges($key), 'Applying show\'s own output writes nothing.');
        self::assertSame($lines, $this->lineCount());
        self::assertSame(TestPayerKindSource::ID, $this->extras->charges($this->event)[0]->payer);
    }

    public function testWhatShowPrintsForAnEventWithNoSettingsAppliesAsIs(): void
    {
        $command = $this->command();
        $command->show([(string) $this->event], []);
        $path = (string) wp_tempnam('kalaka-money-');
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a temp file
        file_put_contents($path, \WP_CLI::$calls[0][1]);
        $this->files[] = $path;

        $command->apply([(string) $this->event], ['file' => $path, 'yes' => true]);

        self::assertContains(['line', 'Re-evaluated: 0. Failed: 0.'], \WP_CLI::$calls);
        self::assertContains(['success', 'The settings are applied.'], \WP_CLI::$calls);
    }

    /** @return array<string, mixed> a charge with a payer question, as the document sends it */
    private static function payerCharge(): array
    {
        return [
            'key' => 'csomag',
            'label' => 'Csomag',
            'amount' => '5000',
            'payer_field' => [
                'key' => 'ki_fizet',
                'label' => 'Ki fizeti a csomagot?',
                'options' => [
                    ['value' => 'en', 'label' => 'Én', 'payer' => 'participant'],
                    ['value' => 'gyul', 'label' => 'A gyülekezetem', 'payer' => 'congregation'],
                ],
            ],
        ];
    }

    /** Applies the document through the command and returns the one English error line it prints. */
    private function applyFails(array $document): string
    {
        \WP_CLI::reset();
        try {
            $this->command()->apply([(string) $this->event], ['file' => $this->file($document), 'yes' => true]);
            self::fail('The apply should have ended in an error.');
        } catch (\RuntimeException $e) {
            self::assertSame('WP_CLI::error', $e->getMessage());
        }
        $calls = array_values(array_filter(
            \WP_CLI::$calls,
            static fn (array $call): bool => $call[0] === 'error'
        ));
        self::assertCount(1, $calls);

        return $calls[0][1][0];
    }

    /**
     * AC8 (#430) through `wp kalaka money-settings apply`: a malformed payer question (D1a), a
     * shareable charge with one (D8b) and two charges sharing one payer question key (D8a) are each
     * refused early, whole, with the CLI's English line, and nothing is saved.
     */
    public function testCliRefusesAMalformedShareableAndSharedPayerQuestion(): void
    {
        $this->usePayerKind(new TestPayerKindSource());
        $oneOption = self::payerCharge();
        $oneOption['payer_field']['options'] = [$oneOption['payer_field']['options'][0]];
        $other = self::payerCharge();
        $other['key'] = 'masik';
        $other['label'] = 'Másik';

        $cases = [
            'D1a one option' => [$oneOption],
            'D8b shareable with a payer question' => [self::payerCharge() + ['shareable' => true]],
            'D8a two charges share a payer key' => [self::payerCharge(), $other],
        ];
        foreach ($cases as $name => $charges) {
            $text = $this->applyFails(['components' => ['extras' => ['charges' => $charges]]]);
            self::assertSame('The settings of "extras" are not valid.', $text, $name);
            self::assertSame([], $this->extras->charges($this->event), $name);
        }
    }

    /** AC8 (#430, D8) through the CLI: giving a payer question to a charge a caller points at is refused. */
    public function testCliRefusesAPayerQuestionOnACallersCharge(): void
    {
        $this->usePayerKind(new TestPayerKindSource());
        $with = clone Contributions::current();
        $with->extraChargeCaller(new TestPayerChargeCaller());
        Contributions::record($with);

        $text = $this->applyFails(['components' => ['extras' => ['charges' => [self::payerCharge()]]]]);

        self::assertSame('The settings of "extras" are not valid.', $text);
        self::assertSame([], $this->extras->charges($this->event));
    }

    /**
     * AC8 (#430, D7) through the CLI: removing the payer question while an open registration holds its
     * answer is refused with the CLI's English line, and the stored charge keeps its question.
     */
    public function testCliRefusesRemovingAHeldPayerAnswer(): void
    {
        $this->usePayerKind(new TestPayerKindSource());
        $this->command()->apply(
            [(string) $this->event],
            ['file' => $this->file(['components' => ['extras' => ['charges' => [self::payerCharge()]]]]), 'yes' => true]
        );
        $this->registerWith('00A0', ['csomag' => '1', 'ki_fizet' => 'en']);

        $text = $this->applyFails(['components' => ['extras' => ['charges' => [
            self::item('csomag', 'Csomag', '5000'),
        ]]]]);

        self::assertSame(
            'The settings of "extras" are refused: an offer is selected by open registrations.',
            $text
        );
        self::assertSame('ki_fizet', $this->extras->charges($this->event)[0]->payerField?->key);
    }
}
