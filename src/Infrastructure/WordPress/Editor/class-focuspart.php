<?php
/**
 * The focus keyphrases and the stored analysis of a post, as the sidebar of the block editor reads and writes them.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Editor;

use Closure;
use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Domain\Analysis\AnalysisResult;
use MagneroSEO\Domain\Analysis\Finding;
use MagneroSEO\Domain\Analysis\Focus;
use MagneroSEO\Domain\Analysis\FocusState;
use MagneroSEO\Domain\Analysis\Fold;
use MagneroSEO\Domain\Analysis\Keyphrase;
use MagneroSEO\Domain\Analysis\RuleCatalog;
use MagneroSEO\Domain\Editor\Limits;
use MagneroSEO\Domain\Editor\Outcome;
use MagneroSEO\Domain\Editor\Token;
use MagneroSEO\Domain\Issue;
use MagneroSEO\Infrastructure\WordPress\Access;
use MagneroSEO\Infrastructure\WordPress\Analysis\AnalysisFactory;
use MagneroSEO\Infrastructure\WordPress\Analysis\AnalysisOutcome;
use MagneroSEO\Infrastructure\WordPress\Analysis\FocusBasis;
use MagneroSEO\Infrastructure\WordPress\Analysis\FocusExpectation;
use MagneroSEO\Infrastructure\WordPress\Analysis\FocusOutcome;
use MagneroSEO\Infrastructure\WordPress\Analysis\Messages;
use WP_Error;
use WP_Post;

/**
 * A thin door to the analysis of a post: it reads what is stored and writes only through the one door the product has for it, and it analyses nothing.
 *
 *  - Rights: the WordPress right on the post first, then the content permission of the role policy (Access::edit_post_with()), asked for a read, for the judgement of a request and again
 *    right before a write (the service then proves them once more on facts read from the database, right before the statement). A person without them gets FORBIDDEN and nothing is read.
 *  - read(): the stored focus keyphrases and the stored result of the analysis, exactly as stored. No score is invented and none is computed in the browser: a post that was never analysed
 *    (or is not eligible: only published, password free posts of a supported type are analysed) has no result and says why, and a result without a score says "no score" (never 0 or 100). The
 *    sentences are made here from the stored codes and numbers by the product's own Messages, in the language of the site, so a stored result holds no prose. A result made by older rules, under
 *    another policy, or from a page whose dependencies changed since, is marked, never silently shown as current.
 *  - The keyphrases are read from the row itself (a fresh, exact read, never the meta cache) and the part says which of five things it found in "document": absent (nothing stored, the empty
 *    focus), current, corrupt (not a focus document, more than one row, an unreadable value), future (a document of a later version) or unavailable (the database did not answer provably). Only the
 *    first two carry the values and a token (an HMAC of the row's number and exact bytes, keyed by a secret of the site and made for the focus part alone, so a token of the SEO document is never a
 *    focus token); a corrupt or a future document is BLOCKED and an unavailable read is UNAVAILABLE, with no values and no token, so none of them ever looks like "no keyphrases".
 *  - write(): Actions::save_focus() for the current person, with what the edits were made on (the token and/or the keyphrases the sidebar read) as a FocusExpectation. The write is the atomic
 *    conditional one of FocusStore::save_from(): decided on one fresh exact read of the row and pinned to its number and exact bytes, so a document that was changed, removed, recreated or doubled
 *    since the sidebar read it is a CONFLICT (nothing is written, the answer carries what is stored now through the fresh read of the service) and a corrupt or a future one is BLOCKED. A save of
 *    what is already stored is UNCHANGED. A change that was written stores the keyphrases and the cornerstone mark and ASKS for a background analysis (queued, deferred or skipped, and why); it
 *    never runs one in the request, and no cron event is made for nobody.
 *  - reuse(): the other pages that use the focus keyphrase, as the current person may see them (a bounded look-up that says when it is not complete). It is a separate, explicit read: it is
 *    never part of the ordinary load.
 */
final class FocusPart {

	/**
	 * Creates the part.
	 *
	 * @param AnalysisFactory $analysis The factory of the analysis services (the reads and the one door).
	 * @param Access          $access   The object rights.
	 * @param Closure|null    $key      Receives nothing, answers the secret the tokens are keyed with; null for the secret of the SEO document's tokens (the nonce salt of the site).
	 *
	 * @phpstan-param (Closure(): string)|null $key
	 */
	public function __construct(
		private readonly AnalysisFactory $analysis,
		private readonly Access $access,
		private readonly ?Closure $key = null,
	) {
	}

