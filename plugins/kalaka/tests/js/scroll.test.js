// The form top uncovered after it scrolls into view: a site's sticky or fixed bar over it is measured
// where the form's top edge is, and the page scrolls back by that much — stacked bars add up, a
// cover of more than half the viewport is ignored, and a person who scrolls meanwhile cancels it.
import {
	afterScrollSettles,
	coveredHeight,
	FORM_TOP_PADDING,
	formTopPadding,
	isFormTopInView,
	paddingPx,
	prefersReducedMotion,
	REVEAL_DELAY,
	SCROLL_END_FALLBACK,
	scrollFormTopIntoView,
	scrollTargetY,
	uncoverFormTop,
} from '../../src/Forms/Blocks/form/scroll';

function rect(top, bottom, left = 0, width = 400) {
	return {
		top,
		bottom,
		left,
		right: left + width,
		width,
		height: bottom - top,
	};
}

/**
 * A form whose top is at `top`, bars as `{id, position, top, bottom}` (a bar's hit is its inner
 * span), and `elementFromPoint` answering by which bar's range the probed point is in, else the form.
 */
function scene({ top = 0, bars = [], formParent = null } = {}) {
	document.body.innerHTML =
		bars
			.map(
				(bar) =>
					`<div id="${bar.id}" style="position:${bar.position}"><span>${bar.id}</span></div>`
			)
			.join('') +
		(formParent ? `<div id="wrap">${formParent}</div>` : '') +
		'<form id="the-form"><p>inside</p></form>';
	for (const bar of bars) {
		const element = document.getElementById(bar.id);
		element.getBoundingClientRect = () => rect(bar.top, bar.bottom);
	}
	const form = document.getElementById('the-form');
	form.getBoundingClientRect = () => rect(top, top + 600, 100, 200);
	if (formParent) {
		document.getElementById('wrap').style.position = formParent;
	}
	document.elementFromPoint = jest.fn((x, y) => {
		for (const bar of bars) {
			if (y >= bar.top && y < bar.bottom) {
				return document.querySelector(`#${bar.id} span`);
			}
		}

		return form.querySelector('p');
	});

	return form;
}

beforeEach(() => {
	Object.defineProperty(window, 'innerHeight', {
		value: 800,
		configurable: true,
	});
	Object.defineProperty(window, 'innerWidth', {
		value: 1000,
		configurable: true,
	});
	window.scrollBy = jest.fn();
});

afterEach(() => {
	jest.useRealTimers();
	delete document.elementFromPoint;
	delete window.matchMedia;
	delete window.scrollTo;
});

describe('how much of the form top a bar covers', () => {
	test('nothing covers it: the form itself is found at its top edge', () => {
		const form = scene();

		expect(coveredHeight(form)).toBe(0);
		// Probed at the form's horizontal middle, at its top edge.
		expect(document.elementFromPoint).toHaveBeenCalledWith(200, 0);
	});

	test('a fixed bar over the top edge covers up to its bottom', () => {
		const form = scene({
			bars: [{ id: 'bar', position: 'fixed', top: 0, bottom: 80 }],
		});

		expect(coveredHeight(form)).toBe(80);
	});

	test('a sticky bar a hit sits inside covers up to its bottom', () => {
		const form = scene({
			bars: [{ id: 'bar', position: 'sticky', top: 0, bottom: 64 }],
		});

		expect(coveredHeight(form)).toBe(64);
	});

	test('stacked bars add up: looking again just below the first finds the second', () => {
		const form = scene({
			bars: [
				{ id: 'admin', position: 'fixed', top: 0, bottom: 32 },
				{ id: 'site', position: 'fixed', top: 32, bottom: 112 },
			],
		});

		expect(coveredHeight(form)).toBe(112);
		expect(document.elementFromPoint.mock.calls).toEqual([
			[200, 0],
			[200, 33],
			[200, 113],
		]);
	});

	test('a cover of more than half the viewport is not a header and is ignored', () => {
		const form = scene({
			bars: [{ id: 'wall', position: 'fixed', top: 0, bottom: 401 }],
		});

		expect(coveredHeight(form)).toBe(0);
	});

	test('a site that already leaves room (scroll-padding) measures nothing', () => {
		// The bar ends where the form's top starts: nothing covers the top edge.
		const form = scene({
			top: 80,
			bars: [{ id: 'bar', position: 'fixed', top: 0, bottom: 80 }],
		});

		expect(coveredHeight(form)).toBe(0);
	});

	test('a fixed ancestor that contains the form is not a bar over it', () => {
		const form = scene({ formParent: 'fixed' });

		expect(coveredHeight(form)).toBe(0);
	});

	test('a bar that covers only part of the top edge as reached measures from the edge', () => {
		// Late layout left the form top 40px into the viewport under an 80px bar: 40 is covered.
		const form = scene({
			top: 40,
			bars: [{ id: 'bar', position: 'fixed', top: 0, bottom: 80 }],
		});

		expect(coveredHeight(form)).toBe(40);
	});
});

