/**
 * The manual mail dialog's pure logic: the repeat guard's keys and the words of a result. No WordPress imports.
 */

import { selectionSignature } from '../grid/selection';

const ALPHABET = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';

/** A fresh request key: `[A-Za-z0-9_-]{8,64}`, 24 characters. */
export function newRequestKey( random = Math.random ) {
	let key = '';
	for ( let i = 0; i < 24; i++ ) {
		key += ALPHABET[ Math.floor( random() * ALPHABET.length ) ];
	}
	return key;
}

/**
 * The request key of a send attempt. A key names one attempt: it is made when a send starts (the Küldés press) and
 * is reused only while the user has seen no answer to that attempt (a double press while the request runs, a retry
 * after a network failure or a server error, a dialog closed while the send ran, also from a reopened dialog), so the
 * server answers the first batch and nothing is queued twice. Attempts are told apart by their signature (the body
 * and the selection), so an unanswered attempt keeps its key while another send goes in between. `spend` ends an
 * attempt for good: a success the dialog showed, or a refusal of a key that never lost an answer. A refusal of a key
 * that lost an answer proves nothing (the lost attempt may have committed), so `lost` marks the key and `refuse`
 * keeps it; only a success ends such an attempt. An edit between attempts (another body or selection) is another
 * request and gets a key of its own. The levélkeret is the template's own property (walkthrough 8), so it is no
 * input of the send and no part of the key.
 *
 * `keyFor( bodyId, selection )` answers the pending attempt's key, or makes a new one; `spend( key )` ends it;
 * `lost( key )` marks its answer as lost; `refuse( key )` ends it unless an answer was lost.
 */
export function createKeys( make = newRequestKey ) {
	/** @type {Map<string, {key: string, lost: boolean}>} the pending attempt of each signature */
	const pending = new Map();
	const find = ( key ) => [ ...pending ].find( ( [ , attempt ] ) => attempt.key === key );
	return {
		keyFor( bodyId, selection ) {
			const signature = [ bodyId, selectionSignature( selection ) ].join( '|' );
			const attempt = pending.get( signature );
			if ( attempt ) {
				// Still pending: an earlier press has no answer, so a refusal of this one proves nothing either.
				attempt.lost = true;
				return attempt.key;
			}
			const key = make();
			pending.set( signature, { key, lost: false } );
			return key;
		},
		spend( key ) {
			const found = find( key );
			if ( found ) {
				pending.delete( found[ 0 ] );
			}
		},
		lost( key ) {
			const found = find( key );
			if ( found ) {
				found[ 1 ].lost = true;
			}
		},
		refuse( key ) {
			const found = find( key );
			if ( found && ! found[ 1 ].lost ) {
				pending.delete( found[ 0 ] );
			}
		},
	};
}

const pageStores = new Map();

/**
 * The keys of one event for the life of the page load, shared by everything on the page that sends: the grid's action
 * is rebuilt when the tab changes (a grant holder's tabs differ in `kalaka_manual_mail`) and „Levelezés” has one
 * list per event, yet an attempt without an answer stays one request wherever it is retried. A reload makes new keys:
 * that gap is the server's (the key never expires), see the record's hole 25.
 */
export function pageKeys( event ) {
	if ( ! pageStores.has( event ) ) {
		pageStores.set( event, createKeys() );
	}
	return pageStores.get( event );
}

/**
 * Whether a failed send is the server's refusal (a 4xx answer): it stores nothing, so the attempt is over. No answer
 * at all (the network) and a server error leave the outcome unknown, so the key is kept for the retry.
 */
export const isRefusal = ( error ) =>
	!! error && !! error.data && Number.isInteger( error.data.status ) && error.data.status >= 400 && error.data.status < 500;

/** Whether a failed preview is the server refusing more codes than one send may hold (core's 400). */
export const isTooMany = ( error ) =>
	!! error && error.code === 'rest_invalid_param' && !! error.data && error.data.status === 400;

/**
 * The two reads that say, before a send, whether sending is paused (the site's sender read) and whether the event is
 * held (the event's mail read), from the preview's own path. Both are full access's: a grant holder's read is refused
 * and the dialog then says nothing about either before the send (the answer still does).
 */
export function stateReads( previewPath ) {
	const event = previewPath.replace( /\/manual\/preview$/, '' );
	return { event, site: event.replace( /\/events\/\d+\/mail$/, '/mail' ) };
}
