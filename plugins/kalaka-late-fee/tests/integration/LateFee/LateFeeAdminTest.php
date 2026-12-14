<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\LateFee;

use Kalaka\Tests\Integration\Admin\RegistrationDetailTestCase;

/**
 * AC13 (D20, D21), the data side: the registration's detail carries the `late_fee` kind with its Hungarian
 * label, the state's verbatim label and the marks `late` warns and `on_time` checks; `open` and `exempt` have
 * none. The layout check is the UI's own.
 */
final class LateFeeAdminTest extends RegistrationDetailTestCase
{
    public function testTheDetailCarriesTheJudgementWithItsLabelsAndMarks(): void
    {
        $this->addRegistration('00A0');
        $this->addDecision('00A0', 'late_fee', 'late');

        $detail = $this->detail($this->admin->userId);

        $kind = null;
        foreach ($detail['registration']['decisions'] as $decision) {
            if ($decision['kind'] === 'late_fee') {
                $kind = $decision;
            }
        }
        self::assertIsArray($kind);
        self::assertSame('Késedelmi díj', $kind['label']);
        self::assertSame('late', $kind['state']);
        self::assertSame('Van, nem fizetett időben', $kind['state_label']);
        self::assertSame([
            'on_time' => ['icon' => 'yes-alt', 'tone' => 'ok'],
            'late' => ['icon' => 'warning', 'tone' => 'warning'],
        ], $kind['marks']);
    }
}
