<?php
/**
 * The one door through which a call to the model is made.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\AI;

use Closure;
use MagneroSEO\Domain\AI\Answer;
use MagneroSEO\Domain\AI\Contract;
use MagneroSEO\Domain\AI\Estimate;
use MagneroSEO\Domain\AI\Kind;
use MagneroSEO\Domain\AI\Ledger;
use MagneroSEO\Domain\AI\MessageRequest;
use MagneroSEO\Domain\AI\ModelClient;
use MagneroSEO\Domain\AI\Models;
use MagneroSEO\Domain\AI\Outcome;
use MagneroSEO\Domain\AI\Settings;
use MagneroSEO\Domain\AI\SuggestionRequest;
use MagneroSEO\Domain\Connections\ServiceCredential;
use MagneroSEO\Infrastructure\WordPress\Connections\Context;
use Throwable;

/**
 * Every call to the model of the whole AI family (a suggestion, a sample of the brand) goes through run(), and run() is the only place that lets a request leave the site. It does not ask WHETHER a person consented (the
 * management checked the consent to this very digest and spent it before calling) but it re-checks everything that can change while a call is being made ready, and it accounts for the tokens in a fixed order so that a
 * crash or a timeout can only ever cost the reservation, never hide a spend:
 *
 *  1. The settings are read fresh: the module is on, a model and a stored key are set, both caps are above 0, the model is the one the request was made for, and the key opens and is paired with these settings. Anything else
 *     ends the call here as DISABLED, LOCKED or STALE, with nothing held and nothing sent.
 *  2. The WORST CASE of the call (Payload::ceiling(): every byte of the request a token, the framing and the whole output) is held in the ledger BEFORE anything leaves, by compare-and-swap, so two calls cannot take the
 *     last room. A cap that has no room for it ends the call as BUDGET.
 *  3. The settings and the key are checked again (a person can switch the module off or replace the key between steps); a change releases the hold and ends the call as STALE or DISABLED. The key is PINNED to the
 *     credential that step 1 opened: the binding it was opened for, the encryption key it was opened under and the exact bytes of its row. A key that was replaced meanwhile (even under the same encryption key, which makes
 *     the new pair of settings and store valid) or a row that was written again is NOT the key of this call, and its old secret is never sent.
 *  4. The provider is asked to COUNT the input (free of charge, and a disclosure of the content like the message: the consent covers both). When it cannot, the hold is given back and the costly call is NOT made.
 *     The count never replaces the worst case upwards: a guarded estimate above the worst case (or an input above the context of the model) ends the call as BUDGET and gives the hold back; a lower one lowers the hold to
 *     Estimate::guarded(), which is the count with a margin plus the whole output ceiling.
 *  5. The settings and the pinned key are checked once more, right before the one request that costs tokens.
 *     A request that carries an image is held to more rules, whatever the caller did. What it is comes from the request itself (classified()): a SuggestionRequest of a kind that needs an image, whose content is of that very
 *     kind and carries the image. A request that only CLAIMS such a kind (a plain MessageRequest), a request whose kind is not the kind of its content, an image under a text kind and an image kind without its image are a
 *     mismatch and are never sent. At every one of the checks of steps 1, 3 and 5 the contract of images has to be established, the settings have to allow the images (the choice of its own, never implied by the module
 *     switch) and the caller has to have given its callback (run()'s second argument, which the suggestions give for exactly these requests): no settings choice alone authorizes an image, and no callback fails closed. And at the
 *     checks of steps 3 and 5, which sit IMMEDIATELY before the count and IMMEDIATELY before the message (both disclose the image), the callback is asked, so that the permission of the person, the choice, the content, the digest
 *     and the expiry of the consent are judged again at that very moment; since it reads the object and prepares the image again, the settings, the choice and the pinned key are then judged ONCE MORE before control returns
 *     to the request. The callback answers an empty text to allow; a fixed word, an exception or any other answer closes. It makes no request and no write. A closed check ends the call as in the steps above (the hold is given
 *     back, nothing further is sent); the text and the brand calls have no such rule and are unchanged.
 *  6. The message is requested. Then the hold is ended by what is KNOWN: an answer with usage (a message, a refusal, an incomplete message) is SETTLED with the usage it reported (more than was held is an overrun, counted in
 *     full); an error status, no readable answer, a timeout or a broken connection is UNKNOWN (the hold stays counted and is never given back, never zero, because the provider may have processed and billed it, and a
 *     refused request is not established to be free); a request that was refused before it left (the policy, the key) is RELEASED. If the ledger cannot take the ending, the hold stays reserved and becomes unknown by itself
 *     after Limits::LEASE seconds.
 *
 * Nothing here retries, resends or tries another model: an unknown call is never repeated by itself, and a second call is a second consent. Nothing here reads or stores the request or the key beyond the call, and nothing
 * here logs.
 */
