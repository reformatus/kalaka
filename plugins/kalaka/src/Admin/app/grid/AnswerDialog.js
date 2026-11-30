/**
 * The answer dialog (slice B). An aid request has no yes/no choice (owner 2026-11-30): its figures and the amount
 * box show at once, the box opens with the amount asked for, and 0 is the „nem”; an offer keeps the yes or no, since
 * it has a fixed amount and no box. The note is optional for every answer (a "yes" to an offer included: owner
 * 2026-11-26, N985). A failed save keeps the dialog and what was typed, and while it runs the dialog does not close.
 * A refused "yes" over the limit is not refused: the warning stands above the buttons and the answer may be given.
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { Button, Modal, Notice, RadioControl, TextControl, TextareaControl } from '@wordpress/components';
import * as api from './api';
import {
	aidFigures,
	asksAmount,
	buildAnswer,
	hintedAmount,
	savedText,
	validateAnswer,
	validateNote,
	warnsFull,
} from './requests';
import { formatMoney } from './money';
import { MONEY, REQUESTS } from './texts';

/**
 * @param {Object}   props
 * @param {Object}   props.config   window.kalakaGrid
 * @param {string}   props.code     the registration's code
 * @param {string}   props.currency the read's currency
 * @param {Object}   props.item     the request as the read gives it
 * @param {Function} props.onClose closes the dialog
 * @param {Function} props.onDone  called with the snackbar text once it is saved; empty when nothing changed
 */
export default function AnswerDialog( { config, code, currency, item, onClose, onDone } ) {
	const [ answer, setAnswer ] = useState( '' );
	// An aid hints the amount asked for (owner 2026-11-27, walkthrough 6.8), so its box opens filled and Enter
	// grants it in one step (owner 2026-11-30); the read carries it only for a holder with the money fields.
	const [ amount, setAmount ] = useState( () => ( asksAmount( item ) ? hintedAmount( item ) : '' ) );
	const [ note, setNote ] = useState( '' );
	// One message per field, as the record dialog: { answer, amount, note }.
	const [ errors, setErrors ] = useState( {} );
	const [ failed, setFailed ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	const sending = useRef( false );
	const form = useRef();

	// Focus lands on the first field, not on the dialog frame, as the panel's other dialogs. For an aid that is the
	// amount box, its only input.
	useEffect( () => {
		const timer = setTimeout( () => {
			const input = form.current && form.current.querySelector( 'input' );
			if ( input ) {
				input.focus();
			}
		}, 60 );
		return () => clearTimeout( timer );
	}, [] );

	const submit = async ( event ) => {
		event.preventDefault();
		if ( busy || sending.current ) {
			return;
		}
		setFailed( false );
		const found = {};
		// An offer needs the choice; an aid takes none, its amount says the answer.
		if ( ! asksAmount( item ) && answer === '' ) {
			found.answer = REQUESTS.answerEmpty;
		}
		const amountMessage = validateAnswer( item, amount );
		if ( amountMessage ) {
			found.amount = amountMessage;
		}
		const noteMessage = validateNote( item, answer, note );
		if ( noteMessage ) {
			found.note = noteMessage;
		}
		setErrors( found );
		if ( Object.keys( found ).length ) {
			// After React has drawn the messages: focus the first field with one (the choice, the amount, the note).
			setTimeout( () => {
				const bad = form.current && form.current.querySelector( found.answer ? 'input' : '[aria-invalid="true"]' );
				if ( bad ) {
					bad.focus();
				}
			}, 50 );
			return;
		}
		sending.current = true;
		setBusy( true );
		try {
			const result = await api.answerRequest( buildAnswer( config.event, code, item, answer, amount, note ) );
			await onDone( savedText( result ) );
		} catch {
			sending.current = false;
			setBusy( false );
			setFailed( true );
		}
	};

	const fieldError = ( name ) => errors[ name ] && <span className="kg-err">{ errors[ name ] }</span>;

	return (
		<Modal
			title={ REQUESTS.dialogTitle }
			onRequestClose={ () => ! sending.current && onClose() }
			size="medium"
			className="kg-dialog"
			shouldCloseOnClickOutside={ false }
		>
			<form ref={ form } onSubmit={ submit } noValidate>
				<p>{ item.label }</p>
				{ ! asksAmount( item ) && (
					<RadioControl
						label={ REQUESTS.answerField }
						selected={ answer }
						options={ [
							{ value: 'yes', label: REQUESTS.yes },
							{ value: 'no', label: REQUESTS.no },
						] }
						onChange={ ( value ) => {
							// Another choice starts afresh for the choice; the note's message stays.
							setAnswer( value );
							setErrors( ( now ) => ( now.note ? { note: now.note } : {} ) );
						} }
						help={ fieldError( 'answer' ) }
					/>
				) }
				{ asksAmount( item ) && aidFigures( item ).length > 0 && (
					<ul className="kg-aid">
						{ aidFigures( item ).map( ( figure ) => (
							<li key={ figure.key }>
								{ figure.label }: { formatMoney( figure.value, currency ) }
							</li>
						) ) }
					</ul>
				) }
				{ asksAmount( item ) && (
					<TextControl
						label={ REQUESTS.amountField }
						value={ amount }
						onChange={ setAmount }
						inputMode="decimal"
						autoComplete="off"
						aria-invalid={ errors.amount ? 'true' : undefined }
						// The amount's own message, then the hint that 0 refuses (owner 2026-11-30, T1460).
						help={
							<>
								{ fieldError( 'amount' ) }
								{ REQUESTS.zeroRefuses }
							</>
						}
						__next40pxDefaultSize
						__nextHasNoMarginBottom
					/>
				) }
				{ /* Always „Megjegyzés”, for every request and every answer: 6.8 accepted the lektor text, so the
				     „Indoklás” swap goes. */ }
				<TextareaControl
					// The note is always „Megjegyzés”, never a reason, for every request kind (owner 2026-11-27,
					// walkthrough 6.8).
					label={ REQUESTS.noteField }
					value={ note }
					onChange={ setNote }
					rows={ 3 }
					aria-invalid={ errors.note ? 'true' : undefined }
					help={ fieldError( 'note' ) }
					__nextHasNoMarginBottom
				/>
				{ warnsFull( item, answer ) && (
					<Notice status="warning" isDismissible={ false }>
						{ REQUESTS.full }
					</Notice>
				) }
				{ failed && (
					<Notice status="error" isDismissible={ false }>
						{ MONEY.saveFail }
					</Notice>
				) }
				<div className="kg-dialog-actions">
					<Button variant="primary" type="submit" isBusy={ busy } aria-disabled={ busy }>
						{ MONEY.save }
					</Button>
					<Button variant="tertiary" onClick={ onClose } disabled={ busy }>
						{ MONEY.cancel }
					</Button>
				</div>
			</form>
		</Modal>
	);
}
