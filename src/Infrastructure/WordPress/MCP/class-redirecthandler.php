<?php
/**
 * The tools of the redirect rules and the 404 log.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\MCP;

use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\MCP\Outcome;
use MagneroSEO\Domain\NotFound\LogFilter;
use MagneroSEO\Domain\NotFound\MonitorSettings;
use MagneroSEO\Domain\Redirects\Auto\Settings as AutoSettings;
use MagneroSEO\Domain\Redirects\ListQuery;
use MagneroSEO\Domain\Redirects\MatchRule;
use MagneroSEO\Domain\Redirects\Rule;
use MagneroSEO\Domain\Redirects\Schedule;
use MagneroSEO\Domain\Setup\Fingerprint;
use MagneroSEO\Infrastructure\WordPress\NotFound\Management as NotFoundManagement;
use MagneroSEO\Infrastructure\WordPress\NotFound\SettingsStore;
use MagneroSEO\Infrastructure\WordPress\Redirects\AutoSettingsStore;
use MagneroSEO\Infrastructure\WordPress\Redirects\Management as RulesManagement;
use MagneroSEO\Infrastructure\WordPress\Redirects\Repository;

/**
 * Delegates to the management services of the rules and of the 404 log: the same validation, the same repository words and the same closure of the
 * redirects permission as the admin screens, so nothing is judged twice. The rules and the log rows have no stored revision: a preview returns a
 * fingerprint of the rule and the expected fingerprint is compared right before the write, which detects a change made in between but is not an
 * atomic lock. A repeated create makes another rule (the repository refuses an exact duplicate); a repeated delete answers "not found".
 */
final class RedirectHandler implements Handler {

	/**
	 * Creates the handler.
	 *
	 * @param Services $services The services.
	 */
	public function __construct( private readonly Services $services ) {
	}

	/**
	 * Runs one tool.
	 *
	 * @param string               $tool The tool name.
	 * @param array<string, mixed> $args The validated input.
	 * @param bool                 $dry  Whether the call is a dry run.
	 */
	public function call( string $tool, array $args, bool $dry ): Outcome {
		$rules = $this->services->redirects();
		$log   = $this->services->notfound();

		if ( str_starts_with( $tool, 'redirects-' ) ) {
			return null === $rules ? Outcome::refused( Outcome::UNAVAILABLE ) : $this->rules( $rules, $tool, $args, $dry );
		}

		return null === $log ? Outcome::refused( Outcome::UNAVAILABLE ) : $this->log( $log, $tool, $args, $dry );
	}

	/**
	 * The tools of the rules.
	 *
	 * @param RulesManagement      $rules The management of the rules.
	 * @param string               $tool  The tool name.
	 * @param array<string, mixed> $args  The validated input.
	 * @param bool                 $dry   Whether the call is a dry run.
	 */
	private function rules( RulesManagement $rules, string $tool, array $args, bool $dry ): Outcome {
		return match ( $tool ) {
			'redirects-list' => $this->rule_page( $rules, $args ),
			'redirects-summary' => $this->rule_summary( $rules ),
			'redirects-export-server' => $this->rule_export( $rules, $args ),
			'redirects-auto-get' => $this->auto_get( $rules ),
			'redirects-auto-update' => $this->auto_update( $rules, (array) $args['settings'], $dry ),
			'redirects-get' => $this->rule_one( $rules, (int) $args['id'] ),
			'redirects-create' => $this->rule_create( $rules, (array) $args['rule'], $dry ),
			'redirects-update' => $this->rule_update( $rules, (int) $args['id'], $args, $dry ),
			'redirects-set-enabled' => self::written( $rules->set_enabled( (int) $args['id'], (bool) $args['enabled'] ), array( 'id' => (int) $args['id'] ) ),
			'redirects-delete' => self::written( $rules->delete( (int) $args['id'] ), array( 'id' => (int) $args['id'] ) ),
			'redirects-bulk' => $this->rule_bulk( $rules, $args, $dry ),
			default => Outcome::refused( Outcome::UNAVAILABLE ),
		};
	}

