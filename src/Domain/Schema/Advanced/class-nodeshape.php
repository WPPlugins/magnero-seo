<?php
/**
 * The closed shape of the advanced schema nodes in the page graph.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Schema\Advanced;

use MagneroSEO\Domain\Local\BusinessTypes;
use MagneroSEO\Domain\Schema\Timestamp;
use MagneroSEO\Domain\Url;

/**
 * The second line of defence of the advanced schema nodes, and the door through which they reach the shared GraphValidator: for each type the
 * properties it may carry, the properties it needs and, for every nested object, the properties of that object. The validator asks this class to judge
 * every node whose type is not one of its own, so the advanced types are neither dropped by the closed list of the validator nor trusted because the
 * builder made them.
 *
 * The types: the fourteen of Types (with any business type of the Local SEO list for a LocalBusiness, and the node shapes that the shop and local
 * modules write themselves, so that those nodes can be composed into the same graph) and nothing else. One of those shapes is the ProductGroup of the shop
 * module: a product that has variants, with its name, address, description, group identifier, brand, images, rating and reviews, the schema.org
 * properties its variants differ by ("variesBy": color, size, material and pattern, nothing else) and "hasVariant", which is required: a list of at most
 * VARIANTS inline Products, each with its own "@id" (an identifier that Url::sanitize() accepts, different for every variant), name (required), address, SKU,
 * GTIN, image, the value for each of the four properties, a bounded "additionalProperty" list of PropertyValue (name and value) and its own Offer. The group
 * has no SKU, GTIN or offer of its own, a variant has no rating, review or brand, and nothing else is accepted in either: this is the closed shape, not a
 * permissive list. A property that is not listed, a nested object
 * of another type, an unknown key inside a nested object, a string with a control character or markup, an address that Url::sanitize() refuses, a date
 * that is not a real date, a number that is not finite and a list that is empty or over its cap are refused. An optional property that is invalid is left
 * out with "invalid_optional" and the node stays; a missing required property, or a group of which none is given, excludes only that node
 * ("missing_required"). A reference is exactly {"@id": identifier}; the validator resolves it.
 *
 * Pure and stateless: no setting, request, clock or global, no callback and no object is ever called (only looked at by type).
 */
final class NodeShape {

	public const MISSING_REQUIRED     = 'missing_required';
	public const INVALID_OPTIONAL     = 'invalid_optional';
	public const UNSUPPORTED_PROPERTY = 'unsupported_property';
	public const UNRESOLVED_REFERENCE = 'unresolved_reference';

	/**
	 * Deepest nesting of an object inside a node.
	 */
	private const MAX_DEPTH = 6;

	/**
	 * Most variants in the "hasVariant" of a ProductGroup (the bound of the shop module's own set of variants).
	 */
	public const VARIANTS = 50;

	/**
	 * The properties a ProductGroup may say its variants differ by, as the schema.org addresses the shop module writes.
	 */
	private const VARIES_BY = array( 'https://schema.org/color', 'https://schema.org/size', 'https://schema.org/material', 'https://schema.org/pattern' );

	/**
	 * The tables, built once.
	 *
	 * @var array{types: array<string, array<string, mixed>>, objects: array<string, array<string, mixed>>}|null
	 */
	private static ?array $tables = null;

	/**
	 * Whether the type is one this class judges.
	 *
	 * @param string $type The "@type" of a node.
	 */
	public static function knows( string $type ): bool {
		return isset( self::tables()['types'][ $type ] ) || BusinessTypes::is_valid( $type );
	}

	/**
	 * The properties a node of the type has to have; a reference among them takes the node with it when it does not resolve.
	 *
	 * @param string $type The "@type" of a node.
	 * @return list<string>
	 */
	public static function required( string $type ): array {
		$shape = self::shape( $type );

		return null === $shape ? array() : $shape['required'];
	}

