<?php
/**
 * The fixed registry of the advanced schema types and their fields.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Schema\Advanced;

use MagneroSEO\Domain\Local\BusinessTypes;

/**
 * The closed list of the fourteen types an entry can have, with the fields of each: Product, LocalBusiness, FAQPage, HowTo, Recipe, VideoObject, Event,
 * JobPosting, Course, Book, SoftwareApplication, Car, Dataset and Movie. A type that is not listed here, and a field that a type does not list, does not
 * exist: nothing in the family takes a type name, a property name or a piece of JSON from outside this table. Pure data; no WordPress call.
 *
 * The minimums are the product's own local rules (docs/SCHEMA_IMPLEMENTATION_NOTES.md), not the required properties of any search engine, and an entry
 * that meets them promises no search appearance of any kind. A field is written with the name schema.org gives the property, so the stored entry, the
 * form, the tool input and the node read alike.
 *
 * A field spec is an array with: "name", "kind" (a kind of Values, "list" or "object"), "label", "required", the rules of its kind ("max", "min", "of"),
 * for a list "item" (one spec without a name) and "min_items" and "max_items", for an object "fields" (the specs of its members), and "help". Inside an
 * object "required" means "required once the object is given at all". A type has a "label", the "scx" row of the acceptance table, "content" (the
 * entry states content that has to be visible on the page: FAQ questions, steps, ingredients), "automatic" ("product" or "local" when a shop or local
 * module can write the same entity itself), "visible" (which texts are compared with the page), "any" (groups of fields of which at least one is
 * needed) and "fields".
 *
 * Bounds worth knowing: 50 questions, 50 steps, 50 instructions, 100 ingredients, 10 images, 20 keywords, 14 opening hour lines, 10 downloads, 10 authors.
 */
final class Types {

	/**
	 * The types, in the order they are offered.
	 */
	public const NAMES = array( 'Product', 'LocalBusiness', 'FAQPage', 'HowTo', 'Recipe', 'VideoObject', 'Event', 'JobPosting', 'Course', 'Book', 'SoftwareApplication', 'Car', 'Dataset', 'Movie' );

	/**
	 * The statuses an event may state, as the words of schema.org EventStatusType.
	 */
	public const EVENT_STATUS = array( 'EventScheduled', 'EventCancelled', 'EventPostponed', 'EventRescheduled', 'EventMovedOnline' );

	/**
	 * The attendance modes of an event.
	 */
	public const ATTENDANCE = array( 'Offline', 'Online', 'Mixed' );

	/**
	 * The kinds of employment a job may state.
	 */
	public const EMPLOYMENT = array( 'FULL_TIME', 'PART_TIME', 'CONTRACTOR', 'TEMPORARY', 'INTERN', 'VOLUNTEER', 'PER_DIEM', 'OTHER' );

	/**
	 * The units of a salary.
	 */
	public const SALARY_UNITS = array( 'HOUR', 'DAY', 'WEEK', 'MONTH', 'YEAR' );

