/**
 * The script of the embed block (events-and-forms.md, "Forms implementation" and "Conditions"): holds no
 * condition. When the answer of a trigger (a field a condition reads) changes, it re-fetches what the form
 * shows for the current answers and applies it: the controls of the fields that do not show are disabled,
 * the branch of each chain that shows is shown and the others hidden, and the re-rendered choice fields
 * replace their old markup. A withheld chain's held branch arrives in the answer's `branches`
 * (events-and-forms.md, "Conditions"): it is put in at the chain's inert anchor
 * (`[data-kalaka-branch-anchor]`) only when that chain+branch is not in the page yet, and stays there,
 * hidden and disabled by the toggling, so what was typed in it survives hide/show and if/else swaps.
 * It reads the answers and sends them with the form's version and the page's
 * submit token, which the server renders into a hidden field and which makes a repeated send answer like
 * the first one.
 *
 * Every answer stays in the browser while the page is open (owner ruling 5): what was typed in a hidden
 * branch stays in its disabled control, and a ticked option that stops being offered is remembered and
 * ticked again when it is offered again. Only the fields that show, with their offered options, are sent.
 * Nothing is kept across a reload by the script itself; a draft's answers survive in the draft (below).
 * At start-up it re-fetches only when the browser holds an answer of a trigger other than the one the page
 * opened with (`opened` in the page's context), as one the browser restored.
 *
 * A multi-page form ((#167, MP-4, MP-9, MP-11)) renders every page hidden; the script shows the
 * current one. Tovább re-fetches with the current page, which answers with that page's errors; with none
 * it moves to the next page that shows. Vissza moves to the previous page that shows. The browser's Back
 * button moves between the pages it went through. A terminal page has neither Tovább nor Küldés; it has
 * Vissza unless the server sent the person there by refusing a submit. A load opens on the page the draft
 * was left on (`draftPage`, #400) when it shows and is not terminal — else the nearest earlier page that
 * shows and is not terminal, else the first page — so logging in from a later page returns there
 * (on every load, not only after a login); a move to another page saves the draft at
 * once with the new page (below), and with no answers when nothing was typed since the last save, so a
 * stale tab's move never overwrites a newer tab's answers.
 *
 * While a re-fetch, a page check or a send runs, the form is `aria-busy` (dimmed, its fields take no
 * pointer input, by `view.css`) and its buttons `aria-disabled`, though they still take clicks; after 2
 * seconds a spinner shows over it. A failed re-fetch
 * leaves the form out of date: it cannot move on or be sent, and a click on Tovább or Küldés re-runs the
 * re-fetch.
 *
 * One request runs per form at a time (`refetch()`): changes made while a re-fetch runs are coalesced into
 * one follow-up with the latest answers, and only the answer to a request sent after the last change is
 * applied. A click on Tovább or Küldés while a re-fetch runs (the click that blurs a changed field) is not
 * lost: Tovább's page check takes the place of the follow-up, and Küldés waits for the re-fetch and sends.
 * Vissza is ignored while busy. A second Tovább, or Enter, during a page check is ignored too: the running
 * check already moves on.
 *
 * A request refused because the person's session ended (S15, `kalaka_session_ended`) shows its own message
 * with the page's link to log in again, not the system failure text. A send refused by the rate limit (S14,
 * `kalaka_rate_limited`) shows its own message, or its code while that is empty.
 *
 * The account block (S15, owner ruling 2026-11-18; `Engine\AccountMarkup`) opens WordPress's login page in a
 * window of its own (`window.open` in the click; a new tab on phones). A login or sign-up there lands on the
 * return page, which tells this page (`postMessage`, same origin only) and closes itself. A provider page's
 * `Cross-Origin-Opener-Policy` can sever `window.opener` on the way ([UNAPPROVED N2201]), so the return
 * page also tells this page on a same-origin `BroadcastChannel` named for this form (with a `localStorage`
 * `storage`-event fallback, the same channel name as its key; only this form's channel is heard, the
 * message carries only the form ID, and the form reads its state as after any message). The form then reads
 * its new REST nonce from WordPress (`admin-ajax.php?action=rest-nonce`, which answers only someone logged in)
 * and re-fetches with the block re-rendered: the block shows who is logged in, and an empty contact email
 * gets the account's address. Nothing typed is lost or overwritten. A page opened as a guest that holds a
 * guest draft is the exception: its waiting save goes out first, as the guest, and the page reloads once, so
 * the claim the next load runs asks the person when the account's own draft differs (`DraftHandoff`, S74); a
 * reload is also the answer to a save refused as from before a claim (N1910, N1911). If no message comes
 * (the window's opener was gone), the form checks again whenever it regains focus or becomes visible while
 * it waits for a login; a login window seen closed (`window.closed`) ends the wait after one last check.
 * A send waits for that check, so nobody logged in sends as a guest. When the session ends, the login window
 * opens (or its link, where the browser blocks it) and the refused request is retried after the login. In
 * `mandatory` mode the block's error shows under it when „Tovább” or „Küldés” is refused for the account.
 */

import { store, getContext, getElement, withSyncEvent } from '@wordpress/interactivity';
import { readAnswer } from './answers';
import {
	BAD_NUMBER,
	firstBadNumber,
	guardNumberSeparators,
	guardNumberWheel,
	measureNumberAffixes,
} from './number';
import { reloadPage } from './page';
import { guardSingleChoiceClearing } from './clearing';
import { uncoverFormTop } from './scroll';

// A focused number field never changes on the mouse wheel (topic 7), and its affixes get the room they
// need (A3).
guardNumberWheel();
guardNumberSeparators(document, (control, message) => {
	const key = control.closest('[data-kalaka-field]')?.getAttribute('data-kalaka-field');
	const form = control.closest('form');
	if (key !== undefined && key !== null && form !== null) {
		showFieldMessages(form, { [key]: message });
	}
}, (control) => {
	const wrapper = control.closest('[data-kalaka-field]');
	if (wrapper !== null) {
		clearFieldMessage(wrapper);
	}
});
measureNumberAffixes();
window.addEventListener('resize', () => measureNumberAffixes());
document.fonts?.ready?.then(() => measureNumberAffixes());

/**
 * What each form on the page started from (its context and its submit token), with its state: the
 * re-fetch running (`run`, its promise), whether the answers changed while it ran (`dirty`), the page it
 * checks, the requests running, whether a send runs or waits, whether the form is out of date, the current
 * page, the pages that show, the remembered ticks and the timer of the spinner.
 */
const forms = new WeakMap();

/**
 * The event a re-rendered field's new wrapper gets once it is in place, with the values it was ticked with
 * (`detail.chosen`, in the order they were ticked in or held), for a field type's own script.
 */
export const SWAPPED = 'kalaka:field-swapped';

/**
 * The price preview block's key in the re-fetch's `parts` (S75, `Api\PricePreview::BLOCK`): it is not a field,
 * so its markup replaces the block whose wrapper carries `data-kalaka-preview`.
 */
const PRICE_PREVIEW = 'kalaka/price-preview';

/** Kaláka's own error codes: only their messages are shown as they come. */
const OWN_CODE = /^kalaka_/;

/**
 * The refusal of a request whose session ended (S15, `FormRoutes::SESSION_ENDED`): the person was logged out
 * meanwhile, say by setting the password on another device. A retry never helps; logging in again does.
 */
const SESSION_ENDED = 'kalaka_session_ended';

/**
 * The refusal of a draft save from before a claim changed the draft (`VersionConflict`): the page's answers are
 * older than the draft. Another 409 (an edited form, `kalaka_form_outdated`) does not end the autosave.
 */
const VERSION_CONFLICT = 'kalaka_version_conflict';

/**
 * The refusal of a send over the rate limit (S14, `RateLimited`): too many sends from this person or
 * address in a short time. It shows its own message, or its code while the message is empty; the answers
 * stay, and a later send may go through.
 */
const RATE_LIMITED = 'kalaka_rate_limited';

/** The account block's error in a re-fetch's `errors` (`AccountMarkup::ERROR_KEY`). */
const ACCOUNT_KEY = 'kalaka/account';

/** The return page's message (`SignUpPage::RETURN_SCRIPT`). */
const ACCOUNT_MESSAGE = 'account';

/** WordPress's nonces: 10 hexadecimal characters. */
const NONCE = /^[0-9a-f]{10}$/;

/** How long a request runs before the spinner shows. */
export const SPINNER_DELAY = 2000;

/** How long the answers rest before the autosave keeps them (S74). */
export const DRAFT_DELAY = 3000;

/** How long the claim notice's live region waits for its text, so a screen reader announces it (S74). */
export const CLAIM_NOTICE_DELAY = 300;

function plain(data) {
	return JSON.parse(JSON.stringify(data));
}

function sendButton(form) {
	return form.querySelector('button[type="submit"]');
}

function nextButton(form) {
	return form.querySelector('[data-kalaka-next]');
}

function backButton(form) {
	return form.querySelector('[data-kalaka-back]');
}

function buttonsOf(form) {
	return [sendButton(form), nextButton(form), backButton(form)].filter(
		(element) => element !== null
	);
}

function alertOf(form) {
	return form.querySelector('[data-kalaka-alert]');
}

