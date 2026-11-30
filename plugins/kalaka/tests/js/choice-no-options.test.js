// events-and-forms.md, "Conditions": a choice field none of whose options is offered "renders nothing; it
// still counts as shown", so a required one refuses Tovább and Küldés, and when that is the only error the
// field appears with its message.
import {
	AVAILABILITY_URL,
	branch,
	choose,
	emptyChoice,
	FAILURE,
	field,
	form,
	load,
	page,
	radios,
	respond,
	sentBody,
	settle,
	submit,
	text,
} from './helpers';

const REQUIRED = 'Ezt a mezőt ki kell töltened.';
const REFUSED = 'Néhány válasz hiányzik.';
const RATE_LIMITED = 'Túl sok kérés. Próbáld újra később.';

const root = () => document.querySelector('form');
const wrapperOf = (key) =>
	document.querySelector(`[data-kalaka-field="${key}"]`);
const fieldsetOf = (key) => wrapperOf(key).querySelector('fieldset');
const slotOf = (key) =>
	document.querySelector(`[data-kalaka-field="${key}"] .kalaka-field__error`);
const alertOf = () => document.querySelector('[role="alert"]');
const nextButton = () => document.querySelector('[data-kalaka-next]');
const backButton = () => document.querySelector('[data-kalaka-back]');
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

async function clickBack() {
	backButton().click();
	await settle();
}

