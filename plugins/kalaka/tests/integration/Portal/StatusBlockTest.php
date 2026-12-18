<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Portal;

use Kalaka\Events\Api\Phase;
use Kalaka\Extras\Charges\SetExtraCharges;
use Kalaka\Foundation\Api\Actor\CliActor;
use Kalaka\Foundation\Api\Module\Contributions;
use Kalaka\Ledger\Api\LineKind;
use Kalaka\Ledger\Api\PayerKind;
use Kalaka\Ledger\Api\PayerKindInput;
use Kalaka\Ledger\Api\PayerKindSource;
use Kalaka\Portal\Api\StatusRead;
use Kalaka\Pricing\Api\ConfirmationRule;
use Kalaka\Portal\StatusMarkup;
use Kalaka\Registrations\Api\Registrations;
use Kalaka\Registrations\Api\RegistrationKey;
use Kalaka\Registrations\Api\RegistrationStatus;
use Kalaka\Registrations\Api\Requests;
use Kalaka\Tests\Integration\Registrations\TestRequestSource;

/** The status block and the transfer block over every state of the frozen spec (2026-11-13). */
final class StatusBlockTest extends PortalTestCase
{
    private const NOTE = 'Az átutalásokat kézzel rögzítjük, ezért néhány napba is telhet, mire itt megjelennek.';

    public function testWithoutAnActiveRegistrationTheBlockAsksForTheMailedLinkAndTheTransferBlockIsEmpty(): void
    {
        self::assertSame(
            '<section class="kalaka-status"><h2>Jelentkezésem állapota</h2><p>A jelentkezésed állapotának'
            . ' megnézéséhez nyisd meg a jelentkezés után kapott e-mailben lévő linket.</p></section>',
            $this->statusBlock()
        );
        self::assertSame('', $this->transferBlock());
    }

    public function testAfterABadLinkTheBlockSaysSoAndTheTransferBlockIsEmpty(): void
    {
        $key = $this->stored('12A3');
        $this->charge($key, '48000');
        $this->activate($key, true);

        self::assertSame(
            '<section class="kalaka-status"><h2>Jelentkezésem állapota</h2><p>Ez a link nem érvényes. Nyisd meg a'
            . ' legutóbb kapott e-mailben lévő linket.</p></section>',
            $this->statusBlock()
        );
        self::assertSame('', $this->transferBlock());
    }

    public function testAwaitingPaymentShowsTheBoldAmountTheDeadlineAndTheTransferDetails(): void
    {
        $key = $this->stored('12A3');
        $this->charge($key, '48000');
        $this->charge($key, '3000');
        $this->pay($key, '20000');
        $this->activate($key);

        $html = $this->statusBlock();
        self::assertStringContainsString(
            '<p>Jelentkezési kód: <span class="kalaka-code has-medium-font-size">12A3</span></p>'
            . '<p><strong>Fizetésre vár.</strong></p><h3>Pénzügyek</h3><table class="kalaka-money"><tbody>',
            $html
        );
        self::assertStringNotContainsString('wp-block-group', $html);
        self::assertStringContainsString(
            '<tr class="kalaka-rule kalaka-due"><th scope="row" colspan="2"><strong>Még fizetendő</strong></th>'
            . '<td class="kalaka-sign"></td>'
            . "<td class=\"kalaka-amount\"><strong>31\u{00A0}000\u{00A0}Ft</strong></td>"
            . '<td class="kalaka-date"></td><td class="kalaka-info"></td></tr>',
            $html
        );
        // Registered 2026-11-30 in Budapest + 7 days.
        self::assertStringContainsString('<p class="kalaka-deadline">Fizetési határidő: 2026. december 7.</p>', $html);
        self::assertSame(
            'Jelentkezésem állapota Jelentkezési kód: 12A3 Fizetésre vár. Pénzügyek Részvételi díj + 51 000 Ft'
            . ' Fizetendő összesen 51 000 Ft Befizetés + 20 000 Ft 2026. 11. 29. ⓘ'
            . ' Befizetve összesen 20 000 Ft Még fizetendő 31 000 Ft Fizetési határidő: 2026. december 7. '
            . self::NOTE,
            self::text($html)
        );
        self::assertStringContainsString(
            '<span class="kalaka-info-button" role="img" title="Befizetés · 2026. 11. 29."'
            . ' aria-label="Befizetés · 2026. 11. 29.">ⓘ</span>',
            $html
        );
        // The state word, and the last row's label and amount: the bold is in the markup, not in the CSS.
        self::assertSame(2, substr_count($html, '<strong>') - 1, 'only the state word and the last row are bold');
        self::assertStringContainsString('<th scope="row" colspan="2"><em>Fizetendő összesen</em></th>', $html);
        self::assertStringContainsString('<th scope="row" colspan="2"><em>Befizetve összesen</em></th>', $html);
        self::assertStringContainsString('<td class="kalaka-date"><em>2026. 11. 29.</em></td>', $html);

        self::assertSame(
            '<section class="kalaka-transfer"><p>Az átutaláshoz szükséges adatok:</p>'
            . '<table class="kalaka-transfer-details"><tbody>'
            . '<tr><th scope="row">Kedvezményezett</th><td>Példa Egyesület</td></tr>'
            . '<tr><th scope="row">Számlaszám</th><td>11111111-22222222-33333333</td></tr>'
            . "<tr><th scope=\"row\">Összeg</th><td>31\u{00A0}000\u{00A0}Ft</td></tr>"
            . '<tr><th scope="row">Közlemény</th><td>TAB27 12A3</td></tr>'
            . '</tbody></table></section>',
            $this->transferBlock()
        );
    }

