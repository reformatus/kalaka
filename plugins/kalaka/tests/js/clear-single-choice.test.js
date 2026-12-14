import {
	AVAILABILITY_URL,
	checkboxes,
	field,
	form,
	load,
	radios,
	respond,
	sentBody,
	settle,
	text,
} from './helpers';

// #407: clicking the chosen option of an optional single choice again clears it.
const DRAFT_URL = 'http://example.test/wp-json/kalaka-portal/v1/forms/12/draft';

const root = () => document.querySelector('form');
const radio = (name, value) =>
	root().querySelector(`input[name="${name}"][value="${value}"]`);
const checked = (name) =>
	[...root().querySelectorAll(`input[name="${name}"]`)].filter(
		(control) => control.checked
	);

const pointer = (element, type = 'pointerdown') =>
	element.dispatchEvent(new Event(type, { bubbles: true }));
const key = (element, name, phase = 'keydown') =>
	element.dispatchEvent(
		new KeyboardEvent(phase, { key: name, bubbles: true, cancelable: true })
	);

/** A pointer press on the element, then the click the browser sends for it. */
const pressAndClick = (element, control) => {
	pointer(element);
	control.click();
};

const availability = (fields) => ({
	availability: { fields, chains: [], options: {}, triggers: ['fee'] },
	parts: {},
});

const feePage = (extra = {}) =>
	form(
		radios('fee', ['basic', 'extra']) +
			radios('scale', ['1', '2']) +
			checkboxes('modules', ['a', 'b']) +
			text('note'),
		{ triggers: ['fee'], ...extra }
	);

beforeEach(() => {
	globalThis.fetch = jest
		.fn()
		.mockResolvedValue(
			respond(
				200,
				availability({
					fee: true,
					scale: true,
					modules: true,
					note: true,
				})
			)
		);
});

afterEach(() => {
	jest.useRealTimers();
});

