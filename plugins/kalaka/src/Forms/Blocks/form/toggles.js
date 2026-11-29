/**
 * The field blocks' settings toggles (events-and-forms.md, "Forms implementation" and "Fields"): one toggle
 * per boolean attribute, as `[attribute, label, help?]`, and the panel that shows them. A module of its own,
 * so the toggles and their strings can be read without the editor's block script. Labels and help texts shown
 * here are proposed text, not yet approved by the owner.
 */
import { PanelBody, ToggleControl } from '@wordpress/components';
import { createElement as el } from '@wordpress/element';

/**
 * The settings panel: one toggle per boolean attribute, as `[attribute, label, help?]`, then any other
 * settings of the block (`settings`).
 */
export const Toggles = ({ attributes, setAttributes, toggles, settings = null }) =>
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
