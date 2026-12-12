/**
 * The detail panel's money state row (D10-D13): one row under the confirmation row while the event's money is
 * blocked or the registration's last evaluation failed on a money rule. Two lines: the first says the items cannot
 * be recalculated (or, when nothing is recorded yet, cannot be calculated), the second what that means for a
 * confirmation. The server decides whether the row shows and whether anything is recorded (D12); the panel adds no
 * rule and no wording of its own.
 */
import { PANEL } from './texts';

/**
 * @param {Object}  props
 * @param {?Object} props.state the read's `money.state`: `{ failed, recorded }`, absent when the row does not show
 */
export default function MoneyStateRow( { state } ) {
	if ( ! state || state.failed !== true ) {
		return null;
	}
	const recorded = state.recorded === true;

	return (
		<div className="kg-panel-row kg-panel-money-state">
			<p>{ recorded ? PANEL.moneyFailed : PANEL.moneyNotComputed }</p>
			<p>{ recorded ? PANEL.moneyFailedRecorded : PANEL.moneyNotComputedConfirm }</p>
		</div>
	);
}
