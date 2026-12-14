/**
 * Magnero SEO block bindings: the editor side of the source "magnero-seo/seo".
 *
 * It does three things in the block editor and nothing else:
 *  1. registers the same source name on the client (wp.blocks.registerBlockBindingsSource) so that a block bound to it shows the value of the
 *     field in the editor. The source is read only: it has no setValues and no canUserEditValue, so a bound block cannot be edited and nothing
 *     is ever written to an SEO field of the post;
 *  2. adds a panel "Magnero SEO" to the settings of the blocks that the product lets a field be bound to (the closed list of the page, from
 *     the server), with one select for each attribute that can be bound. The select only sets, changes or removes the native
 *     metadata.bindings entry of that attribute, and it only ever removes an entry whose source is this one: a binding of another source is
 *     shown as such and is never touched, and no value of the field is ever copied into an attribute of the block;
 *  3. shows the value of a field from the projection that the server gives (the preview route of the REST API of this site, GET only, with the
 *     login cookie and the REST nonce of the editor), kept in a small data store of its own. While the value is not known, or the preview
 *     route is switched off, the editor shows the label of the field instead.
 *
 * The script starts only when the page gives it its data (window.magneroSeoBindings): the one source name, the fields with their translated
 * labels, the closed matrix of blocks and attributes, the two route paths of this site and the translated words. It holds no secret, builds
 * every node through the element factory of the editor (no innerHTML, no eval), keeps nothing in the browser and names no address of its own: the
 * paths it requests come from the page and are relative to this site.
 *
 * Every function call below fits on one line: callbacks are named functions or small closures made by a function, which is also the shape
 * the PHP_CodeSniffer rules of the repository accept for JavaScript files.
 *
 * @package MagneroSEO
 */

