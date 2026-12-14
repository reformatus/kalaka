/**
 * Clearing an optional single choice (#407, owner ruling): clicking the chosen option of a single-choice
 * question that is not required again clears it, so it reads as unanswered. One delegated handling on the
 * form, because the radios are re-rendered and branches inserted later; a theme whose custom radio styling
 * moves the click onto the option's label or its text reaches the same handling through that label.
 *
 * "This radio was already checked" is recorded only on a `pointerdown` on the radio or its label, and on
 * the Space `keydown` on the radio. On the `click` that follows, a recorded radio with no `required`
 * attribute in its group is cleared and bubbling `input` and `change` events are dispatched, so the
 * autosave, the conditions, the totals and the remembered ticks follow exactly as for a choice. Arrow-key
 * moves fire a `click` too and must never clear: any other key and a `pointercancel` drop the record, as
 * does a `pointerup` that lands away from the recorded radio's label.
 *
 * Space on a checked radio fires no `click` in Chromium (only `keydown` and `keyup`), while Firefox fires
 * the `click` on `keyup`; both verified in real Chromium and Firefox. So a recorded Space press is cleared
 * on its `keyup`, whose default is prevented, and a `click` that still follows for the same radio is
 * suppressed, so neither browser re-checks it; Space on an unchecked radio keeps the browser's own pick.
 *
 * @param {HTMLFormElement} form The form to guard.
 */
export function guardSingleChoiceClearing(form) {
	let recorded = null;
	let suppress = null;

	const isRadio = (control) =>
		control instanceof Element &&
		control.tagName === 'INPUT' &&
		control.type === 'radio';

	/**
	 * The radio a pointer event belongs to: the radio itself, or the one its option's label names
	 * (`label.control`, the wrapped control when a theme draws its own circle in the label).
	 */
	const radioOf = (event) => {
		const target = event.target;
		if (isRadio(target)) {
			return target;
		}
		const label = target instanceof Element ? target.closest('label') : null;
		const control = label?.control ?? label?.querySelector?.('input');

		return isRadio(control) ? control : null;
	};

	/** Whether the radio's question is required: any radio of its group carrying `required`. */
	const isRequired = (radio) =>
		radio.required ||
		(radio.name !== '' &&
			[...form.querySelectorAll('input[type="radio"]')].some(
				(control) =>
					control.name === radio.name && control.required
			));

	/** Clears the recorded radio and tells the form, exactly as a choice does. */
	const clear = (radio) => {
		recorded = null;
		radio.checked = false;
		radio.dispatchEvent(new Event('input', { bubbles: true }));
		radio.dispatchEvent(new Event('change', { bubbles: true }));
	};

	form.addEventListener('pointerdown', (event) => {
		suppress = null;
		const radio = radioOf(event);
		recorded =
			radio !== null && radio.checked && !radio.disabled ? radio : null;
	});
	form.addEventListener('pointercancel', () => {
		recorded = null;
		suppress = null;
	});
	form.addEventListener('pointerup', (event) => {
		if (recorded !== null && radioOf(event) !== recorded) {
			recorded = null;
		}
	});
	form.addEventListener('keydown', (event) => {
		suppress = null;
		if (
			(event.key === ' ' || event.key === 'Spacebar') &&
			isRadio(event.target)
		) {
			recorded =
				event.target.checked && !event.target.disabled
					? event.target
					: null;
		} else {
			recorded = null;
		}
	});
	form.addEventListener('keyup', (event) => {
		if (
			(event.key === ' ' || event.key === 'Spacebar') &&
			recorded === event.target &&
			isRadio(event.target) &&
			event.target.checked &&
			!event.target.disabled &&
			!isRequired(event.target)
		) {
			// Suppresses a `click` a browser still sends for this press. That one comes before any timer, so a
			// later click with no press of its own (assistive technology) is not swallowed.
			suppress = event.target;
			setTimeout(() => {
				suppress = null;
			});
			event.preventDefault();
			clear(event.target);
		}
	});
	form.addEventListener('click', (event) => {
		if (suppress !== null && event.target === suppress) {
			event.preventDefault();
			suppress = null;
			recorded = null;

			return;
		}
		if (
			recorded !== null &&
			event.target === recorded &&
			isRadio(event.target) &&
			event.target.checked &&
			!isRequired(event.target)
		) {
			clear(event.target);

			return;
		}
		if (isRadio(event.target)) {
			recorded = null;
		}
	});
}
