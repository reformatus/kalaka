<?php

declare(strict_types=1);

namespace Kalaka\Tests\Integration\Divi;

use Kalaka\Divi\DiviThemeAdapter;
use Kalaka\Divi\Module;
use Kalaka\Forms\Api\ContentFrame;
use Kalaka\Forms\Api\ElementRole;
use Kalaka\Forms\Api\FieldWrapper;
use Kalaka\Forms\Api\ThemeAdapterInput;
use WP_UnitTestCase;

/** The Divi adapter: it applies to Divi 4 and Divi 5 (also under a child theme), with Divi's contact-form look. */
final class DiviThemeAdapterTest extends WP_UnitTestCase
{
    /** An adapter that sees the given Divi version. */
    private static function divi(string $version): DiviThemeAdapter
    {
        return new DiviThemeAdapter(static fn (string $template): string => $version);
    }

    public function testItAppliesOnlyToDivi(): void
    {
        self::assertNull(self::divi('4.27.4')->adapt(new ThemeAdapterInput('twentytwentyfive', 'twentytwentyfive')));
        self::assertNotNull(self::divi('4.27.4')->adapt(new ThemeAdapterInput('Divi', 'Divi')));
        self::assertNotNull(self::divi('4.27.4')->adapt(new ThemeAdapterInput('divi-child', 'Divi')));
    }

    public function testDivi5AppliesAndAnUnknownVersionGetsNoAdaptation(): void
    {
        $input = new ThemeAdapterInput('Divi', 'Divi');

        self::assertNotNull(self::divi('5.19.1')->adapt($input));
        self::assertNotNull(self::divi('5.0.0-public-beta.1')->adapt($input));
        self::assertNull(self::divi('')->adapt($input));
        self::assertTrue(self::divi('4.0')->applies('Divi'));
        self::assertTrue(self::divi('5.1')->applies('Divi'));
        self::assertFalse(self::divi('')->applies('Divi'));
        // Only the majors this adapter knows: Divi 3 and a future Divi 6 get no adaptation.
        self::assertFalse(self::divi('3.29.3')->applies('Divi'));
        self::assertFalse(self::divi('6.0.0')->applies('Divi'));
        self::assertNull(self::divi('6.0.0')->adapt(new ThemeAdapterInput('Divi', 'Divi')));
        self::assertFalse(self::divi('6.0.0')->isDivi5('Divi'));
        self::assertFalse(self::divi('3.29.3')->isDivi5('Divi'));
        self::assertFalse(self::divi('6.0.0-beta.1')->applies('Divi'));
        self::assertFalse(self::divi('5.1')->applies('twentytwentyfive'));
    }

    public function testTheMajorIsTheVersionsFirstNumber(): void
    {
        self::assertFalse(self::divi('4.27.9')->isDivi5('Divi'));
        self::assertFalse(self::divi('')->isDivi5('Divi'));
        self::assertTrue(self::divi('5.19.1')->isDivi5('Divi'));
        self::assertTrue(self::divi('5.0.0-public-beta.1')->isDivi5('Divi'));
        self::assertFalse(self::divi('5.19.1')->isDivi5('twentytwentyfive'));
    }

