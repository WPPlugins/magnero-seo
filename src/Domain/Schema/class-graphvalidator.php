<?php
/**
 * Own-product minimum fields and graph reference integrity of schema nodes.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Schema;

use InvalidArgumentException;
use MagneroSEO\Domain\Schema\Advanced\NodeShape;
use MagneroSEO\Domain\Text;
use MagneroSEO\Domain\Url;

/**
 * Applies the first two schema gates of the product to a list of candidate nodes: the minimum fields of each node type and
 * the integrity of the references between the nodes. What survives is a list of freshly built nodes that the JSON-LD
 * writer can print; everything that does not survive is named by a fixed diagnostic.
 *
 * What it is: a pure, stateless function of the list it is given. It reads no setting, request, clock or global, adds no
 * hook, keeps nothing between calls and calls no method of anything it receives: values are only looked at with type
 * checks, so an object (a Stringable, JsonSerializable or Countable one included) is never converted, counted or iterated.
 * The minima are the product's own rules. They are not the required properties of any search engine, and surviving them
 * promises no rich result.
 *
 * What it is not: it does not decide that the content of a node is visible on the page, that a node matches the shared
 * context of the page, that an image exists in the media library or has the size it claims, or that an "@id" keeps its
 * value over time. The visible content gate and the shared context match belong to the caller that builds the nodes, the
 * stable identifier to the shared Identity, and the media facts to the WordPress layer; none of them is claimed here.
 *
 * Input: a list of at most 64 nodes. Anything else is the caller's mistake and raises an InvalidArgumentException with a
 * fixed text that holds nothing of the input. An empty list gives an empty result. A node must be an associative array of
 * 1 to 32 properties; anything else is excluded as "node_invalid" before its content is read, and its "@id" does not take
 * part in the duplicate check.
 *
 * Node types (one string in "@type"; an array of types is not supported): WebSite, the page types (WebPage, AboutPage,
 * ContactPage, CollectionPage and ProfilePage, which share one shape), Organization, Person, Article, BlogPosting,
 * NewsArticle and BreadcrumbList. A Person node is the independent owner of a site, never the inline author of an article.
 * The advanced types (Product, ProductGroup, LocalBusiness and its business types, FAQPage, HowTo, Recipe, VideoObject, Event, JobPosting, Course, Book,
 * SoftwareApplication, Car, Dataset and Movie) are judged by NodeShape, which holds the closed shape of each (a ProductGroup is the node of a shop product that has
 * variants: its "hasVariant" holds at most NodeShape::VARIANTS inline Products with identifiers of their own, judged inside that shape, so nothing in them is trusted
 * because the shop module built it, and a group whose variants do not all pass is excluded as a whole, never printed with a part of them); this class still decides on their
 * identifiers (every node of the list shares the duplicate check), on their references (a provider, a hiring organization, a parent organization and the
 * page a node is the main entity of must resolve to a surviving node of the right type) and on the removal of a node whose required reference fails.
 * Every node needs an "@id" that Url::sanitize() accepts; the accepted, trimmed spelling is
 * kept exactly (query, letter case and Unicode included) and two nodes have the same identifier when that spelling is the
 * same. A node that has the identifier of any other well shaped node is excluded together with all of them as
 * "duplicate_id", whatever else is wrong with it, so no one occurrence wins by position.
 *
 * Minimum fields: WebSite, the page types, Organization and Person need a "name" and a valid "url"; Article, BlogPosting and
 * NewsArticle need a "headline" and a "mainEntityOfPage" that is a flat reference to a surviving page node (of any page type);
 * a BreadcrumbList needs its "itemListElement" (see below). A node that fails a minimum
 * is excluded as "missing_required" with the name of each field that failed. Text must be a string of at most 8,192 bytes
 * before Text::from_html() normalises it, must not be empty after that, and is then kept whole, never cut; the string "0"
 * is text.
 *
 * Optional fields: every type but BreadcrumbList may carry "description" (text). A page type may carry "isPartOf" (a WebSite),
 * "mainEntity" (an Article, BlogPosting or NewsArticle) and "breadcrumb" (a BreadcrumbList). WebSite and the article types may carry "publisher" (an Organization or a
 * Person); the article types may also carry "author", "image", "datePublished" and "dateModified". Organization may carry
 * "logo"; a Person may not (no logo is invented for a person), and neither may carry "publisher". An optional field that is present and invalid is left
 * out with "invalid_optional" (with "unresolved_reference" for a reference), and the node stays. Nothing is repaired and
 * nothing is invented: a missing optional field is not reported. Any other property is left out as "unsupported_property" without its name.
 *
 * Author: one associative array with "@type" ("Person" or "Organization"), "name" (text) and an optional "url"; any other
 * key, or any invalid part, drops the whole author. It is inline data and not a graph reference.
 *
 * Dates: "datePublished" and "dateModified" are each one string that Timestamp::accept() takes and keeps spelled as given.
 * Each is judged alone: that the modification is not before the publication, and that either date is the real history of
 * the content, belong to the caller that supplies them.
 *
 * Image and logo: one valid URL, or one associative array with "@type" "ImageObject", a valid "url" and optional "width"
 * and "height" (positive integers). An image may also be a list of 1 to 20 of those; one invalid member drops the whole
 * list. A logo is never a list.
 *
 * Trail: the "itemListElement" of a BreadcrumbList is a list of 2 to 12 ListItem objects, each exactly {"@type": "ListItem",
 * "position": n, "name": text, "item": a valid URL} with the positions 1, 2, 3 and so on in order. One invalid member, a
 * position out of order, fewer or more items drop the whole list, and the node (which needs it) with it: this is the product's
 * own minimum and not a requirement of any search engine.
 *
 * References: exactly {"@id": identifier} and nothing else, the identifier checked like any other. A reference resolves
 * when a surviving node of the right type has that identifier. An optional reference that does not resolve is left out;
 * a required one excludes its node. Pruning repeats until nothing changes, so a removed Article also takes the
 * "mainEntity" reference of its WebPage with it, while a WebPage and an Article that refer to each other stay.
 *
 * Output: nodes in input order, each freshly built from plain strings, integers and arrays in the order of the input
 * properties, so nothing of the input is shared with the result. Diagnostics are ordered by node and carry only a code,
 * the input position of the node and a finite field name; never an identifier, URL, text or property name.
 */
