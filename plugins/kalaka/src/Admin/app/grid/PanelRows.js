/**
 * The detail panel's state rows: the status row and the confirmation row, each a state with its mark and, under
 * it, a slot for that state's buttons; and one read-only row per other decision kind the read returns (D20),
 * with the same mark. A branch above fills a slot by passing children; with none the slot is not rendered.
 */
import { markOf } from './confirmation';
import StatusMark from './StatusMark';

/**
 * @param {Object}  props
 * @param {string}  props.status   the status key (`registered`, ...), for the mark's icon
 * @param {string}  props.text     the status word
 * @param {*}       props.children the status-act buttons (none on this branch)
 */
export function StatusRow( { status, text, children } ) {
	return (
		<div className="kg-panel-row kg-panel-status">
			<StatusMark status={ status } text={ text } />
			{ children && <div className="kg-panel-slot">{ children }</div> }
		</div>
	);
}

/**
 * @param {Object}  props
 * @param {boolean} props.confirmed whether the registration is confirmed
 * @param {string}  props.text      the state word
 * @param {*}       props.children  the confirmation button (#218 fills it)
 */
export function ConfirmationRow( { confirmed, text, children } ) {
	return (
		<div className="kg-panel-row kg-panel-confirmation">
			<span className="kg-mark">
				<span
					className={ 'dashicons ' + ( confirmed ? 'dashicons-yes-alt kg-ok' : 'dashicons-marker kg-off' ) }
					aria-hidden="true"
				/>
				{ text }
			</span>
			{ children && <div className="kg-panel-slot">{ children }</div> }
		</div>
	);
}

/**
 * One decision kind read by the panel, in the look of the state rows: the kind's label, the state's label and
 * its mark (`markOf`, the same icon and tone as the grid's cell; no icon for a state without a mark). A decision
 * with no state is not in the read, so it has no row.
 *
 * @param {Object} props
 * @param {Object} props.decision the read's decision: `{ kind, label, state, state_label, marks }`
 */
export function DecisionRow( { decision } ) {
	const [ icon, tone ] = markOf( decision.marks, decision.state );
	return (
		<div className="kg-panel-row kg-panel-decision">
			<span className="kg-mark">
				{ icon && <span className={ `dashicons ${ icon } ${ tone }`.trim() } aria-hidden="true" /> }
				{ decision.label }: { decision.state_label }
			</span>
		</div>
	);
}

/**
 * The panel header's decision rows, one per kind the read returns except core's confirmation (it has its own
 * row above): a decision kind a registration has no state for is absent from the read, so nothing is shown for
 * it and an event without the kind looks as before.
 *
 * @param {Object} props
 * @param {Array}  [props.decisions] the read's `registration.decisions`
 */
export function DecisionRows( { decisions } ) {
	const shown = ( decisions || [] ).filter( ( decision ) => decision.kind !== 'confirmation' );
	return shown.map( ( decision ) => <DecisionRow key={ decision.kind } decision={ decision } /> );
}