describe('scrolling back by the covered height', () => {
	test('scrolls back after the next frame, and again when a bar appears only on scroll', () => {
		jest.useFakeTimers();
		const bars = [{ id: 'bar', position: 'fixed', top: 0, bottom: 80 }];
		const form = scene({ bars });
		// At first nothing is fixed: the hit at the top edge is the form's own.
		document.elementFromPoint.mockImplementation(() => form.querySelector('p'));

		uncoverFormTop(form);
		jest.advanceTimersByTime(20);
		expect(window.scrollBy).not.toHaveBeenCalled();

		// The theme's script made the bar fixed on the scroll; the later measurement catches it.
		document.elementFromPoint.mockImplementation((x, y) =>
			y < 80 ? document.querySelector('#bar span') : form.querySelector('p')
		);
		jest.advanceTimersByTime(REVEAL_DELAY);

		expect(window.scrollBy).toHaveBeenCalledTimes(1);
		expect(window.scrollBy).toHaveBeenCalledWith({
			top: -80,
			left: 0,
			behavior: 'instant',
		});
	});

	test('does not correct when the person scrolls in the meantime', () => {
		jest.useFakeTimers();
		const form = scene({
			bars: [{ id: 'bar', position: 'fixed', top: 0, bottom: 80 }],
		});

		uncoverFormTop(form);
		jest.advanceTimersByTime(20);
		expect(window.scrollBy).toHaveBeenCalledTimes(1);

		window.dispatchEvent(new Event('wheel'));
		jest.advanceTimersByTime(REVEAL_DELAY);

		expect(window.scrollBy).toHaveBeenCalledTimes(1);
	});

	test('does not correct once the person tabs in the meantime', () => {
		jest.useFakeTimers();
		const form = scene({
			bars: [{ id: 'bar', position: 'fixed', top: 0, bottom: 80 }],
		});

		uncoverFormTop(form);
		jest.advanceTimersByTime(20);
		expect(window.scrollBy).toHaveBeenCalledTimes(1);

		window.dispatchEvent(
			new window.KeyboardEvent('keydown', { key: 'Tab' })
		);
		jest.advanceTimersByTime(REVEAL_DELAY);

		expect(window.scrollBy).toHaveBeenCalledTimes(1);
	});

	test('does not correct once the person presses the mouse in the meantime (a scrollbar drag)', () => {
		jest.useFakeTimers();
		const form = scene({
			bars: [{ id: 'bar', position: 'fixed', top: 0, bottom: 80 }],
		});

		uncoverFormTop(form);
		jest.advanceTimersByTime(20);
		expect(window.scrollBy).toHaveBeenCalledTimes(1);

		window.dispatchEvent(new window.MouseEvent('mousedown'));
		jest.advanceTimersByTime(REVEAL_DELAY);

		expect(window.scrollBy).toHaveBeenCalledTimes(1);
	});

	test('a cancelled uncovering never scrolls', () => {
		jest.useFakeTimers();
		const form = scene({
			bars: [{ id: 'bar', position: 'fixed', top: 0, bottom: 80 }],
		});

		const cancel = uncoverFormTop(form);
		cancel();
		jest.runAllTimers();

		expect(window.scrollBy).not.toHaveBeenCalled();
	});

	test('with a smooth scroll running, the measurement waits for the scroll to settle', () => {
		jest.useFakeTimers();
		const form = scene({
			bars: [{ id: 'bar', position: 'fixed', top: 0, bottom: 80 }],
		});

		const cancel = uncoverFormTop(form, document, window, {
			waitForScrollEnd: true,
		});
		// Neither the frame nor the reveal delay measures mid-animation.
		jest.advanceTimersByTime(REVEAL_DELAY);
		expect(window.scrollBy).not.toHaveBeenCalled();

		window.dispatchEvent(new Event('scrollend'));
		expect(window.scrollBy).toHaveBeenCalledWith({
			top: -80,
			left: 0,
			behavior: 'instant',
		});
		jest.advanceTimersByTime(REVEAL_DELAY);
		expect(window.scrollBy).toHaveBeenCalledTimes(2);
		cancel();
	});

	test('with a smooth scroll running, the timeout fallback measures when no scrollend comes', () => {
		jest.useFakeTimers();
		const form = scene({
			bars: [{ id: 'bar', position: 'fixed', top: 0, bottom: 80 }],
		});

		uncoverFormTop(form, document, window, { waitForScrollEnd: true });
		jest.advanceTimersByTime(SCROLL_END_FALLBACK);

		expect(window.scrollBy).toHaveBeenCalledWith({
			top: -80,
			left: 0,
			behavior: 'instant',
		});
	});

	test('a person who scrolls during the smooth scroll cancels the correction', () => {
		jest.useFakeTimers();
		const form = scene({
			bars: [{ id: 'bar', position: 'fixed', top: 0, bottom: 80 }],
		});

		uncoverFormTop(form, document, window, { waitForScrollEnd: true });
		window.dispatchEvent(new Event('wheel'));
		window.dispatchEvent(new Event('scrollend'));
		jest.advanceTimersByTime(SCROLL_END_FALLBACK + REVEAL_DELAY);

		expect(window.scrollBy).not.toHaveBeenCalled();
	});
});

