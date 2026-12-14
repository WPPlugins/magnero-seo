<?php
/**
 * Reads the content of a post that may be sent to the model.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\AI;

use Closure;
use MagneroSEO\Domain\AI\Content;
use MagneroSEO\Domain\AI\ContentSource;
use MagneroSEO\Domain\AI\Contract;
use MagneroSEO\Domain\AI\Kind;
use MagneroSEO\Domain\AI\Limits;
use MagneroSEO\Domain\AI\Settings;
use MagneroSEO\Domain\Text;
use MagneroSEO\Infrastructure\WordPress\Analysis\Policy\ContentLocale;
use MagneroSEO\Infrastructure\WordPress\MetaRepository;
use MagneroSEO\Infrastructure\WordPress\ObjectFacts;
use WP_Post;

/**
 * The only place that turns a stored post into something that can leave the site. It applies the protections BEFORE a single word is read, in this order, and answers with a fixed word the first time one fails:
 * "kind" (not a kind of suggestion), "image_unverified" (the kind needs an image and the contract of images is not established), "images_disabled" (the settings do not allow the images to be sent) or "attachment_unsupported", "not_found" (no such post), "forbidden" (the person may not edit
 * this post: the right is the one of WordPress on the object, asked for the person given, and a tool or a screen cannot widen it), "not_public" (the status is not "publish", a password protects it, or its type is not one
 * that can be viewed on the front end: drafts, private, pending, scheduled and protected content is never read, whatever asks for it), "type_not_chosen" (the post type was not chosen in the settings) and "empty" (no part
 * holds any text). A "forbidden" is answered before anything about the status is told, so a person who may not edit a post learns nothing of it.
 *
 * What is read, and only this: the title of the post, its explicit excerpt (never an automatic one), the SEO title and the SEO description that are stored for it (the templates as written), and the text of its body with the
 * shortcodes, the tags, the comments of the block editor and the entities taken out (plain text). Each part is cut at its bound (Limits::FIELD_CHARS, Limits::CONTENT_CHARS) and a part that was cut is named in the content.
 * Nothing else of the post is read: no meta of other plugins, no author, no comment, no taxonomy, no custom field, no URL of an attachment, no revision. The language is the locale of the content of this post when a ContentLocale
 * was given (the multilingual layer, asked for only once every protection above passed), else the one of the site; it is never the language of the screen of the person.
 *
 * The alternative text of an attachment is read here only when the contract of images is established, the settings allow the images AND an AttachmentReader was given: then exactly that kind is handed to it, after the gate above and before nothing else
 * of this class is touched. Without the contract the answer stays "image_unverified" and no attachment, meta or file is looked at; with the contract and the images off it is "images_disabled" (still nothing is looked at);
 * with both and no reader it is "attachment_unsupported".
 */
final class ContentReader implements ContentSource {

	/**
	 * Creates the reader.
	 *
	 * @param Closure               $can_edit Takes a person's ID and a post ID and returns whether that person may edit that post.
	 * @param ContentLocale|null    $locale   The locale of the content of a post, asked for only after every protection passed; null for the site locale.
	 * @param AttachmentReader|null $images   The reader of the image of an attachment for the alternative text; null when none is wired.
	 *
	 * @phpstan-param Closure(int, int): bool $can_edit
	 */
	public function __construct( private readonly Closure $can_edit, private readonly ?ContentLocale $locale = null, private readonly ?AttachmentReader $images = null ) {
	}

