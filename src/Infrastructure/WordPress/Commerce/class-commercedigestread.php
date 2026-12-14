<?php
/**
 * The digest of what the Product structured data of one product page states, read only from positively known state.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Commerce;

use Closure;
use MagneroSEO\Domain\Commerce\CommercePrefs;
use MagneroSEO\Domain\Commerce\ProductDigest;
use MagneroSEO\Domain\Commerce\ProductRead;
use MagneroSEO\Domain\Commerce\ProductReadSource;
use MagneroSEO\Domain\Commerce\ProductSchema;
use MagneroSEO\Infrastructure\WordPress\Access\AuthorityContext;
use Throwable;

/**
 * The reader of the modification tracker that tells a known "this page states nothing" from a "this could not be read". It replaces CommerceDigest in the production graph and leaves that class as it is.
 *
 * The answer of of(): a digest text (ProductDigest::of, never empty) for a product whose page states facts; an empty text only for a KNOWN case in which the page prints no Product node (the module, its structured data
 * preference or the schema switch is off, no active shop plugin offers the product, a shop plugin excludes it for a closed reason, or the facts make no node); null for everything else. Null is the one answer for an
 * unknown: a policy that is not positively read, a post type that is not a non-empty text, a source that is not a typed ProductReadSource or whose metadata throws, an UNAVAILABLE read, facts that are missing, a
 * permalink that is not accepted as a page address, a policy whose revision differs when it is read again, a call that arrived while another ran on this instance, a whole origin that no longer holds, and anything that
 * throws. Nothing of a failure (no text, no exception, no status) is returned, stored or logged, and nothing is written.
 *
 * The order. A latch is set before the first thing that leaves this class; an of() that arrives while another runs (from the policy, a source, the shop plugin through the door or an origin callback) answers null and poisons
 * the running call for good, which looks at the poison after every outside call. The latch and the poison are cleared in finally, for the next independent call. The whole cloned origin is proven before and after each outside call:
 * the policy, the metadata of a source, the typed read of a source and the two short monitors below. After a refusal or a throw no later outside work is done.
 *
 * The policy is read first, once. Unknown is null. With the module, the product preference or the schema switch off the candidate is the empty text and neither the post type, a provider nor the permalink is asked. Before ANY known
 * candidate (empty or not) is returned the policy is read again and its revision must be exactly the first one; a policy read for a candidate that is already unknown is not repeated. That means only that the same bytes of the policy rows were
 * observed at the two endpoints: a change away and back between the two reads is unobservable, so there is no proof of continuous stability of the policy and no atomicity of the product itself.
 *
 * The door. The one Functions instance is also the one inside the shop adapters' read_facts(), which monitors it. Nothing here wraps a whole digest or a read_facts() call in a monitor (a nested monitor would make every read unknown).
 * Only the outer get_post_type and get_permalink are each read in their own short monitor, one function per monitor, with the check of this reader. read_facts() owns its own monitor and gets the same check. The monitor sees only the
 * operations of the door, never what a shop plugin does inside them and never a value that lies consistently, and the metadata calls of a source are not calls of the door and are guarded here.
 *
 * Known limits, as everywhere around the context: a switch away and back that happens invisibly inside one outside call, an adapter or a shop plugin that lies consistently, and the policy revision not being a token of the
 * product are not seen here. This class holds no cache, no static state and no telemetry, calls no legacy facts() and no is_available(), and reads no product, name or title beyond the one typed read.
 */
final class CommerceDigestRead {

	/**
	 * The commerce policy reader (it keeps its own origin and latch).
	 *
	 * @var CommercePolicyRead
	 */
	private CommercePolicyRead $policy;

	/**
	 * The shop plugin adapters, in the order that decides which one answers.
	 *
	 * @var array<array-key, mixed>
	 */
	private array $sources;

	/**
	 * The door to the shop plugins: the same instance the adapters use.
	 *
	 * @var Functions
	 */
	private Functions $api;

