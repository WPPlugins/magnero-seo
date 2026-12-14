/**
 * The "Google index" box of the block editor: the last stored URL Inspection verdict of the post being edited, and one button that inspects it now through the existing inspection flow.
 *
 * A PluginDocumentSettingPanel (the document sidebar of the editor) written without a build step from the packages WordPress ships (wp.plugins, wp.editor, wp.element, wp.components, wp.i18n,
 * wp.apiFetch, wp.data). It reads one route (GET index-status/{id}: a stored read, nothing is asked of Google and nothing is written) and, only when the person presses the button, posts to
 * index-status/{id}/inspect. It shows exactly what the server answered: the status word, the reason Google gave, the time of the last crawl and the time of the result; "Not inspected" when there is
 * no stored result, and the server's own sentence when the box cannot show anything (not connected, switched off, no right). The result is the version of the page Google has INDEXED: it is no live
 * test and no request to index, and the box says so. It never builds HTML from the answer (every text is a text node) and links only to an https address of search.google.com.
 *
 * The data it needs is window.magneroSeoIndexStatus = { route, postId }, printed by the PHP loader (IndexStatusAssets). Without it, or without the packages above, it does nothing.
 *
 * @package MagneroSEO
 */
( function ( wpGlobal ) {
	'use strict';

	var cfg = wpGlobal.magneroSeoIndexStatus;

	if ( ! cfg || ! cfg.route || ! wpGlobal.wp || ! wpGlobal.wp.plugins || ! wpGlobal.wp.element || ! wpGlobal.wp.i18n || ! wpGlobal.wp.apiFetch || ! wpGlobal.wp.components || ! wpGlobal.wp.data ) {
		return;
	}

	var wpx = wpGlobal.wp;
	var Panel = ( wpx.editor && wpx.editor.PluginDocumentSettingPanel ) || ( wpx.editPost && wpx.editPost.PluginDocumentSettingPanel );

	if ( ! Panel ) {
		return;
	}

	var el = wpx.element.createElement;
	var useState = wpx.element.useState;
	var useEffect = wpx.element.useEffect;
	var __ = wpx.i18n.__;
	var apiFetch = wpx.apiFetch;
	var Button = wpx.components.Button;
	var Spinner = wpx.components.Spinner;
	var useSelect = wpx.data.useSelect;

	/**
	 * The words of a status, as the post list column says them.
	 *
	 * @param {string} status One of indexed, indexed_with_issues, not_indexed, unknown.
	 * @return {string} The label.
	 */
	function label( status ) {
		if ( 'indexed' === status ) {
			return __( 'Indexed', 'magnero-seo' );
		}

		if ( 'indexed_with_issues' === status ) {
			return __( 'Indexed with issues', 'magnero-seo' );
		}

		if ( 'not_indexed' === status ) {
			return __( 'Not indexed', 'magnero-seo' );
		}

		return __( 'Unknown', 'magnero-seo' );
	}

	/**
	 * A time (seconds) as a date and a time in the language of the browser; the empty text for no time.
	 *
	 * @param {number} seconds Unix time.
	 * @return {string} The text.
	 */
	function when( seconds ) {
		if ( 'number' !== typeof seconds || seconds < 1 ) {
			return '';
		}

		try {
			return new Date( seconds * 1000 ).toLocaleString();
		} catch ( e ) {
			return '';
		}
	}

	/**
	 * The sentence of a failed request: the server's own message when it sent one.
	 *
	 * @param {*} error What apiFetch rejected with.
	 * @return {string} The sentence.
	 */
	function errorText( error ) {
		return error && 'string' === typeof error.message && '' !== error.message ? error.message : __( 'The request failed.', 'magnero-seo' );
	}

	/**
	 * One line of the box: a name and its value.
	 *
	 * @param {string} name  The name.
	 * @param {string} value The value.
	 * @return {Object} The element.
	 */
	function line( name, value ) {
		return el( 'p', { className: 'magneroseo-index-line', style: { margin: '0 0 6px' } }, el( 'strong', null, name + ': ' ), value );
	}

	function IndexBox() {
		var state = useState( { loading: true, data: null, error: '', note: '' } );
		var view = state[ 0 ];
		var setView = state[ 1 ];
		var busyState = useState( false );
		var busy = busyState[ 0 ];
		var setBusy = busyState[ 1 ];
		var postStatus = useSelect( function ( select ) {
			var editor = select( 'core/editor' );

			return editor && editor.getEditedPostAttribute ? editor.getEditedPostAttribute( 'status' ) : '';
		}, [] );

		function load() {
			apiFetch( { path: cfg.route } ).then(
				function ( data ) {
					setView( { loading: false, data: data, error: '', note: '' } );
				},
				function ( error ) {
					setView( { loading: false, data: null, error: errorText( error ), note: '' } );
				}
			);
		}

		useEffect( load, [] );

		function inspect() {
			setBusy( true );
			apiFetch( { path: cfg.route + '/inspect', method: 'POST' } ).then(
				function ( data ) {
					setBusy( false );
					setView( {
						loading: false,
						data: data,
						error: '',
						note: data && data.queued ? __( 'The inspection was queued. The result appears here after the queue has run it; reload to see it.', 'magnero-seo' ) : __( 'The page was inspected.', 'magnero-seo' ),
					} );
				},
				function ( error ) {
					setBusy( false );
					setView( { loading: false, data: view.data, error: errorText( error ), note: '' } );
				}
			);
		}

		var children = [];
		var data = view.data;

		if ( view.loading ) {
			children.push( el( Spinner, { key: 'spin' } ) );
		}

		if ( '' !== view.error ) {
			children.push( el( 'p', { key: 'error', role: 'alert' }, view.error ) );
		}

		if ( '' !== view.note ) {
			children.push( el( 'p', { key: 'note', role: 'status' }, view.note ) );
		}

		if ( data && false === data.available ) {
			children.push( el( 'p', { key: 'na' }, data.message || __( 'The Google index status is not available.', 'magnero-seo' ) ) );
		} else if ( data && data.available ) {
			if ( data.inspected && data.status ) {
				var s = data.status;
				var crawl = when( s.last_crawl );

				children.push(
					el(
						'div',
						{ key: 'result' },
						line( __( 'Status', 'magnero-seo' ), label( s.status ) ),
						s.coverage ? line( __( 'Reason', 'magnero-seo' ), s.coverage ) : null,
						line( __( 'Last crawl', 'magnero-seo' ), '' !== crawl ? crawl : __( 'not known', 'magnero-seo' ) ),
						line( __( 'Checked', 'magnero-seo' ), when( s.observed_at ) + ( s.stale ? ' (' + __( 'old result', 'magnero-seo' ) + ')' : '' ) ),
						s.link && 0 === s.link.indexOf( 'https://search.google.com/' ) ? el( 'p', { style: { margin: '0 0 6px' } }, el( 'a', { href: s.link, target: '_blank', rel: 'noopener noreferrer' }, __( 'Open in Search Console', 'magnero-seo' ) ) ) : null
					)
				);
			} else {
				children.push( el( 'p', { key: 'none' }, __( 'Not inspected', 'magnero-seo' ) ) );
			}

			children.push( el( 'p', { key: 'help', className: 'description', style: { margin: '0 0 8px' } }, __( 'This is the version of the page Google has indexed at the time of the check. It is not a live test and not a request to index.', 'magnero-seo' ) ) );

			var cannot = 'publish' !== postStatus;

			children.push( el( Button, { key: 'go', variant: 'secondary', isBusy: busy, disabled: busy || cannot, onClick: inspect }, __( 'Inspect now', 'magnero-seo' ) ) );

			if ( cannot ) {
				children.push( el( 'p', { key: 'draft', className: 'description' }, __( 'Only a published page can be inspected.', 'magnero-seo' ) ) );
			}
		}

		return el( Panel, { name: 'magnero-seo-google-index', title: __( 'Google index', 'magnero-seo' ), className: 'magneroseo-index-status' }, children );
	}

	wpx.plugins.registerPlugin( 'magnero-seo-google-index', { render: IndexBox } );
}( window ) );
