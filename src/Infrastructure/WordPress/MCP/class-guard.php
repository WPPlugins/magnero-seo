<?php
/**
 * Decides whether the current user may call a tool.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\MCP;

use Closure;
use MagneroSEO\Domain\AI\Kind;
use MagneroSEO\Domain\MCP\Outcome;
use MagneroSEO\Domain\MCP\Prefs;
use MagneroSEO\Domain\MCP\Tool;
use WP_Error;

/**
 * The one permission rule of the MCP tools. It is asked by the permission callback of every ability and again by the execution, so a caller that
 * reaches an ability by any route (the MCP server, a core route, another plugin) meets the same questions, in this order, and the first "no" ends it:
 *
 *  1. the server is switched on (read from the database row, so a switch that was just turned off holds at once);
 *  2. a write needs the write switch too (a dry run needs the read switch only);
 *  3. somebody is signed in (a valid application password signs in the user it belongs to, and nothing more);
 *  4. the request came over a secure channel (HTTPS, or a genuine command line run), in every environment;
 *  5. for one post or term: the right to edit that very object, asked first and never replaced by anything below (together with the permission of the
 *     policy when the tool has one), and for a search the WordPress capability it needs. The one exception is the preview of an image suggestion (ai-suggestion-preview with kind alt), whose post_id is an attachment:
 *     it is asked of AttachmentRights::edit_attachment() instead, and a Rights without that seam denies;
 *  6. for the rest: the permission of the role policy (administrators only for the non-delegable ones). No administrator role is assumed.
 *
 * The raw arguments are only looked at for the two things a decision needs (the object IDs and a real boolean true for dry_run); anything else, however
 * wrongly shaped, simply fails to name an object and is refused. The input itself is judged later by the Validator.
 *
 * Every call captures its own CallIdentity (the signed-in user and the current site) when it starts and keeps it to the end; nothing is remembered between two calls and no answer is cached. Once the two
 * switches have said yes, every answer that an outside callback gave (the prefs, the channel, the rights, the capability) is used only if the same user and site are still seen, and the next outside question is
 * not asked otherwise. An identity that cannot be read, or that moved, ends the call with the usual "not allowed" error and the fixed reason request_context_changed. This is a check of the actor and the
 * site, not of a database; the rights of a user are still asked live.
 */
final class Guard {

	/**
	 * Creates the guard.
	 *
	 * @param Closure $prefs   Gives the current Prefs, read from the database row (PrefsStore::current()).
	 * @param Rights  $rights  The object rights and the role policy.
	 * @param Channel $channel The channel check.
	 */
	public function __construct(
		private readonly Closure $prefs,
		private readonly Rights $rights,
		private readonly Channel $channel,
	) {
	}

	/**
	 * Whether the call is allowed.
	 *
	 * @param Tool  $tool The tool.
	 * @param mixed $args The arguments as they arrived, of any shape.
	 */
	public function allow( Tool $tool, mixed $args ): true|WP_Error {
		$identity = CallIdentity::capture();
		$prefs    = ( $this->prefs )();

		if ( ! $prefs instanceof Prefs || ! $prefs->enabled ) {
			return Fail::error( 'mcp_disabled', 'The MCP server is switched off on this site.', 403 );
		}

		if ( $tool->is_write() && ! self::is_dry_run( $tool, $args ) && ! $prefs->writes ) {
			return Fail::error( 'mcp_read_only', 'The MCP server is read-only on this site: changes are switched off. A dry run is still allowed where the tool has one.', 403 );
		}

		// Both switches said yes, so what the prefs answered may only go on to authorize if the call is still seen as it began (an identity that could not be read at the start is never one).
		if ( null === $identity || ! $identity->holds() ) {
			return self::context_changed();
		}

		if ( $identity->user < 1 ) {
			return Fail::error( 'mcp_unauthenticated', 'Authentication is required.', 401 );
		}

		$secure = $this->channel->secure();

		if ( ! $identity->holds() ) {
			return self::context_changed();
		}

		if ( ! $secure ) {
			return Fail::error( 'mcp_insecure_transport', 'This tool is only served over HTTPS.', 403 );
		}

		return $this->rights( $tool, $args, $identity );
	}

	/**
	 * Whether the arguments ask for a dry run: the tool has the field and it is the real boolean true.
	 *
	 * @param Tool  $tool The tool.
	 * @param mixed $args The arguments as they arrived.
	 */
	public static function is_dry_run( Tool $tool, mixed $args ): bool {
		return $tool->has_dry_run() && is_array( $args ) && true === ( $args['dry_run'] ?? null );
	}

