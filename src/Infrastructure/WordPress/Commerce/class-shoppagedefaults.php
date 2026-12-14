<?php
/**
 * The default noindex of the shop's own pages, as the shared page defaults.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Commerce;

use Closure;
use MagneroSEO\Domain\Commerce\CommercePrefs;
use MagneroSEO\Domain\Commerce\PageRoles;
use MagneroSEO\Domain\PageDefaults;
use RuntimeException;
use Throwable;

/**
 * Tells the shared indexing policy which stored pages are the cart, checkout or account page of an active shop plugin, when the commerce
 * module is on and the preference of that page's role says noindex (the lowest layer of the indexing contract, see Indexing). Both the head
 * output (ContextFactory) and the sitemaps (PostSource) ask it by the post ID, and the cache of the sitemap lists and of the head
 * resolution carry its signature. In guarded mode (below) a changed preference or a changed shop page is read afresh on every answer; without
 * the guard the shop pages are read once per request (PageIds keeps them), as before.
 *
 * Nothing happens unless the stored preferences are readable and switched on: damaged, newer or disabled preferences answer "no" before any
 * shop function is called, so a module that is off leaves every page exactly as the settings say. The pages come from the active shop
 * plugins' own settings by ID (PageIds: no title, path or content heuristic; an inactive plugin names no page). Construction reads nothing.
 *
 * Guarded mode (an allow closure was given, as the graph of a site does): the page table is read with PageIds::ids_routed() under the same
 * closure, never through the kept IDs, so within the current graph a shop page that changed, or a site that was left, cannot be served from an earlier answer. Both
 * public methods first take ONE shared latch (before the closure, the preferences or a shop function is asked anything; a call from inside
 * them is refused) and need the literal true of the closure before and after the preferences and before and after the table. Unreadable,
 * newer or disabled preferences still answer the module-off result (false, empty) without a shop function, once the closure has said yes. Anything
 * else that is not known (the closure refuses or throws, the preferences closure throws, the table is unknown, a call re-enters, any other error
 * escapes) is one fixed RuntimeException with no previous exception and no detail, never false or empty: an unknown fact is not "no page". Nothing
 * is kept from a failed read, so a later call succeeds once the site is its own again. Without a closure (null) the legacy behaviour is unchanged.
 * The checks are boundaries, not atomicity: what happens inside one preferences read or one compound shop call is not seen.
 */
final class ShopPageDefaults implements PageDefaults {

	/**
	 * The fixed text of the one failure of the guarded mode.
	 */
	private const UNAVAILABLE = 'The shop page defaults are unavailable.';

	/**
	 * Whether a guarded read is running (set before the first question it asks, cleared when it ends).
	 *
	 * @var bool
	 */
	private bool $guarding = false;

	/**
	 * Creates the defaults. Nothing is called here.
	 *
	 * @param Closure      $prefs Called with nothing for the stored preferences, which hold the module switch: CommercePrefsStore::prefs(...), or null when they cannot be read (then there is no default).
	 * @param PageIds      $pages The reader of the shop plugins' special pages.
	 * @param Closure|null $allow Null for the legacy behaviour; otherwise asked each time a result is made (never remembered), the literal true while the graph this object belongs to is the site WordPress is on.
	 *
	 * @phpstan-param Closure(): mixed $prefs
	 * @phpstan-param (Closure(): mixed)|null $allow
	 */
	public function __construct(
		private readonly Closure $prefs,
		private readonly PageIds $pages,
		private readonly ?Closure $allow = null,
	) {
	}

	/**
	 * Whether the page is a cart, checkout or account page whose role is noindex by default under the preferences.
	 *
	 * @param int $post_id The ID of the stored post.
	 *
	 * @throws RuntimeException In guarded mode, with a fixed text, when the answer is not known (see the class).
	 */
	public function noindex( int $post_id ): bool {
		if ( null !== $this->allow ) {
			return $this->guarded_noindex( $post_id, $this->allow );
		}

		$prefs = $this->active();

		return null !== $prefs && PageRoles::default_noindex( $this->pages->role_of( $post_id ), $prefs );
	}

	/**
	 * Empty while no page has such a default (module off, preferences unreadable, a role's default off, no active shop plugin naming the
	 * page); otherwise one hash of the roles that are noindex by default and the IDs of their pages, so that it changes exactly when
	 * noindex() could answer differently for some page.
	 *
	 * @throws RuntimeException In guarded mode, with a fixed text, when the answer is not known (see the class).
	 */
	public function signature(): string {
		if ( null !== $this->allow ) {
			return $this->guarded_signature( $this->allow );
		}

		$prefs = $this->active();

		if ( null === $prefs ) {
			return '';
		}

		$text = '';

		foreach ( $this->pages->ids() as $role => $ids ) {
			if ( array() === $ids || ! PageRoles::default_noindex( $role, $prefs ) ) {
				continue;
			}

			sort( $ids, SORT_NUMERIC );

			$text .= $role . ':' . implode( ',', $ids ) . ';';
		}

		return '' === $text ? '' : 'shop1:' . md5( $text );
	}

