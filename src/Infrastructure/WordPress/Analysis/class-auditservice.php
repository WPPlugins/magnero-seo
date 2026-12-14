<?php
/**
 * The site audit as a service.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis;

use MagneroSEO\Domain\Analysis\Audit\AuditCatalog;
use MagneroSEO\Domain\Analysis\Audit\AuditState;
use MagneroSEO\Domain\Analysis\Audit\AuditSummary;
use MagneroSEO\Domain\Analysis\Audit\IgnoreList;
use MagneroSEO\Domain\Analysis\Audit\PostAudit;
use MagneroSEO\Domain\Analysis\Audit\PostIssues;
use MagneroSEO\Domain\Analysis\Audit\SiteAudit;
use MagneroSEO\Domain\Analysis\Document;
use MagneroSEO\Infrastructure\Queue\Clock;
use Throwable;
use WP_Post;

/**
 * The site audit (ANA-06): every check is a STORED-SOURCE check, decided from stored posts, settings, the stored content analysis
 * and link scan, and the state of WordPress. Nothing here requests the live site; the checks that would need that are listed by
 * AuditCatalog::HTTP_CHECKS and are not run.
 *
 * Site-level findings are computed on demand (a handful of option reads). Post-level findings are computed by the audit job, a
 * bounded batch at a time, stored per post as rule ids, and counted per rule in one small state document with a short history.
 * Ignoring a finding (a whole rule, or one rule on one post) is a small bounded document; counts of the last run are as of that run.
 */
final class AuditService {

	public const IGNORE_SAVED   = 'saved';
	public const IGNORE_INVALID = 'invalid';
	public const IGNORE_FULL    = 'full';
	public const IGNORE_BLOCKED = 'blocked';
	public const IGNORE_FAILED  = 'failed';

	public const OPERATIONS = array( 'ignore_rule', 'unignore_rule', 'ignore_post', 'unignore_post' );

	/**
	 * Creates the service.
	 *
	 * @param PostFactsReader $posts          Stored facts of a post.
	 * @param SiteFactsReader $site           Stored facts of the site.
	 * @param AuditStore      $store          Stored findings of posts.
	 * @param OptionDocuments $options        Option documents.
	 * @param string          $state_option   Option name of the audit state (from StorageNames).
	 * @param string          $ignored_option Option name of the ignore list (from StorageNames).
	 * @param Clock           $clock          The clock.
	 */
	public function __construct(
		private readonly PostFactsReader $posts,
		private readonly SiteFactsReader $site,
		private readonly AuditStore $store,
		private readonly OptionDocuments $options,
		private readonly string $state_option,
		private readonly string $ignored_option,
		private readonly Clock $clock,
	) {
	}

	/**
	 * The site-level findings as they are now, most important first.
	 *
	 * @return string[]
	 */
	public function site_findings(): array {
		return SiteAudit::evaluate( $this->site->read() );
	}

	/**
	 * The stored audit state, null when it is damaged or of a newer version.
	 */
	public function state(): ?AuditState {
		return AuditState::from_document( $this->options->read( $this->state_option ) );
	}

	/**
	 * What the stored audit state is (a Document constant).
	 */
	public function state_kind(): string {
		return AuditState::inspect( $this->options->read( $this->state_option ) );
	}

	/**
	 * The ignore list, null when it is damaged or of a newer version.
	 */
	public function ignore_list(): ?IgnoreList {
		return IgnoreList::from_document( $this->options->read( $this->ignored_option ) );
	}

	/**
	 * What the stored ignore list is (a Document constant).
	 */
	public function ignore_kind(): string {
		return IgnoreList::inspect( $this->options->read( $this->ignored_option ) );
	}

	/**
	 * The stored findings of one post.
	 *
	 * @param int $post_id Post id.
	 */
	public function post_issues( int $post_id ): ?PostIssues {
		return $this->store->get( $post_id );
	}

	/**
	 * Makes the run of a job the run in progress, once.
	 *
	 * @param string $job_id Job id.
	 * @return string 'running' (this run is in progress), 'finished' (it already ended: do not start it again) or 'failed'.
	 */
	public function ensure_run( string $job_id ): string {
		$now      = $this->clock->now();
		$finished = false;

		$status = $this->options->update(
			$this->state_option,
			static function ( ?string $raw ) use ( $job_id, $now, &$finished ): string|false|null {
				$state = AuditState::from_document( $raw );

				if ( null === $state ) {
					return false;
				}

				if ( $state->is_finished( $job_id ) ) {
					$finished = true;

					return null;
				}

				return $state->is_run( $job_id ) ? null : $state->begin_run( $job_id, $now )->to_document();
			}
		);

		if ( $finished ) {
			return 'finished';
		}

		return OptionDocuments::APPLIED === $status || OptionDocuments::UNCHANGED === $status ? 'running' : 'failed';
	}

