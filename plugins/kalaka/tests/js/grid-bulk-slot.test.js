/**
 * The bulk slot: a button per bulk action, acting on the ticked rows or, with nothing ticked, on all matching rows (disabled
 * only when none match), the selection taken at the press; an action without `supportsBulk` has no button.
 */
import { act, createElement } from 'react';
import { createRoot } from 'react-dom/client';
import BulkSlot from '../../src/Admin/app/grid/BulkSlot';

jest.mock( '@wordpress/icons', () => ( { moreVertical: null } ) );

jest.mock( '@wordpress/components', () => {
	const { createElement: h } = require( 'react' );
	return {
		Button: ( { children, onClick, disabled } ) => h( 'button', { onClick: disabled ? undefined : onClick, disabled }, children ),
		Modal: ( { title, children } ) => h( 'div', { id: 'modal', 'data-title': title }, children ),
		// The menu stand-in: a toggle button named by `label`; its items show only while it is open.
		DropdownMenu: ( { label, children } ) => {
			const [ open, setOpen ] = require( 'react' ).useState( false );
			return h(
				'div',
				{ id: 'menu' },
				h( 'button', { id: 'toggle', 'aria-label': label, onClick: () => setOpen( ! open ) } ),
				open && children( { onClose: () => setOpen( false ) } )
			);
		},
		MenuGroup: ( { children } ) => h( 'div', null, children ),
		MenuItem: ( { children, onClick, disabled } ) => h( 'button', { className: 'item', onClick: disabled ? undefined : onClick, disabled }, children ),
	};
} );

window.IS_REACT_ACT_ENVIRONMENT = true;
let root;
let host;
beforeEach( () => {
	host = document.createElement( 'div' );
	document.body.appendChild( host );
	root = createRoot( host );
} );
afterEach( () => {
	act( () => root.unmount() );
	host.remove();
} );
const render = ( actions, rows ) => act( async () => root.render( createElement( BulkSlot, { actions, rows } ) ) );

test( 'with nothing selected the button acts on all matching rows, and is disabled only when none match', async () => {
	const action = { id: 'a', label: 'Küldés', supportsBulk: true, callback: jest.fn() };
	const render2 = ( rows, props ) => act( async () => root.render( createElement( BulkSlot, { actions: [ action ], rows, ...props } ) ) );
	await render2( [], { total: 0 } );
	expect( host.querySelector( 'button' ).disabled ).toBe( true );
	await render2( [], { total: 612 } );
	expect( host.querySelector( 'button' ).disabled ).toBe( false );
	await render2( [ { key: 'K1' } ], { total: 0 } );
	expect( host.querySelector( 'button' ).disabled ).toBe( false );
} );

test( 'the label never changes with the state: nothing ticked, narrowed, or rows ticked', async () => {
	const action = { id: 'a', label: 'Küldés', labelAll: 'Mindenkinek', labelNarrowed: 'A találatoknak', supportsBulk: true, callback: jest.fn() };
	const render2 = ( rows, props ) => act( async () => root.render( createElement( BulkSlot, { actions: [ action ], rows, total: 9, ...props } ) ) );
	await render2( [] );
	expect( host.querySelector( 'button' ).textContent ).toBe( 'Küldés' );
	await render2( [], { narrowed: true } );
	expect( host.querySelector( 'button' ).textContent ).toBe( 'Küldés' );
	await render2( [ { key: 'K1' } ], { narrowed: true } );
	expect( host.querySelector( 'button' ).textContent ).toBe( 'Küldés' );
} );

test( 'the press builds the selection from the rows at that moment: codes when ticked, the view otherwise', async () => {
	const seen = [];
	const Dialog = ( { items, selection } ) => {
		seen.push( { items, selection } );
		return createElement( 'p' );
	};
	const action = { id: 'm', label: 'M', supportsBulk: true, RenderModal: Dialog };
	const selectionOf = ( rows ) => ( rows.length ? { codes: rows.map( ( r ) => r.key ) } : { view: 3 } );
	await act( async () => root.render( createElement( BulkSlot, { actions: [ action ], rows: [], total: 5, selectionOf } ) ) );
	await act( async () => host.querySelector( 'button' ).click() );
	expect( seen[ 0 ] ).toEqual( { items: [], selection: { view: 3 } } );
	await act( async () => root.render( createElement( BulkSlot, { actions: [ action ], rows: [ { key: 'K1' } ], total: 5, selectionOf } ) ) );
	await act( async () => host.querySelector( 'button' ).click() );
	expect( seen[ seen.length - 1 ].selection ).toEqual( { codes: [ 'K1' ] } );
} );