    public function testTheMoneyTableNamesAnExtraChargeByItsLabelInsteadOfFee(): void
    {
        $key = $this->stored('12A3');
        $this->runner->run(new SetExtraCharges(), [
            'event_id' => self::EVENT,
            'currency' => 'HUF',
            'charges' => [
                ['key' => 'emp', 'label' => 'Éves Mentorprogram', 'amount' => '20000', 'shareable' => false],
            ],
        ], new CliActor(null));
        $this->charge($key, '44500');
        $this->record($this->line($key, LineKind::Charge, '20000', 'c9', source: 'extras:emp'));
        $this->activate($key);

        $html = $this->statusBlock();

        // The extra charge's own label, not the unnamed „Díj”.
        self::assertStringContainsString('<th scope="row" colspan="2">Éves Mentorprogram</th>', $html);
        self::assertStringContainsString(
            'Részvételi díj + 44 500 Ft Éves Mentorprogram + 20 000 Ft Fizetendő összesen 64 500 Ft',
            self::text($html)
        );
        self::assertStringNotContainsString('Díj + 20 000 Ft', self::text($html));
    }

    /**
     * AC6 (#430): a payer-question charge's line shows on the status page under the payer its answer
     * names — in the participant's table for the participant's option, in the congregation's own table
     * for theirs — named by the charge's label as a fixed-payer charge's line is; no line, no row.
     */
    public function testTheMoneyTableShowsAPayerQuestionChargeUnderThePayerItsAnswerNames(): void
    {
        $with = clone Contributions::current();
        $with->payerKindSource(new class () implements PayerKindSource {
            public function kind(): PayerKind
            {
                return new PayerKind('congregation', 'Gyülekezet');
            }

            public function appliesTo(PayerKindInput $input): bool
            {
                return true;
            }
        });
        Contributions::record($with);
        $this->runner->run(new SetExtraCharges(), [
            'event_id' => self::EVENT,
            'currency' => 'HUF',
            'charges' => [[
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
            ]],
        ], new CliActor(null));

        $mine = $this->stored('12A3');
        $this->charge($mine, '44500');
        $this->record($this->line(
            $mine,
            LineKind::Charge,
            '5000',
            'p1',
            payer: 'participant',
            source: 'extras:csomag'
        ));
        $this->activate($mine);
        $html = $this->statusBlock();
        self::assertStringContainsString('Csomag + 5 000 Ft', self::text($html));
        self::assertStringNotContainsString('<h4>Gyülekezet</h4>', $html);

        $theirs = $this->stored('00A0');
        $this->charge($theirs, '44500');
        $this->record($this->line(
            $theirs,
            LineKind::Charge,
            '5000',
            'p2',
            payer: 'congregation',
            source: 'extras:csomag'
        ));
        $this->activate($theirs);
        $html = $this->statusBlock();
        self::assertStringContainsString('<h4>Gyülekezet</h4>', $html);
        $heading = strpos($html, '<h4>Gyülekezet</h4>');
        self::assertIsInt($heading);
        self::assertStringNotContainsString('Csomag', substr($html, 0, $heading));
        self::assertStringContainsString('Csomag + 5 000 Ft', self::text(substr($html, $heading)));

        $none = $this->stored('00A2');
        $this->charge($none, '44500');
        $this->activate($none);
        self::assertStringNotContainsString('Csomag', $this->statusBlock());
    }

