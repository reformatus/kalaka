<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Forms;

use Kalaka\Forms\Engine\FieldMarkup;
use WP_UnitTestCase;

/** AC9: the markup of the core field blocks (D18), with no theme adapter. */
final class FieldBlockRenderTest extends WP_UnitTestCase
{
    /** @param array<string, mixed> $attributes */
    private function render(string $type, array $attributes): string
    {
        return render_block([
            'blockName' => 'kalaka/' . $type . '-field',
            'attrs' => $attributes,
            'innerBlocks' => [],
            'innerHTML' => '',
            'innerContent' => [],
        ]);
    }

    /** @param array<string, mixed> $attributes */
    private function renderGrid(array $attributes): string
    {
        return render_block([
            'blockName' => 'kalaka/choice-grid',
            'attrs' => $attributes,
            'innerBlocks' => [],
            'innerHTML' => '',
            'innerContent' => [],
        ]);
    }

    /** The markup with runs of whitespace as one space and none between tags, to compare structure only. */
    private function squeezed(string $html): string
    {
        $html = trim((string) preg_replace('/\s+/', ' ', $html));

        return str_replace(['> <', ' </'], ['><', '</'], $html);
    }

    private function assertMarkup(string $expected, string $actual): void
    {
        self::assertSame($this->squeezed($expected), $this->squeezed($actual));
    }

    public function testTheBlocksAreRegisteredWithTheirAttributes(): void
    {
        $registry = \WP_Block_Type_Registry::get_instance();

        foreach (['name', 'email', 'phone', 'date', 'text', 'choice', 'consent', 'scale', 'number'] as $type) {
            $block = $registry->get_registered('kalaka/' . $type . '-field');
            self::assertInstanceOf(\WP_Block_Type::class, $block, $type);
            self::assertSame(3, $block->api_version);
            self::assertArrayHasKey('key', $block->attributes);
            self::assertArrayHasKey('label', $block->attributes);
            self::assertArrayHasKey('required', $block->attributes);
            // Every field block may carry the form's own description of it, under its title.
            self::assertSame(['type' => 'string', 'default' => ''], $block->attributes['description'] ?? null, $type);
            self::assertSame('kalaka', $block->category, $type);
            self::assertFalse($block->supports['html'] ?? true, $type);
            self::assertNull($block->ancestor, $type);
            self::assertSame(['kalaka-form-editor-script'], $block->editor_script_handles, $type);
        }
        $name = $registry->get_registered('kalaka/name-field');
        $email = $registry->get_registered('kalaka/email-field');
        self::assertInstanceOf(\WP_Block_Type::class, $name);
        self::assertInstanceOf(\WP_Block_Type::class, $email);
        self::assertArrayHasKey('displayName', $name->attributes);
        self::assertArrayHasKey('contactEmail', $email->attributes);
    }

    /** The opening tag of a field's wrapper, as `get_block_wrapper_attributes()` builds it. */
    private function open(string $type, string $key, string $tag = 'div'): string
    {
        return '<' . $tag . ' class="kalaka-field wp-block-kalaka-' . $type . '-field"'
            . ' data-kalaka-field="' . $key . '">';
    }

    private function error(string $key): string
    {
        return '<span id="kalaka-field-' . $key . '-error" class="kalaka-field__error" hidden></span>';
    }

    private const MARKER = '<span class="kalaka-field__required" aria-hidden="true">*</span>';

    public function testTheBlocksHaveTheirTitles(): void
    {
        $registry = \WP_Block_Type_Registry::get_instance();
        $titles = [
            'name' => 'Név',
            'email' => 'E-mail-cím',
            'phone' => 'Telefonszám',
            'date' => 'Dátum',
            'text' => 'Szöveg',
            'choice' => 'Választás',
            'consent' => 'Hozzájárulás',
            'scale' => 'Skála',
            'number' => 'Szám',
        ];

        foreach ($titles as $type => $title) {
            $block = $registry->get_registered('kalaka/' . $type . '-field');
            self::assertInstanceOf(\WP_Block_Type::class, $block, $type);
            self::assertSame($title, $block->title, $type);
        }
        $categories = array_column(get_block_categories(get_post(self::factory()->post->create())), 'title', 'slug');
        self::assertSame('Kaláka', $categories['kalaka'] ?? null);
    }

