/* global __dirname */
import { readFileSync } from 'node:fs';
import { join } from 'node:path';

/**
 * S15 (UX review 9): the registration page's script, `SignUpPage::FOCUS_SCRIPT`, read from the PHP source and
 * run on WordPress's registration markup.
 */
function script() {
	const source = readFileSync(
		join(__dirname, '../../src/Registrations/Account/SignUpPage.php'),
		'utf8'
	);
	const constant = source.match(/FOCUS_SCRIPT = ([\s\S]*?);\n/)[1];

	return [...constant.matchAll(/'([^']*)'/g)].map((part) => part[1]).join('');
}

function run(markup) {
	document.body.innerHTML = markup;
	new Function(script())();
	window.dispatchEvent(new Event('load'));

	return document.getElementById('user_email');
}

const field = '<form id="registerform"><input type="email" id="user_email"></form>';

test('with WordPress’s error, the e-mail field is invalid, described by the error and focused', () => {
	const email = run(`<div id="login_error">Hiba</div>${field}`);

	expect(email.getAttribute('aria-invalid')).toBe('true');
	expect(email.getAttribute('aria-describedby')).toBe('login_error');
	expect(document.activeElement).toBe(email);
});

/** A return-page script constant (`RETURN_SCRIPT` / `POPUP_RETURN_SCRIPT`), read from the PHP source. */
function returnScript(name) {
	const source = readFileSync(
		join(__dirname, '../../src/Registrations/Account/SignUpPage.php'),
		'utf8'
	);
	const constant = source.match(new RegExp(name + ' = ([\\s\\S]*?);\\n'))[1];

	return [...constant.matchAll(/'([^']*)'/g)].map((part) => part[1]).join('');
}

/** [UNAPPROVED N2201] The popup return page with no opener (severed by the provider page): it still
 * tells the form on its channel and in localStorage, carrying only the form ID, and tries to close. */
test('the popup return page tells the form without an opener, then tries to close', () => {
	const posted = [];
	globalThis.BroadcastChannel = class {
		constructor(name) {
			this.name = name;
		}

		postMessage(data) {
			posted.push({ name: this.name, data });
		}

		close() {}
	};
	const close = jest.fn();
	window.close = close;
	window.localStorage.clear();
	document.body.innerHTML =
		'<p class="message" data-kalaka-return-line hidden>x</p>' +
		'<p class="submit"><button type="button" data-kalaka-return-close hidden>x</button></p>';

	new Function(returnScript('POPUP_RETURN_SCRIPT').replace('%d', '7'))();

	expect(posted).toEqual([
		{ name: 'kalaka-account-7', data: { kalaka: 'account', form: 7 } },
	]);
	expect(
		JSON.parse(window.localStorage.getItem('kalaka-account-7'))
	).toMatchObject({ kalaka: 'account', form: 7 });
	expect(close).toHaveBeenCalled();
	delete globalThis.BroadcastChannel;
	window.localStorage.clear();
});

/** [UNAPPROVED N2201] With an opener, the return page still tells it by postMessage to this origin,
 * and tells the channel too; the window then goes to the form's page when it stays open. */
test('the return page tells its opener by postMessage and the channel with it', () => {
	const told = jest.fn();
	Object.defineProperty(window, 'opener', {
		configurable: true,
		value: {
			location: { origin: window.location.origin },
			postMessage: told,
		},
	});
	window.localStorage.clear();
	document.body.innerHTML = '';
	jest.useFakeTimers();

	const page = JSON.stringify('http://example.test/jelentkezes/');
	new Function(
		returnScript('RETURN_SCRIPT')
			.replace('%s', page)
			.replace('%d', '7')
	)();

	expect(told).toHaveBeenCalledWith(
		{ kalaka: 'account', form: 7 },
		window.location.origin
	);
	expect(
		JSON.parse(window.localStorage.getItem('kalaka-account-7'))
	).toMatchObject({ kalaka: 'account', form: 7 });
	Object.defineProperty(window, 'opener', {
		configurable: true,
		value: null,
	});
	jest.useRealTimers();
	window.localStorage.clear();
});

test('without an error, the e-mail field is only focused', () => {
	const email = run(field);

	expect(email.hasAttribute('aria-invalid')).toBe(false);
	expect(email.hasAttribute('aria-describedby')).toBe(false);
	expect(document.activeElement).toBe(email);
});
