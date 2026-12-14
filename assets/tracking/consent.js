/**
 * Magnero SEO visitor measurement: the consent binder.
 *
 * This is the only script of the measurement family and it runs on a public page that the server's page rule let through. It is given one closed bootstrap
 * (window.magneroSeoTrackingConfig: the consent types the source may report and, for every provider that may run, its typed target, its consent category, the
 * name of its service in the consent source, the word of its stop call, the address of its script and the exact cookies it creates). The bootstrap is the same
 * for every visitor: it holds no grant, no decision and no visitor fact. What a visitor allowed is read here, in the visitor's own browser, from the consent
 * source (the WP Consent API and the consent management plugin that reports through it), never from the page.
 *
 * Before an explicit allow it does nothing: no provider script is requested, no preconnect, no pixel, no beacon, no request of any kind, and nothing is queued
 * for later (no provider function is called, no command is pushed to a provider's queue). A provider is started only when ALL of these hold: the consent source
 * reports a consent type (window.wp_consent_type, else window.wp_fallback_consent_type, and it is optin or optout); the API gave the page its cookie prefix
 * (consent_api.cookie_prefix; no default is assumed); the cookie "<prefix>_<category>" of the provider's category is exactly "allow" (a "deny" on any copy of the
 * cookie wins); and, when the provider is mapped to a service, the source does not report that service denied (wp_is_service_denied; a mapped service the page
 * cannot ask about is no consent). Anything else is no consent: a missing API, a missing type or prefix, an empty or unknown value, a cookie that is not
 * readable. The answer that wp_has_consent gives is never used: it is true when no type is known and for an opt-out site with no stored choice, that is, when
 * nothing was asked of the visitor. A provider that is already opted out at its own side (GA4: the opt-out flag of the measurement identifier is already true)
 * is not started.
 *
 * The consent is read again, never taken from the payload of an event, when the source says a category or a service changed, when the page is shown again
 * (pageshow, which covers a page restored from the back-forward cache), when the tab becomes visible or the window is focused, when a cookie changes (where the
 * browser tells), and on a short timer while a provider is loading or running (another tab can withdraw the consent without telling this one). While the source
 * is not there yet, it is looked at a bounded number of times, so that a source that arrives late is still read, and never granted by default.
 *
 * When consent is withdrawn (or is no longer an explicit allow) while a provider is loading or running, its documented stop is made first (GA4: the opt-out flag of
 * the measurement identifier is set to true, then a consent update that denies every storage; Matomo: forgetConsentGiven, then deleteCookies of the tracker), the
 * exact cookies GA4's code is known to create are expired by their exact names, and only for a provider this page started, and the provider is latched: it is
 * not started again on the same page view, so nothing that happened while consent was missing can be sent after a later allow. A new page view starts from the
 * consent source again. This file has a handler for exactly the stop words it knows and refuses a provider whose word, address or target it does not recognise.
 * A provider script that is still being fetched when consent is withdrawn is told to stop, and its late answer starts nothing. A request that was already sent
 * cannot be recalled, and this file does not say it can. Clarity has no handler on purpose (no stop of a running instance is established).
 *
 * Google Ads and Google Analytics 4 share the one Google tag (gtag.js): when both are on, the script is requested once and each provider adds its own "config" call; the
 * consent default is sent once, by the provider that starts first, and the other one only updates the storages it needs. When one of them stops while the other runs, only
 * its own storages are denied (every storage when it was the last), and the shared script stays until the last of them is gone. Google Ads is configured without
 * personalised advertising signals and its stop is the documented consent update (every storage denied, click identifiers redacted) plus the exact cookies the tag wrote;
 * the documentation does not say the tag stops sending, and this file does not claim it. AdSense is the official auto ads script (async, crossorigin) of the publisher: the
 * non-personalised flag is set before the script runs, and its stop pauses the ad requests of the page and expires the exact cookies the script wrote; an ad that was already
 * drawn stays where it is.
 *
 * What it never does: it sets no cookie of its own (a consent is only ever read, never stored or granted here), it keeps nothing in the browser, it posts nothing
 * to the server of the site, it builds no markup from text and evaluates no code, and it exposes no function that grants a consent. window.magneroSeoTracking
 * only reports the state words of the providers.
 *
 * @package MagneroSEO
 */