    public function testOverdueShowsThePinkBoxAndThePastDeadline(): void
    {
        $key = $this->stored('12A3', at: '2026-11-20 10:00:00');
        $this->charge($key, '48000');
        $this->activate($key);

        $html = $this->statusBlock();
        self::assertStringContainsString(
            '<div class="wp-block-group has-background has-pale-pink-background-color has-text-color has-black-color">'
            . '<p><strong>Lejárt a fizetési határidő.</strong></p></div>',
            $html
        );
        self::assertStringContainsString('Fizetési határidő: 2026. november 27.', $html);
        self::assertStringContainsString('<strong>48', $html);
        self::assertNotSame('', $this->transferBlock());
        self::assertTrue((new StatusRead())->forActive()?->payment?->overdue);
    }

    public function testPaidInFullPastTheDeadlineIsNotOverdue(): void
    {
        $key = $this->stored('12A3', at: '2026-11-20 10:00:00');
        $this->charge($key, '48000');
        $this->pay($key, '48000');
        $this->activate($key);

        $html = $this->statusBlock();
        self::assertStringNotContainsString('Lejárt a fizetési határidő.', $html);
        self::assertStringNotContainsString('Fizetési határidő:', $html);
        self::assertFalse((new StatusRead())->forActive()?->payment?->overdue);
    }

    public function testTheDueDayEndsAtMidnightInTheSiteTimeZone(): void
    {
        // Registered 2026-11-22 23:30 UTC = 2026-11-23 00:30 in Budapest: due 2026-11-30, overdue only from
        // 2026-12-01 00:00 Budapest; the clock is 2026-11-30 09:00 Budapest.
        $key = $this->stored('12A3', at: '2026-11-22 23:30:00');
        $this->charge($key, '48000');
        $this->activate($key);

        self::assertStringContainsString('Fizetési határidő: 2026. november 30.', $this->statusBlock());
        self::assertStringContainsString('<strong>Fizetésre vár.</strong>', $this->statusBlock());
        self::assertSame(
            '2026-11-30 23:00:00',
            (new StatusRead())->forActive()?->payment?->paymentDue?->format('Y-m-d H:i:s')
        );
    }

    public function testTheClockRunsFromTheTimeItLastBecameRegisteredNotFromItsCreation(): void
    {
        // Created waitlisted on 2026-11-01, admitted 2026-11-28 10:00 UTC: due 2026-12-05.
        $key = $this->stored('12A3', RegistrationStatus::Waitlisted, '2026-11-01 10:00:00');
        $this->setStatus($key, RegistrationStatus::Registered, '2026-11-28 10:00:00');
        $this->charge($key, '48000');
        $this->activate($key);

        self::assertStringContainsString('Fizetési határidő: 2026. december 5.', $this->statusBlock());
        self::assertStringContainsString('<strong>Fizetésre vár.</strong>', $this->statusBlock());
    }

    public function testAwaitingAnAnswerShowsTheAwaitingLineNoDeadlineAndNoTransfer(): void
    {
        $key = $this->stored('12A3', at: '2026-11-20 10:00:00');
        $this->charge($key, '48000');
        $read = $this->askingForAnAnswer($key);
        $this->activate($key);

        $html = $this->statusBlock($read);
        self::assertStringContainsString(
            '<p><strong>Elbírálás alatt.</strong> Kérjük, ne fizess, amíg e-mailben meg nem írjuk a végleges'
            . ' összeget.</p>',
            $html
        );
        self::assertStringNotContainsString('Fizetésre vár', $html);
        self::assertStringNotContainsString('foglaló befizetésével', $html);
        self::assertStringNotContainsString('has-pale-pink-background-color', $html);
        self::assertStringNotContainsString('Lejárt', $html);
        // Owner ruling 2026-12-16 (#419): while a request awaits an answer the status page shows no money
        // table, no „Pénzügyek” heading, no note, no deadline line and no transfer block — the state line
        // only (plus withdrawal/leave, unchanged). The mail's money block keeps its own rule, so the table
        // still renders in a mail that places it: page and mail differ here on purpose.
        self::assertStringNotContainsString('Pénzügyek', $html);
        self::assertStringNotContainsString('<table class="kalaka-money">', $html);
        self::assertStringNotContainsString('Még fizetendő', $html);
        self::assertStringNotContainsString('Fizetési határidő', $html);
        self::assertStringNotContainsString(self::NOTE, $html);
        self::assertFalse($read->forActive()?->showsMoney());
        self::assertTrue($read->forActive()?->showsMoneyInMail());
        self::assertTrue($read->forActive()?->can->withdraw, 'the withdrawal option is unchanged while awaiting');
        self::assertSame('', StatusMarkup::transfer($read->forActive(), false));
        self::assertNull($read->forActive()?->payment?->paymentDue);
        self::assertTrue($read->forActive()?->payment?->awaitsAnswer);
    }

