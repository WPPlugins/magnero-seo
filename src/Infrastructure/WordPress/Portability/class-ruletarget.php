<?php
/**
 * The redirect rules as a target of an operation: rules are added through the rule repository and taken back only while they are exactly as they were added.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\Migration\Checkpoint;
use MagneroSEO\Domain\Portability\Canon;
use MagneroSEO\Domain\Portability\Code;
use MagneroSEO\Domain\Portability\FieldChange;
use MagneroSEO\Domain\Portability\Item;
use MagneroSEO\Domain\Portability\RuleDefinition;
use MagneroSEO\Domain\Redirects\MatchRule;
use MagneroSEO\Domain\Redirects\RuleCodec;
use MagneroSEO\Domain\Redirects\Schedule;
use MagneroSEO\Infrastructure\Queue\Clock;
use MagneroSEO\Infrastructure\WordPress\Redirects\Management;
use MagneroSEO\Infrastructure\WordPress\Redirects\Repository;
use MagneroSEO\Infrastructure\WordPress\Redirects\SchemaVersionStore;
use MagneroSEO\Infrastructure\WordPress\Redirects\Tables;
use Throwable;

/**
 * An item of this target has one pseudo field, "rule": the value before is null (the rule did not exist), the value after is the canonical text of the
 * definition of the rule (RuleDefinition). The rules of an import are ADDED, never replaced: a rule whose identity (its source and match configuration)
 * already exists is not written (an identical one is "already current", a different one is a duplicate that is reported), so nothing a person set up is
 * ever changed by an import.
 *
 * Writes: the rule is judged by the rule domain (Management::parse: MatchRule, Schedule and the self-redirect rule of the product), the schema marker of
 * the redirect tables is asked to be current (the repository asks it too), and the rule is added through Repository::create(). The fence of the run is
 * checked ONCE, right before that call (the lease and the slot as the database sees them): the repository is a service this class does not own, so the
 * statement that adds the rule cannot carry the fence the way a meta row write does, and a run that is cancelled in the few milliseconds between that
 * check and the insert still adds its rule (which a rollback then takes back). That limit is reported, not hidden.
 *
 * Rollback: the rule that was added is deleted by ONE statement that requires the id AND every field of the definition to be as it was added (the
 * canonical text of the stored rule is compared in the statement itself, column by column, strings by bytes), so a rule that an administrator edited since
 * is left (RULE_CHANGED) and a rule that is gone is not an error (RULE_GONE). Hit counters are not part of the definition: a rule that was only hit is
 * still "as it was added" and is deleted with its counters.
 *
 * Recovery of an item claimed and never settled: the identity is looked up; no rule, or a rule that was created before the claim, is "not written" (the next
 * apply finds the rule and leaves it); a rule of the identity that was created at or after the claim is ambiguous whatever its definition is. The table says
 * when a rule was created and what it is, not who created it, so the write of a run that died is never recovered as "written": the item would get the id of
 * a rule that may be another administrator's, and the rollback would delete it. The item stays uncertain, with no id, and the rule is left alone.
 */
final class RuleTarget implements Target {

	/**
	 * Creates the target.
	 *
	 * @param Repository         $repository The repository of the rules of this site.
	 * @param SchemaVersionStore $marker     The marker of the redirect schema.
	 * @param Clock              $clock      The clock.
	 */
	public function __construct(
		private readonly Repository $repository,
		private readonly SchemaVersionStore $marker,
		private readonly Clock $clock,
	) {
	}

