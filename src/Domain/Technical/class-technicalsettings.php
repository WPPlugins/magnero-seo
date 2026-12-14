<?php
/**
 * The settings document of the technical module.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Technical;

use MagneroSEO\Domain\Issue;

/**
 * The versioned document that holds every site wide choice of the technical module (the "magneroseo_technical_settings" option of the register of owned data): the
 * switch of the module, the advanced robots directives of the site, the prev and next links of paginated pages, the text of images, the policy of attachment pages,
 * the verification codes of search engines, the text and robots header of feeds and the attributes of the links of a text. It is complete and canonical: every key is always
 * there, in one fixed order, so the same settings are always the same bytes (the stored text is compared byte for byte by the store).
 *
 * Everything is off or empty until an owner says otherwise: the module is off, no directive is chosen, no link is written, no image text is made, attachment pages are left as
 * WordPress has them, no code is stored, feeds are untouched and say nothing about robots, and no link of a text is given a target or a rel.
 *
 * Reading a stored value is strict and closed: a document of a newer version, a document with an unknown key, a wrong type or a value that is not exactly what this class
 * writes is NEWER or INVALID; nothing is used from it and it is never replaced (the store answers BLOCKED to a write). Nothing is repaired or guessed. A change is made only
 * by with_patch(), which reads the WHOLE patch before it changes anything: a patch with one refused value returns the issues of all of them and no settings.
 *
 * Version 2 added the links group (last). A stored document of version 1 is read when, and only when, it is EXACTLY what version 1 of this class wrote (the same keys in the same
 * order, the same types and the same canonical values, and no links group): it is then read as the same settings with the links group at its defaults, in memory only. Nothing is
 * written on a read; the stored bytes (and so the revision) stay those of version 1 until a change is written, which stores version 2 with every other field as it was. A version 1
 * document that is not exactly that (a damaged one, one with a links group or any other extra key) is INVALID and is never replaced.
 *
 * The shape of a patch is the shape of the document, with only the keys that change; null (and an empty text where a text is expected) puts a field back to its default:
 *
 *   enabled: bool
 *   robots: nosnippet, noimageindex, notranslate, noarchive (bool|null), max_snippet, max_video_preview (-1 or a whole number, or its text, or null),
 *           max_image_preview (none|standard|large|null), unavailable_after (a date and time with its zone, or null)
 *   pagination: links (bool)
 *   media: alt, title (bool), alt_template, title_template (a template of {title} and {filename})
 *   attachments: policy (off|redirect_parent|noindex), fallback (noindex|not_found)
 *   verification: google, bing, yandex, pinterest, baidu (a code, or an empty text to remove it)
 *   feed: content (bool), before, after (a template of the six feed placeholders), robots (inherit|noindex)
 *   links: external_new_tab, external_nofollow (bool), sponsored_prefixes, excluded_hosts (a complete list of texts that replaces the stored one; see LinkPolicy)
 */
final class TechnicalSettings {

	/**
	 * The format of the document.
	 */
	public const VERSION = 2;

	/**
	 * The format before the links group, still read (see the class comment).
	 */
	public const LEGACY_VERSION = 1;

	/**
	 * Nothing is stored.
	 */
	public const ABSENT = 'absent';

	/**
	 * A document of this version that this class reads exactly.
	 */
	public const CURRENT = 'current';

	/**
	 * A document of a newer version.
	 */
	public const NEWER = 'newer';

	/**
	 * Something else: not a document of this class.
	 */
	public const INVALID = 'invalid';

	/**
	 * Creates the settings from a complete document; defaults(), from_document() and with_patch() are the way in.
	 *
	 * @param array<string, mixed> $data A complete, canonical document.
	 */
	private function __construct( private readonly array $data ) {
	}