    public function testDivi4NamesNoChoiceFieldRoleAndDivi5NamesItWithoutDivisFieldClass(): void
    {
        $input = new ThemeAdapterInput('Divi', 'Divi');
        $divi4 = self::divi('4.27.9')->adapt($input);
        $divi5 = self::divi('5.19.1')->adapt($input);

        self::assertNotNull($divi4);
        self::assertNotNull($divi5);
        // Divi 4: unchanged, the choice wrappers keep the `field` classes.
        self::assertFalse($divi4->names(ElementRole::ChoiceField));
        self::assertSame([], $divi4->classes(ElementRole::ChoiceField));
        // Divi 5 hides radio buttons and checkboxes inside `.et_pb_contact_field`: the wrapper does not carry it.
        self::assertTrue($divi5->names(ElementRole::ChoiceField));
        self::assertNotContains('et_pb_contact_field', $divi5->classes(ElementRole::ChoiceField));
        self::assertSame(['et_pb_contact_field'], $divi5->classes(ElementRole::Field));
        // The rest is the same under both majors.
        foreach (['form', 'field', 'text_control', 'submit_button', 'page_body'] as $role) {
            self::assertSame(
                $divi4->classes(ElementRole::from($role)),
                $divi5->classes(ElementRole::from($role)),
                $role
            );
        }
        self::assertSame($divi4->wrapper, $divi5->wrapper);
        self::assertSame($divi4->errorColour, $divi5->errorColour);
        self::assertSame($divi4->frame, $divi5->frame);
        self::assertSame($divi4->pageBodyOff(), $divi5->pageBodyOff());
    }

    /** Divi has no help or description element: the description roles are named with no classes, both majors. */
    public function testTheDescriptionRolesAreNamedWithNoClassesUnderBothMajors(): void
    {
        $input = new ThemeAdapterInput('Divi', 'Divi');
        $roles = [ElementRole::FieldDescription, ElementRole::OptionLabelText, ElementRole::OptionDescription];

        foreach (['4.27.9', '5.19.1'] as $version) {
            $adaptation = self::divi($version)->adapt($input);
            self::assertNotNull($adaptation);
            foreach ($roles as $role) {
                self::assertTrue($adaptation->names($role), $version . ' ' . $role->value);
                self::assertSame([], $adaptation->classes($role), $version . ' ' . $role->value);
            }
        }
    }

    public function testTheVersionIsTheInstalledThemesByDefault(): void
    {
        $adapter = new DiviThemeAdapter();

        // The default reads WordPress's theme header: no theme by that directory, no version, no application
        // (a wp-env with Divi mapped in has one; the theme's directory here is not `Divi`).
        self::assertFalse($adapter->applies('twentytwentyfive'));
        self::assertSame(
            wp_get_theme('Divi')->exists() && (string) wp_get_theme('Divi')->get('Version') !== '',
            $adapter->applies('Divi')
        );
    }

    public function testDivisContactFormClassesThePWrapperAndDivisRed(): void
    {
        $adaptation = self::divi('4.27.4')->adapt(new ThemeAdapterInput('Divi', 'Divi'));

        self::assertNotNull($adaptation);
        self::assertSame(['et_pb_contact', 'et_pb_contact_form'], $adaptation->classes(ElementRole::Form));
        self::assertSame(['et_pb_contact_field'], $adaptation->classes(ElementRole::Field));
        self::assertSame(['input', 'et_pb_contact_message'], $adaptation->classes(ElementRole::TextControl));
        self::assertSame(['et_pb_contact_submit', 'et_pb_button'], $adaptation->classes(ElementRole::SubmitButton));
        // Visible labels and the browser's own radio buttons and checkboxes: no Divi class on them.
        self::assertSame([], $adaptation->classes(ElementRole::Label));
        self::assertSame([], $adaptation->classes(ElementRole::ChoiceControl));
        self::assertSame(FieldWrapper::P, $adaptation->wrapper);
        self::assertSame('#ff0000', $adaptation->errorColour);
    }

    public function testAFormInTheContentIsTheBlockOrTheShortcode(): void
    {
        self::assertTrue(Module::holdsForm('<!-- wp:kalaka/form {"formId":8} /-->'));
        self::assertTrue(
            Module::holdsForm('[et_pb_section][et_pb_text][kalaka_form id="8"][/et_pb_text][/et_pb_section]')
        );
        self::assertFalse(Module::holdsForm('<!-- wp:paragraph --><p>kalaka_form</p><!-- /wp:paragraph -->'));
    }

