/**
 * One option's description input (events-and-forms.md, "Fields"): the form's own text under the option's
 * label, set on the option it belongs to. A module of its own, so the input and its strings can be read
 * without the editor's block script. Its placeholder is proposed text, not yet approved by the owner.
 */
import { TextControl } from '@wordpress/components';
import { createElement as el } from '@wordpress/element';

/** The placeholder of the option's description input. [UNAPPROVED: the owner and the lektor approve it] */
export const OPTION_DESCRIPTION = 'Leírás (nem kötelező)';

/**
 * The description input of one option: `options[index]`'s `description` attribute, named by the row's own
 * label and its placeholder, so its accessible name differs from the label input's above it.
 */
export const OptionDescription = ({ options, index, name, setAttributes }) =>
	el(TextControl, {
		label: `${name} – ${OPTION_DESCRIPTION}`,
		hideLabelFromVision: true,
		placeholder: OPTION_DESCRIPTION,
		value: typeof options[index]?.description === 'string' ? options[index].description : '',
		onChange: (text) =>
			setAttributes({
				options: options.map((option, at) => (at === index ? { ...option, description: text } : option)),
			}),
		__next40pxDefaultSize: true,
		__nextHasNoMarginBottom: true,
	});