	/**
	 * One page of rules: the plain list by ID (after_id), or, with a search, a filter, an order or a cursor, the filtered list by keyset (after).
	 *
	 * @param RulesManagement      $rules The management of the rules.
	 * @param array<string, mixed> $args  The validated input.
	 */
	private function rule_page( RulesManagement $rules, array $args ): Outcome {
		$limit   = isset( $args['limit'] ) ? (int) $args['limit'] : 20;
		$filters = array_intersect_key( $args, array_flip( ListQuery::FIELDS ) );

		if ( array() !== $filters ) {
			if ( isset( $args['after_id'] ) && 0 !== (int) $args['after_id'] ) {
				return Outcome::refused( Outcome::INVALID, array( new Issue( 'after_id', 'conflict', 'after_id is for the plain list; use after with a search, a filter or an order.' ) ) );
			}

			$found = $rules->search( $filters, $limit );

			if ( RulesManagement::OK !== $found['status'] ) {
				return self::refusal( $found['status'], false, $found['issues'] );
			}

			return Outcome::read(
				array(
					'items'       => array_map( static fn ( array $view ): array => $view + array( 'fingerprint' => self::print_of( $view ) ), $found['items'] ),
					'next_cursor' => $found['next_cursor'],
					'query'       => $found['query'],
				)
			);
		}

		$page = $rules->page( isset( $args['after_id'] ) ? (int) $args['after_id'] : 0, $limit );

		if ( RulesManagement::OK !== $page['status'] ) {
			return self::refusal( $page['status'], false );
		}

		return Outcome::read(
			array(
				'items'      => array_map( static fn ( array $view ): array => $view + array( 'fingerprint' => self::print_of( $view ) ), $page['items'] ),
				'next_after' => $page['next_after'],
			)
		);
	}

	/**
	 * What the rule table holds, counted.
	 *
	 * @param RulesManagement $rules The management of the rules.
	 */
	private function rule_summary( RulesManagement $rules ): Outcome {
		$read = $rules->summary();

		if ( RulesManagement::OK !== $read['status'] ) {
			return self::refusal( $read['status'], false );
		}

		return Outcome::read( array( 'counts' => $read['counts'] ) );
	}

	/**
	 * One part of the rules written as server text; nothing is written to a server.
	 *
	 * @param RulesManagement      $rules The management of the rules.
	 * @param array<string, mixed> $args  The validated input.
	 */
	private function rule_export( RulesManagement $rules, array $args ): Outcome {
		$made = $rules->export_server_rules( (string) $args['format'], isset( $args['after_id'] ) ? (int) $args['after_id'] : 0 );

		if ( RulesManagement::OK !== $made['status'] ) {
			return self::refusal( $made['status'], false );
		}

		return Outcome::read(
			array(
				'format'     => $made['format'],
				'filename'   => $made['filename'],
				'mime'       => $made['mime'],
				'content'    => $made['content'],
				'exported'   => $made['exported'],
				'skipped'    => $made['skipped'],
				'left_out'   => $made['left_out'],
				'rows'       => $made['rows'],
				'next_after' => $made['next_after'],
			)
		);
	}

	/**
	 * Reads the settings of the automatic redirects.
	 *
	 * @param RulesManagement $rules The management of the rules.
	 */
	private function auto_get( RulesManagement $rules ): Outcome {
		$read = $rules->auto_settings();

		if ( RulesManagement::OK !== $read['status'] ) {
			return self::refusal( $read['status'], false );
		}

		return Outcome::read(
			array(
				'settings' => $read['settings']->to_array(),
				'state'    => $read['state'],
				'writable' => in_array( $read['state'], array( AutoSettings::STATE_ABSENT, AutoSettings::STATE_CURRENT ), true ),
			)
		);
	}

