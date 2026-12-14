<?php
/**
 * Who may do what on the analysis, links and audit screens.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis;

use Closure;
use Throwable;

/**
 * The questions the screens and services ask, each answered by an injected closure so the permission model can be wired in
 * without these classes knowing it. Without a closure every answer is the plain WordPress default, so the sources work on their own.
 *
 *  - content: may the user do content work on posts they can edit (analyse or scan a post, set keyphrases, ignore a finding of a
 *    post)? Default: manage_options.
 *  - reports: may the user look at results (lists, details)? Default: the answer of content.
 *  - edit_post: an extra condition on one post, after the object's own right. The right to edit that post (edit_post) is always
 *    asked first and can never be replaced by the closure, only narrowed by it.
 *  - site: may the user do work that changes the whole site's state (start, cancel, retry or run a queue job, clear the queue,
 *    ignore a finding for the whole site)? It is not the content right: a user who may edit their own posts must not be able to
 *    change what is cached or ignored for everybody else's. Default: manage_options.
 *  - work_proven: the same question as can_work_on(), for an explicit user, decided on facts that were read from the database in that
 *    very call and with an answer of its own for "could not be proven" (work_on_proven()). It is only for the final check right before a
 *    write. There is NO default: without this closure the answer is "unavailable", never a fall back to the ordinary, cache-bound answer.
 */
final class Gates {

	/**
	 * Creates the gates.
	 *
	 * @param Closure|null $content     Receives nothing, returns whether the current user may do content work.
	 * @param Closure|null $reports     Receives nothing, returns whether the current user may view the reports.
	 * @param Closure|null $edit_post   Receives the user id and the post id, returns whether that user may also change the post's SEO data.
	 * @param Closure|null $site        Receives nothing, returns whether the current user may do site-wide work.
	 * @param Closure|null $work_proven Receives the user id and the post id, returns array{allowed: bool, reason: string} with the reason "" (allowed), "forbidden" or "unavailable" (the facts of the person could not be proven), decided on facts read from the database in that call. Null: work_on_proven() answers "unavailable".
	 */
	public function __construct(
		private readonly ?Closure $content = null,
		private readonly ?Closure $reports = null,
		private readonly ?Closure $edit_post = null,
		private readonly ?Closure $site = null,
		private readonly ?Closure $work_proven = null,
	) {
	}

	/**
	 * Whether the current user may do content work (on posts they may edit, see can_work_on()).
	 */
	public function can_content(): bool {
		return null === $this->content ? current_user_can( 'manage_options' ) : true === ( $this->content )();
	}

	/**
	 * Whether the current user may view the reports.
	 */
	public function can_reports(): bool {
		return null === $this->reports ? $this->can_content() : true === ( $this->reports )();
	}

	/**
	 * Whether the current user may do work that changes the state of the whole site.
	 */
	public function can_site_work(): bool {
		return null === $this->site ? current_user_can( 'manage_options' ) : true === ( $this->site )();
	}

	/**
	 * Whether a user (not the current one) still holds the right to do work that changes the state of the whole site, for a job that user started: the queue asks it at the
	 * start of every batch (ANA-07), so a person who lost the right between two batches cannot have the job go on in their name.
	 *
	 * The closure of can_site_work() answers for the CURRENT user only, so this asks the right that the site-work permission stands for in the product: it is the security permission,
	 * which only administrators hold and which the role policy never delegates, so it is the WordPress right "manage_options" of that user (the default of can_site_work() too). The
	 * user must exist; a user ID of 0 or below is nobody.
	 *
	 * @param int $user_id User id.
	 */
	public function can_site_work_as( int $user_id ): bool {
		return $user_id > 0 && user_can( $user_id, 'manage_options' );
	}

	/**
	 * Whether a user may change the SEO data of a post: the right to edit that very post comes first, the closure can only narrow it.
	 *
	 * @param int $user_id User id.
	 * @param int $post_id Post id.
	 */
	public function can_edit_post( int $user_id, int $post_id ): bool {
		if ( $user_id < 1 || $post_id < 1 || ! user_can( $user_id, 'edit_post', $post_id ) ) {
			return false;
		}

		return null === $this->edit_post || true === ( $this->edit_post )( $user_id, $post_id );
	}

	/**
	 * Whether the current user may do content work on one post: the content right and the right to edit that post.
	 *
	 * @param int $post_id Post id.
	 */
	public function can_work_on( int $post_id ): bool {
		return $this->can_content() && $this->can_edit_post( get_current_user_id(), $post_id );
	}

	/**
	 * Whether a user may do content work on one post, decided on facts that were read from the database in this call, for the final check right before a write: the content right and the
	 * right to edit that very post, as can_work_on() asks them, but for an explicit user and with the role policy and the facts of the person proven (see Gate::decide_proven()).
	 *
	 * The answer is "allowed" (reason ""), "forbidden" (a right is not held: the user does not exist or does not hold it) or "unavailable" (it could not be proven: the database did not answer
	 * provably, or what WordPress holds is not what the database holds). "unavailable" is neither a yes nor a no; the caller refuses the write in a way that can be asked again. Without the
	 * closure this class was built with, and for an answer that is not one of the three, the answer is "unavailable": there is no fall back to can_work_on(), whose answer may come from a cache
	 * that is behind. A closure that throws is "unavailable" too (its message is never read).
	 *
	 * @param int $user_id User id.
	 * @param int $post_id Post id.
	 * @return array{allowed: bool, reason: string}
	 */
	public function work_on_proven( int $user_id, int $post_id ): array {
		$unavailable = array(
			'allowed' => false,
			'reason'  => 'unavailable',
		);

		if ( null === $this->work_proven ) {
			return $unavailable;
		}

		if ( $user_id < 1 || $post_id < 1 ) {
			return array(
				'allowed' => false,
				'reason'  => 'forbidden',
			);
		}

		try {
			$answer = ( $this->work_proven )( $user_id, $post_id );
		} catch ( Throwable ) {
			return $unavailable;
		}

		if ( ! is_array( $answer ) || ! isset( $answer['allowed'], $answer['reason'] ) || ! is_bool( $answer['allowed'] ) || ! is_string( $answer['reason'] ) ) {
			return $unavailable;
		}

		if ( $answer['allowed'] ) {
			return '' === $answer['reason'] ? array(
				'allowed' => true,
				'reason'  => '',
			) : $unavailable;
		}

		return 'forbidden' === $answer['reason'] ? array(
			'allowed' => false,
			'reason'  => 'forbidden',
		) : $unavailable;
	}
}
