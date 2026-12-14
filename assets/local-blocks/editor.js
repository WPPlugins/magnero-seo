/**
 * Magnero SEO: the editor of the three local business blocks (local-info, local-hours, local-locations).
 *
 * The blocks are dynamic: the page prints the stored facts of the locations every time it is made, and a block saves nothing of a location in the post (its save function is
 * empty). All that a block holds is what a person chose: the ID of a location (0 is the primary one) and, for the info block, the names of the parts to show. This file
 * only lets a person choose, and shows a preview. It is written without a build step, from the packages WordPress itself ships (wp.blocks, wp.blockEditor, wp.components,
 * wp.element, wp.i18n, wp.apiFetch, wp.url). It loads nothing from another address, uses no library, no font service, no map, no iframe, and puts text on the page only as
 * text nodes (no innerHTML, no dangerouslySetInnerHTML, no eval).
 *
 * Two reads, both through core's apiFetch (the login cookie and the REST nonce are the only credentials) and both read-only: the list of the locations a block may name,
 * and the preview of one block, which is the data of the very facts the page would print (the server words them in the language of the site). Both need the local business
 * permission; a person who may edit posts but does not hold it gets a 403, and then the block shows that it may not be chosen or previewed here, keeps every setting it
 * has and prints on the site what those settings name. Nothing is invented: no text of a location is made up in the browser, and nothing is saved or polled.
 *
 * Source language of every string is English; every string goes through wp.i18n with the text domain "magnero-seo".
 *
 * @package MagneroSEO
 */

