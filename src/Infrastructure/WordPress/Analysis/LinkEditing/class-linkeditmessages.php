<?php
/**
 * The words of the link editing screens: what each code, state and status means.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis\LinkEditing;

/**
 * Every text a person reads about link editing, keyed by the fixed word the service and the journal carry. Only these texts are ever printed for a code: an unknown word is
 * printed as a generic sentence, never as itself, so a crafted address of the screen can not make it print text.
 */
final class LinkEditMessages {

	/**
	 * What a reason code means (a post that was not planned, not written or not taken back, and the refusals of a request).
	 *
	 * @param string $code A Code word, or the word of a target check.
	 */
	public static function code( string $code ): string {
		return match ( $code ) {
			'' => '',
			'forbidden' => __( 'You may not change this post, or the content permission is missing.', 'magnero-seo' ),
			'not_found' => __( 'The post does not exist.', 'magnero-seo' ),
			'unsupported_type' => __( 'This kind of post is not handled by Magnero SEO.', 'magnero-seo' ),
			'bad_status' => __( 'Only published, draft, pending, private and scheduled posts are edited.', 'magnero-seo' ),
			'too_large' => __( 'The text is longer than 512 KiB and is not edited.', 'magnero-seo' ),
			'invalid_utf8' => __( 'The stored text is not valid UTF-8 and is not edited.', 'magnero-seo' ),
			'unreadable_html' => __( 'The markup could not be read to its end and is not edited.', 'magnero-seo' ),
			'no_match' => __( 'Nothing in this post can be changed (see what was left alone).', 'magnero-seo' ),
			'edit_capacity' => __( 'More changes than one post may have (25, and a few kilobytes of journal); the post is not edited at all.', 'magnero-seo' ),
			'source_is_target' => __( 'This post is the target of every phrase of the request; it is not linked to itself.', 'magnero-seo' ),
			'duplicate_source' => __( 'The post was named twice.', 'magnero-seo' ),
			'html_api_missing' => __( 'The HTML reader of WordPress is not available.', 'magnero-seo' ),
			'match_budget' => __( 'Too many matches in this text; nothing is planned from a part of them, so the post is not edited.', 'magnero-seo' ),
			'content_changed' => __( 'The post was changed after the preview; it was left as it is.', 'magnero-seo' ),
			'plan_changed' => __( 'What would be written is no longer what was previewed (the text, a rule or a target changed); the post was left as it is.', 'magnero-seo' ),
			'target_not_eligible' => __( 'The target of the link is no longer a public, indexable page; nothing was written.', 'magnero-seo' ),
			'journal_failed' => __( 'The journal of the post could not be written or read, so the post was not changed.', 'magnero-seo' ),
			'journal_full' => __( 'The post already holds the most rollbacks it can (four); roll one back or give it up first.', 'magnero-seo' ),
			'write_failed' => __( 'The post could not be written.', 'magnero-seo' ),
			'db_error' => __( 'The database refused the write; nothing was changed.', 'magnero-seo' ),
			'owner_gone' => __( 'The person this run was made for no longer exists.', 'magnero-seo' ),
			'forbidden_now' => __( 'The person this run is made for may not edit this post any more; nothing was written.', 'magnero-seo' ),
			'exception' => __( 'An error stopped the write before it was tried; nothing was changed.', 'magnero-seo' ),
			'cancelled' => __( 'The operation was cancelled before this post was written.', 'magnero-seo' ),
			'retry_limit' => __( 'The post was claimed three times and never finished; it was left as it is.', 'magnero-seo' ),
			'ledger_save_failed' => __( 'The result could not be saved.', 'magnero-seo' ),
			'events_failed' => __( 'Written. A plugin raised an error while WordPress announced the save; the text is saved.', 'magnero-seo' ),
			'recovered' => __( 'Settled after an interruption, by comparing the stored text.', 'magnero-seo' ),
			'undo_conflict' => __( 'The post was changed after the links were written; it was left as it is.', 'magnero-seo' ),
			'entry_missing' => __( 'The journal of this change is gone, so it can not be taken back.', 'magnero-seo' ),
			'undo_failed' => __( 'The change could not be taken back.', 'magnero-seo' ),
			'undo_forbidden' => __( 'You may not change this post, so it was not taken back.', 'magnero-seo' ),
			'in_flight' => __( 'A write of this post was not settled yet (an interruption); a rollback settles it first and takes it back if it turns out to have been written.', 'magnero-seo' ),
			'undo_patch_invalid' => __( 'The journal of this change does not fit the stored text; nothing was written.', 'magnero-seo' ),
			'journal_capacity' => __( 'The preview is bigger than the journal of one operation (256 KiB); choose fewer posts or fewer changes.', 'magnero-seo' ),
			'ledger_full' => __( 'There is no room for another operation: eight operations are running or still hold a rollback. Roll one back, or give up its rollback, first.', 'magnero-seo' ),
			'ledger_blocked' => __( 'The stored list of operations was written by a newer version or is damaged; nothing was changed.', 'magnero-seo' ),
			'store_failed' => __( 'The change could not be saved.', 'magnero-seo' ),
			'wrong_site' => __( 'This operation belongs to another site of the network (or to a copy of this database); it is not shown or run here.', 'magnero-seo' ),
			'busy' => __( 'Another change was being saved or a batch is running right now. Nothing was changed; try again in a moment.', 'magnero-seo' ),
			'stale' => __( 'This is not the preview that was shown. Nothing was changed.', 'magnero-seo' ),
			'expired' => __( 'The preview ran out of time (24 hours). Make a new one.', 'magnero-seo' ),
			'operation_not_found' => __( 'That operation does not exist, or it is not yours to see.', 'magnero-seo' ),
			'bad_state' => __( 'The operation is not in a state where that can be done.', 'magnero-seo' ),
			'digest_mismatch' => __( 'The confirmation does not belong to this preview. Nothing was changed.', 'magnero-seo' ),
			'revision_mismatch' => __( 'The preview changed after it was shown. Open it again and confirm the version you see.', 'magnero-seo' ),
			'another_edit_running' => __( 'Another change of links is running. Wait until it has finished, or stop it.', 'magnero-seo' ),
			'queue_blocked' => __( 'The stored queue was written by a newer version or is damaged, so nothing was started.', 'magnero-seo' ),
			'queue_failed' => __( 'The background job could not be started. Nothing was written; confirm again.', 'magnero-seo' ),
			'not_wired' => __( 'Link editing is not switched on in this build of the plugin.', 'magnero-seo' ),
			'invalid_request' => __( 'The request was refused; see the messages under the fields. Nothing was changed.', 'magnero-seo' ),
			'nothing_to_edit' => __( 'No post would be changed. See below why each post was left alone.', 'magnero-seo' ),
			'target_invalid' => __( 'The new address is not acceptable (see the reason).', 'magnero-seo' ),
			'old_invalid' => __( 'The old address could not be understood.', 'magnero-seo' ),
			'rules_blocked' => __( 'The stored rules were written by a newer version or are damaged; nothing was changed.', 'magnero-seo' ),
			'rules_full' => __( 'There are already fifty rules.', 'magnero-seo' ),
			'rule_not_found' => __( 'That rule does not exist.', 'magnero-seo' ),
			'rule_duplicate' => __( 'Another rule already has this phrase.', 'magnero-seo' ),
			'render_disabled' => __( 'Output-time linking is off.', 'magnero-seo' ),
			'not_published' => __( 'The target is not published.', 'magnero-seo' ),
			'password_protected' => __( 'The target is password protected.', 'magnero-seo' ),
			'site_private' => __( 'The site asks search engines not to index it (Settings, Reading), so no page counts as indexable and nothing is linked to.', 'magnero-seo' ),
			'noindex' => __( 'The target asks not to be indexed (its own setting, its type or a shop default).', 'magnero-seo' ),
			'canonical_elsewhere' => __( 'The target declares another page as its canonical address.', 'magnero-seo' ),
			'redirected' => __( 'One of your own redirect rules claims the address of the target.', 'magnero-seo' ),
			'no_address' => __( 'The target has no public address.', 'magnero-seo' ),
			'unreadable' => __( 'The target\'s indexing rules could not be read. No link is written to it.', 'magnero-seo' ),
			'use_a_post' => __( 'That address is a page of this site: choose the post instead, so that it is checked.', 'magnero-seo' ),
			'same_as_old' => __( 'The new address is the old one.', 'magnero-seo' ),
			'invalid' => __( 'Not acceptable. An address must be absolute (http or https), without spaces, quotes, credentials or HTML character references (type an ampersand as it is).', 'magnero-seo' ),
			'no_usable_rule' => __( 'None of the rules has a target that may be linked to now.', 'magnero-seo' ),
			default => __( 'The request could not be completed.', 'magnero-seo' ),
		};
	}

