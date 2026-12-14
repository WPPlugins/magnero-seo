<?php
/**
 * The scoped state a post is rendered in.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis\Rendering;

use Closure;
use Throwable;
use WP_Error;
use WP_Post;
use WP_Query;
use WP_Screen;

/**
 * ANA-02 and ADM-10. Runs one callable (an adapter's render) as WordPress runs the content of a post on a front end page of that post, and puts everything back whatever way it
 * ends (an error in the callable included):
 *
 *  - the query: a fresh singular query for exactly this post (WP_Query with its ID, no found rows, no cache priming) becomes the main query ($wp_query and $wp_the_query) for the
 *    time of the call, flagged as in the loop, so that the conditional tags (is_singular(), is_single(), is_page(), is_main_query(), in_the_loop(), get_queried_object_id()) answer
 *    as they do on a page of this post. Filters of other plugins on WP_Query (pre_get_posts) see this query too, as they see any query. The old query objects are put back;
 *  - the post data: $post, and the globals that setup_postdata() sets ($id, $authordata, $currentday, $currentmonth, $page, $pages, $multipage, $more, $numpages) are set for the
 *    post and then restored to exactly what they were (a global that was not set is unset again); $more is 1 so that the whole text is rendered. setup_postdata() fires the
 *    action "the_post", as WordPress does;
 *  - the side of the site: when the request is an administration request (an admin-post.php form, an admin-ajax.php call), is_admin() would answer true and code that
 *    keeps its output out of the editor would render differently from a page view, so the current screen is replaced for the time of the call by the front end screen of
 *    WordPress (WP_Screen::get( 'front' ), whose in_admin() is false) and the old one is put back; in a cron run, a command line run and a REST request nothing is changed;
 *  - the user: the render runs for a visitor (nobody signed in) so that the same post gives the same text whoever started the analysis, and what a membership shortcode hides
 *    from visitors is not in the result. The user that was signed in is signed in again afterwards (the action "set_current_user" fires twice, as for any switch);
 *  - requests: every HTTP request made through the WordPress HTTP API during the render is refused with an error (a filter on "pre_http_request"), so no shortcode or block of
 *    the content can make the server call another address or itself; code that opens a socket or a cURL handle by itself is not stopped by this;
 *  - output buffers: whatever a callback prints is caught and thrown away, and any buffer a callback left open is closed (a buffer that cannot be removed ends the cleanup and
 *    is reported, the cleanup is bounded and checks that every step made progress);
 *  - re-entry: a render started while another one is running (a shortcode that renders a post) is refused with the code "render_reentrant" instead of recursing.
 *
 * Restoration is not one block that can be skipped: every step is taken on its own after the callable has ended, whatever it did, and each step that fails is recorded. If any step
 * failed, run() throws RenderFailure("context_not_restored") and the rendered text is thrown away with it (the state of the request is then not known to be what it was, and a text
 * made in it is not reported); the running flag is reset in every case, so one failed restoration does not stop the renders after it.
 *
 * What it is NOT: a sandbox, and not a page view. The callbacks that WordPress and the plugins registered for blocks and shortcodes run with the rights of PHP, may have side effects
 * of their own, and a callback that never returns cannot be stopped from here (the time of a render is not bounded by this class: the batch checks its deadline before a render
 * starts). No theme template runs, wp_head and the footer do not run, the request variables ($_SERVER, $_GET) are those of the request that is running, and the filter
 * "the_content" is not applied (see StandardRenderer): the result is the content as the author wrote it, expanded, in the context of a page of that post.
 */
final class RenderContext {

	/**
	 * The globals that are set for a render and restored after it: the post, the globals of setup_postdata(), the two query objects and the current screen.
	 */
	private const SAVED = array( 'post', 'id', 'authordata', 'currentday', 'currentmonth', 'page', 'pages', 'multipage', 'more', 'numpages', 'wp_query', 'wp_the_query', 'current_screen' );

	/**
	 * Most buffers one cleanup closes.
	 */
	private const MAX_BUFFERS = 64;

	/**
	 * Whether a render is running (a render inside a render is refused).
	 *
	 * @var bool
	 */
	private static bool $active = false;