    public function testOnceAnsweredTheDeadlineAndTheTransferBlockComeBack(): void
    {
        $key = $this->stored('12A3', at: '2026-11-30 10:00:00');
        $this->charge($key, '48000');
        $read = $this->askingForAnAnswer($key);
        $this->activate($key);
        $this->answered($key, TestRequestSource::OFFER);

        $html = $this->statusBlock($read);
        self::assertStringNotContainsString('Elbírálás alatt', $html);
        self::assertStringContainsString('Fizetési határidő', $html);
        self::assertStringContainsString('<h3>Pénzügyek</h3>', $html);
        self::assertStringContainsString('<table class="kalaka-money">', $html);
        self::assertStringContainsString('Fizetésre vár.', $html);
        self::assertNotSame('', StatusMarkup::transfer($read->forActive(), false));
        self::assertFalse($read->forActive()?->payment?->awaitsAnswer);
    }

    public function testAConfirmedRegistrationStillAwaitingAnAnswerShowsTheGreenBoxAndTheAwaitingLine(): void
    {
        // Owner 2026-12-14 (#356): the confirmed box stays and the awaiting line stands under it.
        $key = $this->stored('12A3', at: '2026-11-30 10:00:00');
        $this->charge($key, '48000');
        $this->pay($key, '48000');
        $this->decide($key, ConfirmationRule::KIND, 'confirmed');
        $read = $this->askingForAnAnswer($key);
        $this->activate($key);

        $html = $this->statusBlock($read);
        self::assertStringContainsString('<strong>Visszaigazolva.</strong>', $html);
        self::assertStringContainsString(
            '</div><p><strong>Elbírálás alatt.</strong> Kérjük, ne fizess, amíg e-mailben meg nem írjuk a végleges'
            . ' összeget.</p>',
            $html
        );
        // Owner ruling 2026-12-16 (#419): confirmed or not, nothing more than the confirmed box and the
        // awaiting line while a request awaits an answer — no money section at all.
        self::assertStringNotContainsString('Pénzügyek', $html);
        self::assertStringNotContainsString('<table class="kalaka-money">', $html);
        self::assertStringNotContainsString('Fizetési határidő', $html);
        self::assertStringNotContainsString(self::NOTE, $html);
        self::assertTrue($read->forActive()?->can->withdraw, 'the withdrawal option is unchanged while awaiting');
        self::assertSame('', StatusMarkup::transfer($read->forActive(), false));
    }

