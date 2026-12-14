/**
 * Magnero SEO: the sidebar of the block editor.
 *
 * A genuine WordPress plugin sidebar (registerPlugin + PluginSidebar + PluginSidebarMoreMenuItem) written without a build step, from the packages that WordPress itself ships (wp.plugins, wp.editor,
 * wp.element, wp.components, wp.data, wp.i18n, wp.apiFetch, wp.blockEditor, wp.a11y, wp.url). It loads nothing from another address, uses no library and no font service, and puts text on the page only as
 * text nodes (no innerHTML, no dangerouslySetInnerHTML, no eval). The icons are Hugeicons Free (Stroke Rounded, MIT License; see assets/admin/hugeicons/LICENSE.txt), inlined as path data.
 *
 * What it shows is never invented: the score, the checks and their sentences are the stored analysis result as the product's own code worded it, the preview is drawn from the site's real templates, the
 * robots tag is the one the technical module would write, and the image of a share card is the one the product's image policy chose. Nothing is computed in the browser that the server computes (no
 * SEO analysis, no SEO score); the browser only substitutes the template tokens to DRAW a preview and count characters, and the saved value is always the raw template. The one score that IS worked out
 * in the browser is the readability score (the second pill of the toolbar and the Readability section of the General tab): it needs no keyphrase, is computed from the text of the blocks in the editor
 * (debounced, no request, nothing is stored or sent) and is not part of the SEO score of the server.
 *
 * Data. One GET (magnero-seo/v1/editor/{id}) reads everything; one POST saves the parts that have unsaved edits (meta, schema, focus), each part with its own outcome, and answers with a fresh read. The
 * request carries the token of the stored SEO document (and the revision of the schema document) the edits were made on; a document that changed meanwhile is a conflict and nothing of that part is written.
 * The WordPress REST cookie and nonce are the only credentials (core's apiFetch sends them). Nothing is saved by itself and nothing is requested from a provider. There is exactly one automatic read, the
 * analysis watch: after a save of keyphrases that asked for a background analysis, while the sidebar is open in a visible tab, the stored analysis is read again a few times (first after about 8 seconds,
 * then after longer waits, at most 8 reads, at most 5 minutes, never after two failed reads in a row), only its analysis part is taken over, and it ends when the result changes, when the sidebar closes or
 * the tab hides, when the post changes or when a limit is reached. No SEO score is computed in the browser (the readability score is separate: see "Readability" below).
 *
 * Edits are kept as overlays on what was read (only the fields the person touched), so a fresh read never overwrites an edit, a failed save never loses one, and a field that somebody else changed and
 * this person did not touch is never written back. A part that holds edits also keeps the basis (token, revision, keyphrases read) that its edits were made on when the person asks for a fresh read, so
 * a change that another writer made meanwhile still ends as a conflict when it is saved, never as a silent overwrite. A part whose save ended as a conflict keeps that basis too: the token or the
 * revision that the answer carries is never adopted by a save, so a second Save is a conflict again and never a write. A notice above the tabs shows the person's edits next to what is stored now and
 * asks for one of two choices (keep the edits on top of the stored version, or load the stored version and keep a copy of the edits); it is gone when the choice is made. The slug is not an SEO field:
 * it is the WordPress post's own slug, edited with editPost() and stored by WordPress when the post is saved.
 *
 * The classic boxes. The server always prints the three classic boxes this sidebar can stand in for (SEO fields, structured data, advanced robots directives). This script HOLDS a box (hides it and
 * disables its controls) only after the sidebar is registered, mounted and has read the part that the box edits. A box that was ever held is NEVER made editable again in this page: when the part can no
 * longer be read, when the item being edited is not the post, when the sidebar fails to render or when the plugin goes away, the box is shown read-only with a note and a link that loads the editor
 * again, its controls stay disabled and its nonce stays out of every form data (a guard that is installed before the first hold and never removed), because its printed values and nonce may be older than
 * what the sidebar saved and a later Update of WordPress would otherwise submit them through the classic handlers. Only a new load of the editor prints fresh boxes. Without this script, when it fails
 * before it holds a box, or for a part it never held, the boxes are simply there and editable: no registration of a sidebar is promised by the server. A box that the person edited BEFORE the sidebar
 * had its data (the boxes are on the page while the first read runs) is never held either: right before each hold the real controls are compared with what was printed, and an edited box (and the box
 * that shares its writer: the SEO fields and the robots directives are one document) stays the editable classic writer for the rest of the page, while the matching sidebar part is read-only and never
 * sent over it. The sidebar edits of that part are kept (not saved, not sent) until a reload.
 *
 * Source language of every string is English; every string goes through wp.i18n with the text domain "magnero-seo".
 *
 * @package MagneroSEO
 */

