<?php
/**
 * The portable preferences of the technical module, the link checker and the news, video and podcast outputs, as a settings file holds them.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Portability;

use MagneroSEO\Domain\Crawler\Config as CrawlerConfig;
use MagneroSEO\Domain\SpecialSitemaps\Config as SpecialConfig;
use MagneroSEO\Domain\SpecialSitemaps\Limits as SpecialLimits;
use MagneroSEO\Domain\Technical\TechnicalSettings;

/**
 * The three sections that version 2 of the settings file adds (Bundle::MODULE_SECTIONS), each the PORTABLE PROJECTION of one stored document of its module and nothing
 * else: what a person chose about how the module behaves, never what only means something on the site it was chosen on. The validation is the module's own (the strict
 * reader or the patch of the document: this class decides which fields travel and how a patch is merged into what is stored, and no value is judged here by a second
 * schema).
 *
 *  - technical_prefs: robots (the eight advanced directives of the site), pagination (the links), media (alt and title text and their templates), attachments (the policy
 *    and its fallback), feed (the text before and after the content, the robots header), links (new tab and nofollow for external links, sponsored path prefixes, excluded hosts). NEVER the switch of the module ("enabled": the decision of the site) and NEVER the
 *    verification codes (the account of the site with each search engine).
 *  - crawler_prefs: "gap", the seconds between two requests to one host. NEVER the switch, the revision, the epoch or any queue, result, robots.txt or rate document: the
 *    state of the checker belongs to the site it ran on.
 *  - special_sitemaps_prefs: for the news sitemap its post types, its choice of what is news and what a file with no news answers; for the video sitemap its post types and
 *    whether the videos of the schema documents are listed; for the podcast feed the post type of the episodes and the explicit flag. NEVER a switch, the name and the
 *    language of the publication, or the title, link, description and language of the channel (the identity of the site's publication and channel).
 *
 * A file never carries a version, a revision or an epoch inside these sections (the version of the file says which parts it may hold). When a person made a file by hand
 * and left one of the names that are never copied in a section, the name is not copied and the preview says so; a name this class does not know is a refusal of the whole file
 * (an unknown key is never ignored), a value that its module refuses is a refusal of the whole file, and so is a section of a newer version.
 *
 * Reading gives a PATCH: only the fields the file states, each as the module normalised it (a date in one spelling, a number as a number), so that "a field the file does not
 * state" stays as the site has it. Merging puts a patch into the document that is stored on THIS site now: in the mode "keep" a field that the site already set to something that is not
 * its default is not replaced and is named; in the mode "overwrite" every portable field of the patch is applied. A family that is switched on here keeps its post types when
 * the file would empty them (they are required while it is on). The new revision of the link checker comes from the module's own change (with_gap(): the revision counts up,
 * the switch and the epoch are the site's), so nothing already queued, running or kept is touched by a change of the gap.
 *
 * Pure: nothing is read, written or hooked here, and every loop is bounded by a count that is checked first (KEYS_MAX, and the bound of the lists of the module).
 */
final class ModulePrefs {

	/**
	 * The groups of the technical settings that travel.
	 */
	public const TECHNICAL_GROUPS = array( 'robots', 'pagination', 'media', 'attachments', 'feed', 'links' );

	/**
	 * The fields of each family of the special sitemaps that travel.
	 */
	public const SPECIAL_FIELDS = array(
		'news'    => array( 'post_types', 'inclusion', 'when_empty' ),
		'video'   => array( 'post_types', 'from_schema' ),
		'podcast' => array( 'post_type', 'explicit' ),
	);

	/**
	 * The most keys one object of a section may hold, counted before any loop over it.
	 */
	private const KEYS_MAX = 32;

	/**
	 * What a file may carry that is never copied, by the scope the note names it under: "switch" is the decision of the site, "state" is what the work of the site left, "identity"
	 * is who the site is to a search engine, a directory or a reader.
	 */
	private const NOT_COPIED = array(
		'technical' => array(
			'enabled'      => 'switch',
			'verification' => 'identity',
		),
		'crawler'   => array(
			'enabled'  => 'switch',
			'epoch'    => 'state',
			'revision' => 'state',
		),
		'news'      => array(
			'enabled'  => 'switch',
			'name'     => 'identity',
			'language' => 'identity',
		),
		'video'     => array(
			'enabled' => 'switch',
		),
		'podcast'   => array(
			'enabled'     => 'switch',
			'title'       => 'identity',
			'link'        => 'identity',
			'description' => 'identity',
			'language'    => 'identity',
		),
	);

