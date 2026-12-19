/**
 * The payment reminder's settings dialog and immediate-send window (issue #306, D9–D11, D13): the moments
 * rows ([number] „nappal a fizetési határidő előtt,” [time] „órától” [trash]), the add button under them,
 * and the usual „Mentés” / „Mégsem”. Saving while the point is on first asks how many mails the next run
 * would queue (D13, `previewCount`); switching the point on asks the same way (`ImmediateModal` from the
 * switch in `event-page.js`). The words come from the server (`Admin\Mail\Texts` via the page config);
 * the server re-judges every row and every count, so nothing here holds a rule the server does not.
 */
import { useState } from '@wordpress/element';
import { Button, Modal } from '@wordpress/components';
import { trash } from '@wordpress/icons';
import { fmt } from '../grid/format';

export const REMINDER_KEY = 'payment_reminder';

const DAY_COUNT = /^\d+$/;
const TIME_OF_DAY = /^([01]\d|2[0-3]):[0-5]\d$/;

function daysOk( value ) {
	const text = String( value ?? '' ).trim();
	return DAY_COUNT.test( text ) && Number( text ) <= 365;
}

function timeOk( value ) {
	return TIME_OF_DAY.test( String( value ?? '' ) );
}

/**
 * D11's refusals for the dialog's rows, in the dialog's order: an empty list, a bad day count, a missing
 * time, then a repeated pair. `rows` holds the fields as typed (`{ days, time }` strings).
 *
 * @return {?string} the refusal's text, or null when the rows stand
 */
export function validateReminderRows( rows, texts ) {
	if ( ! rows || rows.length === 0 ) {
		return texts.reminderEmpty;
	}
	for ( const row of rows ) {
		if ( ! daysOk( row.days ) ) {
			return texts.reminderDaysInvalid;
		}
	}
	for ( const row of rows ) {
		if ( ! timeOk( row.time ) ) {
			return texts.reminderTimeMissing;
		}
	}
	const seen = new Set();
	for ( const row of rows ) {
		const pair = `${ Number( String( row.days ).trim() ) }|${ row.time }`;
		if ( seen.has( pair ) ) {
			return texts.reminderDuplicate;
		}
		seen.add( pair );
	}
	return null;
}

/**
 * The rows as the server stores them: day counts as numbers, in sending order (earliest moment first —
 * the larger day count first, and within one day count the earlier time first, D10).
 */
export function normalizedReminderRows( rows ) {
	return rows
		.map( ( row ) => ( {
			days_before: Number( String( row.days ).trim() ),
			time: row.time,
		} ) )
		.sort(
			( a, b ) =>
				b.days_before - a.days_before || ( a.time < b.time ? -1 : a.time > b.time ? 1 : 0 )
		);
}

/**
 * The „Azonnali kiküldés” window (D13): how many would go out within minutes, „Mégsem” changes nothing,
 * the confirm button does the act. `variant` is `enable` (the point is being switched on) or `save`
 * (its settings are saved while on).
 */
export function ImmediateModal( { texts, count, variant, onConfirm, close } ) {
	const [ busy, setBusy ] = useState( false );
	const [ failed, setFailed ] = useState( null );
	const body =
		variant === 'enable' ? texts.immediateEnableBody : texts.immediateSaveBody;
	const label =
		variant === 'enable' ? texts.immediateEnable : texts.immediateSave;
	const go = async () => {
		setBusy( true );
		setFailed( null );
		try {
			await onConfirm();
			close();
		} catch ( error ) {
			setBusy( false );
			setFailed(
				error && error.message ? error.message : texts.actFail
			);
		}
	};
	return (
		<Modal
			title={ texts.immediateTitle }
			onRequestClose={ close }
			size="medium"
			shouldCloseOnClickOutside={ false }
		>
			<p>{ fmt( body, count ) }</p>
			{ failed && <p role="alert">{ failed }</p> }
			<div className="kalaka-modal-actions">
				<Button
					variant="primary"
					onClick={ go }
					disabled={ busy }
					accessibleWhenDisabled
					isBusy={ busy }
				>
					{ label }
				</Button>
				<Button variant="tertiary" onClick={ close } disabled={ busy }>
					{ texts.cancel }
				</Button>
			</div>
		</Modal>
	);
}