	/**
	 * The settings of a site that never chose anything.
	 */
	public static function defaults(): self {
		return new self(
			array(
				'v'            => self::VERSION,
				'enabled'      => false,
				'robots'       => Directives::none()->to_array(),
				'pagination'   => array( 'links' => false ),
				'media'        => array(
					'alt'            => false,
					'alt_template'   => MediaText::DEFAULT_TEMPLATE,
					'title'          => false,
					'title_template' => MediaText::DEFAULT_TEMPLATE,
				),
				'attachments'  => array(
					'policy'   => AttachmentPolicy::OFF,
					'fallback' => AttachmentPolicy::FALLBACK_NOINDEX,
				),
				'verification' => array_fill_keys( array_keys( Verification::PROVIDERS ), '' ),
				'feed'         => array(
					'content' => false,
					'before'  => '',
					'after'   => '',
					'robots'  => FeedTemplate::ROBOTS_INHERIT,
				),
				'links'        => array(
					'external_new_tab'   => false,
					'external_nofollow'  => false,
					'sponsored_prefixes' => array(),
					'excluded_hosts'     => array(),
				),
			)
		);
	}

	/**
	 * What a stored value is for this build.
	 *
	 * @param mixed $document The decoded stored document, null when nothing is stored.
	 * @return string One of ABSENT, CURRENT, NEWER, INVALID.
	 */
	public static function inspect( mixed $document ): string {
		if ( null === $document ) {
			return self::ABSENT;
		}

		if ( ! is_array( $document ) ) {
			return self::INVALID;
		}

		$version = $document['v'] ?? null;

		if ( is_int( $version ) && $version > self::VERSION ) {
			return self::NEWER;
		}

		return null === self::from_document( $document ) ? self::INVALID : self::CURRENT;
	}

	/**
	 * The settings a stored document states, null when it is not exactly a document of this version: the same document that to_array() makes, key for key and in the same
	 * order. A document of version 1 is read when it is exactly the document version 1 wrote (every key of this version but the links group, in the same order and with the
	 * same canonical values), and gives the same settings with the links group at its defaults; the array that was given is not changed.
	 *
	 * @param array<array-key, mixed> $document The decoded stored document.
	 */
	public static function from_document( array $document ): ?self {
		$version = $document['v'] ?? null;

		if ( self::VERSION !== $version && self::LEGACY_VERSION !== $version ) {
			return null;
		}

		// The links group of version 2 is never accepted in a document of version 1: such a document is not one version 1 wrote.
		if ( self::LEGACY_VERSION === $version && array_key_exists( 'links', $document ) ) {
			return null;
		}

		$patch = $document;

		unset( $patch['v'] );

		$applied = self::defaults()->with_patch( $patch );

		if ( null === $applied['settings'] || array() !== $applied['issues'] ) {
			return null;
		}

		$expected = $applied['settings']->to_array();

		if ( self::LEGACY_VERSION === $version ) {
			unset( $expected['links'] );

			$expected['v'] = self::LEGACY_VERSION;
		}

		return $expected === $document ? $applied['settings'] : null;
	}

	/**
	 * The complete document.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return $this->data;
	}

	/**
	 * Whether the module is switched on.
	 */
	public function enabled(): bool {
		return true === $this->data['enabled'];
	}

	/**
	 * The advanced robots directives of the site.
	 */
	public function robots(): Directives {
		return Directives::from_settings( (array) $this->data['robots'] );
	}

	/**
	 * Whether the prev and next links of paginated pages are written.
	 */
	public function pagination_links(): bool {
		return true === $this->data['pagination']['links'];
	}

	/**
	 * Whether the alt text of an image that has none is made from the template.
	 */
	public function media_alt(): bool {
		return true === $this->data['media']['alt'];
	}

	/**
	 * The template of that alt text.
	 */
	public function media_alt_template(): string {
		return (string) $this->data['media']['alt_template'];
	}

	/**
	 * Whether the title of an image that has none is made from the template.
	 */
	public function media_title(): bool {
		return true === $this->data['media']['title'];
	}

	/**
	 * The template of that title.
	 */
	public function media_title_template(): string {
		return (string) $this->data['media']['title_template'];
	}

	/**
	 * What is done with the page of an attachment (one of AttachmentPolicy::POLICIES).
	 */
	public function attachment_policy(): string {
		return (string) $this->data['attachments']['policy'];
	}

	/**
	 * What is done when a redirect of an attachment page has no destination (one of AttachmentPolicy::FALLBACKS).
	 */
	public function attachment_fallback(): string {
		return (string) $this->data['attachments']['fallback'];
	}

