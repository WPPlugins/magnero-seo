<?php
/**
 * A redirect rule as the plain, canonical definition an operation journals.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Portability;

use MagneroSEO\Domain\Redirects\MatchRule;
use MagneroSEO\Domain\Redirects\Schedule;

/**
 * The ten fields of a redirect rule in the words of the rule service (match_type, source, query, query_mode, ignore_case, target, status, enabled,
 * starts_at, ends_at), in one fixed order and one canonical text. The text is what the journal keeps as the value "after" of a rule item (a JSON text, not
 * a nested array: the journal document has a fixed depth, and a text is compared byte for byte), and it is what a rollback compares with the stored rule
 * before it deletes it. Nothing here decides whether a rule is valid: the rule domain (MatchRule, Schedule) does that when the definition is turned back
 * into a rule.
 */
final class RuleDefinition {

	/**
	 * The fields, in order.
	 */
	public const FIELDS = array( 'match_type', 'source', 'query', 'query_mode', 'ignore_case', 'target', 'status', 'enabled', 'starts_at', 'ends_at' );

	/**
	 * The definition of a validated rule and schedule.
	 *
	 * @param MatchRule $rule     The rule.
	 * @param Schedule  $schedule The time window.
	 * @return array{match_type: string, source: string, query: string, query_mode: string, ignore_case: bool, target: string, status: int, enabled: bool, starts_at: string|null, ends_at: string|null}
	 */
	public static function of( MatchRule $rule, Schedule $schedule ): array {
		return array(
			'match_type'  => $rule->match_type,
			'source'      => $rule->source_path,
			'query'       => $rule->source_query,
			'query_mode'  => $rule->query_mode,
			'ignore_case' => $rule->ignore_case,
			'target'      => $rule->target,
			'status'      => $rule->status,
			'enabled'     => $rule->enabled,
			'starts_at'   => $schedule->starts_at,
			'ends_at'     => $schedule->ends_at,
		);
	}

	/**
	 * The canonical text of a definition, null when it has none.
	 *
	 * @param array<string, mixed> $definition The definition.
	 */
	public static function to_text( array $definition ): ?string {
		return Canon::encode( $definition );
	}

	/**
	 * The definition a canonical text holds: exactly the ten fields with the types of the table (texts, a whole status, two flags, two moments or null),
	 * or null for anything else (a text that is not exactly what to_text() makes is never read).
	 *
	 * @param mixed $text The stored text.
	 * @return array{match_type: string, source: string, query: string, query_mode: string, ignore_case: bool, target: string, status: int, enabled: bool, starts_at: string|null, ends_at: string|null}|null
	 */
	public static function from_text( mixed $text ): ?array {
		if ( ! is_string( $text ) || strlen( $text ) > 16384 ) {
			return null;
		}

		$data = json_decode( $text, true, 4 );

		if ( ! is_array( $data ) || array_is_list( $data ) || count( $data ) !== count( self::FIELDS ) ) {
			return null;
		}

		foreach ( self::FIELDS as $field ) {
			if ( ! array_key_exists( $field, $data ) ) {
				return null;
			}
		}

		$starts = $data['starts_at'];
		$ends   = $data['ends_at'];

		if ( ! is_string( $data['match_type'] ) || ! is_string( $data['source'] ) || ! is_string( $data['query'] ) || ! is_string( $data['query_mode'] ) || ! is_string( $data['target'] ) ) {
			return null;
		}

		if ( ! is_bool( $data['ignore_case'] ) || ! is_bool( $data['enabled'] ) || ! is_int( $data['status'] ) || ( null !== $starts && ! is_string( $starts ) ) || ( null !== $ends && ! is_string( $ends ) ) ) {
			return null;
		}

		$definition = array(
			'match_type'  => $data['match_type'],
			'source'      => $data['source'],
			'query'       => $data['query'],
			'query_mode'  => $data['query_mode'],
			'ignore_case' => $data['ignore_case'],
			'target'      => $data['target'],
			'status'      => $data['status'],
			'enabled'     => $data['enabled'],
			'starts_at'   => $starts,
			'ends_at'     => $ends,
		);

		return self::to_text( $definition ) === $text ? $definition : null;
	}
}
