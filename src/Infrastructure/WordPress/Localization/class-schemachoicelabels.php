<?php
/**
 * The visible words of the choices of the advanced schema fields and of the page and article choices, in the language of the person who sees them.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Localization;

use MagneroSEO\Domain\Local\BusinessTypes;
use MagneroSEO\Domain\MetaSchema;
use MagneroSEO\Domain\Schema\Advanced\Types;
use MagneroSEO\Domain\Schema\Advanced\Values;
use WP_Locale;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The presentation of the codes that a choice stores ("EventCancelled", "FULL_TIME", "CafeOrCoffeeShop", "Monday") as the words that a person reads in a select. The code is what the form posts, what an option carries as its
 * value, what is stored and what is written as structured data; none of that goes through here, and the returned text is raw: the caller escapes it. This is a closed dictionary for the trusted boundary where the choices are shown,
 * not a validator and not a proof that a value is accepted: no option, filter, hook, cache, clock, file or locale switch is used.
 *
 * Nine families, 116 code and word pairs:
 *  - businessType, 72 accepted codes: only a code that BusinessTypes::is_valid() accepts is handed to LocalBusinessLabels::words(), so a value that is not one of them stays as it is and never gets the CamelCase formatter of the domain;
 *  - dayOfWeek, 7 canonical English days: the name of the day of the current global wp_locale (Sunday is index 0) when it is a WP_Locale, read once with get_weekday() and returned as it came; otherwise the English day. This
 *    class has no translated dictionary of days;
 *  - eventStatus (5), eventAttendanceMode (3), employmentType (8), unitText (5), availability (7), schema_page (5) and schema_article (4): 37 plain English words, each ONE literal text of the plugin domain, so the extractor
 *    and the catalog see it and nothing is ever handed to gettext as a variable.
 *
 * Any other field, or a value that is not exactly one of the codes of its own family (another case, padding, a code of another family, a currency, a withdrawn code, the empty text), comes back as it was, and neither gettext nor the
 * locale is asked. The families are the public lists of the domain; they are built fresh on each call and nothing is cached.
 */
final class SchemaChoiceLabels {

	/**
	 * The word of one code of a field, or the very code when the field or the code is not known.
	 *
	 * @param string $field The name of the field (for example "eventStatus", "schema_page").
	 * @param string $value The code, as stored.
	 */
	public static function words( string $field, string $value ): string {
		return match ( $field ) {
			'businessType' => BusinessTypes::is_valid( $value ) ? LocalBusinessLabels::words( $value ) : $value,
			'dayOfWeek' => self::day( $value ),
			'eventStatus' => self::event_status( $value ),
			'eventAttendanceMode' => self::attendance( $value ),
			'employmentType' => self::employment( $value ),
			'unitText' => self::unit( $value ),
			'availability' => self::availability( $value ),
			'schema_page' => self::page( $value ),
			'schema_article' => self::article( $value ),
			default => $value,
		};
	}

	/**
	 * The visible word of one option of an enum control: only an enum field with a text name whose own list holds the value gets its word; a currency, a field without a name, a value outside the list and every other spec keep the value.
	 *
	 * @param array<array-key, mixed> $spec  The field spec as the editor holds it.
	 * @param string                  $value The option value.
	 */
	public static function label( array $spec, string $value ): string {
		$name = $spec['name'] ?? null;
		$of   = $spec['of'] ?? null;

		if ( 'enum' !== ( $spec['kind'] ?? null ) || ! is_string( $name ) || ! is_array( $of ) || ! in_array( $value, $of, true ) ) {
			return $value;
		}

		return self::words( $name, $value );
	}

	/**
	 * The words of all nine families: field => code => word, the codes in the order of the public list of each family.
	 *
	 * @return array<string, array<string, string>>
	 */
	public static function labels(): array {
		$families = array(
			'businessType'        => BusinessTypes::all(),
			'dayOfWeek'           => Types::DAYS,
			'eventStatus'         => Types::EVENT_STATUS,
			'eventAttendanceMode' => Types::ATTENDANCE,
			'employmentType'      => Types::EMPLOYMENT,
			'unitText'            => Types::SALARY_UNITS,
			'availability'        => Values::AVAILABILITY,
			'schema_page'         => MetaSchema::SCHEMA_PAGE_TYPES,
			'schema_article'      => MetaSchema::SCHEMA_ARTICLE_TYPES,
		);
		$map      = array();

		foreach ( $families as $field => $codes ) {
			$map[ $field ] = array();

			foreach ( $codes as $code ) {
				$map[ $field ][ $code ] = self::words( $field, $code );
			}
		}

		return $map;
	}

