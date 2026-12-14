import {
	consent,
	anchor,
	AVAILABILITY_URL,
	branch,
	checkboxes,
	choose,
	FAILURE,
	field,
	form,
	hidden,
	load,
	page as formPage,
	radios,
	respond,
	sentBody,
	settle,
	submit,
	text,
	type,
} from './helpers';

/** The controls of a field as the server renders them when it does not show. */
const off = (markup) => markup.replace(/<input /g, '<input disabled ');

// AC5: the fee chain, with made-up keys, as the server renders it for no answers: `fee` and `fee_reason` are
// the triggers, chain 0 is extra support or else the plain note, chain 1 the help note.
const page = form(
	radios('fee', ['basic', 'extra_support']) +
		radios('fee_reason', ['community_pays', 'needs_help']) +
		branch(0, 0, off(text('supporter') + text('amount'))) +
		branch(0, 1, text('plain_note'), true) +
		branch(1, 0, off(text('help_note'))) +
		checkboxes('modules', ['ifi_a', 'pro_a']) +
		text('note'),
	{ triggers: ['fee', 'fee_reason'] }
);

const root = () => document.querySelector('form');
const alert = () => document.querySelector('[role="alert"]');
const branchOf = (key) =>
	document
		.querySelector(`[data-kalaka-field="${key}"]`)
		.closest('[data-kalaka-chain]');
const disabled = (key) => document.querySelector(`[name="${key}"]`).disabled;

/** The answer of the re-fetch route for the fee `extra_support`. */
const extraSupport = {
	availability: {
		fields: {
			fee: true,
			fee_reason: true,
			supporter: true,
			amount: true,
			plain_note: false,
			help_note: false,
			modules: true,
			note: true,
		},
		chains: [0, null],
		options: {},
		triggers: ['fee', 'fee_reason'],
	},
	parts: {},
};

/** A response whose promise the test resolves itself. */
function deferred() {
	let resolve;
	const promise = new Promise((done) => {
		resolve = done;
	});

	return { promise, resolve };
}

beforeEach(() => {
	globalThis.fetch = jest.fn().mockResolvedValue(respond(200, extraSupport));
});

describe('the page as the server rendered it', () => {
	test('stays as it is when the script starts, and nothing is fetched', async () => {
		await load(page);

		expect(document.querySelector('button').disabled).toBe(false);
		expect(branchOf('supporter').hidden).toBe(true);
		expect(branchOf('plain_note').hidden).toBe(false);
		expect(disabled('supporter')).toBe(true);
		expect(globalThis.fetch).not.toHaveBeenCalled();
	});

	test('is re-fetched when the script starts with an answer of a trigger the browser restored', async () => {
		document.body.innerHTML = '';
		const restored = page.replace(
			'name="fee" value="extra_support"',
			'name="fee" value="extra_support" checked'
		);

		await load(restored);

		expect(globalThis.fetch).toHaveBeenCalledTimes(1);
		expect(branchOf('supporter').hidden).toBe(false);
	});

	/** The page as the server rendered it for prefilled (or a draft's) answers, `opened` in its context. */
	const prefilled = (opened, ticks) =>
		form(
			ticks(
				radios('fee', ['basic', 'extra_support']) +
					radios('fee_reason', ['community_pays', 'needs_help'])
			) +
				checkboxes('modules', ['ifi_a', 'pro_a']) +
				text('note'),
			{ triggers: ['fee', 'fee_reason', 'modules'], opened }
		);
	const tick = (markup, key, value) =>
		markup.replace(
			`name="${key}" value="${value}"`,
			`name="${key}" value="${value}" checked`
		);

	test('is not re-fetched when the script starts with the answers the page opened with', async () => {
		document.body.innerHTML = '';
		const markup = tick(
			tick(
				prefilled(
					{ fee: 'extra_support', modules: ['pro_a', 'ifi_a'] },
					(fields) => tick(fields, 'fee', 'extra_support')
				),
				'modules[]',
				'ifi_a'
			),
			'modules[]',
			'pro_a'
		);

		await load(markup);

		expect(globalThis.fetch).not.toHaveBeenCalled();
	});

	test('is re-fetched once when the browser restored another answer of a trigger', async () => {
		document.body.innerHTML = '';
		const markup = prefilled({ fee: 'extra_support' }, (fields) =>
			tick(fields, 'fee', 'basic')
		);

		await load(markup);
		await settle();

		expect(globalThis.fetch).toHaveBeenCalledTimes(1);
	});

	test('is re-fetched once when the browser cleared an answer of a trigger the page opened with', async () => {
		document.body.innerHTML = '';
		await load(prefilled({ fee_reason: 'needs_help' }, (fields) => fields));
		await settle();

		expect(globalThis.fetch).toHaveBeenCalledTimes(1);
	});
});