/** A refused send that puts the required message on the named fields. */
function refuse(fields, message = REFUSED) {
	return respond(400, {
		code: 'kalaka_invalid_answers',
		message,
		data: { status: 400, fields },
	});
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
		// It has no control, so its fieldset, named by its legend and described by the error, takes the focus.
		expect(fieldsetOf('tier').getAttribute('tabindex')).toBe('-1');
		expect(fieldsetOf('tier').getAttribute('aria-describedby')).toBe(
			slotOf('tier').id
		);
		expect(document.activeElement).toBe(fieldsetOf('tier'));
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

	test('Küldés follows a visible error on a later page and leaves a silent one hidden', async () => {
		globalThis.fetch = jest.fn(async (url) =>
			url === AVAILABILITY_URL
				? respond(
						200,
						availability(
							[true, true],
							{ tier: true, room: true },
							{}
						)
					)
				: refuse({ tier: REQUIRED, room: REQUIRED })
		);
		await load(
			form(page(0, emptyChoice('tier')) + page(1, text('room')), {
				pages: [true, true],
			})
		);
		await clickNext();
		expect(visible()).toEqual([1]);

		submit(root());
		await settle();

		// The visible error on page 1 wins over the earlier page's silent field.
		expect(visible()).toEqual([1]);
		expect(wrapperOf('tier').hidden).toBe(true);
		expect(slotOf('tier').textContent).toBe('');
		expect(
			document.querySelector('[data-kalaka-field="room"] .kalaka-field__error')
				.textContent
		).toBe(REQUIRED);
		expect(document.activeElement).toBe(root().querySelector('[name="room"]'));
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
			return refuse({ tier: REQUIRED });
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
		expect(document.activeElement).toBe(fieldsetOf('tier'));
	});

	test('a single-page form reveals it on Küldés', async () => {
		globalThis.fetch = jest.fn(async (url) =>
			url === AVAILABILITY_URL
				? respond(200, availability([], { tier: true }, {}))
				: refuse({ tier: REQUIRED })
		);
		await load(form(emptyChoice('tier')));

		submit(root());
		await settle();

		expect(wrapperOf('tier').hidden).toBe(false);
		expect(slotOf('tier').textContent).toBe(REQUIRED);
		expect(document.activeElement).toBe(fieldsetOf('tier'));
	});

	test('an account error keeps it hidden', async () => {
		globalThis.fetch = jest.fn(async (url) =>
			url === AVAILABILITY_URL
				? respond(200, availability([], { tier: true }, {}))
				: refuse({ 'kalaka/account': 'Előbb jelentkezz be.', tier: REQUIRED })
		);
		await load(
			form(
				emptyChoice('tier') +
					'<div data-kalaka-account><p id="kalaka-account-error" hidden></p></div>'
			)
		);

		submit(root());
		await settle();

		expect(wrapperOf('tier').hidden).toBe(true);
		expect(document.querySelector('#kalaka-account-error').textContent).toBe(
			'Előbb jelentkezz be.'
		);
	});

	test('a field in a hidden branch is never revealed', async () => {
		globalThis.fetch = jest.fn(async (url) =>
			url === AVAILABILITY_URL
				? respond(200, availability([], { tier: true }, {}))
				: refuse({ tier: REQUIRED })
		);
		await load(form(branch(0, 1, emptyChoice('tier'))));

		submit(root());
		await settle();

		expect(wrapperOf('tier').hidden).toBe(true);
		expect(slotOf('tier').textContent).toBe('');
	});

	test('a field on a page that does not show is never revealed', async () => {
		globalThis.fetch = jest.fn(async (url) =>
			url === AVAILABILITY_URL
				? respond(
						200,
						availability(
							[true, true, false],
							{ name: true, room: true, tier: true },
							{}
						)
					)
				: refuse({ tier: REQUIRED })
		);
		await load(
			form(
				page(0, text('name')) +
					page(1, text('room')) +
					page(2, emptyChoice('tier')),
				{ pages: [true, true, false] }
			)
		);
		await clickNext();
		expect(visible()).toEqual([1]);

		submit(root());
		await settle();

		expect(visible()).toEqual([1]);
		expect(wrapperOf('tier').hidden).toBe(true);
		expect(slotOf('tier').textContent).toBe('');
	});

	test('a rate-limited send after the reveal hides it again', async () => {
		let submits = 0;
		globalThis.fetch = jest.fn(async (url) => {
			if (url === AVAILABILITY_URL) {
				return respond(200, availability([], { tier: true }, {}));
			}
			submits++;

			return submits === 1
				? refuse({ tier: REQUIRED })
				: respond(429, {
						code: 'kalaka_rate_limited',
						message: RATE_LIMITED,
					});
		});
		await load(form(emptyChoice('tier')));

		submit(root());
		await settle();
		expect(wrapperOf('tier').hidden).toBe(false);

		submit(root());
		await settle();

		expect(wrapperOf('tier').hidden).toBe(true);
		expect(slotOf('tier').textContent).toBe('');
		expect(fieldsetOf('tier').hasAttribute('tabindex')).toBe(false);
		expect(fieldsetOf('tier').hasAttribute('aria-describedby')).toBe(false);
		expect(alertOf().textContent).toBe(RATE_LIMITED);
	});

	test('a failed send after the reveal hides it again', async () => {
		let submits = 0;
		globalThis.fetch = jest.fn(async (url) => {
			if (url === AVAILABILITY_URL) {
				return respond(200, availability([], { tier: true }, {}));
			}
			submits++;

			return submits === 1
				? refuse({ tier: REQUIRED })
				: respond(500, { code: 'internal_error', message: 'boom' });
		});
		await load(form(emptyChoice('tier')));

		submit(root());
		await settle();
		expect(wrapperOf('tier').hidden).toBe(false);

		submit(root());
		await settle();

		expect(wrapperOf('tier').hidden).toBe(true);
		expect(slotOf('tier').textContent).toBe('');
		expect(alertOf().textContent).toBe(FAILURE);
	});

	test('Vissza after the reveal hides it again', async () => {
		globalThis.fetch = jest.fn(async (url) =>
			url === AVAILABILITY_URL
				? respond(200, availability([true, true], { name: true, tier: true }, {}))
				: refuse({ tier: REQUIRED })
		);
		await load(
			form(page(0, text('name')) + page(1, emptyChoice('tier')), {
				pages: [true, true],
			})
		);
		await clickNext();
		expect(visible()).toEqual([1]);

		submit(root());
		await settle();
		expect(wrapperOf('tier').hidden).toBe(false);

		await clickBack();

		expect(visible()).toEqual([0]);
		expect(wrapperOf('tier').hidden).toBe(true);
		expect(slotOf('tier').textContent).toBe('');
		expect(fieldsetOf('tier').hasAttribute('tabindex')).toBe(false);
	});

	test('a re-fetch with no part for it hides it again', async () => {
		globalThis.fetch = jest.fn(async (url) =>
			url === AVAILABILITY_URL
				? respond(
						200,
						availability([], { mode: true, tier: true }, {}, {})
					)
				: refuse({ tier: REQUIRED })
		);
		await load(
			form(radios('mode', ['a', 'b']) + emptyChoice('tier'), {
				triggers: ['mode'],
			})
		);

		submit(root());
		await settle();
		expect(wrapperOf('tier').hidden).toBe(false);

		choose(root(), 'mode', 'a');
		await settle();

		expect(wrapperOf('tier').hidden).toBe(true);
		expect(slotOf('tier').textContent).toBe('');
		expect(fieldsetOf('tier').hasAttribute('tabindex')).toBe(false);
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

	test('an option gone and back is remembered, and nothing is sent while it is empty', async () => {
		let submits = 0;
		const offered = field(
			'tier',
			'<fieldset><legend>Díjsáv</legend><label>' +
				'<input type="radio" name="tier" value="pro">Pro</label></fieldset>'
		);
		let parts = {};
		globalThis.fetch = jest.fn(async (url) => {
			if (url === AVAILABILITY_URL) {
				return respond(
					200,
					availability([], { mode: true, tier: true }, {}, parts)
				);
			}
			submits++;

			return submits === 1
				? refuse({}, REFUSED)
				: respond(200, { repeated: false, after_submit: '<p>ok</p>' });
		});
		await load(
			form(radios('mode', ['a', 'b']) + offered, {
				triggers: ['mode'],
			})
		);
		choose(root(), 'tier', 'pro');

		parts = { tier: emptyChoice('tier') };
		choose(root(), 'mode', 'a');
		await settle();

		expect(wrapperOf('tier').hidden).toBe(true);
		submit(root());
		await settle();

		expect(sentBody(globalThis.fetch.mock.calls.length - 1).answers.tier).toBeUndefined();
		expect(root()).not.toBeNull();

		parts = { tier: offered };
		choose(root(), 'mode', 'b');
		await settle();

		const remembered = root().querySelector('[name="tier"][value="pro"]');
		expect(remembered).not.toBeNull();
		expect(remembered.checked).toBe(true);

		submit(root());
		await settle();

		expect(sentBody(globalThis.fetch.mock.calls.length - 1).answers.tier).toBe('pro');
	});
});
