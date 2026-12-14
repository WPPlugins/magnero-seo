<?php
/**
 * Builds the preview of a link change, and rebuilds the plan of one post when it is about to be written.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis\LinkEditing;

use MagneroSEO\Domain\Analysis\Document;
use MagneroSEO\Domain\Analysis\Fold;
use MagneroSEO\Domain\Analysis\Links\LinkClass;
use MagneroSEO\Domain\Analysis\Links\LinkClassifier;
use MagneroSEO\Domain\Analysis\LinkEditing\Capacity;
use MagneroSEO\Domain\Analysis\LinkEditing\Code;
use MagneroSEO\Domain\Analysis\LinkEditing\EditRequest;
use MagneroSEO\Domain\Analysis\LinkEditing\Fingerprint;
use MagneroSEO\Domain\Analysis\LinkEditing\ObjectRow;
use MagneroSEO\Domain\Analysis\LinkEditing\Operation;
use MagneroSEO\Domain\Analysis\LinkEditing\Patch;
use MagneroSEO\Domain\Analysis\LinkEditing\Rule;
use MagneroSEO\Domain\Analysis\LinkEditing\RuleSet;
use MagneroSEO\Domain\Analysis\LinkEditing\UrlCheck;
use MagneroSEO\Infrastructure\WordPress\Analysis\Gates;
use MagneroSEO\Infrastructure\WordPress\Analysis\Policy\ContentLocale;
use MagneroSEO\Infrastructure\WordPress\ObjectFacts;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use WP_Post;

/**
 * The one place that turns a request into exact changes. It reads (never writes, never requests an address) and it is deterministic: the same request, rules and
 * post text give the same patch, byte for byte. That is what lets a stored preview carry only fingerprints: when a post is about to be written, its plan is built again
 * from the text it has now, and the written text is the previewed one only if the fingerprint of the text before and the fingerprint of the text after are exactly
 * the previewed ones; anything else (an editor saved, a rule changed, a target stopped being eligible) is a conflict for that post and nothing is written. For a write the plan is built again
 * by confirm() twice: before the journal entry of the post is stored, and as the final guard of the writer, after the hooks of the journal and of the baseline revision have run and right before the
 * statement, so that a right, a rule, a setting or a target that changed in between is seen and the approved patch is never applied on top of a different result.
 *
 * What is checked for every post, in this order: it exists; its type is supported; its status is one that is edited (published, draft, pending, private, scheduled);
 * the current user has the content permission AND the right to edit that very post (the gates; no broad site capability stands in for it); its body can be read
 * (size, UTF-8, markup read to its end); it has something to change; the changes fit one post (Capacity); the journal of the post can take one more entry.
 * The target of a new link must pass TargetPolicy (published, public, indexable, not redirected, not canonicalised elsewhere); no address typed by a person is
 * accepted unless it is absolute http or https (UrlCheck) and, when it points into this site, is chosen as a post instead.
 */
final class Planner {

	/**
	 * The statuses of posts that are edited. Trashed posts, auto-drafts and revisions never are.
	 */
	private const STATUSES = array( 'publish', 'draft', 'pending', 'private', 'future' );

	/**
	 * Creates the planner.
	 *
	 * @param HtmlEditor         $editor     Plans the changes of a body.
	 * @param TargetPolicy       $targets    Which posts a link may be written to.
	 * @param JournalStore       $journals   The journals of the posts (their room is checked).
	 * @param Candidates         $candidates Finds posts instead of naming them.
	 * @param Gates              $gates      Who may do what.
	 * @param ObjectSupport      $support    Supported post types.
	 * @param ContentLocale|null $locale     The locale of the content of a post: each post is read in its own locale; null for the site locale.
	 */
	public function __construct(
		private readonly HtmlEditor $editor,
		private readonly TargetPolicy $targets,
		private readonly JournalStore $journals,
		private readonly Candidates $candidates,
		private readonly Gates $gates,
		private readonly ObjectSupport $support,
		private readonly ?ContentLocale $locale = null,
	) {
	}

