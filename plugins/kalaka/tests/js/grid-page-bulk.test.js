/**
 * The grid's bulk action „Levél küldése”: DataViews gets an action only on a tab whose configuration says it carries
 * the manual mail, and the ticked rows are cleared when the tab, the page or the filters change.
 *
 * The real Page with small stand-ins, as `grid-page-sums.test.js`; the DataViews stand-in records its props.
 */
import { act, createElement } from 'react';
import { createRoot } from 'react-dom/client';
import * as api from '../../src/Admin/app/grid/api';
import Page from '../../src/Admin/app/grid/Page';

jest.mock( '../../src/Admin/app/grid/api', () => ( {
	fetchPage: jest.fn(),
	fetchSums: jest.fn(),
	fetchAll: jest.fn(),
} ) );

jest.mock( '@wordpress/components', () => {
	const { createElement: h } = require( 'react' );
	const Button = ( { children, label } ) => h( 'button', null, children || label );
	// The menu stand-in: a toggle named by `label`; its items show only while it is open.
	const DropdownMenu = ( { label, children } ) => {
		const [ open, setOpen ] = require( 'react' ).useState( false );
		return h(
			'div',
			{ className: 'menu' },
			h( 'button', { className: 'toggle', 'aria-label': label, onClick: () => setOpen( ! open ) } ),
			open && children( { onClose: () => setOpen( false ) } )
		);
	};
	return {
		Button,
		DropdownMenu,
		MenuGroup: ( { children } ) => h( 'div', null, children ),
		MenuItem: ( { children, onClick } ) => h( 'button', { className: 'item', onClick }, children ),
		SelectControl: () => null,
		SnackbarList: () => null,
		Tooltip: ( { children } ) => children,
	};
} );
jest.mock( '@wordpress/icons', () => ( { update: null, moreVertical: null } ) );
jest.mock( '@wordpress/dataviews/wp', () => {
	const { createElement: h } = require( 'react' );
	const DataViews = ( props ) => {
		globalThis.lastDataViews = props;
		return h( 'div', null, props.children );
	};
	DataViews.Search = () => null;
	DataViews.FiltersToggle = () => null;
	DataViews.FiltersToggled = () => null;
	DataViews.Layout = () => null;
	DataViews.Pagination = () => null;
	DataViews.BulkActionToolbar = () => null;
	return { DataViews };
} );
// The bulk action's dialog is the mail module's (its own test); here it is only offered.
jest.mock( '../../src/Admin/app/mail/bulk', () => ( {
	manualMailAction: () => ( { id: 'mail', label: 'Levél küldése', supportsBulk: true, callback: () => globalThis.mailSent() } ),
} ) );
jest.mock( '../../src/Admin/app/grid/Tabs', () => ( { __esModule: true, default: () => null, tabUrl: () => '' } ) );
// The sum row shows the column menu in place; the menu is one button that ticks the member „x”.
jest.mock( '../../src/Admin/app/grid/SumRow', () => ( {
	__esModule: true,
	default: ( { columns, menuFor } ) => menuFor( columns[ 0 ] ),
} ) );
jest.mock( '../../src/Admin/app/grid/ColumnMenu', () => {
	const { createElement: h } = require( 'react' );
	return {
		__esModule: true,
		default: ( { column, chosen, onToggle } ) =>
			h(
				'button',
				{ id: 'pick', 'data-chosen': JSON.stringify( chosen ), onClick: () => onToggle( column, 'x', true ) },
				'pick'
			),
	};
} );
jest.mock( '../../src/Admin/app/grid/DetailPanel', () => {
	const { createElement: h } = require( 'react' );
	return { __esModule: true, default: ( { onSaved } ) => h( 'button', { id: 'saved', onClick: onSaved }, 'saved' ) };
} );

window.IS_REACT_ACT_ENVIRONMENT = true;
window.ResizeObserver = class {
	observe() {}
	disconnect() {}
};


const column = { column: 'state', label: 'Állapot', type: 'text', sortable: true, numeric: false };
const tab = ( key, manualMail ) => ( { key, view: 'v', grant: 0, columns: [ column ], counts: {}, condition: null, manualMail } );
const config = {
	rest: '/kalaka/v1',
	perPages: [ 50 ],
	current: 'a',
	tabs: [ tab( 'a', true ), tab( 'b', false ) ],
};

let root;
let host;
const flush = () => act( async () => {} );
const matchMedia = ( matches ) => {
	window.matchMedia = ( query ) => ( { matches, media: query, addEventListener: () => {}, removeEventListener: () => {} } );
};

beforeEach( () => {
	globalThis.mailSent = jest.fn();
	delete window.matchMedia;
	api.fetchPage.mockReset().mockResolvedValue( { rows: [ { key: 'K1', values: { state: 'a' } } ], total: 1 } );
	api.fetchSums.mockReset().mockResolvedValue( { state: { members: [] } } );
	host = document.createElement( 'div' );
	document.body.appendChild( host );
	root = createRoot( host );
} );

afterEach( () => {
	act( () => root.unmount() );
	host.remove();
} );

test( 'a tab that carries the manual mail has the bulk action, and the selection is the grid\'s own state', async () => {
	await act( async () => root.render( createElement( Page, { config } ) ) );
	await flush();
	expect( globalThis.lastDataViews.actions ).toHaveLength( 1 );
	expect( globalThis.lastDataViews.selection ).toEqual( [] );
	await act( async () => globalThis.lastDataViews.onChangeSelection( [ 'K1' ] ) );
	expect( globalThis.lastDataViews.selection ).toEqual( [ 'K1' ] );
} );

