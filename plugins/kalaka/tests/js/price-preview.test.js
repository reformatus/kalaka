import { form, load, respond, settle, text, type } from './helpers';

/** The price preview block's part key (`Api\PricePreview::BLOCK`, S75). */
const PREVIEW_KEY = 'kalaka/price-preview';

/** The block as the server renders it: the one wrapper with `kalaka-money` and the marker. */
const preview = (amount) =>
	`<div class="kalaka-money kalaka-field" data-kalaka-preview><p>Fizetendő összeg: ${amount}</p></div>`;

const page = form(preview('10 000 Ft') + text('name'), { triggers: ['name'] });

const answer = {
	availability: {
		fields: { name: true },
		chains: [],
		options: {},
		triggers: ['name'],
	},
	parts: { [PREVIEW_KEY]: preview('20 000 Ft') },
};

beforeEach(() => {
	globalThis.fetch = jest.fn().mockResolvedValue(respond(200, answer));
});

const previewOf = () => document.querySelector('[data-kalaka-preview]');

test('the re-fetch swaps the preview block for the server markup, with the same wrapper', async () => {
	await load(page);
	expect(previewOf().classList.contains('kalaka-money')).toBe(true);
	expect(previewOf().textContent).toContain('10 000 Ft');

	type(document.querySelector('form'), 'name', 'Teszt Elek');
	await settle();

	expect(previewOf().classList.contains('kalaka-money')).toBe(true);
	expect(previewOf().textContent).toContain('20 000 Ft');
	expect(previewOf().getAttribute('style')).toBeNull();
});

test('the empty preview the server sends before a tier is chosen swaps in the full one', async () => {
	// No tier chosen yet: the server sends the wrapper alone, hidden and with no `kalaka-money`.
	const empty = form('<div data-kalaka-preview hidden></div>' + text('name'), { triggers: ['name'] });
	await load(empty);
	expect(previewOf().hidden).toBe(true);
	expect(previewOf().classList.contains('kalaka-money')).toBe(false);

	type(document.querySelector('form'), 'name', 'Teszt Elek');
	await settle();

	expect(previewOf().hidden).toBe(false);
	expect(previewOf().classList.contains('kalaka-money')).toBe(true);
	expect(previewOf().textContent).toContain('20 000 Ft');
});