	/**
	 * Builds the preview of a request for the current user.
	 *
	 * @param EditRequest $request The request.
	 * @param RuleSet     $rules   The saved rules (used by a request of the kind "rules").
	 * @param int         $owner   The user who asks.
	 * @param int         $now     Unix time.
	 */
	public function plan( EditRequest $request, RuleSet $rules, int $owner, int $now ): Plan {
		$context = $this->prepare( $request, $rules );

		if ( '' !== $context['code'] ) {
			return Plan::refused( $request, $context['code'], $context['detail'], $context['problems'] );
		}

		$found = $this->find( $request );
		$ids   = array_slice( array_values( array_unique( $found['ids'] ) ), 0, Capacity::OBJECTS );

		if ( array() === $ids ) {
			return Plan::refused( $request, Code::NO_OBJECTS, '', $context['problems'] );
		}

		$rows    = array();
		$patches = array();
		$display = array();
		$bytes   = 0;

		foreach ( $ids as $post_id ) {
			$one                 = $this->plan_post( $context, $post_id, $now, true );
			$rows[]              = $one['row'];
			$display[ $post_id ] = $one['display'];

			if ( null !== $one['patch'] ) {
				$patches[ $post_id ] = $one['patch'];
				$bytes              += strlen( (string) wp_json_encode( $one['patch']->to_array() ) ) + 200;
			}
		}

		if ( array() === $patches ) {
			return Plan::refused( $request, Code::NO_OBJECTS, '', $context['problems'], $rows, $display );
		}

		// The header of the operation as it will be stored, with placeholders of the right length for its id and digest.
		$zero   = str_repeat( '0', 32 );
		$header = Document::encode( Operation::preview( $zero, $request, $owner, $rows, $zero, $now )->to_array() );

		if ( null === $header || $bytes + strlen( $header ) > Capacity::JOURNAL_BYTES - Capacity::JOURNAL_RESERVE ) {
			return Plan::refused( $request, Code::JOURNAL_CAPACITY, '', $context['problems'], $rows, $display );
		}

		return new Plan( $request, $rows, $patches, $display, self::digest( $request, $rows, $patches ), '', '', $context['problems'], $bytes + strlen( $header ), $found['more'], $found['total'], $found['capped'], $context['target'] );
	}

	/**
	 * Resolves a request once for a whole batch: the old address, the new target (checked against TargetPolicy), the phrases and their targets.
	 *
	 * @param EditRequest $request The request.
	 * @param RuleSet     $rules   The saved rules.
	 * @return array{code: string, detail: string, problems: array<string, string>, kind: string, old_key: string, old_post: int, new_base: string, target: Target|null, jobs: array<int, InsertJob>, target_keys: array<string, int>, per_target: int, turkish: bool, home: string}
	 */
	public function prepare( EditRequest $request, RuleSet $rules ): array {
		$home    = home_url();
		$context = array(
			'code'        => '',
			'detail'      => '',
			'problems'    => array(),
			'kind'        => $request->kind,
			'old_key'     => '',
			'old_post'    => 0,
			'new_base'    => '',
			'target'      => null,
			'jobs'        => array(),
			'target_keys' => array(),
			'per_target'  => 1,
			'turkish'     => Fold::is_turkish( get_locale() ),
			'home'        => $home,
		);

		if ( ! HtmlEditor::available() ) {
			return self::failed( $context, Code::NO_ENGINE );
		}

		if ( EditRequest::REPLACE === $request->kind ) {
			return $this->prepare_replace( $request, $context );
		}

		if ( EditRequest::INSERT === $request->kind ) {
			$target = $this->target_of( $request->new );

			if ( is_string( $target ) ) {
				return self::failed( $context, Code::TARGET_INVALID, $target );
			}

			$context['target']     = $target;
			$context['per_target'] = $request->max;
			$context['jobs']       = array( new InsertJob( $request->phrase, $target->url, $target->id, Rule::CASE_SENSITIVE === $request->case, $request->max ) );

			return $this->with_keys( $context );
		}

		return $this->prepare_rules( $request, $rules, $context );
	}

