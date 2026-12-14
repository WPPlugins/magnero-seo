<?php
/**
 * The small, shared steps of every converter: a template, an address, a flag, a robots directive.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Portability;

use MagneroSEO\Domain\Analysis\Focus;
use MagneroSEO\Domain\Analysis\Keyphrase;
use MagneroSEO\Domain\MetaSchema;
use MagneroSEO\Domain\Url;

/**
 * What every provider converter does the same way, written once so the four of them cannot drift apart:
 *
 *  - a stored value that is MISSING or NULL is no value (nothing is imported and nothing is reported: the source never said anything);
 *  - an EMPTY text (or one of spaces only) is the way a source says "use the default": it imports nothing;
 *  - a value of the wrong type (a number or a list where a text belongs) is a loss (Code::INVALID_VALUE), never coerced;
 *  - a text is converted variable by variable (TokenMap), normalised exactly as Magnero SEO stores it and then judged by the schema of the document
 *    (MetaSchema::validate), so what is wanted is what the editor box would have stored, and a text that is too long or holds a variable that
 *    Magnero SEO does not know is not cut and not guessed: it is a loss that blocks that field;
 *  - an address is accepted only as an absolute http or https address of the schema (Url::sanitize).
 *
 * Nothing here calls anything of a source, and nothing writes: the results are only added to a Draft.
 */
final class Mapper {

	/**
	 * A text field with template variables (title, description, social texts).
	 *
	 * @param Draft       $draft  The draft that collects the result.
	 * @param string      $field  The field of the SEO document.
	 * @param SourceFacts $facts  The values of the source object.
	 * @param string      $key    The exact key of the source value.
	 * @param TokenMap    $tokens The dictionary of the source.
	 * @param bool        $accept Whether variables with a different output are accepted.
	 */
	public static function template( Draft $draft, string $field, SourceFacts $facts, string $key, TokenMap $tokens, bool $accept ): void {
		$text = self::text_value( $draft, $field, $facts, $key );

		if ( null === $text ) {
			return;
		}

		$converted = $tokens->convert( $text, $accept, $field );

		foreach ( $converted['losses'] as $loss ) {
			$draft->loss( $loss->code, $loss->field, $loss->detail );
		}

		if ( null === $converted['text'] ) {
			return;
		}

		self::accept_text( $draft, $field, $converted['text'], $key, $facts->state( $key ) );
	}

	/**
	 * A text field that is taken as it is (no variables are read in it): the text must not contain anything that Magnero SEO would read as a variable.
	 *
	 * @param Draft       $draft The draft that collects the result.
	 * @param string      $field The field of the SEO document.
	 * @param SourceFacts $facts The values of the source object.
	 * @param string      $key   The exact key of the source value.
	 */
	public static function literal( Draft $draft, string $field, SourceFacts $facts, string $key ): void {
		$text = self::text_value( $draft, $field, $facts, $key );

		if ( null === $text ) {
			return;
		}

		if ( 1 === preg_match( '/\{[A-Za-z_][A-Za-z0-9_]*\}/', $text ) ) {
			$draft->loss( Code::LITERAL_BRACE, $field );

			return;
		}

		self::accept_text( $draft, $field, $text, $key, $facts->state( $key ) );
	}

	/**
	 * An address field.
	 *
	 * @param Draft       $draft The draft that collects the result.
	 * @param string      $field The field of the SEO document.
	 * @param SourceFacts $facts The values of the source object.
	 * @param string      $key   The exact key of the source value (a derived "~" key for an address resolved from an attachment ID).
	 */
	public static function url( Draft $draft, string $field, SourceFacts $facts, string $key ): void {
		$text = self::text_value( $draft, $field, $facts, $key );

		if ( null === $text ) {
			return;
		}

		$clean = Url::sanitize( $text );

		if ( null === $clean ) {
			$draft->loss( Code::INVALID_VALUE, $field, 'url' );

			return;
		}

		$draft->field( $field, $clean, $key, $facts->state( $key ) );
	}