final class GraphValidator {

	/**
	 * Most nodes in one list.
	 */
	public const MAX_NODES = 64;

	/**
	 * Most properties in one node, "@id" and "@type" included.
	 */
	public const MAX_PROPERTIES = 32;

	/**
	 * Longest text in bytes, measured before the text is normalised.
	 */
	public const MAX_TEXT_BYTES = 8192;

	/**
	 * Most images in one list.
	 */
	public const MAX_IMAGES = 20;

	/**
	 * Most items in one breadcrumb trail (the site and the page included).
	 */
	public const MAX_TRAIL_ITEMS = 12;

	/**
	 * The page node types: the plain WebPage and the four more specific types that share its shape.
	 */
	public const PAGE_TYPES = array( 'WebPage', 'AboutPage', 'ContactPage', 'CollectionPage', 'ProfilePage' );

	/**
	 * The article node types.
	 */
	public const ARTICLE_TYPES = array( 'Article', 'BlogPosting', 'NewsArticle' );

	/**
	 * The diagnostic of a node that is not an associative array of 1 to 32 properties.
	 */
	public const NODE_INVALID = 'node_invalid';

	/**
	 * The diagnostic of a node without a valid "@id".
	 */
	public const INVALID_ID = 'invalid_id';

	/**
	 * The diagnostic of every node that shares its "@id" with another one.
	 */
	public const DUPLICATE_ID = 'duplicate_id';

	/**
	 * The diagnostic of a node whose "@type" is not one of the known types.
	 */
	public const UNSUPPORTED_TYPE = 'unsupported_type';

	/**
	 * The diagnostic of a node that misses a required field.
	 */
	public const MISSING_REQUIRED = 'missing_required';

	/**
	 * The diagnostic of a property that is not allowed on the type; its field is always empty.
	 */
	public const UNSUPPORTED_PROPERTY = 'unsupported_property';

	/**
	 * The diagnostic of an optional field that is present and invalid.
	 */
	public const INVALID_OPTIONAL = 'invalid_optional';

	/**
	 * The diagnostic of an optional reference that is malformed or does not resolve.
	 */
	public const UNRESOLVED_REFERENCE = 'unresolved_reference';

	/**
	 * The fixed text of the refusal of a list that is not a list of at most 64 nodes; it holds nothing of the input.
	 */
	private const INVALID_NODES = 'The schema nodes must be a list of at most 64 nodes.';

	/**
	 * The properties of the three article types, which share one shape.
	 */
	private const ARTICLE_FIELDS = array( 'headline', 'mainEntityOfPage', 'description', 'publisher', 'author', 'image', 'datePublished', 'dateModified' );

