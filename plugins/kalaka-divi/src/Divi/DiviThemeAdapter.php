<?php

declare(strict_types=1);

namespace Kalaka\Divi;

use Kalaka\Forms\Api\ContentFrame;
use Kalaka\Forms\Api\FieldWrapper;
use Kalaka\Forms\Api\ThemeAdaptation;
use Kalaka\Forms\Api\ThemeAdapter;
use Kalaka\Forms\Api\ThemeAdapterInput;

/**
 * Divi's contact-form look on Kaláka's form markup, under Divi 4 and Divi 5 (modules-and-extensions.md,
 * "Extensions in view"): Divi's contact-form classes, `p` wrappers, which Divi 4's input rules
 * (`.et_pb_contact p input`) need, and Divi's form red, and, for the card return page core renders itself, the
 * classic page frame with Divi's full-width body class. Labels stay visible (Divi's own label class hides them)
 * and radio buttons and checkboxes stay the browser's own. Under Divi 4 a choice and a consent sit in a `div`,
 * where Divi's rules that hide them for its drawn ones do not reach; Divi 5 hides them inside any
 * `.et_pb_contact_field`, so under Divi 5 those wrappers do not get that class (the role `choice_field`).
 *
 * Both Divi versions name their template `Divi`; the version switch is the theme's `Version` header.
 */
final class DiviThemeAdapter implements ThemeAdapter
{
    /** The template (parent theme directory) of Divi, also under a child theme. */
    public const TEMPLATE = 'Divi';

    /** The red of Divi's contact-form errors (`red` in its stylesheet). */
    public const ERROR_COLOUR = '#ff0000';

    /** @var \Closure(string): string the installed version of a theme, by its directory */
    private readonly \Closure $version;

    /** @param (\Closure(string): string)|null $version the theme's version; WordPress's theme header by default */
    public function __construct(?\Closure $version = null)
    {
        $this->version = $version ?? static fn (string $template): string
            => (string) wp_get_theme($template)->get('Version');
    }

    public function adapt(ThemeAdapterInput $input): ?ThemeAdaptation
    {
        if (!$this->applies($input->template)) {
            return null;
        }

        return new ThemeAdaptation(
            [
                // Divi's field rules sit under `.et_pb_contact`, and `.et_pb_contact_form` sets the gutter that
                // the fields' padding fills. Not `et_pb_contact_form_container`: Divi's script sends forms
                // inside it itself.
                'form' => ['et_pb_contact', 'et_pb_contact_form'],
                'field' => ['et_pb_contact_field'],
                // `et_pb_contact_message` gives a textarea Divi's height; it matches only a textarea.
                'text_control' => ['input', 'et_pb_contact_message'],
                'submit_button' => ['et_pb_contact_submit', 'et_pb_button'],
                // Divi's contact form has no help or description element of its own: a field's or an option's
                // description takes Divi's field text look from the wrapper, as the labels do, so the adapter
                // names the roles with no class of its own, in both majors.
                'field_description' => [],
                'option_label' => [],
                'option_description' => [],
                // The card return page (core's own markup) is a full-width Divi page: `page.php`'s frame under
                // `et_full_width_page`, not the sidebar layout. [UNAPPROVED N820]
                'page_body' => ['et_full_width_page'],
            ] + ($this->isDivi5($input->template) ? [
                // Divi 5 hides every radio button and checkbox inside `.et_pb_contact_field`, where Divi 4
                // hid them only inside a `p`: the wrappers of a choice, a consent and a scale do not carry
                // it, so the controls stay the browser's own. [UNAPPROVED N1320]
                'choice_field' => [],
            ] : []),
            FieldWrapper::P,
            self::ERROR_COLOUR,
            ContentFrame::Page,
            ['et_left_sidebar', 'et_right_sidebar']
        );
    }

    /**
     * Whether the template is Divi 4 or Divi 5 (the theme's `Version` header); an unknown version or another
     * major does not apply, so a future major waits for its own check.
     */
    public function applies(string $template): bool
    {
        return $this->major($template) !== null;
    }

    /** Whether the template is Divi 5. */
    public function isDivi5(string $template): bool
    {
        return $this->major($template) === 5;
    }

    /** The Divi major the template runs, 4 or 5; null for another theme, an unknown version or another major. */
    private function major(string $template): ?int
    {
        if ($template !== self::TEMPLATE) {
            return null;
        }
        // The version's first number: a pre-release such as `6.0.0-beta.1` is still major 6.
        $major = (int) preg_replace('/\D.*\z/s', '', ($this->version)($template));

        return in_array($major, [4, 5], true) ? $major : null;
    }
}