function spinnerOf(form) {
	return form.querySelector('[data-kalaka-spinner]');
}

function statusOf(form) {
	return form.querySelector('[data-kalaka-status]');
}

function accountOf(form) {
	return form.querySelector('[data-kalaka-account]');
}

function slotOf(wrapper) {
	return wrapper.querySelector('.kalaka-field__error');
}

function controlsOf(wrapper) {
	return [...wrapper.querySelectorAll('input, select, textarea')];
}

function wrapperOf(form, key) {
	return (
		[...form.querySelectorAll('[data-kalaka-field]')].find(
			(wrapper) => wrapper.getAttribute('data-kalaka-field') === key
		) ?? null
	);
}

/** Whether the field shows: it is in no hidden branch and not all of its controls are disabled. */
function shows(wrapper) {
	const controls = controlsOf(wrapper);

	return (
		wrapper.closest('[data-kalaka-chain][hidden]') === null &&
		controls.length > 0 &&
		!controls.every((control) => control.disabled)
	);
}

/**
 * Whether the field sits in a branch that holds and on a page the server says shows: where un-hiding it would
 * show it.
 */
function placed(wrapper) {
	if (wrapper.closest('[data-kalaka-chain][hidden]') !== null) {
		return false;
	}
	const form = wrapper.closest('form');
	const page = pageOf(wrapper);
	if (form === null || page === null) {
		return true;
	}
	const started = forms.get(form);

	return started !== undefined && started.pages?.[page] === true;
}

/**
 * Whether the wrapper is a choice field none of whose options is offered: the server renders it hidden and
 * marked (`data-kalaka-no-options`), and counts it as shown, so a required one refuses Next and the submit.
 */
function noOptions(wrapper) {
	return wrapper.hasAttribute('data-kalaka-no-options');
}

/** A no-options field in a place that shows: the field a refusal may put back on the page with its message. */
function silent(wrapper) {
	return noOptions(wrapper) && placed(wrapper);
}

/**
 * What takes the focus of a no-options field, which has no control: its `fieldset`, named by its legend. Null
 * for any other field.
 */
function noOptionsTarget(wrapper) {
	return noOptions(wrapper) ? wrapper.querySelector('fieldset') : null;
}

/** Moves the focus to an element that is not focusable by itself, such as the message area. */
function focusOn(element, options = {}) {
	if (element === null || element === undefined) {
		return;
	}
	if (!element.hasAttribute('tabindex')) {
		element.setAttribute('tabindex', '-1');
	}
	element.focus(options);
}

function isBusy(started) {
	return started.running > 0 || started.sending;
}

/**
 * Sets the form's `aria-busy`, its buttons' `aria-disabled` and the spinner from its state: the spinner
 * shows once the form has been busy for `SPINNER_DELAY`.
 */
function reflect(form) {
	const started = forms.get(form);
	const busy = isBusy(started);
	if (busy) {
		form.setAttribute('aria-busy', 'true');
		if (started.timer === null && spinnerOf(form)?.hidden !== false) {
			started.timer = setTimeout(() => {
				started.timer = null;
				form.setAttribute('data-kalaka-slow', '');
				const spinner = spinnerOf(form);
				if (spinner !== null) {
					spinner.hidden = false;
				}
				// Inserted into the live region, so a screen reader announces it.
				const status = statusOf(form);
				if (status !== null) {
					status.textContent =
						status.getAttribute('data-kalaka-loading') ?? '';
				}
			}, SPINNER_DELAY);
		}
	} else {
		form.removeAttribute('aria-busy');
		if (started.timer !== null) {
			clearTimeout(started.timer);
			started.timer = null;
		}
		form.removeAttribute('data-kalaka-slow');
		const spinner = spinnerOf(form);
		if (spinner !== null) {
			spinner.hidden = true;
		}
		const status = statusOf(form);
		if (status !== null) {
			status.textContent = '';
		}
	}
	const blocked = busy || started.stale;
	for (const button of buttonsOf(form)) {
		if (blocked) {
			button.setAttribute('aria-disabled', 'true');
		} else {
			button.removeAttribute('aria-disabled');
		}
	}
}

/**
 * The answers of the fields that show, on every page that shows: a field whose controls are all disabled
 * does not show, and is neither sent nor validated; what was typed in it stays.
 *
 * @param {HTMLFormElement} form
 * @return {Object} The answers by key.
 */
function answersOf(form) {
	const answers = {};
	for (const wrapper of form.querySelectorAll('[data-kalaka-field]')) {
		const controls = controlsOf(wrapper);
		if (
			controls.length === 0 ||
			controls.every((control) => control.disabled)
		) {
			continue;
		}
		const key = wrapper.getAttribute('data-kalaka-field');
		const answer = readAnswer(wrapper, key);
		if (answer.present) {
			answers[key] = answer.value;
		}
	}

	return answers;
}

function isChoice(control) {
	return control.type === 'radio' || control.type === 'checkbox';
}

/**
 * Remembers the ticks of a choice field after a change (owner ruling 5): the ticked options, and the
 * remembered ones that the field does not offer now, which are ticked again when they are offered again.
 */
function remember(form, key) {
	const started = forms.get(form);
	const wrapper = wrapperOf(form, key);
	if (wrapper === null) {
		return;
	}
	const choices = controlsOf(wrapper).filter(isChoice);
	if (choices.length === 0) {
		return;
	}
	const offered = choices.map((control) => control.value);
	const ticked = choices
		.filter((control) => control.checked)
		.map((control) => control.value);
	const radio = choices[0].type === 'radio';
	const earlier = started.ticks.get(key) ?? [];
	const kept = radio
		? ticked.length > 0
			? []
			: earlier.filter((value) => !offered.includes(value))
		: earlier.filter((value) => !offered.includes(value));
	// Ticked first, in document order (a ranking's order), then the remembered ones not offered now (S44).
	started.ticks.set(key, [...ticked, ...kept]);
}

/**
 * The re-rendered field in place of the old one, with the remembered options ticked, and the focus, when
 * the old field held it, on the same control (by name and value) in the new markup.
 */
/**
 * The price preview block's wrapper in place of the old one (S75): the server renders it for the answers as
 * they are now, so a re-fetch keeps it current. It holds no control, so no focus or tick is kept.
 */
function swapPreview(form, html) {
	// One preview per page, so a multi-page form may hold several: each gets its own copy.
	for (const old of form.querySelectorAll('[data-kalaka-preview]')) {
		const template = document.createElement('template');
		template.innerHTML = html;
		const fresh = template.content.firstElementChild;
		if (fresh !== null) {
			old.replaceWith(fresh);
		}
	}
}

function swap(form, key, html) {
	const started = forms.get(form);
	const old = wrapperOf(form, key);
	if (old === null) {
		return;
	}
	const answer = readAnswer(old, key);
	const chosen =
		started.ticks.get(key) ??
		[answer.present ? answer.value : []].flat();
	const active = document.activeElement;
	const focused =
		active !== null && old.contains(active)
			? { name: active.getAttribute('name'), value: active.value }
			: null;

	const template = document.createElement('template');
	template.innerHTML = html;
	const choices = [...template.content.querySelectorAll('input')].filter(
		isChoice
	);
	const radio = choices.length > 0 && choices[0].type === 'radio';
	// A radio group takes the latest remembered value it offers; checkboxes every remembered one.
	const offered = choices.map((control) => control.value);
	const last = [...chosen]
		.reverse()
		.find((value) => offered.includes(value));
	for (const control of choices) {
		control.checked = radio
			? control.value === last
			: chosen.includes(control.value);
	}
	old.replaceWith(template.content);
	// A field type with a script of its own (the module ranking, S44) wires the new markup and orders it.
	wrapperOf(form, key)?.dispatchEvent(
		new window.CustomEvent(SWAPPED, { bubbles: true, detail: { chosen: [...chosen] } })
	);

	if (focused !== null) {
		const fresh = wrapperOf(form, key);
		const controls = fresh === null ? [] : controlsOf(fresh);
		const same =
			controls.find(
				(control) =>
					control.getAttribute('name') === focused.name &&
					control.value === focused.value
			) ??
			controls.find(
				(control) => control.getAttribute('name') === focused.name
			);
		same?.focus();
	}
}

/**
 * Puts each received withheld branch in at its chain's anchor, in the order received (outer chains,
 * whose numbers come first, before the chains inside them, so an inner branch's anchor is there when
 * its turn comes), unless that chain+branch is already in the form: a branch once received stays, and
 * is only hidden or disabled by the toggling, never replaced, so typed answers survive. The anchor
 * itself (an inert template) stays, for the chain's other branches to land after it later.
 *
 * @param {HTMLFormElement} form
 * @param {Object} branches chain number → the held branch's markup (`branches`)
 * @return {Element[]} the branch roots put in, in order
 */