	/**
	 * The required fields of the three article types.
	 */
	private const ARTICLE_REQUIRED = array( 'headline', 'mainEntityOfPage' );

	/**
	 * The properties of the five page types, which share one shape.
	 */
	private const PAGE_FIELDS = array( 'name', 'url', 'description', 'isPartOf', 'mainEntity', 'breadcrumb' );

	/**
	 * The required fields of the five page types.
	 */
	private const PAGE_REQUIRED = array( 'name', 'url' );

	/**
	 * The properties each known type allows besides "@id" and "@type".
	 */
	private const TYPE_FIELDS = array(
		'WebSite'        => array( 'name', 'url', 'description', 'publisher' ),
		'WebPage'        => self::PAGE_FIELDS,
		'AboutPage'      => self::PAGE_FIELDS,
		'ContactPage'    => self::PAGE_FIELDS,
		'CollectionPage' => self::PAGE_FIELDS,
		'ProfilePage'    => self::PAGE_FIELDS,
		'Organization'   => array( 'name', 'url', 'description', 'logo' ),
		'Person'         => array( 'name', 'url', 'description' ),
		'Article'        => self::ARTICLE_FIELDS,
		'BlogPosting'    => self::ARTICLE_FIELDS,
		'NewsArticle'    => self::ARTICLE_FIELDS,
		'BreadcrumbList' => array( 'itemListElement' ),
	);

	/**
	 * The required fields of each known type, in the order their failures are reported.
	 */
	private const REQUIRED = array(
		'WebSite'        => array( 'name', 'url' ),
		'WebPage'        => self::PAGE_REQUIRED,
		'AboutPage'      => self::PAGE_REQUIRED,
		'ContactPage'    => self::PAGE_REQUIRED,
		'CollectionPage' => self::PAGE_REQUIRED,
		'ProfilePage'    => self::PAGE_REQUIRED,
		'Organization'   => array( 'name', 'url' ),
		'Person'         => array( 'name', 'url' ),
		'Article'        => self::ARTICLE_REQUIRED,
		'BlogPosting'    => self::ARTICLE_REQUIRED,
		'NewsArticle'    => self::ARTICLE_REQUIRED,
		'BreadcrumbList' => array( 'itemListElement' ),
	);

	/**
	 * The reference fields and the types a reference in each of them may point at.
	 */
	private const TARGETS = array(
		'isPartOf'           => array( 'WebSite' ),
		'mainEntity'         => self::ARTICLE_TYPES,
		'mainEntityOfPage'   => self::PAGE_TYPES,
		'breadcrumb'         => array( 'BreadcrumbList' ),
		'publisher'          => array( 'Organization', 'Person' ),
		'provider'           => array( 'Organization', 'Person' ),
		'hiringOrganization' => array( 'Organization', 'Person' ),
		'parentOrganization' => array( 'Organization' ),
	);

	/**
	 * The members of an inline author and the check each value passes.
	 */
	private const AUTHOR_MEMBERS = array(
		'@type' => 'author_type',
		'name'  => 'text',
		'url'   => 'url',
	);

	/**
	 * The members an inline author must have.
	 */
	private const AUTHOR_REQUIRED = array( '@type', 'name' );

	/**
	 * The members of an inline image and the check each value passes.
	 */
	private const IMAGE_MEMBERS = array(
		'@type'  => 'image_type',
		'url'    => 'url',
		'width'  => 'size',
		'height' => 'size',
	);

	/**
	 * The members an inline image must have.
	 */
	private const IMAGE_REQUIRED = array( '@type', 'url' );

	/**
	 * The members of a list item of a trail and the check each value passes.
	 */
	private const ITEM_MEMBERS = array(
		'@type'    => 'item_type',
		'position' => 'size',
		'name'     => 'text',
		'item'     => 'url',
	);

	/**
	 * The members a list item must have.
	 */
	private const ITEM_REQUIRED = array( '@type', 'position', 'name', 'item' );

