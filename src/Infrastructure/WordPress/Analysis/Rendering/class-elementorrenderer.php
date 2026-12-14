<?php
/**
 * The render of a page built with Elementor.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis\Rendering;

use WP_Post;

/**
 * ADM-10. A page built with Elementor keeps the editor's data as JSON in post meta, and the page that a visitor reads is made from it by Elementor at run time. Neither the
 * JSON nor the settings in it are text of the page, so this adapter never reads them: it asks Elementor itself for the HTML of the document, inside the render context, and
 * nothing is flattened or guessed.
 *
 * Which method. Elementor's frontend has two. get_builder_content_for_display( $post_id ) is the one meant for putting a SAVED TEMPLATE into a page, and by its own recursion
 * guard it returns nothing when the document asked for is the post of the page that is being built (get_the_ID() equals the ID; seen in the source of Elementor's main branch,
 * not in an installed one): called for the post that the render context has just made the current post, it would answer an empty text for the very page being analysed. So this
 * adapter calls the method underneath it, get_builder_content( $post_id, false ), which is what Elementor's own filter on "the_content" calls for the post in the loop
 * (without the stylesheet, $with_css false). That method is not a pure function: it checks the password and the document, switches to the document and back, and fires the
 * hooks of the content. The adapter therefore keeps Elementor's own bookkeeping straight around the call as far as that can be PROVEN: it remembers the current document of the
 * documents manager, and after the call (an exception included) asks the manager to restore the document only while the current one is not the same again, at most 8 times; if it is
 * not the same afterwards, the render fails with "elementor_state_not_restored" and nothing it made is used. The identity of the current document cannot show an entry too many on the
 * manager's stack (a document that is switched to while it is already the current one) and no public method reads the stack, so it is never read, popped or changed by reflection or
 * by a call of the adapter's own: instead a render that threw, or a restoration that failed, makes the adapter refuse every further Elementor render of the process
 * ("elementor_state_unproven": the text is then read from the saved content as a partial result). The post stays the current post (the render context did that), which is what the
 * dynamic content of a widget reads.
 *
 *  - It claims a post whose meta "_elementor_edit_mode" is "builder" (the marker Elementor writes). The single read of that one key is the only meta this class reads itself: it is the
 *    ordinary read of WordPress, so in a batch of the content analysis it is answered from rows measured on the database server (MetaScope), and outside a batch (the background run
 *    of one post, an analysis that a person asked for) WordPress loads the meta of that one post into its cache, as Elementor does for the page anyway.
 *  - It is unavailable (with a visible reason, and the analysis then reads the saved text as a partial fallback) when Elementor is not active, is not ready in this request
 *    (the plugin object is missing), or does not have that method.
 *  - The way it uses Elementor was written from Elementor's public documentation and a reading of the source of its main branch, NOT checked against an installed or pinned
 *    version, and nothing was run: no copy of Elementor is available in this development environment. So verified() is false, and a text that this adapter rendered is reported as
 *    partial with the reason "builder_unverified": the text is read and scored, but it is not called a complete analysis of an Elementor page, and nothing says that a cron or
 *    command line run renders the page the way a page view does (the names of the documents manager's methods used for the bookkeeping are written the same way). The flag
 *    changes to true only when the call, its restoration and its behaviour outside a page view have been checked against the installed source.
 *  - What Elementor prints depends on its own state (conditions on the visitor, the device and the template that shows the page, dynamic tags, global widgets and templates):
 *    this adapter makes no claim about CSS, scripts, visibility by device or shared templates, and a change of a global template does not make results old (only an upgrade of
 *    Elementor does, through the version in the provenance).
 */
final class ElementorRenderer implements RenderAdapter {

	public const VERSION = 2;

	/**
	 * The class of the plugin object, the method that makes the plugin object and the method that renders the content of a document.
	 */
	private const PLUGIN = 'Elementor\Plugin';
	private const ENTRY  = 'instance';
	private const METHOD = 'get_builder_content';

	/**
	 * The methods of the documents manager that tell and restore the current document, and how many times a restore is asked for.
	 */
	private const CURRENT  = 'get_current';
	private const RESTORE  = 'restore_document';
	private const RESTORES = 8;

	/**
	 * Whether the state of Elementor's own bookkeeping is no longer proven in this process (see the class): set by a render that threw or whose restoration failed, never reset.
	 *
	 * @var bool
	 */
	private static bool $unproven = false;

	/**
	 * The id of the adapter.
	 */
	public function id(): string {
		return 'elementor';
	}

	/**
	 * The version of the code of the adapter.
	 */
	public function version(): int {
		return self::VERSION;
	}

	/**
	 * Not checked against the source of Elementor (see the class): never a complete result.
	 */
	public function verified(): bool {
		return false;
	}

	/**
	 * The version text of Elementor, empty when it is not active.
	 */
	public function provider(): string {
		return defined( 'ELEMENTOR_VERSION' ) ? (string) constant( 'ELEMENTOR_VERSION' ) : '';
	}