( function () {
	'use strict';

	const api  = window.wp;
	const data = window.magneroSeoBindings;

	if ( ! api || ! data || ! api.blocks || ! api.data || ! api.element || ! api.blockEditor || ! api.components || ! api.compose || ! api.hooks || ! api.apiFetch ) {
		return;
	}

	if ( 'string' !== typeof data.source || ! Array.isArray( data.fields ) || ! data.blocks || ! data.text || ! data.routes ) {
		return;
	}

	const el           = api.element.createElement;
	const Fragment     = api.element.Fragment;
	const source       = data.source;
	const text         = data.text;
	const store        = 'magnero-seo/projection';
	const fieldsByName = {};
	const contextNames = [ 'postId', 'postType', 'termId', 'taxonomy' ];

	function indexField( field ) {
		fieldsByName[ field.name ] = field;
	}

	data.fields.forEach( indexField );

	// ---------------------------------------------------------------- the projection of the object the block is in

	function keyOf( kind, id, taxonomy ) {
		return 'post' === kind ? 'post:' + id : 'term:' + taxonomy + ':' + id;
	}

	function targetOf( context ) {
		if ( context.postId && context.postType ) {
			return { kind: 'post', id: context.postId, taxonomy: '' };
		}

		if ( context.termId && context.taxonomy ) {
			return { kind: 'term', id: context.termId, taxonomy: context.taxonomy };
		}

		return null;
	}

	function pathOf( kind, id, taxonomy ) {
		if ( ! data.preview || ! data.routes.preview ) {
			return '';
		}

		if ( 'post' === kind ) {
			return data.routes.preview + '?post_id=' + encodeURIComponent( id );
		}

		return data.routes.preview + '?term_id=' + encodeURIComponent( id ) + '&taxonomy=' + encodeURIComponent( taxonomy );
	}

	function reducer( state, action ) {
		const current = state || { entries: {} };

		if ( 'SET' !== action.type ) {
			return current;
		}

		const entries = Object.assign( {}, current.entries );

		entries[ action.key ] = action.entry;

		return { entries: entries };
	}

	const actions = {
		set: function ( key, entry ) {
			return { type: 'SET', key: key, entry: entry };
		}
	};

	const selectors = {
		getEntry: function ( state, kind, id, taxonomy ) {
			return state.entries[ keyOf( kind, id, taxonomy ) ];
		}
	};

	function resolveEntry( kind, id, taxonomy ) {
		return async function ( thunk ) {
			const key  = keyOf( kind, id, taxonomy );
			const path = pathOf( kind, id, taxonomy );

			if ( '' === path ) {
				thunk.dispatch( actions.set( key, { status: 'none' } ) );

				return;
			}

			try {
				const projection = await api.apiFetch( { path: path } );

				thunk.dispatch( actions.set( key, { status: 'ready', projection: projection } ) );
			} catch ( error ) {
				thunk.dispatch( actions.set( key, { status: 'none' } ) );
			}
		};
	}

	const resolvers = {
		getEntry: resolveEntry
	};

	api.data.register( api.data.createReduxStore( store, { reducer: reducer, actions: actions, selectors: selectors, resolvers: resolvers } ) );

	function valueOf( projection, field ) {
		if ( ! projection ) {
			return null;
		}

		const social  = projection.social || {};
		const graph   = social.open_graph || {};
		const twitter = social.twitter || {};
		const values  = {
			title: projection.title,
			description: projection.description,
			canonical: projection.canonical,
			og_title: graph.title,
			og_description: graph.description,
			og_image_url: graph.image,
			twitter_title: twitter.title,
			twitter_description: twitter.description,
			twitter_image_url: twitter.image
		};
		const value   = values[ field ];

		return 'string' === typeof value && '' !== value ? value : null;
	}

	function labelOf( field ) {
		return fieldsByName[ field ] ? fieldsByName[ field ].label : data.label;
	}

	// What a bound block shows in the editor: the value of the field when the projection is known, else the label of the field.
	function getValues( args ) {
		const target = targetOf( args.context || {} );
		const result = {};

		for ( const attribute of Object.keys( args.bindings ) ) {
			const binding = args.bindings[ attribute ];
			const field   = binding && binding.args ? binding.args.field : '';
			let shown     = labelOf( field );

			if ( target && fieldsByName[ field ] ) {
				const entry = args.select( store ).getEntry( target.kind, target.id, target.taxonomy );
				const value = entry && 'ready' === entry.status ? valueOf( entry.projection, field ) : null;

				shown = null === value ? shown : value;
			}

			result[ attribute ] = shown;
		}

		return result;
	}

	function toListItem( field ) {
		return { label: field.label, type: 'string', args: { field: field.name } };
	}

	function getFieldsList() {
		return data.fields.map( toListItem );
	}

	if ( 'function' === typeof api.blocks.registerBlockBindingsSource ) {
		const definition = {
			name: source,
			label: data.label,
			usesContext: contextNames,
			getValues: getValues,
			getFieldsList: getFieldsList
		};

		api.blocks.registerBlockBindingsSource( definition );
	}

	// ---------------------------------------------------------------- the field selector in the settings of a block

	function nextMetadata( metadata, attribute, field ) {
		const next     = Object.assign( {}, metadata || {} );
		const bindings = Object.assign( {}, next.bindings || {} );
		const existing = bindings[ attribute ];
		const own      = ! ! existing && existing.source === source;

		if ( '' === field ) {
			// Only an entry of this source is ever removed.
			if ( own ) {
				delete bindings[ attribute ];
			}
		} else if ( ! existing || own ) {
			bindings[ attribute ] = { source: source, args: { field: field } };
		}

		if ( 0 === Object.keys( bindings ).length ) {
			delete next.bindings;
		} else {
			next.bindings = bindings;
		}

		return 0 === Object.keys( next ).length ? undefined : next;
	}

	function makeChange( props, dispatch, attribute ) {
		return function ( field ) {
			dispatch.updateBlockAttributes( props.clientId, { metadata: nextMetadata( ( props.attributes || {} ).metadata, attribute, field ) } );
		};
	}

	function toOption( field ) {
		return { label: field.label, value: field.name };
	}

	function optionsFor( kind ) {
		const none = { label: text.none, value: '' };

		return [ none ].concat( data.fields.filter( makeKindFilter( kind ) ).map( toOption ) );
	}

	function makeKindFilter( kind ) {
		return function ( field ) {
			return field.kind === kind;
		};
	}

	function makeControl( props, dispatch, attribute, kind ) {
		const bindings = ( ( props.attributes || {} ).metadata || {} ).bindings || {};
		const existing = bindings[ attribute ];
		const label    = text.attributes[ attribute ] || attribute;

		// A binding of another source is shown as it is and is never changed here.
		if ( existing && existing.source !== source ) {
			return el( 'p', { key: attribute }, label + ': ' + text.other );
		}

		const field  = existing && existing.args ? existing.args.field : '';
		const select = { key: attribute, label: label, value: field || '', options: optionsFor( kind ), onChange: makeChange( props, dispatch, attribute ), __nextHasNoMarginBottom: true };

		return el( api.components.SelectControl, select );
	}

	function SeoPanel( props ) {
		const dispatch = api.data.useDispatch( 'core/block-editor' );
		const rules    = data.blocks[ props.name ] || {};
		const controls = Object.keys( rules ).map( makeRuleControl( props, dispatch, rules ) );
		const help     = el( 'p', { key: 'help' }, text.help );
		const body     = el( api.components.PanelBody, { title: text.panel, initialOpen: false }, help, controls );

		return el( api.blockEditor.InspectorControls, null, body );
	}

	function makeRuleControl( props, dispatch, rules ) {
		return function ( attribute ) {
			return makeControl( props, dispatch, attribute, rules[ attribute ] );
		};
	}

	function withSelector( BlockEdit ) {
		return function ( props ) {
			if ( ! props.isSelected || ! data.blocks[ props.name ] ) {
				return el( BlockEdit, props );
			}

			return el( Fragment, null, el( BlockEdit, props ), el( SeoPanel, props ) );
		};
	}

	const enhance = api.compose.createHigherOrderComponent( withSelector, 'withMagneroSeoBindings' );

	api.hooks.addFilter( 'editor.BlockEdit', 'magnero-seo/bindings', enhance );
}() );
