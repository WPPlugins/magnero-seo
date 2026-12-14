<?php
/**
 * The allowlist that prebuilt admin HTML fragments are escaped with when they are printed.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

/**
 * The tags and attributes the admin screens of the plugin print: text and layout, tables, forms and their controls, links, images and inline SVG
 * charts. A fragment that was built from escaped parts elsewhere is printed through wp_kses( $html, Kses::admin() ), so the point of output escapes it
 * once more; nothing outside this list (a script, a style element, an event handler attribute) can pass.
 */
final class Kses {

	/**
	 * The attributes every allowed tag may carry: identity, layout, accessibility and data-* attributes (wp_kses accepts the data-* wildcard).
	 */
	private const GLOBAL_ATTRIBUTES = array(
		'class',
		'id',
		'style',
		'title',
		'role',
		'hidden',
		'lang',
		'dir',
		'tabindex',
		'data-*',
		'aria-atomic',
		'aria-busy',
		'aria-checked',
		'aria-colcount',
		'aria-colindex',
		'aria-controls',
		'aria-current',
		'aria-describedby',
		'aria-details',
		'aria-disabled',
		'aria-errormessage',
		'aria-expanded',
		'aria-haspopup',
		'aria-hidden',
		'aria-invalid',
		'aria-keyshortcuts',
		'aria-label',
		'aria-labelledby',
		'aria-level',
		'aria-live',
		'aria-modal',
		'aria-orientation',
		'aria-owns',
		'aria-posinset',
		'aria-pressed',
		'aria-readonly',
		'aria-relevant',
		'aria-required',
		'aria-roledescription',
		'aria-rowcount',
		'aria-rowindex',
		'aria-selected',
		'aria-setsize',
		'aria-sort',
		'aria-valuemax',
		'aria-valuemin',
		'aria-valuenow',
		'aria-valuetext',
	);

