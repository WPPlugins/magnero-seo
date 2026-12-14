<?php
/**
 * The validator of the answers of the model.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AI;

use JsonException;
use MagneroSEO\Domain\Schema\Advanced\Entry;
use MagneroSEO\Domain\Text;

/**
 * The only door through which text that a model wrote becomes a Suggestion. The answer is UNTRUSTED DATA, whatever the structured output promised: it is parsed as JSON of bounded depth (anything else is "not_json"), must
 * be an object with exactly the keys the schema of its kind names, and every text in it must be plain: valid UTF-8, no angle bracket (so no markup of any kind), no link (no scheme, no "www.", no "javascript:", no
 * "data:"), no control character (white space is squeezed to single spaces), not empty and within the bound of its field. A text that breaks one of these rules is REFUSED, never repaired, cut or stripped into something the
 * model did not write.
 *
 * The two schema kinds are judged a second time by the very reader of the typed advanced schema (Entry::read in its strict mode, as a switched OFF entry of the type): the same field table, the same bounds and the same
 * rules that a person's input is judged by, so that a draft that is stored here is one the schema can store. What the schema reader cannot judge is whether the content is TRUE or supported by the page: the validator only
 * says, as flags, that an answer or a step is not word for word in the text that was sent ("answer_2_not_in_page"), that the suggestion changes nothing ("same_as_current") and that a person has to review it
 * ("review_required", "needs_visible_content": a FAQ or a how-to entry is only shown to visitors when its content is on the page, which a person has to make so). No flag says a suggestion is right.
 *
 * The probe entry is not a template entry and passes no registry of ACF variables: a "{acf_...}" in an answer is only plain text of a non-template entry (placeholders are not read there), so the syntax of a variable
 * gives a model no way to reach a field of the site, and no value of an ACF field is part of the content that is sent to a model (Content holds the text of the post only).
 *
 * Nothing here calls a tool, fetches a link, runs code or publishes anything, and nothing here reads a stored value other than the content that is given.
 */
final class Validator {

	/**
	 * The identifier of the probe entry the schema reader judges (it is never stored).
	 */
	private const PROBE = 'ai';

	/**
	 * Makes a suggestion of the text of an answer, or says in a fixed word why it is not one: "not_json", "shape" (not an object with exactly the keys of the schema), "text" (a text that is empty, too long or not plain),
	 * "count" (too many or no items), "duplicate" (the same question twice), "no_steps" or "schema" (the typed schema does not accept it).
	 *
	 * @param string  $kind    The kind.
	 * @param string  $text    The text of the answer.
	 * @param Content $content The content that was sent (the flags compare with it).
	 */
	public static function parse( string $kind, string $text, Content $content ): Suggestion|string {
		if ( ! Kind::is( $kind ) || '' === Prompts::system( $kind ) ) {
			return 'shape';
		}

		try {
			$data = json_decode( $text, true, 8, JSON_THROW_ON_ERROR );
		} catch ( JsonException ) {
			return 'not_json';
		}

		if ( ! is_array( $data ) || array_is_list( $data ) ) {
			return 'shape';
		}

		$values = self::read( $kind, $data );

		if ( is_string( $values ) ) {
			return $values;
		}

		return new Suggestion( $kind, $values, self::flags( $kind, $values, $content ) );
	}

	/**
	 * The values of a kind as they are accepted (plain, bounded, in the shape the kind has), or null when they are not acceptable. It is the rule a stored draft is read by again.
	 *
	 * @param string                  $kind   The kind.
	 * @param array<array-key, mixed> $values The values.
	 * @return array<string, mixed>|null
	 */
	public static function check( string $kind, array $values ): ?array {
		$read = self::read( $kind, $values );

		return is_array( $read ) ? $read : null;
	}

	/**
	 * A text that is plain and within a bound, in its squeezed form, or null.
	 *
	 * @param mixed $value The text.
	 * @param int   $max   The most characters.
	 */
	public static function plain( mixed $value, int $max ): ?string {
		if ( ! is_string( $value ) || ! mb_check_encoding( $value, 'UTF-8' ) || 1 === preg_match( '/[<>]/', $value ) ) {
			return null;
		}

		$text = Text::squash( $value );

		if ( '' === $text || Text::length( $text ) > $max || 1 === preg_match( '#(?:[a-z][a-z0-9+.\-]*://|\bwww\.|\bjavascript:|\bdata:)#i', $text ) ) {
			return null;
		}

		return $text;
	}

	/**
	 * Whether a text is, once its case and its white space are squeezed, a part of the text that was sent.
	 *
	 * @param string  $text    The text.
	 * @param Content $content The content that was sent.
	 */
	public static function in_page( string $text, Content $content ): bool {
		$needle = mb_strtolower( Text::squash( $text ), 'UTF-8' );

		return '' !== $needle && str_contains( mb_strtolower( Text::squash( $content->plain() ), 'UTF-8' ), $needle );
	}

	/**
	 * Reads the values of a kind: the accepted values or the word of the refusal.
	 *
	 * @param string                  $kind   The kind.
	 * @param array<array-key, mixed> $values The values.
	 * @return array<string, mixed>|string
	 */
	private static function read( string $kind, array $values ): array|string {
		return match ( $kind ) {
			Kind::TITLE => self::single( $values, 'title', Limits::TITLE_CHARS ),
			Kind::DESCRIPTION => self::single( $values, 'description', Limits::DESCRIPTION_CHARS ),
			Kind::ALT => self::single( $values, 'alt', Limits::ALT_CHARS ),
			Kind::FAQ => self::faq( $values ),
			Kind::HOWTO => self::howto( $values ),
			default => 'shape',
		};
	}