	/**
	 * The definition of the rule the item refers to as it is stored right now (the canonical text), null for no rule.
	 *
	 * @param Item $item The item.
	 * @return array{status: string, code: string, values: array<string, mixed>}
	 */
	public function snapshot( Item $item ): array {
		if ( Checkpoint::STATE_CURRENT !== $this->marker->state() ) {
			return array(
				'status' => 'blocked',
				'code'   => Code::SCHEMA_UNAVAILABLE,
				'values' => array(),
			);
		}

		$text = null;

		if ( $item->ref > 0 ) {
			$read = $this->repository->get( $item->ref );

			// A rule that is not there (the repository says so) is "no rule"; a repository that could not read it is not.
			if ( Repository::NOT_FOUND !== $read['status'] && ( Repository::OK !== $read['status'] || null === $read['stored'] ) ) {
				return array(
					'status' => 'blocked',
					'code'   => Code::READ_FAILED,
					'values' => array(),
				);
			}

			$text = null === $read['stored'] ? null : RuleDefinition::to_text( RuleDefinition::of( $read['stored']['rule'], $read['stored']['schedule'] ) );
		}

		return array(
			'status' => 'ok',
			'code'   => '',
			'values' => array( 'rule' => $text ),
		);
	}

	/**
	 * Whether the item can be written: the rule is valid for the rule domain and the redirect tables are ready.
	 *
	 * @param Item $item The item.
	 * @return string The Code word of the problem, empty when the item can be written.
	 */
	public function validate( Item $item ): string {
		$field = $item->field( 'rule' );

		if ( null === $field || ! $this->parse( $field->after )['ok'] ) {
			return Code::INVALID_VALUE;
		}

		return Checkpoint::STATE_CURRENT === $this->marker->state() ? '' : Code::SCHEMA_UNAVAILABLE;
	}

	/**
	 * Adds the rule of the item.
	 *
	 * @param Item                 $item  The item, claimed by the batch.
	 * @param array<string, mixed> $fence The fence of the batch.
	 */
	public function apply( Item $item, array $fence ): WriteResult {
		$field = $item->field( 'rule' );
		$built = null === $field ? array( 'ok' => false ) : $this->parse( $field->after );

		if ( null === $field || ! $built['ok'] || ! isset( $built['rule'], $built['schedule'], $built['definition'] ) ) {
			return WriteResult::of( WriteResult::BLOCKED, Code::INVALID_VALUE );
		}

		if ( Checkpoint::STATE_CURRENT !== $this->marker->state() ) {
			return WriteResult::of( WriteResult::BLOCKED, Code::SCHEMA_UNAVAILABLE );
		}

		$looked = $this->find( $built['rule'] );

		// A database that could not be asked is not "there is no such rule": nothing is added, and the item can be tried again.
		if ( 'error' === $looked['status'] ) {
			return WriteResult::of( WriteResult::FAILED, Code::READ_FAILED );
		}

		if ( 'found' === $looked['status'] && null !== $looked['stored'] ) {
			$existing = $looked['stored'];
			$same     = Canon::same( RuleDefinition::of( $existing['rule'], $existing['schedule'] ), $built['definition'] );

			return $same ? WriteResult::of( WriteResult::UNCHANGED, Code::ALREADY_CURRENT ) : WriteResult::of( WriteResult::CONFLICT, Code::RULE_DUPLICATE );
		}

		if ( ! FencedSql::is_valid( $fence ) || ! FencedSql::is_open( $fence ) ) {
			return WriteResult::of( WriteResult::FENCED, Code::FENCED );
		}

		if ( $this->clock->now() >= (int) $fence['deadline'] ) {
			return WriteResult::of( WriteResult::EXPIRED, Code::LEASE_EXPIRED );
		}

		$made = $this->repository->create( $built['rule'], $built['schedule'], gmdate( 'Y-m-d H:i:s' ) );

		if ( Repository::OK === $made['status'] && is_int( $made['id'] ) ) {
			return WriteResult::written( $made['id'], Canon::hash( $field->after ), true );
		}

		return match ( $made['status'] ) {
			Repository::DUPLICATE => WriteResult::of( WriteResult::CONFLICT, Code::RULE_DUPLICATE ),
			Repository::SCHEMA => WriteResult::of( WriteResult::BLOCKED, Code::SCHEMA_UNAVAILABLE ),
			Repository::INVALID_INPUT, Repository::CORRUPT => WriteResult::of( WriteResult::BLOCKED, Code::RULE_REFUSED ),
			default => WriteResult::of( WriteResult::FAILED, Code::WRITE_FAILED ),
		};
	}