	/**
	 * Audits one post: works out its findings, stores them, and returns what to count.
	 *
	 * @param WP_Post    $post   The post.
	 * @param IgnoreList $ignore The ignore list.
	 * @return array{status: string, summary: AuditSummary} 'audited', 'blocked' or 'failed'; a summary of this one post (empty unless audited).
	 */
	public function audit_post( WP_Post $post, IgnoreList $ignore ): array {
		try {
			$facts = $this->posts->read( $post );
		} catch ( Throwable ) {
			return array(
				'status'  => 'failed',
				'summary' => AuditSummary::blank(),
			);
		}

		$id    = (int) $post->ID;
		$rules = PostAudit::evaluate( $facts );
		$kept  = array_values( array_filter( $rules, static fn ( string $rule ): bool => ! $ignore->is_ignored( $rule, $id ) ) );
		$saved = $this->store->save( $id, array() === $kept ? null : new PostIssues( $this->clock->now(), $kept ) );

		if ( AuditStore::BLOCKED === $saved || AuditStore::FAILED === $saved ) {
			return array(
				'status'  => AuditStore::BLOCKED === $saved ? 'blocked' : 'failed',
				'summary' => AuditSummary::blank(),
			);
		}

		return array(
			'status'  => 'audited',
			'summary' => AuditSummary::blank()->with_post( $id, $kept, PostAudit::unavailable( $facts ), count( $rules ) - count( $kept ) ),
		);
	}

	/**
	 * Adds a batch to the run of a job (once: a replay of the same batch changes nothing).
	 *
	 * @param string       $job_id Job id.
	 * @param int          $from   Cursor the batch started from.
	 * @param int          $to     Cursor the batch reached.
	 * @param AuditSummary $delta  The counts of the batch.
	 */
	public function merge_batch( string $job_id, int $from, int $to, AuditSummary $delta ): bool {
		$status = $this->options->update(
			$this->state_option,
			static function ( ?string $raw ) use ( $job_id, $from, $to, $delta ): string|false|null {
				$state = AuditState::from_document( $raw );

				if ( null === $state ) {
					return false;
				}

				$next = $state->merge_batch( $job_id, $from, $to, $delta );

				return $next === $state ? null : $next->to_document();
			}
		);

		return OptionDocuments::APPLIED === $status || OptionDocuments::UNCHANGED === $status;
	}

	/**
	 * Finishes the run of a job: it becomes the last run, with the site-level findings of this moment.
	 *
	 * @param string $job_id Job id.
	 */
	public function finish_run( string $job_id ): bool {
		$now  = $this->clock->now();
		$site = $this->site_findings();

		$status = $this->options->update(
			$this->state_option,
			static function ( ?string $raw ) use ( $job_id, $now, $site ): string|false|null {
				$state = AuditState::from_document( $raw );

				if ( null === $state ) {
					return false;
				}

				$next = $state->finish( $job_id, $now, $site );

				return $next === $state ? null : $next->to_document();
			}
		);

		return OptionDocuments::APPLIED === $status || OptionDocuments::UNCHANGED === $status;
	}

	/**
	 * Changes the ignore list. Internal: no permission check (post or site right); a request goes through Actions.
	 *
	 * @param string $operation One of OPERATIONS.
	 * @param string $rule      Audit rule id.
	 * @param int    $post_id   Post id for ignore_post and unignore_post, 0 otherwise.
	 * @return string One of the IGNORE_ constants.
	 */
	public function ignore( string $operation, string $rule, int $post_id ): string {
		if ( ! in_array( $operation, self::OPERATIONS, true ) || ! AuditCatalog::has( $rule ) ) {
			return self::IGNORE_INVALID;
		}

		$outcome = self::IGNORE_SAVED;

		$status = $this->options->update(
			$this->ignored_option,
			static function ( ?string $raw ) use ( $operation, $rule, $post_id, &$outcome ): string|false|null {
				$list = IgnoreList::from_document( $raw );

				if ( null === $list ) {
					$outcome = Document::NEWER === IgnoreList::inspect( $raw ) ? self::IGNORE_BLOCKED : self::IGNORE_FAILED;

					return false;
				}

				$next = match ( $operation ) {
					'ignore_rule' => $list->with_rule( $rule ),
					'unignore_rule' => $list->without_rule( $rule ),
					'ignore_post' => $list->with_object( $rule, $post_id ),
					default => $list->without_object( $rule, $post_id ),
				};

				if ( null === $next ) {
					$outcome = 'ignore_post' === $operation && $post_id > 0 && count( $list->objects ) >= IgnoreList::MAX_OBJECTS ? self::IGNORE_FULL : self::IGNORE_INVALID;

					return false;
				}

				return $next === $list ? null : $next->to_document();
			}
		);

		if ( OptionDocuments::APPLIED === $status || OptionDocuments::UNCHANGED === $status ) {
			return self::IGNORE_SAVED;
		}

		return OptionDocuments::REFUSED === $status ? $outcome : self::IGNORE_FAILED;
	}
}
