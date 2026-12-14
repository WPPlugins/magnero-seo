/**
 * Magnero SEO: the full screen setup wizard.
 *
 * The wizard works without this script: every step is a page, every change a posted form. The script only adds three conveniences to the page it is
 * printed on: it moves the focus to the message of the last posted form (or, when there is none, to the heading of the step), so that a screen reader
 * starts where the page changed; it asks before a button that carries data-magneroseo-confirm submits its form (the restart of the guide); and it shows
 * the token buttons under a template field and puts the token at the caret of that field.
 *
 * On the identity step it also opens the media library of WordPress (wp.media, printed only on that step and only for a user who may upload files) for
 * the logo: choosing an image puts its ID in the hidden field of the form and shows the picture, Remove empties the field, and closing the library
 * without choosing changes nothing. The choice is only a field of the form: it is saved and checked like any other answer when the form is posted. Without
 * the media library the buttons stay hidden and the field keeps the logo it had.
 *
 * On the Google step a form that carries data-magneroseo-busy shows that it is working once it is submitted: its button says the words of the attribute and
 * a second submit of the same form is ignored until the page changes (a page restored from the history is reset). The form is still posted by the browser.
 *
 * On the Google step the radio of the choice "Verification codes" (it carries data-magneroseo-reveals, the id of the part it opens, aria-controls and aria-expanded)
 * shows that part when it is checked and hides it when another choice is checked, at once. Without the script the page prints the part open for the saved choice only.
 * Nothing is saved by the radio: the choice is saved with its own button.
 *
 * It builds no markup from text (no innerHTML), makes no request of its own (the media library makes its own) and keeps nothing in the browser. Every
 * function call fits on one line, the shape the PHP_CodeSniffer rules of the repository accept for JavaScript files.
 *
 * @package MagneroSEO
 */