	/**
	 * Applies the minimum field gate and the reference gate to a list of candidate nodes.
	 *
	 * @param array<int|string, mixed> $nodes A list of at most 64 candidate nodes, each an associative array.
	 * @return array{nodes: array<int, array<string, mixed>>, diagnostics: array<int, array{code: string, node: int, field: string}>} The surviving nodes in input order and the diagnostics ordered by node.
	 * @throws InvalidArgumentException When $nodes is not a list or holds more than 64 nodes.
	 */
	public static function validate( array $nodes ): array {
		if ( ! array_is_list( $nodes ) || count( $nodes ) > self::MAX_NODES ) {
			$error = new InvalidArgumentException( self::INVALID_NODES );

			throw $error;
		}

		$heads = array();
		$seen  = array();

		foreach ( $nodes as $index => $node ) {
			if ( ! is_array( $node ) || array_is_list( $node ) || count( $node ) > self::MAX_PROPERTIES ) {
				continue;
			}

			$id = Url::sanitize( $node['@id'] ?? null );

			$heads[ $index ] = $id;

			if ( null !== $id ) {
				$seen[ $id ] = ( $seen[ $id ] ?? 0 ) + 1;
			}
		}

		$records = array();
		$notes   = array();

		foreach ( $nodes as $index => $node ) {
			if ( ! is_array( $node ) || ! array_key_exists( $index, $heads ) ) {
				$notes[ $index ] = array( array( self::NODE_INVALID, '' ) );

				continue;
			}

			$id = $heads[ $index ];

			if ( null === $id ) {
				$notes[ $index ] = array( array( self::INVALID_ID, '@id' ) );

				continue;
			}

			if ( ( $seen[ $id ] ?? 0 ) > 1 ) {
				$notes[ $index ] = array( array( self::DUPLICATE_ID, '@id' ) );

				continue;
			}

			$type = $node['@type'] ?? null;

			if ( ! is_string( $type ) || ( ! isset( self::TYPE_FIELDS[ $type ] ) && ! NodeShape::knows( $type ) ) ) {
				$notes[ $index ] = array( array( self::UNSUPPORTED_TYPE, '@type' ) );

				continue;
			}

			$built = isset( self::TYPE_FIELDS[ $type ] ) ? self::build( $node, $type, $id ) : NodeShape::build( $node, $type, $id );

			$notes[ $index ] = $built['notes'];

			if ( null !== $built['node'] ) {
				$records[ $index ] = array(
					'id'   => $id,
					'type' => $type,
					'node' => $built['node'],
					'refs' => $built['refs'],
				);
			}
		}

		$pruned = self::prune( $records, $notes );
		$graph  = array();

		foreach ( $pruned['records'] as $record ) {
			$graph[] = $record['node'];
		}

		$sorted = $pruned['notes'];

		ksort( $sorted );

		$diagnostics = array();

		foreach ( $sorted as $index => $list ) {
			foreach ( $list as $note ) {
				$diagnostics[] = array(
					'code'  => $note[0],
					'node'  => $index,
					'field' => $note[1],
				);
			}
		}

		return array(
			'nodes'       => $graph,
			'diagnostics' => $diagnostics,
		);
	}

