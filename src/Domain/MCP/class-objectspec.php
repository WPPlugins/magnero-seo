<?php
/**
 * The tools of the SEO data of one post or one term, and the searches that find them.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\MCP;

use MagneroSEO\Domain\MetaSchema;
use MagneroSEO\Domain\Url;

/**
 * Definitions only (see Tool). The fourteen base SEO fields of a post or a term keep following the WordPress right on that object (edit_post, edit_term) and
 * no policy permission: the tools do not widen who may change them, they only add the opt-in and the write switch. The eight advanced robots directives need
 * the content permission of the role policy on top of that right when a call changes them (the handler asks it, not the Guard, because only the document
 * says whether a directive changes). The searches list only what the caller may edit.
 */
final class ObjectSpec {

	/**
	 * The slug pattern of a post type or a taxonomy.
	 */
	private const SLUG = '^[a-z0-9_-]{1,32}$';

	/**
	 * The text form of a robots number (MetaSchema::NUMBER_FIELDS): exactly "-1", "0", a whole number from 1 to 999999 without a leading zero, or "1000000" (MetaSchema::NUMBER_MAX), or
	 * nothing at all (the empty text unsets the field, like every text field). No sign but the one of "-1", no space, no fraction and no exponent: it is the rule of Directives::number()
	 * written as a pattern. The pattern is ECMAScript compatible (a client may compile it) and also exact for PCRE without the D flag, which is what core REST uses: "$" alone would let
	 * a trailing line feed through there, and "(?!\n)" after it closes that.
	 */
	public const ROBOTS_NUMBER_PATTERN = '^(?:-1|0|[1-9][0-9]{0,5}|1000000)?$(?!\n)';

	/**
	 * What a robots number field says about itself in every schema that describes it.
	 */
	public const ROBOTS_NUMBER_WORDS = '-1 no limit, 0 none, or a whole number up to 1000000, given as a whole number or as exactly its digits; an empty text or null unsets it. A decimal, an exponent, a sign other than the one of -1, a leading zero, a space and a switch are refused.';

	/**
	 * The tools of the SEO data of an object.
	 *
	 * @return list<Tool>
	 */
	public static function tools(): array {
		$post = array( 'post_id' => Schema::id( 'The ID of the post, page or other supported content.' ) );
		$term = array(
			'taxonomy' => self::slug( 'The taxonomy slug, for example category.' ),
			'term_id'  => Schema::id( 'The ID of the term.' ),
		);

		return array(
			new Tool(
				'posts-find',
				Tool::FAMILY_SEO,
				Tool::MODE_READ,
				'Find posts',
				'Lists posts the caller may edit, newest first, at most 50 a page: ID, type, status, title and the modified time. Use it to find the post_id the other tools need.',
				Schema::object(
					array(
						'search'    => Schema::text( 100, 'Words to look for in the title and content.' ),
						'post_type' => self::slug( 'A post type slug; a supported type only.' ),
						'page'      => Schema::page( 100 ),
						'per_page'  => Schema::whole( 1, 50, 'Posts a page; the default is 20.' ),
					)
				),
				null,
				'edit_posts'
			),
			new Tool(
				'post-seo-get',
				Tool::FAMILY_SEO,
				Tool::MODE_READ,
				'Read the SEO data of a post',
				'Reads the SEO fields stored for one post (title, description, canonical, robots, social and schema choices; null means not set) and their fingerprint. The document is read fresh from the database, and the fingerprint is the one an update of the same document accepts. Needs the right to edit that post.',
				Schema::object( $post, array( 'post_id' ) ),
				null,
				null,
				Tool::OBJECT_POST
			),
			new Tool(
				'post-seo-update',
				Tool::FAMILY_SEO,
				Tool::MODE_WRITE,
				'Change the SEO data of a post',
				'Changes the SEO fields given in "fields" of one post and leaves the others as they are; null or an empty text unsets a field. Validated by the same schema as the editor box. With dry_run it only validates and previews. The document is read fresh, the fingerprint is compared on that read and the write changes the stored row only while it still holds exactly that read (a compare-and-swap): with expected_fingerprint, a document that changed in between is refused as stale and nothing is written; without it the change is merged onto the document as it is then, at most three times, and the fields it does not name are kept. Setting, changing or removing one of the eight advanced robots directives (the robots_ fields) needs the content permission of the role policy as well as the right to edit that post; a request that names a directive with the value it already has changes none and needs nothing. A refused request writes nothing, base fields included. Needs the right to edit that post.',
				Schema::object(
					$post + array(
						'fields'               => self::fields(),
						'dry_run'              => Schema::dry_run(),
						'expected_fingerprint' => Schema::fingerprint(),
					),
					array( 'post_id', 'fields' )
				),
				null,
				null,
				Tool::OBJECT_POST
			),
			new Tool(
				'terms-find',
				Tool::FAMILY_SEO,
				Tool::MODE_READ,
				'Find terms',
				'Lists the terms of one supported taxonomy that the caller may edit, at most 50 a page: ID, name, slug and count. Use it to find the term_id the other tools need.',
				Schema::object(
					array(
						'taxonomy' => self::slug( 'The taxonomy slug, for example category.' ),
						'search'   => Schema::text( 100, 'Words to look for in the name.' ),
						'page'     => Schema::page( 100 ),
						'per_page' => Schema::whole( 1, 50, 'Terms a page; the default is 20.' ),
					),
					array( 'taxonomy' )
				),
				null,
				'edit_posts'
			),
			new Tool(
				'term-seo-get',
				Tool::FAMILY_SEO,
				Tool::MODE_READ,
				'Read the SEO data of a term',
				'Reads the SEO fields stored for one term and their fingerprint. The document is read fresh from the database, and the fingerprint is the one an update of the same document accepts. Needs the right to edit that term.',
				Schema::object( $term, array( 'taxonomy', 'term_id' ) ),
				null,
				null,
				Tool::OBJECT_TERM
			),
			new Tool(
				'term-seo-update',
				Tool::FAMILY_SEO,
				Tool::MODE_WRITE,
				'Change the SEO data of a term',
				'Changes the SEO fields given in "fields" of one term and leaves the others as they are; null or an empty text unsets a field. With dry_run it only validates and previews. The document is read fresh, the fingerprint is compared on that read and the write changes the stored row only while it still holds exactly that read (a compare-and-swap): with expected_fingerprint, a document that changed in between is refused as stale and nothing is written; without it the change is merged onto the document as it is then, at most three times, and the fields it does not name are kept. Setting, changing or removing one of the eight advanced robots directives (the robots_ fields) needs the content permission of the role policy as well as the right to edit that term; a request that names a directive with the value it already has changes none and needs nothing. A refused request writes nothing, base fields included. Needs the right to edit that term.',
				Schema::object(
					$term + array(
						'fields'               => self::fields(),
						'dry_run'              => Schema::dry_run(),
						'expected_fingerprint' => Schema::fingerprint(),
					),
					array( 'taxonomy', 'term_id', 'fields' )
				),
				null,
				null,
				Tool::OBJECT_TERM
			),
		);
	}