	/**
	 * Runs the body for the post inside the scope, and returns what it returns.
	 *
	 * @param WP_Post $post The post that is rendered.
	 * @param Closure $body The render; it receives nothing.
	 * @return mixed
	 * @throws RenderFailure With the code "render_reentrant" when a render is running already, and "context_not_restored" when a step of the restoration failed.
	 */
	public function run( WP_Post $post, Closure $body ): mixed {
		if ( self::$active ) {
			throw new RenderFailure( 'render_reentrant' );
		}

		$level = ob_get_level();
		$saved = array();

		foreach ( self::SAVED as $name ) {
			$saved[ $name ] = array_key_exists( $name, $GLOBALS ) ? array( $GLOBALS[ $name ] ) : null;
		}

		$query = $GLOBALS['wp_query'] ?? null;
		$loop  = $query instanceof WP_Query ? $query->in_the_loop : null;
		$user  = get_current_user_id();
		$block = static fn (): WP_Error => new WP_Error( 'render_http_blocked', 'No request is made while the content of a post is rendered for the analysis.' );
		$out   = null;
		$error = null;

		// Nothing that can throw or call out stands between the flag and the try, so the flag is always reset below.
		self::$active = true;

		try {
			add_filter( 'pre_http_request', $block, PHP_INT_MAX, 0 );
			wp_set_current_user( 0 );
			$this->enter( $post );
			ob_start();

			$out = $body();
		} catch ( Throwable $caught ) {
			$error = $caught;
		}

		$failed = $this->leave( $level, $block, $saved, $query, $loop, $user );

		self::$active = false;

		if ( array() !== $failed ) {
			throw new RenderFailure( 'context_not_restored' );
		}

		if ( null !== $error ) {
			throw $error;
		}

		return $out;
	}