test( 'a tab that does not carry it has no action at all', async () => {
	await act( async () => root.render( createElement( Page, { config: { ...config, current: 'b' } } ) ) );
	await flush();
	expect( globalThis.lastDataViews.actions ).toEqual( [] );
} );

describe( 'the action bar\'s count prefix', () => {
	const prefix = () => host.querySelector( '.kg-bulkbar-prefix' );
	const load = async ( total ) => {
		api.fetchPage.mockResolvedValue( { rows: [ { key: 'K1', values: { state: 'a' } }, { key: 'K2', values: { state: 'b' } } ], total } );
		await act( async () => root.render( createElement( Page, { config } ) ) );
		await flush();
	};

	test( 'nothing ticked and no filter or search: all the rows of the tab', async () => {
		await load( 7 );
		expect( prefix().textContent ).toBe( '7 összesen:' );
		expect( host.querySelector( '.kg-bulkbar-sep' ) ).not.toBeNull();
	} );

	test( 'nothing ticked and a search on: the rows it leaves', async () => {
		await load( 7 );
		api.fetchPage.mockResolvedValue( { rows: [ { key: 'K1', values: { state: 'a' } } ], total: 3 } );
		await act( async () => globalThis.lastDataViews.onChangeView( { ...globalThis.lastDataViews.view, search: 'kov' } ) );
		await flush();
		expect( prefix().textContent ).toBe( '3 találat:' );
	} );

	test( 'the four states tell a search from a filter: none, search, filter, both, ticked', async () => {
		await load( 7 );
		expect( prefix().textContent ).toBe( '7 összesen:' );
		// A search on its own.
		await act( async () => globalThis.lastDataViews.onChangeView( { ...globalThis.lastDataViews.view, search: 'kov' } ) );
		await flush();
		expect( prefix().textContent ).toBe( '7 találat:' );
		// A filter alone.
		await act( async () =>
			globalThis.lastDataViews.onChangeView( {
				...globalThis.lastDataViews.view,
				search: '',
				filters: [ { field: 'state', operator: 'is', value: 'a' } ],
			} )
		);
		await flush();
		expect( prefix().textContent ).toBe( '7 szűrt:' );
		// Both: the search wins.
		await act( async () => globalThis.lastDataViews.onChangeView( { ...globalThis.lastDataViews.view, search: 'kov' } ) );
		await flush();
		expect( prefix().textContent ).toBe( '7 találat:' );
		// Ticked rows beat every count.
		await act( async () => globalThis.lastDataViews.onChangeSelection( [ 'K1' ] ) );
		expect( prefix().textContent ).toBe( '1 kiválasztva:' );
	} );

	test( 'rows ticked: how many are ticked', async () => {
		await load( 7 );
		await act( async () => globalThis.lastDataViews.onChangeSelection( [ 'K1', 'K2' ] ) );
		expect( prefix().textContent ).toBe( '2 kiválasztva:' );
		await act( async () => globalThis.lastDataViews.onChangeSelection( [] ) );
		expect( prefix().textContent ).toBe( '7 összesen:' );
	} );

	test( 'the buttons\' labels do not follow the state', async () => {
		await load( 7 );
		const before = Array.from( host.querySelectorAll( '.kg-bulkbar-actions button' ) ).map( ( b ) => b.textContent );
		await act( async () => globalThis.lastDataViews.onChangeSelection( [ 'K1' ] ) );
		const after = Array.from( host.querySelectorAll( '.kg-bulkbar-actions button' ) ).map( ( b ) => b.textContent );
		expect( after ).toEqual( before );
	} );
} );

describe( 'the toolbar at the phone breakpoint', () => {
	const load = async () => {
		await act( async () => root.render( createElement( Page, { config } ) ) );
		await flush();
	};
	const toolbar = () => host.querySelector( '.kg-bulkbar-actions' );
	const texts = ( selector ) => [ ...toolbar().querySelectorAll( selector ) ].map( ( b ) => b.textContent );

	test( 'wide: the two buttons, no menu', async () => {
		matchMedia( false );
		await load();
		expect( texts( 'button' ) ).toEqual( [ 'Levél küldése', 'Táblázat másolása' ] );
		expect( toolbar().querySelector( '.menu' ) ).toBeNull();
	} );

	test( 'narrow: one „Műveletek” menu with the two items, the mail one doing what its button does', async () => {
		matchMedia( true );
		await load();
		expect( texts( 'button' ) ).toEqual( [ '' ] );
		expect( toolbar().querySelector( '.toggle' ).getAttribute( 'aria-label' ) ).toBe( 'Műveletek' );
		await act( async () => toolbar().querySelector( '.toggle' ).click() );
		expect( texts( '.item' ) ).toEqual( [ 'Levél küldése', 'Táblázat másolása' ] );
		await act( async () => toolbar().querySelectorAll( '.item' )[ 0 ].click() );
		expect( globalThis.mailSent ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'narrow: the copy item copies the table', async () => {
		matchMedia( true );
		api.fetchAll.mockReset().mockResolvedValue( [ { key: 'K1', values: { state: 'a' } } ] );
		const write = jest.fn().mockReturnValue( true );
		document.execCommand = write;
		await load();
		await act( async () => toolbar().querySelector( '.toggle' ).click() );
		await act( async () => toolbar().querySelectorAll( '.item' )[ 1 ].click() );
		await flush();
		expect( api.fetchAll ).toHaveBeenCalledTimes( 1 );
		expect( write ).toHaveBeenCalledTimes( 1 );
	} );
} );