	/**
	 * Changes the settings of the automatic redirects.
	 *
	 * @param RulesManagement      $rules    The management of the rules.
	 * @param array<string, mixed> $settings The fields to change.
	 * @param bool                 $dry      Whether the call is a dry run.
	 */
	private function auto_update( RulesManagement $rules, array $settings, bool $dry ): Outcome {
		$read = $rules->auto_settings();

		if ( RulesManagement::OK !== $read['status'] ) {
			return self::refusal( $read['status'], false );
		}

		if ( $dry ) {
			// A stored document of a newer version or another shape is never overwritten, so there is nothing to preview a write for.
			if ( ! in_array( $read['state'], array( AutoSettings::STATE_ABSENT, AutoSettings::STATE_CURRENT ), true ) ) {
				return Outcome::refused( Outcome::BLOCKED );
			}

			$parsed = AutoSettings::parse( $settings, $read['settings'] );

			if ( array() !== $parsed['issues'] ) {
				return Outcome::refused( Outcome::INVALID, $parsed['issues'] );
			}

			return Outcome::preview(
				array(
					'dry_run' => true,
					'current' => $read['settings']->to_array(),
					'result'  => $parsed['settings']->to_array(),
				)
			);
		}

		$saved = $rules->save_auto_settings( $settings );

		return match ( $saved['status'] ) {
			AutoSettingsStore::SAVED => Outcome::done( array( 'settings' => $saved['settings']->to_array() ) ),
			AutoSettingsStore::INVALID => Outcome::refused( Outcome::INVALID, $saved['issues'] ),
			AutoSettingsStore::BLOCKED => Outcome::refused( Outcome::BLOCKED, array(), true ),
			AutoSettingsStore::STALE => Outcome::refused( Outcome::STALE, array(), true ),
			RulesManagement::FORBIDDEN => Outcome::refused( Outcome::FORBIDDEN ),
			RulesManagement::UNAVAILABLE => Outcome::refused( Outcome::UNAVAILABLE ),
			default => Outcome::refused( Outcome::FAILED, array(), true ),
		};
	}

	/**
	 * One rule with its fingerprint.
	 *
	 * @param RulesManagement $rules The management of the rules.
	 * @param int             $id    The ID of the rule.
	 */
	private function rule_one( RulesManagement $rules, int $id ): Outcome {
		$read = $rules->get( $id );

		if ( RulesManagement::OK !== $read['status'] || null === $read['rule'] ) {
			return self::refusal( $read['status'], false );
		}

		return Outcome::read(
			array(
				'rule'        => $read['rule'],
				'fingerprint' => self::print_of( $read['rule'] ),
			)
		);
	}

	/**
	 * Creates one rule.
	 *
	 * @param RulesManagement      $rules The management of the rules.
	 * @param array<string, mixed> $rule  The rule fields.
	 * @param bool                 $dry   Whether the call is a dry run.
	 */
	private function rule_create( RulesManagement $rules, array $rule, bool $dry ): Outcome {
		if ( $dry ) {
			return self::previewed( $rule );
		}

		$made = $rules->create( $rule );

		return self::written( $made, array( 'id' => $made['id'] ) );
	}

	/**
	 * Replaces one rule.
	 *
	 * @param RulesManagement      $rules The management of the rules.
	 * @param int                  $id    The ID of the rule.
	 * @param array<string, mixed> $args  The validated input.
	 * @param bool                 $dry   Whether the call is a dry run.
	 */
	private function rule_update( RulesManagement $rules, int $id, array $args, bool $dry ): Outcome {
		$read = $rules->get( $id );

		if ( RulesManagement::OK !== $read['status'] || null === $read['rule'] ) {
			return self::refusal( $read['status'], false );
		}

		$print = self::print_of( $read['rule'] );

		if ( array_key_exists( 'expected_fingerprint', $args ) && ! hash_equals( $print, (string) $args['expected_fingerprint'] ) ) {
			return Outcome::refused( Outcome::STALE );
		}

		if ( $dry ) {
			$preview = self::previewed( (array) $args['rule'] );

			return $preview->is_ok() ? Outcome::preview(
				$preview->data + array(
					'current'     => self::definition( $read['rule'] ),
					'fingerprint' => $print,
				)
			) : $preview;
		}

		return self::written( $rules->update( $id, (array) $args['rule'] ), array( 'id' => $id ) );
	}

	/**
	 * One operation on several rules.
	 *
	 * @param RulesManagement      $rules The management of the rules.
	 * @param array<string, mixed> $args  The validated input.
	 * @param bool                 $dry   Whether the call is a dry run.
	 */
	private function rule_bulk( RulesManagement $rules, array $args, bool $dry ): Outcome {
		$operation = (string) $args['operation'];
		$ids       = array_map( 'intval', (array) $args['ids'] );

		if ( $dry ) {
			return Outcome::preview(
				array(
					'dry_run'   => true,
					'operation' => $operation,
					'ids'       => $ids,
					'count'     => count( $ids ),
				)
			);
		}

		if ( RulesManagement::BULK_DELETE === $operation && true !== ( $args['confirm'] ?? false ) ) {
			return Outcome::refused( Outcome::INVALID, array( new Issue( 'confirm', 'required', 'Deleting rules needs confirm:true.' ) ) );
		}

		return self::counted( $rules->bulk( $operation, $ids ) );
	}

