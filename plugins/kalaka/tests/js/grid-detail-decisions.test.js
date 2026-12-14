/**
 * The detail panel's decision rows (D20): shown for a live registration with a fresh read, hidden when the
 * read is stale or the registration is withdrawn or removed (the confirmation row's own condition).
 */
import { act, createElement as h } from 'react';
import { createRoot } from 'react-dom/client';
import DetailPanel from '../../src/Admin/app/grid/DetailPanel';

jest.mock( '@wordpress/components', () => {
	const { createElement: hh, useState } = require( 'react' );
	const Button = ( { children, label, onClick, ...rest } ) => hh( 'button', { 'aria-label': label || rest[ 'aria-label' ], onClick }, children );
	const TabPanel = ( { tabs, initialTabName, children } ) => {
		const [ name ] = useState( initialTabName );
		return hh( 'div', null, hh( 'div', { 'data-tab': name }, tabs.length ? children( tabs[ 0 ] ) : null ) );
	};
	return { Button, TabPanel, SnackbarList: () => null, VisuallyHidden: () => null };
} );
jest.mock( '../../src/Admin/app/grid/api', () => ( { fetchDetail: jest.fn(), detailProblem: jest.fn( () => 'failed' ) } ) );
const mockReloads = [];
jest.mock( '../../src/Admin/app/grid/StatusActs', () => ( props ) => {
	mockReloads.push( props.reload );
	return null;
} );
jest.mock( '../../src/Admin/app/grid/ManualConfirmation', () => () => null );
jest.mock( '../../src/Admin/app/grid/MoneyTab', () => () => null );
jest.mock( '../../src/Admin/app/grid/FieldsBlock', () => () => null );

window.IS_REACT_ACT_ENVIRONMENT = true;

const lateFee = {
	kind: 'late_fee',
	label: 'Késedelmi díj',
	state: 'late',
	state_label: 'Van, nem fizetett időben',
	marks: { late: { icon: 'warning', tone: 'warning' } },
};

const detailOf = ( status ) => ( {
	registration: {
		name: 'X',
		code: 'AB12',
		status,
		status_label: 'X',
		decisions: [ lateFee ],
	},
	can: {},
	fields: [],
} );

let host;
let root;
const mount = async ( detail ) => {
	require( '../../src/Admin/app/grid/api' ).fetchDetail.mockResolvedValue( detail );
	host = document.createElement( 'div' );
	document.body.appendChild( host );
	root = createRoot( host );
	await act( async () => {
		root.render( h( DetailPanel, { config: {}, code: 'AB12', again: 0, onClose() {}, onSaved() {} } ) );
	} );
};
afterEach( () => {
	act( () => root.unmount() );
	host.remove();
} );

describe( 'the decision rows in the panel', () => {
	test( 'a live registration shows the judgement', async () => {
		await mount( detailOf( 'registered' ) );
		expect( host.querySelector( '.kg-panel-decision' ) ).not.toBeNull();
		expect( host.textContent ).toContain( 'Késedelmi díj' );
	} );

	test( 'a withdrawn registration shows no decision row', async () => {
		await mount( detailOf( 'withdrawn' ) );
		expect( host.querySelector( '.kg-panel-decision' ) ).toBeNull();
	} );

	test( 'a stale read shows no decision row', async () => {
		await mount( detailOf( 'registered' ) );
		expect( host.querySelector( '.kg-panel-decision' ) ).not.toBeNull();

		require( '../../src/Admin/app/grid/api' ).fetchDetail.mockRejectedValue( new Error( 'down' ) );
		await act( async () => {
			await mockReloads[ mockReloads.length - 1 ]();
		} );
		expect( host.querySelector( '.kg-panel-decision' ) ).toBeNull();
	} );
} );