	/**
	 * Builds the fresh node of one well shaped, identified and typed candidate and reports what was left out.
	 *
	 * A node that misses a minimum comes back without a node and with the failed fields as its only notes: an excluded node
	 * says why it was excluded and nothing else. Whether a reference resolves is judged later, by prune().
	 *
	 * @param array<int|string, mixed> $node The candidate node.
	 * @param string                   $type Its known type.
	 * @param string                   $id   Its accepted identifier.
	 * @return array{node: array<string, mixed>|null, refs: array<string, string>, notes: array<int, array{string, string}>} The node or null, the target identifier of each reference it holds and its notes.
	 */
	private static function build( array $node, string $type, string $id ): array {
		$fields   = self::TYPE_FIELDS[ $type ];
		$required = self::REQUIRED[ $type ];
		$graph    = array();
		$refs     = array();
		$notes    = array();

		foreach ( $node as $key => $value ) {
			if ( '@id' === $key ) {
				$graph['@id'] = $id;

				continue;
			}

			if ( '@type' === $key ) {
				$graph['@type'] = $type;

				continue;
			}

			if ( ! is_string( $key ) || ! in_array( $key, $fields, true ) ) {
				$notes[] = array( self::UNSUPPORTED_PROPERTY, '' );

				continue;
			}

			if ( isset( self::TARGETS[ $key ] ) ) {
				$target = self::reference( $value );

				if ( null !== $target ) {
					$refs[ $key ]  = $target;
					$graph[ $key ] = array( '@id' => $target );
				} elseif ( ! in_array( $key, $required, true ) ) {
					$notes[] = array( self::UNRESOLVED_REFERENCE, $key );
				}

				continue;
			}

			$accepted = self::accept( $key, $value );

			if ( null !== $accepted ) {
				$graph[ $key ] = $accepted;
			} elseif ( ! in_array( $key, $required, true ) ) {
				$notes[] = array( self::INVALID_OPTIONAL, $key );
			}
		}

		$missing = array();

		foreach ( $required as $field ) {
			if ( ! isset( $graph[ $field ] ) ) {
				$missing[] = array( self::MISSING_REQUIRED, $field );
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
	 * Removes what cannot resolve until nothing changes.
	 *
	 * A reference resolves when a surviving node of an allowed type has its identifier. An optional reference that does not
	 * is left out of its node; a required one removes its node, and the loop runs again because that node may have been the
	 * target of another reference. Every pass either removes a node or ends the loop, so there are at most as many passes
	 * as nodes. A reference that was left out is gone from the next pass, so it is reported once.
	 *
	 * @param array<int, array{id: string, type: string, node: array<string, mixed>, refs: array<string, string>}> $records The built nodes by input position.
	 * @param array<int, array<int, array{string, string}>>                                                        $notes   The notes of every node by input position.
	 * @return array{records: array<int, array{id: string, type: string, node: array<string, mixed>, refs: array<string, string>}>, notes: array<int, array<int, array{string, string}>>} The surviving records and all notes.
	 */
	private static function prune( array $records, array $notes ): array {
		$types = array();

		foreach ( $records as $record ) {
			$types[ $record['id'] ] = $record['type'];
		}

		do {
			$removed = false;

			foreach ( $records as $index => $record ) {
				foreach ( $record['refs'] as $field => $target ) {
					if ( self::resolves( $field, $target, $types ) ) {
						continue;
					}

					if ( in_array( $field, self::required_of( $record['type'] ), true ) ) {
						unset( $records[ $index ], $types[ $record['id'] ] );

						$notes[ $index ] = array( array( self::MISSING_REQUIRED, $field ) );
						$removed         = true;

						continue 2;
					}

					unset( $records[ $index ]['refs'][ $field ], $records[ $index ]['node'][ $field ] );

					$notes[ $index ][] = array( self::UNRESOLVED_REFERENCE, $field );
				}
			}
		} while ( $removed );

		return array(
			'records' => $records,
			'notes'   => $notes,
		);
	}

	/**
	 * The required fields of a type: those of a type of this class, or those of an advanced type (NodeShape).
	 *
	 * @param string $type The type of a node that survived the first gate.
	 * @return array<int, string>
	 */
	private static function required_of( string $type ): array {
		return self::REQUIRED[ $type ] ?? NodeShape::required( $type );
	}

	/**
	 * Whether a node of an allowed type with the identifier survives.
	 *
	 * @param string                $field  The reference field.
	 * @param string                $target The identifier the reference points at.
	 * @param array<string, string> $types  The type of every surviving node by identifier.
	 */
	private static function resolves( string $field, string $target, array $types ): bool {
		return isset( $types[ $target ], self::TARGETS[ $field ] ) && in_array( $types[ $target ], self::TARGETS[ $field ], true );
	}

	/**
	 * The identifier of a flat reference: an array whose only key is "@id" and whose value Url::sanitize() accepts.
	 *
	 * @param mixed $value The candidate reference.
	 * @return string|null The accepted identifier, or null for anything else.
	 */
	private static function reference( mixed $value ): ?string {
		if ( ! is_array( $value ) || 1 !== count( $value ) || ! array_key_exists( '@id', $value ) ) {
			return null;
		}

		return Url::sanitize( $value['@id'] );
	}

	/**
	 * The accepted value of a field that is not a reference.
	 *
	 * @param string $field The field: a text field (name, headline or description), url, author, image, logo, a date or the items of a trail.
	 * @param mixed  $value The candidate value.
	 * @return string|array<int|string, mixed>|null The fresh accepted value, or null when it is invalid.
	 */
	private static function accept( string $field, mixed $value ): string|array|null {
		if ( 'url' === $field ) {
			return Url::sanitize( $value );
		}

		if ( 'author' === $field ) {
			return self::inline( $value, self::AUTHOR_MEMBERS, self::AUTHOR_REQUIRED );
		}

		if ( 'image' === $field ) {
			return self::image( $value, true );
		}

		if ( 'logo' === $field ) {
			return self::image( $value, false );
		}

		if ( 'datePublished' === $field || 'dateModified' === $field ) {
			return Timestamp::accept( $value );
		}

		if ( 'itemListElement' === $field ) {
			return self::trail( $value );
		}

		return self::text( $value );
	}

	/**
	 * The normalised text: a string of at most 8,192 bytes that is not empty after Text::from_html().
	 *
	 * @param mixed $value The candidate text.
	 * @return string|null The whole normalised text, or null.
	 */
	private static function text( mixed $value ): ?string {
		if ( ! is_string( $value ) || strlen( $value ) > self::MAX_TEXT_BYTES ) {
			return null;
		}

		$text = Text::from_html( $value );

		return '' === $text ? null : $text;
	}

	/**
	 * An image or a logo: one valid URL, one inline ImageObject or, for an image only, a list of 1 to 20 of those.
	 *
	 * @param mixed $value   The candidate.
	 * @param bool  $several Whether a list is allowed.
	 * @return string|array<int|string, mixed>|null The fresh accepted value, or null when any part is invalid.
	 */
	private static function image( mixed $value, bool $several ): string|array|null {
		if ( is_string( $value ) ) {
			return Url::sanitize( $value );
		}

		if ( ! is_array( $value ) ) {
			return null;
		}

		if ( ! array_is_list( $value ) ) {
			return self::inline( $value, self::IMAGE_MEMBERS, self::IMAGE_REQUIRED );
		}

		if ( ! $several || array() === $value || count( $value ) > self::MAX_IMAGES ) {
			return null;
		}

		$list = array();

		foreach ( $value as $member ) {
			$accepted = is_string( $member ) ? Url::sanitize( $member ) : self::inline( $member, self::IMAGE_MEMBERS, self::IMAGE_REQUIRED );

			if ( null === $accepted ) {
				return null;
			}

			$list[] = $accepted;
		}

		return $list;
	}

	/**
	 * The items of a trail: a list of 2 to MAX_TRAIL_ITEMS list items whose positions are 1, 2, 3 and so on in order.
	 *
	 * @param mixed $value The candidate list.
	 * @return array<int, array<string, string|int>>|null The fresh accepted list, or null when any part is invalid.
	 */
	private static function trail( mixed $value ): ?array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) < 2 || count( $value ) > self::MAX_TRAIL_ITEMS ) {
			return null;
		}

		$list     = array();
		$expected = 0;

		foreach ( $value as $member ) {
			++$expected;

			$accepted = self::inline( $member, self::ITEM_MEMBERS, self::ITEM_REQUIRED );

			if ( null === $accepted || $expected !== $accepted['position'] ) {
				return null;
			}

			$list[] = $accepted;
		}

		return $list;
	}