    public function testTheStateSelectionWhileARequestAwaitsAnAnswer(): void
    {
        $awaitingLine = '<p><strong>Elbírálás alatt.</strong> Kérjük, ne fizess, amíg e-mailben meg nem írjuk a'
            . ' végleges összeget.</p>';
        $confirmedBox = '<div class="wp-block-group has-background has-light-green-cyan-background-color'
            . ' has-text-color has-black-color"><p><strong>Visszaigazolva.</strong></p></div>';

        // Awaiting + unconfirmed: the awaiting line replaces „Fizetésre vár.” and no deposit sentence stands;
        // since #419 no money section stands either (owner ruling 2026-12-16).
        $unconfirmed = $this->stored('12A3');
        $this->charge($unconfirmed, '48000');
        $read = $this->askingForAnAnswer($unconfirmed);
        $this->activate($unconfirmed);
        $html = $this->statusBlock($read);
        self::assertStringContainsString($awaitingLine, $html);
        self::assertStringNotContainsString('Fizetésre vár', $html);
        self::assertStringNotContainsString('foglaló befizetésével', $html);
        self::assertStringNotContainsString('Pénzügyek', $html);
        self::assertStringNotContainsString('<table class="kalaka-money">', $html);
        self::assertStringNotContainsString(self::NOTE, $html);

        // Awaiting + confirmed: the box stays and the awaiting line stands under it — and nothing more:
        // no money section, confirmed or not (#419).
        $confirmed = $this->stored('12A6');
        $this->charge($confirmed, '48000');
        $this->pay($confirmed, '48000');
        $this->decide($confirmed, ConfirmationRule::KIND, 'confirmed');
        $read = $this->askingForAnAnswer($confirmed);
        $this->activate($confirmed);
        $html = $this->statusBlock($read);
        self::assertStringContainsString($confirmedBox . $awaitingLine, $html);
        self::assertStringNotContainsString('Fizetésre vár', $html);
        self::assertStringNotContainsString('Pénzügyek', $html);
        self::assertStringNotContainsString('<table class="kalaka-money">', $html);
        self::assertStringNotContainsString(self::NOTE, $html);

        // No awaiting: unchanged — the plain line when unconfirmed, the box alone when confirmed.
        $plain = $this->stored('12A9');
        $this->charge($plain, '48000');
        $this->activate($plain);
        $html = $this->statusBlock();
        self::assertStringContainsString('<p><strong>Fizetésre vár.</strong></p><h3>Pénzügyek</h3>', $html);
        self::assertStringNotContainsString('Elbírálás alatt', $html);

        $boxed = $this->stored('12K0');
        $this->charge($boxed, '48000');
        $this->pay($boxed, '48000');
        $this->decide($boxed, ConfirmationRule::KIND, 'confirmed');
        $this->activate($boxed);
        $html = $this->statusBlock();
        self::assertStringContainsString($confirmedBox . '<h3>Pénzügyek</h3>', $html);
        self::assertStringNotContainsString('Elbírálás alatt', $html);
    }

    public function testAnAnswerLaterThanTheRegistrationRestartsTheDueClock(): void
    {
        // Registered 2026-11-20: due 2026-11-27 (23:00 UTC). Answered 2026-11-30 12:00 UTC: due 2026-12-07.
        $key = $this->stored('12A3', at: '2026-11-20 10:00:00');
        $this->charge($key, '48000');
        $read = $this->askingForAnAnswer($key);
        $this->activate($key);
        $this->answered($key, TestRequestSource::OFFER);

        self::assertSame('2026-12-07 23:00:00', $read->forActive()?->payment?->paymentDue?->format('Y-m-d H:i:s'));
        self::assertStringContainsString('Fizetési határidő: 2026. december 7.', $this->statusBlock($read));
    }

    public function testAnAnswerEarlierThanTheRegistrationLeavesTheDueClockOnTheRegisteredTime(): void
    {
        $key = $this->stored('12A3', at: '2026-12-01 10:00:00');
        $this->charge($key, '48000');
        $read = $this->askingForAnAnswer($key);
        $this->activate($key);
        $this->answered($key, TestRequestSource::OFFER);

        self::assertSame('2026-12-08 23:00:00', $read->forActive()?->payment?->paymentDue?->format('Y-m-d H:i:s'));
    }

    /** A request on the registration (a test source), and the read that sees it. */
    private function askingForAnAnswer(RegistrationKey $key): StatusRead
    {
        global $wpdb;
        $wpdb->insert($wpdb->prefix . 'kalaka_field_values', [
            'event_id' => $key->eventId,
            'code' => $key->code,
            'field_key' => 'support',
            'version' => 1,
            'value' => 'church',
        ]);

        return new StatusRead(registrations: new Registrations(requests: new Requests([new TestRequestSource()])));
    }

    /** An answering act's record, written behind the use case. */
    private function answered(RegistrationKey $key, string $request): void
    {
        global $wpdb;
        $wpdb->insert($wpdb->prefix . 'kalaka_answers', [
            'event_id' => $key->eventId,
            'code' => $key->code,
            'request' => $request,
            'approved' => 1,
            'answered_at' => '2026-11-30 12:00:00.000000',
        ]);
        // The source's answer field is the truth: the act writes it beside the record.
        $wpdb->replace($wpdb->prefix . 'kalaka_field_values', [
            'event_id' => $key->eventId,
            'code' => $key->code,
            'field_key' => $request === TestRequestSource::AID ? 'aid_award' : 'support_answer',
            'version' => 1,
            'value' => $request === TestRequestSource::AID ? '9000' : 'approved',
        ]);
    }