	/**
	 * Plans one post: checks it, reads its body, and plans its changes. Used for the preview and again, with the same code, right before the post is written.
	 *
	 * @param array<string, mixed> $context The resolved request (prepare()).
	 * @param int                  $post_id The post.
	 * @param int                  $now     Unix time.
	 * @param bool                 $preview Whether this is the preview (the room of the journal of the post is checked, which a write does itself).
	 * @return array{row: ObjectRow, patch: Patch|null, content: string, after: string, display: array{title: string, edit: string, fragments: array<int, array{prefix: string, before: string, after: string, suffix: string}>}}
	 */
	public function plan_post( array $context, int $post_id, int $now, bool $preview ): array {
		$post = $post_id > 0 ? get_post( $post_id ) : null;

		if ( ! $post instanceof WP_Post ) {
			return $this->skipped( $post_id, Code::NOT_FOUND, $now );
		}

		if ( ! $this->support->supports_post_type( (string) $post->post_type ) ) {
			return $this->skipped( $post_id, Code::UNSUPPORTED, $now );
		}

		if ( ! in_array( (string) $post->post_status, self::STATUSES, true ) ) {
			return $this->skipped( $post_id, Code::BAD_STATUS, $now );
		}

		// The content permission and the right to edit this very post: the gates ask both, and the second can never be replaced by a broad site capability.
		if ( ! $this->gates->can_work_on( $post_id ) ) {
			return $this->skipped( $post_id, Code::FORBIDDEN, $now );
		}

		$title   = wp_strip_all_tags( get_the_title( $post ) );
		$edit    = get_edit_post_link( $post_id, 'raw' );
		$shown   = array(
			'title'     => $title,
			'edit'      => is_string( $edit ) ? $edit : '',
			'fragments' => array(),
		);
		$content = (string) $post->post_content;
		$result  = $this->run( $context, $post_id, $content, (string) ( ObjectFacts::post_url( $post ) ?? '' ) );

		if ( null === $result ) {
			return $this->skipped( $post_id, Code::SOURCE_IS_TARGET, $now, array(), $shown );
		}

		if ( '' !== $result->code ) {
			return $this->skipped( $post_id, $result->code, $now, array(), $shown );
		}

		if ( $result->over ) {
			return $this->skipped( $post_id, Code::EDIT_CAPACITY, $now, $result->skips, $shown );
		}

		$patch = Patch::of( $result->edits );

		if ( null === $patch ) {
			return $this->skipped( $post_id, Code::EDIT_CAPACITY, $now, $result->skips, $shown );
		}

		if ( 0 === $patch->count() ) {
			return $this->skipped( $post_id, Code::NO_MATCH, $now, $result->skips, $shown );
		}

		$after = $patch->apply( $content );

		if ( null === $after ) {
			return $this->skipped( $post_id, Code::UNREADABLE, $now, $result->skips, $shown );
		}

		$before_fp = Fingerprint::of( $content );
		$after_fp  = Fingerprint::of( $after );

		if ( $preview ) {
			$journal = $this->journals->fresh( $post_id );

			if ( null === $journal ) {
				return $this->skipped( $post_id, Code::JOURNAL_FAILED, $now, $result->skips, $shown );
			}

			if ( null === $journal->with_entry( str_repeat( '0', 32 ), $before_fp, $after_fp, $patch, $now ) ) {
				return $this->skipped( $post_id, Code::JOURNAL_FULL, $now, $result->skips, $shown );
			}
		}

		$targets = EditRequest::REPLACE === $context['kind'] ? ( $context['target'] instanceof Target ? array( $context['target']->id ) : array() ) : $result->targets;

		$shown['fragments'] = self::fragments( $content, $patch );

		return array(
			'row'     => ObjectRow::planned( $post_id, $patch->count(), $before_fp, $after_fp, $result->skips, $targets, $now ),
			'patch'   => $patch,
			'content' => $content,
			'after'   => $after,
			'display' => $shown,
		);
	}