	/**
	 * Whether the post is built with Elementor (its marker meta).
	 *
	 * @param WP_Post $post The post.
	 */
	public function claims( WP_Post $post ): bool {
		return 'builder' === get_post_meta( (int) $post->ID, '_elementor_edit_mode', true );
	}

	/**
	 * Why Elementor cannot render the post here, or null.
	 *
	 * @param WP_Post $post    The post.
	 * @param string  $content The bounded content of the post.
	 */
	public function unavailable( WP_Post $post, string $content ): ?string {
		if ( self::$unproven ) {
			return 'elementor_state_unproven';
		}

		if ( ! class_exists( self::PLUGIN, false ) ) {
			return 'elementor_inactive';
		}

		$plugin = $this->plugin();

		if ( null === $plugin ) {
			return 'elementor_not_ready';
		}

		$frontend = $plugin->frontend ?? null;

		return is_object( $frontend ) && is_callable( array( $frontend, self::METHOD ) ) ? null : 'elementor_api_missing';
	}

	/**
	 * The HTML of the document, as Elementor makes it; null when Elementor gives nothing that is text.
	 *
	 * @param WP_Post $post    The post.
	 * @param string  $content The bounded content of the post (not used: the document is Elementor's).
	 * @throws RenderFailure With the code "elementor_state_not_restored" when the document that was current before the call could not be made current again.
	 */
	public function render( WP_Post $post, string $content ): ?string {
		$plugin   = $this->plugin();
		$frontend = null === $plugin ? null : ( $plugin->frontend ?? null );

		if ( ! is_object( $frontend ) || ! is_callable( array( $frontend, self::METHOD ) ) ) {
			return null;
		}

		$documents = null === $plugin ? null : ( $plugin->documents ?? null );
		$documents = is_object( $documents ) ? $documents : null;
		$before    = $this->current( $documents );
		$html      = null;
		$threw     = true;

		try {
			$html  = call_user_func( array( $frontend, self::METHOD ), (int) $post->ID, false );
			$threw = false;
		} finally {
			$this->settle( $documents, $before, $threw );
		}

		return is_string( $html ) ? $html : null;
	}

	/**
	 * The plugin object of Elementor, null when it cannot be had.
	 */
	private function plugin(): ?object {
		$entry = array( self::PLUGIN, self::ENTRY );

		if ( ! is_callable( $entry ) ) {
			return null;
		}

		$plugin = call_user_func( $entry );

		return is_object( $plugin ) ? $plugin : null;
	}

	/**
	 * The current document of the documents manager, null when there is none or the manager cannot say.
	 *
	 * @param object|null $documents The documents manager.
	 */
	private function current( ?object $documents ): mixed {
		if ( null === $documents || ! is_callable( array( $documents, self::CURRENT ) ) ) {
			return null;
		}

		return call_user_func( array( $documents, self::CURRENT ) );
	}

	/**
	 * Closes the call: makes the document that was current before it current again (see restore()), and says so when the state of Elementor's bookkeeping is not proven.
	 *
	 * The manager keeps a stack of the documents that were switched to, and no public method reads it. The identity of the current document is the only thing that can be looked at, and
	 * it cannot tell a balanced stack from one with an entry too many (a document that is switched to while it is already the current one). So: a restoration that does not bring the
	 * document back fails the render ("elementor_state_not_restored"), and a render that THREW, or a restoration that failed, makes this adapter refuse every later Elementor render of
	 * this process ("elementor_state_unproven") instead of rendering on a stack that is not known to be what it was. The stack is never read or changed in any other way.
	 *
	 * @param object|null $documents The documents manager.
	 * @param mixed       $before    The document that was current before the call.
	 * @param bool        $threw     Whether the call ended with an error.
	 * @throws RenderFailure With "elementor_state_not_restored" when the document that was current before is not the current one afterwards.
	 */
	private function settle( ?object $documents, mixed $before, bool $threw ): void {
		$restored = $this->restore( $documents, $before );

		if ( $threw || ! $restored ) {
			self::$unproven = true;
		}

		if ( ! $restored ) {
			throw new RenderFailure( 'elementor_state_not_restored' );
		}
	}

	/**
	 * Asks the manager to restore the document, only while the current document is not the one from before, at most RESTORES times. A manager that cannot be asked is not
	 * restored and not failed (there is nothing to compare).
	 *
	 * @param object|null $documents The documents manager.
	 * @param mixed       $before    The document that was current before the call.
	 * @return bool Whether the document that was current before is current again.
	 */
	private function restore( ?object $documents, mixed $before ): bool {
		if ( null === $documents || ! is_callable( array( $documents, self::RESTORE ) ) || ! is_callable( array( $documents, self::CURRENT ) ) ) {
			return true;
		}

		$step = 0;

		while ( $step < self::RESTORES && $this->current( $documents ) !== $before ) {
			call_user_func( array( $documents, self::RESTORE ) );

			++$step;
		}

		return $this->current( $documents ) === $before;
	}
}
