<?php

declare(strict_types=1);

namespace Kalaka\Forms\Engine;

use Kalaka\Forms\Api\AnswerSet;
use Kalaka\Forms\Api\Facts;
use Kalaka\Forms\Api\FieldType;
use Kalaka\Forms\Api\FieldTypeInput;
use Kalaka\Forms\Api\Form;
use Kalaka\Forms\Api\FormAvailability;
use Kalaka\Forms\Api\FormDefinition;
use Kalaka\Forms\Api\FormField;
use Kalaka\Forms\Api\FormHost;
use Kalaka\Forms\Api\FormOutdated;
use Kalaka\Forms\Api\FormTerminal;
use Kalaka\Forms\Api\InvalidAnswers;
use Kalaka\Forms\Api\RequestFieldType;
use Kalaka\Forms\Api\SignUp;
use Kalaka\Forms\Api\ValidatedAnswers;
use Kalaka\Forms\Api\ValueContext;
use Kalaka\Forms\Api\Values;
use Kalaka\Forms\Engine\Condition\ChainMarks;
use Kalaka\Foundation\Api\Error\InvalidInput;
use Kalaka\Foundation\Api\Error\SystemFailure;
use Kalaka\Foundation\Api\Module\Contributions;

/**
 * The form engine's reads and checks of a form, for one host (`Api\FormHost`): what `Api\Forms` gives
 * other modules, and what the form's page and its routes use. It reads WordPress posts, so it runs
 * before or after a use case's transaction, never inside it.
 */
final class FormEngine
{
    public function __construct(
        private readonly FormHost $host,
        private readonly FormPosts $posts = new FormPosts(),
        private readonly DefinitionParser $parser = new DefinitionParser(),
        private readonly AnswerValidator $validator = new AnswerValidator(),
        private readonly FormWalk $walk = new FormWalk(),
    ) {
    }

    /**
     * The published form with that ID, or null for anything else: another post type, a form that
     * is not published or whose event or placement setting is missing or invalid.
     *
     * @throws SystemFailure when the form has no revision
     */
    public function form(int $id): ?Form
    {
        return $this->posts->form($id);
    }

