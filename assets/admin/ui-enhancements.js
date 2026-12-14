/**
 * Magnero SEO admin: the behaviour that every screen and every box shares.
 *
 * Everything here is progressive enhancement of markup that PHP has already printed and that works without this file: the
 * dialogs and drawers are cards in the page, the tables scroll, the lists show all of their rows, the fields and the forms post.
 * When the script runs it names and focuses the scrolling tables, turns the dialogs and drawers into layers above the page (the
 * keyboard stays inside, Escape closes, focus returns to the button that opened them; a layer that the page marked with a hidden
 * span (data-magneroseo-initial-layer="<layer id>") or that the fragment of the address names opens by itself, once, with the
 * same engine and only when it is a layer of the page that stands where a person can see it) and replaces the confirm question of a
 * deleting button with such a layer, shows toasts, makes the select-all box of a list, filters the rows that are on a page,
 * turns marked groups into tabs, puts a template token into a field and shows the title and description of a template as a search
 * result would, opens the media library for a field that holds an image, writes the sentences under a field that the browser
 * refused and lists them at the top of its form, warns before a form with changes is left, copies a text and refreshes a running
 * job.
 *
 * What it never does: it builds every node with textContent and attributes (no markup strings, no code evaluation, no inline handler), it keeps
 * nothing in the browser, and it posts nothing. Saving is always the form of the screen, posted to the service that owns the
 * data; the controls here only fill the very fields that form already has (a token into a template, an image ID into an ID field)
 * and never send them anywhere. The one request it can make is the refresh of a marked region while a job runs: a GET of the page
 * that is open, with the login cookie of the page, no redirect followed, only while the page is visible, a bounded number of times
 * and slower after each failure; the part of the answer that has the id of that region replaces the region. Its words and its data
 * come from the page (window.magneroSeoUi, translated by PHP).
 *
 * Every function call below fits on one line: callbacks are named functions or small closures made by a function, which is also
 * the shape the PHP_CodeSniffer rules of the repository accept for JavaScript files.
 *
 * @package MagneroSEO
 */

