<?php

declare(strict_types=1);

namespace Kalaka\Tests\Unit\Mail;

use Kalaka\Mail\Api\PaymentReminder;
use Kalaka\Mail\Reminder\ReminderDaysInvalid;
use Kalaka\Mail\Reminder\ReminderMoment;
use Kalaka\Mail\Reminder\ReminderMomentDuplicate;
use Kalaka\Mail\Reminder\ReminderMomentsEmpty;
use Kalaka\Mail\Reminder\ReminderTimeMissing;
use PHPUnit\Framework\TestCase;

/** The reminder moments' judgement (D2, D10, D11): sending order, the pair key, and each refusal. */
final class ReminderMomentTest extends TestCase
{
    public function testTheListStandsInSendingOrder(): void
    {
        $moments = ReminderMoment::list([
            ['days_before' => 1, 'time' => '09:00'],
            ['days_before' => 3, 'time' => '08:00'],
            ['days_before' => 3, 'time' => '07:30'],
            ['days_before' => 0, 'time' => '08:00'],
        ]);

        self::assertSame(
            [
                ['days_before' => 3, 'time' => '07:30'],
                ['days_before' => 3, 'time' => '08:00'],
                ['days_before' => 1, 'time' => '09:00'],
                ['days_before' => 0, 'time' => '08:00'],
            ],
            array_map(static fn (ReminderMoment $m): array => $m->toArray(), $moments)
        );
    }

    public function testTheCauseKeyNamesThePair(): void
    {
        self::assertSame('d3t0800', PaymentReminder::causeKey(3, '08:00'));
        self::assertSame('d0t0730', (new ReminderMoment(0, '07:30'))->causeKey());
        self::assertSame(10, PaymentReminder::daysOfCause('d10t0800'));
        self::assertNull(PaymentReminder::daysOfCause('registration'));
    }

    public function testTheDefaultIsThreeDaysAtEight(): void
    {
        self::assertSame([['days_before' => 3, 'time' => '08:00']], [
            ReminderMoment::defaultOne()->toArray(),
        ]);
    }

    /** @return list<array{mixed, class-string}> */
    public static function refusals(): array
    {
        return [
            'empty' => [[], ReminderMomentsEmpty::class],
            'over 365' => [[['days_before' => 366, 'time' => '08:00']], ReminderDaysInvalid::class],
            'fraction' => [[['days_before' => 1.5, 'time' => '08:00']], ReminderDaysInvalid::class],
            'negative' => [[['days_before' => -1, 'time' => '08:00']], ReminderDaysInvalid::class],
            'no days' => [[['time' => '08:00']], ReminderDaysInvalid::class],
            'missing time' => [[['days_before' => 3, 'time' => '']], ReminderTimeMissing::class],
            'bad time' => [[['days_before' => 3, 'time' => '25:00']], ReminderTimeMissing::class],
            'duplicate' => [
                [['days_before' => 3, 'time' => '08:00'], ['days_before' => 3, 'time' => '08:00']],
                ReminderMomentDuplicate::class,
            ],
        ];
    }

    /** @dataProvider refusals */
    public function testEachBadListIsRefused(mixed $input, string $exception): void
    {
        $this->expectException($exception);
        ReminderMoment::list($input);
    }

    public function testEachRefusalHasItsOwnCodeAndD11sText(): void
    {
        $refusals = [
            [new ReminderMomentsEmpty(), 'kalaka_reminder_moments_empty', 'Legalább egy időpontot meg kell adni.'],
            [new ReminderDaysInvalid(), 'kalaka_reminder_days_invalid',
                'A napok száma csak 0 és 365 közötti egész szám lehet.'],
            [new ReminderTimeMissing(), 'kalaka_reminder_time_missing',
                'Minden sorban add meg, hány órától menjen ki a levél.'],
            [new ReminderMomentDuplicate(), 'kalaka_reminder_moment_duplicate',
                'Ez az időpont már szerepel a listában.'],
        ];
        $codes = [];
        foreach ($refusals as [$refusal, $code, $text]) {
            self::assertSame($code, $refusal->errorCode());
            self::assertSame('A művelet nem hajtható végre. ' . $text, $refusal->publicMessage());
            $codes[] = $code;
        }
        self::assertCount(4, array_unique($codes));
    }
}
