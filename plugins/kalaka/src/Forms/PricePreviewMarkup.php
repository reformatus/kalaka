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
 * all but the empty hidden element the script swaps on a re-fetch. One `section` per payer, holding a `dl` of
 * the payer's non-zero lines in composition order under the same name the admin's „Tételek” and the
 * participant's money table give them, then its total. When two payers' groups show, each is headed with the
 * payer kind's own label at the heading level below the page's title; a single group carries no heading
 * (owner, 2026-12-14). The participant's section always shows — a participant who owes nothing reads a 0 Ft
 * total — and the congregation's only when it has a line. A line a selected offer nobody answered yet moves
 * carries the note in its label; a pending aid request has no line in the composition and no amount, and the
 * participant's group adds one line for it, last before the total. Minimal semantic markup with the theme
 * adapter's roles: the `kalaka-money` wrapper carrying `data-kalaka-preview`, a
 * `section.kalaka-money-payer--<payer>` with its `h3.kalaka-money-payer-heading` (when headed) and `dl`, a
 * `div.kalaka-money-line` per line (`--pending` for the one an answer moves, and for a pending aid request)
 * and a `div.kalaka-money-total`; the form's script replaces the wrapper on a re-fetch.
 * [UNAPPROVED N1760]
 */
final class PricePreviewMarkup
{
    private const PARTICIPANT_TOTAL_LABEL = 'Fizetendő összeg:';

    private const CONGREGATION_TOTAL_LABEL = 'Gyülekezeti hozzájárulás:';

    /**
     * The base price's word, which the composition carries no name for and the money tables keep for it
     * (`Portal\LineLabels`'s base row; not imported here, Forms names no portal word of its own): the preview
     * shows it for core's fixed price, and for a tier-stage line whose chosen tier it cannot read.
     */
    private const BASE_LINE_LABEL = 'Részvételi díj';

    /**
     * Core's fixed price component ID (`Pricing\FixedPrice::ID`; Forms reaches Pricing Api only, so the string
     * stands here): its line always reads the base price's own word, never a tier's, and no component names it.
     */
    private const FIXED_PRICE = 'fixed_price';

    /**
     * The field the price ladder declares its chosen tier in (`PriceLadderComponent::FIELD`, the slot requirement
     * core already names): its answer's text is the tier's label, which the composition does not carry back.
     */
    private const TIER_FIELD = 'price_tier';

    // the owner's wording, inside the label after the line's name
    private const ANSWER_NOTE = '<em>(elbírálástól függ)</em>';

    // [UNAPPROVED T1561] the owner's wording for a pending aid request, in place of an amount
    private const AID_PENDING = 'elbírálás alatt';

    private const CANNOT_SAY = 'Az összeg most nem számítható ki.';

    /** The congregation payer kind the share extension declares (core keeps no payer-kind constant). */
    private const CONGREGATION = 'congregation';

    /** The payers whose groups the preview renders, in the order it renders them. */
    private const PAYERS = [Payer::PARTICIPANT, self::CONGREGATION];

    /**
     * What the payer would owe now, line by line, with the note on each line an unanswered offer moves.
     *
     * @param list<string> $pendingAidLabels the labels of the pending aid requests, in the order given
     */
    public static function html(ComposedFee $fee, array $pendingAidLabels = []): string
    {
        $targets = $fee->targets();
        $labels = self::labelsOf($fee, self::shownSources($fee));
        // With one group showing its heading says nothing (owner, 2026-12-14): the participant's group always
        // shows, so both are headed exactly when the congregation's group shows too.
        $headed = self::hasLine($fee, self::CONGREGATION);
        $groups = self::group(
            $fee,
            $labels,
            Payer::PARTICIPANT,
            self::PARTICIPANT_TOTAL_LABEL,
            $targets,
            true,
            $headed,
            $pendingAidLabels
        );
        $groups .= self::group(
            $fee,
            $labels,
            self::CONGREGATION,
            self::CONGREGATION_TOTAL_LABEL,
            $targets,
            false,
            $headed
        );

        return self::wrapper($groups);
    }