( function () {
	'use strict';

	var cfg      = window.magneroSeoEditor;
	var wpGlobal = window.wp;

	if ( ! cfg || ! wpGlobal || ! wpGlobal.plugins || ! wpGlobal.editor || ! wpGlobal.element || ! wpGlobal.components || ! wpGlobal.data || ! wpGlobal.i18n || ! wpGlobal.apiFetch ) {
		return;
	}

	var el                        = wpGlobal.element.createElement;
	var Fragment                  = wpGlobal.element.Fragment;
	var Component                 = wpGlobal.element.Component;
	var useState                  = wpGlobal.element.useState;
	var useEffect                 = wpGlobal.element.useEffect;
	var useLayoutEffect           = wpGlobal.element.useLayoutEffect;
	var useRef                    = wpGlobal.element.useRef;
	var useSelect                 = wpGlobal.data.useSelect;
	var __                        = wpGlobal.i18n.__;
	var _n                        = wpGlobal.i18n._n;
	var sprintf                   = wpGlobal.i18n.sprintf;
	var apiFetch                  = wpGlobal.apiFetch;
	var PluginSidebar             = wpGlobal.editor.PluginSidebar;
	var PluginSidebarMoreMenuItem = wpGlobal.editor.PluginSidebarMoreMenuItem;
	var PluginPostStatusInfo      = wpGlobal.editor.PluginPostStatusInfo;
	var Modal                     = wpGlobal.components.Modal;

	if ( ! PluginSidebar || ! PluginSidebarMoreMenuItem || ! useSelect || ! wpGlobal.data.createReduxStore || ! wpGlobal.data.register ) {
		return;
	}

	var STORE    = 'magnero-seo/editor';
	var PLUGIN   = 'magnero-seo';
	var DASH     = String.fromCharCode( 8212 );
	var ELLIPSIS = String.fromCharCode( 8230 );
	var DOT      = ' ' + String.fromCharCode( 183 ) + ' ';
	var APPROX   = String.fromCharCode( 8776 ) + ' ';
	var SEP      = String.fromCharCode( 31 );
	var LIM      = cfg.limits || {};
	var CLASSIC  = cfg.boxes || {};

	/* The bounds of the analysis watch (see there). They come from the server; whatever arrives is clamped, so that a wrong value can never make the browser ask often or for long. */
	function bound( name, fallback, min, max ) {
		var given = cfg.refresh && typeof cfg.refresh[ name ] === 'number' ? cfg.refresh[ name ] : fallback;

		return Math.min( max, Math.max( min, given ) );
	}

	var REFRESH = {
		firstMs: bound( 'firstMs', 8000, 5000, 60000 ),
		growthPercent: bound( 'growthPercent', 160, 110, 300 ),
		maxMs: bound( 'maxMs', 60000, 10000, 300000 ),
		maxChecks: bound( 'maxChecks', 8, 1, 12 ),
		maxTotalMs: bound( 'maxTotalMs', 300000, 30000, 600000 ),
		maxFailures: bound( 'maxFailures', 2, 1, 3 )
	};

	/* The pixel widths below are design references, not rules: the width a search result may show before it is cut is not published by Google. The values are the references of the Rank Math
	 * Meta Tag Analyzer (title 580 px; description 920 px on desktop and 980 px on mobile). They only colour a meter and never stop anybody from typing. */
	var PX_LIMIT  = { title: { desktop: 580, mobile: 580 }, description: { desktop: 920, mobile: 980 } };
	var CLIP      = { title: { desktop: 60, mobile: 55 }, description: { desktop: 160, mobile: 120 } };
	var BAND_RANK = { none: 0, good: 1, warning: 2, problem: 3 };

	// phpcs:ignore WordPress.WhiteSpace.OperatorSpacing.NoSpaceBefore,WordPress.WhiteSpace.OperatorSpacing.NoSpaceAfter -- PHPCS JS tokenizer false positive: it ends a regular expression at the first unescaped slash, so the slash inside the character class [^/?#] makes it read this whole regular expression as operators.
	var URL_RE    = /^https?:\/\/(?![^/?#]*@)[^\s<>"\\`]+$/i;
	var NUMBER_RE = /^(?:-1|0|[1-9][0-9]{0,6})$/;
	var MOMENT_RE = /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/;

	var TRI_FIELDS      = [ 'noindex', 'nofollow', 'schema_breadcrumb', 'robots_nosnippet', 'robots_noimageindex', 'robots_notranslate', 'robots_noarchive' ];
	var NUMBER_FIELDS   = [ 'robots_max_snippet', 'robots_max_video_preview' ];
	var URL_FIELDS      = [ 'canonical', 'og_image', 'twitter_image' ];
	var TEMPLATE_FIELDS = { title: true, description: true, og_title: true, og_description: true, twitter_title: true, twitter_description: true };
	var FIELD_LIMIT     = {
		title: LIM.title,
		description: LIM.description,
		og_title: LIM.ogTitle,
		og_description: LIM.ogDescription,
		twitter_title: LIM.twitterTitle,
		twitter_description: LIM.twitterDescription
	};

	/* ======================================================================================================
	 * Small helpers
	 * ====================================================================================================== */

	function has( obj, key ) {
		return Object.prototype.hasOwnProperty.call( obj, key );
	}

	function clone( value ) {
		return value === undefined ? undefined : JSON.parse( JSON.stringify( value ) );
	}

	/* The visible text of a schema choice. The server hands over schema.choiceLabels[ field ][ code ]; a missing, malformed or inherited entry shows the fallback, else the code itself. Display only: the option value stays the code. */
	function choiceLabel( field, code, fallback ) {
		var map    = cfg.schema && cfg.schema.choiceLabels;
		var family = map && typeof map === 'object' && ! Array.isArray( map ) && has( map, field ) ? map[ field ] : null;
		var raw    = fallback === undefined ? code : fallback;

		if ( typeof code !== 'string' || ! family || typeof family !== 'object' || Array.isArray( family ) || ! has( family, code ) ) {
			return raw;
		}

		return typeof family[ code ] === 'string' ? family[ code ] : raw;
	}

	function cx() {
		var out = [];
		for ( var i = 0, argCount = arguments.length; i < argCount; i++ ) {
			if ( arguments[ i ] ) {
				out.push( arguments[ i ] );
			}
		}
		return out.join( ' ' );
	}

	function len( text ) {
		return Array.from( String( text ) ).length;
	}

	function isBlank( value ) {
		return value === null || value === undefined || value === '';
	}

	function same( a, b ) {
		return JSON.stringify( a ) === JSON.stringify( b );
	}

	function speak( message ) {
		if ( wpGlobal.a11y && wpGlobal.a11y.speak ) {
			wpGlobal.a11y.speak( message, 'polite' );
		}
	}

	function errorText( error ) {
		return error && typeof error.message === 'string' && error.message !== '' ? error.message : __( 'The request failed.', 'magnero-seo' );
	}

	/* ======================================================================================================
	 * Icons: Hugeicons Free, Stroke Rounded (MIT). A string is a path, an array is a circle [cx, cy, r].
	 * ====================================================================================================== */

	var ICONS = {
		seo: [ 'M5 20L7.41286 17.5871M7.41286 17.5871C8.21715 18.3914 9.32826 18.8889 10.5556 18.8889C13.0102 18.8889 15 16.899 15 14.4444C15 11.9898 13.0102 10 10.5556 10C8.10096 10 6.11111 11.9898 6.11111 14.4444C6.11111 15.6717 6.60857 16.7829 7.41286 17.5871Z', 'M3 15.1877C2.36394 14.0914 2 12.8191 2 11.4623C2 7.34099 5.35786 4 9.5 4H14.5C18.6421 4 22 7.34099 22 11.4623C22 14.7114 19.913 17.4756 17 18.5' ],
		add: [ 'M12.001 5.00003V19.002', 'M19.002 12.002L4.99998 12.002' ],
		cancel: [ 'M18 6L6.00081 17.9992M17.9992 18L6 6.00085' ],
		check: [ 'M22 12C22 6.47715 17.5228 2 12 2C6.47715 2 2 6.47715 2 12C2 17.5228 6.47715 22 12 22C17.5228 22 22 17.5228 22 12Z', 'M8 12.5L10.5 15L16 9' ],
		alert: [ 'M13.9248 21H10.0752C5.44476 21 3.12955 21 2.27636 19.4939C1.42317 17.9879 2.60736 15.9914 4.97574 11.9985L6.90057 8.75333C9.17559 4.91778 10.3131 3 12 3C13.6869 3 14.8244 4.91777 17.0994 8.75332L19.0243 11.9985C21.3926 15.9914 22.5768 17.9879 21.7236 19.4939C20.8704 21 18.5552 21 13.9248 21Z', 'M12 9V13', 'M12.125 16.75H12M12.25 16.75C12.25 16.8881 12.1381 17 12 17C11.8619 17 11.75 16.8881 11.75 16.75C11.75 16.6119 11.8619 16.5 12 16.5C12.1381 16.5 12.25 16.6119 12.25 16.75Z' ],
		edit: [ 'M3.78181 16.3092L3 21L7.69086 20.2182C8.50544 20.0825 9.25725 19.6956 9.84119 19.1116L20.4198 8.53288C21.1934 7.75922 21.1934 6.5049 20.4197 5.73126L18.2687 3.58024C17.495 2.80658 16.2406 2.80659 15.4669 3.58027L4.88841 14.159C4.30447 14.7429 3.91757 15.4947 3.78181 16.3092Z', 'M14 6L18 10' ],
		image: [ 'M3 16L7.46967 11.5303C7.80923 11.1908 8.26978 11 8.75 11C9.23022 11 9.69077 11.1908 10.0303 11.5303L14 15.5M15.5 17L14 15.5M21 16L18.5303 13.5303C18.1908 13.1908 17.7302 13 17.25 13C16.7698 13 16.3092 13.1908 15.9697 13.5303L14 15.5', 'M15.5 8C15.7761 8 16 7.77614 16 7.5C16 7.22386 15.7761 7 15.5 7M15.5 8C15.2239 8 15 7.77614 15 7.5C15 7.22386 15.2239 7 15.5 7M15.5 8V7', 'M3.69797 19.7472C2.5 18.3446 2.5 16.2297 2.5 12C2.5 7.77027 2.5 5.6554 3.69797 4.25276C3.86808 4.05358 4.05358 3.86808 4.25276 3.69797C5.6554 2.5 7.77027 2.5 12 2.5C16.2297 2.5 18.3446 2.5 19.7472 3.69797C19.9464 3.86808 20.1319 4.05358 20.302 4.25276C21.5 5.6554 21.5 7.77027 21.5 12C21.5 16.2297 21.5 18.3446 20.302 19.7472C20.1319 19.9464 19.9464 20.1319 19.7472 20.302C18.3446 21.5 16.2297 21.5 12 21.5C7.77027 21.5 5.6554 21.5 4.25276 20.302C4.05358 20.1319 3.86808 19.9464 3.69797 19.7472Z' ],
		globe: [ [ 12, 12, 10 ], 'M8 12C8 18 12 22 12 22C12 22 16 18 16 12C16 6 12 2 12 2C12 2 8 6 8 12Z', 'M21 15H3', 'M21 9H3' ],
		settings: [ 'M15.5 12C15.5 13.933 13.933 15.5 12 15.5C10.067 15.5 8.5 13.933 8.5 12C8.5 10.067 10.067 8.5 12 8.5C13.933 8.5 15.5 10.067 15.5 12Z', 'M21.011 14.0965C21.5329 13.9558 21.7939 13.8854 21.8969 13.7508C22 13.6163 22 13.3998 22 12.9669V11.0332C22 10.6003 22 10.3838 21.8969 10.2493C21.7938 10.1147 21.5329 10.0443 21.011 9.90358C19.0606 9.37759 17.8399 7.33851 18.3433 5.40087C18.4817 4.86799 18.5509 4.60156 18.4848 4.44529C18.4187 4.28902 18.2291 4.18134 17.8497 3.96596L16.125 2.98673C15.7528 2.77539 15.5667 2.66972 15.3997 2.69222C15.2326 2.71472 15.0442 2.90273 14.6672 3.27873C13.208 4.73448 10.7936 4.73442 9.33434 3.27864C8.95743 2.90263 8.76898 2.71463 8.60193 2.69212C8.43489 2.66962 8.24877 2.77529 7.87653 2.98663L6.15184 3.96587C5.77253 4.18123 5.58287 4.28891 5.51678 4.44515C5.45068 4.6014 5.51987 4.86787 5.65825 5.4008C6.16137 7.3385 4.93972 9.37763 2.98902 9.9036C2.46712 10.0443 2.20617 10.1147 2.10308 10.2492C2 10.3838 2 10.6003 2 11.0332V12.9669C2 13.3998 2 13.6163 2.10308 13.7508C2.20615 13.8854 2.46711 13.9558 2.98902 14.0965C4.9394 14.6225 6.16008 16.6616 5.65672 18.5992C5.51829 19.1321 5.44907 19.3985 5.51516 19.5548C5.58126 19.7111 5.77092 19.8188 6.15025 20.0341L7.87495 21.0134C8.24721 21.2247 8.43334 21.3304 8.6004 21.3079C8.76746 21.2854 8.95588 21.0973 9.33271 20.7213C10.7927 19.2644 13.2088 19.2643 14.6689 20.7212C15.0457 21.0973 15.2341 21.2853 15.4012 21.3078C15.5682 21.3303 15.7544 21.2246 16.1266 21.0133L17.8513 20.034C18.2307 19.8187 18.4204 19.711 18.4864 19.5547C18.5525 19.3984 18.4833 19.132 18.3448 18.5991C17.8412 16.6616 19.0609 14.6226 21.011 14.0965Z' ],
		info: [ [ 12, 12, 10 ], 'M12 16V12', 'M12.125 8.25H12M12.25 8.25C12.25 8.11193 12.1381 8 12 8C11.8619 8 11.75 8.11193 11.75 8.25C11.75 8.38807 11.8619 8.5 12 8.5C12.1381 8.5 12.25 8.38807 12.25 8.25Z' ],
		down: [ 'M18 9.00005C18 9.00005 13.5811 15 12 15C10.4188 15 6 9 6 9' ],
		up: [ 'M17.9998 15C17.9998 15 13.5809 9.00001 11.9998 9C10.4187 8.99999 5.99985 15 5.99985 15' ],
		back: [ 'M5.5 12.002H19', 'M10.9999 18.002C10.9999 18.002 4.99998 13.583 4.99997 12.0019C4.99996 10.4208 11 6.00195 11 6.00195' ],
		hierarchy: [ 'M14 19.5H13C10.1716 19.5 8.75736 19.5 7.87868 18.6213C7 17.7426 7 16.3284 7 13.5V11.5M7 8V11.5M7 11.5H14', 'M14 11.5C14 10.3215 14 9.73223 14.3515 9.36612C14.7029 9 15.2686 9 16.4 9H17.6C18.7314 9 19.2971 9 19.6485 9.36612C20 9.73223 20 10.3215 20 11.5C20 12.6785 20 13.2678 19.6485 13.6339C19.2971 14 18.7314 14 17.6 14H16.4C15.2686 14 14.7029 14 14.3515 13.6339C14 13.2678 14 12.6785 14 11.5Z', 'M14 19.5C14 18.3215 14 17.7322 14.3515 17.3661C14.7029 17 15.2686 17 16.4 17H17.6C18.7314 17 19.2971 17 19.6485 17.3661C20 17.7322 20 18.3215 20 19.5C20 20.6785 20 21.2678 19.6485 21.6339C19.2971 22 18.7314 22 17.6 22H16.4C15.2686 22 14.7029 22 14.3515 21.6339C14 21.2678 14 20.6785 14 19.5Z', 'M5.28571 2H8.71429C10.7888 2 11 3.10993 11 5C11 6.89007 10.7888 8 8.71429 8H5.28571C3.2112 8 3 6.89007 3 5C3 3.10993 3.2112 2 5.28571 2Z' ],
		search: [ 'M2.5 9H6.5', 'M2.5 14H6.5', 'M2.5 4H18.5', 'M18.5355 17.0355L21.5 20M20 13.5C20 10.7386 17.7614 8.5 15 8.5C12.2386 8.5 10 10.7386 10 13.5C10 16.2614 12.2386 18.5 15 18.5C17.7614 18.5 20 16.2614 20 13.5Z' ],
		share: [ 'M19.0001 13V14C19.0001 17.2998 19.0001 18.9497 17.9749 19.9749C16.9498 21 15.2999 21 12.0001 21H10.0001C6.70023 21 5.05031 21 4.02519 19.9749C3.00006 18.9497 3.00006 17.2998 3.00006 14V12C3.00006 8.70017 3.00006 7.05025 4.02519 6.02513C5.05031 5 6.70023 5 10.0001 5H11.0001', 'M14 3H18C19.4142 3 20.1213 3 20.5607 3.43934C21 3.87868 21 4.58579 21 6V10M20 4L11 13' ],
		refresh: [ 'M20.0092 2V5.13219C20.0092 5.42605 19.6418 5.55908 19.4537 5.33333C17.6226 3.2875 14.9617 2 12 2C6.47715 2 2 6.47715 2 12C2 17.5228 6.47715 22 12 22C17.5228 22 22 17.5228 22 12' ],
		trash: [ 'M19.5 5.5L18.8803 15.5251C18.7219 18.0864 18.6428 19.3671 18.0008 20.2879C17.6833 20.7431 17.2747 21.1273 16.8007 21.416C15.8421 22 14.559 22 11.9927 22C9.42312 22 8.1383 22 7.17905 21.4149C6.7048 21.1257 6.296 20.7408 5.97868 20.2848C5.33688 19.3626 5.25945 18.0801 5.10461 15.5152L4.5 5.5', 'M3 5.5H21M16.0557 5.5L15.3731 4.09173C14.9196 3.15626 14.6928 2.68852 14.3017 2.39681C14.215 2.3321 14.1231 2.27454 14.027 2.2247C13.5939 2 13.0741 2 12.0345 2C10.9688 2 10.436 2 9.99568 2.23412C9.8981 2.28601 9.80498 2.3459 9.71729 2.41317C9.32164 2.7167 9.10063 3.20155 8.65861 4.17126L8.05292 5.5', 'M9.5 16.5L9.5 10.5', 'M14.5 16.5L14.5 10.5' ],
		minus: [ 'M16 12H8', [ 12, 12, 10 ] ],
		lock: [ 'M11.993 13.5646L10.998 13.4983C10.6426 13.508 10.3113 13.5209 9.99881 13.5362C6.29798 13.7176 3.28216 16.8041 2.99799 20.4985', 'M19.498 16.9983V15.4983C19.498 14.3937 18.6026 13.4983 17.498 13.4983C16.3934 13.4983 15.498 14.3937 15.498 15.4983V16.9983M19.498 16.9983H19.998C20.5503 16.9983 20.998 17.446 20.998 17.9983V20.4983C20.998 21.0506 20.5503 21.4983 19.998 21.4983H14.998C14.4457 21.4983 13.998 21.0506 13.998 20.4983V17.9983C13.998 17.446 14.4457 16.9983 14.998 16.9983H15.498M19.498 16.9983H15.498', [ 10.998, 6.49829, 4 ] ],
		link: [ 'M14.9961 17H16.9961C19.7575 17 21.9961 14.7614 21.9961 12C21.9961 9.23858 19.7575 7 16.9961 7H14.9961M8.99609 17H6.99609C4.23467 17 1.99609 14.7614 1.99609 12C1.99609 9.23858 4.23467 7 6.99609 7H8.99609', 'M8.49609 12H15.4961' ]
	};

	function icon( name, size, extra ) {
		var kids = ( ICONS[ name ] || [] ).map(
			function ( part, index ) {
				return Array.isArray( part )
				? el( 'circle', { key : index, cx : part[ 0 ], cy : part[ 1 ], r : part[ 2 ] } )
				: el( 'path', { key: index, d: part } );
			}
		);

		return el(
			'svg',
			{
				className: cx( 'me-icon', extra ),
				viewBox: '0 0 24 24',
				width: size || 18,
				height: size || 18,
				fill: 'none',
				stroke: 'currentColor',
				strokeWidth: 1.5,
				strokeLinecap: 'round',
				strokeLinejoin: 'round',
				'aria-hidden': 'true',
				focusable: 'false'
			},
			kids
		);
	}

	/* ======================================================================================================
	 * Template tokens and measures: only to DRAW a preview. The saved value is always the raw template.
	 * ====================================================================================================== */

	var TOKEN_RE = /\{([A-Za-z_][A-Za-z0-9_]*)\}/g;

	function unknownTokens( text, extra ) {
		var bad   = [];
		var known = ( cfg.tokens || [] ).concat( extra || [] );
		String( text ).replace(
			TOKEN_RE,
			function ( match, name ) {
				if ( known.indexOf( name ) < 0 && bad.indexOf( match ) < 0 ) {
					bad.push( match );
				}
				return match;
			}
		);
		return bad;
	}

	function squash( text ) {
		return String( text ).replace( /\s+/g, ' ' ).trim();
	}

	/* The same steps as TemplateEngine::render(): the values are squashed, the unknown tokens render as nothing, the separator is a mark while empty neighbours are collapsed. */
	function resolveTemplate( template, facts ) {
		var separator = squash( facts.separator || '-' );
		var values    = { title: facts.title, site_title: facts.site_title, page: '', excerpt: facts.excerpt, term: '', author: facts.author };
		var known     = ( cfg.tokens || [] ).concat( facts.variables || [] );
		var rendered  = squash( template ).replace(
			TOKEN_RE,
			function ( match, name ) {
				if ( name === 'separator' ) {
					return SEP;
				}
				if ( known.indexOf( name ) < 0 ) {
					return '';
				}
				return squash( values[ name ] || '' );
			}
		);
		var text      = squash( rendered );

		text = text.replace( new RegExp( SEP + '(?:\\s*' + SEP + ')+', 'g' ), SEP );
		text = text.replace( new RegExp( '^(?:\\s*' + SEP + ')+\\s*' ), '' );
		text = text.replace( new RegExp( '\\s*(?:' + SEP + '\\s*)+$' ), '' );
		text = text.split( SEP ).join( separator );

		return squash( text );
	}

	function clip( text, max ) {
		var chars = Array.from( text );
		return chars.length > max ? chars.slice( 0, max - 1 ).join( '' ).replace( /\s+$/, '' ) + ELLIPSIS : text;
	}

	var measureContext = ( function () {
		try {
			return document.createElement( 'canvas' ).getContext( '2d' );
		} catch ( error ) {
			return null;
		}
	}() );

	/* The fonts the width is measured in: those of a search result as the Rank Math Meta Tag Analyzer and most result previews assume them (a title in 20 px Arial, a description in 14 px Arial).
	 * Google publishes neither a width nor a font ("truncated as needed, typically to fit the device width"), so this is a reference, never a promise. The font of the field is not used: it is
	 * smaller than the one of a result and would make every text look shorter than it is. */
	var SERP_FONT = { title: '20px Arial, "Liberation Sans", Helvetica, sans-serif', description: '14px Arial, "Liberation Sans", Helvetica, sans-serif' };

	/* The width of the whole resolved text in the font of a search result (see SERP_FONT), or null when the browser cannot measure. */
	function textWidth( kind, text ) {
		if ( ! measureContext ) {
			return null;
		}
		measureContext.font = SERP_FONT[ kind ] || SERP_FONT.title;
		return Math.round( measureContext.measureText( text ).width );
	}

	/* The text as a search result would show it: whole when it fits the width of PX_LIMIT, otherwise the longest beginning that fits with the ellipsis, cut after a whole word as a result cuts.
	 * Without a measure it falls back to the character counts of CLIP. Only the preview is cut; the field and the saved value keep every character. */
	function clipToWidth( kind, text, device ) {
		var limit = PX_LIMIT[ kind ][ device ];
		var chars = Array.from( text );

		if ( null === textWidth( kind, text ) ) {
			return clip( text, CLIP[ kind ][ device ] );
		}

		if ( textWidth( kind, text ) <= limit ) {
			return text;
		}

		var low  = 0;
		var high = chars.length;

		while ( low < high ) {
			var middle = Math.ceil( ( low + high ) / 2 );

			if ( textWidth( kind, chars.slice( 0, middle ).join( '' ).replace( /\s+$/, '' ) + ELLIPSIS ) <= limit ) {
				low = middle;
			} else {
				high = middle - 1;
			}
		}

		var cut   = chars.slice( 0, low ).join( '' );
		var space = cut.lastIndexOf( ' ' );

		if ( space > cut.length / 2 ) {
			cut = cut.slice( 0, space );
		}

		return cut.replace( /\s+$/, '' ) + ELLIPSIS;
	}

	function bandOf( count, bands ) {
		if ( ! bands || count === 0 ) {
			return 'none';
		}
		if ( count >= bands.goodMin && count <= bands.goodMax ) {
			return 'good';
		}
		return count >= bands.warnMin && count <= bands.warnMax ? 'warning' : 'problem';
	}

	/* ======================================================================================================
	 * The store: one small wp.data store holds what was read (remote), what was touched (edits) and what
	 * happened (saving, last, refused). Edits are overlays, never copies of the whole document.
	 * ====================================================================================================== */

	function postKey() {
		return String( cfg.postType ) + ':' + String( cfg.postId );
	}

	function emptySchemaEdits() {
		return { touched: {}, removed: [], added: [], templates: null, seq: 0 };
	}

	function emptyEdits() {
		return { meta: {}, schema: emptySchemaEdits(), focus: null };
	}

	/* The three parts a save writes, and the parts of a read that each one is made on: the SEO fields and the robots directives are one document with one token. */
	var SAVE_PARTS  = [ 'meta', 'schema', 'focus' ];
	var BASIS_PARTS = { meta: [ 'meta', 'robots' ], schema: [ 'schema' ], focus: [ 'focus' ] };

	function initialState() {
		return {
			key: postKey(),
			phase: 'loading',
			error: null,
			refreshing: false,
			remote: null,
			edits: emptyEdits(),
			saving: false,
			last: null,
			refused: null,
			sent: null,
			reuse: { phase: 'idle', data: null },
			boxes: {},
			held: [],
			conflicts: {},
			parked: [],
			watch: null,
			savedAt: null
		};
	}

	wpGlobal.data.register(
		wpGlobal.data.createReduxStore(
			STORE,
			{
				reducer: function ( state, action ) {
					var current = state || initialState();
					return action.type === 'PATCH' ? settleConflicts( Object.assign( {}, current, action.patch ) ) : current;
				},
				actions: {
					patch: function ( patch ) {
						return { type: 'PATCH', patch: patch };
					}
				},
				selectors: {
					get: function ( state ) {
						return state;
					}
				}
			}
		)
	);

	function S() {
		return wpGlobal.data.select( STORE ).get();
	}

	function patch( values ) {
		wpGlobal.data.dispatch( STORE ).patch( values );
	}

	function useSeo() {
		return useSelect(
			function ( select ) {
				return select( STORE ).get();
			},
			[]
		);
	}

	function partOf( state, name ) {
		return state.remote && state.remote.parts && state.remote.parts[ name ] ? state.remote.parts[ name ] : null;
	}

	/* The variables of the mapped ACF fields that the templates of this post may use: the names the server lists for the type of the post (meta.variables), each with the shape of such a name. The browser
	 * only learns the NAMES: it never sees the value of a field, so a preview leaves a variable out and the page fills it from the field. */
	function variablesOf( state ) {
		var meta = partOf( state, 'meta' );
		var list = meta && Array.isArray( meta.variables ) ? meta.variables : [];

		return list.filter(
			function ( name ) {
				return typeof name === 'string' && /^acf_[a-z][a-z0-9_]{0,31}$/.test( name );
			}
		);
	}

	function partState( state, name ) {
		var part = partOf( state, name );
		return part ? part.state : 'loading';
	}

	/* ======================================================================================================
	 * Reading
	 * ====================================================================================================== */

	var loadSeq = 0;

	function kindOf( error ) {
		var status = error && error.data && error.data.status;

		if ( status === 401 || status === 403 ) {
			return 'forbidden';
		}
		if ( status === 404 ) {
			return 'not_found';
		}
		return error && ( error.code === 'fetch_error' || error.code === 'offline' ) ? 'network' : 'server';
	}

	/* A fresh read replaces what was read, except for the basis of the parts that hold edits: their token, revision or keyphrases read stay what the edits were made on, so that a change another writer
	 * made meanwhile is still reported as a conflict when the edits are saved (a basis that moved with the read would let the save overwrite it without a word). The parts that are not edited are replaced. */
	function mergeRead( state, fresh ) {
		var previous  = state.remote;
		var held      = [];
		var conflicts = Object.assign( {}, state.conflicts );

		if ( ! previous || ! previous.parts ) {
			return { remote: fresh, held: held, conflicts: conflicts };
		}

		var parts = Object.assign( {}, fresh.parts );

		if ( dirtyFields( state ).length && partState( state, 'meta' ) === 'ok' ) {
			parts.meta   = previous.parts.meta;
			parts.robots = previous.parts.robots;
			held.push( 'meta' );
		}
		if ( schemaCount( state ) > 0 && partState( state, 'schema' ) === 'ok' ) {
			parts.schema = previous.parts.schema;
			held.push( 'schema' );
		}
		if ( focusDirty( state ) && partState( state, 'focus' ) === 'ok' ) {
			parts.focus = previous.parts.focus;
			held.push( 'focus' );
		}

		// A part in conflict keeps its basis (it holds edits, so it is held above) and learns what is stored now: that is the version the person is asked to decide about.
		Object.keys( conflicts ).forEach(
			function ( part ) {
				conflicts[ part ] = Object.assign( {}, conflicts[ part ], { server: serverParts( fresh.parts, part ) } );
			}
		);

		return { remote: Object.assign( {}, fresh, { parts: parts } ), held: held, conflicts: conflicts };
	}

	function load() {
		var seq = ++loadSeq;
		var had = ! ! S().remote;

		patch( { phase: had ? 'ready' : 'loading', error : null, refreshing : true } );

		return apiFetch( { path: cfg.route } ).then(
			function ( data ) {
				if ( seq !== loadSeq ) {
						return;
				}
				if ( ! data || data.version !== cfg.version || ! data.parts ) {
					patch( { phase: had ? 'ready' : 'error', error : { kind : 'shape', message : __( 'The server answered in a form this version of the sidebar does not know. Reload the editor.', 'magnero-seo' ) }, refreshing : false } );
					return;
				}

				var merged = mergeRead( S(), data );

				patch( { remote: merged.remote, held: merged.held, conflicts: merged.conflicts, phase: 'ready', error: null, refreshing: false } );
				settleWatch();
			}
		).catch(
			function ( error ) {
				if ( seq !== loadSeq ) {
						return;
				}
				patch( { phase: had ? 'ready' : 'error', error : { kind : kindOf( error ), message : errorText( error ) }, refreshing : false } );
			}
		);
	}

	function loadReuse() {
		patch( { reuse: { phase: 'loading', data: null } } );

		return apiFetch( { path: cfg.route + '?scope=reuse' } ).then(
			function ( data ) {
				patch( { reuse: { phase: 'done', data: data && data.reuse ? data.reuse : null } } );
			}
		).catch(
			function ( error ) {
				patch( { reuse: { phase: 'error', data: { message: errorText( error ) } } } );
			}
		);
	}

	function resetAll() {
		loadSeq++;
		watchSeq++;
		patch( initialState() );
	}

	/* ======================================================================================================
	 * The analysis watch: the one automatic read. A save of keyphrases that asked for a background analysis
	 * ("queued") starts it. While it waits, and only while the sidebar is open in a visible tab, the stored
	 * analysis is read again after a first wait and then after longer ones (bounded by REFRESH: a number of
	 * reads, a total time, a longest wait and a number of failed reads in a row), and ONLY the analysis part
	 * of the answer is taken over, so nothing the person is editing and no basis of an edit is touched. It
	 * ends when the stored result differs from the one the watch started from, when the person stops it, when
	 * the sidebar closes or the tab hides (it resumes when both are back, within the limits), when the post
	 * changes, or when a limit is reached; it is never restarted by itself. No score is made up: what is
	 * shown is the stored result, as the server worded it.
	 * ====================================================================================================== */

	var watchSeq = 0;
	var watchIds = 0;

	/* What identifies a stored result: the moment it was made, its score, whether it is stale and its policy state. A new analysis changes the moment. */
	function analysisSignature( analysis ) {
		var result = analysis && analysis.state === 'ok' ? analysis.result : null;

		return result ? [ result.analyzed_at, result.score, result.stale ? 1 : 0, result.policy ].join( '|' ) : 'none';
	}

	function beginWatch( analysis ) {
		var now = Date.now();

		return { id: ++watchIds, key: postKey(), baseline: analysisSignature( analysis ), since: now, nextAt: now + REFRESH.firstMs, waitMs: REFRESH.firstMs, checks: 0, failures: 0, phase: 'waiting', message: '' };
	}

	function patchWatch( values ) {
		var current = S().watch;

		if ( current ) {
			patch( { watch: Object.assign( {}, current, values ) } );
		}
	}

	function endWatch( phase, message ) {
		var current = S().watch;

		if ( current && current.phase === 'waiting' ) {
			patch( { watch: Object.assign( {}, current, { phase: phase, message: message || '' } ) } );
		}
	}

	/* Whether the stored analysis that is held now differs from the one the watch started from: then the watch is over and the new result is what the panels already show. */
	function settleWatch() {
		var s       = S();
		var current = s.watch;

		if ( ! current || current.phase !== 'waiting' || analysisSignature( partOf( s, 'analysis' ) ) === current.baseline ) {
			return false;
		}

		patch( { watch: Object.assign( {}, current, { phase: 'updated' } ) } );
		speak( __( 'The stored analysis was updated.', 'magnero-seo' ) );

		return true;
	}

	/* One read that takes over the analysis part and nothing else. It answers { state: 'ok' }, { state: 'superseded' } (a save or a full read happened meanwhile, so the answer is not used),
	 * { state: 'shape' } or { state: 'failed', message }. */
	function readAnalysis() {
		var seq     = ++watchSeq;
		var started = loadSeq;

		return apiFetch( { path: cfg.route } ).then(
			function ( data ) {
				var s = S();

				if ( seq !== watchSeq || started !== loadSeq || ! s.remote || s.saving || s.key !== postKey() ) {
						return { state: 'superseded' };
				}
				if ( ! data || data.version !== cfg.version || ! data.parts || ! data.parts.analysis ) {
					return { state: 'shape', message: __( 'The server answered in a form this version of the sidebar does not know.', 'magnero-seo' ) };
				}

				patch( { remote: Object.assign( {}, s.remote, { parts: Object.assign( {}, s.remote.parts, { analysis: data.parts.analysis } ) } ) } );

				return { state: 'ok' };
			}
		).catch(
			function ( error ) {
				return { state: 'failed', message: errorText( error ) };
			}
		);
	}

	/* The effect of the open sidebar. It is the only place that schedules a read, so a closed sidebar (its body is not mounted), a hidden tab (no client rectangles or a hidden document) and a
	 * watch that is over schedule nothing. */
	function useAnalysisWatch( rootRef ) {
		var id = useSelect(
			function ( select ) {
				var watch = select( STORE ).get().watch;

				return watch && watch.phase === 'waiting' ? watch.id : 0;
			},
			[]
		);

		useEffect(
			function () {
				if ( ! id ) {
						return undefined;
				}

				var timer = 0;
				var alive = true;

				function visible() {
					var node = rootRef.current;

					return window.document.visibilityState === 'visible' && ! ! node && node.isConnected && node.getClientRects().length > 0;
				}

				function waiting() {
					var current = S().watch;

					return alive && current && current.id === id && current.phase === 'waiting' ? current : null;
				}

				function schedule() {
					var current = waiting();

					if ( timer ) {
						window.clearTimeout( timer );
						timer = 0;
					}

					if ( current && visible() ) {
						timer = window.setTimeout( tick, Math.max( 0, current.nextAt - Date.now() ) );
					}
				}

				function after( outcome ) {
					var current = S().watch;

					if ( ! current || current.id !== id || current.phase !== 'waiting' ) {
						return;
					}

					if ( outcome.state === 'superseded' ) {
						patchWatch( { nextAt: Date.now() + 2000 } );
					} else if ( outcome.state === 'ok' ) {
						patchWatch( { checks: current.checks + 1, failures: 0 } );

						if ( settleWatch() ) {
							return;
						}

						if ( current.checks + 1 >= REFRESH.maxChecks ) {
							endWatch( 'gave_up' );
							return;
						}

						var wait = Math.min( REFRESH.maxMs, Math.round( current.waitMs * REFRESH.growthPercent / 100 ) );

						patchWatch( { waitMs: wait, nextAt: Date.now() + wait } );
					} else {
						var failures = current.failures + 1;

						patchWatch( { checks: current.checks + 1, failures: failures } );

						if ( failures >= REFRESH.maxFailures ) {
							endWatch( 'failed', outcome.message );
							return;
						}

						var back = Math.min( REFRESH.maxMs, current.waitMs * 2 );

						patchWatch( { waitMs: back, nextAt: Date.now() + back } );
					}

					schedule();
				}

				function tick() {
					timer = 0;

					var current = waiting();
					var s       = S();

					if ( ! current || ! visible() ) {
						return;
					}
					if ( s.key !== current.key ) {
						endWatch( 'stopped' );
						return;
					}
					if ( Date.now() - current.since >= REFRESH.maxTotalMs || current.checks >= REFRESH.maxChecks ) {
						endWatch( 'gave_up' );
						return;
					}
					if ( s.saving || s.refreshing ) {
						patchWatch( { nextAt: Date.now() + 2000 } );
						schedule();
						return;
					}

					readAnalysis().then( after );
				}

				function onVisibility() {
					schedule();
				}

				window.document.addEventListener( 'visibilitychange', onVisibility );
				schedule();

				return function () {
					alive = false;
					window.document.removeEventListener( 'visibilitychange', onVisibility );

					if ( timer ) {
						window.clearTimeout( timer );
					}
				};
			},
			[ id ]
		);
	}

	/* ======================================================================================================
	 * The classic boxes. The server prints them in every case, and a box that this script never held is an
	 * ordinary, editable box (no script, a failed script or a part that could not be read leave it so).
	 *
	 * A box is HELD (hidden, its controls disabled) only while the sidebar holds the part of the post that
	 * the box edits: it is registered, mounted, and has read that part ("ok"). From that moment the sidebar
	 * is the only writer of that part, and the values printed in the box are stale as soon as the sidebar
	 * saves (and may be stale before: somebody else may have saved). So a box that was EVER held is never
	 * made editable again in this page, whatever happens to the sidebar (its part cannot be read, the item
	 * being edited is not the post, the plugin goes away, a render error): it is shown READ-ONLY, with a
	 * note and a link that loads the editor again, which is the only thing that prints fresh values and
	 * fresh nonces. Re-enabling the old controls or the old nonce would let a later Update of WordPress
	 * submit the old values through the classic handlers over what the sidebar saved.
	 *
	 * Two layers, for two failures, and both outlive the sidebar: (1) the controls of a held box are
	 * disabled and stay disabled (a disabled control is sent by no form, the nonce field included); (2) the
	 * nonce of every box that was ever held is dropped from every form data that the browser builds
	 * ("formdata" event), for the life of the page, so that even an element the editor prints again (which
	 * this script has not met) can post nothing the classic handler would accept. The listener is installed
	 * before the first box is held and is never removed, not by the unmount of the plugin and not by a
	 * crash: the stale elements stay in the page until it is loaded again. It removes only the nonce names
	 * of the boxes of this plugin; it never touches a field or a nonce of anybody else.
	 * ====================================================================================================== */

	var boxes = { taken: {}, ever: {}, dirty: { meta: false, schema: false }, printed: typeof window.WeakMap === 'function' ? new window.WeakMap() : null, observer : null, stop : 0, crashed : false, listening : false, mismatch : false };

	/* Fields that WordPress itself repeats in every nonce field it prints: they are not ours, so they are never disabled (the form that holds the box has its own copy). */
	var CORE_FIELDS = [ '_wp_http_referer' ];

	/* The boxes share their writers: the SEO fields box and the robots box both write the ONE row of the SEO document (the base fields, the social fields, the page schema choices and the robots directives are
	 * all in it, and the sidebar writes them all with one token), so they are one group; the structured data box is another. A group is held together or not at all. */
	var BOX_GROUP = { meta: 'meta', robots: 'meta', schema: 'schema' };

	function boxNode( key ) {
		var spec = CLASSIC[ key ];

		return spec && typeof spec.id === 'string' && spec.id !== '' ? window.document.getElementById( spec.id ) : null;
	}

	/* Disables the controls of the form part of a box (not the buttons of its header, which only fold or move the box). */
	function lockControls( node ) {
		var scope = node.querySelector( '.inside' ) || node;

		Array.prototype.slice.call( scope.querySelectorAll( 'input, select, textarea, button' ) ).forEach(
			function ( control ) {
				if ( CORE_FIELDS.indexOf( control.name ) < 0 ) {
						control.disabled = true;
				}
			}
		);
	}

	/* ------------------------------------------------------------------------------------------------------
	 * A classic box that the person has already edited is never held. The editor shows the boxes (they are
	 * printed by the server) before the sidebar has read anything, so the person may type into one while the
	 * first read is still running; holding the box then would disable and hide values that exist nowhere
	 * else and that no reload gives back. So, right before each hold, the REAL controls of the box are
	 * compared with what they were printed with, whatever changed them (typing, a script, a media picker):
	 *  - text-like inputs and textareas: the value against the value that a FRESH input of the same type (a
	 *    fresh textarea) reports for the printed value attribute (the printed text), type rules such as the
	 *    trimming of an address and the line breaks of a textarea included; never against a clone of the
	 *    control, which copies the current value and the dirty value flag and so holds the edit itself;
	 *  - checkboxes and radio buttons: checked against defaultChecked;
	 *  - selects: the selected option against the printed selection (the options that carry "selected",
	 *    the last one for a single select, and when none does the first option that is not disabled, which
	 *    is what the browser selects by itself), or option by option for a multiple select;
	 *  - hidden inputs, whose value IS their printed attribute (so a script that sets it leaves no
	 *    difference to compare with): against the value recorded the first time the script saw the box, and
	 *    a hidden input that was not there then (a new row) counts as an edit.
	 * Only the fields of the box that have a name are compared (a field without a name is sent by no form),
	 * not the nonce of any box of this plugin and not the fields WordPress repeats in every nonce field.
	 * Nothing here relies on events (an event that is not trusted, a handler that was attached late, a
	 * timer): it looks at the controls as they are, once, right before the hold.
	 * ------------------------------------------------------------------------------------------------------ */

	function ownField( control ) {
		if ( ! control.name || CORE_FIELDS.indexOf( control.name ) >= 0 ) {
			return false;
		}

		return ! Object.keys( CLASSIC ).some(
			function ( key ) {
				return CLASSIC[ key ] && CLASSIC[ key ].nonce === control.name;
			}
		);
	}

	function boxScope( node ) {
		return node.querySelector( '.inside' ) || node;
	}

	/* Records the values of the hidden inputs of a box the first time the script sees the box. */
	function recordBox( node ) {
		if ( ! boxes.printed || boxes.printed.has( node ) ) {
			return;
		}

		boxes.printed.set(
			node,
			Array.prototype.slice.call( boxScope( node ).querySelectorAll( 'input[type="hidden"]' ) ).filter( ownField ).map(
				function ( control ) {
					return { control: control, value: control.value };
				}
			)
		);
	}

	function selectChanged( select ) {
		var options = Array.prototype.slice.call( select.options );

		if ( select.multiple || select.size > 1 ) {
			return options.some(
				function ( option ) {
					return option.selected !== option.defaultSelected;
				}
			);
		}

		var printed = -1;

		options.forEach(
			function ( option, index ) {
				if ( option.defaultSelected ) {
						printed = index;
				}
			}
		);

		if ( printed < 0 ) {
			for ( var at = 0, optionCount = options.length; at < optionCount; at++ ) {
				if ( ! options[ at ].disabled ) {
					printed = at;
					break;
				}
			}
		}

		return select.selectedIndex !== printed;
	}

	/* What a text-like input holds when nothing has changed it: a FRESH input of the same type, with the same attributes that take part in the sanitization of its value, and the printed value. It is not a
	 * clone of the control: the cloning steps of an input copy its current value and its dirty value flag, so the clone of an edited input holds the edit and no difference would ever be found. A fresh input
	 * applies the sanitization of its type (the trimming of an address, the value of a number that is not a number) to the printed value, exactly what the control would hold unchanged. */
	function printedValue( control ) {
		var probe = window.document.createElement( 'input' );

		probe.type = control.type;

		[ 'min', 'max', 'step', 'multiple' ].forEach(
			function ( name ) {
				if ( control.hasAttribute( name ) ) {
						probe.setAttribute( name, control.getAttribute( name ) );
				}
			}
		);

		probe.defaultValue = control.defaultValue;

		return probe.value;
	}

	/* The same for a textarea: a fresh textarea with the printed text answers with the value the browser reports for it (its line breaks normalized), which is what the control holds unchanged. */
	function printedText( control ) {
		var probe = window.document.createElement( 'textarea' );

		probe.defaultValue = control.defaultValue;

		return probe.value;
	}

	function controlChanged( control, node ) {
		if ( control.tagName === 'TEXTAREA' ) {
			return control.value !== printedText( control );
		}
		if ( control.tagName === 'SELECT' ) {
			return selectChanged( control );
		}
		if ( control.tagName !== 'INPUT' ) {
			return false;
		}

		var type = String( control.type ).toLowerCase();
		var known;

		if ( type === 'checkbox' || type === 'radio' ) {
			return control.checked !== control.defaultChecked;
		}
		if ( type === 'hidden' ) {
			known = boxes.printed ? boxes.printed.get( node ) : null;

			return ! ! known && ! known.some(
				function ( entry ) {
					return entry.control === control && entry.value === control.value;
				}
			);
		}
		if ( type === 'file' ) {
			return ! ! control.files && control.files.length > 0;
		}
		if ( type === 'submit' || type === 'button' || type === 'reset' || type === 'image' ) {
			return false;
		}

		return control.value !== printedValue( control );
	}

	/* Whether the person has changed anything in the box since it was printed. */
	function boxChanged( node ) {
		return Array.prototype.slice.call( boxScope( node ).querySelectorAll( 'input, select, textarea' ) ).some(
			function ( control ) {
				return ownField( control ) && controlChanged( control, node );
			}
		);
	}

	/* Whether a box of the group (the one being held or a box that shares its writer) holds an edit of the person. */
	function groupChanged( group ) {
		return Object.keys( BOX_GROUP ).some(
			function ( key ) {
				var node = BOX_GROUP[ key ] === group ? boxNode( key ) : null;

				return ! ! node && ! boxes.taken[ key ] && ! boxes.ever[ key ] && boxChanged( node );
			}
		);
	}

	/* Whether the sidebar part of a group is read-only for the rest of this page because the classic box of the group holds edits that are not saved yet. Once set it is never cleared: only a reload,
	 * after the classic box was saved with the Update button of WordPress, prints the box and the sidebar from the same stored data. */
	function classicLocked( group ) {
		return ! ! boxes.dirty[ group ];
	}

	function staleNoticeOf( node ) {
		return node.querySelector( '[data-magneroseo-stale-notice]' );
	}

	function buildStaleNotice() {
		var box  = window.document.createElement( 'div' );
		var text = window.document.createElement( 'p' );
		var link = window.document.createElement( 'a' );

		box.className = 'notice notice-warning inline';
		box.setAttribute( 'data-magneroseo-stale-notice', 'true' );
		box.setAttribute( 'role', 'note' );
		text.textContent = __( 'This box is read-only. It shows the values from when the editor was opened and it cannot save: the Magnero SEO sidebar may have saved newer values, and saving the old ones over them is blocked.', 'magnero-seo' ) + ' ';
		link.href        = window.location.href.split( '#' )[ 0 ];
		link.textContent = __( 'Reload the editor to edit here again.', 'magnero-seo' );
		text.appendChild( link );
		box.appendChild( text );

		return box;
	}

	/* Holds a box: hidden and locked. The ever-held mark and the serialization guard come first, so that nothing can be held without them. */
	function holdBox( key, node ) {
		boxes.ever[ key ] = true;
		listenForFormData();
		lockControls( node );

		var notice = staleNoticeOf( node );

		if ( notice && notice.parentNode ) {
			notice.parentNode.removeChild( notice );
		}

		node.hidden        = true;
		node.style.display = 'none';
		node.removeAttribute( 'data-magneroseo-stale' );
		node.setAttribute( 'data-magneroseo-taken-over', 'true' );
		boxes.taken[ key ] = { node: node };
	}

	/* Shows a box that was held (or an element that stands in its place) READ-ONLY, with the note and the link that reloads the editor. Nothing is re-enabled: the controls stay disabled (they are
	 * locked again here, so an element the editor printed again is locked too) and the nonce stays out of every form data. Safe to call again and again. */
	function staleBox( key, node ) {
		lockControls( node );

		node.hidden        = false;
		node.style.display = '';
		node.removeAttribute( 'data-magneroseo-taken-over' );
		node.setAttribute( 'data-magneroseo-stale', 'true' );

		if ( ! staleNoticeOf( node ) ) {
			var inside = node.querySelector( '.inside' );
			var host   = inside && inside.parentNode ? inside.parentNode : node;

			host.insertBefore( buildStaleNotice(), inside && inside.parentNode ? inside : host.firstChild );
		}

		delete boxes.taken[ key ];
	}

	function anyEverHeld() {
		return Object.keys( boxes.ever ).length > 0;
	}

	/* The boxes are printed by the server before this script runs (it is a footer script), so the hidden inputs of every box that is on the page are recorded right here, at load time: before the first
	 * request of the sidebar, before the plugin mounts, and before any script or media picker of the page has had a reason to touch a box. A box that is not there yet is recorded the first time it is seen. */
	function snapshotBoxes() {
		Object.keys( CLASSIC ).forEach(
			function ( key ) {
				var node = boxNode( key );

				if ( node ) {
						recordBox( node );
				}
			}
		);
	}

	snapshotBoxes();

	/* Which boxes may be taken over for the state that is held now. A box needs the part it edits to be "ok"; the robots box also needs the SEO document, whose token its save is made with. */
	function wantedBoxes( state, mismatch ) {
		var want = {};

		if ( boxes.crashed || mismatch || ! state.remote ) {
			return want;
		}

		var metaOk = partState( state, 'meta' ) === 'ok';

		// A group whose classic box held edits of the person is never wanted (see "A classic box that the person has already edited"): the sidebar part stays read-only, the classic box stays the writer.
		want.meta   = metaOk && ! boxes.dirty.meta;
		want.robots = metaOk && partState( state, 'robots' ) === 'ok' && ! boxes.dirty.meta;
		want.schema = partState( state, 'schema' ) === 'ok' && ! boxes.dirty.schema;

		return want;
	}

	function syncBoxes() {
		var s     = S();
		var want  = wantedBoxes( s, ! ! boxes.mismatch );
		var seen  = {};
		var found = false;

		Object.keys( CLASSIC ).forEach(
			function ( key ) {
				var entry = boxes.taken[ key ];
				var node  = boxNode( key );

				if ( node ) {
						recordBox( node );
				}

				// A held box stops being held when its part is no longer wanted, or when the element is not the one that was held (the editor printed it again). It is never made editable
				// again: it is shown read-only (an element that is gone has nothing to show).
				if ( entry && ( ! want[ key ] || ! entry.node.isConnected || entry.node !== node ) ) {
					if ( entry.node.isConnected ) {
						staleBox( key, entry.node );
					} else {
						delete boxes.taken[ key ];
					}
				}

				// A box that was never held stays an ordinary editable box when it is not wanted; one that was ever held is held again when its part is wanted again, and is otherwise (an element
				// printed again included) shown read-only.
				if ( node && ! boxes.taken[ key ] ) {
					if ( want[ key ] ) {
						// Right before a hold the real controls of the box (and of the box that shares its writer) are looked at: one the person has edited is not held, its group becomes classic for the rest of
						// the page (the sidebar part is read-only, the classic boxes of the group stay editable and are the writer), and the page is looked at again with that answer.
						if ( groupChanged( BOX_GROUP[ key ] ) ) {
								boxes.dirty[ BOX_GROUP[ key ] ] = true;
								found                           = true;
						} else {
							holdBox( key, node );
						}
					} else if ( boxes.ever[ key ] ) {
						staleBox( key, node );
					}
				}

				seen[ key ] = boxes.taken[ key ] ? 'taken' : ( node ? ( boxes.ever[ key ] ? 'stale' : ( boxes.dirty[ BOX_GROUP[ key ] ] ? 'classic' : 'kept' ) ) : 'absent' );
			}
		);

		// A group that just turned classic may have a box of the group that was already held (its sibling): that box is not wanted any more and becomes read-only, the sidebar part is locked.
		if ( found ) {
			return syncBoxes();
		}

		if ( ! same( seen, s.boxes ) ) {
			patch( { boxes: seen } );
		}

		return want;
	}

	/* The editor may print the boxes a moment after the sidebar has its data (it moves them into its own area), so for a while after a box is wanted the page is looked at again whenever it changes. The look
	 * is cheap (three lookups by id, at most once per frame) and ends by itself after twenty seconds. */
	function watchBoxes() {
		if ( boxes.observer || ! window.MutationObserver || ! window.document.body ) {
			return;
		}

		var scheduled = false;

		boxes.observer = new window.MutationObserver(
			function () {
				if ( scheduled ) {
						return;
				}

				scheduled = true;
				window.requestAnimationFrame(
					function () {
						scheduled = false;
						syncBoxes();
					}
				);
			}
		);

		boxes.observer.observe( window.document.body, { childList: true, subtree: true } );
		boxes.stop = window.setTimeout( unwatchBoxes, 20000 );
	}

	function unwatchBoxes() {
		if ( boxes.observer ) {
			boxes.observer.disconnect();
			boxes.observer = null;
		}

		if ( boxes.stop ) {
			window.clearTimeout( boxes.stop );
			boxes.stop = 0;
		}
	}

	/* The second layer: whatever form data the browser builds leaves out the nonce of every box of this plugin that was EVER held (not only of those held now), so that the handler of a classic box on the
	 * server finds no valid request and changes nothing, whatever element the data was built from. It reads the ever-held set, not the held set: the guard must outlive the sidebar. */
	function onFormData( event ) {
		var formData = event.formData;

		if ( ! formData || ! anyEverHeld() ) {
			return;
		}

		Object.keys( boxes.ever ).forEach(
			function ( key ) {
				var spec = CLASSIC[ key ];

				if ( spec && typeof spec.nonce === 'string' && spec.nonce !== '' ) {
						formData.delete( spec.nonce );
				}
			}
		);
	}

	/* Installs the guard, once. It is called before the first box is held and is never undone: a stale box stays in the page until the page is loaded again, and only then is it printed fresh. */
	function listenForFormData() {
		if ( ! boxes.listening ) {
			boxes.listening = true;
			window.document.addEventListener( 'formdata', onFormData, true );
		}
	}

	/* The sidebar goes away (the plugin is unmounted) or fails (a render error): every box that is held is shown READ-ONLY, never editable again (see "The classic boxes"). Nothing is re-enabled and
	 * the serialization guard stays. The page is looked at again for a while, so that an element the editor prints again is locked too. A box that was never held is not touched. */
	function releaseAllBoxes( crashed ) {
		if ( crashed ) {
			boxes.crashed = true;
		}

		Object.keys( boxes.taken ).forEach(
			function ( key ) {
				var entry = boxes.taken[ key ];

				if ( entry.node.isConnected ) {
						staleBox( key, entry.node );
				} else {
					delete boxes.taken[ key ];
				}
			}
		);

		unwatchBoxes();

		if ( anyEverHeld() ) {
			watchBoxes();
		}
	}

	/* ======================================================================================================
	 * Fields of the SEO document: values as they are stored (null, true, false or text); the person's
	 * edit of a field replaces the stored value for display and is sent when it differs from it.
	 * ====================================================================================================== */

	function remoteField( state, field ) {
		var robots = partOf( state, 'robots' );
		var meta   = partOf( state, 'meta' );
		var source = field.indexOf( 'robots_' ) === 0 ? ( robots && robots.fields ) : ( meta && meta.fields );
		return source && has( source, field ) ? source[ field ] : null;
	}

	/* The robots directives saved for this page: the stored "no" of indexing and following (the choices of the Advanced tab) and the directives the technical module saved, each once. */
	function savedDirectives( state, robots ) {
		var out = [];

		[ 'noindex', 'nofollow' ].forEach(
			function ( field ) {
				if ( remoteField( state, field ) === true ) {
					out.push( field );
				}
			}
		);

		( robots && robots.tag ? robots.tag : [] ).forEach(
			function ( directive ) {
				if ( out.indexOf( directive ) < 0 ) {
					out.push( directive );
				}
			}
		);

		return out;
	}

	function fieldValue( state, field ) {
		return has( state.edits.meta, field ) ? state.edits.meta[ field ] : remoteField( state, field );
	}

	function normalized( value ) {
		return isBlank( value ) ? null : value;
	}

	function fieldDirty( state, field ) {
		return has( state.edits.meta, field ) && ! same( normalized( state.edits.meta[ field ] ), normalized( remoteField( state, field ) ) );
	}

	function setField( field, value ) {
		var s    = S();
		var meta = Object.assign( {}, s.edits.meta );

		if ( same( normalized( value ), normalized( remoteField( s, field ) ) ) ) {
			delete meta[ field ];
		} else {
			meta[ field ] = value;
		}

		patch( { edits: Object.assign( {}, s.edits, { meta: meta } ), last: null, refused: null } );
	}

	function toWire( field, value ) {
		if ( TRI_FIELDS.indexOf( field ) >= 0 ) {
			return value === true || value === false ? value : null;
		}
		if ( isBlank( value ) ) {
			return null;
		}
		var text = String( value );
		return URL_FIELDS.indexOf( field ) >= 0 || NUMBER_FIELDS.indexOf( field ) >= 0 || field === 'robots_unavailable_after' ? ( text.trim() === '' ? null : text.trim() ) : text;
	}

	function dirtyFields( state ) {
		return Object.keys( state.edits.meta ).filter(
			function ( field ) {
				return fieldDirty( state, field );
			}
		);
	}

	/* What is wrong with a field right now, as far as the browser can tell. The server judges again, strictly, and its answer is what counts. */
	function fieldProblem( field, value, variables ) {
		if ( isBlank( value ) ) {
			return '';
		}
		var text = String( value );

		if ( has( TEMPLATE_FIELDS, field ) ) {
			var bad = unknownTokens( text, variables );
			if ( bad.length ) {
				return sprintf( __( 'Unknown variable: %s.', 'magnero-seo' ), bad.join( ', ' ) );
			}
			var max = FIELD_LIMIT[ field ];
			if ( max && len( text ) > max ) {
				return sprintf( __( 'Save limit: at most %1$d characters (now %2$d).', 'magnero-seo' ), max, len( text ) );
			}
			return '';
		}
		if ( URL_FIELDS.indexOf( field ) >= 0 ) {
			return text.trim() === '' || ( URL_RE.test( text.trim() ) && len( text.trim() ) <= ( LIM.url || 2047 ) ) ? '' : __( 'The address must start with http:// or https:// and have no spaces or user name.', 'magnero-seo' );
		}
		if ( NUMBER_FIELDS.indexOf( field ) >= 0 ) {
			return text.trim() === '' || ( NUMBER_RE.test( text.trim() ) && Number( text ) <= ( LIM.numberMax || 1000000 ) ) ? '' : __( 'Leave empty, or give -1, 0 or a whole number up to 1000000 (no leading zeros).', 'magnero-seo' );
		}
		if ( field === 'robots_unavailable_after' ) {
			return text.trim() === '' || ( MOMENT_RE.test( text.trim() ) && ! isNaN( Date.parse( text.trim() ) ) ) ? '' : __( 'Give a date and time with its zone, for example 2026-12-31T23:59:59Z.', 'magnero-seo' );
		}
		return '';
	}

	/* ======================================================================================================
	 * Keyphrases
	 * ====================================================================================================== */

	var FOCUS_TOKEN_RE = /^[a-f0-9]{64}$/;

	function remoteFocus( state ) {
		var focus = partOf( state, 'focus' );
		return focus && focus.state === 'ok' ? { primary : focus.primary || '', extra : ( focus.extra || [] ).slice(), cornerstone : ! ! focus.cornerstone } : { primary : '', extra : [], cornerstone : false };
	}

	/* The keyphrases can be saved only on a part that was read ("ok", with the token of the stored document, which an absent document carries too). A part that is blocked (a damaged document or a newer
	 * version), unavailable (the database did not answer), forbidden or not found has neither values nor a token: its absence is never read as "no keyphrases", and nothing is sent for it. */
	function focusWritable( state ) {
		var focus = partOf( state, 'focus' );

		return ! ! focus && focus.state === 'ok' && typeof focus.token === 'string' && FOCUS_TOKEN_RE.test( focus.token );
	}

	/* Keyphrase edits that are kept but cannot be saved now (the part stopped being writable after they were made). */
	function focusStuck( state ) {
		return ! ! state.edits.focus && ! focusWritable( state );
	}

	/* The parts whose sidebar edits are kept but are not sent, because the classic box of their group holds edits of the person (see classicLocked): "meta" (the SEO fields, the social fields, the page
	 * schema choices and the robots directives, which are one document) and "schema" (the entries and the template choice). */
	function classicStuck( state ) {
		var out = [];

		if ( classicLocked( 'meta' ) && dirtyFields( state ).length > 0 ) {
			out.push( 'meta' );
		}
		if ( classicLocked( 'schema' ) && schemaCount( state ) > 0 ) {
			out.push( 'schema' );
		}

		return out;
	}

	function focusValue( state ) {
		return state.edits.focus ? state.edits.focus : remoteFocus( state );
	}

	function focusDirty( state ) {
		return ! ! state.edits.focus && ! same( state.edits.focus, remoteFocus( state ) );
	}

	function setFocus( draft ) {
		var s = S();
		patch( { edits: Object.assign( {}, s.edits, { focus: same( draft, remoteFocus( s ) ) ? null : draft } ), last : null, refused : null } );
	}

	function foldPhrase( text ) {
		return String( text ).toLocaleLowerCase( 'tr' );
	}

	function phraseProblem( text, others ) {
		var phrase = String( text ).replace( /\s+/g, ' ' ).trim();
		var limits = LIM.keyphrase || { words: 8, chars: 100, extra: 4 };

		if ( phrase === '' ) {
			return __( 'Write a keyphrase.', 'magnero-seo' );
		}
		if ( len( phrase ) > limits.chars ) {
			return sprintf( __( 'At most %d characters.', 'magnero-seo' ), limits.chars );
		}
		if ( phrase.split( ' ' ).length > limits.words ) {
			return sprintf( __( 'At most %d words.', 'magnero-seo' ), limits.words );
		}
		if ( others.some(
			function ( other ) {
				return foldPhrase( other ) === foldPhrase( phrase );
			}
		) ) {
			return __( 'This keyphrase is already added.', 'magnero-seo' );
		}
		if ( others.length >= limits.extra + 1 ) {
			return sprintf( __( 'One focus keyphrase and at most %d additional ones.', 'magnero-seo' ), limits.extra );
		}
		return '';
	}

	/* ======================================================================================================
	 * Schema entries: the person's edits are the entries that were touched, the ones removed and the ones
	 * added; the rest of the stored document is never sent, so entries another writer changed stay theirs.
	 * ====================================================================================================== */

	function typeSpec( type ) {
		var types = ( cfg.schema && cfg.schema.types ) || [];
		for ( var i = 0, typeCount = types.length; i < typeCount; i++ ) {
			if ( types[ i ].type === type ) {
				return types[ i ];
			}
		}
		return null;
	}

	function emptyValue( spec ) {
		if ( spec.kind === 'list' ) {
			return spec.item && spec.item.kind === 'object' ? [ emptyObject( spec.item.fields || [] ) ] : [];
		}
		if ( spec.kind === 'object' ) {
			return emptyObject( spec.fields || [] );
		}
		return spec.kind === 'bool' ? false : '';
	}

	function emptyObject( specs ) {
		var out = {};
		specs.forEach(
			function ( spec ) {
				out[ spec.name ] = emptyValue( spec );
			}
		);
		return out;
	}

	/* The same reading of a form as FormInput on the server: an empty text is absent, a flag is kept only when true, a blank row of a list is left out. */
	function cleanValue( spec, value ) {
		if ( spec.kind === 'list' ) {
			var items = Array.isArray( value ) ? value : ( typeof value === 'string' ? value.split( /\r?\n/ ) : [] );
			var out   = [];
			items.forEach(
				function ( item ) {
					if ( spec.item && spec.item.kind === 'object' ) {
							var row = cleanFields( spec.item.fields || [], item );
						if ( Object.keys( row ).length ) {
							out.push( row );
						}
					} else if ( typeof item === 'string' ? item.trim() !== '' : item !== null && item !== undefined ) {
						out.push( typeof item === 'string' ? item.trim() : item );
					}
				}
			);
			return out.length ? out : null;
		}
		if ( spec.kind === 'object' ) {
			var sub = cleanFields( spec.fields || [], value );
			return Object.keys( sub ).length ? sub : null;
		}
		if ( spec.kind === 'bool' ) {
			return value === true ? true : null;
		}
		if ( typeof value === 'string' ) {
			return value.trim() === '' ? null : value.trim();
		}
		return value === undefined || value === null ? null : value;
	}

	function cleanFields( specs, values ) {
		var out    = {};
		var source = values && typeof values === 'object' && ! Array.isArray( values ) ? values : {};
		specs.forEach(
			function ( spec ) {
				if ( has( source, spec.name ) ) {
						var value = cleanValue( spec, source[ spec.name ] );
					if ( value !== null ) {
						out[ spec.name ] = value;
					}
				}
			}
		);
		return out;
	}

	function cleanEntry( entry ) {
		var spec = typeSpec( entry.type );
		return { type: entry.type, enabled: ! ! entry.enabled, visibility: entry.visibility || '', fields: spec ? cleanFields( spec.fields || [], entry.fields ) : {} };
	}

	function entryKey( entry ) {
		return JSON.stringify( cleanEntry( entry ) );
	}

	function schemaRows( state ) {
		var part  = partOf( state, 'schema' );
		var base  = part && part.state === 'ok' ? part.entries : [];
		var edits = state.edits.schema;
		var rows  = base.map(
			function ( entry ) {
				var draft = has( edits.touched, entry.id ) ? edits.touched[ entry.id ] : null;
				return { key: entry.id, id: entry.id, entry: draft || entry, base: entry, status: edits.removed.indexOf( entry.id ) >= 0 ? 'removed' : ( draft ? 'edited' : 'saved' ) };
			}
		);

		edits.added.forEach(
			function ( entry ) {
				rows.push( { key: entry.cid, id: '', entry: entry, base: null, status: 'new' } );
			}
		);

		return rows;
	}

	function updateEntry( key, change ) {
		var s     = S();
		var edits = clone( s.edits.schema );
		var base  = null;
		var found = false;
		var index;
		var addedCount = edits.added.length;

		for ( index = 0; index < addedCount; index++ ) {
			if ( edits.added[ index ].cid === key ) {
				change( edits.added[ index ] );
				found = true;
			}
		}

		if ( ! found ) {
			schemaRows( s ).forEach(
				function ( row ) {
					if ( row.key === key && row.base ) {
							base = row.base;
					}
				}
			);

			if ( ! base ) {
				return;
			}

			var draft = has( edits.touched, key ) ? edits.touched[ key ] : clone( base );
			change( draft );

			if ( entryKey( draft ) === entryKey( base ) && same( draft.enabled, base.enabled ) ) {
				delete edits.touched[ key ];
			} else {
				edits.touched[ key ] = draft;
			}
		}

		patch( { edits: Object.assign( {}, s.edits, { schema: edits } ), last: null, refused: null } );
	}

	function addEntry( type ) {
		var s    = S();
		var spec = typeSpec( type );

		if ( ! spec ) {
			return null;
		}

		var edits  = clone( s.edits.schema );
		edits.seq += 1;

		var entry = { cid: 'new' + edits.seq, type: type, enabled: true, visibility: spec.visibility_default || 'none', fields: emptyObject( spec.fields || [] ) };
		edits.added.push( entry );
		patch( { edits: Object.assign( {}, s.edits, { schema: edits } ), last: null, refused: null } );

		return entry.cid;
	}

	function removeEntry( key, undo ) {
		var s     = S();
		var edits = clone( s.edits.schema );
		var added = edits.added.map(
			function ( entry ) {
				return entry.cid;
			}
		).indexOf( key );

		if ( added >= 0 ) {
			edits.added.splice( added, 1 );
		} else if ( undo ) {
			edits.removed = edits.removed.filter(
				function ( id ) {
					return id !== key;
				}
			);
		} else if ( edits.removed.indexOf( key ) < 0 ) {
			edits.removed.push( key );
		}

		patch( { edits: Object.assign( {}, s.edits, { schema: edits } ), last: null, refused: null } );
	}

	function setTemplates( choice ) {
		var s           = S();
		var edits       = clone( s.edits.schema );
		var part        = partOf( s, 'schema' );
		edits.templates = part && part.templates === choice ? null : choice;
		patch( { edits: Object.assign( {}, s.edits, { schema: edits } ), last: null, refused: null } );
	}

	function schemaCount( state ) {
		var edits = state.edits.schema;
		var part  = partOf( state, 'schema' );
		var count = edits.removed.length + edits.added.length;

		Object.keys( edits.touched ).forEach(
			function ( id ) {
				if ( edits.removed.indexOf( id ) < 0 ) {
						count += 1;
				}
			}
		);

		return count + ( edits.templates !== null && part && edits.templates !== part.templates ? 1 : 0 );
	}

	/* The labels of the plain text fields of an entry that hold markup ("<" followed by a letter, "!", "/" or "?"), which the server refuses as structured data: said before saving, by the same rule. */
	var MARKUP_RE = /<[A-Za-z!\/?]/;

	function markupOf( entry ) {
		var spec  = typeSpec( entry.type );
		var found = [];

		if ( ! spec ) {
			return found;
		}

		var values = cleanFields( spec.fields || [], entry.fields );

		( spec.fields || [] ).forEach(
			function ( field ) {
				markupIn( field, values ? values[ field.name ] : undefined, field.label, found );
			}
		);

		return found;
	}

	function markupIn( field, value, where, found ) {
		if ( value === undefined || value === null ) {
			return;
		}

		if ( ( field.kind === 'text' || field.kind === 'longtext' ) && typeof value === 'string' && MARKUP_RE.test( value ) ) {
			found.push( where );
			return;
		}

		if ( field.kind === 'object' ) {
			( field.fields || [] ).forEach(
				function ( sub ) {
					markupIn( sub, value[ sub.name ], where + ' > ' + sub.label, found );
				}
			);
			return;
		}

		if ( field.kind === 'list' && Array.isArray( value ) && field.item ) {
			value.forEach(
				function ( item, index ) {
					markupIn( field.item, item, where + ' ' + ( index + 1 ), found );
				}
			);
		}
	}

	/* The label of the field a path of the server names ("questions.0.answer", the part after the entry), from the fields of the type: "Questions 1 > Answer". Empty when the path names no field. */
	function pathLabel( spec, path ) {
		var parts  = String( path ).replace( /^fields\./, '' ).split( '.' );
		var fields = spec ? spec.fields || [] : [];
		var field  = null;
		var words  = [];

		if ( ! spec || ! /^fields\./.test( String( path ) ) ) {
			return '';
		}

		var partCount = parts.length;

		for ( var i = 0; i < partCount; i++ ) {
			var part       = parts[ i ];
			var fieldCount = fields.length;

			if ( /^\d+$/.test( part ) && field && field.kind === 'list' ) {
				words[ words.length - 1 ] += ' ' + ( Number( part ) + 1 );

				fields = field.item && field.item.kind === 'object' ? field.item.fields || [] : [];
				continue;
			}

			field = null;

			for ( var j = 0; j < fieldCount; j++ ) {
				if ( fields[ j ].name === part ) {
					field = fields[ j ];
				}
			}

			if ( ! field ) {
				return '';
			}

			words.push( field.label );
			fields = field.kind === 'object' ? field.fields || [] : fields;
		}

		return words.join( ' > ' );
	}

	/* Which fields of an entry are still missing for the local minimum of its type: a note about a draft, never an error. */
	function missingOf( entry ) {
		var spec    = typeSpec( entry.type );
		var missing = [];

		if ( ! spec ) {
			return missing;
		}

		var values = cleanFields( spec.fields || [], entry.fields );

		( spec.fields || [] ).forEach(
			function ( field ) {
				missingIn( field, values, '', missing );
			}
		);

		( spec.any_of || [] ).forEach(
			function ( group ) {
				var names = String( group ).split( ' or ' );
				if ( ! names.some(
					function ( name ) {
						return has( values, name );
					}
				) ) {
						missing.push( names.join( ' / ' ) );
				}
			}
		);

		return missing;
	}

	function missingIn( field, values, path, missing ) {
		var where = path === '' ? field.label : path + ' > ' + field.label;
		var value = values[ field.name ];
		var given = value !== undefined && value !== null;

		if ( field.kind === 'object' ) {
			if ( ! given ) {
				if ( field.required ) {
					missing.push( where );
				}
				return;
			}
			( field.fields || [] ).forEach(
				function ( sub ) {
					missingIn( sub, value, where, missing );
				}
			);
			return;
		}

		if ( field.kind === 'list' ) {
			if ( ! given && field.required ) {
				missing.push( where );
			}
			if ( given && field.item && field.item.kind === 'object' ) {
				value.forEach(
					function ( item ) {
						( field.item.fields || [] ).forEach(
							function ( sub ) {
								missingIn( sub, item, where, missing );
							}
						);
					}
				);
			}
			return;
		}

		if ( ! given && field.required ) {
			missing.push( where );
		}
	}

	/* ======================================================================================================
	 * Counting, the request and the save
	 * ====================================================================================================== */

	function dirtyCounts( state ) {
		var meta   = dirtyFields( state ).length;
		var schema = schemaCount( state );
		var focus  = focusDirty( state ) ? 1 : 0;

		return { meta: meta, schema: schema, focus: focus, total: meta + schema + focus };
	}

	function clientProblems( state ) {
		var problems = {};

		dirtyFields( state ).forEach(
			function ( field ) {
				var text = fieldProblem( field, fieldValue( state, field ), variablesOf( state ) );
				if ( text !== '' ) {
						problems[ 'meta.fields.' + field ] = text;
				}
			}
		);

		if ( focusDirty( state ) ) {
			var focus   = focusValue( state );
			var phrases = [ focus.primary ].concat( focus.extra ).filter(
				function ( phrase ) {
					return String( phrase ).trim() !== '';
				}
			);
			phrases.forEach(
				function ( phrase, index ) {
					var text = phraseProblem( phrase, phrases.slice( 0, index ) );
					if ( text !== '' ) {
							problems[ 'focus.phrase.' + index ] = text;
					}
				}
			);
		}

		var rows = schemaRows( state ).filter(
			function ( row ) {
				return row.status !== 'removed';
			}
		);
		if ( rows.length > ( ( cfg.schema && cfg.schema.maxEntries ) || 16 ) ) {
			problems[ 'schema.changes' ] = sprintf( __( 'A post takes at most %d schema entries.', 'magnero-seo' ), ( cfg.schema && cfg.schema.maxEntries ) || 16 );
		}

		if ( rows.some(
			function ( row ) {
				return row.entry && row.entry.enabled && markupOf( row.entry ).length > 0;
			}
		) ) {
			problems[ 'schema.markup' ] = __( 'Structured data takes plain text only: remove the HTML tags from the marked fields of the schema entries.', 'magnero-seo' );
		}

		return problems;
	}

	function buildRequest( state ) {
		var body   = {};
		var order  = [];
		var meta   = partOf( state, 'meta' );
		var schema = partOf( state, 'schema' );
		var fields = {};

		dirtyFields( state ).forEach(
			function ( field ) {
				fields[ field ] = toWire( field, fieldValue( state, field ) );
			}
		);

		// A part whose classic box holds edits of the person is never sent: the sidebar edits of it are kept, but they are not posted over what the classic box is going to save (see classicLocked).
		if ( Object.keys( fields ).length && meta && meta.state === 'ok' && ! classicLocked( 'meta' ) ) {
			body.meta = { token: meta.token, fields: fields };
		}

		var changes = {};
		var edits   = state.edits.schema;

		if ( schema && schema.state === 'ok' && ! classicLocked( 'schema' ) ) {
			var base = {};
			schema.entries.forEach(
				function ( entry ) {
					base[ entry.id ] = entry;
				}
			);

			var remove = edits.removed.filter(
				function ( id ) {
					return has( base, id );
				}
			);
			var upsert = [];

			Object.keys( edits.touched ).forEach(
				function ( id ) {
					if ( remove.indexOf( id ) < 0 && has( base, id ) ) {
							var draft = edits.touched[ id ];
							var clean = cleanEntry( draft );
							upsert.push( { id: id, type: clean.type, enabled: clean.enabled, visibility: clean.visibility, fields: clean.fields } );
							order.push( id );
					}
				}
			);

			edits.added.forEach(
				function ( entry ) {
					var cleanNew = cleanEntry( entry );
					upsert.push( { type: cleanNew.type, enabled: cleanNew.enabled, visibility: cleanNew.visibility, fields: cleanNew.fields } );
					order.push( entry.cid );
				}
			);

			if ( remove.length ) {
				changes.remove = remove;
			}
			if ( upsert.length ) {
				changes.upsert = upsert;
			}
			if ( edits.templates !== null && edits.templates !== schema.templates ) {
				changes.templates = edits.templates;
			}
			if ( Object.keys( changes ).length ) {
				body.schema = { revision: schema.revision, changes: changes };
			}
		}

		var focus = focusRequest( state );

		if ( focus ) {
			body.focus = focus;
		}

		return { body: body, order: order, empty: Object.keys( body ).length === 0 };
	}

	/* The focus part of a save request, or null when there is nothing to send. This is the ONE place that knows the wire shape of the keyphrases part: the token of the stored document that the edits
	 * were made on (opaque; the server proves it against the stored row right before it writes, and a document that changed, was removed or was recreated since is a conflict), next to the wanted
	 * values. The older proof, the keyphrases that were read ("base"), is still accepted by the server but is not used by this sidebar. Nothing is sent while the part is not writable (see
	 * focusWritable): the edits are kept, and never sent over a document that is damaged, newer, or could not be read. */
	function focusRequest( state ) {
		if ( ! focusDirty( state ) || ! focusWritable( state ) ) {
			return null;
		}

		var draft = focusValue( state );

		return {
			token: partOf( state, 'focus' ).token,
			primary: String( draft.primary ).trim() === '' ? null : String( draft.primary ).trim(),
			extra: draft.extra.map(
				function ( phrase ) {
					return String( phrase ).trim();
				}
			).filter(
				function ( phrase ) {
					return phrase !== '';
				}
			),
		cornerstone: ! ! draft.cornerstone
		};
	}

	function settles( outcome ) {
		return outcome === 'saved' || outcome === 'unchanged';
	}

	var PART_NAME = {
		meta: function () {
			return __( 'SEO fields', 'magnero-seo' );
		},
		schema: function () {
			return __( 'Schema', 'magnero-seo' );
		},
		focus: function () {
			return __( 'Keyphrases', 'magnero-seo' );
		}
	};

	function outcomeText( part, outcome, answer ) {
		var name = PART_NAME[ part ]();

		switch ( outcome ) {
			case 'saved':
				if ( part === 'focus' && answer && answer.analysis && answer.analysis.status === 'queued' ) {
					return sprintf( __( '%s saved. A new analysis was asked for and runs in the background.', 'magnero-seo' ), name );
				}
				if ( part === 'focus' && answer && answer.analysis && answer.analysis.status === 'deferred' ) {
					return sprintf( __( '%s saved. A background analysis could not be asked for.', 'magnero-seo' ), name );
				}
				if ( part === 'focus' && answer && answer.analysis && answer.analysis.status === 'skipped' ) {
					return sprintf( __( '%s saved. The post is not analysed yet, so no analysis was asked for.', 'magnero-seo' ), name );
				}
				return sprintf( __( '%s saved.', 'magnero-seo' ), name );
			case 'unchanged':
				return sprintf( __( '%s: nothing differed from what is stored.', 'magnero-seo' ), name );
			case 'conflict':
				return sprintf( __( '%s: changed elsewhere after you opened it, so nothing was written. Your edits are kept.', 'magnero-seo' ), name );
			case 'invalid':
				return sprintf( __( '%s: not saved, some values are not valid. Your edits are kept.', 'magnero-seo' ), name );
			case 'forbidden':
				return sprintf( __( '%s: you are not allowed to change this. Your edits are kept.', 'magnero-seo' ), name );
			case 'blocked':
				return sprintf( __( '%s: the stored data is of a newer version or damaged and is never replaced. Your edits are kept.', 'magnero-seo' ), name );
			case 'over_capacity':
				return sprintf( __( '%s: the change would exceed the limits of a post. Nothing was cut and nothing was saved.', 'magnero-seo' ), name );
			case 'not_found':
				return sprintf( __( '%s: the post or the entry was not found. Your edits are kept.', 'magnero-seo' ), name );
			case 'unavailable':
				return sprintf( __( '%s: the database did not answer, so nothing was written. Try again.', 'magnero-seo' ), name );
			default:
				return sprintf( __( '%s: the write did not complete. It may or may not have changed; reload to see what is stored. Your edits are kept.', 'magnero-seo' ), name );
		}
	}

	function save() {
		var s = S();

		if ( s.saving || ! s.remote ) {
			return Promise.resolve();
		}

		var built = buildRequest( s );

		if ( built.empty ) {
			// The only unsaved edits are in parts that cannot be written now (keyphrases of a document that cannot be written, or a part whose classic box holds edits): say so instead of doing nothing.
			if ( focusStuck( s ) || classicStuck( s ).length ) {
				patch( { last: { error: __( 'The only unsaved edits are in parts that cannot be saved from this sidebar now (see the notes below). They are kept.', 'magnero-seo' ) }, refused: null } );
				speak( __( 'Nothing was saved. Your edits are kept.', 'magnero-seo' ) );
			}

			return Promise.resolve();
		}

		if ( Object.keys( clientProblems( s ) ).length ) {
			patch( { last: { problems: true }, refused: null } );
			speak( __( 'Some fields need fixing before they can be saved.', 'magnero-seo' ) );
			return Promise.resolve();
		}

		patch( { saving: true, last: null, refused: null, sent: { order: built.order, parts: Object.keys( built.body ) } } );

		// Two handlers, not then().catch(): what goes wrong while the ANSWER is taken in must not be read as a refusal of the request. The server answered then, and what it wrote is not known here.
		return apiFetch( { path: cfg.route, method: 'POST', data: built.body } ).then(
			function ( response ) {
				var lines;

				try {
						lines = takeIn( response );
				} catch ( failure ) {
					unsure( 'answer' );
					return;
				}

				speak( lines.join( ' ' ) );
			},
			function ( error ) {
				if ( ! refusedByServer( error ) ) {
					unsure( 'request' );
					return;
				}

				var data = error && error.data ? error.data : {};

				if ( error && error.code === 'magneroseo_editor_refused' && data.parts ) {
					patch( { saving: false, refused: { message: errorText( error ), parts: data.parts, issues: [] } } );
				} else if ( error && error.code === 'magneroseo_editor_invalid_request' ) {
					patch( { saving: false, refused: { message: errorText( error ), parts: {}, issues: data.issues || [] } } );
				} else {
					patch( { saving: false, last: { error: errorText( error ) } } );
				}

				speak( __( 'Nothing was saved. Your edits are kept.', 'magnero-seo' ) );
			}
		);
	}

	/* Whether a request that failed was REFUSED by the server: it answered with an error of its own whose status is from 400 to 499 (not allowed, not valid, a part refused, too large), and the route
	 * answers an error like that only for a request it wrote nothing of ("Nothing was saved"). Everything else that failed is a request whose result is NOT known, because the server may have written
	 * before it failed or before the answer got here: the connection (fetch_error), a server error (5xx), an answer that is not what the route answers (invalid_json) or an error without a status. */
	function refusedByServer( error ) {
		var status = error && error.data && typeof error.data.status === 'number' ? error.data.status : 0;

		return ! ! error && typeof error.code === 'string' && status >= 400 && status < 500;
	}

	/* A save whose result is not known: it is never said that nothing was saved. The edits stay what they were (nothing is cleared, and the basis they were made on is kept by the fresh read below, see
	 * mergeRead), the person is told that it is not known whether the save was written, and the stored state is read again, so that the next save is made against what is stored: a change that was
	 * written shows as a part that "changed elsewhere" and is never written over, and one that was not written is saved as it always is. */
	function unsure( cause ) {
		patch( { saving: false, last: { unsure: cause }, refused: null } );
		speak( __( 'It is not known whether the save was written. Your edits are kept, and the stored state is being read again.', 'magnero-seo' ) );
		load();
	}

	/* Takes the answer of a save in: settles the edits of the parts that were saved or had nothing to change, holds what the server answered and says what happened to each part. It returns the
	 * sentences to say; an error it throws is for the caller to treat as an answer that could not be taken in (unsure()). */
	function takeIn( response ) {
		var current  = S();
		var outcomes = response && response.outcomes ? response.outcomes : {};
		var edits    = Object.assign( {}, current.edits );
		var lines    = [];

		// An answer that is not in the form of the route is not data: nothing is settled by it, and the caller treats the save as one whose result is not known.
		if ( ! answerShaped( response, current.sent && current.sent.parts ? current.sent.parts : [] ) ) {
			throw new Error( 'The answer of the save is not in the form of the route.' );
		}

		if ( outcomes.meta && settles( outcomes.meta.outcome ) ) {
			edits.meta = {};
		}
		if ( outcomes.schema && settles( outcomes.schema.outcome ) ) {
			edits.schema = emptySchemaEdits();
		}
		if ( outcomes.focus && settles( outcomes.focus.outcome ) ) {
			edits.focus = null;
		}

		Object.keys( outcomes ).forEach(
			function ( part ) {
				if ( PART_NAME[ part ] ) {
						lines.push( outcomeText( part, outcomes[ part ].outcome, outcomes[ part ] ) );
				}
			}
		);

		var conflicts = openConflicts( current, edits, outcomes );
		var merged    = mergeRead( Object.assign( {}, current, { edits: edits, conflicts: conflicts } ), response.state );
		var next      = { saving: false, edits: edits, last: { outcomes: outcomes }, refused: null, held: merged.held, conflicts: merged.conflicts, remote: merged.remote };

		if ( Object.keys( outcomes ).some(
			function ( part ) {
				return PART_NAME[ part ] && outcomes[ part ].outcome === 'saved';
			}
		) ) {
			next.savedAt = Date.now();
		}

		if ( Object.keys( conflicts ).some(
			function ( part ) {
				return ! has( current.conflicts, part );
			}
		) ) {
			lines.push( __( 'Choose in the sidebar what happens to your edits of the part that changed elsewhere.', 'magnero-seo' ) );
		}

		// The answer carries a fresh read, and a part that still holds edits keeps the basis its edits were made on (mergeRead, as for any read): the token or revision of the answer belongs to whatever
		// is stored now, whoever stored it, and taking it over would let the next ordinary save write the edits over it without a word. Only a part that was saved, or had nothing to change, is renewed.
		// A read that started before this save would bring the state from before it, so it is dropped (and the flag of a dropped read is cleared here).
		loadSeq++;
		watchSeq++;
		next.refreshing = false;

		// Keyphrases that were saved and asked for a background analysis: the stored result is expected to change, so it is watched (within the limits of the watch).
		if ( outcomes.focus && outcomes.focus.outcome === 'saved' && outcomes.focus.analysis && outcomes.focus.analysis.status === 'queued' ) {
			next.watch = beginWatch( response.state.parts.analysis );
		}

		patch( next );

		return lines;
	}

	function discard( part ) {
		var s     = S();
		var edits = Object.assign( {}, s.edits );

		if ( ! part || part === 'meta' ) {
			edits.meta = {};
		}
		if ( ! part || part === 'schema' ) {
			edits.schema = emptySchemaEdits();
		}
		if ( ! part || part === 'focus' ) {
			edits.focus = null;
		}

		// A part that was held on the basis of its edits (see mergeRead), or that was in conflict, shows that old basis until it is read again: with its edits gone it is read now.
		var again = ! part ? s.held.length > 0 || Object.keys( s.conflicts ).length > 0 : s.held.indexOf( part ) >= 0 || has( s.conflicts, part );

		patch(
			{ edits: edits, last: null, refused: null, held: part ? s.held.filter(
				function ( name ) {
					return name !== part;
				}
			) : [] }
		);

		if ( again ) {
			load();
		}
	}

	/* ======================================================================================================
	 * A part that changed elsewhere (a conflict). The edits of a part are made on a basis: the token of the stored SEO document, the revision of the schema document, the token of the keyphrases.
	 * A save of a part whose stored document is no longer that basis ends as a conflict and writes nothing, and the answer carries what is stored now. That answer is NOT taken as the new basis of
	 * the edits: its token belongs to what somebody else saved, and the next ordinary save would write the edits over it without a word. The part keeps its old basis (so a second save is a
	 * conflict again, never a write), the stored version is kept next to it, and only the person moves the basis, with one of two clearly worded choices:
	 *  - keep: the stored version becomes the basis and the edits stay on top of it, unsaved (the choice writes nothing; the next save replaces the stored values of the fields that still differ);
	 *  - stored: the stored version replaces the edits, and a copy of the edits stays in the sidebar (state.parked) until the person dismisses it.
	 * A conflict only protects edits: a part that has none left (taken back, discarded) is over, and the stored version is taken.
	 * ====================================================================================================== */

	/* Whether a part of a save holds edits of the person right now. */
	function partEdited( state, part ) {
		if ( part === 'meta' ) {
			return dirtyFields( state ).length > 0;
		}

		return part === 'schema' ? schemaCount( state ) > 0 : focusDirty( state );
	}

	/* The parts of a read that a part of a save is made on, as an answer carries them ({ meta, robots } for the SEO document). */
	function serverParts( parts, part ) {
		var out = {};

		BASIS_PARTS[ part ].forEach(
			function ( name ) {
				if ( parts && has( parts, name ) ) {
					out[ name ] = parts[ name ];
				}
			}
		);

		return out;
	}

	/* A read with some of its parts replaced. */
	function withParts( remote, replaced ) {
		if ( ! remote ) {
			return remote;
		}

		return Object.assign( {}, remote, { parts: Object.assign( {}, remote.parts, replaced ) } );
	}

	/* Whether the stored version of a conflict can be chosen: the answer carried the part itself and could read it, so a later save has a token (or a revision) to be made on. */
	function storedReadable( record, part ) {
		return ! ! record.server && has( record.server, part ) && record.server[ part ].state === 'ok';
	}

	function conflictParts( state ) {
		return SAVE_PARTS.filter(
			function ( part ) {
				return has( state.conflicts, part );
			}
		);
	}

	/* The last step of the reducer: a conflict that has no edits left to protect is over, and the stored version it was waiting for is what is held. */
	function settleConflicts( state ) {
		var over = Object.keys( state.conflicts || {} ).filter(
			function ( part ) {
				return ! partEdited( state, part );
			}
		);

		if ( ! over.length ) {
			return state;
		}

		var conflicts = Object.assign( {}, state.conflicts );
		var remote    = state.remote;

		over.forEach(
			function ( part ) {
				remote = withParts( remote, conflicts[ part ].server );
				delete conflicts[ part ];
			}
		);

		return Object.assign( {}, state, { remote: remote, conflicts: conflicts } );
	}

	/* The conflicts that are open after a save: a part whose write ended as a conflict, or that was in conflict already and did not settle, while it still holds edits. The stored version they wait for
	 * is filled in from the fresh read that the answer carries (mergeRead). */
	function openConflicts( current, edits, outcomes ) {
		var after = Object.assign( {}, current, { edits: edits } );
		var open  = {};

		SAVE_PARTS.forEach(
			function ( part ) {
				var outcome = outcomes[ part ] ? outcomes[ part ].outcome : '';
				var known   = has( current.conflicts, part ) ? current.conflicts[ part ] : null;
				var at      = known ? known.at : Date.now();
				var server  = known ? known.server : {};

				if ( settles( outcome ) || ! partEdited( after, part ) || ( outcome !== 'conflict' && ! known ) ) {
					return;
				}

				open[ part ] = { at: at, server: server };
			}
		);

		return open;
	}

	/* Whether the answer of a save is what the route answers: an outcome word for every part that was requested, and a fresh read of the state (of the version this script knows). Anything else is not
	 * taken in as an answer. */
	function answerShaped( response, requested ) {
		var outcomes = response && typeof response === 'object' ? response.outcomes : null;
		var state    = response && typeof response === 'object' ? response.state : null;

		if ( ! outcomes || typeof outcomes !== 'object' || ! state || state.version !== cfg.version || ! state.parts ) {
			return false;
		}

		return requested.every(
			function ( part ) {
				return ! ! outcomes[ part ] && typeof outcomes[ part ].outcome === 'string';
			}
		);
	}

	/* The schema edits that are still a difference from the entries held now. An edited entry that is the same as the stored one is no edit. An entry that was edited and that is not stored any more (somebody
	 * removed it) is never dropped: the edit becomes a new entry of the person's own, with all its fields, and the comparison said so before the choice. A removal of an entry that is gone already is done. */
	function pruneSchema( state ) {
		var edits = clone( state.edits.schema );
		var part  = partOf( state, 'schema' );
		var base  = {};

		( part && part.state === 'ok' ? part.entries : [] ).forEach(
			function ( entry ) {
				base[ entry.id ] = entry;
			}
		);

		Object.keys( edits.touched ).forEach(
			function ( id ) {
				var draft = edits.touched[ id ];

				if ( has( base, id ) && ! ( entryKey( draft ) === entryKey( base[ id ] ) && same( draft.enabled, base[ id ].enabled ) ) ) {
					return;
				}

				if ( ! has( base, id ) && edits.removed.indexOf( id ) < 0 ) {
					edits.seq += 1;
					edits.added.push( { cid: 'new' + edits.seq, type: draft.type, enabled: draft.enabled, visibility: draft.visibility, fields: draft.fields } );
				}

				delete edits.touched[ id ];
			}
		);

		edits.removed = edits.removed.filter(
			function ( id ) {
				return has( base, id );
			}
		);

		return edits;
	}

	/* The edits of one part that are still a difference from what the state holds as its basis. */
	function pruneEdits( state, part ) {
		var edits = Object.assign( {}, state.edits );

		if ( part === 'meta' ) {
			edits.meta = {};
			dirtyFields( state ).forEach(
				function ( field ) {
					edits.meta[ field ] = state.edits.meta[ field ];
				}
			);
		} else if ( part === 'schema' ) {
			edits.schema = pruneSchema( state );
		} else if ( ! focusDirty( state ) ) {
			edits.focus = null;
		}

		return edits;
	}

	function withoutEdits( edits, part ) {
		var out = Object.assign( {}, edits );

		if ( part === 'meta' ) {
			out.meta = {};
		} else if ( part === 'schema' ) {
			out.schema = emptySchemaEdits();
		} else {
			out.focus = null;
		}

		return out;
	}

	/* The outcome line of a part that was decided is gone; the lines of the other parts of that save stay. */
	function withoutOutcome( last, part ) {
		if ( ! last || ! last.outcomes ) {
			return last;
		}

		var outcomes = Object.assign( {}, last.outcomes );

		delete outcomes[ part ];

		if ( ! Object.keys( outcomes ).length ) {
			return null;
		}

		return Object.assign( {}, last, { outcomes: outcomes } );
	}

	function fieldLabels() {
		return {
			title: __( 'SEO title', 'magnero-seo' ),
			description: __( 'Meta description', 'magnero-seo' ),
			canonical: __( 'Canonical URL', 'magnero-seo' ),
			noindex: __( 'Visibility in search results', 'magnero-seo' ),
			nofollow: __( 'Following links', 'magnero-seo' ),
			robots_nosnippet: 'nosnippet',
			robots_noimageindex: 'noimageindex',
			robots_notranslate: 'notranslate',
			robots_noarchive: 'noarchive',
			robots_max_snippet: 'max-snippet',
			robots_max_video_preview: 'max-video-preview',
			robots_max_image_preview: 'max-image-preview',
			robots_unavailable_after: 'unavailable_after',
			schema_page: __( 'Page type', 'magnero-seo' ),
			schema_article: __( 'Article type', 'magnero-seo' ),
			schema_breadcrumb: __( 'Breadcrumb trail (BreadcrumbList)', 'magnero-seo' ),
			og_title: __( 'Open Graph title', 'magnero-seo' ),
			og_description: __( 'Open Graph description', 'magnero-seo' ),
			og_image: __( 'Open Graph image address', 'magnero-seo' ),
			twitter_title: __( 'Twitter title', 'magnero-seo' ),
			twitter_description: __( 'Twitter description', 'magnero-seo' ),
			twitter_image: __( 'Twitter image address', 'magnero-seo' )
		};
	}

	/* A value as the person reads it in a comparison (the whole value: nothing is cut, so that a difference is never hidden). */
	function valueText( value, empty ) {
		if ( value === true ) {
			return __( 'Yes', 'magnero-seo' );
		}
		if ( value === false ) {
			return __( 'No', 'magnero-seo' );
		}

		return isBlank( value ) ? ( empty || __( '(empty)', 'magnero-seo' ) ) : String( value );
	}

	function listText( list ) {
		return list.length ? list.join( ', ' ) : __( '(empty)', 'magnero-seo' );
	}

	function templateWord( choice ) {
		return choice === 'off' ? __( 'Ignore every template on this post', 'magnero-seo' ) : __( 'Use the schema templates that apply to this post', 'magnero-seo' );
	}

	function entryWord( status ) {
		if ( status === 'removed' ) {
			return __( 'You removed this entry', 'magnero-seo' );
		}

		return status === 'new' ? __( 'You added this entry', 'magnero-seo' ) : __( 'You changed this entry', 'magnero-seo' );
	}

	/* The fields of a type that hold a value, as readable lines ("Label: value"): a field inside a group, and an item of a list, with the path to it. Nothing is cut. */
	function fieldLines( specs, values, path, out ) {
		specs.forEach(
			function ( spec ) {
				if ( ! has( values, spec.name ) ) {
					return;
				}

				var where = path === '' ? spec.label : path + ' > ' + spec.label;
				var value = values[ spec.name ];

				if ( spec.kind === 'object' ) {
					fieldLines( spec.fields || [], value, where, out );
				} else if ( spec.kind === 'list' && spec.item && spec.item.kind === 'object' ) {
					value.forEach(
						function ( item, index ) {
							fieldLines( spec.item.fields || [], item, where + ' ' + ( index + 1 ), out );
						}
					);
				} else {
					out.push( where + ': ' + ( Array.isArray( value ) ? value.join( ', ' ) : valueText( value ) ) );
				}
			}
		);

		return out;
	}

	/* The content of an entry as readable lines: its two choices, then every field of its type that holds a value. */
	function entryLines( entry ) {
		var spec  = typeSpec( entry.type );
		var lines = [ __( 'Write this entry as structured data', 'magnero-seo' ) + ': ' + valueText( ! ! entry.enabled ), __( 'Visible on the page', 'magnero-seo' ) + ': ' + visibilityLabel( entry.visibility || ( spec && spec.visibility_default ) || 'none' ) ];

		return spec ? fieldLines( spec.fields || [], cleanFields( spec.fields || [], entry.fields ), '', lines ) : lines;
	}

	/* The rows of a comparison: what the person edited ("mine") next to what is stored now ("stored": an empty text when the row has no stored side, null when the stored version cannot be read). A row
	 * may carry the content of either side as lines (an entry of the schema part) and, for an entry of the person, the complete draft ("draft"). */
	function metaRows( state, record ) {
		var labels = fieldLabels();

		return dirtyFields( state ).map(
			function ( field ) {
				var source = field.indexOf( 'robots_' ) === 0 ? record.server.robots : record.server.meta;
				var empty  = TRI_FIELDS.indexOf( field ) >= 0 ? __( 'Default (the site decides)', 'magnero-seo' ) : '';
				var label  = has( labels, field ) ? labels[ field ] : field;
				var mine   = valueText( fieldValue( state, field ), empty );
				var stored = null;

				if ( source && source.state === 'ok' && source.fields ) {
					stored = valueText( has( source.fields, field ) ? source.fields[ field ] : null, empty );
				}

				return { key: field, label: label, mine: mine, stored: stored };
			}
		);
	}

	function schemaConflictRows( state, record ) {
		var theirs = record.server.schema && record.server.schema.state === 'ok' ? record.server.schema : null;
		var found  = {};
		var rows   = [];
		var choice = state.edits.schema.templates;
		var part   = partOf( state, 'schema' );

		( theirs ? theirs.entries : [] ).forEach(
			function ( entry ) {
				found[ entry.id ] = entry;
			}
		);

		schemaRows( state ).filter(
			function ( row ) {
				return row.status !== 'saved';
			}
		).forEach(
			function ( row ) {
				var spec        = typeSpec( row.entry.type );
				var label       = spec ? spec.label : row.entry.type;
				var removed     = row.status === 'removed';
				var mineLines   = removed ? [] : entryLines( row.entry );
				var draft       = removed ? null : cleanEntry( row.entry );
				var stored      = '';
				var storedLines = [];

				if ( row.base && ! theirs ) {
					stored = null;
				} else if ( row.base && ! has( found, row.id ) ) {
					stored = removed ? __( 'It is already removed in the stored version', 'magnero-seo' ) : __( 'It no longer exists in the stored version. Keeping your edits adds your version again as a new entry.', 'magnero-seo' );
				} else if ( row.base ) {
					stored      = entryKey( found[ row.id ] ) === entryKey( row.base ) && same( found[ row.id ].enabled, row.base.enabled ) ? __( 'Not changed in the stored version', 'magnero-seo' ) : __( 'Changed elsewhere as well', 'magnero-seo' );
					storedLines = entryLines( found[ row.id ] );
				}

				rows.push( { key: row.key, label: label, mine: entryWord( row.status ), stored: stored, mineLines: mineLines, storedLines: storedLines, draft: draft } );
			}
		);

		if ( choice !== null && part && choice !== part.templates ) {
			rows.push( { key: 'templates', label: __( 'Templates', 'magnero-seo' ), mine: templateWord( choice ), stored: theirs ? templateWord( theirs.templates ) : null } );
		}

		return rows;
	}

	function focusRows( state, record ) {
		var mine   = focusValue( state );
		var base   = remoteFocus( state );
		var theirs = record.server.focus && record.server.focus.state === 'ok' ? record.server.focus : null;
		var rows   = [];

		if ( ! same( mine.primary, base.primary ) ) {
			rows.push( { key: 'primary', label: __( 'Focus keyphrase', 'magnero-seo' ), mine: valueText( mine.primary ), stored: theirs ? valueText( theirs.primary ) : null } );
		}
		if ( ! same( mine.extra, base.extra ) ) {
			rows.push( { key: 'extra', label: __( 'Additional keyphrases', 'magnero-seo' ), mine: listText( mine.extra ), stored: theirs ? listText( theirs.extra || [] ) : null } );
		}
		if ( ! same( ! ! mine.cornerstone, ! ! base.cornerstone ) ) {
			rows.push( { key: 'cornerstone', label: __( 'Cornerstone page', 'magnero-seo' ), mine: valueText( ! ! mine.cornerstone ), stored: theirs ? valueText( ! ! theirs.cornerstone ) : null } );
		}

		return rows;
	}

	function conflictRows( state, part ) {
		var record = state.conflicts[ part ];

		if ( part === 'meta' ) {
			return metaRows( state, record );
		}

		return part === 'schema' ? schemaConflictRows( state, record ) : focusRows( state, record );
	}

	/* What a copy of the person's edits keeps of a row: the words, the content of an entry as lines, and the whole draft of it, so that nothing the person wrote is left to memory. */
	function copyOf( row ) {
		return { key: row.key, label: row.label, mine: row.mine, lines: row.mineLines || [], draft: row.draft || null };
	}

	/* The person's decision about a part that changed elsewhere (see above). Nothing is written by either choice: "keep" moves the basis under the edits, "stored" moves the stored version in and keeps a copy of the edits. */
	function resolveConflict( part, how ) {
		var s      = S();
		var record = has( s.conflicts, part ) ? s.conflicts[ part ] : null;

		if ( s.saving || ! record || ! storedReadable( record, part ) ) {
			return;
		}

		var conflicts = Object.assign( {}, s.conflicts );
		var remote    = withParts( s.remote, record.server );
		var parked    = s.parked.slice();
		var edits;

		delete conflicts[ part ];

		if ( how === 'keep' ) {
			edits = pruneEdits( Object.assign( {}, s, { remote: remote } ), part );
		} else {
			parked.push( { part: part, at: Date.now(), rows: conflictRows( s, part ).map( copyOf ) } );
			edits = withoutEdits( s.edits, part );
		}

		patch( { remote: remote, conflicts: conflicts, edits: edits, parked: parked, last: withoutOutcome( s.last, part ), refused: null } );
		speak( how === 'keep' ? __( 'Your edits now sit on top of the stored version. Nothing was saved.', 'magnero-seo' ) : __( 'The stored version was loaded. A copy of your edits is kept in the sidebar.', 'magnero-seo' ) );
	}

	function dismissCopy( index ) {
		patch(
			{ parked: S().parked.filter(
				function ( copy, at ) {
					return at !== index;
				}
			) }
		);
		speak( __( 'The copy was dismissed.', 'magnero-seo' ) );
	}

	/* The way back for an entry of a copy: the whole draft is added again as a new entry of the post (unsaved, like any new entry), and leaves the copy. */
	function restoreEntry( index, key ) {
		var s    = S();
		var copy = s.parked[ index ];
		var row  = copy ? copy.rows.filter(
			function ( item ) {
				return item.key === key && ! ! item.draft;
			}
		)[ 0 ] : null;

		if ( s.saving || ! row ) {
			return;
		}

		var schema = clone( s.edits.schema );
		var parked = s.parked.slice();

		schema.seq += 1;
		schema.added.push( { cid: 'new' + schema.seq, type: row.draft.type, enabled: row.draft.enabled, visibility: row.draft.visibility, fields: clone( row.draft.fields ) } );

		var left = copy.rows.filter(
			function ( item ) {
				return item.key !== key;
			}
		);

		parked[ index ] = Object.assign( {}, copy, { rows: left } );

		patch( { edits: Object.assign( {}, s.edits, { schema: schema } ), parked: parked.filter( hasRows ), last: null, refused: null } );
		speak( __( 'The entry was added again as a new entry. It is not saved yet.', 'magnero-seo' ) );
	}

	function hasRows( copy ) {
		return copy.rows.length > 0;
	}

	function restorer( index, key ) {
		return function () {
			restoreEntry( index, key );
		};
	}

	function chooser( part, how ) {
		return function () {
			resolveConflict( part, how );
		};
	}

	function dismisser( index ) {
		return function () {
			dismissCopy( index );
		};
	}

	/* Takes the person to the notice that holds the choices of a part (the footer says that a part changed elsewhere, the notice is above the tabs). */
	function shower( part ) {
		return function () {
			var node = window.document.getElementById( 'magneroseo-conflict-' + part );

			if ( node ) {
				node.focus();

				if ( node.scrollIntoView ) {
					node.scrollIntoView( { block: 'center' } );
				}
			}
		};
	}

	/* Every issue the server named, with the path of the field it belongs to: from a refused request, or from the outcome of a part that was written. */
	function serverIssues( state ) {
		var issues = [];

		if ( state.refused ) {
			( state.refused.issues || [] ).forEach(
				function ( issue ) {
					issues.push( issue );
				}
			);
			Object.keys( state.refused.parts || {} ).forEach(
				function ( part ) {
					( state.refused.parts[ part ].issues || [] ).forEach(
						function ( issue ) {
							issues.push( issue );
						}
					);
				}
			);
		}

		if ( state.last && state.last.outcomes ) {
			Object.keys( state.last.outcomes ).forEach(
				function ( part ) {
					( state.last.outcomes[ part ].issues || [] ).forEach(
						function ( issue ) {
							issues.push( issue );
						}
					);
				}
			);
		}

		return issues;
	}

	var ISSUE_TEXT = {
		unknown_token: function () {
			return __( 'This text uses a variable that does not exist.', 'magnero-seo' );
		},
		too_long: function () {
			return __( 'This is longer than can be saved.', 'magnero-seo' );
		},
		invalid_url: function () {
			return __( 'The address must be an absolute http or https address without a user name.', 'magnero-seo' );
		},
		invalid_number: function () {
			return __( 'Use -1, 0 or a whole number up to 1000000, as digits only.', 'magnero-seo' );
		},
		invalid_datetime: function () {
			return __( 'Give a date and time with its zone, for example 2026-12-31T23:59:59Z.', 'magnero-seo' );
		},
		invalid_choice: function () {
			return __( 'This is not one of the choices.', 'magnero-seo' );
		},
		required: function () {
			return __( 'This is required once the group or item is started.', 'magnero-seo' );
		},
		too_many: function () {
			return __( 'There are more items than this field takes.', 'magnero-seo' );
		},
		duplicate_phrase: function () {
			return __( 'A keyphrase is repeated.', 'magnero-seo' );
		},
		too_many_phrases: function () {
			return __( 'There are too many additional keyphrases.', 'magnero-seo' );
		},
		unknown_entry: function () {
			return __( 'This entry no longer exists; reload the stored version.', 'magnero-seo' );
		}
	};

	/* The fixed words the server may add to the outcome of a part as its note (the keyphrases part says what it knows this way). A word this version does not know is not shown: a raw code helps nobody. */
	var NOTE_TEXT = {
		stale_basis: function () {
			return __( 'the stored keyphrases are not the ones your edits were made on', 'magnero-seo' );
		},
		changed_meanwhile: function () {
			return __( 'the keyphrases changed while the save was running', 'magnero-seo' );
		},
		duplicate_rows: function () {
			return __( 'the keyphrases are stored more than once, so nothing was written', 'magnero-seo' );
		},
		corrupt_document: function () {
			return __( 'the stored keyphrases are damaged and are never replaced', 'magnero-seo' );
		},
		newer_version: function () {
			return __( 'the stored keyphrases are of a newer version and are never replaced', 'magnero-seo' );
		},
		read_unavailable: function () {
			return __( 'the stored keyphrases could not be read', 'magnero-seo' );
		},
		rights_forbidden: function () {
			return __( 'your account may not change them', 'magnero-seo' );
		},
		rights_unavailable: function () {
			return __( 'your rights could not be checked', 'magnero-seo' );
		},
		readback_unavailable: function () {
			return __( 'what was written could not be read back to confirm it', 'magnero-seo' );
		},
		readback_differs: function () {
			return __( 'what was read back differs from what was written', 'magnero-seo' );
		},
		duplicate_present: function () {
			return __( 'a second stored copy exists', 'magnero-seo' );
		},
		row_present_after_delete: function () {
			return __( 'the stored copy was still there after it was removed', 'magnero-seo' );
		},
		outcome_ambiguous: function () {
			return __( 'it is not known whether the write took effect; refresh to see what is stored', 'magnero-seo' );
		},
		not_storable: function () {
			return __( 'the keyphrases cannot be stored', 'magnero-seo' );
		},
		write_failed: function () {
			return __( 'the write failed', 'magnero-seo' );
		}
	};

	function noteText( note ) {
		return typeof note === 'string' && has( NOTE_TEXT, note ) ? NOTE_TEXT[ note ]() : '';
	}

	function issueText( issue ) {
		return has( ISSUE_TEXT, issue.code ) ? ISSUE_TEXT[ issue.code ]() : ( issue.message || __( 'The value is not valid.', 'magnero-seo' ) );
	}

	/* The first problem of a field: the browser's own first (it is shown while typing), then what the server said. */
	function problemFor( state, path ) {
		var client = clientProblems( state );

		if ( has( client, path ) ) {
			return client[ path ];
		}

		var found = serverIssues( state ).filter(
			function ( issue ) {
				return issue.path === path;
			}
		);

		return found.length ? issueText( found[ 0 ] ) : '';
	}

	/* The issues of one schema entry, from the paths "schema.changes.upsert.N.fields..." of the request that was sent. */
	function entryIssues( state, key ) {
		var order = state.sent && state.sent.order ? state.sent.order : [];
		var out   = [];

		serverIssues( state ).forEach(
			function ( issue ) {
				var match = /^schema\.changes\.upsert\.(\d+)(?:\.(.*))?$/.exec( issue.path );
				if ( match && order[ Number( match[ 1 ] ) ] === key ) {
						out.push( { path: match[ 2 ] || '', text: issueText( issue ) } );
				}
			}
		);

		return out;
	}

	/* ======================================================================================================
	 * The post as WordPress holds it (title, excerpt, slug): read from the core editor store, never copied
	 * into ours. The slug is WordPress's own and is saved by WordPress when the post is saved.
	 * ====================================================================================================== */

	function useCore() {
		return useSelect(
			function ( select ) {
				var editor = select( 'core/editor' );

				if ( ! editor ) {
						return { ready: false };
				}

				var parts = editor.getPermalinkParts ? editor.getPermalinkParts() : null;

				// The mark that makes WordPress's own buttons usable for SEO edits (see markPost) is no change of the post: the post counts as changed only for what is really its own.
				var edits = editor.getPostEdits ? editor.getPostEdits() : null;
				var mark  = ! ! edits && Object.keys( edits ).length > 0 && Object.keys( edits ).every(
					function ( key ) {
						return key === POST_MARK;
					}
				);

				return {
					ready: true,
					id: editor.getCurrentPostId(),
					type: editor.getCurrentPostType(),
					title: editor.getEditedPostAttribute( 'title' ) || '',
					excerpt: editor.getEditedPostAttribute( 'excerpt' ) || '',
					slug: editor.getEditedPostAttribute( 'slug' ) || '',
					savedSlug: editor.getCurrentPostAttribute( 'slug' ) || '',
					generatedSlug: editor.getEditedPostAttribute( 'generated_slug' ) || '',
					prefix: parts ? parts.prefix : null,
					suffix: parts ? parts.suffix : '',
					dirty: editor.isEditedPostDirty() && ! mark,
					saving: editor.isSavingPost()
				};
			},
			[]
		);
	}

	function editPost( values, options ) {
		var editor = wpGlobal.data.dispatch( 'core/editor' );
		if ( editor && editor.editPost ) {
			editor.editPost( values, options );
		}
	}

	/* The name of the one edit that the sidebar puts on the post while SEO changes wait to be saved. WordPress enables Update, Save draft and Publish only for a post that has changes, and the SEO
	 * settings are not part of the post: without a mark of its own, a person who only changed an SEO field would find Update greyed out. The edit carries no value of the post (the REST route of the
	 * post ignores a field it does not know, and the edit is gone as soon as WordPress has saved the post) and is kept out of the undo history. */
	var POST_MARK = 'magneroseo_unsaved';

	/* Puts the mark on the post when SEO changes wait, takes it off when none do (discarded or saved), and does nothing in between: a lookup only. */
	function markPost( wanted ) {
		var read = wpGlobal.data.select( 'core/editor' );

		if ( ! read || ! read.getPostEdits ) {
			return;
		}

		var held = Object.prototype.hasOwnProperty.call( read.getPostEdits() || {}, POST_MARK );

		if ( wanted && ! held ) {
			var set          = {};
			set[ POST_MARK ] = true;
			editPost( set, { undoIgnore: true } );
		} else if ( ! wanted && held ) {
			var unset          = {};
			unset[ POST_MARK ] = undefined;
			editPost( unset, { undoIgnore: true } );
		}
	}

	function cleanSlug( value ) {
		return wpGlobal.url && wpGlobal.url.cleanForSlug ? wpGlobal.url.cleanForSlug( value ) : String( value ).toLowerCase().replace( /[^a-z0-9]+/g, '-' ).replace( /^-+|-+$/g, '' );
	}

	function plain( html ) {
		return String( html ).replace( /<[^>]*>/g, ' ' );
	}

	/* ======================================================================================================
	 * Looking for a place in the post a check talks about: a field of this sidebar, or a block.
	 * ====================================================================================================== */

	var FIELD_ID   = { title: 'magneroseo-f-title', description: 'magneroseo-f-description', slug: 'magneroseo-f-slug', keyword: 'magneroseo-f-keyword' };
	var RULE_FIELD = {
		seo_title_length: 'title',
		keyword_in_title: 'title',
		meta_description_length: 'description',
		keyword_in_description: 'description',
		keyword_in_slug: 'slug',
		slug_length: 'slug',
		keyphrase_set: 'keyword',
		keyword_reuse: 'keyword',
		reuse_scope: 'keyword',
		secondary_keyphrases: 'keyword'
	};

	function findBlock( test ) {
		var blockEditor = wpGlobal.data.select( 'core/block-editor' );
		var blocks      = blockEditor && blockEditor.getBlocks ? blockEditor.getBlocks() : [];

		function walk( list ) {
			for ( var i = 0, listCount = list.length; i < listCount; i++ ) {
				if ( test( list[ i ] ) ) {
					return list[ i ];
				}
				var inner = walk( list[ i ].innerBlocks || [] );
				if ( inner ) {
					return inner;
				}
			}
			return null;
		}

		return walk( blocks );
	}

	function headingText( block ) {
		return String( ( block.attributes && block.attributes.content ) || '' ).replace( /<[^>]*>/g, '' ).trim();
	}

	/* Which block a check speaks about, when the post has one: only checks about images and headings can be pointed at, because the others (sentences, links) have no block of their own. */
	function blockFor( ruleId ) {
		switch ( ruleId ) {
			case 'image_alt':
			case 'keyword_in_image_alt':
				return findBlock(
					function ( block ) {
						return block.name === 'core/image' && String( ( block.attributes && block.attributes.alt ) || '' ).trim() === '';
					}
				) || findBlock(
					function ( block ) {
						return block.name === 'core/image';
					}
				);
			case 'empty_headings':
				return findBlock(
					function ( block ) {
						return block.name === 'core/heading' && headingText( block ) === '';
					}
				);
			case 'h1_in_content':
				return findBlock(
					function ( block ) {
						return block.name === 'core/heading' && Number( block.attributes && block.attributes.level ) === 1;
					}
				);
			case 'heading_order':
			case 'subheadings':
			case 'keyword_in_headings':
				return findBlock(
					function ( block ) {
						return block.name === 'core/heading';
					}
				);
			default:
				return null;
		}
	}

	function selectBlock( clientId ) {
		var editor = wpGlobal.data.dispatch( 'core/block-editor' );
		if ( editor && editor.selectBlock ) {
			editor.selectBlock( clientId );
			speak( __( 'The block was selected in the editor.', 'magnero-seo' ) );
		}
	}

	/* How many blocks of the post the editor holds right now that pass a test (counted when the panel is drawn, not followed while the person types). */
	function countBlocks( test ) {
		var blockEditor = wpGlobal.data.select( 'core/block-editor' );
		var blocks      = blockEditor && blockEditor.getBlocks ? blockEditor.getBlocks() : [];
		var total       = 0;

		function walk( list ) {
			list.forEach(
				function ( block ) {
					if ( test( block ) ) {
							total += 1;
					}
					walk( block.innerBlocks || [] );
				}
			);
		}

		walk( blocks );

		return total;
	}

	/* A hint for a check that looks at something, in words, and only when the editor itself holds the fact the hint is made from: the length of the text that is written now against the bands the
	 * rule uses (they are handed over by the server), the keyphrase and the slug that are set, the number of image or heading blocks of the post. A check without such a fact gets no hint, and no
	 * hint says what a search engine will do. Only a check that is a warning or a problem gets one. The checks themselves are the stored result; a hint speaks about what the editor holds now. */
	function findingHint( finding, state, core ) {
		if ( finding.status !== 'warning' && finding.status !== 'problem' ) {
			return '';
		}

		var focus  = focusValue( state );
		var phrase = String( focus.primary ).trim();
		var count;

		switch ( finding.id ) {
			case 'seo_title_length':
			case 'meta_description_length':
				return lengthHint( finding.id === 'seo_title_length' ? 'title' : 'description', state, core );
			case 'keyphrase_set':
				if ( phrase === '' ) {
					return __( 'No focus keyphrase is set yet. Add one under "Focus keyphrase" and save: the analysis then checks the title, the description, the address and the text for it.', 'magnero-seo' );
				}
				return focusDirty( state ) ? __( 'You added a keyphrase that is not saved yet. Save the SEO changes: a new analysis is then asked for.', 'magnero-seo' ) : '';
			case 'keyword_in_title':
				return phrase === '' ? '' : sprintf( __( 'Your focus keyphrase is "%s". Write it in the SEO title, in the search result preview above.', 'magnero-seo' ), phrase );
			case 'keyword_in_description':
				return phrase === '' ? '' : sprintf( __( 'Your focus keyphrase is "%s". Write it in the meta description, in the search result preview above.', 'magnero-seo' ), phrase );
			case 'keyword_in_slug':
				return phrase === '' || ! core.ready || core.slug === '' ? '' : sprintf( __( 'Your focus keyphrase is "%1$s" and the slug is "%2$s". The slug is edited in the URL / slug field of the search result preview.', 'magnero-seo' ), phrase, core.slug );
			case 'keyword_reuse':
			case 'reuse_scope':
				return phrase === '' ? '' : __( 'Use "Check other pages that use this keyphrase" below to see which pages use it.', 'magnero-seo' );
			case 'image_alt':
			case 'keyword_in_image_alt':
				count = countBlocks(
					function ( block ) {
						return block.name === 'core/image' && String( ( block.attributes && block.attributes.alt ) || '' ).trim() === '';
					}
				);
				return count > 0 ? sprintf( _n( '%d image block of this post has no alternative text. Select the block and fill in "Alternative text" in its settings.', '%d image blocks of this post have no alternative text. Select a block and fill in "Alternative text" in its settings.', count, 'magnero-seo' ), count ) : '';
			case 'empty_headings':
				count = countBlocks(
					function ( block ) {
						return block.name === 'core/heading' && headingText( block ) === '';
					}
				);
				return count > 0 ? sprintf( _n( '%d heading block of this post is empty. Select it and write the heading, or remove the block.', '%d heading blocks of this post are empty. Select one and write the heading, or remove the block.', count, 'magnero-seo' ), count ) : '';
			case 'h1_in_content':
				count = countBlocks(
					function ( block ) {
						return block.name === 'core/heading' && Number( block.attributes && block.attributes.level ) === 1;
					}
				);
				return count > 0 ? sprintf( _n( 'The editor holds %d heading block of level 1. Select it to change its level.', 'The editor holds %d heading blocks of level 1. Select one to change its level.', count, 'magnero-seo' ), count ) : '';
			default:
				return '';
		}
	}

	/* The length of the title or the description as it is written now (a field that is empty uses the template of the site, as the preview does) against the good range of the rule. */
	function lengthHint( kind, state, core ) {
		var bands = kind === 'title' ? LIM.titleBands : LIM.descriptionBands;

		if ( ! bands || ! state.remote || ! state.remote.site || partState( state, 'meta' ) !== 'ok' ) {
			return '';
		}

		var chars = analyseField( kind, fieldValue( state, kind ), state, core, 'desktop' ).chars;
		var noun  = kind === 'title' ? __( 'SEO title', 'magnero-seo' ) : __( 'meta description', 'magnero-seo' );

		if ( chars === 0 ) {
			return '';
		}
		if ( chars < bands.goodMin ) {
			return sprintf( __( 'The %1$s is %2$d characters now; the good range is %3$d to %4$d, so about %5$d more are needed. Write it in the search result preview above.', 'magnero-seo' ), noun, chars, bands.goodMin, bands.goodMax, bands.goodMin - chars );
		}
		if ( chars > bands.goodMax ) {
			return sprintf( __( 'The %1$s is %2$d characters now; the good range is %3$d to %4$d, so about %5$d fewer are needed. Shorten it in the search result preview above.', 'magnero-seo' ), noun, chars, bands.goodMin, bands.goodMax, chars - bands.goodMax );
		}

		return fieldDirty( state, kind ) ? sprintf( __( 'The %1$s you wrote is %2$d characters, inside the good range of %3$d to %4$d. The check above still reports the saved text.', 'magnero-seo' ), noun, chars, bands.goodMin, bands.goodMax ) : '';
	}

	/* ======================================================================================================
	 * Small pieces of interface
	 * ====================================================================================================== */

	function Notice( props ) {
		return el(
			'div',
			{ className: cx( 'me-notice', props.tone && 'is-' + props.tone ), role: props.alert ? 'alert' : 'note' },
			icon( props.tone === 'bad' || props.tone === 'warn' ? 'alert' : 'info', 16 ),
			el( 'div', { className: 'me-notice-body' }, props.children )
		);
	}

	function Badge( props ) {
		return el( 'span', { className: cx( 'me-badge', props.tone && 'is-' + props.tone ) }, props.children );
	}

	function Button( props ) {
		return el(
			'button',
			{
				type: 'button',
				className: cx( 'me-btn', props.primary && 'is-primary', props.small && 'is-small', props.quiet && 'is-quiet', props.danger && 'is-danger', props.className ),
				onClick: props.onClick,
				disabled: props.disabled,
				'aria-label': props.label,
				'aria-pressed': props.pressed,
				'aria-busy': props.busy ? 'true' : undefined
			},
			props.icon ? icon( props.icon, props.small ? 14 : 16 ) : null,
			props.children
		);
	}

	function Field( props ) {
		return el(
			'div',
			{ className: cx( 'me-field', props.className ) },
			props.label ? el( 'label', { className : 'me-label', htmlFor : props.id }, props.label, props.required ? el( 'span', { className : 'me-req', 'aria-hidden' : 'true' }, ' *' ) : null ) : null,
			props.children,
			props.help ? el( 'p', { className : 'me-help', id : props.id + '-help' }, props.help ) : null,
			props.error ? el( 'p', { className : 'me-error', id : props.id + '-err' }, props.error ) : null
		);
	}

	function describedBy( props ) {
		var ids = [];
		if ( props.help ) {
			ids.push( props.id + '-help' );
		}
		if ( props.error ) {
			ids.push( props.id + '-err' );
		}
		return ids.length ? ids.join( ' ' ) : undefined;
	}

	function TextInput( props ) {
		return el(
			Field,
			props,
			el(
				'input',
				{
					id: props.id,
					className: 'me-input',
					type: props.type || 'text',
					value: props.value,
					placeholder: props.placeholder,
					disabled: props.disabled,
					maxLength: props.maxLength,
					inputMode: props.inputMode,
					autoComplete: 'off',
					spellCheck: false,
					'aria-invalid': props.error ? 'true' : undefined,
					'aria-describedby': describedBy( props ),
					onChange: function ( event ) {
						props.onChange( event.target.value );
					}
				}
			)
		);
	}

	function TextArea( props ) {
		return el(
			Field,
			props,
			el(
				'textarea',
				{
					id: props.id,
					className: 'me-textarea',
					rows: props.rows || 3,
					value: props.value,
					disabled: props.disabled,
					maxLength: props.maxLength,
					'aria-invalid': props.error ? 'true' : undefined,
					'aria-describedby': describedBy( props ),
					onChange: function ( event ) {
						props.onChange( event.target.value );
					}
				}
			)
		);
	}

	function SelectInput( props ) {
		return el(
			Field,
			props,
			el(
				'select',
				{
					id: props.id,
					className: 'me-select',
					value: props.value,
					disabled: props.disabled,
					'aria-describedby': describedBy( props ),
					onChange: function ( event ) {
						props.onChange( event.target.value );
					}
				},
				props.options.map(
					function ( option ) {
						return el( 'option', { key: option[ 0 ], value: option[ 0 ] }, option[ 1 ] );
					}
				)
			)
		);
	}

	function Check( props ) {
		return el(
			'label',
			{ className: 'me-check' },
			el(
				'input',
				{
					type: 'checkbox',
					id: props.id,
					checked: ! ! props.checked,
					disabled: props.disabled,
					onChange: function ( event ) {
						props.onChange( event.target.checked );
					}
				}
			),
			el( 'span', null, props.children )
		);
	}

	function triToText( value ) {
		return value === true ? '1' : ( value === false ? '0' : '' );
	}

	function textToTri( text ) {
		return text === '1' ? true : ( text === '0' ? false : null );
	}

	/* A field of the SEO document bound to the store: the value is the edit when there is one, else what is stored. */
	function MetaText( props ) {
		var value   = fieldValue( props.state, props.field );
		var Control = props.area ? TextArea : TextInput;

		return el(
			Control,
			{
				id: 'magneroseo-f-' + props.field,
				label: props.label,
				help: props.help,
				error: problemFor( props.state, 'meta.fields.' + props.field ),
				value: isBlank( value ) ? '' : String( value ),
				placeholder: props.placeholder,
				type: props.type,
				inputMode: props.inputMode,
				maxLength: props.maxLength,
				rows: props.rows,
				disabled: props.disabled,
				onChange: function ( text ) {
					setField( props.field, text );
				}
			}
		);
	}

	function MetaSelect( props ) {
		var value = fieldValue( props.state, props.field );
		var tri   = TRI_FIELDS.indexOf( props.field ) >= 0;

		return el(
			SelectInput,
			{
				id: 'magneroseo-f-' + props.field,
				label: props.label,
				help: props.help,
				error: problemFor( props.state, 'meta.fields.' + props.field ),
				value: tri ? triToText( value ) : ( isBlank( value ) ? '' : String( value ) ),
				options: props.options,
				disabled: props.disabled,
				onChange: function ( text ) {
					setField( props.field, tri ? textToTri( text ) : text );
				}
			}
		);
	}

	/* The children are spread as arguments, so a section with several children never hands React an unkeyed list. */
	function Section( props ) {
		var kids = Array.isArray( props.children ) ? props.children : [ props.children ];

		return el.apply(
			null,
			[
			'section',
			{ className: cx( 'me-sec', props.className ), 'aria-labelledby': props.id },
			el(
				'div',
				{ className: 'me-sec-head' },
				el( 'h3', { id: props.id, className: 'me-h3' }, props.title ),
				props.aside || null
			)
			].concat( kids )
		);
	}

	function PartCard( props ) {
		var kind     = props.kind;
		var title    = __( 'This part could not be shown', 'magnero-seo' );
		var text     = '';
		var tone     = 'info';
		var iconName = 'info';

		if ( kind === 'forbidden' ) {
			title    = __( 'You may not use this part for this post', 'magnero-seo' );
			text     = __( 'Your account can edit the post, but the role policy of Magnero SEO does not give you this part (the content permission). Ask an administrator if you need it.', 'magnero-seo' );
			iconName = 'lock';
		} else if ( kind === 'blocked' ) {
			title    = __( 'The stored data is not readable by this version', 'magnero-seo' );
			text     = props.reason === 'future_version' || props.reason === 'newer_version' || props.reason === 'blocked' ? __( 'It was written by a newer version of the plugin. It is left exactly as it is: nothing is shown from it and nothing can be saved over it.', 'magnero-seo' ) : __( 'It is damaged or not in a form this version knows. It is left exactly as it is: nothing is shown from it and nothing can be saved over it.', 'magnero-seo' );
			tone     = 'warn';
			iconName = 'alert';
		} else if ( kind === 'unavailable' ) {
			title    = __( 'The database did not answer', 'magnero-seo' );
			text     = __( 'Nothing is known about this part right now, so nothing is shown as if it were empty and nothing can be saved. Try again.', 'magnero-seo' );
			tone     = 'warn';
			iconName = 'alert';
		} else if ( kind === 'not_found' ) {
			title    = __( 'This post was not found', 'magnero-seo' );
			text     = __( 'Reload the editor.', 'magnero-seo' );
			tone     = 'warn';
			iconName = 'alert';
		} else if ( kind === 'missing' ) {
			// This is the sidebar's own word, not a state of the server: the answer did not contain the part at all. No state of the server (such as "unavailable") is made up for it.
			title    = __( 'This part was not in the answer', 'magnero-seo' );
			text     = __( 'The server did not send this part, so nothing is shown from it as if it were empty and nothing can be saved. Try again.', 'magnero-seo' );
			tone     = 'warn';
			iconName = 'alert';
		} else {
			// A state word of the server that this version does not know (for example a part that its module switched off): it is named as it was sent, not turned into another state.
			text = sprintf( __( 'The server reported this part as "%s", which this version of the sidebar does not describe. Nothing is shown from it and nothing can be saved.', 'magnero-seo' ), String( kind ) );
		}

		return el(
			'div',
			{ className: cx( 'me-card', 'is-' + tone ), role: tone === 'warn' ? 'alert' : 'note' },
			icon( iconName, 22 ),
			el( 'h4', { className: 'me-h4' }, title ),
			el( 'p', null, text ),
			// The server prints the classic box in every case and this script holds it only for a part it has read: here it does not hold the part, so the box is on the page, editable when it was never held.
			props.box && ( S().boxes[ props.box ] === 'kept' || S().boxes[ props.box ] === 'classic' ) ? el( 'p', { className : 'me-help' }, __( 'The classic Magnero SEO box for this part is still shown under the editor.', 'magnero-seo' ) ) : null,
			// A box that was held earlier is not given back as it was: it is shown read-only, and only a reload of the editor prints it fresh and editable.
			props.box && S().boxes[ props.box ] === 'stale' ? el( 'p', { className : 'me-help' }, __( 'The classic Magnero SEO box for this part is shown under the editor, read-only: it holds the values from when the editor was opened. Reload the editor to edit there again.', 'magnero-seo' ) ) : null,
			kind === 'unavailable' || kind === 'blocked' || kind === 'missing' ? el( Button, { small : true, icon : 'refresh', onClick : load }, __( 'Try again', 'magnero-seo' ) ) : null
		);
	}

	/* ======================================================================================================
	 * Tabs: the tab list pattern (roving tabindex, arrow keys, Home and End).
	 * ====================================================================================================== */

	function Tabs( props ) {
		var refs = useRef( [] );

		function move( index, focus ) {
			props.onChange( props.tabs[ index ].id );
			if ( focus && refs.current[ index ] ) {
				refs.current[ index ].focus();
			}
		}

		return el(
			'div',
			{ className: 'me-tabs', role: 'tablist', 'aria-label': __( 'SEO sections', 'magnero-seo' ) },
			props.tabs.map(
				function ( tab, index ) {
					var selected = tab.id === props.active;

					return el(
						'button',
						{
							key: tab.id,
							type: 'button',
							role: 'tab',
							id: 'magneroseo-tab-' + tab.id,
							className: 'me-tab',
							'aria-selected': selected ? 'true' : 'false',
							'aria-controls': 'magneroseo-panel-' + tab.id,
							tabIndex: selected ? 0 : -1,
							ref: function ( node ) {
								refs.current[ index ] = node;
							},
							onClick: function () {
								move( index, false );
							},
							onKeyDown: function ( event ) {
								var count  = props.tabs.length;
								var target = -1;

								if ( event.key === 'ArrowRight' ) {
									target = ( index + 1 ) % count;
								} else if ( event.key === 'ArrowLeft' ) {
									target = ( index - 1 + count ) % count;
								} else if ( event.key === 'Home' ) {
									target = 0;
								} else if ( event.key === 'End' ) {
									target = count - 1;
								}

								if ( target > -1 ) {
										event.preventDefault();
										move( target, true );
								}
							}
						},
						el( 'span', null, tab.label ),
						tab.dot ? el( 'span', { className : 'me-tab-dot', 'aria-hidden' : 'true' } ) : null
					);
				}
			)
		);
	}

	/* ======================================================================================================
	 * General: the score, the search result preview with its meters, the keyphrases and the checks
	 * ====================================================================================================== */

	/* Whether the page has a stored analysis part that could hold a result, none is stored, and no focus keyphrase is written (saved or typed): the one case in which the score is missing for a reason
	 * the person can remove. A post that cannot be analysed at all, a part that could not be read and a keyphrase that exists are other cases, and keep the plain words. */
	function needsKeyphrase( state ) {
		var analysis = partOf( state, 'analysis' );

		return ! ! analysis && analysis.state === 'ok' && ! analysis.result && String( focusValue( state ).primary || '' ).trim() === '';
	}

	function ScoreCard( props ) {
		var analysis = partOf( props.state, 'analysis' );
		var result   = analysis && analysis.state === 'ok' ? analysis.result : null;
		var scored   = ! ! ( result && result.has_score );
		var band     = scored ? result.label : 'none';
		var label    = result ? result.label_text : __( 'No score', 'magnero-seo' );

		// No score and no keyphrase: say what makes one, and give the way to it (the keyphrase field), instead of a bare dash and "Not analysed".
		if ( needsKeyphrase( props.state ) ) {
			return el(
				'div',
				{ className: 'me-score is-empty' },
				el(
					'div',
					{ className: 'me-score-body' },
					el( 'p', { className: 'me-score-title' }, el( 'strong', null, label ) ),
					el( 'p', { className: 'me-help' }, __( 'There is no score yet. The analysis is asked for when you save a focus keyphrase for this page.', 'magnero-seo' ) ),
					props.onJump ? el( Button, { small: true, primary: true, onClick: function () {
						props.onJump( 'keyword' );
					} }, __( 'Add a focus keyphrase', 'magnero-seo' ) ) : null
				),
				el( 'span', { className: 'me-pill', 'data-band': 'none', role: 'img', title: __( 'Add a focus keyphrase to get an SEO score', 'magnero-seo' ), 'aria-label': __( 'No score: add a focus keyphrase to get an SEO score', 'magnero-seo' ) }, DASH )
			);
		}

		return el(
			'div',
			{ className: 'me-score' },
			el( 'p', { className: 'me-score-title' }, el( 'strong', null, label ), result ? null : el( Badge, null, __( 'Not analysed', 'magnero-seo' ) ) ),
			el(
				'span',
				{
					className: 'me-pill',
					'data-band': band,
					role: 'img',
					'aria-label': scored ? sprintf( __( 'Score: %1$d out of 100, %2$s', 'magnero-seo' ), result.score, label ) : __( 'No score: there is no stored analysis result that counts.', 'magnero-seo' )
				},
				scored ? result.score + ' / 100' : DASH
			)
		);
	}

	/* The counts, the waiting note and the plain statement about the score, as the small print at the end of the General tab. */
	function ScoreNote( props ) {
		var analysis = partOf( props.state, 'analysis' );
		var result   = analysis && analysis.state === 'ok' ? analysis.result : null;
		var counts   = result ? result.counts : null;

		return el(
			'div',
			{ className: 'me-fine' },
			counts ? el( 'p', null, sprintf( __( '%1$d good, %2$d warning, %3$d problem', 'magnero-seo' ), counts.good, counts.warning, counts.problem ) + ( result.analyzed_text ? DOT + result.analyzed_text : '' ) ) : null,
			props.state.watch && props.state.watch.phase === 'waiting' ? el( 'p', null, __( 'A new analysis was asked for. This is still the earlier stored result.', 'magnero-seo' ) ) : null,
			el( 'p', null, __( 'A checklist summary of the stored analysis, not a ranking prediction. Nothing is calculated in the browser.', 'magnero-seo' ) )
		);
	}

	function snippetFacts( state, core ) {
		var site    = state.remote.site;
		var page    = state.remote.page;
		var title   = core.ready ? squash( plain( core.title ) ) : '';
		var excerpt = core.ready ? squash( plain( core.excerpt ) ) : '';

		return {
			title: title !== '' ? title : page.title,
			site_title: site.name,
			separator: site.separator,
			excerpt: excerpt !== '' ? excerpt : page.summary,
			author: page.author,
			variables: variablesOf( state )
		};
	}

	/* What the field would resolve to: the raw template (or, when the field is empty, the template of the site) with the tokens put in. Only for drawing and counting. */
	function analyseField( kind, raw, state, core, device ) {
		var site      = state.remote.site;
		var text      = isBlank( raw ) ? '' : String( raw );
		var isDefault = text.trim() === '';
		var facts     = snippetFacts( state, core );
		var template  = isDefault ? ( ( site.defaults && site.defaults[ kind ] ) || '' ) : text;
		var full      = resolveTemplate( template, facts );

		if ( full === '' && kind === 'title' ) {
			full = squash( facts.title !== '' ? facts.title : facts.site_title );
		}

		return { raw: text, isDefault: isDefault, bad: ! isDefault && unknownTokens( text, facts.variables ).length > 0, full: full, shown: clipToWidth( kind, full, device ), chars: len( full ) };
	}

	/* The meter of a field: the worse of the character band and the pixel width, with a word as well as a colour. Nothing here stops anybody from writing. */
	function meterOf( kind, analysis, px, device ) {
		var bands    = kind === 'title' ? LIM.titleBands : LIM.descriptionBands;
		var limit    = PX_LIMIT[ kind ][ device ];
		var charBand = bandOf( analysis.chars, bands );
		var pxBand   = px !== null && px > limit ? 'problem' : ( analysis.chars ? 'good' : 'none' );
		var byPx     = BAND_RANK[ pxBand ] > BAND_RANK[ charBand ];
		var band     = analysis.bad ? 'problem' : ( byPx ? pxBand : charBand );
		var tooLong  = byPx || analysis.chars > bands.goodMax;
		var word     = '';

		if ( analysis.bad ) {
			word = __( 'Invalid variable', 'magnero-seo' );
		} else if ( band === 'good' ) {
			word = __( 'Good', 'magnero-seo' );
		} else if ( band === 'warning' ) {
			word = tooLong ? __( 'A little long', 'magnero-seo' ) : __( 'A little short', 'magnero-seo' );
		} else if ( band === 'problem' ) {
			// Over the width with a good number of characters: the text is wide (broad letters), not long, so a result cuts it although the count is fine.
			word = byPx && charBand === 'good' ? __( 'Too wide', 'magnero-seo' ) : ( tooLong ? __( 'Too long', 'magnero-seo' ) : __( 'Too short', 'magnero-seo' ) );
		}

		return { band: band, word: word, limit: limit, px: px, goodMax: bands.goodMax, fill: analysis.bad ? 100 : Math.min( Math.max( analysis.chars / bands.goodMax, px !== null ? px / limit : 0 ), 1 ) * 100 };
	}

	/* The words of the meter of a field, without its name: the two measures and the verdict, as the line under the field shows them (and as the one announcement of a field that turns red says them). */
	function meterText( kind, a, m ) {
		if ( m.band === 'none' ) {
			return __( 'empty', 'magnero-seo' ) + ( a.isDefault ? DOT + __( 'Default', 'magnero-seo' ) : '' );
		}

		return sprintf( __( '%1$d/%2$d characters', 'magnero-seo' ), a.chars, m.goodMax ) + ( m.px !== null ? DOT + ( kind === 'description' ? APPROX : '' ) + m.px + '/' + m.limit + ' px' : '' ) + DOT + m.word + ( a.isDefault ? DOT + __( 'Default', 'magnero-seo' ) : '' );
	}

	function meterNoun( kind ) {
		return kind === 'title' ? __( 'Title', 'magnero-seo' ) : __( 'Description', 'magnero-seo' );
	}

	function Meter( props ) {
		var a    = props.analysis;
		var m    = props.meter;
		var noun = meterNoun( props.kind );
		var text = meterText( props.kind, a, m );

		return el(
			'div',
			{ className: 'me-len', id: props.id, 'data-band': m.band },
			el( 'span', { className: 'me-len-text' }, el( 'strong', null, noun ), ' ', text ),
			el( 'span', { className: 'me-len-bar', 'aria-hidden': 'true' }, el( 'span', { style: { width: m.fill + '%' } } ) )
		);
	}

	/* A standalone field under the read-only search result preview: it shows the whole resolved text while it is not being edited (only the preview above is cut, as a result is), and the RAW template
	 * while it is. Entering and leaving the field never changes the value; only typing does. The pixel width is measured in the font of a search result (see SERP_FONT), not in the font of this field. */
	function SnippetField( props ) {
		var kind         = props.kind;
		var node         = useRef( null );
		var justFocused  = useRef( false );
		var caret        = useRef( null );
		var focusedState = useState( false );
		var focused      = focusedState[ 0 ];
		var setFocused   = focusedState[ 1 ];
		var pxState      = useState( null );
		var tick         = useState( 0 );
		var raw          = isBlank( props.raw ) ? '' : String( props.raw );
		var analysis     = analyseField( kind, raw, props.state, props.core, props.device );
		var px           = pxState[ 0 ];
		var meter        = meterOf( kind, analysis, analysis.chars && ! analysis.bad ? px : null, props.device );
		var problem      = problemFor( props.state, 'meta.fields.' + kind );
		var max          = FIELD_LIMIT[ kind ];
		var label        = kind === 'title' ? __( 'SEO title', 'magnero-seo' ) : __( 'Meta description', 'magnero-seo' );
		var seenBand     = useRef( meter.band );
		var seenDevice   = useRef( props.device );
		var redTimer     = useRef( 0 );
		var said         = useRef( '' );

		said.current = meterNoun( kind ) + ' ' + meterText( kind, analysis, meter );

		function stopWarning() {
			window.clearTimeout( redTimer.current );
			redTimer.current = 0;
		}

		/* The one spoken warning of a field. It is decided only where the person's own typing or pasting is committed (judgeEdit below), never from a render: so a load, a font that arrives late, a change of
		 * device and an undo or redo can not start it. The line is the one the meter shows when it is said (said.current), 0.7 seconds after the field turned red and only if it is still red then, on the
		 * same device. The meter is not a live region, so nothing is said on every key. The effect below only ever CANCELS: the field left red, or the device changed (the measure is another one then). */
		useEffect(
			function () {
				seenBand.current = meter.band;

				if ( seenDevice.current !== props.device ) {
					seenDevice.current = props.device;
					stopWarning();
				}

				if ( meter.band !== 'problem' ) {
					stopWarning();
				}
			}
		);

		/* Whether the text that this edit commits makes the meter turn red when it was not (the band is measured again for the new text, with the width of the real field, exactly as a render will), and then
		 * the warning is planned. An edit that is an undo or a redo is not typing: it plans nothing and cancels a plan. */
		function judgeEdit( nextRaw, inputType ) {
			if ( typeof inputType === 'string' && inputType.indexOf( 'history' ) === 0 ) {
				stopWarning();
				return;
			}

			var after = analyseField( kind, nextRaw, props.state, props.core, props.device );
			var width = after.chars && ! after.bad ? textWidth( kind, after.full ) : null;
			var band  = meterOf( kind, after, width, props.device ).band;

			if ( band !== 'problem' ) {
				stopWarning();
				return;
			}

			if ( meter.band === 'problem' ) {
				return;
			}

			var device = props.device;

			stopWarning();
			redTimer.current = window.setTimeout(
				function () {
					redTimer.current = 0;

					if ( seenBand.current === 'problem' && seenDevice.current === device ) {
						speak( said.current );
					}
				},
				700
			);
		}

		useEffect(
			function () {
				return function () {
					window.clearTimeout( redTimer.current );
				};
			},
			[]
		);

		useEffect(
			function () {
				if ( ! window.document.fonts || ! window.document.fonts.addEventListener ) {
						return undefined;
				}
				function again() {
					tick[ 1 ](
						function ( value ) {
							return value + 1;
						}
					);
				}
				window.document.fonts.addEventListener( 'loadingdone', again );
				return function () {
					window.document.fonts.removeEventListener( 'loadingdone', again );
				};
			},
			[]
		);

		useLayoutEffect(
			function () {
				var n = node.current;

				if ( ! n ) {
						return;
				}

				props.nodes.current[ kind ] = n;
				n.style.height              = 'auto';
				n.style.height              = n.scrollHeight + 'px';

				var measured = analysis.chars && ! analysis.bad ? textWidth( kind, analysis.full ) : null;

				if ( measured !== px ) {
					pxState[ 1 ]( measured );
				}

				if ( props.pending.current && props.pending.current.field === kind ) {
					caret.current         = props.pending.current.at;
					props.pending.current = null;

					if ( window.document.activeElement !== n ) {
						n.focus();
					}
				}

				if ( focused ) {
					var target = null;

					if ( caret.current !== null ) {
						target              = caret.current;
						caret.current       = null;
						justFocused.current = false;
					} else if ( justFocused.current ) {
						target              = n.value.length;
						justFocused.current = false;
					}

					if ( target !== null ) {
						n.setSelectionRange( target, target );
						props.last.current = { field: kind, start: target, end: target };
					}
				}
			}
		);

		function remember() {
			var n = node.current;
			if ( n && focused ) {
				props.last.current = { field: kind, start: n.selectionStart, end: n.selectionEnd };
			}
		}

		return el(
			'div',
			{ className: 'me-snip-field' },
			el( 'label', { className: 'me-label', htmlFor: FIELD_ID[ kind ] }, label ),
			el(
				'textarea',
				{
					id: FIELD_ID[ kind ],
					ref: node,
					className: cx( kind === 'title' ? 'me-snip-title' : 'me-snip-desc', analysis.isDefault && ! focused && 'is-default' ),
					rows: 1,
					value: focused ? raw : analysis.full,
					placeholder: kind === 'title' ? __( 'The default template is used', 'magnero-seo' ) : __( 'The excerpt or the default template is used', 'magnero-seo' ),
					disabled: props.disabled,
					spellCheck: false,
					'aria-label': label,
					'aria-invalid': problem ? 'true' : undefined,
					'aria-describedby': FIELD_ID[ kind ] + '-count' + ( problem ? ' ' + FIELD_ID[ kind ] + '-err' : '' ),
					onFocus: function () {
						justFocused.current = true;
						props.onTarget( kind );
						setFocused( true );
					},
					onBlur: function () {
						setFocused( false );
					},
					onSelect: remember,
					onKeyUp: remember,
					onClick: remember,
					onKeyDown: function ( event ) {
						if ( event.key === 'Enter' ) {
							event.preventDefault();
						}
					},
					onPaste: function ( event ) {
						var n    = node.current;
						var clip = event.clipboardData || window.clipboardData;

						if ( ! n || ! focused || ! clip ) {
							return;
						}

						// Plain text only, white space collapsed to single spaces, and cut to what the save limit leaves room for (the limit is the only thing that stops writing). Nothing from the clipboard is
						// kept as markup; the value is the text of the field, and the caret goes to the end of what was pasted.
						var data = String( clip.getData( 'text' ) ).replace( /\s+/g, ' ' );

						event.preventDefault();

						if ( data === '' ) {
							return;
						}

						var current = n.value;
						var start   = n.selectionStart === null ? current.length : n.selectionStart;
						var end     = n.selectionEnd === null ? start : n.selectionEnd;
						var free    = max ? max - ( len( current ) - len( current.slice( start, end ) ) ) : Infinity;
						var kept    = Array.from( data );

						if ( free <= 0 ) {
							speak( sprintf( __( 'Save limit reached: at most %d characters. Nothing was pasted.', 'magnero-seo' ), max ) );
							return;
						}

						if ( kept.length > free ) {
							kept = kept.slice( 0, free );
							speak( sprintf( __( 'The pasted text was shortened to the save limit of %d characters.', 'magnero-seo' ), max ) );
						}

						var pasted = current.slice( 0, start ) + kept.join( '' ) + current.slice( end );

						caret.current = start + kept.join( '' ).length;
						setField( kind, pasted );
						judgeEdit( pasted, 'insertFromPaste' );
					},
					onChange: function ( event ) {
						if ( ! focused ) {
							return;
						}
						var next      = event.target.value.replace( /\s*\n\s*/g, ' ' );
						var composing = ! ! ( event.nativeEvent && event.nativeEvent.isComposing );

						// The save limit stops an addition instead of cutting the end of what is written (a cut at the end would remove text the person did not touch): the field keeps its value. A text that is
						// being composed (an input method) is not interfered with; if it ends over the limit the field says so and Save is refused, as for any invalid value.
						if ( ! composing && max && len( next ) > max && len( next ) > len( raw ) ) {
							speak( sprintf( __( 'Save limit reached: at most %d characters.', 'magnero-seo' ), max ) );
							return;
						}

						setField( kind, next );
						judgeEdit( next, event.nativeEvent ? event.nativeEvent.inputType : '' );
					}
				}
			),
			el( Meter, { id: FIELD_ID[ kind ] + '-count', kind: kind, analysis: analysis, meter: meter } ),
			MARKUP_RE.test( raw ) ? el( 'p', { className : 'me-help' }, __( 'HTML tags are removed when this is saved: a search result shows plain text.', 'magnero-seo' ) ) : null,
			problem ? el( 'p', { className : 'me-error', id : FIELD_ID[ kind ] + '-err' }, problem ) : null
		);
	}

	function GoogleCard( props ) {
		var state        = props.state;
		var core         = props.core;
		var site         = state.remote.site;
		var deviceState  = useState( 'desktop' );
		var device       = deviceState[ 0 ];
		var nodes        = useRef( {} );
		var previews     = useRef( { title: null, description: null } );
		var last         = useRef( { field: 'title', start: null, end: null } );
		var pending      = useRef( null );
		var targetState  = useState( 'title' );
		var meta         = partOf( state, 'meta' );
		var locked       = props.locked || ! meta || meta.state !== 'ok' || classicLocked( 'meta' );
		var title        = fieldValue( state, 'title' );
		var description  = fieldValue( state, 'description' );
		var slug         = core.ready ? core.slug : '';
		var slugNote     = slug !== '' && cleanSlug( slug ) !== slug ? sprintf( __( 'WordPress will keep it as "%s".', 'magnero-seo' ), cleanSlug( slug ) ) : '';
		var pending_core = core.ready && core.slug !== core.savedSlug;
		var shownTitle   = analyseField( 'title', title, state, core, device ).shown;
		var shownDesc    = analyseField( 'description', description, state, core, device ).shown;
		var shownUrl     = core.ready && core.prefix !== null ? core.prefix.replace( /^https?:\/\//, '' ) + ( slug !== '' ? slug : ( core.generatedSlug || '' ) ) + ( core.suffix || '' ) : '';
		var tokens       = ( cfg.tokens || [] ).filter(
			function ( token ) {
				return token !== 'term';
			}
		).concat( variablesOf( state ) );

		/* The field a variable is added to is the one that was in use last; its name is shown next to the variables. */
		function target( field ) {
			last.current = { field: field, start: null, end: null };
			targetState[ 1 ]( field );
		}

		function insert( token ) {
			var s       = S();
			var field   = last.current.field;
			var current = fieldValue( s, field );
			var text    = isBlank( current ) ? '' : String( current );
			var start   = last.current.start === null ? text.length : Math.min( last.current.start, text.length );
			var end     = last.current.end === null ? start : Math.min( Math.max( last.current.end, start ), text.length );
			var tok     = '{' + token + '}';
			var next    = text.slice( 0, start ) + tok + text.slice( end );

			if ( FIELD_LIMIT[ field ] && len( next ) > FIELD_LIMIT[ field ] ) {
				speak( __( 'The variable was not added: the save limit would be exceeded.', 'magnero-seo' ) );
				return;
			}

			last.current    = { field: field, start: start + tok.length, end: start + tok.length };
			pending.current = { field: field, at: start + tok.length };
			setField( field, next );
			speak( sprintf( __( '%s added.', 'magnero-seo' ), tok ) );
		}

		return el(
			Section,
			{
				id: 'magneroseo-h-snip',
				title: __( 'Search result preview', 'magnero-seo' ),
				className: 'is-quiet-head',
				aside: el(
					'div',
					{ className: 'me-segmented', role: 'group', 'aria-label': __( 'Preview device', 'magnero-seo' ) },
					[ [ 'desktop', __( 'Desktop', 'magnero-seo' ) ], [ 'mobile', __( 'Mobile', 'magnero-seo' ) ] ].map(
						function ( item ) {
							return el(
								'button',
								{
									key: item[ 0 ],
									type: 'button',
									'aria-pressed': device === item[ 0 ] ? 'true' : 'false',
									onClick: function () {
										deviceState[ 1 ]( item[ 0 ] );
										speak( item[ 0 ] === 'mobile' ? __( 'Mobile preview', 'magnero-seo' ) : __( 'Desktop preview', 'magnero-seo' ) );
									}
								},
								item[ 1 ]
							);
						}
					)
				)
			},
			el(
				'div',
				{ className: 'me-snip', 'data-device': device },
				el(
					'div',
					{ className: 'me-snip-site' },
					el( 'span', { className: 'me-snip-name' }, site.name )
				),
				shownUrl !== '' ? el( 'p', { className : 'me-pv-url' }, shownUrl ) : null,
				el(
					'p',
					{ className: 'me-pv-title', ref: function ( preview ) {
						previews.current.title = preview;
					} },
					shownTitle
				),
				el(
					'p',
					{ className: 'me-pv-desc', ref: function ( preview ) {
						previews.current.description = preview;
					} },
					shownDesc
				)
			),
			el( SnippetField, { kind: 'title', raw: title, state: state, core: core, device: device, disabled: locked, nodes: nodes, preview: previews, last: last, pending: pending, onTarget: target } ),
			el(
				'div',
				{ className: 'me-field me-permalink' },
				el( 'label', { className: 'me-label', htmlFor: FIELD_ID.slug }, __( 'URL / slug', 'magnero-seo' ) ),
				core.ready && core.prefix !== null
				? el(
					'input',
					{
						id: FIELD_ID.slug,
						className: 'me-slug-input',
						type: 'text',
						value: slug,
						placeholder: core.generatedSlug,
						autoComplete: 'off',
						autoCapitalize: 'none',
						spellCheck: false,
						'aria-describedby': 'magneroseo-slug-prefix magneroseo-slug-note',
						onChange: function ( event ) {
							editPost( { slug: event.target.value } );
						},
						onBlur: function ( event ) {
							var clean = cleanSlug( event.target.value );
							if ( clean !== event.target.value ) {
								editPost( { slug: clean } );
							}
						}
					}
				)
					: el( 'p', { className: 'me-help', id: 'magneroseo-slug-note' }, __( 'This site uses a permalink structure without an editable slug, so there is no address to edit here.', 'magnero-seo' ) ),
				core.ready && core.prefix !== null ? el( 'p', { className : 'me-help me-slug-address', id : 'magneroseo-slug-prefix' }, shownUrl ) : null,
				core.ready && core.prefix !== null ? el(
					'p',
					{ className : 'me-help me-slug-note', id : 'magneroseo-slug-note' },
					pending_core ? el( Badge, { tone : 'warn' }, __( 'Pending WordPress save', 'magnero-seo' ) ) : null,
					pending_core ? ' ' + __( 'The slug is stored by WordPress when you save the post, not by Save SEO. The canonical address is a separate field and does not change.', 'magnero-seo' ) : '',
					slugNote !== '' ? ' ' + slugNote : ''
				) : null
			),
			el( SnippetField, { kind: 'description', raw: description, state: state, core: core, device: device, disabled: locked, nodes: nodes, preview: previews, last: last, pending: pending, onTarget: target } ),
			el(
				'div',
				{ className: 'me-snip-bar' },
				el(
					'details',
					{ className: 'me-details' },
					el( 'summary', null, el( 'span', null, __( 'Add a variable', 'magnero-seo' ) ), icon( 'down', 15, 'me-chev' ) ),
					el(
						'div',
						{ className: 'me-tok-row', role: 'group', 'aria-label': __( 'Variables', 'magnero-seo' ) },
						tokens.map(
							function ( token ) {
								return el(
									'button',
									{
										key: token,
										type: 'button',
										className: 'me-tok',
										disabled: locked,
										'aria-label': sprintf( __( 'Add variable: %s', 'magnero-seo' ), '{' + token + '}' ),
										onMouseDown: function ( event ) {
											event.preventDefault();
										},
										onClick: function () {
											insert( token );
										}
									},
									'{' + token + '}'
								);
							}
						),
						el( 'span', { className: 'me-tok-target' }, targetState[ 0 ] === 'description' ? __( 'Target: meta description', 'magnero-seo' ) : __( 'Target: SEO title', 'magnero-seo' ) )
					)
				),
				el(
					'details',
					{ className: 'me-details' },
					el( 'summary', null, icon( 'info', 15 ), el( 'span', null, __( 'Help', 'magnero-seo' ) ) ),
					el(
						'ul',
						{ className: 'me-list' },
						el( 'li', null, __( 'Write directly in the card. While you write, variables such as {site_title} are shown as they are; after you leave the field the resolved text is shown. An empty field uses the default of the site.', 'magnero-seo' ) ),
						variablesOf( state ).length > 0 ? el( 'li', null, __( 'Variables that start with acf_ stand for a mapped ACF field of this content type. The page fills them from the field; this preview does not read the field and leaves them out.', 'magnero-seo' ) ) : null,
						el( 'li', null, __( 'The preview and the measures are approximate: a search engine may show something else, and nothing here promises a ranking or a rich result.', 'magnero-seo' ) ),
						el( 'li', null, __( 'Two separate measures: characters (title 30 to 60, description 70 to 160) and the approximate width in pixels. Both are only advice and never stop you from writing.', 'magnero-seo' ) ),
						el( 'li', null, __( 'The pixel references (title 580, description 920 on desktop and 980 on mobile) are those of the Rank Math Meta Tag Analyzer. They are not a rule of any search engine. The width is that of the whole resolved text in the font of this preview.', 'magnero-seo' ) ),
						el( 'li', null, sprintf( __( 'A title can be saved with at most %1$d characters and a description with at most %2$d. An unknown variable is refused.', 'magnero-seo' ), LIM.title, LIM.description ) ),
						el( 'li', null, __( 'The slug changes only the address of this page; the canonical address is separate (Advanced tab).', 'magnero-seo' ) )
					)
				)
			)
		);
	}

	function KeyphraseSection( props ) {
		var state      = props.state;
		var part       = partOf( state, 'focus' );
		var inputState = useState( '' );
		var errorState = useState( '' );
		var focus      = focusValue( state );
		var limits     = ( part && part.limits ) || LIM.keyphrase || { words: 8, chars: 100, extra: 4 };
		var phrases    = [ focus.primary ].concat( focus.extra ).filter(
			function ( phrase ) {
				return String( phrase ).trim() !== '';
			}
		);

		if ( ! part || part.state !== 'ok' ) {
			// Nothing is shown as "no keyphrases" here, and nothing can be saved over the document. Edits made earlier are kept and listed, so that they are not lost from sight.
			return el(
				Section,
				{ id: 'magneroseo-h-kw', title: __( 'Focus keyphrase', 'magnero-seo' ) },
				el( PartCard, { kind: part ? part.state : 'missing', reason : part ? ( part.reason || ( part.document === 'future' ? 'newer_version' : '' ) ) : '' } ),
				focusStuck( state ) ? el(
					Notice,
					{ tone : 'warn' },
					sprintf(
						__( 'Your keyphrase edits are kept but cannot be saved now: %s', 'magnero-seo' ),
						[ focus.primary ].concat( focus.extra ).filter(
							function ( phrase ) {
								return String( phrase ).trim() !== '';
							}
						).join( ', ' )
					)
				) : null
			);
		}

		function write( list ) {
			setFocus( { primary: list[ 0 ] || '', extra: list.slice( 1 ), cornerstone: focus.cornerstone } );
		}

		function add() {
			var phrase  = inputState[ 0 ].replace( /\s+/g, ' ' ).trim();
			var problem = phraseProblem( phrase, phrases );

			errorState[ 1 ]( problem );

			if ( problem !== '' ) {
				return;
			}

			write( phrases.concat( [ phrase ] ) );
			inputState[ 1 ]( '' );
			speak( sprintf( __( 'Keyphrase "%s" added. It is saved with Save SEO.', 'magnero-seo' ), phrase ) );
		}

		return el(
			Section,
			{ id: 'magneroseo-h-kw', title: __( 'Focus keyphrase', 'magnero-seo' ) },
			el(
				'div',
				{ className: 'me-kw-row' },
				el(
					Field,
					{ id: FIELD_ID.keyword, label: __( 'Add a keyphrase', 'magnero-seo' ), error: errorState[ 0 ], className: 'me-grow' },
					el(
						'input',
						{
							id: FIELD_ID.keyword,
							className: 'me-input',
							type: 'text',
							value: inputState[ 0 ],
							maxLength: limits.chars,
							autoComplete: 'off',
							disabled: props.locked,
							'aria-invalid': errorState[ 0 ] ? 'true' : undefined,
							'aria-describedby': errorState[ 0 ] ? FIELD_ID.keyword + '-err' : undefined,
							onChange: function ( event ) {
								inputState[ 1 ]( event.target.value );
								errorState[ 1 ]( '' );
							},
							onKeyDown: function ( event ) {
								if ( event.key === 'Enter' ) {
									event.preventDefault();
									add();
								}
							}
						}
					)
				),
				el( Button, { small: true, icon: 'add', disabled: props.locked, onClick: add }, __( 'Add', 'magnero-seo' ) )
			),
			el( 'p', { className: 'me-help' }, sprintf( __( 'At most %1$d words and %2$d characters. The first keyphrase is the focus; at most %3$d more can be added.', 'magnero-seo' ), limits.words, limits.chars, limits.extra ) ),
			phrases.length ? el(
				'ul',
				{ className : 'me-chips', 'aria-label' : __( 'Keyphrases', 'magnero-seo' ) },
				phrases.map(
					function ( phrase, index ) {
						var problem = problemFor( state, 'focus.phrase.' + index );

						return el(
							'li',
							{ key: index + phrase, className: 'me-chip' },
							el( 'span', { className: 'me-chip-text' }, phrase ),
							index === 0 ? el( Badge, { tone : 'primary' }, __( 'Focus', 'magnero-seo' ) ) : el(
								Button,
								{
									small: true,
									quiet: true,
									disabled: props.locked,
									label: sprintf( __( 'Make "%s" the focus keyphrase', 'magnero-seo' ), phrase ),
									onClick: function () {
										write(
											[ phrase ].concat(
												phrases.filter(
													function ( other, at ) {
														return at !== index;
													}
												)
											)
										);
									}
								},
								__( 'Make focus', 'magnero-seo' )
							),
							el(
								Button,
								{
									small: true,
									quiet: true,
									icon: 'cancel',
									disabled: props.locked,
									label: sprintf( __( 'Remove the keyphrase "%s"', 'magnero-seo' ), phrase ),
									onClick: function () {
										write(
											phrases.filter(
												function ( other, at ) {
													return at !== index;
												}
											)
										);
									}
								}
							),
							problem ? el( 'p', { className : 'me-error' }, problem ) : null
						);
					}
				)
			) : null,
			serverIssues( state ).filter(
				function ( issue ) {
					return issue.path.indexOf( 'focus' ) === 0;
				}
			).length ? el(
				Notice,
				{ tone : 'bad', alert : true },
				el(
					'ul',
					{ className : 'me-list' },
					serverIssues( state ).filter(
						function ( issue ) {
							return issue.path.indexOf( 'focus' ) === 0;
						}
					).map(
						function ( issue, index ) {
							return el( 'li', { key: index }, issueText( issue ) );
						}
					)
				)
			) : null,
			el(
				Check,
				{
					id: 'magneroseo-f-cornerstone',
					checked: focus.cornerstone,
					disabled: props.locked,
					onChange: function ( checked ) {
						setFocus( { primary: focus.primary, extra: focus.extra, cornerstone: checked } );
					}
				},
				__( 'Cornerstone page: expected to be the most complete page of its subject', 'magnero-seo' )
			),
			el( 'p', { className: 'me-help' }, __( 'Saving the keyphrases asks for a new analysis in the background. The score and the checks do not change until it has run.', 'magnero-seo' ) )
		);
	}

	var STATUS_ICON = { good: 'check', warning: 'alert', problem: 'minus', info: 'info' };

	function ReuseList( props ) {
		var reuse = props.state.reuse;

		if ( reuse.phase === 'loading' ) {
			return el( 'p', { className: 'me-help', role: 'status' }, __( 'Looking for other pages', 'magnero-seo' ) + ELLIPSIS );
		}
		if ( reuse.phase === 'error' ) {
			return el( Notice, { tone: 'bad', alert: true }, ( reuse.data && reuse.data.message ) || __( 'The look-up failed.', 'magnero-seo' ) );
		}
		if ( reuse.phase !== 'done' || ! reuse.data ) {
			return null;
		}
		if ( reuse.data.state !== 'ok' ) {
			return el( 'p', { className: 'me-help' }, __( 'There is nothing to look up: this post has no stored focus keyphrase, or you may not see this.', 'magnero-seo' ) );
		}

		var matches = reuse.data.matches || [];

		return el(
			'div',
			{ className: 'me-reuse' },
			matches.length
				? el(
					'ul',
					{ className : 'me-list' },
					matches.map(
						function ( match ) {
							return el( 'li', { key: match.id }, match.title === '' ? __( '(no title)', 'magnero-seo' ) : match.title, ' ', el( Badge, null, match.public ? __( 'Public', 'magnero-seo' ) : match.status ) );
						}
					)
				)
				: el( 'p', { className: 'me-help' }, reuse.data.complete ? __( 'No other page that you may see uses this focus keyphrase.', 'magnero-seo' ) : __( 'No other page was found, but the look-up did not cover every page, so this does not say that no other page uses it.', 'magnero-seo' ) ),
			matches.length && ! reuse.data.complete ? el( 'p', { className : 'me-help' }, __( 'The look-up did not cover every page: there may be more.', 'magnero-seo' ) ) : null
		);
	}

	/* What the analysis watch is doing or did, in words: it never says more than the watch knows (it counts reads, it does not know how long the server's job takes). */
	function WatchStatus( props ) {
		var watch = props.state.watch;

		if ( ! watch ) {
			return null;
		}

		if ( watch.phase === 'waiting' ) {
			return el(
				'p',
				{ className: 'me-help', role: 'status' },
				sprintf( __( 'A new analysis was asked for and runs in the background. While this sidebar is open and this tab is visible it looks for the result by itself (checked %1$d of at most %2$d times).', 'magnero-seo' ), watch.checks, REFRESH.maxChecks ),
				' ',
				el(
					Button,
					{ small: true, quiet: true, onClick: function () {
						endWatch( 'stopped' );
						speak( __( 'Automatic checking stopped.', 'magnero-seo' ) );
					} },
					__( 'Stop checking', 'magnero-seo' )
				)
			);
		}
		if ( watch.phase === 'updated' ) {
			return el( Notice, null, __( 'The stored analysis was updated. The score and the checks below are the new result.', 'magnero-seo' ) );
		}
		if ( watch.phase === 'gave_up' ) {
			return el( Notice, { tone: 'warn' }, __( 'The stored analysis has not changed yet. It runs in the background and can take longer; automatic checking has stopped. Use Refresh to look again.', 'magnero-seo' ) );
		}
		if ( watch.phase === 'failed' ) {
			return el( Notice, { tone: 'warn' }, __( 'Automatic checking stopped after reads that failed.', 'magnero-seo' ), watch.message ? ' ' + watch.message : '', ' ', __( 'Use Refresh to try again.', 'magnero-seo' ) );
		}

		return null;
	}

	function ChecksSection( props ) {
		var state     = props.state;
		var analysis  = partOf( state, 'analysis' );
		var onlyState = useState( false );
		var only      = onlyState[ 0 ];
		var focus     = partOf( state, 'focus' );

		if ( ! analysis || analysis.state !== 'ok' ) {
			return el( Section, { id: 'magneroseo-h-checks', title: __( 'Checks', 'magnero-seo' ) }, el( PartCard, { kind: analysis ? analysis.state : 'missing' } ) );
		}

		var result = analysis.result;

		return el(
			Section,
			{
				id: 'magneroseo-h-checks',
				title: __( 'Checks', 'magnero-seo' ),
				aside: el( Button, { small: true, quiet: true, icon: 'refresh', busy: state.refreshing, disabled: state.refreshing, onClick: load }, __( 'Refresh', 'magnero-seo' ) )
			},
			el( WatchStatus, { state: state } ),
			! analysis.eligible ? el( Notice, { tone : 'warn' }, analysis.reason, ' ', __( 'Only published posts without a password are analysed.', 'magnero-seo' ) ) : null,
			! result ? el(
				'div',
				{ className : 'me-card' },
				icon( 'search', 22 ),
				el( 'h4', { className: 'me-h4' }, __( 'No stored analysis yet', 'magnero-seo' ) ),
				el( 'p', null, __( 'The sidebar shows only the stored result of the analysis; it never analyses in the browser. Save a focus keyphrase to ask for an analysis in the background, or ask an administrator to run the analysis job. No score is shown until there is one, and none is shown as 0 or 100.', 'magnero-seo' ) )
			) : el(
				Fragment,
				null,
				! result.has_score ? el( Notice, { tone : 'warn' }, __( 'No check counts for this post (every check was switched off by the analysis policy, or none applied), so there is no score.', 'magnero-seo' ) ) : null,
				result.stale ? el( Notice, { tone : 'warn' }, __( 'This result was made by older rules. It is replaced by the next analysis of the post.', 'magnero-seo' ) ) : null,
				result.policy === 'other' || result.policy === 'unrecorded' ? el( Notice, { tone : 'warn' }, __( 'This result was made under another analysis policy than the one in force now.', 'magnero-seo' ) ) : null,
				result.policy === 'unreadable' ? el( Notice, { tone : 'bad' }, __( 'The stored analysis policy cannot be read by this version, so no new analysis is made.', 'magnero-seo' ) ) : null,
				result.dependencies_changed === true ? el( Notice, { tone : 'warn' }, __( 'Something this text was rendered with has changed since the result was made (the theme, a plugin, WordPress or a shared item), so it may no longer describe the page.', 'magnero-seo' ) ) : null,
				result.coverage && result.coverage.reason !== '' ? el( Notice, { tone : 'warn' }, result.coverage.reason ) : null,
				result.disabled && result.disabled.length ? el( 'p', { className : 'me-help' }, sprintf( __( 'Switched off by the policy when this result was made: %s.', 'magnero-seo' ), result.disabled.join( ', ' ) ) ) : null,
				el(
					Check,
					{ id: 'magneroseo-f-only', checked: only, onChange: function ( checked ) {
						onlyState[ 1 ]( checked );
						speak( checked ? __( 'Only problems are shown.', 'magnero-seo' ) : __( 'All checks are shown.', 'magnero-seo' ) );
					} },
					__( 'Show only warnings and problems', 'magnero-seo' )
				),
				el(
					'div',
					{ className: 'me-groups' },
					result.groups.map(
						function ( group ) {
							var shown = group.findings.filter(
								function ( finding ) {
									return ! only || ( finding.status !== 'good' && finding.status !== 'info' );
								}
							);
							var bad   = group.findings.filter(
								function ( finding ) {
									return finding.status === 'warning' || finding.status === 'problem';
								}
							).length;

							return el(
								'details',
								{ key: group.id, className: 'me-group', open: bad > 0 },
								el(
									'summary',
									null,
									el( 'span', { className: 'me-group-name' }, group.name ),
									bad ? el( Badge, { tone : 'warn' }, sprintf( _n( '%d check to look at', '%d checks to look at', bad, 'magnero-seo' ), bad ) ) : el( Badge, { tone : 'good' }, __( 'All good', 'magnero-seo' ) ),
									icon( 'down', 16, 'me-chev' )
								),
								shown.length ? el(
									'ul',
									{ className : 'me-finds' },
									shown.map(
										function ( finding ) {
											var field = has( RULE_FIELD, finding.id ) ? RULE_FIELD[ finding.id ] : '';
											var block = field === '' ? blockFor( finding.id ) : null;
											var hint  = findingHint( finding, state, props.core );

											return el(
												'li',
												{ key: finding.id, className: 'me-find', 'data-status': finding.status },
												icon( STATUS_ICON[ finding.status ] || 'info', 16 ),
												el(
													'div',
													{ className: 'me-find-main' },
													el( 'p', { className: 'me-find-line' }, el( 'span', { className: 'me-find-word' }, finding.status_text ), ' ', finding.text ),
													hint !== '' ? el( 'p', { className : 'me-help' }, el( 'strong', null, __( 'What to do:', 'magnero-seo' ) ), ' ', hint ) : null,
													field !== '' ? el(
														Button,
														{ small : true, icon : 'edit', onClick : function () {
															props.onJump( field );
														} },
														field === 'keyword' ? __( 'Go to the keyphrase', 'magnero-seo' ) : __( 'Go to the field', 'magnero-seo' )
													) : null,
													block ? el(
														Button,
														{ small : true, icon : 'back', onClick : function () {
															selectBlock( block.clientId );
														} },
														__( 'Select the block', 'magnero-seo' )
													) : null
												)
											);
										}
									)
								) : el( 'p', { className: 'me-none' }, __( 'Nothing to look at in this group.', 'magnero-seo' ) )
							);
						}
					)
				)
			),
			focus && focus.state === 'ok' && focus.primary ? el(
				'div',
				{ className : 'me-reuse-box' },
				el( Button, { small: true, icon: 'search', disabled: state.reuse.phase === 'loading', onClick: loadReuse }, __( 'Check other pages that use this keyphrase', 'magnero-seo' ) ),
				el( ReuseList, { state: state } )
			) : null
		);
	}

	function GeneralTab( props ) {
		var state = props.state;
		var meta  = partOf( state, 'meta' );

		return el(
			Fragment,
			null,
			el( SiteIndexNotice, { state: state } ),
			el( Section, { id: 'magneroseo-h-score', title: __( 'Score', 'magnero-seo' ), className: 'is-compact is-plain' }, el( ScoreCard, { state: state, onJump: props.onJump } ) ),
			el( ReadabilitySection ),
			meta && meta.state !== 'ok' ? el( Section, { id : 'magneroseo-h-snip', title : __( 'Search result preview', 'magnero-seo' ) }, el( PartCard, { kind : meta.state, reason : meta.reason, box : 'meta' } ) ) : el( GoogleCard, { state : state, core : props.core, locked : props.locked } ),
			el( KeyphraseSection, { state: state, locked: props.locked } ),
			el( ChecksSection, { state: state, core: props.core, onJump: props.onJump } ),
			el( ScoreNote, { state: state } )
		);
	}

	/* ======================================================================================================
	 * Advanced: the canonical address, the visibility choices and the eight robots directives
	 * ====================================================================================================== */

	function inheritOptions( yes, no, fallback ) {
		return [ [ '', fallback || __( 'Default (the site decides)', 'magnero-seo' ) ], [ '1', yes ], [ '0', no ] ];
	}

	function directiveOptions() {
		return inheritOptions( __( 'Yes, restrict', 'magnero-seo' ), __( 'No, do not ask for it', 'magnero-seo' ), __( 'Not chosen (the site decides)', 'magnero-seo' ) );
	}

	function ModuleNotice( props ) {
		var module = props.state.remote.modules ? props.state.remote.modules[ props.id ] : null;

		if ( ! module || module.active ) {
			return null;
		}

		return el( Notice, { tone: 'warn' }, props.children );
	}

	/* Said at the top of the General, Advanced and Schema tabs while WordPress keeps the site out of search engines (Settings → Reading, or a host that forces it): the server reads the same fact every
	 * context of the product is made with, and then the page carries only noindex, nofollow, with no canonical address and no structured data, whatever is chosen here. Nothing is said when the server did
	 * not report it. The link opens the setting in a new tab (so that edits here are not left), and only for a person who may change it. */
	function SiteIndexNotice( props ) {
		var site = props.state.remote.site;

		if ( ! site || site.indexable !== false ) {
			return null;
		}

		return el(
			Notice,
			{ tone: 'warn' },
			el(
				'div',
				{ className: 'me-site-note' },
				el( 'p', null, __( 'This site is closed to search engines at the moment (Settings → Reading). The canonical address and schema are saved but not written to the page. The page is always noindex, nofollow, whatever you choose for index and follow; the advanced robots directives are still added.', 'magnero-seo' ) ),
				typeof site.reading_url === 'string' && site.reading_url !== ''
					? el( 'p', null, el( 'a', { href: site.reading_url, target: '_blank', rel: 'noopener noreferrer' }, __( 'Open Settings → Reading', 'magnero-seo' ) ) )
					: null
			)
		);
	}

	function AdvancedTab( props ) {
		var state        = props.state;
		var core         = props.core;
		var meta         = partOf( state, 'meta' );
		var robots       = partOf( state, 'robots' );
		var metaLocked   = props.locked || ! meta || meta.state !== 'ok' || classicLocked( 'meta' );
		var robotsLocked = props.locked || ! robots || robots.state !== 'ok' || classicLocked( 'meta' );
		var address      = core.ready && core.prefix !== null ? core.prefix + ( core.slug || core.generatedSlug ) + core.suffix : '';

		if ( ! meta || meta.state !== 'ok' ) {
			return el( Section, { id: 'magneroseo-h-adv', title: __( 'Advanced', 'magnero-seo' ) }, el( PartCard, { kind: meta ? meta.state : 'missing', reason : meta ? meta.reason : '', box : 'meta' } ) );
		}

		return el(
			Fragment,
			null,
			el( SiteIndexNotice, { state: state } ),
			el(
				Section,
				{ id: 'magneroseo-h-canon', title: __( 'Canonical address', 'magnero-seo' ) },
				el(
					MetaText,
					{
						state: state,
						field: 'canonical',
						label: __( 'Canonical URL', 'magnero-seo' ),
						type: 'url',
						inputMode: 'url',
						placeholder: address,
						disabled: metaLocked,
						help: __( 'An absolute http or https address. When empty, the address of the page itself is used (the grey example). The slug in the General tab does not change what you write here. It is only printed on the first page of content that may be indexed.', 'magnero-seo' )
					}
				)
			),
			el(
				Section,
				{ id: 'magneroseo-h-vis', title: __( 'Search visibility', 'magnero-seo' ) },
				el( ModuleNotice, { state: state, id: 'metadata' }, __( 'The metadata module is off: what you choose is kept but nothing is printed on the page until it is switched on.', 'magnero-seo' ) ),
				el(
					MetaSelect,
					{
						state: state,
						field: 'noindex',
						label: __( 'Visibility in search results', 'magnero-seo' ),
						options: inheritOptions( __( 'noindex: keep out of search results', 'magnero-seo' ), __( 'index: explicitly allow indexing', 'magnero-seo' ) ),
						disabled: metaLocked,
						help: __( 'The privacy of the site and content that is not public always stay noindex.', 'magnero-seo' )
					}
				),
				// Said next to the choice while it is the explicit "yes": it writes no word to the page, and says what it still does.
				fieldValue( state, 'noindex' ) === false ? el( 'p', { className: 'me-help me-note' }, __( 'index writes nothing to the page, because search engines index by default. It only matters when the post type says noindex: this page is then indexed anyway. A site-level noindex (Settings → Reading, or a global rule) still wins: the page stays noindex whatever you choose here.', 'magnero-seo' ) ) : null,
				el(
					MetaSelect,
					{
						state: state,
						field: 'nofollow',
						label: __( 'Following links', 'magnero-seo' ),
						options: inheritOptions( __( 'nofollow: do not follow links', 'magnero-seo' ), __( 'follow: explicitly allow following', 'magnero-seo' ) ),
						disabled: metaLocked
					}
				),
				fieldValue( state, 'nofollow' ) === false ? el( 'p', { className: 'me-help me-note' }, __( 'follow writes nothing to the page, because following links is the default. Choosing it changes nothing on its own.', 'magnero-seo' ) ) : null
			),
			el(
				Section,
				{ id: 'magneroseo-h-robots', title: __( 'Advanced robots directives', 'magnero-seo' ) },
				! robots || robots.state !== 'ok'
					? el( PartCard, { kind : robots ? robots.state : 'missing', reason : robots ? robots.reason : '', box : 'robots' } )
					: el(
						Fragment,
						null,
						el( ModuleNotice, { state: state, id: 'technical' }, __( 'The technical module is off: what you choose is kept but nothing is printed on the page until it is switched on.', 'magnero-seo' ) ),
						el(
							'div',
							{ className: 'me-grid-2' },
							[ [ 'robots_nosnippet', 'nosnippet' ], [ 'robots_noimageindex', 'noimageindex' ], [ 'robots_notranslate', 'notranslate' ], [ 'robots_noarchive', 'noarchive' ] ].map(
								function ( item ) {
									return el( MetaSelect, { key: item[ 0 ], state: state, field: item[ 0 ], label: item[ 1 ], options: directiveOptions(), disabled: robotsLocked } );
								}
							)
						),
						// With nosnippet in effect (chosen here, or already in the saved directives) the page writes neither of the two limits that only mean something without it: said where they are.
						fieldValue( state, 'robots_nosnippet' ) === true || ( ! fieldDirty( state, 'robots_nosnippet' ) && ( robots.tag || [] ).indexOf( 'nosnippet' ) >= 0 )
							? el( 'p', { className: 'me-help me-note' }, __( 'nosnippet is on, so max-snippet and max-video-preview mean nothing: they are not written to the page. What you typed in them stays saved.', 'magnero-seo' ) )
							: null,
						el( MetaText, { state: state, field: 'robots_max_snippet', label: 'max-snippet', inputMode: 'numeric', maxLength: LIM.robotsNumberChars, disabled: robotsLocked } ),
						el(
							MetaText,
							{
								state: state,
								field: 'robots_max_video_preview',
								label: 'max-video-preview',
								inputMode: 'numeric',
								maxLength: LIM.robotsNumberChars,
								disabled: robotsLocked,
								help: __( 'Empty: not chosen. -1: no limit. 0: none at all. 1 to 1000000: a limit.', 'magnero-seo' )
							}
						),
						el(
							MetaSelect,
							{
								state: state,
								field: 'robots_max_image_preview',
								label: 'max-image-preview',
								options: [ [ '', __( 'Not chosen (the site decides)', 'magnero-seo' ) ] ].concat(
									( ( cfg.robots && cfg.robots.imagePreviews ) || [] ).map(
										function ( word ) {
											return [ word, word ];
										}
									)
								),
							disabled: robotsLocked
							}
						),
						el(
							MetaText,
							{
								state: state,
								field: 'robots_unavailable_after',
								label: 'unavailable_after',
								placeholder: '2026-12-31T23:59:59Z',
								maxLength: LIM.robotsMomentChars,
								disabled: robotsLocked,
								help: __( 'Empty: not chosen. A date and time with its zone, for example 2026-12-31T23:59:59+02:00. It is stored as UTC.', 'magnero-seo' )
							}
						),
						el(
							'div',
							{ className: 'me-tagbox' },
							el( 'span', { className: 'me-tag-label' }, __( 'Saved directives of this page', 'magnero-seo' ) ),
							el( 'code', { className: 'me-code' }, savedDirectives( state, robots ).length ? savedDirectives( state, robots ).join( ', ' ) : __( 'None: the decision of the site applies.', 'magnero-seo' ) ),
							el( 'span', { className: 'me-help' }, __( 'This is the saved state, as the technical module would write it. It is updated after you save; the site and other plugins may add to the tag.', 'magnero-seo' ) )
						)
					)
			)
		);
	}

	/* ======================================================================================================
	 * Schema: the three choices of the page, the typed entries (any of the fourteen types, every field of
	 * the type) and the choice about the templates
	 * ====================================================================================================== */

	function getPath( root, path ) {
		var node = root;
		for ( var i = 0, pathCount = path.length; i < pathCount; i++ ) {
			if ( node === undefined || node === null ) {
				return undefined;
			}
			node = node[ path[ i ] ];
		}
		return node;
	}

	function setPath( root, path, value ) {
		var node = root;
		for ( var i = 0, lastStep = path.length - 1; i < lastStep; i++ ) {
			if ( node[ path[ i ] ] === undefined || node[ path[ i ] ] === null ) {
				node[ path[ i ] ] = typeof path[ i + 1 ] === 'number' ? [] : {};
			}
			node = node[ path[ i ] ];
		}
		node[ path[ path.length - 1 ] ] = value;
	}

	function visibilityLabel( choice ) {
		if ( choice === 'shortcode' ) {
			return __( 'The shortcode of this entry is in the content', 'magnero-seo' );
		}
		return choice === 'post_text' ? __( 'The same text is in the visible text of the post', 'magnero-seo' ) : __( 'Not compared with the page (written with a note)', 'magnero-seo' );
	}

	function listHint( spec ) {
		var bits = [];
		if ( spec.max_items ) {
			bits.push( sprintf( __( 'at most %d', 'magnero-seo' ), spec.max_items ) );
		}
		if ( spec.min_items ) {
			bits.push( sprintf( __( 'at least %d', 'magnero-seo' ), spec.min_items ) );
		}
		return bits.join( ', ' );
	}

	function FieldEditor( props ) {
		var spec     = props.spec;
		var path     = props.path;
		var id       = props.idBase + '-' + path.join( '-' );
		var value    = getPath( props.root, path );
		var label    = spec.label;
		var req      = ! ! spec.required;
		var disabled = props.disabled;

		function set( next ) {
			props.set( path, next );
		}

		if ( spec.kind === 'object' ) {
			return el(
				'fieldset',
				{ className: 'me-fieldset' },
				el( 'legend', null, label, req ? el( 'span', { className : 'me-req', 'aria-hidden' : 'true' }, ' *' ) : null ),
				( spec.fields || [] ).map(
					function ( sub ) {
						return el( FieldEditor, { key: sub.name, spec: sub, path: path.concat( [ sub.name ] ), root: props.root, set: props.set, idBase: props.idBase, disabled: disabled } );
					}
				),
				spec.one_of && spec.one_of.length ? el( 'p', { className : 'me-help' }, sprintf( __( 'Give at least one of: %s.', 'magnero-seo' ), spec.one_of.join( ', ' ) ) ) : null
			);
		}

		if ( spec.kind === 'list' && spec.item && spec.item.kind === 'object' ) {
			var rows = Array.isArray( value ) ? value : [];
			var max  = spec.max_items || 100;

			return el(
				'fieldset',
				{ className: 'me-fieldset' },
				el( 'legend', null, label, req ? el( 'span', { className : 'me-req', 'aria-hidden' : 'true' }, ' *' ) : null, listHint( spec ) !== '' ? el( 'span', { className : 'me-legend-hint' }, ' (' + listHint( spec ) + ')' ) : null ),
				rows.map(
					function ( row, index ) {
						function move( by ) {
								var next = rows.slice();
								var item = next.splice( index, 1 )[ 0 ];
								next.splice( index + by, 0, item );
								set( next );
						}

						return el(
							'div',
							{ key: index, className: 'me-rep' },
							el(
								'div',
								{ className: 'me-rep-head' },
								el( 'strong', null, sprintf( __( 'Item %d', 'magnero-seo' ), index + 1 ) ),
								el(
									'span',
									{ className: 'me-rep-actions' },
									el(
										Button,
										{ small: true, quiet: true, icon: 'up', disabled: disabled || index === 0, label: sprintf( __( 'Move item %d up', 'magnero-seo' ), index + 1 ), onClick: function () {
											move( -1 );
										} }
									),
									el(
										Button,
										{ small: true, quiet: true, icon: 'down', disabled: disabled || index === rows.length - 1, label: sprintf( __( 'Move item %d down', 'magnero-seo' ), index + 1 ), onClick: function () {
											move( 1 );
										} }
									),
									el(
										Button,
										{ small: true, quiet: true, icon: 'trash', disabled: disabled, label: sprintf( __( 'Remove item %d', 'magnero-seo' ), index + 1 ), onClick: function () {
											set(
												rows.filter(
													function ( other, at ) {
														return at !== index;
													}
												)
											);
										} }
									)
								)
							),
							( spec.item.fields || [] ).map(
								function ( sub ) {
									return el( FieldEditor, { key: sub.name, spec: sub, path: path.concat( [ index, sub.name ] ), root: props.root, set: props.set, idBase: props.idBase, disabled: disabled } );
								}
							)
						);
					}
				),
				el(
					Button,
					{ small: true, icon: 'add', disabled: disabled || rows.length >= max, onClick: function () {
						set( rows.concat( [ emptyObject( spec.item.fields || [] ) ] ) );
					} },
					__( 'Add an item', 'magnero-seo' )
				)
			);
		}

		if ( spec.kind === 'list' ) {
			var lines = Array.isArray( value ) ? value.join( '\n' ) : ( typeof value === 'string' ? value : '' );

			return el(
				TextArea,
				{
					id: id,
					label: label,
					required: req,
					rows: 3,
					value: lines,
					disabled: disabled,
					help: sprintf( __( 'One per line%s.', 'magnero-seo' ), listHint( spec ) !== '' ? ', ' + listHint( spec ) : '' ),
					onChange: set
				}
			);
		}

		if ( spec.kind === 'bool' ) {
			return el( Check, { id: id, checked: value === true, disabled: disabled, onChange: set }, label );
		}

		if ( spec.kind === 'enum' || spec.kind === 'currency' ) {
			var allowed = spec.kind === 'enum' ? ( spec.of || [] ) : ( cfg.schema.currencies || [] );
			var words   = allowed.slice();
			var current = typeof value === 'string' ? value : '';

			if ( current !== '' && words.indexOf( current ) < 0 ) {
				words.push( current );
			}

			return el(
				SelectInput,
				{
					id: id,
					label: label,
					required: req,
					value: current,
					disabled: disabled,
					options: [ [ '', DASH ] ].concat(
						words.map(
							function ( word ) {
								return [ word, spec.kind === 'enum' && typeof spec.name === 'string' && allowed.indexOf( word ) >= 0 ? choiceLabel( spec.name, word ) : word ];
							}
						)
					),
				onChange: set
				}
			);
		}

		if ( spec.kind === 'longtext' ) {
			return el( TextArea, { id: id, label: label, required: req, rows: 3, value: typeof value === 'string' ? value : '', maxLength : spec.max, disabled : disabled, onChange : set } );
		}

		var type = 'text';
		var mode;
		var placeholder;

		if ( spec.kind === 'url' ) {
			type = 'url';
			mode = 'url';
		} else if ( spec.kind === 'date' ) {
			type = 'date';
		} else if ( spec.kind === 'price' || spec.kind === 'decimal' ) {
			mode        = 'decimal';
			placeholder = spec.kind === 'price' ? '19.90' : undefined;
		} else if ( spec.kind === 'int' ) {
			mode = 'numeric';
		} else if ( spec.kind === 'datetime' || spec.kind === 'when' ) {
			placeholder = '2026-10-13T09:00:00+03:00';
		} else if ( spec.kind === 'duration' ) {
			placeholder = 'PT30M';
		} else if ( spec.kind === 'time' ) {
			placeholder = '09:00';
		}

		return el(
			TextInput,
			{
				id: id,
				label: label,
				required: req,
				type: type,
				inputMode: mode,
				placeholder: placeholder,
				value: value === undefined || value === null ? '' : String( value ),
				maxLength: spec.kind === 'text' ? spec.max : undefined,
				disabled: disabled,
				onChange: set
			}
		);
	}

	function EntryCard( props ) {
		var row         = props.row;
		var entry       = row.entry;
		var spec        = typeSpec( entry.type );
		var state       = props.state;
		var removed     = row.status === 'removed';
		var disabled    = props.disabled || removed;
		var missing     = missingOf( entry );
		var markup      = markupOf( entry );
		var issues      = entryIssues( state, row.key );
		var part        = partOf( state, 'schema' );
		var diagnostics = row.id !== '' && part && part.saved && part.saved.state === 'ok' ? ( part.saved.diagnostics || [] ).filter(
			function ( item ) {
				return item && item.entry === row.id;
			}
		) : [];
		var bodyId      = 'magneroseo-entry-' + row.key;
		var tone        = 'good';
		var word        = __( 'Ready', 'magnero-seo' );

		if ( ! spec ) {
			return null;
		}

		if ( removed ) {
			tone = 'bad';
			word = __( 'Removed when saved', 'magnero-seo' );
		} else if ( ! entry.enabled ) {
			tone = '';
			word = __( 'Off', 'magnero-seo' );
		} else if ( markup.length ) {
			tone = 'bad';
			word = __( 'Remove HTML', 'magnero-seo' );
		} else if ( missing.length ) {
			tone = 'warn';
			word = sprintf( __( 'Missing %d', 'magnero-seo' ), missing.length );
		}

		function set( path, value ) {
			updateEntry(
				row.key,
				function ( draft ) {
					if ( ! draft.fields || Array.isArray( draft.fields ) ) {
						draft.fields = {};
					}
					setPath( draft.fields, path, value );
				}
			);
		}

		return el(
			'article',
			{ className: cx( 'me-entry', removed && 'is-removed' ) },
			el(
				'div',
				{ className: 'me-entry-head' },
				el(
					'button',
					{
						type: 'button',
						className: 'me-entry-toggle',
						'aria-expanded': props.open ? 'true' : 'false',
						'aria-controls': bodyId,
						onClick: props.onToggle
					},
					el( 'span', { className: 'me-entry-name' }, spec.label ),
					row.id !== '' ? el( 'span', { className : 'me-entry-id' }, row.id ) : el( 'span', { className : 'me-entry-id' }, __( 'new', 'magnero-seo' ) ),
					el( Badge, { tone: tone }, word ),
					icon( 'down', 16, 'me-chev' )
				)
			),
			props.open ? el(
				'div',
				{ className : 'me-entry-body', id : bodyId },
				markup.length && entry.enabled && ! removed ? el(
					Notice,
					{ tone : 'bad' },
					__( 'Plain text only: remove the HTML tags from these fields before saving.', 'magnero-seo' ),
					el(
						'ul',
						{ className : 'me-list' },
						markup.map(
							function ( where, index ) {
								return el( 'li', { key: index }, where );
							}
						)
					)
				) : null,
				issues.length ? el(
					Notice,
					{ tone : 'bad', alert : true },
					el(
						'ul',
						{ className : 'me-list' },
						issues.map(
							function ( issue, index ) {
								var where = pathLabel( spec, issue.path );

								return el( 'li', { key: index }, where !== '' ? el( 'strong', null, where + ': ' ) : null, issue.text );
							}
						)
					)
				) : null,
				el(
					Check,
					{ id: bodyId + '-on', checked: entry.enabled, disabled: disabled, onChange: function ( checked ) {
						updateEntry(
							row.key,
							function ( draft ) {
								draft.enabled = checked;
							}
						);
					} },
					__( 'Write this entry as structured data', 'magnero-seo' )
				),
				missing.length && entry.enabled ? el( 'p', { className : 'me-help' }, sprintf( __( 'Not written yet: still missing %s.', 'magnero-seo' ), missing.join( ', ' ) ) ) : null,
				el( 'p', { className: 'me-help' }, __( 'The fields and minimums are the local rules of Magnero SEO, not those of a search engine. An entry that meets them promises no search appearance.', 'magnero-seo' ) ),
				( spec.fields || [] ).map(
					function ( field ) {
						return el( FieldEditor, { key: field.name, spec: field, path: [ field.name ], root: entry.fields || {}, set: set, idBase: bodyId + '-f', disabled: disabled } );
					}
				),
				el(
					SelectInput,
					{
						id: bodyId + '-vis',
						label: __( 'Visible on the page', 'magnero-seo' ),
						value: entry.visibility || spec.visibility_default || 'none',
						disabled: disabled,
						options: ( spec.visibility_choices || [ 'none' ] ).map(
							function ( choice ) {
								return [ choice, visibilityLabel( choice ) ];
							}
						),
					help: spec.content ? __( 'This type is written only when its content is shown on the page.', 'magnero-seo' ) : undefined,
					onChange: function ( choice ) {
						updateEntry(
							row.key,
							function ( draft ) {
								draft.visibility = choice;
							}
						);
					}
					}
				),
				row.id !== ''
					? el( 'p', { className : 'me-help' }, __( 'Shortcode to paste in the content:', 'magnero-seo' ), ' ', el( 'code', { className : 'me-code' }, '[' + cfg.schema.shortcode + ' id="' + row.id + '"]' ), ' ', __( 'It prints this entry for visitors. An offer (price, currency, availability) is written only through the shortcode.', 'magnero-seo' ) )
					: el( 'p', { className: 'me-help' }, __( 'The entry gets its identifier, and with it its shortcode, when it is saved.', 'magnero-seo' ) ),
				diagnostics.length ? el(
					'div',
					{ className : 'me-diag' },
					el( 'p', { className: 'me-help' }, __( 'What was left out or noted when this entry was last saved:', 'magnero-seo' ) ),
					el(
						'ul',
						{ className: 'me-list' },
						diagnostics.map(
							function ( item, index ) {
								// The sentence of the note, with the label of its field; the internal code of the note is not shown.
								var where = item.field ? pathLabel( spec, 'fields.' + String( item.field ) ) : '';

								return el( 'li', { key: index }, where !== '' ? el( 'strong', null, where + ': ' ) : null, String( item.message || '' ) );
							}
						)
					)
				) : null,
				removed
					? el(
						Button,
						{ small : true, icon : 'refresh', onClick : function () {
							removeEntry( row.key, true );
						} },
						__( 'Keep this entry', 'magnero-seo' )
					)
					: el(
						Button,
						{ small: true, danger: true, icon: 'trash', disabled: props.disabled, onClick: function () {
							removeEntry( row.key, false );
							speak( row.status === 'new' ? __( 'The new entry was dropped.', 'magnero-seo' ) : __( 'The entry will be removed when you save.', 'magnero-seo' ) );
						} },
						row.status === 'new' ? __( 'Drop this entry', 'magnero-seo' ) : __( 'Remove this entry when I save', 'magnero-seo' )
					)
			) : null
		);
	}

	function AddEntryDialog( props ) {
		var choice = useState( '' );
		var error  = useState( '' );
		var types  = ( cfg.schema && cfg.schema.types ) || [];

		function confirm() {
			if ( choice[ 0 ] === '' ) {
				error[ 1 ]( __( 'Choose a type.', 'magnero-seo' ) );
				return;
			}
			props.onAdd( choice[ 0 ] );
		}

		return el(
			Modal,
			{ title: __( 'Add a schema entry', 'magnero-seo' ), onRequestClose: props.onClose, className: 'magneroseo-modal' },
			el(
				'div',
				{ className: 'magneroseo-editor me-modal-body' },
				el( 'p', { className: 'me-help' }, sprintf( __( 'The entry is added with empty fields for you to fill in. A post takes at most %d entries.', 'magnero-seo' ), ( cfg.schema && cfg.schema.maxEntries ) || 16 ) ),
				el(
					'fieldset',
					{ className: 'me-fieldset' },
					el( 'legend', null, __( 'Choose a type', 'magnero-seo' ) ),
					el(
						'div',
						{ className: 'me-type-grid' },
						types.map(
							function ( spec ) {
								return el(
									'label',
									{ key: spec.type, className: 'me-type' },
									el(
										'input',
										{ type: 'radio', name: 'magneroseo-new-type', value: spec.type, checked: choice[ 0 ] === spec.type, onChange: function () {
											choice[ 1 ]( spec.type );
											error[ 1 ]( '' );
										} }
									),
									el( 'strong', null, spec.label ),
									// The technical name only when the label says something else (a translated label): "Product / Product" said one word twice.
									spec.label !== spec.type ? el( 'span', null, spec.type ) : null
								);
							}
						)
					)
				),
				error[ 0 ] ? el( 'p', { className : 'me-error', role : 'alert' }, error[ 0 ] ) : null,
				el(
					'div',
					{ className: 'me-dialog-foot' },
					el( Button, { onClick: props.onClose }, __( 'Cancel', 'magnero-seo' ) ),
					el( Button, { primary: true, onClick: confirm }, __( 'Add the entry', 'magnero-seo' ) )
				)
			)
		);
	}

	function SavedResult( props ) {
		var saved = props.saved;

		if ( ! saved || saved.state !== 'ok' ) {
			return null;
		}

		var nodes = saved.nodes || [];

		return el(
			'div',
			{ className: 'me-saved' },
			el( 'h4', { className: 'me-h4' }, __( 'What the saved entries write', 'magnero-seo' ) ),
			saved.public === false ? el( 'p', { className : 'me-help' }, __( 'This post is not public, so nothing is printed on the site until it is.', 'magnero-seo' ) ) : null,
			nodes.length
				? el(
					'details',
					{ className : 'me-details' },
					el( 'summary', null, el( 'span', null, sprintf( _n( '%d advanced node would be written', '%d advanced nodes would be written', nodes.length, 'magnero-seo' ), nodes.length ) ), icon( 'down', 15, 'me-chev' ) ),
					el( 'pre', { className: 'me-pre' }, JSON.stringify( nodes, null, 2 ) )
				)
				: el( 'p', { className: 'me-help' }, __( 'No advanced node would be written for this post.', 'magnero-seo' ) ),
			( saved.notes || [] ).map(
				function ( note, index ) {
					return el( 'p', { key: index, className: 'me-help' }, String( note ) );
				}
			)
		);
	}

	function SchemaTab( props ) {
		var state      = props.state;
		var meta       = partOf( state, 'meta' );
		var schema     = partOf( state, 'schema' );
		var openState  = useState( {} );
		var dialog     = useState( false );
		var metaLocked = props.locked || ! meta || meta.state !== 'ok' || classicLocked( 'meta' );
		var rows       = schemaRows( state );
		var max        = ( cfg.schema && cfg.schema.maxEntries ) || 16;
		var live       = rows.filter(
			function ( row ) {
				return row.status !== 'removed';
			}
		).length;
		var templates  = schema && schema.state === 'ok' ? ( state.edits.schema.templates !== null ? state.edits.schema.templates : schema.templates ) : 'inherit';
		var locked     = props.locked || ! schema || schema.state !== 'ok' || classicLocked( 'schema' );

		function toggle( key ) {
			var next    = Object.assign( {}, openState[ 0 ] );
			next[ key ] = ! next[ key ];
			openState[ 1 ]( next );
		}

		return el(
			Fragment,
			null,
			el( SiteIndexNotice, { state: state } ),
			el( ModuleNotice, { state: state, id: 'schema' }, __( 'The Schema module is off, so nothing is printed on the site. You can still prepare choices and entries here; they are kept.', 'magnero-seo' ) ),
			el(
				Section,
				{ id: 'magneroseo-h-pageschema', title: __( 'Page schema', 'magnero-seo' ) },
				! meta || meta.state !== 'ok'
					? el( PartCard, { kind : meta ? meta.state : 'missing', reason : meta ? meta.reason : '', box : 'meta' } )
					: el(
						Fragment,
						null,
						el(
							MetaSelect,
							{
								state: state,
								field: 'schema_page',
								label: __( 'Page type', 'magnero-seo' ),
								options: [ [ '', __( 'Default', 'magnero-seo' ) ] ].concat(
									( cfg.schema.pageTypes || [] ).map(
										function ( word ) {
											return [ word, choiceLabel( 'schema_page', word ) ];
										}
									)
								),
							disabled: metaLocked
							}
						),
						el(
							MetaSelect,
							{
								state: state,
								field: 'schema_article',
								label: __( 'Article type', 'magnero-seo' ),
								options: [ [ '', __( 'Default', 'magnero-seo' ) ] ].concat(
									( cfg.schema.articleTypes || [] ).map(
										function ( word ) {
											return [ word, choiceLabel( 'schema_article', word, word === 'none' ? __( 'Write no article (the page only)', 'magnero-seo' ) : word ) ];
										}
									)
								),
							disabled: metaLocked,
							help: __( 'The article type applies to standard posts.', 'magnero-seo' )
							}
						),
						el(
							MetaSelect,
							{
								state: state,
								field: 'schema_breadcrumb',
								label: __( 'Breadcrumb trail (BreadcrumbList)', 'magnero-seo' ),
								options: inheritOptions( __( 'Yes, write it', 'magnero-seo' ), __( 'No, do not write it', 'magnero-seo' ), __( 'Default (the site decides)', 'magnero-seo' ) ),
								disabled: metaLocked
							}
						)
					)
			),
			el(
				Section,
				{
					id: 'magneroseo-h-entries',
					title: __( 'Additional schema entries', 'magnero-seo' ),
					aside: schema && schema.state === 'ok' ? el( 'span', { className : 'me-help' }, sprintf( __( '%1$d / %2$d entries', 'magnero-seo' ), live, max ) ) : null
				},
				! schema || schema.state !== 'ok'
				? el( PartCard, { kind : schema ? schema.state : 'missing', reason : schema ? schema.reason : '', box : 'schema' } )
				: el(
					Fragment,
					null,
					el( 'p', { className: 'me-help' }, __( 'An entry is written when its content is visible on the page: by its shortcode, or by the same text in the visible text of the post. FAQ, HowTo and Recipe content must be visible; an offer (price, stock) is written only through the shortcode. Fields marked * are required.', 'magnero-seo' ) ),
					el(
						'div',
						{ className: 'me-entries' },
						rows.length ? rows.map(
							function ( row ) {
								return el(
									EntryCard,
									{ key: row.key, row: row, state: state, disabled: props.locked || classicLocked( 'schema' ), open: openState[ 0 ][ row.key ] === true || ( row.status === 'new' && openState[ 0 ][ row.key ] !== false ), onToggle: function () {
										toggle( row.key );
									} }
								);
							}
						) : el(
							'p',
							{ className: 'me-help' },
							__( 'There is no entry yet. Use "Add an entry" and choose a type.', 'magnero-seo' )
						)
					),
					el(
						Button,
						{ icon: 'add', disabled: locked || live >= max, onClick: function () {
							dialog[ 1 ]( true );
						} },
						__( 'Add an entry', 'magnero-seo' )
					),
					live >= max ? el( 'p', { className : 'me-help', role : 'status' }, sprintf( __( 'This post has the most entries it takes (%d). Remove one to add another.', 'magnero-seo' ), max ) ) : null,
					el(
						'fieldset',
						{ className: 'me-fieldset' },
						el( 'legend', null, __( 'Templates', 'magnero-seo' ) ),
						[ [ 'inherit', __( 'Use the schema templates that apply to this post', 'magnero-seo' ) ], [ 'off', __( 'Ignore every template on this post', 'magnero-seo' ) ] ].map(
							function ( item ) {
								return el(
									'label',
									{ key: item[ 0 ], className: 'me-check' },
									el(
										'input',
										{ type: 'radio', name: 'magneroseo-templates', value: item[ 0 ], checked: templates === item[ 0 ], disabled: locked, onChange: function () {
											setTemplates( item[ 0 ] );
										} }
									),
									el( 'span', null, item[ 1 ] )
								);
							}
						),
						el( 'p', { className: 'me-help' }, __( 'An entry of this post replaces the template entries of the same type. Templates are managed on the Schema screen.', 'magnero-seo' ) )
					),
					el( SavedResult, { saved: schema.saved } ),
					problemFor( state, 'schema.changes' ) !== '' ? el( 'p', { className : 'me-error', role : 'alert' }, problemFor( state, 'schema.changes' ) ) : null
				)
			),
			dialog[ 0 ] ? el(
				AddEntryDialog,
				{
					onClose: function () {
						dialog[ 1 ]( false );
					},
					onAdd: function ( type ) {
						var key = addEntry( type );
						dialog[ 1 ]( false );

						if ( key ) {
							var next    = Object.assign( {}, openState[ 0 ] );
							next[ key ] = true;
							openState[ 1 ]( next );
							speak( __( 'The entry was added. Fill in its fields and save.', 'magnero-seo' ) );
						}
					}
				}
			) : null
		);
	}

	/* ======================================================================================================
	 * Social: the share preview, the Open Graph and X fields, the media library and the image the policy chose
	 * ====================================================================================================== */

	/* Addresses of images that the media library itself handed over in this session: only those (and the ones the server confirmed) are drawn, never an address that was only typed. */
	var trusted = {};

	var SOURCE_WORDS = {
		og_image: function () {
			return __( 'the Open Graph image of this post', 'magnero-seo' );
		},
		twitter_image: function () {
			return __( 'the Twitter image of this post', 'magnero-seo' );
		},
		featured: function () {
			return __( 'the featured image', 'magnero-seo' );
		},
		content: function () {
			return __( 'an image of the content', 'magnero-seo' );
		},
		default: function () {
			return __( 'the default image of the site', 'magnero-seo' );
		}
	};

	var REASON_WORDS = {
		invalid_url: function () {
			return __( 'the address is not valid', 'magnero-seo' );
		},
		not_media: function () {
			return __( 'it is not an image of the media library', 'magnero-seo' );
		},
		not_public: function () {
			return __( 'it is not public', 'magnero-seo' );
		},
		no_metadata: function () {
			return __( 'the library has no size for it', 'magnero-seo' );
		},
		inconsistent: function () {
			return __( 'the library facts do not agree', 'magnero-seo' );
		},
		type_unsupported: function () {
			return __( 'its type is not JPEG, PNG, WebP or GIF', 'magnero-seo' );
		},
		too_small: function () {
			return __( 'it is smaller than 200 x 200 pixels', 'magnero-seo' );
		}
	};

	function sourceWord( source ) {
		return has( SOURCE_WORDS, source ) ? SOURCE_WORDS[ source ]() : String( source );
	}

	function previewImage( state, platform ) {
		var social = partOf( state, 'social' );
		var og     = fieldValue( state, 'og_image' );
		var tw     = fieldValue( state, 'twitter_image' );
		var url    = platform === 'x' ? ( isBlank( tw ) ? og : tw ) : og;
		var known  = social && social.state === 'ok' ? [ social.open_graph, social.twitter ] : [];
		var chosen = social && social.state === 'ok' ? ( platform === 'x' ? social.twitter : social.open_graph ) : null;

		url = isBlank( url ) ? '' : String( url ).trim();

		if ( url !== '' ) {
			var confirmed = known.some(
				function ( item ) {
					return item && item.url === url;
				}
			);
			return confirmed || has( trusted, url ) ? { kind : 'image', url : url } : { kind : 'unchecked' };
		}

		if ( chosen && ! fieldDirty( state, 'og_image' ) && ! fieldDirty( state, 'twitter_image' ) ) {
			return { kind: 'fallback', url: chosen.url };
		}

		return social && social.state === 'ok' ? { kind : 'none' } : { kind : 'unknown' };
	}

	function MediaChoice( props ) {
		var blockEditor      = wpGlobal.blockEditor || {};
		var MediaUpload      = blockEditor.MediaUpload;
		var MediaUploadCheck = blockEditor.MediaUploadCheck;

		if ( ! cfg.media || ! cfg.media.canUpload || ! MediaUpload ) {
			return el( 'p', { className: 'me-help' }, __( 'The media library is not available to your account here. Paste the address of an image of the library instead.', 'magnero-seo' ) );
		}

		var button = el(
			MediaUpload,
			{
				allowedTypes: [ 'image' ],
				onSelect: function ( media ) {
					if ( media && typeof media.url === 'string' && media.url !== '' ) {
						trusted[ media.url ] = true;
						props.onSelect( media.url );
						speak( __( 'The image address was filled in from the media library.', 'magnero-seo' ) );
					}
				},
				render: function ( control ) {
					return el( Button, { small: true, icon: 'image', disabled: props.disabled, onClick: control.open }, __( 'Choose from the media library', 'magnero-seo' ) );
				}
			}
		);

		return MediaUploadCheck ? el( MediaUploadCheck, { fallback : el( 'p', { className : 'me-help' }, __( 'You may not upload or choose media with this account.', 'magnero-seo' ) ) }, button ) : button;
	}

	function ImageField( props ) {
		var field = props.field;
		var value = fieldValue( props.state, field );

		return el(
			'div',
			{ className: 'me-image-field' },
			el(
				MetaText,
				{
					state: props.state,
					field: field,
					label: props.label,
					type: 'url',
					inputMode: 'url',
					disabled: props.disabled,
					help: props.help
				}
			),
			el(
				'div',
				{ className: 'me-row' },
				el(
					MediaChoice,
					{ disabled: props.disabled, onSelect: function ( url ) {
						setField( field, url );
					} }
				),
				! isBlank( value ) ? el(
					Button,
					{ small : true, quiet : true, icon : 'cancel', disabled : props.disabled, onClick : function () {
						setField( field, '' );
					} },
					__( 'Clear', 'magnero-seo' )
				) : null
			)
		);
	}

	function SharePreview( props ) {
		var state          = props.state;
		var core           = props.core;
		var platform       = props.platform;
		var site           = state.remote.site;
		var facts          = snippetFacts( state, core );
		var seoTitle       = analyseField( 'title', fieldValue( state, 'title' ), state, core, 'desktop' ).full;
		var seoDescription = analyseField( 'description', fieldValue( state, 'description' ), state, core, 'desktop' ).full;

		function text( field, fallback ) {
			var raw = fieldValue( state, field );
			return isBlank( raw ) || String( raw ).trim() === '' ? fallback : resolveTemplate( String( raw ), facts );
		}

		var ogTitle       = text( 'og_title', seoTitle );
		var ogDescription = text( 'og_description', seoDescription );
		var title         = platform === 'x' ? text( 'twitter_title', ogTitle ) : ogTitle;
		var description   = platform === 'x' ? text( 'twitter_description', ogDescription ) : ogDescription;
		var image         = previewImage( state, platform );
		var art;

		if ( image.kind === 'image' || image.kind === 'fallback' ) {
			art = el( 'img', { className: 'me-soc-img', src: image.url, alt: '', loading: 'lazy', referrerPolicy: 'no-referrer' } );
		} else {
			art = el(
				'span',
				{ className: 'me-soc-art-text' },
				icon( 'image', 26 ),
				image.kind === 'unchecked' ? __( 'The address is not drawn until it is saved and checked against the media library.', 'magnero-seo' )
					: ( image.kind === 'none' ? __( 'No usable image: the policy found none in the post or the site.', 'magnero-seo' ) : __( 'The image is shown once the data is read.', 'magnero-seo' ) )
			);
		}

		return el(
			'div',
			{ className: 'me-soc', 'data-platform': platform },
			el( 'div', { className: cx( 'me-soc-art', image.kind !== 'image' && image.kind !== 'fallback' && 'is-empty' ) }, art ),
			el(
				'div',
				{ className: 'me-soc-copy' },
				el( 'p', { className: 'me-soc-domain' }, platform === 'x' ? site.host : site.host.toUpperCase() ),
				el( 'p', { className: 'me-soc-title' }, title === '' ? DASH : title ),
				el( 'p', { className: 'me-soc-desc' }, description === '' ? DASH : description )
			)
		);
	}

	function ChosenImages( props ) {
		var social = partOf( props.state, 'social' );

		if ( ! social || social.state !== 'ok' ) {
			return null;
		}

		var chain    = props.platform === 'x' ? social.report.twitter : social.report.open_graph;
		var chosen   = chain && chain.selected ? sourceWord( chain.selected ) : null;
		var rejected = ( chain && chain.candidates ? chain.candidates : [] ).filter(
			function ( step ) {
				return step.status === 'rejected';
			}
		);

		return el(
			'div',
			{ className: 'me-chosen' },
			el( 'p', { className: 'me-help' }, chosen ? sprintf( __( 'Saved state: the image used is %s.', 'magnero-seo' ), chosen ) : __( 'Saved state: no usable image was found, so no image tag is printed.', 'magnero-seo' ) ),
			rejected.length ? el(
				'ul',
				{ className : 'me-list' },
				rejected.map(
					function ( step ) {
						return el( 'li', { key: step.source }, sprintf( __( '%1$s was not used: %2$s.', 'magnero-seo' ), sourceWord( step.source ), has( REASON_WORDS, step.reason ) ? REASON_WORDS[ step.reason ]() : String( step.reason ) ) );
					}
				)
			) : null,
			props.platform === 'x' && social.card ? el( 'p', { className : 'me-help' }, sprintf( __( 'Twitter card: %s.', 'magnero-seo' ), social.card ) ) : null,
			social.restricted ? el( 'p', { className : 'me-help' }, __( 'The post is not public, so only the default image of the site can be used until it is.', 'magnero-seo' ) ) : null
		);
	}

	function SocialTab( props ) {
		var state         = props.state;
		var meta          = partOf( state, 'meta' );
		var platformState = useState( 'facebook' );
		var platform      = platformState[ 0 ];
		var locked        = props.locked || ! meta || meta.state !== 'ok' || classicLocked( 'meta' );

		if ( ! meta || meta.state !== 'ok' ) {
			return el( Section, { id: 'magneroseo-h-soc', title: __( 'Share preview', 'magnero-seo' ) }, el( PartCard, { kind: meta ? meta.state : 'missing', reason : meta ? meta.reason : '', box : 'meta' } ) );
		}

		return el(
			Fragment,
			null,
			el( ModuleNotice, { state: state, id: 'social' }, __( 'The social module is off: what you write here is kept, but no Open Graph or Twitter tags are printed until it is switched on.', 'magnero-seo' ) ),
			el(
				Section,
				{
					id: 'magneroseo-h-soc',
					title: __( 'Share preview', 'magnero-seo' ),
					aside: el(
						'div',
						{ className: 'me-segmented', role: 'group', 'aria-label': __( 'Preview platform', 'magnero-seo' ) },
						[ [ 'facebook', 'Facebook' ], [ 'x', 'X' ] ].map(
							function ( item ) {
								return el(
									'button',
									{ key: item[ 0 ], type: 'button', 'aria-pressed': platform === item[ 0 ] ? 'true' : 'false', onClick : function () {
										platformState[ 1 ]( item[ 0 ] );
										speak( item[ 0 ] === 'x' ? __( 'X preview and fields', 'magnero-seo' ) : __( 'Facebook preview and fields', 'magnero-seo' ) );
									} },
									item[ 1 ]
								);
							}
						)
					)
				},
				el( SharePreview, { state: state, core: props.core, platform: platform } ),
				el( ChosenImages, { state: state, platform: platform } ),
				el( 'p', { className: 'me-help' }, __( 'The card is a drawing: the platforms draw their own cards, and the Twitter card type is chosen by the site. An empty field uses the next one: the Twitter fields use the Open Graph ones, and the Open Graph fields use the SEO title and the meta description.', 'magnero-seo' ) )
			),
			platform === 'facebook'
				? el(
					Section,
					{ id : 'magneroseo-h-og', title : __( 'Facebook: Open Graph', 'magnero-seo' ) },
					el( MetaText, { state: state, field: 'og_title', label: __( 'Open Graph title', 'magnero-seo' ), disabled: locked, help: __( 'Empty: the SEO title is used.', 'magnero-seo' ) } ),
					el( MetaText, { state: state, field: 'og_description', label: __( 'Open Graph description', 'magnero-seo' ), area: true, rows: 3, disabled: locked, help: __( 'Empty: the meta description is used.', 'magnero-seo' ) } ),
					el( ImageField, { state: state, field: 'og_image', label: __( 'Open Graph image address', 'magnero-seo' ), disabled: locked, help: __( 'The address of an image of the media library (JPEG, PNG, WebP or GIF, at least 200 x 200 pixels). If it cannot be used, the next available image is shown instead.', 'magnero-seo' ) } )
				)
				: el(
					Section,
					{ id: 'magneroseo-h-tw', title: __( 'X (Twitter) card', 'magnero-seo' ) },
					el( MetaText, { state: state, field: 'twitter_title', label: __( 'Twitter title', 'magnero-seo' ), disabled: locked, help: __( 'Empty: the Open Graph title is used.', 'magnero-seo' ) } ),
					el( MetaText, { state: state, field: 'twitter_description', label: __( 'Twitter description', 'magnero-seo' ), area: true, rows: 3, disabled: locked, help: __( 'Empty: the Open Graph description is used.', 'magnero-seo' ) } ),
					el( ImageField, { state: state, field: 'twitter_image', label: __( 'Twitter image address', 'magnero-seo' ), disabled: locked, help: __( 'Empty: the Open Graph image is used. An image that cannot be used is replaced by the next available one.', 'magnero-seo' ) } )
				)
		);
	}

	/* ======================================================================================================
	 * The save state, in words, in three places that speak from the same facts: the footer of the sidebar,
	 * the row of the document summary (beside the Update button) and the notice that follows a save of the
	 * post. Two things are saved and are named apart: the SEO settings of this sidebar (by "Save SEO
	 * changes", and also right after WordPress has saved the post: Update, Save draft or Publish, never an
	 * autosave) and the WordPress post (title, content, slug). Nothing is saved by itself: it is the
	 * person's own press of one of those buttons.
	 * ====================================================================================================== */

	function timeText( moment ) {
		try {
			return new Date( moment ).toLocaleTimeString( undefined, { hour: '2-digit', minute: '2-digit' } );
		} catch ( error ) {
			return '';
		}
	}

	/* The parts of the last save that were not settled (a conflict, a refusal, a failure): their edits are kept. */
	function unsettledParts( state ) {
		var last = state.last;

		return last && last.outcomes ? Object.keys( last.outcomes ).filter(
			function ( part ) {
				return ! ! PART_NAME[ part ] && ! settles( last.outcomes[ part ].outcome );
			}
		) : [];
	}

	/* The state of the SEO settings: a sentence, and whether it is a state of unsaved edits (dirty) or of something that needs the person (invalid). */
	function seoStatus( state ) {
		var counts    = dirtyCounts( state );
		var problems  = Object.keys( clientProblems( state ) ).length;
		var unsettled = unsettledParts( state );
		var open      = conflictParts( state );
		var others    = unsettled.filter(
			function ( part ) {
				return ! has( state.conflicts, part );
			}
		);
		var out       = { total: counts.total, problems: problems, dirty: counts.total > 0, invalid: false, text: '' };

		if ( state.saving ) {
			out.text = __( 'saving', 'magnero-seo' ) + ELLIPSIS;
		} else if ( state.last && state.last.unsure ) {
			out.invalid = true;
			out.text    = __( 'it is not known whether the last save was written. Your changes are kept.', 'magnero-seo' );
		} else if ( state.refused || ( state.last && ( state.last.error || state.last.problems ) ) ) {
			out.invalid = true;
			out.text    = __( 'not saved. Your changes are kept.', 'magnero-seo' );
		} else if ( open.length ) {
			out.invalid = true;
			out.text    = sprintf( _n( '%d part changed elsewhere and waits for your decision (see the notice at the top of the sidebar). Your edits of it are kept.', '%d parts changed elsewhere and wait for your decision (see the notice at the top of the sidebar). Your edits of them are kept.', open.length, 'magnero-seo' ), open.length );

			if ( others.length ) {
				out.text += ' ' + sprintf( _n( '%d other part was not saved (see below).', '%d other parts were not saved (see below).', others.length, 'magnero-seo' ), others.length );
			}
		} else if ( unsettled.length ) {
			out.invalid = true;
			out.text    = sprintf( _n( '%d part was not saved (see below). Your edits of it are kept.', '%d parts were not saved (see below). Your edits of them are kept.', unsettled.length, 'magnero-seo' ), unsettled.length );
		} else if ( problems > 0 ) {
			out.invalid = true;
			out.text    = sprintf( _n( '%d field needs fixing before it can be saved', '%d fields need fixing before they can be saved', problems, 'magnero-seo' ), problems );
		} else if ( classicStuck( state ).length ) {
			out.invalid = true;
			out.text    = __( 'some changes are kept but cannot be saved from this sidebar: the classic box under the editor has unsaved edits (see below).', 'magnero-seo' );
		} else if ( counts.total > 0 ) {
			out.text = sprintf( _n( '%d unsaved change. Update, Save draft, Publish or "Save SEO changes" saves it.', '%d unsaved changes. Update, Save draft, Publish or "Save SEO changes" saves them.', counts.total, 'magnero-seo' ), counts.total );
		} else if ( state.savedAt ) {
			out.text = sprintf( __( 'saved at %s. No unsaved changes.', 'magnero-seo' ), timeText( state.savedAt ) );
		} else {
			out.text = __( 'no unsaved changes.', 'magnero-seo' );
		}

		return out;
	}

	/* The state of the WordPress post, as the core editor reports it; null while the core store is not there. */
	function postStatus( core ) {
		if ( ! core.ready ) {
			return null;
		}
		if ( core.saving ) {
			return { dirty: true, text: __( 'being saved by WordPress', 'magnero-seo' ) + ELLIPSIS };
		}

		return core.dirty ? { dirty : true, text : __( 'has unsaved changes (title, content or slug). Update or Save draft saves them, and the SEO settings too.', 'magnero-seo' ) } : { dirty : false, text : __( 'no unsaved changes.', 'magnero-seo' ) };
	}

	/* The parts that keep the basis of their edits after a fresh read (see mergeRead), as long as they still hold edits. A part in conflict has a notice of its own. */
	function heldNow( state ) {
		return ( state.held || [] ).filter(
			function ( part ) {
				return ! has( state.conflicts, part ) && partEdited( state, part );
			}
		);
	}

	/* The part that changed elsewhere, its two versions side by side, and the choices. The sidebar decides nothing: the edits stay until one of the buttons is used. */
	function ConflictCard( props ) {
		var state    = props.state;
		var part     = props.part;
		var name     = PART_NAME[ part ]();
		var heading  = 'magneroseo-conflict-' + part;
		var readable = storedReadable( state.conflicts[ part ], part );
		var rows     = conflictRows( state, part );

		return el(
			'section',
			{ className: 'me-card is-bad me-conflict', role: 'region', 'aria-labelledby': heading },
			icon( 'alert', 22 ),
			el( 'h4', { className: 'me-h4', id: heading, tabIndex: -1 }, sprintf( __( '%s: changed elsewhere', 'magnero-seo' ), name ) ),
			el( 'p', null, __( 'Somebody saved this part after you opened it, so nothing of yours was written and nothing of theirs was replaced. Your edits are still here, next to what is stored now. Nothing changes until you choose.', 'magnero-seo' ) ),
			rows.length ? el(
				'ul',
				{ className : 'me-list me-conflict-rows', 'aria-label' : sprintf( __( 'Your edits of %s next to what is stored now', 'magnero-seo' ), name ) },
				rows.map( conflictRow )
			) : null,
			readable
				? el( 'p', { className : 'me-help' }, __( 'Keep my edits writes nothing: they stay unsaved on top of the stored version, and Save SEO changes then replaces the stored values of those fields with yours. Load the stored version replaces your edits with what is stored and keeps a copy of them in this sidebar.', 'magnero-seo' ) )
				: el( 'p', { className : 'me-help' }, __( 'The stored version cannot be read now, so it cannot be compared or chosen. Read it again to decide.', 'magnero-seo' ) ),
			el(
				'div',
				{ className: 'me-foot-buttons' },
				readable ? el( Button, { small : true, primary : true, disabled : state.saving, onClick : chooser( part, 'keep' ) }, __( 'Keep my edits on top of the stored version', 'magnero-seo' ) ) : null,
				readable ? el( Button, { small : true, disabled : state.saving, onClick : chooser( part, 'stored' ) }, __( 'Load the stored version and keep a copy of my edits', 'magnero-seo' ) ) : null,
				readable ? null : el( Button, { small : true, icon : 'refresh', busy : state.refreshing, disabled : state.refreshing, onClick : load }, __( 'Read the stored version again', 'magnero-seo' ) )
			)
		);
	}

	/* The content of an entry, line by line, under the words that name its side of a comparison; nothing when there is none. */
	function lineList( lines ) {
		if ( ! lines || ! lines.length ) {
			return null;
		}

		return el(
			'ul',
			{ className: 'me-conflict-detail' },
			lines.map(
				function ( line, index ) {
					return el( 'li', { key: index }, line );
				}
			)
		);
	}

	/* One row of a comparison. */
	function conflictRow( row ) {
		return el(
			'li',
			{ key: row.key },
			el( 'strong', null, row.label ),
			row.stored === '' ? null : el( 'span', { className : 'me-conflict-line' }, el( 'span', { className : 'me-conflict-who' }, __( 'Stored now:', 'magnero-seo' ) ), ' ', row.stored === null ? __( 'cannot be read now', 'magnero-seo' ) : row.stored ),
			lineList( row.storedLines ),
			el( 'span', { className: 'me-conflict-line' }, el( 'span', { className: 'me-conflict-who' }, __( 'Your edit:', 'magnero-seo' ) ), ' ', row.mine ),
			lineList( row.mineLines )
		);
	}

	/* The copy of edits that were replaced by a stored version on purpose: it stays until the person dismisses it, so that nothing they wrote is lost without a trace. */
	function ParkedCopy( props ) {
		var copy = props.copy;
		var name = PART_NAME[ copy.part ]();

		return el(
			Notice,
			{ tone: 'warn' },
			el( 'p', null, sprintf( __( 'A copy of your edits of %s, which the stored version replaced. Nothing here is saved; copy what you still need.', 'magnero-seo' ), name ) ),
			el(
				'ul',
				{ className: 'me-list me-conflict-rows', 'aria-label': sprintf( __( 'Copy of your edits of %s', 'magnero-seo' ), name ) },
				copy.rows.map(
					function ( row ) {
						return el(
							'li',
							{ key: row.key },
							el( 'strong', null, row.label ),
							el( 'span', { className: 'me-conflict-line' }, row.mine ),
							lineList( row.lines ),
							row.draft ? el( Button, { small : true, quiet : true, onClick : restorer( props.index, row.key ) }, __( 'Add my version again as a new entry', 'magnero-seo' ) ) : null
						);
					}
				)
			),
			el( Button, { small: true, quiet: true, onClick: dismisser( props.index ) }, __( 'Dismiss this copy', 'magnero-seo' ) )
		);
	}

	/* Above the tabs: every part that changed elsewhere and waits for the person, and the copies of edits that were replaced on purpose. It is empty (and gone) once nothing is left to decide. */
	function ConflictPanel( props ) {
		var state = props.state;

		return el(
			Fragment,
			null,
			conflictParts( state ).map(
				function ( part ) {
					return el( ConflictCard, { key: part, state: state, part: part } );
				}
			),
			state.parked.map(
				function ( copy, index ) {
					return el( ParkedCopy, { key: copy.part + copy.at, copy: copy, index: index } );
				}
			)
		);
	}

	/* ======================================================================================================
	 * The footer: what is unsaved, what the last save did, and the two buttons.
	 * ====================================================================================================== */

	function Footer( props ) {
		var state    = props.state;
		var core     = props.core;
		var counts   = dirtyCounts( state );
		var seo      = seoStatus( state );
		var wp       = postStatus( core );
		var problems = seo.problems;
		var last     = state.last;
		var refused  = state.refused;
		var held     = heldNow( state );
		var parts    = [ 'meta', 'schema', 'focus' ];

		return el(
			'footer',
			{ className: 'me-foot' },
			el(
				'p',
				{ className: cx( 'me-status', seo.dirty && 'is-dirty', seo.invalid && 'is-invalid' ), role: 'status' },
				el( 'span', { className: 'me-dot', 'aria-hidden': 'true' } ),
				el( 'span', null, el( 'strong', null, __( 'SEO settings:', 'magnero-seo' ) ), ' ', seo.text )
			),
			last && last.outcomes ? el(
				'ul',
				{ className : 'me-outcomes' },
				parts.filter(
					function ( part ) {
						return ! ! last.outcomes[ part ];
					}
				).map(
					function ( part ) {
						var answer = last.outcomes[ part ];
						var good   = settles( answer.outcome );

						return el(
							'li',
							{ key: part, className: good ? 'is-good' : 'is-bad' },
							icon( good ? 'check' : 'alert', 15 ),
							el( 'span', null, outcomeText( part, answer.outcome, answer ), noteText( answer.note ) !== '' ? ' (' + noteText( answer.note ) + ')' : '' ),
							answer.outcome === 'conflict' && has( state.conflicts, part ) ? el( Button, { small : true, quiet : true, onClick : shower( part ) }, __( 'Show the choices', 'magnero-seo' ) ) : null
						);
					}
				)
			) : null,
			focusStuck( state ) ? el( Notice, { tone : 'warn' }, __( 'Your keyphrase edits are kept, but the keyphrases cannot be saved now: the stored data is damaged, newer than this version, or could not be read. The other parts are saved as usual.', 'magnero-seo' ) ) : null,
			classicStuck( state ).length ? el(
				Notice,
				{ tone : 'warn' },
				sprintf(
					__( 'Your edits of %s are kept in this sidebar but are not saved and are not sent: the classic box under the editor has unsaved edits and is the writer of that part. A reload of the editor drops them.', 'magnero-seo' ),
					classicStuck( state ).map(
						function ( part ) {
							return PART_NAME[ part ]();
						}
					).join( ', ' )
				)
			) : null,
			last && last.error ? el( Notice, { tone : 'bad', alert : true }, __( 'Nothing was saved:', 'magnero-seo' ) + ' ' + last.error ) : null,
			last && last.unsure ? el(
				Notice,
				{ tone : 'warn', alert : true },
				last.unsure === 'answer'
				? __( 'The server answered, but this page could not take the answer in, so it is not known what was written. Your edits are kept and the stored state was read again. If you save again and a part is reported as changed elsewhere, the first save was written: discard your edits of that part and check the stored values.', 'magnero-seo' )
				: __( 'The save did not come back as expected (the connection failed, or the server did not answer in the form this sidebar knows), so it is not known whether it was written. Your edits are kept and the stored state was read again. If you save again and a part is reported as changed elsewhere, the first save was written: discard your edits of that part and check the stored values.', 'magnero-seo' )
			) : null,
			last && last.problems ? el( Notice, { tone : 'bad', alert : true }, __( 'Some fields need fixing before anything is sent. Nothing was saved.', 'magnero-seo' ) ) : null,
			refused ? el(
				Notice,
				{ tone : 'bad', alert : true },
				refused.message,
				' ',
				Object.keys( refused.parts || {} ).map(
					function ( part ) {
						// The sentence of the outcome of each part ("Schema: not saved, some values are not valid…"), never its code.
						return PART_NAME[ part ] ? outcomeText( part, refused.parts[ part ].outcome, refused.parts[ part ] ) : '';
					}
				).filter( Boolean ).join( ' ' )
			) : null,
			wp ? el(
				'p',
				{ className : cx( 'me-status', wp.dirty && 'is-dirty' ) },
				el( 'span', { className: 'me-dot', 'aria-hidden': 'true' } ),
				el( 'span', null, el( 'strong', null, __( 'WordPress post:', 'magnero-seo' ) ), ' ', wp.text )
			) : null,
			seo.dirty || ( wp && wp.dirty ) ? el( 'p', { className : 'me-help' }, __( 'Update, Save draft and Publish save the post and then the SEO settings too. "Save SEO changes" saves only the SEO settings, never the post.', 'magnero-seo' ) ) : null,
			held.length ? el(
				'p',
				{ className : 'me-help' },
				sprintf(
					__( 'Refreshed. %s keep the version your edits were made on, so that a change made elsewhere is reported as a conflict when you save, never overwritten without a word.', 'magnero-seo' ),
					held.map(
						function ( part ) {
							return PART_NAME[ part ]();
						}
					).join( ', ' )
				)
			) : null,
			el(
				'div',
				{ className: 'me-foot-buttons' },
				el( Button, { primary: true, busy: state.saving, disabled: state.saving || counts.total === 0 || problems > 0, onClick: save }, __( 'Save SEO changes', 'magnero-seo' ) ),
				el(
					Button,
					{ quiet: true, icon: 'back', disabled: state.saving || counts.total === 0, onClick: function () {
						discard();
						speak( __( 'The unsaved SEO changes were discarded.', 'magnero-seo' ) );
					} },
					__( 'Discard changes', 'magnero-seo' )
				)
			)
		);
	}

	/* ======================================================================================================
	 * The body of the sidebar
	 * ====================================================================================================== */

	var TAB_FIELDS = {
		general: [ 'title', 'description' ],
		advanced: [ 'canonical', 'noindex', 'nofollow', 'robots_nosnippet', 'robots_noimageindex', 'robots_notranslate', 'robots_noarchive', 'robots_max_snippet', 'robots_max_video_preview', 'robots_max_image_preview', 'robots_unavailable_after' ],
		schema: [ 'schema_page', 'schema_article', 'schema_breadcrumb' ],
		social: [ 'og_title', 'og_description', 'og_image', 'twitter_title', 'twitter_description', 'twitter_image' ]
	};

	function tabDirty( state, tab ) {
		var fields = TAB_FIELDS[ tab ].some(
			function ( field ) {
				return fieldDirty( state, field );
			}
		);

		if ( tab === 'general' ) {
			return fields || focusDirty( state );
		}

		return tab === 'schema' ? fields || schemaCount( state ) > 0 : fields;
	}

	function Skeleton() {
		return el(
			'div',
			{ className: 'me-card', role: 'status', 'aria-busy': 'true' },
			el( 'p', { className: 'me-sk-title' }, __( 'Loading the SEO data', 'magnero-seo' ) + ELLIPSIS ),
			el( 'div', { className: 'me-sk', style: { width: '92%' } } ),
			el( 'div', { className: 'me-sk', style: { width: '76%' } } ),
			el( 'div', { className: 'me-sk', style: { width: '84%' } } ),
			el( 'div', { className: 'me-sk', style: { width: '58%' } } )
		);
	}

	function ErrorCard( props ) {
		var error = props.error || { kind: 'server', message: '' };
		var title = __( 'The SEO data could not be read', 'magnero-seo' );
		var text  = error.message;

		if ( error.kind === 'forbidden' ) {
			title = __( 'You may not use Magnero SEO on this post', 'magnero-seo' );
			text  = __( 'The server refused the request. You may need to sign in again or ask for the right to edit this post.', 'magnero-seo' );
		} else if ( error.kind === 'network' ) {
			title = __( 'The server could not be reached', 'magnero-seo' );
		}

		return el(
			'div',
			{ className: 'me-card is-bad', role: 'alert' },
			icon( 'alert', 22 ),
			el( 'h4', { className: 'me-h4' }, title ),
			el( 'p', null, text ),
			el( 'p', { className: 'me-help' }, __( 'Anything you typed in the sidebar is kept; nothing was erased.', 'magnero-seo' ) ),
			el( Button, { small: true, icon: 'refresh', onClick: load }, __( 'Try again', 'magnero-seo' ) )
		);
	}

	/* Says, for the rest of the page, which sidebar parts are read-only because their classic box holds edits that the person made before the sidebar had its data (see "A classic box that the person has
	 * already edited"). The classic box stays editable and is the one writer of that part; the sidebar part is not sent over it. */
	function ClassicNotice() {
		var meta   = classicLocked( 'meta' );
		var schema = classicLocked( 'schema' );

		if ( ! meta && ! schema ) {
			return null;
		}

		return el(
			Fragment,
			null,
			meta ? el( Notice, { tone : 'warn' }, __( 'The SEO fields, the social fields, the page schema choices and the robots directives are read-only in this sidebar for the rest of this page: the classic Magnero SEO boxes under the editor hold changes that are not saved yet, and they stay editable. Save them with the WordPress Update button, then reload the editor to use these parts here.', 'magnero-seo' ) ) : null,
			schema ? el( Notice, { tone : 'warn' }, __( 'The structured data entries and the template choice are read-only in this sidebar for the rest of this page: the classic Structured data box under the editor holds changes that are not saved yet, and it stays editable. Save it with the WordPress Update button, then reload the editor to use this part here.', 'magnero-seo' ) ) : null
		);
	}

	function SidebarBody() {
		var state     = useSeo();
		var core      = useCore();
		var tabState  = useState( 'general' );
		var tab       = tabState[ 0 ];
		var jumpState = useState( null );
		var rootRef   = useRef( null );

		// The one automatic read lives here: this body is mounted only while the sidebar is open, and the root below is what tells that the sidebar is on screen.
		useAnalysisWatch( rootRef );

		useEffect(
			function () {
				var target = jumpState[ 0 ];

				if ( ! target ) {
						return;
				}

				var node = window.document.getElementById( FIELD_ID[ target ] );

				if ( node ) {
					node.focus();
					if ( node.scrollIntoView ) {
						node.scrollIntoView( { block: 'center' } );
					}
				}

				jumpState[ 1 ]( null );
			}
		);

		function jump( field ) {
			tabState[ 1 ]( 'general' );
			jumpState[ 1 ]( field );
		}

		var mismatch = core.ready && ( core.type !== cfg.postType || Number( core.id ) !== Number( cfg.postId ) );
		var tabs     = [
			{ id: 'general', label: __( 'General', 'magnero-seo' ), icon: 'search', dot: state.remote ? tabDirty( state, 'general' ) : false },
			{ id: 'advanced', label: __( 'Advanced', 'magnero-seo' ), icon: 'settings', dot: state.remote ? tabDirty( state, 'advanced' ) : false },
			{ id: 'schema', label: __( 'Schema', 'magnero-seo' ), icon: 'hierarchy', dot: state.remote ? tabDirty( state, 'schema' ) : false },
			{ id: 'social', label: __( 'Social', 'magnero-seo' ), icon: 'share', dot: state.remote ? tabDirty( state, 'social' ) : false }
		];
		var content;

		if ( mismatch ) {
			return el( 'div', { className: 'magneroseo-editor me-pane' }, el( Notice, { tone: 'warn' }, __( 'Magnero SEO works on the post this editor was opened for. It is not available while another item, such as a template, is being edited.', 'magnero-seo' ) ) );
		}

		if ( ! state.remote ) {
			return el( 'div', { className: 'magneroseo-editor me-pane' }, state.phase === 'error' ? el( ErrorCard, { error : state.error } ) : el( Skeleton ) );
		}

		if ( tab === 'advanced' ) {
			content = el( AdvancedTab, { state: state, core: core, locked: state.saving } );
		} else if ( tab === 'schema' ) {
			content = el( SchemaTab, { state: state, core: core, locked: state.saving } );
		} else if ( tab === 'social' ) {
			content = el( SocialTab, { state: state, core: core, locked: state.saving } );
		} else {
			content = el( GeneralTab, { state: state, core: core, locked: state.saving, onJump: jump } );
		}

		return el(
			'div',
			{ className: 'magneroseo-editor me-pane', ref: rootRef, 'aria-busy': state.saving ? 'true' : 'false' },
			state.error ? el( Notice, { tone : 'warn', alert : true }, __( 'The data could not be refreshed:', 'magnero-seo' ) + ' ' + state.error.message + ' ', el( Button, { small : true, quiet : true, icon : 'refresh', onClick : load }, __( 'Try again', 'magnero-seo' ) ) ) : null,
			el( ClassicNotice ),
			el( ConflictPanel, { state: state } ),
			el( Tabs, { tabs: tabs, active: tab, onChange: tabState[ 1 ] } ),
			el(
				'fieldset',
				{ className: 'me-lock', disabled: state.saving },
				el( 'div', { className: 'me-panel', role: 'tabpanel', id: 'magneroseo-panel-' + tab, 'aria-labelledby': 'magneroseo-tab-' + tab, tabIndex: 0 }, content )
			),
			el( Footer, { state: state, core: core } )
		);
	}

	/* ======================================================================================================
	 * Readability: a score of 0 to 100 that needs no keyphrase, worked out here from the text of the post
	 *
	 * The text is read from the blocks of the editor (paragraphs, headings, list items), so the score follows what is typed, with a pause so that it is computed once the typing stops. Nothing is sent
	 * and nothing is stored. It is only done for English and Turkish, by the language of the site (the server hands over the locale): other languages get no score, not a made-up one. The checks are
	 * heuristics, not a grammar: sentence length, paragraph length, passive voice (English only: the Turkish rules are not guessed), transition words, the distribution of subheadings, sentences that
	 * start alike in a row, and the reading ease (Flesch for English, Ateşman for Turkish). The engine returns the facts of each check; the words come from the sentences of the interface below.
	 * ====================================================================================================== */

	var READ_MIN_WORDS      = 50;
	var READ_LONG_SENTENCE  = 20;
	var READ_LONG_PARAGRAPH = 150;
	var READ_SECTION_WORDS  = 300;
	var READ_FLOW_SENTENCES = 5;
	var READ_FIRST_MS       = 400;
	var READ_PAUSE_MS       = 800;

	var READ_TRANSITIONS = {
		en: [
			'above all', 'accordingly', 'additionally', 'after all', 'after that', 'afterwards', 'also', 'although', 'as a consequence', 'as a result', 'as well as', 'at the same time', 'because', 'besides',
			'but', 'by contrast', 'consequently', 'conversely', 'due to', 'equally', 'eventually', 'even though', 'finally', 'first', 'firstly', 'for example', 'for instance', 'for that reason',
			'for this reason', 'furthermore', 'hence', 'however', 'in addition', 'in conclusion', 'in contrast', 'in fact', 'in order to', 'in other words', 'in particular', 'in short', 'in summary',
			'in the end', 'in the meantime', 'indeed', 'instead', 'last', 'lastly', 'likewise', 'meanwhile', 'moreover', 'namely', 'nevertheless', 'next', 'nonetheless', 'notably', 'of course',
			'on the contrary', 'on the other hand', 'once', 'otherwise', 'overall', 'rather', 'second', 'secondly', 'similarly', 'since', 'so', 'specifically', 'still', 'subsequently', 'such as',
			'that is', 'that said', 'then', 'therefore', 'third', 'thirdly', 'thus', 'to begin with', 'to conclude', 'to sum up', 'ultimately', 'unless', 'until', 'what is more', 'whereas', 'while', 'yet'
		],
		tr: [
			'aksine', 'aslında', 'ardından', 'ama', 'ancak', 'aynı zamanda', 'başka bir deyişle', 'benzer şekilde', 'bu durumda', 'bu nedenle', 'bu sayede', 'bu sebeple', 'bu yüzden', 'buna rağmen',
			'bununla birlikte', 'bunun için', 'bunun yanında', 'bunun yanı sıra', 'çünkü', 'daha sonra', 'dahası', 'diğer bir deyişle', 'diğer yandan', 'dolayısıyla', 'ek olarak', 'fakat', 'gerçekten',
			'halbuki', 'hatta', 'her şeyden önce', 'ilaveten', 'ilk olarak', 'ilk önce', 'ikinci olarak', 'kaldı ki', 'kısacası', 'lakin', 'mesela', 'ne var ki', 'neticede', 'nihayet', 'nitekim', 'oysa',
			'öncelikle', 'örneğin', 'örnek olarak', 'öte yandan', 'özellikle', 'özetle', 'özet olarak', 'sonra', 'sonuç olarak', 'sonuçta', 'son olarak', 'sonunda', 'tersine', 'üçüncü olarak', 'üstelik',
			'ayrıca', 'yani', 'yine de', 'yalnız', 'zira', 'böylece', 'böylelikle'
		]
	};

	/* The words that are given as examples in the tip about transition words, by the language of the text (the words are the text's, so they are not translated with the sentence). */
	var READ_EXAMPLES = {
		en: [ 'however', 'for example', 'therefore' ],
		tr: [ 'ancak', 'örneğin', 'bu nedenle' ]
	};

	/* A full stop after these is not the end of a sentence (a single letter never is either). */
	var READ_ABBREVIATIONS = {
		en: [ 'mr', 'mrs', 'ms', 'dr', 'prof', 'sr', 'jr', 'vs', 'etc', 'inc', 'ltd', 'st', 'no', 'fig', 'approx', 'dept' ],
		tr: [ 'dr', 'prof', 'doç', 'sn', 'vb', 'vs', 'örn', 'bkz', 'yrd', 'av', 'müh', 'no', 'sk', 'cad', 'mah', 'tel', 'tl' ]
	};

	/* English passive voice: a form of "to be", then (optionally some adverbs and) a past participle. A heuristic: a regular "-ed" word or one of the common irregular participles, minus a few words
	 * that look like one and are not. */
	var READ_IRREGULAR = [
		'begun', 'bought', 'broken', 'brought', 'built', 'caught', 'chosen', 'done', 'drawn', 'driven', 'eaten', 'forgotten', 'found', 'given', 'grown', 'held', 'hidden', 'kept', 'known', 'laid', 'lost',
		'made', 'meant', 'paid', 'sent', 'shown', 'sold', 'spent', 'spoken', 'stolen', 'taken', 'taught', 'thrown', 'told', 'thought', 'understood', 'won', 'worn', 'written'
	];
	var READ_NOT_PASSIVE = [ 'indeed', 'need', 'speed', 'feed', 'seed', 'exceed', 'proceed', 'succeed', 'hundred', 'sacred', 'naked', 'wicked', 'tired', 'excited', 'bored', 'worried', 'scared', 'pleased', 'surprised', 'interested', 'confused', 'concerned', 'married', 'relaxed', 'determined', 'limited', 'advanced', 'mixed' ];
	var READ_PASSIVE_RE = new RegExp(
		'(?:^|[^\\p{L}])(?:am|is|are|was|were|be|been|being)\\s+(?:(?:\\p{L}+ly|not|never|also|often|still|just|always|already|usually|only)\\s+)*(\\p{L}{3,}ed|' + READ_IRREGULAR.join( '|' ) + ')(?=$|[^\\p{L}])',
		'gu'
	);

	var readTransitionRes = {};

	function readTransitionRe( lang ) {
		if ( ! readTransitionRes[ lang ] ) {
			var list = READ_TRANSITIONS[ lang ].slice().sort(
				function ( a, b ) {
					return b.length - a.length;
				}
			);

			readTransitionRes[ lang ] = new RegExp( '(?:^|[^\\p{L}])(?:' + list.join( '|' ) + ')(?=$|[^\\p{L}])', 'u' );
		}

		return readTransitionRes[ lang ];
	}

	/* The language of the text, from the locale of the site ("en_US", "tr_TR", "tr"): "en", "tr", or "" for a language that has no score. */
	function readLang( locale ) {
		var code = String( locale || '' ).toLowerCase().split( /[-_]/ )[ 0 ];

		return code === 'en' || code === 'tr' ? code : '';
	}

	function readLower( text, lang ) {
		// Turkish has a dotted and a dotless i: the plain lower case of "I" and "İ" would be wrong.
		return ( lang === 'tr' ? text.replace( /I/g, 'ı' ).replace( /İ/g, 'i' ) : text ).toLowerCase();
	}

	function readClamp( value ) {
		return Math.max( 0, Math.min( 1, value ) );
	}

	var READ_ENTITIES = { nbsp: ' ', amp: '&', lt: '<', gt: '>', quot: '"', apos: "'" };

	/* The plain text of a rich text value (a string of HTML, or the rich text object of newer editors): tags out, entities decoded, white space collapsed. */
	function readPlain( value ) {
		var html = '';

		if ( typeof value === 'string' ) {
			html = value;
		} else if ( value && typeof value.toString === 'function' && value.toString !== Object.prototype.toString ) {
			html = String( value.toString() );
		}

		return html.replace( /<br\s*\/?>/gi, ' ' ).replace( /<[^>]*>/g, '' ).replace(
			/&(nbsp|amp|lt|gt|quot|apos|#\d+|#x[0-9a-f]+);/gi,
			function ( all, code ) {
				var name = code.toLowerCase();

				if ( has( READ_ENTITIES, name ) ) {
					return READ_ENTITIES[ name ];
				}

				try {
					return String.fromCodePoint( name.charAt( 1 ) === 'x' ? parseInt( name.slice( 2 ), 16 ) : parseInt( name.slice( 1 ), 10 ) );
				} catch ( error ) {
					return ' ';
				}
			}
		).replace( /\s+/g, ' ' ).trim();
	}

	/* The text units of the blocks, in order: { kind: 'heading' | 'paragraph' | 'item', text }. Blocks that hold no running text (images, buttons, code, tables) are skipped; groups, columns and quotes are
	 * entered. */
	function readItems( blocks ) {
		var items = [];

		function add( kind, value ) {
			var text = readPlain( value );

			if ( text !== '' ) {
				items.push( { kind: kind, text: text } );
			}
		}

		function walk( list ) {
			( Array.isArray( list ) ? list : [] ).forEach(
				function ( block ) {
					if ( ! block ) {
						return;
					}

					var attrs = block.attributes || {};

					if ( block.name === 'core/heading' ) {
						add( 'heading', attrs.content );
					} else if ( block.name === 'core/paragraph' ) {
						add( 'paragraph', attrs.content );
					} else if ( block.name === 'core/list-item' ) {
						add( 'item', attrs.content );
					} else if ( block.name === 'core/list' && typeof attrs.values === 'string' && ! ( Array.isArray( block.innerBlocks ) && block.innerBlocks.length > 0 ) ) {
						attrs.values.split( /<\/li>/i ).forEach(
							function ( part ) {
								add( 'item', part );
							}
						);
					}

					walk( block.innerBlocks );
				}
			);
		}

		walk( blocks );

		return items;
	}

	function readWords( text ) {
		return text.match( /[\p{L}\p{N}]+(?:['’-][\p{L}\p{N}]+)*/gu ) || [];
	}

	/* The sentences of one text unit. A full stop closes a sentence when white space follows it, except after an abbreviation or a single letter, and except when a lower case letter follows. */
	function readSentences( text, lang ) {
		var out   = [];
		var start = 0;
		var stop  = /[.!?…]+["'”’)\]]*(?:\s+|$)/g;
		var found = stop.exec( text );

		while ( found !== null ) {
			var end   = found.index + found[ 0 ].length;
			var dot   = found[ 0 ].charAt( 0 ) === '.' && found[ 0 ].charAt( 1 ) !== '.';
			var word  = readLower( ( text.slice( start, found.index ).match( /(\p{L}+)$/u ) || [ '', '' ] )[ 1 ], lang );
			var skip  = dot && ( ( word.length === 1 ) || READ_ABBREVIATIONS[ lang ].indexOf( word ) >= 0 || /^\p{Ll}/u.test( text.slice( end, end + 1 ) ) );

			if ( ! skip ) {
				var sentence = text.slice( start, found.index + found[ 0 ].replace( /\s+$/, '' ).length ).trim();

				if ( sentence !== '' ) {
					out.push( sentence );
				}

				start = end;
			}

			found = stop.exec( text );
		}

		var rest = text.slice( start ).trim();

		if ( rest !== '' ) {
			out.push( rest );
		}

		return out;
	}

	/* The syllables of a word. Turkish: one per vowel. English: groups of vowels, minus the silent final "e" and "-ed" (the classic estimate; it is an estimate). */
	function readSyllables( word, lang ) {
		if ( lang === 'tr' ) {
			return Math.max( 1, ( word.match( /[aeıioöuüâîûAEIİOÖUÜÂÎÛ]/g ) || [] ).length );
		}

		var letters = word.toLowerCase().replace( /[^a-z]/g, '' );

		if ( letters.length <= 3 ) {
			return 1;
		}

		var groups = letters.replace( /(?:[^laeiouy]es|ed|[^laeiouy]e)$/, '' ).replace( /^y/, '' ).match( /[aeiouy]{1,2}/g );

		return groups ? groups.length : 1;
	}

	function readHasPassive( lower ) {
		var found;

		READ_PASSIVE_RE.lastIndex = 0;

		while ( ( found = READ_PASSIVE_RE.exec( lower ) ) !== null ) {
			if ( READ_NOT_PASSIVE.indexOf( found[ 1 ] ) < 0 ) {
				return true;
			}
		}

		return false;
	}

	function readBand( score ) {
		return score >= 70 ? 'good' : ( score >= 50 ? 'warning' : 'problem' );
	}

	/*
	 * The readability of the blocks for a locale. The answer is one of:
	 *  { state: 'language' }                      the language of the site has no score;
	 *  { state: 'short', words }                  fewer than READ_MIN_WORDS words: too little to judge;
	 *  { state: 'ok', score, band, words, sentences, lang, checks: [ { id, status, weight, sub, ...facts } ] }
	 * A check that does not apply (passive voice in Turkish, subheadings in a short text) is not in the list, and the score is the weighted mean of the checks that are.
	 */
	function readAnalyse( blocks, locale ) {
		var lang = readLang( locale );

		if ( lang === '' ) {
			return { state: 'language' };
		}

		var items     = readItems( blocks );
		var sentences = [];
		var syllables = 0;
		var words     = 0;
		var runs      = [ 0 ];
		var headings  = 0;
		var paragraphs = [];

		items.forEach(
			function ( item ) {
				if ( item.kind === 'heading' ) {
					headings += 1;
					runs.push( 0 );

					return;
				}

				var count = readWords( item.text ).length;

				words += count;
				runs[ runs.length - 1 ] += count;

				if ( item.kind === 'paragraph' ) {
					paragraphs.push( count );
				}

				readSentences( item.text, lang ).forEach(
					function ( text ) {
						var own = readWords( text );

						if ( own.length > 0 ) {
							sentences.push( { text: text, lower: readLower( text, lang ), first: readLower( own[ 0 ], lang ), words: own } );
							own.forEach(
								function ( word ) {
									syllables += readSyllables( word, lang );
								}
							);
						}
					}
				);
			}
		);

		if ( words < READ_MIN_WORDS || sentences.length === 0 ) {
			return { state: 'short', words: words };
		}

		var checks = [];
		var count  = sentences.length;

		function add( id, weight, status, sub, facts ) {
			facts.id     = id;
			facts.weight = weight;
			facts.status = status;
			facts.sub    = readClamp( sub );
			checks.push( facts );
		}

		// Reading ease: Flesch for English (60 and above reads easily), Ateşman for Turkish (50 and above is "medium" and good enough for the web).
		var perSentence = words / count;
		var perWord     = syllables / words;
		var ease        = lang === 'tr' ? 198.825 - 40.175 * perWord - 2.61 * perSentence : 206.835 - 1.015 * perSentence - 84.6 * perWord;
		var easeGood    = lang === 'tr' ? 50 : 60;
		var easeWarn    = lang === 'tr' ? 35 : 45;
		var easeZero    = lang === 'tr' ? 25 : 30;

		add( 'reading_ease', 25, ease >= easeGood ? 'good' : ( ease >= easeWarn ? 'warning' : 'problem' ), ( ease - easeZero ) / ( easeGood - easeZero ), { value: Math.round( ease ), formula: lang === 'tr' ? 'Ateşman' : 'Flesch' } );

		// Sentence length: the share of sentences with more than READ_LONG_SENTENCE words (a quarter at most is fine).
		var longSentences = sentences.filter(
			function ( sentence ) {
				return sentence.words.length > READ_LONG_SENTENCE;
			}
		).length;
		var longShare     = longSentences / count * 100;

		add( 'sentence_length', 20, longShare <= 25 ? 'good' : ( longShare <= 40 ? 'warning' : 'problem' ), 1 - ( longShare - 25 ) / 30, { over: longSentences, total: count, limit: READ_LONG_SENTENCE } );

		// Paragraph length: paragraphs with more than READ_LONG_PARAGRAPH words (list items are not paragraphs).
		if ( paragraphs.length > 0 ) {
			var longParagraphs = paragraphs.filter(
				function ( size ) {
					return size > READ_LONG_PARAGRAPH;
				}
			).length;
			var paragraphShare = longParagraphs / paragraphs.length;

			add( 'paragraph_length', 10, longParagraphs === 0 ? 'good' : ( paragraphShare <= 1 / 3 ? 'warning' : 'problem' ), 1 - paragraphShare * 3, { over: longParagraphs, total: paragraphs.length, limit: READ_LONG_PARAGRAPH } );
		}

		// Passive voice (English only): the share of sentences that look passive, one in ten at most.
		if ( lang === 'en' ) {
			var passive      = sentences.filter(
				function ( sentence ) {
					return readHasPassive( sentence.lower );
				}
			).length;
			var passiveShare = passive / count * 100;

			add( 'passive', 10, passiveShare <= 10 ? 'good' : ( passiveShare <= 20 ? 'warning' : 'problem' ), 1 - ( passiveShare - 10 ) / 20, { count: passive, total: count } );
		}

		// Transition words and sentence beginnings need a few sentences to mean anything.
		if ( count >= READ_FLOW_SENTENCES ) {
			var pattern     = readTransitionRe( lang );
			var linked      = sentences.filter(
				function ( sentence ) {
					return pattern.test( sentence.lower );
				}
			).length;
			var linkedShare = linked / count * 100;

			add( 'transition', 15, linkedShare >= 30 ? 'good' : ( linkedShare >= 20 ? 'warning' : 'problem' ), linkedShare / 30, { count: linked, total: count, examples: READ_EXAMPLES[ lang ].map( function ( word ) {
				return '"' + word + '"';
			} ).join( ', ' ) } );

			var groups  = 0;
			var longest = 1;
			var run     = 1;

			for ( var i = 1; i <= count; i++ ) {
				if ( i < count && sentences[ i ].first === sentences[ i - 1 ].first ) {
					run += 1;
				} else {
					if ( run >= 3 ) {
						groups += 1;
					}
					longest = Math.max( longest, run );
					run     = 1;
				}
			}

			add( 'consecutive', 10, groups === 0 ? 'good' : ( groups === 1 ? 'warning' : 'problem' ), groups === 0 ? 1 : ( groups === 1 ? 0.5 : 0 ), { groups: groups, longest: longest } );
		}

		// Subheadings: a text of READ_SECTION_WORDS words or more should be cut into parts of that size at most (up to 350 is let through, as the usual guidance does).
		if ( words >= READ_SECTION_WORDS ) {
			var part = Math.max.apply( null, runs );

			add( 'subheadings', 10, part <= READ_SECTION_WORDS ? 'good' : ( part <= 350 ? 'warning' : 'problem' ), 1 - ( part - READ_SECTION_WORDS ) / 200, { headings: headings, longest: part, limit: READ_SECTION_WORDS, words: words } );
		}

		var weights = 0;
		var earned  = 0;

		checks.forEach(
			function ( check ) {
				weights += check.weight;
				earned  += check.weight * check.sub;
			}
		);

		var score = Math.round( 100 * earned / weights );

		return { state: 'ok', score: score, band: readBand( score ), words: words, sentences: count, lang: lang, checks: checks };
	}

	/* The last answer, kept by the blocks it was made for (the toolbar pill and the General tab ask for the same one). */
	var readMemo = { blocks: null, locale: null, result: null };

	function readabilityOf( blocks ) {
		if ( ! Array.isArray( blocks ) ) {
			return null;
		}

		if ( readMemo.blocks !== blocks || readMemo.locale !== cfg.locale ) {
			readMemo = { blocks: blocks, locale: cfg.locale, result: readAnalyse( blocks, cfg.locale ) };
		}

		return readMemo.result;
	}

	/* The readability of the post as it is edited: null until the first pause of the typing (400 ms after the editor shows the blocks), then the answer for the blocks of the last pause (800 ms after the
	 * last change). No request is made. */
	function useReadability() {
		var blocks = useSelect(
			function ( select ) {
				var editor = select( 'core/block-editor' );

				return editor && editor.getBlocks ? editor.getBlocks() : null;
			},
			[]
		);
		var held   = useState( null );
		var seen   = useRef( false );

		useEffect(
			function () {
				var timer = window.setTimeout(
					function () {
						seen.current = true;
						held[ 1 ]( { blocks: blocks, result: readabilityOf( blocks ) } );
					},
					seen.current ? READ_PAUSE_MS : READ_FIRST_MS
				);

				return function () {
					window.clearTimeout( timer );
				};
			},
			[ blocks ]
		);

		return held[ 0 ] ? held[ 0 ].result : null;
	}

	function readBandText( band ) {
		if ( band === 'good' ) {
			return __( 'Easy to read', 'magnero-seo' );
		}

		return band === 'warning' ? __( 'Fairly easy to read', 'magnero-seo' ) : __( 'Hard to read', 'magnero-seo' );
	}

	/* What the toolbar pill and the section say when there is no score, and the one line of the score: the words are the interface's, the numbers are the engine's. */
	function readNoScoreText( result ) {
		if ( ! result ) {
			return '';
		}

		if ( result.state === 'language' ) {
			return __( 'Readability is scored for English and Turkish text only, by the language of the site. This site is in another language, so the post is not scored.', 'magnero-seo' );
		}

		return result.state === 'short' ? sprintf( __( 'Write at least %d words to get a readability score.', 'magnero-seo' ), READ_MIN_WORDS ) : '';
	}

	/* The sentence of one check: what is good, or what to do. Never says more than the numbers show. */
	function readCheckText( check ) {
		var good = check.status === 'good';

		if ( check.id === 'reading_ease' ) {
			return good
				? sprintf( __( 'Reading ease (%1$s score): %2$d. The text is easy to follow.', 'magnero-seo' ), check.formula, check.value )
				: sprintf( __( 'Reading ease (%1$s score): %2$d. Use shorter sentences and shorter, everyday words to make the text easier to read.', 'magnero-seo' ), check.formula, check.value );
		}

		if ( check.id === 'sentence_length' ) {
			return good
				? sprintf( __( 'Sentence length: %1$d of %2$d sentences are longer than %3$d words. That is a good balance.', 'magnero-seo' ), check.over, check.total, check.limit )
				: sprintf( __( 'Sentence length: %1$d of %2$d sentences are longer than %3$d words. Aim for no more than a quarter of them: split the longest ones.', 'magnero-seo' ), check.over, check.total, check.limit );
		}

		if ( check.id === 'paragraph_length' ) {
			return good
				? sprintf( __( 'Paragraph length: no paragraph is longer than %d words.', 'magnero-seo' ), check.limit )
				: sprintf( __( 'Paragraph length: %1$d of %2$d paragraphs are longer than %3$d words. Split them so that each paragraph holds one idea.', 'magnero-seo' ), check.over, check.total, check.limit );
		}

		if ( check.id === 'passive' ) {
			return good
				? sprintf( __( 'Passive voice: %1$d of %2$d sentences look passive. That is a good balance.', 'magnero-seo' ), check.count, check.total )
				: sprintf( __( 'Passive voice: %1$d of %2$d sentences look passive. Aim for one in ten at most: say who does the action.', 'magnero-seo' ), check.count, check.total );
		}

		if ( check.id === 'transition' ) {
			return good
				? sprintf( __( 'Transition words: %1$d of %2$d sentences use one. That helps the reader follow your line of thought.', 'magnero-seo' ), check.count, check.total )
				: sprintf( __( 'Transition words: only %1$d of %2$d sentences use one. Add words such as %3$s to link your ideas.', 'magnero-seo' ), check.count, check.total, check.examples );
		}

		if ( check.id === 'consecutive' ) {
			return good
				? __( 'Sentence beginnings: no three sentences in a row start with the same word.', 'magnero-seo' )
				: sprintf( __( 'Sentence beginnings: %d times, three or more sentences in a row start with the same word. Vary how you start them.', 'magnero-seo' ), check.groups );
		}

		if ( good ) {
			return sprintf( __( 'Subheadings: the text is broken up well, with at most %d words between headings.', 'magnero-seo' ), check.longest );
		}

		return check.headings === 0
			? sprintf( __( 'Subheadings: the text has %d words and no subheading. Add headings to break it up.', 'magnero-seo' ), check.words )
			: sprintf( __( 'Subheadings: one part runs %1$d words without a subheading. Add a heading at least every %2$d words.', 'magnero-seo' ), check.longest, check.limit );
	}

	function readStatusWord( status ) {
		if ( status === 'good' ) {
			return __( 'Good', 'magnero-seo' );
		}

		return status === 'warning' ? __( 'Could be better', 'magnero-seo' ) : __( 'Needs work', 'magnero-seo' );
	}

	/* The Readability section of the General tab: the score, and for each check one sentence that says what is good or what to do. */
	function ReadabilitySection() {
		var result = useReadability();
		var scored = ! ! result && result.state === 'ok';
		var aside  = scored
			? el( 'span', { className: 'me-pill', 'data-band': result.band, role: 'img', 'aria-label': sprintf( __( 'Readability: %1$d out of 100, %2$s', 'magnero-seo' ), result.score, readBandText( result.band ) ) }, result.score + ' / 100' )
			: null;
		var body;

		if ( ! result ) {
			body = el( 'p', { className: 'me-help', role: 'status' }, __( 'Reading the text', 'magnero-seo' ) + ELLIPSIS );
		} else if ( ! scored ) {
			body = el( 'p', { className: 'me-help' }, readNoScoreText( result ) );
		} else {
			body = el(
				Fragment,
				null,
				el( 'p', { className: 'me-help' }, el( 'strong', null, readBandText( result.band ) ), '. ', sprintf( __( 'Worked out in this browser from %1$d words in %2$d sentences. It needs no focus keyphrase, and nothing is sent anywhere.', 'magnero-seo' ), result.words, result.sentences ) ),
				el(
					'ul',
					{ className: 'me-finds' },
					result.checks.map(
						function ( check ) {
							return el(
								'li',
								{ key: check.id, className: 'me-find', 'data-status': check.status },
								icon( STATUS_ICON[ check.status ] || 'info', 16 ),
								el( 'div', { className: 'me-find-main' }, el( 'p', { className: 'me-find-line' }, el( 'span', { className: 'me-find-word' }, readStatusWord( check.status ) ), ' ', readCheckText( check ) ) )
							);
						}
					)
				)
			);
		}

		return el( Section, { id: 'magneroseo-h-read', title: __( 'Readability', 'magnero-seo' ), aside: aside }, body );
	}

	/* The test seam, and a door for other scripts of the page: the pure engine, with no side effect. */
	window.magneroSeoReadability = { analyse: readAnalyse };

	/* ======================================================================================================
	 * The toolbar icon: the SEO icon and the REAL score of the stored analysis (a dash while there is none), and the readability score
	 * ====================================================================================================== */

	function badgeOf( state ) {
		if ( ! state.remote ) {
			return state.phase === 'error' ? { text : '!', band : 'problem' } : { text : ELLIPSIS, band : 'none' };
		}

		var analysis = partOf( state, 'analysis' );
		var result   = analysis && analysis.state === 'ok' ? analysis.result : null;

		if ( result && result.has_score ) {
			return { text : String( result.score ), band : result.label };
		}

		// No score because no keyphrase is written: a plus (add one) instead of "-/100", with the reason as the tooltip of the button.
		return needsKeyphrase( state ) ? { text : '+', band : 'none', cta : true } : { text : DASH, band : 'none' };
	}

	function ToolbarIcon() {
		var state = useSeo();
		var badge = badgeOf( state );
		var dirty = state.remote ? dirtyCounts( state ).total > 0 : false;
		var read  = useReadability();
		var rated = ! ! read && read.state === 'ok';

		/* Two pills, as the score buttons of other SEO plugins: the icon of the plugin and the SEO score out of 100, coloured by its band (grey while there is no stored result), and the readability score,
		 * which is worked out in the browser. The name of the button is the title of the sidebar that WordPress gives it; the pills themselves are hidden from screen readers. */
		return el(
			'span',
			{ className: 'magneroseo-tb', 'data-band': badge.band, 'data-dirty': dirty ? 'true' : 'false', title: badge.cta ? __( 'Add a focus keyphrase to get an SEO score', 'magnero-seo' ) : undefined },
			el(
				'span',
				{ className: 'magneroseo-tb-pill', 'aria-hidden': 'true' },
				icon( 'seo', 16 ),
				el( 'span', { className: 'magneroseo-tb-badge', 'data-band': badge.band }, badge.text, badge.cta ? null : el( 'span', { className: 'magneroseo-tb-max' }, '/100' ) )
			),
			/* The readability score: a dash (and the reason as the tooltip) while there is no text to judge, never a made-up number. */
			el(
				'span',
				{
					className: 'magneroseo-tb-pill is-read',
					'data-band': rated ? read.band : 'none',
					'aria-hidden': 'true',
					title: rated ? sprintf( __( 'Readability: %1$d out of 100, %2$s', 'magnero-seo' ), read.score, readBandText( read.band ) ) : ( readNoScoreText( read ) || undefined )
				},
				el( 'span', { className: 'magneroseo-tb-label' }, __( 'Readability', 'magnero-seo' ) ),
				el( 'span', { className: 'magneroseo-tb-badge' }, rated ? String( read.score ) : DASH, rated ? el( 'span', { className: 'magneroseo-tb-max' }, '/100' ) : null )
			)
		);
	}

	/* ======================================================================================================
	 * The plugin: the menu item, the sidebar, the first read and the warning before leaving with unsaved edits
	 * ====================================================================================================== */

	/* The row of the document summary, beside the Update button: the state of the SEO save, said where the person looks when they save the post, with the one button that saves the SEO settings. */
	function StatusRow() {
		var state = useSeo();

		if ( ! PluginPostStatusInfo || ( ! state.remote && state.phase !== 'error' ) ) {
			return null;
		}

		var seo = state.remote ? seoStatus( state ) : null;

		return el(
			PluginPostStatusInfo,
			{ className: 'magneroseo-status-row' },
			el(
				'div',
				{ className: 'magneroseo-editor', style: { padding: 0, width: '100%' } },
				el(
					'p',
					{ className: cx( 'me-status', seo && seo.dirty && 'is-dirty', ( ! seo || seo.invalid ) && 'is-invalid' ) },
					el( 'span', { className: 'me-dot', 'aria-hidden': 'true' } ),
					el( 'span', null, el( 'strong', null, __( 'Magnero SEO:', 'magnero-seo' ) ), ' ', seo ? seo.text : __( 'the SEO data could not be read here.', 'magnero-seo' ) )
				),
				seo && seo.total > 0 ? el( Button, { small : true, primary : true, busy : state.saving, disabled : state.saving || seo.problems > 0, onClick : save }, __( 'Save SEO changes', 'magnero-seo' ) ) : null
			)
		);
	}

	var NOTICE_ID = 'magneroseo-seo-unsaved';

	function noticeStore() {
		try {
			var store = wpGlobal.data.dispatch( 'core/notices' );

			return store && store.createNotice && store.removeNotice ? store : null;
		} catch ( error ) {
			return null;
		}
	}

	/* Whether the notice of an SEO save that did not go through is on the screen. */
	var failureShown = false;

	/* The SEO settings follow the post. When WordPress has saved the post (Update, Save draft or Publish: never an autosave, and never a save that failed) and SEO changes wait, the same request as the one
	 * of "Save SEO changes" is made, once, right then: it is made after the post is stored, so its answer is a fresh read of the saved post (its address, its status). If it does not go through, the
	 * sidebar shows the same words as for the button, and an editor notice says so with the button that tries again; the edits are kept. With nothing to save, the stored state is read again. */
	function saveAfterPost() {
		var s = S();

		// The person's own press of "Save SEO changes" is in flight: its answer is that fresh read, and a second request would be a double save.
		if ( s.saving ) {
			return;
		}

		if ( ! s.remote || dirtyCounts( s ).total === 0 ) {
			load();
			return;
		}

		save().then( reportPostSave );
	}

	/* The editor notice that follows a save of the SEO settings made with the post: what could not be saved is said (with the button that tries again), and a save that went through says so briefly. */
	function reportPostSave() {
		var store = noticeStore();
		var s     = S();
		var left  = s.remote ? dirtyCounts( s ).total : 0;

		if ( ! store ) {
			return;
		}

		if ( left > 0 ) {
			var message = sprintf( _n( 'WordPress saved the post, but %d change in the Magnero SEO sidebar could not be saved. Your edits are kept; the sidebar says why.', 'WordPress saved the post, but %d changes in the Magnero SEO sidebar could not be saved. Your edits are kept; the sidebar says why.', left, 'magnero-seo' ), left );

			store.createNotice( 'error', message, { id: NOTICE_ID, isDismissible: true, actions: [ { label: __( 'Save SEO changes', 'magnero-seo' ), onClick: save } ] } );
			failureShown = true;
			speak( message );
		} else {
			store.createNotice( 'success', __( 'The Magnero SEO changes were saved with the post.', 'magnero-seo' ), { id: SAVED_NOTICE_ID, type: 'snackbar', isDismissible: true } );
		}
	}

	var SAVED_NOTICE_ID = 'magneroseo-seo-saved';

	/* The effect that joins the SEO settings to the saves of the post, and keeps the mark (see markPost) that lets the person press Update for SEO edits alone. */
	function useSaveWithPost( mismatch ) {
		var post  = useSelect(
			function ( select ) {
				var editor = select( 'core/editor' );

				if ( ! editor ) {
						return { ok: false, saving: false, auto: false, done: false };
				}

				return { ok: true, saving: ! ! editor.isSavingPost(), auto: ! ! editor.isAutosavingPost(), done: ! ! editor.didPostSaveRequestSucceed() };
			},
			[]
		);
		var was = useRef( false );

		useEffect(
			function () {
				var store    = noticeStore();
				var finished = was.current && ! post.saving;

				// Only a save of the post that a person asked for counts: an autosave never saves the SEO settings, and a save that failed saves nothing (the edits stay, and Update tries both again).
				was.current = post.ok && post.saving && ! post.auto;

				// A post that was saved may have changed what the sidebar reads (published, its address, its visibility): the SEO save below, or else a fresh read, brings it. Edits that are not saved are kept by the merge.
				if ( finished && post.done && ! mismatch ) {
					saveAfterPost();
				}

				var s     = S();
				var total = s.remote ? dirtyCounts( s ).total : 0;

				// The mark is put on the post while SEO changes wait, and only then: not while the post is being saved (its own edits are being settled) and not for another item than the post of this sidebar.
				if ( post.ok && ! post.saving && ! mismatch ) {
					markPost( total > 0 );
				}

				// The notice of a save that did not go through goes away by itself once nothing is unsaved.
				if ( store && failureShown && total === 0 ) {
					store.removeNotice( NOTICE_ID );
					failureShown = false;
				}
			}
		);
	}

	/* A render error inside the sidebar must not take the SEO surface with it: a box that was held is shown read-only (never editable again before a reload) and the sidebar says so. */
	var Guard = null;

	if ( Component ) {
		Guard                             = function ( props ) {
			Component.call( this, props );
			this.state = { failed: false };
		};
		Guard.prototype                   = Object.create( Component.prototype );
		Guard.prototype.constructor       = Guard;
		Guard.getDerivedStateFromError    = function () {
			return { failed: true };
		};
		Guard.prototype.componentDidCatch = function () {
			releaseAllBoxes( true );
		};
		Guard.prototype.render            = function () {
			if ( this.state.failed ) {
				// What is true depends on whether a box was ever held: one that was is read-only until the editor is loaded again (its values may be older than what the sidebar saved); one that was never
				// held was never touched and is as editable as it always was. Neither claim is made about the other.
				return el(
					'div',
					{ className: 'magneroseo-editor' },
					el(
						Notice,
						{ tone: 'bad', alert: true },
						anyEverHeld()
						? __( 'The Magnero SEO sidebar stopped working. The classic Magnero SEO boxes under the editor are shown read-only: they hold the values from when the editor was opened, and saving them is blocked so that they cannot overwrite what the sidebar saved. Reload the editor to use them again.', 'magnero-seo' )
						: __( 'The Magnero SEO sidebar stopped working. The classic Magnero SEO boxes under the editor were never hidden and work as before. Reload the editor to try the sidebar again.', 'magnero-seo' )
					)
				);
			}

			return this.props.children;
		};
	}

	function SeoPlugin() {
		var state    = useSeo();
		var core     = useCore();
		var mismatch = core.ready && ( core.type !== cfg.postType || Number( core.id ) !== Number( cfg.postId ) );
		var wanted   = JSON.stringify( wantedBoxes( state, mismatch ) );
		var body     = el( SidebarBody );

		useSaveWithPost( mismatch );

		useEffect(
			function () {
				load();

				function guard( event ) {
					if ( dirtyCounts( S() ).total > 0 ) {
						event.preventDefault();
						event.returnValue = '';
						return '';
					}
					return undefined;
				}

				window.addEventListener( 'beforeunload', guard );

				return function () {
					window.removeEventListener( 'beforeunload', guard );
					releaseAllBoxes( false );
					resetAll();
				};
			},
			[]
		);

		// The classic boxes are held only for what the sidebar holds right now, and a box that was ever held is read-only for the rest of the page (see "The classic boxes"); this effect runs
		// whenever that answer changes. The serialization guard is installed by the first hold, not here, and is never removed.
		// It also runs after every render of the plugin (a cheap look: three lookups by id, and a patch only when an answer changed), so that a box that appears after the first look (the editor moves and
		// prints its boxes) is met by the next render at the latest, with no timer and no observer to depend on; the observer below only makes the answer quicker for a while.
		var armed = useRef( '' );

		useEffect(
			function () {
				boxes.mismatch = mismatch;

				var want = syncBoxes();

				if ( armed.current !== wanted ) {
						armed.current = wanted;

					if ( want.meta || want.robots || want.schema || anyEverHeld() ) {
						watchBoxes();
					}
				}
			}
		);

		return el(
			Fragment,
			null,
			el( PluginSidebarMoreMenuItem, { target: 'magnero-seo', icon: icon( 'seo', 24 ) }, __( 'Magnero SEO', 'magnero-seo' ) ),
			el(
				PluginSidebar,
				{ name: 'magnero-seo', title: __( 'Magnero SEO', 'magnero-seo' ), icon: el( ToolbarIcon ), isPinnable: true, className: 'magneroseo-sidebar' },
				Guard ? el( Guard, null, body ) : body
			),
			el( StatusRow )
		);
	}

	wpGlobal.plugins.registerPlugin( PLUGIN, { render: SeoPlugin, icon: icon( 'seo', 24 ) } );
}() );
