/**
 * Tab routing on ?page=wpswings-ai-connect&tab=<id>, with history.pushState.
 */
import { useCallback, useEffect, useState } from '@wordpress/element';

/**
 * The tab id in a URL, or the first tab when it is missing or unknown.
 *
 * @param {string}   href URL.
 * @param {string[]} ids  Known tab ids.
 * @return {string} Tab id.
 */
export function tabFromUrl( href, ids ) {
	const tab = new URL( href, window.location.origin ).searchParams.get(
		'tab'
	);
	return ids.includes( tab ) ? tab : ids[ 0 ];
}

/**
 * URL of a tab, based on the page URL.
 *
 * @param {string} pageUrl Admin page URL.
 * @param {string} id      Tab id.
 * @return {string} URL.
 */
export function tabUrl( pageUrl, id ) {
	const url = new URL( pageUrl, window.location.origin );
	url.searchParams.set( 'tab', id );
	return url.pathname + url.search;
}

/**
 * Current tab and a function to switch tabs without reloading.
 *
 * @param {string[]} ids     Known tab ids.
 * @param {string}   pageUrl Admin page URL.
 * @return {Array} Current tab id, and navigate( id ) to switch tabs.
 */
export function useTab( ids, pageUrl ) {
	const [ tab, setTab ] = useState( () =>
		tabFromUrl( window.location.href, ids )
	);

	useEffect( () => {
		const onPop = () => setTab( tabFromUrl( window.location.href, ids ) );
		window.addEventListener( 'popstate', onPop );
		return () => window.removeEventListener( 'popstate', onPop );
	}, [ ids ] );

	const navigate = useCallback(
		( id ) => {
			if ( id !== tab ) {
				window.history.pushState(
					{ tab: id },
					'',
					tabUrl( pageUrl, id )
				);
			}
			setTab( id );
		},
		[ pageUrl, tab ]
	);

	return [ tab, navigate ];
}
