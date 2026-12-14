<?php
/**
 * Makes the snapshot of the language of one operation, once.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Multilingual;

use MagneroSEO\Domain\Multilingual\Identity;
use MagneroSEO\Domain\Multilingual\Snapshot;
use MagneroSEO\Domain\Multilingual\State;
use MagneroSEO\Infrastructure\WordPress\ObjectFacts;
use WP_Post;
use WP_Query;
use WP_Term;

/**
 * The one door through which the head, the projections and the diagnostics ask the language of an object or a query, and the only place that turns the answers into a Snapshot. Every call is a
 * new operation: nothing is kept between two calls (no memo of an identity, no state of a request), so a language that changed, or a provider that failed, between two operations is seen by the
 * second one and never changes the first one's snapshot. Inside one operation the snapshot is read once and used for the cache part, the locale and the context alike (see Snapshot).
 *
 * The order is fixed and every step before a provider is a probe or a gate, never a provider call:
 *
 *  1. the layer must be active (a provider state: LanguageService::state(), preferences and probes only). When it is not (off, no provider, conflict, unavailable) the answer is null and nothing
 *     else happens: no provider call, no lookup of the object of the query, no read of a post. A null snapshot is a captured "inactive" result that a consumer must not resolve again;
 *  2. the object must be one a language can be asked for: only a WP_Post or a WP_Term, anything else (a user, a post type, nothing, any other value) is the marker "none" and no call;
 *  3. its identifiers must be real (a post ID, a term ID, a term taxonomy ID and a taxonomy slug): otherwise the object is UNRESOLVED and no call is made;
 *  4. a post must pass the native gate of visibility (ObjectFacts::visibility(): published and not password protected). A post that does not is the marker "restricted" and NEITHER the object
 *     NOR the request is asked, unless the caller says it is allowed to ask (a preview that proved the right to edit): the helper grants nothing, it only obeys the caller's explicit word;
 *  5. only then the provider is asked: for a post by its post ID; for a term with the three identifiers, each in its own place (term ID, term taxonomy ID, taxonomy slug), so a provider that
 *     wants one of them never gets another;
 *  6. a query then also asks for the language of the request, after the object (at most two calls for Polylang and one for WPML each).
 *
 * A language is never inferred: a locale is the one a provider named for that very object. Nothing is written, scheduled or switched, and no global (the main query, the current language) is
 * changed: WordPress is only read.
 */
final class ContextLanguage {

	/**
	 * Creates the helper.
	 *
	 * @param LanguageService $language The multilingual layer.
	 */
	public function __construct( private readonly LanguageService $language ) {
	}

	/**
	 * Whether the layer is active now: a provider state (preferences and probes only, never a provider call).
	 */
	public function active(): bool {
		return State::is_provider( $this->language->state() );
	}

	/**
	 * The snapshot for an object, or null when the layer is not active.
	 *
	 * @param mixed $subject            The object: a WP_Post or a WP_Term get a language; anything else is "none".
	 * @param bool  $restricted_allowed Whether a post that did not pass the gate of visibility may be asked about (only a caller that already proved the right to see it says yes).
	 */
	public function snapshot_for_object( mixed $subject, bool $restricted_allowed = false ): ?Snapshot {
		$state = $this->language->state();

		if ( ! State::is_provider( $state ) ) {
			return null;
		}

		$identity = $this->object_identity( $state, $subject, $restricted_allowed );

		if ( false === $identity ) {
			return Snapshot::restricted();
		}

		if ( null === $identity ) {
			return Snapshot::none();
		}

		return Identity::INACTIVE === $identity->kind ? null : Snapshot::of_object( $identity );
	}

	/**
	 * The snapshot for the main query of a request, or null when the layer is not active. A restricted post ends the operation at once: neither the object nor the request is asked.
	 *
	 * @param WP_Query $query The query.
	 */
	public function snapshot_for_query( WP_Query $query ): ?Snapshot {
		$state = $this->language->state();

		if ( ! State::is_provider( $state ) ) {
			return null;
		}

		return $this->request_snapshot( $state, $query->get_queried_object() );
	}

	/**
	 * The snapshot for the object a request describes, or null when the layer is not active. It is the same operation as snapshot_for_query() (the object, then the request, at most four provider
	 * calls; a restricted post ends it with no provider call at all), for a caller that has already settled the stored object the page is about (the context factory reads the post or the term through
	 * the WordPress cache, never the raw object of the query, which can predate a later save). Nothing but null (no object: an archive, a home page) or a WP_Post or WP_Term is asked about.
	 *
	 * @param mixed $subject The stored object of the page, null when the page has none.
	 */
	public function snapshot_for_request_object( mixed $subject ): ?Snapshot {
		$state = $this->language->state();

		if ( ! State::is_provider( $state ) ) {
			return null;
		}

		return $this->request_snapshot( $state, $subject );
	}

	/**
	 * The object then the request, for an active layer (checked by the caller).
	 *
	 * @param string $state   The provider state.
	 * @param mixed  $subject The object of the page.
	 */
	private function request_snapshot( string $state, mixed $subject ): ?Snapshot {
		$identity = $this->object_identity( $state, $subject, false );

		if ( false === $identity ) {
			return Snapshot::restricted();
		}

		// The layer went inactive between the probe and the answer: the operation has no snapshot, and the request is not asked.
		if ( null !== $identity && Identity::INACTIVE === $identity->kind ) {
			return null;
		}

		$request = $this->language->request();

		if ( Identity::INACTIVE === $request->kind ) {
			return null;
		}

		return null === $identity ? Snapshot::none( $request ) : Snapshot::of_object( $identity, $request );
	}

	/**
	 * The common values of a context with the locale of the snapshot, and nothing else changed. Without a snapshot (the layer is not active) they are returned as they are. No provider is asked.
	 *
	 * @param array<string, mixed> $common   The common values (site title, locale, site visibility).
	 * @param Snapshot|null        $snapshot The snapshot of the operation, null for none.
	 * @return array<string, mixed>
	 */
	public function common( array $common, ?Snapshot $snapshot ): array {
		if ( null === $snapshot || ! array_key_exists( 'locale', $common ) ) {
			return $common;
		}

		$common['locale'] = $snapshot->locale( is_string( $common['locale'] ) ? $common['locale'] : '' );

		return $common;
	}

	/**
	 * The identity of an object: the answer of the provider, false when the object is restricted (nothing is asked), null when no language is asked for it.
	 *
	 * @param string $state              The provider state (checked by the caller).
	 * @param mixed  $subject            The object.
	 * @param bool   $restricted_allowed Whether a restricted post may be asked about.
	 */
	private function object_identity( string $state, mixed $subject, bool $restricted_allowed ): Identity|false|null {
		if ( $subject instanceof WP_Post ) {
			$id = (int) $subject->ID;

			if ( $id < 1 ) {
				return Identity::unresolved( $state );
			}

			if ( ! $restricted_allowed && ObjectFacts::visibility( $subject )['restricted'] ) {
				return false;
			}

			return $this->language->post( $id );
		}

		if ( $subject instanceof WP_Term ) {
			$term_id          = (int) $subject->term_id;
			$term_taxonomy_id = (int) $subject->term_taxonomy_id;
			$taxonomy         = (string) $subject->taxonomy;

			if ( $term_id < 1 || $term_taxonomy_id < 1 || '' === $taxonomy ) {
				return Identity::unresolved( $state );
			}

			return $this->language->term( $term_id, $term_taxonomy_id, $taxonomy );
		}

		return null;
	}
}