describe('clearing an optional single choice (#407)', () => {
	test('a second pointer click on the checked radio clears it and sends no answer for it', async () => {
		await load(feePage());
		pressAndClick(radio('fee', 'basic'), radio('fee', 'basic'));
		expect(checked('fee')).toHaveLength(1);
		await settle();
		globalThis.fetch.mockClear();

		pressAndClick(radio('fee', 'basic'), radio('fee', 'basic'));
		await settle();

		expect(checked('fee')).toHaveLength(0);
		expect(globalThis.fetch).toHaveBeenCalledTimes(1);
		expect(globalThis.fetch.mock.calls[0][0]).toBe(AVAILABILITY_URL);
		expect(sentBody().answers).not.toHaveProperty('fee');
	});

	test('a pointer press on the label of the checked radio clears it', async () => {
		await load(feePage());
		radio('fee', 'extra').click();
		await settle();
		globalThis.fetch.mockClear();

		const label = radio('fee', 'extra').closest('label');
		pressAndClick(label, radio('fee', 'extra'));
		await settle();

		expect(checked('fee')).toHaveLength(0);
		expect(sentBody().answers).not.toHaveProperty('fee');
	});

	test('a pointer press on an unchecked radio chooses it, and only the next press clears', async () => {
		await load(feePage());

		pressAndClick(radio('fee', 'basic'), radio('fee', 'basic'));
		expect(checked('fee').map((control) => control.value)).toEqual([
			'basic',
		]);

		pressAndClick(radio('fee', 'extra'), radio('fee', 'extra'));
		expect(checked('fee').map((control) => control.value)).toEqual([
			'extra',
		]);
	});

	test('a required single choice stays as it is', async () => {
		const markup = form(
			field(
				'tier',
				'<fieldset><label><input type="radio" name="tier" value="pro" required>pro</label>' +
					'<label><input type="radio" name="tier" value="lite" required>lite</label></fieldset>'
			),
			{}
		);
		await load(markup);
		radio('tier', 'pro').click();
		expect(checked('tier')).toHaveLength(1);

		pressAndClick(radio('tier', 'pro'), radio('tier', 'pro'));

		expect(checked('tier').map((control) => control.value)).toEqual([
			'pro',
		]);
	});

	test('checkboxes are not single choices and are untouched', async () => {
		await load(feePage());
		const box = root().querySelector('input[name="modules[]"][value="a"]');
		box.click();

		pressAndClick(box, box);

		expect(box.checked).toBe(false);
	});

	test('Space on the checked radio clears it without any click (Chromium sends none)', async () => {
		await load(feePage());
		radio('fee', 'basic').click();
		await settle();
		globalThis.fetch.mockClear();

		key(radio('fee', 'basic'), ' ');
		key(radio('fee', 'basic'), ' ', 'keyup');
		await settle();

		expect(checked('fee')).toHaveLength(0);
		expect(sentBody().answers).not.toHaveProperty('fee');
	});

	test('Space on an unchecked radio picks it; Space again clears it', async () => {
		await load(feePage());
		key(radio('fee', 'basic'), ' ');
		key(radio('fee', 'basic'), ' ', 'keyup');
		expect(checked('fee')).toHaveLength(0);
		// The browser's own Space activation, which follows the keyup.
		radio('fee', 'basic').click();
		expect(checked('fee').map((control) => control.value)).toEqual([
			'basic',
		]);

		key(radio('fee', 'basic'), ' ');
		key(radio('fee', 'basic'), ' ', 'keyup');
		expect(checked('fee')).toHaveLength(0);
	});

	test('the click of a Space press that cleared is suppressed, a later one is not', async () => {
		await load(feePage());
		const basic = radio('fee', 'basic');
		basic.click();
		await settle();

		jest.useFakeTimers();
		key(basic, ' ');
		key(basic, ' ', 'keyup');
		basic.click();
		expect(basic.checked).toBe(false);

		key(basic, ' ');
		basic.click();
		key(basic, ' ');
		key(basic, ' ', 'keyup');
		jest.runOnlyPendingTimers();
		// Assistive technology: a click with no pointer or key press of its own.
		basic.click();
		expect(basic.checked).toBe(true);
	});

	test('an arrow-key move never clears the radio it lands on', async () => {
		await load(feePage());
		radio('fee', 'basic').click();
		await settle();

		key(radio('fee', 'basic'), 'ArrowRight');
		// The browser moves the tick to the next radio and sends its click.
		radio('fee', 'extra').click();

		expect(checked('fee').map((control) => control.value)).toEqual([
			'extra',
		]);
	});

	test('a pointercancel and a pointerup away from the radio drop the record', async () => {
		await load(feePage());
		radio('fee', 'basic').click();

		pointer(radio('fee', 'basic'));
		pointer(radio('fee', 'basic'), 'pointercancel');
		radio('fee', 'basic').click();
		expect(checked('fee')).toHaveLength(1);

		pointer(radio('fee', 'basic'));
		pointer(textNote(), 'pointerup');
		radio('fee', 'basic').click();
		expect(checked('fee')).toHaveLength(1);
	});

	test('each radio group clears on its own (a grid row among them)', async () => {
		await load(feePage());
		radio('fee', 'basic').click();
		radio('scale', '2').click();

		pressAndClick(radio('scale', '2'), radio('scale', '2'));

		expect(checked('scale')).toHaveLength(0);
		expect(checked('fee').map((control) => control.value)).toEqual([
			'basic',
		]);
	});

	test('a radio re-rendered in place is still guarded', async () => {
		await load(feePage());
		radio('fee', 'basic').click();
		await settle();
		globalThis.fetch.mockResolvedValue(
			respond(200, {
				...availability({ fee: true, scale: true, modules: true }),
				parts: { fee: radios('fee', ['basic', 'extra']) },
			})
		);

		// A trigger change re-renders the fee field; the fresh radios are guarded by delegation.
		radio('fee', 'extra').click();
		await settle();
		const fresh = radio('fee', 'extra');
		pressAndClick(fresh, fresh);
		await settle();

		expect(checked('fee')).toHaveLength(0);
	});

	test('the remembered ticks follow a clear: a re-render does not resurrect the choice', async () => {
		await load(feePage());
		radio('fee', 'basic').click();
		await settle();
		globalThis.fetch.mockResolvedValue(
			respond(200, {
				...availability({ fee: true, scale: true, modules: true }),
				parts: { fee: radios('fee', ['basic', 'extra']) },
			})
		);

		pressAndClick(radio('fee', 'basic'), radio('fee', 'basic'));
		await settle();

		expect(checked('fee')).toHaveLength(0);
	});

	test('the autosaved draft no longer holds the cleared answer', async () => {
		await load(feePage({ draftUrl: DRAFT_URL, triggers: [] }));
		jest.useFakeTimers();
		radio('fee', 'basic').click();
		jest.advanceTimersByTime(3000);
		const draftCalls = () =>
			globalThis.fetch.mock.calls.filter(([url]) => url === DRAFT_URL);
		expect(JSON.parse(draftCalls()[0][1].body).answers).toEqual({
			fee: 'basic',
			modules: [],
			note: '',
		});

		pressAndClick(radio('fee', 'basic'), radio('fee', 'basic'));
		// Draft saves are serialised (#400): the follow-up goes out once the save in flight settles.
		await jest.advanceTimersByTimeAsync(3000);

		const last = JSON.parse(draftCalls().at(-1)[1].body);
		expect(last.answers).not.toHaveProperty('fee');
	});
});

function textNote() {
	return root().querySelector('[name="note"]');
}
