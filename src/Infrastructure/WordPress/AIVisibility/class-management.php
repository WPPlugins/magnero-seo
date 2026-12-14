<?php
/**
 * The facade of the settings and the llms.txt guide: every change and every read, for administrators.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\AIVisibility;

use Closure;
use MagneroSEO\Domain\AI\Result;
use MagneroSEO\Domain\AIVisibility\Group;
use MagneroSEO\Domain\AIVisibility\Limits;
use MagneroSEO\Domain\AIVisibility\SampleLabel;
use MagneroSEO\Domain\AIVisibility\Samples;
use MagneroSEO\Domain\AIVisibility\Settings;
use MagneroSEO\Infrastructure\WordPress\AI\Store;
use MagneroSEO\Infrastructure\WordPress\Connections\Context;

/**
 * Everything the screen, the tools and the commands do with the settings and the llms.txt guide goes through this class, so they cannot disagree, and every call of it asks the one permission closure of the code that
 * composes the plugin (the connections permission, which only an administrator holds and no role policy can delegate: the settings decide what a site names to machines and what may leave it). Nothing is read for a caller
 * who is not allowed.
 *
 *  - Changes carry the revision they were based on and are written by compare-and-swap on the exact stored text: a form opened on an older revision, or a competing write, is STALE and changes nothing. The module switch,
 *    the guide's switch, its title, summary and groups, and the sampling choices (brands, prompts, ceiling, days kept) are separate explicit choices; nothing switches another on. A text that is not plain, is too long or
 *    holds an angle bracket or a control character is refused, never cut or repaired. Switching the guide on records the time; a guide that is on with no group serves nothing.
 *  - The guide is VIRTUAL: nothing is written to the web root, and a physical llms.txt there would be answered by the web server before WordPress (LlmsFile reports whether one was found: present, absent or unknown). The
 *    preview and the download are the very text the endpoint would serve now, built from what is public now; a guide that cannot be made (a private site, nothing public to name, over the bounds, a failed reader) has no text
 *    and a state word, never a half guide and never a healthy empty one. The screen says that Google Search does not need the file and does not rank by it; nothing says that it improves visibility.
 *  - Reads (the snapshot, the preview and the portable part) send nothing and call no other server and never call a model: the sampling is a separate, consented call (Sampling).
 *
 * Every answer is a Result: a fixed code, a fixed detail word, the revision to base the next change on, and counters and words.
 */
final class Management {

	/**
	 * Creates the management.
	 *
	 * @param Store     $settings   The store of the settings.
	 * @param Store     $samples    The store of the previews and the samples (read for the counts).
	 * @param LlmsGuide $guide      The builder of the guide.
	 * @param Context   $context    The time.
	 * @param Closure   $site_name  Returns the name of the site.
	 * @param Closure   $home       Returns the absolute home address of the site.
	 * @param Closure   $can_manage Returns whether the current person may manage the AI visibility (the connections permission); anything but true is no.
	 *
	 * @phpstan-param Store<Settings> $settings
	 * @phpstan-param Store<Samples> $samples
	 * @phpstan-param Closure(): string $site_name
	 * @phpstan-param Closure(): string $home
	 * @phpstan-param Closure(): bool $can_manage
	 */
	public function __construct(
		private readonly Store $settings,
		private readonly Store $samples,
		private readonly LlmsGuide $guide,
		private readonly Context $context,
		private readonly Closure $site_name,
		private readonly Closure $home,
		private readonly Closure $can_manage,
	) {
	}