final class Gateway {

	/**
	 * Creates the gateway.
	 *
	 * @param Store       $settings The store of the settings.
	 * @param Store       $ledger   The store of the ledger.
	 * @param KeyStore    $keys     The store of the API key.
	 * @param ModelClient $client   The client of the provider.
	 * @param Context     $context  The time.
	 *
	 * @phpstan-param Store<Settings> $settings
	 * @phpstan-param Store<Ledger> $ledger
	 */
	public function __construct(
		private readonly Store $settings,
		private readonly Store $ledger,
		private readonly KeyStore $keys,
		private readonly ModelClient $client,
		private readonly Context $context,
	) {
	}

	/**
	 * Makes the call of a request: the whole sequence of the class comment.
	 *
	 * @param MessageRequest $request  The request, whose digest a person consented to.
	 * @param Closure|null   $may_send Asked right before each of the two external steps of a request that carries an image: an empty text allows it, a fixed word (or an exception, or any other answer) closes the call. It is optional for a text or brand request and REQUIRED for an image one (null closes that call).
	 *
	 * @phpstan-param (Closure(): string)|null $may_send
	 */
	public function run( MessageRequest $request, ?Closure $may_send = null ): Outcome {
		$read     = $this->settings->read( true );
		$settings = $read['doc'];

		if ( null === $settings ) {
			return new Outcome( Outcome::DISABLED, 'settings_' . $read['state'] );
		}

		$stop = $this->stop( $settings, $request, $may_send );

		if ( null !== $stop ) {
			return $stop;
		}

		$opened = $this->keys->open( $settings );

		if ( '' !== $opened['word'] || null === $opened['credential'] ) {
			return new Outcome( 'key_locked' === $opened['word'] ? Outcome::LOCKED : Outcome::DISABLED, '' === $opened['word'] ? 'key_missing' : $opened['word'] );
		}

		$held = $this->hold( $request->kind(), $request->ceiling(), $settings );

		if ( is_string( $held ) ) {
			return new Outcome( Outcome::BUDGET, $held );
		}

		$stop = $this->recheck( $request, $opened, $held, $may_send );

		if ( null !== $stop ) {
			return $stop;
		}

		$counted = $this->client->count( $request, $opened['credential'] );

		if ( ! $counted->ok() ) {
			$this->end( static fn ( Ledger $found ): ?Ledger => $found->released( $held ) );

			return new Outcome( Outcome::PROVIDER, 'count_' . $counted->word, null, $held );
		}

		$target = Estimate::guarded( $counted->tokens, $request->max_tokens() );

		if ( $target > $request->ceiling() || $counted->tokens > Models::context( $request->model() ) ) {
			$this->end( static fn ( Ledger $found ): ?Ledger => $found->released( $held ) );

			return new Outcome( Outcome::BUDGET, 'over_ceiling', null, $held, 0, $counted->tokens );
		}

		$this->end( static fn ( Ledger $found ): ?Ledger => $found->refined( $held, $target ) );

		$stop = $this->recheck( $request, $opened, $held, $may_send );

		if ( null !== $stop ) {
			return $stop;
		}

		$answer = $this->client->complete( $request, $opened['credential'] );

		$this->settle( $held, $answer );

		if ( Answer::OK === $answer->state ) {
			return new Outcome( Outcome::OK, '', $answer, $held, $target, $counted->tokens );
		}

		return new Outcome( Outcome::PROVIDER, '' !== $answer->word ? $answer->word : $answer->state, $answer, $held, $target, $counted->tokens );
	}