	/**
	 * The tools of the 404 log and its settings.
	 *
	 * @param NotFoundManagement   $log  The management of the log.
	 * @param string               $tool The tool name.
	 * @param array<string, mixed> $args The validated input.
	 * @param bool                 $dry  Whether the call is a dry run.
	 */
	private function log( NotFoundManagement $log, string $tool, array $args, bool $dry ): Outcome {
		return match ( $tool ) {
			'notfound-list' => $this->log_page( $log, $args ),
			'notfound-summary' => $this->log_summary( $log ),
			'notfound-ignore' => $this->log_ignore( $log, (int) $args['id'], $dry ),
			'notfound-unignore' => self::written( $log->unignore( (string) $args['path'] ), array( 'path' => (string) $args['path'] ) ),
			'notfound-delete' => self::written( $log->delete( (int) $args['id'] ), array( 'id' => (int) $args['id'] ) ),
			'notfound-delete-many' => self::counted( $log->delete_many( array_map( 'intval', (array) $args['ids'] ) ) ),
			'notfound-clear' => $this->log_clear( $log ),
			'notfound-convert' => $this->log_convert( $log, $args, $dry ),
			'notfound-settings-get' => $this->monitor_get( $log ),
			'notfound-settings-update' => $this->monitor_update( $log, (array) $args['settings'], $dry ),
			default => Outcome::refused( Outcome::UNAVAILABLE ),
		};
	}

	/**
	 * One page of the 404 log.
	 *
	 * @param NotFoundManagement   $log  The management of the log.
	 * @param array<string, mixed> $args The validated input.
	 */
	private function log_page( NotFoundManagement $log, array $args ): Outcome {
		$page = $log->page( isset( $args['page'] ) ? (int) $args['page'] : 1, isset( $args['per_page'] ) ? (int) $args['per_page'] : 20, isset( $args['order'] ) ? (string) $args['order'] : 'recent', array_intersect_key( $args, array_flip( LogFilter::FIELDS ) ) );

		if ( NotFoundManagement::OK !== $page['status'] ) {
			return self::refusal( $page['status'], false, $page['issues'] );
		}

		return Outcome::read(
			array(
				'items' => $page['items'],
				'total' => $page['total'],
				'pages' => $page['pages'],
				'query' => $page['query'],
			)
		);
	}

	/**
	 * What the 404 log holds, counted.
	 *
	 * @param NotFoundManagement $log The management of the log.
	 */
	private function log_summary( NotFoundManagement $log ): Outcome {
		$read = $log->summary();

		if ( NotFoundManagement::OK !== $read['status'] ) {
			return self::refusal( $read['status'], false );
		}

		return Outcome::read(
			array(
				'counts'    => $read['counts'],
				'retention' => $read['retention'],
			)
		);
	}

	/**
	 * Makes an address of the log one that is no longer recorded, and removes its row.
	 *
	 * @param NotFoundManagement $log The management of the log.
	 * @param int                $id  The ID of the log row.
	 * @param bool               $dry Whether the call is a dry run.
	 */
	private function log_ignore( NotFoundManagement $log, int $id, bool $dry ): Outcome {
		$made = $log->ignore( $id, $dry );

		if ( NotFoundManagement::OK !== $made['status'] ) {
			return self::refusal( $made['status'], ! $dry, $made['issues'] );
		}

		if ( $dry ) {
			return Outcome::preview(
				array(
					'dry_run' => true,
					'path'    => $made['path'],
					'already' => $made['already'],
				)
			);
		}

		return Outcome::done(
			array(
				'path'    => $made['path'],
				'already' => $made['already'],
				'removed' => $made['removed'],
			)
		);
	}

	/**
	 * Clears the whole log.
	 *
	 * @param NotFoundManagement $log The management of the log.
	 */
	private function log_clear( NotFoundManagement $log ): Outcome {
		$cleared = $log->clear();

		return NotFoundManagement::OK === $cleared['status'] ? Outcome::done( array( 'deleted' => $cleared['deleted'] ), $cleared['deleted'] ) : self::refusal( $cleared['status'], true );
	}