	/**
	 * Everything a screen or a tool shows of the settings, or null when the caller may not look. It builds no guide and calls nothing: llms_preview() does.
	 *
	 * @return array<string, mixed>|null
	 */
	public function snapshot(): ?array {
		if ( ! $this->allowed() ) {
			return null;
		}

		$read     = $this->settings->read( true );
		$settings = $read['doc'];
		$samples  = $this->samples->read( true )['doc'];
		$groups   = array();

		if ( null !== $settings ) {
			foreach ( $settings->groups() as $group ) {
				$groups[] = $group->to_array();
			}
		}

		return array(
			'state'    => $read['state'],
			'enabled'  => null !== $settings && $settings->enabled(),
			'revision' => null === $settings ? 0 : $settings->revision(),
			'llms'     => array(
				'on'       => null !== $settings && $settings->llms_on(),
				'ready'    => null !== $settings && $settings->llms_ready(),
				'armed_at' => null === $settings ? 0 : $settings->armed_at(),
				'title'    => null === $settings ? '' : $settings->title(),
				'summary'  => null === $settings ? '' : $settings->summary(),
				'groups'   => $groups,
				'address'  => self::address( ( $this->home )() ),
				'file'     => LlmsFile::state(),
				'google'   => 'Google Search does not need llms.txt and it has no positive or negative effect on ranking or visibility there (Google Search updates, 15 June 2026). It is a proposal at llmstxt.org, not an internet standard, and no system is promised to read it.',
				'served'   => 'not_claimed',
			),
			'sampling' => array(
				'brands'     => null === $settings ? array() : $settings->brands(),
				'prompts'    => null === $settings ? array() : $settings->prompts(),
				'max_tokens' => null === $settings ? Limits::TOKENS_DEFAULT : $settings->max_tokens(),
				'retention'  => null === $settings ? Limits::RETENTION_DEFAULT : $settings->retention(),
				'samples'    => null === $samples || null === $settings ? null : count( $samples->live( $this->context->now(), $settings->retention() )->rows() ),
				'meaning'    => SampleLabel::MEANING,
			),
			'limits'   => array(
				'title'   => Limits::TITLE_CHARS,
				'summary' => Limits::SUMMARY_CHARS,
				'groups'  => Limits::GROUPS_MAX,
				'ids'     => Limits::GROUP_IDS,
				'items'   => Limits::GROUP_ITEMS,
				'entries' => Limits::TOTAL_ENTRIES,
				'bytes'   => Limits::OUTPUT_BYTES,
				'scan'    => Limits::SCAN_ROWS,
				'prompts' => Limits::PROMPTS_MAX,
				'prompt'  => Limits::PROMPT_CHARS,
				'brands'  => Limits::BRANDS_MAX,
				'tokens'  => array( Limits::TOKENS_MIN, Limits::TOKENS_MAX ),
				'days'    => array( Limits::RETENTION_MIN, Limits::RETENTION_MAX ),
				'preview' => Limits::PREVIEW_TTL,
			),
		);
	}

	/**
	 * The guide as it would be served NOW, from what is public now: its state, its text (empty unless the state is "ok"), its numbers, the answer about a physical file and the address. Null when the caller may not look or
	 * the settings cannot be read. It sends nothing and calls no model.
	 *
	 * @return array<string, mixed>|null
	 */
	public function llms_preview(): ?array {
		if ( ! $this->allowed() ) {
			return null;
		}

		$settings = $this->settings->read( true )['doc'];

		if ( null === $settings ) {
			return null;
		}

		$guide = $this->guide->build( $settings, ( $this->site_name )() );

		return array(
			'state'    => $guide['state'],
			'text'     => $guide['text'],
			'bytes'    => $guide['bytes'],
			'entries'  => $guide['entries'],
			'sections' => $guide['sections'],
			'partial'  => $guide['partial'],
			'file'     => LlmsFile::state(),
			'address'  => self::address( ( $this->home )() ),
			'served'   => 'not_claimed',
			'revision' => $settings->revision(),
		);
	}

	/**
	 * The text of the guide for a download: the very text the endpoint would serve now, or the state word when there is none. The same permission as the preview; the same text.
	 *
	 * @return array{state: string, text: string}|null
	 */
	public function llms_download(): ?array {
		$preview = $this->llms_preview();

		return null === $preview ? null : array(
			'state' => $preview['state'],
			'text'  => $preview['text'],
		);
	}

	/**
	 * Changes the module switch. Switching it on serves nothing and calls nothing: the guide has its own switch and needs a group, and a sample is a call that an administrator starts and consents to.
	 *
	 * @param bool $enabled  The module switch.
	 * @param int  $revision The revision of the settings the caller saw.
	 */
	public function set_enabled( bool $enabled, int $revision ): Result {
		return $this->allowed() ? $this->change( $revision, static fn ( Settings $found ): Settings => $found->with_enabled( $enabled ) ) : new Result( Result::FORBIDDEN );
	}