    public function testTheTextLikeFieldsRenderALabelledInputAndAnErrorElement(): void
    {
        $hints = ['phone' => ' autocomplete="tel"', 'date' => '', 'text' => ''];
        foreach (['phone' => 'tel', 'date' => 'date', 'text' => 'text'] as $type => $inputType) {
            $this->assertMarkup(
                $this->open($type, 'my_key') . '<label for="kalaka-field-my_key">Címke</label>'
                . '<input type="' . $inputType . '" id="kalaka-field-my_key" name="my_key"' . $hints[$type] . '>'
                . $this->error('my_key') . '</div>',
                $this->render($type, ['key' => 'my_key', 'label' => 'Címke'])
            );
            $this->assertMarkup(
                $this->open($type, 'my_key') . '<label for="kalaka-field-my_key">Címke' . self::MARKER . '</label>'
                . '<input type="' . $inputType . '" id="kalaka-field-my_key" name="my_key"' . $hints[$type]
                . ' required>'
                . $this->error('my_key') . '</div>',
                $this->render($type, ['key' => 'my_key', 'label' => 'Címke', 'required' => true])
            );
        }
    }

    public function testADateCarriesItsAutofillHintOnlyWhenItIsAnAllowedOne(): void
    {
        self::assertStringContainsString(
            '<input type="date" id="kalaka-field-born" name="born" autocomplete="bday">',
            $this->render('date', ['key' => 'born', 'label' => 'Születési dátum', 'autocomplete' => 'bday'])
        );
        foreach (['email', 'off', 'bday" onfocus="x'] as $token) {
            self::assertStringNotContainsString(
                'autocomplete',
                $this->render('date', ['key' => 'born', 'label' => 'Születési dátum', 'autocomplete' => $token]),
                $token
            );
        }
        self::assertStringNotContainsString('autocomplete', $this->render('text', ['key' => 'x', 'label' => 'L']));
    }

    public function testAMultilineTextRendersATextarea(): void
    {
        $this->assertMarkup(
            $this->open('text', 'story') . '<label for="kalaka-field-story">Mesélj' . self::MARKER . '</label>'
            . '<textarea id="kalaka-field-story" name="story" required></textarea>' . $this->error('story') . '</div>',
            $this->render('text', ['key' => 'story', 'label' => 'Mesélj', 'required' => true, 'multiline' => true])
        );
    }

    public function testTheTwoMarkedFieldsRenderRequiredAndTheMarkerWhateverTheirAttribute(): void
    {
        $this->assertMarkup(
            $this->open('email', 'email') . '<label for="kalaka-field-email">E-mail' . self::MARKER . '</label>'
            . '<input type="email" id="kalaka-field-email" name="email" autocomplete="email" required>'
            . $this->error('email') . '</div>',
            $this->render('email', ['key' => 'email', 'label' => 'E-mail', 'contactEmail' => true])
        );
        $this->assertMarkup(
            $this->open('name', 'name') . '<label for="kalaka-field-name">Név' . self::MARKER . '</label>'
            . '<input type="text" id="kalaka-field-name" name="name" autocomplete="name" required>'
            . $this->error('name') . '</div>',
            $this->render('name', ['key' => 'name', 'label' => 'Név', 'displayName' => true])
        );
        $optional = $this->render('email', ['key' => 'email2', 'label' => 'E-mail']);
        self::assertStringNotContainsString('required', $optional);
        self::assertStringNotContainsString('*', $optional);
        self::assertStringContainsString(
            'required',
            $this->render('email', ['key' => 'email2', 'label' => 'E-mail', 'required' => true])
        );
    }