	/**
	 * What an occurrence that was found and left alone means.
	 *
	 * @param string $reason A fixed reason word.
	 */
	public static function skip( string $reason ): string {
		return match ( $reason ) {
			'in_anchor' => __( 'inside a link (first occurrence of each phrase per text)', 'magnero-seo' ),
			'in_heading' => __( 'inside a heading (first occurrence of each phrase per text)', 'magnero-seo' ),
			'in_code' => __( 'inside code or preformatted text (first occurrence of each phrase per text)', 'magnero-seo' ),
			'in_script' => __( 'inside a script, style or other non-text element', 'magnero-seo' ),
			'in_form' => __( 'inside a button, label or form control (first occurrence of each phrase per text)', 'magnero-seo' ),
			'in_embedded' => __( 'inside an embedded graphic, template or media element', 'magnero-seo' ),
			'uncertain_markup' => __( 'after markup that is not nested properly (nothing after it is touched)', 'magnero-seo' ),
			'shortcode' => __( 'in a text with a shortcode (first occurrence of each phrase per text)', 'magnero-seo' ),
			'dynamic_tokens' => __( 'in a text with a template token (first occurrence of each phrase per text)', 'magnero-seo' ),
			'inline_boundary' => __( 'at the edge of a text next to an inline tag (the word may continue)', 'magnero-seo' ),
			'entity_boundary' => __( 'would cut a character reference in the middle', 'magnero-seo' ),
			'overlap' => __( 'overlaps a longer phrase that was linked', 'magnero-seo' ),
			'rule_limit' => __( 'more occurrences than the rule allows per post', 'magnero-seo' ),
			'target_limit' => __( 'the post already has the most links to this target', 'magnero-seo' ),
			'page_limit' => __( 'the limit of links added to one page was reached', 'magnero-seo' ),
			'block_attribute' => __( 'the block around the link keeps this address in its own settings too, so changing only the markup would break the block', 'magnero-seo' ),
			'href_unreadable' => __( 'the link tag could not be read exactly', 'magnero-seo' ),
			'unchanged' => __( 'the link already has this address', 'magnero-seo' ),
			'text_too_long' => __( 'a text longer than 64 KiB without a tag is not read', 'magnero-seo' ),
			'other' => __( 'other reasons', 'magnero-seo' ),
			default => __( 'left alone', 'magnero-seo' ),
		};
	}

