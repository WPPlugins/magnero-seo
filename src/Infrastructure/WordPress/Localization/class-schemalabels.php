<?php
/**
 * The visible labels of the advanced schema types and fields, in the language of the person who sees them.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Localization;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The presentation of the plain English labels that Types gives the types, fields, groups and lists of the advanced schema (the same ones Types::label(), Types::fields() and Types::describe() return). This is a closed
 * dictionary for the trusted boundary where those labels are shown: it is not a validator of any registry, it parses and formats nothing, and no option, filter, cache, clock, file or locale switch is used.
 *
 * text() knows exactly 120 labels, byte for byte, and each has ONE literal text of the plugin domain in translated(), so the extractor and the catalog see it and nothing is ever handed to gettext as a variable. Any other
 * text (another case, an extra space, an empty text, a text from outside) comes back as it was, without gettext. The English of every label is what Types writes today; no stored type, field name or machine identifier is
 * renamed or read here, and the returned text is raw: the caller escapes it.
 *
 * types() makes a copy of the described types (the "types" list of Management::catalog(), one entry per Types::describe()) in which only the "label" of a type, of a field and of a list item is presented. It looks only
 * into "fields" and "item"; names, kinds, "of", "one_of", "any_of", limits, required flags and any other key or nested payload are copied as they are, and so are the keys and their order. An entry that does not have the shape
 * (not an array, a label that is not text, "fields" or "item" that are not arrays) is kept as data and not removed, reindexed or completed. The caller's array and the cached specs of Types are never changed.
 */
final class SchemaLabels {

	/**
	 * The label in the language of the moment, or the very text when it is not one of the 120 labels (then gettext is not asked).
	 *
	 * @param string $english The English label as Types writes it.
	 */
	public static function text( string $english ): string {
		return self::translated( $english ) ?? $english;
	}

	/**
	 * A copy of the described types with the visible label of every type, field and list item presented; everything else is as it was.
	 *
	 * @param array<array-key, mixed> $types The "types" of the catalog: a list of Types::describe() results.
	 * @return array<array-key, mixed>
	 */
	public static function types( array $types ): array {
		foreach ( $types as $key => $type ) {
			if ( is_array( $type ) ) {
				$types[ $key ] = self::node( $type );
			}
		}

		return $types;
	}

	/**
	 * One node of the description (a type, a field or an item) with its own label and, one level down, its fields and its item.
	 *
	 * @param array<array-key, mixed> $node The node.
	 * @return array<array-key, mixed>
	 */
	private static function node( array $node ): array {
		if ( isset( $node['label'] ) && is_string( $node['label'] ) ) {
			$node['label'] = self::text( $node['label'] );
		}

		if ( isset( $node['fields'] ) && is_array( $node['fields'] ) ) {
			foreach ( $node['fields'] as $key => $field ) {
				if ( is_array( $field ) ) {
					$node['fields'][ $key ] = self::node( $field );
				}
			}
		}

		if ( isset( $node['item'] ) && is_array( $node['item'] ) ) {
			$node['item'] = self::node( $node['item'] );
		}

		return $node;
	}