	/**
	 * What the sidebar shows of the keyphrases and the analysis of a post.
	 *
	 * @param WP_Post $post The post.
	 * @return array{focus: array<string, mixed>, analysis: array<string, mixed>}
	 */
	public function read( WP_Post $post ): array {
		$denied = $this->denied( (int) $post->ID );

		if ( null !== $denied ) {
			return array(
				'focus'    => array( 'state' => $denied ),
				'analysis' => array( 'state' => $denied ),
			);
		}

		$service = $this->analysis->analysis();
		$reason  = $service->ineligible( $post );
		$result  = $service->result( (int) $post->ID );

		return array(
			'focus'    => $this->keyphrases( (int) $post->ID, $service->focus_basis( $post ) ),
			'analysis' => array(
				'state'      => 'ok',
				'eligible'   => null === $reason,
				'ineligible' => null === $reason ? '' : $reason,
				'reason'     => null === $reason ? '' : Messages::code( $reason ),
				'result'     => null === $result ? null : $this->result( $result ),
			),
		);
	}

	/**
	 * The other pages that use the focus keyphrase of the post, as the current person may see them.
	 *
	 * @param int $post_id The post.
	 * @return array<string, mixed>
	 */
	public function reuse( int $post_id ): array {
		$denied = $this->denied( $post_id );

		if ( null !== $denied ) {
			return array( 'state' => $denied );
		}

		$answer = $this->analysis->actions()->keyword_reuse( $post_id );

		if ( 'ok' !== $answer['status'] || null === $answer['reuse'] ) {
			return array( 'state' => 'none' );
		}

		return array(
			'state'    => 'ok',
			'matches'  => $answer['reuse']['matches'],
			'complete' => $answer['reuse']['complete'],
			'capped'   => $answer['reuse']['capped'],
			'limited'  => $answer['reuse']['limited'],
		);
	}

	/**
	 * Judges the keyphrases of a request as the service would, without storing anything.
	 *
	 * @param WP_Post              $post  The post.
	 * @param array<string, mixed> $focus The focus part of the request.
	 * @return array{outcome: string, issues: list<Issue>} The outcome is empty when the request may go on.
	 *
	 * @phpstan-param array{token: string|null, base: array{primary: string|null, extra: list<string>, cornerstone: bool}|null, primary: string|null, extra: list<string>, cornerstone: bool} $focus
	 */
	public function check( WP_Post $post, array $focus ): array {
		$denied = $this->denied( (int) $post->ID );

		if ( null !== $denied ) {
			return array(
				'outcome' => $denied,
				'issues'  => array(),
			);
		}

		$parsed = Focus::from_input( $focus['primary'], $focus['extra'], $focus['cornerstone'], Fold::is_turkish( $this->analysis->content_locale()->of( $post ) ) );

		if ( null !== $parsed['focus'] ) {
			return array(
				'outcome' => '',
				'issues'  => array(),
			);
		}

		return array(
			'outcome' => Outcome::INVALID,
			'issues'  => self::issues( $parsed['errors'] ),
		);
	}

	/**
	 * Stores the keyphrases and the cornerstone mark ONLY while the stored document is the one the edits were made on, and asks for a background analysis of a change that was written.
	 *
	 * The rights are asked first (the WordPress right on the post, then the content permission); everything else is decided by the one door, on a fresh exact read of the row that the commit is
	 * then pinned to: the token (and/or the base) the request carries must hold on that read, or the outcome is CONFLICT and nothing is written. The answer's note says what is known (a fixed word,
	 * see Limits::FOCUS_NOTES), and the fresh read that EditorService adds after the write shows what is stored now, with its new token.
	 *
	 * @param WP_Post              $post  The post.
	 * @param array<string, mixed> $focus The focus part of the request.
	 * @return array{outcome: string, issues: list<array{path: string, code: string, message: string}>, note: string, analysis: array{status: string, reason: string, text: string}}
	 *
	 * @phpstan-param array{token: string|null, base: array{primary: string|null, extra: list<string>, cornerstone: bool}|null, primary: string|null, extra: list<string>, cornerstone: bool} $focus
	 */
	public function write( WP_Post $post, array $focus ): array {
		$none   = array(
			'status' => '',
			'reason' => '',
			'text'   => '',
		);
		$id     = (int) $post->ID;
		$denied = $this->denied( $id );

		if ( null !== $denied ) {
			return self::answer( $denied, array(), $none );
		}

		// What the edits were made on: the token proves the exact stored row (it is checked against the fresh read the commit is pinned to, never against an earlier one), the base the keyphrases that
		// were read. Neither is trusted here: the store asks them of the row it is about to change.
		$given   = $focus['token'];
		$accepts = null === $given ? null : fn ( FocusBasis $basis ): bool => Token::matches( $this->token( $id, $basis ), $given );
		$outcome = $this->analysis->actions()->save_focus( $id, $focus['primary'], $focus['extra'], $focus['cornerstone'], new FocusExpectation( $accepts, $focus['base'] ) );
		$issues  = array();

		foreach ( self::issues( $outcome->errors ) as $issue ) {
			$issues[] = $issue->to_array();
		}

		return self::answer(
			match ( $outcome->status ) {
				FocusOutcome::SAVED, FocusOutcome::CLEARED => Outcome::SAVED,
				FocusOutcome::UNCHANGED => Outcome::UNCHANGED,
				FocusOutcome::CONFLICT => Outcome::CONFLICT,
				FocusOutcome::INVALID => Outcome::INVALID,
				FocusOutcome::FORBIDDEN => Outcome::FORBIDDEN,
				FocusOutcome::NOT_FOUND => Outcome::NOT_FOUND,
				FocusOutcome::BLOCKED => Outcome::BLOCKED,
				FocusOutcome::UNAVAILABLE => Outcome::UNAVAILABLE,
				default => Outcome::FAILED,
			},
			$issues,
			$outcome->is_changed() ? self::asked( $outcome->result ) : $none,
			$outcome->note
		);
	}