	/**
	 * Plans ONE post again from the text it has now, for the person who is the current user, and says whether the result is exactly the plan that was approved: the post exists, is of a supported
	 * type and has a status that is edited, the person holds the content permission and the right to edit that very post (the gates, asked now, never taken from an earlier answer), and the changes
	 * the request gives it (the fingerprint of the text before and of the text after) are the approved ones. It is the check a batch makes before it stores its journal entry and again, with this
	 * same code, as the final guard right before the statement that writes (EditRunner), so the two can not disagree. It reads and never writes; it does not call the writer, the journal or the
	 * baseline revision.
	 *
	 * What it settles is what the services it asks answer at that moment: the gates, ObjectSupport and TargetPolicy are the product's own, and WordPress's capability layer (user_can, map_meta_cap,
	 * user_has_cap) and its user, role and post caches are asked as they are; nothing here refreshes or flushes any of them, and the answer is not atomic with the statement that follows it.
	 *
	 * @param array<string, mixed> $context The resolved request (prepare()).
	 * @param ObjectRow            $planned The row of the approved plan (the fingerprints of the text before and after).
	 * @param int                  $now     Unix time.
	 * @return array{state: string, code: string, one: array{row: ObjectRow, patch: Patch|null, content: string, after: string, display: array{title: string, edit: string, fragments: array<int, array{prefix: string, before: string, after: string, suffix: string}>}}} The state: an empty text for the approved plan; ObjectRow::BLOCKED (the post, the person or the target is not allowed any more: the code says which) or ObjectRow::CONFLICT (another result: Code::PLAN_CHANGED); the Code word for it; and the plan as it is built now.
	 */
	public function confirm( array $context, ObjectRow $planned, int $now ): array {
		$one = $this->plan_post( $context, $planned->post, $now, false );

		if ( null === $one['patch'] ) {
			$code    = $one['row']->code;
			$blocked = array( Code::NOT_FOUND, Code::UNSUPPORTED, Code::BAD_STATUS );

			if ( Code::FORBIDDEN === $code ) {
				return self::confirmed( ObjectRow::BLOCKED, Code::FORBIDDEN_NOW, $one );
			}

			return in_array( $code, $blocked, true ) ? self::confirmed( ObjectRow::BLOCKED, $code, $one ) : self::confirmed( ObjectRow::CONFLICT, Code::PLAN_CHANGED, $one );
		}

		if ( $one['row']->before !== $planned->before || $one['row']->after !== $planned->after ) {
			return self::confirmed( ObjectRow::CONFLICT, Code::PLAN_CHANGED, $one );
		}

		return self::confirmed( '', '', $one );
	}

	/**
	 * The answer of confirm().
	 *
	 * @param string               $state The state.
	 * @param string               $code  The Code word.
	 * @param array<string, mixed> $one   The plan as it is built now (plan_post()).
	 * @return array{state: string, code: string, one: array{row: ObjectRow, patch: Patch|null, content: string, after: string, display: array{title: string, edit: string, fragments: array<int, array{prefix: string, before: string, after: string, suffix: string}>}}}
	 *
	 * @phpstan-param array{row: ObjectRow, patch: Patch|null, content: string, after: string, display: array{title: string, edit: string, fragments: array<int, array{prefix: string, before: string, after: string, suffix: string}>}} $one
	 */
	private static function confirmed( string $state, string $code, array $one ): array {
		return array(
			'state' => $state,
			'code'  => $code,
			'one'   => $one,
		);
	}

	/**
	 * The exact fragments of the first changes of a post: the bytes before the change, the bytes it replaces, what they become and the bytes after, each bounded.
	 *
	 * @param string $content The body before the change.
	 * @param Patch  $patch   The changes.
	 * @return array<int, array{prefix: string, before: string, after: string, suffix: string}>
	 */
	public static function fragments( string $content, Patch $patch ): array {
		$out = array();

		foreach ( array_slice( $patch->edits(), 0, Capacity::FRAGMENTS ) as $edit ) {
			$start = max( 0, $edit->offset - Capacity::FRAGMENT_CONTEXT );
			$out[] = array(
				'prefix' => HtmlEditor::slice( $content, $start, $edit->offset - $start ),
				'before' => $edit->before,
				'after'  => $edit->after,
				'suffix' => HtmlEditor::slice( $content, $edit->end(), Capacity::FRAGMENT_CONTEXT ),
			);
		}

		return $out;
	}