	/**
	 * Puts the request in the context of a page of the post: the main query, the post data, the side of the site.
	 *
	 * @param WP_Post $post The post.
	 */
	private function enter( WP_Post $post ): void {
		$args = array(
			'post_type'              => (string) $post->post_type,
			'post_status'            => 'publish',
			'ignore_sticky_posts'    => true,
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
			'update_post_meta_cache' => false,
			'lazy_load_term_meta'    => false,
		);

		$key          = 'page' === $post->post_type ? 'page_id' : 'p';
		$args[ $key ] = (int) $post->ID;

		$query = new WP_Query( $args );

		$query->in_the_loop = true;

		if ( is_admin() && ! class_exists( 'WP_Screen', false ) && defined( 'ABSPATH' ) ) {
			require_once constant( 'ABSPATH' ) . 'wp-admin/includes/class-wp-screen.php';
		}

		$GLOBALS['wp_query']     = $query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Scoped render: the main query for the render of ONE post, put back to the saved one by restore_globals() in the finally of run().
		$GLOBALS['wp_the_query'] = $query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Scoped render: the same query object under its second core name, put back by restore_globals() in the finally of run().
		$GLOBALS['post']         = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Scoped render: the post that is rendered, which setup_postdata() and the tags of the content read, put back by restore_globals() in the finally of run().

		if ( is_admin() && class_exists( 'WP_Screen', false ) ) {
			$GLOBALS['current_screen'] = WP_Screen::get( 'front' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Scoped render: the front end screen while the content renders in an administration request, put back by restore_globals() in the finally of run().
		}

		setup_postdata( $post );

		// The whole text is rendered, not the part before a "more" mark.
		$GLOBALS['more'] = 1; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Scoped render: the whole text is rendered, put back by restore_globals() in the finally of run().
	}

	/**
	 * Takes every step of the restoration, each on its own, and says which failed.
	 *
	 * @param int                                   $level The output buffer level before the render.
	 * @param Closure                               $block The filter that refused the requests.
	 * @param array<string, array<int, mixed>|null> $saved What the globals were: a list of one value, or null for a global that was not set.
	 * @param mixed                                 $query The main query before the render.
	 * @param bool|null                             $loop  Whether it was in the loop.
	 * @param int                                   $user  The user that was signed in.
	 * @return list<string> The steps that failed (empty when everything was restored).
	 */
	private function leave( int $level, Closure $block, array $saved, mixed $query, ?bool $loop, int $user ): array {
		$failed = array();

		try {
			if ( ! $this->close_buffers( $level ) ) {
				$failed[] = 'output_buffer';
			}
		} catch ( Throwable ) {
			$failed[] = 'output_buffer';
		}

		try {
			remove_filter( 'pre_http_request', $block, PHP_INT_MAX );
		} catch ( Throwable ) {
			$failed[] = 'http_filter';
		}

		try {
			self::restore_globals( $saved, $query, $loop );
		} catch ( Throwable ) {
			$failed[] = 'globals';
		}

		try {
			wp_set_current_user( $user );
		} catch ( Throwable ) {
			$failed[] = 'user';
		}

		return $failed;
	}

	/**
	 * Puts the globals back as they were: a global that was not set is unset again, and the main query is flagged as it was in the loop or not.
	 *
	 * @param array<string, array<int, mixed>|null> $saved What the globals were: a list of one value, or null for a global that was not set.
	 * @param mixed                                 $query The main query before the render.
	 * @param bool|null                             $loop  Whether it was in the loop.
	 */
	private static function restore_globals( array $saved, mixed $query, ?bool $loop ): void {
		foreach ( $saved as $name => $was ) {
			if ( null === $was ) {
				unset( $GLOBALS[ $name ] );
			} else {
				self::put_back( $name, $was[0] );
			}
		}

		if ( $query instanceof WP_Query && null !== $loop ) {
			$query->in_the_loop = $loop;
		}
	}

	/**
	 * Gives one of the globals of SAVED the value it had. Every name is written out, so that each write to a global of WordPress is visible and has its own justification; a name that is not in SAVED is not written.
	 *
	 * @param string $name  The name of the global.
	 * @param mixed  $value The value it had.
	 */
	private static function put_back( string $name, mixed $value ): void {
		switch ( $name ) {
			case 'post':
				$GLOBALS['post'] = $value; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoration of the scoped render: the value this global had before the render, put back by restore_globals() in the finally of run().
				break;

			case 'id':
				$GLOBALS['id'] = $value; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoration of the scoped render: the value this global had before the render, put back by restore_globals() in the finally of run().
				break;

			case 'authordata':
				$GLOBALS['authordata'] = $value; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoration of the scoped render: the value this global had before the render, put back by restore_globals() in the finally of run().
				break;

			case 'currentday':
				$GLOBALS['currentday'] = $value; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoration of the scoped render: the value this global had before the render, put back by restore_globals() in the finally of run().
				break;

			case 'currentmonth':
				$GLOBALS['currentmonth'] = $value; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoration of the scoped render: the value this global had before the render, put back by restore_globals() in the finally of run().
				break;

			case 'page':
				$GLOBALS['page'] = $value; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoration of the scoped render: the value this global had before the render, put back by restore_globals() in the finally of run().
				break;

			case 'pages':
				$GLOBALS['pages'] = $value; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoration of the scoped render: the value this global had before the render, put back by restore_globals() in the finally of run().
				break;

			case 'multipage':
				$GLOBALS['multipage'] = $value; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoration of the scoped render: the value this global had before the render, put back by restore_globals() in the finally of run().
				break;

			case 'more':
				$GLOBALS['more'] = $value; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoration of the scoped render: the value this global had before the render, put back by restore_globals() in the finally of run().
				break;

			case 'numpages':
				$GLOBALS['numpages'] = $value; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoration of the scoped render: the value this global had before the render, put back by restore_globals() in the finally of run().
				break;

			case 'wp_query':
				$GLOBALS['wp_query'] = $value; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoration of the scoped render: the value this global had before the render, put back by restore_globals() in the finally of run().
				break;

			case 'wp_the_query':
				$GLOBALS['wp_the_query'] = $value; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoration of the scoped render: the value this global had before the render, put back by restore_globals() in the finally of run().
				break;

			case 'current_screen':
				$GLOBALS['current_screen'] = $value; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoration of the scoped render: the value this global had before the render, put back by restore_globals() in the finally of run().
				break;
		}
	}

	/**
	 * Closes the output buffers that a render opened, down to a level. Bounded, and every step has to make progress: a buffer that cannot be removed or cleaned (its flags say so),
	 * or one that stays after it was closed, ends the cleanup with false.
	 *
	 * @param int $level The output buffer level to come back to.
	 */
	private function close_buffers( int $level ): bool {
		$step = 0;

		while ( $step < self::MAX_BUFFERS && ob_get_level() > $level ) {
			$status = ob_get_status();
			$flags  = (int) ( $status['flags'] ?? 0 );

			if ( 0 === ( $flags & PHP_OUTPUT_HANDLER_REMOVABLE ) || 0 === ( $flags & PHP_OUTPUT_HANDLER_CLEANABLE ) ) {
				return false;
			}

			$before = ob_get_level();

			ob_end_clean();

			if ( ob_get_level() >= $before ) {
				return false;
			}

			++$step;
		}

		return ob_get_level() <= $level;
	}
}
