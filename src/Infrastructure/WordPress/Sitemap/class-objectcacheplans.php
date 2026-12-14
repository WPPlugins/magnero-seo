<?php
/**
 * The WordPress object cache as the bounded keeper of the windows of the sitemap sources.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Sitemap;

use Closure;
use MagneroSEO\Domain\CacheSignature;
use MagneroSEO\Domain\PageDefaults;
use MagneroSEO\Domain\Sitemap\PlanRecord;
use MagneroSEO\Domain\Sitemap\PlanStore;
use MagneroSEO\Infrastructure\WordPress\Access\AuthorityContext;
use MagneroSEO\Infrastructure\WordPress\MetaRepository;
use RuntimeException;
use Throwable;

/**
 * Keeps the windows of a sitemap source (PlanRecord: a few numbers per child file, never an entry or an address) in the object
 * cache of WordPress, in a group of its own, so that with a persistent object cache a sitemap request does not walk a whole
 * source again, and without one (the default of WordPress: the cache lives for one request) nothing is kept longer than the
 * request and nothing changes. Nothing is written to the database: no option, transient, post meta, table, file or cron event,
 * so there is nothing to uninstall and nothing that outlives the object cache; a flushed cache is a miss.
 *
 * Bounded: a record holds at most PlanRecord::MAX_WINDOWS windows (larger lists are not kept), the lifetime of every record is
 * LIFETIME seconds, and there is one record per source and scope. A record that is not exactly valid is a miss.
 *
 * When a kept list stops being used. The name of a record is made of the source key, the scope the caller gave (its home address,
 * its form of addresses and its settings) and the signature of everything outside the sitemap that decides what a source lists, so
 * a record of an older state is never found, it just expires. The signature holds: this site and the version of the format and of
 * the product; the home address, the permalink structure, the hash of the rewrite rules (a post type or taxonomy that changed its
 * slug), the front page and posts page, the category and tag bases, the uploads address, the theme and the hash of the active plugins;
 * whether the site is public; the signature of the page defaults that optional modules know (PageDefaults: the cart, checkout and account
 * pages of an active shop plugin whose preference says noindex, so a changed preference or a changed shop page is a miss, while a module that
 * is off gives the same signature as one that is absent); the three generations that WordPress itself moves for every post, term and user write (the "last
 * changed" of the "posts", "terms" and "users" caches: a post saved, published, trashed or deleted, its terms or its attachments
 * changed, a term created, edited or deleted, a user created, changed or deleted), and a generation of the product's own, which
 * this class moves for the stored choices that decide a list: the per post and per term document of the product ("noindex", a
 * custom canonical), a featured image, the modification record of a post (the date of its entry, ModificationStore) and the
 * capabilities of a user. register() hooks those meta actions; it is called only
 * while the sitemap module is on, and the hooks answer after a key comparison and touch nothing else. forget() moves the same
 * generation, which is what the caller does when a window that was kept turns out not to be the planned one, and what the
 * modification tracker does (a base service, so also while the sitemap is off) after every record it wrote: the record is
 * replaced by a compare-and-swap on the exact row, which fires no meta action of WordPress, so that write announces itself.
 *
 * Conservative on purpose: WordPress moves its generations more often than the sitemap changes. wp-includes/default-filters.php
 * hooks wp_cache_set_posts_last_changed(), wp_cache_set_terms_last_changed() and wp_cache_set_users_last_changed() on the added,
 * updated and deleted actions of post, term and user meta of EVERY key (and the users one on the role actions), so a view counter,
 * an edit lock, a session token or a nickname is a miss too. The product does not try to tell those keys apart: that would mean
 * leaving the generation of WordPress out and trusting a list of hooks, where one missing hook is a stale sitemap. The two
 * generations stay separate: the one of the product moves only for its own three events, and moves for them whether or not
 * WordPress moved its own for the same write (so they stay a miss where another plugin removed the core hooks); a write of
 * another key is a miss only because WordPress moved a generation, never because the product did, and where WordPress does not
 * move one it is a hit. The cost is that, on a site that writes post, term or user meta all the time, the kept lists are used
 * less; a record lives an hour at most in any case.
 *
 * Honest limits: this is a cache of metadata, not a snapshot. A change that no hook of WordPress announces (a direct database
 * write, a filter another plugin turned on or off) is only seen when a record expires or the content generations move; the
 * renderer refuses a window that no longer matches, which makes the caller forget and walk again, never serve a wrong file. Any
 * post write moves the shared "posts" generation (comments counts included), so on a site that writes posts constantly the kept
 * lists are used less. No object cache driver is assumed: the calls are the plain wp_cache_get(), wp_cache_set() and
 * wp_cache_get_last_changed() of WordPress, and the group is not flushed, deleted or marked non-persistent here.
 *
 * Pinned to a site. A keeper made with an origin (an AuthorityContext: the database object itself, the blog, the table names and the prefix of one site) keeps a clone of it and reads no environment when it is made.
 * windows(), remember() and forget() then set an instance latch before anything outside is asked, so a call that comes back into the keeper while it works (a getter, a filter, a cache driver, the facts) gets
 * a miss or does nothing, and the latch is released when the call ends, whatever way. The complete origin is proven before and after each explicit outside operation (the facts, every cache read and write,
 * the generation of a text and each "last changed" of WordPress) and once more before decoded windows are handed out; the first operation that finds the origin gone ends the call as a miss (or no write) and no
 * later cache operation is made, and a generation is never made from a read that was already refused. A retained keeper works again only when its own site is back; an origin that could not be captured never
 * works. The record name then also holds the captured blog, the options, users and user meta tables and the prefix (names only, never an object identity), so two sites that one install names alike but
 * stores apart do not share a record. The capabilities hook of a pinned keeper moves the generation only for the exact capabilities key of this origin (its prefix and "capabilities"); only a keeper without an
 * origin keeps the older rule of any key that ends in it. Limits, stated and not hidden: a driver or a getter is code that can do anything, an effect that was done inside a call (a record already written)
 * is not undone, a switch away and back inside one call is not seen, and a meta action that arrives while the keeper is busy is not an invalidation.
 */