    public function testASingleChoiceRendersARequiredRadioPerOption(): void
    {
        $options = [['value' => 'kicsi', 'label' => 'Kicsi'], ['value' => 'nagy', 'label' => 'Nagy']];

        $this->assertMarkup(
            $this->open('choice', 'size') . '<fieldset><legend>Méret' . self::MARKER . '</legend>'
            . '<label><input type="radio" name="size" value="kicsi" required>'
            . '<span class="kalaka-field__option-text">'
            . '<span class="kalaka-field__option-label">Kicsi</span></span></label>'
            . '<label><input type="radio" name="size" value="nagy" required>'
            . '<span class="kalaka-field__option-text">'
            . '<span class="kalaka-field__option-label">Nagy</span></span></label></fieldset>'
            . $this->error('size') . '</div>',
            $this->render('choice', ['key' => 'size', 'label' => 'Méret', 'required' => true, 'options' => $options])
        );
        self::assertStringNotContainsString(
            'required',
            $this->render('choice', ['key' => 'size', 'label' => 'Méret', 'options' => $options])
        );
    }

    public function testAMultipleChoiceRendersCheckboxesWithNoRequiredButTheMarker(): void
    {
        $options = [['value' => 'a', 'label' => 'A'], ['value' => 'b', 'label' => 'B']];

        $this->assertMarkup(
            $this->open('choice', 'extras') . '<fieldset><legend>Extrák' . self::MARKER . '</legend>'
            . '<label><input type="checkbox" name="extras[]" value="a">'
            . '<span class="kalaka-field__option-text">'
            . '<span class="kalaka-field__option-label">A</span></span></label>'
            . '<label><input type="checkbox" name="extras[]" value="b">'
            . '<span class="kalaka-field__option-text">'
            . '<span class="kalaka-field__option-label">B</span></span></label></fieldset>'
            . $this->error('extras') . '</div>',
            $this->render(
                'choice',
                ['key' => 'extras', 'label' => 'Extrák', 'required' => true, 'multiple' => true, 'options' => $options]
            )
        );
    }

    public function testAConsentRendersOneCheckboxWithTheLabelInsideTheLabelElement(): void
    {
        $this->assertMarkup(
            $this->open('consent', 'gdpr') . '<label>'
            . '<input type="checkbox" name="gdpr" value="1" required> Elfogadom' . self::MARKER . '</label>'
            . $this->error('gdpr') . '</div>',
            $this->render('consent', ['key' => 'gdpr', 'label' => 'Elfogadom', 'required' => true])
        );
        self::assertStringNotContainsString(
            'required',
            $this->render('consent', ['key' => 'gdpr', 'label' => 'Elfogadom'])
        );
    }

    public function testLabelsAndOptionLabelsKeepSafeMarkupAndLoseScripts(): void
    {
        $html = $this->render('text', ['key' => 'x', 'label' => 'Egy <b>félkövér</b><script>alert(1)</script> címke']);

        self::assertStringNotContainsString('<script', $html);
        self::assertStringContainsString('<b>félkövér</b>', $html);

        $choice = $this->render('choice', [
            'key' => 'x',
            'label' => 'L<script>alert(1)</script>',
            'options' => [['value' => 'a', 'label' => 'O<script>alert(2)</script>']],
        ]);
        self::assertStringNotContainsString('<script', $choice);
    }

    public function testKeysAndOptionValuesAreEscapedAsAttributes(): void
    {
        $html = $this->render('choice', [
            'key' => 'k"><i>',
            'label' => 'L',
            'options' => [['value' => 'v"><b>', 'label' => 'O']],
        ]);

        self::assertStringNotContainsString('<i>', $html);
        self::assertStringNotContainsString('<b>', $html);
        self::assertStringContainsString('data-kalaka-field="k&quot;&gt;&lt;i&gt;"', $html);
        self::assertStringContainsString('value="v&quot;&gt;&lt;b&gt;"', $html);
    }

    /**
     * A field's description: under its title, before its control, in an element of its own whose id every
     * control of the field names, with the error element (events-and-forms.md, "Fields").
     */
    public function testAFieldsDescriptionSitsUnderItsTitleAndDescribesItsControl(): void
    {
        $this->assertMarkup(
            $this->open('text', 'story') . '<label for="kalaka-field-story">Mesélj</label>'
            . '<span id="kalaka-field-story-description" class="kalaka-field__description">Két-három mondat.</span>'
            . '<input type="text" id="kalaka-field-story" name="story"'
            . ' aria-describedby="kalaka-field-story-description kalaka-field-story-error">'
            . $this->error('story') . '</div>',
            $this->render('text', ['key' => 'story', 'label' => 'Mesélj', 'description' => 'Két-három mondat.'])
        );
        // Without a description nothing changes: no element, and no `aria-describedby`.
        $plain = $this->render('text', ['key' => 'story', 'label' => 'Mesélj']);
        self::assertStringNotContainsString('description', $plain);
        self::assertStringNotContainsString('aria-describedby', $plain);
    }