	/**
	 * The object right and the permission of the tool.
	 *
	 * @param Tool         $tool     The tool.
	 * @param mixed        $args     The arguments as they arrived.
	 * @param CallIdentity $identity The user and the site the call began under; each answer of an outside callback is used only if they are still seen, and the next question is not asked otherwise.
	 */
	private function rights( Tool $tool, mixed $args, CallIdentity $identity ): true|WP_Error {
		if ( Tool::OBJECT_POST === $tool->target ) {
			$post = self::positive( $args, 'post_id' );

			if ( null === $post ) {
				return self::no_object();
			}

			// The preview of an image suggestion names an attachment in post_id: it is judged by the narrow right on that attachment alone, never by the post right, and a Rights that cannot answer it denies.
			if ( self::is_image_preview( $tool, $args ) ) {
				return $this->rights instanceof AttachmentRights ? self::settled( $identity, $this->rights->edit_attachment( $post, $tool->permission ) ) : Fail::error( 'mcp_forbidden', 'You are not allowed to do that.', 403 );
			}

			return self::settled( $identity, $this->rights->edit_post( $post, $tool->permission ) );
		}

		if ( Tool::OBJECT_TERM === $tool->target ) {
			$term     = self::positive( $args, 'term_id' );
			$taxonomy = is_array( $args ) && isset( $args['taxonomy'] ) && is_string( $args['taxonomy'] ) ? $args['taxonomy'] : '';

			if ( null === $term || '' === $taxonomy ) {
				return self::no_object();
			}

			return self::settled( $identity, $this->rights->edit_term( $taxonomy, $term, $tool->permission ) );
		}

		if ( null !== $tool->permission ) {
			$allowed = self::settled( $identity, $this->rights->permission( $tool->permission ) );

			if ( $allowed instanceof WP_Error ) {
				return $allowed;
			}
		}

		if ( null === $tool->capability ) {
			return null === $tool->permission ? Fail::error( 'mcp_forbidden', 'You are not allowed to do that.', 403 ) : true;
		}

		// The one capability a tool without an object needs is the base right to edit posts; any other word fails closed.
		if ( 'edit_posts' !== $tool->capability ) {
			return Fail::error( 'mcp_forbidden', 'You are not allowed to do that.', 403 );
		}

		$can = current_user_can( 'edit_posts' );

		if ( ! $identity->holds() ) {
			return self::context_changed();
		}

		return $can ? true : Fail::error( 'mcp_forbidden', 'You are not allowed to do that.', 403 );
	}

	/**
	 * The answer of an outside rights question, only if the call is still seen as it began; otherwise the answer is dropped (a refusal as well) and the call ends with the context error.
	 *
	 * @param CallIdentity  $identity The user and the site the call began under.
	 * @param true|WP_Error $answer   The answer that was just given.
	 */
	private static function settled( CallIdentity $identity, true|WP_Error $answer ): true|WP_Error {
		return $identity->holds() ? $answer : self::context_changed();
	}

	/**
	 * The error of a call whose user or site could not be read, or is not the one it began under: the usual "not allowed" sentence of a forbidden outcome (code mcp_forbidden, status 403) with the fixed reason
	 * request_context_changed, nothing that was read and no exception text.
	 */
	private static function context_changed(): WP_Error {
		return Fail::from( Outcome::refused( Outcome::FORBIDDEN, array(), false, 'request_context_changed' ) );
	}

	/**
	 * Whether the call is the preview of an image suggestion: the one tool ai-suggestion-preview of the AI family with the kind alt exactly (a real text; anything else is judged as every other call, and the Validator
	 * refuses a kind that is not in the list later).
	 *
	 * @param Tool  $tool The tool.
	 * @param mixed $args The arguments as they arrived.
	 */
	private static function is_image_preview( Tool $tool, mixed $args ): bool {
		return Tool::FAMILY_AI === $tool->family && 'ai-suggestion-preview' === $tool->name && is_array( $args ) && Kind::ALT === ( $args['kind'] ?? null );
	}

	/**
	 * A positive whole number argument, null when it is missing or anything else (a text, a decimal, zero, a list).
	 *
	 * @param mixed  $args The arguments as they arrived.
	 * @param string $name The field.
	 */
	private static function positive( mixed $args, string $name ): ?int {
		return is_array( $args ) && isset( $args[ $name ] ) && is_int( $args[ $name ] ) && $args[ $name ] > 0 ? $args[ $name ] : null;
	}

	/**
	 * The error of a call that does not name the object it needs.
	 */
	private static function no_object(): WP_Error {
		return Fail::error( 'mcp_invalid_input', 'The input was refused. Fields: the object this tool works on is missing or not valid.', 400 );
	}
}