	/**
	 * The portable part of a stored document, as a file holds it.
	 *
	 * @param string               $section One of Bundle::MODULE_SECTIONS.
	 * @param array<string, mixed> $doc     The complete document of the module as it is stored (its own to_array()).
	 * @return array<string, mixed>
	 */
	public static function project( string $section, array $doc ): array {
		if ( Bundle::SECTION_TECHNICAL === $section ) {
			return array_intersect_key( $doc, array_flip( self::TECHNICAL_GROUPS ) );
		}

		if ( Bundle::SECTION_CRAWLER === $section ) {
			return array_intersect_key( $doc, array( 'gap' => true ) );
		}

		$out = array();

		foreach ( self::SPECIAL_FIELDS as $family => $fields ) {
			$out[ $family ] = array_intersect_key( (array) ( $doc[ $family ] ?? array() ), array_flip( $fields ) );
		}

		return $out;
	}

	/**
	 * Reads the section of the technical module of a file.
	 *
	 * @param mixed                                   $raw    The section as decoded.
	 * @param list<array{path: string, code: string}> $issues The issues so far (appended to).
	 * @param array<int, Loss>                        $notes  The notes so far (appended to).
	 * @return array<string, array<string, mixed>>|null The patch (group, field, value as the module normalised it), null when the section is refused.
	 *
	 * @phpstan-param list<Loss> $notes
	 */
	public static function read_technical( mixed $raw, array &$issues, array &$notes ): ?array {
		$path  = 'sections.' . Bundle::SECTION_TECHNICAL;
		$input = self::object_of( $raw, $path, $issues );

		if ( null === $input ) {
			return null;
		}

		$start = count( $issues );
		$patch = array();
		$old   = array_key_exists( 'v', $input ) && TechnicalSettings::LEGACY_VERSION === $input['v'];

		foreach ( $input as $key => $value ) {
			$name = (string) $key;

			if ( 'v' === $name ) {
				// Version 2 of the document added the links group; a section that names version 1 is read as before and may not hold it (a v1 file with links is an unknown key).
				if ( TechnicalSettings::LEGACY_VERSION !== $value ) {
					self::version_of( $value, TechnicalSettings::VERSION, $path . '.v', $issues );
				}

				continue;
			}

			if ( isset( self::NOT_COPIED['technical'][ $name ] ) ) {
				$notes[] = self::note( 'technical', $name );

				continue;
			}

			if ( ! in_array( $name, self::TECHNICAL_GROUPS, true ) || ( $old && 'links' === $name ) ) {
				$issues[] = Bundle::issue( $path . '.' . $name, 'unknown_key' );

				continue;
			}

			if ( is_array( $value ) && count( $value ) > self::KEYS_MAX ) {
				$issues[] = Bundle::issue( $path . '.' . $name, 'too_many' );

				continue;
			}

			$patch[ $name ] = $value;
		}

		if ( count( $issues ) > $start ) {
			return null;
		}

		$applied = TechnicalSettings::defaults()->with_patch( $patch );

		if ( null === $applied['settings'] ) {
			foreach ( $applied['issues'] as $issue ) {
				$issues[] = Bundle::issue( $path . '.' . $issue->path, $issue->code );
			}

			return null;
		}

		return self::normalised( $patch, $applied['settings']->to_array() );
	}