	/**
	 * The verification code of each provider, an empty text for none.
	 *
	 * @return array<string, string>
	 */
	public function verification_codes(): array {
		$codes = array();

		foreach ( array_keys( Verification::PROVIDERS ) as $provider ) {
			$codes[ $provider ] = (string) ( $this->data['verification'][ $provider ] ?? '' );
		}

		return $codes;
	}

	/**
	 * Whether the text before and after the content of an entry of a feed is written.
	 */
	public function feed_content(): bool {
		return true === $this->data['feed']['content'];
	}

	/**
	 * The template of the text before the content of an entry.
	 */
	public function feed_before(): string {
		return (string) $this->data['feed']['before'];
	}

	/**
	 * The template of the text after the content of an entry.
	 */
	public function feed_after(): string {
		return (string) $this->data['feed']['after'];
	}

	/**
	 * What the feed answers about robots (one of FeedTemplate::ROBOTS).
	 */
	public function feed_robots(): string {
		return (string) $this->data['feed']['robots'];
	}

	/**
	 * Whether an external link without a target of its own opens in a new tab (with noopener).
	 */
	public function links_new_tab(): bool {
		return true === $this->data['links']['external_new_tab'];
	}

	/**
	 * Whether an external link is given nofollow.
	 */
	public function links_nofollow(): bool {
		return true === $this->data['links']['external_nofollow'];
	}

	/**
	 * The paths of the site from its root whose links are given sponsored.
	 *
	 * @return list<string>
	 */
	public function sponsored_prefixes(): array {
		return array_values( array_map( 'strval', (array) $this->data['links']['sponsored_prefixes'] ) );
	}

	/**
	 * The hosts (with every host under them) whose links are never treated as external.
	 *
	 * @return list<string>
	 */
	public function excluded_hosts(): array {
		return array_values( array_map( 'strval', (array) $this->data['links']['excluded_hosts'] ) );
	}

	/**
	 * Whether a choice of the links group changes anything at all: the excluded hosts alone change nothing.
	 */
	public function links_active(): bool {
		return $this->links_new_tab() || $this->links_nofollow() || array() !== $this->sponsored_prefixes();
	}

	/**
	 * Applies a patch to the settings. The whole patch is read first; one value that is refused refuses the patch, and then no settings are returned, so a bundle is
	 * never applied in part.
	 *
	 * @param array<array-key, mixed> $patch The keys to change (see the class comment).
	 * @return array{settings: self|null, issues: list<Issue>} The new settings and no issue, or no settings and every issue that was found.
	 */
	public function with_patch( array $patch ): array {
		$data   = $this->data;
		$issues = array();

		foreach ( $patch as $key => $value ) {
			if ( ! is_string( $key ) || 'v' === $key || ! array_key_exists( $key, $data ) ) {
				$issues[] = new Issue( (string) $key, 'unknown_key', sprintf( 'Unknown setting "%s".', (string) $key ) );

				continue;
			}

			if ( 'enabled' === $key ) {
				if ( is_bool( $value ) ) {
					$data['enabled'] = $value;
				} else {
					$issues[] = new Issue( 'enabled', 'invalid_type', '"enabled" must be true or false.' );
				}

				continue;
			}

			if ( ! is_array( $value ) || ( array() !== $value && array_is_list( $value ) ) ) {
				$issues[] = new Issue( $key, 'invalid_type', sprintf( '"%s" must be an object.', $key ) );

				continue;
			}

			foreach ( $value as $field => $item ) {
				$path = $key . '.' . (string) $field;

				if ( ! is_string( $field ) || ! array_key_exists( $field, (array) $data[ $key ] ) ) {
					$issues[] = new Issue( $path, 'unknown_key', sprintf( 'Unknown setting "%s".', $path ) );

					continue;
				}

				$read = self::read( $key, $field, $item, $path );

				if ( null !== $read['issue'] ) {
					$issues[] = $read['issue'];

					continue;
				}

				$data[ $key ][ $field ] = $read['value'];
			}
		}

		return array() === $issues ? array(
			'settings' => new self( $data ),
			'issues'   => array(),
		) : array(
			'settings' => null,
			'issues'   => $issues,
		);
	}