function insertBranches(form, branches) {
	const roots = [];
	if (branches === null || typeof branches !== 'object') {
		return roots;
	}
	for (const html of Object.values(branches)) {
		if (typeof html !== 'string') {
			continue;
		}
		const template = document.createElement('template');
		template.innerHTML = html;
		const root = template.content.firstElementChild;
		if (root === null) {
			continue;
		}
		const chain = root.getAttribute('data-kalaka-chain');
		const branch = root.getAttribute('data-kalaka-branch');
		if (chain === null || branch === null) {
			continue;
		}
		if (
			form.querySelector(
				`[data-kalaka-chain="${chain}"][data-kalaka-branch="${branch}"]`
			) !== null
		) {
			continue;
		}
		const anchor = form.querySelector(
			`[data-kalaka-branch-anchor="${chain}"]`
		);
		if (anchor === null) {
			continue;
		}
		anchor.after(root);
		roots.push(root);
	}

	return roots;
}

/**
 * Does for the fields of a branch just put in what a page load does for its own: measures the number
 * affixes, remembers the ticks the server rendered in (a draft restore), wires any interactivity
 * directive inside it (the account block's login button: inserted markup is not hydrated, so its
 * `data-wp-on--click` never binds), and gives each field wrapper the `kalaka:field-swapped` event a
 * field type with a script of its own wires itself by (the ranking). A field this same answer also
 * re-rendered through `parts` was already swapped (and swapped-evented) by `swap()`; it is only
 * remembered here, never wired twice.
 *
 * @param {HTMLFormElement} form
 * @param {Element[]} roots the branch roots `insertBranches()` put in
 * @param {Set<string>} swappedKeys the field keys `parts` swapped in this answer
 */
function initInserted(form, roots, swappedKeys) {
	if (roots.length === 0) {
		return;
	}
	measureNumberAffixes();
	const started = forms.get(form);
	for (const root of roots) {
		for (const button of root.querySelectorAll(
			'[data-kalaka-account-login]'
		)) {
			button.addEventListener('click', () => beginLogin(form));
		}
		for (const wrapper of root.querySelectorAll('[data-kalaka-field]')) {
			const key = wrapper.getAttribute('data-kalaka-field');
			remember(form, key);
			if (key === null || swappedKeys.has(key)) {
				continue;
			}
			wrapper.dispatchEvent(
				new window.CustomEvent(SWAPPED, {
					bubbles: true,
					detail: { chosen: [...(started?.ticks.get(key) ?? [])] },
				})
			);
		}
	}
}

/**
 * Applies what the server answered: the withheld branches put in, the re-rendered fields, then the
 * fields that show, then the branch of each chain that shows, then the pages that show. A chain,
 * branch or page the server withheld from the page is not there to show; nothing else depends on it.
 *
 * @param {HTMLFormElement} form
 * @param {{availability: Object, parts: Object, branches: Object}} answer
 */
function apply(form, { availability, parts, branches }) {
	const started = forms.get(form);
	const inserted = insertBranches(form, branches);
	const swappedKeys = new Set();
	for (const [key, html] of Object.entries(parts ?? {})) {
		if (typeof html !== 'string') {
			continue;
		}
		if (key === PRICE_PREVIEW) {
			swapPreview(form, html);
		} else {
			swap(form, key, html);
			swappedKeys.add(key);
		}
	}
	for (const [key, show] of Object.entries(availability.fields ?? {})) {
		const wrapper = wrapperOf(form, key);
		for (const control of wrapper === null ? [] : controlsOf(wrapper)) {
			control.disabled = show !== true;
		}
	}
	const chains = Array.isArray(availability.chains)
		? availability.chains
		: [];
	for (const branch of form.querySelectorAll('[data-kalaka-chain]')) {
		const chain = Number(branch.getAttribute('data-kalaka-chain'));
		const index = Number(branch.getAttribute('data-kalaka-branch'));
		branch.hidden = chains[chain] !== index;
	}
	if (Array.isArray(availability.pages) && hasPages(started)) {
		started.pages = availability.pages;
		showButtons(form);
	}
	// A field that no longer shows loses its message, so a stale one never comes back with it; clearing a
	// no-options field's message also puts it back to the hidden wrapper the server rendered
	// (events-and-forms.md, "Conditions": a choice field none of whose options is offered renders nothing).
	for (const wrapper of form.querySelectorAll('[data-kalaka-field]')) {
		if (!shows(wrapper)) {
			clearFieldMessage(wrapper);
		}
	}
	initInserted(form, inserted, swappedKeys);
}

/**
 * Whether a trigger answers now that the request did not have: a field of a branch just put in that opens
 * with a value (a prefill, a draft, an unticked box, which the server stores as 0), or of a branch shown
 * again with what was typed in it. The server judged the form without it, so one more re-fetch is due.
 * It ends: what a field shows depends only on the fields before it.
 *
 * @param {HTMLFormElement} form
 * @param {Object}          sent the answers the applied request carried
 * @return {boolean} Whether there is such a trigger.
 */
function unsentTrigger(form, sent) {
	const answers = answersOf(form);

	return (forms.get(form).triggers ?? []).some((key) => {
		const value = answers[key];

		// An unticked box (false) is an answer, unlike an empty text or no option.
		return (
			!Object.hasOwn(sent, key) &&
			value !== undefined &&
			value !== '' &&
			!(Array.isArray(value) && value.length === 0)
		);
	});
}

function hasPages(started) {
	return Array.isArray(started.pages) && started.pages.length > 0;
}

function pageElement(form, number) {
	return form.querySelector(`[data-kalaka-page="${number}"]`);
}

/** Whether a page shows: the server says so and it is on the page. */
function pageShows(form, number) {
	return (
		forms.get(form).pages[number] === true &&
		pageElement(form, number) !== null
	);
}

function isTerminal(form, number) {
	return pageElement(form, number)?.hasAttribute('data-kalaka-terminal');
}

/** The next page after the given one that shows; null when there is none. */
function nextPage(form, number) {
	const { pages } = forms.get(form);
	for (let index = number + 1; index < pages.length; index++) {
		if (pageShows(form, index)) {
			return index;
		}
	}

	return null;
}

/** The previous page before the given one that shows; null when there is none. */
function previousPage(form, number) {
	for (let index = number - 1; index >= 0; index--) {
		if (pageShows(form, index)) {
			return index;
		}
	}

	return null;
}

/**
 * The buttons of the current page: Vissza when a page before it shows (not on a terminal page the server
 * sent the person to), none of Tovább and Küldés on a terminal page, Küldés on the last page that shows,
 * Tovább before it.
 */
function showButtons(form) {
	const started = forms.get(form);
	if (!hasPages(started)) {
		return;
	}
	const current = started.page;
	const terminal = isTerminal(form, current);
	const last = nextPage(form, current) === null;
	const back = backButton(form);
	if (back !== null) {
		back.hidden =
			previousPage(form, current) === null ||
			(terminal && started.refusedTo === current);
	}
	const next = nextButton(form);
	if (next !== null) {
		next.hidden = terminal || last;
	}
	sendButton(form).hidden = terminal || !last;
}

/** The page a load opens on (#400): the draft's page when it shows and is not terminal, else the nearest earlier page that shows and is not terminal, else the first page. */
function openingPage(form, started) {
	const wanted = Number(started.draftPage);
	if (!Number.isInteger(wanted) || wanted <= 0) {
		return 0;
	}
	for (let number = Math.min(wanted, started.pages.length - 1); number > 0; number--) {
		if (pageShows(form, number) && !isTerminal(form, number)) {
			return number;
		}
	}

	return 0;
}

/**
 * Shows a page and hides the others. With `move`, the form's top scrolls into view and the focus moves to
 * the page's title, or to the form when the page has none. Answers that wait for the autosave are saved at
 * once; a move away from the page last saved or loaded saves the draft at once with the new page, even with
 * no changed answer (`saveDraftPage`), except at start-up, where the shown page is the loaded one.
 */
function showPage(form, number, move = true) {
	const started = forms.get(form);
	started.page = number;
	if (number !== started.savedPage) {
		saveDraftPage(form);
	} else {
		saveDraft(form);
	}
	if (started.refusedTo !== number) {
		started.refusedTo = null;
	}
	for (const page of form.querySelectorAll('[data-kalaka-page]')) {
		page.hidden = Number(page.getAttribute('data-kalaka-page')) !== number;
	}
	showButtons(form);
	if (move) {
		form.scrollIntoView?.({ block: 'start' });
		// A sticky or fixed menu bar of the site may cover the form's top now that it is in view
		// (`scroll.js`): measured after the next frame and again shortly after, so a bar a theme
		// script fixes or grows only on this scroll is caught too.
		uncoverFormTop(form);
		const title = pageElement(form, number)?.querySelector(
			'[data-kalaka-page-title]'
		);
		focusOn(title ?? form, { preventScroll: true });
	}
}

/** The history entry of a page of this form. */
function entry(started, number) {
	return { ...(window.history.state ?? {}), kalakaForm: started.formId, kalakaPage: number };
}

/** Moves to a page as a step forward: the browser's Back button returns to the page before. */
function stepTo(form, number) {
	const started = forms.get(form);
	window.history.pushState(entry(started, number), '');
	started.depth++;
	showPage(form, number);
}

/**
 * Posts JSON and reads the answer: `{ok, body}`, `body` null when it is not JSON. Never throws. With a nonce
 * (a logged-in person) it is sent as `X-WP-Nonce`, so the route sees the account (S12 N3).
 */