	/**
	 * Whether the settings stand in the way of a call: the outcome that ends it, or null.
	 *
	 * @param Settings       $settings The settings.
	 * @param MessageRequest $request  The request.
	 * @param Closure|null   $may_send The callback of the caller (it has to exist for a request that carries an image).
	 *
	 * @phpstan-param (Closure(): string)|null $may_send
	 */
	private function stop( Settings $settings, MessageRequest $request, ?Closure $may_send ): ?Outcome {
		$word = $settings->blocker();

		if ( '' !== $word ) {
			return new Outcome( Outcome::DISABLED, $word );
		}

		// The image is a disclosure of its own, judged from the trusted request and never from a word of the caller, and independent of the checks the suggestions made.
		$class = self::classified( $request );

		if ( 'mismatch' === $class ) {
			return new Outcome( Outcome::DISABLED, 'request_mismatch' );
		}

		if ( 'image' === $class ) {
			if ( ! Contract::images() ) {
				return new Outcome( Outcome::DISABLED, 'image_unverified' );
			}

			if ( ! $settings->images_enabled() ) {
				return new Outcome( Outcome::DISABLED, 'images_disabled' );
			}

			// No settings choice alone authorizes an image: without the fresh check of the caller nothing leaves.
			if ( null === $may_send ) {
				return new Outcome( Outcome::DISABLED, 'send_unchecked' );
			}
		}

		return $settings->model() === $request->model() ? null : new Outcome( Outcome::STALE, 'model' );
	}

	/**
	 * What kind of call a request is, from the request itself: "image" (a SuggestionRequest of a kind that needs an image, whose content is of that very kind and carries an image), "text" (every request of another kind: a
	 * text suggestion whose content carries no image, and the brand sampling, which is a MessageRequest only) or "mismatch" (anything else: a request that only CLAIMS a kind that needs an image, a request whose kind is not the
	 * kind of its content, an image under a text kind, or an image kind without its image). A mismatch is never sent.
	 *
	 * @param MessageRequest $request The request.
	 */
	private static function classified( MessageRequest $request ): string {
		$needs = Kind::needs_image( $request->kind() );

		if ( ! $request instanceof SuggestionRequest ) {
			return $needs ? 'mismatch' : 'text';
		}

		$content = $request->content();

		if ( $request->kind() !== $content->kind || $needs !== Kind::needs_image( $content->kind ) || $needs !== ( null !== $content->image ) ) {
			return 'mismatch';
		}

		return $needs ? 'image' : 'text';
	}

	/**
	 * Checks the settings and the key again, with a fresh read, while a hold is open; when they no longer allow the call the hold is given back and the outcome that ends the call is returned. The key is PINNED: it has
	 * to be the very credential this call opened (its binding, the encryption key it was opened under and the exact bytes of its row), not merely a key that is valid now (see KeyStore::proves()), so that a key replaced
	 * while the call is being made ready is never used for the request that follows.
	 *
	 * @param MessageRequest $request  The request.
	 * @param array          $opened   What KeyStore::open() answered for this call.
	 * @param int            $call     The call of the ledger that is held.
	 * @param Closure|null   $may_send The callback of the caller, asked last and only for a request that carries an image.
	 *
	 * @phpstan-param array{word: string, credential: ServiceCredential|null, key_id: string, binding: string, raw: string|null} $opened
	 * @phpstan-param (Closure(): string)|null $may_send
	 */
	private function recheck( MessageRequest $request, array $opened, int $call, ?Closure $may_send ): ?Outcome {
		$stop = $this->verified( $request, $opened, $may_send );

		// The callback of the caller reads the object again and prepares the image again (a WordPress lookup that may run hooks and take time), so it may be the very moment something changes. Whatever it allowed is
		// therefore not the last word: the settings, the choice of the images and the pinned key are judged ONCE MORE, immediately before control goes back to the request that discloses the image.
		if ( null === $stop && null !== $may_send && 'image' === self::classified( $request ) ) {
			$stop = self::asked( $may_send ) ?? $this->verified( $request, $opened, $may_send );
		}

		if ( null !== $stop ) {
			$this->end( static fn ( Ledger $found ): ?Ledger => $found->released( $call ) );

			return new Outcome( $stop->status, $stop->word, null, $call );
		}

		return null;
	}

	/**
	 * The fresh read of the settings and the pinned key behind one check: the outcome that closes the call, or null.
	 *
	 * @param MessageRequest $request  The request.
	 * @param array          $opened   What KeyStore::open() answered for this call.
	 * @param Closure|null   $may_send The callback of the caller.
	 *
	 * @phpstan-param array{word: string, credential: ServiceCredential|null, key_id: string, binding: string, raw: string|null} $opened
	 * @phpstan-param (Closure(): string)|null $may_send
	 */
	private function verified( MessageRequest $request, array $opened, ?Closure $may_send ): ?Outcome {
		$fresh = $this->settings->read( true )['doc'];

		if ( null === $fresh ) {
			return new Outcome( Outcome::DISABLED, 'settings_unreadable' );
		}

		$stop = $this->stop( $fresh, $request, $may_send );

		if ( null === $stop && ! $this->keys->proves( $fresh, $opened ) ) {
			$stop = new Outcome( Outcome::STALE, 'key' );
		}

		return $stop;
	}

