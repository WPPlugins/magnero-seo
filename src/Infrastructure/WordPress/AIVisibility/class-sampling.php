<?php
/**
 * The brand sampling: preview, consent and run of one prompt, and the samples that were taken.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\AIVisibility;

use Closure;
use MagneroSEO\Domain\AI\Estimate;
use MagneroSEO\Domain\AI\Outcome;
use MagneroSEO\Domain\AI\Result;
use MagneroSEO\Domain\AI\Settings as AiSettings;
use MagneroSEO\Domain\AIVisibility\Limits;
use MagneroSEO\Domain\AIVisibility\Mentions;
use MagneroSEO\Domain\AIVisibility\SampleLabel;
use MagneroSEO\Domain\AIVisibility\SamplePayload;
use MagneroSEO\Domain\AIVisibility\Samples;
use MagneroSEO\Domain\AIVisibility\Settings;
use MagneroSEO\Domain\Text;
use MagneroSEO\Infrastructure\WordPress\AI\Gateway;
use MagneroSEO\Infrastructure\WordPress\AI\Store;
use MagneroSEO\Infrastructure\WordPress\Connections\Context;

/**
 * Brand sampling in the order the product promises, for administrators only (the closure of the code that composes the plugin: the same connections permission that owns the key and the budget), through the SAME
 * consent, budget, key and gateway as every other call of the AI family:
 *
 *  1. preview(): for ONE prompt that an administrator wrote, makes the exact payload (the fixed system text and the prompt, nothing of the site), records a PREVIEW (digests, the worst-case ceiling of the tokens and an
 *     expiry; no text of a prompt) and shows the exact request that would be sent. Nothing leaves the site and nothing is spent. It needs the module to be on and the AI family to be ready (a model, a key, a budget).
 *  2. run(): the person hands back the digest and the ceiling they were shown. The payload is made again from the stored prompt NOW and only a payload with the same digest and ceiling is sent; the preview is SPENT first
 *     (compare-and-swap: one consent pays for one call), then the gateway makes the one call (hold in the ledger, count, lower the hold, message, end the hold by what is known). The answer becomes a SAMPLE: the prompt as it was
 *     sent, the model, the version, the usage, the answer as plain text cut at Limits::ANSWER_CHARS, how many times each brand word occurs in it, and the addresses it named (as text, unverified, never fetched).
 *  3. samples(), forget(), clear(), sweep(): the samples are shown with their model, prompt, version, date, the days they are kept and the label of what a sample is (SampleLabel::MEANING), and can be deleted. The days
 *     are applied when a sample is READ, with the clock and the settings as they are now (a sample past its days is not listed, and a preview past its time is not shown, whether or not anything swept them), and sweep()
 *     removes them from the row on purpose, in one bounded write.
 *
 * What a sample is NOT, said on every sample: it is one answer of one model to one prompt at one time, on a model with no web search in this conversation; it is not search visibility, not a Google position or ranking and
 * not a trend; a brand word that occurs is not a recommendation or an opinion; addresses are what the model reported. There is no job that samples by itself, no schedule, no other provider, no web search, no page that is
 * opened or fetched because an answer named it, and no model that is switched to by itself.
 */
final class Sampling {

	/**
	 * Creates the facade.
	 *
	 * @param Store   $config     The store of the settings of the family.
	 * @param Store   $samples    The store of the previews and the samples.
	 * @param Store   $ai         The store of the settings of the AI family (the model, the key, the budget).
	 * @param Gateway $gateway    The one door to the model.
	 * @param Context $context    The time and the person.
	 * @param Closure $can_manage Returns whether the current person may manage the sampling (the connections permission); anything but true is no.
	 *
	 * @phpstan-param Store<Settings> $config
	 * @phpstan-param Store<Samples> $samples
	 * @phpstan-param Store<AiSettings> $ai
	 * @phpstan-param Closure(): bool $can_manage
	 */
	public function __construct(
		private readonly Store $config,
		private readonly Store $samples,
		private readonly Store $ai,
		private readonly Gateway $gateway,
		private readonly Context $context,
		private readonly Closure $can_manage,
	) {
	}