    public function testDivisFormStylesAreAskedForOnlyWhereAFormIsAndOnlyUnderTheirOwnMajor(): void
    {
        $form = '[kalaka_form id="8"]';

        self::assertSame([], (new Module(self::divi('5.19.1')))->requiredAssets([], $form), 'not Divi');

        $template = static fn (): string => 'Divi';
        add_filter('template', $template);
        try {
            // An unknown version (no version header): neither Divi 4 nor Divi 5.
            $unknown = new Module(self::divi(''));
            self::assertSame([], $unknown->requiredAssets([], $form), 'no Divi 4');

            $divi4 = new Module(self::divi('4.27.4'));
            self::assertSame(['et_pb_contact_form'], $divi4->requiredAssets([], $form));
            self::assertSame(['et_pb_contact_form'], $divi4->requiredAssets(['et_pb_contact_form'], $form));
            self::assertSame([], $divi4->requiredAssets([], 'no form here'));
            // The status block's card payment button wears the form's button class.
            self::assertSame(['et_pb_contact_form'], $divi4->requiredAssets([], '[kalaka_status]'));
            self::assertSame(['et_pb_contact_form'], $divi4->requiredAssets([], '<!-- wp:kalaka/status /-->'));
            self::assertSame([], (new Module(self::divi('5.0.0')))->requiredAssets([], $form), 'Divi 5, Divi 4 filter');

            $divi5 = new Module(self::divi('5.19.1'));
            self::assertSame(['divi/contact-form'], $divi5->requiredAssetsDivi5([], $form));
            self::assertSame(['divi/contact-form'], $divi5->requiredAssetsDivi5(['divi/contact-form'], $form));
            self::assertSame(['divi/text', 'divi/contact-form'], $divi5->aboveTheFoldAssetsDivi5(['divi/text'], $form));
            self::assertSame([], $divi5->requiredAssetsDivi5([], 'no form here'));
            self::assertSame(['divi/contact-form'], $divi5->requiredAssetsDivi5([], '<!-- wp:kalaka/status /-->'));
            self::assertSame([], $divi5->aboveTheFoldAssets([], $form), 'Divi 4 filter under Divi 5');
            self::assertSame([], $divi4->requiredAssetsDivi5([], $form), 'Divi 5 filter under Divi 4');
            self::assertSame([], $unknown->requiredAssetsDivi5([], $form), 'Divi 5 filter, unknown version');
        } finally {
            remove_filter('template', $template);
        }
    }

    public function testBothSetsOfFiltersAreHooked(): void
    {
        $module = new Module();
        $module->boot();

        self::assertNotFalse(has_filter('et_required_module_assets', [$module, 'requiredAssets']));
        self::assertSame(11, has_filter('et_dynamic_assets_modules_atf', [$module, 'aboveTheFoldAssets']));
        self::assertNotFalse(has_filter(
            'divi_frontend_assets_dynamic_assets_required_module_assets',
            [$module, 'requiredAssetsDivi5']
        ));
        self::assertSame(11, has_filter(
            'divi_frontend_assets_dynamic_assets_modules_atf',
            [$module, 'aboveTheFoldAssetsDivi5']
        ));
    }

    public function testUnderDivi5APageWithAFormGetsTheChoiceWrappersSpacingNotDivi4s(): void
    {
        $post = self::factory()->post->create(['post_content' => '[kalaka_form id="8"]']);
        $this->go_to((string) get_permalink($post));
        $GLOBALS['wp_styles'] = null;
        $template = static fn (): string => 'Divi';
        add_filter('template', $template);
        try {
            (new Module(self::divi('5.19.1')))->enqueue();
        } finally {
            remove_filter('template', $template);
        }

        $css = implode('', (array) wp_styles()->get_data('kalaka-divi', 'after'));
        self::assertStringContainsString(
            '.et_pb_contact_form div.kalaka-field:not(.et_pb_contact_field){padding:0;margin-bottom:22px}',
            $css
        );
        self::assertStringNotContainsString('div.kalaka-field.et_pb_contact_field{', $css);
        self::assertStringContainsString(Module::IPHONE_CONTROLS, $css);
    }