    /** Every control the field has names its description: a textarea, a choice's radios, a consent's box. */
    public function testEveryControlOfAFieldNamesItsDescription(): void
    {
        $described = ' aria-describedby="kalaka-field-x-description kalaka-field-x-error"';

        $textarea = $this->render('text', ['key' => 'x', 'label' => 'L', 'multiline' => true, 'description' => 'D']);
        self::assertStringContainsString('<textarea id="kalaka-field-x" name="x"' . $described . '>', $textarea);

        $choice = $this->render('choice', [
            'key' => 'x',
            'label' => 'L',
            'options' => [['value' => 'a', 'label' => 'A']],
            'description' => 'D',
        ]);
        self::assertStringContainsString('value="a"' . $described . '>', $choice);

        $consent = $this->render('consent', ['key' => 'x', 'label' => 'L', 'description' => 'D']);
        self::assertStringContainsString('value="1"' . $described . '>', $consent);

        $scale = $this->render('scale', ['key' => 'x', 'label' => 'L', 'pointLabels' => ['A']]);
        self::assertStringContainsString('value="1">', $scale);
        $scale = $this->render('scale', ['key' => 'x', 'label' => 'L', 'pointLabels' => ['A'], 'description' => 'D']);
        self::assertStringContainsString('value="1"' . $described . '>', $scale);

        $number = $this->render('number', ['key' => 'x', 'label' => 'L', 'description' => 'D']);
        self::assertStringContainsString('<input type="number" id="kalaka-field-x" name="x"' . $described, $number);
        self::assertStringContainsString(
            '<span id="kalaka-field-x-description" class="kalaka-field__description">D</span>',
            $number
        );
    }

    /** A hidden field renders no title and no description either: only the control that carries its value. */
    public function testAHiddenFieldRendersNoDescription(): void
    {
        $html = FieldMarkup::withPrefill(
            ['secret' => 'abc'],
            fn (): string => $this->render('text', [
                'key' => 'secret',
                'label' => 'Rejtett',
                'hidden' => true,
                'description' => 'Ezt ne lásd.',
            ])
        );

        self::assertStringContainsString('<input type="hidden" name="secret" value="abc">', $html);
        self::assertStringNotContainsString('description', $html);
        self::assertStringNotContainsString('Ezt ne lásd.', $html);
    }

    /** A description is inline HTML like a title, and a script in it is stripped. */
    public function testADescriptionKeepsSafeMarkupAndLosesScripts(): void
    {
        $html = $this->render('text', [
            'key' => 'x',
            'label' => 'L',
            'description' => 'Egy <strong>fontos</strong> <a href="/adat">link</a><script>alert(1)</script>',
        ]);

        self::assertStringContainsString(
            'Egy <strong>fontos</strong> <a href="/adat">link</a>',
            $html
        );
        self::assertStringNotContainsString('<script', $html);

        $option = $this->render('choice', [
            'key' => 'x',
            'label' => 'L',
            'options' => [['value' => 'a', 'label' => 'A', 'description' => 'D<script>alert(2)</script>']],
        ]);
        self::assertStringNotContainsString('<script', $option);
    }

    /**
     * A description keeps only inline HTML: a `p` or a `div` would close the theme's wrapper around the field
     * and push its control out of `[data-kalaka-field]`, and Enter in the textarea gives a line break.
     */
    public function testADescriptionLosesBlockElementsAndKeepsALineBreak(): void
    {
        $html = $this->render('text', [
            'key' => 'x',
            'label' => 'L',
            'description' => "<p>Első sor</p>\n<div>Második</div><script>alert(1)</script>",
        ]);

        self::assertStringNotContainsString('<p>', $html);
        self::assertStringNotContainsString('<div>', $html);
        self::assertStringNotContainsString('<script', $html);
        self::assertStringContainsString('Első sor', $html);
        self::assertStringContainsString('Második', $html);
        self::assertStringContainsString('Első sor<br>', $html);

        $option = $this->render('choice', [
            'key' => 'x',
            'label' => 'L',
            'options' => [['value' => 'a', 'label' => 'A', 'description' => '<p>Bővebben</p>']],
        ]);
        self::assertStringNotContainsString('<p>', $option);
        self::assertStringContainsString('Bővebben', $option);
    }

