<?php
/**
 * The tools of the technical module: advanced robots directives, links between pages, image text, attachment pages, verification codes and feeds.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\MCP;

use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Domain\MetaSchema;
use MagneroSEO\Domain\Technical\AttachmentPolicy;
use MagneroSEO\Domain\Technical\Directives;
use MagneroSEO\Domain\Technical\FeedTemplate;
use MagneroSEO\Domain\Technical\Limits;
use MagneroSEO\Domain\Technical\Verification;

/**
 * Definitions only (see Tool). Six fixed tools over the one service of the technical module (Management), which the admin screen and the editor boxes use too, so the three cannot disagree:
 *
 *  - technical-settings-get and technical-settings-update (the permission SETTINGS, which only an administrator holds today; the verification codes need an administrator on top of that): the
 *    site wide choices (the switch of the module, the advanced robots directives of the site, the prev and next links, the text of images, the attachment pages, the verification codes, the
 *    feeds and the links group). An update carries "expected_revision" (the revision the read returned); a stored document at another revision is refused as stale and nothing is written. The whole input is read before
 *    anything is written, so one refused field refuses the call and names every refused field. null puts a field back to its default (an empty text for a code or a template). dry_run only checks
 *    and previews; it needs the read switch only. A stored document of a newer version or a damaged one is refused as blocked and never replaced;
 *  - technical-post-robots-get, technical-post-robots-update, technical-term-robots-get and technical-term-robots-update (the permission CONTENT and the WordPress right on that very post or term,
 *    asked first by the Guard and again by the service, for a read, a dry run and a write): the eight advanced robots directives of one object, as fields of its SEO document. They are the same fields
 *    the SEO tools of the post and the term accept; these tools read and change only these eight, with the revision of those eight. A change over another revision of the eight is refused as stale and
 *    nothing is written. The write itself is one compare-and-swap on the exact bytes of the whole stored SEO document (MetaRepository::patch_from()): when another field of the document changes in the
 *    same moment the write is refused and tried again, at most three times, each time on the document as it is then (so that field is kept) and each time after a fresh check of the revision; a write
 *    that failed or whose outcome is unknown is never repeated. What the revision cannot do is stop a writer that does not use this path: the SEO box of the editor, the REST routes and the tools of the
 *    SEO data have no basis of this kind to compare, so they can still set the same robots fields; they write by a compare-and-swap on a fresh read too, so what they do not name is kept and
 *    nothing is written over a document that changed while they wrote. The two term tools name the term by its taxonomy and its ID, as the SEO tools of a term do: the Guard asks the right on the
 *    term of that taxonomy, and a term that is not of it is not found.
 *
 * Nothing in them takes an option name, a hook, a header, a tag name, an address to request, HTML or a script as input, and no tool states that a directive is used by a search engine. The two numbers of
 * an object (max_snippet and max_video_preview) are the one rule of the domain, the same as in the SEO tools, the own REST routes and the registered meta of the core REST API: a whole number from -1 to
 * 1000000 or exactly its digits, an empty text or null unsets the field; the numbers of the settings of the site are whole numbers. A moment is a date and time with its zone.
 */
final class TechnicalSpec {

	/**
	 * The family of the tools, the word the Services of the server bind a handler to. The tools are listed under it by name ("technical-..."); the family constant of Tool is added by the owner of the
	 * catalog.
	 */
	public const FAMILY = 'technical';

	/**
	 * The pattern of a taxonomy slug: the one of the SEO tools of a term (ObjectSpec), ECMAScript compatible and exact for PCRE with the D flag the Validator uses.
	 */
	private const TAXONOMY_SLUG = '^[a-z0-9_-]{1,32}$';

