/**
 * The answer dialog (slice B): where focus goes (the first field on open, the field a failed check is about),
 * the checks, the double-submit guard, what it sends and what it hands to `onDone`. An aid request has no yes/no
 * choice (owner 2026-11-30): its figures and amount box show at once and 0 is its „nem”. Like the record dialog's
 * test: the real AnswerDialog with small stand-ins for wp-components; `api.js` and `@wordpress/api-fetch` stay real.
 * Every string is unapproved until the owner ticks its box: [UNAPPROVED T7] to [UNAPPROVED T11], see `REQUESTS`.
 */
import { act, createElement } from 'react';
import { createRoot } from 'react-dom/client';
import apiFetch from '@wordpress/api-fetch';
import AnswerDialog from '../../src/Admin/app/grid/AnswerDialog';
import { MONEY, REQUESTS } from '../../src/Admin/app/grid/texts';

jest.mock( '@wordpress/components', () => {
	const { createElement: h } = require( 'react' );
	const RadioControl = ( { label, selected, options, onChange, help } ) =>
		h(
			'fieldset',
			null,
			h( 'legend', null, label ),
			options.map( ( o ) =>
				h(
					'label',
					{ key: o.value },
					h( 'input', { type: 'radio', value: o.value, checked: selected === o.value, onChange: () => onChange( o.value ) } ),
					o.label
				)
			),
			help
		);
	const TextControl = ( { label, value, onChange, help, ...rest } ) =>
		h(
			'label',
			null,
			label,
			h( 'input', { type: 'text', 'aria-label': label, 'aria-invalid': rest[ 'aria-invalid' ], autoComplete: rest.autoComplete, value, onChange: ( e ) => onChange( e.target.value ) } ),
			help
		);
	const TextareaControl = ( { label, value, onChange, help, ...rest } ) =>
		h(
			'label',
			null,
			label,
			h( 'textarea', { 'aria-label': label, 'aria-invalid': rest[ 'aria-invalid' ], maxLength: rest.maxLength, value, onChange: ( e ) => onChange( e.target.value ) } ),
			help
		);
	const Button = ( { children, ...rest } ) => {
		delete rest.isBusy;
		delete rest.variant;
		return h( 'button', rest, children );
	};
	const Modal = ( { title, children } ) =>
		h( 'div', { role: 'dialog', 'aria-label': title }, h( 'h1', null, title ), children );
	const Notice = ( { children, status } ) => h( 'div', { 'data-notice': status }, children );
	return { Button, Modal, Notice, RadioControl, TextControl, TextareaControl };
} );

jest.mock(
	'@wordpress/api-fetch',
	() => ( {
		__esModule: true,
		default: jest.fn( () => Promise.resolve( { changed: true } ) ),
	} ),
	{ virtual: true }
);

window.IS_REACT_ACT_ENVIRONMENT = true;

const offer = { id: 'offer:church', kind: 'offer', label: 'Egyházi támogatás', state: 'awaiting', amount: null, seat_full: false };
const aid = { id: 'aid', kind: 'aid', label: 'Részvételi támogatás', state: 'awaiting', amount: null };

let host;
let root;
let done;

async function render( item ) {
	host = document.createElement( 'div' );
	document.body.appendChild( host );
	root = createRoot( host );
	done = jest.fn().mockResolvedValue( undefined );
	await act( async () => {
		root.render(
			createElement( AnswerDialog, { config: { rest: '', event: 7 }, code: '92F7', item, onClose: () => {}, onDone: done } )
		);
	} );
	// The opening focus is done before anyone acts.
	await act( async () => {
		jest.advanceTimersByTime( 100 );
	} );
}

const radio = ( value ) => host.querySelector( `input[type="radio"][value="${ value }"]` );
const amountField = () => host.querySelector( 'input[type="text"]' );
const noteField = () => host.querySelector( 'textarea' );
const errorsIn = ( node ) => Array.from( node.querySelectorAll( '.kg-err' ), ( e ) => e.textContent );
const typeNote = async ( value ) => {
	const setter = Object.getOwnPropertyDescriptor( window.HTMLTextAreaElement.prototype, 'value' ).set;
	await act( async () => {
		setter.call( noteField(), value );
		noteField().dispatchEvent( new Event( 'input', { bubbles: true } ) );
	} );
};

