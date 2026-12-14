<?php
/**
 * Reading and changing the analysis policy.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis\Policy;

use MagneroSEO\Domain\Analysis\Document;
use MagneroSEO\Domain\Analysis\Policy\EffectivePolicy;
use MagneroSEO\Domain\Analysis\Policy\PolicyDocument;
use MagneroSEO\Domain\Analysis\RuleCatalog;
use MagneroSEO\Infrastructure\WordPress\Analysis\Gates;

/**
 * The one service of the analysis policy (ANA-04), shared by the screen, the tools and the analysis itself, so that they cannot disagree.
 *
 *  - effective() is what an analysis runs with: the defaults when nothing was stored or the storage is not given, the stored policy otherwise. A stored policy that is of a later
 *    version or damaged gives NULL: the analysis refuses to run ("policy_unreadable") instead of silently using other weights than the ones that were chosen.
 *  - view() is the read model (the rules with their state, weight, default and group, the revision and the digest); it asks nothing of the user: the caller has checked the
 *    right to read the reports.
 *  - save() is administrator work (the site-work right: it changes what every result means) and is exact: the revision the caller read must be the stored one (a mismatch is
 *    "stale", nothing is written), the whole bundle is validated before anything is written (an unknown rule, a duplicate, a malformed value refuses all of it), a dry run
 *    validates and says what would happen without writing, and a storage that was not given answers "unavailable". No other way to change the policy exists: no GET, no
 *    option written elsewhere, no import path.
 *
 * Changing the policy re-computes nothing. Every stored result carries the digest of the policy it was made under; a result made under another digest is reported as such and is
 * replaced only by an analysis, through the queue (start the content analysis job) or on a person's request for one post.
 */
final class PolicyService {

	/**
	 * What read() found, kept for the rest of the request (and of a batch).
	 *
	 * @var array{state: string, document: PolicyDocument|null}|null
	 */
	private ?array $memo = null;

	/**
	 * Creates the service.
	 *
	 * @param PolicyStore $store The stored policy.
	 * @param Gates       $gates Who may do what.
	 */
	public function __construct( private readonly PolicyStore $store, private readonly Gates $gates ) {
	}

	/**
	 * Forgets what was read, so that the next question reads the stored policy again (a batch does it at its start: a change made while the job runs applies from the next batch).
	 */
	public function refresh(): void {
		$this->memo = null;
	}

	/**
	 * Whether the storage name was given (whether a policy can be stored at all).
	 */
	public function wired(): bool {
		return $this->store->wired();
	}

	/**
	 * The policy an analysis runs with, or null when the stored policy cannot be read by this build (a later version, or damaged).
	 */
	public function effective(): ?EffectivePolicy {
		$read = $this->read();

		return match ( $read['state'] ) {
			Document::ABSENT, PolicyStore::UNWIRED => EffectivePolicy::defaults(),
			Document::CURRENT => null === $read['document'] ? null : $read['document']->effective(),
			default => null,
		};
	}

	/**
	 * The state of the stored policy: Document::ABSENT, CURRENT, NEWER, INVALID, or PolicyStore::UNWIRED.
	 */
	public function state(): string {
		return $this->read()['state'];
	}

	/**
	 * The revision of the stored policy, 0 when none is stored (or the stored one cannot be read).
	 */
	public function revision(): int {
		$read = $this->read();

		return null === $read['document'] ? 0 : $read['document']->revision;
	}

	/**
	 * The policy for a person who may read the reports: the state, the revision, the digest, the way the text is chosen and every rule with its settings. Nothing in it is a
	 * text of the content.
	 *
	 * @return array{state: string, wired: bool, writable: bool, revision: int, digest: string|null, render_mode: string|null, auto: bool|null, default: bool|null, rules: list<array{rule: string, group: string, enabled: bool, weight: int, default_weight: int, configurable: bool}>}
	 */
	public function view(): array {
		$policy   = $this->effective();
		$rules    = array();
		$settings = array_flip( PolicyDocument::configurable() );

		foreach ( RuleCatalog::ids() as $id ) {
			$rule = $policy?->rules()[ $id ] ?? array(
				'enabled' => true,
				'weight'  => RuleCatalog::weight( $id ),
			);

			$rules[] = array(
				'rule'           => $id,
				'group'          => RuleCatalog::group( $id ),
				'enabled'        => $rule['enabled'],
				'weight'         => $rule['weight'],
				'default_weight' => RuleCatalog::weight( $id ),
				'configurable'   => isset( $settings[ $id ] ),
			);
		}

		return array(
			'state'       => $this->state(),
			'wired'       => $this->wired(),
			'writable'    => $this->wired() && null !== $policy,
			'revision'    => $this->revision(),
			'digest'      => $policy?->digest(),
			'render_mode' => $policy?->render_mode(),
			'auto'        => $policy?->auto(),
			'default'     => $policy?->is_default(),
			'rules'       => $rules,
		);
	}