	/**
	 * The days of the week of an opening hours line.
	 */
	public const DAYS = array( 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday' );

	/**
	 * How an entry proves that its content is on the page.
	 */
	public const VISIBILITY_SHORTCODE = 'shortcode';
	public const VISIBILITY_POST_TEXT = 'post_text';
	public const VISIBILITY_NONE      = 'none';

	/**
	 * The specs, built once.
	 *
	 * @var array<string, array<string, mixed>>|null
	 */
	private static ?array $specs = null;

	/**
	 * The names of the types.
	 *
	 * @return list<string>
	 */
	public static function names(): array {
		return self::NAMES;
	}

	/**
	 * Whether the name is exactly one of the types.
	 *
	 * @param mixed $type Candidate, any type.
	 */
	public static function has( mixed $type ): bool {
		return is_string( $type ) && in_array( $type, self::NAMES, true );
	}

	/**
	 * The spec of a type, or null for a name that is not a type.
	 *
	 * @param string $type The type.
	 * @return array<string, mixed>|null
	 */
	public static function spec( string $type ): ?array {
		if ( null === self::$specs ) {
			self::$specs = self::build();
		}

		return self::$specs[ $type ] ?? null;
	}

	/**
	 * The label of a type, or an empty string for a name that is not a type. Plain English vocabulary, not translated.
	 *
	 * @param string $type The type.
	 */
	public static function label( string $type ): string {
		$spec = self::spec( $type );

		return null === $spec ? '' : (string) $spec['label'];
	}

	/**
	 * The field specs of a type; empty for a name that is not a type.
	 *
	 * @param string $type The type.
	 * @return list<array<string, mixed>>
	 */
	public static function fields( string $type ): array {
		$spec = self::spec( $type );

		return null === $spec ? array() : $spec['fields'];
	}

	/**
	 * Whether the entry states content that has to be visible on the page (questions and answers, steps, ingredients).
	 *
	 * @param string $type The type.
	 */
	public static function is_content( string $type ): bool {
		$spec = self::spec( $type );

		return null !== $spec && true === $spec['content'];
	}

	/**
	 * The automatic source ("product" or "local") that can write the same entity, or an empty string.
	 *
	 * @param string $type The type.
	 */
	public static function automatic( string $type ): string {
		$spec = self::spec( $type );

		return null === $spec ? '' : (string) $spec['automatic'];
	}

	/**
	 * The texts that are compared with the page: "scalars" (field names) and "lists" (list field name to the member names that have to be found; none for a
	 * list of plain texts).
	 *
	 * @param string $type The type.
	 * @return array{scalars: list<string>, lists: array<string, list<string>>}
	 */
	public static function visible( string $type ): array {
		$spec = self::spec( $type );

		return null === $spec ? array(
			'scalars' => array(),
			'lists'   => array(),
		) : $spec['visible'];
	}

	/**
	 * The fields whose content can only be proven by the shortcode of the entry: the offers (the price, the currency and the availability). A price and a
	 * stock state cannot be found reliably in the text of a post (the words for "in stock" differ by language and theme), so an offer is written only when
	 * the shortcode of the entry, which prints it from the saved entry, is in the content of the post.
	 *
	 * @param string $type The type.
	 * @return list<string>
	 */
	public static function proof( string $type ): array {
		$spec = self::spec( $type );

		return null === $spec ? array() : $spec['proof'];
	}

	/**
	 * The ways an entry may prove that its content is on the page. The shortcode belongs to the entries of a post; the entries of a template, which are the
	 * same for many posts, can only be compared with the text of the post. The content types never take "none".
	 *
	 * @param string $type   The type.
	 * @param bool   $tokens Whether the entry belongs to a template.
	 * @return list<string>
	 */
	public static function visibility_choices( string $type, bool $tokens ): array {
		if ( self::is_content( $type ) ) {
			return $tokens ? array( self::VISIBILITY_POST_TEXT ) : array( self::VISIBILITY_SHORTCODE, self::VISIBILITY_POST_TEXT );
		}

		return $tokens ? array( self::VISIBILITY_NONE, self::VISIBILITY_POST_TEXT ) : array( self::VISIBILITY_NONE, self::VISIBILITY_SHORTCODE, self::VISIBILITY_POST_TEXT );
	}

	/**
	 * The way an entry proves its content when it names none: the shortcode for the content types of a post, the text of the post for the content types of a
	 * template, and no check for every other type (written with a fixed note that the content was not compared).
	 *
	 * @param string $type   The type.
	 * @param bool   $tokens Whether the entry belongs to a template.
	 */
	public static function default_visibility( string $type, bool $tokens ): string {
		if ( self::is_content( $type ) ) {
			return $tokens ? self::VISIBILITY_POST_TEXT : self::VISIBILITY_SHORTCODE;
		}

		return self::VISIBILITY_NONE;
	}

	/**
	 * What an entry of a type still misses: the names (or dotted paths) of the required fields that are absent, of the groups of which none is given, and of
	 * the members that a given object or list item needs. Empty means the local minimum is met.
	 *
	 * @param string               $type   The type.
	 * @param array<string, mixed> $values The accepted values of the entry.
	 * @return list<string>
	 */
	public static function missing( string $type, array $values ): array {
		$spec = self::spec( $type );

		if ( null === $spec ) {
			return array( 'type' );
		}

		$missing = self::missing_in( $spec['fields'], $values, '' );

		foreach ( $spec['any'] as $group ) {
			$given = false;

			foreach ( $group as $name ) {
				if ( self::is_given( $values[ $name ] ?? null ) ) {
					$given = true;

					break;
				}
			}

			if ( ! $given ) {
				$missing[] = implode( '_or_', $group );
			}
		}

		return $missing;
	}

	/**
	 * Whether a stored value counts as given: a text, a number, a true flag, a list or an object that is not empty.
	 *
	 * @param mixed $value The value.
	 */
	public static function is_given( mixed $value ): bool {
		if ( null === $value || false === $value ) {
			return false;
		}

		if ( is_array( $value ) ) {
			return array() !== $value;
		}

		return '' !== $value;
	}

	/**
	 * The items of the lists of objects that miss a required member, by list name: the positions of the items. A question without an answer, a step
	 * without a text and a download without an address are such items; they are left out of the node (with a fixed note) and never written half.
	 *
	 * @param string               $type   The type.
	 * @param array<string, mixed> $values The accepted values of the entry.
	 * @return array<string, list<int>>
	 */
	public static function incomplete_items( string $type, array $values ): array {
		$found = array();

		foreach ( self::fields( $type ) as $field ) {
			$name  = (string) $field['name'];
			$items = $values[ $name ] ?? null;

			if ( 'list' !== $field['kind'] || 'object' !== $field['item']['kind'] || ! is_array( $items ) ) {
				continue;
			}

			foreach ( $items as $index => $item ) {
				if ( is_array( $item ) && array() !== self::missing_in( $field['item']['fields'], $item, '' ) ) {
					$found[ $name ][] = (int) $index;
				}
			}
		}

		return $found;
	}

	/**
	 * A description of a type as plain data, for a client that has to know what it can send: the label, whether the content has to be visible, the
	 * automatic source and every field with its kind, its rules and what is required.
	 *
	 * @param string $type The type.
	 * @return array<string, mixed>|null Null for a name that is not a type.
	 */
	public static function describe( string $type ): ?array {
		$spec = self::spec( $type );

		if ( null === $spec ) {
			return null;
		}

		return array(
			'type'               => $type,
			'label'              => $spec['label'],
			'acceptance'         => $spec['scx'],
			'content'            => $spec['content'],
			'automatic'          => $spec['automatic'],
			'visibility_default' => self::default_visibility( $type, false ),
			'visibility_choices' => self::visibility_choices( $type, false ),
			'any_of'             => array_map( static fn ( array $group ): string => implode( ' or ', $group ), $spec['any'] ),
			'fields'             => array_map( array( self::class, 'describe_field' ), $spec['fields'] ),
		);
	}

	/**
	 * A field spec as plain data.
	 *
	 * @param array<string, mixed> $field The spec.
	 * @return array<string, mixed>
	 */
	public static function describe_field( array $field ): array {
		$out = array(
			'name'     => $field['name'] ?? '',
			'kind'     => $field['kind'],
			'label'    => $field['label'] ?? '',
			'required' => true === ( $field['required'] ?? false ),
		);

		foreach ( array( 'max', 'min', 'of', 'min_items', 'max_items' ) as $key ) {
			if ( isset( $field[ $key ] ) ) {
				$out[ $key ] = $field[ $key ];
			}
		}

		if ( isset( $field['item'] ) && is_array( $field['item'] ) ) {
			$out['item'] = self::describe_field( $field['item'] );
		}

		if ( isset( $field['fields'] ) && is_array( $field['fields'] ) ) {
			$out['fields'] = array_map( array( self::class, 'describe_field' ), $field['fields'] );
		}

		if ( isset( $field['one_of'] ) ) {
			$out['one_of'] = $field['one_of'];
		}

		return $out;
	}

	/**
	 * What the fields of one level still miss.
	 *
	 * @param list<array<string, mixed>> $fields The field specs of the level.
	 * @param array<array-key, mixed>    $values The values of the level.
	 * @param string                     $path   The dotted path of the level, empty at the top.
	 * @return list<string>
	 */
	private static function missing_in( array $fields, array $values, string $path ): array {
		$missing = array();

		foreach ( $fields as $field ) {
			$name  = (string) $field['name'];
			$where = '' === $path ? $name : $path . '.' . $name;
			$value = $values[ $name ] ?? null;
			$given = self::is_given( $value );

			if ( 'object' === $field['kind'] ) {
				$missing = array_merge( $missing, self::missing_in_object( $field, $value, $given, $where ) );

				continue;
			}

			if ( 'list' === $field['kind'] ) {
				$missing = array_merge( $missing, self::missing_in_list( $field, $value, $given, $where ) );

				continue;
			}

			if ( ! $given && true === ( $field['required'] ?? false ) ) {
				$missing[] = $where;
			}
		}

		return $missing;
	}

	/**
	 * What a given object still misses, or the object itself when it is required and absent.
	 *
	 * @param array<string, mixed> $field The spec of the object.
	 * @param mixed                $value The stored value.
	 * @param bool                 $given Whether it is given.
	 * @param string               $where The dotted path.
	 * @return list<string>
	 */
	private static function missing_in_object( array $field, mixed $value, bool $given, string $where ): array {
		if ( ! $given || ! is_array( $value ) ) {
			return true === ( $field['required'] ?? false ) ? array( $where ) : array();
		}

		$missing = array();

		if ( true === ( $field['organization'] ?? false ) && true === ( $value['siteIdentity'] ?? false ) ) {
			return array();
		}

		$missing = self::missing_in( $field['fields'], $value, $where );

		if ( isset( $field['one_of'] ) && is_array( $field['one_of'] ) ) {
			$any = false;

			foreach ( $field['one_of'] as $name ) {
				if ( self::is_given( $value[ $name ] ?? null ) ) {
					$any = true;
				}
			}

			if ( ! $any ) {
				$missing[] = $where . '.' . implode( '_or_', $field['one_of'] );
			}
		}

		return $missing;
	}

	/**
	 * What a list still misses: the list itself when it is required and too short, and the members of the items that are objects.
	 *
	 * @param array<string, mixed> $field The spec of the list.
	 * @param mixed                $value The stored value.
	 * @param bool                 $given Whether it is given.
	 * @param string               $where The dotted path.
	 * @return list<string>
	 */
	private static function missing_in_list( array $field, mixed $value, bool $given, string $where ): array {
		if ( ! $given || ! is_array( $value ) ) {
			return true === ( $field['required'] ?? false ) ? array( $where ) : array();
		}

		$missing = array();

		if ( count( $value ) < (int) ( $field['min_items'] ?? 0 ) ) {
			$missing[] = $where;
		}

		$item = $field['item'];

		if ( 'object' === $item['kind'] ) {
			foreach ( $value as $index => $entry ) {
				if ( is_array( $entry ) ) {
					$missing = array_merge( $missing, self::missing_in( $item['fields'], $entry, $where . '.' . $index ) );
				}
			}
		}

		return $missing;
	}

	/**
	 * Builds the table of the types.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function build(): array {
		$none = array(
			'scalars' => array(),
			'lists'   => array(),
		);

		return array(
			'Product'             => self::type(
				'Product',
				'SCX-01',
				array(
					'automatic' => 'product',
					'proof'     => array( 'offers' ),
					'visible'   => array_merge( $none, array( 'scalars' => array( 'name' ) ) ),
				),
				array(
					self::field( 'name', 'text', 'Name', 150, true ),
					self::field( 'description', 'longtext', 'Description', 2000 ),
					self::field( 'sku', 'text', 'SKU', 100 ),
					self::field( 'mpn', 'text', 'Manufacturer part number', 100 ),
					self::field( 'brand', 'text', 'Brand', 100 ),
					self::images(),
					self::field( 'url', 'url', 'Address of the product page' ),
					self::offers( true ),
				)
			),
			'LocalBusiness'       => self::type(
				'LocalBusiness',
				'SCX-02',
				array(
					'automatic' => 'local',
					'visible'   => array_merge( $none, array( 'scalars' => array( 'name' ) ) ),
				),
				array(
					self::field( 'name', 'text', 'Name', 150, true ),
					array_merge( self::field( 'businessType', 'enum', 'Business type' ), array( 'of' => BusinessTypes::all() ) ),
					self::field( 'url', 'url', 'Website', 0, true ),
					self::group( 'address', 'Address', self::address( true ), array( 'required' => true ) ),
					self::field( 'telephone', 'phone', 'Telephone' ),
					self::group(
						'geo',
						'Coordinates',
						array(
							array_merge(
								self::field( 'latitude', 'decimal', 'Latitude', 0, true ),
								array(
									'min' => -90,
									'max' => 90,
								)
							),
							array_merge(
								self::field( 'longitude', 'decimal', 'Longitude', 0, true ),
								array(
									'min' => -180,
									'max' => 180,
								)
							),
						)
					),
					self::field( 'priceRange', 'text', 'Price range', 40 ),
					self::images(),
					self::items(
						'openingHours',
						'Opening hours',
						self::object_item(
							array(
								array_merge( self::field( 'dayOfWeek', 'enum', 'Day', 0, true ), array( 'of' => self::DAYS ) ),
								self::field( 'opens', 'time', 'Opens (HH:MM)', 0, true ),
								self::field( 'closes', 'time', 'Closes (HH:MM)', 0, true ),
							)
						),
						0,
						14
					),
				)
			),
			'FAQPage'             => self::type(
				'FAQPage',
				'SCX-03',
				array(
					'content' => true,
					'visible' => array_merge(
						$none,
						array(
							'lists' => array(
								'questions' => array( 'question', 'answer' ),
							),
						)
					),
				),
				array(
					self::field( 'name', 'text', 'Name of the page', 200 ),
					self::items(
						'questions',
						'Questions',
						self::object_item(
							array(
								self::field( 'question', 'text', 'Question', 500, true ),
								self::field( 'answer', 'longtext', 'Answer', 4000, true ),
							)
						),
						1,
						50,
						true
					),
				)
			),
			'HowTo'               => self::type(
				'HowTo',
				'SCX-04',
				array(
					'content' => true,
					'visible' => array(
						'scalars' => array( 'name' ),
						'lists'   => array(
							'steps' => array( 'text' ),
						),
					),
				),
				array(
					self::field( 'name', 'text', 'Name', 200, true ),
					self::field( 'description', 'longtext', 'Description', 2000 ),
					self::field( 'totalTime', 'duration', 'Total time (ISO 8601, e.g. PT30M)' ),
					self::items(
						'steps',
						'Steps',
						self::object_item(
							array(
								self::field( 'name', 'text', 'Step title', 150 ),
								self::field( 'text', 'longtext', 'Step text', 2000, true ),
								self::field( 'url', 'url', 'Address of the step' ),
								self::field( 'image', 'url', 'Image of the step' ),
							)
						),
						1,
						50,
						true
					),
					self::items(
						'supply',
						'Supplies',
						array(
							'kind' => 'text',
							'max'  => 100,
						),
						0,
						30
					),
					self::items(
						'tool',
						'Tools',
						array(
							'kind' => 'text',
							'max'  => 100,
						),
						0,
						30
					),
					self::images(),
				)
			),
			'Recipe'              => self::type(
				'Recipe',
				'SCX-05',
				array(
					'content' => true,
					'visible' => array(
						'scalars' => array( 'name' ),
						'lists'   => array(
							'recipeIngredient'   => array(),
							'recipeInstructions' => array( 'text' ),
						),
					),
				),
				array(
					self::field( 'name', 'text', 'Name', 200, true ),
					self::field( 'description', 'longtext', 'Description', 2000 ),
					self::items(
						'recipeIngredient',
						'Ingredients',
						array(
							'kind' => 'text',
							'max'  => 300,
						),
						1,
						100,
						true
					),
					self::items(
						'recipeInstructions',
						'Instructions',
						self::object_item(
							array(
								self::field( 'name', 'text', 'Step title', 150 ),
								self::field( 'text', 'longtext', 'Step text', 2000, true ),
							)
						),
						1,
						50,
						true
					),
					self::field( 'prepTime', 'duration', 'Preparation time (ISO 8601, e.g. PT15M)' ),
					self::field( 'cookTime', 'duration', 'Cooking time (ISO 8601)' ),
					self::field( 'totalTime', 'duration', 'Total time (ISO 8601)' ),
					self::field( 'recipeYield', 'text', 'Yield', 100 ),
					self::field( 'recipeCategory', 'text', 'Category', 100 ),
					self::field( 'recipeCuisine', 'text', 'Cuisine', 100 ),
					self::items(
						'keywords',
						'Keywords',
						array(
							'kind' => 'text',
							'max'  => 60,
						),
						0,
						20
					),
					self::images(),
				)
			),
			'VideoObject'         => self::type(
				'VideoObject',
				'SCX-06',
				array(
					'visible' => array_merge( $none, array( 'scalars' => array( 'name' ) ) ),
					'any'     => array( array( 'contentUrl', 'embedUrl' ) ),
				),
				array(
					self::field( 'name', 'text', 'Name', 200, true ),
					self::field( 'description', 'longtext', 'Description', 2000 ),
					self::field( 'uploadDate', 'when', 'Upload date (YYYY-MM-DD or with time and zone)', 0, true ),
					self::items( 'thumbnailUrl', 'Thumbnail addresses', array( 'kind' => 'url' ), 1, 5, true ),
					self::field( 'contentUrl', 'url', 'Address of the video file' ),
					self::field( 'embedUrl', 'url', 'Address of the embedded player' ),
					self::field( 'duration', 'duration', 'Duration (ISO 8601, e.g. PT2M30S)' ),
				)
			),
			'Event'               => self::type(
				'Event',
				'SCX-07',
				array(
					'proof'   => array( 'offers' ),
					'visible' => array_merge( $none, array( 'scalars' => array( 'name' ) ) ),
					'any'     => array( array( 'placeName', 'onlineUrl' ) ),
				),
				array(
					self::field( 'name', 'text', 'Name', 200, true ),
					self::field( 'startDate', 'when', 'Start (YYYY-MM-DD or with time and zone)', 0, true ),
					self::field( 'endDate', 'when', 'End (YYYY-MM-DD or with time and zone)' ),
					array_merge( self::field( 'eventStatus', 'enum', 'Status' ), array( 'of' => self::EVENT_STATUS ) ),
					array_merge( self::field( 'eventAttendanceMode', 'enum', 'Attendance' ), array( 'of' => self::ATTENDANCE ) ),
					self::field( 'placeName', 'text', 'Name of the place', 150 ),
					self::group( 'placeAddress', 'Address of the place', self::address( false ) ),
					self::field( 'onlineUrl', 'url', 'Address of the online event' ),
					self::field( 'description', 'longtext', 'Description', 2000 ),
					self::images(),
					self::group(
						'organizer',
						'Organizer',
						array(
							self::field( 'name', 'text', 'Name', 150, true ),
							self::field( 'url', 'url', 'Website' ),
						)
					),
					self::offers( false ),
				)
			),
			'JobPosting'          => self::type(
				'JobPosting',
				'SCX-08',
				array(
					'visible' => array_merge( $none, array( 'scalars' => array( 'title' ) ) ),
					'any'     => array( array( 'jobLocation', 'remote' ) ),
				),
				array(
					self::field( 'title', 'text', 'Job title', 150, true ),
					self::field( 'description', 'longtext', 'Description', 4000, true ),
					self::field( 'datePosted', 'date', 'Date posted (YYYY-MM-DD)', 0, true ),
					self::field( 'validThrough', 'when', 'Valid through (YYYY-MM-DD or with time and zone)' ),
					array_merge( self::field( 'employmentType', 'enum', 'Employment type' ), array( 'of' => self::EMPLOYMENT ) ),
					self::organization( 'hiringOrganization', 'Hiring organization', true ),
					self::group( 'jobLocation', 'Job location', self::address( false ) ),
					self::field( 'remote', 'bool', 'Fully remote job' ),
					array_merge(
						self::group(
							'baseSalary',
							'Salary',
							array(
								self::field( 'currency', 'currency', 'Currency', 0, true ),
								array_merge( self::field( 'unitText', 'enum', 'Per', 0, true ), array( 'of' => self::SALARY_UNITS ) ),
								self::field( 'value', 'price', 'Amount' ),
								self::field( 'minValue', 'price', 'Lowest amount' ),
								self::field( 'maxValue', 'price', 'Highest amount' ),
							)
						),
						array( 'one_of' => array( 'value', 'minValue', 'maxValue' ) )
					),
				)
			),
			'Course'              => self::type(
				'Course',
				'SCX-09',
				array( 'visible' => array_merge( $none, array( 'scalars' => array( 'name' ) ) ) ),
				array(
					self::field( 'name', 'text', 'Name', 200, true ),
					self::field( 'description', 'longtext', 'Description', 2000, true ),
					self::organization( 'provider', 'Provider', true ),
					self::field( 'url', 'url', 'Address of the course page' ),
					self::field( 'courseCode', 'text', 'Course code', 50 ),
					self::images(),
				)
			),
			'Book'                => self::type(
				'Book',
				'SCX-10',
				array( 'visible' => array_merge( $none, array( 'scalars' => array( 'name' ) ) ) ),
				array(
					self::field( 'name', 'text', 'Title', 200, true ),
					self::items(
						'author',
						'Authors',
						array(
							'kind' => 'text',
							'max'  => 100,
						),
						1,
						10,
						true
					),
					self::field( 'isbn', 'isbn', 'ISBN (10 or 13 digits, with a correct check digit)' ),
					self::field( 'bookEdition', 'text', 'Edition', 100 ),
					self::field( 'datePublished', 'date', 'Date published (YYYY-MM-DD)' ),
					array_merge(
						self::field( 'numberOfPages', 'int', 'Number of pages' ),
						array(
							'min' => 1,
							'max' => 100000,
						)
					),
					self::field( 'inLanguage', 'lang', 'Language tag (for example en or tr)' ),
					self::field( 'publisher', 'text', 'Publisher', 100 ),
					self::field( 'description', 'longtext', 'Description', 2000 ),
					self::images(),
					self::field( 'url', 'url', 'Address of the book page' ),
				)
			),
			'SoftwareApplication' => self::type(
				'SoftwareApplication',
				'SCX-11',
				array(
					'proof'   => array( 'offers' ),
					'visible' => array_merge( $none, array( 'scalars' => array( 'name' ) ) ),
				),
				array(
					self::field( 'name', 'text', 'Name', 200, true ),
					self::field( 'applicationCategory', 'text', 'Category', 100, true ),
					self::field( 'operatingSystem', 'text', 'Operating system', 100, true ),
					self::field( 'softwareVersion', 'text', 'Version', 50 ),
					self::field( 'downloadUrl', 'url', 'Download address' ),
					self::field( 'description', 'longtext', 'Description', 2000 ),
					self::images(),
					self::field( 'url', 'url', 'Address of the application page' ),
					self::offers( false ),
				)
			),
			'Car'                 => self::type(
				'Car',
				'SCX-12',
				array(
					'proof'   => array( 'offers' ),
					'visible' => array_merge( $none, array( 'scalars' => array( 'name' ) ) ),
				),
				array(
					self::field( 'name', 'text', 'Name', 200, true ),
					self::field( 'brand', 'text', 'Brand', 100 ),
					self::field( 'model', 'text', 'Model', 100 ),
					self::field( 'vehicleIdentificationNumber', 'vin', 'VIN (17 characters; never made up)' ),
					self::field( 'description', 'longtext', 'Description', 2000 ),
					self::images(),
					self::field( 'url', 'url', 'Address of the vehicle page' ),
					self::offers( true ),
				)
			),
			'Dataset'             => self::type(
				'Dataset',
				'SCX-12',
				array( 'visible' => array_merge( $none, array( 'scalars' => array( 'name' ) ) ) ),
				array(
					self::field( 'name', 'text', 'Name', 200, true ),
					self::field( 'description', 'longtext', 'Description', 4000, true ),
					self::field( 'url', 'url', 'Address of the dataset page' ),
					self::field( 'license', 'url', 'Address of the licence' ),
					self::items(
						'keywords',
						'Keywords',
						array(
							'kind' => 'text',
							'max'  => 60,
						),
						0,
						20
					),
					self::items(
						'distribution',
						'Downloads',
						self::object_item(
							array(
								self::field( 'contentUrl', 'url', 'Download address', 0, true ),
								self::field( 'encodingFormat', 'mime', 'Media type (for example text/csv)' ),
								self::field( 'name', 'text', 'Name', 150 ),
							)
						),
						0,
						10
					),
				)
			),
			'Movie'               => self::type(
				'Movie',
				'SCX-12',
				array( 'visible' => array_merge( $none, array( 'scalars' => array( 'name' ) ) ) ),
				array(
					self::field( 'name', 'text', 'Title', 200, true ),
					self::items(
						'director',
						'Directors',
						array(
							'kind' => 'text',
							'max'  => 100,
						),
						0,
						5,
						true
					),
					self::field( 'dateCreated', 'date', 'Date created (YYYY-MM-DD)' ),
					self::field( 'duration', 'duration', 'Duration (ISO 8601, e.g. PT1H45M)' ),
					self::field( 'description', 'longtext', 'Description', 2000 ),
					self::images(),
					self::field( 'url', 'url', 'Address of the movie page' ),
				)
			),
		);
	}

	/**
	 * The spec of one type.
	 *
	 * @param string                     $label  The type.
	 * @param string                     $scx    The row of the acceptance table.
	 * @param array<string, mixed>       $extra  "automatic", "content", "visible", "any" and "proof" when the type has them.
	 * @param list<array<string, mixed>> $fields The fields.
	 * @return array<string, mixed>
	 */
	private static function type( string $label, string $scx, array $extra, array $fields ): array {
		return array(
			'label'     => $label,
			'scx'       => $scx,
			'content'   => $extra['content'] ?? false,
			'automatic' => $extra['automatic'] ?? '',
			'visible'   => $extra['visible'] ?? array(
				'scalars' => array(),
				'lists'   => array(),
			),
			'any'       => $extra['any'] ?? array(),
			'proof'     => $extra['proof'] ?? array(),
			'fields'    => $fields,
		);
	}

	/**
	 * A scalar field.
	 *
	 * @param string $name     The name.
	 * @param string $kind     The kind of value.
	 * @param string $label    The label, plain English.
	 * @param int    $max      The most characters of a text (zero for none).
	 * @param bool   $required Whether the field is required.
	 * @return array<string, mixed>
	 */
	private static function field( string $name, string $kind, string $label, int $max = 0, bool $required = false ): array {
		$field = array(
			'name'  => $name,
			'kind'  => $kind,
			'label' => $label,
		);

		if ( $max > 0 ) {
			$field['max'] = $max;
		}

		if ( $required ) {
			$field['required'] = true;
		}

		return $field;
	}

	/**
	 * An object field.
	 *
	 * @param string                     $name   The name.
	 * @param string                     $label  The label.
	 * @param list<array<string, mixed>> $fields The members.
	 * @param array<string, mixed>       $extra  More keys of the spec, such as "required".
	 * @return array<string, mixed>
	 */
	private static function group( string $name, string $label, array $fields, array $extra = array() ): array {
		return array_merge(
			array(
				'name'   => $name,
				'kind'   => 'object',
				'label'  => $label,
				'fields' => $fields,
			),
			$extra
		);
	}

	/**
	 * The item of a list of objects.
	 *
	 * @param list<array<string, mixed>> $fields The members.
	 * @return array<string, mixed>
	 */
	private static function object_item( array $fields ): array {
		return array(
			'kind'   => 'object',
			'fields' => $fields,
		);
	}

	/**
	 * A list field.
	 *
	 * @param string               $name      The name.
	 * @param string               $label     The label.
	 * @param array<string, mixed> $item      The spec of one item, without a name.
	 * @param int                  $min_items The fewest items (the list is required when this is above zero).
	 * @param int                  $max_items The most items.
	 * @param bool                 $unique    Whether an item may not repeat (only for a list of plain values).
	 * @return array<string, mixed>
	 */
	private static function items( string $name, string $label, array $item, int $min_items, int $max_items, bool $unique = false ): array {
		$field = array(
			'name'      => $name,
			'kind'      => 'list',
			'label'     => $label,
			'item'      => $item,
			'min_items' => $min_items,
			'max_items' => $max_items,
		);

		if ( $min_items > 0 ) {
			$field['required'] = true;
		}

		if ( $unique ) {
			$field['unique'] = true;
		}

		return $field;
	}

	/**
	 * The list of images every type may carry: up to ten addresses.
	 *
	 * @return array<string, mixed>
	 */
	private static function images(): array {
		return self::items( 'image', 'Image addresses', array( 'kind' => 'url' ), 0, 10, true );
	}

	/**
	 * The postal address members. The street, the region and the postal code are optional everywhere; the city and the country are required once an
	 * address is given, and the street is required when the caller says so (a business has to state where it is).
	 *
	 * @param bool $street_required Whether the street is required.
	 * @return list<array<string, mixed>>
	 */
	private static function address( bool $street_required ): array {
		return array(
			self::field( 'streetAddress', 'text', 'Street address', 200, $street_required ),
			self::field( 'addressLocality', 'text', 'City or town', 100, true ),
			self::field( 'addressRegion', 'text', 'Region or state', 100 ),
			self::field( 'postalCode', 'text', 'Postal code', 20 ),
			self::field( 'addressCountry', 'country', 'Country (two capital letters, e.g. TR)', 0, true ),
		);
	}

	/**
	 * The offer of a product, a vehicle, an event or an application: a price and a currency, and the availability (required when the caller says so). The
	 * whole object is optional; once any member is given, the required members have to be there.
	 *
	 * @param bool $availability_required Whether the availability is required once an offer is given.
	 * @return array<string, mixed>
	 */
	private static function offers( bool $availability_required ): array {
		return self::group(
			'offers',
			'Offer',
			array(
				self::field( 'price', 'price', 'Price (a plain decimal such as 19.90)', 0, true ),
				self::field( 'priceCurrency', 'currency', 'Currency (ISO 4217, e.g. TRY)', 0, true ),
				array_merge( self::field( 'availability', 'enum', 'Availability', 0, $availability_required ), array( 'of' => Values::AVAILABILITY ) ),
				self::field( 'url', 'url', 'Address of the offer' ),
				self::field( 'priceValidUntil', 'date', 'Price valid until (YYYY-MM-DD)' ),
			)
		);
	}

	/**
	 * An organization that is either the identity of the site (a reference to the Organization node of the site) or one that is named here.
	 *
	 * @param string $name     The name of the field.
	 * @param string $label    The label.
	 * @param bool   $required Whether the organization is required.
	 * @return array<string, mixed>
	 */
	private static function organization( string $name, string $label, bool $required ): array {
		return array_merge(
			self::group(
				$name,
				$label,
				array(
					self::field( 'siteIdentity', 'bool', 'The organization of the site identity' ),
					self::field( 'name', 'text', 'Name', 150, true ),
					self::field( 'url', 'url', 'Website' ),
					self::field( 'logo', 'url', 'Address of the logo' ),
				),
				$required ? array( 'required' => true ) : array()
			),
			array( 'organization' => true )
		);
	}
}