	/**
	 * The name of a day in the language of the site: the current wp_locale (Sunday is index 0), the canonical English day when the value is not a day or there is no locale. A value that is not a day does not touch the locale.
	 *
	 * @param string $value The day code.
	 */
	private static function day( string $value ): string {
		$index = match ( $value ) {
			'Sunday' => 0,
			'Monday' => 1,
			'Tuesday' => 2,
			'Wednesday' => 3,
			'Thursday' => 4,
			'Friday' => 5,
			'Saturday' => 6,
			default => null,
		};

		if ( null === $index ) {
			return $value;
		}

		global $wp_locale;

		if ( ! $wp_locale instanceof WP_Locale ) {
			return $value;
		}

		$day = $wp_locale->get_weekday( $index );

		return is_string( $day ) ? $day : $value;
	}

	/**
	 * The word of an event status.
	 *
	 * @param string $value The code.
	 */
	private static function event_status( string $value ): string {
		return match ( $value ) {
			'EventScheduled' => __( 'Scheduled', 'magnero-seo' ),
			'EventCancelled' => __( 'Cancelled', 'magnero-seo' ),
			'EventPostponed' => __( 'Postponed', 'magnero-seo' ),
			'EventRescheduled' => __( 'Rescheduled', 'magnero-seo' ),
			'EventMovedOnline' => __( 'Moved online', 'magnero-seo' ),
			default => $value,
		};
	}

	/**
	 * The word of an attendance mode.
	 *
	 * @param string $value The code.
	 */
	private static function attendance( string $value ): string {
		return match ( $value ) {
			'Offline' => __( 'In person', 'magnero-seo' ),
			'Online' => __( 'Online', 'magnero-seo' ),
			'Mixed' => __( 'Mixed attendance', 'magnero-seo' ),
			default => $value,
		};
	}

	/**
	 * The word of a kind of employment.
	 *
	 * @param string $value The code.
	 */
	private static function employment( string $value ): string {
		return match ( $value ) {
			'FULL_TIME' => __( 'Full time', 'magnero-seo' ),
			'PART_TIME' => __( 'Part time', 'magnero-seo' ),
			'CONTRACTOR' => __( 'Contractor', 'magnero-seo' ),
			'TEMPORARY' => __( 'Temporary', 'magnero-seo' ),
			'INTERN' => __( 'Intern', 'magnero-seo' ),
			'VOLUNTEER' => __( 'Volunteer', 'magnero-seo' ),
			'PER_DIEM' => __( 'Per diem', 'magnero-seo' ),
			'OTHER' => __( 'Other', 'magnero-seo' ),
			default => $value,
		};
	}

	/**
	 * The word of a salary unit.
	 *
	 * @param string $value The code.
	 */
	private static function unit( string $value ): string {
		return match ( $value ) {
			'HOUR' => __( 'Hour', 'magnero-seo' ),
			'DAY' => __( 'Day', 'magnero-seo' ),
			'WEEK' => __( 'Week', 'magnero-seo' ),
			'MONTH' => __( 'Month', 'magnero-seo' ),
			'YEAR' => __( 'Year', 'magnero-seo' ),
			default => $value,
		};
	}

	/**
	 * The word of an availability.
	 *
	 * @param string $value The code.
	 */
	private static function availability( string $value ): string {
		return match ( $value ) {
			'InStock' => __( 'In stock', 'magnero-seo' ),
			'OutOfStock' => __( 'Out of stock', 'magnero-seo' ),
			'BackOrder' => __( 'Back order', 'magnero-seo' ),
			'PreOrder' => __( 'Pre-order', 'magnero-seo' ),
			'Discontinued' => __( 'Discontinued', 'magnero-seo' ),
			'LimitedAvailability' => __( 'Limited availability', 'magnero-seo' ),
			'SoldOut' => __( 'Sold out', 'magnero-seo' ),
			default => $value,
		};
	}

	/**
	 * The word of a kind of page.
	 *
	 * @param string $value The code.
	 */
	private static function page( string $value ): string {
		return match ( $value ) {
			'WebPage' => __( 'Web page', 'magnero-seo' ),
			'AboutPage' => __( 'About page', 'magnero-seo' ),
			'ContactPage' => __( 'Contact page', 'magnero-seo' ),
			'CollectionPage' => __( 'Collection page', 'magnero-seo' ),
			'ProfilePage' => __( 'Profile page', 'magnero-seo' ),
			default => $value,
		};
	}

	/**
	 * The word of an article choice ("none" is the choice to write no article).
	 *
	 * @param string $value The code.
	 */
	private static function article( string $value ): string {
		return match ( $value ) {
			'Article' => __( 'Article', 'magnero-seo' ),
			'BlogPosting' => __( 'Blog post', 'magnero-seo' ),
			'NewsArticle' => __( 'News article', 'magnero-seo' ),
			'none' => __( 'Write no article (the page only)', 'magnero-seo' ),
			default => $value,
		};
	}
}