	/**
	 * Changes the policy (or, with a dry run, says what a change would do). Administrator work.
	 *
	 * @param mixed $rules             A list of {rule, enabled?, weight?}, null for none.
	 * @param bool  $reset             Whether to start from the defaults before the changes apply.
	 * @param mixed $render_mode       The way the text is chosen ("rendered" or "stored"), null to keep it.
	 * @param mixed $auto              Whether a save of a post asks for a new analysis, null to keep it.
	 * @param mixed $expected_revision The revision that was read (a whole number, 0 when nothing was stored): required.
	 * @param bool  $dry_run           Whether nothing may be written.
	 */
	public function save( mixed $rules, bool $reset, mixed $render_mode, mixed $auto, mixed $expected_revision, bool $dry_run ): PolicyOutcome {
		if ( ! $this->gates->can_site_work() ) {
			return new PolicyOutcome( PolicyOutcome::FORBIDDEN );
		}

		if ( ! $this->store->wired() ) {
			return new PolicyOutcome( PolicyOutcome::UNAVAILABLE, array(), null, array(), $dry_run );
		}

		if ( ! is_int( $expected_revision ) || $expected_revision < 0 || $expected_revision > PolicyDocument::MAX_REVISION ) {
			return new PolicyOutcome(
				PolicyOutcome::INVALID,
				array( 'expected_revision' => PolicyDocument::ERROR_TYPE ),
				null,
				array(),
				$dry_run
			);
		}

		$this->refresh();

		$read = $this->read();

		if ( Document::NEWER === $read['state'] || Document::INVALID === $read['state'] ) {
			return new PolicyOutcome( PolicyOutcome::BLOCKED, array(), null, array(), $dry_run );
		}

		$stored = null === $read['document'] ? 0 : $read['document']->revision;

		if ( $expected_revision !== $stored ) {
			return new PolicyOutcome( PolicyOutcome::STALE, array(), $this->effective(), array(), $dry_run );
		}

		$plan = PolicyDocument::plan( $read['document'], $rules, $reset, $render_mode, $auto );

		if ( ! $plan['ok'] || null === $plan['document'] ) {
			return new PolicyOutcome( PolicyOutcome::INVALID, $plan['errors'], null, array(), $dry_run );
		}

		if ( array() === $plan['changed'] ) {
			return new PolicyOutcome( PolicyOutcome::UNCHANGED, array(), $this->effective(), array(), $dry_run );
		}

		if ( $dry_run ) {
			return new PolicyOutcome( PolicyOutcome::SAVED, array(), $plan['document']->effective(), $plan['changed'], true );
		}

		$written = $this->store->save( $plan['document'], $expected_revision );

		$this->refresh();

		return match ( $written ) {
			PolicyStore::SAVED => new PolicyOutcome( PolicyOutcome::SAVED, array(), $this->effective(), $plan['changed'] ),
			PolicyStore::UNCHANGED => new PolicyOutcome( PolicyOutcome::UNCHANGED, array(), $this->effective() ),
			PolicyStore::STALE => new PolicyOutcome( PolicyOutcome::STALE, array(), $this->effective() ),
			PolicyStore::BLOCKED => new PolicyOutcome( PolicyOutcome::BLOCKED ),
			PolicyStore::UNAVAILABLE => new PolicyOutcome( PolicyOutcome::UNAVAILABLE ),
			default => new PolicyOutcome( PolicyOutcome::FAILED ),
		};
	}

	/**
	 * The stored policy, read once and kept until refresh().
	 *
	 * @return array{state: string, document: PolicyDocument|null}
	 */
	private function read(): array {
		$this->memo ??= $this->store->read();

		return $this->memo;
	}
}