	/**
	 * The "fields" object of the two update tools: every SEO field, each also null.
	 *
	 * @return array<string, mixed>
	 */
	private static function fields(): array {
		$properties = array();

		foreach ( MetaSchema::FIELDS as $field ) {
			if ( in_array( $field, MetaSchema::BOOL_FIELDS, true ) ) {
				$properties[ $field ] = Schema::nullable( Schema::flag() );
			} elseif ( in_array( $field, MetaSchema::URL_FIELDS, true ) ) {
				$properties[ $field ] = Schema::nullable( Schema::text( Url::MAX_LENGTH, 'An absolute http or https address.' ) );
			} elseif ( in_array( $field, MetaSchema::NUMBER_FIELDS, true ) ) {
				$properties[ $field ] = self::robots_number( self::ROBOTS_NUMBER_WORDS );
			} elseif ( in_array( $field, MetaSchema::DATETIME_FIELDS, true ) ) {
				$properties[ $field ] = Schema::nullable( Schema::text( MetaSchema::TEXT_LIMITS[ $field ], 'A date and time with its zone, such as 2026-12-31T23:59:59Z; stored in UTC. Template tokens do not apply. An empty text or null unsets it.' ) );
			} elseif ( isset( MetaSchema::CHOICE_FIELDS[ $field ] ) ) {
				$properties[ $field ] = Schema::nullable( Schema::choice( array( '', ...MetaSchema::CHOICE_FIELDS[ $field ] ) ) );
			} else {
				$properties[ $field ] = Schema::nullable( Schema::text( MetaSchema::TEXT_LIMITS[ $field ] ?? 1000 ) );
			}
		}

		return Schema::object( $properties, array(), 'The SEO fields to change. Text fields may use template tokens such as {title} and {site_title}.' );
	}

	/**
	 * The schema of a robots number (MetaSchema::NUMBER_FIELDS) for every interface that takes one: the tools of this family, the tools of the technical module, the own REST routes and
	 * the registered meta of the core REST API. It is the one description of the domain rule (Directives::number()): a whole number from -1 to MetaSchema::NUMBER_MAX, or its canonical
	 * decimal text, or the empty text or null, which unset the field. Nothing else is a number: not a decimal, not an exponent, not a switch, not a list.
	 *
	 * The type list has the text FIRST on purpose. Core REST picks the first type of the list that fits the value, and it converts the value to that type: with the integer first, "0160",
	 * " 160" and "1e2" would all be read as an integer and turned into 160 before the domain saw them, and a stored "160" would be shown as the number 160. With the text first a text stays a
	 * text (and the pattern judges it) and only a real integer is an integer. The one thing a schema cannot refuse is a decimal that is whole (160.0): core reads it as an integer; the
	 * Validator of the tools and the domain refuse it, and the registered meta of the terms has its own check (MetaRegistration).
	 *
	 * @param string $description What the field is; none when empty.
	 * @return array<string, mixed>
	 */
	public static function robots_number( string $description = '' ): array {
		$schema = array(
			'type'      => array( 'string', 'integer', 'null' ),
			'minimum'   => -1,
			'maximum'   => MetaSchema::NUMBER_MAX,
			'maxLength' => strlen( (string) MetaSchema::NUMBER_MAX ),
			'pattern'   => self::ROBOTS_NUMBER_PATTERN,
		);

		return '' === $description ? $schema : array_merge( $schema, array( 'description' => $description ) );
	}

	/**
	 * A slug of a post type or a taxonomy.
	 *
	 * @param string $description What the slug names.
	 * @return array<string, mixed>
	 */
	private static function slug( string $description ): array {
		return array(
			'type'        => 'string',
			'pattern'     => self::SLUG,
			'description' => $description,
		);
	}
}