/**
 * The moments dialog. `initial` is the stored (or default) list as `{ days_before, time }` rows;
 * `previewCount( moments )` answers D13's number for rows not yet saved, used only while the point is
 * on (`enabled`); `saveMoments( moments )` saves through the server. A refused save shows the server's
 * or D11's text and keeps the dialog. With `readOnly` (a viewer of the action mails, #435) the rows only
 * show: no editing, no add, no save.
 */
export function ReminderSettingsModal( {
	texts,
	enabled,
	initial,
	previewCount,
	saveMoments,
	readOnly = false,
	close,
} ) {
	const [ rows, setRows ] = useState(
		( initial || [] ).map( ( row ) => ( {
			days: String( row.days_before ),
			time: row.time,
		} ) )
	);
	const [ error, setError ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ immediate, setImmediate ] = useState( null );

	const setRow = ( index, patch ) =>
		setRows( rows.map( ( row, i ) => ( i === index ? { ...row, ...patch } : row ) ) );

	const doSave = async ( moments ) => {
		await saveMoments( moments );
		close();
	};

	const save = async () => {
		if ( readOnly ) {
			return;
		}
		const refusal = validateReminderRows( rows, texts );
		if ( refusal ) {
			setError( refusal );
			return;
		}
		const moments = normalizedReminderRows( rows );
		setError( null );
		setBusy( true );
		try {
			if ( enabled ) {
				const count = await previewCount( moments );
				if ( count > 0 ) {
					setImmediate( count );
					setBusy( false );
					return;
				}
			}
			await doSave( moments );
		} catch ( err ) {
			setBusy( false );
			setError( err && err.message ? err.message : texts.actFail );
		}
	};

	return (
		<Modal
			title={ texts.reminderTitle }
			onRequestClose={ close }
			shouldCloseOnClickOutside={ false }
		>
			<fieldset className="kalaka-reminder-group">
				<legend>{ texts.reminderGroup }</legend>
				{ rows.map( ( row, index ) => (
					<div className="kalaka-reminder-row" key={ index }>
						<input
							type="number"
							min="0"
							max="365"
							step="1"
							disabled={ readOnly }
							aria-label={ texts.reminderDaysField }
							value={ row.days }
							onChange={ ( event ) =>
								setRow( index, { days: event.target.value } )
							}
						/>
						<span>{ texts.reminderRowMid }</span>
						<input
							type="time"
							disabled={ readOnly }
							aria-label={ texts.reminderTimeField }
							value={ row.time }
							onChange={ ( event ) =>
								setRow( index, { time: event.target.value } )
							}
						/>
						<span>{ texts.reminderRowEnd }</span>
						<Button
							icon={ trash }
							aria-label={ texts.reminderRemove }
							title={ texts.reminderRemove }
							disabled={ readOnly || rows.length === 1 }
							onClick={ () =>
								setRows( rows.filter( ( _row, i ) => i !== index ) )
							}
						/>
					</div>
				) ) }
			</fieldset>
			{ ! readOnly && (
				<Button
					variant="secondary"
					onClick={ () => setRows( [ ...rows, { days: '', time: '' } ] ) }
				>
					{ texts.reminderAdd }
				</Button>
			) }
			{ error && <p role="alert">{ error }</p> }
			<div className="kalaka-modal-actions">
				{ ! readOnly && (
					<Button
						variant="primary"
						onClick={ save }
						disabled={ busy }
						// The focus stays here while busy, so the warning window can give it back.
						accessibleWhenDisabled
						isBusy={ busy }
					>
						{ texts.save }
					</Button>
				) }
				<Button variant="tertiary" onClick={ close } disabled={ busy }>
					{ texts.cancel }
				</Button>
			</div>
			{ /* Nested, not beside: a WordPress Modal asks every sibling Modal to close. */ }
			{ immediate !== null && (
				<ImmediateModal
					texts={ texts }
					count={ immediate }
					variant="save"
					close={ () => setImmediate( null ) }
					onConfirm={ () => doSave( normalizedReminderRows( rows ) ) }
				/>
			) }
		</Modal>
	);
}