	/**
	 * Asks the callback of the caller whether the image may leave now: null to go on, else the outcome that ends the call. A fixed word closes it (a lower case word of at most 40 characters; anything else, an answer that
	 * is not text at all included, is "send_denied"), and so does an exception. A person or a choice that is gone ends it as DISABLED, a consent that no longer holds as STALE.
	 *
	 * @param Closure $may_send The callback.
	 *
	 * @phpstan-param Closure(): string $may_send
	 */
	private static function asked( Closure $may_send ): ?Outcome {
		try {
			$word = $may_send();
		} catch ( Throwable ) {
			return new Outcome( Outcome::STALE, 'send_denied' );
		}

		// A callback has no declared type of its answer: only the empty text allows, and anything that is not a fixed word of text closes.
		if ( '' === $word ) {
			return null;
		}

		$word = is_string( $word ) && 1 === preg_match( '/^[a-z][a-z0-9_]{0,39}$/D', $word ) ? $word : 'send_denied';

		return new Outcome( in_array( $word, array( 'forbidden', 'disabled', 'images_disabled', 'settings' ), true ) ? Outcome::DISABLED : Outcome::STALE, $word );
	}

	/**
	 * Holds the tokens of a call in the ledger, by compare-and-swap.
	 *
	 * @param string   $kind     The word of the kind of the call.
	 * @param int      $tokens   The tokens to hold.
	 * @param Settings $settings The settings (the caps).
	 * @return int|string The identifier of the call, or the word of the refusal ("no_budget", "day_cap", "month_cap", "too_small", "full", or "ledger_<outcome>" when the ledger cannot be read or written).
	 */
	private function hold( string $kind, int $tokens, Settings $settings ): int|string {
		$now  = $this->context->now();
		$id   = 0;
		$word = '';
		$done = $this->ledger->update(
			static function ( Ledger $found ) use ( $now, $kind, $tokens, $settings, &$id, &$word ): ?Ledger {
				$made = $found->reserve( $now, $kind, $tokens, $settings->day_cap(), $settings->month_cap() );

				if ( is_string( $made ) ) {
					$id   = 0;
					$word = $made;

					return null;
				}

				$id   = $made['id'];
				$word = '';

				return $made['ledger'];
			}
		);

		if ( Store::APPLIED === $done['status'] && $id > 0 ) {
			return $id;
		}

		return '' !== $word ? $word : 'ledger_' . $done['status'];
	}

	/**
	 * Ends a held call by one step of the ledger (the ledger is written by compare-and-swap, the step is made again on a fresh read when it loses). A step the ledger cannot take is not forced: the hold stays and becomes
	 * unknown by itself after Limits::LEASE seconds.
	 *
	 * @param Closure $step Takes the ledger and returns the next one, or null.
	 *
	 * @phpstan-param Closure(Ledger): (Ledger|null) $step
	 */
	private function end( Closure $step ): bool {
		$done = $this->ledger->update( $step );

		return Store::APPLIED === $done['status'];
	}

	/**
	 * Ends the held call of a message request by what is known of it (see the class comment).
	 *
	 * @param int    $call   The call.
	 * @param Answer $answer The answer.
	 */
	private function settle( int $call, Answer $answer ): void {
		$known = in_array( $answer->state, array( Answer::OK, Answer::REFUSED, Answer::INCOMPLETE ), true );

		if ( $known ) {
			$input  = $answer->input;
			$output = $answer->output;

			$this->end( static fn ( Ledger $found ): ?Ledger => $found->settled( $call, $input, $output ) );

			return;
		}

		if ( Answer::BLOCKED === $answer->state || ( Answer::ERROR === $answer->state && Contract::rejection_releases() ) ) {
			$this->end( static fn ( Ledger $found ): ?Ledger => $found->released( $call ) );

			return;
		}

		$this->end( static fn ( Ledger $found ): ?Ledger => $found->unknown( $call ) );
	}
}