async function post(url, data, nonce = '') {
	try {
		const headers = { 'Content-Type': 'application/json' };
		if (nonce) {
			headers['X-WP-Nonce'] = nonce;
		}
		const response = await fetch(url, {
			method: 'POST',
			headers,
			body: JSON.stringify(data),
		});
		let body = null;
		try {
			body = await response.json();
		} catch {
			body = null;
		}

		return { ok: response.ok, body };
	} catch {
		return { ok: false, body: null };
	}
}

/**
 * Shows that the session ended: the refusal's message (#191 T8), or its code if a message is missing, and the
 * page's link to log in again and come back (`loginUrl`), named by `logIn`, or by its address if that is missing.
 */
function showSessionEnded(form, message) {
	const started = forms.get(form);
	const alert = alertOf(form);
	alert.textContent =
		typeof message === 'string' && message !== '' ? message : SESSION_ENDED;
	// A form with an account block logs in again through the block's window.
	const url = started.account ? started.account.url : started.loginUrl;
	if (typeof url === 'string' && url !== '') {
		const link = document.createElement('a');
		link.href = url;
		link.textContent =
			typeof started.logIn === 'string' && started.logIn !== ''
				? started.logIn
				: url;
		if (started.account) {
			link.addEventListener('click', (event) => {
				if (openLogin(form)) {
					event.preventDefault();
				}
			});
		}
		alert.append(' ', link);
	}
}

/**
 * After a request refused because the session ended: the login window opens at once where the browser lets
 * it (it may not, this long after the click: then the message's link opens it), and the request is retried
 * after the login (`retry`).
 */
function sessionEnded(form, message, retry) {
	const started = forms.get(form);
	showSessionEnded(form, message);
	if (started.account) {
		started.retry = retry;
		openLogin(form);
	}
}

/**
 * The login address with the popup marker `popup=1`, for the window only: the return page then never goes
 * to the form's page. The plain address stays the same-tab fallback, without it.
 */
function popupUrl(url) {
	try {
		const marked = new URL(url, window.location.href);
		marked.searchParams.set('popup', '1');
		return marked.toString();
	} catch {
		return url;
	}
}

/**
 * Opens WordPress's login page for the form in a window of its own, from the account block or the ended
 * session's link. Never `noopener`: the return page tells this page through `window.opener`.
 *
 * @return {boolean} Whether the window opened.
 */
function openLogin(form) {
	const started = forms.get(form);
	const url = started?.account?.url;
	if (typeof url !== 'string' || url === '') {
		return false;
	}
	started.awaiting = true;
	const opened = window.open(
		popupUrl(url),
		'kalaka-account',
		'popup=yes,width=520,height=720'
	);
	// Kept to see the window closed; none when the browser gave no reference (then focus alone wakes the form).
	started.popup = opened ?? null;

	return opened !== null && opened !== undefined;
}

/**
 * A fresh login from the account block's button: a pending retry of an earlier, abandoned window is
 * dropped, and the login window opens in the click (the plain address, same tab, where it cannot).
 */
function beginLogin(form) {
	const started = forms.get(form);
	if (started) {
		started.retry = null;
	}
	if (!openLogin(form)) {
		const url = started?.account?.url;
		if (typeof url === 'string' && url !== '') {
			window.location.assign(url);
		}
	}
}

/**
 * Reads the REST nonce from WordPress (`admin-ajax.php?action=rest-nonce`): `{ok, nonce}`, `nonce` null while
 * nobody is logged in (WordPress answers 400 `0`; any answer without a nonce counts the same, so a site that
 * answers otherwise never blocks a guest), `ok` false only when the request itself failed.
 */
async function readNonce(url) {
	try {
		const response = await fetch(url, {
			credentials: 'same-origin',
			cache: 'no-store',
		});
		if (!response.ok) {
			return { ok: true, nonce: null };
		}
		const text = (await response.text()).trim();

		return { ok: true, nonce: NONCE.test(text) ? text : null };
	} catch {
		return { ok: false, nonce: null };
	}
}

/**
 * After a login in the block's window: the new nonce, then a re-fetch that re-renders the block for the
 * account. One at a time per form.
 *
 * @return {Promise<string>} `in` when the form is now logged in, `out` when nobody is, `reload` when the
 *     page was reloaded instead (a guest's draft waits for its claim), `failed` otherwise.
 */
function refresh(form) {
	const started = forms.get(form);
	if (started.refreshing === null) {
		started.refreshing = refreshNow(form).finally(() => {
			started.refreshing = null;
		});
	}

	return started.refreshing;
}

async function refreshNow(form) {
	const started = forms.get(form);
	const { ok, nonce } = await readNonce(started.account.nonceUrl);
	if (!ok) {
		return 'failed';
	}
	if (nonce === null) {
		if (started.popup?.closed === true) {
			// The window was closed without a login: stop waiting, so a focus or a send asks no more.
			started.awaiting = false;
			started.popup = null;
		}

		return 'out';
	}
	if (holdsGuestDraft(form)) {
		// The page opened as a guest and holds a guest draft: its answers wait for the claim the next load
		// runs (`DraftHandoff`), which asks the person when the account's own draft differs. The guest's last
		// save goes out first, before the account's nonce is used, so the claim finds what was typed here.
		await flushDraft(form);
		if (!started.draftStopped) {
			// A save refused as from before a claim has already reloaded (it stops the autosave).
			reloadPage();
		}

		return 'reload';
	}
	started.nonce = nonce;
	started.awaiting = false;
	started.popup = null;
	started.wantAccount = true;
	const applied = await refetch(form);

	return applied === null ? 'failed' : 'in';
}

/** A login may have happened (the return page's message, or the page regained focus): refresh, then retry. */
async function afterLogin(form) {
	const started = forms.get(form);
	if (started === undefined || started.done || !form.isConnected) {
		return;
	}
	const state = await refresh(form);
	if (state !== 'in') {
		return;
	}
	const retry = started.retry;
	started.retry = null;
	if (retry === 'send') {
		await send(form);
	} else if (retry === 'next') {
		await next(form);
	}
}

/**
 * The re-rendered account block in place of the old one, and the account's values filled into empty
 * controls only (the contact email): nothing typed is overwritten.
 */
function applyAccount(form, account) {
	const started = forms.get(form);
	const old = accountOf(form);
	if (old !== null && typeof account?.html === 'string') {
		const template = document.createElement('template');
		template.innerHTML = account.html;
		old.replaceWith(template.content);
	}
	let trigger = false;
	for (const [key, value] of Object.entries(account?.filled ?? {})) {
		const wrapper = wrapperOf(form, key);
		const control =
			wrapper === null
				? undefined
				: controlsOf(wrapper).find((element) => element.name === key);
		if (control !== undefined && control.value === '' && typeof value === 'string') {
			control.value = value;
			trigger = trigger || isTrigger(started, key);
		}
	}
	if (trigger) {
		refetch(form);
	}
}

/**
 * The autosave (S74): while the page has a draft route (a registration form), the answers that show are
 * kept as the person's draft, or a guest's guest draft, once they rest for `DRAFT_DELAY`, at once on a page
 * move when answers changed and wait (carrying the answers and the page together), and — when only the page
 * changed since the page last saved or loaded — at once with only the version, the page and the claim count
 * and no answers (`saveDraftPage`, #400), so the move of a stale tab can never overwrite a newer tab's typed
 * answers; and when the page is left (`keepalive`). Answers waiting (`draftDirty`) and a page waiting
 * (`draftPageDirty`) are kept apart: a save carries the answers only when they wait, and a failed save keeps
 * what it carried pending for the next save, the flush before a reload or the page being left. Draft posts
 * are serialised: while one is in flight no other goes out (except the keepalive on pagehide) — a save that
 * is due meanwhile is sent, with what waits then, after the one in flight settles, so an older page cannot
 * land after a newer one. A guest's page with no guest draft yet (`draftStart`) saves the first answer
 * change at once, which gives the guest the draft cookie (owner ruling 2026-11-26); until that save is
 * answered no other goes out, so that it is the cookie's draft the next ones update. It shows nothing: a
 * failed save is tried again with the next change. A send takes what waits: the submit deletes the draft.
 * Each save carries the draft's claim count the page opened with (`draftClaims`).
 *
 * The autosave stops once the person's choice on a link's answers is sent (`resolveDraftClaim()`; for good
 * once the route has answered ok, and it starts again when the choice failed), and for good once the server
 * refuses a save as from before a claim (`kalaka_version_conflict`): the page's answers are then older than
 * the draft, and nothing waiting or sent when the page is left may bring them back.
 */
function draftChanged(form) {
	const started = forms.get(form);
	if (!started?.draftUrl || started.draftStopped) {
		return;
	}
	started.draftDirty = true;
	clearTimeout(started.draftTimer);
	if (started.draftStart) {
		started.draftStart = false;
		// The first answer gives the guest their draft (and its cookie): a login from now on reloads.
		started.draftHeld = true;
		started.draftIssuing = true;
		saveDraft(form, false, true);

		return;
	}
	started.draftTimer = setTimeout(() => saveDraft(form), DRAFT_DELAY);
}

