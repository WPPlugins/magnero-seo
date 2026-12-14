<?php
/**
 * What an administrator chose for the ads.txt file.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AdsTxt;

use MagneroSEO\Domain\Tracking\Document;
use MagneroSEO\Domain\Tracking\Shape;

/**
 * The versioned document of the choices, as plain data: the switch (OFF until somebody turns it on) and the lines that are added to the one Google line (Lines: already in their canonical spelling). The Google line itself
 * is not stored: it is made from the AdSense publisher ID that the visitor measurement keeps, at the moment the file is asked for, so a changed ID can never leave an old line behind.
 *
 * Every change makes the revision grow by one, so a form that was opened on an older revision is refused; every writer also names the exact stored text it is based on (the store). A stored value that is not exactly what
 * to_array() writes (another version, another shape, text that Lines would not give back unchanged, text that is too large) is not a Settings: from_stored() answers null and the caller keeps what is stored and refuses
 * to replace it.
 */
final class Settings implements Document {

	/**
	 * The version of the document.
	 */
	public const VERSION = 1;

	/**
	 * Creates the value; defaults() and from_stored() are the way in.
	 *
	 * @param int    $revision The revision.
	 * @param bool   $enabled  The switch.
	 * @param string $extra    The added lines, in their canonical spelling.
	 */
	private function __construct(
		private readonly int $revision,
		private readonly bool $enabled,
		private readonly string $extra,
	) {
	}

	/**
	 * The settings of a site that chose nothing: off, no added line.
	 */
	public static function defaults(): self {
		return new self( 0, false, '' );
	}

	/**
	 * Reads a stored document; null when it is not exactly what to_array() writes.
	 *
	 * @param array<array-key, mixed> $document The decoded document.
	 */
	public static function from_stored( array $document ): ?self {
		if ( ! Shape::exact( $document, array( 'version', 'revision', 'enabled', 'extra' ) ) || self::VERSION !== $document['version'] ) {
			return null;
		}

		if ( ! Shape::whole( $document['revision'], 0, 2147483647 ) || ! is_bool( $document['enabled'] ) || ! is_string( $document['extra'] ) ) {
			return null;
		}

		$lines = Lines::parse( $document['extra'] );

		if ( ! $lines['ok'] || $lines['text'] !== $document['extra'] ) {
			return null;
		}

		return new self( $document['revision'], $document['enabled'], $document['extra'] );
	}

	/**
	 * The document that is stored.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'version'  => self::VERSION,
			'revision' => $this->revision,
			'enabled'  => $this->enabled,
			'extra'    => $this->extra,
		);
	}

	/**
	 * The revision.
	 */
	public function revision(): int {
		return $this->revision;
	}

	/**
	 * The switch.
	 */
	public function enabled(): bool {
		return $this->enabled;
	}

	/**
	 * The added lines, in their canonical spelling (an empty text for none).
	 */
	public function extra(): string {
		return $this->extra;
	}

	/**
	 * Whether another value holds exactly the same choices (the revision is not a choice).
	 *
	 * @param self $other The other settings.
	 */
	public function same_choices( self $other ): bool {
		return $this->enabled === $other->enabled && $this->extra === $other->extra;
	}

	/**
	 * The settings with other choices, one revision further. The text has to be one that Lines gave back (its canonical spelling); anything else is null.
	 *
	 * @param bool   $enabled The switch.
	 * @param string $extra   The added lines as Lines::parse() returned them.
	 */
	public function with_choices( bool $enabled, string $extra ): ?self {
		$lines = Lines::parse( $extra );

		return $lines['ok'] && $lines['text'] === $extra ? new self( $this->revision + 1, $enabled, $extra ) : null;
	}

	/**
	 * The same choices with the revision that follows the revision of the settings a write was based on.
	 *
	 * @param self $base The settings the change was based on.
	 */
	public function settled( self $base ): self {
		return new self( $base->revision + 1, $this->enabled, $this->extra );
	}
}