	/**
	 * The tools of the technical module.
	 *
	 * @return list<Tool>
	 */
	public static function tools(): array {
		$post     = array( 'post_id' => Schema::id( 'The ID of the post, page or other supported content.' ) );
		$term     = self::term();
		$revision = array( 'expected_revision' => Schema::revision() );
		$dry      = array( 'dry_run' => Schema::dry_run() );
		$content  = Permission::CONTENT;
		$settings = Permission::SETTINGS;

		return array(
			new Tool(
				'technical-settings-get',
				self::FAMILY,
				Tool::MODE_READ,
				'Read the technical settings',
				'Reads the site wide choices of the technical module with their revision and the words and limits each choice takes: the switch of the module (off by default), the advanced robots directives of the site, the previous and next page links, the text of images, the attachment pages, the verification codes (administrators only), the feeds and the attributes of the links in the content (new tab, nofollow, sponsored path prefixes, excluded hosts). Everything is off or empty until it is changed. Needs the settings permission.',
				Schema::object(),
				$settings
			),
			new Tool(
				'technical-settings-update',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Change the technical settings',
				'Changes the groups given and leaves the others as they are; null puts a field back to its default. The whole input is checked before anything is written, and a refused field refuses the call and is named. Needs expected_revision (from technical-settings-get); a stored document at another revision is refused as stale. With dry_run it only checks and previews. A verification code is only published as a meta tag on the home page: nothing is requested from any provider and nothing says an account is verified. A directive of the robots group is added to the one robots tag and never removes a restriction another source set. Needs the settings permission, and an administrator for the verification codes.',
				Schema::object(
					$revision + $dry + array(
						'enabled'      => Schema::flag( 'The switch of the module.' ),
						'robots'       => self::robots_group(),
						'pagination'   => Schema::object( array( 'links' => Schema::nullable( Schema::flag( 'Write the previous and next page links of paginated pages.' ) ) ) ),
						'media'        => Schema::object(
							array(
								'alt'            => Schema::nullable( Schema::flag( 'Make the alt text of images that have none.' ) ),
								'alt_template'   => Schema::nullable( Schema::text( Limits::MEDIA_TEMPLATE_CHARS, 'A template of {title} and {filename}.' ) ),
								'title'          => Schema::nullable( Schema::flag( 'Make the title of images that have none.' ) ),
								'title_template' => Schema::nullable( Schema::text( Limits::MEDIA_TEMPLATE_CHARS, 'A template of {title} and {filename}.' ) ),
							)
						),
						'attachments'  => Schema::object(
							array(
								'policy'   => Schema::nullable( Schema::choice( AttachmentPolicy::POLICIES, 'What happens to the page of an attachment.' ) ),
								'fallback' => Schema::nullable( Schema::choice( AttachmentPolicy::FALLBACKS, 'What happens when a redirect has no page to go to.' ) ),
							)
						),
						'verification' => self::verification_group(),
						'feed'         => Schema::object(
							array(
								'content' => Schema::nullable( Schema::flag( 'Add the text before and after the content of the entries of the feeds.' ) ),
								'before'  => Schema::nullable( Schema::text( Limits::FEED_TEMPLATE_CHARS, 'A plain text template of {title} {permalink} {site_title} {site_url} {author} {author_url}.' ) ),
								'after'   => Schema::nullable( Schema::text( Limits::FEED_TEMPLATE_CHARS, 'A plain text template of {title} {permalink} {site_title} {site_url} {author} {author_url}.' ) ),
								'robots'  => Schema::nullable( Schema::choice( FeedTemplate::ROBOTS, 'Whether the feeds carry an X-Robots-Tag: noindex header.' ) ),
							)
						),
						'links'        => self::links_group(),
					),
					array( 'expected_revision' )
				),
				$settings
			),
			new Tool(
				'technical-post-robots-get',
				self::FAMILY,
				Tool::MODE_READ,
				'Read the advanced robots directives of a post',
				'Reads the eight advanced robots directives stored for one post (null means not chosen), what the site chooses, what holds for the post after the site choice and what its robots tag would add, with the revision of the eight fields. Needs the right to edit that post.',
				Schema::object( $post, array( 'post_id' ) ),
				$content,
				null,
				Tool::OBJECT_POST
			),
			new Tool(
				'technical-post-robots-update',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Change the advanced robots directives of a post',
				'Changes the robots fields given in "fields" of one post and leaves the others as they are; null unsets a field (the site choice applies). Needs expected_revision (from technical-post-robots-get): a change to the eight robots fields since the read is refused as stale and nothing is written. The write is one compare-and-swap on the stored SEO document, tried again at most three times when another field of the document changes at the same moment; a writer that does not use this path (the SEO box, the REST routes, the SEO tools) writes only the fields it names, on a fresh read, but does not check this revision, so it can still set the same robots fields. A switch that is false says this post does not ask for the directive; it never removes a restriction another source set. A number is a whole number from -1 to 1000000 or exactly its digits. With dry_run it only checks and previews. Needs the right to edit that post.',
				Schema::object( $post + $revision + $dry + array( 'fields' => self::fields() ), array( 'post_id', 'fields', 'expected_revision' ) ),
				$content,
				null,
				Tool::OBJECT_POST
			),
			new Tool(
				'technical-term-robots-get',
				self::FAMILY,
				Tool::MODE_READ,
				'Read the advanced robots directives of a term',
				'Reads the eight advanced robots directives stored for one term (null means not chosen), what the site chooses, what holds for the term after the site choice and what its robots tag would add, with the revision of the eight fields. The term is named by its taxonomy and its ID. Needs the right to edit that term.',
				Schema::object( $term, array( 'taxonomy', 'term_id' ) ),
				$content,
				null,
				Tool::OBJECT_TERM
			),
			new Tool(
				'technical-term-robots-update',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Change the advanced robots directives of a term',
				'Changes the robots fields given in "fields" of one term and leaves the others as they are; null unsets a field (the site choice applies). Needs expected_revision (from technical-term-robots-get): a change to the eight robots fields since the read is refused as stale and nothing is written. The write is one compare-and-swap on the stored SEO document, tried again at most three times when another field of the document changes at the same moment; a writer that does not use this path (the SEO box, the REST routes, the SEO tools) writes only the fields it names, on a fresh read, but does not check this revision, so it can still set the same robots fields. A switch that is false says this term does not ask for the directive; it never removes a restriction another source set. A number is a whole number from -1 to 1000000 or exactly its digits. The term is named by its taxonomy and its ID. With dry_run it only checks and previews. Needs the right to edit that term.',
				Schema::object( $term + $revision + $dry + array( 'fields' => self::fields() ), array( 'taxonomy', 'term_id', 'fields', 'expected_revision' ) ),
				$content,
				null,
				Tool::OBJECT_TERM
			),
		);
	}