	/**
	 * Resolves a request of the kind "replace".
	 *
	 * @param EditRequest          $request The request.
	 * @param array<string, mixed> $context The context so far.
	 * @return array{code: string, detail: string, problems: array<string, string>, kind: string, old_key: string, old_post: int, new_base: string, target: Target|null, jobs: array<int, InsertJob>, target_keys: array<string, int>, per_target: int, turkish: bool, home: string}
	 */
	private function prepare_replace( EditRequest $request, array $context ): array {
		$home = (string) $context['home'];
		$old  = $request->old;
		$new  = $request->new;

		if ( null === $old || null === $new ) {
			return self::failed( $context, Code::INVALID );
		}

		if ( EditRequest::REF_POST === $old['type'] ) {
			$post      = get_post( (int) $old['value'] );
			$permalink = $post instanceof WP_Post ? get_permalink( $post ) : false;

			if ( ! is_string( $permalink ) || '' === $permalink ) {
				return self::failed( $context, Code::OLD_INVALID );
			}

			$class               = LinkClassifier::classify( $permalink, '', $home );
			$context['old_post'] = (int) $old['value'];
		} else {
			$class = LinkClassifier::classify( (string) $old['value'], '', $home );
		}

		$context['old_key'] = LinkKey::of( $class );

		if ( '' === $context['old_key'] ) {
			return self::failed( $context, Code::OLD_INVALID );
		}

		if ( EditRequest::REF_POST === $new['type'] ) {
			$target = $this->target_of( $new );

			if ( is_string( $target ) ) {
				return self::failed( $context, Code::TARGET_INVALID, $target );
			}

			$context['target']   = $target;
			$context['new_base'] = $target->url;
		} else {
			$url = UrlCheck::external( $new['value'] );

			// An address of this very site is chosen as a post, so that it goes through the same checks as every internal target.
			if ( null === $url || LinkClass::EXTERNAL !== LinkClassifier::classify( $url, '', $home )->kind ) {
				return self::failed( $context, Code::TARGET_INVALID, null === $url ? 'invalid' : 'use_a_post' );
			}

			$context['new_base'] = $url;
		}

		if ( LinkKey::of( LinkClassifier::classify( (string) $context['new_base'], '', $home ) ) === $context['old_key'] ) {
			return self::failed( $context, Code::INVALID, 'same_as_old' );
		}

		return $this->with_keys( $context );
	}

	/**
	 * Resolves a request of the kind "rules": the saved rules that are switched on (or the chosen ones), each with its target checked.
	 *
	 * @param EditRequest          $request The request.
	 * @param RuleSet              $rules   The saved rules.
	 * @param array<string, mixed> $context The context so far.
	 * @return array{code: string, detail: string, problems: array<string, string>, kind: string, old_key: string, old_post: int, new_base: string, target: Target|null, jobs: array<int, InsertJob>, target_keys: array<string, int>, per_target: int, turkish: bool, home: string}
	 */
	private function prepare_rules( EditRequest $request, RuleSet $rules, array $context ): array {
		$chosen = array();

		if ( array() === $request->rule_ids ) {
			$chosen = $rules->enabled();
		} else {
			foreach ( $request->rule_ids as $id ) {
				$rule = $rules->find( $id );

				if ( null === $rule ) {
					return self::failed( $context, Code::RULE_UNKNOWN );
				}

				$chosen[] = $rule;
			}
		}

		$jobs     = array();
		$problems = array();
		$cache    = array();

		foreach ( $chosen as $rule ) {
			if ( ! $rule->enabled && array() === $request->rule_ids ) {
				continue;
			}

			$cache[ $rule->target ] ??= $this->targets->check( $rule->target );

			$target = $cache[ $rule->target ];

			if ( is_string( $target ) ) {
				$problems[ $rule->id ] = $target;

				continue;
			}

			$jobs[] = new InsertJob( $rule->phrase, $target->url, $target->id, $rule->is_sensitive(), $rule->limit() );
		}

		$context['problems']   = $problems;
		$context['jobs']       = $jobs;
		$context['per_target'] = $rules->per_target;

		if ( array() === $jobs ) {
			return self::failed( $context, Code::NO_OBJECTS, 'no_usable_rule' );
		}

		return $this->with_keys( $context );
	}