async function choose( value ) {
	await act( async () => {
		radio( value ).dispatchEvent( new MouseEvent( 'click', { bubbles: true } ) );
	} );
}

async function type( input, value ) {
	const setter = Object.getOwnPropertyDescriptor( window.HTMLInputElement.prototype, 'value' ).set;
	await act( async () => {
		setter.call( input, value );
		input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
	} );
}

async function submit() {
	await act( async () => {
		host.querySelector( 'form' ).dispatchEvent( new Event( 'submit', { bubbles: true, cancelable: true } ) );
	} );
	await act( async () => {
		jest.advanceTimersByTime( 100 );
	} );
}

beforeEach( () => {
	jest.useFakeTimers();
	apiFetch.mockReset();
	apiFetch.mockResolvedValue( { changed: true } );
} );

afterEach( async () => {
	if ( root ) {
		await act( async () => {
			root.unmount();
		} );
		root = null;
	}
	if ( host ) {
		host.remove();
		host = null;
	}
	jest.useRealTimers();
} );

describe( 'focus', () => {
	test( 'lands on the first field when the dialog opens', async () => {
		await render( offer );
		expect( document.activeElement ).toBe( radio( 'yes' ) );
	} );

	test( 'goes to the choice when none is made', async () => {
		await render( offer );
		await submit();
		expect( host.textContent ).toContain( REQUESTS.answerEmpty );
		expect( document.activeElement ).toBe( radio( 'yes' ) );
		expect( apiFetch ).not.toHaveBeenCalled();
	} );

	test( 'an aid has no choice: the amount box is the only field and takes the focus', async () => {
		await render( aid );
		expect( radio( 'yes' ) ).toBeNull();
		expect( radio( 'no' ) ).toBeNull();
		expect( document.activeElement ).toBe( amountField() );
	} );

	test( 'an aid selects the prefilled amount on open, so typing replaces it (N1861)', async () => {
		const held = {
			...aid,
			aid: {
				full_price: '30000.00000000',
				can_pay: null,
				asked: '12000.00000000',
				max_award: '30000.00000000',
			},
		};
		await render( held );
		const field = amountField();
		expect( document.activeElement ).toBe( field );
		expect( field.value ).toBe( '12000' );
		expect( field.selectionStart ).toBe( 0 );
		expect( field.selectionEnd ).toBe( 5 );
	} );

	test( 'an answered aid opens with its current answer, not the asked amount (N1861)', async () => {
		await render( {
			...aid,
			state: 'approved',
			amount: '5000.00000000',
			aid: {
				full_price: '30000.00000000',
				can_pay: null,
				asked: '12000.00000000',
				max_award: '30000.00000000',
			},
		} );
		expect( amountField().value ).toBe( '5000' );
	} );

	test( 'goes to the amount when the aid has none', async () => {
		await render( aid );
		await submit();
		expect( host.textContent ).toContain( REQUESTS.awardEmpty );
		expect( document.activeElement ).toBe( amountField() );
		expect( apiFetch ).not.toHaveBeenCalled();
	} );
} );