	/**
	 * Builds the fresh node of one well shaped, identified and typed candidate and reports what was left out.
	 *
	 * @param array<int|string, mixed> $node The candidate node.
	 * @param string                   $type Its type, one that knows() accepts.
	 * @param string                   $id   Its accepted identifier.
	 * @return array{node: array<string, mixed>|null, refs: array<string, string>, notes: array<int, array{string, string}>} The node or null, the target identifier of each reference it holds and its notes.
	 */
	public static function build( array $node, string $type, string $id ): array {
		$shape = self::shape( $type );

		if ( null === $shape ) {
			return array(
				'node'  => null,
				'refs'  => array(),
				'notes' => array( array( 'unsupported_type', '@type' ) ),
			);
		}

		$graph = array();
		$refs  = array();
		$notes = array();

		foreach ( $node as $key => $value ) {
			if ( '@id' === $key ) {
				$graph['@id'] = $id;

				continue;
			}

			if ( '@type' === $key ) {
				$graph['@type'] = $type;

				continue;
			}

			if ( ! is_string( $key ) || ! isset( $shape['props'][ $key ] ) ) {
				$notes[] = array( self::UNSUPPORTED_PROPERTY, '' );

				continue;
			}

			$spec     = $shape['props'][ $key ];
			$required = in_array( $key, $shape['required'], true );

			if ( 'ref' === $spec['k'] || 'refobj' === $spec['k'] ) {
				$target = self::reference( $value );

				if ( null !== $target ) {
					$refs[ $key ]  = $target;
					$graph[ $key ] = array( '@id' => $target );

					continue;
				}

				if ( 'ref' === $spec['k'] ) {
					if ( ! $required ) {
						$notes[] = array( self::UNRESOLVED_REFERENCE, $key );
					}

					continue;
				}
			}

			$accepted = self::value( 'refobj' === $spec['k'] ? $spec['of'] : $spec, $value, 1 );

			if ( null !== $accepted ) {
				$graph[ $key ] = $accepted;
			} elseif ( ! $required ) {
				$notes[] = array( self::INVALID_OPTIONAL, $key );
			}
		}

		$missing = array();

		foreach ( $shape['required'] as $field ) {
			if ( ! isset( $graph[ $field ] ) ) {
				$missing[] = array( self::MISSING_REQUIRED, $field );
			}
		}

		foreach ( $shape['any'] as $group ) {
			$given = false;

			foreach ( $group as $field ) {
				if ( isset( $graph[ $field ] ) ) {
					$given = true;
				}
			}

			if ( ! $given ) {
				$missing[] = array( self::MISSING_REQUIRED, implode( '_or_', $group ) );
			}
		}

		if ( array() !== $missing ) {
			return array(
				'node'  => null,
				'refs'  => array(),
				'notes' => $missing,
			);
		}

		return array(
			'node'  => $graph,
			'refs'  => $refs,
			'notes' => $notes,
		);
	}

	/**
	 * The shape of a type, or null.
	 *
	 * @param string $type The "@type" of a node.
	 * @return array{props: array<string, array<string, mixed>>, required: list<string>, any: list<list<string>>}|null
	 */
	private static function shape( string $type ): ?array {
		$tables = self::tables();

		if ( isset( $tables['types'][ $type ] ) ) {
			return $tables['types'][ $type ];
		}

		return BusinessTypes::is_valid( $type ) ? $tables['types']['LocalBusiness'] : null;
	}

	/**
	 * The identifier of a flat reference: an array whose only key is "@id" and whose value Url::sanitize() accepts.
	 *
	 * @param mixed $value The candidate reference.
	 */
	private static function reference( mixed $value ): ?string {
		if ( ! is_array( $value ) || 1 !== count( $value ) || ! array_key_exists( '@id', $value ) ) {
			return null;
		}

		return Url::sanitize( $value['@id'] );
	}

