<?php
/**
 * The values of the mapped ACF fields of one public post, for the template variables.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\CustomFields;

use MagneroSEO\Domain\CustomFields\Variables;
use MagneroSEO\Domain\Settings;

/**
 * The one explicit dependency of the outputs (the head context, the headless and preview contexts, the page facts of the advanced schema) that need the
 * plain text of mapped ACF fields. It asks the settings first and the typed reader only when a value can be wanted at all:
 *
 *  - the mapping switch is off: nothing is asked, no ACF function is called (the registry of the mappings may stay, so a template that uses a variable is
 *    kept; its variable simply has no value);
 *  - no mapping applies to the post type of the post: nothing is asked either;
 *  - otherwise the typed reader reads the post. The reader itself refuses a post that is not published, public and free of a password, a post type that is not
 *    public and viewable, a post that bbPress or a group keeps from an anonymous visitor (the same ObjectFacts that every other output uses; also for the posts a
 *    relationship field points to), and a field whose definition, type or applicable group does not match, before any value is read; a refused mapping has no entry here.
 *
 * This class and the reader add no cache of their own between two calls, and the settings (the switch and the mappings) are asked again every time. That is the
 * whole claim: ACF has request caches of its own, so how soon a change of a field made by other code in the same request becomes visible is not promised here.
 * The keys of the answer are the variable names ("acf_" and the alias) of the mappings of the post type that came back with a value; the values are plain text and
 * are data, never a template.
 */
final class Provider {

	/**
	 * The typed reader.
	 *
	 * @var Reader
	 */
	private Reader $reader;

	/**
	 * Holds the reader.
	 *
	 * @param Reader $reader The typed reader of the mapped fields.
	 */
	public function __construct( Reader $reader ) {
		$this->reader = $reader;
	}

	/**
	 * The provider over the installed WordPress and ACF. Nothing is called until a value is asked for.
	 */
	public static function wordpress(): self {
		return new self( new Reader( Api::wordpress() ) );
	}

	/**
	 * The plain text values of the mapped fields of a post, by variable name.
	 *
	 * @param Settings $settings  The settings (the switch and the mappings).
	 * @param int      $post_id   The post.
	 * @param string   $post_type The post type of that post.
	 *
	 * @return array<string, string>
	 */
	public function values( Settings $settings, int $post_id, string $post_type ): array {
		if ( ! $settings->acf_enabled() || $post_id < 1 || '' === $post_type ) {
			return array();
		}

		$mappings = $settings->acf_mappings();
		$applies  = $mappings->for_post_type( $post_type );

		if ( array() === $applies ) {
			return array();
		}

		$result = $this->reader->read( $mappings, $post_id );
		$values = array();

		foreach ( $applies as $mapping ) {
			$text = $result->values()->get( $mapping->alias() );

			if ( null !== $text ) {
				$values[ Variables::name( $mapping->alias() ) ] = $text;
			}
		}

		return $values;
	}
}