	/**
	 * The outcome word of a refusal of the rights, or null when the current person has them: the WordPress right on the post, then the content permission.
	 *
	 * @param int $post_id The post.
	 */
	private function denied( int $post_id ): ?string {
		$allowed = $this->access->edit_post_with( $post_id, Permission::CONTENT );

		if ( ! $allowed instanceof WP_Error ) {
			return null;
		}

		return 'magneroseo_not_found' === $allowed->get_error_code() ? Outcome::NOT_FOUND : Outcome::FORBIDDEN;
	}

	/**
	 * The keyphrases part of a read, from the fresh exact read of the row: the values and the token for an absent or a current document, and for every other state only what it is (and why).
	 * A corrupt or a future document is BLOCKED and an unavailable read is UNAVAILABLE, with no values and no token, so the sidebar can neither show them as "no keyphrases" nor save over them.
	 *
	 * @param int        $post_id The post.
	 * @param FocusBasis $basis   What the row is, read now.
	 * @return array<string, mixed>
	 */
	private function keyphrases( int $post_id, FocusBasis $basis ): array {
		if ( FocusState::UNAVAILABLE === $basis->state ) {
			return array(
				'state'    => Outcome::UNAVAILABLE,
				'document' => FocusState::UNAVAILABLE,
			);
		}

		if ( ! $basis->writable() ) {
			return array(
				'state'    => Outcome::BLOCKED,
				'document' => $basis->state,
				'reason'   => $basis->reason,
			);
		}

		$values = $basis->values();

		return array(
			'state'       => 'ok',
			'document'    => $basis->state,
			'token'       => $this->token( $post_id, $basis ),
			'primary'     => $values['primary'],
			'extra'       => $values['extra'],
			'cornerstone' => $values['cornerstone'],
			'limits'      => array(
				'words' => Keyphrase::MAX_WORDS,
				'chars' => Keyphrase::MAX_CHARS,
				'extra' => Focus::MAX_EXTRA,
			),
		);
	}

	/**
	 * The token of the exact stored row a read found: an HMAC of the post, whether there is a row, its number and its exact text, keyed by the secret of the site. The state word is made for the focus
	 * part alone ("focus:absent", "focus:row"), so a token of the SEO document of the same post can never stand in for it, whatever bytes they hold. It changes whenever anybody changes, removes or
	 * recreates the row, however small the change, and it never carries the stored text.
	 *
	 * @param int        $post_id The post.
	 * @param FocusBasis $basis   What the row is (an absent or a current document).
	 */
	private function token( int $post_id, FocusBasis $basis ): string {
		$secret = ( $this->key ?? static fn (): string => wp_salt( 'nonce' ) )();

		return Token::of( $post_id, $basis->has_row() ? 'focus:row' : 'focus:absent', $basis->meta_id, $basis->raw, is_string( $secret ) ? $secret : '' );
	}