describe( 'the checks', () => {
	test( 'an amount that is not a number is refused with the money dialog\'s text', async () => {
		await render( aid );
		await type( amountField(), 'abc' );
		await submit();
		expect( host.textContent ).toContain( MONEY.amountBad );
		expect( apiFetch ).not.toHaveBeenCalled();
	} );

	test( 'a negative amount is refused too', async () => {
		await render( aid );
		await type( amountField(), '-5' );
		await submit();
		expect( host.textContent ).toContain( MONEY.amountBad );
		expect( apiFetch ).not.toHaveBeenCalled();
	} );

	test( 'an empty amount is an error, not a „nem” (owner 2026-11-30)', async () => {
		await render( aid );
		await submit();
		expect( errorsIn( host ) ).toEqual( [ REQUESTS.awardEmpty ] );
		expect( apiFetch ).not.toHaveBeenCalled();
	} );

	test( 'zero is the „nem”: it sends today\'s no input, with no amount', async () => {
		await render( aid );
		await type( amountField(), '0' );
		await submit();
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		const input = apiFetch.mock.calls[ 0 ][ 0 ].data.input;
		expect( input ).toStrictEqual( {
			event_id: 7,
			code: '92F7',
			request: 'aid',
			answer: 'no',
		} );
		// Exactly today's „Nem”: the refusal is in `answer` alone, never as a zero amount.
		expect( 'amount' in input ).toBe( false );
		expect( done ).toHaveBeenCalledWith( REQUESTS.saved );
	} );
} );

describe( 'the hint under the amount', () => {
	test( 'says that 0 refuses, in the lektor\'s wording, and stands with an error (T1460)', async () => {
		expect( REQUESTS.zeroRefuses ).toBe( '0 Ft megadásával elutasítod a kérelmet.' );
		await render( aid );
		expect( amountField().closest( 'label' ).textContent ).toContain( REQUESTS.zeroRefuses );
		await submit();
		expect( amountField().closest( 'label' ).textContent ).toContain( REQUESTS.awardEmpty );
		expect( amountField().closest( 'label' ).textContent ).toContain( REQUESTS.zeroRefuses );
	} );
} );

describe( 'one message per field', () => {
	test( 'the amount\'s message stays until the next submit, which then sends', async () => {
		await render( aid );
		await submit();
		expect( host.textContent ).toContain( REQUESTS.awardEmpty );
		await type( amountField(), '5000' );
		expect( errorsIn( host ) ).toEqual( [ REQUESTS.awardEmpty ] );
		await submit();
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( done ).toHaveBeenCalledWith( REQUESTS.saved );
	} );

	test( 'the amount message stays under the amount only', async () => {
		await render( aid );
		await submit();
		expect( errorsIn( host ) ).toEqual( [ REQUESTS.awardEmpty ] );
		expect( amountField().closest( 'label' ).textContent ).toContain( REQUESTS.awardEmpty );
	} );
} );