	/**
	 * Deletes the rule that was added, only while it is exactly as it was added.
	 *
	 * @param Item                 $item  The item, claimed by the batch.
	 * @param array<string, mixed> $fence The fence of the batch.
	 */
	public function rollback( Item $item, array $fence ): WriteResult {
		$field = $item->field( 'rule' );

		if ( null === $field || $item->ref < 1 ) {
			return WriteResult::of( WriteResult::BLOCKED, Code::NOT_WRITTEN );
		}

		$definition = RuleDefinition::from_text( $field->after );

		if ( null === $definition ) {
			return WriteResult::of( WriteResult::BLOCKED, Code::INVALID_VALUE );
		}

		if ( Checkpoint::STATE_CURRENT !== $this->marker->state() ) {
			return WriteResult::of( WriteResult::BLOCKED, Code::SCHEMA_UNAVAILABLE );
		}

		if ( ! FencedSql::is_valid( $fence ) || ! FencedSql::is_open( $fence ) ) {
			return WriteResult::of( WriteResult::FENCED, Code::FENCED );
		}

		if ( $this->clock->now() >= (int) $fence['deadline'] ) {
			return WriteResult::of( WriteResult::EXPIRED, Code::LEASE_EXPIRED );
		}

		$deleted = $this->delete_exact( $item->ref, $definition );

		if ( null === $deleted ) {
			return WriteResult::of( WriteResult::FAILED, Code::WRITE_FAILED );
		}

		if ( $deleted ) {
			return WriteResult::rolled_back( WriteResult::RESTORED, '', array( $field->with_undo( FieldChange::UNDO_RESTORED ) ), '', true );
		}

		$read = $this->repository->get( $item->ref );

		if ( Repository::NOT_FOUND === $read['status'] ) {
			return WriteResult::rolled_back( WriteResult::UNCHANGED, Code::RULE_GONE, array( $field->with_undo( FieldChange::UNDO_RESTORED ) ), '', true );
		}

		// The statement deleted nothing and the repository could not read the rule: it is not known whether it was changed, so nothing is claimed.
		if ( Repository::OK !== $read['status'] ) {
			return WriteResult::of( WriteResult::FAILED, Code::READ_FAILED );
		}

		return WriteResult::rolled_back( WriteResult::CONFLICT, Code::RULE_CHANGED, array( $field->with_undo( FieldChange::UNDO_CONFLICT ) ), '', true );
	}

	/**
	 * Judges an item that a run claimed and never settled.
	 *
	 * @param Item $item The item.
	 */
	public function recover( Item $item ): WriteResult {
		$field = $item->field( 'rule' );
		$built = null === $field ? array( 'ok' => false ) : $this->parse( $field->after );

		if ( null === $field || ! $built['ok'] || ! isset( $built['rule'], $built['definition'] ) ) {
			return WriteResult::of( WriteResult::BLOCKED, Code::INVALID_VALUE );
		}

		if ( Checkpoint::STATE_CURRENT !== $this->marker->state() ) {
			return WriteResult::of( WriteResult::BLOCKED, Code::SCHEMA_UNAVAILABLE );
		}

		$looked = $this->find( $built['rule'] );

		// The database could not be asked: the item is not judged (a block, which the engine keeps as uncertain with its promise of rollback).
		if ( 'error' === $looked['status'] ) {
			return WriteResult::of( WriteResult::BLOCKED, Code::READ_FAILED );
		}

		if ( 'found' !== $looked['status'] || null === $looked['stored'] ) {
			return WriteResult::of( WriteResult::NOT_WRITTEN, Code::RECOVERED_UNDONE );
		}

		$existing = $looked['stored'];

		// A rule that was already there when the batch claimed the item is not this run's write (the time is stored in UTC, to the second): the item was not written, and the next apply finds the rule
		// and leaves it as it is.
		if ( strcmp( $existing['created_at'], gmdate( 'Y-m-d H:i:s', $item->at ) ) < 0 ) {
			return WriteResult::of( WriteResult::NOT_WRITTEN, Code::RECOVERED_UNDONE );
		}

		// A rule of the identity that was created at or after the claim is NOT proven to be this run's write, whatever its definition: the run may have died after its insert, or another administrator may
		// have added the same rule (or a different one) the same second or minutes after the claim. The table has no owner of a rule and no record of the insert, and the time to the second and the
		// definition are the same whoever made the rule. "Written" would give the item the id of the rule, and the rollback of the operation deletes the rule it finds under that id when it still has the
		// definition: somebody else's rule would go. So nothing is claimed: the item is left uncertain (with no id, nothing to take back, never applied again), and the rule stays as it is.
		return WriteResult::of( WriteResult::AMBIGUOUS, Code::AMBIGUOUS );
	}

