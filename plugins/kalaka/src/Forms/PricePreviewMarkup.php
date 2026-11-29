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
 * and the congregation's amount from the draft composition, or, when a component refused or failed, one fixed
 * text instead of amounts. An amount a selected request nobody answered yet moves carries the note in its label;
 * there is no separate line for such a request. Minimal semantic markup with the theme adapter's roles; the
 * block's own wrapper carries `data-kalaka-preview`, which the form's script replaces on a re-fetch.
 * [UNAPPROVED N1606, N1607, N1608, N1610, N1613, T1340, T1341, T1343]
 */
final class PricePreviewMarkup
{
    /** [UNAPPROVED T1340] */
    private const PARTICIPANT_LABEL = 'Fizetendő összeg:';

    /** [UNAPPROVED T1341] */
    private const CONGREGATION_LABEL = 'Gyülekezeti hozzájárulás:';

    // [UNAPPROVED T1347] the owner's wording, inside the label before its colon
    private const ANSWER_NOTE = '<em>(elbírálástól függ)</em>';

    /** [UNAPPROVED T1343] */
    private const CANNOT_SAY = 'Az összeg most nem számítható ki.';

    /** The congregation payer kind the share extension declares (core keeps no payer-kind constant). */
    private const CONGREGATION = 'congregation';

    /** What would be owed now, per payer, with the note on each amount an unanswered request moves. */
    public static function html(ComposedFee $fee): string
    {
        $zero = Money::zero($fee->currency);
        $targets = $fee->targets();
        $rows = self::row(
            self::PARTICIPANT_LABEL,
            MoneyText::of($targets[Payer::PARTICIPANT] ?? $zero),
            in_array(Payer::PARTICIPANT, $fee->dependsOnAnswer, true)
        );
        $congregation = $targets[self::CONGREGATION] ?? $zero;
        if ($congregation->isPositive()) {
            $rows .= self::row(
                self::CONGREGATION_LABEL,
                MoneyText::of($congregation),
                in_array(self::CONGREGATION, $fee->dependsOnAnswer, true)
            );
        }

        return self::wrapper($rows);
    }

    /** The one fixed text a refused or failed composition shows: never a zero amount, never an alert. */
    public static function cannotSay(): string
    {
        return self::wrapper('<p>' . esc_html(self::CANNOT_SAY) . '</p>');
    }

    private static function row(string $label, string $amount, bool $dependsOnAnswer): string
    {
        $text = $dependsOnAnswer
            ? esc_html(rtrim($label, ':')) . ' ' . self::ANSWER_NOTE . ':'
            : esc_html($label);

        return '<p><span' . FieldMarkup::classAttribute(ElementRole::Label) . '>' . $text . '</span> '
            . '<span>' . esc_html($amount) . '</span></p>';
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
