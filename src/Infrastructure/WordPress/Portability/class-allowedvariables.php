<?php
/**
 * The template variables of the registered ACF mappings that the paths of the portability family may let a template use.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use Throwable;

/**
 * One answer for every way a title or a description template comes in (a CSV file, a bulk edit, a restore or a rollback of a revision, an import): the names of the variables that the
 * CURRENT settings register, asked again every time (nothing is kept), and narrowed to the post type of the object when the object is named. A term takes none. It reads the settings
 * only; it never reads a field, a post meta row or a value of ACF, and a field value is never part of anything the family exports, plans or journals.
 *
 * The wide list (all()) is for a reader that does not yet know the object (a CSV file names an object by its ID and not by its type); the precise one (for_object()) is for the write, which
 * judges the template again against the type of the very object it is about to change.
 */
final class AllowedVariables {

	/**
	 * Creates the answer over the settings of this site.
	 *
	 * @param SettingsRepository $settings The site settings.
	 */
	public function __construct( private readonly SettingsRepository $settings ) {
	}

	/**
	 * The variable names that the text values of a list SPELL ("{acf_...}" with the exact shape of a variable name), once each, in order of appearance. It asks no registry: it is the shape of what
	 * is already stored (the value of an operation that was planned earlier, the earlier value an undo puts back), which is read the stored way, while a NEW value is judged against the registry.
	 *
	 * @param array<array-key, mixed> $values The values; only the texts are looked at.
	 * @return array<int, string>
	 */
	public static function shaped( array $values ): array {
		$names = array();

		foreach ( $values as $value ) {
			if ( is_string( $value ) && false !== preg_match_all( '/\{(acf_[a-z][a-z0-9_]{0,31})\}/', $value, $found ) ) {
				$names = array_merge( $names, $found[1] );
			}
		}

		return array_values( array_unique( $names ) );
	}

	/**
	 * Every registered variable name, whatever the content type.
	 *
	 * @return array<int, string>
	 */
	public function all(): array {
		try {
			return $this->settings->get()->acf_tokens();
		} catch ( Throwable ) {
			return array();
		}
	}

	/**
	 * The variable names a template of one object may use: those whose scope holds the post type of a post; none for a term and for an object that is not there.
	 *
	 * @param string $object_type Item::OBJECT_POST or Item::OBJECT_TERM.
	 * @param int    $object_id   The post or term ID.
	 * @return array<int, string>
	 */
	public function for_object( string $object_type, int $object_id ): array {
		if ( 'post' !== $object_type || $object_id < 1 ) {
			return array();
		}

		$type = get_post_type( $object_id );

		try {
			return is_string( $type ) ? $this->settings->get()->acf_tokens( $type ) : array();
		} catch ( Throwable ) {
			return array();
		}
	}
}