describe('the in-view decision and the padding', () => {
	test('a top at or below the padding and above the viewport bottom is in view', () => {
		expect(isFormTopInView(FORM_TOP_PADDING, 800, FORM_TOP_PADDING)).toBe(true);
		expect(isFormTopInView(400, 800, FORM_TOP_PADDING)).toBe(true);
		expect(isFormTopInView(799, 800, FORM_TOP_PADDING)).toBe(true);
	});

	test('a top above the padding, at the viewport bottom or out of it is not in view', () => {
		expect(isFormTopInView(0, 800, FORM_TOP_PADDING)).toBe(false);
		expect(isFormTopInView(FORM_TOP_PADDING - 1, 800, FORM_TOP_PADDING)).toBe(false);
		expect(isFormTopInView(-50, 800, FORM_TOP_PADDING)).toBe(false);
		expect(isFormTopInView(800, 800, FORM_TOP_PADDING)).toBe(false);
		expect(isFormTopInView(900, 800, FORM_TOP_PADDING)).toBe(false);
	});

	test('the target puts the top the padding below the viewport top, never above the page', () => {
		expect(scrollTargetY(500, -200, FORM_TOP_PADDING)).toBe(276);
		expect(scrollTargetY(500, 900, FORM_TOP_PADDING)).toBe(1376);
		expect(scrollTargetY(10, -500, FORM_TOP_PADDING)).toBe(0);
	});

	test('a CSS length reads in px; a keyword or nothing reads as no padding', () => {
		expect(paddingPx('80px')).toBe(80);
		expect(paddingPx('auto')).toBeNull();
		expect(paddingPx('')).toBeNull();
		expect(paddingPx(undefined)).toBeNull();
		expect(paddingPx('2em')).toBeNull();
	});

	test('the padding is the larger of 24px, the form scroll-margin and the page scroll-padding', () => {
		const form = {};
		const html = {};
		const body = {};
		const doc = { documentElement: html, body };
		const viewWith = (styles) => ({
			getComputedStyle: (element) => styles.get(element) ?? {},
		});

		expect(formTopPadding(form, doc, viewWith(new Map()))).toBe(24);
		expect(
			formTopPadding(
				form,
				doc,
				viewWith(new Map([[form, { scrollMarginTop: '80px' }]]))
			)
		).toBe(80);
		expect(
			formTopPadding(
				form,
				doc,
				viewWith(
					new Map([
						[form, { scrollMarginTop: '10px' }],
						[html, { scrollPaddingTop: '64px' }],
					])
				)
			)
		).toBe(64);
	});
});