    /** An option's description sits under its label, in its own element, and its control names it. */
    public function testAChoiceOptionsDescriptionSitsUnderItsLabel(): void
    {
        foreach (['multiple' => false, 'multiple' => true] as $attribute => $multiple) {
            $name = $multiple ? 'x[]' : 'x';
            $type = $multiple ? 'checkbox' : 'radio';
            $this->assertMarkup(
                $this->open('choice', 'x') . '<fieldset><legend>L</legend>'
                . '<label><input type="' . $type . '" name="' . $name . '" value="a"'
                . ' aria-labelledby="kalaka-field-x-option-a-label"'
                . ' aria-describedby="kalaka-field-x-option-a-description kalaka-field-x-error">'
                . '<span class="kalaka-field__option-text">'
                . '<span id="kalaka-field-x-option-a-label" class="kalaka-field__option-label">A</span>'
                . '<span id="kalaka-field-x-option-a-description"'
                . ' class="kalaka-field__option-description">Részletek</span>'
                . '</span></label>'
                . '<label><input type="' . $type . '" name="' . $name . '" value="b">'
                . '<span class="kalaka-field__option-text">'
                . '<span class="kalaka-field__option-label">B</span></span></label></fieldset>'
                . $this->error('x') . '</div>',
                $this->render('choice', [
                    'key' => 'x',
                    'label' => 'L',
                    'multiple' => $multiple,
                    'options' => [
                        ['value' => 'a', 'label' => 'A', 'description' => 'Részletek'],
                        ['value' => 'b', 'label' => 'B'],
                    ],
                ])
            );
        }
    }

    /**
     * An option's accessible name stays its label: the description inside the label is named by
     * `aria-describedby`, and the label text by `aria-labelledby`.
     */
    public function testAnOptionWithADescriptionIsNamedByItsLabelTextAlone(): void
    {
        $html = $this->render('choice', [
            'key' => 'x',
            'label' => 'L',
            'options' => [
                ['value' => 'a', 'label' => 'Első', 'description' => 'Részletek'],
                ['value' => 'b', 'label' => 'Második'],
            ],
        ]);

        self::assertStringContainsString(
            'value="a" aria-labelledby="kalaka-field-x-option-a-label"'
            . ' aria-describedby="kalaka-field-x-option-a-description kalaka-field-x-error"',
            $html
        );
        self::assertStringContainsString(
            '<span id="kalaka-field-x-option-a-label" class="kalaka-field__option-label">Első</span>',
            $html
        );
        // Without a description the label text needs no id and the control names it implicitly.
        self::assertStringNotContainsString('kalaka-field-x-option-b-label', $html);
        self::assertStringNotContainsString('aria-labelledby="kalaka-field-x-option-b-label"', $html);
    }

    /** A choice grid's description is under its legend and its options' under their labels, row by row. */
    public function testAChoiceGridRendersItsDescriptionAndItsOptions(): void
    {
        $html = $this->renderGrid([
            'label' => 'Részvétel',
            'description' => 'Jelöld, mely napokon jössz.',
            'options' => [
                ['value' => 'yes', 'label' => 'Ott leszek', 'description' => 'Egész nap'],
                ['value' => 'no', 'label' => 'Nem megyek'],
            ],
            'rows' => [['key' => 'friday', 'label' => 'Péntek']],
        ]);

        self::assertStringContainsString(
            '<span id="kalaka-field-friday-description" class="kalaka-field__description">'
            . 'Jelöld, mely napokon jössz.</span>',
            $html
        );
        self::assertStringContainsString(
            'value="yes" aria-describedby="kalaka-field-friday-description'
            . ' kalaka-field-friday-option-yes-description kalaka-field-friday-error"',
            $html
        );
        self::assertStringContainsString(
            '<span id="kalaka-field-friday-option-yes-description" class="kalaka-field__option-description">'
            . 'Egész nap</span>',
            $html
        );
        self::assertStringContainsString('<span class="kalaka-field__option-label">Ott leszek</span>', $html);
        // The option without a description names only the grid's.
        self::assertStringContainsString(
            'value="no" aria-describedby="kalaka-field-friday-description kalaka-field-friday-error"',
            $html
        );
    }

