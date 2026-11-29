// The hidden text field (events-and-forms.md, "Fields"): one block attribute, one toggle in the field's
// settings, and the strings the editor shows (UNAPPROVED, the owner's to approve).
import block from '../../src/Forms/Blocks/text-field/block.json';
import { HIDDEN, Toggles } from '../../src/Forms/Blocks/form/toggles';

/** The toggles a settings panel holds, in order. */
const togglesOf = (settings) =>
	settings.props.children
		.flat()
		.filter((child) => child !== null && child.props.label !== undefined);

describe('the hidden text field', () => {
	test('the block carries the attribute, off by default, so a stored form opens as it did', () => {
		expect(block.attributes.hidden).toEqual({ type: 'boolean', default: false });
	});

	test('the toggle is „Rejtett” with its help text', () => {
		expect(HIDDEN).toEqual([
			'hidden',
			'Rejtett',
			'A jelentkező nem látja. Értéket csak kvízből vagy linkből kap.',
		]);
	});

	test('the toggle sets the attribute, and reads it back', () => {
		const setAttributes = jest.fn();
		const settings = Toggles({ attributes: {}, setAttributes, toggles: [HIDDEN] });
		const toggle = togglesOf(settings).find(
			(child) => child.props.label === 'Rejtett'
		);

		expect(toggle.props.checked).toBe(false);
		toggle.props.onChange(true);
		expect(setAttributes).toHaveBeenCalledWith({ hidden: true });

		const on = togglesOf(
			Toggles({ attributes: { hidden: true }, setAttributes, toggles: [HIDDEN] })
		).find((child) => child.props.label === 'Rejtett');
		expect(on.props.checked).toBe(true);
	});
});