describe('a change of a trigger', () => {
	test('posts the version and the answers of the fields that show, without the token, to the re-fetch route', async () => {
		await load(page);
		type(root(), 'note', 'x');
		expect(globalThis.fetch).not.toHaveBeenCalled();

		choose(root(), 'fee', 'extra_support');
		await settle();

		expect(globalThis.fetch).toHaveBeenCalledTimes(1);
		const [url, options] = globalThis.fetch.mock.calls[0];
		expect(url).toBe(AVAILABILITY_URL);
		expect(options.method).toBe('POST');
		expect(options.headers).toEqual({ 'Content-Type': 'application/json' });
		expect(sentBody()).toEqual({
			version: 34,
			answers: {
				fee: 'extra_support',
				plain_note: '',
				modules: [],
				note: 'x',
			},
		});
	});

	/**
	 * A hidden field is read like any other answer: the script sends its value with every re-fetch, so the
	 * server's condition reads it (events-and-forms.md, "Fields"). It never changes, so it triggers nothing.
	 */
	test('carries a hidden field\'s value with the answers, so a condition reads it', async () => {
		document.body.innerHTML = '';
		await load(form(hidden('gate', 'a kvízből') + text('note'), { triggers: ['note'] }));

		type(root(), 'note', 'x');
		await settle();

		expect(globalThis.fetch).toHaveBeenCalledTimes(1);
		expect(sentBody().answers).toEqual({ gate: 'a kvízből', note: 'x' });
	});

	test('changes nothing until the server answers: the script holds no condition', async () => {
		const pending = deferred();
		globalThis.fetch.mockReturnValue(pending.promise);
		await load(page);

		choose(root(), 'fee', 'extra_support');
		await settle();
		expect(branchOf('supporter').hidden).toBe(true);
		expect(branchOf('plain_note').hidden).toBe(false);

		pending.resolve(respond(200, extraSupport));
		await settle();
		expect(branchOf('supporter').hidden).toBe(false);
		expect(branchOf('plain_note').hidden).toBe(true);
	});

	test('shows the branch of each chain that shows, hides the others, and disables the fields that do not show', async () => {
		await load(page);
		type(root(), 'plain_note', 'kept');

		choose(root(), 'fee', 'extra_support');
		await settle();

		expect(branchOf('supporter').hidden).toBe(false);
		expect(disabled('supporter')).toBe(false);
		expect(disabled('amount')).toBe(false);
		expect(branchOf('plain_note').hidden).toBe(true);
		expect(disabled('plain_note')).toBe(true);
		// A chain with no branch that shows (null) has every branch hidden.
		expect(branchOf('help_note').hidden).toBe(true);
		// What was typed stays, and a field that does not show is not sent.
		expect(document.querySelector('[name="plain_note"]').value).toBe('kept');
		globalThis.fetch.mockResolvedValue(respond(200, { html: '<p>ok</p>' }));
		submit(root());
		await settle();
		expect(Object.keys(sentBody(1).answers)).not.toContain('plain_note');
	});

	test('swaps the re-rendered choice fields and keeps the chosen options that are still offered', async () => {
		await load(page);
		root().querySelector('input[value="ifi_a"]').click();
		root().querySelector('input[value="pro_a"]').click();
		globalThis.fetch.mockResolvedValue(
			respond(200, {
				...extraSupport,
				availability: {
					...extraSupport.availability,
					options: { modules: ['ifi_a', 'ifi_b'] },
				},
				parts: { modules: checkboxes('modules', ['ifi_a', 'ifi_b']) },
			})
		);

		choose(root(), 'fee', 'extra_support');
		await settle();

		const values = [
			...root().querySelectorAll('[data-kalaka-field="modules"] input'),
		].map((input) => [input.value, input.checked]);
		expect(values).toEqual([
			['ifi_a', true],
			['ifi_b', false],
		]);
		expect(
			root().querySelectorAll('[data-kalaka-field="modules"]')
		).toHaveLength(1);
	});

	test('applies only the answer to a request sent after the last change', async () => {
		const first = deferred();
		globalThis.fetch.mockReturnValueOnce(first.promise).mockResolvedValueOnce(
			respond(200, {
				...extraSupport,
				availability: { ...extraSupport.availability, chains: [1, 0] },
			})
		);
		await load(page);

		choose(root(), 'fee', 'extra_support');
		choose(root(), 'fee', 'basic');
		await settle();
		first.resolve(respond(200, extraSupport));
		await settle();

		expect(globalThis.fetch).toHaveBeenCalledTimes(2);
		expect(sentBody(1).answers.fee).toBe('basic');
		expect(branchOf('plain_note').hidden).toBe(false);
		expect(branchOf('supporter').hidden).toBe(true);
		expect(branchOf('help_note').hidden).toBe(false);
	});

	test('makes the form busy and keeps the button aria-disabled while it runs', async () => {
		const pending = deferred();
		globalThis.fetch.mockReturnValue(pending.promise);
		await load(page);

		choose(root(), 'fee', 'extra_support');
		await settle();
		expect(root().getAttribute('aria-busy')).toBe('true');
		expect(document.querySelector('button').getAttribute('aria-disabled')).toBe('true');
		submit(root());
		await settle();
		expect(globalThis.fetch).toHaveBeenCalledTimes(1);

		pending.resolve(respond(200, extraSupport));
		await settle();
		expect(root().hasAttribute('aria-busy')).toBe(false);
		expect(document.querySelector('button').hasAttribute('aria-disabled')).toBe(false);
	});

	test('that fails marks the form out of date: it cannot be sent until a later re-fetch succeeds', async () => {
		globalThis.fetch.mockRejectedValueOnce(new TypeError('offline'));
		await load(page);

		choose(root(), 'fee', 'extra_support');
		await settle();
		expect(alert().textContent).toBe(FAILURE);
		expect(document.querySelector('button').getAttribute('aria-disabled')).toBe('true');
		expect(root().hasAttribute('aria-busy')).toBe(false);

		choose(root(), 'fee', 'basic');
		await settle();
		expect(alert().textContent).toBe('');
		expect(document.querySelector('button').hasAttribute('aria-disabled')).toBe(false);
		globalThis.fetch.mockResolvedValue(respond(200, { after_submit: '<p>ok</p>' }));
		submit(root());
		await settle();
		expect(globalThis.fetch).toHaveBeenCalledTimes(3);
		expect(globalThis.fetch.mock.calls[2][0]).not.toBe(AVAILABILITY_URL);
	});

	test('a click on Küldés while the form is out of date re-runs the re-fetch instead of sending', async () => {
		globalThis.fetch.mockRejectedValueOnce(new TypeError('offline'));
		await load(page);
		choose(root(), 'fee', 'extra_support');
		await settle();
		expect(alert().textContent).toBe(FAILURE);

		submit(root());
		await settle();
		expect(globalThis.fetch).toHaveBeenCalledTimes(2);
		expect(globalThis.fetch.mock.calls[1][0]).toBe(AVAILABILITY_URL);
		expect(alert().textContent).toBe('');
		expect(document.querySelector('button').hasAttribute('aria-disabled')).toBe(false);
	});

	test('an outdated version (409 kalaka_form_outdated) shows the text the server gives and keeps the form out of date', async () => {
		const outdated =
			'Valaki időközben módosította ezeket az adatokat. Töltsd újra az oldalt, és próbáld újra.';
		globalThis.fetch.mockResolvedValue(
			respond(409, { code: 'kalaka_form_outdated', message: outdated, data: { status: 409 } })
		);
		await load(page);
		choose(root(), 'fee', 'extra_support');
		await settle();
		expect(alert().textContent).toBe(outdated);
		expect(document.querySelector('button').getAttribute('aria-disabled')).toBe('true');

		submit(root());
		await settle();
		expect(globalThis.fetch).toHaveBeenCalledTimes(2);
		expect(globalThis.fetch.mock.calls[1][0]).toBe(AVAILABILITY_URL);
		expect(alert().textContent).toBe(outdated);
	});

	test('a form the route refuses (403 kalaka_form_refused, S12 N7) shows the text the server gives and keeps the form out of date', async () => {
		const refused = 'Ez az űrlap most nem küldhető be.';
		globalThis.fetch.mockResolvedValue(
			respond(403, {
				code: 'kalaka_form_refused',
				message: refused,
				data: { status: 403, refusals: ['outside_registration_window'] },
			})
		);
		await load(page);
		choose(root(), 'fee', 'extra_support');
		await settle();
		expect(alert().textContent).toBe(refused);
		expect(document.querySelector('button').getAttribute('aria-disabled')).toBe('true');
	});

	test('a logged-in person\u2019s requests carry the REST nonce (S12 N3); a guest\u2019s carry none', async () => {
		globalThis.fetch.mockResolvedValue(respond(200, extraSupport));
		await load(
			form(radios('fee', ['basic', 'extra_support']) + branch(1, 0, text('help_note')), {
				triggers: ['fee'],
				nonce: 'n0nce',
			})
		);
		choose(root(), 'fee', 'extra_support');
		await settle();
		expect(globalThis.fetch.mock.calls[0][1].headers['X-WP-Nonce']).toBe('n0nce');

		globalThis.fetch.mockClear();
		await load(page);
		choose(root(), 'fee', 'extra_support');
		await settle();
		expect(globalThis.fetch.mock.calls[0][1].headers).not.toHaveProperty('X-WP-Nonce');
	});

	test('a chain or branch the server withheld from the page is no trouble', async () => {
		await load(
			form(radios('fee', ['basic', 'extra_support']) + branch(1, 0, text('help_note')), {
				triggers: ['fee'],
			})
		);
		choose(root(), 'fee', 'extra_support');
		await settle();
		expect(alert().textContent).toBe('');
		expect(branchOf('help_note').hidden).toBe(true);
	});

	test('a swap that replaces the focused control puts the focus on the same control in the new markup', async () => {
		await load(page);
		const pro = root().querySelector('input[value="pro_a"]');
		pro.focus();
		globalThis.fetch.mockResolvedValue(
			respond(200, {
				...extraSupport,
				parts: { modules: checkboxes('modules', ['ifi_a', 'pro_a', 'pro_b']) },
			})
		);

		choose(root(), 'fee', 'extra_support');
		pro.focus();
		await settle();

		const fresh = root().querySelector('input[value="pro_a"]');
		expect(fresh).not.toBe(pro);
		expect(document.activeElement).toBe(fresh);
	});

	test('that fails leaves the form as it is and shows the failure text, until a re-fetch succeeds', async () => {
		await load(page);

		const failures = [
			['basic', Promise.reject(new TypeError('offline'))],
			['extra_support', Promise.resolve(respond(500, { message: 'x' }))],
			['basic', Promise.resolve(respond(200))],
		];
		for (const [fee, failing] of failures) {
			failing.catch(() => {});
			globalThis.fetch.mockReturnValueOnce(failing);
			choose(root(), 'fee', fee);
			await settle();
			expect(alert().textContent).toBe(FAILURE);
			expect(branchOf('supporter').hidden).toBe(true);
		}

		choose(root(), 'fee', 'extra_support');
		await settle();
		expect(alert().textContent).toBe('');
		expect(branchOf('supporter').hidden).toBe(false);
	});

	test('refused because the session ended shows the link to log in again (S15)', async () => {
		const loginUrl = 'http://example.test/wp-login.php?redirect_to=x';
		globalThis.fetch.mockResolvedValueOnce(
			respond(401, { code: 'kalaka_session_ended', message: 'Lépj be újra.', data: { status: 401 } })
		);
		await load(
			form(radios('fee', ['basic', 'extra_support']) + branch(1, 0, text('help_note')), {
				triggers: ['fee'],
				nonce: 'n0nce',
				loginUrl,
				logIn: 'Bejelentkezés',
			})
		);
		choose(root(), 'fee', 'extra_support');
		await settle();

		expect(alert().textContent).toBe('Lépj be újra. Bejelentkezés');
		expect(alert().querySelector('a').getAttribute('href')).toBe(loginUrl);
	});
});