	/**
	 * This object's own copy of the origin that every outside call is proven against.
	 *
	 * @var AuthorityContext
	 */
	private AuthorityContext $origin;

	/**
	 * Whether a read is running on this instance.
	 *
	 * @var bool
	 */
	private bool $busy = false;

	/**
	 * Whether an of() arrived while the running one was outside of this class. Sticky until the running call ends.
	 *
	 * @var bool
	 */
	private bool $poisoned = false;

	/**
	 * Creates the reader. Observes no environment and does no IO.
	 *
	 * @param CommercePolicyRead $policy  The policy reader; it must work in the same origin.
	 * @param array              $sources The shop plugin adapters; only ProductReadSource objects are readable, any other entry makes the answer unknown.
	 * @param Functions          $api     The door that the adapters use (the very same instance).
	 * @param AuthorityContext   $origin  The origin of every read (a clone is kept).
	 *
	 * @phpstan-param array<array-key, mixed> $sources
	 */
	public function __construct( CommercePolicyRead $policy, array $sources, Functions $api, AuthorityContext $origin ) {
		$this->policy  = $policy;
		$this->sources = $sources;
		$this->api     = $api;
		$this->origin  = clone $origin;
	}

	/**
	 * The reader as a closure over the post ID, for a caller that takes a reader.
	 *
	 * @return Closure(int): (string|null)
	 */
	public function reader(): Closure {
		return fn ( int $post_id ): ?string => $this->of( $post_id );
	}

	/**
	 * The digest of the facts a product page states, an empty text for a known page that states none, null when that is not positively known (see the class comment).
	 *
	 * @param int $post_id The product post ID.
	 */
	public function of( int $post_id ): ?string {
		if ( $this->busy ) {
			$this->poisoned = true;

			return null;
		}

		$this->busy     = true;
		$this->poisoned = false;

		try {
			return $post_id < 1 ? null : $this->resolve( $post_id );
		} catch ( Throwable ) {
			return null;
		} finally {
			$this->busy     = false;
			$this->poisoned = false;
		}
	}

	/**
	 * The two policy reads around the candidate. The latch is already set.
	 *
	 * @param int $post_id The product post ID.
	 *
	 * @phpstan-impure
	 */
	private function resolve( int $post_id ): ?string {
		$first = $this->policy_read();

		if ( null === $first ) {
			return null;
		}

		$candidate = $this->candidate( $post_id, $first );

		if ( null === $candidate ) {
			return null;
		}

		$second = $this->policy_read();

		return null !== $second && $second['revision'] === $first['revision'] ? $candidate : null;
	}

	/**
	 * One read of the policy, fenced by the whole origin, null when it is not positively known or has not the expected shape.
	 *
	 * @return array{schema_enabled: bool, prefs: CommercePrefs, revision: string}|null
	 *
	 * @phpstan-impure
	 */
	private function policy_read(): ?array {
		$read = $this->fenced( fn (): mixed => $this->policy->read() );

		if ( ! $read['ok'] || ! is_array( $read['value'] ) || ! is_string( $read['value']['revision'] ?? null ) || ! is_bool( $read['value']['schema_enabled'] ?? null ) || ! ( $read['value']['prefs'] ?? null ) instanceof CommercePrefs ) {
			return null;
		}

		return $read['value'];
	}