	/**
	 * Reads the section of the link checker of a file.
	 *
	 * @param mixed                                   $raw    The section as decoded.
	 * @param list<array{path: string, code: string}> $issues The issues so far (appended to).
	 * @param array<int, Loss>                        $notes  The notes so far (appended to).
	 * @return array{gap?: int}|null The patch, empty when the file states nothing that travels, null when the section is refused.
	 *
	 * @phpstan-param list<Loss> $notes
	 */
	public static function read_crawler( mixed $raw, array &$issues, array &$notes ): ?array {
		$path  = 'sections.' . Bundle::SECTION_CRAWLER;
		$input = self::object_of( $raw, $path, $issues );

		if ( null === $input ) {
			return null;
		}

		$start = count( $issues );
		$gap   = null;
		$given = false;

		foreach ( $input as $key => $value ) {
			$name = (string) $key;

			if ( 'version' === $name ) {
				self::version_of( $value, CrawlerConfig::VERSION, $path . '.version', $issues );

				continue;
			}

			if ( isset( self::NOT_COPIED['crawler'][ $name ] ) ) {
				$notes[] = self::note( 'crawler', $name );

				continue;
			}

			if ( 'gap' !== $name ) {
				$issues[] = Bundle::issue( $path . '.' . $name, 'unknown_key' );

				continue;
			}

			$gap   = $value;
			$given = true;
		}

		if ( count( $issues ) > $start ) {
			return null;
		}

		if ( ! $given ) {
			return array();
		}

		// The module's own reader judges the whole document with the gap in it: the range, the type and the spelling are its, not this class's.
		$checked = CrawlerConfig::from_stored( array_replace( CrawlerConfig::defaults()->to_array(), array( 'gap' => $gap ) ) );

		if ( null === $checked ) {
			$issues[] = Bundle::issue( $path . '.gap', is_int( $gap ) ? 'invalid_value' : 'invalid_type' );

			return null;
		}

		return array( 'gap' => $checked->gap );
	}

	/**
	 * Reads the section of the news, video and podcast outputs of a file.
	 *
	 * @param mixed                                   $raw    The section as decoded.
	 * @param array<int, string>                      $usable The post types that a news sitemap, a video sitemap or a podcast feed of THIS site may read (registered, viewable, supported).
	 * @param list<array{path: string, code: string}> $issues The issues so far (appended to).
	 * @param array<int, Loss>                        $notes  The notes so far (appended to).
	 * @return array<string, array<string, mixed>>|null The patch (family, field, value as the module normalised it, the post types of this site only), null when the section is refused.
	 *
	 * @phpstan-param list<string> $usable
	 * @phpstan-param list<Loss>   $notes
	 */
	public static function read_special( mixed $raw, array $usable, array &$issues, array &$notes ): ?array {
		$path  = 'sections.' . Bundle::SECTION_SPECIAL;
		$input = self::object_of( $raw, $path, $issues );

		if ( null === $input ) {
			return null;
		}

		$start = count( $issues );
		$patch = array();

		foreach ( $input as $key => $value ) {
			$family = (string) $key;

			if ( 'version' === $family ) {
				self::version_of( $value, SpecialLimits::DOCUMENT_VERSION, $path . '.version', $issues );

				continue;
			}

			if ( ! isset( self::SPECIAL_FIELDS[ $family ] ) ) {
				$issues[] = Bundle::issue( $path . '.' . $family, 'unknown_key' );

				continue;
			}

			$object = self::object_of( $value, $path . '.' . $family, $issues );

			if ( null === $object ) {
				continue;
			}

			foreach ( $object as $field_key => $field_value ) {
				$field = (string) $field_key;

				if ( isset( self::NOT_COPIED[ $family ][ $field ] ) ) {
					$notes[] = self::note( $family, $field );

					continue;
				}

				if ( ! in_array( $field, self::SPECIAL_FIELDS[ $family ], true ) ) {
					$issues[] = Bundle::issue( $path . '.' . $family . '.' . $field, 'unknown_key' );

					continue;
				}

				$patch[ $family ][ $field ] = $field_value;
			}
		}

		if ( count( $issues ) > $start ) {
			return null;
		}

		$problems = array();
		$applied  = SpecialConfig::defaults()->patched( $patch, $problems );

		if ( null === $applied ) {
			foreach ( $problems as $problem ) {
				$issues[] = Bundle::issue( $path . '.' . $problem->path, $problem->code );
			}

			return null;
		}

		return self::usable_types( self::normalised( $patch, $applied->to_array() ), $usable, $notes );
	}

	/**
	 * Puts the patch of a file into the technical settings that are stored now.
	 *
	 * @param TechnicalSettings                   $current The settings stored now (the defaults when nothing is stored).
	 * @param array<string, array<string, mixed>> $patch   The patch read by read_technical().
	 * @param string                              $mode    Provider::KEEP or Provider::OVERWRITE.
	 * @return array{doc: array<string, mixed>, kept: list<string>}|null The complete document to store and the paths that were kept, null when the module refuses the result.
	 */
	public static function merge_technical( TechnicalSettings $current, array $patch, string $mode ): ?array {
		$now      = $current->to_array();
		$defaults = TechnicalSettings::defaults()->to_array();
		$use      = array();
		$kept     = array();

		foreach ( $patch as $group => $fields ) {
			foreach ( $fields as $field => $value ) {
				if ( self::keeps( $mode, $now[ $group ][ $field ] ?? null, $defaults[ $group ][ $field ] ?? null, $value ) ) {
					$kept[] = $group . '.' . $field;

					continue;
				}

				$use[ $group ][ $field ] = $value;
			}
		}

		$applied = $current->with_patch( $use );

		if ( null === $applied['settings'] ) {
			return null;
		}

		return array(
			'doc'  => $applied['settings']->to_array(),
			'kept' => $kept,
		);
	}