	/**
	 * The state of a post in an operation.
	 *
	 * @param string $state An ObjectRow state.
	 */
	public static function state( string $state ): string {
		return match ( $state ) {
			'pending' => __( 'Will be written', 'magnero-seo' ),
			'writing' => __( 'Being written', 'magnero-seo' ),
			'applied' => __( 'Written', 'magnero-seo' ),
			'conflict' => __( 'Conflict: left as it is', 'magnero-seo' ),
			'blocked' => __( 'Blocked: not written', 'magnero-seo' ),
			'failed' => __( 'Failed: not written', 'magnero-seo' ),
			'skipped' => __( 'Not changed', 'magnero-seo' ),
			default => __( 'Unknown', 'magnero-seo' ),
		};
	}

	/**
	 * The state of the rollback of a post.
	 *
	 * @param string $undo An ObjectRow undo state, empty for none.
	 */
	public static function undo( string $undo ): string {
		return match ( $undo ) {
			'undoing' => __( 'Being taken back', 'magnero-seo' ),
			'undone' => __( 'Taken back', 'magnero-seo' ),
			'conflict' => __( 'Rollback conflict: left as it is', 'magnero-seo' ),
			'failed' => __( 'Rollback failed', 'magnero-seo' ),
			default => '',
		};
	}

