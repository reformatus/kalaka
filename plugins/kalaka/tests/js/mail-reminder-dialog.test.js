/**
 * The payment reminder's moments dialog and „Azonnali kiküldés” window (issue #306, D9–D11, D13, AC1, AC9):
 * the default row, D11's refusals, the trash disabled on one row, sending order on save, and both windows —
 * „Mégsem” changes nothing, the confirm button does the act, and no window shows with nothing to queue.
 */
jest.mock( '../../src/Admin/app/mail/event-page.scss', () => ( {} ) );
jest.mock( '@wordpress/api-fetch', () => ( { __esModule: true, default: jest.fn() } ), { virtual: true } );
jest.mock( '@wordpress/icons', () => ( { trash: 'trash-icon' } ) );
jest.mock( '@wordpress/components', () => {
	const { createElement: h } = require( 'react' );
	const Button = ( { children, onClick, disabled, ...rest } ) => {
		delete rest.icon;
		delete rest.variant;
		delete rest.isBusy;
		return h( 'button', { type: 'button', onClick, disabled, ...rest }, children );
	};
	const Modal = ( { children, title } ) =>
		h( 'div', { className: 'mock-modal' }, title ? h( 'h2', null, title ) : null, children );
	return { Button, Modal };
} );
jest.mock( '../../src/Admin/app/grid/api', () => ( { runAbility: jest.fn() } ) );

const { act, createElement: h } = require( 'react' );
const { createRoot } = require( 'react-dom/client' );
const apiFetch = require( '@wordpress/api-fetch' ).default;
const { runAbility } = require( '../../src/Admin/app/grid/api' );

const TEXTS = {
	actFail: 'A művelet nem sikerült. Próbáld újra.',
	cancel: 'Mégsem',
	save: 'Mentés',
	reminderTitle: 'Küldési pont: Közeledő fizetési határidő',
	reminderGroup: 'Mikor menjen ki a levél?',
	reminderRowMid: 'nappal a fizetési határidő előtt,',
	reminderRowEnd: 'órától',
	reminderDaysField: 'Hány nappal a fizetési határidő előtt',
	reminderTimeField: 'Küldés kezdete (óra:perc)',
	reminderAdd: 'Időpont hozzáadása',
	reminderRemove: 'Időpont törlése',
	reminderEmpty: 'Legalább egy időpontot meg kell adni.',
	reminderDuplicate: 'Ez az időpont már szerepel a listában.',
	reminderDaysInvalid: 'A napok száma csak 0 és 365 közötti egész szám lehet.',
	reminderTimeMissing: 'Minden sorban add meg, hány órától menjen ki a levél.',
	immediateTitle: 'Azonnali kiküldés',
	immediateEnableBody: 'Bekapcsolás után %d jelentkező néhány percen belül megkapja az emlékeztetőt.',
	immediateSaveBody: 'Mentés után %d jelentkező néhány percen belül megkapja az emlékeztetőt.',
	immediateEnable: 'Bekapcsolás és kiküldés',
	immediateSave: 'Mentés és kiküldés',
};

window.kalakaMailPage = {
	event: 7,
	rest: '/kalaka-admin/v1',
	bodies: [],
	batches: [],
	texts: TEXTS,
	urls: {},
	reminder: { enabled: false, moments: [ { days_before: 3, time: '08:00' } ] },
};

const {
	ReminderSettingsModal,
	validateReminderRows,
	normalizedReminderRows,
} = require( '../../src/Admin/app/mail/ReminderDialog' );
const { bindSwitch } = require( '../../src/Admin/app/mail/event-page' );

let root;
beforeEach( () => {
	jest.spyOn( console, 'error' ).mockImplementation( () => {} );
	document.body.innerHTML = '<div id="host"></div>';
	root = createRoot( document.getElementById( 'host' ) );
	jest.clearAllMocks();
} );

afterEach( () => {
	act( () => root.unmount() );
	jest.restoreAllMocks();
} );

const flush = () => new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

function type( input, value ) {
	const setter = Object.getOwnPropertyDescriptor(
		window.HTMLInputElement.prototype,
		'value'
	).set;
	act( () => {
		setter.call( input, value );
		input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		input.dispatchEvent( new Event( 'change', { bubbles: true } ) );
	} );
}

const byLabel = ( label ) => document.querySelector( `[aria-label="${ label }"]` );
const buttonByText = ( text ) =>
	[ ...document.querySelectorAll( 'button' ) ].find( ( b ) => b.textContent === text );

function renderDialog( props = {} ) {
	const close = jest.fn();
	const save = jest.fn().mockResolvedValue( {} );
	const preview = jest.fn().mockResolvedValue( 0 );
	act( () => {
		root.render(
			h( ReminderSettingsModal, {
				texts: TEXTS,
				enabled: false,
				initial: [ { days_before: 3, time: '08:00' } ],
				previewCount: preview,
				saveMoments: save,
				close,
				...props,
			} )
		);
	} );
	return { close, save, preview };
}