( function () {
	'use strict';

	const root = document.querySelector( '.magneroseo-wizard' );

	if ( ! root ) {
		return;
	}

	function focusStart() {
		const notice = root.querySelector( '.magneroseo-wizard-notice' );
		const title  = document.getElementById( 'magneroseo-wizard-title' );
		const target = notice || title;

		if ( target ) {
			target.focus( { preventScroll: true } );
		}
	}

	function onConfirm( event ) {
		const button = event.target.closest( '[data-magneroseo-confirm]' );

		if ( button && ! window.confirm( button.getAttribute( 'data-magneroseo-confirm' ) ) ) {
			event.preventDefault();
		}
	}

	function insertToken( field, token ) {
		const start = 'number' === typeof field.selectionStart ? field.selectionStart : field.value.length;
		const end   = 'number' === typeof field.selectionEnd ? field.selectionEnd : start;

		field.setRangeText( token, start, end, 'end' );
		field.focus();
	}

	function onToken( event ) {
		const button = event.target.closest( '[data-magneroseo-token]' );
		const bar    = button ? button.closest( '[data-magneroseo-tokens]' ) : null;
		const field  = bar ? document.getElementById( bar.getAttribute( 'data-magneroseo-tokens' ) ) : null;

		if ( field && ! field.disabled ) {
			event.preventDefault();
			insertToken( field, button.getAttribute( 'data-magneroseo-token' ) );
		}
	}

	function showBar( bar ) {
		bar.hidden = false;
	}

	function word( box, name ) {
		return box.getAttribute( 'data-magneroseo-logo-' + name ) || '';
	}

	function previewOf( item ) {
		const sizes = item.sizes || {};
		const size  = sizes.medium || sizes.thumbnail || sizes.full;

		return size && size.url ? size.url : item.url;
	}

	function paintLogo( box, item ) {
		const image  = box.querySelector( '[data-magneroseo-logo-image]' );
		const label  = box.querySelector( '[data-magneroseo-logo-label]' );
		const pick   = box.querySelector( '[data-magneroseo-logo-pick]' );
		const remove = box.querySelector( '[data-magneroseo-logo-remove]' );

		if ( image ) {
			image.hidden = ! item;

			if ( item ) {
				image.src = previewOf( item );
			} else {
				image.removeAttribute( 'src' );
			}
		}

		if ( label ) {
			label.textContent = item ? ( item.title || word( box, 'chosen' ).replace( '%d', String( item.id ) ) ) : word( box, 'none' );
			label.classList.remove( 'is-error' );
		}

		if ( pick ) {
			pick.textContent = item ? word( box, 'change' ) : word( box, 'choose' );
		}

		if ( remove ) {
			remove.hidden = ! item;
		}

		box.classList.toggle( 'has-image', Boolean( item ) );
	}

	function onLogoSelect( box, input, frame ) {
		return function () {
			const chosen = frame.state().get( 'selection' ).first();
			const item   = chosen ? chosen.toJSON() : null;

			// The library is limited to images; an item of another kind or without an ID is still ignored, and the field keeps what it had.
			if ( ! item || 'image' !== item.type || ! ( Number( item.id ) > 0 ) ) {
				return;
			}

			input.value = String( Number( item.id ) );
			paintLogo( box, item );
		};
	}

	function onLogoPick( box, input ) {
		let frame = null;

		return function () {
			if ( ! frame ) {
				frame = window.wp.media( { title: word( box, 'title' ), button: { text: word( box, 'use' ) }, library: { type: 'image' }, multiple: false } );
				frame.on( 'select', onLogoSelect( box, input, frame ) );
			}

			frame.open();
		};
	}

	function onLogoRemove( box, input ) {
		return function () {
			const pick = box.querySelector( '[data-magneroseo-logo-pick]' );

			input.value = '';
			paintLogo( box, null );

			if ( pick ) {
				pick.focus();
			}
		};
	}

	function bindLogo( box ) {
		const input  = document.getElementById( box.getAttribute( 'data-magneroseo-logo' ) );
		const ui     = box.querySelector( '[data-magneroseo-logo-ui]' );
		const pick   = box.querySelector( '[data-magneroseo-logo-pick]' );
		const remove = box.querySelector( '[data-magneroseo-logo-remove]' );

		if ( ! input || input.disabled || ! ui || ! pick || ! window.wp || 'function' !== typeof window.wp.media ) {
			return;
		}

		pick.addEventListener( 'click', onLogoPick( box, input ) );

		if ( remove ) {
			remove.addEventListener( 'click', onLogoRemove( box, input ) );
		}

		ui.hidden = false;
	}

	function onBusy( event ) {
		const form   = event.target.closest( 'form[data-magneroseo-busy]' );
		const button = form ? form.querySelector( 'button[type="submit"]' ) : null;

		if ( ! form ) {
			return;
		}

		if ( 'true' === form.getAttribute( 'aria-busy' ) ) {
			event.preventDefault();

			return;
		}

		form.setAttribute( 'aria-busy', 'true' );

		if ( button ) {
			button.setAttribute( 'data-magneroseo-idle', button.textContent );
			button.textContent = form.getAttribute( 'data-magneroseo-busy' );
			button.classList.add( 'is-busy' );
		}
	}

	function resetBusy( form ) {
		const button = form.querySelector( 'button[data-magneroseo-idle]' );

		form.removeAttribute( 'aria-busy' );

		if ( button ) {
			button.textContent = button.getAttribute( 'data-magneroseo-idle' );
			button.removeAttribute( 'data-magneroseo-idle' );
			button.classList.remove( 'is-busy' );
		}
	}

	function onPageShow( event ) {
		if ( event.persisted ) {
			root.querySelectorAll( 'form[aria-busy="true"]' ).forEach( resetBusy );
		}
	}

	function syncReveal( radio ) {
		const part = document.getElementById( radio.getAttribute( 'data-magneroseo-reveals' ) );

		radio.setAttribute( 'aria-expanded', radio.checked ? 'true' : 'false' );

		if ( part ) {
			part.hidden = ! radio.checked;
		}
	}

	function onSource( event ) {
		const input = event.target;
		const form  = input && 'function' === typeof input.closest ? input.closest( 'form' ) : null;

		if ( ! form || 'radio' !== input.type ) {
			return;
		}

		form.querySelectorAll( 'input[data-magneroseo-reveals]' ).forEach( syncReveal );
	}

	root.querySelectorAll( '[data-magneroseo-tokens]' ).forEach( showBar );
	root.querySelectorAll( '[data-magneroseo-logo]' ).forEach( bindLogo );
	root.addEventListener( 'click', onConfirm );
	root.addEventListener( 'click', onToken );
	root.addEventListener( 'submit', onBusy );
	root.addEventListener( 'change', onSource );

	if ( 'function' === typeof window.addEventListener ) {
		window.addEventListener( 'pageshow', onPageShow );
	}

	focusStart();
}() );