describe( 'the note', () => {
	test( 'always names the note „Megjegyzés”, never a reason, and sends without one (N1183)', async () => {
		await render( offer );
		await choose( 'yes' );
		expect( noteField().closest( 'div' ).parentElement.textContent ).toContain( REQUESTS.noteField );
		// The base's 6.8 ruling renamed every such field to „Megjegyzés”, so `MONEY.reasonField` is that word
		// too; what must not show is the old „Indoklás” wording.
		expect( host.textContent ).not.toContain( 'Indoklás' );
		await submit();
		expect( errorsIn( host ) ).toEqual( [] );
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'has no length limit of its own and the amount field refuses autofill', async () => {
		await render( aid );
		expect( noteField().maxLength ).toBeLessThan( 0 );
		expect( amountField().getAttribute( 'autocomplete' ) ).toBe( 'off' );
	} );

	test( 'over 500 characters is refused, counted by code point, and nothing is sent', async () => {
		await render( offer );
		await choose( 'yes' );
		await typeNote( '😀'.repeat( 501 ) );
		await submit();
		expect( host.textContent ).toContain( REQUESTS.noteTooLong );
		expect( noteField().getAttribute( 'aria-invalid' ) ).toBe( 'true' );
		expect( document.activeElement ).toBe( noteField() );
		expect( apiFetch ).not.toHaveBeenCalled();
	} );

	test( 'exactly 500 characters (1000 UTF-16 units) is sent', async () => {
		await render( offer );
		await choose( 'yes' );
		await typeNote( '😀'.repeat( 500 ) );
		await submit();
		expect( host.textContent ).not.toContain( REQUESTS.noteTooLong );
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
	} );
} );

describe( 'the save', () => {
	test( 'an aid above zero sends the amount; the dialog hands the snackbar text on', async () => {
		await render( aid );
		await type( amountField(), '12000' );
		await submit();
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( JSON.stringify( apiFetch.mock.calls[ 0 ][ 0 ].data ) ).toContain( '"amount":"12000' );
		expect( done ).toHaveBeenCalledWith( REQUESTS.saved );
	} );

	test( 'an aid with the asked amount prefilled sends it as it is, in one step', async () => {
		const held = {
			...aid,
			aid: {
				full_price: '30000.00000000',
				can_pay: null,
				asked: '12000.00000000',
				max_award: '30000.00000000',
			},
		};
		await render( held );
		await submit();
		expect( apiFetch.mock.calls[ 0 ][ 0 ].data.input ).toEqual( {
			event_id: 7,
			code: '92F7',
			request: 'aid',
			answer: 'yes',
			amount: '12000',
		} );
	} );

	test( 'an identical repeat hands on no text', async () => {
		apiFetch.mockResolvedValue( { changed: false, answer: null, over_limit: false } );
		await render( offer );
		await choose( 'no' );
		await submit();
		expect( done ).toHaveBeenCalledWith( '' );
	} );

	test( 'a second submit while the first runs sends nothing more', async () => {
		let release;
		apiFetch.mockReturnValue( new Promise( ( resolve ) => ( release = resolve ) ) );
		await render( offer );
		await choose( 'yes' );
		await typeNote( 'Telefonon megerősítve' );
		await submit();
		await submit();
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		await act( async () => {
			release( { changed: true } );
		} );
		expect( done ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'a failed save keeps the dialog, the general text and what was typed, and a retry sends again', async () => {
		apiFetch.mockRejectedValueOnce( new Error( '422' ) );
		await render( aid );
		await type( amountField(), '5000' );
		await submit();
		expect( host.textContent ).toContain( MONEY.saveFail );
		expect( amountField().value ).toBe( '5000' );
		expect( done ).not.toHaveBeenCalled();
		await submit();
		expect( apiFetch ).toHaveBeenCalledTimes( 2 );
		expect( done ).toHaveBeenCalledWith( REQUESTS.saved );
	} );
} );

describe( 'an offer keeps the choice and its warning', () => {
	test( 'a full offer warns before a yes, above the buttons', async () => {
		await render( { ...offer, state: 'refused', seat_full: true } );
		expect( host.textContent ).not.toContain( REQUESTS.full );
		await choose( 'yes' );
		expect( host.textContent ).toContain( REQUESTS.full );
	} );
} );

describe( 'the aid context (walkthrough 6.8)', () => {
	const held = {
		...aid,
		aid: {
			full_price: '30000.00000000',
			can_pay: null,
			asked: '12000.00000000',
			max_award: '30000.00000000',
		},
	};

	test( 'shows the figures the read carries and hints the asked amount, at once', async () => {
		await render( held );

		const figures = Array.from( host.querySelectorAll( '.kg-aid li' ), ( li ) => li.textContent );
		expect( figures ).toEqual( [
			`${ REQUESTS.figures.full_price }: 30\u00a0000\u00a0Ft`,
			`${ REQUESTS.figures.asked }: 12\u00a0000\u00a0Ft`,
			`${ REQUESTS.figures.max_award }: 30\u00a0000\u00a0Ft`,
		] );
		expect( amountField().value ).toBe( '12000' );
	} );

	test( 'refuses an award above the full price with the act\'s sentence and sends nothing', async () => {
		await render( held );

		await type( amountField(), '30001' );
		await submit();

		expect( errorsIn( host.querySelector( 'form' ) ) ).toContain( REQUESTS.aidAbovePrice );
		expect( apiFetch ).not.toHaveBeenCalled();
	} );

	test( 'without the figures the dialog shows none and hints nothing', async () => {
		await render( aid );

		expect( host.querySelector( '.kg-aid' ) ).toBeNull();
		expect( amountField().value ).toBe( '' );
	} );
} );
