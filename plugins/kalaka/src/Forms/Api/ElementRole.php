<?php

declare(strict_types=1);

namespace Kalaka\Forms\Api;

/**
 * The element roles of participant-side markup that a theme adapter can add classes to
 * (modules-and-extensions.md, "The extension surface"). A closed list; core names a role and applies
 * the adapter's classes to the element that plays it.
 */
enum ElementRole: string
{
    /** The form's own wrapper, around all its fields (rendered by the form block and the form page). */
    case Form = 'form';
    /** The wrapper of one field (`div`, or `p` when the adapter chooses it for a single-control field). */
    case Field = 'field';
    /**
     * The wrapper of a field whose controls are the browser's own radio buttons or checkboxes (a choice, a
     * consent, a scale, a ranking), when the theme styles a `field` wrapper in a way that hides them. An adapter
     * that names it gives those wrappers its classes instead of `field`'s (an empty list included); one that
     * does not leaves them with `field`'s. [UNAPPROVED N1320]
     */
    case ChoiceField = 'choice_field';
    /** A field's title: the `label` of a single control, the `legend` of a choice, the `label` of a consent. */
    case Label = 'label';
    /** A field's description, directly under its title and before its control (the `description` attribute). */
    case FieldDescription = 'field_description';
    /** A text-like control: `input` (text, email, tel, date) or `textarea`. */
    case TextControl = 'text_control';
    /** The `fieldset` of a choice. */
    case ChoiceGroup = 'choice_group';
    /** The `label` around one option of a choice. */
    case Option = 'option';
    /** The label text of one option, in an element of its own inside the option's `label`. */
    case OptionLabelText = 'option_label';
    /** A radio button or checkbox: an option of a choice, or the consent's checkbox. */
    case ChoiceControl = 'choice_control';
    /** An option's description, under its label text, in an element of its own. */
    case OptionDescription = 'option_description';
    /** The required marker after a required field's title. */
    case RequiredMarker = 'required_marker';
    /** The element that holds a field's error message. */
    case ErrorMessage = 'error_message';
    /** The form's submit button (rendered by the form front end). */
    case SubmitButton = 'submit_button';
    /** The `body` of a page core renders itself (the card return page); beside the frame. [UNAPPROVED N826] */
    case PageBody = 'page_body';
}
