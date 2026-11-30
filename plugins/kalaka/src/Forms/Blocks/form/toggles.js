/**
 * The field blocks' settings toggles (events-and-forms.md, "Forms implementation" and "Fields"): one toggle
 * per boolean attribute, as `[attribute, label, help?]`, the field's description, and the panel that shows
 * them. A module of its own, so the toggles and their strings can be read without the editor's block script.
 * Labels and help texts shown here are proposed text, not yet approved by the owner.
 */
import { PanelBody, TextareaControl, ToggleControl } from '@wordpress/components';
import { createElement as el } from '@wordpress/element';

/** The description setting's label and help text. [UNAPPROVED: the owner and the lektor approve it] */
export const DESCRIPTION = ['Leírás', 'A mező címe alatt jelenik meg.'];

/**
 * The field's description (`description`): the text the front end shows under the field's title and ties to
 * its controls (`aria-describedby`). A field without one leaves the attribute empty.
 */
export const Description = ({ attributes, setAttributes }) =>
	el(TextareaControl, {
		label: DESCRIPTION[0],
		help: DESCRIPTION[1],
		value: typeof attributes.description === 'string' ? attributes.description : '',
		onChange: (description) => setAttributes({ description }),
		rows: 3,
		__next40pxDefaultSize: true,
		__nextHasNoMarginBottom: true,
	});

/**
 * The settings panel: one toggle per boolean attribute, as `[attribute, label, help?]`, the field's
 * description (unless the block hides it, as a hidden text field does), then any other settings of the block
 * (`settings`).
 */
export const Toggles = ({ attributes, setAttributes, toggles, settings = null, showDescription = true }) =>
	el(
		PanelBody,
		{ title: 'Beállítások' },
		toggles.map(([attribute, label, help]) =>
			el(ToggleControl, {
				key: attribute,
				label,
				help,
				checked: attributes[attribute] === true,
				onChange: (checked) => setAttributes({ [attribute]: checked }),
				__nextHasNoMarginBottom: true,
			})
		),
		showDescription ? el(Description, { attributes, setAttributes }) : null,
		settings
	);

/** The toggle every field block has. */
export const REQUIRED = ['required', 'Kötelező'];

/**
 * The text field's hidden mode: the registrant does not see it, and only a quiz or a link gives it a value
 * (events-and-forms.md, "Fields"). [UNAPPROVED]
 */
export const HIDDEN = [
	'hidden',
	'Rejtett',
	'A jelentkező nem látja. Értéket csak kvízből vagy linkből kap.',
];