describe('a withheld branch arriving in branches (#383)', () => {
	/** The page as served: only the `else` of withheld chain 0 shipped, at its anchor. */
	const withheldPage = form(
		radios('fee', ['basic', 'extra']) +
			anchor(0) +
			branch(0, 1, text('plain_note'), true),
		{ triggers: ['fee'] }
	);

	const answer = (fee) => ({
		availability: {
			fields: { fee: true, supporter: fee === 'extra', plain_note: fee !== 'extra' },
			chains: [fee === 'extra' ? 0 : 1],
			options: {},
			triggers: ['fee'],
			withheld: [0],
		},
		parts: {},
		branches:
			fee === 'extra'
				? { 0: branch(0, 0, text('supporter'), true) }
				: { 0: branch(0, 1, text('plain_note'), true) },
	});

	test('is put in at its anchor, hides and swaps with its else, and keeps typed answers', async () => {
		globalThis.fetch.mockResolvedValue(respond(200, answer('extra')));
		await load(withheldPage);
		expect(document.querySelector('[name="supporter"]')).toBeNull();
		type(root(), 'plain_note', 'kept');

		choose(root(), 'fee', 'extra');
		await settle();
		const supporter = document.querySelector('[name="supporter"]');
		expect(supporter).not.toBeNull();
		expect(supporter.closest('[data-kalaka-chain]').hidden).toBe(false);
		expect(supporter.disabled).toBe(false);
		expect(document.querySelector('[name="plain_note"]').value).toBe('kept');
		type(root(), 'supporter', 'typed');

		globalThis.fetch.mockResolvedValue(respond(200, answer('basic')));
		choose(root(), 'fee', 'basic');
		await settle();
		expect(supporter.closest('[data-kalaka-chain]').hidden).toBe(true);
		expect(supporter.disabled).toBe(true);
		expect(supporter.value).toBe('typed');

		// The server sends the held branch again; it is already in the page, so nothing is replaced.
		globalThis.fetch.mockResolvedValue(respond(200, answer('extra')));
		choose(root(), 'fee', 'extra');
		await settle();
		expect(root().querySelectorAll('[data-kalaka-field="supporter"]')).toHaveLength(1);
		expect(document.querySelector('[name="supporter"]')).toBe(supporter);
		expect(supporter.value).toBe('typed');
		expect(supporter.closest('[data-kalaka-chain]').hidden).toBe(false);
	});

	/** The withheld branch arrives holding `inner`; an answer-driven chain 1 after it reads its field. */
	async function arriveWith(inner, value) {
		const page = form(
			radios('fee', ['basic', 'extra']) +
				anchor(0) +
				branch(0, 1, text('plain_note'), true) +
				branch(1, 0, off(text('reads_it'))),
			{ triggers: ['fee', 'supporter'] }
		);
		const withChain = (held) => {
			const response = answer('extra');
			response.availability.chains = [0, held];
			response.availability.fields.reads_it = held === 0;
			response.branches = { 0: branch(0, 0, inner, true) };

			return response;
		};
		// The first walk had no value for the field; the second one, which has it, holds chain 1.
		globalThis.fetch
			.mockResolvedValueOnce(respond(200, withChain(null)))
			.mockResolvedValue(respond(200, withChain(0)));
		await load(page);
		choose(root(), 'fee', 'extra');
		await settle();

		// Two requests: the second carried it, so nothing is left unsent.
		expect(globalThis.fetch).toHaveBeenCalledTimes(2);
		expect(sentBody(0).answers).not.toHaveProperty('supporter');
		expect(sentBody(1).answers.supporter).toBe(value);
		const reads = document.querySelector('[name="reads_it"]');
		expect(reads.closest('[data-kalaka-chain]').hidden).toBe(false);
		expect(reads.disabled).toBe(false);
	}

	test('an inserted field opening with a value is sent in one more re-fetch', async () => {
		await arriveWith(
			text('supporter').replace('<input', '<input value="Elek"'),
			'Elek'
		);
	});

	test('an inserted unticked box is an answer too, and is sent in one more re-fetch', async () => {
		await arriveWith(consent('supporter'), false);
	});

	test('a filled field of a branch shown again is sent in one more re-fetch', async () => {
		const page = form(
			radios('fee', ['basic', 'extra']) +
				anchor(0) +
				branch(0, 1, text('plain_note'), true),
			{ triggers: ['fee', 'supporter'] }
		);
		globalThis.fetch.mockResolvedValue(respond(200, answer('extra')));
		await load(page);
		choose(root(), 'fee', 'extra');
		await settle();
		type(root(), 'supporter', 'typed');
		await settle();
		globalThis.fetch.mockResolvedValue(respond(200, answer('basic')));
		choose(root(), 'fee', 'basic');
		await settle();
		globalThis.fetch.mockClear();

		// Shown again: the request that shows it could not carry what it holds, the next one does.
		globalThis.fetch.mockResolvedValue(respond(200, answer('extra')));
		choose(root(), 'fee', 'extra');
		await settle();
		expect(globalThis.fetch).toHaveBeenCalledTimes(2);
		expect(sentBody(0).answers).not.toHaveProperty('supporter');
		expect(sentBody(1).answers.supporter).toBe('typed');
	});

	test('a withheld chain inside an answer-driven branch lands at its anchor there', async () => {
		const nested = form(
			radios('fee', ['basic', 'extra']) +
				branch(
					0,
					0,
					anchor(1) +
						branch(1, 0, off(text('inner_if'))) +
						branch(1, 1, off(text('inner_else')))
				) +
				branch(0, 1, text('outer_else'), true),
			{ triggers: ['fee'] }
		);
		const nestedAnswer = (fee) => ({
			availability: {
				fields: {
					fee: true,
					inner_if: fee === 'extra',
					inner_else: fee === 'basic',
					outer_else: fee === 'basic',
				},
				chains: fee === 'extra' ? [0, 1] : [0, 0],
				options: {},
				triggers: ['fee'],
				withheld: [1],
			},
			parts: {},
			branches: {
				1:
					fee === 'extra'
						? branch(1, 1, text('inner_else'), true)
						: branch(1, 0, text('inner_if'), true),
			},
		});
		globalThis.fetch.mockResolvedValue(respond(200, nestedAnswer('extra')));
		await load(nested);
		expect(document.querySelector('[name="inner_else"]')).not.toBeNull();

		globalThis.fetch.mockResolvedValue(respond(200, nestedAnswer('basic')));
		choose(root(), 'fee', 'basic');
		await settle();
		// The branch that just landed shows; the one reported held before is hidden with its sibling.
		expect(
			document.querySelector('[name="inner_if"]').closest('[data-kalaka-chain]').hidden
		).toBe(false);
		expect(
			document.querySelector('[name="inner_else"]').closest('[data-kalaka-chain]').hidden
		).toBe(true);
	});

	test('an outer withheld branch lands with its inner anchor and held branch, without duplicates', async () => {
		const outer = form(
			radios('fee', ['basic', 'extra']) +
				anchor(0) +
				branch(0, 1, text('outer_else'), true),
			{ triggers: ['fee'] }
		);
		const innerElse = branch(1, 1, text('inner_else'), true);
		globalThis.fetch.mockResolvedValue(
			respond(200, {
				availability: {
					fields: { fee: true, inner_else: true, inner_if: false, outer_else: false },
					chains: [0, 1],
					options: {},
					triggers: ['fee'],
					withheld: [0, 1],
				},
				parts: {},
				branches: {
					0: branch(0, 0, anchor(1) + innerElse, true),
					1: innerElse,
				},
			})
		);
		await load(outer);

		choose(root(), 'fee', 'extra');
		await settle();

		expect(root().querySelectorAll('[data-kalaka-field="inner_else"]')).toHaveLength(1);
		expect(root().querySelectorAll('[data-kalaka-branch-anchor="1"]')).toHaveLength(1);
		expect(document.querySelector('[name="inner_else"]').disabled).toBe(false);
	});

	test('inserted fields get their swapped event and ticks, affixes measured', async () => {
		const swapped = [];
		document.addEventListener('kalaka:field-swapped', (event) => {
			swapped.push([
				event.target.getAttribute('data-kalaka-field'),
				event.detail.chosen,
			]);
		});
		const offerChecked = checkboxes('offer', ['a', 'b']).replace(
			'value="a"',
			'value="a" checked'
		);
		const amount = field(
			'amount',
			'<div class="kalaka-number"><span class="kalaka-number__prefix">Ft</span><input type="number" name="amount"></div>'
		);
		globalThis.fetch.mockResolvedValue(
			respond(200, {
				availability: {
					fields: { fee: true, offer: true, amount: true },
					chains: [0],
					options: {},
					triggers: ['fee'],
					withheld: [0],
				},
				parts: {},
				branches: { 0: branch(0, 0, offerChecked + amount, true) },
			})
		);
		await load(withheldPage);

		choose(root(), 'fee', 'extra');
		await settle();

		expect(swapped).toContainEqual(['offer', ['a']]);
		expect(document.querySelector('input[value="a"]').checked).toBe(true);
		const wrapper = document.querySelector('[data-kalaka-field="amount"] .kalaka-number');
		expect(wrapper.style.getPropertyValue('--kalaka-number-prefix-room')).toBe('12px');
	});

	test('the account login button inside an inserted branch opens the login window', async () => {
		const opened = jest.fn(() => ({}));
		window.open = opened;
		const accountButton =
			'<div class="kalaka-account" data-kalaka-account="out"><p><button type="button" data-kalaka-account-login data-wp-on--click="actions.logIn">Bejelentkezés</button></p></div>';
		globalThis.fetch.mockResolvedValue(
			respond(200, {
				availability: {
					fields: { fee: true },
					chains: [0],
					options: {},
					triggers: ['fee'],
					withheld: [0],
				},
				parts: {},
				branches: { 0: branch(0, 0, accountButton, true) },
			})
		);
		await load(
			form(radios('fee', ['basic', 'extra']) + anchor(0), {
				triggers: ['fee'],
				account: {
					url: 'http://example.test/wp-login.php?kalaka_form=12',
					nonceUrl: 'http://example.test/wp-admin/admin-ajax.php?action=rest-nonce',
					page: 'http://example.test/form',
					loggedIn: false,
					error: 'Hiba',
				},
			})
		);

		choose(root(), 'fee', 'extra');
		await settle();
		document.querySelector('[data-kalaka-account-login]').click();

		expect(opened).toHaveBeenCalledTimes(1);
		expect(opened.mock.calls[0][0]).toContain('popup=1');
	});

	test('a refused submit naming a field not in the page re-fetches it in with its message', async () => {
		globalThis.fetch
			.mockResolvedValueOnce(
				respond(400, {
					code: 'kalaka_invalid_answers',
					message: 'Néhány válasz hiányzik.',
					data: { status: 400, fields: { supporter: 'Hiba' } },
				})
			)
			.mockResolvedValue(respond(200, answer('extra')));
		await load(form(radios('fee', ['basic', 'extra']) + anchor(0), { triggers: ['fee'] }));

		submit(root());
		await settle();
		await settle();

		expect(globalThis.fetch.mock.calls[1][0]).toBe(AVAILABILITY_URL);
		const slot = document.querySelector(
			'[data-kalaka-field="supporter"] .kalaka-field__error'
		);
		expect(slot.textContent).toBe('Hiba');
		expect(document.activeElement).toBe(document.querySelector('[name="supporter"]'));
	});

	test('a page check naming a field not in the page re-fetches it in with its message', async () => {
		const base = {
			fields: { fee: true, supporter: true, note: true },
			chains: [0],
			options: {},
			triggers: ['fee'],
			pages: [true, true],
			errors: { supporter: 'Hiba' },
		};
		globalThis.fetch
			.mockResolvedValueOnce(
				respond(200, { availability: base, parts: {}, branches: {} })
			)
			.mockResolvedValue(
				respond(200, {
					availability: base,
					parts: {},
					branches: { 0: branch(0, 0, text('supporter'), true) },
				})
			);
		await load(
			form(
				formPage(0, radios('fee', ['basic', 'extra']) + anchor(0)) +
					formPage(1, text('note')),
				{ triggers: ['fee'], pages: [true, true] }
			)
		);

		document.querySelector('[data-kalaka-next]').click();
		await settle();
		await settle();

		expect(globalThis.fetch).toHaveBeenCalledTimes(2);
		const slot = document.querySelector(
			'[data-kalaka-field="supporter"] .kalaka-field__error'
		);
		expect(slot.textContent).toBe('Hiba');
		expect(document.querySelector('[data-kalaka-page="0"]').hidden).toBe(false);
	});
});