	/**
	 * Makes the preview of one prompt: the exact payload and the worst-case cost, recorded for a short time. Nothing is sent and nothing is spent.
	 *
	 * @param int $prompt The number of the prompt.
	 */
	public function preview( int $prompt ): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		$now   = $this->context->now();
		$user  = $this->context->user();
		$state = $this->state();

		if ( $state instanceof Result ) {
			return $state;
		}

		$config = $state['config'];
		$ai     = $state['ai'];
		$made   = $this->payload( $prompt, $config, $ai );

		if ( $made instanceof Result ) {
			return $made;
		}

		$days = $config->retention();
		$id   = 0;
		$word = '';
		$done = $this->samples->update(
			static function ( Samples $found ) use ( $made, $prompt, $user, $now, $days, &$id, &$word ): ?Samples {
				$add = $found->swept( $now, $days )->with_preview( $user, $prompt, $made->digest(), $made->ceiling(), $now );

				if ( is_string( $add ) ) {
					$id   = 0;
					$word = $add;

					return null;
				}

				$id   = $add['id'];
				$word = '';

				return $add['doc'];
			}
		);

		if ( Store::APPLIED !== $done['status'] || $id < 1 || null === $done['doc'] ) {
			return new Result( Result::FAILED, '' !== $word ? $word : 'samples_' . $done['status'] );
		}

		$money = Estimate::money( $made->ceiling() - $made->max_tokens(), $made->max_tokens(), $ai );

