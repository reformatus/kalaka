/**
 * Whether the window is at WordPress admin's own mobile breakpoint, 782 px, or narrower (`@media screen and
 * (max-width: 782px)`, where core's admin bar, menu and list tables switch to their phone form). The grid's
 * toolbar actions go into one overflow menu there.
 */
import { useEffect, useState } from '@wordpress/element';

export const BREAKPOINT = '(max-width: 782px)';

export default function useNarrow() {
	// No `matchMedia` (jsdom): never narrow.
	const [ query ] = useState( () => ( window.matchMedia ? window.matchMedia( BREAKPOINT ) : null ) );
	const [ narrow, setNarrow ] = useState( query ? query.matches : false );
	useEffect( () => {
		if ( ! query ) {
			return undefined;
		}
		const on = ( event ) => setNarrow( event.matches );
		query.addEventListener( 'change', on );
		return () => query.removeEventListener( 'change', on );
	}, [ query ] );
	return narrow;
}