	/**
	 * Reads one value of a patch for one field.
	 *
	 * @param string $group The group.
	 * @param string $field The field.
	 * @param mixed  $value The value of the patch.
	 * @param string $path  The path of the field for an issue.
	 * @return array{value: mixed, issue: Issue|null} The value to store, or the issue.
	 */
	private static function read( string $group, string $field, mixed $value, string $path ): array {
		$default = self::defaults()->data[ $group ][ $field ];

		if ( 'robots' === $group ) {
			return self::read_robots( $field, $value, $path );
		}

		if ( is_array( $default ) ) {
			return null === $value ? self::ok( $default ) : self::read_list( $field, $value, $path );
		}

		// A switch: exactly true or false; null puts it back to its default.
		if ( is_bool( $default ) ) {
			if ( null === $value ) {
				return self::ok( $default );
			}

			return is_bool( $value ) ? self::ok( $value ) : self::refuse( $path, 'invalid_type', sprintf( '"%s" must be true or false.', $path ) );
		}

		if ( null === $value ) {
			return self::ok( $default );
		}

		if ( ! is_string( $value ) ) {
			return self::refuse( $path, 'invalid_type', sprintf( '"%s" must be a text.', $path ) );
		}

		return match ( $group . '.' . $field ) {
			'media.alt_template', 'media.title_template' => self::template( $path, $value, MediaText::issue( $value ), $default ),
			'attachments.policy' => in_array( $value, AttachmentPolicy::POLICIES, true ) ? self::ok( $value ) : self::refuse( $path, 'invalid_choice', sprintf( '"%s" must be one of: %s.', $path, implode( ' ', AttachmentPolicy::POLICIES ) ) ),
			'attachments.fallback' => in_array( $value, AttachmentPolicy::FALLBACKS, true ) ? self::ok( $value ) : self::refuse( $path, 'invalid_choice', sprintf( '"%s" must be one of: %s.', $path, implode( ' ', AttachmentPolicy::FALLBACKS ) ) ),
			'feed.before', 'feed.after' => self::template( $path, $value, FeedTemplate::issue( $value ), '' ),
			'feed.robots' => in_array( $value, FeedTemplate::ROBOTS, true ) ? self::ok( $value ) : self::refuse( $path, 'invalid_choice', sprintf( '"%s" must be one of: %s.', $path, implode( ' ', FeedTemplate::ROBOTS ) ) ),
			default => self::code( $group, $path, $value ),
		};
	}

	/**
	 * Reads one value of the robots group.
	 *
	 * @param string $field The field.
	 * @param mixed  $value The value of the patch.
	 * @param string $path  The path of the field for an issue.
	 * @return array{value: mixed, issue: Issue|null}
	 */
	private static function read_robots( string $field, mixed $value, string $path ): array {
		if ( null === $value || '' === $value ) {
			return self::ok( null );
		}

		if ( in_array( $field, Directives::FLAGS, true ) ) {
			return is_bool( $value ) ? self::ok( $value ) : self::refuse( $path, 'invalid_type', sprintf( '"%s" must be true, false or null.', $path ) );
		}

		if ( 'max_image_preview' === $field ) {
			return null !== Directives::preview( $value ) ? self::ok( $value ) : self::refuse( $path, 'invalid_choice', sprintf( '"%s" must be one of: %s.', $path, implode( ' ', Directives::IMAGE_PREVIEWS ) ) );
		}

		if ( 'unavailable_after' === $field ) {
			$moment = Directives::moment( $value );

			return null === $moment ? self::refuse( $path, 'invalid_datetime', sprintf( '"%s" must be a date and time with its zone, such as 2026-12-31T23:59:59Z or 2026-12-31T23:59:59+02:00.', $path ) ) : self::ok( Directives::format_moment( $moment ) );
		}

		$number = Directives::number( $value );

		return null === $number ? self::refuse( $path, 'invalid_number', sprintf( '"%s" must be -1 (no limit) or a whole number from 0 to %d.', $path, Directives::NUMBER_MAX ) ) : self::ok( $number );
	}