	/**
	 * The stored result of an analysis as the sidebar shows it.
	 *
	 * @param AnalysisResult $result The stored result.
	 * @return array<string, mixed>
	 */
	private function result( AnalysisResult $result ): array {
		$service = $this->analysis->analysis();
		$policy  = $service->policy();
		$state   = 'current';

		if ( null === $policy ) {
			$state = 'unreadable';
		} elseif ( ! $result->is_stale() && ! $result->matches_policy( $policy ) ) {
			$state = '' === $result->policy_digest ? 'unrecorded' : 'other';
		}

		$groups = array();
		$sent   = 0;

		foreach ( RuleCatalog::groups() as $group ) {
			$findings = array();

			foreach ( $result->in_group( $group ) as $finding ) {
				if ( $sent >= Limits::FINDINGS_SENT ) {
					break;
				}

				++$sent;
				$findings[] = self::finding( $finding );
			}

			if ( array() !== $findings ) {
				$groups[] = array(
					'id'       => $group,
					'name'     => Messages::group( $group ),
					'findings' => $findings,
				);
			}
		}

		$render   = $result->render;
		$coverage = null === $render ? null : array(
			'level'  => $render->coverage,
			'text'   => Messages::coverage( $render->coverage ),
			'reason' => Messages::coverage_reason( $render->reason ),
		);

		return array(
			'score'                => $result->score,
			'label'                => $result->label,
			'label_text'           => Messages::result_label( $result->label ),
			'has_score'            => $result->has_score(),
			'counts'               => $result->counts(),
			'analyzed_at'          => $result->analyzed_at,
			'analyzed_text'        => sprintf(
				/* translators: %s: how long ago, for example "5 minutes" */
				__( '%s ago', 'magnero-seo' ),
				human_time_diff( $result->analyzed_at, time() )
			),
			'words'                => $result->words,
			'stale'                => $result->is_stale(),
			'policy'               => $state,
			'dependencies_changed' => $service->dependencies_changed( $result ),
			'disabled'             => array_values( array_map( static fn ( string $id ): string => Messages::rule( $id ), $result->disabled ) ),
			'coverage'             => $coverage,
			'groups'               => $groups,
		);
	}

	/**
	 * One finding as the sidebar shows it: the id of the rule (a fixed word the sidebar may match), the name of the rule and the sentence made from the stored evidence.
	 *
	 * @param Finding $finding The finding.
	 * @return array{id: string, rule: string, status: string, status_text: string, text: string}
	 */
	private static function finding( Finding $finding ): array {
		return array(
			'id'          => $finding->id,
			'rule'        => Messages::rule( $finding->id ),
			'status'      => $finding->status,
			'status_text' => Messages::status( $finding->status ),
			'text'        => Messages::finding( $finding ),
		);
	}

	/**
	 * What a save of keyphrases asked for next.
	 *
	 * @param AnalysisOutcome|null $result The outcome of the request for an analysis.
	 * @return array{status: string, reason: string, text: string}
	 */
	private static function asked( ?AnalysisOutcome $result ): array {
		if ( null === $result ) {
			return array(
				'status' => '',
				'reason' => '',
				'text'   => '',
			);
		}

		$text = Messages::analysis_request( $result->status );

		return array(
			'status' => $result->status,
			'reason' => $result->reason,
			'text'   => '' !== $text ? $text : Messages::code( $result->reason ),
		);
	}

	/**
	 * The refusals of the keyphrases as issues (the path is the part of the request they belong to).
	 *
	 * @param array<string, string> $errors The refusal code of each field.
	 * @return list<Issue>
	 */
	private static function issues( array $errors ): array {
		$issues = array();

		foreach ( $errors as $field => $code ) {
			$issues[] = new Issue( 'focus.' . $field, $code, __( 'The keyphrases were not accepted.', 'magnero-seo' ) );
		}

		return $issues;
	}

	/**
	 * The answer of a write.
	 *
	 * @param string                            $outcome  One of the Outcome constants.
	 * @param array<int, array<string, string>> $issues   The refusals of the input.
	 * @param array<string, string>             $analysis What was asked for next.
	 * @param string                            $note     A fixed word that says what is known (anything that is not one of Limits::FOCUS_NOTES is never sent).
	 * @return array{outcome: string, issues: list<array{path: string, code: string, message: string}>, note: string, analysis: array{status: string, reason: string, text: string}}
	 *
	 * @phpstan-param list<array{path: string, code: string, message: string}> $issues
	 * @phpstan-param array{status: string, reason: string, text: string} $analysis
	 */
	private static function answer( string $outcome, array $issues, array $analysis, string $note = '' ): array {
		return array(
			'outcome'  => $outcome,
			'issues'   => $issues,
			'note'     => in_array( $note, Limits::FOCUS_NOTES, true ) ? $note : '',
			'analysis' => $analysis,
		);
	}
}
