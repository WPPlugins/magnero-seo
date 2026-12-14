<?php
/**
 * The template variables of one source and what each becomes in Magnero SEO.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Portability;

use MagneroSEO\Domain\TemplateEngine;

/**
 * A declarative dictionary: the pattern that finds a variable of the source in a text ("%%sitename%%", "%sitename%", "#site_title"), and for each variable
 * name the one Magnero SEO variable it becomes and whether that is EXACT (the same words and the same output, read from the source of the plugin) or
 * SEMANTIC (the closest variable, whose output is not the same: the page number with its words, an excerpt that the source builds from the body, and so on).
 *
 * What convert() does, and never does:
 *  - an EXACT variable becomes its Magnero SEO variable, nothing else is reported;
 *  - a SEMANTIC variable becomes its closest variable only when the caller accepted such conversions; the conversion is reported as a note
 *    (Code::SEMANTIC_TOKEN) next to the field, and without the acceptance the field is NOT converted (Code::NEEDS_ACCEPTANCE, which blocks that field);
 *  - a variable that the dictionary does not list (a custom field, a taxonomy, a date, a computed value) is never left in the text as a literal and never
 *    erased: the field is not converted and the variable is named (Code::UNSUPPORTED_TOKEN);
 *  - a text that already contains a "{name}" that Magnero SEO would read as its own variable is not converted (Code::LITERAL_BRACE): it would change
 *    meaning silently;
 *  - nothing of the text outside the variables is touched, and no variable is ever executed or evaluated: the dictionary is data.
 *
 * The dictionary never decides on its own that something is right: SEMANTIC is the default for every variable whose two sides were not compared in the
 * source of both plugins.
 */
final class TokenMap {

	public const EXACT    = 'exact';
	public const SEMANTIC = 'semantic';

	/**
	 * The pattern of a brace variable of Magnero SEO ("{title}"); it is the one TemplateEngine reads.
	 */
	private const OWN_PATTERN = '/\{[A-Za-z_][A-Za-z0-9_]*\}/';

	/**
	 * Creates the dictionary.
	 *
	 * @param string                                     $pattern A PCRE pattern whose first group is the name of a variable of the source.
	 * @param array<string, array{0: string, 1: string}> $rules   The name of a variable of the source => [the name of a Magnero SEO variable, EXACT or SEMANTIC].
	 */
	public function __construct(
		private readonly string $pattern,
		private readonly array $rules,
	) {
	}

	/**
	 * Converts the variables of a text.
	 *
	 * @param string $text   The text as the source stores it.
	 * @param bool   $accept Whether conversions whose output differs (SEMANTIC) are accepted.
	 * @param string $field  The field of Magnero SEO the text is for (named in every loss).
	 * @return array{text: string|null, losses: list<Loss>} The converted text, null when the field must not be written, and the losses and notes.
	 */
	public function convert( string $text, bool $accept, string $field ): array {
		if ( 1 === preg_match( self::OWN_PATTERN, $text ) ) {
			return array(
				'text'   => null,
				'losses' => array( new Loss( Code::LITERAL_BRACE, $field ) ),
			);
		}

		$losses  = array();
		$seen    = array();
		$blocked = false;

		$converted = preg_replace_callback(
			$this->pattern,
			function ( array $found ) use ( $accept, $field, &$losses, &$seen, &$blocked ): string {
				$name = $found[1];
				$rule = $this->rules[ $name ] ?? null;

				if ( null === $rule ) {
					$blocked  = true;
					$losses[] = self::once( $seen, new Loss( Code::UNSUPPORTED_TOKEN, $field, Loss::safe( $name ) ) );

					return $found[0];
				}

				if ( self::SEMANTIC === $rule[1] ) {
					if ( ! $accept ) {
						$blocked  = true;
						$losses[] = self::once( $seen, new Loss( Code::NEEDS_ACCEPTANCE, $field, Loss::safe( $name ) ) );

						return $found[0];
					}

					$losses[] = self::once( $seen, new Loss( Code::SEMANTIC_TOKEN, $field, Loss::safe( $name . '>' . $rule[0] ) ) );
				}

				return '{' . $rule[0] . '}';
			},
			$text
		);

		$losses = array_values( array_filter( $losses, static fn ( ?Loss $loss ): bool => null !== $loss ) );

		if ( null === $converted ) {
			return array(
				'text'   => null,
				'losses' => array( new Loss( Code::INVALID_VALUE, $field, 'pattern' ) ),
			);
		}

		// What was converted can only hold variables Magnero SEO knows; anything else means a variable slipped through and the field is not written.
		if ( $blocked || array() !== TemplateEngine::unknown_tokens( $converted ) ) {
			return array(
				'text'   => null,
				'losses' => array() === $losses ? array( new Loss( Code::UNSUPPORTED_TOKEN, $field ) ) : $losses,
			);
		}

		return array(
			'text'   => $converted,
			'losses' => $losses,
		);
	}

	/**
	 * Whether a text holds at least one variable of the source.
	 *
	 * @param string $text The text.
	 */
	public function has_tokens( string $text ): bool {
		return 1 === preg_match( $this->pattern, $text );
	}

	/**
	 * The loss, or null when the same loss (code and detail) was already reported for this text.
	 *
	 * @param array<string, bool> $seen The losses reported so far, by code and detail.
	 * @param Loss                $loss The loss.
	 */
	private static function once( array &$seen, Loss $loss ): ?Loss {
		$key = $loss->code . '|' . $loss->detail;

		if ( isset( $seen[ $key ] ) ) {
			return null;
		}

		$seen[ $key ] = true;

		return $loss;
	}
}
