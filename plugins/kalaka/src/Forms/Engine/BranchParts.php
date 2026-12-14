<?php

declare(strict_types=1);

namespace Kalaka\Forms\Engine;

use Kalaka\Forms\Api\AccountStep;
use Kalaka\Forms\Api\Form;
use Kalaka\Forms\Api\FormAvailability;
use Kalaka\Forms\Api\FormDefinition;
use Kalaka\Forms\Api\FormHost;
use Kalaka\Forms\Api\ValueContext;

/**
 * The withheld chains' held branches, rendered for the re-fetch (S76 seam: the response's `branches`).
 * [UNAPPROVED N2140] For each withheld chain whose branch holds for the answers, that branch alone as
 * the page renders it (`FormPage::renderBranch()` over `FormEngine::branchBlock()`), keyed by chain
 * number, outer chains before inner ones (chain numbers are document order). A branch that does not
 * hold, or a chain inside one that does not, sends nothing: the browser never receives a branch it
 * does not qualify for (events-and-forms.md, "Conditions"). The page's script puts each at the chain's
 * anchor only when that chain+branch is not already in the page, so a branch once received stays and
 * keeps what was typed in it.
 */
final class BranchParts
{
    private readonly FormPage $page;

    public function __construct(
        private readonly FormHost $host,
        private readonly FormEngine $forms,
    ) {
        $this->page = new FormPage($host, $forms);
    }

    /**
     * @param array{AccountStep, string}|null $account the account step and the form's page; null for none
     * @param ?string $preview the price preview block's markup; null when the form has none (S75)
     * @return array<int, string> chain number → the held branch's markup
     * @throws \Kalaka\Foundation\Api\Error\SystemFailure
     */
    public function of(
        Form $form,
        FormDefinition $definition,
        FormAvailability $availability,
        ValueContext $values,
        ?array $account = null,
        ?string $preview = null
    ): array {
        $withheld = $definition->withheldChains();
        if ($withheld === []) {
            return [];
        }
        $branches = [];
        $prefill = null;
        foreach ($withheld as $chain) {
            $held = $availability->heldBranch($chain);
            if ($held === null) {
                continue;
            }
            $block = $this->forms->branchBlock($form, $definition->version, $availability, $chain, $held);
            if ($block === null) {
                continue;
            }
            // The answers a form opens with, computed once for every branch sent.
            $prefill ??= $this->page->openingAnswers($form, $definition);
            $branches[$chain] = $this->page->renderBranch($block, $values, $availability, $prefill, $account, $preview);
        }

        return $branches;
    }
}