	/**
	 * Adds the keys by which the addresses of the targets are recognised in a body.
	 *
	 * @param array<string, mixed> $context The context.
	 * @return array{code: string, detail: string, problems: array<string, string>, kind: string, old_key: string, old_post: int, new_base: string, target: Target|null, jobs: array<int, InsertJob>, target_keys: array<string, int>, per_target: int, turkish: bool, home: string}
	 */
	private function with_keys( array $context ): array {
		$keys = array();

		foreach ( $context['jobs'] as $job ) {
			$key = LinkKey::of( LinkClassifier::classify( $job->url, '', (string) $context['home'] ) );

			if ( '' !== $key ) {
				$keys[ $key ] = $job->target;
			}
		}

		$context['target_keys'] = $keys;

		return $context;
	}

	/**
	 * The result of a refused context.
	 *
	 * @param array<string, mixed> $context The context so far.
	 * @param string               $code    A Code word.
	 * @param string               $detail  A fixed word that says more.
	 * @return array{code: string, detail: string, problems: array<string, string>, kind: string, old_key: string, old_post: int, new_base: string, target: Target|null, jobs: array<int, InsertJob>, target_keys: array<string, int>, per_target: int, turkish: bool, home: string}
	 */
	private static function failed( array $context, string $code, string $detail = '' ): array {
		$context['code']   = $code;
		$context['detail'] = $detail;

		return $context;
	}

	/**
	 * The target a reference names: a Target, or the word of the first check that failed.
	 *
	 * @param array{type: string, value: int|string}|null $reference The reference of the request.
	 */
	private function target_of( ?array $reference ): Target|string {
		if ( null === $reference || EditRequest::REF_POST !== $reference['type'] ) {
			return TargetPolicy::NOT_FOUND;
		}

		return $this->targets->check( (int) $reference['value'] );
	}

	/**
	 * The posts a request names or finds.
	 *
	 * @param EditRequest $request The request.
	 * @return array{ids: array<int, int>, more: bool, total: int, capped: bool}
	 */
	private function find( EditRequest $request ): array {
		if ( EditRequest::SOURCES_IDS === $request->source_mode ) {
			return array(
				'ids'    => $request->sources,
				'more'   => false,
				'total'  => count( $request->sources ),
				'capped' => false,
			);
		}

		if ( EditRequest::SOURCES_LINKING === $request->source_mode && null !== $request->old && EditRequest::REF_POST === $request->old['type'] ) {
			return $this->candidates->linking( (int) $request->old['value'], $request->page );
		}

		$text = $request->phrase;

		if ( EditRequest::REPLACE === $request->kind && null !== $request->old ) {
			$post = EditRequest::REF_POST === $request->old['type'] ? get_post( (int) $request->old['value'] ) : null;
			$text = $post instanceof WP_Post ? (string) get_permalink( $post ) : (string) $request->old['value'];
		}

		return $this->candidates->search( $text, $request->page );
	}