( function () {
	'use strict';

	const config = window.magneroSeoTrackingConfig;

	if ( window.magneroSeoTracking || ! config || config.v !== 1 || ! config.consent || ! Array.isArray( config.providers ) ) {
		return;
	}

	const ALLOW      = 'allow';
	const DENY       = 'deny';
	const categories = [ 'statistics', 'marketing' ];
	const types      = Array.isArray( config.consent.types ) ? config.consent.types : [];
	const pollMs     = Number.isInteger( config.poll ) && config.poll >= 500 ? config.poll : 2000;
	const loadMs     = Number.isInteger( config.load ) && config.load >= 1000 ? config.load : 10000;
	const lateChecks = 15;
	const runtime    = {};
	const clock      = { timer: 0, late: 0 };

	function cookieValues( name ) {
		const found = [];
		let jar     = '';

		try {
			jar = document.cookie;
		} catch ( error ) {
			return found;
		}

		for ( const part of jar.split( ';' ) ) {
			const item  = part.trim();
			const split = item.indexOf( '=' );

			if ( split > 0 && item.slice( 0, split ) === name ) {
				found.push( item.slice( split + 1 ) );
			}
		}

		return found;
	}

	function isAllow( value ) {
		return value === ALLOW;
	}

	function cookiePrefix() {
		const api = window.consent_api;

		return api && typeof api.cookie_prefix === 'string' && /^[A-Za-z0-9_-]+$/.test( api.cookie_prefix ) ? api.cookie_prefix : '';
	}

	function consentType() {
		const type = typeof window.wp_consent_type === 'string' && window.wp_consent_type !== '' ? window.wp_consent_type : window.wp_fallback_consent_type;

		return typeof type === 'string' && types.indexOf( type ) !== -1 ? type : '';
	}

	function sourceReady() {
		return cookiePrefix() !== '' && consentType() !== '';
	}

	function categoryValue( category ) {
		const values = cookieValues( cookiePrefix() + '_' + category );

		if ( values.indexOf( DENY ) !== -1 ) {
			return DENY;
		}

		return values.length > 0 && values.every( isAllow ) ? ALLOW : '';
	}

	function serviceDenied( service ) {
		const reader = window.wp_is_service_denied;

		if ( typeof reader !== 'function' ) {
			return null;
		}

		try {
			const answer = reader( service );

			return typeof answer === 'boolean' ? answer : null;
		} catch ( error ) {
			return null;
		}
	}

	function decide( entry ) {
		if ( ! sourceReady() ) {
			return 'unknown';
		}

		const value = categoryValue( entry.category );

		if ( value === DENY || handlers[ entry.id ].denied( entry ) ) {
			return 'deny';
		}

		if ( value !== ALLOW ) {
			return 'unknown';
		}

		if ( entry.service === '' ) {
			return 'allow';
		}

		const denied = serviceDenied( entry.service );

		if ( denied === true ) {
			return 'deny';
		}

		return denied === false ? 'allow' : 'unknown';
	}

	function gtag() {
		window.dataLayer = window.dataLayer || [];
		window.dataLayer.push( arguments );
	}

	function paq() {
		window._paq = window._paq || [];

		return window._paq;
	}

	const adsCookies     = [ '_gcl_au', '_gcl_aw', '_gcl_dc' ];
	const adsenseCookies = [ '__gads', '__gpi', '__eoi' ];

	function cookieName( name ) {
		return typeof name === 'string' && /^_ga(_[A-Z0-9]{6,12})?$/.test( name );
	}

	function present( name ) {
		return cookieValues( name ).length > 0;
	}

	function addDomain( labels, domains, label, at ) {
		domains.push( labels.slice( at ).join( '.' ) );
	}

	function clearCookies( names ) {
		const host    = window.location.hostname;
		const secure  = window.location.protocol === 'https:' ? '; secure' : '';
		const domains = [ '' ];

		if ( /^[a-z0-9-]+(\.[a-z0-9-]+)+$/i.test( host ) && ! /^[0-9.]+$/.test( host ) ) {
			const labels = host.split( '.' );

			labels.slice( 0, -1 ).forEach( addDomain.bind( null, labels, domains ) );
		}

		for ( const name of names ) {
			for ( const domain of domains ) {
				document.cookie = name + '=; expires=Thu, 01 Jan 1970 00:00:00 GMT; max-age=0; path=/' + ( domain ? '; domain=' + domain : '' ) + secure + '; samesite=lax';
			}
		}

		return names.some( present ) ? 'partial' : 'done';
	}

	function validGa4( entry ) {
		const source = 'https://www.googletagmanager.com/gtag/js?id=' + encodeURIComponent( entry.target );

		return /^G-[A-Z0-9]{6,12}$/.test( entry.target ) && entry.src === source && Array.isArray( entry.cookies ) && entry.cookies.every( cookieName );
	}

	function deniedGa4( entry ) {
		return window[ 'ga-disable-' + entry.target ] === true;
	}

	/*
	 * The one Google tag (gtag.js) of the page, shared by Google Analytics 4 and Google Ads: one script is loaded for both and each provider only adds its own "config" call. The first provider that starts sends the
	 * consent default (everything denied but what that provider needs) and the "js" call; a provider that starts later only updates the storages it needs and configures its own identifier. When one of the two stops it
	 * denies only its own storages while the other still runs, and every storage when it was the last.
	 */
	const gtagStorages = [ 'analytics_storage', 'ad_storage', 'ad_user_data', 'ad_personalization' ];
	const gtagState    = { started: false };
	const gtagOwn      = {
		ga4: [ 'analytics_storage' ],
		gads: [ 'ad_storage', 'ad_user_data', 'ad_personalization' ]
	};

	function storageValues( names, value ) {
		const values = {};

		for ( const name of names ) {
			values[ name ] = value;
		}

		return values;
	}

	function beginGtag( entry, grants, options ) {
		if ( ! gtagState.started ) {
			gtag( 'consent', 'default', Object.assign( storageValues( gtagStorages, 'denied' ), storageValues( grants, 'granted' ) ) );
			gtag( 'js', new Date() );

			gtagState.started = true;
		} else {
			gtag( 'consent', 'update', storageValues( grants, 'granted' ) );
		}

		gtag( 'config', entry.target, options );
	}

	function haltGtag( entry, item ) {
		const names = groupBusy( item ) ? gtagOwn[ entry.id ] : gtagStorages;

		gtag( 'consent', 'update', storageValues( names, 'denied' ) );
	}

	function beginGa4( entry ) {
		beginGtag( entry, gtagOwn.ga4, { allow_google_signals: false, allow_ad_personalization_signals: false } );
	}

	function haltGa4( entry, item ) {
		window[ 'ga-disable-' + entry.target ] = true;

		haltGtag( entry, item );

		if ( item.began ) {
			item.cleanup = clearCookies( entry.cookies );
		}
	}

	function validGads( entry ) {
		const source = 'https://www.googletagmanager.com/gtag/js?id=' + encodeURIComponent( entry.target );

		return /^AW-[0-9]{8,12}$/.test( entry.target ) && entry.src === source && Array.isArray( entry.cookies ) && entry.cookies.every( ( name ) => adsCookies.indexOf( name ) !== -1 );
	}

	function deniedGads() {
		return false;
	}

	// Advertising: the storage and the user data of the ad click are granted, personalisation is not (the tag is configured without personalised advertising signals).
	function beginGads( entry ) {
		beginGtag( entry, [ 'ad_storage', 'ad_user_data' ], { allow_ad_personalization_signals: false } );
	}

	function haltGads( entry, item ) {
		haltGtag( entry, item );

		gtag( 'set', 'ads_data_redaction', true );

		if ( item.began ) {
			item.cleanup = clearCookies( entry.cookies );
		}
	}

	function validAdsense( entry ) {
		const source = 'https://pagead2.googlesyndication.com/pagead/js/adsbygoogle.js?client=' + encodeURIComponent( entry.target );

		return /^ca-pub-[0-9]{16}$/.test( entry.target ) && entry.src === source && Array.isArray( entry.cookies ) && entry.cookies.every( ( name ) => adsenseCookies.indexOf( name ) !== -1 );
	}

	function deniedAdsense() {
		return false;
	}

	// Before the script runs: the ad requests are non-personalised (the documented flag is read by the script when it starts, so it cannot be set after the load).
	function prepareAdsense() {
		window.adsbygoogle = window.adsbygoogle || [];
		window.adsbygoogle.requestNonPersonalizedAds = 1;
	}

	function beginAdsense() {
		window.adsbygoogle = window.adsbygoogle || [];
	}

	function haltAdsense( entry, item ) {
		window.adsbygoogle = window.adsbygoogle || [];
		window.adsbygoogle.pauseAdRequests = 1;

		if ( item.began || item.script !== null ) {
			item.cleanup = clearCookies( entry.cookies );
		}
	}

	function validMatomo( entry ) {
		const match = /^https:\/\/([a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+)(?::([0-9]{1,5}))?$/.exec( entry.target );

		if ( ! match || /^\d+(?:\.\d+){3}$/.test( match[ 1 ] ) ) {
			return false;
		}

		if ( match[ 2 ] !== undefined ) {
			const port = Number( match[ 2 ] );

			if ( ! Number.isInteger( port ) || port < 1 || port > 65535 ) {
				return false;
			}
		}

		return Number.isInteger( entry.site ) && entry.site > 0 && entry.src === entry.target + '/matomo.js';
	}

	function deniedMatomo() {
		return false;
	}

	function beginMatomo( entry ) {
		paq().push( [ 'requireConsent' ] );
		paq().push( [ 'disableQueueRequest' ] );
		paq().push( [ 'setTrackerUrl', entry.target + '/matomo.php' ] );
		paq().push( [ 'setSiteId', String( entry.site ) ] );
		paq().push( [ 'setConsentGiven' ] );
		paq().push( [ 'trackPageView' ] );
	}

	function haltMatomo( entry, item ) {
		paq().push( [ 'forgetConsentGiven' ] );
		paq().push( [ 'deleteCookies' ] );

		item.cleanup = 'provider_api';
	}

	// "group" names a script that several providers share (one loader, one set of calls per provider); "prepare" runs before the script is requested; "crossorigin" is the attribute of the official snippet.
	const handlers = {
		ga4: { stop: 'ga_disable_flag', group: 'gtag', categories: categories, crossorigin: false, valid: validGa4, denied: deniedGa4, prepare: null, begin: beginGa4, halt: haltGa4 },
		matomo: { stop: 'forget_consent_given', group: '', categories: categories, crossorigin: false, valid: validMatomo, denied: deniedMatomo, prepare: null, begin: beginMatomo, halt: haltMatomo },
		gads: { stop: 'gtag_consent_denied', group: 'gtag', categories: [ 'marketing' ], crossorigin: false, valid: validGads, denied: deniedGads, prepare: null, begin: beginGads, halt: haltGads },
		adsense: { stop: 'adsense_pause_requests', group: '', categories: [ 'marketing' ], crossorigin: true, valid: validAdsense, denied: deniedAdsense, prepare: prepareAdsense, begin: beginAdsense, halt: haltAdsense }
	};

	// The scripts that several providers share: one request, and every provider that waits for it is told when it came (or failed).
	const groups = { gtag: { state: 'idle', waiters: [], script: null } };

	function groupBusy( item ) {
		const group = handlers[ item.entry.id ].group;

		return group !== '' && Object.keys( runtime ).some( ( id ) => id !== item.entry.id && handlers[ id ].group === group && ( runtime[ id ].state === 'loading' || runtime[ id ].state === 'running' ) );
	}

	function usable( entry ) {
		if ( ! entry || typeof entry !== 'object' || ! Object.prototype.hasOwnProperty.call( handlers, entry.id ) ) {
			return false;
		}

		const handler = handlers[ entry.id ];

		return entry.stop === handler.stop && handler.categories.indexOf( entry.category ) !== -1 && typeof entry.service === 'string' && typeof entry.target === 'string' && handler.valid( entry );
	}

	function activeCount() {
		let count = 0;

		for ( const id of Object.keys( runtime ) ) {
			count += runtime[ id ].state === 'loading' || runtime[ id ].state === 'running' ? 1 : 0;
		}

		return count;
	}

	function pulse() {
		const waiting = ! sourceReady() && clock.late < lateChecks;
		const wanted  = activeCount() > 0 || waiting;

		if ( wanted && clock.timer === 0 ) {
			clock.timer = window.setInterval( tick, pollMs );
		}

		if ( ! wanted && clock.timer !== 0 ) {
			window.clearInterval( clock.timer );

			clock.timer = 0;
		}
	}

	function tick() {
		clock.late += 1;

		evaluate();
	}

	function halt( item, reason ) {
		window.clearTimeout( item.timer );

		item.state  = 'stopped';
		item.reason = reason;

		try {
			handlers[ item.entry.id ].halt( item.entry, item );
		} catch ( error ) {
			item.cleanup = 'error';
		}

		// A script that another provider of the page still waits for or runs on stays; it is removed with the last of them.
		const group  = handlers[ item.entry.id ].group;
		const script = item.script || ( group === '' ? null : groups[ group ].script );

		if ( ! groupBusy( item ) ) {
			if ( script && script.parentNode ) {
				script.parentNode.removeChild( script );
			}

			if ( group !== '' && groups[ group ].state === 'loading' ) {
				groups[ group ].state   = reason === 'load_timeout' ? 'failed' : 'idle';
				groups[ group ].script  = null;
				groups[ group ].waiters = [];
			}
		}
	}

	function failed( item, reason ) {
		if ( item.state !== 'loading' ) {
			return;
		}

		halt( item, reason );

		item.state = 'failed';

		pulse();
	}

	function loaded( item ) {
		window.clearTimeout( item.timer );

		if ( item.state !== 'loading' ) {
			return;
		}

		if ( decide( item.entry ) !== 'allow' ) {
			halt( item, 'consent_withdrawn' );
			pulse();

			return;
		}

		try {
			handlers[ item.entry.id ].begin( item.entry );

			item.began = true;
			item.state = 'running';
		} catch ( error ) {
			failed( item, 'start_error' );
		}
	}

	function groupLoaded( group, script ) {
		if ( group.script !== script || group.state !== 'loading' ) {
			return;
		}

		group.state = 'ready';

		for ( const item of group.waiters.splice( 0 ) ) {
			loaded( item );
		}
	}

	function groupFailed( group, script ) {
		if ( group.script !== script || group.state !== 'loading' ) {
			return;
		}

		group.state = 'failed';

		for ( const item of group.waiters.splice( 0 ) ) {
			failed( item, 'load_error' );
		}
	}

	function begin( item ) {
		const handler = handlers[ item.entry.id ];
		const group   = handler.group === '' ? null : groups[ handler.group ];

		item.state = 'loading';
		item.timer = window.setTimeout( failed.bind( null, item, 'load_timeout' ), loadMs );

		// A script that is shared is requested once: a provider that comes after it was requested waits for it (or starts at once when it is there); it never asks again, and it never retries a failed one.
		if ( group && group.state === 'ready' ) {
			loaded( item );

			return;
		}

		if ( group && group.state === 'loading' ) {
			group.waiters.push( item );

			return;
		}

		if ( group && group.state === 'failed' ) {
			failed( item, 'load_error' );

			return;
		}

		if ( handler.prepare ) {
			handler.prepare( item.entry );
		}

		const script = document.createElement( 'script' );

		item.script  = script;
		script.async = true;
		script.src   = item.entry.src;

		if ( handler.crossorigin ) {
			script.crossOrigin = 'anonymous';
		}

		if ( group ) {
			group.state   = 'loading';
			group.script  = script;
			group.waiters = [ item ];

			script.addEventListener( 'load', groupLoaded.bind( null, group, script ) );
			script.addEventListener( 'error', groupFailed.bind( null, group, script ) );
		} else {
			script.addEventListener( 'load', loaded.bind( null, item ) );
			script.addEventListener( 'error', failed.bind( null, item, 'load_error' ) );
		}

		( document.head || document.documentElement ).appendChild( script );
	}

	function settle( item ) {
		if ( item.state !== 'idle' && item.state !== 'loading' && item.state !== 'running' ) {
			return;
		}

		const verdict = decide( item.entry );

		if ( item.state === 'idle' && verdict === 'allow' ) {
			begin( item );
		} else if ( ( item.state === 'loading' || item.state === 'running' ) && verdict !== 'allow' ) {
			halt( item, 'consent_withdrawn' );
		}
	}

	function evaluate() {
		for ( const id of Object.keys( runtime ) ) {
			settle( runtime[ id ] );
		}

		pulse();
	}

	function describe( id ) {
		const item = runtime[ id ];

		return { id: id, state: item.state, reason: item.reason, cleanup: item.cleanup };
	}

	function states() {
		return Object.keys( runtime ).map( describe );
	}

	for ( const entry of config.providers ) {
		if ( entry && typeof entry.id === 'string' && ! Object.prototype.hasOwnProperty.call( runtime, entry.id ) ) {
			runtime[ entry.id ] = { entry: entry, state: usable( entry ) ? 'idle' : 'unsupported', reason : '', cleanup : '', script : null, timer : 0, began : false };
		}
	}

	window.magneroSeoTracking = Object.freeze( { version: 1, states: states } );

	document.addEventListener( 'wp_listen_for_consent_change', evaluate );
	document.addEventListener( 'wp_consent_api_status_change_service', evaluate );
	document.addEventListener( 'wp_consent_type_defined', evaluate );
	document.addEventListener( 'visibilitychange', evaluate );
	window.addEventListener( 'pageshow', evaluate );
	window.addEventListener( 'focus', evaluate );
	window.addEventListener( 'load', evaluate );

	if ( window.cookieStore && typeof window.cookieStore.addEventListener === 'function' ) {
		window.cookieStore.addEventListener( 'change', evaluate );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', evaluate );
	} else {
		evaluate();
	}
}() );
