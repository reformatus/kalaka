/**
 * Uncovering the form's top after it scrolls into view: a site's sticky or fixed menu bar can cover the
 * form's upper part. Measured where the form's top edge sits now, at the form's horizontal middle:
 * `elementFromPoint` there gives what is on top, and its nearest fixed or sticky ancestor (one that
 * neither contains the form nor sits inside it) gives how far it reaches down. Looking again just
 * below it adds stacked bars (the WordPress admin bar under a site header, say). More than half the
 * viewport is a full-screen overlay or a cookie wall, not a header, and is ignored.
 *
 * A bar can become fixed or change height only after the scroll (a theme script, as Divi does), so the
 * measurement runs after the next frame and once more shortly after. A person who scrolls in the
 * meantime (wheel, touch, a scrolling key, Tab, or a mousedown — a scrollbar drag) cancels the
 * correction. A site that already leaves room
 * (`scroll-padding-top` / `scroll-margin-top`) needs none: nothing covers the form's top edge, so
 * nothing is measured and the scroll stays as the site arranged it.
 */

/** How long after the scroll into view the second measurement runs (ms). */
export const REVEAL_DELAY = 350;

/** Whether an element's computed position is the fixed or sticky of a menu bar. */
function pinned(element, doc) {
	const position = doc.defaultView?.getComputedStyle(element)?.position;

	return position === 'fixed' || position === 'sticky';
}

/**
 * The nearest ancestor-or-self of `hit` that is a menu bar over the form: fixed or sticky, containing
 * neither the form nor contained by it. Null when there is none: the walk stops at an element that
 * contains the form, because every element above it contains the form too.
 */
function coveringBar(hit, form, doc) {
	for (let element = hit; element !== null; element = element.parentElement) {
		if (element.contains(form)) {
			return null;
		}
		if (!form.contains(element) && pinned(element, doc)) {
			return element;
		}
	}

	return null;
}

/**
 * How much of the form's top a sticky or fixed bar covers now, in pixels: 0 when nothing covers the
 * form's top edge (the form itself is what `elementFromPoint` finds there), and 0 for a cover of more
 * than half the viewport.
 *
 * @param {Element} form
 * @param {Document} doc
 * @param {Window} view
 * @return {number}
 */
export function coveredHeight(form, doc = document, view = doc.defaultView) {
	if (
		typeof doc.elementFromPoint !== 'function' ||
		view === null ||
		view === undefined
	) {
		return 0;
	}
	const rect = form.getBoundingClientRect();
	const viewportHeight =
		view.innerHeight || doc.documentElement?.clientHeight || 0;
	if (!(viewportHeight > 0)) {
		return 0;
	}
	const viewportWidth = view.innerWidth || doc.documentElement?.clientWidth || 0;
	const x = Math.min(
		Math.max(rect.left + rect.width / 2, 0),
		Math.max(viewportWidth - 1, 0)
	);
	let y = Math.max(rect.top, 0);
	let bottom = rect.top;

	for (let step = 0; step < 10; step++) {
		if (y >= viewportHeight) {
			break;
		}
		const hit = doc.elementFromPoint(x, y);
		if (hit === null || hit === undefined) {
			break;
		}
		const bar = coveringBar(hit, form, doc);
		if (bar === null) {
			break;
		}
		const barBottom = bar.getBoundingClientRect().bottom;
		if (!(barBottom > y) || !(barBottom > rect.top)) {
			break;
		}
		bottom = Math.max(bottom, barBottom);
		if (bottom - rect.top > viewportHeight / 2) {
			return 0;
		}
		// Just below this bar: a stacked bar there is found on the next step.
		y = barBottom + 1;
	}

	return Math.max(bottom - rect.top, 0);
}

/**
 * After the form scrolled into view, scrolls back by what covers its top: once after the next frame
 * and once more after `REVEAL_DELAY`, so a bar that becomes fixed or taller only after the scroll is
 * still caught. Does nothing once the person scrolls (wheel, touch, a scrolling key, Tab or a
 * mousedown) in the meantime, or the form leaves the page.
 *
 * @param {Element} form
 * @param {Document} doc
 * @param {Window} view
 * @return {Function} Cancels the pending measurements.
 */
export function uncoverFormTop(
	form,
	doc = document,
	view = doc.defaultView
) {
	if (view === null || view === undefined) {
		return () => {};
	}
	let cancelled = false;
	let scrolled = false;
	const onScrollGesture = () => {
		scrolled = true;
	};
	const onKey = (event) => {
		if (
			[
				'ArrowDown',
				'ArrowUp',
				'PageDown',
				'PageUp',
				'Home',
				'End',
				' ',
				// Tab moves focus (and the browser scrolls to it): the correction must not pull it back.
				'Tab',
			].includes(event.key)
		) {
			scrolled = true;
		}
	};
	view.addEventListener('wheel', onScrollGesture, { passive: true });
	view.addEventListener('touchmove', onScrollGesture, { passive: true });
	// A mousedown starts a scrollbar drag (or an autoscroll), which neither wheel nor keys announce.
	view.addEventListener('mousedown', onScrollGesture);
	view.addEventListener('keydown', onKey);
	const clean = () => {
		view.removeEventListener('wheel', onScrollGesture);
		view.removeEventListener('touchmove', onScrollGesture);
		view.removeEventListener('mousedown', onScrollGesture);
		view.removeEventListener('keydown', onKey);
	};
	const check = () => {
		if (cancelled || scrolled || !form.isConnected) {
			return;
		}
		const covered = coveredHeight(form, doc, view);
		if (covered > 0 && typeof view.scrollBy === 'function') {
			view.scrollBy({ top: -covered, left: 0, behavior: 'instant' });
		}
	};
	const frame =
		typeof view.requestAnimationFrame === 'function'
			? view.requestAnimationFrame(() => check())
			: null;
	if (frame === null) {
		check();
	}
	const timer = view.setTimeout(() => {
		check();
		clean();
	}, REVEAL_DELAY);

	return () => {
		cancelled = true;
		if (frame !== null && typeof view.cancelAnimationFrame === 'function') {
			view.cancelAnimationFrame(frame);
		}
		view.clearTimeout(timer);
		clean();
	};
}