    public function testConfirmedShowsTheGreenBoxABoldZeroAmountAndNoTransfer(): void
    {
        $key = $this->stored('12A3');
        $this->charge($key, '48000');
        $this->pay($key, '48000');
        $this->decide($key, ConfirmationRule::KIND, 'confirmed');
        $this->activate($key);

        $html = $this->statusBlock();
        self::assertStringContainsString(
            '<div class="wp-block-group has-background has-light-green-cyan-background-color has-text-color'
            . ' has-black-color"><p><strong>Visszaigazolva.</strong></p></div><h3>Pénzügyek</h3>',
            $html
        );
        self::assertStringContainsString(
            '<tr class="kalaka-rule kalaka-due"><th scope="row" colspan="2"><strong>Még fizetendő</strong></th>'
            . '<td class="kalaka-sign"></td>'
            . "<td class=\"kalaka-amount\"><strong>0\u{00A0}Ft</strong></td>"
            . '<td class="kalaka-date"></td><td class="kalaka-info"></td></tr>',
            $html
        );
        self::assertStringNotContainsString('Fizetési határidő', $html);
        self::assertSame('', $this->transferBlock());
        self::assertSame(Phase::Confirmed, (new StatusRead())->forActive()?->phase);
    }

    public function testOverpaidShowsTheOverpaymentAsAPositiveAmountAndNeverANegativeAmountToPay(): void
    {
        $key = $this->stored('12A3');
        $this->charge($key, '48000');
        $this->pay($key, '50000');
        $this->decide($key, ConfirmationRule::KIND, 'confirmed');
        $this->activate($key);

        $html = $this->statusBlock();
        self::assertStringContainsString('<strong>Visszaigazolva.</strong></p></div>', $html);
        self::assertStringContainsString(
            '<tr class="kalaka-rule kalaka-due"><th scope="row" colspan="2"><strong>Túlfizetés</strong></th>'
            . '<td class="kalaka-sign"></td>'
            . "<td class=\"kalaka-amount\"><strong>2\u{00A0}000\u{00A0}Ft</strong></td>"
            . '<td class="kalaka-date"></td><td class="kalaka-info"></td></tr>',
            $html
        );
        self::assertStringNotContainsString('Még fizetendő', $html);
        self::assertStringNotContainsString("\u{2212}", $html);
        // The amount text only: a bare '-2' also matches element ids in a full run.
        self::assertStringNotContainsString("-2\u{00A0}000", $html);
        self::assertStringNotContainsString('-2 000', $html);
        self::assertStringNotContainsString('SQ-8', $html);
        self::assertSame('', $this->transferBlock());
    }

    public function testConfirmedWithALaterChargeShowsTheAmountDueTheDeadlineAndTheTransfer(): void
    {
        $key = $this->stored('12A3');
        $this->charge($key, '48000');
        $this->pay($key, '48000');
        $this->decide($key, ConfirmationRule::KIND, 'confirmed');
        $this->charge($key, '3000');
        $this->activate($key);

        $html = $this->statusBlock();
        self::assertStringContainsString('<strong>Visszaigazolva.</strong>', $html);
        self::assertStringContainsString("<strong>3\u{00A0}000\u{00A0}Ft</strong>", $html);
        self::assertStringContainsString('Fizetési határidő: 2026. december 7.', $html);
        self::assertStringContainsString("<td>3\u{00A0}000\u{00A0}Ft</td>", $this->transferBlock());
    }

    public function testWaitlistedShowsTheGreyBoxAndNoMoney(): void
    {
        $key = $this->stored('12A3', RegistrationStatus::Waitlisted);
        $this->activate($key);

        self::assertSame(
            '<section class="kalaka-status"><h2>Jelentkezésem állapota</h2>'
            . '<p>Jelentkezési kód: <span class="kalaka-code has-medium-font-size">12A3</span></p>'
            . '<div class="wp-block-group has-background has-very-light-gray-background-color has-text-color'
            . ' has-black-color"><p><strong>Várólistán vagy.</strong> Amíg nem kerülsz be, nem kell fizetned.</p>'
            . '</div></section>',
            $this->statusBlock()
        );
        self::assertSame('', $this->transferBlock());
    }

