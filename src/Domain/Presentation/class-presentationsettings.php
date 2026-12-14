<?php
/**
 * The settings document of the public SEO projection.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Presentation;

use MagneroSEO\Domain\Issue;

/**
 * The versioned document that holds the four switches of the public SEO projection (the option that the register of owned data names for it): the module itself, the
 * public REST route that gives the head of an address of this site, the separately authorized preview route, and the block bindings source that lets a block show a
 * value of the projection. It is complete and canonical: every key is always there, in one fixed order, so the same settings are always the same bytes (the stored text is
 * compared byte for byte by the store).
 *
 * Everything is off until an owner says otherwise. A switch of a feature only counts while the master switch of the module is on (see rest_on(), preview_on() and
 * blocks_on()), and none of them switches anything else on: the metadata, social and schema switches of the site settings stay what they are, and a projection only
 * describes the parts that are on there. No setting here changes what a page prints; the projection reads the same settings and the same decisions the head output reads.
 *
 * Reading a stored value is strict and closed: a document of a newer version, a document with an unknown key, a wrong type or a value that is not exactly what this class
 * writes is NEWER or INVALID; nothing is used from it and it is never replaced (the store answers BLOCKED to a write). Nothing is repaired or guessed. A change is made only
 * by with_patch(), which reads the WHOLE patch before it changes anything: a patch with one refused value returns the issues of all of them and no settings. null puts a
 * switch back to its default.
 */
final class PresentationSettings {

	/**
	 * The format of the document.
	 */
	public const VERSION = 1;

	/**
	 * Nothing is stored.
	 */
	public const ABSENT = 'absent';

	/**
	 * A document of this version that this class reads exactly.
	 */
	public const CURRENT = 'current';

	/**
	 * A document of a newer version.
	 */
	public const NEWER = 'newer';

	/**
	 * Something else: not a document of this class.
	 */
	public const INVALID = 'invalid';

	/**
	 * The switches, in the order they are stored and shown.
	 */
	public const SWITCHES = array( 'enabled', 'rest', 'preview', 'blocks' );

	/**
	 * Creates the settings from a complete document; defaults(), from_document() and with_patch() are the way in.
	 *
	 * @param array<string, int|bool> $data A complete, canonical document.
	 */
	private function __construct( private readonly array $data ) {
	}

	/**
	 * The settings of a site that never chose anything: everything is off.
	 */
	public static function defaults(): self {
		return new self(
			array(
				'v'       => self::VERSION,
				'enabled' => false,
				'rest'    => false,
				'preview' => false,
				'blocks'  => false,
			)
		);
	}

	/**
	 * What a stored value is for this build.
	 *
	 * @param mixed $document The decoded stored document, null when nothing is stored.
	 * @return string One of ABSENT, CURRENT, NEWER, INVALID.
	 */
	public static function inspect( mixed $document ): string {
		if ( null === $document ) {
			return self::ABSENT;
		}

		if ( ! is_array( $document ) ) {
			return self::INVALID;
		}

		$version = $document['v'] ?? null;

		if ( is_int( $version ) && $version > self::VERSION ) {
			return self::NEWER;
		}

		return null === self::from_document( $document ) ? self::INVALID : self::CURRENT;
	}

	/**
	 * The settings a stored document states, null when it is not exactly a document of this version: the same document that to_array() makes, key for key and in the same
	 * order.
	 *
	 * @param array<array-key, mixed> $document The decoded stored document.
	 */
	public static function from_document( array $document ): ?self {
		if ( self::VERSION !== ( $document['v'] ?? null ) ) {
			return null;
		}

		$patch = $document;

		unset( $patch['v'] );

		$applied = self::defaults()->with_patch( $patch );

		if ( null === $applied['settings'] || array() !== $applied['issues'] || $applied['settings']->to_array() !== $document ) {
			return null;
		}

		return $applied['settings'];
	}

	/**
	 * The complete document.
	 *
	 * @return array<string, int|bool>
	 */
	public function to_array(): array {
		return $this->data;
	}

	/**
	 * Whether the module is switched on.
	 */
	public function enabled(): bool {
		return true === $this->data['enabled'];
	}

	/**
	 * Whether the public route is chosen (it only counts while the module is on, see rest_on()).
	 */
	public function rest(): bool {
		return true === $this->data['rest'];
	}

	/**
	 * Whether the preview route is chosen (it only counts while the module is on, see preview_on()).
	 */
	public function preview(): bool {
		return true === $this->data['preview'];
	}

	/**
	 * Whether the block bindings source is chosen (it only counts while the module is on, see blocks_on()).
	 */
	public function blocks(): bool {
		return true === $this->data['blocks'];
	}

	/**
	 * Whether the public route exists: the module is on and the route is chosen.
	 */
	public function rest_on(): bool {
		return $this->enabled() && $this->rest();
	}

	/**
	 * Whether the preview route exists: the module is on and the preview is chosen.
	 */
	public function preview_on(): bool {
		return $this->enabled() && $this->preview();
	}

	/**
	 * Whether the block bindings source is registered: the module is on and the source is chosen.
	 */
	public function blocks_on(): bool {
		return $this->enabled() && $this->blocks();
	}

	/**
	 * Applies a patch to the settings. The whole patch is read first; one value that is refused refuses the patch, and then no settings are returned, so a bundle is never
	 * applied in part.
	 *
	 * @param array<array-key, mixed> $patch The switches to change: "enabled", "rest", "preview" and "blocks", each true, false or null (null is the default, off).
	 * @return array{settings: self|null, issues: list<Issue>} The new settings and no issue, or no settings and every issue that was found.
	 */
	public function with_patch( array $patch ): array {
		$data   = $this->data;
		$issues = array();

		foreach ( $patch as $key => $value ) {
			if ( ! is_string( $key ) || ! in_array( $key, self::SWITCHES, true ) ) {
				$issues[] = new Issue( (string) $key, 'unknown_key', sprintf( 'Unknown setting "%s".', (string) $key ) );

				continue;
			}

			if ( null === $value ) {
				$data[ $key ] = false;

				continue;
			}

			if ( ! is_bool( $value ) ) {
				$issues[] = new Issue( $key, 'invalid_type', sprintf( '"%s" must be true or false.', $key ) );

				continue;
			}

			$data[ $key ] = $value;
		}

		return array() === $issues ? array(
			'settings' => new self( $data ),
			'issues'   => array(),
		) : array(
			'settings' => null,
			'issues'   => $issues,
		);
	}
}