test( 'the dialog shows the default row, and the trash is disabled while one row stands', () => {
	renderDialog();

	expect( document.body.textContent ).toContain( TEXTS.reminderTitle );
	expect( document.body.textContent ).toContain( TEXTS.reminderGroup );
	expect( byLabel( TEXTS.reminderDaysField ).value ).toBe( '3' );
	expect( byLabel( TEXTS.reminderTimeField ).value ).toBe( '08:00' );
	expect( document.body.textContent ).toContain( TEXTS.reminderRowMid );
	expect( document.body.textContent ).toContain( TEXTS.reminderRowEnd );
	expect( byLabel( TEXTS.reminderRemove ).disabled ).toBe( true );

	act( () => buttonByText( TEXTS.reminderAdd ).click() );
	expect( byLabel( TEXTS.reminderRemove ).disabled ).toBe( false );
} );

test( "the refusals are D11's, judged row by row before saving", async () => {
	const { save } = renderDialog();
	const days = byLabel( TEXTS.reminderDaysField );
	const time = byLabel( TEXTS.reminderTimeField );

	type( days, '366' );
	await act( async () => buttonByText( TEXTS.save ).click() );
	expect( document.body.textContent ).toContain( TEXTS.reminderDaysInvalid );

	type( days, '1.5' );
	await act( async () => buttonByText( TEXTS.save ).click() );
	expect( document.body.textContent ).toContain( TEXTS.reminderDaysInvalid );

	type( days, '3' );
	type( time, '' );
	await act( async () => buttonByText( TEXTS.save ).click() );
	expect( document.body.textContent ).toContain( TEXTS.reminderTimeMissing );

	act( () => buttonByText( TEXTS.reminderAdd ).click() );
	const dayInputs = document.querySelectorAll( `[aria-label="${ TEXTS.reminderDaysField }"]` );
	const timeInputs = document.querySelectorAll( `[aria-label="${ TEXTS.reminderTimeField }"]` );
	type( timeInputs[ 0 ], '08:00' );
	type( dayInputs[ 1 ], '3' );
	type( timeInputs[ 1 ], '08:00' );
	await act( async () => buttonByText( TEXTS.save ).click() );
	expect( document.body.textContent ).toContain( TEXTS.reminderDuplicate );

	expect( save ).not.toHaveBeenCalled();
} );

test( 'the row validation judges an empty list and a missing time too', () => {
	expect( validateReminderRows( [], TEXTS ) ).toBe( TEXTS.reminderEmpty );
	expect( validateReminderRows( [ { days: '', time: '08:00' } ], TEXTS ) ).toBe(
		TEXTS.reminderDaysInvalid
	);
	expect( validateReminderRows( [ { days: '3', time: '' } ], TEXTS ) ).toBe(
		TEXTS.reminderTimeMissing
	);
	expect( validateReminderRows( [ { days: '0', time: '08:00' } ], TEXTS ) ).toBeNull();
} );

test( 'a valid save sends the rows in sending order, with no preview while off', async () => {
	const { save, preview, close } = renderDialog();

	act( () => buttonByText( TEXTS.reminderAdd ).click() );
	const dayInputs = document.querySelectorAll( `[aria-label="${ TEXTS.reminderDaysField }"]` );
	const timeInputs = document.querySelectorAll( `[aria-label="${ TEXTS.reminderTimeField }"]` );
	type( dayInputs[ 0 ], '1' );
	type( timeInputs[ 0 ], '09:00' );
	type( dayInputs[ 1 ], '3' );
	type( timeInputs[ 1 ], '08:00' );
	await act( async () => buttonByText( TEXTS.save ).click() );

	expect( preview ).not.toHaveBeenCalled();
	expect( save ).toHaveBeenCalledWith( [
		{ days_before: 3, time: '08:00' },
		{ days_before: 1, time: '09:00' },
	] );
	expect( close ).toHaveBeenCalled();
} );

test( 'saving while on asks first with the count; cancel changes nothing, confirm saves', async () => {
	const preview = jest.fn().mockResolvedValue( 2 );
	const { save } = renderDialog( { enabled: true, previewCount: preview } );

	await act( async () => buttonByText( TEXTS.save ).click() );
	expect( preview ).toHaveBeenCalledWith( [ { days_before: 3, time: '08:00' } ] );
	expect( document.body.textContent ).toContain( TEXTS.immediateTitle );
	expect( document.body.textContent ).toContain(
		'Mentés után 2 jelentkező néhány percen belül megkapja az emlékeztetőt.'
	);
	// A real WordPress Modal closes its siblings, so the window has to sit inside the settings dialog.
	const [ dialog, window_ ] = document.querySelectorAll( '.mock-modal' );
	expect( dialog.contains( window_ ) ).toBe( true );
	expect( save ).not.toHaveBeenCalled();

	await act( async () => buttonByText( TEXTS.immediateSave ).click() );
	expect( save ).toHaveBeenCalledWith( [ { days_before: 3, time: '08:00' } ] );
} );

