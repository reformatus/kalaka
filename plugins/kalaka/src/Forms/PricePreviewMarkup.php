<?php

declare(strict_types=1);

namespace Kalaka\Forms;

use Kalaka\Forms\Api\ElementRole;
use Kalaka\Forms\Engine\FieldMarkup;
use Kalaka\Foundation\Api\Audit\Subject;
use Kalaka\Foundation\Api\Money\Money;
use Kalaka\Foundation\Api\Money\MoneyText;
use Kalaka\Ledger\Api\Payer;
use Kalaka\Ledger\Api\PayerKinds;
use Kalaka\Pricing\Api\ComposedFee;
use Kalaka\Pricing\Api\FeeStage;
use Kalaka\Pricing\Api\LineNames;
use Kalaka\Pricing\Api\Materializer;

/**
 * The markup of the price preview block (S75, events-and-forms.md "Forms implementation"): what the draft
 * composition says one payer would owe, each line and the total, from the answers as they stand, or, when a
 * component refused or failed, one fixed text instead of amounts; while no tier is chosen yet it is nothing at
 * all but the empty hidden element the script swaps on a re-fetch. One `section` per payer (the participant first,
 * then the congregation when it has a line), headed with the payer kind's own label at the heading level below the
 * page's title, holding a `dl` of the payer's non-zero lines in composition order under the same name the admin's
 * „Tételek” and the participant's money table give them, then its total. A line a selected request nobody
 * answered yet moves carries the note in its label; there
 * is no separate line for such a request. Minimal semantic markup with the theme adapter's roles; the block's own
 * wrapper carries `data-kalaka-preview`, which the form's script replaces on a re-fetch.
 */
final class PricePreviewMarkup
{
    private const PARTICIPANT_TOTAL_LABEL = 'Fizetendő összeg:';

    private const CONGREGATION_TOTAL_LABEL = 'Gyülekezeti hozzájárulás:';

    /**
     * The base price's word, which the composition carries no name for and the money tables keep for it
     * (`Portal\LineLabels`'s base row; not imported here, Forms names no portal word of its own): the preview
     * shows it only for a tier-stage line whose chosen tier it cannot read.
     */
    private const BASE_LINE_LABEL = 'Részvételi díj';

    /**
     * The field the price ladder declares its chosen tier in (`PriceLadderComponent::FIELD`, the slot requirement
     * core already names): its answer's text is the tier's label, which the composition does not carry back.
     */
    private const TIER_FIELD = 'price_tier';

    // the owner's wording, inside the label after the line's name
    private const ANSWER_NOTE = '<em>(elbírálástól függ)</em>';

    private const CANNOT_SAY = 'Az összeg most nem számítható ki.';

    /** The congregation payer kind the share extension declares (core keeps no payer-kind constant). */
    private const CONGREGATION = 'congregation';

    /** What the payer would owe now, line by line, with the note on each line an unanswered request moves. */
    public static function html(ComposedFee $fee): string
    {
        $labels = self::labelsOf($fee);
        $targets = $fee->targets();
        $groups = self::group($fee, $labels, Payer::PARTICIPANT, self::PARTICIPANT_TOTAL_LABEL, $targets);
        $groups .= self::group($fee, $labels, self::CONGREGATION, self::CONGREGATION_TOTAL_LABEL, $targets);

        return self::wrapper($groups);
    }

    /** The one fixed text a refused or failed composition shows: never a zero amount, never an alert. */
    public static function cannotSay(): string
    {
        return self::wrapper('<p>' . esc_html(self::CANNOT_SAY) . '</p>');
    }

    /**
     * Nothing at all while the answers cannot say what is owed (no tier chosen yet, owner 2026-11-30): the
     * element the form's script replaces on a re-fetch, hidden, with no class and no text of its own. The script
     * finds it by `data-kalaka-preview` alone (`Blocks/form/view.js`, `swapPreview`), so a later re-fetch with a
     * tier chosen swaps in the full preview.
     */
    public static function empty(): string
    {
        return '<div data-kalaka-preview hidden></div>';
    }