	/**
	 * The tags, each with the attributes it may carry on top of the global ones.
	 */
	private const TAGS = array(
		'a'          => array( 'href', 'target', 'rel', 'download', 'hreflang' ),
		'abbr'       => array(),
		'article'    => array(),
		'aside'      => array(),
		'b'          => array(),
		'br'         => array(),
		'button'     => array( 'type', 'name', 'value', 'disabled', 'form', 'formaction', 'formmethod', 'formnovalidate', 'popovertarget' ),
		'caption'    => array(),
		'code'       => array(),
		'col'        => array( 'span' ),
		'colgroup'   => array( 'span' ),
		'dd'         => array(),
		'del'        => array(),
		'details'    => array( 'open', 'name' ),
		'div'        => array(),
		'dl'         => array(),
		'dt'         => array(),
		'em'         => array(),
		'fieldset'   => array( 'disabled', 'form', 'name' ),
		'figcaption' => array(),
		'figure'     => array(),
		'footer'     => array(),
		'form'       => array( 'action', 'method', 'novalidate', 'target', 'enctype', 'accept-charset', 'autocomplete', 'name' ),
		'h1'         => array(),
		'h2'         => array(),
		'h3'         => array(),
		'h4'         => array(),
		'h5'         => array(),
		'h6'         => array(),
		'header'     => array(),
		'hr'         => array(),
		'i'          => array(),
		'img'        => array( 'src', 'alt', 'width', 'height', 'loading', 'decoding', 'srcset', 'sizes' ),
		'input'      => array( 'type', 'name', 'value', 'checked', 'disabled', 'readonly', 'required', 'placeholder', 'min', 'max', 'step', 'pattern', 'maxlength', 'minlength', 'size', 'autocomplete', 'form', 'list', 'accept', 'multiple', 'inputmode', 'spellcheck' ),
		'ins'        => array(),
		'kbd'        => array(),
		'label'      => array( 'for' ),
		'legend'     => array(),
		'li'         => array( 'value' ),
		'main'       => array(),
		'mark'       => array(),
		'meter'      => array( 'value', 'min', 'max', 'low', 'high', 'optimum' ),
		'nav'        => array(),
		'ol'         => array( 'start', 'reversed', 'type' ),
		'optgroup'   => array( 'label', 'disabled' ),
		'option'     => array( 'value', 'selected', 'disabled', 'label' ),
		'output'     => array( 'for', 'name', 'form' ),
		'p'          => array(),
		'pre'        => array(),
		'progress'   => array( 'value', 'max' ),
		'q'          => array( 'cite' ),
		's'          => array(),
		'section'    => array(),
		'select'     => array( 'name', 'multiple', 'disabled', 'required', 'form', 'size', 'autocomplete' ),
		'small'      => array(),
		'span'       => array(),
		'strong'     => array(),
		'sub'        => array(),
		'summary'    => array(),
		'sup'        => array(),
		'table'      => array(),
		'tbody'      => array(),
		'td'         => array( 'colspan', 'rowspan', 'headers' ),
		'textarea'   => array( 'name', 'rows', 'cols', 'disabled', 'readonly', 'required', 'placeholder', 'maxlength', 'minlength', 'form', 'spellcheck', 'wrap', 'autocomplete' ),
		'tfoot'      => array(),
		'th'         => array( 'colspan', 'rowspan', 'headers', 'scope', 'abbr' ),
		'thead'      => array(),
		'time'       => array( 'datetime' ),
		'tr'         => array(),
		'u'          => array(),
		'ul'         => array(),
		'var'        => array(),
		'svg'        => array( 'viewbox', 'width', 'height', 'xmlns', 'focusable', 'preserveaspectratio', 'fill', 'stroke', 'stroke-width' ),
		'g'          => array( 'transform', 'fill', 'stroke', 'stroke-width', 'opacity' ),
		'path'       => array( 'd', 'fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'stroke-dasharray', 'fill-rule', 'clip-rule', 'opacity', 'vector-effect', 'transform' ),
		'circle'     => array( 'cx', 'cy', 'r', 'fill', 'stroke', 'stroke-width', 'opacity' ),
		'ellipse'    => array( 'cx', 'cy', 'rx', 'ry', 'fill', 'stroke', 'stroke-width', 'opacity' ),
		'rect'       => array( 'x', 'y', 'width', 'height', 'rx', 'ry', 'fill', 'stroke', 'stroke-width', 'opacity' ),
		'line'       => array( 'x1', 'y1', 'x2', 'y2', 'stroke', 'stroke-width', 'stroke-dasharray', 'stroke-linecap', 'opacity', 'vector-effect' ),
		'polyline'   => array( 'points', 'fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'opacity', 'vector-effect' ),
		'polygon'    => array( 'points', 'fill', 'stroke', 'stroke-width', 'opacity' ),
		'text'       => array( 'x', 'y', 'dx', 'dy', 'text-anchor', 'dominant-baseline', 'font-size', 'font-weight', 'fill', 'transform' ),
		'tspan'      => array( 'x', 'y', 'dx', 'dy', 'text-anchor', 'font-weight', 'fill' ),
		'title'      => array(),
		'desc'       => array(),
		'defs'       => array(),
	);

	/**
	 * The meta and link tags the plugin prints into the head of a public page, with exactly the attributes HeadOutput::render() writes. No script:
	 * JSON-LD is printed through wp_json_encode() at its point of output instead.
	 */
	private const HEAD = array(
		'meta' => array(
			'name'     => true,
			'property' => true,
			'content'  => true,
		),
		'link' => array(
			'rel'  => true,
			'href' => true,
		),
	);

	/**
	 * The allowlist of the head of a public page, for wp_kses().
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function head(): array {
		return self::HEAD;
	}

	/**
	 * The allowlist in the form wp_kses() takes.
	 *
	 * @var array<string, array<string, bool>>|null
	 */
	private static ?array $admin = null;

	/**
	 * The allowlist of the admin screens, for wp_kses().
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function admin(): array {
		if ( null === self::$admin ) {
			$global      = array_fill_keys( self::GLOBAL_ATTRIBUTES, true );
			self::$admin = array();

			foreach ( self::TAGS as $tag => $attributes ) {
				self::$admin[ $tag ] = array_fill_keys( $attributes, true ) + $global;
			}
		}

		return self::$admin;
	}
}
