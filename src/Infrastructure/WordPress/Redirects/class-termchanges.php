<?php
/**
 * The hooks of the terms: tells the automatic redirects that a public term changed its address, and that a term is gone.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Redirects;

use Throwable;

/**
 * Three callbacks, hooked by register() only while the redirect module is on (the module calls it): edit_terms (the term is about to be updated, so its
 * address is still the old one), edited_term (the term was updated and the caches are clean, so its address is the new one) and pre_delete_term.
 * A term is followed only when its taxonomy is viewable (is_taxonomy_viewable) and only when both addresses are known exactly, that is, they were both read
 * from WordPress for the very same term, one before and one after its own update. That is the whole rule of the terms: nothing else is guessed.
 *
 * What it does not follow: the addresses of the children of a term whose path changed because the path of the term changed (the old addresses of the
 * children are not read, so they are not known), a term that is merged or moved by another plugin without an update of the term, and a taxonomy that is not
 * viewable. Those stay for the 404 log, where an address that was left without a redirect shows up as a 404.
 * Nothing here throws into a term update.
 */
final class TermChanges {

	/**
	 * The most addresses kept between the two callbacks of one request.
	 */
	private const MAX_PENDING = 20;

	/**
	 * The address a term had just before its own update, by "taxonomy:id".
	 *
	 * @var array<string, string>
	 */
	private array $before = array();

	/**
	 * Creates the hooks.
	 *
	 * @param AutoRedirects $auto The automatic redirects.
	 */
	public function __construct( private readonly AutoRedirects $auto ) {
	}

	/**
	 * Hooks the three callbacks.
	 */
	public function register(): void {
		add_action( 'edit_terms', array( $this, 'on_editing' ), 10, 2 );
		add_action( 'edited_term', array( $this, 'on_edited' ), 20, 3 );
		add_action( 'pre_delete_term', array( $this, 'on_deleting' ), 10, 1 );
	}

	/**
	 * A term is about to be updated: remembers the address it has now, for the length of the request.
	 *
	 * @param mixed $term_id  The id of the term.
	 * @param mixed $taxonomy The name of its taxonomy.
	 */
	public function on_editing( mixed $term_id, mixed $taxonomy ): void {
		if ( ! is_int( $term_id ) || ! is_string( $taxonomy ) || ! is_taxonomy_viewable( $taxonomy ) ) {
			return;
		}

		try {
			if ( ! $this->auto->follows( LedgerStore::KIND_TERM ) ) {
				return;
			}

			$link = get_term_link( $term_id, $taxonomy );
		} catch ( Throwable ) {
			return;
		}

		if ( ! is_string( $link ) ) {
			return;
		}

		if ( count( $this->before ) >= self::MAX_PENDING ) {
			$this->before = array();
		}

		$this->before[ $taxonomy . ':' . $term_id ] = $link;
	}

	/**
	 * A term was updated: hands over the address it had and the address it has.
	 *
	 * @param mixed $term_id  The id of the term.
	 * @param mixed $tt_id    The id of its term taxonomy row.
	 * @param mixed $taxonomy The name of its taxonomy.
	 */
	public function on_edited( mixed $term_id, mixed $tt_id, mixed $taxonomy ): void {
		if ( ! is_int( $term_id ) || ! is_string( $taxonomy ) ) {
			return;
		}

		$key = $taxonomy . ':' . $term_id;

		if ( ! isset( $this->before[ $key ] ) ) {
			return;
		}

		$old = $this->before[ $key ];

		unset( $this->before[ $key ] );

		try {
			$new = get_term_link( $term_id, $taxonomy );

			if ( is_string( $new ) ) {
				$this->auto->handle( LedgerStore::KIND_TERM, $term_id, $old, $new );
			}
		} catch ( Throwable ) {
			// An update of a term is never failed by the automatic redirects.
			return;
		}
	}

	/**
	 * A term is about to be deleted: the rules that were made for it go with it.
	 *
	 * @param mixed $term_id The id of the term.
	 */
	public function on_deleting( mixed $term_id ): void {
		if ( ! is_int( $term_id ) ) {
			return;
		}

		try {
			$this->auto->forget( LedgerStore::KIND_TERM, $term_id );
		} catch ( Throwable ) {
			return;
		}
	}
}
