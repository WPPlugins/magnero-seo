/**
 * Magnero SEO admin: the SEO fields of a product, in the drawer of the shop screen.
 *
 * Progressive enhancement of markup that PHP has already printed (CommercePanel): every product drawer holds a section marked
 * data-magneroseo-commerce-editor with a sentence that says where the fields are changed without this script. When the script runs it fills that
 * section with the fields of the stored SEO document of THAT product (title, description, canonical address, the two robots switches and the six
 * social fields) and lets the person change and save them. It reads and writes through the ONE route of the block editor sidebar and nothing
 * else: GET magnero-seo/v1/editor/{id} reads the stored document with its token, POST on the same route sends only the fields that were changed,
 * with that token, and the server writes them in one compare-and-swap of the SEO document. The rights are the route's own (the signed in person's
 * right to edit that very post); this script never decides who may do what, never invents a value, never reads or sends anything about an order, a
 * customer or a download, and has no writer of its own.
 *
 * The rules it keeps:
 *  - A drawer belongs to ONE product. Every request is made for the product of its drawer and every answer is checked against it: an answer that
 *    names another product, a shape this page does not know, or an older request than the last one of the drawer is dropped, and nothing of it is shown.
 *  - What a person typed is only ever an overlay on what was read: the fields that were touched. A read never replaces an edit, a failed or refused
 *    save never removes one, and a field that was not touched is never sent. A drawer with edits is not read again on its own.
 *  - Saving is explicit: the button of the drawer. Nothing is saved by itself, when the drawer closes or when the page is left (the browser is asked
 *    to warn instead). A conflict (somebody else changed the document after it was read) writes nothing and keeps the edits; the one way out of it is
 *    the explicit "discard my edits", which then reads the stored values. There is no automatic retry and no silent rebase on the new token.
 *  - The words are the page's (translated by PHP). A word of the server this script does not know is not shown as it came.
 *
 * It builds every node with textContent and attributes (no markup string, no code evaluation, no inline handler), keeps nothing in the browser and
 * makes only the two calls above through the core request client (wp.apiFetch: the login cookie and the REST nonce of the page).
 *
 * Every function call below fits on one line: callbacks are named functions or small closures made by a function, which is also the shape the
 * PHP_CodeSniffer rules of the repository accept for JavaScript files.
 *
 * @package MagneroSEO
 */

