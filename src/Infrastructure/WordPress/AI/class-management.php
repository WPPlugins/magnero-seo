<?php
/**
 * The facade of the settings, the key and the budget of the AI suggestions: every change and every read, for administrators.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\AI;

use Closure;
use MagneroSEO\Domain\AI\Applier;
use MagneroSEO\Domain\AI\Contract;
use MagneroSEO\Domain\AI\Drafts;
use MagneroSEO\Domain\AI\Kind;
use MagneroSEO\Domain\AI\Ledger;
use MagneroSEO\Domain\AI\Limits;
use MagneroSEO\Domain\AI\Models;
use MagneroSEO\Domain\AI\Prompts;
use MagneroSEO\Domain\AI\Result;
use MagneroSEO\Domain\AI\Settings;
use MagneroSEO\Domain\AI\SourceImage;
use MagneroSEO\Domain\AI\VisionImage;
use MagneroSEO\Domain\AI\VisionRequest;
use MagneroSEO\Infrastructure\WordPress\Connections\Context;

/**
 * Everything the screen, the tools and the commands do with the settings, the key and the budget of the AI suggestions goes through this class, so they cannot disagree, and every call of it asks the one permission closure
 * of the code that composes the plugin (the connections permission, which only an administrator holds and no role policy can delegate: the settings decide what leaves the site, and the key is a credential). Nothing is read
 * for a caller who is not allowed.
 *
 *  - Changes carry the revision they were based on and are written by compare-and-swap on the exact stored text: a form opened on an older revision, or a competing write, is STALE and changes nothing. The module switch, the
 *    model (only one of Models), the ceiling of an answer, the post types whose content may be sent, the days a draft is kept, the caps of the budget, the typed prices and the key are separate explicit choices; nothing
 *    switches another on. A new site spends nothing: every cap is 0 (not "unlimited") and no post type is chosen until an administrator says so. After a change that matters to a call (the module, the model, the key) a call
 *    that is being made ready notices it at its next check (the gateway reads the settings fresh).
 *  - The key is write-only. It is typed once, sealed in the credential store and never returned, shown, logged or exported; the screens and tools only say "stored", "not stored" or why the store is locked.
 *  - Reads (the status, the snapshot, the ledger and the portable part) send nothing and call no other server. The numbers of the budget are tokens; the prices are what an administrator typed, and a sum made from them is
 *    an ESTIMATE that may be wrong and is never a limit.
 *
 * Every answer is a Result: a fixed code, a fixed detail word, the revision to base the next change on, and counters and words. It never holds the key, a request, the text of a page or a message of the provider.
 */
final class Management {

	/**
	 * Creates the management.
	 *
	 * @param Store    $settings   The store of the settings.
	 * @param Store    $drafts     The store of the previews, drafts and batches.
	 * @param Store    $ledger     The store of the ledger.
	 * @param KeyStore $keys       The store of the API key.
	 * @param Applier  $applier    The door through which an approved suggestion is written.
	 * @param Context  $context    The time and the person.
	 * @param Closure  $can_manage Returns whether the current person may manage the AI (the connections permission); anything but true is no.
	 *
	 * @phpstan-param Store<Settings> $settings
	 * @phpstan-param Store<Drafts> $drafts
	 * @phpstan-param Store<Ledger> $ledger
	 * @phpstan-param Closure(): bool $can_manage
	 */
	public function __construct(
		private readonly Store $settings,
		private readonly Store $drafts,
		private readonly Store $ledger,
		private readonly KeyStore $keys,
		private readonly Applier $applier,
		private readonly Context $context,
		private readonly Closure $can_manage,
	) {
	}

	/**
	 * Everything a screen or a tool shows of the settings, the key and the budget, or null when the caller may not look.
	 *
	 * @return array<string, mixed>|null
	 */
	public function snapshot(): ?array {
		if ( ! $this->allowed() ) {
			return null;
		}

		$now      = $this->context->now();
		$read     = $this->settings->read( true );
		$settings = $read['doc'];
		$ledger   = $this->ledger->read( true );
		$drafts   = $this->drafts->read( true );
		$options  = array();

		foreach ( Models::ids() as $id ) {
			$options[] = array(
				'id'         => $id,
				'context'    => Models::context( $id ),
				'max_output' => Models::max_output( $id ),
			);
		}

		return array(
			'state'     => $read['state'],
			'enabled'   => null !== $settings && $settings->enabled(),
			'revision'  => null === $settings ? 0 : $settings->revision(),
			'blocker'   => null === $settings ? 'settings_' . $read['state'] : $settings->blocker(),
			'model'     => array(
				'id'      => null === $settings ? '' : $settings->model(),
				'options' => $options,
			),
			'key'       => null === $settings ? null : $this->keys->status( $settings ),
			'answer'    => array(
				'max_tokens' => null === $settings ? Limits::MAX_TOKENS_DEFAULT : $settings->max_tokens(),
				'min'        => Limits::MAX_TOKENS_MIN,
				'max'        => Limits::MAX_TOKENS_MAX,
			),
			'types'     => null === $settings ? array() : $settings->types(),
			'images'    => array(
				'enabled'   => null !== $settings && $settings->images_enabled(),
				'available' => Contract::images(),
			),
			'budget'    => $this->budget_view( $settings, $ledger['doc'], $now ),
			'prices'    => array(
				'input_micro'  => null === $settings ? 0 : $settings->price_in(),
				'output_micro' => null === $settings ? 0 : $settings->price_out(),
				'typed_at'     => null === $settings ? 0 : $settings->priced_at(),
				'meaning'      => 'estimate_only',
			),
			'retention' => null === $settings ? Limits::RETENTION_DEFAULT : $settings->days(),
			'kinds'     => $this->kinds_view( $settings ),
			'drafts'    => null === $drafts['doc'] || null === $settings ? null : $drafts['doc']->live( $now, $settings->days() )->counts(),
			'contract'  => self::contract(),
			'limits'    => self::limits(),
		);
	}

