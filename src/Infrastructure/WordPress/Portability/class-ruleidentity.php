<?php
/**
 * The stored redirect rule that has a given identity, found with the proof of the answer.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\Redirects\MatchRule;
use MagneroSEO\Domain\Redirects\RuleCodec;
use MagneroSEO\Domain\Redirects\Schedule;
use MagneroSEO\Infrastructure\WordPress\Redirects\Repository;
use MagneroSEO\Infrastructure\WordPress\Redirects\Tables;
use Throwable;

/**
 * The one lookup that the repository of the rules does not offer: the rule with a given identity (the hash of its source and its match type, the unique key of the
 * table). It is shared by the preview of a redirect import and by the redirect target of the engine, so the two can never disagree about whether a rule exists,
 * and its answer is the same kind of answer as every other authoritative read of this module (Proof): "none" is a PROVEN answer of a statement that ran and matched
 * no row, and anything that is not proven (a statement that did not run, an answer that is not its own, a row that is not a whole number, a table that cannot be
 * named, a rule that the repository cannot read) is "error", which no caller may read as "there is no such rule".
 */
final class RuleIdentity {

	/**
	 * The stored rule with the identity of a rule.
	 *
	 * @param Repository $repository The repository of the rules of this site.
	 * @param MatchRule  $rule       The rule.
	 * @return array{status: string, stored: array{id: int, rule: MatchRule, schedule: Schedule, hits: string, last_hit_at: string|null, created_at: string, updated_at: string}|null} "found" with the stored rule, "none" (proven: the statement ran and no rule has that identity) or "error".
	 */
	public static function find( Repository $repository, MatchRule $rule ): array {
		global $wpdb;

		$error = array(
			'status' => 'error',
			'stored' => null,
		);

		try {
			$table = Tables::names( $wpdb )[ Tables::REDIRECTS ];
		} catch ( Throwable ) {
			return $error;
		}

		$token = Proof::token();

		Proof::begin();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One lookup of the unique identity (source hash and match type) that the repository itself does not offer; it reads, never writes, with the token of this call and the left join of a constant row, and the rule is then read through the repository.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT %s AS proof, r.id AS id FROM ( SELECT 1 AS one ) AS d LEFT JOIN %i AS r ON r.source_hash = %s AND r.match_type = %s LIMIT 1', $token, $table, RuleCodec::identity( $rule ), $rule->match_type ), ARRAY_A );

		$proven = Proof::rows( $rows, $token );

		if ( null === $proven || 1 !== count( $proven ) ) {
			return $error;
		}

		if ( Proof::is_miss( $proven[0], 'id' ) ) {
			return array(
				'status' => 'none',
				'stored' => null,
			);
		}

		if ( ! Proof::is_id( $proven[0]['id'] ?? null ) || (int) $proven[0]['id'] < 1 ) {
			return $error;
		}

		$read = $repository->get( (int) $proven[0]['id'] );

		if ( Repository::NOT_FOUND === $read['status'] ) {
			return array(
				'status' => 'none',
				'stored' => null,
			);
		}

		return Repository::OK === $read['status'] && null !== $read['stored']
			? array(
				'status' => 'found',
				'stored' => $read['stored'],
			)
			: $error;
	}
}