    public function testWithdrawnAndRemovedAlwaysShowTheMoneyTableWithoutDeadlineStateOrTransfer(): void
    {
        $withdrawn = $this->stored('12A3', RegistrationStatus::Withdrawn);
        $removed = $this->stored('00A0', RegistrationStatus::Removed);
        $this->charge($withdrawn, '48000');
        $this->charge($removed, '48000');

        $this->activate($withdrawn);
        $html = $this->statusBlock();
        self::assertStringContainsString(
            '<p><strong>Lemondtad ezt a jelentkezést.</strong></p><h3>Pénzügyek</h3>',
            $html
        );
        self::assertStringContainsString('<table class="kalaka-money">', $html);
        self::assertStringContainsString(
            "<td class=\"kalaka-amount\"><strong>48\u{00A0}000\u{00A0}Ft</strong></td>",
            $html
        );
        self::assertStringEndsWith(self::NOTE . '</p></section>', $html);
        self::assertStringNotContainsString('Fizetési határidő', $html);
        self::assertStringNotContainsString('Fizetésre vár', $html);
        self::assertSame('', $this->transferBlock());

        $this->activate($removed);
        $html = $this->statusBlock();
        self::assertStringContainsString(
            '<p><strong>A szervezők törölték ezt a jelentkezést.</strong></p><h3>Pénzügyek</h3>',
            $html
        );
        self::assertStringContainsString('<table class="kalaka-money">', $html);
        self::assertSame('', $this->transferBlock());
    }

    public function testAClosedOrArchivedEventShowsNothingOfTheRegistration(): void
    {
        $key = $this->stored('12A3');
        $this->charge($key, '48000');
        $this->activate($key);

        foreach (['unpublished', 'archived', 'draft'] as $state) {
            $this->event(['state' => $state]);
            self::assertSame(
                '<section class="kalaka-status"><h2>Jelentkezésem állapota</h2>'
                . '<p>A jelentkezésed állapota jelenleg nem érhető el.</p></section>',
                $this->statusBlock(),
                $state
            );
            self::assertStringNotContainsString('12A3', $this->statusBlock(), $state);
            self::assertSame('', $this->transferBlock(), $state);
        }
    }

    public function testTheTransferBlockNeedsTheBankDetailsAndAnEmptyPrefixLeavesTheBareCode(): void
    {
        $key = $this->stored('12A3');
        $this->charge($key, '48000.40');
        $this->activate($key);

        $this->event(['transfer_reference_prefix' => null]);
        self::assertStringContainsString('<td>12A3</td>', $this->transferBlock());
        // Rounded up to whole forints, as every payment request.
        self::assertStringContainsString("<td>48\u{00A0}001\u{00A0}Ft</td>", $this->transferBlock());
        self::assertStringContainsString("<strong>48\u{00A0}001\u{00A0}Ft</strong>", $this->statusBlock());

        $this->event(['transfer_account' => null]);
        self::assertSame('', $this->transferBlock());
    }

    public function testTheTotalsAreTheParticipantsSideOnly(): void
    {
        $key = $this->stored('12A3');
        $this->charge($key, '48000');
        $this->charge($key, '-10000');
        $this->charge($key, '10000', 'congregation');
        $this->activate($key);

        $view = (new StatusRead())->forActive();
        self::assertSame('38000.00000000', $view?->payment?->participant->balance->amount());
        self::assertSame(['congregation'], array_keys($view?->payment?->otherPayers ?? []));
        self::assertStringContainsString("<td>38\u{00A0}000\u{00A0}Ft</td>", $this->transferBlock());
    }

    public function testTheOwedLinesAreTheTablesRowsAndTheirSignsAreInTheirAmounts(): void
    {
        $key = $this->stored('12A3');
        $this->charge($key, '48000');
        $this->charge($key, '-10000');
        $this->charge($key, '3000');
        $this->activate($key);

        $html = $this->statusBlock();
        $pattern = '/<tr[^>]*><th scope="row"[^>]*>(?:<(?:em|strong)>)?([^<]*)(?:<\/(?:em|strong)>)?<\/th>'
            . '<td class="kalaka-sign">([^<]*)<\/td>/u';
        preg_match_all($pattern, $html, $rows);
        self::assertSame(['Részvételi díj', 'Fizetendő összesen', 'Befizetve összesen', 'Még fizetendő'], $rows[1]);
        self::assertSame(['+', '', '', ''], $rows[2]);
        self::assertSame(1, substr_count($html, 'Részvételi díj'));
    }
}