/**
 * A page move alone, though no answer changed: when the page shown differs from the one last saved or
 * loaded, the draft's page is saved at once — with no answers, only the version, the page and the claim
 * count (`saveDraft()`, #400) — so a login from here returns to this page and a stale tab's move can never
 * overwrite a newer tab's typed answers. Never at start-up (the shown page is the loaded one there), never
 * while `draftStart` is set (a bare move creates no guest draft or cookie; the first typed answer does, and
 * carries the page), and not while a claim choice waits (`draftClaimUrl`): an account save then is refused
 * as from before a claim and reloads the page, on every move. Respecting `draftStopped`, `draftIssuing`,
 * `sending` and `done` is the autosave's own: while the cookie-giving save runs the save waits for it
 * (`draftSettled()`), while another save runs it follows that one (`saveDraft()` serialises), and after it
 * stops, a send starts or the form is done, nothing goes out and the page stays pending (`draftPageDirty`).
 * A logged-in person's bare move likewise stores only the page, and only of a draft
 * that already exists: the server creates none for a page-only save, theirs either.
 *
 * @param {HTMLFormElement} form
 */
function saveDraftPage(form) {
	const started = forms.get(form);
	if (
		!started?.draftUrl ||
		started.draftStart ||
		started.draftStopped ||
		started.draftClaimUrl ||
		started.sending ||
		started.done
	) {
		return;
	}
	started.draftPageDirty = true;
	saveDraft(form);
}

function stopDraft(form) {
	const started = forms.get(form);
	if (started === undefined) {
		return;
	}
	started.draftStopped = true;
	started.draftDirty = false;
	started.draftPageDirty = false;
	clearTimeout(started.draftTimer);
	started.draftTimer = null;
}

/**
 * Whether this page opened as a guest and holds a guest draft: it opened with one (`draftStart` is set only
 * while there is none), or has saved one since. A login then reloads the page instead of refreshing it in
 * place, so the claim that load runs can ask the person when the account's own draft differs (N1911).
 *
 * @param {HTMLFormElement} form
 * @return {boolean}
 */
function holdsGuestDraft(form) {
	const started = forms.get(form);

	return started?.draftHeld === true;
}

/**
 * Sends the guest save that waits — typed answers, a bare page move that is still pending, or both — as the
 * guest (the account's nonce is not set yet), and settles once nothing is left to send: the reload after an
 * in-page login waits for it, so the claim the next load runs finds what was typed here and the page it was
 * left on. A save already in flight is waited for first, and so is the follow-up it releases: the loop waits
 * until no save is running, then sends what still waits (answers, page, or both) once. A save that fails is
 * given up: the claim then finds the draft as last saved.
 *
 * @param {HTMLFormElement} form
 * @return {Promise<void>}
 */
async function flushDraft(form) {
	const started = forms.get(form);
	if (started === undefined) {
		return;
	}
	while (started.draftSaving !== null) {
		await started.draftSaving;
	}
	if (
		(started.draftDirty || started.draftPageDirty) &&
		!started.draftStopped &&
		!started.sending &&
		!started.done
	) {
		saveDraft(form);
		while (started.draftSaving !== null) {
			await started.draftSaving;
		}
	}
}

function saveDraft(form, keepalive = false, issuing = false) {
	const started = forms.get(form);
	if (!started?.draftUrl || started.draftStopped) {
		return;
	}
	clearTimeout(started.draftTimer);
	started.draftTimer = null;
	if (!issuing && started.draftIssuing && !keepalive) {
		// The save that gives the cookie is on its way: the answers wait for it (`draftSettled()`).
		return;
	}
	if (
		(!started.draftDirty && !started.draftPageDirty) ||
		started.sending ||
		started.done
	) {
		if (issuing) {
			draftSettled(form);
		}
		return;
	}
	if (started.draftSaving !== null && !keepalive) {
		// A save is already on its way: sending another now could land out of order (an older page after a
		// newer one). One follow-up is queued behind it and sends what waits when it settles; the keepalive
		// on pagehide is the one exception, as the page is going away.
		if (!started.draftQueued) {
			started.draftQueued = true;
			const inFlight = started.draftSaving;
			inFlight.then(() => {
				started.draftQueued = false;
				saveDraft(form);
			});
		}
		return;
	}
	// What this save carries: the answers only when they wait (with the page, as they always went), a bare
	// page move only the version, the page and the claim count and no answers, so it can never put a stale
	// tab's answers over a newer draft. A failed save keeps what it carried pending (`pendingAgain()`):
	// the next save (the next change, the next move, the flush or the page being left) carries it again.
	const withAnswers = started.draftDirty;
	const withPage = started.draftPageDirty;
	const pendingAgain = () => {
		if (withAnswers) {
			started.draftDirty = true;
		}
		if (withPage) {
			started.draftPageDirty = true;
		}
	};
	started.draftDirty = false;
	started.draftPageDirty = false;
	// The page this save carries is the one last saved.
	started.savedPage = started.page;
	const headers = { 'Content-Type': 'application/json' };
	if (started.nonce) {
		headers['X-WP-Nonce'] = started.nonce;
	}
	try {
		const sent = fetch(started.draftUrl, {
			method: 'POST',
			keepalive,
			headers,
			body: JSON.stringify(
				withAnswers
					? {
							version: started.version,
							answers: answersOf(form),
							page: started.page,
							claims: started.draftClaims ?? 0,
						}
					: {
							version: started.version,
							page: started.page,
							claims: started.draftClaims ?? 0,
						}
			),
		})
			.then(async (response) => {
				if (response.ok) {
					return;
				}
				let body = null;
				try {
					body = await response.json();
				} catch {
					body = null;
				}
				if (body?.code === VERSION_CONFLICT) {
					stopDraft(form);
					// The page's answers are older than the draft (a claim changed it, or waits for the choice):
					// the next load shows the draft as it is now, and asks the person when a claim waits.
					if (!keepalive) {
						reloadPage();
					}
				} else {
					pendingAgain();
				}
			})
			.catch(() => {
				pendingAgain();
			});
		// What `flushDraft()` waits for: the reload after a login lets the guest's last save go first.
		started.draftSaving = sent;
		sent.finally(() => {
			if (started.draftSaving === sent) {
				started.draftSaving = null;
			}
		});
		if (issuing) {
			sent.finally(() => draftSettled(form));
		}
	} catch {
		pendingAgain();
		if (issuing) {
			draftSettled(form);
		}
	}
}

/** The save that gives a guest the cookie was answered (or failed): what changed meanwhile goes after the rest. */
function draftSettled(form) {
	const started = forms.get(form);
	if (started === undefined) {
		return;
	}
	started.draftIssuing = false;
	if (
		(started.draftDirty || started.draftPageDirty) &&
		!started.draftStopped &&
		!started.draftTimer
	) {
		started.draftTimer = setTimeout(() => saveDraft(form), DRAFT_DELAY);
	}
}

/**
 * Sends the person's choice on a link's answers that differ from their draft (S74: `merge`, `keep_draft` or
 * `keep_link`) to the page's claim route, after stopping the autosave: no save waiting, due or sent when
 * the page is left goes after it. What the page does with the answer is the popup's (UX).
 *
 * @return {Promise<{ok: boolean, body: *}>} The route's answer.
 */
function resolveDraftClaim(form, choice) {
	const started = form ? forms.get(form) : undefined;
	if (!started?.draftClaimUrl) {
		return Promise.resolve({ ok: false, body: null });
	}
	stopDraft(form);

	return post(started.draftClaimUrl, { choice }, started.nonce).then((answer) => {
		if (!answer.ok) {
			// The choice did not reach the draft: the autosave goes on, so the typing is not lost.
			restartDraft(form);
		}

		return answer;
	});
}

/** Starts the autosave again after `stopDraft()`; what the page holds is saved once it rests. */
function restartDraft(form) {
	const started = forms.get(form);
	if (started === undefined) {
		return;
	}
	started.draftStopped = false;
	started.draftDirty = true;
	clearTimeout(started.draftTimer);
	started.draftTimer = setTimeout(() => saveDraft(form), DRAFT_DELAY);
}

/**
 * The one-line notice on the load after the person's choice on a link's answers (S74, N12): above the form,
 * in a live region that exists before its text, so the text is announced. The server sends it on that one
 * load only.
 */
function showClaimNotice(form, text) {
	if (typeof text !== 'string' || text === '') {
		return;
	}
	const notice = document.createElement('p');
	notice.className = 'kalaka-claim-notice';
	notice.setAttribute('role', 'status');
	notice.setAttribute('data-kalaka-claim-notice', '');
	form.before(notice);
	setTimeout(() => {
		notice.textContent = text;
	}, CLAIM_NOTICE_DELAY);
}

/** The page's form whose link's answers wait for the person's choice (it has a claim route), or null. */
function claimingForm() {
	for (const form of document.querySelectorAll('form')) {
		if (forms.get(form)?.draftClaimUrl) {
			return form;
		}
	}

	return null;
}

/** The message of a refusal: Kaláka's own (a `kalaka_` code) as it comes, anything else the failure text. */
function refusalMessage(body, failure) {
	return typeof body?.code === 'string' &&
		OWN_CODE.test(body.code) &&
		typeof body?.message === 'string'
		? body.message
		: failure;
}