	/**
	 * Turns a logged path into a rule.
	 *
	 * @param NotFoundManagement   $log  The management of the log.
	 * @param array<string, mixed> $args The validated input.
	 * @param bool                 $dry  Whether the call is a dry run.
	 */
	private function log_convert( NotFoundManagement $log, array $args, bool $dry ): Outcome {
		$input = array();

		foreach ( NotFoundManagement::CONVERT_FIELDS as $field ) {
			if ( array_key_exists( $field, $args ) ) {
				$input[ $field ] = $args[ $field ];
			}
		}

		if ( ! $dry ) {
			$made = $log->convert( (int) $args['id'], $input );

			return NotFoundManagement::OK === $made['status'] ? Outcome::done(
				array(
					'rule_id' => $made['rule_id'],
					'removed' => $made['removed'],
				)
			) : self::refusal( $made['status'], true, $made['issues'] );
		}

		$entry = $log->entry( (int) $args['id'] );

		if ( NotFoundManagement::OK !== $entry['status'] || null === $entry['entry'] ) {
			return self::refusal( $entry['status'], false );
		}

		$target = (string) ( $input['target'] ?? '' );

		if ( '' !== $target && '/' === $target[0] && Rule::normalize_source( substr( $target, 0, strcspn( $target, '?#' ) ) ) === $entry['entry']['path'] ) {
			return Outcome::refused( Outcome::INVALID, array( new Issue( 'target', 'self_redirect', 'The target is the logged address itself.' ) ) );
		}

		return self::previewed(
			array(
				'source'      => $entry['entry']['path'],
				'target'      => $target,
				'status'      => $input['status'] ?? null,
				'match_type'  => MatchRule::EXACT,
				'query_mode'  => $input['query_mode'] ?? MatchRule::QUERY_IGNORE,
				'ignore_case' => false,
				'enabled'     => true,
			)
		);
	}

	/**
	 * Reads the settings of the 404 monitor.
	 *
	 * @param NotFoundManagement $log The management of the log.
	 */
	private function monitor_get( NotFoundManagement $log ): Outcome {
		$read = $log->settings();

		if ( NotFoundManagement::OK !== $read['status'] ) {
			return self::refusal( $read['status'], false );
		}

		return Outcome::read(
			array(
				'settings'  => $read['settings']->to_array(),
				'writable'  => null === $read['blocked'],
				'scheduled' => $read['scheduled'],
			)
		);
	}

	/**
	 * Changes the settings of the 404 monitor.
	 *
	 * @param NotFoundManagement   $log      The management of the log.
	 * @param array<string, mixed> $settings The fields to change.
	 * @param bool                 $dry      Whether the call is a dry run.
	 */
	private function monitor_update( NotFoundManagement $log, array $settings, bool $dry ): Outcome {
		$read = $log->settings();

		if ( NotFoundManagement::OK !== $read['status'] ) {
			return self::refusal( $read['status'], false );
		}

		if ( $dry ) {
			$parsed = MonitorSettings::parse( $settings, $read['settings'] );

			if ( array() !== $parsed['issues'] ) {
				return Outcome::refused( Outcome::INVALID, $parsed['issues'] );
			}

			return Outcome::preview(
				array(
					'dry_run' => true,
					'current' => $read['settings']->to_array(),
					'result'  => $parsed['settings']->to_array(),
				)
			);
		}

		$saved = $log->save_settings( $settings );

		return match ( $saved['status'] ) {
			SettingsStore::SAVED => Outcome::done( array( 'settings' => $saved['settings']->to_array() ) ),
			SettingsStore::INVALID => Outcome::refused( Outcome::INVALID, $saved['issues'] ),
			SettingsStore::BLOCKED => Outcome::refused( Outcome::BLOCKED, array(), true ),
			NotFoundManagement::FORBIDDEN => Outcome::refused( Outcome::FORBIDDEN ),
			default => Outcome::refused( Outcome::FAILED, array(), true ),
		};
	}