( function () {
	'use strict';

	// A settings page has one wrapper; a classic editor or a term screen has one for each box it prints. The first one hosts the layers, the toasts and the live region.
	const config = window.magneroSeoUi;
	const roots  = Array.from( document.querySelectorAll( '.magneroseo-admin' ) );
	const root   = roots[ 0 ];

	if ( ! config || ! config.text || ! root ) {
		return;
	}

	const text    = config.text;
	const layers  = [];
	const dirties = [];
	const state   = {
		serial: 0,
		bypass: null,
		pending: null,
		confirm: null,
		toasts: null,
		live: document.getElementById( 'magneroseo-live' ),
		submitting: false
	};

	function queryAll( selector ) {
		const found = [];

		for ( const node of roots ) {
			found.push( ...node.querySelectorAll( selector ) );
		}

		return found;
	}

	function listen( type, handler, capture ) {
		for ( const node of roots ) {
			node.addEventListener( type, handler, capture );
		}
	}

	const settings = queryAll( '[data-magneroseo-form]' )[ 0 ] || null;

	const focusableSelector = 'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), summary, [tabindex]:not([tabindex="-1"])';

	// ---------------------------------------------------------------- small helpers

	function formatter( values ) {
		let next = 0;

		return function ( match, position ) {
			const at = undefined === position ? next++ : Number( position ) - 1;

			return undefined === values[ at ] ? '' : String( values[ at ] );
		};
	}

	function format( pattern, values ) {
		return String( pattern ).replace( /%(?:(\d)\$)?[sd]/g, formatter( values ) );
	}

	function uid( prefix ) {
		state.serial += 1;

		return prefix + state.serial;
	}

	function make( tag, className, content ) {
		const node = document.createElement( tag );

		if ( className ) {
			node.className = className;
		}

		if ( undefined !== content ) {
			node.textContent = content;
		}

		return node;
	}

	function makeButton( className, label ) {
		const button = make( 'button', className, label );

		button.type = 'button';

		return button;
	}

	function setRegionText( region, message ) {
		return function () {
			region.textContent = message;
		};
	}

	// A live region only speaks when its text changes, so it is emptied first and filled a moment later.
	function announce( message ) {
		if ( ! state.live ) {
			state.live = make( 'p', 'magneroseo-live' );
			state.live.setAttribute( 'role', 'status' );
			root.appendChild( state.live );
		}

		state.live.textContent = '';
		window.setTimeout( setRegionText( state.live, message ), 60 );
	}

	function isVisible( element ) {
		return ! element.hidden && element.getClientRects().length > 0;
	}

	function focusables( container ) {
		return Array.from( container.querySelectorAll( focusableSelector ) ).filter( isVisible );
	}

	function elementById( id ) {
		return id ? document.getElementById( id ) : null;
	}

	function inRoot( element ) {
		return null !== element && roots.some( ( node ) => node.contains( element ) );
	}

	function dispatch( element, type ) {
		element.dispatchEvent( new Event( type, { bubbles: true } ) );
	}

	// ---------------------------------------------------------------- scrolling tables and code blocks get a name and focus

	function previousHeading( node ) {
		const scope    = node.closest( '.magneroseo-card, .magneroseo-section, .magneroseo-screen' ) || root;
		const headings = Array.from( scope.querySelectorAll( 'h2, h3, h4' ) );
		let found      = null;

		for ( const heading of headings ) {
			if ( heading.compareDocumentPosition( node ) & Node.DOCUMENT_POSITION_FOLLOWING ) {
				found = heading;
			}
		}

		return found;
	}

	function regionName( region, fallback ) {
		const given   = region.getAttribute( 'aria-label' ) || region.getAttribute( 'data-magneroseo-label' );
		const caption = region.querySelector( 'caption' );
		const heading = previousHeading( region );

		if ( given ) {
			return given;
		}

		if ( caption && '' !== caption.textContent.trim() ) {
			return caption.textContent.trim();
		}

		if ( heading && '' !== heading.textContent.trim() ) {
			return heading.textContent.trim();
		}

		return fallback;
	}

	function makeRegion( fallback ) {
		return function ( region ) {
			region.setAttribute( 'role', 'region' );
			region.setAttribute( 'aria-label', regionName( region, fallback ) );

			if ( ! region.hasAttribute( 'tabindex' ) ) {
				region.tabIndex = 0;
			}
		};
	}

	queryAll( '.magneroseo-table-wrap' ).forEach( makeRegion( text.tableName ) );
	queryAll( 'pre.magneroseo-code' ).forEach( makeRegion( text.codeName ) );

	// ---------------------------------------------------------------- dialogs and drawers

	function isKept( element ) {
		return element.matches( 'script, style, link, template, .magneroseo-toasts, .magneroseo-live, [data-magneroseo-keep]' ) || element.hasAttribute( 'inert' );
	}

	// Everything that is not the layer and not a part of its path to the document is made inert, so that neither the keyboard nor a screen reader leaves the layer.
	function inertAround( layer ) {
		const changed = [];
		let node      = layer;

		while ( node && node !== document.documentElement ) {
			const parent = node.parentElement;

			if ( parent ) {
				for ( const sibling of Array.from( parent.children ) ) {
					if ( sibling !== node && ! isKept( sibling ) ) {
						sibling.setAttribute( 'inert', '' );
						changed.push( sibling );
					}
				}
			}

			node = parent;
		}

		return changed;
	}

	function releaseInert( element ) {
		element.removeAttribute( 'inert' );
	}

	function layerPanel( layer ) {
		return layer.querySelector( '.magneroseo-dialog-panel, .magneroseo-drawer-panel' ) || layer;
	}

	function firstFocus( layer ) {
		const marked = layer.querySelector( '[data-magneroseo-autofocus]' );
		const body   = layer.querySelector( '.magneroseo-dialog-body, .magneroseo-drawer-body' );
		const inside = body ? focusables( body )[ 0 ] : null;

		return marked || inside || focusables( layerPanel( layer ) )[ 0 ] || layerPanel( layer );
	}

	function entryOf( layer ) {
		return layers.find( ( entry ) => entry.layer === layer );
	}

	function openLayer( layer, opener ) {
		if ( ! layer.hidden || entryOf( layer ) ) {
			return;
		}

		const entry = {
			layer: layer,
			opener: opener || document.activeElement,
			inert: inertAround( layer )
		};

		layers.push( entry );
		layer.hidden = false;
		firstFocus( layer ).focus();
	}

	function closeLayer( layer ) {
		const entry = entryOf( layer );

		if ( ! entry ) {
			return;
		}

		layers.splice( layers.indexOf( entry ), 1 );
		entry.inert.forEach( releaseInert );
		layer.hidden = true;

		if ( entry.opener && document.contains( entry.opener ) && 'function' === typeof entry.opener.focus ) {
			entry.opener.focus();
		}
	}

	function onLayerBackdrop( event ) {
		if ( event.target === event.currentTarget && ! event.currentTarget.hasAttribute( 'data-magneroseo-static' ) ) {
			closeLayer( event.currentTarget );
		}
	}

	function prepareLayer( layer ) {
		layer.setAttribute( 'role', layer.getAttribute( 'data-magneroseo-role' ) || 'dialog' );
		layer.setAttribute( 'aria-modal', 'true' );
		layer.hidden = true;
		layer.addEventListener( 'click', onLayerBackdrop );
	}

	function onOpenClick( event ) {
		const button = event.target instanceof Element ? event.target.closest( '[data-magneroseo-open]' ) : null;

		if ( ! button || ! inRoot( button ) ) {
			return;
		}

		const layer = elementById( button.getAttribute( 'data-magneroseo-open' ) );

		if ( inRoot( layer ) && layer.hasAttribute( 'data-magneroseo-layer' ) ) {
			event.preventDefault();
			openLayer( layer, button );
		}
	}

	function onCloseClick( event ) {
		const button = event.target instanceof Element ? event.target.closest( '[data-magneroseo-close]' ) : null;
		const layer  = button ? button.closest( '[data-magneroseo-layer]' ) : null;

		if ( layer ) {
			event.preventDefault();
			closeLayer( layer );
		}
	}

	// The keyboard stays inside the top layer; Escape closes it.
	function onLayerKeydown( event ) {
		if ( 0 === layers.length ) {
			return;
		}

		const top = layers[ layers.length - 1 ];

		if ( 'Escape' === event.key && ! top.layer.hasAttribute( 'data-magneroseo-static' ) ) {
			event.preventDefault();
			event.stopPropagation();
			closeLayer( top.layer );

			return;
		}

		if ( 'Tab' !== event.key ) {
			return;
		}

		const stops = focusables( layerPanel( top.layer ) );

		if ( 0 === stops.length ) {
			event.preventDefault();
			layerPanel( top.layer ).focus();

			return;
		}

		const first = stops[ 0 ];
		const last  = stops[ stops.length - 1 ];

		if ( ! layerPanel( top.layer ).contains( document.activeElement ) ) {
			event.preventDefault();
			first.focus();
		} else if ( event.shiftKey && document.activeElement === first ) {
			event.preventDefault();
			last.focus();
		} else if ( ! event.shiftKey && document.activeElement === last ) {
			event.preventDefault();
			first.focus();
		}
	}

	// The button that opens a layer is shown, and the link that leads to the layer where it stands on the page (printed just before it) is put away.
	function showOpener( button ) {
		const layer  = elementById( button.getAttribute( 'data-magneroseo-open' ) );
		const before = button.previousElementSibling;

		if ( inRoot( layer ) && layer.hasAttribute( 'data-magneroseo-layer' ) ) {
			button.hidden = false;

			if ( before && before.hasAttribute( 'data-magneroseo-fallback' ) ) {
				before.hidden = true;
			}
		}
	}

	queryAll( '[data-magneroseo-layer]' ).forEach( prepareLayer );
	queryAll( '[data-magneroseo-open]' ).forEach( showOpener );
	document.addEventListener( 'click', onOpenClick );
	document.addEventListener( 'click', onCloseClick );
	document.addEventListener( 'keydown', onLayerKeydown, true );

	// ---------------------------------------------------------------- a layer that opens by itself: a marker the page prints, or the fragment of the address

	// The layer a name points at, or null. It must be a layer (the one engine above) of one of the wrappers of this page. Nothing else is opened: no other element, and nothing that the page did not mark as a layer.
	function layerNamed( id ) {
		const layer = elementById( id );

		if ( ! layer || ! inRoot( layer ) || ! layer.hasAttribute( 'data-magneroseo-layer' ) || null === layer.parentElement ) {
			return null;
		}

		return layer;
	}

	// A layer may stand in a section or a tab panel that is not the open one. Opening it there would show a window nobody can see and send the keyboard into it, so the section tab and the tab panel that hold it
	// are made current first, by the very controls a person would press (the click of the tab, revealPanel()). Whether it then stands where it can be seen is the answer: a layer of another screen of the page is
	// still hidden, and is not for this visit.
	function revealLayerPlace( layer ) {
		const screen  = layer.closest( '.magneroseo-screen[data-screen]' );
		const section = layer.closest( '.magneroseo-section[aria-labelledby]' );
		const tab     = section && section.hidden ? elementById( section.getAttribute( 'aria-labelledby' ) ) : null;

		// A screen that is not the open one is refused first, before any tab of it is touched.
		if ( screen && screen.hidden ) {
			return false;
		}

		if ( tab ) {
			tab.click();
		}

		revealPanel( layer );

		return null === layer.parentElement.closest( '[hidden]' );
	}

	// The button that opens the layer by hand, when there is one: focus goes back to it when the layer is closed, as after any other opening.
	function openerOf( id ) {
		return queryAll( '[data-magneroseo-open]' ).find( ( button ) => id === button.getAttribute( 'data-magneroseo-open' ) ) || null;
	}

	// Opens the layer a name points at, when it can be shown; says whether it was.
	function openNamedLayer( id ) {
		const layer = layerNamed( id );

		if ( ! layer || ! revealLayerPlace( layer ) ) {
			return false;
		}

		openLayer( layer, openerOf( id ) );

		return true;
	}

	// The marker is a hidden span that the server prints only when the request asked for something that has a layer (the edit of a rule, the retry of a job, the conversion of a log entry), with the
	// fixed id of that layer. The first marker that names a layer that can be shown is opened; the server alone decides whether the request, the permission and the object allow it, and this does
	// not look at the address, the query or the permission.
	function openMarkedLayer() {
		for ( const marker of queryAll( '[data-magneroseo-initial-layer]' ) ) {
			if ( openNamedLayer( marker.getAttribute( 'data-magneroseo-initial-layer' ) || '' ) ) {
				return;
			}
		}
	}

	// A fragment that names a layer opens it, on the load of the page and when the fragment changes. A fragment that cannot be decoded, names nothing, or names something that is not a layer of this page
	// is left alone, as is a layer that is open already (openLayer asks first).
	function hashLayerId() {
		try {
			return decodeURIComponent( window.location.hash.replace( /^#/, '' ) );
		} catch ( error ) {
			return '';
		}
	}

	// A fragment that names an element INSIDE a layer (a section, a card or a form that stood on the page before its content moved into a dialog or a drawer, so that an old link still lands) opens the nearest layer
	// that holds it, with the same engine as a fragment that names the layer. The element must be of this page (inRoot), must not be a layer itself (that is the case above and stays as it is), and the layer that holds it
	// must be a prepared layer of the page with an id that finds it again (the question dialog that the script builds has none). A layer that cannot be shown (the screen of the page that is not open, a layer that
	// stands in another layer that is closed) is not opened, and then nothing was touched. Only once the layer is open are the tabs between the element and the layer made current (revealPanel(): the controls a person
	// would press). The fragment is read as an id by fragmentId() (a malformed escape, a long text or a character no id has is nothing); nothing from the query or from a selector is used.
	//
	// Focus: openLayer() has already put focus on the first visible control of the layer (firstFocus() asks focusables(), which skips whatever is hidden, so it is a control of the tab that was current). If the element
	// stands in another tab of the layer, revealPanel() then hides that tab and the control that had focus is gone (focus falls to the page). So, once the tabs are made current, focus is placed again, in a visible control
	// of the layer: the element itself when it is a control, else the first visible control inside it, else (when focus was lost or is no longer visible) the first control that firstFocus() finds now, in the tab that is
	// current now. A layer that was already open is not touched (nothing is opened, nothing is moved).
	function focusFragmentTarget( layer, target ) {
		const own = target.matches( focusableSelector ) && isVisible( target ) ? target : focusables( target )[ 0 ];

		if ( own ) {
			own.focus();

			return;
		}

		if ( ! layerPanel( layer ).contains( document.activeElement ) || ! isVisible( document.activeElement ) ) {
			firstFocus( layer ).focus();
		}

		if ( 'function' === typeof target.scrollIntoView ) {
			target.scrollIntoView( { block: 'nearest' } );
		}
	}

	function openFragmentInLayer() {
		const id     = fragmentId();
		const target = '' === id ? null : elementById( id );

		if ( ! inRoot( target ) || target.hasAttribute( 'data-magneroseo-layer' ) ) {
			return false;
		}

		const layer = target.closest( '[data-magneroseo-layer]' );

		if ( ! layer || '' === layer.id || layerNamed( layer.id ) !== layer ) {
			return false;
		}

		const closed = layer.hidden;

		if ( ! openNamedLayer( layer.id ) ) {
			return false;
		}

		if ( closed ) {
			revealPanel( target );
			focusFragmentTarget( layer, target );
		}

		return true;
	}

	function openHashLayer() {
		const id = hashLayerId();

		return '' !== id && ( openNamedLayer( id ) || openFragmentInLayer() );
	}

	// At load the page shows one layer at most: the one the fragment names when it names one that can be shown, otherwise the one the marker names. Two different layers are never stacked by the start.
	function openInitialLayer() {
		if ( ! openHashLayer() ) {
			openMarkedLayer();
		}
	}

	// A fragment that changes later opens its layer only when no layer is open: a window that is open (and may hold unsaved input) is never replaced or stacked over by a change of the address.
	function onHashLayerChange() {
		if ( 0 === layers.length ) {
			openHashLayer();
		}
	}

	// They are called at the end of the script ("ready", below), when every tab, panel and layer of the page has been prepared, so that the answer to "is it where a person can see it" is the final one.

	// ---------------------------------------------------------------- the question before a button that deletes

	// admin.js asks with the browser's own question when this script is not here; with it the question is a dialog whose safe answer has focus.
	function confirmNeeded( rule ) {
		const parts  = rule.split( ':' );
		const select = elementById( parts[ 0 ] );

		return null !== select && select.value === parts[ 1 ];
	}

	function onConfirmAnswer( event ) {
		const answered = event.target instanceof Element ? event.target.closest( '[data-magneroseo-answer]' ) : null;
		const button   = state.pending;

		if ( ! answered ) {
			return;
		}

		closeLayer( state.confirm );
		state.pending = null;

		if ( 'yes' === answered.getAttribute( 'data-magneroseo-answer' ) && button ) {
			proceedWith( button );
		}
	}

	function buildConfirm() {
		const layer = make( 'div', 'magneroseo-dialog' );
		const panel = make( 'div', 'magneroseo-dialog-panel' );
		const head  = make( 'header', 'magneroseo-dialog-head' );
		const title = make( 'h3', '', text.confirmTitle );
		const body  = make( 'div', 'magneroseo-dialog-body' );
		const foot  = make( 'footer', 'magneroseo-dialog-foot' );
		const no    = makeButton( 'button button-secondary', text.cancel );
		const yes   = makeButton( 'button button-primary magneroseo-button-danger', text.confirm );
		const note  = make( 'p', '' );

		title.id = uid( 'magneroseo-confirm-title-' );
		note.setAttribute( 'data-magneroseo-confirm-message', '' );
		layer.setAttribute( 'data-magneroseo-layer', 'dialog' );
		layer.setAttribute( 'data-magneroseo-role', 'alertdialog' );
		layer.setAttribute( 'aria-labelledby', title.id );
		panel.tabIndex = -1;
		no.setAttribute( 'data-magneroseo-answer', 'no' );
		no.setAttribute( 'data-magneroseo-autofocus', '' );
		yes.setAttribute( 'data-magneroseo-answer', 'yes' );
		head.appendChild( title );
		body.appendChild( note );
		foot.appendChild( no );
		foot.appendChild( yes );
		panel.appendChild( head );
		panel.appendChild( body );
		panel.appendChild( foot );
		layer.appendChild( panel );
		layer.addEventListener( 'click', onConfirmAnswer );
		prepareLayer( layer );
		root.appendChild( layer );

		return layer;
	}

	function proceedWith( button ) {
		const message = button.getAttribute( 'data-magneroseo-confirm' ) || '';

		// The button is clicked again with its question removed, so that nothing asks twice; the question is put back at once.
		state.bypass = button;
		button.removeAttribute( 'data-magneroseo-confirm' );
		button.click();
		button.setAttribute( 'data-magneroseo-confirm', message );
		state.bypass = null;
	}

	function onConfirmClick( event ) {
		const button = event.target instanceof Element ? event.target.closest( 'button[data-magneroseo-confirm]' ) : null;

		if ( ! button || ! inRoot( button ) || state.bypass === button ) {
			return;
		}

		const rule = button.getAttribute( 'data-magneroseo-confirm-if' ) || '';

		if ( '' !== rule && ! confirmNeeded( rule ) ) {
			return;
		}

		// Stopped here, in the capture phase, so that the question of admin.js (the browser's own) is never asked as well.
		event.preventDefault();
		event.stopPropagation();

		if ( ! state.confirm ) {
			state.confirm = buildConfirm();
		}

		state.confirm.querySelector( '[data-magneroseo-confirm-message]' ).textContent = button.getAttribute( 'data-magneroseo-confirm' ) || '';

		state.pending = button;
		openLayer( state.confirm, button );
	}

	document.addEventListener( 'click', onConfirmClick, true );

	// ---------------------------------------------------------------- toasts

	function toastBox() {
		if ( ! state.toasts ) {
			state.toasts = make( 'div', 'magneroseo-toasts' );
			state.toasts.setAttribute( 'role', 'region' );
			state.toasts.setAttribute( 'aria-label', text.notifications );
			state.toasts.setAttribute( 'aria-live', 'polite' );
			root.appendChild( state.toasts );
		}

		return state.toasts;
	}

	function removeToast( item ) {
		return function () {
			if ( item.parentNode ) {
				item.parentNode.removeChild( item );
			}
		};
	}

	// A toast confirms what just happened. A failure stays until it is closed; the rest goes away by itself.
	function toast( message, kind ) {
		const item  = make( 'div', 'magneroseo-toast' + ( kind ? ' is-' + kind : '' ) );
		const words = make( 'p', 'magneroseo-toast-text', message );
		const close = makeButton( 'magneroseo-icon-button', '×' );

		close.setAttribute( 'aria-label', text.close );
		close.addEventListener( 'click', removeToast( item ) );
		item.appendChild( words );
		item.appendChild( close );
		toastBox().appendChild( item );

		if ( 'error' !== kind ) {
			window.setTimeout( removeToast( item ), 7000 );
		}
	}

	config.toast = toast;

	// The message that WordPress prints after a save becomes a toast; the notice itself stays in the page for the person who has no script.
	function convertNotice( notice ) {
		const words = notice.querySelector( 'p' );

		if ( words && '' !== words.textContent.trim() ) {
			toast( words.textContent.trim(), 'success' );
			notice.hidden = true;
		}
	}

	queryAll( '.notice.notice-success.settings-error' ).forEach( convertNotice );

	// ---------------------------------------------------------------- lists: select all

	function rowBoxes( table ) {
		return Array.from( table.querySelectorAll( 'tbody td.check-column input[type="checkbox"]' ) ).filter( isEnabled );
	}

	function isEnabled( box ) {
		return ! box.disabled;
	}

	function isChecked( box ) {
		return box.checked;
	}

	function markRow( box ) {
		const row = box.closest( 'tr' );

		if ( row ) {
			row.classList.toggle( 'is-selected', box.checked );
		}
	}

	function paintStatus( table, picked ) {
		const message = 0 === picked ? text.noneSelected : format( text.selected, [ picked ] );

		queryAll( '[data-magneroseo-selection-status]' ).forEach( paintOne( table.id, message ) );
		queryAll( '[data-magneroseo-needs-selection]' ).forEach( gateOne( table.id, picked ) );
		queryAll( '[data-magneroseo-selectionbar]' ).forEach( showBar( table.id, picked ) );
	}

	// The bar of what to do with the rows that are picked (data-magneroseo-selectionbar="<table id>") is there while at least one row is picked, as the bulk bar of the original design is. The server prints it
	// without the hidden attribute, so without the script (or for a list whose rows have no check boxes) it stays where it is, with every control it holds.
	function showBar( id, picked ) {
		return function ( element ) {
			if ( element.getAttribute( 'data-magneroseo-selectionbar' ) === id ) {
				element.hidden = 0 === picked;
			}
		};
	}

	function paintOne( id, message ) {
		return function ( element ) {
			if ( element.getAttribute( 'data-magneroseo-selection-status' ) === id ) {
				element.textContent = message;
			}
		};
	}

	function gateOne( id, picked ) {
		return function ( element ) {
			if ( element.getAttribute( 'data-magneroseo-needs-selection' ) === id ) {
				element.disabled = 0 === picked;
			}
		};
	}

	function refreshSelection( table, all ) {
		const boxes  = rowBoxes( table );
		const picked = boxes.filter( isChecked ).length;

		boxes.forEach( markRow );

		if ( all ) {
			all.checked       = boxes.length > 0 && picked === boxes.length;
			all.indeterminate = picked > 0 && picked < boxes.length;
		}

		paintStatus( table, picked );
	}

	function nameRowBox( box ) {
		if ( ! box.getAttribute( 'aria-label' ) && ( ! box.labels || 0 === box.labels.length ) ) {
			box.setAttribute( 'aria-label', text.selectRow );
		}
	}

	function selectAllRows( table, all ) {
		return function () {
			rowBoxes( table ).forEach( setBox( all.checked ) );
			refreshSelection( table, all );
		};
	}

	function setBox( checked ) {
		return function ( box ) {
			box.checked = checked;
		};
	}

	function watchRows( table, all ) {
		return function () {
			refreshSelection( table, all );
		};
	}

	function bindSelection( table ) {
		const head = table.querySelector( 'thead th.check-column' );
		let all    = head ? head.querySelector( 'input[type="checkbox"]' ) : null;

		if ( ! table.id || ! head ) {
			return;
		}

		if ( ! all ) {
			all      = make( 'input', 'magneroseo-select-all' );
			all.type = 'checkbox';
			all.setAttribute( 'aria-label', text.selectAll );
			head.appendChild( all );
		}

		rowBoxes( table ).forEach( nameRowBox );
		all.addEventListener( 'change', selectAllRows( table, all ) );
		table.addEventListener( 'change', watchRows( table, all ) );
		window.addEventListener( 'pageshow', watchRows( table, all ) );
		refreshSelection( table, all );
	}

	queryAll( 'table.magneroseo-table' ).forEach( bindSelection );

	// ---------------------------------------------------------------- lists and cards: filter what is on the page

	function itemText( item ) {
		return ( item.getAttribute( 'data-magneroseo-text' ) || item.textContent ).toLowerCase();
	}

	// A card that has a switch is on or off by the switch; a card with only a status says it in data-magneroseo-state. A card that needs attention says so too.
	function itemState( item ) {
		const flipped   = item.querySelector( '[role="switch"]' );
		const attention = item.hasAttribute( 'data-magneroseo-attention' ) || null !== item.querySelector( '.magneroseo-badge.is-danger:not([hidden]), .magneroseo-badge.is-warning:not([hidden]), .magneroseo-toggle-note[data-state]:not([hidden])' );

		if ( attention ) {
			return 'attention';
		}

		if ( flipped ) {
			return 'true' === flipped.getAttribute( 'aria-checked' ) ? 'on' : 'off';
		}

		return item.getAttribute( 'data-magneroseo-state' ) || '';
	}

	function wantedValue( filter ) {
		const pressed = filter.buttons.find( ( button ) => 'true' === button.getAttribute( 'aria-pressed' ) );

		return pressed ? pressed.getAttribute( 'data-magneroseo-filter-value' ) : 'all';
	}

	function matches( item, needle, wanted ) {
		const word = '' === needle || itemText( item ).indexOf( needle ) >= 0;
		const fits = 'all' === wanted || itemState( item ) === wanted;

		return word && fits;
	}

	function applyFilter( filter ) {
		const needle = filter.search ? filter.search.value.trim().toLowerCase() : '';
		const wanted = wantedValue( filter );
		const items  = Array.from( filter.scope.querySelectorAll( filter.selector ) );
		let shown    = 0;

		for ( const item of items ) {
			const keep = matches( item, needle, wanted );

			item.hidden = ! keep;
			shown      += keep ? 1 : 0;
		}

		if ( filter.count ) {
			filter.count.textContent = 0 === shown && items.length > 0 ? text.nothingMatches : format( text.shown, [ shown, items.length ] );
		}

		if ( filter.empty ) {
			filter.empty.hidden = shown > 0 || 0 === items.length;
		}
	}

	function onFilterChange( filter ) {
		return function () {
			applyFilter( filter );
		};
	}

	function onFilterButton( filter ) {
		return function ( event ) {
			const button = event.target instanceof Element ? event.target.closest( '[data-magneroseo-filter-value]' ) : null;

			if ( ! button ) {
				return;
			}

			filter.buttons.forEach( unpress );
			button.setAttribute( 'aria-pressed', 'true' );
			applyFilter( filter );
		};
	}

	function unpress( button ) {
		button.setAttribute( 'aria-pressed', 'false' );
	}

	function findEmpty( id ) {
		return Array.from( queryAll( '[data-magneroseo-filter-empty]' ) ).find( ( element ) => element.getAttribute( 'data-magneroseo-filter-empty' ) === id );
	}

	function bindFilter( bar ) {
		const id    = bar.getAttribute( 'data-magneroseo-filter' ) || '';
		const scope = elementById( id );

		if ( ! scope ) {
			return;
		}

		const filter = {
			scope: scope,
			selector: bar.getAttribute( 'data-magneroseo-filter-items' ) || 'tbody tr',
			search: bar.querySelector( '[data-magneroseo-filter-search]' ),
			buttons: Array.from( bar.querySelectorAll( '[data-magneroseo-filter-value]' ) ),
			count: bar.querySelector( '[data-magneroseo-filter-count]' ),
			empty: findEmpty( id )
		};

		if ( filter.search ) {
			filter.search.addEventListener( 'input', onFilterChange( filter ) );
		}

		bar.addEventListener( 'click', onFilterButton( filter ) );

		// A switch that is pressed on the page, or a status that changes after a save, moves a card from one filter to another.
		if ( 'function' === typeof MutationObserver ) {
			new MutationObserver( onFilterChange( filter ) ).observe( scope, { attributes: true, attributeFilter: [ 'aria-checked', 'data-state', 'class' ], subtree: true } );
		}

		bar.hidden = false;
		applyFilter( filter );
	}

	queryAll( '[data-magneroseo-filter]' ).forEach( bindFilter );

	// ---------------------------------------------------------------- tabs inside a panel

	function isTabPanel( child ) {
		return child.hasAttribute( 'data-magneroseo-tabpanel' );
	}

	function selectPanel( set, index, focus ) {
		const total = set.tabs.length;

		for ( let position = 0; position < total; position++ ) {
			const on = position === index;

			set.tabs[ position ].setAttribute( 'aria-selected', on ? 'true' : 'false' );
			set.tabs[ position ].tabIndex = on ? 0 : -1;
			set.panels[ position ].hidden = ! on;
		}

		if ( focus ) {
			set.tabs[ index ].focus();
		}
	}

	// A tab that the person picks is written into the address (without a new history entry) when its panel has an id of its own (a section of a screen), so that a
	// save or a reload comes back to it. A panel of a dialog or a drawer, and a panel whose id the script made up, leave the address alone.
	function rememberPanel( set, index ) {
		const panel = set.panels[ index ];

		if ( set.stable[ index ] && ! panel.closest( '[data-magneroseo-layer]' ) && window.history && 'function' === typeof window.history.replaceState ) {
			window.history.replaceState( window.history.state, '', '#' + panel.id );
		}
	}

	function makePanelClick( set, index ) {
		return function () {
			selectPanel( set, index, false );
			rememberPanel( set, index );
		};
	}

	function makePanelKeydown( set, index ) {
		return function ( event ) {
			const rtl      = 'rtl' === window.getComputedStyle( root ).direction;
			const forward  = set.vertical ? 'ArrowDown' : ( rtl ? 'ArrowLeft' : 'ArrowRight' );
			const backward = set.vertical ? 'ArrowUp' : ( rtl ? 'ArrowRight' : 'ArrowLeft' );
			const last     = set.tabs.length - 1;
			let target     = -1;

			if ( event.key === forward ) {
				target = index === last ? 0 : index + 1;
			} else if ( event.key === backward ) {
				target = 0 === index ? last : index - 1;
			} else if ( 'Home' === event.key ) {
				target = 0;
			} else if ( 'End' === event.key ) {
				target = last;
			}

			if ( target >= 0 ) {
				event.preventDefault();
				selectPanel( set, target, true );
				rememberPanel( set, target );
			}
		};
	}

	const tabsets = [];

	function addTab( set, list, panel, index ) {
		const tab = makeButton( 'magneroseo-tab', panel.getAttribute( 'data-label' ) || '' );

		set.stable[ index ] = '' !== panel.id;
		panel.id            = panel.id || uid( 'magneroseo-panel-' );
		tab.id              = panel.id + '-tab';
		tab.setAttribute( 'role', 'tab' );
		tab.setAttribute( 'aria-controls', panel.id );
		panel.setAttribute( 'role', 'tabpanel' );
		panel.setAttribute( 'aria-labelledby', tab.id );
		tab.addEventListener( 'click', makePanelClick( set, index ) );
		tab.addEventListener( 'keydown', makePanelKeydown( set, index ) );
		set.tabs.push( tab );
		list.appendChild( tab );
	}

	function makeTabAdder( set, list ) {
		return function ( panel, index ) {
			addTab( set, list, panel, index );
		};
	}

	function bindTabset( element ) {
		const panels = Array.from( element.children ).filter( isTabPanel );

		if ( panels.length < 2 ) {
			return;
		}

		const vertical = 'vertical' === element.getAttribute( 'data-magneroseo-tabset' );
		const list     = make( 'div', 'magneroseo-tabs' + ( vertical ? ' is-vertical' : '' ) );
		const set      = {
			element: element,
			vertical: vertical,
			tabs: [],
			panels: panels,
			stable: []
		};

		list.setAttribute( 'role', 'tablist' );
		list.setAttribute( 'aria-orientation', vertical ? 'vertical' : 'horizontal' );
		list.setAttribute( 'aria-label', element.getAttribute( 'data-magneroseo-label' ) || '' );

		panels.forEach( makeTabAdder( set, list ) );

		element.insertBefore( list, panels[ 0 ] );
		element.classList.add( 'is-tabbed' );
		selectPanel( set, 0, false );
		tabsets.push( set );
	}

	queryAll( '[data-magneroseo-tabset]' ).forEach( bindTabset );

	// The panel of a group of tabs that is the nearest one of an element, and the panels that hold that panel in their turn (a group of tabs may stand in a panel of another one), outermost last.
	function panelsAround( element ) {
		const found = [];
		let panel   = element.closest( '[data-magneroseo-tabpanel]' );

		while ( panel ) {
			found.push( panel );
			panel = panel.parentElement ? panel.parentElement.closest( '[data-magneroseo-tabpanel]' ) : null;
		}

		return found;
	}

	function revealOwnPanel( panel ) {
		for ( const set of tabsets ) {
			const index = set.panels.indexOf( panel );

			if ( index >= 0 ) {
				selectPanel( set, index, false );
			}
		}
	}

	// A field that the browser refuses, a link to a panel (#id) or a layer that has to be shown opens the panel that holds it, and the panel that holds that one, up to the outermost: the controls that
	// are pressed are the ones of each group of tabs (selectPanel), so a nested group shows its panel and the group around it shows the panel that holds the nested group.
	function revealPanel( element ) {
		panelsAround( element ).forEach( revealOwnPanel );
	}

	// The fragment of the address as an id, or an empty text when it cannot be one (a malformed escape, a text that is too long, a character that no id of this page has): it is only used to look an element up.
	function fragmentId() {
		const raw = window.location.hash.replace( /^#/, '' );

		if ( '' === raw || raw.length > 600 ) {
			return '';
		}

		try {
			const id = decodeURIComponent( raw );

			return id.length <= 200 && /^[A-Za-z0-9_:.-]+$/.test( id ) ? id : '';
		} catch ( error ) {
			return '';
		}
	}

	// A fragment that names an element of this page opens the panels that hold it, but only inside the screen that is open (an element of a screen that is not shown is left alone: a fragment never opens
	// another screen here, the script of the page does that for a link to a section), never an element of a layer (the engine of the layers owns those, below) and never while a layer is open (a window
	// that may hold input is not covered by a change of the address). Nothing is clicked, nothing takes focus, the window is not moved.
	function openPanelHash() {
		const id     = fragmentId();
		const target = '' === id ? null : elementById( id );

		if ( ! inRoot( target ) || 0 !== layers.length || null !== target.closest( '[data-magneroseo-layer]' ) ) {
			return;
		}

		const screen = target.closest( '.magneroseo-screen[data-screen]' );

		if ( screen && screen.hidden ) {
			return;
		}

		revealPanel( target );
	}

	window.addEventListener( 'hashchange', openPanelHash );
	openPanelHash();

	// ---------------------------------------------------------------- template tokens and the preview of a title

	function onTokenClick( event ) {
		const button = event.target instanceof Element ? event.target.closest( 'button[data-magneroseo-token]' ) : null;
		const bar    = button ? button.closest( '[data-magneroseo-tokens]' ) : null;
		const target = bar ? elementById( bar.getAttribute( 'data-magneroseo-tokens' ) ) : null;

		if ( ! target || target.disabled || target.readOnly ) {
			return;
		}

		const token = button.getAttribute( 'data-magneroseo-token' ) || '';
		const start = null === target.selectionStart ? target.value.length : target.selectionStart;
		const end   = null === target.selectionEnd ? target.value.length : target.selectionEnd;

		target.setRangeText( token, start, end, 'end' );
		target.focus();
		dispatch( target, 'input' );
	}

	function showTokenBar( bar ) {
		if ( elementById( bar.getAttribute( 'data-magneroseo-tokens' ) ) ) {
			bar.hidden = false;
		}
	}

	queryAll( '[data-magneroseo-tokens]' ).forEach( showTokenBar );
	listen( 'click', onTokenClick );

	// The same rules as the template engine of the plugin (Domain\TemplateEngine): known tokens are replaced, unknown ones are empty, the
	// separator goes where the tokens next to it are not empty, and white space is collapsed. The values are those of a real page of the site.
	const mark = '\u001f';

	function squash( value ) {
		return String( value ).replace( /\s+/g, ' ' ).trim();
	}

	function tokenReplacer( values ) {
		return function ( match, name ) {
			if ( 'separator' === name ) {
				return mark;
			}

			return Object.prototype.hasOwnProperty.call( values, name ) ? squash( values[ name ] ) : '';
		};
	}

	function renderTemplate( template, values, separator ) {
		const known = squash( template ).replace( /\{([A-Za-z_][A-Za-z0-9_]*)\}/g, tokenReplacer( values ) );
		let result  = squash( known );

		result = result.replace( /\u001f(?:\s*\u001f)+/g, mark );
		result = result.replace( /^(?:\s*\u001f)+\s*/, '' );
		result = result.replace( /\s*(?:\u001f\s*)+$/, '' );

		return squash( result.split( mark ).join( squash( separator ) ) );
	}

	function fieldValue( id ) {
		const field = elementById( id );

		return field ? String( field.value ) : '';
	}

	function firstRendered( templates, values, separator ) {
		for ( const template of templates ) {
			if ( '' !== template ) {
				const rendered = renderTemplate( template, values, separator );

				if ( '' !== rendered ) {
					return rendered;
				}
			}
		}

		return '';
	}

	// The real values of the page a preview is made from: the ones the page printed in the box itself (a post or a term that is being edited), else the ones of the
	// context the settings screen handed over.
	function previewData( box ) {
		const own = box.getAttribute( 'data-magneroseo-preview-data' );

		if ( own ) {
			try {
				return JSON.parse( own );
			} catch ( error ) {
				return null;
			}
		}

		return config.preview && config.preview.contexts ? config.preview.contexts[ box.getAttribute( 'data-magneroseo-preview' ) ] : null;
	}

	// The templates that are used, in order, when the field of the preview makes no text: a list the page printed (the box of an object: its type, then the site), or
	// the value of another field (the settings screen).
	function fallbackTemplates( box, listAttribute, fieldAttribute ) {
		const listed = box.getAttribute( listAttribute );

		if ( listed ) {
			try {
				const parsed = JSON.parse( listed );

				return Array.isArray( parsed ) ? parsed.map( String ) : [];
			} catch ( error ) {
				return [];
			}
		}

		return [ fieldValue( box.getAttribute( fieldAttribute ) ) ];
	}

	// A title that is typed in the editor (a post, a term) is the value of {title} while it is typed.
	function liveValues( box, values ) {
		const source = elementById( box.getAttribute( 'data-magneroseo-title-source' ) );
		const live   = Object.assign( {}, values );

		if ( source && '' !== source.value.trim() ) {
			live.title = source.value.trim();

			if ( box.hasAttribute( 'data-magneroseo-title-term' ) ) {
				live.term = source.value.trim();
			}
		}

		return live;
	}

	function paintPreview( box ) {
		const data = previewData( box );

		if ( ! data ) {
			return;
		}

		const separator  = ( box.hasAttribute( 'data-magneroseo-separator' ) ? box.getAttribute( 'data-magneroseo-separator' ) : fieldValue( config.preview ? config.preview.separator : '' ) ) || '|';
		const values     = liveValues( box, data.values );
		const titles     = [ fieldValue( box.getAttribute( 'data-magneroseo-title-input' ) ) ].concat( fallbackTemplates( box, 'data-magneroseo-title-fallbacks', 'data-magneroseo-title-fallback' ) );
		const texts      = [ fieldValue( box.getAttribute( 'data-magneroseo-description-input' ) ) ].concat( fallbackTemplates( box, 'data-magneroseo-description-fallbacks', 'data-magneroseo-description-fallback' ) );
		const shownTitle = firstRendered( titles, values, separator ) || values.title || values.site_title || '';
		const shownDesc  = firstRendered( texts, values, separator );

		box.setAttribute( 'data-magneroseo-shown-title', shownTitle );
		box.setAttribute( 'data-magneroseo-shown-description', shownDesc );
		writePreview( box, 'title', shownTitle, text.previewEmpty );
		writePreview( box, 'description', shownDesc, text.previewEmpty );
		writePreview( box, 'url', data.url, '' );
		writePreview( box, 'title-length', format( text.length, [ shownTitle.length ] ), '' );
		writePreview( box, 'description-length', '' === shownDesc ? '' : format( text.length, [ shownDesc.length ] ), '' );
	}

	function writePreview( box, part, value, empty ) {
		const target = box.querySelector( '[data-magneroseo-preview-' + part + ']' );

		if ( target ) {
			target.textContent = '' === value ? empty : value;
			target.classList.toggle( 'is-empty', '' === value );
		}
	}

	const previews = Array.from( queryAll( '[data-magneroseo-preview]' ) );
	const socials  = Array.from( queryAll( '[data-magneroseo-social]' ) );

	// The card of a shared page: the Open Graph fields of the form, and where one is empty the search title and description, as the plugin does. A picture is
	// requested only when it is in the uploads of this site.
	function paintSocial( card ) {
		const image    = card.querySelector( '[data-magneroseo-social-image]' );
		const none     = card.querySelector( '[data-magneroseo-social-noimage]' );
		const preview  = previews.length > 0 ? previews[ 0 ] : null;
		const ownTitle = fieldValue( card.getAttribute( 'data-magneroseo-og-title' ) ).trim();
		const ownDesc  = fieldValue( card.getAttribute( 'data-magneroseo-og-description' ) ).trim();
		const ownImage = fieldValue( card.getAttribute( 'data-magneroseo-og-image' ) ).trim();
		const base     = card.getAttribute( 'data-magneroseo-uploads' ) || '';
		const prefix   = '' !== base && '/' !== base.charAt( base.length - 1 ) ? base + '/' : base;
		const usable   = '' !== ownImage && '' !== prefix && 0 === ownImage.indexOf( prefix ) && safeAddress( ownImage );

		writeSocial( card, 'title', '' !== ownTitle ? ownTitle : ( preview ? preview.getAttribute( 'data-magneroseo-shown-title' ) || '' : '' ) );
		writeSocial( card, 'description', '' !== ownDesc ? ownDesc : ( preview ? preview.getAttribute( 'data-magneroseo-shown-description' ) || '' : '' ) );

		if ( image ) {
			image.hidden = ! usable;

			if ( usable && image.getAttribute( 'src' ) !== ownImage ) {
				image.src = ownImage;
			}
		}

		if ( none ) {
			none.hidden = usable;
		}
	}

	function writeSocial( card, part, value ) {
		const target = card.querySelector( '[data-magneroseo-social-' + part + ']' );

		if ( target ) {
			target.textContent = value;
		}
	}

	function repaintPreviews() {
		previews.forEach( paintPreview );
		socials.forEach( paintSocial );
	}

	// A counter shows how many characters a field holds.
	function paintCounter( counter ) {
		const field = elementById( counter.getAttribute( 'data-magneroseo-counter' ) );

		if ( field ) {
			counter.textContent = format( text.length, [ field.value.length ] );
		}
	}

	const counters = Array.from( queryAll( '[data-magneroseo-counter]' ) );

	function repaintCounters() {
		counters.forEach( paintCounter );
	}

	// The title of the post or the name of the term is outside the box, in the editor: its typing moves the preview too.
	function bindSource( box ) {
		const source = elementById( box.getAttribute( 'data-magneroseo-title-source' ) );

		if ( source ) {
			source.addEventListener( 'input', repaintPreviews );
		}
	}

	if ( previews.length > 0 || socials.length > 0 || counters.length > 0 ) {
		listen( 'input', repaintPreviews );
		listen( 'change', repaintPreviews );
		listen( 'input', repaintCounters );
		previews.forEach( bindSource );
		repaintPreviews();
		repaintCounters();
	}

	// ---------------------------------------------------------------- the media library for a field that holds an image

	function mediaFrame() {
		return window.wp.media( { title: text.mediaTitle, button: { text: text.mediaUse }, library: { type: 'image' }, multiple: false } );
	}

	function paintMedia( box, item ) {
		const thumb = box.querySelector( '[data-magneroseo-media-thumb]' );
		const label = box.querySelector( '[data-magneroseo-media-label]' );
		const pick  = box.querySelector( '[data-magneroseo-media-pick]' );
		const clear = box.querySelector( '[data-magneroseo-media-clear]' );
		const sizes = item && item.sizes ? item.sizes : {};
		const small = sizes.thumbnail ? sizes.thumbnail.url : ( item ? item.url : '' );

		if ( thumb ) {
			thumb.hidden = ! item;

			if ( item ) {
				thumb.src = small;
				thumb.alt = '';
			}
		}

		if ( label ) {
			label.textContent = item ? format( text.mediaChosen, [ item.id ] ) : text.mediaNone;
		}

		if ( pick ) {
			pick.textContent = item ? text.mediaChange : text.mediaChoose;
		}

		if ( clear ) {
			clear.hidden = ! item;
		}
	}

	function onMediaSelect( box, input, kind, frame ) {
		return function () {
			const chosen = frame.state().get( 'selection' ).first();

			if ( ! chosen ) {
				return;
			}

			const item = chosen.toJSON();

			input.value = 'url' === kind ? item.url : String( item.id );
			paintMedia( box, item );
			dispatch( input, 'input' );
			dispatch( input, 'change' );
		};
	}

	function onMediaPick( box, input, kind ) {
		return function () {
			const frame = mediaFrame();

			frame.on( 'select', onMediaSelect( box, input, kind, frame ) );
			frame.open();
		};
	}

	function onMediaClear( box, input ) {
		return function () {
			input.value = '';
			paintMedia( box, null );
			dispatch( input, 'input' );
			dispatch( input, 'change' );
			box.querySelector( '[data-magneroseo-media-pick]' ).focus();
		};
	}

	function bindMedia( box ) {
		const input = elementById( box.getAttribute( 'data-magneroseo-media' ) );
		const kind  = box.getAttribute( 'data-magneroseo-media-kind' ) || 'id';
		const pick  = box.querySelector( '[data-magneroseo-media-pick]' );
		const clear = box.querySelector( '[data-magneroseo-media-clear]' );

		if ( ! input || ! pick || ! window.wp || ! window.wp.media ) {
			return;
		}

		pick.addEventListener( 'click', onMediaPick( box, input, kind ) );

		if ( clear ) {
			clear.addEventListener( 'click', onMediaClear( box, input ) );
		}

		box.querySelectorAll( '[data-magneroseo-media-ui]' ).forEach( revealMedia );
		box.classList.add( 'is-ready' );

		if ( clear ) {
			clear.hidden = '' === input.value.trim() || '0' === input.value.trim();
		}
	}

	function revealMedia( element ) {
		element.hidden = false;
	}

	queryAll( '[data-magneroseo-media]' ).forEach( bindMedia );

	// ---------------------------------------------------------------- fields that the browser refuses, and the summary of a form

	const refused = {
		form: null,
		fields: [],
		timer: 0
	};

	function fieldLabel( field ) {
		if ( field.labels && field.labels.length > 0 ) {
			return field.labels[ 0 ].textContent.trim();
		}

		return field.getAttribute( 'aria-label' ) || '';
	}

	function errorNoteOf( field ) {
		return elementById( field.getAttribute( 'data-magneroseo-error' ) );
	}

	function clearFieldError( field ) {
		const note = errorNoteOf( field );

		field.removeAttribute( 'aria-invalid' );
		field.removeAttribute( 'data-magneroseo-error' );

		if ( note && note.parentNode ) {
			const described = ( field.getAttribute( 'aria-describedby' ) || '' ).split( ' ' ).filter( ( id ) => id !== note.id ).join( ' ' );

			if ( '' === described ) {
				field.removeAttribute( 'aria-describedby' );
			} else {
				field.setAttribute( 'aria-describedby', described );
			}

			note.parentNode.removeChild( note );
		}
	}

	function writeFieldError( field, message ) {
		const label = fieldLabel( field );
		const note  = errorNoteOf( field ) || make( 'p', 'magneroseo-field-error' );
		const after = field.closest( 'label' ) || field;
		const words = '' !== message ? message : ( '' !== label ? format( text.fieldInvalid, [ label ] ) : text.fieldInvalidAt );

		note.textContent = words;

		if ( ! note.id ) {
			note.id = uid( 'magneroseo-error-' );
			after.insertAdjacentElement( 'afterend', note );
			field.setAttribute( 'data-magneroseo-error', note.id );
			field.setAttribute( 'aria-describedby', ( ( field.getAttribute( 'aria-describedby' ) || '' ) + ' ' + note.id ).trim() );
		}

		field.setAttribute( 'aria-invalid', 'true' );
	}

	function summaryOf( form ) {
		return form.querySelector( ':scope > .magneroseo-errorsummary' );
	}

	function onSummaryLink( event ) {
		const link   = event.target instanceof Element ? event.target.closest( 'a[data-magneroseo-field]' ) : null;
		const target = link ? elementById( link.getAttribute( 'data-magneroseo-field' ) ) : null;

		if ( target ) {
			event.preventDefault();
			revealPanel( target );
			target.focus();
		}
	}

	function listRefused( fields ) {
		const list = make( 'ul', '' );

		for ( const field of fields ) {
			const item = make( 'li', '' );
			const link = make( 'a', '', ( '' !== fieldLabel( field ) ? fieldLabel( field ) + ': ' : '' ) + field.validationMessage );

			field.id  = field.id || uid( 'magneroseo-field-' );
			link.href = '#' + field.id;
			link.setAttribute( 'data-magneroseo-field', field.id );
			item.appendChild( link );
			list.appendChild( item );
		}

		return list;
	}

	function showSummary() {
		const form   = refused.form;
		const fields = refused.fields;

		refused.timer  = 0;
		refused.form   = null;
		refused.fields = [];

		if ( ! form || 0 === fields.length ) {
			return;
		}

		const old = summaryOf( form );
		const box = make( 'div', 'magneroseo-errorsummary' );

		if ( old ) {
			old.parentNode.removeChild( old );
		}

		box.tabIndex = -1;
		box.setAttribute( 'role', 'alert' );
		box.appendChild( make( 'h3', '', text.summaryTitle ) );
		box.appendChild( listRefused( fields ) );
		box.addEventListener( 'click', onSummaryLink );
		form.insertBefore( box, form.firstChild );
		box.focus( { preventScroll: false } );
	}

	function onInvalid( event ) {
		const field = event.target;

		if ( ! ( field instanceof Element ) || ! field.form || ! inRoot( field ) ) {
			return;
		}

		revealPanel( field );
		writeFieldError( field, field.validationMessage );

		// The settings form has its own announcement and its own tabs; every other form of the plugin also gets the summary at its top. The form of the post editor
		// or of a term screen (which holds a box of the plugin, not the other way round) is the editor's own and is left alone.
		if ( field.form === settings || ! inRoot( field.form ) ) {
			return;
		}

		if ( refused.form !== field.form ) {
			refused.form   = field.form;
			refused.fields = [];
		}

		refused.fields.push( field );

		if ( ! refused.timer ) {
			refused.timer = window.setTimeout( showSummary, 0 );
		}
	}

	function onFieldInput( event ) {
		const field = event.target;

		if ( field instanceof Element && field.hasAttribute( 'data-magneroseo-error' ) ) {
			clearFieldError( field );
		}
	}

	listen( 'invalid', onInvalid, true );
	listen( 'input', onFieldInput );
	listen( 'change', onFieldInput );

	// ---------------------------------------------------------------- forms with changes are not left without a warning

	function isDirtyField( element ) {
		const type = ( element.type || '' ).toLowerCase();
		const name = element.name || '';

		if ( ! name || element.disabled || 'submit' === type || 'button' === type || 'reset' === type || 'hidden' === type || 'image' === type ) {
			return false;
		}

		if ( /^(_wpnonce|_wp_http_referer|action)$/.test( name ) || /(^|\[)(confirm|acknowledge|dry_run|reset|accept[a-z_]*)(\]|$)/.test( name ) || /ids\]?(\[\])?$/.test( name ) ) {
			return false;
		}

		return null === element.closest( '.check-column, [data-magneroseo-nodirty]' );
	}

	// What a select would post: the options it shows, or the ones the page printed as chosen (the first one when it printed none).
	function chosenOptions( select, defaults ) {
		const options = Array.from( select.options );
		const chosen  = options.filter( ( option ) => ( defaults ? option.defaultSelected : option.selected ) );

		if ( defaults && 0 === chosen.length && options.length > 0 && ! select.multiple ) {
			chosen.push( options[ 0 ] );
		}

		return chosen;
	}

	function pushOption( pairs, name ) {
		return function ( option ) {
			pairs.push( [ name, option.value ] );
		};
	}

	function dirtyPairs( form, defaults ) {
		const pairs = [];

		for ( const element of Array.from( form.elements ) ) {
			const type = ( element.type || '' ).toLowerCase();

			if ( ! isDirtyField( element ) ) {
				continue;
			}

			if ( 'SELECT' === element.tagName ) {
				chosenOptions( element, defaults ).forEach( pushOption( pairs, element.name ) );
			} else if ( 'checkbox' === type || 'radio' === type ) {
				if ( defaults ? element.defaultChecked : element.checked ) {
					pairs.push( [ element.name, element.value ] );
				}
			} else if ( 'file' === type ) {
				pairs.push( [ element.name, element.files && element.files.length > 0 ? 'chosen' : '' ] );
			} else {
				pairs.push( [ element.name, defaults ? element.defaultValue : element.value ] );
			}
		}

		return JSON.stringify( pairs );
	}

	function formIsDirty( entry ) {
		return dirtyPairs( entry.form, false ) !== dirtyPairs( entry.form, true );
	}

	function paintDirty( entry ) {
		return function () {
			const dirty = formIsDirty( entry );

			entry.note.hidden      = ! dirty;
			entry.note.textContent = dirty ? text.unsaved : '';
			entry.dirty            = dirty;
		};
	}

	function isSubmit( element ) {
		return 'submit' === ( element.type || '' ).toLowerCase() && 'FIELDSET' !== element.tagName;
	}

	function inLayer( element ) {
		return null !== element.closest( '[data-magneroseo-layer]' );
	}

	// The place of the note is the block that holds the first button that saves the form, whether the button is inside the form or belongs to it by its form attribute. A button that is on the page itself comes
	// before one that is inside a dialog or a drawer (a list that has its own Apply and a rule that is edited in a layer): the note of the list then stands with the list, and a form whose only button is
	// in a layer keeps its note in that layer, as before.
	function submitSpot( form ) {
		const submits = Array.from( form.elements ).filter( isSubmit );
		const submit  = submits.find( ( element ) => ! inLayer( element ) ) || submits[ 0 ];

		return submit ? ( submit.closest( 'p, .submit, div' ) || submit.parentElement ) : null;
	}

	function onOwned( form, read ) {
		return function ( event ) {
			if ( event.target instanceof Element && event.target.form === form ) {
				read();
			}
		};
	}

	function trackable( form ) {
		return 'post' === ( form.getAttribute( 'method' ) || 'get' ).toLowerCase() && form !== settings && ! form.hasAttribute( 'data-magneroseo-nodirty' ) && Array.from( form.elements ).some( isDirtyField );
	}

	function bindDirty( form ) {
		const spot = submitSpot( form );
		const note = make( 'p', 'magneroseo-save-status magneroseo-dirty-note' );
		const unit = { form: form, note: note, dirty: false };
		const read = paintDirty( unit );

		if ( ! trackable( form ) || ! spot ) {
			return;
		}

		note.hidden = true;
		note.setAttribute( 'role', 'status' );
		spot.parentNode.insertBefore( note, spot );
		listen( 'input', onOwned( form, read ) );
		listen( 'change', onOwned( form, read ) );
		form.addEventListener( 'reset', onFormReset( read ) );
		form.addEventListener( 'submit', onFormSubmit );
		dirties.push( unit );
	}

	function onFormReset( read ) {
		return function () {
			window.setTimeout( read, 0 );
		};
	}

	function onFormSubmit( event ) {
		if ( ! event.defaultPrevented ) {
			state.submitting = true;
		}
	}

	function anyDirty() {
		return dirties.some( ( entry ) => entry.dirty && formIsDirty( entry ) );
	}

	function onBeforeUnload( event ) {
		if ( state.submitting || ! anyDirty() ) {
			return;
		}

		event.preventDefault();
		event.returnValue = '';
	}

	queryAll( 'form' ).forEach( bindDirty );
	window.addEventListener( 'beforeunload', onBeforeUnload );

	// ---------------------------------------------------------------- the builder of a shortcode (the HTML sitemap)

	// The same patterns the HTML sitemap service accepts (Domain\Sitemap\HtmlCursor): a whole number, and a name that starts with a lower case letter.
	const instancePattern = /^[a-z][a-z0-9_-]{0,31}$/;
	const numberPattern   = /^[1-9][0-9]{0,2}$/;

	function attributeValid( field, value ) {
		const name = field.getAttribute( 'data-magneroseo-shortcode-attr' );

		if ( 'per_page' === name ) {
			return numberPattern.test( value ) && Number( value ) <= Number( field.max );
		}

		return 'instance' === name ? instancePattern.test( value ) : true;
	}

	function flagField( field, wrong ) {
		if ( wrong ) {
			field.setAttribute( 'aria-invalid', 'true' );
		} else {
			field.removeAttribute( 'aria-invalid' );
		}
	}

	function paintShortcode( box ) {
		const output = box.querySelector( 'pre code' );
		const copy   = box.querySelector( '[data-magneroseo-copy]' );
		const parts  = [ box.getAttribute( 'data-magneroseo-shortcode' ) ];
		let wrong    = false;

		for ( const field of box.querySelectorAll( '[data-magneroseo-shortcode-attr]' ) ) {
			const value = field.value.trim();
			const valid = attributeValid( field, value );

			flagField( field, ! valid );
			wrong = wrong || ! valid;

			if ( valid && value !== field.getAttribute( 'data-default' ) ) {
				parts.push( field.getAttribute( 'data-magneroseo-shortcode-attr' ) + '="' + value + '"' );
			}
		}

		if ( output ) {
			output.textContent = wrong ? text.shortcodeBad : '[' + parts.join( ' ' ) + ']';
		}

		if ( copy ) {
			copy.disabled = wrong;
		}
	}

	function onShortcodeInput( box ) {
		return function () {
			paintShortcode( box );
		};
	}

	function bindShortcode( box ) {
		box.addEventListener( 'input', onShortcodeInput( box ) );
		box.addEventListener( 'change', onShortcodeInput( box ) );
		paintShortcode( box );
	}

	queryAll( '[data-magneroseo-shortcode]' ).forEach( bindShortcode );

	// ---------------------------------------------------------------- the conditions of a template: the kind decides which fields show, rows are added and taken away

	// Every row is printed (the ones that are not needed are hidden and posted empty, which the service ignores), so what this does is only to show and hide.
	function conditionRows( box ) {
		return Array.from( box.querySelectorAll( '[data-magneroseo-condition]' ) );
	}

	function paintCondition( box, row ) {
		const kind    = row.querySelector( '[data-magneroseo-condition-kind]' ).value;
		const subject = row.querySelector( '[data-magneroseo-condition-subject]' );
		const number  = row.querySelector( '[data-magneroseo-condition-id]' );
		const isType  = kind === box.getAttribute( 'data-magneroseo-kind-type' );
		const isTerm  = kind === box.getAttribute( 'data-magneroseo-kind-term' );
		const isPost  = kind === box.getAttribute( 'data-magneroseo-kind-post' );

		subject.hidden = ! ( isType || isTerm );
		number.hidden  = ! ( isTerm || isPost );
		subject.setAttribute( 'list', isTerm ? 'magneroseo-tpl-taxonomies' : 'magneroseo-tpl-post-types' );
		subject.setAttribute( 'aria-label', isTerm ? text.condTaxonomy : text.condPostType );
		number.setAttribute( 'aria-label', isTerm ? text.condTermId : text.condPostId );
	}

	function paintAdd( box, add ) {
		add.hidden = ! conditionRows( box ).some( ( row ) => row.hidden );
	}

	function onConditionChange( box ) {
		return function ( event ) {
			const row = event.target instanceof Element ? event.target.closest( '[data-magneroseo-condition]' ) : null;

			if ( row && event.target.matches( '[data-magneroseo-condition-kind]' ) ) {
				paintCondition( box, row );
			}
		};
	}

	function onConditionAdd( box, add ) {
		return function () {
			const spare = conditionRows( box ).find( ( row ) => row.hidden );

			if ( spare ) {
				spare.hidden = false;
				spare.querySelector( '[data-magneroseo-condition-kind]' ).focus();
			}

			paintAdd( box, add );
		};
	}

	function emptyField( field ) {
		field.value = '';
		dispatch( field, 'input' );
	}

	function onConditionRemove( box, add ) {
		return function ( event ) {
			const button = event.target instanceof Element ? event.target.closest( '[data-magneroseo-condition-remove]' ) : null;
			const row    = button ? button.closest( '[data-magneroseo-condition]' ) : null;

			if ( ! row ) {
				return;
			}

			row.querySelectorAll( 'input, select' ).forEach( emptyField );
			paintCondition( box, row );
			row.hidden = true;
			paintAdd( box, add );
			add.focus();
		};
	}

	function bindConditions( box ) {
		const add = box.parentElement ? box.parentElement.querySelector( '[data-magneroseo-condition-add]' ) : null;

		if ( ! add ) {
			return;
		}

		conditionRows( box ).forEach( ( row ) => paintCondition( box, row ) );
		box.querySelectorAll( '[data-magneroseo-condition-remove]' ).forEach( revealRemove );
		box.addEventListener( 'change', onConditionChange( box ) );
		box.addEventListener( 'click', onConditionRemove( box, add ) );
		add.addEventListener( 'click', onConditionAdd( box, add ) );
		paintAdd( box, add );
	}

	function revealRemove( button ) {
		button.hidden = false;
	}

	queryAll( '[data-magneroseo-conditions]' ).forEach( bindConditions );

	// ---------------------------------------------------------------- opening hours: a state and intervals for each day, a list of dated exceptions

	// The very text fields of the form stay the writers: this builds controls over them and writes what they mean back into them, in the grammar the service reads
	// (Domain\Local\Hours): closed, 24h, or up to four intervals "HH:MM-HH:MM" separated by commas; an exception is a line "date | state | note". Text that cannot be
	// read this way is left as it is, visible, and only a chosen state replaces it. The controls have no name, so nothing but the text fields is posted.
	const hoursMax        = 4;
	const intervalPattern = /^\s*((?:[01][0-9]|2[0-3]):[0-5][0-9])\s*[-–]\s*((?:[01][0-9]|2[0-3]):[0-5][0-9])\s*$/;
	const datePattern     = /^\d{4}-\d{2}-\d{2}$/;
	const dayMinutes      = 1440;
	const weekNames       = [ 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday' ];
	const weekdayOf       = [ 'sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday' ];

	// The day fields and the list of exceptions that were built, so that a change of one is judged against the others (a night that runs into the next day).
	const hoursWeek = {
		units: {},
		exceptions: null
	};

	// The time rules of Domain\Local\HoursTimeline, in the same words: an interval belongs to the day it opens; a closing time EARLIER than the opening time closes the
	// next day (18:00-03:00), an EQUAL one says nothing and is refused; what is refused is hours that overlap in time: two intervals of one day, and the tail of a day
	// running past the first opening of the next one (a week is a circle), also for a dated exception against the dates next to it. "closed" and a day that is
	// not stated overlap nothing, and "closed" does not cancel the tail of the night before.
	function toMinutes( time ) {
		return ( Number( time.slice( 0, 2 ) ) * 60 ) + Number( time.slice( 3, 5 ) );
	}

	function openOf( pair ) {
		return toMinutes( pair[ 0 ] );
	}

	function isOvernight( pair ) {
		return toMinutes( pair[ 1 ] ) < openOf( pair );
	}

	// The minute an interval ends, counted from midnight of the day it opens: the next day's closing time is more than a day.
	function endOf( pair ) {
		return toMinutes( pair[ 1 ] ) + ( isOvernight( pair ) ? dayMinutes : 0 );
	}

	function tailOf( tail, pair ) {
		return Math.max( tail, endOf( pair ) - dayMinutes );
	}

	function firstOpening( pairs ) {
		return pairs.length > 0 ? Math.min( ...pairs.map( openOf ) ) : null;
	}

	function runsInto( pairs, next ) {
		const first = firstOpening( next );

		return null !== first && pairs.reduce( tailOf, 0 ) > first;
	}

	function byOpening( left, right ) {
		return Number( left[ 0 ] > right[ 0 ] ) - Number( left[ 0 ] < right[ 0 ] );
	}

	function isComplete( pair ) {
		return '' !== pair[ 0 ] && '' !== pair[ 1 ];
	}

	function parseInterval( part ) {
		const found = intervalPattern.exec( part );

		return found ? [ found[ 1 ], found[ 2 ] ] : null;
	}

	function isNothing( value ) {
		return null === value;
	}

	function readDay( value ) {
		const trimmed = value.trim();

		if ( '' === trimmed ) {
			return { state: 'none', intervals: [] };
		}

		if ( /^closed$/i.test( trimmed ) ) {
			return { state: 'closed', intervals: [] };
		}

		if ( /^24h$/i.test( trimmed ) ) {
			return { state: 'all', intervals: [] };
		}

		const parts = trimmed.split( ',' ).map( parseInterval );

		return parts.length > hoursMax || parts.some( isNothing ) ? null : { state : 'hours', intervals : parts };
	}

	function makeOption( value, label ) {
		const option = make( 'option', '', label );

		option.value = value;

		return option;
	}

	function makeTime( label, value ) {
		const field = make( 'input', '' );

		field.type  = 'time';
		field.value = value;
		field.setAttribute( 'aria-label', label );

		return field;
	}

	function intervalPair( row ) {
		const times = row.querySelectorAll( 'input[type="time"]' );

		return [ times[ 0 ].value, times[ 1 ].value ];
	}

	function closesInput( row ) {
		return row.querySelectorAll( 'input[type="time"]' )[ 1 ];
	}

	// Named apart from entryOf( layer ) above: two function declarations of one name in this scope would make every layer ask a row for its times.
	function intervalEntryOf( row ) {
		return { row: row, pair: intervalPair( row ) };
	}

	function isCompleteEntry( entry ) {
		return isComplete( entry.pair );
	}

	function isOvernightEntry( entry ) {
		return isOvernight( entry.pair );
	}

	function byEntryOpening( left, right ) {
		return byOpening( left.pair, right.pair );
	}

	function laterEnd( left, right ) {
		return endOf( right.pair ) > endOf( left.pair ) ? right : left;
	}

	function joinPair( pair ) {
		return pair[ 0 ] + '-' + pair[ 1 ];
	}

	function isNotBlankPair( pair ) {
		return '' !== pair[ 0 ] || '' !== pair[ 1 ];
	}

	// What the rows of one day say as text, in the grammar of the service (which puts the intervals in order itself); a row that is still empty says nothing.
	function textOfRows( rows ) {
		return rows.map( intervalPair ).filter( isNotBlankPair ).map( joinPair ).join( ', ' );
	}

	function clearJudgement( row ) {
		closesInput( row ).setCustomValidity( '' );
	}

	function showNextDay( entry ) {
		const hint = entry.row.querySelector( '[data-magneroseo-hours-next]' );

		if ( hint ) {
			hint.hidden = ! ( isComplete( entry.pair ) && isOvernight( entry.pair ) );
		}
	}

	// What is wrong inside one day: the closing input carries the message, so the browser refuses the form. An interval that closes before it opens closes the next
	// day and is fine (its row says so); an equal closing time, and intervals that overlap in time, are not. The order of the rows does not matter.
	function judgeRows( rows ) {
		const entries = rows.map( intervalEntryOf );
		let before    = 0;

		rows.forEach( clearJudgement );
		entries.forEach( showNextDay );

		for ( const entry of entries.filter( isCompleteEntry ).sort( byEntryOpening ) ) {
			if ( entry.pair[ 0 ] === entry.pair[ 1 ] ) {
				closesInput( entry.row ).setCustomValidity( text.hoursOrder );
			} else if ( openOf( entry.pair ) < before ) {
				closesInput( entry.row ).setCustomValidity( text.hoursOverlap );
			}

			before = Math.max( before, endOf( entry.pair ) );
		}
	}

	// The row of a day whose interval runs furthest into the next day: where a night that overlaps the next day's opening is marked.
	function tailRow( unit ) {
		const entries = Array.from( unit.list.children ).map( intervalEntryOf ).filter( isCompleteEntry ).filter( isOvernightEntry );

		return entries.length > 0 ? entries.reduce( laterEnd ).row : null;
	}

	function flagSpill( row, message ) {
		const closes = row ? closesInput( row ) : null;

		if ( closes && ! closes.validity.customError ) {
			closes.setCustomValidity( message );
		}
	}

	// What a day says now, as intervals: the text of its field read as the service reads it. A day that is not stated, or whose text cannot be read here, is left out:
	// the service judges what is not read.
	function pairsOfRead( read ) {
		if ( 'all' === read.state ) {
			return [ [ '00:00', '23:59' ] ];
		}

		return 'hours' === read.state ? read.intervals : [];
	}

	function statedWeek() {
		const week = {};

		for ( const name of weekNames ) {
			const unit = hoursWeek.units[ name ];
			const read = unit ? readDay( unit.input.value ) : null;

			if ( read && 'none' !== read.state ) {
				week[ name ] = pairsOfRead( read );
			}
		}

		return week;
	}

	function collectWeekConflict( week, found ) {
		return function ( name, index ) {
			const next = weekNames[ ( index + 1 ) % 7 ];

			if ( week[ name ] && week[ next ] && runsInto( week[ name ], week[ next ] ) ) {
				found.push( name );
			}
		};
	}

	function flagWeekSpill( name ) {
		const unit = hoursWeek.units[ name ];

		flagSpill( unit ? tailRow( unit ) : null, text.hoursSpill );
	}

	function dateParts( date ) {
		return date.split( '-' ).map( Number );
	}

	function shiftDate( date, days ) {
		const parts = dateParts( date );

		return new Date( Date.UTC( parts[ 0 ], parts[ 1 ] - 1, parts[ 2 ] + days ) ).toISOString().slice( 0, 10 );
	}

	// What opens on a date: the exception of the date when there is one, else the regular hours of its weekday, else nothing.
	function effectiveOn( date, week, byDate ) {
		const parts = dateParts( date );
		const name  = weekdayOf[ new Date( Date.UTC( parts[ 0 ], parts[ 1 ] - 1, parts[ 2 ] ) ).getUTCDay() ];

		if ( Object.prototype.hasOwnProperty.call( byDate, date ) ) {
			return byDate[ date ];
		}

		return week[ name ] || [];
	}

	function exceptionIntervals( row ) {
		const fields = row.querySelectorAll( 'input, select' );
		const kind   = fields[ 1 ].value;

		if ( 'closed' === kind ) {
			return [];
		}

		if ( 'all' === kind ) {
			return [ [ '00:00', '23:59' ] ];
		}

		const read = readDay( fields[ 2 ].value );

		return read && 'hours' === read.state ? read.intervals : null;
	}

	function exceptionDate( row ) {
		return row.querySelector( 'input[type="date"]' );
	}

	// An exception row that has a note or hours but no date cannot be written; any other message of an earlier judgement is taken off.
	function judgeExceptionRow( row ) {
		const fields = row.querySelectorAll( 'input, select' );
		const hours  = 'hours' === fields[ 1 ].value && '' !== fields[ 2 ].value.trim();
		const filled = '' !== fields[ 3 ].value.trim() || hours;

		exceptionDate( row ).setCustomValidity( '' === fields[ 0 ].value && filled ? text.excNeedDate : '' );
	}

	function addNeighbours( pairs, date ) {
		pairs[ shiftDate( date, -1 ) + '|' + date ] = [ shiftDate( date, -1 ), date ];
		pairs[ date + '|' + shiftDate( date, 1 ) ]  = [ date, shiftDate( date, 1 ) ];
	}

	function conflictOf( week, byDate ) {
		return function ( pair ) {
			return runsInto( effectiveOn( pair[ 0 ], week, byDate ), effectiveOn( pair[ 1 ], week, byDate ) );
		};
	}

	function flagDates( rows ) {
		return function ( pair ) {
			for ( const date of pair ) {
				if ( rows[ date ] ) {
					flagDate( rows[ date ] );
				}
			}
		};
	}

	function flagDate( row ) {
		const date = exceptionDate( row );

		if ( ! date.validity.customError ) {
			date.setCustomValidity( text.excSpill );
		}
	}

	// A dated exception against the dates next to it, the same rule as the week: the tail of one date running past the first opening of the next. The row of each
	// date that is in the list carries the message.
	function judgeExceptions() {
		const box = hoursWeek.exceptions;

		if ( ! box ) {
			return;
		}

		const rows   = Array.from( box.list.children );
		const week   = statedWeek();
		const byDate = {};
		const byRow  = {};
		const pairs  = {};

		rows.forEach( judgeExceptionRow );

		for ( const row of rows ) {
			const date      = exceptionDate( row ).value;
			const intervals = exceptionIntervals( row );

			if ( '' !== date && null !== intervals ) {
				byDate[ date ] = intervals;
				byRow[ date ]  = row;
			}
		}

		Object.keys( byDate ).forEach( ( date ) => addNeighbours( pairs, date ) );
		Object.values( pairs ).filter( conflictOf( week, byDate ) ).forEach( flagDates( byRow ) );
	}

	// Everything the hours say is judged together, whichever field changed: the days one by one, the night of a day against the next day, and the exceptions.
	function judgeHours() {
		const found = [];

		for ( const name of weekNames ) {
			const unit = hoursWeek.units[ name ];

			if ( unit ) {
				judgeRows( Array.from( unit.list.children ) );
			}
		}

		weekNames.forEach( collectWeekConflict( statedWeek(), found ) );
		found.forEach( flagWeekSpill );
		judgeExceptions();
	}

	function requireTime( on ) {
		return function ( field ) {
			field.required = on;
		};
	}

	// A time field is required only while its day is set to hours: an empty field of a hidden list must never stop the form.
	function applyRequired( unit ) {
		unit.list.querySelectorAll( 'input[type="time"]' ).forEach( requireTime( 'hours' === unit.select.value ) );
	}

	function composeDay( unit ) {
		const state = unit.select.value;
		let result  = unit.input.value;

		if ( 'keep' === state ) {
			return;
		}

		if ( 'none' === state ) {
			result = '';
		} else if ( 'closed' === state ) {
			result = 'closed';
		} else if ( 'all' === state ) {
			result = '24h';
		} else {
			result = textOfRows( Array.from( unit.list.children ) );
		}

		unit.list.hidden = 'hours' !== state;
		unit.add.hidden  = 'hours' !== state || unit.list.children.length >= hoursMax;
		unit.input.value = result;
		applyRequired( unit );
		dispatch( unit.input, 'input' );
		judgeHours();
	}

	function onDayChange( unit ) {
		return function () {
			composeDay( unit );
		};
	}

	function addIntervalRow( unit, opens, closes ) {
		const row    = make( 'div', 'magneroseo-hours-interval' );
		const remove = makeButton( 'button button-small', text.hoursRemove );
		const next   = make( 'span', 'magneroseo-muted', text.hoursNext );

		next.hidden = true;
		next.setAttribute( 'data-magneroseo-hours-next', '' );
		row.appendChild( makeTime( text.hoursOpens, opens ) );
		row.appendChild( make( 'span', 'magneroseo-muted', '–' ) );
		row.appendChild( makeTime( text.hoursCloses, closes ) );
		row.appendChild( next );
		row.appendChild( remove );
		remove.addEventListener( 'click', onIntervalRemove( unit, row ) );
		unit.list.appendChild( row );
	}

	function onIntervalRemove( unit, row ) {
		return function () {
			unit.list.removeChild( row );

			if ( 0 === unit.list.children.length ) {
				addIntervalRow( unit, '', '' );
			}

			composeDay( unit );
			unit.select.focus();
		};
	}

	function onIntervalAdd( unit ) {
		return function () {
			addIntervalRow( unit, '', '' );
			composeDay( unit );
			unit.list.lastElementChild.querySelector( 'input' ).focus();
		};
	}

	function buildDay( input ) {
		const cell   = input.parentElement;
		const wrap   = make( 'div', 'magneroseo-hours-day' );
		const select = make( 'select', '' );
		const list   = make( 'div', 'magneroseo-hours-intervals' );
		const add    = makeButton( 'button button-small', text.hoursAdd );
		const read   = readDay( input.value );
		const label  = input.labels && input.labels.length > 0 ? input.labels[ 0 ].textContent.trim() : '';
		const unit   = { input: input, select: select, list: list, add: add };

		select.setAttribute( 'aria-label', label + ' – ' + text.hoursState );

		if ( null === read ) {
			select.appendChild( makeOption( 'keep', text.hoursKeep ) );
		}

		select.appendChild( makeOption( 'none', text.hoursNone ) );
		select.appendChild( makeOption( 'closed', text.hoursClosed ) );
		select.appendChild( makeOption( 'all', text.hoursAll ) );
		select.appendChild( makeOption( 'hours', text.hoursSet ) );
		select.value = null === read ? 'keep' : read.state;

		if ( null !== read && 'hours' === read.state ) {
			read.intervals.forEach( ( pair ) => addIntervalRow( unit, pair[ 0 ], pair[ 1 ] ) );
		} else {
			addIntervalRow( unit, '', '' );
		}

		wrap.appendChild( select );
		wrap.appendChild( list );
		wrap.appendChild( add );
		cell.insertBefore( wrap, input );
		select.addEventListener( 'change', onDayChange( unit ) );
		list.addEventListener( 'input', onDayChange( unit ) );
		add.addEventListener( 'click', onIntervalAdd( unit ) );

		if ( null === read ) {
			cell.insertBefore( make( 'p', 'magneroseo-field-hint', text.hoursUnread ), input );
		} else {
			input.hidden = true;
		}

		list.hidden = 'hours' !== select.value;
		add.hidden  = 'hours' !== select.value || list.children.length >= hoursMax;
		applyRequired( unit );
		hoursWeek.units[ input.getAttribute( 'data-magneroseo-hours-day' ) ] = unit;
	}

	queryAll( '[data-magneroseo-hours-day]' ).forEach( buildDay );

	// The exceptions: one row for each dated line, written back as "date | state | note".
	function readException( line ) {
		const parts = line.split( '|' );
		const state = parts.length > 1 ? parts[ 1 ].trim() : '';
		let kind    = 'hours';

		if ( parts.length < 2 || ! datePattern.test( parts[ 0 ].trim() ) || '' === state ) {
			return null;
		}

		if ( /^closed$/i.test( state ) ) {
			kind = 'closed';
		} else if ( /^24h$/i.test( state ) ) {
			kind = 'all';
		}

		return { date: parts[ 0 ].trim(), kind: kind, hours: 'hours' === kind ? state : '', note : parts.slice( 2 ).join( '|' ).trim() };
	}

	function exceptionLine( row ) {
		const fields = row.querySelectorAll( 'input, select' );
		const date   = fields[ 0 ];
		const kind   = fields[ 1 ].value;
		const hours  = fields[ 2 ];
		const note   = fields[ 3 ].value.trim();
		let state    = hours.value.trim();

		hours.hidden   = 'hours' !== kind;
		hours.required = '' !== date.value && 'hours' === kind;

		if ( '' === date.value ) {
			return '';
		}

		if ( 'closed' === kind ) {
			state = 'closed';
		} else if ( 'all' === kind ) {
			state = '24h';
		}

		return date.value + ' | ' + state + ( '' === note ? '' : ' | ' + note );
	}

	function composeExceptions( area, list, add, limit ) {
		return function () {
			const lines = Array.from( list.children ).map( exceptionLine ).filter( isLine );

			area.value = lines.join( '\n' );
			add.hidden = list.children.length >= limit;
			dispatch( area, 'input' );
			judgeHours();
		};
	}

	function isLine( line ) {
		return '' !== line;
	}

	function addExceptionRow( list, read, onChange ) {
		const row    = make( 'div', 'magneroseo-exception' );
		const date   = make( 'input', '' );
		const kind   = make( 'select', '' );
		const hours  = make( 'input', '' );
		const note   = make( 'input', '' );
		const remove = makeButton( 'button button-small', text.excRemove );

		date.type  = 'date';
		date.min   = '2000-01-01';
		date.max   = '2100-12-31';
		date.value = read ? read.date : '';
		date.setAttribute( 'aria-label', text.excDate );
		kind.setAttribute( 'aria-label', text.excState );
		kind.appendChild( makeOption( 'closed', text.hoursClosed ) );
		kind.appendChild( makeOption( 'all', text.hoursAll ) );
		kind.appendChild( makeOption( 'hours', text.excTimes ) );
		kind.value        = read ? read.kind : 'closed';
		hours.type        = 'text';
		hours.value       = read ? read.hours : '';
		hours.placeholder = '09:00-13:00';
		hours.setAttribute( 'aria-label', text.excTimes );
		note.type      = 'text';
		note.maxLength = 100;
		note.value     = read ? read.note : '';
		note.setAttribute( 'aria-label', text.excNote );
		note.placeholder = text.excNote;
		remove.addEventListener( 'click', onExceptionRemove( list, row, onChange ) );

		for ( const part of [ date, kind, hours, note, remove ] ) {
			row.appendChild( part );
		}

		list.appendChild( row );
		hours.hidden = 'hours' !== kind.value;
	}

	function onExceptionRemove( list, row, onChange ) {
		return function () {
			list.removeChild( row );
			onChange();
		};
	}

	function onExceptionAdd( list, onChange ) {
		return function () {
			addExceptionRow( list, null, onChange );
			onChange();
			list.lastElementChild.querySelector( 'input' ).focus();
		};
	}

	function buildExceptions( area ) {
		const limit = Number( area.getAttribute( 'data-magneroseo-hours-exceptions' ) ) || 40;
		const lines = area.value.split( '\n' ).map( trimLine ).filter( isLine );
		const reads = lines.map( readException );
		const box   = make( 'div', 'magneroseo-exceptions' );
		const list  = make( 'div', 'magneroseo-exception-list' );
		const add   = makeButton( 'button button-small', text.excAdd );
		const stale = reads.some( isNothing );
		const onAll = composeExceptions( area, list, add, limit );

		if ( stale ) {
			area.parentElement.insertBefore( make( 'p', 'magneroseo-field-hint', text.excUnread ), area );

			return;
		}

		for ( const read of reads ) {
			addExceptionRow( list, read, onAll );
		}

		box.appendChild( list );
		box.appendChild( add );
		area.parentElement.insertBefore( box, area );
		list.addEventListener( 'input', onAll );
		list.addEventListener( 'change', onAll );
		add.addEventListener( 'click', onExceptionAdd( list, onAll ) );
		add.hidden           = list.children.length >= limit;
		area.hidden          = true;
		hoursWeek.exceptions = { list: list };
	}

	function trimLine( line ) {
		return line.trim();
	}

	queryAll( '[data-magneroseo-hours-exceptions]' ).forEach( buildExceptions );
	judgeHours();

	// ---------------------------------------------------------------- copy a text

	function onCopyClick( event ) {
		const button = event.target instanceof Element ? event.target.closest( '[data-magneroseo-copy]' ) : null;
		const source = button ? elementById( button.getAttribute( 'data-magneroseo-copy' ) ) : null;

		if ( ! source ) {
			return;
		}

		event.preventDefault();
		navigator.clipboard.writeText( source.textContent ).then( onCopied, onCopyFailed );
	}

	function onCopied() {
		toast( text.copied, 'success' );
	}

	function onCopyFailed() {
		toast( text.copyFailed, 'error' );
	}

	function showCopy( button ) {
		button.hidden = false;
	}

	if ( navigator.clipboard && 'function' === typeof navigator.clipboard.writeText ) {
		queryAll( '[data-magneroseo-copy]' ).forEach( showCopy );
		listen( 'click', onCopyClick );
	}

	// ---------------------------------------------------------------- information bubbles: shown by CSS on hover and focus, hidden with Escape until the pointer and the focus leave

	function dismissTip( tip ) {
		tip.classList.add( 'is-dismissed' );
	}

	function onTipKey( event ) {
		if ( 'Escape' === event.key ) {
			queryAll( '.magneroseo-tip:hover, .magneroseo-tip:focus-within' ).forEach( dismissTip );
		}
	}

	function onTipLeave( event ) {
		const tip = event.target instanceof Element ? event.target.closest( '.magneroseo-tip' ) : null;

		if ( tip && ! ( event.relatedTarget instanceof Node && tip.contains( event.relatedTarget ) ) ) {
			tip.classList.remove( 'is-dismissed' );
		}
	}

	// A bubble that would run past the right edge of the window or of the shell (which clips its content) opens towards the start instead, from the end of its button.
	function onTipEnter( event ) {
		const tip    = event.target instanceof Element ? event.target.closest( '.magneroseo-tip' ) : null;
		const bubble = tip ? tip.querySelector( '.magneroseo-tip-bubble' ) : null;

		if ( ! bubble ) {
			return;
		}

		tip.classList.remove( 'is-end', 'is-up' );

		const shell = tip.closest( '.magneroseo-shell' );
		const edge  = Math.min( document.documentElement.clientWidth, shell ? shell.getBoundingClientRect().right : Infinity ) - 8;
		const box   = bubble.getBoundingClientRect();

		if ( box.width > 0 && box.right > edge ) {
			tip.classList.add( 'is-end' );
		}

		// Near the bottom of the window the bubble opens upwards, when there is room above the button.
		if ( box.height > 0 && box.bottom > document.documentElement.clientHeight - 8 && tip.getBoundingClientRect().top > box.height + 16 ) {
			tip.classList.add( 'is-up' );
		}
	}

	document.addEventListener( 'keydown', onTipKey );
	document.addEventListener( 'mouseout', onTipLeave );
	document.addEventListener( 'focusout', onTipLeave );
	document.addEventListener( 'mouseover', onTipEnter );
	document.addEventListener( 'focusin', onTipEnter );

	// ---------------------------------------------------------------- refresh of a running job

	// There is no route that tells how a job stands, so the box is read the way a person reads it: the page that is open is asked for again (the same address,
	// with the login cookie, no redirect followed) and only the part with the id of the box is taken from the answer. What keeps this bounded: one request at a time,
	// a number of requests and an overall time, slower after each failure, nothing while the tab is hidden or the box is not on screen, nothing that is older than
	// the last request, nothing while somebody is typing in the box, a limit on what is read, and an answer that is made safe before any of it is put in the page.
	const refresh = {
		jobs: [],
		limit: 40,
		span: 900000,
		bytes: 1048576
	};

	const dropped        = 'script, style, link, iframe, object, embed, meta, base, noscript, template';
	const addressedAttrs = [ 'href', 'src', 'action', 'formaction', 'poster', 'srcset', 'xlink:href' ];

	function removeNode( node ) {
		if ( node && node.parentNode ) {
			node.parentNode.removeChild( node );
		}
	}

	function safeAddress( value ) {
		try {
			const url = new URL( value, window.location.href );

			return 'http:' === url.protocol || 'https:' === url.protocol;
		} catch ( error ) {
			return false;
		}
	}

	// Event handlers, inline documents and addresses that are not http, https or relative are taken off every element of an answer.
	function cleanElement( element ) {
		for ( const attribute of Array.from( element.attributes ) ) {
			const name = attribute.name.toLowerCase();

			if ( 0 === name.indexOf( 'on' ) || 'srcdoc' === name || ( addressedAttrs.indexOf( name ) >= 0 && ! safeAddress( attribute.value ) ) ) {
				element.removeAttribute( attribute.name );
			}
		}
	}

	function makeSafe( incoming ) {
		incoming.querySelectorAll( dropped ).forEach( removeNode );
		incoming.querySelectorAll( '*' ).forEach( cleanElement );
	}

	function adopt( node ) {
		return document.importNode( node, true );
	}

	function stopJob( job, message ) {
		job.done = true;
		abortJob( job );

		if ( job.timer ) {
			window.clearTimeout( job.timer );
			job.timer = 0;
		}

		if ( message ) {
			announce( message );
		}
	}

	// A request that is still out is cancelled, and whatever comes back for it is no longer the newest answer.
	function abortJob( job ) {
		job.sequence += 1;

		if ( job.controller ) {
			job.controller.abort();
			job.controller = null;
		}
	}

	function isShown( region ) {
		return null === region.closest( '[hidden]' ) && region.getClientRects().length > 0;
	}

	function schedule( job ) {
		if ( job.done ) {
			return;
		}

		if ( Date.now() > job.deadline ) {
			stopJob( job, text.refreshStopped );

			return;
		}

		if ( document.hidden ) {
			job.waiting = true;

			return;
		}

		job.waiting = false;
		job.timer   = window.setTimeout( runJob( job ), job.delay * ( 1 + job.failures ) );
	}

	// The page and the screen a box was bound on: an answer is asked for, and applied, only while both are still the ones the box belongs to.
	function pageAddress() {
		return window.location.href.split( '#' )[ 0 ];
	}

	function sameContext( job ) {
		return pageAddress() === job.address && ( root.getAttribute( 'data-magneroseo-screen' ) || '' ) === job.screen;
	}

	// Every limit is checked where the request is made, not only where it is scheduled: a timer that fires late asks for nothing.
	function exhausted( job ) {
		return Date.now() > job.deadline || job.runs >= refresh.limit || job.failures >= 3;
	}

	function runJob( job ) {
		return function () {
			job.timer = 0;

			if ( job.done ) {
				return;
			}

			// Another page, another screen or a box that is gone: the job ends, and nothing is requested from an address it was not bound to.
			if ( ! job.region.isConnected || ! sameContext( job ) ) {
				stopJob( job, '' );

				return;
			}

			if ( exhausted( job ) ) {
				stopJob( job, text.refreshStopped );

				return;
			}

			// The timer may fire after the tab was hidden or while the box is not on screen: nothing is requested then, and it is asked again later.
			if ( document.hidden || ! isShown( job.region ) ) {
				job.waiting = document.hidden;
				schedule( job );

				return;
			}

			job.runs      += 1;
			job.sequence  += 1;
			job.controller = 'function' === typeof AbortController ? new AbortController() : null;

			window.fetch( job.address, { credentials: 'same-origin', redirect: 'error', cache: 'no-store', signal: job.controller ? job.controller.signal : undefined } ).then( readAnswer ).then( applyAnswer( job, job.sequence ) ).catch( failJob( job, job.sequence ) );
		};
	}

	function tooBig() {
		throw new Error( 'refresh' );
	}

	function takeChunk( reader, parts, size ) {
		return function ( step ) {
			if ( step.done ) {
				return new Blob( parts ).text();
			}

			if ( size + step.value.length > refresh.bytes ) {
				reader.cancel();
				tooBig();
			}

			parts.push( step.value );

			return reader.read().then( takeChunk( reader, parts, size + step.value.length ) );
		};
	}

	// At most refresh.bytes of an answer are read, chunk by chunk; a longer one is refused as a whole. Where the browser cannot read a body in chunks the answer is
	// refused too: reading it whole could not be bounded.
	function readAnswer( response ) {
		if ( ! response.ok || Number( response.headers.get( 'content-length' ) || 0 ) > refresh.bytes || ! response.body || 'function' !== typeof response.body.getReader ) {
			tooBig();
		}

		const reader = response.body.getReader();

		return reader.read().then( takeChunk( reader, [], 0 ) );
	}

	function isChangedField( field ) {
		const type = ( field.type || '' ).toLowerCase();

		if ( 'SELECT' === field.tagName ) {
			return Array.from( field.options ).some( ( option ) => option.selected !== option.defaultSelected );
		}

		if ( 'checkbox' === type || 'radio' === type ) {
			return field.checked !== field.defaultChecked;
		}

		return 'hidden' !== type && field.value !== field.defaultValue;
	}

	// Somebody is working in the box when a field of it has focus or holds something that was changed: the answer waits for the next time.
	function isBusy( region ) {
		const active = document.activeElement;

		return ( region.contains( active ) && null !== active && active.matches( 'input:not([type="hidden"]), select, textarea' ) ) || Array.from( region.querySelectorAll( 'input, select, textarea' ) ).some( isChangedField );
	}

	function applyAnswer( job, mine ) {
		return function ( html ) {
			// An answer to an earlier request, to a box that was stopped or taken away, or to a page or screen that is no longer the one it was asked on, is dropped; so is
			// one that comes after the tab was hidden or the box left the screen.
			if ( mine !== job.sequence || job.done || ! job.region.isConnected || ! sameContext( job ) || document.hidden || ! isShown( job.region ) ) {
				return;
			}

			const page     = new DOMParser().parseFromString( html, 'text/html' );
			const incoming = page.getElementById( job.region.id );

			if ( ! incoming ) {
				tooBig();
			}

			job.failures   = 0;
			job.controller = null;

			if ( isBusy( job.region ) ) {
				schedule( job );

				return;
			}

			const focused = job.region.contains( document.activeElement ) && document.activeElement !== job.region;

			makeSafe( incoming );
			job.region.replaceChildren( ...Array.from( incoming.childNodes ).map( adopt ) );

			// What had focus is gone with the old nodes: the box takes it, so that a keyboard user is not thrown to the top of the page.
			if ( focused ) {
				job.region.tabIndex = -1;
				job.region.focus( { preventScroll: true } );
			}

			if ( isRunning( job.region ) && job.runs < refresh.limit ) {
				schedule( job );
			} else {
				stopJob( job, isRunning( job.region ) ? text.refreshStopped : text.refreshed );
			}
		};
	}

	// A region says what keeps it alive: a job box is refreshed only while it still offers to cancel a run, which only a running job does.
	const runningSelectors = { job: 'button[name="operation"][value="cancel"]' };

	function isRunning( region ) {
		const kind = region.getAttribute( 'data-magneroseo-refresh-while' ) || '';

		return Object.prototype.hasOwnProperty.call( runningSelectors, kind ) ? null !== region.querySelector( runningSelectors[ kind ] ) : true;
	}

	function failJob( job, mine ) {
		return function () {
			// A request that was cancelled or replaced is not a failure.
			if ( mine !== job.sequence || job.done ) {
				return;
			}

			job.controller = null;
			job.failures  += 1;

			if ( job.failures >= 3 ) {
				stopJob( job, text.refreshFailed );
			} else {
				schedule( job );
			}
		};
	}

	function bindRefresh( region ) {
		const seconds = Math.min( 60, Math.max( 5, Number( region.getAttribute( 'data-magneroseo-refresh' ) ) || 10 ) );
		const job     = { region: region, address: pageAddress(), screen: root.getAttribute( 'data-magneroseo-screen' ) || '', delay: seconds * 1000, failures: 0, runs: 0, sequence: 0, controller: null, deadline: Date.now() + refresh.span, timer: 0, waiting: false, done: false };

		if ( ! region.id || ! isRunning( region ) ) {
			return;
		}

		refresh.jobs.push( job );
		schedule( job );
	}

	// When the tab is hidden the request that is out is cancelled and none is made; when it is shown again the box is asked for after its delay.
	function onVisible() {
		for ( const job of refresh.jobs ) {
			if ( document.hidden ) {
				abortJob( job );
			} else if ( job.waiting && ! job.done ) {
				schedule( job );
			}
		}
	}

	function onLeave() {
		for ( const job of refresh.jobs ) {
			stopJob( job, '' );
		}
	}

	if ( 'function' === typeof window.fetch && 'function' === typeof DOMParser && 'function' === typeof Blob ) {
		queryAll( '[data-magneroseo-refresh]' ).forEach( bindRefresh );
		document.addEventListener( 'visibilitychange', onVisible );
		window.addEventListener( 'pagehide', onLeave );
	}

	// ---------------------------------------------------------------- ready

	function markReady( node ) {
		node.classList.add( 'magneroseo-ui' );
	}

	roots.forEach( markReady );

	// The layer that opens by itself at load (one at most), and the one a later change of the fragment may open.
	openInitialLayer();
	window.addEventListener( 'hashchange', onHashLayerChange );
}() );