( function () {
	'use strict';

	var cfg      = window.magneroSeoLocalBlocks;
	var wpGlobal = window.wp;

	if ( ! cfg || ! cfg.routes || ! cfg.blocks || ! wpGlobal || ! wpGlobal.blocks || ! wpGlobal.blockEditor || ! wpGlobal.components || ! wpGlobal.element || ! wpGlobal.i18n || ! wpGlobal.apiFetch || ! wpGlobal.url ) {
		return;
	}

	var el                = wpGlobal.element.createElement;
	var Fragment          = wpGlobal.element.Fragment;
	var useState          = wpGlobal.element.useState;
	var useEffect         = wpGlobal.element.useEffect;
	var __                = wpGlobal.i18n.__;
	var sprintf           = wpGlobal.i18n.sprintf;
	var apiFetch          = wpGlobal.apiFetch;
	var addQueryArgs      = wpGlobal.url.addQueryArgs;
	var registerBlockType = wpGlobal.blocks.registerBlockType;
	var InspectorControls = wpGlobal.blockEditor.InspectorControls;
	var useBlockProps     = wpGlobal.blockEditor.useBlockProps;
	var PanelBody         = wpGlobal.components.PanelBody;
	var SelectControl     = wpGlobal.components.SelectControl;
	var CheckboxControl   = wpGlobal.components.CheckboxControl;
	var Notice            = wpGlobal.components.Notice;
	var Spinner           = wpGlobal.components.Spinner;
	var Button            = wpGlobal.components.Button;

	if ( ! registerBlockType || ! InspectorControls || ! useBlockProps || ! PanelBody || ! SelectControl || ! CheckboxControl || ! Notice || ! Spinner || ! Button || ! Fragment || ! useState || ! useEffect ) {
		return;
	}

	var PARTS       = cfg.parts || [];
	var DEFAULTS    = cfg.defaults || [];
	var DEBOUNCE_MS = 250;

	function has( list, word ) {
		return list.indexOf( word ) >= 0;
	}

	function same( a, b ) {
		return JSON.stringify( a ) === JSON.stringify( b );
	}

	function statusOf( error ) {
		return error && error.data && error.data.status ? error.data.status : 0;
	}

	/* "forbidden" is the answer of a person who may not choose or preview (no session, or no local business permission); everything else is an error to try again. */
	function kindOf( error ) {
		var status = statusOf( error );

		return status === 401 || status === 403 ? 'forbidden' : 'error';
	}

	function messageOf( error ) {
		return error && typeof error.message === 'string' && error.message !== '' ? error.message : __( 'The request failed.', 'magnero-seo' );
	}

	function partLabel( part ) {
		switch ( part ) {
			case 'name':
				return __( 'Name', 'magnero-seo' );
			case 'address':
				return __( 'Address', 'magnero-seo' );
			case 'phone':
				return __( 'Telephone', 'magnero-seo' );
			case 'url':
				return __( 'Website', 'magnero-seo' );
			case 'hours':
				return __( 'Opening hours', 'magnero-seo' );
			case 'payments':
				return __( 'Payment methods and currencies', 'magnero-seo' );
			case 'map':
				return __( 'Map link', 'magnero-seo' );
			default:
				return part;
		}
	}

	function providerLabel( provider ) {
		if ( provider === 'google' ) {
			return __( 'Google Maps', 'magnero-seo' );
		}

		return provider === 'openstreetmap' ? __( 'OpenStreetMap', 'magnero-seo' ) : String( provider );
	}

	/* ======================================================================================================
	 * The list of the locations a block may name: one read for the whole editor page, shared by every block.
	 * ====================================================================================================== */

	var listPromise = null;

	function loadList( force ) {
		if ( force || ! listPromise ) {
			listPromise = apiFetch( { path: cfg.routes.locations } ).then(
				function ( data ) {
					if ( ! data || data.version !== cfg.version || ! Array.isArray( data.locations ) ) {
						throw { message: __( 'The server answered in a form this version of the block does not know. Reload the editor.', 'magnero-seo' ) };
					}

					return data;
				}
			);

			listPromise.catch(
				function () {
					listPromise = null;
				}
			);
		}

		return listPromise;
	}

	function useList() {
		var state = useState( { phase: 'loading', data: null, error: null } );
		var again = useState( 0 );

		useEffect(
			function () {
				var alive = true;

				state[ 1 ]( { phase: 'loading', data: null, error: null } );

				loadList( again[ 0 ] > 0 ).then(
					function ( data ) {
						if ( alive ) {
							state[ 1 ]( { phase: 'ok', data: data, error: null } );
						}
					}
				).catch(
					function ( error ) {
						if ( alive ) {
							state[ 1 ]( { phase: kindOf( error ), data: null, error: error } );
						}
					}
				);

				return function () {
					alive = false;
				};
			},
			[ again[ 0 ] ]
		);

		return { state: state[ 0 ], retry: function () {
			again[ 1 ]( again[ 0 ] + 1 );
		} };
	}

	/* ======================================================================================================
	 * The preview of one block: the facts the page would print, read from the server after a short pause.
	 * ====================================================================================================== */

	function usePreview( kind, id, show ) {
		var state = useState( { phase: 'loading', data: null, error: null } );
		var again = useState( 0 );
		var key   = kind + '|' + id + '|' + show.join( ',' ) + '|' + again[ 0 ];

		useEffect(
			function () {
				var alive = true;
				var args  = { kind: kind };
				var timer;

				if ( id > 0 ) {
					args.id = String( id );
				}

				if ( kind === 'info' && show.length ) {
					args.show = show.join( ',' );
				}

				state[ 1 ]( { phase: 'loading', data: null, error: null } );

				timer = window.setTimeout(
					function () {
						apiFetch( { path: addQueryArgs( cfg.routes.preview, args ) } ).then(
							function ( data ) {
								if ( ! alive ) {
									return;
								}

								if ( ! data || data.version !== cfg.version || data.kind !== kind ) {
									state[ 1 ]( { phase: 'error', data: null, error: { message: __( 'The server answered in a form this version of the block does not know. Reload the editor.', 'magnero-seo' ) } } );
									return;
								}

								state[ 1 ]( { phase: 'ok', data: data, error: null } );
							}
						).catch(
							function ( error ) {
								if ( alive ) {
									state[ 1 ]( { phase: kindOf( error ), data: null, error: error } );
								}
							}
						);
					},
					DEBOUNCE_MS
				);

				return function () {
					alive = false;
					window.clearTimeout( timer );
				};
			},
			[ key ]
		);

		return { state: state[ 0 ], retry: function () {
			again[ 1 ]( again[ 0 ] + 1 );
		} };
	}

	/* ======================================================================================================
	 * Drawing the facts: plain elements and text nodes, never markup from the server.
	 * ====================================================================================================== */

	function reasonText( reason ) {
		switch ( reason ) {
			case 'module_off':
				return __( 'Local SEO is switched off, so the page prints nothing for this block.', 'magnero-seo' );
			case 'blocks_off':
				return __( 'The shortcodes and blocks option of Local SEO is off, so the page prints nothing for this block.', 'magnero-seo' );
			case 'prefs_unreadable':
				return __( 'The Local SEO preferences cannot be read (they are damaged or newer than this version), so the page prints nothing for this block.', 'magnero-seo' );
			case 'locations_unreadable':
				return __( 'The stored locations cannot be read (they are damaged or newer than this version), so the page prints nothing for this block.', 'magnero-seo' );
			default:
				return '';
		}
	}

	function HoursFacts( props ) {
		var hours = props.hours || { groups: [], exceptions: [] };
		var rows  = [];

		hours.groups.forEach(
			function ( group, index ) {
				rows.push( el( Fragment, { key: 'g' + index }, el( 'dt', null, group.label ), el( 'dd', null, group.text ) ) );
			}
		);

		var exceptions = [];

		hours.exceptions.forEach(
			function ( exception, index ) {
				exceptions.push( el( Fragment, { key: 'e' + index }, el( 'dt', null, exception.note === '' ? exception.label : exception.label + ' ' + exception.note ), el( 'dd', null, exception.text ) ) );
			}
		);

		if ( ! rows.length && ! exceptions.length ) {
			return el( 'p', { className: 'magneroseo-local-block-note' }, __( 'No opening hours are stated for this location.', 'magnero-seo' ) );
		}

		return el(
			Fragment,
			null,
			rows.length ? el( 'dl', { className : 'magneroseo-local-hours' }, rows ) : null,
			exceptions.length ? el( 'dl', { className : 'magneroseo-local-hours-exceptions' }, exceptions ) : null
		);
	}

	function InfoFacts( props ) {
		var facts    = props.facts;
		var parts    = props.parts;
		var payments = facts.payments || { methods: [], currencies: [] };
		var out      = [];

		if ( has( parts, 'name' ) ) {
			out.push( el( 'p', { key: 'name', className: 'magneroseo-local-name' }, el( 'strong', null, facts.name ) ) );
		}

		if ( has( parts, 'address' ) ) {
			out.push(
				el(
					'address',
					{ key: 'address', className: 'magneroseo-local-address' },
					facts.address.map(
						function ( line, index ) {
							return el( Fragment, { key: index }, index ? el( 'br' ) : null, line );
						}
					)
				)
			);
		}

		if ( has( parts, 'phone' ) && facts.phone ) {
			out.push( el( 'p', { key: 'phone', className: 'magneroseo-local-phone' }, facts.phone.text ) );
		}

		if ( has( parts, 'url' ) && facts.url !== '' ) {
			out.push( el( 'p', { key: 'url', className: 'magneroseo-local-url' }, facts.url ) );
		}

		if ( has( parts, 'hours' ) ) {
			out.push( el( HoursFacts, { key: 'hours', hours: facts.hours } ) );
		}

		if ( has( parts, 'payments' ) && payments.methods.length ) {
			out.push( el( 'p', { key: 'payments', className: 'magneroseo-local-payments' }, __( 'Payment methods:', 'magnero-seo' ) + ' ' + payments.methods.join( ', ' ) ) );
		}

		if ( has( parts, 'payments' ) && payments.currencies.length ) {
			out.push( el( 'p', { key: 'currencies', className: 'magneroseo-local-currencies' }, __( 'Currencies accepted:', 'magnero-seo' ) + ' ' + payments.currencies.join( ', ' ) ) );
		}

		// The page prints a plain outward link here; the editor never loads a map and shows only that the link exists and for which provider.
		if ( has( parts, 'map' ) && facts.map ) {
			/* translators: %s: Map provider name. */
			out.push( el( 'p', { key: 'map', className: 'magneroseo-local-map' }, sprintf( __( 'Map link on the page (%s, opens in a new tab).', 'magnero-seo' ), providerLabel( props.provider ) ) ) );
		}

		return out.length ? el( Fragment, null, out ) : el( 'p', { className : 'magneroseo-local-block-note' }, __( 'Nothing is stated for the chosen parts of this location.', 'magnero-seo' ) );
	}

	function ListFacts( props ) {
		if ( ! props.items.length ) {
			return el( 'p', { className: 'magneroseo-local-block-note' }, __( 'There is no location yet.', 'magnero-seo' ) );
		}

		return el(
			'ul',
			{ className: 'magneroseo-local-list' },
			props.items.map(
				function ( facts ) {
					return el(
						'li',
						{ key: facts.id, className: 'magneroseo-local-item' },
						el( 'strong', null, facts.name ),
						' ' + facts.address.join( ', ' ),
						facts.phone ? ' ' + facts.phone.text : '',
						facts.page !== '' ? ' ' + __( 'Location page', 'magnero-seo' ) : ''
					);
				}
			)
		);
	}

	function Preview( props ) {
		var kind    = props.kind;
		var preview = usePreview( kind, props.id, props.show );
		var state   = preview.state;
		var data    = state.data;
		var body;

		if ( state.phase === 'loading' ) {
			return el( 'p', { className: 'magneroseo-local-block-note' }, el( Spinner ), ' ', __( 'Loading the preview', 'magnero-seo' ) + String.fromCharCode( 8230 ) );
		}

		if ( state.phase === 'forbidden' ) {
			return el( Notice, { status: 'warning', isDismissible: false }, __( 'You may not choose or preview local business locations here (it needs the local business permission of Magnero SEO). This block keeps its settings, and the site prints what they name.', 'magnero-seo' ) );
		}

		if ( state.phase === 'error' ) {
			return el( Notice, { status: 'error', isDismissible: false }, messageOf( state.error ), ' ', el( Button, { variant: 'link', onClick: preview.retry }, __( 'Try again', 'magnero-seo' ) ) );
		}

		if ( data.status === 'unreadable' ) {
			return el( Notice, { status: 'warning', isDismissible: false }, reasonText( data.reason ) || __( 'The stored locations cannot be read, so the page prints nothing for this block.', 'magnero-seo' ) );
		}

		if ( kind === 'locations' ) {
			body = el( ListFacts, { items: data.locations } );
		} else if ( data.status === 'no_location' ) {
			body = el( Notice, { status: 'warning', isDismissible: false }, props.id > 0 ? __( 'No location with this ID exists, so the page prints nothing for this block.', 'magnero-seo' ) : __( 'There is no location yet, so the page prints nothing for this block. Add one in Magnero SEO under Local SEO.', 'magnero-seo' ) );
		} else if ( kind === 'hours' ) {
			body = el( Fragment, null, el( 'p', { className: 'magneroseo-local-name' }, el( 'strong', null, data.location.name ) ), el( HoursFacts, { hours: data.location.hours } ) );
		} else {
			body = el( InfoFacts, { facts: data.location, parts: data.parts || [], provider: data.map_provider } );
		}

		return el(
			Fragment,
			null,
			data.public ? null : el( Notice, { status : 'info', isDismissible : false }, reasonText( data.reason ) ),
			body
		);
	}

	/* ======================================================================================================
	 * The choices: the location and, for the info block, the parts.
	 * ====================================================================================================== */

	function locationOptions( list, current ) {
		var options = [ { label: __( 'The primary location', 'magnero-seo' ), value: '0' } ];
		var found   = current === 0;

		list.locations.forEach(
			function ( location ) {
				if ( location.id === current ) {
					found = true;
				}

				options.push( { label: location.locality === '' ? location.name : location.name + ' (' + location.locality + ')', value : String( location.id ) } );
			}
		);

		// A block that names a location that no longer exists keeps its choice, and says so, instead of silently becoming another one.
		if ( ! found ) {
			/* translators: %d: Location ID. */
			options.push( { label: sprintf( __( 'Location %d (not found)', 'magnero-seo' ), current ), value: String( current ) } );
		}

		return options;
	}

	function LocationControl( props ) {
		var list  = useList();
		var state = list.state;

		if ( state.phase === 'loading' ) {
			return el( 'p', null, el( Spinner ), ' ', __( 'Loading the locations', 'magnero-seo' ) + String.fromCharCode( 8230 ) );
		}

		if ( state.phase === 'forbidden' ) {
			return el( Notice, { status: 'warning', isDismissible: false }, __( 'You may not choose a location here (it needs the local business permission of Magnero SEO). The block keeps the location it has.', 'magnero-seo' ) );
		}

		if ( state.phase === 'error' ) {
			return el( Notice, { status: 'error', isDismissible: false }, messageOf( state.error ), ' ', el( Button, { variant: 'link', onClick: list.retry }, __( 'Try again', 'magnero-seo' ) ) );
		}

		return el(
			SelectControl,
			{
				label: __( 'Location', 'magnero-seo' ),
				value: String( props.value ),
				options: locationOptions( state.data, props.value ),
				onChange: function ( text ) {
					var id = parseInt( text, 10 );

					props.onChange( isNaN( id ) || id < 0 ? 0 : id );
				},
				__nextHasNoMarginBottom: true
			}
		);
	}

	function PartsControl( props ) {
		var chosen = props.value;

		return el(
			'fieldset',
			{ className: 'magneroseo-local-block-parts' },
			el( 'legend', null, __( 'Parts to show', 'magnero-seo' ) ),
			PARTS.map(
				function ( part ) {
					var on = has( chosen, part );

					return el(
						CheckboxControl,
						{
							key: part,
							label: partLabel( part ),
							checked: on,
							// The last part cannot be taken away: a block that names no part would print the default parts, which is not what an empty choice looks like.
							disabled: on && chosen.length === 1,
							onChange: function ( checked ) {
								var next = PARTS.filter(
									function ( word ) {
										return word === part ? checked : has( chosen, word );
									}
								);

								props.onChange( next.length ? next : chosen );
							},
							__nextHasNoMarginBottom: true
						}
					);
				}
			)
		);
	}

	function chosenParts( attributes ) {
		var given = Array.isArray( attributes.show ) ? attributes.show : DEFAULTS;
		var known = PARTS.filter(
			function ( part ) {
				return has( given, part );
			}
		);

		return known.length ? known : DEFAULTS;
	}

	function chosenId( attributes ) {
		return typeof attributes.locationId === 'number' && attributes.locationId > 0 ? Math.floor( attributes.locationId ) : 0;
	}

	/* ======================================================================================================
	 * The blocks
	 * ====================================================================================================== */

	function makeEdit( kind ) {
		return function Edit( props ) {
			var attributes = props.attributes;
			var id         = kind === 'locations' ? 0 : chosenId( attributes );
			var parts      = kind === 'info' ? chosenParts( attributes ) : [];
			var blockProps = useBlockProps( { className: 'magneroseo-local-block-preview' } );

			return el(
				'div',
				blockProps,
				kind === 'locations' ? null : el(
					InspectorControls,
					null,
					el(
						PanelBody,
						{ title: __( 'Location', 'magnero-seo' ), initialOpen: true },
						el(
							LocationControl,
							{ value: id, onChange: function ( next ) {
								props.setAttributes( { locationId: next } );
							} }
						)
					),
					kind === 'info' ? el(
						PanelBody,
						{ title : __( 'Parts', 'magnero-seo' ), initialOpen : true },
						el(
							PartsControl,
							{ value: parts, onChange: function ( next ) {
								props.setAttributes( { show: same( next, DEFAULTS ) ? DEFAULTS : next } );
							} }
						)
					) : null
				),
				el( Preview, { kind: kind, id: id, show: parts } )
			);
		};
	}

	function register( name, kind ) {
		registerBlockType(
			name,
			{
				edit: makeEdit( kind ),
				save: function () {
					return null;
				}
			}
		);
	}

	register( cfg.blocks.info, 'info' );
	register( cfg.blocks.hours, 'hours' );
	register( cfg.blocks.locations, 'locations' );
}() );
