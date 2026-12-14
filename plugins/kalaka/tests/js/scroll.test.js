// The form top uncovered after it scrolls into view: a site's sticky or fixed bar over it is measured
// where the form's top edge is, and the page scrolls back by that much — stacked bars add up, a
// cover of more than half the viewport is ignored, and a person who scrolls meanwhile cancels it.
import {
	coveredHeight,
	REVEAL_DELAY,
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
});