    public function testUnderDivi4APageWithAFormGetsTheBrowsersOwnCheckboxesAndRadiosBackOnAnIphone(): void
    {
        $post = self::factory()->post->create(['post_content' => '[kalaka_form id="8"]']);
        $this->go_to((string) get_permalink($post));
        // A fresh style queue: the tests share WordPress's global one.
        $GLOBALS['wp_styles'] = null;
        $template = static fn (): string => 'Divi';
        add_filter('template', $template);
        try {
            (new Module(self::divi('4.27.4')))->enqueue();
        } finally {
            remove_filter('template', $template);
        }

        self::assertTrue(wp_style_is('kalaka-divi', 'enqueued'));
        $css = implode('', (array) wp_styles()->get_data('kalaka-divi', 'after'));
        self::assertStringContainsString('div.kalaka-field.et_pb_contact_field{padding:0 0 0 3%', $css);
        self::assertStringNotContainsString(':not(.et_pb_contact_field)', $css);
        self::assertStringContainsString(Module::IPHONE_CONTROLS, $css);
        self::assertStringContainsString('.et_pb_contact_form .kalaka-number__affix', $css);
        self::assertStringContainsString('--kalaka-number-affix-colour', $css);
        // The padding is scoped to the modifier classes: a number without an affix keeps Divi's own padding.
        self::assertStringContainsString(
            '.et_pb_contact_form .kalaka-number.kalaka-number--prefix input'
                . '{padding-left:var(--kalaka-number-prefix-room,0)}',
            $css
        );
        self::assertStringContainsString(
            '.et_pb_contact_form .kalaka-number.kalaka-number--suffix input'
                . '{padding-right:var(--kalaka-number-suffix-room,0)}',
            $css
        );
        self::assertStringNotContainsString('.kalaka-number input{', $css);
        // Scoped to Kaláka's fields inside the form Divi styles, and only to checkboxes and radio buttons;
        // the ranking's +/× toggle, a checkbox Kaláka draws itself, is left out.
        self::assertSame(
            '.iphone .et_pb_contact_form .kalaka-field input[type=checkbox]:not([data-kalaka-toggle]),'
                . '.iphone .et_pb_contact_form .kalaka-field input[type=radio]'
                . '{-webkit-appearance:auto;appearance:auto}',
            Module::IPHONE_CONTROLS
        );
    }

    public function testUnderDivi4ThePageMapsCoresNeutralBaseOntoDivisFormLook(): void
    {
        $post = self::factory()->post->create(['post_content' => '[kalaka_form id="8"]']);
        $this->go_to((string) get_permalink($post));
        // A fresh style queue: the tests share WordPress's global one.
        $GLOBALS['wp_styles'] = null;
        $template = static fn (): string => 'Divi';
        add_filter('template', $template);
        try {
            (new Module(self::divi('4.27.4')))->enqueue();
        } finally {
            remove_filter('template', $template);
        }
        $css = implode('', (array) wp_styles()->get_data('kalaka-divi', 'after'));

        // The properties, set on Divi's contact form: Divi's input greys, no border or radius, the filled +/×.
        self::assertStringContainsString(
            '.et_pb_contact_form{--kalaka-control-background:#eee;--kalaka-control-color:#666;'
                . '--kalaka-control-hover-background:#ddd;--kalaka-border-color:transparent;--kalaka-radius:0;'
                . '--kalaka-button-background:#eee;--kalaka-button-color:#666;--kalaka-button-hover-background:#ddd;'
                . '--kalaka-number-affix-colour:#b3b3b3}',
            $css
        );
        // Every property it sets or reads is one core's base documents (Blocks/form/view.css): no misspelt name.
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file
        $base = (string) file_get_contents(dirname(__DIR__, 3) . '/kalaka/src/Forms/Blocks/form/view.css');
        preg_match_all('/--kalaka-[a-z-]+/', $css, $used);
        self::assertCount(11, array_unique($used[0]));
        foreach (array_unique($used[0]) as $property) {
            self::assertStringContainsString('`' . $property . '`', $base, $property);
        }
        // What the properties cannot reach: the ranking's outlined ↑/↓, and the dragged row's lift.
        self::assertStringContainsString(
            '.et_pb_contact_form [data-kalaka-ranking] [data-kalaka-controls]>button'
                . '{background:transparent;color:var(--kalaka-control-color);border:2px solid #eee;'
                . 'border-radius:var(--kalaka-radius)}',
            $css
        );
        self::assertStringContainsString(
            '.et_pb_contact_form [data-kalaka-ranking] [data-kalaka-dragging] [data-kalaka-row]'
                . '{background:#fff;box-shadow:0 2px 8px rgba(0,0,0,.15)}',
            $css
        );
    }

