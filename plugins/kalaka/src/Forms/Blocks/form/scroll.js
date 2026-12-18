/**
 * Bringing the form's top back into view on a page change, and uncovering it from a site's sticky or
 * fixed menu bar.
 *
 * On a page change the form scrolls only when its top edge is outside the viewport (with the padding
 * allowance below): a top already in view stays where it is. Otherwise it scrolls smoothly to where
 * the top sits the padding below the viewport top — instantly under `prefers-reduced-motion`. The
 * padding is `FORM_TOP_PADDING`, or more where the site already leaves room
 * (`scroll-margin-top` on the form, `scroll-padding-top` on the page): the larger wins, so such a
 * site keeps the room it arranged.
 *
 * The menu-bar correction measures where the form's top edge sits, at the form's horizontal middle:
 * `elementFromPoint` there gives what is on top, and its nearest fixed or sticky ancestor (one that
 * neither contains the form nor sits inside it) gives how far it reaches down. Looking again just
 * below it adds stacked bars (the WordPress admin bar under a site header, say). More than half the
 * viewport is a full-screen overlay or a cookie wall, not a header, and is ignored. A bar can become
 * fixed or change height only after the scroll (a theme script, as Divi does), so the measurement
 * runs after the scroll settles — the `scrollend` event, with a timeout fallback — and once more
 * shortly after; after an instant scroll (or none) it runs after the next frame and shortly after.
 * A person who scrolls in the meantime (wheel, touch, a scrolling key, Tab, or a mousedown — a
 * scrollbar drag) cancels the correction. A site that already leaves room needs none: nothing covers
 * the form's top edge, so nothing is corrected and the scroll stays as the site arranged it.
 *
 * The browser's own scroll restoration is not touched: on Back/Forward between pages it may still
 * restore a saved position (owner ruling, D3 in the PR). This module only decides the page change's
 * own scroll, on the `move` path.
 */

/** How long after the scroll into view the second measurement runs (ms). */
export const REVEAL_DELAY = 350;

/** The room left above the form's top when a page change scrolls it into view (px). [UNAPPROVED N1350] */
export const FORM_TOP_PADDING = 24;

/** How long to wait for `scrollend` after a smooth scroll before measuring anyway (ms). */
export const SCROLL_END_FALLBACK = 900;

/** Whether a form top at `top` is already in view: at or below the padding and above the viewport's bottom. */
export function isFormTopInView(top, viewportHeight, padding) {
	return viewportHeight > 0 && top >= padding && top < viewportHeight;
}

/** A CSS length in px as a number, or null (a keyword such as `auto`, or a unit this does not read). */
export function paddingPx(value) {
	if (typeof value === 'number') {
		return Number.isFinite(value) && value > 0 ? value : null;
	}
	if (typeof value !== 'string') {
		return null;
	}
	const parsed = Number.parseFloat(value);

	return value.trim().endsWith('px') && Number.isFinite(parsed) && parsed > 0
		? parsed
		: null;
}

/**
 * The padding above the form's top: `FORM_TOP_PADDING`, or the larger of the form's
 * `scroll-margin-top` and the page's `scroll-padding-top` where a site sets one.
 *
 * @param {Element} form
 * @param {Document} doc
 * @param {Window} view
 * @return {number}
 */
export function formTopPadding(form, doc = document, view = doc.defaultView) {
	let padding = FORM_TOP_PADDING;
	const read = (element, property) => {
		if (!element || view === null || view === undefined ||
			typeof view.getComputedStyle !== 'function') {
			return;
		}
		let computed;
		try {
			computed = view.getComputedStyle(element);
		} catch {
			return;
		}
		const value = paddingPx(computed?.[property]);
		if (value !== null) {
			padding = Math.max(padding, value);
		}
	};

	read(form, 'scrollMarginTop');
	read(doc.documentElement, 'scrollPaddingTop');
	read(doc.body, 'scrollPaddingTop');

	return padding;
}

/** Whether the person asked for reduced motion (no `matchMedia`: not reduced). */
export function prefersReducedMotion(view) {
	try {
		return (
			typeof view?.matchMedia === 'function' &&
			view.matchMedia('(prefers-reduced-motion: reduce)').matches === true
		);
	} catch {
		return false;
	}
}

/** The page scroll position that puts a top at `top` exactly `padding` below the viewport top. */
export function scrollTargetY(scrollY, top, padding) {
	return Math.max(0, scrollY + top - padding);
}

/**
 * Runs `done` when the current scroll settles: on `scrollend`, or after `fallbackMs` where that
 * event never comes (an older browser, or a scroll that does not move). Returns a canceller.
 *
 * @param {Window} view
 * @param {Function} done
 * @param {number} fallbackMs
 * @return {Function}
 */