/**
 * Re-fetches what the form shows for its current answers; with a page, that page's errors too (Tovább).
 * When it fails, the form stays as it is, the message area shows the refusal (the form's outdated version,
 * say) or the system failure text, and the form is out of date: it cannot move on or be sent until a later
 * re-fetch succeeds.
 *
 * One request in flight per form (owner ruling, 2026-11-13): a re-fetch asked for while one runs does not
 * send; it marks the form dirty and joins the running one. When the request returns to a dirty form, its
 * answer is dropped and ONE follow-up goes with the answers as they are then, however many changes came
 * meanwhile; so the server sees no burst and the latest answers win. A page asked for while a re-fetch runs
 * is carried by that follow-up (and every later one of the run).
 *
 * The route is S12's `Forms/Engine/Rest/FormRoutes` (`POST kalaka-portal/v1/forms/<id>/availability`).
 *
 * @param {HTMLFormElement} form
 * @param {number|null}     page The page to check, or null.
 * @return {Promise<Object|null>} The availability the run applied, or null when it failed.
 */
function refetch(form, page = null) {
	const started = forms.get(form);
	if (page !== null) {
		started.checking = page;
	}
	if (started.run !== null) {
		started.dirty = true;
		return started.run;
	}
	started.run = run(form);

	return started.run;
}

/** Sends re-fetches one at a time until one returns with no change made meanwhile, and applies its answer. */
async function run(form) {
	const started = forms.get(form);
	started.running++;
	reflect(form);

	let response;
	let checked = null;
	let request;
	do {
		started.dirty = false;
		request = { version: started.version, answers: answersOf(form) };
		if (started.checking !== null) {
			request.page = started.checking;
			checked = started.checking;
		}
		if (started.wantAccount && started.account) {
			request.account = started.account.page;
		}
		response = await post(started.availabilityUrl, request, started.nonce);
	} while (started.dirty);
	started.run = null;
	started.checking = null;
	started.running--;

	const { ok, body } = response;
	let applied = null;
	let again = false;
	if (
		!ok ||
		body === null ||
		typeof body !== 'object' ||
		body.availability === null ||
		typeof body.availability !== 'object'
	) {
		if (!ok && body?.code === SESSION_ENDED) {
			// After the login a page check is retried as Tovább; any other re-fetch by the refresh itself.
			sessionEnded(form, body.message, started.retry ?? (checked === null ? 'refetch' : 'next'));
		} else {
			alertOf(form).textContent = ok
				? started.failure
				: refusalMessage(body, started.failure);
		}
		started.stale = true;
	} else {
		if (started.stale) {
			alertOf(form).textContent = '';
			started.stale = false;
		}
		apply(form, body);
		applied = body.availability;
		if (started.wantAccount && body.account) {
			started.wantAccount = false;
			applyAccount(form, body.account);
		}
		again = unsentTrigger(form, request.answers);
	}
	reflect(form);

	return again ? refetch(form, checked) : applied;
}

/**
 * An answer in one shape to compare: none for no answer, an empty text, an unticked box or no option; the
 * options sorted; anything else as text. Null for a shape it does not know, which never compares equal.
 */
function comparable(value) {
	if (
		value === undefined ||
		value === null ||
		value === '' ||
		value === false ||
		(Array.isArray(value) && value.length === 0)
	) {
		return '';
	}
	if (Array.isArray(value)) {
		return value.every((option) => typeof option === 'string')
			? JSON.stringify([...value].sort())
			: null;
	}
	if (value === true || typeof value === 'string') {
		return JSON.stringify(value);
	}

	return null;
}

/**
 * Whether the browser holds, for a trigger, an answer other than the one the page opened with (`opened`
 * in the page's context): one it restored, from its cache of the page or by autofill.
 */
function restoredOther(started, answers) {
	const opened =
		started.opened !== null &&
		typeof started.opened === 'object' &&
		!Array.isArray(started.opened)
			? started.opened
			: {};

	return (started.triggers ?? []).some((key) => {
		const held = comparable(answers[key]);
		const given = comparable(
			Object.hasOwn(opened, key) ? opened[key] : undefined
		);

		return held === null || given === null || held !== given;
	});
}

function isTrigger(started, key) {
	return Array.isArray(started.triggers) && started.triggers.includes(key);
}

function messageIdOf(key) {
	return `kalaka-field-${key}-error`;
}

/**
 * Empties one field's error element and stops its controls being invalid or described by it. A no-options
 * field that an error un-hid goes back to the hidden wrapper the server rendered, leaving nothing focusable.
 */
function clearFieldMessage(wrapper) {
	const slot = slotOf(wrapper);
	if (slot !== null) {
		slot.textContent = '';
		slot.hidden = true;
	}
	for (const control of controlsOf(wrapper)) {
		control.removeAttribute('aria-invalid');
		const ids = (control.getAttribute('aria-describedby') ?? '')
			.split(/\s+/)
			.filter((id) => id !== '' && id !== slot?.id);
		if (ids.length > 0) {
			control.setAttribute('aria-describedby', ids.join(' '));
		} else {
			control.removeAttribute('aria-describedby');
		}
	}
	const target = noOptionsTarget(wrapper);
	if (target !== null) {
		wrapper.hidden = true;
		target.removeAttribute('tabindex');
		target.removeAttribute('aria-describedby');
	}
}

function clearMessages(form) {
	alertOf(form).textContent = '';
	const account = form.querySelector('#kalaka-account-error');
	if (account !== null) {
		account.textContent = '';
		account.hidden = true;
	}
	for (const wrapper of form.querySelectorAll('[data-kalaka-field]')) {
		clearFieldMessage(wrapper);
	}
}

/**
 * Writes one field's message into its error element and marks its controls invalid and described by it.
 */
function writeFieldMessage(wrapper, key, message) {
	const slot = slotOf(wrapper);
	if (slot !== null) {
		slot.id = slot.id || messageIdOf(key);
		slot.textContent = message;
		slot.hidden = false;
	}
	for (const control of controlsOf(wrapper)) {
		control.setAttribute('aria-invalid', 'true');
		if (slot !== null) {
			const ids = (control.getAttribute('aria-describedby') ?? '')
				.split(/\s+/)
				.filter((id) => id !== '' && id !== slot.id);
			control.setAttribute('aria-describedby', [...ids, slot.id].join(' '));
		}
	}
}

/**
 * Puts each field's message in its error element (`.kalaka-field__error`, after its controls), and marks its
 * controls invalid and described by it; a field that does not show gets nothing.
 *
 * A choice field none of whose options is offered renders nothing but counts as shown: when no visible field
 * and no account block has a message, it appears with its message and takes the focus on its `fieldset`, which
 * its legend names and its error element describes, since it has no control.
 *
 * @return {Element|null} The first control of the first field with a message, in document order, or the
 *     `fieldset` of a no-options field that took its place.
 */
function showFieldMessages(form, messages) {
	let first = null;
	const silentFields = [];
	for (const wrapper of form.querySelectorAll('[data-kalaka-field]')) {
		const key = wrapper.getAttribute('data-kalaka-field');
		const message = messages[key];
		if (typeof message !== 'string') {
			continue;
		}
		if (!shows(wrapper)) {
			if (silent(wrapper)) {
				silentFields.push([wrapper, key, message]);
			}
			continue;
		}
		writeFieldMessage(wrapper, key, message);
		first ??= controlsOf(wrapper).find((control) => !control.disabled);
	}

	const account = typeof messages[ACCOUNT_KEY] === 'string';
	const target = showAccountMessage(form, messages[ACCOUNT_KEY], first);
	if (target !== null || account) {
		return target;
	}
	// Nothing visible carried the message: the form stopped at a field that shows nothing. It appears with its
	// message, so the person sees where; the next re-fetch hides it again (`apply`, `clearFieldMessage`).
	let shown = null;
	for (const [wrapper, key, message] of silentFields) {
		wrapper.hidden = false;
		writeFieldMessage(wrapper, key, message);
		const fieldset = noOptionsTarget(wrapper);
		if (fieldset !== null) {
			fieldset.setAttribute('tabindex', '-1');
			const slot = slotOf(wrapper);
			if (slot !== null) {
				fieldset.setAttribute('aria-describedby', slot.id);
			}
		}
		shown ??= fieldset ?? wrapper;
	}

	return shown;
}

/**
 * The account block's error (`mandatory` mode) under the block. With one, the block's button is the first
 * thing to focus when it comes before `first` in the page.
 *
 * @return {Element|null} What to focus: the block's button or `first`.
 */
function showAccountMessage(form, message, first) {
	const slot = form.querySelector('#kalaka-account-error');
	const button = form.querySelector('[data-kalaka-account-login]');
	if (typeof message !== 'string' || slot === null) {
		return first;
	}
	slot.textContent = message;
	slot.hidden = false;
	if (button === null) {
		return first;
	}
	button.setAttribute('aria-describedby', slot.id);
	const before =
		first === null ||
		(button.compareDocumentPosition(first) &
			window.Node.DOCUMENT_POSITION_FOLLOWING) !==
			0;

	return before ? button : first;
}

/**
 * Whether a refusal names a field the page does not hold: its branch was withheld from the page and
 * has not landed yet, so its message has nowhere to go until a re-fetch puts it in.
 */