( function () {
	'use strict';

	const apiFetch = window.wp ? window.wp.apiFetch : null;
	const card     = document.querySelector( '[data-magneroseo-commerce-config]' );
	const mounts   = Array.from( document.querySelectorAll( '[data-magneroseo-commerce-editor]' ) );

	function readConfig() {
		try {
			return card ? JSON.parse( card.getAttribute( 'data-magneroseo-commerce-config' ) ) : null;
		} catch ( error ) {
			return null;
		}
	}

	const config = readConfig();

	if ( ! apiFetch || ! config || ! config.text || 'string' !== typeof config.route || 0 === mounts.length ) {
		return;
	}

	const text   = config.text;
	const limits = config.limits || {};
	const views  = [];

	// The fields the drawer edits: all of them are base fields of the one SEO document (the robots directives and the schema choices are not here).
	const FIELDS = [
		{ name: 'title', kind: 'text', group: 'search', hint: 'hintTitle', limit: 'title' },
		{ name: 'description', kind: 'area', group: 'search', hint: 'hintDescription', limit: 'description' },
		{ name: 'canonical', kind: 'url', group: 'search', hint: 'hintCanonical', limit: 'url' },
		{ name: 'noindex', kind: 'switch', group: 'search', yes: 'noindexYes', no: 'noindexNo' },
		{ name: 'nofollow', kind: 'switch', group: 'search', yes: 'nofollowYes', no: 'nofollowNo' },
		{ name: 'og_title', kind: 'text', group: 'social', hint: 'hintSocial', limit: 'og_title' },
		{ name: 'og_description', kind: 'area', group: 'social', hint: 'hintSocial', limit: 'og_description' },
		{ name: 'og_image', kind: 'url', group: 'social', hint: 'hintImage', limit: 'url' },
		{ name: 'twitter_title', kind: 'text', group: 'social', hint: 'hintSocial', limit: 'twitter_title' },
		{ name: 'twitter_description', kind: 'area', group: 'social', hint: 'hintSocial', limit: 'twitter_description' },
		{ name: 'twitter_image', kind: 'url', group: 'social', hint: 'hintImage', limit: 'url' }
	];

	// The outcomes of the SEO fields part of a save, and the sentence of each (anything else is a write that did not complete).
	const OUTCOME_WORDS = {
		invalid: 'invalid',
		forbidden: 'forbiddenSave',
		blocked: 'blockedSave',
		not_found: 'notFoundSave',
		unavailable: 'unavailableSave',
		failed: 'failedSave'
	};

	// The sentences of the codes of the issues the server names for a field; any other code is the generic sentence.
	const ISSUE_WORDS = {
		too_long: 'issueTooLong',
		invalid_url: 'issueUrl',
		unknown_token: 'issueToken',
		invalid_choice: 'issueChoice'
	};

	// ---------------------------------------------------------------- small helpers

	function has( object, key ) {
		return Object.prototype.hasOwnProperty.call( object, key );
	}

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

	function word( key ) {
		return has( text, key ) ? String( text[ key ] ) : '';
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

	function clear( node ) {
		while ( node.firstChild ) {
			node.removeChild( node.firstChild );
		}
	}

	function specOf( name ) {
		return FIELDS.find( ( spec ) => spec.name === name ) || null;
	}

	function length( value ) {
		return Array.from( String( value ) ).length;
	}

	// ---------------------------------------------------------------- what was read, what was typed, what is sent

	function makeView( mount ) {
		return {
			id: Number( mount.getAttribute( 'data-product' ) ),
			mount: mount,
			layer: mount.closest( '[data-magneroseo-layer]' ),
			phase: 'idle',
			seq: 0,
			saving: false,
			remote: null,
			edits: {},
			issues: {},
			message: null,
			conflict: false,
			nodes: null
		};
	}

	// A value as the controls hold it: text and addresses as text ('' for unset), a switch as 'inherit', 'yes' or 'no'.
	function controlValue( spec, stored ) {
		if ( 'switch' === spec.kind ) {
			return true === stored ? 'yes' : ( false === stored ? 'no' : 'inherit' );
		}

		return 'string' === typeof stored ? stored : '';
	}

	function normal( spec, value ) {
		if ( 'switch' === spec.kind ) {
			return value;
		}

		return '' === String( value ).trim() ? '' : String( value );
	}

	function remoteValue( view, spec ) {
		const fields = view.remote && view.remote.fields ? view.remote.fields : {};

		return controlValue( spec, has( fields, spec.name ) ? fields[ spec.name ] : null );
	}

	function currentValue( view, spec ) {
		return has( view.edits, spec.name ) ? view.edits[ spec.name ] : remoteValue( view, spec );
	}

	function editCount( view ) {
		return Object.keys( view.edits ).length;
	}

	function isUnsaved( view ) {
		return view.saving || editCount( view ) > 0;
	}

	function editable( view ) {
		return null !== view.remote && 'ok' === view.remote.state && 'ready' === view.phase;
	}

	// The value of a field as the save sends it: a switch as true, false or null; a text as it was typed, or null when it is empty.
	function sentValue( spec, value ) {
		if ( 'switch' === spec.kind ) {
			return 'yes' === value ? true : ( 'no' === value ? false : null );
		}

		return '' === String( value ).trim() ? null : String( value );
	}

	function buildFields( view ) {
		const fields = {};

		for ( const name of Object.keys( view.edits ) ) {
			const spec = specOf( name );

			if ( spec ) {
				fields[ name ] = sentValue( spec, view.edits[ name ] );
			}
		}

		return fields;
	}

	// The first problem the page itself can see in a field: only the length, because the server judges everything else and a value is never cut.
	function clientProblem( view, spec ) {
		if ( 'switch' === spec.kind || ! has( view.edits, spec.name ) ) {
			return '';
		}

		const most = spec.limit && has( limits, spec.limit ) ? Number( limits[ spec.limit ] ) : 0;

		return most > 0 && length( view.edits[ spec.name ] ) > most ? word( 'issueTooLong' ) : '';
	}

	function hasProblems( view ) {
		return FIELDS.some( ( spec ) => '' !== clientProblem( view, spec ) );
	}

	function issueWord( issue ) {
		const key = issue && has( ISSUE_WORDS, issue.code ) ? ISSUE_WORDS[ issue.code ] : 'issueGeneric';

		return word( key );
	}

	function setEdit( view, spec, value ) {
		const kept = normal( spec, value );

		if ( kept === normal( spec, remoteValue( view, spec ) ) ) {
			delete view.edits[ spec.name ];
		} else {
			view.edits[ spec.name ] = value;
		}

		delete view.issues[ spec.name ];
	}

	// ---------------------------------------------------------------- the nodes

	function say( view, kind, sentence ) {
		view.message = { kind: kind, text: sentence };
	}

	function statusNode( kind, sentence ) {
		if ( 'error' === kind ) {
			const state = make( 'div', 'magneroseo-state is-error is-inline' );
			const icon  = make( 'span', 'magneroseo-state-icon' );

			state.setAttribute( 'role', 'alert' );
			icon.setAttribute( 'aria-hidden', 'true' );
			state.appendChild( icon );
			state.appendChild( make( 'p', 'magneroseo-state-title', sentence ) );

			return state;
		}

		const note = make( 'p', 'magneroseo-note', sentence );

		note.setAttribute( 'role', 'status' );

		return note;
	}

	function controlId( view, spec ) {
		return 'magneroseo-commerce-' + view.id + '-' + spec.name;
	}

	function makeControl( view, spec ) {
		const id = controlId( view, spec );
		let control;

		if ( 'switch' === spec.kind ) {
			control = make( 'select' );

			for ( const option of [ [ 'inherit', word( 'inherit' ) ], [ 'yes', word( spec.yes ) ], [ 'no', word( spec.no ) ] ] ) {
				const item = make( 'option', '', option[ 1 ] );

				item.value = option[ 0 ];
				control.appendChild( item );
			}
		} else if ( 'area' === spec.kind ) {
			control              = make( 'textarea', 'large-text' );
			control.rows         = 3;
			control.autocomplete = 'off';
		} else {
			control              = make( 'input', 'large-text' );
			control.type         = 'url' === spec.kind ? 'url' : 'text';
			control.autocomplete = 'off';
		}

		control.id = id;
		control.setAttribute( 'data-magneroseo-commerce-field', spec.name );

		return control;
	}

	function makeField( view, spec ) {
		const wrap      = make( 'div', 'magneroseo-field' );
		const id        = controlId( view, spec );
		const label     = make( 'label', '', word( spec.name ) );
		const control   = makeControl( view, spec );
		const described = [];
		const nodes     = { wrap: wrap, control: control, counter: null, error: null };

		label.htmlFor = id;
		wrap.appendChild( label );
		wrap.appendChild( control );

		if ( spec.hint ) {
			const hint = make( 'p', 'magneroseo-field-hint', word( spec.hint ) );

			hint.id = id + '-hint';
			described.push( hint.id );
			wrap.appendChild( hint );
		}

		if ( 'text' === spec.kind || 'area' === spec.kind ) {
			nodes.counter    = make( 'p', 'magneroseo-field-counter' );
			nodes.counter.id = id + '-count';
			described.push( nodes.counter.id );
			wrap.appendChild( nodes.counter );
		}

		nodes.error        = make( 'p', 'magneroseo-field-error' );
		nodes.error.id     = id + '-error';
		nodes.error.hidden = true;
		wrap.appendChild( nodes.error );
		described.push( nodes.error.id );
		control.setAttribute( 'aria-describedby', described.join( ' ' ) );
		control.addEventListener( 'input', makeOnInput( view, spec ) );
		control.addEventListener( 'change', makeOnInput( view, spec ) );

		return nodes;
	}

	function makeGroup( heading ) {
		const group = make( 'div', 'magneroseo-commerce-group' );

		group.appendChild( make( 'h5', '', heading ) );

		return group;
	}

	// The notes that say what the saved fields do (a module that is not running prints nothing of them).
	function moduleNote( view, id, key ) {
		const modules = view.remote && view.remote.modules ? view.remote.modules : {};

		return modules[ id ] && false === modules[ id ].active ? statusNode( 'info', word( key ) ) : null;
	}

	function imageNote( view ) {
		const social = view.remote ? view.remote.social : null;

		if ( ! social || 'ok' !== social.state ) {
			return null;
		}

		const image = social.open_graph && 'string' === typeof social.open_graph.url ? social.open_graph.url : '';

		return make( 'p', 'magneroseo-field-hint', '' === image ? word( 'imageNone' ) : format( word( 'imageNow' ), [ image ] ) );
	}

	// Builds the controls once for a read that can be edited; later changes only write into them.
	function buildForm( view ) {
		const nodes  = { fields: {}, status: make( 'div', 'magneroseo-commerce-status' ), form: make( 'div', 'magneroseo-commerce-form' ) };
		const search = makeGroup( word( 'groupSearch' ) );
		const social = makeGroup( word( 'groupSocial' ) );
		const titles = moduleNote( view, 'metadata', 'moduleTitles' );
		const shared = moduleNote( view, 'social', 'moduleSocial' );
		const image  = imageNote( view );

		if ( titles ) {
			search.appendChild( titles );
		}

		if ( shared ) {
			social.appendChild( shared );
		}

		for ( const spec of FIELDS ) {
			const field = makeField( view, spec );

			nodes.fields[ spec.name ] = field;
			( 'search' === spec.group ? search : social ).appendChild( field.wrap );
		}

		if ( image ) {
			social.appendChild( image );
		}

		nodes.form.appendChild( search );
		nodes.form.appendChild( social );
		nodes.status.setAttribute( 'aria-live', 'polite' );

		return nodes;
	}

	// ---------------------------------------------------------------- painting what the state says

	function dirtyWords( view ) {
		const count = editCount( view );

		if ( 0 === count ) {
			return word( 'clean' );
		}

		return 1 === count ? word( 'dirtyOne' ) : format( word( 'dirtyMany' ), [ count ] );
	}

	function paintField( view, spec ) {
		const field   = view.nodes.fields[ spec.name ];
		const control = field.control;
		const value   = currentValue( view, spec );
		const problem = clientProblem( view, spec ) || ( has( view.issues, spec.name ) ? issueWord( view.issues[ spec.name ] ) : '' );
		const busy    = view.saving || 'ready' !== view.phase;

		if ( control.value !== value ) {
			control.value = value;
		}

		control.disabled = busy;

		if ( field.counter ) {
			const most = spec.limit && has( limits, spec.limit ) ? Number( limits[ spec.limit ] ) : 0;
			const used = length( value );

			field.counter.textContent = most > 0 && used > most ? format( word( 'lengthOf' ), [ used, most ] ) : format( word( 'length' ), [ used ] );
			field.counter.classList.toggle( 'is-over', most > 0 && used > most );
		}

		field.error.textContent = problem;
		field.error.hidden      = '' === problem;

		if ( '' === problem ) {
			control.removeAttribute( 'aria-invalid' );
		} else {
			control.setAttribute( 'aria-invalid', 'true' );
		}

		field.wrap.toggleAttribute( 'data-magneroseo-edited', has( view.edits, spec.name ) );
	}

	function paintButtons( view ) {
		const layer   = view.layer;
		const save    = layer ? layer.querySelector( '[data-magneroseo-commerce-save]' ) : null;
		const discard = layer ? layer.querySelector( '[data-magneroseo-commerce-discard]' ) : null;
		const shown   = editable( view );

		if ( save ) {
			save.hidden      = ! shown;
			save.disabled    = ! shown || view.saving || 0 === editCount( view );
			save.textContent = view.saving ? word( 'saving' ) : word( 'save' );
		}

		if ( discard ) {
			discard.hidden   = ! shown;
			discard.disabled = ! shown || view.saving || ( 0 === editCount( view ) && ! view.conflict );
		}
	}

	function paintStatus( view ) {
		if ( ! view.nodes ) {
			return;
		}

		clear( view.nodes.status );

		if ( view.message ) {
			view.nodes.status.appendChild( statusNode( view.message.kind, view.message.text ) );
		}

		view.nodes.status.appendChild( make( 'p', 'magneroseo-field-hint', dirtyWords( view ) ) );
	}

	function paintForm( view ) {
		for ( const spec of FIELDS ) {
			paintField( view, spec );
		}

		paintStatus( view );
		paintButtons( view );
	}

	// What the section shows for the phase of the drawer: the button that loads the fields, the sentence of a read that failed or of a part that cannot be edited, or the form.
	function paint( view ) {
		const mount    = view.mount;
		const fallback = mount.querySelector( '[data-magneroseo-commerce-fallback]' );

		if ( fallback ) {
			fallback.hidden = true;
		}

		if ( view.holder ) {
			clear( view.holder );
		} else {
			view.holder = make( 'div', 'magneroseo-commerce-body' );
			mount.appendChild( view.holder );
		}

		const holder = view.holder;

		if ( 'idle' === view.phase ) {
			const load = makeButton( 'button', word( 'load' ) );

			load.addEventListener( 'click', makeOnLoad( view ) );
			holder.appendChild( load );
			paintButtons( view );

			return;
		}

		if ( 'loading' === view.phase && null === view.remote ) {
			holder.appendChild( statusNode( 'info', word( 'loading' ) ) );
			paintButtons( view );

			return;
		}

		if ( 'failed' === view.phase || null === view.remote ) {
			const retry = makeButton( 'button button-small', word( 'retry' ) );

			holder.appendChild( statusNode( 'error', view.message ? view.message.text : word( 'loadFailed' ) ) );
			retry.addEventListener( 'click', makeOnLoad( view ) );
			holder.appendChild( retry );
			paintButtons( view );

			return;
		}

		if ( 'ok' !== view.remote.state ) {
			holder.appendChild( statusNode( 'error', stateWord( view.remote.state ) ) );
			paintButtons( view );

			return;
		}

		if ( ! view.nodes ) {
			view.nodes = buildForm( view );
		}

		holder.appendChild( view.nodes.form );
		holder.appendChild( view.nodes.status );
		paintForm( view );
	}

	// The sentence of a part that the server says cannot be edited (anything else it says is the generic failure).
	function stateWord( state ) {
		const words = { forbidden: 'forbidden', not_found: 'notFound', blocked: 'blocked', unavailable: 'unavailable' };

		return has( words, state ) ? word( words[ state ] ) : word( 'loadFailed' );
	}

	// ---------------------------------------------------------------- reading

	// What the page keeps of an answer of the route: the SEO fields part, the social part and the module states, nothing else.
	function readOf( data ) {
		const meta = data.parts && data.parts.meta ? data.parts.meta : {};

		return {
			state: 'string' === typeof meta.state ? meta.state : 'unavailable',
			token: 'string' === typeof meta.token ? meta.token : '',
			fields: meta.fields && 'object' === typeof meta.fields ? meta.fields : {},
			social: data.parts && data.parts.social ? data.parts.social : null,
			modules: data.modules && 'object' === typeof data.modules ? data.modules : {}
		};
	}

	// An answer is used only for the product of the drawer, in the shape this page knows, and only when no newer read was asked for.
	function acceptable( view, seq, data ) {
		return seq === view.seq && data && data.version === config.version && data.parts && data.post && data.post.id === view.id;
	}

	function makeOnRead( view, seq ) {
		return function ( data ) {
			if ( seq !== view.seq ) {
				return;
			}

			if ( ! acceptable( view, seq, data ) ) {
				failRead( view, data && data.post && data.post.id !== view.id ? 'wrongProduct' : 'unknownVersion' );

				return;
			}

			// The controls are built again from what was read (the module notes and the image the site would use come from it too).
			view.remote = readOf( data );
			view.phase  = 'ready';
			view.nodes  = null;
			paint( view );
		};
	}

	function failRead( view, key ) {
		view.phase = null === view.remote ? 'failed' : 'ready';
		say( view, 'error', word( key ) );
		paint( view );
	}

	// The sentence of a read the route refused: the route's own status says whether the session, the right on the product or the product itself is the reason.
	function readFailureKey( error ) {
		const data = error && error.data ? error.data : {};

		if ( ( error && 'rest_cookie_invalid_nonce' === error.code ) || 401 === data.status ) {
			return 'session';
		}

		if ( 403 === data.status ) {
			return 'forbidden';
		}

		return 404 === data.status ? 'notFound' : 'loadFailed';
	}

	function makeOnReadFailed( view, seq ) {
		return function ( error ) {
			if ( seq === view.seq ) {
				failRead( view, readFailureKey( error ) );
			}
		};
	}

	function load( view ) {
		view.seq += 1;

		const seq = view.seq;

		view.phase = 'loading';
		paint( view );

		return apiFetch( { path: config.route + view.id } ).then( makeOnRead( view, seq ), makeOnReadFailed( view, seq ) );
	}

	function makeOnLoad( view ) {
		return function () {
			view.message = null;
			load( view );
		};
	}

	// ---------------------------------------------------------------- typing

	function makeOnInput( view, spec ) {
		return function ( event ) {
			if ( ! editable( view ) || view.saving ) {
				return;
			}

			setEdit( view, spec, event.target.value );
			view.message = null;
			paintForm( view );
		};
	}

	// ---------------------------------------------------------------- saving

	function issuesOf( list ) {
		const found = {};

		for ( const issue of Array.isArray( list ) ? list : [] ) {
			const match = issue && 'string' === typeof issue.path ? /^meta\.fields\.([a-z_]+)$/.exec( issue.path ) : null;

			if ( match && specOf( match[ 1 ] ) && ! has( found, match[ 1 ] ) ) {
				found[ match[ 1 ] ] = issue;
			}
		}

		return found;
	}

	function makeOnSaved( view ) {
		return function ( response ) {
			const answer  = response && response.outcomes && response.outcomes.meta ? response.outcomes.meta : null;
			const outcome = answer && 'string' === typeof answer.outcome ? answer.outcome : '';
			const state   = response && response.state && response.state.parts ? response.state : null;

			view.saving = false;

			if ( state && ( ! state.post || state.post.id !== view.id ) ) {
				say( view, 'error', word( 'wrongProduct' ) );
				paint( view );

				return;
			}

			if ( 'saved' === outcome || 'unchanged' === outcome ) {
				view.edits    = {};
				view.issues   = {};
				view.conflict = false;
				say( view, 'success', 'saved' === outcome ? word( 'savedOk' ) : word( 'unchanged' ) );

				// What the server stored now is the new basis; when the answer carries no fresh read, the drawer reads again (it has no edits to lose).
				if ( state ) {
					view.seq   += 1;
					view.remote = readOf( state );
					view.nodes  = null;
					paint( view );
				} else {
					load( view );
				}

				return;
			}

			view.conflict = 'conflict' === outcome;
			say( view, 'error', 'conflict' === outcome ? word( 'conflict' ) : word( has( OUTCOME_WORDS, outcome ) ? OUTCOME_WORDS[ outcome ] : 'failedSave' ) );
			paint( view );
		};
	}

	// A refused or failed request: nothing was written, and the edits stay exactly as they were.
	function makeOnSaveFailed( view ) {
		return function ( error ) {
			const data = error && error.data ? error.data : {};
			const part = data.parts && data.parts.meta ? data.parts.meta : null;
			let key    = 'notSaved';

			view.saving = false;

			if ( part && 'string' === typeof part.outcome ) {
				view.issues = issuesOf( part.issues );
				key         = has( OUTCOME_WORDS, part.outcome ) ? OUTCOME_WORDS[ part.outcome ] : 'notSaved';
			} else if ( error && 'magneroseo_editor_invalid_request' === error.code ) {
				view.issues = issuesOf( data.issues );
				key         = 'invalid';
			} else if ( error && ( 'fetch_error' === error.code || 'offline' === error.code ) ) {
				key = 'network';
			} else if ( error && ( 'rest_cookie_invalid_nonce' === error.code || 401 === data.status ) ) {
				key = 'session';
			} else if ( 403 === data.status ) {
				key = 'forbiddenSave';
			} else if ( 413 === data.status ) {
				key = 'tooLarge';
			} else if ( 404 === data.status ) {
				key = 'notFoundSave';
			}

			say( view, 'error', word( key ) );
			paint( view );
		};
	}

	function save( view ) {
		if ( view.saving || ! editable( view ) ) {
			return;
		}

		const fields = buildFields( view );

		if ( 0 === Object.keys( fields ).length ) {
			return;
		}

		if ( hasProblems( view ) ) {
			say( view, 'error', word( 'problems' ) );
			paintForm( view );

			return;
		}

		view.saving   = true;
		view.issues   = {};
		view.conflict = false;
		say( view, 'info', word( 'saving' ) );
		paintForm( view );

		// Two handlers, not then().catch(): a mistake while showing a good answer must never be told as "nothing was saved".
		apiFetch( { path: config.route + view.id, method: 'POST', data: { meta: { token: view.remote.token, fields: fields } } } ).then( makeOnSaved( view ), makeOnSaveFailed( view ) );
	}

	// The one explicit way to drop edits (and to leave a conflict): the stored values are read and the edits are gone.
	function discard( view ) {
		if ( view.saving ) {
			return;
		}

		view.edits    = {};
		view.issues   = {};
		view.conflict = false;
		say( view, 'info', word( 'discarded' ) );
		load( view );
	}

	// ---------------------------------------------------------------- the drawers

	function viewOf( element ) {
		const layer = element instanceof Element ? element.closest( '[data-magneroseo-layer]' ) : null;

		return layer ? views.find( ( view ) => view.layer === layer ) || null : null;
	}

	// A drawer that is opened is read when nothing was read yet or the last read failed; one that holds edits keeps them and is not read again.
	function opened( view ) {
		if ( view.saving ) {
			return;
		}

		if ( 'idle' === view.phase || 'failed' === view.phase || ( 'ready' === view.phase && 0 === editCount( view ) ) ) {
			load( view );
		}
	}

	function onOpenClick( event ) {
		const button = event.target instanceof Element ? event.target.closest( '[data-magneroseo-open]' ) : null;
		const target = button ? button.getAttribute( 'data-magneroseo-open' ) : '';
		const view   = views.find( ( item ) => item.layer && item.layer.id === target ) || null;

		if ( view ) {
			opened( view );
		}
	}

	function onActionClick( event ) {
		const element = event.target instanceof Element ? event.target : null;
		const saver   = element ? element.closest( '[data-magneroseo-commerce-save]' ) : null;
		const dropper = element ? element.closest( '[data-magneroseo-commerce-discard]' ) : null;
		const view    = viewOf( saver || dropper );

		if ( ! view ) {
			return;
		}

		if ( saver ) {
			save( view );
		} else {
			discard( view );
		}
	}

	// A page that is left with edits or a save under way asks the browser to warn; nothing is saved by it.
	function onBeforeUnload( event ) {
		if ( views.some( isUnsaved ) ) {
			event.preventDefault();
			event.returnValue = '';
		}
	}

	for ( const mount of mounts ) {
		const view = makeView( mount );

		if ( view.id > 0 ) {
			views.push( view );
			paint( view );
		}
	}

	document.addEventListener( 'click', onOpenClick );
	document.addEventListener( 'click', onActionClick );
	window.addEventListener( 'beforeunload', onBeforeUnload );
}() );