describe('bringing the form top into view on a page change', () => {
	const atScrollY = (value) => {
		Object.defineProperty(window, 'scrollY', {
			value,
			configurable: true,
		});
	};
	const motion = (reduced) => {
		window.matchMedia = jest.fn(() => ({ matches: reduced }));
	};

	beforeEach(() => {
		window.scrollTo = jest.fn();
		motion(false);
	});

	test('no scroll at all when the top is already in view', () => {
		atScrollY(500);
		const form = scene({ top: 100 });

		scrollFormTopIntoView(form);

		expect(window.scrollTo).not.toHaveBeenCalled();
	});

	test('a top above the viewport scrolls smoothly to the padding below the viewport top', () => {
		atScrollY(500);
		const form = scene({ top: -200 });

		scrollFormTopIntoView(form);

		expect(window.scrollTo).toHaveBeenCalledWith({
			top: 276,
			left: 0,
			behavior: 'smooth',
		});
	});

	test('a top below the viewport scrolls smoothly down to it', () => {
		atScrollY(500);
		const form = scene({ top: 900 });

		scrollFormTopIntoView(form);

		expect(window.scrollTo).toHaveBeenCalledWith({
			top: 1376,
			left: 0,
			behavior: 'smooth',
		});
	});

	test('reduced motion scrolls to the same place instantly', () => {
		motion(true);
		atScrollY(500);
		const form = scene({ top: -200 });

		expect(prefersReducedMotion(window)).toBe(true);
		scrollFormTopIntoView(form);

		expect(window.scrollTo).toHaveBeenCalledWith({
			top: 276,
			left: 0,
			behavior: 'instant',
		});
	});

	test('without a media query nothing counts as reduced motion', () => {
		delete window.matchMedia;

		expect(prefersReducedMotion(window)).toBe(false);
		expect(prefersReducedMotion(null)).toBe(false);
	});

	test('the form scroll-margin widens the padding of the scroll target', () => {
		atScrollY(500);
		const form = scene({ top: -200 });
		form.style.scrollMarginTop = '80px';

		scrollFormTopIntoView(form);

		expect(window.scrollTo).toHaveBeenCalledWith({
			top: 220,
			left: 0,
			behavior: 'smooth',
		});
	});
});

describe('waiting for the scroll to settle', () => {
	test('scrollend runs it once, before the fallback', () => {
		jest.useFakeTimers();
		const done = jest.fn();

		afterScrollSettles(window, done, 500);
		window.dispatchEvent(new Event('scrollend'));
		jest.advanceTimersByTime(500);

		expect(done).toHaveBeenCalledTimes(1);
	});

	test('the fallback runs it when no scrollend comes', () => {
		jest.useFakeTimers();
		const done = jest.fn();

		afterScrollSettles(window, done, 500);
		jest.advanceTimersByTime(499);
		expect(done).not.toHaveBeenCalled();
		jest.advanceTimersByTime(1);

		expect(done).toHaveBeenCalledTimes(1);
	});

	test('a cancelled wait never runs it', () => {
		jest.useFakeTimers();
		const done = jest.fn();

		const cancel = afterScrollSettles(window, done, 500);
		cancel();
		window.dispatchEvent(new Event('scrollend'));
		jest.advanceTimersByTime(500);

		expect(done).not.toHaveBeenCalled();
	});
});
