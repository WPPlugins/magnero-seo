<?php
/**
 * The events of the site that change what the schema templates make pages print, without any event of the pages.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Schema\Advanced;

use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Domain\Settings;
use Throwable;

/**
 * Three things happen on a site that move the output of the templates of pages that nobody saved, and this class hooks them, on every request and whatever the schema switch says (what is watched is
 * decided by the library and the switch when the event arrives, never by what was hooked):
 *
 *  - set_object_terms: a post got or lost a term (the set of the terms of the taxonomy differs; the same terms again are nothing). When an effective template has a condition on a term of that taxonomy the
 *    post is noted, and at "shutdown" (priority 6, when the post, its meta and its terms are stored and the caches are clean; many sets of one post in one request are one) it is settled against its record
 *    (ModificationTracker::observe()). At most MAX_PENDING different posts wait; reaching it settles them at once, so a long import keeps no more than that in memory. A taxonomy no template depends on
 *    costs one read of the cached library and nothing else.
 *  - pre_delete_term: a term is about to go, with the relationships that carry its posts. When an effective template depends on that very term the posts that have it are read now, a bounded snapshot,
 *    as a task of the propagation (Propagation::announce_terms()); after the deletion nobody could say which posts they were.
 *  - the update (and the first add) of the site settings option: a change of the schema switch is a task of the propagation (Propagation::announce_switch()) that settles the pages that have anything
 *    to print. A write of the settings that leaves the switch as it was is nothing.
 *
 * Nothing here writes a date: every event only notes, or announces a task, or asks the tracker to settle one page. What a callback throws never reaches the request that fired the event.
 */
final class PropagationEvents {

	/**
	 * The most different posts that wait for the settling; reaching it settles them at once.
	 */
	public const MAX_PENDING = 200;

	/**
	 * The posts that wait, by ID.
	 *
	 * @var array<int, true>
	 */
	private array $pending = array();

	/**
	 * Creates the events.
	 *
	 * @param Propagator $propagator The door to the propagation.
	 */
	public function __construct( private readonly Propagator $propagator ) {
	}

	/**
	 * Hooks the events. Hooking again changes nothing.
	 */
	public function register(): void {
		add_action( 'set_object_terms', array( $this, 'terms_set' ), 10, 6 );
		add_action( 'pre_delete_term', array( $this, 'term_deleting' ), 10, 2 );
		add_action( 'update_option_' . OwnedData::OPTION_SETTINGS, array( $this, 'settings_updated' ), 10, 2 );
		add_action( 'add_option_' . OwnedData::OPTION_SETTINGS, array( $this, 'settings_added' ), 10, 2 );
		add_action( 'shutdown', array( $this, 'flush' ), 6 );
	}

	/**
	 * The terms of an object were set: notes a post whose terms of a taxonomy a template depends on changed.
	 *
	 * @param mixed $object_id  The object ID.
	 * @param mixed $terms      The terms as given (not used).
	 * @param mixed $tt_ids     The term taxonomy IDs that were set.
	 * @param mixed $taxonomy   The taxonomy.
	 * @param mixed $append     Whether the terms were added to the existing ones.
	 * @param mixed $old_tt_ids The term taxonomy IDs the object had before.
	 */
	public function terms_set( mixed $object_id = 0, mixed $terms = null, mixed $tt_ids = array(), mixed $taxonomy = '', mixed $append = false, mixed $old_tt_ids = array() ): void {
		unset( $terms );

		if ( ! is_string( $taxonomy ) || '' === $taxonomy || ! is_numeric( $object_id ) || (int) $object_id < 1 ) {
			return;
		}

		$new     = self::ids( $tt_ids );
		$old     = self::ids( $old_tt_ids );
		$changed = array() !== array_diff( $new, $old ) || ( true !== $append && array() !== array_diff( $old, $new ) );

		try {
			if ( ! $changed || ! $this->propagator->watches( $taxonomy ) ) {
				return;
			}

			$id = (int) $object_id;

			if ( ! isset( $this->pending[ $id ] ) && count( $this->pending ) >= self::MAX_PENDING ) {
				$this->flush();
			}

			$this->pending[ $id ] = true;
		} catch ( Throwable ) {
			return;
		}
	}

	/**
	 * A term is about to be deleted.
	 *
	 * @param mixed $term     The term ID.
	 * @param mixed $taxonomy The taxonomy.
	 */
	public function term_deleting( mixed $term = 0, mixed $taxonomy = '' ): void {
		if ( ! is_numeric( $term ) || (int) $term < 1 || ! is_string( $taxonomy ) || '' === $taxonomy ) {
			return;
		}

		try {
			$this->propagator->announce_terms( (int) $term, $taxonomy, time() );
		} catch ( Throwable ) {
			return;
		}
	}

	/**
	 * The site settings were updated: a change of the schema switch is announced.
	 *
	 * @param mixed $old   The settings before.
	 * @param mixed $value The settings after.
	 */
	public function settings_updated( mixed $old = null, mixed $value = null ): void {
		$this->switched( Settings::from_stored( $old )->schema_enabled(), Settings::from_stored( $value )->schema_enabled() );
	}

	/**
	 * The site settings were stored for the first time: a first state other than the default of the switch is announced.
	 *
	 * @param mixed $option The option name (not used).
	 * @param mixed $value  The settings stored.
	 */
	public function settings_added( mixed $option = '', mixed $value = null ): void {
		unset( $option );

		$this->switched( Settings::from_stored( null )->schema_enabled(), Settings::from_stored( $value )->schema_enabled() );
	}

	/**
	 * Settles the posts that wait, one after the other, in the order they were noted. A post whose settling throws never stops the others; at most three rounds are made, so a callback that keeps
	 * setting terms cannot keep the request.
	 */
	public function flush(): void {
		for ( $round = 0; $round < 3 && array() !== $this->pending; ++$round ) {
			$batch         = $this->pending;
			$this->pending = array();

			foreach ( array_keys( $batch ) as $id ) {
				try {
					$this->propagator->settle( $id );
				} catch ( Throwable ) {
					continue;
				}
			}
		}
	}

	/**
	 * How many posts wait to be settled.
	 */
	public function waiting(): int {
		return count( $this->pending );
	}

	/**
	 * Announces a switch of the schema module when its state is not the one it was.
	 *
	 * @param bool $before The state before.
	 * @param bool $after  The state after.
	 */
	private function switched( bool $before, bool $after ): void {
		if ( $before === $after ) {
			return;
		}

		try {
			$this->propagator->announce_switch( $after, time() );
		} catch ( Throwable ) {
			return;
		}
	}

	/**
	 * The whole numbers of a list, without repeats; anything that is not a whole number or a list gives nothing.
	 *
	 * @param mixed $values The list.
	 * @return list<int>
	 */
	private static function ids( mixed $values ): array {
		$ids = array();

		foreach ( is_array( $values ) ? $values : array() as $value ) {
			if ( is_numeric( $value ) ) {
				$ids[ (int) $value ] = (int) $value;
			}
		}

		return array_values( $ids );
	}
}