// Owner ruling (2026-11-13): one request in flight per form; changes meanwhile coalesce into one follow-up.
describe('rapid changes of triggers', () => {
	/** A fetch whose answers the test releases one by one, counting the requests that run at once. */
	function gate() {
		const waiting = [];
		const state = { running: 0, most: 0 };
		globalThis.fetch = jest.fn(
			() =>
				new Promise((resolve) => {
					state.running++;
					state.most = Math.max(state.most, state.running);
					waiting.push(() => {
						state.running--;
						resolve(respond(200, extraSupport));
					});
				})
		);
		const release = async () => {
			waiting.shift()();
			await settle();
		};

		return { state, release, waiting };
	}

	test('never send two requests at once, and send at most one follow-up with the latest answers', async () => {
		await load(page);
		const { state, release, waiting } = gate();

		choose(root(), 'fee', 'extra_support');
		choose(root(), 'fee', 'basic');
		choose(root(), 'fee_reason', 'needs_help');
		choose(root(), 'fee', 'extra_support');
		await settle();
		expect(globalThis.fetch).toHaveBeenCalledTimes(1);

		await release();
		expect(globalThis.fetch).toHaveBeenCalledTimes(2);
		expect(sentBody(1).answers).toMatchObject({
			fee: 'extra_support',
			fee_reason: 'needs_help',
		});

		await release();
		expect(waiting).toHaveLength(0);
		expect(globalThis.fetch).toHaveBeenCalledTimes(2);
		expect(state.most).toBe(1);
		expect(root().getAttribute('aria-busy')).toBeNull();
	});

	test('with no change while it runs, one request is all', async () => {
		await load(page);
		const { state, release } = gate();

		choose(root(), 'fee', 'extra_support');
		await settle();
		await release();

		expect(globalThis.fetch).toHaveBeenCalledTimes(1);
		expect(state.most).toBe(1);
	});

	test('a click on Küldés while a re-fetch runs waits for it and then sends what shows', async () => {
		await load(page);
		const { state, release } = gate();

		choose(root(), 'fee', 'extra_support');
		submit(root());
		submit(root());
		await settle();
		expect(globalThis.fetch).toHaveBeenCalledTimes(1);

		await release();
		expect(globalThis.fetch).toHaveBeenCalledTimes(2);
		expect(globalThis.fetch.mock.calls[1][0]).not.toBe(AVAILABILITY_URL);
		expect(sentBody(1).token).toBeDefined();
		expect(state.most).toBe(1);
	});
});