	/**
	 * The two fields that name a term: its taxonomy and its ID. The Guard asks the right on the term OF THAT TAXONOMY, so a term tool that did not take the taxonomy could never be called (the input
	 * check refused it as an unknown field when given and the Guard refused the call as one without an object when not).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function term(): array {
		return array(
			'taxonomy' => self::taxonomy(),
			'term_id'  => Schema::id( 'The ID of the term (a category, a tag or another supported taxonomy term).' ),
		);
	}

	/**
	 * The slug of a taxonomy, in the shape the SEO tools of a term take it (see ObjectSpec): lowercase letters, digits, underscores and hyphens, at most 32.
	 *
	 * @return array<string, mixed>
	 */
	private static function taxonomy(): array {
		return array(
			'type'        => 'string',
			'pattern'     => self::TAXONOMY_SLUG,
			'description' => 'The taxonomy slug of the term, for example category.',
		);
	}

	/**
	 * The robots group of the settings: the same eight directives, each also null.
	 *
	 * @return array<string, mixed>
	 */
	private static function robots_group(): array {
		return Schema::object(
			array(
				'nosnippet'         => Schema::nullable( Schema::flag( 'No text or video snippet.' ) ),
				'noimageindex'      => Schema::nullable( Schema::flag( 'Do not index the images of the page.' ) ),
				'notranslate'       => Schema::nullable( Schema::flag( 'Do not offer a translation of the page.' ) ),
				'noarchive'         => Schema::nullable( Schema::flag( 'Historical: Google does not use it; other engines may.' ) ),
				'max_snippet'       => Schema::nullable( Schema::whole( -1, MetaSchema::NUMBER_MAX, '-1 no limit, 0 no text snippet, or the most characters.' ) ),
				'max_video_preview' => Schema::nullable( Schema::whole( -1, MetaSchema::NUMBER_MAX, '-1 no limit, 0 no video preview, or the most seconds.' ) ),
				'max_image_preview' => Schema::nullable( Schema::choice( Directives::IMAGE_PREVIEWS, 'The largest image preview.' ) ),
				'unavailable_after' => Schema::nullable( Schema::text( 25, 'A date and time with its zone, such as 2026-12-31T23:59:59Z; stored in UTC.' ) ),
			),
			array(),
			'The advanced robots directives of the whole site.'
		);
	}