	/**
	 * Reads one body for the request.
	 *
	 * @param array<string, mixed> $context The resolved request.
	 * @param int                  $post_id The post.
	 * @param string               $content The body.
	 * @param string               $page    The address of the post (relative links in its body are read against it), empty when it has none yet.
	 * @return EditResult|null Null when every phrase of the request leads to the post itself.
	 */
	private function run( array $context, int $post_id, string $content, string $page ): ?EditResult {
		$home = (string) $context['home'];

		if ( EditRequest::REPLACE === $context['kind'] ) {
			$old_key  = (string) $context['old_key'];
			$old_post = (int) $context['old_post'];
			$base     = (string) $context['new_base'];

			return $this->editor->replace(
				$content,
				static function ( string $href ) use ( $home, $page, $old_key, $old_post, $base ): ?string {
					$class = LinkClassifier::classify( $href, $page, $home );
					$key   = LinkKey::of( $class );
					$hit   = ( '' !== $key && $key === $old_key ) || ( $old_post > 0 && LinkClass::INTERNAL === $class->kind && $class->post_id_hint() === $old_post );

					if ( ! $hit ) {
						return null;
					}

					return '' !== $class->fragment && ! str_contains( $base, '#' ) ? $base . '#' . $class->fragment : $base;
				}
			);
		}

		$jobs = array_values( array_filter( $context['jobs'], static fn ( InsertJob $job ): bool => $job->target !== $post_id ) );

		if ( array() === $jobs ) {
			return null;
		}

		$keys = (array) $context['target_keys'];

		return $this->editor->insert(
			$content,
			$jobs,
			$this->turkish( $context, $post_id ),
			static function ( string $href ) use ( $home, $page, $keys ): ?int {
				$key = LinkKey::of( LinkClassifier::classify( $href, $page, $home ) );

				return '' !== $key && isset( $keys[ $key ] ) ? $keys[ $key ] : null;
			},
			(int) $context['per_target'],
			PHP_INT_MAX
		);
	}

	/**
	 * Whether the Turkish rule for the letter I applies to the matching of phrases in the body of ONE post: the locale of that post when a ContentLocale that tells posts apart is wired (each body
	 * of a batch is matched in its own language), else the flag the request was prepared with (the site locale), exactly as before.
	 *
	 * @param array<string, mixed> $context The resolved request.
	 * @param int                  $post_id The post whose body is read.
	 */
	private function turkish( array $context, int $post_id ): bool {
		if ( null === $this->locale || ! $this->locale->per_object() ) {
			return (bool) $context['turkish'];
		}

		return Fold::is_turkish( $this->locale->of_id( $post_id ) );
	}

	/**
	 * The result of a post that is not planned.
	 *
	 * @param int                                                                                                                                  $post_id The post.
	 * @param string                                                                                                                               $code    The reason, a Code word.
	 * @param int                                                                                                                                  $now     Unix time.
	 * @param array<string, int>                                                                                                                   $skips   What was found and left alone.
	 * @param array{title: string, edit: string, fragments: array<int, array{prefix: string, before: string, after: string, suffix: string}>}|null $shown What is known to show.
	 * @return array{row: ObjectRow, patch: null, content: string, after: string, display: array{title: string, edit: string, fragments: array<int, array{prefix: string, before: string, after: string, suffix: string}>}}
	 */
	private function skipped( int $post_id, string $code, int $now, array $skips = array(), ?array $shown = null ): array {
		return array(
			'row'     => ObjectRow::skipped( $post_id, $code, $skips, $now ),
			'patch'   => null,
			'content' => '',
			'after'   => '',
			'display' => $shown ?? array(
				'title'     => '',
				'edit'      => '',
				'fragments' => array(),
			),
		);
	}

	/**
	 * The digest a confirmation must name: the first 32 digits of the fingerprint of the request, every row and every patch.
	 *
	 * @param EditRequest           $request The request.
	 * @param array<int, ObjectRow> $rows    The rows.
	 * @param array<int, Patch>     $patches The patches by post ID.
	 */
	private static function digest( EditRequest $request, array $rows, array $patches ): string {
		$parts = array();

		foreach ( $rows as $row ) {
			$parts[] = array( $row->post, $row->state, $row->code, $row->edits, $row->before, $row->after, $row->targets, isset( $patches[ $row->post ] ) ? $patches[ $row->post ]->to_array() : array() );
		}

		return Fingerprint::short( hash( 'sha256', (string) wp_json_encode( array( $request->summary(), $parts ) ) ) );
	}
}
