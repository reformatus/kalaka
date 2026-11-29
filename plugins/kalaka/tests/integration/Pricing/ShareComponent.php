<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Pricing;

use Kalaka\Foundation\Api\Money\Money;
use Kalaka\Ledger\Api\Payer;
use Kalaka\Pricing\Api\FeeComponent;
use Kalaka\Pricing\Api\FeeComponentInput;
use Kalaka\Pricing\Api\FeeStage;
use Kalaka\Pricing\Api\FeeTargets;
use Kalaka\Pricing\Api\OwesShareable;

/**
 * A test component at the share stage: the congregation takes over `$share` of the share base after support,
 * X′ = max(0, min(share, share base − support)), as a zero-sum pair (money.md, "Congregation share"). The share
 * base is the tier stage's participant total plus what the composition's components publish as shareable.
 */
final class ShareComponent implements FeeComponent
{
    public function __construct(private readonly string $share)
    {
    }

    public function id(): string
    {
        return 'share';
    }

    public function stage(): FeeStage
    {
        return FeeStage::Share;
    }

    public function targets(FeeComponentInput $input): FeeTargets
    {
        $shareable = Money::zero($input->currency);
        foreach ($input->components as $component) {
            if ($component instanceof OwesShareable) {
                $shareable = $shareable->plus($component->shareableOwed($input->facts, $input->currency));
            }
        }
        $base = $input->before->of(FeeStage::Tier, Payer::PARTICIPANT)
            ->plus($shareable)
            ->plus($input->before->of(FeeStage::Support, Payer::PARTICIPANT));
        $share = Money::of($this->share, $input->currency);
        $taken = $share->isLessThan($base) ? $share : $base;
        if (!$taken->isPositive()) {
            return FeeTargets::none();
        }

        return new FeeTargets([Payer::PARTICIPANT => $taken->negated(), 'congregation' => $taken]);
    }
}