	/**
	 * One page of the calls of the ledger, newest first, or null when the caller may not look or the ledger cannot be read.
	 *
	 * @param int $page The page, from 1.
	 * @return array<string, mixed>|null
	 */
	public function calls( int $page ): ?array {
		if ( ! $this->allowed() ) {
			return null;
		}

		$ledger = $this->ledger->read( true )['doc'];

		if ( null === $ledger ) {
			return null;
		}

		$rows  = array_reverse( $ledger->calls() );
		$total = count( $rows );
		$page  = max( 1, min( $page, max( 1, (int) ceil( $total / Limits::PAGE_ROWS ) ) ) );

		return array(
			'page'     => $page,
			'pages'    => max( 1, (int) ceil( $total / Limits::PAGE_ROWS ) ),
			'total'    => $total,
			'revision' => $ledger->revision(),
			'counts'   => $ledger->counts(),
			'rows'     => array_slice( $rows, ( $page - 1 ) * Limits::PAGE_ROWS, Limits::PAGE_ROWS ),
		);
	}

	/**
	 * Changes the switch, the model, the ceiling of an answer, the post types, the days a draft is kept and the choice of the images (give at least one). Switching the module on sends nothing and spends nothing: a call needs a
	 * model, a key, a post type, a budget and the consent of a person to the exact payload. The images are a separate choice that only an explicit $images sets (it does not imply the module switch and the switch does not imply
	 * it); the old six-argument call keeps the stored choice. The choice is recorded whether or not the contract of images is established in this build (see snapshot(): "available"); nothing is sent because it is recorded.
	 *
	 * @param bool|null         $enabled    The module switch.
	 * @param string|null       $model      The model: an id of the table, or an empty text to take it away.
	 * @param int|null          $max_tokens The ceiling of the tokens of an answer.
	 * @param array<mixed>|null $types      The post types whose content may be sent (a list of at most Limits::TYPES_MAX plain names, an empty list for none).
	 * @param int|null          $retention  The days a draft is kept.
	 * @param int               $revision   The revision of the settings the caller saw.
	 * @param bool|null         $images     Whether the images of attachments may be sent: an explicit choice of its own (null keeps the stored one; the switch of the module never stands for it, and neither does anything else here).
	 */
	public function configure( ?bool $enabled, ?string $model, ?int $max_tokens, ?array $types, ?int $retention, int $revision, ?bool $images = null ): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		if ( null === $enabled && null === $model && null === $max_tokens && null === $types && null === $retention && null === $images ) {
			return new Result( Result::INVALID, 'nothing' );
		}

		$now = $this->context->now();