	/**
	 * A social image: the address the source stores, or, when it stores none, the address that its attachment ID resolves to. The reader puts the
	 * resolved address under a derived key (see SourceFacts); an ID that resolves to nothing is reported (Code::IMAGE_ID_UNRESOLVED) and imports nothing.
	 *
	 * @param Draft       $draft       The draft that collects the result.
	 * @param string      $field       The field of the SEO document (og_image or twitter_image).
	 * @param SourceFacts $facts       The values of the source object.
	 * @param string      $url_key     The exact key of the stored address.
	 * @param string      $id_key      The exact key of the stored attachment ID.
	 * @param string      $derived_key The derived key the reader put the resolved address under.
	 */
	public static function image( Draft $draft, string $field, SourceFacts $facts, string $url_key, string $id_key, string $derived_key ): void {
		$stored = $facts->text( $url_key );

		if ( null !== $stored && '' !== trim( $stored ) ) {
			self::url( $draft, $field, $facts, $url_key );

			return;
		}

		$id = $facts->get( $id_key );

		if ( ! $facts->has( $id_key ) || null === $id || '' === $id || 0 === $id || '0' === $id ) {
			return;
		}

		if ( is_string( $facts->get( $derived_key ) ) && '' !== $facts->get( $derived_key ) ) {
			$draft->loss( Code::IMAGE_ID_RESOLVED, $field, Loss::safe( $id_key ) );
			self::url( $draft, $field, $facts, $derived_key );

			return;
		}

		$draft->loss( Code::IMAGE_ID_UNRESOLVED, $field, Loss::safe( $id_key ) );
	}

	/**
	 * A switch of the robots directives, set only when it is ON in the source (an OFF directive of a source means "not asked for", which is what an unset
	 * field already says). A field that this build of the document does not have is reported, never dropped silently.
	 *
	 * @param Draft  $draft The draft that collects the result.
	 * @param string $field The field of the SEO document, for example "robots_noarchive".
	 * @param string $key   The exact key of the source value.
	 * @param string $state The source state letter.
	 */
	public static function robots_on( Draft $draft, string $field, string $key, string $state ): void {
		if ( ! in_array( $field, MetaSchema::FIELDS, true ) ) {
			$draft->loss( Code::ADVANCED_ROBOTS, '', Loss::safe( $field ) );

			return;
		}

		$draft->field( $field, true, $key, $state );
	}

	/**
	 * A number of the robots directives (the most characters of a snippet, the most seconds of a video preview): "-1" for no limit or a whole number up to
	 * the most the document takes, kept as its canonical decimal text. A value that is not exactly that is a loss, never rounded or cut. Nothing is
	 * imported for "false", NULL or an empty text (the source says "not set").
	 *
	 * @param Draft  $draft The draft that collects the result.
	 * @param string $field The field of the SEO document ("robots_max_snippet" or "robots_max_video_preview").
	 * @param mixed  $value The stored value.
	 * @param string $key   The exact key of the source value.
	 * @param string $state The source state letter.
	 */
	public static function robots_number( Draft $draft, string $field, mixed $value, string $key, string $state ): void {
		if ( false === $value || null === $value || '' === $value ) {
			return;
		}

		if ( ! in_array( $field, MetaSchema::FIELDS, true ) ) {
			$draft->loss( Code::ADVANCED_ROBOTS, '', Loss::safe( $field ) );

			return;
		}

		$text = is_int( $value ) ? (string) $value : ( is_string( $value ) ? $value : null );

		if ( null === $text || 1 !== preg_match( '/^(?:-1|0|[1-9][0-9]{0,6})$/D', $text ) ) {
			$draft->loss( Code::INVALID_VALUE, $field, 'number' );

			return;
		}

		// The document has the last word: the number is judged and written in the one spelling it stores (MetaSchema, the robots directives).
		$normalized = MetaSchema::normalize_patch( array( $field => $text ) )[ $field ] ?? null;

		if ( null === $normalized || array() !== MetaSchema::validate( array( $field => $text ) ) ) {
			$draft->loss( Code::INVALID_VALUE, $field, 'number' );

			return;
		}

		$draft->field( $field, $normalized, $key, $state );
	}

	/**
	 * The largest image preview of the robots directives: exactly one of the words of the document (none, standard, large).
	 *
	 * @param Draft  $draft The draft that collects the result.
	 * @param mixed  $value The stored value.
	 * @param string $key   The exact key of the source value.
	 * @param string $state The source state letter.
	 */
	public static function robots_image_preview( Draft $draft, mixed $value, string $key, string $state ): void {
		if ( false === $value || null === $value || '' === $value ) {
			return;
		}

		if ( ! is_string( $value ) || ! in_array( $value, MetaSchema::ROBOTS_IMAGE_PREVIEWS, true ) ) {
			$draft->loss( Code::SCHEMA_CHOICE, 'robots_max_image_preview', 'image_preview' );

			return;
		}

		$draft->field( 'robots_max_image_preview', $value, $key, $state );
	}