	/**
	 * Changes the guide: the switch, the title, the summary and the groups (give at least one). A group is an explicit list of posts ("kind": "ids", "ids") or one post type ("kind": "type", "type", "limit"), with a name.
	 *
	 * @param bool|null                    $on       The switch of the guide.
	 * @param mixed                        $title    The title as it was typed, null to leave it.
	 * @param mixed                        $summary  The summary as it was typed, null to leave it.
	 * @param array<array-key, mixed>|null $groups   The groups (an empty list takes them all away), null to leave them.
	 * @param int                          $revision The revision of the settings the caller saw.
	 * @param bool|null                    $enabled  Optional section switch to save atomically with the guide settings; null to leave it unchanged.
	 */
	public function set_llms( ?bool $on, mixed $title, mixed $summary, ?array $groups, int $revision, ?bool $enabled = null ): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		if ( null === $on && null === $title && null === $summary && null === $groups && null === $enabled ) {
			return new Result( Result::INVALID, 'nothing' );
		}

		$now = $this->context->now();

		return $this->change(
			$revision,
			static function ( Settings $found ) use ( $on, $title, $summary, $groups, $enabled, $now ): Settings|string {
				$out = $found;

				if ( null !== $enabled ) {
					$out = $out->with_enabled( $enabled );
				}

				if ( null !== $on ) {
					$out = $out->with_llms_on( $on, $now );
				}

				if ( null !== $title || null !== $summary ) {
					$step = $out->with_text( $title ?? $out->title(), $summary ?? $out->summary() );

					if ( null === $step ) {
						return 'text';
					}

					$out = $step;
				}

				if ( null !== $groups ) {
					$step = $out->with_groups( $groups );

					if ( null === $step ) {
						return 'groups';
					}

					$out = $step;
				}

				return $out;
			}
		);
	}

	/**
	 * Changes the sampling choices: the brand names, the prompts, the ceiling of the tokens of an answer and the days a sample is kept (give at least one). Nothing is sent by this call.
	 *
	 * @param array<array-key, mixed>|null $brands     The brand names, null to leave them.
	 * @param array<array-key, mixed>|null $prompts    The texts of the prompts, null to leave them (a prompt whose text is the same keeps its number).
	 * @param int|null                     $max_tokens The ceiling of the tokens of an answer, null to leave it.
	 * @param int|null                     $retention  The days a sample is kept, null to leave it.
	 * @param int                          $revision   The revision of the settings the caller saw.
	 */
	public function set_sampling( ?array $brands, ?array $prompts, ?int $max_tokens, ?int $retention, int $revision ): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		if ( null === $brands && null === $prompts && null === $max_tokens && null === $retention ) {
			return new Result( Result::INVALID, 'nothing' );
		}

		return $this->change(
			$revision,
			static function ( Settings $found ) use ( $brands, $prompts, $max_tokens, $retention ): Settings|string {
				$out = $found;

				if ( null !== $brands ) {
					$step = $out->with_brands( $brands );

					if ( null === $step ) {
						return 'brands';
					}

					$out = $step;
				}

				if ( null !== $prompts ) {
					$step = $out->with_prompts( $prompts );

					if ( null === $step ) {
						return 'prompts';
					}

					$out = $step;
				}

				if ( null !== $max_tokens || null !== $retention ) {
					$step = $out->with_sampling( $max_tokens ?? $out->max_tokens(), $retention ?? $out->retention() );

					if ( null === $step ) {
						return 'sampling';
					}

					$out = $step;
				}

				return $out;
			}
		);
	}

	/**
	 * The part of the settings that travels to another site: the title, the summary, the groups, the brand names, the texts of the prompts, the ceiling of an answer and the days a sample is kept. Never a switch and never a
	 * preview or a sample. Null when the caller may not look or the settings cannot be read.
	 *
	 * @return array{llms: array{title: string, summary: string, groups: list<array<string, mixed>>}, sampling: array{brands: list<string>, prompts: list<string>, max_tokens: int, retention: int}}|null
	 */
	public function portable(): ?array {
		if ( ! $this->allowed() ) {
			return null;
		}

		$settings = $this->settings->read( true )['doc'];

		if ( null === $settings ) {
			return null;
		}

		return array(
			'llms'     => array(
				'title'   => $settings->title(),
				'summary' => $settings->summary(),
				'groups'  => array_map( static fn ( Group $group ): array => $group->to_array(), $settings->groups() ),
			),
			'sampling' => array(
				'brands'     => $settings->brands(),
				'prompts'    => array_map( static fn ( array $row ): string => $row['text'], $settings->prompts() ),
				'max_tokens' => $settings->max_tokens(),
				'retention'  => $settings->retention(),
			),
		);
	}

	/**
	 * Applies a part that portable() gave (of this site or of another) without switching anything on: a part that is not exactly that shape, or holds a value the settings do not accept, is refused as a whole and
	 * nothing is changed. The guide stays as off or on as it was.
	 *
	 * @param array<array-key, mixed> $part     The part.
	 * @param int                     $revision The revision of the settings the caller saw.
	 */
	public function import( array $part, int $revision ): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		$llms     = $part['llms'] ?? null;
		$sampling = $part['sampling'] ?? null;

		if ( array( 'llms', 'sampling' ) !== array_keys( $part ) || ! is_array( $llms ) || array( 'title', 'summary', 'groups' ) !== array_keys( $llms ) || ! is_array( $sampling ) || array( 'brands', 'prompts', 'max_tokens', 'retention' ) !== array_keys( $sampling ) ) {
			return new Result( Result::INVALID, 'shape' );
		}

		return $this->change(
			$revision,
			static function ( Settings $found ) use ( $llms, $sampling ): Settings|string {
				$out = $found->with_text( $llms['title'], $llms['summary'] );
				$out = null === $out ? null : $out->with_groups( $llms['groups'] );
				$out = null === $out ? null : $out->with_brands( $sampling['brands'] );
				$out = null === $out ? null : $out->with_prompts( $sampling['prompts'] );
				$out = null === $out ? null : $out->with_sampling( $sampling['max_tokens'], $sampling['retention'] );

				return $out ?? 'part';
			}
		);
	}

	/**
	 * The address of the guide at the root of a home address.
	 *
	 * @param string $home The absolute home address.
	 */
	private static function address( string $home ): string {
		return rtrim( $home, '/' ) . '/llms.txt';
	}

	/**
	 * Whether the current person may use the management.
	 */
	private function allowed(): bool {
		return true === ( $this->can_manage )();
	}

	/**
	 * Changes the settings: the change is made on the settings that were read, must be based on the revision the caller saw, and is written by compare-and-swap on the exact stored text with the same pure change made
	 * again on a fresh read when it loses.
	 *
	 * @param int     $revision The revision the caller saw.
	 * @param Closure $make     Takes the settings and returns the new settings, a fixed word that refuses the change (the detail of an INVALID answer), or null for "not valid". It must be pure.
	 *
	 * @phpstan-param Closure(Settings): (Settings|string|null) $make
	 */
	private function change( int $revision, Closure $make ): Result {
		$basis   = $this->settings->read( true );
		$current = $basis['doc'];

		if ( null === $current ) {
			return Store::UNAVAILABLE === $basis['state'] ? new Result( Result::FAILED, 'unavailable' ) : new Result( Result::BLOCKED, $basis['state'] );
		}

		if ( $current->revision() !== $revision ) {
			return new Result( Result::STALE, '', $current->revision() );
		}

		$made = $make( $current );

		if ( is_string( $made ) ) {
			return new Result( Result::INVALID, $made, $current->revision() );
		}

		if ( null === $made ) {
			return new Result( Result::INVALID, 'input', $current->revision() );
		}

		if ( $made->same_choices( $current ) ) {
			return new Result( Result::NOTHING, '', $current->revision() );
		}

		$done = $this->settings->update(
			static function ( Settings $found ) use ( $revision, $make ): ?Settings {
				if ( $found->revision() !== $revision ) {
					return null;
				}

				$out = $make( $found );

				return $out instanceof Settings && ! $out->same_choices( $found ) ? $out->settled( $found ) : null;
			}
		);

		if ( Store::APPLIED !== $done['status'] || null === $done['doc'] ) {
			return match ( $done['status'] ) {
				Store::BLOCKED => new Result( Result::BLOCKED, $done['state'] ),
				Store::FAILED => new Result( Result::FAILED ),
				default => new Result( Result::STALE, '', null === $done['doc'] ? 0 : $done['doc']->revision() ),
			};
		}

		/**
		 * Fires after a change of the AI visibility settings was stored. The guide is built at every request and no copy of it is kept, so nothing has to be dropped for the guide itself; a cache that kept a copy of the
		 * address of the guide drops it here. Only the new revision is passed.
		 *
		 * @param int $revision The revision of the settings that are stored now.
		 */
		do_action( 'magneroseo_ai_visibility_settings_changed', $done['doc']->revision() );

		return new Result( Result::OK, '', $done['doc']->revision() );
	}
}