function missingField(form, messages) {
	return Object.keys(messages ?? {}).some(
		(key) => key !== ACCOUNT_KEY && wrapperOf(form, key) === null
	);
}

/** The number of the page a field sits on; null outside pages. */
function pageOf(element) {
	const page = element?.closest('[data-kalaka-page]');

	return page === null || page === undefined
		? null
		: Number(page.getAttribute('data-kalaka-page'));
}

/**
 * Tovább: checks the current page with a re-fetch that sends it; with errors, shows them on the page and
 * focuses the first invalid field; with none, moves to the next page that shows.
 */
async function next(form) {
	const started = forms.get(form);
	// A terminal page has no Tovább; a theme that shows the hidden button anyway must not move past it.
	if (started !== undefined && isTerminal(form, started.page)) {
		return;
	}
	const target = await checkPage(form);
	if (target !== null) {
		stepTo(form, target);
	}
}

/**
 * Checks the current page with a re-fetch that sends it. With errors, shows them on the page and focuses
 * the first invalid field.
 *
 * @return {Promise<number|null>} The next page that shows when the page has no errors; null otherwise.
 */
async function checkPage(form) {
	const started = forms.get(form);
	if (
		started === undefined ||
		started.sending ||
		started.waiting ||
		started.checking !== null
	) {
		return null;
	}
	clearMessages(form);
	const current = started.page;
	const refused = firstBadNumber(form);
	if (refused !== null && refused.control.validity.customError && pageOf(refused.wrapper) === current) {
		showFieldMessages(form, {
			[refused.wrapper.getAttribute('data-kalaka-field')]: refused.control.validationMessage,
		});
		refused.control.focus();
		return null;
	}
	let availability = await refetch(form, current);
	if (availability === null || started.page !== current) {
		return null;
	}
	let errors =
		availability.errors !== null && typeof availability.errors === 'object'
			? availability.errors
			: {};
	// A page check naming a field the page does not hold (its withheld branch has not landed yet):
	// re-fetch once, so the branch appears with its message instead of leaving the person stuck.
	if (missingField(form, errors)) {
		const again = await refetch(form, current);
		if (again !== null && started.page === current) {
			availability = again;
			errors =
				availability.errors !== null &&
				typeof availability.errors === 'object'
					? availability.errors
					: {};
		}
	}
	if (Object.keys(errors).length > 0) {
		const field = showFieldMessages(form, errors);
		if (field !== null) {
			field.focus();
		} else {
			focusOn(alertOf(form));
		}
		return null;
	}

	return nextPage(form, current);
}

/** Vissza: the previous page that shows, through the browser's history when the form stepped forward. */
function back(form) {
	const started = forms.get(form);
	if (started === undefined || isBusy(started)) {
		return;
	}
	const target = previousPage(form, started.page);
	if (target === null) {
		return;
	}
	clearMessages(form);
	if (started.depth > 0) {
		window.history.back();
		return;
	}
	window.history.replaceState(entry(started, target), '');
	showPage(form, target);
}

/**
 * The browser's Back or Forward button between the form's pages. Back shows the page of the entry (or the
 * nearest page before it that shows). Forward checks the current page as Tovább does: with no errors the
 * entry becomes the next page that shows; with errors the browser goes back to the entry of the current
 * page, so no entry is ever added twice and Back is never a no-op. After a submit the form's entries are
 * left behind (`collapse()`), and the listener ignores them.
 */
async function travel(form, state) {
	const started = forms.get(form);
	if (started === undefined || started.done || !form.isConnected) {
		return;
	}
	if (started.ignorePops > 0) {
		started.ignorePops--;
		return;
	}
	if (state?.kalakaForm !== started.formId) {
		return;
	}
	const target = Number(state.kalakaPage);
	if (target < started.page) {
		started.depth = Math.max(0, started.depth - 1);
		clearMessages(form);
		const shown = pageShows(form, target)
			? target
			: previousPage(form, target) ?? 0;
		showPage(form, shown);
	} else if (target > started.page) {
		// The browser is on the forward entry already.
		started.depth++;
		const next = await checkPage(form);
		if (next === null) {
			started.depth--;
			started.ignorePops++;
			window.history.back();
			return;
		}
		window.history.replaceState(entry(started, next), '');
		showPage(form, next);
	}
}

/**
 * After a successful send: the browser goes back to the entry the form started from, so that one Back
 * leaves the page; the form's later entries stay only as Forward entries, which the listener ignores.
 */
function collapse(started) {
	started.done = true;
	if (started.depth > 0) {
		window.history.go(-started.depth);
		started.depth = 0;
	}
}

/**
 * What the answer to a send is: the after-submit markup, or a message with the messages of fields and the
 * refusal's code. Only Kaláka's own errors (a `kalaka_` code, or messages of fields) show their message;
 * anything else, a WordPress REST error among them, shows the system failure text.
 */
function outcome({ ok, body }, failure) {
	if (body === null) {
		return { message: failure };
	}
	if (ok) {
		// A repeated send (`repeated: true`) answers with the first one's after-submit content.
		return typeof body?.after_submit === 'string'
			? { html: body.after_submit }
			: { message: failure };
	}
	if (body?.code === SESSION_ENDED) {
		return { sessionEnded: true, message: body.message };
	}
	if (body?.code === RATE_LIMITED) {
		return {
			rateLimited: true,
			message:
				typeof body.message === 'string' && body.message !== ''
					? body.message
					: RATE_LIMITED,
		};
	}
	const refusals = Array.isArray(body?.data?.refusals) ? body.data.refusals : [];
	const fields = body?.data?.fields;
	const hasFields = fields !== null && typeof fields === 'object';
	const own = typeof body?.code === 'string' && OWN_CODE.test(body.code);
	if (typeof body?.message !== 'string' || (!own && !hasFields)) {
		return { message: failure };
	}

	return {
		message: body.message,
		fields: hasFields ? fields : {},
		code: body.code,
		refusals,
	};
}

/**
 * After a refused send of a multi-page form: the server refuses a send while a terminal page shows, which
 * the page may not have known (an answer changed and the re-fetch was overtaken). A re-fetch finds that
 * page, and the form shows it with no Vissza.
 *
 * @return {Promise<boolean>} Whether a terminal page now shows.
 */
async function toTerminal(form) {
	const started = forms.get(form);
	const availability = await refetch(form);
	if (availability === null) {
		return false;
	}
	for (let index = 0; index < started.pages.length; index++) {
		if (pageShows(form, index) && isTerminal(form, index)) {
			alertOf(form).textContent = '';
			started.refusedTo = index;
			window.history.replaceState(entry(started, index), '');
			showPage(form, index);
			return true;
		}
	}

	return false;
}