export function afterScrollSettles(view, done, fallbackMs = SCROLL_END_FALLBACK) {
	if (view === null || view === undefined) {
		done();
		return () => {};
	}
	let finished = false;
	let timer = null;
	const finish = () => {
		if (finished) {
			return;
		}
		finished = true;
		clean();
		done();
	};
	const clean = () => {
		if (typeof view.removeEventListener === 'function') {
			view.removeEventListener('scrollend', finish);
		}
		if (timer !== null && typeof view.clearTimeout === 'function') {
			view.clearTimeout(timer);
		}
	};
	if (typeof view.addEventListener === 'function') {
		view.addEventListener('scrollend', finish);
	}
	timer =
		typeof view.setTimeout === 'function'
			? view.setTimeout(finish, fallbackMs)
			: null;
	if (timer === null) {
		finish();
	}

	return () => {
		finished = true;
		clean();
	};
}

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
 * On a page change, brings the form's top into view: nothing when the top edge is already in view
 * (with the padding allowance), otherwise a scroll to where the top sits the padding below the
 * viewport top — smooth, or instant where the person prefers reduced motion. [UNAPPROVED N1350]
 * (24px padding), [UNAPPROVED N1351] (reduced motion: instant, not animated).
 *
 * @param {Element} form
 * @param {Document} doc
 * @param {Window} view
 * @return {Function} Cancels the pending menu-bar correction.
 */
export function scrollFormTopIntoView(
	form,
	doc = document,
	view = doc.defaultView
) {
	if (view === null || view === undefined || typeof form?.getBoundingClientRect !== 'function') {
		return () => {};
	}
	const rect = form.getBoundingClientRect();
	const viewportHeight =
		view.innerHeight || doc.documentElement?.clientHeight || 0;
	const padding = formTopPadding(form, doc, view);
	if (isFormTopInView(rect.top, viewportHeight, padding)) {
		return uncoverFormTop(form, doc, view);
	}
	const behavior = prefersReducedMotion(view) ? 'instant' : 'smooth';
	const target = scrollTargetY(view.scrollY || 0, rect.top, padding);
	let scrolledTo = false;
	try {
		if (typeof view.scrollTo === 'function') {
			view.scrollTo({ top: target, left: 0, behavior });
			scrolledTo = true;
		}
	} catch {
		scrolledTo = false;
	}
	if (!scrolledTo && typeof form.scrollIntoView === 'function') {
		try {
			form.scrollIntoView({ block: 'start', behavior });
			scrolledTo = true;
		} catch {
			scrolledTo = false;
		}
	}

	// A smooth scroll is still moving: the bar measurement must wait until it settles.
	return uncoverFormTop(form, doc, view, {
		waitForScrollEnd: behavior === 'smooth' && scrolledTo,
	});
}

/**
 * After the form scrolled into view, scrolls back by what covers its top: once after the next frame
 * and once more after `REVEAL_DELAY`, so a bar that becomes fixed or taller only after the scroll is
 * still caught. With `waitForScrollEnd` (a smooth scroll is running) the first measurement waits
 * for the scroll to settle (`scrollend`, with a timeout fallback), never mid-animation. Does
 * nothing once the person scrolls (wheel, touch, a scrolling key, Tab or a mousedown) in the
 * meantime, or the form leaves the page.
 *
 * @param {Element} form
 * @param {Document} doc
 * @param {Window} view
 * @param {Object} [options]
 * @param {boolean} [options.waitForScrollEnd]
 * @return {Function} Cancels the pending measurements.
 */
export function uncoverFormTop(
	form,
	doc = document,
	view = doc.defaultView,
	options = {}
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
	let frame = null;
	let timer = null;
	let settleCancel = null;
	const laterCheck = () => {
		timer = view.setTimeout(() => {
			check();
			clean();
		}, REVEAL_DELAY);
	};
	if (options?.waitForScrollEnd) {
		// The gesture listeners above run from the start of the smooth scroll, so a person who
		// takes over the scroll meanwhile (which ends the animation) cancels the correction too.
		settleCancel = afterScrollSettles(view, () => {
			if (!cancelled) {
				check();
				laterCheck();
			}
		});
	} else {
		frame =
			typeof view.requestAnimationFrame === 'function'
				? view.requestAnimationFrame(() => check())
				: null;
		if (frame === null) {
			check();
		}
		laterCheck();
	}

	return () => {
		cancelled = true;
		if (settleCancel !== null) {
			settleCancel();
		}
		if (frame !== null && typeof view.cancelAnimationFrame === 'function') {
			view.cancelAnimationFrame(frame);
		}
		if (timer !== null) {
			view.clearTimeout(timer);
		}
		clean();
	};
}
