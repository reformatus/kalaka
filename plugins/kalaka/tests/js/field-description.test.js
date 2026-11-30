// A field's description and a choice option's description in the editor (events-and-forms.md, "Fields"): the
// „Leírás” control of a field's settings panel and a description input per option, both setting the block's
// attributes. The strings are proposed, not yet approved by the owner.
import { Description, DESCRIPTION, REQUIRED, Toggles } from '../../src/Forms/Blocks/form/toggles';
import { OPTION_DESCRIPTION, OptionDescription } from '../../src/Forms/Blocks/choice-field/option-description';

/** The children of a panel or a settings object, flattened. */
const childrenOf = (element) => element.props.children.flat().filter((child) => child !== null);

describe("a field's description", () => {
	test('the settings panel offers „Leírás” with its help text', () => {
		expect(DESCRIPTION).toEqual(['Leírás', 'A mező címe alatt jelenik meg.']);
		expect(childrenOf(Toggles({ attributes: {}, setAttributes: jest.fn(), toggles: [REQUIRED] }))).toContainEqual(
			expect.objectContaining({ type: Description })
		);
	});

	test('the control sets the description and reads it back', () => {
		const setAttributes = jest.fn();
		const control = Description({ attributes: {}, setAttributes });

		expect(control.props.label).toBe('Leírás');
		expect(control.props.help).toBe('A mező címe alatt jelenik meg.');
		expect(control.props.value).toBe('');
		control.props.onChange('Két-három mondat.');
		expect(setAttributes).toHaveBeenCalledWith({ description: 'Két-három mondat.' });

		expect(Description({ attributes: { description: 'Két-három mondat.' }, setAttributes }).props.value).toBe(
			'Két-három mondat.'
		);
	});

	test('a hidden field offers no description control', () => {
		expect(
			childrenOf(
				Toggles({
					attributes: { hidden: true },
					setAttributes: jest.fn(),
					toggles: [REQUIRED],
					showDescription: false,
				})
			)
		).not.toContainEqual(expect.objectContaining({ type: Description }));
	});
});

describe("an option's description", () => {
	const options = [
		{ value: 'korai', label: 'Korai ár' },
		{ value: 'alap', label: 'Alap ár', description: 'A teljes díj' },
	];

	test('the option input names the option, with its placeholder', () => {
		const input = OptionDescription({ options, index: 0, name: '1. lehetőség', setAttributes: jest.fn() });

		expect(OPTION_DESCRIPTION).toBe('Leírás (nem kötelező)');
		expect(input.props.label).toBe('1. lehetőség – Leírás (nem kötelező)');
		expect(input.props.placeholder).toBe(OPTION_DESCRIPTION);
		expect(input.props.value).toBe('');
		expect(input.props.hideLabelFromVision).toBe(true);
	});

	test('it sets the option description and keeps its value and label', () => {
		const setAttributes = jest.fn();
		OptionDescription({ options, index: 0, name: '1. lehetőség', setAttributes }).props.onChange('Korábbi ár');

		expect(setAttributes).toHaveBeenCalledWith({
			options: [
				{ value: 'korai', label: 'Korai ár', description: 'Korábbi ár' },
				{ value: 'alap', label: 'Alap ár', description: 'A teljes díj' },
			],
		});
	});

	test('an option that has one shows it', () => {
		const input = OptionDescription({ options, index: 1, name: '2. lehetőség', setAttributes: jest.fn() });

		expect(input.props.value).toBe('A teljes díj');
	});
});