    /**
     * One payer's group: a `section` whose heading names the payer kind, holding a `dl` of the payer's lines in
     * composition order, then its total. Nothing at all for a payer no line gives, and nothing for a line whose
     * amount the payer does not owe. The heading is the payer kind's own label (`PayerKinds::label()`, the one the
     * money tables carry), the payer's ID for a kind that declares none here; it sits one level below the page's
     * title (`Engine\PageMarkup` renders that as `h2`).
     *
     * @param array<string, string> $labels source key → its line's name
     * @param array<string, Money> $targets by payer-kind ID
     */
    private static function group(
        ComposedFee $fee,
        array $labels,
        string $payer,
        string $totalLabel,
        array $targets
    ): string {
        $lines = '';
        foreach ($fee->byComponent as $source => $owed) {
            $amount = $owed[$payer] ?? null;
            if ($amount === null || (!$amount->isPositive() && !$amount->isNegative())) {
                continue;
            }
            $name = esc_html($labels[(string) $source] ?? '');
            $pending = in_array((string) $source, $fee->linesDependOnAnswer, true);
            $lines .= '<div class="kalaka-money-line' . ($pending ? ' kalaka-money-line--pending' : '') . '">'
                . '<dt>' . $name . ($pending ? ' ' . self::ANSWER_NOTE : '') . '</dt>'
                . '<dd>' . esc_html(MoneyText::of($amount)) . '</dd></div>';
        }
        if ($lines === '') {
            return '';
        }
        $total = $targets[$payer] ?? Money::zero($fee->currency);

        return '<section class="kalaka-money-payer kalaka-money-payer--' . esc_attr($payer) . '">'
            . '<h3 class="kalaka-money-payer-heading">' . esc_html((new PayerKinds())->label($payer) ?? $payer)
            . '</h3><dl>'
            . $lines
            . '<div class="kalaka-money-total"><dt' . FieldMarkup::classAttribute(ElementRole::Label) . '>'
            . esc_html($totalLabel) . '</dt><dd>' . esc_html(MoneyText::of($total)) . '</dd></div>'
            . '</dl></section>';
    }

    /**
     * Each source's line name: a line of the tier stage reads the tier the answers chose (its label, from the
     * `price_tier` answer's text: the applied tier's computed value does not come back out of the composition),
     * else the base price's own word; every other line reads the name its component gives it, through the one
     * reader the admin and the participant's money table use (`LineNames`): a line of a component that names
     * nothing, or of one that is not registered now, reads „Díj”.
     *
     * @return array<string, string> source key → its line's name
     */
    private static function labelsOf(ComposedFee $fee): array
    {
        $sources = [];
        foreach (array_keys($fee->byComponent) as $source) {
            $source = (string) $source;
            if (self::stageOf($fee, $source) !== FeeStage::Tier) {
                $sources[] = new Subject(Materializer::SOURCE, null, $source);
            }
        }
        $names = $sources === [] ? [] : (new LineNames())->of($fee->facts->registration, $sources);

        $labels = [];
        foreach (array_keys($fee->byComponent) as $source) {
            $source = (string) $source;
            $labels[$source] = self::stageOf($fee, $source) === FeeStage::Tier
                ? self::tierLabel($fee)
                : $names[$source]->label;
        }

        return $labels;
    }

    /**
     * The tier-stage line's name: the tier the answers chose, as the ladder put it into the form's `price_tier`
     * answer, else the base price's own word (a fixed price has no tier of its own).
     */
    private static function tierLabel(ComposedFee $fee): string
    {
        if ($fee->facts->has(self::TIER_FIELD)) {
            $text = trim($fee->facts->get(self::TIER_FIELD)->text);
            if ($text !== '') {
                return $text;
            }
        }

        return self::BASE_LINE_LABEL;
    }

    /** The stage of the component a source belongs to (its item key is no component ID), null when unknown. */
    private static function stageOf(ComposedFee $fee, string $source): ?FeeStage
    {
        return $fee->stages[explode(':', $source, 2)[0]] ?? null;
    }

    /**
     * The one wrapper, on the first render and after every re-fetch swap: the class `kalaka-money` (the site's
     * own CSS targets it), the theme adapter's field classes, no inline style, and the marker the script finds
     * it by.
     */
    private static function wrapper(string $inner): string
    {
        return '<div' . FieldMarkup::classAttribute(ElementRole::Field, 'kalaka-money')
            . ' data-kalaka-preview>' . $inner . '</div>';
    }
}