    /**
     * The definition of the form's current version, or of an earlier revision of the same form. The current
     * version must also agree with the keys beyond the form (`FormHost::keyProblem()`: in an event form, a
     * key of another type, or a `system` field's key, makes it unusable): a form written around the save
     * check stays closed and is named in the broken-form warning. An earlier version is read as it was.
     *
     * A form being served to a visitor (`$serving`: the page, the re-fetch, the submit and the broken-form
     * scan) whose host gives an account step (`FormHost::accountStep()`, the event's current mode) must also
     * hold the account block, so an event switched to accounts closes its published forms that lack it, like
     * any other broken form. So does an extension's requirement of the registration form's fields
     * (`FormHost::slotRequiredKeys()`: an event with a price ladder needs `price_tier`), and must not hold a field
     * whose key an extra-charge caller points at (`FormHost::pointedChargeKeys()`: the late fee's charge, set by the
     * system, not answered), and must hold an extra charge's payer question with its charge's field, not as a
     * multi-select (`FormHost::payerQuestions()`). A stored submission's definition (a mail's recipient and
     * context) is read without these: a mode, ladder or late-fee change never costs an existing registration
     * its mail.
     *
     * @throws SystemFailure when the version is not a revision of the form or the definition has a problem
     */
    public function definition(Form $form, ?int $version = null, bool $serving = false): FormDefinition
    {
        $version ??= $form->version;
        $content = $this->posts->content($form, $version);
        $definition = $this->parser->parse(
            $form,
            $version,
            $this->filled($form, $content),
            Contributions::current(),
            $this->host
        );
        if ($version === $form->version) {
            $problem = $this->host->keyProblem($form, $content);
            if ($problem !== null) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a problem code and a key, never output
                throw new SystemFailure($problem[0] . ' ' . $problem[1]);
            }
            if ($serving && $this->host->accountStep($form) !== null && $definition->account === null) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a problem code and a block name
                throw new SystemFailure(SignUp::BLOCK_MISSING . ' ' . SignUp::BLOCK);
            }
            $missing = $serving
                ? (new SlotRules())->requiredFieldProblem($definition, $this->host->slotRequiredKeys($form))
                : null;
            if ($missing !== null) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a problem code and a field key
                throw new SystemFailure($missing[0] . ' ' . $missing[1]);
            }
            $pointed = $serving
                ? (new SlotRules())->pointedFieldProblem($definition, $this->host->pointedChargeKeys($form))
                : null;
            if ($pointed !== null) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a problem code and a field key
                throw new SystemFailure($pointed[0] . ' ' . $pointed[1]);
            }
            $payer = $serving
                ? (new SlotRules())->payerQuestionProblem($definition, $this->host->payerQuestions($form))
                : null;
            if ($payer !== null) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a problem code and a field key
                throw new SystemFailure($payer[0] . ' ' . $payer[1]);
            }
        }

        return $definition;
    }

    /**
     * The definition of the version a form page was built from, which must be the form's latest version
     * (S76 follow-up, N8): a re-fetch and a submit accept nothing else.
     *
     * @throws FormOutdated when the version is not the latest
     * @throws SystemFailure when the definition has a problem
     */
    public function latestDefinition(Form $form, int $version): FormDefinition
    {
        if ($version !== $form->version) {
            $error = new FormOutdated();
            throw $error;
        }

        return $this->definition($form, $version, true);
    }

    /**
     * The parsed blocks of the form's version with every branch block marked (`Api\Forms::blocks()`).
     *
     * @return list<array<string, mixed>>
     * @throws SystemFailure when the version is not a revision of the form, or a branch is misplaced
     */
    public function blocks(Form $form, ?int $version = null, ?FormAvailability $availability = null): array
    {
        $version ??= $form->version;
        $content = $this->filled($form, $this->posts->content($form, $version));
        $marked = ChainMarks::mark(array_values(parse_blocks($content)));
        $definition = $this->definition($form, $version);
        $withheld = [];
        foreach ($definition->withheldChains() as $number) {
            $withheld[$number] = $availability?->heldBranch($number);
        }

        // The after-submit section is never rendered with the form.
        return self::requestFields(array_values(array_filter(
            ChainMarks::prune($marked, $withheld),
            static fn (array $block): bool => ($block['blockName'] ?? null) !== ChainMarks::AFTER_SUBMIT_BLOCK
        )), $definition);
    }

    /**
     * The held branch block of each withheld chain, as the page would render it if that branch held: the
     * marked block pruned with the availability's held branches (`ChainMarks::pruneBranch()`, so a withheld
     * chain inside it leaves its anchor and only its held branch), with each request field's attributes
     * as the definition has them (`self::requestFields()`). A chain that holds no branch, or sits inside a
     * branch that does not hold, has none. The content is read and marked once for all of them.
     *
     * @param FormDefinition $definition the definition the availability was walked over
     * @return array<int, array<string, mixed>> chain number → the branch block
     * @throws SystemFailure when the version is not a revision of the form, or a branch is misplaced
     */
    public function branchBlocks(Form $form, FormDefinition $definition, FormAvailability $availability): array
    {
        $withheld = [];
        foreach ($definition->withheldChains() as $chain) {
            $withheld[$chain] = $availability->heldBranch($chain);
        }
        $held = array_filter($withheld, static fn (?int $branch): bool => $branch !== null);
        if ($held === []) {
            return [];
        }
        $marked = ChainMarks::mark(array_values(parse_blocks(
            $this->filled($form, $this->posts->content($form, $definition->version))
        )));
        $blocks = [];
        foreach ($held as $chain => $branch) {
            $found = ChainMarks::branchOf($marked, $chain, $branch);
            $pruned = $found === null ? null : ChainMarks::pruneBranch($found, $withheld);
            if ($pruned !== null) {
                $blocks[$chain] = self::requestFields([$pruned], $definition)[0];
            }
        }

        return $blocks;
    }

    /**
     * Every block name in the form's version, in document order, the branches a withheld chain does
     * not ship included: what a page renders must enqueue each one's assets at load, so a branch that
     * starts to hold later finds its field type's script and style already there.
     *
     * @return list<string>
     * @throws SystemFailure when the version is not a revision of the form, or a branch is misplaced
     */
    public function presentBlocks(Form $form, ?int $version = null): array
    {
        $version ??= $form->version;
        $marked = ChainMarks::mark(array_values(parse_blocks(
            $this->filled($form, $this->posts->content($form, $version))
        )));
        $names = [];
        $walk = static function (array $blocks) use (&$walk, &$names): void {
            foreach ($blocks as $block) {
                if (!is_array($block)) {
                    continue;
                }
                $name = $block['blockName'] ?? null;
                if (is_string($name) && $name !== '') {
                    $names[] = $name;
                }
                $walk(is_array($block['innerBlocks'] ?? null) ? array_values($block['innerBlocks']) : []);
            }
        };
        $walk($marked);

        return array_values(array_unique($names));
    }

    /**
     * The content with each field block's empty label (and each choice option's) filled from the host's
     * participant-field texts (`FormHost::labelFallbacks()`), so the page, the definition and the answers' texts
     * all read the same labels. The host is asked only when a field block has an empty label; otherwise the
     * content is returned as it is. A label the form wrote is never replaced.
     */
    private function filled(Form $form, string $content): string
    {
        $blocks = array_values(parse_blocks($content));
        $types = array_keys(Contributions::current()->fieldTypes());
        $keys = LabelFallback::keys($blocks, $types);
        if ($keys === []) {
            return $content;
        }
        /** @var list<array<string, mixed>> $blocks */
        $filled = LabelFallback::fill($blocks, $types, $this->host->labelFallbacks($form));
        if ($filled === $blocks) {
            return $content;
        }

        /** @var array<array{blockName: string|null, attrs: array<string, mixed>, innerBlocks: array<array<string, mixed>>, innerHTML: string, innerContent: array<string|null>}> $filled */
        return serialize_blocks($filled);
    }

    /**
     * The blocks with each request field's attributes as its definition has them (its set's options in
     * `options`, S44).
     *
     * @param list<array<string, mixed>> $blocks
     * @return list<array<string, mixed>>
     */
    private static function requestFields(array $blocks, FormDefinition $definition): array
    {
        $types = Contributions::current()->fieldTypes();
        foreach ($blocks as $index => $block) {
            $name = $block['blockName'] ?? null;
            $key = $block['attrs']['key'] ?? null;
            $field = is_string($key) ? $definition->field($key) : null;
            if (is_string($name) && ($types[$name] ?? null) instanceof RequestFieldType && $field !== null) {
                $blocks[$index] = ['attrs' => $field->attributes] + $block;
                continue;
            }
            if (is_array($block['innerBlocks'] ?? null) && $block['innerBlocks'] !== []) {
                /** @var list<array<string, mixed>> $inner */
                $inner = $block['innerBlocks'];
                $blocks[$index]['innerBlocks'] = self::requestFields($inner, $definition);
            }
        }

        return $blocks;
    }

    /**
     * The after-submit section of the form's version rendered with the context (`Api\Forms::afterSubmit()`).
     *
     * @throws SystemFailure when the version is not a revision of the form, or a key the context lacks
     */
    public function afterSubmit(Form $form, int $version, ValueContext $context): ?string
    {
        $section = self::findAfterSubmit(parse_blocks($this->posts->content($form, $version)));
        if ($section === null) {
            return null;
        }
        $inner = is_array($section['innerBlocks'] ?? null) ? array_values($section['innerBlocks']) : [];

        return (new Values())->render(serialize_blocks($inner), $context);
    }

    /**
     * @param array<array-key, mixed> $blocks
     * @return array<string, mixed>|null
     */
    private static function findAfterSubmit(array $blocks): ?array
    {
        foreach ($blocks as $block) {
            if (!is_array($block)) {
                continue;
            }
            if (($block['blockName'] ?? null) === ChainMarks::AFTER_SUBMIT_BLOCK) {
                /** @var array<string, mixed> $block */
                return $block;
            }
            $found = self::findAfterSubmit(is_array($block['innerBlocks'] ?? null) ? $block['innerBlocks'] : []);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * The submit's check of the answers (`Api\Forms::validate()`).
     *
     * @param array<array-key, mixed> $answers field key → the answer as sent
     * @throws InvalidInput an undeclared key or a value of the wrong JSON type
     * @throws InvalidAnswers missing or wrong answers
     * @throws FormTerminal a terminal page shows for the answers
     * @throws SystemFailure a key the facts do not declare
     */
    public function validate(FormDefinition $definition, array $answers, Facts $facts): ValidatedAnswers
    {
        return $this->validator->validate($definition, $answers, Contributions::current(), $facts);
    }

    /**
     * The answers its fields' types accept, each checked alone: an answer to a key the form does not hold,
     * one of the wrong JSON type, one its type finds an error in or makes nothing of is dropped, silently.
     * Conditions are not walked here: what does not show is dropped by the walk of whoever reads the answers.
     * For answers no person typed into this form: a draft kept from an earlier version, or a link's or the
     * quiz's prefill (S74), cleaned first (`linkAnswers()`).
     */
    public function accepted(FormDefinition $definition, AnswerSet $answers): AnswerSet
    {
        return new AnswerSet(array_map(
            static fn (array $checked): mixed => $checked[0],
            $this->checked($definition, $answers)
        ));
    }

    /**
     * A link's or the quiz's answers (S74, `Api\Forms::linkAnswers()`), each cleaned by its type's prefill
     * rules first, the rules a stored value opens with (`FieldType::prefill()`): the parts the type makes
     * nothing of (an option not offered) are dropped and the rest kept, and a value it makes nothing of is
     * dropped whole. The cleaned answers are then checked as `accepted()` checks them. A list the request
     * carries is read as the JSON text a list is stored as, and must clean to a list; a text must not.
     */
    public function linkAnswers(FormDefinition $definition, AnswerSet $answers): AnswerSet
    {
        $types = Contributions::current()->fieldTypes();
        $cleaned = [];
        foreach ($definition->fields as $field) {
            $type = $types[$field->blockName] ?? null;
            if ($type === null || !array_key_exists($field->key, $answers->answers)) {
                continue;
            }
            $answer = self::cleaned($type, $field, $answers->answers[$field->key]);
            if ($answer !== null) {
                $cleaned[$field->key] = $answer;
            }
        }

        return $this->accepted($definition, new AnswerSet($cleaned));
    }

    /** One answer of a link, as its type prefills it (`linkAnswers()`); null when nothing is left. */
    private static function cleaned(FieldType $type, FormField $field, mixed $sent): mixed
    {
        $list = is_array($sent);
        $stored = $list ? wp_json_encode($sent) : $sent;
        if (!is_string($stored)) {
            return null;
        }
        $answer = $type->prefill(new FieldTypeInput($stored, $field->attributes));

        return is_array($answer) === $list ? $answer : null;
    }

    /**
     * The accepted answers (`accepted()`) as the values they would be stored as: what the form opens with
     * for them, through `FieldType::prefill()` like its host's stored values.
     *
     * @return array<string, string> field key → the value to store
     */
    public function acceptedValues(FormDefinition $definition, AnswerSet $answers): array
    {
        return array_map(static fn (array $checked): string => $checked[1], $this->checked($definition, $answers));
    }

    /**
     * The keys whose accepted value `$over` sets differently from `$base` (`Api\Forms::changedKeys()`): a key
     * `$over` answers and `$base` does not, or answers with another value. Compared as the values they would
     * be stored as, so what the types read alike (spaces around a text) is no change; an answer of `$over`
     * the types do not accept changes nothing. For a link's answers against the person's draft (S74).
     *
     * @return list<string>
     */
    public function changedKeys(FormDefinition $definition, AnswerSet $base, AnswerSet $over): array
    {
        $before = $this->acceptedValues($definition, $base);
        $changed = [];
        foreach ($this->acceptedValues($definition, $over) as $key => $value) {
            if (($before[$key] ?? null) !== $value) {
                $changed[] = (string) $key;
            }
        }

        return $changed;
    }

    /**
     * The answers a form is walked for at a request's edges (the re-fetch, the autosave and the submit): a
     * hidden field's value is the host's stored value or the person's draft, never what the request sent for
     * it (events-and-forms.md, "Fields"). A hidden field that neither source gives a value is left unanswered,
     * so the request's value for it is dropped too.
     *
     * @param array<array-key, mixed> $answers field key → the answer as sent
     * @return array<array-key, mixed>
     */
    public function withHidden(Form $form, FormDefinition $definition, array $answers): array
    {
        $hidden = self::hiddenFields($definition);
        if ($hidden === []) {
            return $answers;
        }
        foreach ($hidden as $field) {
            unset($answers[$field->key]);
        }

        return $answers + $this->hiddenValues($form, $definition, $hidden);
    }

    /** @return list<FormField> the fields the registrant never sees, in document order */
    public static function hiddenFields(FormDefinition $definition): array
    {
        return array_values(array_filter(
            $definition->fields,
            static fn (FormField $field): bool => $field->isHidden()
        ));
    }

    /**
     * What each hidden field answers, from the host's stored values (`FormHost::prefill()`) with the person's
     * draft (`FormHost::draft()`) over them: the only two sources of a hidden field's value. An answer is
     * cleaned as the page's opened answers are, so a draft answer this version's type does not accept gives
     * nothing.
     *
     * @param list<FormField> $fields
     * @return array<string, mixed> field key → the answer
     */
    private function hiddenValues(Form $form, FormDefinition $definition, array $fields): array
    {
        $draft = $this->acceptedValues($definition, $this->host->draft($form)->answers);
        $stored = $this->host->prefill($form);
        $types = Contributions::current()->fieldTypes();
        $answers = [];
        foreach ($fields as $field) {
            $type = $types[$field->blockName] ?? null;
            if ($type === null) {
                continue;
            }
            $value = $draft[$field->key] ?? $stored[$field->key] ?? null;
            if (!is_string($value)) {
                continue;
            }
            $answer = $type->prefill(new FieldTypeInput($value, $field->attributes));
            if ($answer !== null) {
                $answers[$field->key] = $answer;
            }
        }

        return $answers;
    }

    /**
     * The text answers its fields' types find an error in, as typed: what a person had half typed into a
     * text-like control (an e-mail address without its domain) when the autosave kept it. The form opens
     * with it in the control, in error until it is corrected, rather than empty.
     *
     * @return array<string, string> field key → the text as typed
     */
    public function rejectedText(FormDefinition $definition, AnswerSet $answers): array
    {
        $types = Contributions::current()->fieldTypes();
        $rejected = [];
        foreach ($definition->fields as $field) {
            $sent = $answers->answers[$field->key] ?? null;
            $type = $types[$field->blockName] ?? null;
            if (!is_string($sent) || $type === null) {
                continue;
            }
            try {
                $answer = $type->answer(new FieldTypeInput($sent, $field->attributes));
            } catch (InvalidInput) {
                continue;
            }
            if ($answer->error !== null) {
                $rejected[$field->key] = $sent;
            }
        }

        return $rejected;
    }

    /** @return array<string, array{mixed, string}> field key → the answer as sent and the value to store */
    private function checked(FormDefinition $definition, AnswerSet $answers): array
    {
        $types = Contributions::current()->fieldTypes();
        $checked = [];
        foreach ($definition->fields as $field) {
            if (!array_key_exists($field->key, $answers->answers)) {
                continue;
            }
            $type = $types[$field->blockName] ?? null;
            if ($type === null) {
                continue;
            }
            $sent = $answers->answers[$field->key];
            try {
                $stored = FormWalk::storedOf($field, $type, $sent);
            } catch (InvalidInput) {
                continue;
            }
            if ($stored !== null) {
                $checked[$field->key] = [$sent, $stored];
            }
        }

        return $checked;
    }

    /**
     * What the form shows for answers as they stand (`Api\Forms::availability()`).
     *
     * @param array<array-key, mixed> $answers field key → the answer as sent
     * @throws InvalidInput an undeclared key or a value of the wrong JSON type, a page out of range
     * @throws SystemFailure a key the facts do not declare
     */
    public function availability(
        FormDefinition $definition,
        array $answers,
        Facts $facts,
        ?int $page = null
    ): FormAvailability {
        if ($page !== null && !isset($definition->pages[$page])) {
            // a page out of range, or any page of a form without pages.
            $error = new InvalidInput();
            throw $error;
        }
        $result = $this->walk->run($definition, $answers, $facts, Contributions::current());
        $errors = [];
        if ($page !== null && ($result->pages[$page] ?? false) && !$definition->pages[$page]->terminal) {
            foreach ($result->errors as $key => $message) {
                if ($definition->field($key)?->page === $page) {
                    $errors[$key] = $message;
                }
            }
        }

        return new FormAvailability(
            $result->shown,
            $result->held,
            $result->options,
            $definition->triggers,
            $definition->withheldChains(),
            $result->pages,
            $errors
        );
    }
}