test( 'a callback action gets the selected rows, a modal action opens its modal with them', async () => {
	const callback = jest.fn();
	const Dialog = ( { items } ) => createElement( 'p', { id: 'dlg' }, items.map( ( i ) => i.key ).join( ',' ) );
	const rows = [ { key: 'K1' }, { key: 'K2' } ];
	await render( [ { id: 'c', label: 'C', supportsBulk: true, callback } ], rows );
	await act( async () => host.querySelector( 'button' ).click() );
	expect( callback ).toHaveBeenCalledWith( rows, { selection: { codes: [ 'K1', 'K2' ] } } );
	await render( [ { id: 'm', label: 'M', modalHeader: 'Fej', supportsBulk: true, RenderModal: Dialog } ], rows );
	await act( async () => host.querySelector( 'button' ).click() );
	expect( host.querySelector( '#modal' ).getAttribute( 'data-title' ) ).toBe( 'Fej' );
	expect( host.querySelector( '#dlg' ).textContent ).toBe( 'K1,K2' );
} );

test( 'an action that does not support bulk has no button, and the rows it is not eligible for are left out', async () => {
	await render( [ { id: 'x', label: 'X', callback: jest.fn() } ], [ { key: 'K1' } ] );
	expect( host.querySelector( 'button' ) ).toBeNull();
	const callback = jest.fn();
	await render( [ { id: 'e', label: 'E', supportsBulk: true, isEligible: ( r ) => r.key === 'K2', callback } ], [ { key: 'K1' }, { key: 'K2' } ] );
	await act( async () => host.querySelector( 'button' ).click() );
	expect( callback ).toHaveBeenCalledWith( [ { key: 'K2' } ], { selection: { codes: [ 'K2' ] } } );
} );

test( 'with `menu` the buttons are the items of one menu, after them the extra items, each doing what its button does', async () => {
	const callback = jest.fn();
	const copy = jest.fn();
	const Dialog = () => createElement( 'p', { id: 'dlg' } );
	const actions = [
		{ id: 'c', label: 'C', supportsBulk: true, callback },
		{ id: 'm', label: 'M', modalHeader: 'Fej', supportsBulk: true, RenderModal: Dialog },
	];
	const rows = [ { key: 'K1' } ];
	const props = { actions, rows, total: 5, menu: true, menuLabel: 'Műveletek', extra: [ { title: 'Másol', onClick: copy } ] };
	await act( async () => root.render( createElement( BulkSlot, props ) ) );
	// Closed: only the toggle, named by the label; no button of the actions.
	expect( host.querySelectorAll( 'button' ).length ).toBe( 1 );
	expect( host.querySelector( '#toggle' ).getAttribute( 'aria-label' ) ).toBe( 'Műveletek' );
	await act( async () => host.querySelector( '#toggle' ).click() );
	expect( [ ...host.querySelectorAll( '.item' ) ].map( ( b ) => b.textContent ) ).toEqual( [ 'C', 'M', 'Másol' ] );
	await act( async () => host.querySelectorAll( '.item' )[ 0 ].click() );
	expect( callback ).toHaveBeenCalledWith( rows, { selection: { codes: [ 'K1' ] } } );
	expect( host.querySelectorAll( '.item' ).length ).toBe( 0 );
	await act( async () => host.querySelector( '#toggle' ).click() );
	await act( async () => host.querySelectorAll( '.item' )[ 1 ].click() );
	expect( host.querySelector( '#modal' ).getAttribute( 'data-title' ) ).toBe( 'Fej' );
	await act( async () => host.querySelector( '#toggle' ).click() );
	await act( async () => host.querySelectorAll( '.item' )[ 2 ].click() );
	expect( copy ).toHaveBeenCalledTimes( 1 );
} );

test( 'in the menu an action with nothing to act on is a disabled item, as its button is disabled', async () => {
	const action = { id: 'a', label: 'Küldés', supportsBulk: true, callback: jest.fn() };
	const props = { actions: [ action ], rows: [], total: 0, menu: true, menuLabel: 'Műveletek', extra: [ { title: 'Másol', onClick: jest.fn(), disabled: true } ] };
	await act( async () => root.render( createElement( BulkSlot, props ) ) );
	await act( async () => host.querySelector( '#toggle' ).click() );
	expect( [ ...host.querySelectorAll( '.item' ) ].map( ( b ) => b.disabled ) ).toEqual( [ true, true ] );
} );