	/**
	 * The accepted value of a property or a member, or null when it is invalid.
	 *
	 * @param array<string, mixed> $spec  The spec: "k" (the kind) and what the kind needs.
	 * @param mixed                $value The candidate.
	 * @param int                  $depth The level of the value; a property of the node is level 1.
	 */
	private static function value( array $spec, mixed $value, int $depth ): mixed {
		if ( $depth > self::MAX_DEPTH ) {
			return null;
		}

		return match ( $spec['k'] ) {
			'text' => self::text( $value ),
			'url' => Url::sanitize( $value ),
			'id' => Url::sanitize( $value ),
			'date' => Values::is_date( $value ) ? $value : null,
			'when' => self::when( $value ),
			'time' => is_string( $value ) && 1 === preg_match( '/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\z/', $value ) ? $value : null,
			'dur' => is_string( $value ) && '' === Values::check( 'duration', $value )[1] ? $value : null,
			'cur' => is_string( $value ) && in_array( $value, Values::CURRENCIES, true ) ? $value : null,
			'price' => self::price( $value ),
			'num' => self::number( $value, false ),
			'lat' => self::latitude( $value ),
			'coord' => self::number( $value, true ),
			'int' => is_int( $value ) && $value >= 0 && $value <= 2147483647 ? $value : null,
			'digits' => is_string( $value ) && 1 === preg_match( '/\A[0-9]{8,14}\z/', $value ) ? $value : null,
			'enum' => is_string( $value ) && in_array( $value, $spec['of'], true ) ? $value : null,
			'list' => self::items( $spec, $value, $depth ),
			'obj' => self::object( $spec, $value, $depth ),
			'one' => self::one_of( $spec, $value, $depth ),
			default => null,
		};
	}

	/**
	 * A plain text: valid UTF-8, no control character but the line end and the tab, no markup, not empty, at most Limits::NODE_TEXT_BYTES bytes.
	 *
	 * @param mixed $value The candidate.
	 */
	private static function text( mixed $value ): ?string {
		if ( ! is_string( $value ) || '' === trim( $value ) || strlen( $value ) > Limits::NODE_TEXT_BYTES || ! mb_check_encoding( $value, 'UTF-8' ) ) {
			return null;
		}

		if ( 1 === preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value ) || 1 === preg_match( '/<[A-Za-z!\/?]/', $value ) ) {
			return null;
		}

