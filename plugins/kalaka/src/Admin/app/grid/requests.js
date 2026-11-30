/**
 * The pure logic of the requests block (slice B): what a request's state says, whether the dialog asks for an
 * amount, the one check of the dialog, and the ability's input. An aid request takes no yes/no choice (owner
 * 2026-11-30): the amount box shows at once and 0 is its „nem”. No WordPress imports, so Jest runs it as it is.
 *
 */
import { amountString, formatMoney, parseAmount, toMinor } from './money';
import { MONEY, REQUESTS } from './texts';

/** The longest note the server takes, in characters. */
export const NOTE_MAX = 500;

/** The requests of a read: `{ currency, items }`, or an empty list when the read does not carry them. */
export const itemsOf = ( read ) => ( ( read && read.requests && read.requests.items ) || [] );

/**
 * The state line of a request: „Válaszra vár”, „Jóváhagyva”, „Elutasítva”, or the award of a granted aid. An inactive
 * request (its registration is not registered, N655) shows „–” (not applicable), as the grid's awaits column does:
 * never „Válaszra vár” and never „Nem” (owner rulings 6.2/6.3).
 */
export function stateText( item, currency ) {
	if ( item.state === 'inactive' ) {
		return REQUESTS.notApplicable;
	}
	if ( item.state === 'awaiting' ) {
		return REQUESTS.awaiting;
	}
	if ( item.state === 'approved' ) {
		return item.kind === 'aid' && item.amount !== null
			? REQUESTS.award.replace( '%s', formatMoney( item.amount, currency ) )
			: REQUESTS.approved;
	}
	return REQUESTS.refused;
}

/**
 * An aid is an award, so its dialog asks for the amount at once, with no yes/no choice (owner 2026-11-30). An offer
 * has a fixed amount and no box, so it keeps the choice instead. [UNAPPROVED N1860]
 */
export const asksAmount = ( item ) => item.kind === 'aid';

/**
 * The answer an aid sends for what the box holds (owner 2026-11-30): 0 is today's „Nem” input, anything above it a
 * „yes” with the amount. The check has already refused a text that is not a number. [UNAPPROVED N1862]
 */
export function aidAnswer( amount ) {
	return parseAmount( amount ) === 0 ? 'no' : 'yes';
}

/**
 * The warning before a "yes" that would go over the limit: a refused offer whose pool is full now. The server
 * says so (`seat_full`); the answer may still be given.
 */
export const warnsFull = ( item, answer ) => !! item.seat_full && answer === 'yes';

/**
 * The aid figures the dialog shows (owner 2026-11-27, walkthrough 6.8): the read's own amounts, labelled; empty
 * when the read carries none (a holder whose view/grant gives no money fields). [UNAPPROVED T8]
 */
export function aidFigures( item ) {
	const aid = item && item.kind === 'aid' ? item.aid : null;
	if ( ! aid ) {
		return [];
	}
	return [ 'full_price', 'can_pay', 'asked', 'max_award' ]
		.filter( ( key ) => aid[ key ] !== null && aid[ key ] !== undefined )
		.map( ( key ) => ( { key, label: REQUESTS.figures[ key ], value: aid[ key ] } ) );
}

/** The aid's `asked` amount, hinted in the dialog's field: „12000”, or '' when the read carries none. */
export function hintedAmount( item ) {
	const minor = item && item.aid && item.aid.asked ? toMinor( item.aid.asked ) : null;
	return minor !== null && minor > 0 ? amountString( minor ) : '';
}

/**
 * What the aid's amount box opens with (owner 2026-11-30): the amount the participant asked for while the request
 * awaits, and once it is answered the current answer, the award or 0 after a refusal (the „nem” the record keeps).
 * Empty when the read carries no amount (a holder whose view/grant gives no money fields). [UNAPPROVED N1861]
 */
export function prefillAmount( item ) {
	if ( ! item ) {
		return '';
	}
	if ( item.state === 'awaiting' ) {
		return hintedAmount( item );
	}
	const carries = item.amount !== null && item.amount !== undefined;
	if ( item.state === 'approved' ) {
		const minor = carries ? toMinor( item.amount ) : null;
		return minor === null ? '' : amountString( minor );
	}
	return item.state === 'refused' && carries ? '0' : '';
}

/**
 * The dialog's check of the amount box: an aid needs an amount (empty is not „nem”, owner 2026-11-30), a number, and
 * no more than the read's `max_award`, the full price the act refuses above (`AidAbovePrice`, the same sentence). 0
 * passes: it is the „nem”. A message, or an empty string when it may be sent. A holder without the aid figures gets
 * the amount checks only, and the act still refuses. [UNAPPROVED T8]
 */
export function validateAnswer( item, amount ) {
	if ( ! asksAmount( item ) ) {
		return '';
	}
	if ( String( amount ).trim() === '' ) {
		return REQUESTS.awardEmpty;
	}
	const minor = parseAmount( amount );
	if ( minor === null ) {
		return MONEY.amountBad;
	}
	const max = item.aid && item.aid.max_award ? toMinor( item.aid.max_award ) : null;
	return max !== null && minor > max ? REQUESTS.aidAbovePrice : '';
}

/**
 * The note's check, on the text that is sent (trimmed): at most 500 characters, counted by character, not by UTF-16 unit, so the field has no
 * `maxLength` of its own (as the confirmation dialog's reason). A message, or an empty string.
 */
export function validateNote( item, answer, note ) {
	const text = String( note ).trim();
	return Array.from( text ).length > NOTE_MAX ? REQUESTS.noteTooLong : '';
}

/**
 * The input of `kalaka/answer-request`: the note only when it has text. An aid sends the answer its amount means (0 is
 * „no”, exactly today's „Nem” input, with no amount key), and the amount only for a „yes”; an offer sends the chosen
 * answer.
 */
export function buildAnswer( event, code, item, answer, amount, note ) {
	const given = asksAmount( item ) ? aidAnswer( amount ) : answer;
	const input = { event_id: event, code, request: item.id, answer: given };
	if ( given === 'yes' && asksAmount( item ) ) {
		input.amount = amountString( parseAmount( amount ) );
	}
	if ( String( note ).trim() !== '' ) {
		input.note = String( note ).trim();
	}
	return input;
}

/** The snackbar after a save: none when the act changed nothing (an identical repeat), so it never claims a save. */
export const savedText = ( result ) => ( result && result.changed === false ? '' : REQUESTS.saved );