	/**
	 * The label through gettext: one literal text for each of the 120 labels, no placeholder and no sprintf, so whatever the catalog gives is shown. Null for a text that is not one of them.
	 *
	 * @param string $english The English label.
	 */
	private static function translated( string $english ): ?string {
		return match ( $english ) {
			'Address' => __( 'Address', 'magnero-seo' ),
			'Address of the application page' => __( 'Address of the application page', 'magnero-seo' ),
			'Address of the book page' => __( 'Address of the book page', 'magnero-seo' ),
			'Address of the course page' => __( 'Address of the course page', 'magnero-seo' ),
			'Address of the dataset page' => __( 'Address of the dataset page', 'magnero-seo' ),
			'Address of the embedded player' => __( 'Address of the embedded player', 'magnero-seo' ),
			'Address of the licence' => __( 'Address of the licence', 'magnero-seo' ),
			'Address of the logo' => __( 'Address of the logo', 'magnero-seo' ),
			'Address of the movie page' => __( 'Address of the movie page', 'magnero-seo' ),
			'Address of the offer' => __( 'Address of the offer', 'magnero-seo' ),
			'Address of the online event' => __( 'Address of the online event', 'magnero-seo' ),
			'Address of the place' => __( 'Address of the place', 'magnero-seo' ),
			'Address of the product page' => __( 'Address of the product page', 'magnero-seo' ),
			'Address of the step' => __( 'Address of the step', 'magnero-seo' ),
			'Address of the vehicle page' => __( 'Address of the vehicle page', 'magnero-seo' ),
			'Address of the video file' => __( 'Address of the video file', 'magnero-seo' ),
			'Amount' => __( 'Amount', 'magnero-seo' ),
			'Answer' => __( 'Answer', 'magnero-seo' ),
			'Attendance' => __( 'Attendance', 'magnero-seo' ),
			'Authors' => __( 'Authors', 'magnero-seo' ),
			'Availability' => __( 'Availability', 'magnero-seo' ),
			'Book' => __( 'Book', 'magnero-seo' ),
			'Brand' => __( 'Brand', 'magnero-seo' ),
			'Business type' => __( 'Business type', 'magnero-seo' ),
			'Car' => __( 'Car', 'magnero-seo' ),
			'Category' => __( 'Category', 'magnero-seo' ),
			'City or town' => __( 'City or town', 'magnero-seo' ),
			'Closes (HH:MM)' => __( 'Closes (HH:MM)', 'magnero-seo' ),
			'Cooking time (ISO 8601)' => __( 'Cooking time (ISO 8601)', 'magnero-seo' ),
			'Coordinates' => __( 'Coordinates', 'magnero-seo' ),
			'Country (two capital letters, e.g. TR)' => __( 'Country (two capital letters, e.g. TR)', 'magnero-seo' ),
			'Course' => __( 'Course', 'magnero-seo' ),
			'Course code' => __( 'Course code', 'magnero-seo' ),
			'Cuisine' => __( 'Cuisine', 'magnero-seo' ),
			'Currency' => __( 'Currency', 'magnero-seo' ),
			'Currency (ISO 4217, e.g. TRY)' => __( 'Currency (ISO 4217, e.g. TRY)', 'magnero-seo' ),
			'Dataset' => __( 'Dataset', 'magnero-seo' ),
			'Date created (YYYY-MM-DD)' => __( 'Date created (YYYY-MM-DD)', 'magnero-seo' ),
			'Date posted (YYYY-MM-DD)' => __( 'Date posted (YYYY-MM-DD)', 'magnero-seo' ),
			'Date published (YYYY-MM-DD)' => __( 'Date published (YYYY-MM-DD)', 'magnero-seo' ),
			'Day' => __( 'Day', 'magnero-seo' ),
			'Description' => __( 'Description', 'magnero-seo' ),
			'Directors' => __( 'Directors', 'magnero-seo' ),
			'Download address' => __( 'Download address', 'magnero-seo' ),
			'Downloads' => __( 'Downloads', 'magnero-seo' ),
			'Duration (ISO 8601, e.g. PT1H45M)' => __( 'Duration (ISO 8601, e.g. PT1H45M)', 'magnero-seo' ),
			'Duration (ISO 8601, e.g. PT2M30S)' => __( 'Duration (ISO 8601, e.g. PT2M30S)', 'magnero-seo' ),
			'Edition' => __( 'Edition', 'magnero-seo' ),
			'Employment type' => __( 'Employment type', 'magnero-seo' ),
			'End (YYYY-MM-DD or with time and zone)' => __( 'End (YYYY-MM-DD or with time and zone)', 'magnero-seo' ),
			'Event' => __( 'Event', 'magnero-seo' ),
			'FAQPage' => __( 'FAQPage', 'magnero-seo' ),
			'Fully remote job' => __( 'Fully remote job', 'magnero-seo' ),
			'Highest amount' => __( 'Highest amount', 'magnero-seo' ),
			'Hiring organization' => __( 'Hiring organization', 'magnero-seo' ),
			'HowTo' => __( 'HowTo', 'magnero-seo' ),
			'ISBN (10 or 13 digits, with a correct check digit)' => __( 'ISBN (10 or 13 digits, with a correct check digit)', 'magnero-seo' ),
			'Image addresses' => __( 'Image addresses', 'magnero-seo' ),
			'Image of the step' => __( 'Image of the step', 'magnero-seo' ),
			'Ingredients' => __( 'Ingredients', 'magnero-seo' ),
			'Instructions' => __( 'Instructions', 'magnero-seo' ),
			'Job location' => __( 'Job location', 'magnero-seo' ),
			'Job title' => __( 'Job title', 'magnero-seo' ),
			'JobPosting' => __( 'JobPosting', 'magnero-seo' ),
			'Keywords' => __( 'Keywords', 'magnero-seo' ),
			'Language tag (for example en or tr)' => __( 'Language tag (for example en or tr)', 'magnero-seo' ),
			'Latitude' => __( 'Latitude', 'magnero-seo' ),
			'LocalBusiness' => __( 'LocalBusiness', 'magnero-seo' ),
			'Longitude' => __( 'Longitude', 'magnero-seo' ),
			'Lowest amount' => __( 'Lowest amount', 'magnero-seo' ),
			'Manufacturer part number' => __( 'Manufacturer part number', 'magnero-seo' ),
			'Media type (for example text/csv)' => __( 'Media type (for example text/csv)', 'magnero-seo' ),
			'Model' => __( 'Model', 'magnero-seo' ),
			'Movie' => __( 'Movie', 'magnero-seo' ),
			'Name' => __( 'Name', 'magnero-seo' ),
			'Name of the page' => __( 'Name of the page', 'magnero-seo' ),
			'Name of the place' => __( 'Name of the place', 'magnero-seo' ),
			'Number of pages' => __( 'Number of pages', 'magnero-seo' ),
			'Offer' => __( 'Offer', 'magnero-seo' ),
			'Opening hours' => __( 'Opening hours', 'magnero-seo' ),
			'Opens (HH:MM)' => __( 'Opens (HH:MM)', 'magnero-seo' ),
			'Operating system' => __( 'Operating system', 'magnero-seo' ),
			'Organizer' => __( 'Organizer', 'magnero-seo' ),
			'Per' => __( 'Per', 'magnero-seo' ),
			'Postal code' => __( 'Postal code', 'magnero-seo' ),
			'Preparation time (ISO 8601, e.g. PT15M)' => __( 'Preparation time (ISO 8601, e.g. PT15M)', 'magnero-seo' ),
			'Price (a plain decimal such as 19.90)' => __( 'Price (a plain decimal such as 19.90)', 'magnero-seo' ),
			'Price range' => __( 'Price range', 'magnero-seo' ),
			'Price valid until (YYYY-MM-DD)' => __( 'Price valid until (YYYY-MM-DD)', 'magnero-seo' ),
			'Product' => __( 'Product', 'magnero-seo' ),
			'Provider' => __( 'Provider', 'magnero-seo' ),
			'Publisher' => __( 'Publisher', 'magnero-seo' ),
			'Question' => __( 'Question', 'magnero-seo' ),
			'Questions' => __( 'Questions', 'magnero-seo' ),
			'Recipe' => __( 'Recipe', 'magnero-seo' ),
			'Region or state' => __( 'Region or state', 'magnero-seo' ),
			'SKU' => __( 'SKU', 'magnero-seo' ),
			'Salary' => __( 'Salary', 'magnero-seo' ),
			'SoftwareApplication' => __( 'SoftwareApplication', 'magnero-seo' ),
			'Start (YYYY-MM-DD or with time and zone)' => __( 'Start (YYYY-MM-DD or with time and zone)', 'magnero-seo' ),
			'Status' => __( 'Status', 'magnero-seo' ),
			'Step text' => __( 'Step text', 'magnero-seo' ),
			'Step title' => __( 'Step title', 'magnero-seo' ),
			'Steps' => __( 'Steps', 'magnero-seo' ),
			'Street address' => __( 'Street address', 'magnero-seo' ),
			'Supplies' => __( 'Supplies', 'magnero-seo' ),
			'Telephone' => __( 'Telephone', 'magnero-seo' ),
			'The organization of the site identity' => __( 'The organization of the site identity', 'magnero-seo' ),
			'Thumbnail addresses' => __( 'Thumbnail addresses', 'magnero-seo' ),
			'Title' => __( 'Title', 'magnero-seo' ),
			'Tools' => __( 'Tools', 'magnero-seo' ),
			'Total time (ISO 8601)' => __( 'Total time (ISO 8601)', 'magnero-seo' ),
			'Total time (ISO 8601, e.g. PT30M)' => __( 'Total time (ISO 8601, e.g. PT30M)', 'magnero-seo' ),
			'Upload date (YYYY-MM-DD or with time and zone)' => __( 'Upload date (YYYY-MM-DD or with time and zone)', 'magnero-seo' ),
			'VIN (17 characters; never made up)' => __( 'VIN (17 characters; never made up)', 'magnero-seo' ),
			'Valid through (YYYY-MM-DD or with time and zone)' => __( 'Valid through (YYYY-MM-DD or with time and zone)', 'magnero-seo' ),
			'Version' => __( 'Version', 'magnero-seo' ),
			'VideoObject' => __( 'VideoObject', 'magnero-seo' ),
			'Website' => __( 'Website', 'magnero-seo' ),
			'Yield' => __( 'Yield', 'magnero-seo' ),
			default => null,
		};
	}
}