		return $value;
	}

	/**
	 * A calendar day, or a date and time with its zone.
	 *
	 * @param mixed $value The candidate.
	 */
	private static function when( mixed $value ): ?string {
		if ( Values::is_date( $value ) ) {
			return (string) $value;
		}

		return Timestamp::accept( $value );
	}

	/**
	 * A price: a plain decimal text or a whole number from zero up.
	 *
	 * @param mixed $value The candidate.
	 */
	private static function price( mixed $value ): string|int|null {
		if ( is_int( $value ) && $value >= 0 && $value < 1000000000000 ) {
			return $value;
		}

		return is_string( $value ) && '' === Values::check( 'price', $value )[1] ? $value : null;
	}

	/**
	 * A finite number: a whole number or a float, not below zero unless $signed (a coordinate, in the range of a longitude).
	 *
	 * @param mixed $value  The candidate.
	 * @param bool  $signed Whether a negative number is allowed.
	 */
	private static function number( mixed $value, bool $signed ): int|float|null {
		if ( is_int( $value ) ) {
			$number = (float) $value;
		} elseif ( is_float( $value ) && is_finite( $value ) ) {
			$number = $value;
		} else {
			return null;
		}

		if ( $signed ? ( $number < -180.0 || $number > 180.0 ) : ( $number < 0.0 || $number > 1.0e12 ) ) {
			return null;
		}

		return $value;
	}

	/**
	 * A latitude coordinate: a finite number in [-90, 90].
	 *
	 * @param mixed $value The candidate.
	 */
	private static function latitude( mixed $value ): int|float|null {
		$number = self::number( $value, true );

		return null !== $number && (float) $number >= -90.0 && (float) $number <= 90.0 ? $number : null;
	}

	/**
	 * A list of members of one kind.
	 *
	 * @param array<string, mixed> $spec  The spec: "of" (the kind of a member), "max" (the most members) and, optionally, "unique" (the name of a member that no two members may share: the list is refused whole when one does).
	 * @param mixed                $value The candidate.
	 * @param int                  $depth The level of the list.
	 * @return list<mixed>|null
	 */
	private static function items( array $spec, mixed $value, int $depth ): ?array {
		if ( ! is_array( $value ) || array() === $value || ! array_is_list( $value ) || count( $value ) > (int) $spec['max'] ) {
			return null;
		}

		$unique = isset( $spec['unique'] ) ? (string) $spec['unique'] : '';
		$seen   = array();
		$list   = array();

		foreach ( $value as $member ) {
			$accepted = self::value( $spec['of'], $member, $depth + 1 );

			if ( null === $accepted ) {
				return null;
			}

			if ( '' !== $unique ) {
				$mark = is_array( $accepted ) && is_string( $accepted[ $unique ] ?? null ) ? $accepted[ $unique ] : null;

				if ( null === $mark || isset( $seen[ $mark ] ) ) {
					return null;
				}

				$seen[ $mark ] = true;
			}

			$list[] = $accepted;
		}

		return $list;
	}

	/**
	 * A nested object of one of the allowed types.
	 *
	 * @param array<string, mixed> $spec  The spec: "t", one type or a list of types.
	 * @param mixed                $value The candidate.
	 * @param int                  $depth The level of the object.
	 * @return array<string, mixed>|null
	 */
	private static function object( array $spec, mixed $value, int $depth ): ?array {
		if ( ! is_array( $value ) || array() === $value || array_is_list( $value ) ) {
			return null;
		}

		$type    = $value['@type'] ?? null;
		$allowed = (array) $spec['t'];

		if ( ! is_string( $type ) || ! in_array( $type, $allowed, true ) ) {
			return null;
		}

		$shape = self::tables()['objects'][ $type ] ?? null;

		if ( null === $shape ) {
			return null;
		}

		$object = array();

		foreach ( $value as $key => $member ) {
			if ( '@type' === $key ) {
				$object['@type'] = $type;

				continue;
			}

			if ( ! is_string( $key ) || ! isset( $shape['props'][ $key ] ) ) {
				return null;
			}

			$accepted = self::value( $shape['props'][ $key ], $member, $depth + 1 );

			if ( null === $accepted ) {
				return null;
			}

			$object[ $key ] = $accepted;
		}

		foreach ( $shape['required'] as $field ) {
			if ( ! isset( $object[ $field ] ) ) {
				return null;
			}
		}

		return $object;
	}

	/**
	 * The first of several alternatives that accepts the value.
	 *
	 * @param array<string, mixed> $spec  The spec: "of", a list of specs.
	 * @param mixed                $value The candidate.
	 * @param int                  $depth The level of the value.
	 */
	private static function one_of( array $spec, mixed $value, int $depth ): mixed {
		foreach ( $spec['of'] as $alternative ) {
			$accepted = self::value( $alternative, $value, $depth );

			if ( null !== $accepted ) {
				return $accepted;
			}
		}

		return null;
	}

	/**
	 * The tables of the types and of the nested objects.
	 *
	 * @return array{types: array<string, array<string, mixed>>, objects: array<string, array<string, mixed>>}
	 */
	private static function tables(): array {
		if ( null !== self::$tables ) {
			return self::$tables;
		}

		$text   = array( 'k' => 'text' );
		$url    = array( 'k' => 'url' );
		$images = array(
			'k'   => 'list',
			'of'  => $url,
			'max' => 20,
		);

		$availability = array();

		foreach ( Values::AVAILABILITY as $word ) {
			$availability[] = 'https://schema.org/' . $word;
		}

		$status = array();

		foreach ( Types::EVENT_STATUS as $word ) {
			$status[] = 'https://schema.org/' . $word;
		}

		$modes = array();

		foreach ( Types::ATTENDANCE as $word ) {
			$modes[] = 'https://schema.org/' . $word . 'EventAttendanceMode';
		}

		$obj = static fn ( string|array $type ): array => array(
			'k' => 'obj',
			't' => $type,
		);

		$list = static fn ( array $of, int $max ): array => array(
			'k'   => 'list',
			'of'  => $of,
			'max' => $max,
		);

		$objects = array(
			'Brand'                     => self::shape_of( array( 'name' => $text ), array( 'name' ) ),
			'Offer'                     => self::shape_of(
				array(
					'price'           => array( 'k' => 'price' ),
					'priceCurrency'   => array( 'k' => 'cur' ),
					'availability'    => array(
						'k'  => 'enum',
						'of' => $availability,
					),
					'url'             => $url,
					'priceValidUntil' => array( 'k' => 'date' ),
				),
				array( 'price', 'priceCurrency' )
			),
			'AggregateOffer'            => self::shape_of(
				array(
					'lowPrice'      => array( 'k' => 'price' ),
					'highPrice'     => array( 'k' => 'price' ),
					'offerCount'    => array( 'k' => 'int' ),
					'priceCurrency' => array( 'k' => 'cur' ),
					'availability'  => array(
						'k'  => 'enum',
						'of' => $availability,
					),
					'url'           => $url,
				),
				array( 'lowPrice', 'highPrice', 'priceCurrency' )
			),
			'Question'                  => self::shape_of(
				array(
					'name'           => $text,
					'acceptedAnswer' => $obj( 'Answer' ),
				),
				array( 'name', 'acceptedAnswer' )
			),
			'Answer'                    => self::shape_of( array( 'text' => $text ), array( 'text' ) ),
			'HowToStep'                 => self::shape_of(
				array(
					'name'  => $text,
					'text'  => $text,
					'url'   => $url,
					'image' => $url,
				),
				array( 'text' )
			),
			'HowToSupply'               => self::shape_of( array( 'name' => $text ), array( 'name' ) ),
			'HowToTool'                 => self::shape_of( array( 'name' => $text ), array( 'name' ) ),
			'PostalAddress'             => self::shape_of(
				array(
					'streetAddress'   => $text,
					'addressLocality' => $text,
					'addressRegion'   => $text,
					'postalCode'      => $text,
					'addressCountry'  => $text,
				),
				array()
			),
			'GeoCoordinates'            => self::shape_of(
				array(
					'latitude'  => array( 'k' => 'lat' ),
					'longitude' => array( 'k' => 'coord' ),
				),
				array( 'latitude', 'longitude' )
			),
			'OpeningHoursSpecification' => self::shape_of(
				array(
					'dayOfWeek'    => $list(
						array(
							'k'  => 'enum',
							'of' => Types::DAYS,
						),
						7
					),
					'opens'        => array( 'k' => 'time' ),
					'closes'       => array( 'k' => 'time' ),
					'validFrom'    => array( 'k' => 'date' ),
					'validThrough' => array( 'k' => 'date' ),
					'name'         => $text,
				),
				array( 'opens', 'closes' )
			),
			'Place'                     => self::shape_of(
				array(
					'name'    => $text,
					'address' => $obj( 'PostalAddress' ),
				),
				array()
			),
			'VirtualLocation'           => self::shape_of( array( 'url' => $url ), array( 'url' ) ),
			'Organization'              => self::shape_of(
				array(
					'name'   => $text,
					'url'    => $url,
					'sameAs' => $url,
					'logo'   => $url,
				),
				array( 'name' )
			),
			'Person'                    => self::shape_of( array( 'name' => $text ), array( 'name' ) ),
			'QuantitativeValue'         => self::shape_of(
				array(
					'value'    => array( 'k' => 'num' ),
					'minValue' => array( 'k' => 'num' ),
					'maxValue' => array( 'k' => 'num' ),
					'unitText' => array(
						'k'  => 'enum',
						'of' => Types::SALARY_UNITS,
					),
				),
				array( 'unitText' )
			),
			'MonetaryAmount'            => self::shape_of(
				array(
					'currency' => array( 'k' => 'cur' ),
					'value'    => $obj( 'QuantitativeValue' ),
				),
				array( 'currency', 'value' )
			),
			'DataDownload'              => self::shape_of(
				array(
					'contentUrl'     => $url,
					'encodingFormat' => $text,
					'name'           => $text,
				),
				array( 'contentUrl' )
			),
			'ImageObject'               => self::shape_of(
				array(
					'url'    => $url,
					'width'  => array( 'k' => 'int' ),
					'height' => array( 'k' => 'int' ),
				),
				array( 'url' )
			),
			'Rating'                    => self::shape_of(
				array(
					'ratingValue' => array( 'k' => 'num' ),
					'bestRating'  => array( 'k' => 'num' ),
					'worstRating' => array( 'k' => 'num' ),
				),
				array( 'ratingValue' )
			),
			'AggregateRating'           => self::shape_of(
				array(
					'ratingValue' => array( 'k' => 'num' ),
					'bestRating'  => array( 'k' => 'num' ),
					'worstRating' => array( 'k' => 'num' ),
					'ratingCount' => array( 'k' => 'int' ),
				),
				array( 'ratingValue', 'ratingCount' )
			),
			'Review'                    => self::shape_of(
				array(
					'reviewRating'  => $obj( 'Rating' ),
					'author'        => $obj( 'Person' ),
					'datePublished' => array( 'k' => 'date' ),
					'reviewBody'    => $text,
				),
				array( 'reviewRating', 'author', 'datePublished' )
			),
			'PropertyValue'             => self::shape_of(
				array(
					'name'  => $text,
					'value' => $text,
				),
				array( 'name', 'value' )
			),
			'Product'                   => self::shape_of(
				array(
					'@id'                => array( 'k' => 'id' ),
					'name'               => $text,
					'url'                => $url,
					'sku'                => $text,
					'gtin8'              => array( 'k' => 'digits' ),
					'gtin12'             => array( 'k' => 'digits' ),
					'gtin13'             => array( 'k' => 'digits' ),
					'gtin14'             => array( 'k' => 'digits' ),
					'image'              => array(
						'k'  => 'one',
						'of' => array( $url, $images ),
					),
					'color'              => $text,
					'size'               => $text,
					'material'           => $text,
					'pattern'            => $text,
					'additionalProperty' => $list( $obj( 'PropertyValue' ), 20 ),
					'offers'             => $obj( 'Offer' ),
				),
				array( '@id', 'name' )
			),
		);

		$page     = array( 'mainEntityOfPage' => array( 'k' => 'ref' ) );
		$org_node = array(
			'k'  => 'refobj',
			'of' => $obj( 'Organization' ),
		);
		$offers   = array(
			'offers' => $obj( array( 'Offer', 'AggregateOffer' ) ),
		);
		$when     = array( 'k' => 'when' );
		$dur      = array( 'k' => 'dur' );
		$date     = array( 'k' => 'date' );
		$places   = array(
			'k'  => 'one',
			'of' => array(
				$obj( array( 'Place', 'VirtualLocation' ) ),
				$list( $obj( array( 'Place', 'VirtualLocation' ) ), 2 ),
			),
		);

		$types = array(
			'Product'             => self::shape_of(
				array(
					'name'            => $text,
					'description'     => $text,
					'sku'             => $text,
					'gtin8'           => array( 'k' => 'digits' ),
					'gtin12'          => array( 'k' => 'digits' ),
					'gtin13'          => array( 'k' => 'digits' ),
					'gtin14'          => array( 'k' => 'digits' ),
					'mpn'             => $text,
					'brand'           => $obj( 'Brand' ),
					'image'           => $images,
					'url'             => $url,
					'aggregateRating' => $obj( 'AggregateRating' ),
					'review'          => $list( $obj( 'Review' ), 20 ),
				) + $offers + $page,
				array( 'name' )
			),
			'ProductGroup'        => self::shape_of(
				array(
					'name'            => $text,
					'description'     => $text,
					'productGroupID'  => $text,
					'mpn'             => $text,
					'brand'           => $obj( 'Brand' ),
					'image'           => $images,
					'url'             => $url,
					'variesBy'        => $list(
						array(
							'k'  => 'enum',
							'of' => self::VARIES_BY,
						),
						8
					),
					'hasVariant'      => array(
						'k'      => 'list',
						'of'     => $obj( 'Product' ),
						'max'    => self::VARIANTS,
						'unique' => '@id',
					),
					'aggregateRating' => $obj( 'AggregateRating' ),
					'review'          => $list( $obj( 'Review' ), 20 ),
				) + $page,
				array( 'name', 'hasVariant' )
			),
			'LocalBusiness'       => self::shape_of(
				array(
					'name'                      => $text,
					'url'                       => $url,
					'telephone'                 => $text,
					'address'                   => $obj( 'PostalAddress' ),
					'geo'                       => $obj( 'GeoCoordinates' ),
					'logo'                      => array(
						'k'  => 'one',
						'of' => array( $url, $obj( 'ImageObject' ) ),
					),
					'image'                     => $images,
					'priceRange'                => $text,
					'currenciesAccepted'        => $text,
					'paymentAccepted'           => $text,
					'openingHoursSpecification' => $list( $obj( 'OpeningHoursSpecification' ), 40 ),
					'hasMap'                    => $url,
					'parentOrganization'        => array( 'k' => 'ref' ),
				) + $page,
				array( 'name', 'address' )
			),
			'FAQPage'             => self::shape_of(
				array(
					'name'       => $text,
					'mainEntity' => $list( $obj( 'Question' ), 50 ),
				) + $page,
				array( 'mainEntity' )
			),
			'HowTo'               => self::shape_of(
				array(
					'name'        => $text,
					'description' => $text,
					'totalTime'   => $dur,
					'step'        => $list( $obj( 'HowToStep' ), 50 ),
					'supply'      => $list( $obj( 'HowToSupply' ), 30 ),
					'tool'        => $list( $obj( 'HowToTool' ), 30 ),
					'image'       => $images,
				) + $page,
				array( 'name', 'step' )
			),
			'Recipe'              => self::shape_of(
				array(
					'name'               => $text,
					'description'        => $text,
					'recipeIngredient'   => $list( $text, 100 ),
					'recipeInstructions' => $list( $obj( 'HowToStep' ), 50 ),
					'prepTime'           => $dur,
					'cookTime'           => $dur,
					'totalTime'          => $dur,
					'recipeYield'        => $text,
					'recipeCategory'     => $text,
					'recipeCuisine'      => $text,
					'keywords'           => $text,
					'image'              => $images,
				) + $page,
				array( 'name', 'recipeIngredient', 'recipeInstructions' )
			),
			'VideoObject'         => self::shape_of(
				array(
					'name'         => $text,
					'description'  => $text,
					'uploadDate'   => $when,
					'thumbnailUrl' => $list( $url, 5 ),
					'contentUrl'   => $url,
					'embedUrl'     => $url,
					'duration'     => $dur,
				) + $page,
				array( 'name', 'uploadDate', 'thumbnailUrl' ),
				array( array( 'contentUrl', 'embedUrl' ) )
			),
			'Event'               => self::shape_of(
				array(
					'name'                => $text,
					'startDate'           => $when,
					'endDate'             => $when,
					'eventStatus'         => array(
						'k'  => 'enum',
						'of' => $status,
					),
					'eventAttendanceMode' => array(
						'k'  => 'enum',
						'of' => $modes,
					),
					'location'            => $places,
					'description'         => $text,
					'image'               => $images,
					'organizer'           => $obj( 'Organization' ),
				) + $offers + $page,
				array( 'name', 'startDate', 'location' )
			),
			'JobPosting'          => self::shape_of(
				array(
					'title'              => $text,
					'description'        => $text,
					'datePosted'         => $date,
					'validThrough'       => $when,
					'employmentType'     => array(
						'k'  => 'enum',
						'of' => Types::EMPLOYMENT,
					),
					'hiringOrganization' => $org_node,
					'jobLocation'        => $obj( 'Place' ),
					'jobLocationType'    => array(
						'k'  => 'enum',
						'of' => array( 'TELECOMMUTE' ),
					),
					'baseSalary'         => $obj( 'MonetaryAmount' ),
				) + $page,
				array( 'title', 'description', 'datePosted', 'hiringOrganization' ),
				array( array( 'jobLocation', 'jobLocationType' ) )
			),
			'Course'              => self::shape_of(
				array(
					'name'        => $text,
					'description' => $text,
					'provider'    => $org_node,
					'url'         => $url,
					'courseCode'  => $text,
					'image'       => $images,
				) + $page,
				array( 'name', 'description', 'provider' )
			),
			'Book'                => self::shape_of(
				array(
					'name'          => $text,
					'author'        => $list( $obj( 'Person' ), 10 ),
					'isbn'          => $text,
					'bookEdition'   => $text,
					'datePublished' => $date,
					'numberOfPages' => array( 'k' => 'int' ),
					'inLanguage'    => $text,
					'publisher'     => $obj( 'Organization' ),
					'description'   => $text,
					'image'         => $images,
					'url'           => $url,
				) + $page,
				array( 'name', 'author' )
			),
			'SoftwareApplication' => self::shape_of(
				array(
					'name'                => $text,
					'applicationCategory' => $text,
					'operatingSystem'     => $text,
					'softwareVersion'     => $text,
					'downloadUrl'         => $url,
					'description'         => $text,
					'image'               => $images,
					'url'                 => $url,
				) + $offers + $page,
				array( 'name', 'applicationCategory', 'operatingSystem' )
			),
			'Car'                 => self::shape_of(
				array(
					'name'                        => $text,
					'brand'                       => $obj( 'Brand' ),
					'model'                       => $text,
					'vehicleIdentificationNumber' => $text,
					'description'                 => $text,
					'image'                       => $images,
					'url'                         => $url,
				) + $offers + $page,
				array( 'name' )
			),
			'Dataset'             => self::shape_of(
				array(
					'name'         => $text,
					'description'  => $text,
					'url'          => $url,
					'license'      => $url,
					'keywords'     => $list( $text, 20 ),
					'distribution' => $list( $obj( 'DataDownload' ), 10 ),
				) + $page,
				array( 'name', 'description' )
			),
			'Movie'               => self::shape_of(
				array(
					'name'        => $text,
					'director'    => $list( $obj( 'Person' ), 5 ),
					'dateCreated' => $date,
					'duration'    => $dur,
					'description' => $text,
					'image'       => $images,
					'url'         => $url,
				) + $page,
				array( 'name' )
			),
		);

		self::$tables = array(
			'types'   => $types,
			'objects' => $objects,
		);

		return self::$tables;
	}

	/**
	 * One entry of the tables.
	 *
	 * @param array<string, array<string, mixed>> $props    The properties and their specs.
	 * @param array<int, string>                  $required The properties that are required.
	 * @param array<int, array<int, string>>      $any      The groups of properties of which at least one is required.
	 * @return array{props: array<string, array<string, mixed>>, required: list<string>, any: list<list<string>>}
	 *
	 * @phpstan-param list<string>       $required
	 * @phpstan-param list<list<string>> $any
	 */
	private static function shape_of( array $props, array $required, array $any = array() ): array {
		return array(
			'props'    => $props,
			'required' => $required,
			'any'      => $any,
		);
	}
}