	/**
	 * What the page of the product states under the policy that was read: the digest, the empty text for a known "nothing", null for an unknown.
	 *
	 * @param int                                                                 $post_id The product post ID.
	 * @param array{schema_enabled: bool, prefs: CommercePrefs, revision: string} $policy  The policy as it was read first.
	 *
	 * @phpstan-impure
	 */
	private function candidate( int $post_id, array $policy ): ?string {
		$prefs = $policy['prefs'];

		if ( ! $policy['schema_enabled'] || ! $prefs->enabled || ! $prefs->product_schema ) {
			return '';
		}

		$type = $this->monitored( 'get_post_type', $post_id );

		// A post type that is not a non-empty text is unknown, never a known "not a product".
		if ( ! $type['ok'] || ! is_string( $type['value'] ) || '' === $type['value'] ) {
			return null;
		}

		$allow = fn (): bool => $this->holds();

		foreach ( $this->sources as $source ) {
			if ( ! $source instanceof ProductReadSource ) {
				return null;
			}

			$kind = $this->fenced( static fn (): mixed => $source->post_type() );

			if ( ! $kind['ok'] || ! is_string( $kind['value'] ) || '' === $kind['value'] ) {
				return null;
			}

			if ( $kind['value'] !== $type['value'] ) {
				continue;
			}

			$read = $this->fenced( static fn (): mixed => $source->read_facts( $post_id, $prefs->include_reviews, $allow ) );

			if ( ! $read['ok'] || ! $read['value'] instanceof ProductRead ) {
				return null;
			}

			$outcome = $read['value'];

			if ( ProductRead::EXCLUDED === $outcome->status ) {
				// A shop plugin that is not there is skipped (the next adapter may own the post type); every other closed reason is a known "nothing".
				if ( 'provider_missing' === $outcome->reason ) {
					continue;
				}

				return '';
			}

			if ( ProductRead::KNOWN !== $outcome->status || null === $outcome->facts ) {
				return null;
			}

			$link = $this->monitored( 'get_permalink', $post_id );

			// An address that is not accepted as the page of a product is unknown, never "no node".
			if ( ! $link['ok'] || ! is_string( $link['value'] ) || null === ProductSchema::id( $link['value'] ) ) {
				return null;
			}

			if ( null === ProductSchema::node( $outcome->facts, $link['value'], $prefs->include_reviews )['node'] ) {
				return '';
			}

			$digest = ProductDigest::of( $outcome->facts, $prefs->include_reviews );

			return '' === $digest ? null : $digest;
		}

		// Every adapter was readable and none offers this product.
		return '';
	}

	/**
	 * One function of the door under its own short monitor, fenced by the whole origin. Never wraps a source read.
	 *
	 * @param string $function The name of the function.
	 * @param int    $post_id  The product post ID.
	 * @return array{ok: bool, value: mixed}
	 *
	 * @phpstan-impure
	 */
	private function monitored( string $function, int $post_id ): array {
		return $this->fenced(
			function () use ( $function, $post_id ): mixed {
				$observed = $this->api->monitor( fn (): mixed => $this->api->call( $function, array( $post_id ) ), fn (): bool => $this->holds() );

				return true === $observed['known'] ? $observed['value'] : null;
			}
		);
	}

	/**
	 * One outside call with the whole origin proven before and after it. A refusal, a poison or a throw is not ok, and the caller does no later outside work.
	 *
	 * @param Closure $outside The outside call.
	 * @return array{ok: bool, value: mixed}
	 *
	 * @phpstan-impure
	 */
	private function fenced( Closure $outside ): array {
		$failed = array(
			'ok'    => false,
			'value' => null,
		);

		if ( ! $this->holds() ) {
			return $failed;
		}

		try {
			$value = $outside();
		} catch ( Throwable ) {
			return $failed;
		}

		if ( ! $this->holds() ) {
			return $failed;
		}

		return array(
			'ok'    => true,
			'value' => $value,
		);
	}

	/**
	 * Whether the whole cloned origin holds now and no of() arrived meanwhile. Any Throwable is "no".
	 *
	 * @phpstan-impure
	 */
	private function holds(): bool {
		if ( $this->poisoned ) {
			return false;
		}

		try {
			return $this->origin_holds_unpoisoned();
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Whether the origin holds and no of() arrived while it was asked. The flag is set by a re-entering call during the outside call, so it is read only after that call returned.
	 *
	 * @phpstan-impure
	 */
	private function origin_holds_unpoisoned(): bool {
		return $this->origin->holds() && ! $this->poisoned;
	}
}