	/**
	 * The links group of the settings: the two switches of external links and the two complete lists (null puts a field back to its default, false or the empty list). The rules of an entry
	 * are LinkPolicy's and are checked by the service; the schema only bounds the shape.
	 *
	 * @return array<string, mixed>
	 */
	private static function links_group(): array {
		return Schema::object(
			array(
				'external_new_tab'   => Schema::nullable( Schema::flag( 'Open external links that have no target of their own in a new tab, with rel noopener. A target the author wrote is kept.' ) ),
				'external_nofollow'  => Schema::nullable( Schema::flag( 'Add rel nofollow to external http and https links.' ) ),
				'sponsored_prefixes' => Schema::nullable( Schema::array_of( Schema::text( Limits::LINK_PREFIX_BYTES, 'A path of this site from its root, such as /go/; no query or fragment.', 2 ), Limits::LINK_PREFIXES, 'The complete list of path prefixes whose links get rel sponsored; it replaces the stored list.', 0, true ) ),
				'excluded_hosts'     => Schema::nullable( Schema::array_of( Schema::text( Limits::LINK_HOST_BYTES, 'A host in its ASCII form, such as example.com; it covers its subdomains. No scheme, port, path or wildcard.', 3 ), Limits::LINK_HOSTS, 'The complete list of hosts whose links are never treated as external; it replaces the stored list.', 0, true ) ),
			),
			array(),
			'The attributes of the links in the content of posts, set when a public page is shown; nothing is stored in the posts. Off and empty by default.'
		);
	}

	/**
	 * The verification group of the settings: one code per provider (an empty text or null removes it).
	 *
	 * @return array<string, mixed>
	 */
	private static function verification_group(): array {
		$properties = array();

		foreach ( Verification::PROVIDERS as $provider => $name ) {
			$properties[ $provider ] = Schema::nullable( Schema::text( Limits::VERIFICATION_CODE_BYTES, 'The code of ' . Verification::LABELS[ $provider ] . ', written as the meta tag "' . $name . '" on the home page; letters, digits and . _ ~ + / = - only.' ) );
		}

		return Schema::object( $properties, array(), 'The verification codes (administrators only).' );
	}

	/**
	 * The "fields" object of the two update tools of an object: the eight robots fields by their name in the SEO document, each also null. A number is a whole number or exactly its digits (the
	 * description of the domain rule is ObjectSpec::robots_number(), shared by every interface, because Schema::nullable() takes one scalar type and would lose the union), a moment a date and
	 * time with its zone.
	 *
	 * @return array<string, mixed>
	 */
	private static function fields(): array {
		$properties = array();

		foreach ( MetaSchema::ROBOTS_FIELDS as $field ) {
			if ( in_array( $field, MetaSchema::BOOL_FIELDS, true ) ) {
				$properties[ $field ] = Schema::nullable( Schema::flag() );
			} elseif ( in_array( $field, MetaSchema::NUMBER_FIELDS, true ) ) {
				$properties[ $field ] = ObjectSpec::robots_number( ObjectSpec::ROBOTS_NUMBER_WORDS );
			} elseif ( isset( MetaSchema::CHOICE_FIELDS[ $field ] ) ) {
				$properties[ $field ] = Schema::nullable( Schema::choice( MetaSchema::CHOICE_FIELDS[ $field ] ) );
			} else {
				$properties[ $field ] = Schema::nullable( Schema::text( MetaSchema::TEXT_LIMITS[ $field ], 'A date and time with its zone, such as 2026-12-31T23:59:59Z; stored in UTC.' ) );
			}
		}

		return Schema::object( $properties, array(), 'The robots fields to change; null unsets a field.' );
	}
}
