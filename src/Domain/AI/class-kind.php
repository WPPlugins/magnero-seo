<?php
/**
 * The kinds of suggestion.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AI;

/**
 * The closed list of what the family can suggest, each of which is only ever a DRAFT that a person approves before anything is written: the SEO title and the SEO description of a post, the questions and answers of a
 * FAQ entry and the steps of a how-to entry of the advanced schema of a post (both are validated by the very reader of the typed schema, and both are written switched OFF), and the alternative text of an image of the
 * media library. A suggestion for an image needs the image itself to be sent, which has its own separate setting (off by default), its own explicit consent to that exact image and request and its own budget. The provider's image interface is documented (Contract::IMAGES, which only says that: it grants nothing and says nothing of an account's access, the cost or the quality), so the kind is no longer refused for that reason; it is still refused whenever the separate setting, the consent or any other guard is missing. Nothing here has been run.
 */
final class Kind {

	/**
	 * The SEO title of a post.
	 */
	public const TITLE = 'title';

	/**
	 * The SEO description of a post.
	 */
	public const DESCRIPTION = 'description';

	/**
	 * The questions and answers of a FAQ entry of a post.
	 */
	public const FAQ = 'faq';

	/**
	 * The steps of a how-to entry of a post.
	 */
	public const HOWTO = 'howto';

	/**
	 * The alternative text of an image.
	 */
	public const ALT = 'alt';

	/**
	 * Every kind, in the order the lists of the family keep.
	 *
	 * @return list<string>
	 */
	public static function all(): array {
		return array( self::TITLE, self::DESCRIPTION, self::FAQ, self::HOWTO, self::ALT );
	}

	/**
	 * Whether a value is a kind.
	 *
	 * @param mixed $value The value.
	 */
	public static function is( mixed $value ): bool {
		return is_string( $value ) && in_array( $value, self::all(), true );
	}

	/**
	 * What kind of stored object the suggestion is for: "post" for every kind but the alternative text, which is for an "attachment".
	 *
	 * @param string $kind The kind.
	 */
	public static function object_type( string $kind ): string {
		return self::ALT === $kind ? 'attachment' : 'post';
	}

	/**
	 * Whether the kind needs the image to be sent (and so a consent, a budget and a contract of its own).
	 *
	 * @param string $kind The kind.
	 */
	public static function needs_image( string $kind ): bool {
		return self::ALT === $kind;
	}

	/**
	 * Whether the suggestion is a typed schema entry (read by the reader of the advanced schema and written switched off).
	 *
	 * @param string $kind The kind.
	 */
	public static function is_schema( string $kind ): bool {
		return self::FAQ === $kind || self::HOWTO === $kind;
	}

	/**
	 * The type of the advanced schema a schema kind makes an entry of, an empty text for the other kinds.
	 *
	 * @param string $kind The kind.
	 */
	public static function schema_type( string $kind ): string {
		return match ( $kind ) {
			self::FAQ => 'FAQPage',
			self::HOWTO => 'HowTo',
			default => '',
		};
	}
}
