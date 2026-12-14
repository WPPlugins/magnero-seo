<?php
/**
 * The closed list of the values a block may show from the public SEO projection.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Presentation;

/**
 * The nine fields of the block bindings source, by name, each with the kind of value it is (a text or an address), and where each one is read from: the public projection of the
 * page and nothing else. There is no arbitrary field key and no stored document behind a field: a field is the resolved value of the head (the title, the description, the
 * canonical address, the Open Graph and the Twitter texts and images) in the form the head gives it, so a block shows exactly what the head says and never an authored value that the
 * head would not use (a draft's, a noindex page's canonical, a value of a module that is off).
 *
 * A field has no value (null) when the module that owns it is off, when the page has no such value (no description, no social image, no canonical address on a noindex page), and
 * when the value is empty; the block source decides what a block shows then (see the block source: a missing value leaves the block's own content, a page that is not public
 * shows nothing at all). Pure.
 */
final class Fields {

	/**
	 * A value that is plain text.
	 */
	public const TEXT = 'text';

	/**
	 * A value that is an address.
	 */
	public const URL = 'url';

	/**
	 * The fields and the kind of value of each, in the order the editor offers them.
	 */
	public const KINDS = array(
		'title'               => self::TEXT,
		'description'         => self::TEXT,
		'canonical'           => self::URL,
		'og_title'            => self::TEXT,
		'og_description'      => self::TEXT,
		'og_image_url'        => self::URL,
		'twitter_title'       => self::TEXT,
		'twitter_description' => self::TEXT,
		'twitter_image_url'   => self::URL,
	);

	/**
	 * The names of the fields.
	 *
	 * @return list<string>
	 */
	public static function names(): array {
		return array_keys( self::KINDS );
	}

	/**
	 * The kind of value of a field, null for a name that is not a field.
	 *
	 * @param string $field The name.
	 */
	public static function kind( string $field ): ?string {
		return self::KINDS[ $field ] ?? null;
	}

	/**
	 * The value of a field in a projection, null when there is none.
	 *
	 * @param Projection $projection The projection of the page.
	 * @param string     $field      The name of the field.
	 */
	public static function value( Projection $projection, string $field ): ?string {
		$social  = $projection->social;
		$graph   = null === $social ? array() : $social['open_graph'];
		$twitter = null === $social ? array() : $social['twitter'];

		$value = match ( $field ) {
			'title' => $projection->title,
			'description' => $projection->description,
			'canonical' => $projection->canonical,
			'og_title' => $graph['title'] ?? null,
			'og_description' => $graph['description'] ?? null,
			'og_image_url' => $graph['image'] ?? null,
			'twitter_title' => $twitter['title'] ?? null,
			'twitter_description' => $twitter['description'] ?? null,
			'twitter_image_url' => $twitter['image'] ?? null,
			default => null,
		};

		return is_string( $value ) && '' !== $value ? $value : null;
	}
}