	/**
	 * Validates a rule input with the rule parser and previews the rule that would be stored.
	 *
	 * @param array<array-key, mixed> $input The rule fields.
	 */
	private static function previewed( array $input ): Outcome {
		$parsed = RulesManagement::parse( $input );

		if ( null === $parsed['rule'] || null === $parsed['schedule'] || array() !== $parsed['issues'] ) {
			return Outcome::refused( Outcome::INVALID, $parsed['issues'] );
		}

		return Outcome::preview(
			array(
				'dry_run' => true,
				'valid'   => true,
				'rule'    => self::proposed( $parsed['rule'], $parsed['schedule'] ),
			)
		);
	}

	/**
	 * The definition of a parsed rule, in the words of the view.
	 *
	 * @param MatchRule $rule     The rule.
	 * @param Schedule  $schedule The schedule.
	 * @return array<string, mixed>
	 */
	private static function proposed( MatchRule $rule, Schedule $schedule ): array {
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
	 * The definition fields of a rule view (no counters, no times of change).
	 *
	 * @param array<string, mixed> $view A rule view.
	 * @return array<string, mixed>
	 */
	private static function definition( array $view ): array {
		return array_intersect_key( $view, array_flip( array( 'id', 'match_type', 'source', 'query', 'query_mode', 'ignore_case', 'target', 'status', 'enabled', 'starts_at', 'ends_at' ) ) );
	}

	/**
	 * The fingerprint of the definition of a rule: a hit does not change it.
	 *
	 * @param array<string, mixed> $view A rule view.
	 */
	private static function print_of( array $view ): string {
		return Fingerprint::of( self::definition( $view ) );
	}

	/**
	 * The outcome of one write answered with a status word.
	 *
	 * @param array<string, mixed> $answer What the service answered (status and, for a rule, issues).
	 * @param array<string, mixed> $data   What the caller may read about it.
	 */
	private static function written( array $answer, array $data ): Outcome {
		$issues = is_array( $answer['issues'] ?? null ) ? array_values( array_filter( $answer['issues'], static fn ( mixed $issue ): bool => $issue instanceof Issue ) ) : array();

		return 'ok' === $answer['status'] ? Outcome::done( $data ) : self::refusal( (string) $answer['status'], true, $issues );
	}

	/**
	 * The outcome of a bulk operation: done when anything worked, with the IDs that did not.
	 *
	 * @param array<string, mixed> $answer What the service answered (status, done, failed).
	 */
	private static function counted( array $answer ): Outcome {
		$done   = (int) $answer['done'];
		$failed = array_map( 'intval', (array) $answer['failed'] );

		if ( 0 === $done && ( array() !== $failed || 'ok' !== $answer['status'] ) ) {
			return self::refusal( (string) $answer['status'], 'invalid_input' !== $answer['status'] && 'forbidden' !== $answer['status'] );
		}

		return Outcome::done(
			array(
				'done'    => $done,
				'failed'  => $failed,
				'partial' => array() !== $failed,
			),
			$done
		);
	}

	/**
	 * The refusal for a status word of the services.
	 *
	 * @param string  $status    The word.
	 * @param bool    $attempted Whether a write was handed to a service.
	 * @param Issue[] $issues    The issues of a refused input.
	 */
	private static function refusal( string $status, bool $attempted, array $issues = array() ): Outcome {
		return match ( $status ) {
			RulesManagement::FORBIDDEN => Outcome::refused( Outcome::FORBIDDEN ),
			RulesManagement::INVALID_INPUT => Outcome::refused( Outcome::INVALID, $issues ),
			Repository::NOT_FOUND => Outcome::refused( Outcome::NOT_FOUND ),
			Repository::DUPLICATE => Outcome::refused( Outcome::INVALID, array(), $attempted, 'duplicate' ),
			Repository::CORRUPT => Outcome::refused( Outcome::BLOCKED, array(), $attempted, 'corrupt' ),
			Repository::SCHEMA => Outcome::refused( Outcome::UNAVAILABLE, array(), false, 'schema' ),
			RulesManagement::UNAVAILABLE => Outcome::refused( Outcome::UNAVAILABLE ),
			RulesManagement::NO_HOME => Outcome::refused( Outcome::UNAVAILABLE, array(), false, 'no_home' ),
			SettingsStore::BLOCKED => Outcome::refused( Outcome::BLOCKED, array(), $attempted ),
			default => Outcome::refused( Outcome::FAILED, array(), $attempted, $status ),
		};
	}
}