describe('a field that stops showing after a re-fetch (N2)', () => {
	const hideable = form(radios('fee', ['on', 'off']) + text('note'), {
		triggers: ['fee'],
	});
	const slot = () =>
		document.querySelector(
			'[data-kalaka-field="note"] .kalaka-field__error'
		);
	const control = () => document.querySelector('[name="note"]');
	const answer = (noteShows) =>
		respond(200, {
			availability: {
				fields: { fee: true, note: noteShows },
				chains: [],
				options: {},
				triggers: ['fee'],
			},
			parts: {},
		});

	test('loses its message, so a stale one never comes back when it shows again', async () => {
		globalThis.fetch.mockResolvedValueOnce(
			respond(400, {
				code: 'kalaka_invalid_answers',
				message: 'Néhány válasz hiányzik.',
				data: { status: 400, fields: { note: 'Hiba' } },
			})
		);
		await load(hideable);
		submit(root());
		await settle();
		expect(slot().textContent).toBe('Hiba');

		globalThis.fetch.mockResolvedValueOnce(answer(false));
		choose(root(), 'fee', 'off');
		await settle();
		expect(control().disabled).toBe(true);
		expect(slot().textContent).toBe('');
		expect(slot().hidden).toBe(true);

		globalThis.fetch.mockResolvedValueOnce(answer(true));
		choose(root(), 'fee', 'on');
		await settle();
		expect(control().disabled).toBe(false);
		expect(slot().textContent).toBe('');
	});
});
