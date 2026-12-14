<?php
/**
 * Post types and taxonomies that carry Magnero SEO data.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress;

/**
 * Which post types and taxonomies carry Magnero SEO data: the ones that have a public front end and an
 * admin UI. Both lists can be narrowed or extended with the "magneroseo_supported_post_types" and
 * "magneroseo_supported_taxonomies" filters.
 */
final class ObjectSupport {

	/**
	 * The post types that carry Magnero SEO data.
	 *
	 * @return string[]
	 */
	public function post_types(): array {
		$types = array_values(
			get_post_types(
				array(
					'public'  => true,
					'show_ui' => true,
				),
				'names'
			)
		);

		/**
		 * Filters the post types that support Magnero SEO data.
		 *
		 * @param list<string> $types Post type slugs.
		 */
		$types = apply_filters( 'magneroseo_supported_post_types', $types );

		return $this->registered( is_array( $types ) ? $types : array(), 'post_type_exists' );
	}

	/**
	 * The taxonomies that carry Magnero SEO data.
	 *
	 * @return string[]
	 */
	public function taxonomies(): array {
		$taxonomies = array_values(
			get_taxonomies(
				array(
					'public'  => true,
					'show_ui' => true,
				),
				'names'
			)
		);

		/**
		 * Filters the taxonomies that support Magnero SEO data.
		 *
		 * @param list<string> $taxonomies Taxonomy slugs.
		 */
		$taxonomies = apply_filters( 'magneroseo_supported_taxonomies', $taxonomies );

		return $this->registered( is_array( $taxonomies ) ? $taxonomies : array(), 'taxonomy_exists' );
	}

	/**
	 * Whether a post type carries Magnero SEO data.
	 *
	 * @param string $post_type Post type slug.
	 */
	public function supports_post_type( string $post_type ): bool {
		return in_array( $post_type, $this->post_types(), true );
	}

	/**
	 * Whether a taxonomy carries Magnero SEO data.
	 *
	 * @param string $taxonomy Taxonomy slug.
	 */
	public function supports_taxonomy( string $taxonomy ): bool {
		return in_array( $taxonomy, $this->taxonomies(), true );
	}

	/**
	 * Keeps the unique slugs that exist.
	 *
	 * @param array<array-key, mixed> $slugs  Candidate slugs.
	 * @param callable(string): bool  $exists Existence check for one slug.
	 * @return string[]
	 */
	private function registered( array $slugs, callable $exists ): array {
		$valid = array();

		foreach ( $slugs as $slug ) {
			if ( is_string( $slug ) && $exists( $slug ) && ! in_array( $slug, $valid, true ) ) {
				$valid[] = $slug;
			}
		}

		return $valid;
	}
}