	/**
	 * Puts the gap of a file into the configuration of the link checker that is stored now. A gap that is the same changes nothing; another one goes through with_gap(), which
	 * counts the revision up and leaves the switch and the epoch as the site has them.
	 *
	 * @param CrawlerConfig        $current The configuration stored now (the defaults when nothing is stored).
	 * @param array<string, mixed> $patch   The patch read by read_crawler() (the gap, or nothing).
	 * @param string               $mode    Provider::KEEP or Provider::OVERWRITE.
	 * @return array{doc: array<string, mixed>, kept: list<string>}
	 */
	public static function merge_crawler( CrawlerConfig $current, array $patch, string $mode ): array {
		$same = array(
			'doc'  => $current->to_array(),
			'kept' => array(),
		);

		if ( ! isset( $patch['gap'] ) || $patch['gap'] === $current->gap ) {
			return $same;
		}

		if ( self::keeps( $mode, $current->gap, CrawlerConfig::defaults()->gap, $patch['gap'] ) ) {
			return array_replace( $same, array( 'kept' => array( 'gap' ) ) );
		}

		return array(
			'doc'  => $current->with_gap( $patch['gap'] )->to_array(),
			'kept' => array(),
		);
	}

	/**
	 * Puts the patch of a file into the configuration of the special sitemaps that is stored now, judged by the module as a whole.
	 *
	 * @param SpecialConfig                       $current The configuration stored now (the defaults when nothing is stored).
	 * @param array<string, array<string, mixed>> $patch   The patch read by read_special().
	 * @param string                              $mode    Provider::KEEP or Provider::OVERWRITE.
	 * @return array{doc: array<string, mixed>, kept: list<string>}|null The complete document to store and the paths that were kept, null when the module refuses the result.
	 */
	public static function merge_special( SpecialConfig $current, array $patch, string $mode ): ?array {
		$now      = $current->to_array();
		$defaults = SpecialConfig::defaults()->to_array();
		$use      = array();
		$kept     = array();

		foreach ( $patch as $family => $fields ) {
			$here = (array) ( $now[ $family ] ?? array() );
			$base = (array) ( $defaults[ $family ] ?? array() );

			foreach ( $fields as $field => $value ) {
				if ( self::keeps( $mode, $here[ $field ] ?? null, $base[ $field ] ?? null, $value ) ) {
					$kept[] = $family . '.' . $field;

					continue;
				}

				// A family that is switched on here needs its post types: a file that has none never takes them away (whatever the mode).
				if ( in_array( $field, array( 'post_types', 'post_type' ), true ) && true === ( $here['enabled'] ?? false ) && ( array() === $value || '' === $value ) ) {
					$kept[] = $family . '.' . $field;

					continue;
				}

				$use[ $family ][ $field ] = $value;
			}
		}

		$problems = array();
		$next     = $current->patched( $use, $problems );

		if ( null === $next ) {
			return null;
		}

		return array(
			'doc'  => $next->to_array(),
			'kept' => $kept,
		);
	}

	/**
	 * Whether a field that the site already set is kept: only in the mode "keep", only when the site's value is not its default, and only when the file says something else.
	 *
	 * @param string $mode    Provider::KEEP or Provider::OVERWRITE.
	 * @param mixed  $have    The value the site has.
	 * @param mixed  $initial The default of the field.
	 * @param mixed  $value   The value of the file.
	 */
	private static function keeps( string $mode, mixed $have, mixed $initial, mixed $value ): bool {
		return Provider::KEEP === $mode && ! Canon::same( $have, $initial ) && ! Canon::same( $have, $value );
	}