		return $this->change(
			$revision,
			static function ( Settings $found ) use ( $enabled, $model, $max_tokens, $types, $retention, $images, $now ): Settings|string {
				$out = $found;

				if ( null !== $enabled ) {
					$out = $out->with_enabled( $enabled, $now );
				}

				if ( null !== $images ) {
					$out = $out->with_images( $images );
				}

				if ( null !== $model ) {
					$step = $out->with_model( $model );

					if ( null === $step ) {
						return 'model';
					}

					$out = $step;
				}

				if ( null !== $max_tokens ) {
					$step = $out->with_max_tokens( $max_tokens );

					if ( null === $step ) {
						return 'max_tokens';
					}

					$out = $step;
				}

				if ( null !== $types ) {
					$step = $out->with_types( $types );

					if ( null === $step ) {
						return 'types';
					}

					$out = $step;
				}

				if ( null !== $retention ) {
					$step = $out->with_retention( $retention );

					if ( null === $step ) {
						return 'retention';
					}

					$out = $step;
				}

				return $out;
			}
		);
	}

	/**
	 * Sets the caps of the budget, in tokens: a day and a month, both in UTC. 0 means that nothing may be spent in that window (it is not "unlimited"). The caps are the hard bound of the family.
	 *
	 * @param int $day      The cap of tokens a day.
	 * @param int $month    The cap of tokens a month.
	 * @param int $revision The revision of the settings the caller saw.
	 */
	public function set_budget( int $day, int $month, int $revision ): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		return $this->change(
			$revision,
			static fn ( Settings $found ): Settings|string => $found->with_budget( $day, $month ) ?? 'budget'
		);
	}

	/**
	 * Types the prices of a million input tokens and of a million output tokens in dollars (an empty text or 0 for none). They only make an estimate that is shown as one; they never decide whether a call may be made.
	 *
	 * @param mixed $input    The price of a million input tokens, as a number or as text of digits with at most six decimals.
	 * @param mixed $output   The price of a million output tokens.
	 * @param int   $revision The revision of the settings the caller saw.
	 */
	public function set_prices( mixed $input, mixed $output, int $revision ): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		$now = $this->context->now();

		return $this->change(
			$revision,
			static fn ( Settings $found ): Settings|string => $found->with_prices( $input, $output, $now ) ?? 'prices'
		);
	}

	/**
	 * Stores the API key (the first one, or a new one in place of the old). The key is sealed in the credential store, paired with the settings and never shown again. The module is not switched on by it.
	 *
	 * @param string $secret   The API key, typed by an administrator.
	 * @param int    $revision The revision of the settings the caller saw.
	 */
	public function key_save( #[\SensitiveParameter] string $secret, int $revision ): Result {
		return $this->allowed() ? $this->keys->save( $secret, $revision, $this->context->now() ) : new Result( Result::FORBIDDEN );
	}

	/**
	 * Removes the API key (and switches the module off in the same change).
	 *
	 * @param int $revision The revision of the settings the caller saw.
	 */
	public function key_remove( int $revision ): Result {
		return $this->allowed() ? $this->keys->remove( $revision ) : new Result( Result::FORBIDDEN );
	}

	/**
	 * Deletes a key row that can never be opened again (the encryption key is lost for good, or the row is damaged), after an explicit confirmation.
	 *
	 * @param int  $revision The revision of the settings the caller saw.
	 * @param bool $confirm  Whether the caller confirmed.
	 */
	public function key_discard( int $revision, bool $confirm ): Result {
		return $this->allowed() ? $this->keys->discard( $revision, $confirm ) : new Result( Result::FORBIDDEN );
	}

	/**
	 * The part of the settings that travels to another site: the model, the ceiling of an answer, the post types, the caps and the days a draft is kept. Never a switch, a key, a price, a preview, a draft or the ledger.
	 * Null when the caller may not look or the settings cannot be read.
	 *
	 * @return array{model: string, max_tokens: int, types: list<string>, budget: array{day: int, month: int}, retention: int}|null
	 */
	public function portable(): ?array {
		if ( ! $this->allowed() ) {
			return null;
		}

		$settings = $this->settings->read( true )['doc'];

		return null === $settings ? null : array(
			'model'      => $settings->model(),
			'max_tokens' => $settings->max_tokens(),
			'types'      => $settings->types(),
			'budget'     => array(
				'day'   => $settings->day_cap(),
				'month' => $settings->month_cap(),
			),
			'retention'  => $settings->days(),
		);
	}

	/**
	 * Applies a part that portable() gave (of this site or of another) without switching anything on and without touching the key: a part that is not exactly that shape, or holds a model that is not in the table, is
	 * refused as a whole and nothing is changed.
	 *
	 * @param array<array-key, mixed> $part     The part.
	 * @param int                     $revision The revision of the settings the caller saw.
	 */
	public function import( array $part, int $revision ): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		$budget = $part['budget'] ?? null;

		if ( array( 'model', 'max_tokens', 'types', 'budget', 'retention' ) !== array_keys( $part ) || ! is_array( $budget ) || array( 'day', 'month' ) !== array_keys( $budget ) ) {
			return new Result( Result::INVALID, 'shape' );
		}

		return $this->change(
			$revision,
			static function ( Settings $found ) use ( $part, $budget ): Settings|string {
				$out = $found->with_model( $part['model'] );
				$out = null === $out ? null : $out->with_max_tokens( $part['max_tokens'] );
				$out = null === $out ? null : $out->with_types( $part['types'] );
				$out = null === $out ? null : $out->with_budget( $budget['day'], $budget['month'] );
				$out = null === $out ? null : $out->with_retention( $part['retention'] );

				return $out ?? 'part';
			}
		);
	}

	/**
	 * Whether the current person may use the management.
	 */
	private function allowed(): bool {
		return true === ( $this->can_manage )();
	}

	/**
	 * The budget as a screen shows it: the caps, and for today and this month the numbers of the ledger and the room that is left (in tokens; 0 where a cap is 0).
	 *
	 * @param Settings|null $settings The settings, null when they cannot be read.
	 * @param Ledger|null   $ledger   The ledger, null when it cannot be read.
	 * @param int           $now      The Unix time.
	 * @return array<string, mixed>
	 */
	private function budget_view( ?Settings $settings, ?Ledger $ledger, int $now ): array {
		$view = array(
			'unit'   => 'tokens',
			'ledger' => null !== $ledger,
			'day'    => self::window_view( $ledger, Ledger::day_key( $now ), null === $settings ? 0 : $settings->day_cap(), $now ),
			'month'  => self::window_view( $ledger, Ledger::month_key( $now ), null === $settings ? 0 : $settings->month_cap(), $now ),
		);

		return $view;
	}

	/**
	 * One window of the budget: its key, its cap, what the ledger holds in it and the room that is left. A reservation that nobody ended in time is counted as unknown here, as it will be at the next call.
	 *
	 * @param Ledger|null $ledger The ledger, null when it cannot be read.
	 * @param string      $key    The key of the window.
	 * @param int         $cap    The cap of the window.
	 * @param int         $now    The Unix time.
	 * @return array<string, mixed>
	 */
	private static function window_view( ?Ledger $ledger, string $key, int $cap, int $now ): array {
		$window = null === $ledger ? array(
			'reserved' => 0,
			'spent'    => 0,
			'unknown'  => 0,
			'used'     => 0,
		) : $ledger->expired( $now )->window( $key );

		return array(
			'key'      => $key,
			'cap'      => $cap,
			'reserved' => $window['reserved'],
			'spent'    => $window['spent'],
			'unknown'  => $window['unknown'],
			'used'     => $window['used'],
			'room'     => max( 0, $cap - $window['used'] ),
		);
	}

	/**
	 * What each kind of suggestion is, as a screen or a tool needs it: whether the family can ask for it now and whether an approved one can be written (the answer of the applier, which is the static capability of the
	 * build and not a permission or an eligibility). An image kind is askable only when the build establishes the contract of images AND the settings choose the images; the reason says which one is missing
	 * ("image_unverified" for the build, "images_disabled" for the choice, which is also what an unreadable settings document answers: it fails closed).
	 *
	 * @param Settings|null $settings The settings, null when they cannot be read.
	 * @return list<array{kind: string, askable: bool, reason: string, writable: bool}>
	 */
	private function kinds_view( ?Settings $settings ): array {
		$rows = array();

		foreach ( Kind::all() as $kind ) {
			$reason = '';

			if ( Kind::needs_image( $kind ) ) {
				$reason = ! Contract::images() ? 'image_unverified' : ( null !== $settings && $settings->images_enabled() ? '' : 'images_disabled' );
			}

			$rows[] = array(
				'kind'     => $kind,
				'askable'  => '' === $reason,
				'reason'   => $reason,
				'writable' => $this->applier->can_apply( $kind ),
			);
		}

		return $rows;
	}

	/**
	 * What this build knows about the provider, as plain data (see Contract for the sources and what is not established).
	 *
	 * @return array<string, mixed>
	 */
	private static function contract(): array {
		return array(
			'provider'           => Contract::PROVIDER,
			'host'               => Contract::HOST,
			'version'            => Contract::VERSION,
			'prompts'            => Prompts::VERSION,
			'image_prompts'      => Prompts::IMAGE_VERSION,
			'evidence'           => 'documented_untested',
			'images'             => Contract::images(),
			'rejection_releases' => Contract::rejection_releases(),
		);
	}

	/**
	 * The bounds, for a screen or a tool to show.
	 *
	 * @return array<string, mixed>
	 */
	private static function limits(): array {
		return array(
			'content_chars' => Limits::CONTENT_CHARS,
			'field_chars'   => Limits::FIELD_CHARS,
			'request_bytes' => Limits::REQUEST_BYTES,
			'image'         => array(
				'source_bytes'  => SourceImage::MAX_BYTES,
				'image_bytes'   => VisionImage::MAX_BYTES,
				'image_edge'    => VisionImage::MAX_EDGE,
				'request_bytes' => VisionRequest::BODY_BYTES,
			),
			'timeout'       => Limits::TIMEOUT,
			'preview_ttl'   => Limits::PREVIEW_TTL,
			'batch_items'   => Limits::BATCH_ITEMS,
			'batch_per_run' => Limits::BATCH_PER_RUN,
			'types'         => Limits::TYPES_MAX,
			'cap_max'       => Limits::CAP_MAX,
			'retention'     => array( Limits::RETENTION_MIN, Limits::RETENTION_MAX ),
		);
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

		return new Result( Result::OK, '', $done['doc']->revision() );
	}
}
