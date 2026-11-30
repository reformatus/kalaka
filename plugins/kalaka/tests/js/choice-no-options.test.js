// (rule 1, events-and-forms.md "Conditions") a choice field none of whose options is offered renders
// nothing; it still counts as shown, so a required one refuses Tovább and Küldés, and when that is the only
// error the field appears with its message.
import {
	AVAILABILITY_URL,
	choose,
	emptyChoice,
	form,
	load,
	page,
	radios,
	respond,
	settle,
	submit,
	text,
} from './helpers';

const REQUIRED = 'Ezt a mezőt ki kell töltened.';
const REFUSED = 'Néhány válasz hiányzik.';

const root = () => document.querySelector('form');
const wrapperOf = (key) =>
	document.querySelector(`[data-kalaka-field="${key}"]`);
const slotOf = (key) =>
	document.querySelector(`[data-kalaka-field="${key}"] .kalaka-field__error`);
const alertOf = () => document.querySelector('[role="alert"]');
const nextButton = () => document.querySelector('[data-kalaka-next]');
const visible = () =>
	[...document.querySelectorAll('[data-kalaka-page]')]
		.filter((element) => !element.hidden)
		.map((element) => Number(element.getAttribute('data-kalaka-page')));

/** The availability route's answer: the pages, the fields and the errors of the page asked for. */
function availability(pages, fields, errors, parts = {}) {
	return {
		availability: {
			fields,
			chains: [],
			options: {},
			triggers: [],
			pages,
			errors,
		},
		parts,
	};
}

async function clickNext() {
	nextButton().click();
	await settle();
}

beforeEach(() => {
	globalThis.fetch = jest.fn().mockResolvedValue(
		respond(200, { repeated: false, after_submit: '<p id="thanks">ok</p>' })
	);
	window.history.replaceState(null, '');
});

describe('a choice field none of whose options is offered', () => {
	test('refuses Tovább, and appears with its message when that is the only error', async () => {
		globalThis.fetch = jest.fn(async (url) =>
			url === AVAILABILITY_URL
				? respond(
						200,
						availability(
							[true, true],
							{ name: true, tier: true, room: true },
							{ tier: REQUIRED }
						)
					)
				: respond(200, { repeated: false, after_submit: '<p>ok</p>' })
		);
		await load(
			form(
				page(0, text('name') + emptyChoice('tier')) + page(1, text('room')),
				{ pages: [true, true] }
			)
		);

		await clickNext();

		expect(visible()).toEqual([0]);
		expect(wrapperOf('tier').hidden).toBe(false);
		expect(slotOf('tier').hidden).toBe(false);
		expect(slotOf('tier').textContent).toBe(REQUIRED);
		// It has no control, so the wrapper takes the focus.
		expect(wrapperOf('tier').getAttribute('tabindex')).toBe('-1');
		expect(document.activeElement).toBe(wrapperOf('tier'));
	});

	test('stays hidden while another field shows a message, and that field takes the focus', async () => {
		globalThis.fetch = jest.fn(async (url) =>
			url === AVAILABILITY_URL
				? respond(
						200,
						availability(
							[true, true],
							{ name: true, tier: true, room: true },
							{ name: REQUIRED, tier: REQUIRED }
						)
					)
				: respond(200, { repeated: false, after_submit: '<p>ok</p>' })
		);
		await load(
			form(
				page(0, text('name') + emptyChoice('tier')) + page(1, text('room')),
				{ pages: [true, true] }
			)
		);

		await clickNext();

		expect(visible()).toEqual([0]);
		expect(document.querySelector('[data-kalaka-field="name"] .kalaka-field__error').textContent).toBe(
			REQUIRED
		);
		expect(wrapperOf('tier').hidden).toBe(true);
		expect(slotOf('tier').textContent).toBe('');
		expect(document.activeElement).toBe(root().querySelector('[name="name"]'));
	});

	test('Küldés jumps to its page and shows it with its message', async () => {
		globalThis.fetch = jest.fn(async (url) => {
			if (url === AVAILABILITY_URL) {
				return respond(
					200,
					availability(
						[true, true],
						{ name: true, tier: true, programs: true },
						{}
					)
				);
			}
			return respond(400, {
				code: 'kalaka_invalid_answers',
				message: REFUSED,
				data: { status: 400, fields: { tier: REQUIRED } },
			});
		});
		await load(
			form(
				page(0, text('name') + emptyChoice('tier')) +
					page(1, text('programs')),
				{ pages: [true, true] }
			)
		);
		await clickNext();
		expect(visible()).toEqual([1]);
		expect(wrapperOf('tier').hidden).toBe(true);

		submit(root());
		await settle();

		expect(alertOf().textContent).toBe(REFUSED);
		expect(visible()).toEqual([0]);
		expect(wrapperOf('tier').hidden).toBe(false);
		expect(slotOf('tier').textContent).toBe(REQUIRED);
		expect(document.activeElement).toBe(wrapperOf('tier'));
	});

	test('comes back with its options on a re-fetch that offers one, and hides again on the next', async () => {
		const offered =
			'<div class="kalaka-field wp-block-kalaka-choice-field" data-kalaka-field="tier">' +
			'<fieldset><legend>Díjsáv</legend>' +
			'<label><input type="radio" name="tier" value="pro" required>' +
			'<span class="kalaka-field__option-text">' +
			'<span class="kalaka-field__option-label">Pro</span></span></label></fieldset>' +
			'<span id="kalaka-field-tier-error" class="kalaka-field__error" hidden></span></div>';
		let parts = { tier: offered };
		globalThis.fetch = jest.fn(async (url) =>
			url === AVAILABILITY_URL
				? respond(
						200,
						availability(
							[true],
							{ mode: true, tier: true },
							{},
							parts
						)
					)
				: respond(200, { repeated: false, after_submit: '<p>ok</p>' })
		);
		await load(
			form(radios('mode', ['a', 'b']) + emptyChoice('tier'), {
				triggers: ['mode'],
			})
		);
		expect(wrapperOf('tier').hidden).toBe(true);

		choose(root(), 'mode', 'a');
		await settle();

		expect(wrapperOf('tier').hidden).toBe(false);
		expect(root().querySelector('[name="tier"][value="pro"]')).not.toBeNull();

		parts = { tier: emptyChoice('tier') };
		choose(root(), 'mode', 'b');
		await settle();

		expect(wrapperOf('tier').hidden).toBe(true);
		expect(slotOf('tier').textContent).toBe('');
	});
});
