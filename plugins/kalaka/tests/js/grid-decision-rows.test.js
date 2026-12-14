/**
 * The detail panel's decision rows (D20): the late fee's kind and state labels with the grid's mark; an exempt
 * state has no mark; nothing at all when the read has no such decision or only core's confirmation.
 */
import { act, createElement as h } from 'react';
import { createRoot } from 'react-dom/client';
import { DecisionRows } from '../../src/Admin/app/grid/PanelRows';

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

const marks = {
	on_time: { icon: 'yes-alt', tone: 'ok' },
	late: { icon: 'warning', tone: 'warning' },
};

const render = async ( decisions ) => {
	await act( async () => root.render( h( DecisionRows, { decisions } ) ) );
	return host.textContent;
};

describe( 'the decision rows', () => {
	test( 'a late judgement shows its kind and state labels and its warning mark', async () => {
		const text = await render( [
			{
				kind: 'late_fee',
				label: 'Késedelmi díj',
				state: 'late',
				state_label: 'Van, nem fizetett időben',
				marks,
			},
		] );

		expect( text ).toContain( 'Késedelmi díj' );
		expect( text ).toContain( 'Van, nem fizetett időben' );
		const icon = host.querySelector( '.kg-panel-decision .dashicons' );
		expect( icon ).not.toBeNull();
		expect( icon.className ).toContain( 'dashicons-warning' );
		expect( icon.className ).toContain( 'kg-warning' );
	} );

	test( 'an exempt judgement shows its labels without a mark', async () => {
		const text = await render( [
			{
				kind: 'late_fee',
				label: 'Késedelmi díj',
				state: 'exempt',
				state_label: 'Mentes',
				marks,
			},
		] );

		expect( text ).toContain( 'Késedelmi díj' );
		expect( text ).toContain( 'Mentes' );
		expect( host.querySelector( '.kg-panel-decision .dashicons' ) ).toBeNull();
	} );

	test( 'shows no row without a decision or with only core confirmation', async () => {
		expect( await render( [] ) ).toBe( '' );
		expect( await render( undefined ) ).toBe( '' );
		expect( await render( [
			{
				kind: 'confirmation',
				label: 'Visszaigazolás',
				state: 'confirmed',
				state_label: 'Visszaigazolva',
				marks: { confirmed: { icon: 'yes-alt', tone: 'ok' } },
			},
		] ) ).toBe( '' );
		expect( host.querySelector( '.kg-panel-decision' ) ).toBeNull();
	} );
} );