	/**
	 * The focus keyphrase of a source, judged by the focus contract of the analysis (at most 8 words and 100 characters, no markup). A phrase the contract
	 * refuses is a loss (Code::INVALID_VALUE) that names the reason; nothing is cut or repaired.
	 *
	 * @param Draft       $draft The draft that collects the result.
	 * @param SourceFacts $facts The values of the source object.
	 * @param string      $key   The exact key of the stored phrase.
	 * @return string|null The phrase as the focus stores it, null when there is none or it was refused.
	 */
	public static function focus_primary( Draft $draft, SourceFacts $facts, string $key ): ?string {
		$text = $facts->get( $key );

		if ( ! $facts->has( $key ) || null === $text || '' === $text ) {
			return null;
		}

		if ( ! is_string( $text ) ) {
			$draft->loss( Code::INVALID_VALUE, 'primary', 'type:' . $facts->state( $key ) );

			return null;
		}

		if ( '' === trim( $text ) ) {
			return null;
		}

		$phrase = Keyphrase::parse( $text );

		if ( null === $phrase ) {
			$draft->loss( Code::INVALID_VALUE, 'primary', Loss::safe( (string) Keyphrase::error( $text ) ) );

			return null;
		}

		$draft->focus( 'primary', $phrase->text, $key, $facts->state( $key ) );

		return $phrase->text;
	}

	/**
	 * The additional keyphrases of a source: every phrase is judged by the focus contract; a phrase it refuses, a repeated phrase and the phrases beyond the
	 * most the focus keeps are left out and each of them is reported as a note (never as a blocking loss, so one bad phrase does not take the good ones with it).
	 *
	 * @param Draft              $draft   The draft that collects the result.
	 * @param array<int, string> $phrases The phrases as stored, in order.
	 * @param string             $key     The exact key of the stored value they came from.
	 * @param string             $state   The source state letter.
	 * @param string|null        $primary The focus keyphrase already wanted, so that it is not repeated.
	 *
	 * @phpstan-param list<string> $phrases
	 */
	public static function focus_extra( Draft $draft, array $phrases, string $key, string $state, ?string $primary ): void {
		$kept = array();
		$seen = null === $primary ? array() : array( $primary );

		foreach ( $phrases as $text ) {
			$phrase = Keyphrase::parse( $text );

			if ( null === $phrase ) {
				$draft->loss( Code::UNSUPPORTED_FIELD, 'extra', Loss::safe( 'phrase_' . (string) Keyphrase::error( $text ) ) );

				continue;
			}

			if ( in_array( $phrase->text, $seen, true ) ) {
				continue;
			}

			if ( count( $kept ) >= Focus::MAX_EXTRA ) {
				$draft->loss( Code::UNSUPPORTED_FIELD, 'extra', 'phrase_over_the_most' );

				continue;
			}

			$seen[] = $phrase->text;
			$kept[] = $phrase->text;
		}

		if ( array() !== $kept ) {
			$draft->focus( 'extra', $kept, $key, $state );
		}
	}

	/**
	 * A text value of the source, ready to convert: null when there is nothing to import (the key is missing, NULL or an empty text), or when the value is
	 * not usable (a loss was added).
	 *
	 * @param Draft       $draft The draft that collects the losses.
	 * @param string      $field The field of the SEO document.
	 * @param SourceFacts $facts The values of the source object.
	 * @param string      $key   The exact key of the source value.
	 */
	private static function text_value( Draft $draft, string $field, SourceFacts $facts, string $key ): ?string {
		if ( ! $facts->has( $key ) ) {
			return null;
		}

		$value = $facts->get( $key );

		if ( null === $value ) {
			return null;
		}

		if ( ! is_string( $value ) ) {
			$draft->loss( Code::INVALID_VALUE, $field, 'type:' . $facts->state( $key ) );

			return null;
		}

		if ( strlen( $value ) > Capacity::SOURCE_VALUE_BYTES ) {
			$draft->loss( Code::SOURCE_TOO_LARGE, $field );

			return null;
		}

		return '' === trim( $value ) ? null : $value;
	}

	/**
	 * Normalises a text exactly as the document stores it, judges it, and wants it.
	 *
	 * @param Draft  $draft The draft that collects the result.
	 * @param string $field The field of the SEO document.
	 * @param string $text  The converted text.
	 * @param string $key   The exact key of the source value.
	 * @param string $state The source state letter.
	 */
	private static function accept_text( Draft $draft, string $field, string $text, string $key, string $state ): void {
		$normalized = MetaSchema::normalize_patch( array( $field => $text ) )[ $field ] ?? null;

		if ( null === $normalized ) {
			return;
		}

		foreach ( MetaSchema::validate( array( $field => $normalized ) ) as $issue ) {
			$draft->loss(
				match ( $issue->code ) {
					'too_long' => Code::TOO_LONG,
					'unknown_token' => Code::UNSUPPORTED_TOKEN,
					default => Code::INVALID_VALUE,
				},
				$field,
				$issue->code
			);
		}

		$draft->field( $field, $normalized, $key, $state );
	}
}