	/**
	 * The preferences, only while they can be read and the module is on.
	 */
	private function active(): ?CommercePrefs {
		$prefs = ( $this->prefs )();

		return $prefs instanceof CommercePrefs && $prefs->enabled ? $prefs : null;
	}

	/**
	 * The guarded noindex(): the first role (cart, checkout, account) whose table holds the page, like role_of(), then that role's default.
	 *
	 * @param int     $post_id The ID of the stored post.
	 * @param Closure $allow   The origin closure.
	 *
	 * @phpstan-param Closure(): mixed $allow
	 *
	 * @throws RuntimeException When the answer is not known.
	 */
	private function guarded_noindex( int $post_id, Closure $allow ): bool {
		// An ID that is no page asks no shop function (like role_of()), once the origin and the preferences are proved.
		$facts = $this->guarded_facts( $allow, $post_id > 0 );

		if ( null === $facts['prefs'] || $post_id < 1 ) {
			return false;
		}

		foreach ( $facts['table'] as $role => $pages ) {
			if ( in_array( $post_id, $pages, true ) ) {
				return PageRoles::default_noindex( $role, $facts['prefs'] );
			}
		}

		return false;
	}

	/**
	 * The guarded signature(): the same shop1 recipe as the legacy one, over the guarded table.
	 *
	 * @param Closure $allow The origin closure.
	 *
	 * @phpstan-param Closure(): mixed $allow
	 *
	 * @throws RuntimeException When the answer is not known.
	 */
	private function guarded_signature( Closure $allow ): string {
		$facts = $this->guarded_facts( $allow );

		if ( null === $facts['prefs'] ) {
			return '';
		}

		$text = '';

		foreach ( $facts['table'] as $role => $ids ) {
			if ( array() === $ids || ! PageRoles::default_noindex( $role, $facts['prefs'] ) ) {
				continue;
			}

			sort( $ids, SORT_NUMERIC );

			$text .= $role . ':' . implode( ',', $ids ) . ';';
		}

		return '' === $text ? '' : 'shop1:' . md5( $text );
	}

	/**
	 * The preferences (null while they cannot be read or the module is off, then with an empty table and no shop function called) and the table of the shop pages, read under the shared latch.
	 *
	 * @param Closure $allow      The origin closure.
	 * @param bool    $read_table False when the caller needs no table (then the proved preferences come back with an empty one and no shop function is called).
	 *
	 * @phpstan-param Closure(): mixed $allow
	 *
	 * @return array{prefs: CommercePrefs|null, table: array<string, list<int>>}
	 *
	 * @throws RuntimeException With the fixed text when the closure does not answer the literal true at each boundary, a read throws, the table is unknown or the call re-enters.
	 */
	private function guarded_facts( Closure $allow, bool $read_table = true ): array {
		if ( $this->guarding ) {
			$error = new RuntimeException( self::UNAVAILABLE );

			throw $error;
		}

		// The latch is set before the closure, the preferences or a shop plugin is asked anything.
		$this->guarding = true;

		try {
			if ( ! $this->allowed( $allow ) ) {
				$this->unavailable();
			}

			$prefs = ( $this->prefs )();

			if ( ! $this->allowed( $allow ) ) {
				$this->unavailable();
			}

			if ( ! $prefs instanceof CommercePrefs || ! $prefs->enabled ) {
				return array(
					'prefs' => null,
					'table' => array(),
				);
			}

			if ( ! $read_table ) {
				return array(
					'prefs' => $prefs,
					'table' => array(),
				);
			}

			$table = $this->pages->ids_routed( $allow );

			if ( null === $table || ! $this->allowed( $allow ) ) {
				$this->unavailable();
			}

			return array(
				'prefs' => $prefs,
				'table' => $table,
			);
		} catch ( Throwable ) {
			$this->unavailable();
		} finally {
			$this->guarding = false;
		}
	}

	/**
	 * Asks the origin closure once: true only for its literal true. Every call asks again, because the closure reads live state; whatever it throws goes on to the caller.
	 *
	 * @param Closure $allow The origin closure.
	 *
	 * @phpstan-param Closure(): mixed $allow
	 * @phpstan-impure
	 */
	private function allowed( Closure $allow ): bool {
		return true === $allow();
	}

	/**
	 * Raises the one fixed failure: no previous exception, no input, no environment data.
	 *
	 * @throws RuntimeException Always.
	 */
	private function unavailable(): never {
		$error = new RuntimeException( self::UNAVAILABLE );

		throw $error;
	}
}
