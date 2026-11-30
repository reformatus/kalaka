<?php

declare(strict_types=1);

namespace Kalaka\Tests\Unit\Portal;

use Kalaka\Portal\LineLabels;
use Kalaka\Pricing\Api\FeeStage;
use Kalaka\Pricing\Api\LineName;
use PHPUnit\Framework\TestCase;

/** The words of the money table's owed rows: the base price's own, and a component's own above it. */
final class LineLabelsTest extends TestCase
{
    public function testTheBaseRowsWordIsTheComponentsOwnWhenItNamesOne(): void
    {
        $labels = new LineLabels();

        // The price ladder names its line with the chosen tier's label.
        self::assertSame(
            'Megosztott ár',
            $labels->owedLabelOf(new LineName(LineName::COMPONENT, 'Megosztott ár', stage: FeeStage::Tier))
        );
        // Core's fixed price names nothing: the status page's word stays.
        self::assertSame(
            'Részvételi díj',
            $labels->owedLabelOf(new LineName(LineName::FEE, 'Díj', stage: FeeStage::Tier))
        );
        self::assertSame(
            'Részvételi díj',
            $labels->owedLabelOf(new LineName(LineName::COMPONENT, '', stage: FeeStage::Tier))
        );
    }

    public function testANamedComponentLineReadsItsLabelAndAnUnnamedOneFee(): void
    {
        $labels = new LineLabels();

        self::assertSame(
            'Éves Mentorprogram',
            $labels->owedLabelOf(new LineName(LineName::COMPONENT, 'Éves Mentorprogram', stage: FeeStage::Extras))
        );
        self::assertSame('Díj', $labels->owedLabelOf(new LineName(LineName::FEE, 'Díj', stage: FeeStage::Extras)));
    }
}
