<?php

declare(strict_types=1);

namespace Kalaka\Forms;

use Kalaka\Forms\Api\ElementRole;
use Kalaka\Forms\Engine\FieldMarkup;
use Kalaka\Foundation\Api\Money\Money;
use Kalaka\Foundation\Api\Money\MoneyText;
use Kalaka\Ledger\Api\Payer;
use Kalaka\Pricing\Api\ComposedFee;

/**
 * The markup of the price preview block (S75, events-and-forms.md "Forms implementation"): the participant's
 * and the congregation's amount from the draft composition, each pending offer with its label and amount, or,
 * when a component refused or failed, one fixed text instead of amounts. Minimal semantic markup with the theme
 * adapter's roles; the block's own wrapper carries `data-kalaka-preview`, which the form's script replaces on a
 * re-fetch. [UNAPPROVED N1606, N1607, N1608, N1610, N1613, T1340, T1341, T1342, T1343]
 */
final class PricePreviewMarkup
{
    /** [UNAPPROVED T1340] */
    private const PARTICIPANT_LABEL = 'Fizetendő összeg:';

    /** [UNAPPROVED T1341] */
    private const CONGREGATION_LABEL = 'A gyülekezet hozzájárulása:';

    /** [UNAPPROVED T1342] */
    private const PENDING = 'függőben';

    /** [UNAPPROVED T1343] */
    private const CANNOT_SAY = 'Az összeg most nem számítható ki.';

    /** The congregation payer kind the share extension declares (core keeps no payer-kind constant). */
    private const CONGREGATION = 'congregation';

    /** What would be owed now, per payer and per pending offer; the exact targets, as the portal formats them. */
    public static function html(ComposedFee $fee): string
    {
        $zero = Money::zero($fee->currency);
        $targets = $fee->targets();
        $rows = self::row(self::PARTICIPANT_LABEL, MoneyText::of($targets[Payer::PARTICIPANT] ?? $zero));
        $congregation = $targets[self::CONGREGATION] ?? $zero;
        if ($congregation->isPositive()) {
            $rows .= self::row(self::CONGREGATION_LABEL, MoneyText::of($congregation));
        }

        return self::wrapper($rows . self::pending($fee));
    }

    /** The one fixed text a refused or failed composition shows: never a zero amount, never an alert. */
    public static function cannotSay(): string
    {
        return self::wrapper('<p>' . esc_html(self::CANNOT_SAY) . '</p>');
    }

    private static function row(string $label, string $amount): string
    {
        return '<p><span' . FieldMarkup::classAttribute(ElementRole::Label) . '>' . esc_html($label) . '</span> '
            . '<span>' . esc_html($amount) . '</span></p>';
    }

    /** Each selected offer that awaits its request, with the amount it would take and marked pending. */
    private static function pending(ComposedFee $fee): string
    {
        if ($fee->pending === []) {
            return '';
        }
        $html = '<ul>';
        foreach ($fee->pending as $pending) {
            $html .= '<li>' . esc_html($pending->label) . ': ' . esc_html(MoneyText::of($pending->amount))
                . ' (' . esc_html(self::PENDING) . ')</li>';
        }

        return $html . '</ul>';
    }

    /**
     * The one wrapper, on the first render and after every re-fetch swap: the class `kalaka-money` (the site's
     * own CSS targets it), the theme adapter's field classes, no inline style, and the marker the script finds
     * it by. [UNAPPROVED N1615]
     */
    private static function wrapper(string $inner): string
    {
        return '<div' . FieldMarkup::classAttribute(ElementRole::Field, 'kalaka-money')
            . ' data-kalaka-preview>' . $inner . '</div>';
    }
}