	/**
	 * An inline object: an associative array whose every key is a known member with a valid value and that has all the
	 * required members. Unknown members are not passed on; they reject the whole object.
	 *
	 * @param mixed                 $value    The candidate object.
	 * @param array<string, string> $members  The allowed members and the check of each.
	 * @param array<int, string>    $required The members that must be present.
	 * @return array<string, string|int>|null A fresh array in the order of the input, or null.
	 */
	private static function inline( mixed $value, array $members, array $required ): ?array {
		if ( ! is_array( $value ) || array_is_list( $value ) || count( $value ) > count( $members ) ) {
			return null;
		}

		$object = array();

		foreach ( $value as $key => $item ) {
			if ( ! is_string( $key ) || ! isset( $members[ $key ] ) ) {
				return null;
			}

			$accepted = self::member( $members[ $key ], $item );

			if ( null === $accepted ) {
				return null;
			}

			$object[ $key ] = $accepted;
		}

		foreach ( $required as $key ) {
			if ( ! isset( $object[ $key ] ) ) {
				return null;
			}
		}

		return $object;
	}

	/**
	 * The accepted value of one member of an inline object.
	 *
	 * @param string $check The check: text, url, size (a positive integer), author_type, image_type or item_type.
	 * @param mixed  $item  The candidate value.
	 * @return string|int|null The fresh accepted value, or null.
	 */
	private static function member( string $check, mixed $item ): string|int|null {
		if ( 'text' === $check ) {
			return self::text( $item );
		}

		if ( 'url' === $check ) {
			return Url::sanitize( $item );
		}

		if ( 'size' === $check ) {
			return ( is_int( $item ) && $item > 0 ) ? $item : null;
		}

		if ( 'item_type' === $check ) {
			return 'ListItem' === $item ? 'ListItem' : null;
		}

		if ( 'author_type' === $check ) {
			foreach ( array( 'Person', 'Organization' ) as $type ) {
				if ( $type === $item ) {
					return $type;
				}
			}

			return null;
		}

		return 'ImageObject' === $item ? 'ImageObject' : null;
	}
}