	/**
	 * The values of a patch as the module normalised them, in the same shape.
	 *
	 * @param array<string, mixed> $patch The patch as the file stated it (group or family, field, value).
	 * @param array<string, mixed> $doc   The document the module made of the patch.
	 * @return array<string, array<string, mixed>>
	 */
	private static function normalised( array $patch, array $doc ): array {
		$out = array();

		foreach ( $patch as $group => $fields ) {
			foreach ( array_keys( (array) $fields ) as $field ) {
				$out[ $group ][ $field ] = ( (array) ( $doc[ $group ] ?? array() ) )[ $field ] ?? null;
			}
		}

		return $out;
	}

	/**
	 * Keeps only the post types this site can use, and says what was left out. A list that had types and has none left is not applied at all (an empty choice would take away what the
	 * site chose), and a podcast post type that this site cannot use is not applied either.
	 *
	 * @param array<string, array<string, mixed>> $patch  The normalised patch.
	 * @param array<int, string>                  $usable The post types this site can use.
	 * @param array<int, Loss>                    $notes  The notes so far (appended to).
	 * @return array<string, array<string, mixed>>
	 *
	 * @phpstan-param list<string> $usable
	 * @phpstan-param list<Loss>   $notes
	 */
	private static function usable_types( array $patch, array $usable, array &$notes ): array {
		foreach ( array( 'news', 'video' ) as $family ) {
			$given = $patch[ $family ]['post_types'] ?? null;

			if ( ! is_array( $given ) ) {
				continue;
			}

			$have = array();

			foreach ( $given as $type ) {
				if ( in_array( $type, $usable, true ) ) {
					$have[] = $type;
				} else {
					$notes[] = new Loss( Code::UNSUPPORTED_FIELD, $family . '.post_types.' . (string) $type, 'not_registered' );
				}
			}

			if ( array() !== $given && array() === $have ) {
				unset( $patch[ $family ]['post_types'] );
				$notes[] = new Loss( Code::UNSUPPORTED_FIELD, $family . '.post_types', 'none_registered' );
			} else {
				$patch[ $family ]['post_types'] = $have;
			}
		}

		$type = $patch['podcast']['post_type'] ?? null;

		if ( is_string( $type ) && '' !== $type && ! in_array( $type, $usable, true ) ) {
			unset( $patch['podcast']['post_type'] );
			$notes[] = new Loss( Code::UNSUPPORTED_FIELD, 'podcast.post_type', 'not_registered' );
		}

		return array_filter( $patch, static fn ( array $fields ): bool => array() !== $fields );
	}

	/**
	 * The object a section or a family must be (an empty one is allowed), with its size bounded before anything loops over it.
	 *
	 * @param mixed                                   $raw    The value as decoded.
	 * @param string                                  $path   The path, for an issue.
	 * @param list<array{path: string, code: string}> $issues The issues so far (appended to).
	 * @return array<array-key, mixed>|null
	 */
	private static function object_of( mixed $raw, string $path, array &$issues ): ?array {
		if ( ! is_array( $raw ) || ( array() !== $raw && array_is_list( $raw ) ) ) {
			$issues[] = Bundle::issue( $path, 'invalid_type' );

			return null;
		}

		if ( count( $raw ) > self::KEYS_MAX ) {
			$issues[] = Bundle::issue( $path, 'too_many' );

			return null;
		}

		return $raw;
	}

	/**
	 * Judges the version a hand made section states for itself: it must be the one this release writes for that module; a newer one is a version this release does not read.
	 *
	 * @param mixed                                   $value  The stated version.
	 * @param int                                     $known  The version of the document of the module.
	 * @param string                                  $path   The path, for an issue.
	 * @param list<array{path: string, code: string}> $issues The issues so far (appended to).
	 */
	private static function version_of( mixed $value, int $known, string $path, array &$issues ): void {
		if ( ! is_int( $value ) || $value < 1 ) {
			$issues[] = Bundle::issue( $path, 'invalid_type' );
		} elseif ( $known !== $value ) {
			$issues[] = Bundle::issue( $path, 'unknown_version' );
		}
	}

	/**
	 * The note of a name that a file carried and that is never copied.
	 *
	 * @param string $scope The scope of the note (technical, crawler, news, video, podcast).
	 * @param string $name  The name.
	 */
	private static function note( string $scope, string $name ): Loss {
		if ( 'identity' === ( self::NOT_COPIED[ $scope ][ $name ] ?? '' ) ) {
			return new Loss( Code::SETTING_IDENTITY, $scope . '.' . $name );
		}

		return new Loss( Code::SETTING_UNSUPPORTED, $scope . '.' . $name, 'not_copied' );
	}
}