    /**
     * A grid's own ids hang on its first row that has a key: an empty row left behind does not switch the
     * descriptions off, and each option's description shows once, in its column header.
     */
    public function testAChoiceGridWithSeveralRowsRendersEachOptionDescriptionOnce(): void
    {
        $html = $this->renderGrid([
            'label' => 'Részvétel',
            'description' => 'Jelöld, mely napokon jössz.',
            'options' => [
                ['value' => 'yes', 'label' => 'Ott leszek', 'description' => 'Egész nap'],
                ['value' => 'no', 'label' => 'Nem megyek'],
            ],
            'rows' => [
                ['key' => '', 'label' => ''],
                ['key' => 'friday', 'label' => 'Péntek'],
                ['key' => 'saturday', 'label' => 'Szombat'],
            ],
        ]);
        $squeezed = $this->squeezed($html);

        self::assertStringContainsString(
            '<th scope="col"><span class="kalaka-field__option-label">Ott leszek</span>'
            . '<span id="kalaka-field-friday-option-yes-description"'
            . ' class="kalaka-field__option-description">Egész nap</span></th>',
            $squeezed
        );
        self::assertSame(1, substr_count($html, 'id="kalaka-field-friday-option-yes-description"'));
        self::assertStringNotContainsString('kalaka-field-saturday-option-yes-description', $html);

        // Both rows name the one description in the header and their own error element.
        self::assertStringContainsString(
            'value="yes" aria-describedby="kalaka-field-friday-description'
            . ' kalaka-field-friday-option-yes-description kalaka-field-friday-error"',
            $html
        );
        self::assertStringContainsString(
            'value="yes" aria-describedby="kalaka-field-friday-description'
            . ' kalaka-field-friday-option-yes-description kalaka-field-saturday-error"',
            $html
        );

        // The phone-only copy keeps the label and the description, with no id.
        self::assertSame(
            3,
            substr_count(
                $html,
                '<span class="kalaka-field__option-description" aria-hidden="true">Egész nap</span>'
            )
        );

        // No id appears twice.
        preg_match_all('/ id="([^"]+)"/', $html, $ids);
        self::assertSame(array_values(array_unique($ids[1])), $ids[1]);
    }

    public function testTheMarkupHasNoStylesScriptsOrClassesBeyondOursAndTheBlocksOwn(): void
    {
        $options = [['value' => 'a', 'label' => 'A', 'description' => 'Bővebben']];

        foreach (
            [
                'name' => $this->render('name', [
                    'key' => 'k', 'label' => 'L', 'required' => true, 'description' => 'Bővebben',
                ]),
                'choice' => $this->render('choice', ['key' => 'k', 'label' => 'L', 'options' => $options]),
                'consent' => $this->render('consent', ['key' => 'k', 'label' => 'L']),
                'scale' => $this->render('scale', ['key' => 'k', 'label' => 'L', 'pointLabels' => ['A']]),
                'text' => $this->render('text', ['key' => 'k', 'label' => 'L', 'multiline' => true]),
            ] as $type => $html
        ) {
            preg_match_all('/class="([^"]*)"/', $html, $classes);
            $names = array_unique(explode(' ', implode(' ', $classes[1])));
            self::assertSame(
                [],
                array_diff(
                    $names,
                    [
                        'kalaka-field',
                        'wp-block-kalaka-' . $type . '-field',
                        'kalaka-field__required',
                        'kalaka-field__error',
                        'kalaka-field__description',
                        'kalaka-field__option-label',
                        'kalaka-field__option-description',
                        'kalaka-field__option-text',
                    ]
                ),
                $html
            );
            self::assertStringNotContainsString('style', $html);
            self::assertStringNotContainsString('<script', $html);
        }
    }
}