    /** Whether the payer has a non-zero line, so its group shows. */
    private static function hasLine(ComposedFee $fee, string $payer): bool
    {
        foreach ($fee->byComponent as $owed) {
            $amount = $owed[$payer] ?? null;
            if ($amount !== null && ($amount->isPositive() || $amount->isNegative())) {
                return true;
            }
        }

        return false;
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
     * One payer's group: a `section` holding a `dl` of the payer's lines in composition order, then its total,
     * with a pending aid request's lines last before the total (the participant's group only). A line whose
     * amount the payer does not owe is left out, and the participant's group is shown even when no line is left
     * (its total reads 0 Ft), the congregation's only when a line gives it. [UNAPPROVED N1759] When headed, the
     * heading is the payer kind's own label (`PayerKinds::label()`, the one the money tables carry), the
     * payer's ID for a kind that declares none here; it sits one level below the page's title
     * (`Engine\PageMarkup` renders that as `h2`).
     *
     * @param array<string, string> $labels source key → its line's name
     * @param array<string, Money> $targets by payer-kind ID
     * @param bool $always whether the group shows with no line of its own (the participant's)
     * @param bool $headed whether the group carries its payer kind's heading (both groups, or neither)
     * @param list<string> $pendingAidLabels the pending aid requests' labels, last before the total
     */
    private static function group(
        ComposedFee $fee,
        array $labels,
        string $payer,
        string $totalLabel,
        array $targets,
        bool $always,
        bool $headed,
        array $pendingAidLabels = []
    ): string {
        $lines = '';
        // The composition's own order, which is the ledger's. [UNAPPROVED N1758]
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
        // [UNAPPROVED N2084] a pending aid request's own line, last before the total, with no amount
        foreach ($pendingAidLabels as $label) {
            $lines .= '<div class="kalaka-money-line kalaka-money-line--pending"><dt>'
                . esc_html($label) . '</dt><dd>' . esc_html(self::AID_PENDING) . '</dd></div>';
        }
        if ($lines === '' && !$always) {
            return '';
        }
        $total = $targets[$payer] ?? Money::zero($fee->currency);
        $heading = $headed
            ? '<h3 class="kalaka-money-payer-heading">'
                . esc_html((new PayerKinds())->label($payer) ?? $payer) . '</h3>'
            : '';

        return '<section class="kalaka-money-payer kalaka-money-payer--' . esc_attr($payer) . '">'
            . $heading . '<dl>'
            . $lines
            . '<div class="kalaka-money-total"><dt' . FieldMarkup::classAttribute(ElementRole::Label) . '>'
            . esc_html($totalLabel) . '</dt><dd>' . esc_html(MoneyText::of($total)) . '</dd></div>'
            . '</dl></section>';
    }

    /**
     * The sources a group shows: those owing a non-zero amount for a payer the preview renders (a component with
     * no line is in the composition with no payer at all).
     *
     * @return list<string> in composition order
     */
    private static function shownSources(ComposedFee $fee): array
    {
        $sources = [];
        foreach ($fee->byComponent as $source => $owed) {
            foreach (self::PAYERS as $payer) {
                $amount = $owed[$payer] ?? null;
                if ($amount !== null && ($amount->isPositive() || $amount->isNegative())) {
                    $sources[] = (string) $source;
                    break;
                }
            }
        }

        return $sources;
    }

    /**
     * The name of each line the groups show: core's fixed price always reads its own word, and every other line of
     * the tier stage reads the tier the answers chose (its label, from the `price_tier` answer's text: the applied
     * tier's computed value does not come back out of the composition), else the base price's word too; every
     * other line reads the name its component gives it, through the one reader the admin and the participant's
     * money table use (`LineNames`): a line of a component that names nothing, or of one that is not registered
     * now, reads „Díj”. Only the sources a group shows are asked, so no name is asked for a source that owes
     * nothing (a draft's manual fees, say).
     *
     * @param list<string> $sources the sources a group shows, in composition order
     * @return array<string, string> source key → its line's name
     */
    private static function labelsOf(ComposedFee $fee, array $sources): array
    {
        $asked = [];
        foreach ($sources as $source) {
            if ($source !== self::FIXED_PRICE && self::stageOf($fee, $source) !== FeeStage::Tier) {
                $asked[] = new Subject(Materializer::SOURCE, null, $source);
            }
        }
        $names = $asked === [] ? [] : (new LineNames())->of($fee->facts->registration, $asked);

        $labels = [];
        foreach ($sources as $source) {
            if ($source === self::FIXED_PRICE) {
                $labels[$source] = self::BASE_LINE_LABEL;
            } elseif (self::stageOf($fee, $source) === FeeStage::Tier) {
                $labels[$source] = self::tierLabel($fee);
            } else {
                $labels[$source] = $names[$source]->label;
            }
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