	/**
	 * The status of an operation.
	 *
	 * @param string $status An Operation status.
	 */
	public static function status( string $status ): string {
		return match ( $status ) {
			'preview' => __( 'Preview: nothing written yet', 'magnero-seo' ),
			'applying' => __( 'Writing', 'magnero-seo' ),
			'completed' => __( 'Finished', 'magnero-seo' ),
			'cancelled' => __( 'Cancelled', 'magnero-seo' ),
			'rolling_back' => __( 'Rolling back', 'magnero-seo' ),
			'rolled_back' => __( 'Rolled back', 'magnero-seo' ),
			'releasing' => __( 'Giving up the rollback (not finished)', 'magnero-seo' ),
			default => __( 'Unknown', 'magnero-seo' ),
		};
	}

	/**
	 * The tone of the badge of a status.
	 *
	 * @param string $status An Operation status.
	 */
	public static function tone( string $status ): string {
		return match ( $status ) {
			'completed', 'rolled_back' => 'is-success',
			'applying', 'rolling_back', 'preview', 'releasing' => 'is-warning',
			'cancelled' => 'is-danger',
			default => '',
		};
	}

	/**
	 * The kind of an operation.
	 *
	 * @param string $kind An EditRequest kind.
	 */
	public static function kind( string $kind ): string {
		return match ( $kind ) {
			'replace' => __( 'Change the address of links', 'magnero-seo' ),
			'insert' => __( 'Link a phrase', 'magnero-seo' ),
			'rules' => __( 'Apply the automatic link rules', 'magnero-seo' ),
			default => __( 'Unknown', 'magnero-seo' ),
		};
	}

	/**
	 * The notices of the forms: key => array(tone, text). Only these are ever shown.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function notices(): array {
		return array(
			'previewed'        => array( 'success', __( 'The preview was saved. Read it below, then confirm it to write the posts. Nothing has been written yet.', 'magnero-seo' ) ),
			'applied'          => array( 'success', __( 'The changes are being written, a few posts at a time, in the background. You can also run the next batch by hand. Posts that were changed by somebody else are left alone and reported.', 'magnero-seo' ) ),
			'stepped'          => array( 'success', __( 'One batch was run.', 'magnero-seo' ) ),
			'cancelled'        => array( 'success', __( 'The operation was stopped. What was already written stays written and can be rolled back.', 'magnero-seo' ) ),
			'resumed'          => array( 'success', __( 'The operation continues from the posts that are still waiting.', 'magnero-seo' ) ),
			'rollback_started' => array( 'success', __( 'The rollback was started. Each post is taken back only if its text is still exactly what was written.', 'magnero-seo' ) ),
			'released'         => array( 'success', __( 'The rollback of the operation was given up and its journal removed. No post was touched.', 'magnero-seo' ) ),
			'refused'          => array( 'error', __( 'Nothing was changed.', 'magnero-seo' ) ),
			'confirm_missing'  => array( 'error', __( 'The confirmation box was not ticked. Nothing was changed.', 'magnero-seo' ) ),
			'bad_request'      => array( 'error', __( 'The request was not understood. Nothing was changed.', 'magnero-seo' ) ),
			'rule_saved'       => array( 'success', __( 'The rule was saved. Saving a rule changes no post.', 'magnero-seo' ) ),
			'rule_deleted'     => array( 'success', __( 'The rule was removed.', 'magnero-seo' ) ),
			'settings_saved'   => array( 'success', __( 'The settings were saved.', 'magnero-seo' ) ),
		);
	}
}