final class ObjectCachePlans implements PlanStore {

	/**
	 * The cache group of the records and of the generation.
	 */
	public const GROUP = 'magnero-seo-sitemap';

	/**
	 * The lifetime of a record, in seconds (one hour).
	 */
	public const LIFETIME = 3600;

	/**
	 * The version of the layout of the signature and of the names; changing it makes every older record a miss.
	 */
	private const FORMAT = 1;

	/**
	 * The name of the generation of the product in the group.
	 */
	private const GENERATION = 'generation';

	/**
	 * The post meta key that only a change of the featured image moves (the image list of an entry).
	 */
	private const THUMBNAIL = '_thumbnail_id';

	/**
	 * The end of the meta key that holds the capabilities of a user of a site.
	 */
	private const CAPABILITIES = 'capabilities';

	/**
	 * The text of the one refusal of a pinned keeper (nothing of the site is in it).
	 */
	private const REFUSED = 'The sitemap plan cache is not in the site it was made for.';

	/**
	 * The captured site this keeper is pinned to, null for the older keeper without an origin.
	 *
	 * @var AuthorityContext|null
	 */
	private readonly ?AuthorityContext $origin;

	/**
	 * Whether a pinned operation of this instance is running (the early latch of windows(), remember(), forget() and of the capabilities check).
	 *
	 * @var bool
	 */
	private bool $busy = false;

	/**
	 * Creates the keeper. Nothing is read from the environment: the origin, when there is one, is only cloned.
	 *
	 * @param Closure               $facts  Called with nothing for the facts of the site outside the sitemap sources (see site_facts()): an array of names to null, bool, int or short string values.
	 * @param AuthorityContext|null $origin The site the keeper is pinned to, null for the keeper that asks no origin and keeps its older behaviour.
	 *
	 * @phpstan-param Closure(): mixed $facts What the closure answers is not trusted: a pinned keeper refuses an answer that is not an array.
	 */
	public function __construct( private readonly Closure $facts, ?AuthorityContext $origin = null ) {
		$this->origin = null === $origin ? null : clone $origin;
	}