	/**
	 * Reads one list of the links group: the complete list that replaces the stored one. It is a list (not an object) of at most its number of texts that take at most
	 * Limits::LINK_LIST_BYTES together, each acceptable to LinkPolicy and none given twice; a host is kept in lower case. The first entry that is refused refuses the list.
	 *
	 * @param string $field The field (sponsored_prefixes or excluded_hosts).
	 * @param mixed  $value The value of the patch.
	 * @param string $path  The path of the field for an issue.
	 * @return array{value: mixed, issue: Issue|null}
	 */
	private static function read_list( string $field, mixed $value, string $path ): array {
		$hosts = 'excluded_hosts' === $field;
		$max   = $hosts ? Limits::LINK_HOSTS : Limits::LINK_PREFIXES;

		if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
			return self::refuse( $path, 'invalid_type', sprintf( '"%s" must be a list of texts.', $path ) );
		}

		if ( count( $value ) > $max ) {
			return self::refuse( $path, 'too_many', sprintf( '"%s" may hold at most %d entries.', $path, $max ) );
		}

		$list  = array();
		$bytes = 0;

		foreach ( $value as $index => $item ) {
			$at = $path . '.' . (string) $index;

			if ( ! is_string( $item ) ) {
				return self::refuse( $at, 'invalid_type', sprintf( '"%s" must be a text.', $at ) );
			}

			$entry   = $hosts ? LinkPolicy::host( $item ) : $item;
			$problem = $hosts ? LinkPolicy::host_issue( $entry ) : LinkPolicy::prefix_issue( $entry );

			if ( null !== $problem ) {
				return $hosts
					? self::refuse( $at, 'invalid_host', sprintf( '"%s" is not an acceptable host (%s): a DNS name in its ASCII form such as example.com, without a scheme, a port, a path or a wildcard.', $at, $problem ) )
					: self::refuse( $at, 'invalid_prefix', sprintf( '"%s" is not an acceptable path prefix (%s): a path of this site from its root such as /go/, without a query or a fragment.', $at, $problem ) );
			}

			if ( in_array( $entry, $list, true ) ) {
				return self::refuse( $at, 'duplicate', sprintf( '"%s" is given twice.', $at ) );
			}

			$bytes += strlen( $entry );

			if ( $bytes > Limits::LINK_LIST_BYTES ) {
				return self::refuse( $path, 'too_large', sprintf( '"%s" may take at most %d bytes together.', $path, Limits::LINK_LIST_BYTES ) );
			}

			$list[] = $entry;
		}

		return self::ok( $list );
	}

	/**
	 * The result for a template: its own text, or the default for the empty text of a field that has one, or the refusal.
	 *
	 * @param string      $path     The path of the field.
	 * @param string      $value    The template.
	 * @param string|null $problem  The word of the refusal of the template, null when it is acceptable.
	 * @param mixed       $fallback The default of the field.
	 * @return array{value: mixed, issue: Issue|null}
	 */
	private static function template( string $path, string $value, ?string $problem, mixed $fallback ): array {
		if ( '' === $value && '' === $fallback ) {
			return self::ok( '' );
		}

		return null === $problem ? self::ok( $value ) : self::refuse( $path, 'invalid_template', sprintf( '"%s" is not an acceptable template (%s).', $path, $problem ) );
	}

	/**
	 * The result for a verification code: acceptable as it is, the empty text removes it.
	 *
	 * @param string $group The group (the verification group).
	 * @param string $path  The path of the field.
	 * @param string $value The code.
	 * @return array{value: mixed, issue: Issue|null}
	 */
	private static function code( string $group, string $path, string $value ): array {
		if ( 'verification' !== $group ) {
			return self::refuse( $path, 'unknown_key', sprintf( 'Unknown setting "%s".', $path ) );
		}

		$problem = Verification::issue( $value );

		return null === $problem ? self::ok( $value ) : self::refuse( $path, 'invalid_code', sprintf( '"%s" is not an acceptable code (%s).', $path, $problem ) );
	}

	/**
	 * A value that is accepted.
	 *
	 * @param mixed $value The value to store.
	 * @return array{value: mixed, issue: null}
	 */
	private static function ok( mixed $value ): array {
		return array(
			'value' => $value,
			'issue' => null,
		);
	}

	/**
	 * A value that is refused.
	 *
	 * @param string $path    The path of the field.
	 * @param string $code    The word of the refusal.
	 * @param string $message What is wrong.
	 * @return array{value: null, issue: Issue}
	 */
	private static function refuse( string $path, string $code, string $message ): array {
		return array(
			'value' => null,
			'issue' => new Issue( $path, $code, $message ),
		);
	}
}