    public function testAMoneyTableInTheContentIsTheStatusBlockOrTheShortcode(): void
    {
        self::assertTrue(Module::holdsMoneyTable('<!-- wp:kalaka/status /-->'));
        self::assertTrue(Module::holdsMoneyTable('[et_pb_section][et_pb_text][kalaka_status][/et_pb_text]'));
        self::assertFalse(Module::holdsMoneyTable('<!-- wp:kalaka/transfer /-->[kalaka_transfer]'));
        self::assertFalse(Module::holdsMoneyTable('<!-- wp:paragraph --><p>kalaka_status</p><!-- /wp:paragraph -->'));
    }

    /** The adapter's CSS of a page with the given content, under Divi 4 ('' when none is enqueued). */
    private function divi4Css(string $content): string
    {
        $post = self::factory()->post->create(['post_content' => $content]);
        $this->go_to((string) get_permalink($post));
        // A fresh style queue: the tests share WordPress's global one.
        $GLOBALS['wp_styles'] = null;
        $template = static fn (): string => 'Divi';
        add_filter('template', $template);
        try {
            (new Module(self::divi('4.27.4')))->enqueue();
        } finally {
            remove_filter('template', $template);
        }

        return wp_style_is('kalaka-divi', 'enqueued')
            ? implode('', (array) wp_styles()->get_data('kalaka-divi', 'after'))
            : '';
    }

    public function testTheAboveTheFoldFilterNamesDivisFormStylesOnlyOnAFormOrStatusPageUnderDivi4(): void
    {
        $module = new Module(self::divi(''));
        $module->boot();
        // After Divi's own callback (priority 10), which replaces the list.
        self::assertSame(11, has_filter('et_dynamic_assets_modules_atf', [$module, 'aboveTheFoldAssets']));

        self::assertSame([], $module->aboveTheFoldAssets([], '[kalaka_form id="8"]'), 'not Divi');

        $template = static fn (): string => 'Divi';
        add_filter('template', $template);
        try {
            self::assertSame([], $module->aboveTheFoldAssets([], '[kalaka_form id="8"]'), 'no Divi 4');

            $divi4 = new Module(self::divi('4.27.4'));
            self::assertSame(['et_pb_contact_form'], $divi4->aboveTheFoldAssets([], '[kalaka_form id="8"]'));
            self::assertSame(['et_pb_contact_form'], $divi4->aboveTheFoldAssets([], '<!-- wp:kalaka/status /-->'));
            self::assertSame(
                ['et_pb_text', 'et_pb_contact_form'],
                $divi4->aboveTheFoldAssets(['et_pb_text'], '[kalaka_status]')
            );
            self::assertSame(
                ['et_pb_contact_form'],
                $divi4->aboveTheFoldAssets(['et_pb_contact_form'], '[kalaka_form]')
            );
            self::assertSame(['et_pb_text'], $divi4->aboveTheFoldAssets(['et_pb_text'], 'no form here'));
            self::assertSame('x', $divi4->aboveTheFoldAssets('x', '[kalaka_form]'), 'array only');
            $divi5 = new Module(self::divi('5.0.0'));
            self::assertSame([], $divi5->aboveTheFoldAssets([], '[kalaka_form id="8"]'), 'Divi 5');
        } finally {
            remove_filter('template', $template);
        }
    }

