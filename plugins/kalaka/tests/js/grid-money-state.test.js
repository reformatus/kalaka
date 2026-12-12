/**
 * The money state row of the detail panel (D10-D13): the first line says the items cannot be recalculated (or,
 * with nothing recorded, calculated), the second what that means for a confirmation.
 */
import { act, createElement as h } from 'react';
import { createRoot } from 'react-dom/client';
import MoneyStateRow from '../../src/Admin/app/grid/MoneyStateRow';
import { PANEL } from '../../src/Admin/app/grid/texts';

window.IS_REACT_ACT_ENVIRONMENT = true;

let host;
let root;

beforeEach( () => {
	host = document.createElement( 'div' );
	document.body.appendChild( host );
	root = createRoot( host );
} );

afterEach( () => {
	act( () => root.unmount() );
	host.remove();
} );

const render = async ( props ) => {
	await act( async () => root.render( h( MoneyStateRow, props ) ) );
	return host.textContent;
};

describe( 'the money state row', () => {
	test( 'shows the recalculation lines while something is recorded', async () => {
		const text = await render( { state: { failed: true, recorded: true } } );

		expect( text ).toContain( PANEL.moneyFailed );
		expect( text ).toContain( PANEL.moneyFailedRecorded );
		expect( text ).not.toContain( PANEL.moneyNotComputed );
	} );

	test( 'shows the calculation lines when nothing is recorded yet', async () => {
		const text = await render( { state: { failed: true, recorded: false } } );

		expect( text ).toContain( PANEL.moneyNotComputed );
		expect( text ).toContain( PANEL.moneyNotComputedConfirm );
		expect( text ).not.toContain( PANEL.moneyFailed );
	} );

	test( 'shows nothing without a failed state', async () => {
		expect( await render( { state: null } ) ).toBe( '' );
		expect( await render( { state: { failed: false, recorded: true } } ) ).toBe( '' );
	} );
} );