	/**
	 * Builds the rule and the schedule of a stored definition text with the rule domain.
	 *
	 * @param mixed $text The canonical definition text.
	 * @return array{ok: bool, rule?: MatchRule, schedule?: Schedule, definition?: array<string, mixed>}
	 */
	private function parse( mixed $text ): array {
		$definition = RuleDefinition::from_text( $text );

		if ( null === $definition ) {
			return array( 'ok' => false );
		}

		$parsed = Management::parse( $definition );

		if ( null === $parsed['rule'] || null === $parsed['schedule'] || array() !== $parsed['issues'] ) {
			return array( 'ok' => false );
		}

		// A definition that the rule domain would write differently (a source that was not canonical) is not a definition of this build.
		if ( ! Canon::same( RuleDefinition::of( $parsed['rule'], $parsed['schedule'] ), $definition ) ) {
			return array( 'ok' => false );
		}

		return array(
			'ok'         => true,
			'rule'       => $parsed['rule'],
			'schedule'   => $parsed['schedule'],
			'definition' => $definition,
		);
	}

	/**
	 * The stored rule that has the identity of a rule (see RuleIdentity: "none" is a proven answer, never a failed read).
	 *
	 * @param MatchRule $rule The rule.
	 * @return array{status: string, stored: array{id: int, rule: MatchRule, schedule: Schedule, hits: string, last_hit_at: string|null, created_at: string, updated_at: string}|null}
	 */
	private function find( MatchRule $rule ): array {
		return RuleIdentity::find( $this->repository, $rule );
	}

	/**
	 * Deletes a rule only while its id and every field of the definition are as given.
	 *
	 * @param int                  $id         The rule ID.
	 * @param array<string, mixed> $definition The definition the rule must still have.
	 * @return bool|null True when one row was deleted, false when nothing was, null on a database error.
	 */
	private function delete_exact( int $id, array $definition ): ?bool {
		global $wpdb;

		$parsed = Management::parse( $definition );

		if ( null === $parsed['rule'] || null === $parsed['schedule'] ) {
			return null;
		}

		try {
			$table = Tables::names( $wpdb )[ Tables::REDIRECTS ];
		} catch ( Throwable ) {
			return null;
		}

		$fields = RuleCodec::encode( $parsed['rule'] );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The conditional delete of one rule that this operation added: the repository deletes by id alone, and a rule that was edited since must survive, so the statement requires every field of the definition (strings by bytes, the two moments null-safe).
		$affected = $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE id = %d AND match_type = %s AND source_hash = %s AND source = CAST(%s AS BINARY) AND target = CAST(%s AS BINARY) AND status_code = %d AND enabled = %d AND source_query = CAST(%s AS BINARY) AND query_mode = %s AND ignore_case = %d AND starts_at <=> NULLIF( %s, '' ) AND ends_at <=> NULLIF( %s, '' )", $table, $id, $fields['match_type'], $fields['source_hash'], $fields['source'], $fields['target'], $fields['status_code'], $fields['enabled'], $fields['source_query'], $fields['query_mode'], $fields['ignore_case'], $parsed['schedule']->starts_at ?? '', $parsed['schedule']->ends_at ?? '' ) );

		return false === $affected ? null : 1 === $affected;
	}
}