async function send(form) {
	const started = forms.get(form);
	if (started !== undefined) {
		// What waits for the autosave goes with the send, which deletes the draft (S74): nothing is
		// saved after it but a change made after a send that failed.
		clearTimeout(started.draftTimer);
		started.draftTimer = null;
		started.draftDirty = false;
		started.draftPageDirty = false;
	}
	if (
		started === undefined ||
		started.sending ||
		started.waiting ||
		started.checking !== null
	) {
		return;
	}
	if (started.run !== null) {
		// A re-fetch runs (the click blurred a changed field): wait for it, so what is sent is what shows.
		started.waiting = true;
		await started.run;
		started.waiting = false;
		if (started.stale) {
			return;
		}
	}
	if (started.awaiting && started.account) {
		// The login window opened: whoever logged in there sends as that account, never as a guest.
		started.waiting = true;
		const state = await refresh(form);
		started.waiting = false;
		if (state === 'reload') {
			// The page reloads (a guest draft's claim asks on the next load): nothing more to do here.
			return;
		}
		if (state === 'failed') {
			alertOf(form).textContent = started.failure;
			focusOn(alertOf(form));
			return;
		}
	}
	if (started.stale) {
		// The form is out of date after a failed re-fetch: try again; it is sent on a later click.
		await refetch(form);
		return;
	}
	// A terminal page sends nothing and moves nowhere, whichever button a theme lets through.
	if (hasPages(started) && isTerminal(form, started.page)) {
		return;
	}
	if (hasPages(started) && nextPage(form, started.page) !== null) {
		// Enter in a field of a page before the last moves on, as Tovább does.
		await next(form);
		return;
	}

	clearMessages(form);
	const bad = firstBadNumber(form);
	if (bad !== null) {
		showFieldMessages(form, {
			[bad.wrapper.getAttribute('data-kalaka-field')]: bad.control.validity.customError
				? bad.control.validationMessage
				: BAD_NUMBER,
		});
		bad.control.focus();
		return;
	}
	const answers = answersOf(form);
	started.sending = true;
	reflect(form);

	const result = outcome(
		await post(
			started.url,
			{
				version: started.version,
				answers,
				token: started.token,
			},
			started.nonce
		),
		started.failure
	);
	started.sending = false;

	if (result.html !== undefined) {
		// The after-submit content the server renders; the server escapes everything in it.
		collapse(started);
		const template = document.createElement('template');
		template.innerHTML = result.html;
		const first = template.content.firstElementChild;
		form.replaceWith(template.content);
		focusOn(first);
		return;
	}
	reflect(form);
	if (result.sessionEnded) {
		sessionEnded(form, result.message, 'send');
		focusOn(alertOf(form));
		return;
	}
	if (result.rateLimited) {
		alertOf(form).textContent = result.message;
		focusOn(alertOf(form));
		return;
	}
	if (started.account && (result.refusals ?? []).includes('account_required')) {
		// Logged in meanwhile in another tab: send again once as the account; else the block's error.
		const before = started.nonce;
		const state = await refresh(form);
		if (state === 'reload') {
			return;
		}
		if (state === 'in' && started.nonce !== before) {
			await send(form);
			return;
		}
		// Under the block when it shows; else (no block, or one in a hidden branch) the refusal's own message.
		const button = form.querySelector('[data-kalaka-account-login]');
		if (button === null || button.closest('[hidden]') !== null) {
			alertOf(form).textContent = result.message;
			focusOn(alertOf(form));
			return;
		}
		focusOn(showAccountMessage(form, started.account.error, null));
		return;
	}
	if (
		hasPages(started) &&
		result.code === 'kalaka_form_terminal' &&
		(await toTerminal(form))
	) {
		return;
	}
	const fields = result.fields ?? {};
	// A refused send naming a field the page does not hold (its withheld branch holds on the server
	// but never landed here): re-fetch, so the branch appears with its message instead of stranding
	// the person on an invisible error.
	if (missingField(form, fields)) {
		await refetch(form);
	}
	alertOf(form).textContent = result.message;
	if (hasPages(started)) {
		// Jump to the earliest page with an error, following a field that shows; a no-options field that
		// stands in for its own message counts only when no field shows (`showFieldMessages`).
		const wrappers = Object.keys(fields)
			.map((key) => wrapperOf(form, key))
			.filter((wrapper) => wrapper !== null);
		const visible = wrappers.filter((wrapper) => shows(wrapper));
		const pages = (
			visible.length > 0
				? visible
				: wrappers.filter((wrapper) => silent(wrapper))
		)
			.map((wrapper) => pageOf(wrapper))
			.filter((page) => page !== null);
		if (pages.length > 0) {
			const earliest = Math.min(...pages);
			if (earliest !== started.page) {
				window.history.replaceState(entry(started, earliest), '');
				showPage(form, earliest, false);
			}
		}
	}
	const field = showFieldMessages(form, fields);
	if (field !== null) {
		field.focus();
	} else {
		focusOn(alertOf(form));
	}
}

store('kalaka/form', {
	actions: {
		// A field's message clears on the first edit of that field, and typing alone arms the draft autosave:
		// a text field's `change` fires only when the person leaves it (the answers are read at save time).
		edited(event) {
			const form = getElement().ref;
			const wrapper = event?.target?.closest?.('[data-kalaka-field]');
			if (wrapper !== null && wrapper !== undefined && form.contains(wrapper)) {
				clearFieldMessage(wrapper);
				draftChanged(form);
			}
		},
		update(event) {
			const form = getElement().ref;
			const started = forms.get(form);
			const wrapper = event?.target?.closest?.('[data-kalaka-field]');
			if (wrapper !== null && wrapper !== undefined && form.contains(wrapper)) {
				clearFieldMessage(wrapper);
			}
			const name = event?.target?.name;
			if (started === undefined || typeof name !== 'string') {
				return undefined;
			}
			const key = name.endsWith('[]') ? name.slice(0, -2) : name;
			if (isChoice(event.target)) {
				remember(form, key);
			}
			draftChanged(form);

			return isTrigger(started, key) ? refetch(form) : undefined;
		},
		// Synchronous: preventDefault() must run while the event is dispatched.
		submit: withSyncEvent((event) => {
			event.preventDefault();
			return send(getElement().ref);
		}),
		next() {
			const form = getElement().ref.closest('form');
			const started = forms.get(form);
			if (started?.stale) {
				return refetch(form);
			}

			return next(form);
		},
		back() {
			return back(getElement().ref.closest('form'));
		},
		// Synchronous: the window opens in the click, so the browser does not block it.
		logIn: withSyncEvent(() => {
			// A fresh login from the block's button: a pending retry of an earlier, abandoned window is dropped
			// (the ended session's own link keeps it).
			beginLogin(getElement().ref.closest('form'));
		}),
		// S74: the person's choice on a link's answers, for the popup UX builds. Bound to an element inside the
		// form, it sends that element's `value`. Called from a script (a modal outside the form), it takes the
		// choice and, optionally, the form; without one, the page's form that has a claim route. Nothing sends
		// a choice by itself: only this action does.
		resolveDraftClaim(choice, form) {
			if (typeof choice === 'string') {
				return resolveDraftClaim(form ?? claimingForm(), choice);
			}
			const element = getElement().ref;

			return resolveDraftClaim(element.closest('form'), element.value);
		},
	},
	callbacks: {
		start() {
			const form = getElement().ref;
			const context = plain(getContext());
			const started = {
				...context,
				token:
					form
						.querySelector('[data-kalaka-token]')
						?.getAttribute('value') ?? '',
				run: null,
				dirty: false,
				checking: null,
				running: 0,
				sending: false,
				waiting: false,
				stale: false,
				page: 0,
				depth: 0,
				ignorePops: 0,
				done: false,
				refusedTo: null,
				ticks: new Map(),
				timer: null,
				awaiting: false,
				popup: null,
				refreshing: null,
				wantAccount: false,
				retry: null,
				draftDirty: false,
				// A bare page move waits to be saved without answers (#400): kept apart from `draftDirty`,
				// so a page-only save carries no answers and a failed one keeps only the page pending.
				draftPageDirty: false,
				// A save is queued behind the one in flight: draft posts are sent one at a time, in order.
				draftQueued: false,
				// The page last saved or loaded (#400): the page a load opens on, set below before it shows.
				savedPage: 0,
				draftTimer: null,
				draftSaving: null,
				draftStopped: false,
				// A guest's page with a guest draft (the cookie names one): a login reloads it (N1911).
				draftHeld:
					!!context.draftUrl &&
					context.account?.loggedIn === false &&
					context.draftStart !== true,
			};
			forms.set(form, started);
			// #407: clicking the chosen option of an optional single choice again clears it.
			guardSingleChoiceClearing(form);
			if (started.account) {
				// The return page's message, same origin only; or, with no opener, focus and visibility.
				// [UNAPPROVED N2201] The opener-less channel: a `BroadcastChannel` named for this form,
				// and the `storage` event of the same name as a key where that is missing. Either carries
				// only the form ID, and only this form's channel is heard.
				window.addEventListener('message', (event) => {
					if (
						event.origin === window.location.origin &&
						event.data?.kalaka === ACCOUNT_MESSAGE &&
						(event.data.form === undefined ||
							event.data.form === started.formId)
					) {
						afterLogin(form);
					}
				});
				const channel = `kalaka-account-${started.formId}`;
				if (typeof BroadcastChannel !== 'undefined') {
					try {
						const accountChannel = new BroadcastChannel(channel);
						accountChannel.onmessage = (event) => {
							if (
								event.data?.kalaka === ACCOUNT_MESSAGE &&
								event.data.form === started.formId
							) {
								afterLogin(form);
							}
						};
					} catch {
						// Heard through the storage fallback below, or on focus.
					}
				}
				window.addEventListener('storage', (event) => {
					if (event.key !== channel || !event.newValue) {
						return;
					}
					try {
						const data = JSON.parse(event.newValue);
						if (
							data?.kalaka === ACCOUNT_MESSAGE &&
							data.form === started.formId
						) {
							afterLogin(form);
						}
					} catch {
						// Another writer's value under this key: not a login telling.
					}
				});
				const wake = () => {
					if (started.awaiting && document.visibilityState !== 'hidden') {
						afterLogin(form);
					}
				};
				window.addEventListener('focus', wake);
				document.addEventListener('visibilitychange', wake);
			}
			if (started.draftUrl) {
				window.addEventListener('pagehide', () => saveDraft(form, true));
			}
			for (const button of buttonsOf(form)) {
				button.disabled = false;
			}
			showClaimNotice(form, started.draftClaimNoticeText);
			// The ticks the browser restored are remembered like ticks made here.
			for (const wrapper of form.querySelectorAll('[data-kalaka-field]')) {
				remember(form, wrapper.getAttribute('data-kalaka-field'));
			}
			if (hasPages(started)) {
				// A load opens on the draft's page (#400) when it shows and is not terminal, else the
				// nearest earlier page that shows and is not terminal, else the first page. Returning
				// above the first page scrolls to the form and focuses its title, as a page step does;
				// no save goes out at start-up: the shown page is the loaded one.
				const target = openingPage(form, started);
				started.savedPage = target;
				window.history.replaceState(entry(started, target), '');
				started.onPopState = (event) => travel(form, event.state);
				window.addEventListener('popstate', started.onPopState);
				showPage(form, target, target > 0);
			}
			reflect(form);
			// The page renders for the answers it opened with; a browser that restored others of a trigger needs
			// a re-fetch.
			if (restoredOther(started, answersOf(form))) {
				refetch(form);
			}
		},
	},
});