    public function testTheButtonIconKeepsDivisGlyphWithAnEmptyTextAlternativeForKalakasButtonsOnly(): void
    {
        self::assertSame(
            '.et_pb_contact_form[data-wp-interactive="kalaka/form"] .et_pb_button:after,'
                . '.kalaka-pay-card .et_pb_button:after{content:"\35";content:"\35" / ""}',
            Module::BUTTON_ICON
        );
        self::assertStringContainsString(Module::BUTTON_ICON, $this->divi4Css('[kalaka_form id="8"]'));
        self::assertStringContainsString(Module::BUTTON_ICON, $this->divi4Css('<!-- wp:kalaka/status /-->'));
        // The focus ring Divi's `:focus { outline: 0 }` takes away, and the card and withdraw buttons without
        // the submit's margin, at one left edge (Q9).
        self::assertSame(
            '.et_pb_contact_form[data-wp-interactive="kalaka/form"] .et_pb_button:focus-visible,'
                . '.kalaka-pay-card .et_pb_button:focus-visible{outline:2px solid #333;outline-offset:2px}'
                . '.kalaka-pay-card .et_pb_button,.kalaka-withdraw .et_pb_button{margin-left:0}',
            Module::BUTTONS
        );
        self::assertStringContainsString(Module::BUTTONS, $this->divi4Css('[kalaka_form id="8"]'));
        self::assertStringContainsString(Module::BUTTONS, $this->divi4Css('<!-- wp:kalaka/status /-->'));
    }

    public function testUnderDivi4AStatusPageGetsTheMoneyTablesRowLineAndNothingOfTheForm(): void
    {
        $css = $this->divi4Css('<!-- wp:kalaka/status /-->');

        // Divi's `#eee` line of a `td`, on the row header too; not on the rows core separates itself.
        self::assertSame(Module::MONEY_TABLE . Module::BUTTON_ICON . Module::BUTTONS, $css);
        self::assertStringContainsString(
            '.kalaka-status table.kalaka-money tr:not(.kalaka-rule)>th{border-top:1px solid #eee}',
            $css
        );
    }

    public function testAFormPageGetsNoMoneyTableRule(): void
    {
        self::assertStringNotContainsString('kalaka-money', $this->divi4Css('[kalaka_form id="8"]'));
        self::assertStringContainsString('et_pb_contact_form', $this->divi4Css('[kalaka_form id="8"]'));
    }

    public function testAPageWithoutAFormGetsNoStylesheet(): void
    {
        $post = self::factory()->post->create(['post_content' => 'Nincs itt űrlap.']);
        $this->go_to((string) get_permalink($post));
        // A fresh style queue: the tests share WordPress's global one.
        $GLOBALS['wp_styles'] = null;
        $template = static fn (): string => 'Divi';
        add_filter('template', $template);
        try {
            (new Module(self::divi('4.27.4')))->enqueue();
        } finally {
            remove_filter('template', $template);
        }

        self::assertFalse(wp_style_is('kalaka-divi', 'enqueued'));
    }

    public function testTheCardReturnPageGetsDivisPageFrameAndFullWidthBodyFromTheClosedLists(): void
    {
        $adaptation = self::divi('4.27.4')->adapt(new ThemeAdapterInput('Divi', 'Divi'));

        self::assertNotNull($adaptation);
        self::assertSame(ContentFrame::Page, $adaptation->frame);
        self::assertSame(['et_full_width_page'], $adaptation->classes(ElementRole::PageBody));
        self::assertSame(['et_left_sidebar', 'et_right_sidebar'], $adaptation->pageBodyOff());
    }
}