	/**
	 * The keeper of this site, with the facts of WordPress as they are at each call. Given an origin, each native lookup of the facts and the signature of the page defaults are proven inside that origin, and the
	 * keeper itself is pinned to it.
	 *
	 * @param PageDefaults|null     $defaults The page defaults of the optional modules whose signature is one of the facts, null for none.
	 * @param AuthorityContext|null $origin   The captured site the keeper works in, null for the older keeper that is not pinned.
	 */
	public static function for_site( ?PageDefaults $defaults = null, ?AuthorityContext $origin = null ): self {
		$fence = null === $origin ? null : clone $origin;

		return new self( static fn (): array => array_merge( self::site_facts( $fence ), array( 'page_defaults' => self::defaults_signature( $fence, $defaults ) ) ), $origin );
	}

	/**
	 * Hooks the meta actions that move the generation of the product. Hooking them again changes nothing.
	 */
	public function register(): void {
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta', 'added_term_meta', 'updated_term_meta', 'deleted_term_meta' ) as $hook ) {
			add_action( $hook, array( $this, 'meta_changed' ), 10, 3 );
		}

		foreach ( array( 'added_user_meta', 'updated_user_meta', 'deleted_user_meta' ) as $hook ) {
			add_action( $hook, array( $this, 'user_meta_changed' ), 10, 3 );
		}
	}

	/**
	 * The meta action of a post or a term: moves the generation when the key is the product's own document, a featured image or
	 * the modification record of a post (the date of an entry).
	 *
	 * @param mixed $meta_id   The ID of the meta row or rows (not looked at).
	 * @param mixed $object_id The ID of the post or term (not looked at).
	 * @param mixed $meta_key  The meta key.
	 */
	public function meta_changed( mixed $meta_id = 0, mixed $object_id = 0, mixed $meta_key = '' ): void {
		unset( $meta_id, $object_id );

		if ( MetaRepository::KEY === $meta_key || self::THUMBNAIL === $meta_key || ModificationStore::KEY === $meta_key ) {
			$this->forget();
		}
	}

	/**
	 * The meta action of a user: moves the generation when the key is the capabilities of a site (they decide who may be listed). A pinned keeper accepts only the capabilities key of its own site (the
	 * prefix of the origin and "capabilities"); a key of another prefix, a longer or a shorter one changes nothing there.
	 *
	 * @param mixed $meta_id   The ID of the meta row or rows (not looked at).
	 * @param mixed $object_id The ID of the user (not looked at).
	 * @param mixed $meta_key  The meta key.
	 */
	public function user_meta_changed( mixed $meta_id = 0, mixed $object_id = 0, mixed $meta_key = '' ): void {
		unset( $meta_id, $object_id );

		if ( ! is_string( $meta_key ) || ! str_ends_with( $meta_key, self::CAPABILITIES ) ) {
			return;
		}

		if ( null === $this->origin ) {
			$this->forget();

			return;
		}

		if ( $this->own_capabilities() === $meta_key ) {
			$this->forget();
		}
	}

	/**
	 * The windows kept for a source in a scope, or null for a miss.
	 *
	 * @param string $source_key The key of the source.
	 * @param string $scope      The description of the request facts that decide the windows.
	 * @return \MagneroSEO\Domain\Sitemap\Window[]|null
	 */
	public function windows( string $source_key, string $scope ): ?array {
		if ( null === $this->origin ) {
			$name = $this->name( $source_key, $scope );

			if ( null === $name ) {
				return null;
			}

			$found  = false;
			$record = wp_cache_get( $name, self::GROUP, false, $found );

			return $found ? PlanRecord::decode( $record ) : null;
		}

		// The latch is set before anything outside is asked; a call that comes back in while this one works is a miss and releases nothing.
		if ( $this->busy ) {
			return null;
		}

		$this->busy = true;

		try {
			return $this->pinned_windows( $source_key, $scope );
		} catch ( Throwable ) {
			return null;
		} finally {
			$this->busy = false;
		}
	}

	/**
	 * Keeps the windows of a source in a scope, unless there are more than a record holds.
	 *
	 * @param string                              $source_key The key of the source.
	 * @param string                              $scope      The description of the request facts that decide the windows.
	 * @param \MagneroSEO\Domain\Sitemap\Window[] $windows    The windows of the source in order.
	 */
	public function remember( string $source_key, string $scope, array $windows ): void {
		if ( null === $this->origin ) {
			$record = PlanRecord::encode( $windows );
			$name   = null === $record ? null : $this->name( $source_key, $scope );

			if ( null !== $record && null !== $name ) {
				wp_cache_set( $name, $record, self::GROUP, self::LIFETIME );
			}

			return;
		}

		if ( $this->busy ) {
			return;
		}

		$this->busy = true;

		try {
			$this->pinned_remember( $source_key, $scope, $windows );
		} catch ( Throwable ) {
			return;
		} finally {
			$this->busy = false;
		}
	}

	/**
	 * Makes every record kept so far a miss: the generation of the product moves, and no record of the old one is looked for.
	 */
	public function forget(): void {
		if ( null === $this->origin ) {
			wp_cache_set( self::GENERATION, wp_generate_uuid4(), self::GROUP );

			return;
		}

		if ( $this->busy ) {
			return;
		}

		$this->busy = true;

		try {
			$uuid = self::fenced( $this->origin, static fn (): string => wp_generate_uuid4() );

			self::fenced( $this->origin, static fn (): bool => wp_cache_set( self::GENERATION, $uuid, self::GROUP ) );
		} catch ( Throwable ) {
			return;
		} finally {
			$this->busy = false;
		}
	}

	/**
	 * Moves the generation of the product and says whether the move was proven: only for a keeper pinned to an origin (without one the answer is false and nothing is asked). Under the same latch as windows(), remember() and
	 * forget() (a call that finds the keeper busy answers false at once and releases nothing), each outside call is one fenced operation of the same captured origin. The old generation is read, a new text is made and must be a non-empty string
	 * of at most 64 bytes that differs from the old generation (a write that changes nothing would confirm nothing), the cache write must answer exactly true (no read follows a refused write), and the generation read back must be exactly
	 * that text. Any miss, refusal, throw or drift answers false and stops before the next outside call. A false answer may follow an effect that was already done and is not a proof that nothing changed; asking again is safe, it
	 * only makes another generation. A newer generation written by someone else in between answers false, never true. Limits: a switch away and back inside one native call and a cache driver that lies are not seen, and nothing here is atomic.
	 */
	public function forget_confirmed(): bool {
		$origin = $this->origin;

		if ( null === $origin || $this->busy ) {
			return false;
		}

		$this->busy = true;

		try {
			$old  = self::fenced( $origin, static fn (): mixed => wp_cache_get( self::GENERATION, self::GROUP ) );
			$uuid = self::fenced( $origin, static fn (): mixed => wp_generate_uuid4() );

			if ( ! is_string( $uuid ) || '' === $uuid || strlen( $uuid ) > 64 || $uuid === $old ) {
				return false;
			}

			$stored = self::fenced( $origin, static fn (): mixed => wp_cache_set( self::GENERATION, $uuid, self::GROUP ) );

			if ( true !== $stored ) {
				return false;
			}

			$read = self::fenced( $origin, static fn (): mixed => wp_cache_get( self::GENERATION, self::GROUP ) );

			return $read === $uuid;
		} catch ( Throwable ) {
			return false;
		} finally {
			$this->busy = false;
		}
	}

	/**
	 * The windows of a pinned keeper: every outside operation is proven inside the origin before and after it, and the decoded windows are proven once more before they are handed out.
	 *
	 * @param string $source_key The key of the source.
	 * @param string $scope      The scope text.
	 * @return \MagneroSEO\Domain\Sitemap\Window[]|null
	 * @throws RuntimeException When the origin does not hold.
	 */
	private function pinned_windows( string $source_key, string $scope ): ?array {
		$origin = $this->origin;
		$name   = $this->pinned_name( $source_key, $scope );

		if ( null === $origin || null === $name ) {
			return null;
		}

		$found  = false;
		$record = self::fenced(
			$origin,
			static function () use ( $name, &$found ): mixed {
				return wp_cache_get( $name, self::GROUP, false, $found );
			}
		);

		$windows = $found ? PlanRecord::decode( $record ) : null;

		$this->prove();

		return $windows;
	}

	/**
	 * Keeps the windows in a pinned keeper: nothing is written unless the origin holds immediately before the write.
	 *
	 * @param string                              $source_key The key of the source.
	 * @param string                              $scope      The scope text.
	 * @param \MagneroSEO\Domain\Sitemap\Window[] $windows    The windows of the source in order.
	 * @throws RuntimeException When the origin does not hold.
	 */
	private function pinned_remember( string $source_key, string $scope, array $windows ): void {
		$origin = $this->origin;
		$record = PlanRecord::encode( $windows );
		$name   = null === $record ? null : $this->pinned_name( $source_key, $scope );

		if ( null !== $origin && null !== $record && null !== $name ) {
			self::fenced( $origin, static fn (): bool => wp_cache_set( $name, $record, self::GROUP, self::LIFETIME ) );
		}
	}

	/**
	 * The name of the record of a source in a scope, or null when the facts cannot be described within the bounds of a signature
	 * (then nothing is kept and nothing is looked for).
	 *
	 * @param string $source_key The key of the source.
	 * @param string $scope      The scope text.
	 */
	private function name( string $source_key, string $scope ): ?string {
		$signature = CacheSignature::of(
			array_merge(
				( $this->facts )(),
				array(
					'format'     => self::FORMAT,
					'generation' => $this->generation(),
					'posts_gen'  => wp_cache_get_last_changed( 'posts' ),
					'terms_gen'  => wp_cache_get_last_changed( 'terms' ),
					'users_gen'  => wp_cache_get_last_changed( 'users' ),
				)
			)
		);

		return null === $signature ? null : 'p' . md5( $signature . "\0" . $scope . "\0" . $source_key );
	}

	/**
	 * The name of the record of a pinned keeper. The captured site is observed first and the facts, the generation and the three generations of WordPress are each asked inside a proof, one after the other, so
	 * that nothing is asked after the origin was seen gone. The identity of the site in the name is made of the captured names only (blog, options, users and user meta tables, prefix), never of an object.
	 *
	 * @param string $source_key The key of the source.
	 * @param string $scope      The scope text.
	 * @throws RuntimeException When the origin does not hold, or the facts are not a list.
	 */
	private function pinned_name( string $source_key, string $scope ): ?string {
		$origin = $this->origin;

		if ( null === $origin ) {
			throw new RuntimeException( esc_html( self::REFUSED ) );
		}

		$site  = $this->site();
		$facts = self::fenced( $origin, $this->facts );

		if ( ! is_array( $facts ) ) {
			throw new RuntimeException( esc_html( self::REFUSED ) );
		}

		$generation = $this->pinned_generation( $origin );
		$posts      = self::fenced( $origin, static fn (): mixed => wp_cache_get_last_changed( 'posts' ) );
		$terms      = self::fenced( $origin, static fn (): mixed => wp_cache_get_last_changed( 'terms' ) );
		$users      = self::fenced( $origin, static fn (): mixed => wp_cache_get_last_changed( 'users' ) );

		$signature = CacheSignature::of(
			array_merge(
				$facts,
				array(
					'site_blog'     => $site['blog'],
					'site_options'  => $site['options'],
					'site_users'    => $site['users'],
					'site_usermeta' => $site['usermeta'],
					'site_prefix'   => $site['prefix'],
					'format'        => self::FORMAT,
					'generation'    => $generation,
					'posts_gen'     => $posts,
					'terms_gen'     => $terms,
					'users_gen'     => $users,
				)
			)
		);

		return null === $signature ? null : 'p' . md5( $signature . "\0" . $scope . "\0" . $source_key );
	}

	/**
	 * The generation of a pinned keeper: read inside a proof; a read that was refused ends the call before anything is made, and a new one is made and written only while the origin holds before and after
	 * each step.
	 *
	 * @param AuthorityContext $origin The origin.
	 * @throws RuntimeException When the origin does not hold.
	 */
	private function pinned_generation( AuthorityContext $origin ): string {
		$value = self::fenced( $origin, static fn (): mixed => wp_cache_get( self::GENERATION, self::GROUP ) );

		if ( is_string( $value ) && '' !== $value ) {
			return $value;
		}

		$value = self::fenced( $origin, static fn (): string => wp_generate_uuid4() );

		self::fenced( $origin, static fn (): bool => wp_cache_set( self::GENERATION, $value, self::GROUP ) );

		return $value;
	}

	/**
	 * Proves that the captured site is the current one and gives it: the blog, the three tables and the prefix. Reads only the environment of the origin.
	 *
	 * @return array{db: \wpdb, blog: int, options: string, users: string, usermeta: string, prefix: string}
	 * @throws RuntimeException When there is no origin or it does not hold.
	 *
	 * @phpstan-impure
	 */
	private function site(): array {
		$site = null === $this->origin ? null : $this->origin->enter();

		if ( null === $site ) {
			throw new RuntimeException( esc_html( self::REFUSED ) );
		}

		return $site;
	}

	/**
	 * Fails when the captured site is not the current one.
	 *
	 * @throws RuntimeException When there is no origin or it does not hold.
	 *
	 * @phpstan-impure
	 */
	private function prove(): void {
		$this->site();
	}

	/**
	 * The one outside operation of a pinned keeper: the origin is proven before the call and again after it, and what the call returned is only given back when both proofs held.
	 *
	 * @template T
	 * @param AuthorityContext|null $origin The origin to prove.
	 * @param Closure               $read   The outside call.
	 * @phpstan-param Closure(): T $read
	 * @return T
	 * @throws RuntimeException When the origin does not hold before or after the call.
	 *
	 * @phpstan-impure
	 */
	private static function fenced( ?AuthorityContext $origin, Closure $read ): mixed {
		if ( null === $origin || ! $origin->holds() ) {
			throw new RuntimeException( esc_html( self::REFUSED ) );
		}

		$value = $read();

		if ( ! $origin->holds() ) {
			throw new RuntimeException( esc_html( self::REFUSED ) );
		}

		return $value;
	}

	/**
	 * The key of the capabilities of a user of the origin's own site (its prefix and "capabilities"), or null when the origin does not hold. The latch is set while the origin is observed, so that a getter that
	 * comes back into the keeper gets nothing done.
	 *
	 * @phpstan-impure
	 */
	private function own_capabilities(): ?string {
		if ( null === $this->origin || $this->busy ) {
			return null;
		}

		$this->busy = true;

		try {
			$site = $this->origin->enter();
		} finally {
			$this->busy = false;
		}

		return null === $site ? null : $site['prefix'] . self::CAPABILITIES;
	}

	/**
	 * The generation of the product: the text kept in the group, made when there is none.
	 */
	private function generation(): string {
		$value = wp_cache_get( self::GENERATION, self::GROUP );

		if ( is_string( $value ) && '' !== $value ) {
			return $value;
		}

		$value = wp_generate_uuid4();

		wp_cache_set( self::GENERATION, $value, self::GROUP );

		return $value;
	}

	/**
	 * The signature of the page defaults, as one fact: empty for none. With a fence the call is proven inside the origin before and after it.
	 *
	 * @param AuthorityContext|null $fence    The origin to prove each call in, null for none.
	 * @param PageDefaults|null     $defaults The page defaults, null for none.
	 * @throws RuntimeException When the fence does not hold before or after the call.
	 *
	 * @phpstan-impure
	 */
	private static function defaults_signature( ?AuthorityContext $fence, ?PageDefaults $defaults ): string {
		if ( null === $defaults ) {
			return '';
		}

		return (string) self::look( $fence, static fn (): string => $defaults->signature() );
	}

	/**
	 * One native lookup of the facts: made as it is without a fence, proven inside the origin before and after it with one.
	 *
	 * @template T
	 * @param AuthorityContext|null $fence The origin to prove the call in, null for none.
	 * @param Closure               $read  The lookup.
	 * @phpstan-param Closure(): T $read
	 * @return T
	 * @throws RuntimeException When the fence does not hold before or after the lookup.
	 *
	 * @phpstan-impure
	 */
	private static function look( ?AuthorityContext $fence, Closure $read ): mixed {
		return null === $fence ? $read() : self::fenced( $fence, $read );
	}

	/**
	 * The facts of WordPress outside the sitemap sources that decide what a source lists and how its addresses are written. Only
	 * options and rewrite state that WordPress keeps in memory are read: no query is made. With a fence each native lookup is its own
	 * proven operation (the origin is proven before it and after it, and a refusal ends the collection before the next lookup).
	 *
	 * @param AuthorityContext|null $fence The origin to prove each lookup in, null for the older collection that asks none.
	 * @return array<string, bool|int|string>
	 * @throws RuntimeException When the fence does not hold before or after a lookup.
	 *
	 * @phpstan-impure
	 */
	private static function site_facts( ?AuthorityContext $fence = null ): array {
		$option  = static fn ( string $name ): mixed => self::look( $fence, static fn (): mixed => get_option( $name ) );
		$uploads = self::look( $fence, static fn (): array => wp_get_upload_dir() );
		$plugins = array(
			$option( 'active_plugins' ),
			self::look( $fence, static fn (): bool => is_multisite() ) ? self::look( $fence, static fn (): mixed => get_site_option( 'active_sitewide_plugins' ) ) : array(),
		);

		$blog          = self::look( $fence, static fn (): int => get_current_blog_id() );
		$home          = self::look( $fence, static fn (): string => home_url( '/' ) );
		$permalinks    = (string) $option( 'permalink_structure' );
		$rewrite_rules = $option( 'rewrite_rules' );
		$rules         = md5( (string) self::look( $fence, static fn (): string|false => wp_json_encode( $rewrite_rules ) ) );
		$pretty        = self::look(
			$fence,
			static function (): bool {
				// The global is read here, when this fact is asked (as before), so an earlier lookup that replaced the rewrite object is seen.
				global $wp_rewrite;

				return is_object( $wp_rewrite ) && method_exists( $wp_rewrite, 'using_permalinks' ) && (bool) $wp_rewrite->using_permalinks();
			}
		);
		$public        = (int) $option( 'blog_public' );
		$show_on_front = (string) $option( 'show_on_front' );
		$front_page    = (int) $option( 'page_on_front' );
		$posts_page    = (int) $option( 'page_for_posts' );
		$category_base = (string) $option( 'category_base' );
		$tag_base      = (string) $option( 'tag_base' );
		$theme         = (string) $option( 'stylesheet' );

		return array(
			'blog'          => $blog,
			'product'       => defined( 'MAGNERO_SEO_VERSION' ) ? (string) MAGNERO_SEO_VERSION : '',
			'home'          => $home,
			'permalinks'    => $permalinks,
			'rules'         => $rules,
			'pretty'        => $pretty,
			'public'        => $public,
			'show_on_front' => $show_on_front,
			'front_page'    => $front_page,
			'posts_page'    => $posts_page,
			'category_base' => $category_base,
			'tag_base'      => $tag_base,
			'uploads'       => (string) ( $uploads['baseurl'] ?? '' ),
			'theme'         => $theme,
			'plugins'       => md5( (string) self::look( $fence, static fn (): string|false => wp_json_encode( $plugins ) ) ),
		);
	}
}