		return new Result(
			Result::OK,
			'',
			$done['doc']->revision(),
			array(
				'preview'  => $id,
				'prompt'   => $prompt,
				'digest'   => $made->digest(),
				'ceiling'  => $made->ceiling(),
				'expires'  => $now + Limits::PREVIEW_TTL,
				'payload'  => $made->readable(),
				'estimate' => null === $money ? null : array(
					'micro_dollars' => $money,
					'label'         => 'worst_case_estimate_from_typed_prices',
				),
				'meaning'  => SampleLabel::MEANING,
			)
		);
	}

	/**
	 * Sends a previewed prompt: the person consents to the digest and the ceiling they were shown. A changed prompt, model or ceiling, an expired or spent preview, or other numbers than the ones that were shown, send
	 * nothing. One consent pays for one call.
	 *
	 * @param int    $preview The preview.
	 * @param string $digest  The digest the person was shown.
	 * @param int    $ceiling The worst-case tokens the person was shown.
	 */
	public function run( int $preview, string $digest, int $ceiling ): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		$now   = $this->context->now();
		$user  = $this->context->user();
		$state = $this->state();

		if ( $state instanceof Result ) {
			return $state;
		}

		$doc = $this->samples->read( true )['doc'];

		if ( null === $doc ) {
			return new Result( Result::BLOCKED, 'samples' );
		}

		$row = $doc->preview( $preview );

		if ( null === $row ) {
			return new Result( Result::NOT_FOUND, 'preview' );
		}

		if ( $row['user'] !== $user ) {
			return new Result( Result::FORBIDDEN );
		}

		if ( $row['ex'] <= $now || Samples::OPEN !== $row['state'] ) {
			return new Result( Result::CONSENT, Samples::OPEN !== $row['state'] ? 'spent' : 'expired' );
		}

		$made = $this->payload( $row['prompt'], $state['config'], $state['ai'] );

		if ( $made instanceof Result ) {
			return $made;
		}

		if ( $made->digest() !== $row['digest'] || $made->ceiling() !== $row['ceiling'] ) {
			return new Result( Result::STALE, 'changed' );
		}

		if ( $digest !== $row['digest'] || $ceiling !== $row['ceiling'] ) {
			return new Result( Result::CONSENT, 'mismatch' );
		}

		$claimed = $this->samples->update( static fn ( Samples $found ): ?Samples => $found->with_claim( $preview, $user, $now ) );

		if ( Store::APPLIED !== $claimed['status'] ) {
			return new Result( Result::CONSENT, 'spent' );
		}

		return $this->finish( $preview, $row['prompt'], $made, $this->gateway->run( $made ), $state['config'], $user );
	}

	/**
	 * One page of the samples, newest first, with the label of what a sample is and the days they are kept. Null when the caller may not look or the document cannot be read.
	 *
	 * @param int $page The page, from 1.
	 * @return array<string, mixed>|null
	 */
	public function samples( int $page ): ?array {
		if ( ! $this->allowed() ) {
			return null;
		}

		$doc    = $this->samples->read( true )['doc'];
		$config = $this->config->read( true )['doc'];

		if ( null === $doc || null === $config ) {
			return null;
		}

		$user = $this->context->user();
		$now  = $this->context->now();
		$live = $doc->live( $now, $config->retention() );
		$rows = array_reverse( $live->rows() );

		$total = count( $rows );
		$pages = max( 1, (int) ceil( $total / Limits::PAGE_ROWS ) );
		$page  = max( 1, min( $page, $pages ) );
		$open  = array();

		foreach ( array_reverse( $live->previews() ) as $preview ) {
			if ( $preview['user'] === $user && Samples::OPEN === $preview['state'] && $preview['ex'] > $now ) {
				$open[] = array(
					'preview' => $preview['id'],
					'prompt'  => $preview['prompt'],
					'digest'  => $preview['digest'],
					'ceiling' => $preview['ceiling'],
					'expires' => $preview['ex'],
				);
			}
		}

		return array(
			'page'      => $page,
			'pages'     => $pages,
			'total'     => $total,
			'revision'  => $doc->revision(),
			'kept_days' => $config->retention(),
			'meaning'   => SampleLabel::MEANING,
			'rows'      => array_slice( $rows, ( $page - 1 ) * Limits::PAGE_ROWS, Limits::PAGE_ROWS ),
			'previews'  => $open,
		);
	}

	/**
	 * Shows an open preview of the person again: the exact payload made from the stored prompt NOW, its digest, its ceiling and its estimate, so that a person can read what they are about to send. A payload that is not
	 * the one the preview recorded (the prompt, the model or the ceiling changed) is STALE and shows nothing.
	 *
	 * @param int $preview The preview.
	 */
	public function show( int $preview ): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		$state = $this->state();

		if ( $state instanceof Result ) {
			return $state;
		}

		$doc = $this->samples->read( true )['doc'];

		if ( null === $doc ) {
			return new Result( Result::BLOCKED, 'samples' );
		}

		$row = $doc->preview( $preview );

		if ( null === $row ) {
			return new Result( Result::NOT_FOUND, 'preview' );
		}

		if ( $row['user'] !== $this->context->user() ) {
			return new Result( Result::FORBIDDEN );
		}

		if ( Samples::OPEN !== $row['state'] ) {
			return new Result( Result::CONSENT, 'spent' );
		}

		// A preview past its time is not shown, although nothing swept it: the same word as running it.
		if ( $row['ex'] <= $this->context->now() ) {
			return new Result( Result::CONSENT, 'expired' );
		}

		$made = $this->payload( $row['prompt'], $state['config'], $state['ai'] );

		if ( $made instanceof Result ) {
			return $made;
		}

		if ( $made->digest() !== $row['digest'] || $made->ceiling() !== $row['ceiling'] ) {
			return new Result( Result::STALE, 'changed' );
		}

		$money = Estimate::money( $made->ceiling() - $made->max_tokens(), $made->max_tokens(), $state['ai'] );

		return new Result(
			Result::OK,
			'',
			$doc->revision(),
			array(
				'preview'  => $row['id'],
				'prompt'   => $row['prompt'],
				'digest'   => $made->digest(),
				'ceiling'  => $made->ceiling(),
				'expires'  => $row['ex'],
				'payload'  => $made->readable(),
				'estimate' => null === $money ? null : array(
					'micro_dollars' => $money,
					'label'         => 'worst_case_estimate_from_typed_prices',
				),
				'meaning'  => SampleLabel::MEANING,
			)
		);
	}

	/**
	 * Deletes one sample.
	 *
	 * @param int $id The sample.
	 */
	public function forget( int $id ): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		$done = $this->samples->update( static fn ( Samples $found ): ?Samples => $found->without_sample( $id ) );

		return Store::APPLIED === $done['status'] && null !== $done['doc'] ? new Result( Result::OK, '', $done['doc']->revision() ) : new Result( Result::NOT_FOUND, 'sample' );
	}

	/**
	 * Deletes every sample (and every preview that is not running).
	 */
	public function clear(): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		$done = $this->samples->update( static fn ( Samples $found ): ?Samples => $found->cleared() === $found ? null : $found->cleared() );

		if ( Store::BLOCKED === $done['status'] ) {
			return new Result( Result::BLOCKED, $done['state'] );
		}

		return Store::APPLIED === $done['status'] && null !== $done['doc'] ? new Result( Result::OK, '', $done['doc']->revision() ) : new Result( Result::NOTHING );
	}

	/**
	 * Removes what is past its time from the row: the samples older than the days of the settings and the previews that expired. It is called on purpose (nothing here schedules it: no job, no cron, no hook), it is ONE
	 * compare-and-swap write of a document that is bounded in its rows and its bytes, it never calls the provider, and it never drops a preview whose call is running. With nothing to drop it writes nothing and says so. What
	 * is past its time is hidden from every read whether or not this was ever called (see Samples::live()).
	 *
	 * @return Result OK with how many rows of each kind went, NOTHING when there was nothing to drop.
	 */
	public function sweep(): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		$config = $this->config->read( true )['doc'];

		if ( null === $config ) {
			return new Result( Result::BLOCKED, 'settings' );
		}

		$now     = $this->context->now();
		$days    = $config->retention();
		$dropped = array(
			'samples'  => 0,
			'previews' => 0,
		);
		$done    = $this->samples->update(
			static function ( Samples $found ) use ( $now, $days, &$dropped ): ?Samples {
				$next    = $found->swept( $now, $days );
				$dropped = array(
					'samples'  => count( $found->rows() ) - count( $next->rows() ),
					'previews' => count( $found->previews() ) - count( $next->previews() ),
				);

				return $next === $found ? null : $next;
			}
		);

		if ( Store::BLOCKED === $done['status'] ) {
			return new Result( Result::BLOCKED, $done['state'] );
		}

		if ( null === $done['doc'] ) {
			return new Result( Result::FAILED, 'samples_' . $done['status'] );
		}

		if ( Store::APPLIED === $done['status'] ) {
			return new Result( Result::OK, '', $done['doc']->revision(), array( 'dropped' => $dropped ) );
		}

		return Store::UNCHANGED === $done['status'] ? new Result( Result::NOTHING, '', $done['doc']->revision(), array( 'dropped' => $dropped ) ) : new Result( Result::FAILED, 'samples_' . $done['status'] );
	}

	/**
	 * Whether the current person may use the sampling.
	 */
	private function allowed(): bool {
		return true === ( $this->can_manage )();
	}

	/**
	 * The two sets of settings the sampling needs, or the answer that says why it cannot be used now: the settings cannot be read, the module is off, or the AI family is not ready (the word says which).
	 *
	 * @return array{config: Settings, ai: AiSettings}|Result
	 */
	private function state(): array|Result {
		$config = $this->config->read( true )['doc'];
		$ai     = $this->ai->read( true )['doc'];

		if ( null === $config || null === $ai ) {
			return new Result( Result::BLOCKED, 'settings' );
		}

		if ( ! $config->enabled() ) {
			return new Result( Result::DISABLED, 'disabled' );
		}

		if ( '' !== $ai->blocker() ) {
			return new Result( Result::DISABLED, 'ai_' . $ai->blocker() );
		}

		return array(
			'config' => $config,
			'ai'     => $ai,
		);
	}

	/**
	 * The payload of a prompt under the settings as they are, or the answer that says why there is none.
	 *
	 * @param int        $prompt The number of the prompt.
	 * @param Settings   $config The settings of the family.
	 * @param AiSettings $ai     The settings of the AI family.
	 */
	private function payload( int $prompt, Settings $config, AiSettings $ai ): SamplePayload|Result {
		$text = $config->prompt( $prompt );

		if ( null === $text ) {
			return new Result( Result::NOT_FOUND, 'prompt' );
		}

		$made = SamplePayload::make( $text, $ai->model(), $config->max_tokens() );

		return is_string( $made ) ? new Result( Result::INVALID, $made ) : $made;
	}

	/**
	 * Ends a run: an answer becomes a sample and the end of the call is written on the preview; every other end is a fixed word on the preview and in the answer.
	 *
	 * @param int           $preview The preview that paid for the call.
	 * @param int           $prompt  The number of the prompt.
	 * @param SamplePayload $made    The payload that was sent.
	 * @param Outcome       $outcome What the gateway ended in.
	 * @param Settings      $config  The settings of the family.
	 * @param int           $user    The person who consented.
	 */
	private function finish( int $preview, int $prompt, SamplePayload $made, Outcome $outcome, Settings $config, int $user ): Result {
		$now = $this->context->now();

		if ( ! $outcome->ok() || null === $outcome->answer ) {
			$word = self::word( '' !== $outcome->word ? $outcome->word : $outcome->status );

			$this->samples->update( static fn ( Samples $found ): ?Samples => $found->with_result( $preview, null, $word ) );

			return new Result(
				match ( $outcome->status ) {
					Outcome::DISABLED => Result::DISABLED,
					Outcome::LOCKED => Result::LOCKED,
					Outcome::STALE => Result::STALE,
					Outcome::BUDGET => Result::BUDGET,
					default => Result::PROVIDER,
				},
				$word,
				0,
				array(
					'call'     => $outcome->call,
					'reserved' => $outcome->reserved,
				)
			);
		}

		$raw      = $outcome->answer->text;
		$plain    = Text::plain( $raw );
		$cut      = Text::length( $plain ) > Limits::ANSWER_CHARS;
		$answer   = $cut ? mb_substr( $plain, 0, Limits::ANSWER_CHARS, 'UTF-8' ) : $plain;
		$mentions = Mentions::count( $plain, $config->brands() );
		$urls     = Mentions::urls( $raw );
		$row      = Samples::sample_row( $user, $prompt, $made->prompt, $made->model(), $outcome->answer->input, $outcome->answer->output, $outcome->call, $answer, $cut, $mentions, $urls, $now );
		$done     = $this->samples->update( static fn ( Samples $found ): ?Samples => $found->with_result( $preview, $row, '' ) );

		if ( Store::APPLIED !== $done['status'] || null === $done['doc'] ) {
			$this->samples->update( static fn ( Samples $found ): ?Samples => $found->with_result( $preview, null, 'sample_not_stored' ) );

			return new Result( Result::FAILED, 'sample_not_stored', 0, array( 'call' => $outcome->call ) );
		}

		return new Result(
			Result::OK,
			'',
			$done['doc']->revision(),
			array(
				'prompt'  => $prompt,
				'model'   => $made->model(),
				'meaning' => SampleLabel::MEANING,
				'usage'   => $row['usage'],
				'cut'     => $cut,
			)
		);
	}

	/**
	 * A fixed word that is safe to store: lower case letters, digits and underscores, starting with a letter, at most 40 characters.
	 *
	 * @param string $word The word.
	 */
	private static function word( string $word ): string {
		$clean = substr( (string) preg_replace( '/[^a-z0-9_]/', '_', strtolower( $word ) ), 0, 40 );

		return 1 === preg_match( '/^[a-z]/', $clean ) ? $clean : 'failed';
	}
}