	/**
	 * Reads the content of a post for a kind of suggestion, or says why it cannot be read.
	 *
	 * @param string   $kind      The kind.
	 * @param int      $object_id The post.
	 * @param Settings $settings  The settings (the post types that were chosen).
	 * @param int      $user      The person the content is read for.
	 * @return Content|string The content, or the word of the refusal.
	 */
	public function read( string $kind, int $object_id, Settings $settings, int $user ): Content|string {
		if ( ! Kind::is( $kind ) ) {
			return 'kind';
		}

		if ( Kind::needs_image( $kind ) ) {
			if ( ! Contract::images() ) {
				return 'image_unverified';
			}

			// The choice of the images is its own setting: no module switch, key or text consent stands for it, and it is read BEFORE the attachment, its metadata, its path or a byte of its file.
			if ( ! $settings->images_enabled() ) {
				return 'images_disabled';
			}

			return Kind::ALT === $kind && null !== $this->images ? $this->images->read( $object_id, $settings, $user ) : 'attachment_unsupported';
		}

		$post = $object_id > 0 ? get_post( $object_id ) : null;

		if ( ! $post instanceof WP_Post ) {
			return 'not_found';
		}

		if ( true !== ( $this->can_edit )( $user, $post->ID ) ) {
			return 'forbidden';
		}

		if ( ObjectFacts::visibility( $post )['restricted'] || ! is_post_type_viewable( $post->post_type ) ) {
			return 'not_public';
		}

		if ( ! $settings->allows_type( $post->post_type ) ) {
			return 'type_not_chosen';
		}

		// Only here, after the post was found, the person may edit it, it is public and its type was chosen: the language of a post is never a reason to read it. It is the locale of the
		// content of THIS post (the site locale when none is known), never the language of the screen of the person.
		$language = str_replace( ' ', '', null === $this->locale ? get_locale() : $this->locale->of( $post ) );
		$seo      = MetaRepository::for_posts()->get( $post->ID );
		$cut      = array();
		$parts    = array(
			'title'           => self::part( $post->post_title, Limits::FIELD_CHARS, 'title', $cut ),
			'excerpt'         => self::part( $post->post_excerpt, Limits::FIELD_CHARS, 'excerpt', $cut ),
			'seo_title'       => self::part( (string) ( $seo['title'] ?? '' ), Limits::FIELD_CHARS, 'seo_title', $cut ),
			'seo_description' => self::part( (string) ( $seo['description'] ?? '' ), Limits::FIELD_CHARS, 'seo_description', $cut ),
			'text'            => self::part( self::body( $post->post_content ), Limits::CONTENT_CHARS, 'text', $cut ),
		);

		return Content::make( $kind, 'post', $post->ID, '' === $language ? 'en_US' : $language, $parts, $cut ) ?? 'empty';
	}

	/**
	 * Rebuilds only the SEO parts of an already authorized content read from journal-before values.
	 *
	 * @param Content                    $content The current authorized content.
	 * @param array<string, string|null> $before Proven prior SEO values, never transport input.
	 * @param array<string, string>      $after Expected current SEO parts from the same journal.
	 */
	public static function before( Content $content, array $before, array $after ): ?Content {
		$names = array(
			'title'       => 'seo_title',
			'description' => 'seo_description',
		);
		$parts = $content->parts;
		$cut   = $content->cut;
		if ( array_keys( $before ) !== array_keys( $after ) ) {
			return null;
		}
		foreach ( $before as $field => $value ) {
			if ( ! isset( $names[ $field ] ) || ( null !== $value && ! is_string( $value ) ) ) {
				return null;
			}
			$name         = $names[ $field ];
			$expected_cut = array();
			if ( ! is_string( $after[ $field ] ) || self::part( $after[ $field ], Limits::FIELD_CHARS, $name, $expected_cut ) !== $parts[ $name ] ) {
				return null;
			}
			$cut            = array_values( array_diff( $cut, array( $name ) ) );
			$parts[ $name ] = self::part( (string) $value, Limits::FIELD_CHARS, $name, $cut );
		}
		return Content::make( $content->kind, $content->object_type, $content->object_id, $content->language, $parts, $cut );
	}

	/**
	 * The plain text of the body of a post: the shortcodes (registered or not), the tags, the comments of the block editor and the entities taken out.
	 *
	 * @param string $content The stored content.
	 */
	private static function body( string $content ): string {
		$text = strip_shortcodes( $content );
		$text = (string) preg_replace( '/\[\/?[A-Za-z0-9_-]+(?:\s[^\]]*)?\]/', ' ', $text );

		return wp_strip_all_tags( $text );
	}

	/**
	 * One part: plain text, cut at its bound; the name is added to the list of the cut parts when it was cut.
	 *
	 * @param string $raw  The stored text.
	 * @param int    $max  The most characters.
	 * @param string $name The name of the part.
	 * @param array  $cut  The list of the cut parts (added to).
	 *
	 * @phpstan-param list<string> $cut
	 */
	private static function part( string $raw, int $max, string $name, array &$cut ): string {
		$text = Text::from_html( $raw );

		if ( Text::length( $text ) <= $max ) {
			return $text;
		}

		$cut[] = $name;

		return Text::truncate( $text, $max );
	}
}