	/**
	 * Reads an object with one plain text.
	 *
	 * @param array<array-key, mixed> $values The values.
	 * @param string                  $key    The only key.
	 * @param int                     $max    The most characters.
	 * @return array<string, mixed>|string
	 */
	private static function single( array $values, string $key, int $max ): array|string {
		if ( array_keys( $values ) !== array( $key ) ) {
			return 'shape';
		}

		$text = self::plain( $values[ $key ], $max );

		return null === $text ? 'text' : array( $key => $text );
	}

	/**
	 * Reads the questions and answers of a FAQ.
	 *
	 * @param array<array-key, mixed> $values The values.
	 * @return array<string, mixed>|string
	 */
	private static function faq( array $values ): array|string {
		if ( array_keys( $values ) !== array( 'questions' ) ) {
			return 'shape';
		}

		$items = $values['questions'];

		if ( ! is_array( $items ) || ! array_is_list( $items ) ) {
			return 'shape';
		}

		if ( count( $items ) < 1 || count( $items ) > Limits::FAQ_ITEMS ) {
			return 'count';
		}

		$pairs = array();
		$seen  = array();

		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || 2 !== count( $item ) || ! array_key_exists( 'question', $item ) || ! array_key_exists( 'answer', $item ) ) {
				return 'shape';
			}

			$question = self::plain( $item['question'], Limits::FAQ_QUESTION_CHARS );
			$answer   = self::plain( $item['answer'], Limits::FAQ_ANSWER_CHARS );

			if ( null === $question || null === $answer ) {
				return 'text';
			}

			$name = mb_strtolower( $question, 'UTF-8' );

			if ( isset( $seen[ $name ] ) ) {
				return 'duplicate';
			}

			$seen[ $name ] = true;
			$pairs[]       = array(
				'question' => $question,
				'answer'   => $answer,
			);
		}

		return self::typed( 'FAQPage', array( 'questions' => $pairs ) );
	}

	/**
	 * Reads the name and the steps of a how-to.
	 *
	 * @param array<array-key, mixed> $values The values.
	 * @return array<string, mixed>|string
	 */
	private static function howto( array $values ): array|string {
		if ( 2 !== count( $values ) || ! array_key_exists( 'name', $values ) || ! array_key_exists( 'steps', $values ) ) {
			return 'shape';
		}

		$name  = self::plain( $values['name'], Limits::HOWTO_NAME_CHARS );
		$items = $values['steps'];

		if ( ! is_array( $items ) || ! array_is_list( $items ) ) {
			return 'shape';
		}

		if ( array() === $items ) {
			return 'no_steps';
		}

		if ( count( $items ) > Limits::HOWTO_STEPS ) {
			return 'count';
		}

		if ( null === $name ) {
			return 'text';
		}

		$steps = array();

		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || ! array_key_exists( 'text', $item ) || ( 1 !== count( $item ) && ( 2 !== count( $item ) || ! array_key_exists( 'name', $item ) ) ) ) {
				return 'shape';
			}

			$text = self::plain( $item['text'], Limits::HOWTO_STEP_CHARS );

			if ( null === $text ) {
				return 'text';
			}

			$step = array( 'text' => $text );

			// A step may have no title: its title is then missing or an empty text, and nothing else.
			if ( array_key_exists( 'name', $item ) && ! ( is_string( $item['name'] ) && '' === trim( $item['name'] ) ) ) {
				$title = self::plain( $item['name'], Limits::HOWTO_STEP_NAME );

				if ( null === $title ) {
					return 'text';
				}

				$step = array(
					'name' => $title,
					'text' => $text,
				);
			}

			$steps[] = $step;
		}

		return self::typed(
			'HowTo',
			array(
				'name'  => $name,
				'steps' => $steps,
			)
		);
	}

	/**
	 * Judges the values a second time by the reader of the typed advanced schema, as a switched off entry of the type, in its strict mode.
	 *
	 * @param string               $type   The type of the entry.
	 * @param array<string, mixed> $values The values, already plain and bounded.
	 * @return array<string, mixed>|string The values, or "schema".
	 */
	private static function typed( string $type, array $values ): array|string {
		$read = Entry::read(
			array(
				'id'      => self::PROBE,
				'type'    => $type,
				'enabled' => false,
				'fields'  => $values,
			),
			false,
			'',
			true
		);

		return null === $read['entry'] || array() !== $read['issues'] ? 'schema' : $values;
	}

	/**
	 * The flags a person has to see with a suggestion of a kind.
	 *
	 * @param string               $kind    The kind.
	 * @param array<string, mixed> $values  The accepted values.
	 * @param Content              $content The content that was sent.
	 * @return list<string>
	 */
	private static function flags( string $kind, array $values, Content $content ): array {
		$flags = array();

		if ( Kind::TITLE === $kind && ( $content->parts['seo_title'] ?? null ) === ( $values['title'] ?? '' ) ) {
			$flags[] = 'same_as_current';
		}

		if ( Kind::DESCRIPTION === $kind && ( $content->parts['seo_description'] ?? null ) === ( $values['description'] ?? '' ) ) {
			$flags[] = 'same_as_current';
		}

		if ( Kind::is_schema( $kind ) ) {
			$flags[] = 'review_required';
			$flags[] = 'needs_visible_content';
		}

		if ( Kind::FAQ === $kind ) {
			foreach ( $values['questions'] as $at => $pair ) {
				if ( ! self::in_page( $pair['answer'], $content ) ) {
					$flags[] = 'answer_' . ( $at + 1 ) . '_not_in_page';
				}
			}
		}

		if ( Kind::HOWTO === $kind ) {
			foreach ( $values['steps'] as $at => $step ) {
				if ( ! self::in_page( $step['text'], $content ) ) {
					$flags[] = 'step_' . ( $at + 1 ) . '_not_in_page';
				}
			}
		}

		return $flags;
	}
}