test( 'saving while on with nothing to queue shows no window', async () => {
	const { save } = renderDialog( {
		enabled: true,
		previewCount: jest.fn().mockResolvedValue( 0 ),
	} );

	await act( async () => buttonByText( TEXTS.save ).click() );

	expect( document.body.textContent ).not.toContain( TEXTS.immediateTitle );
	expect( save ).toHaveBeenCalled();
} );

const TOGGLE = `
	<span class="components-form-toggle">
		<input type="checkbox" class="components-form-toggle__input"
			data-kalaka-switch="payment_reminder" aria-label="Közeledő fizetési határidő">
	</span>`;

test( 'switching the point on asks first with the count; cancel leaves it off', async () => {
	apiFetch.mockResolvedValue( { count: 2 } );
	document.body.insertAdjacentHTML( 'beforeend', TOGGLE );
	const input = document.querySelector( '[data-kalaka-switch]' );
	bindSwitch( input );

	await act( async () => {
		input.checked = true;
		input.dispatchEvent( new Event( 'change' ) );
	} );
	await flush();

	expect( apiFetch ).toHaveBeenCalledWith(
		expect.objectContaining( { path: expect.stringContaining( '/reminder/preview' ) } )
	);
	expect( document.body.textContent ).toContain(
		'Bekapcsolás után 2 jelentkező néhány percen belül megkapja az emlékeztetőt.'
	);
	expect( runAbility ).not.toHaveBeenCalled();

	await act( async () => buttonByText( TEXTS.immediateEnable ).click() );
	// The confirm button performs the act (the other „Mégsem” in the window is the same word).
	expect( runAbility ).toHaveBeenCalledWith( 'kalaka/update-action-mail', {
		event_id: 7,
		mail: 'payment_reminder',
		enabled: true,
	} );
} );

test( 'the enable window cancel reverts the switch and calls nothing', async () => {
	apiFetch.mockResolvedValue( { count: 1 } );
	document.body.insertAdjacentHTML( 'beforeend', TOGGLE );
	const input = document.querySelector( '[data-kalaka-switch]' );
	bindSwitch( input );

	await act( async () => {
		input.checked = true;
		input.dispatchEvent( new Event( 'change' ) );
	} );
	await flush();
	expect( document.body.textContent ).toContain( TEXTS.immediateTitle );

	const cancels = [ ...document.querySelectorAll( 'button' ) ].filter(
		( b ) => b.textContent === TEXTS.cancel
	);
	await act( async () => cancels[ cancels.length - 1 ].click() );

	expect( input.checked ).toBe( false );
	expect( input.ownerDocument.activeElement ).toBe( input );
	expect( runAbility ).not.toHaveBeenCalled();
} );

test( 'closing the enable window after a failed confirmation reverts the switch', async () => {
	apiFetch.mockResolvedValue( { count: 1 } );
	runAbility.mockRejectedValue( new Error( 'Nem sikerült.' ) );
	document.body.insertAdjacentHTML( 'beforeend', TOGGLE );
	const input = document.querySelector( '[data-kalaka-switch]' );
	bindSwitch( input );

	await act( async () => {
		input.checked = true;
		input.dispatchEvent( new Event( 'change' ) );
	} );
	await flush();
	await act( async () => buttonByText( TEXTS.immediateEnable ).click() );
	expect( document.body.textContent ).toContain( 'Nem sikerült.' );

	const cancels = [ ...document.querySelectorAll( 'button' ) ].filter(
		( b ) => b.textContent === TEXTS.cancel
	);
	await act( async () => cancels[ cancels.length - 1 ].click() );

	expect( input.checked ).toBe( false );
	expect( input.disabled ).toBe( false );
} );

test( 'switching on with nothing to queue shows no window and acts at once', async () => {
	apiFetch.mockResolvedValue( { count: 0 } );
	runAbility.mockResolvedValue( {} );
	document.body.insertAdjacentHTML( 'beforeend', TOGGLE );
	const input = document.querySelector( '[data-kalaka-switch]' );
	bindSwitch( input );

	await act( async () => {
		input.checked = true;
		input.dispatchEvent( new Event( 'change' ) );
	} );
	await flush();

	expect( document.body.textContent ).not.toContain( TEXTS.immediateTitle );
	expect( runAbility ).toHaveBeenCalledWith( 'kalaka/update-action-mail', {
		event_id: 7,
		mail: 'payment_reminder',
		enabled: true,
	} );
} );

test( 'normalized rows stand in sending order', () => {
	expect(
		normalizedReminderRows( [
			{ days: '1', time: '09:00' },
			{ days: '3', time: '08:00' },
			{ days: '3', time: '07:30' },
		] )
	).toEqual( [
		{ days_before: 3, time: '07:30' },
		{ days_before: 3, time: '08:00' },
		{ days_before: 1, time: '09:00' },
	] );
} );
