<?php
/**
 * The SEO document of a post, as the sidebar of the block editor reads and writes it.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Editor;

use Closure;
use MagneroSEO\Domain\Editor\FieldGroups;
use MagneroSEO\Domain\Editor\Outcome;
use MagneroSEO\Domain\Editor\Token;
use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\MetaSchema;
use MagneroSEO\Infrastructure\Lazy;
use MagneroSEO\Infrastructure\WordPress\Access;
use MagneroSEO\Infrastructure\WordPress\Localization\MetaIssueMessages;
use MagneroSEO\Infrastructure\WordPress\MetaRepository;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use MagneroSEO\Infrastructure\WordPress\Technical\Management as TechnicalManagement;
use MagneroSEO\Infrastructure\WordPress\Technical\Result as TechnicalResult;
use WP_Error;

/**
 * The one reader and writer of the "_magneroseo_meta" document for the sidebar. The 22 fields of the document are shown by three tabs (the fourteen base fields, the eight advanced robots
 * directives and, among the base fields, the three schema choices) but they are ONE stored row, so they are ONE write: the sidebar sends the fields it changed in one patch and this class
 * applies it with MetaRepository::patch_from(), which changes the row only while it still holds the exact bytes that fresh() read. The browser never receives those bytes: it receives a
 * token of them (Token, an HMAC keyed by a secret of the site), and a write whose token is not the token of the row as it is stored now is a CONFLICT and writes nothing.
 *
 * Rights (asked first, for a read and for a write, and again right before the write):
 *  - the base fields: WordPress's own right on the post that carries the product's data (Access::edit_post: signed in, a supported type, edit_post). The content permission of the role policy
 *    does not govern them, as it never has;
 *  - the robots fields: the technical module's rule, which is the WordPress right on the post AND the content permission (TechnicalManagement::object_robots() asks it and answers FORBIDDEN).
 *    A request that names a robots field without that right is refused whole; nothing is written.
 *
 * Reading never writes and never creates a default. Writing never goes through MetaRepository::patch(), the read-merge-write that has no revision: that is the unsafe path this class exists
 * to avoid. Nothing is retried: a CONFLICT is an answer the person decides on. A stored document of a newer or unknown version, or a damaged one, is BLOCKED and never replaced; a database
 * that did not answer provably is UNAVAILABLE and never read as "no document".
 */
final class MetaPart {

	/**
	 * Creates the part.
	 *
	 * @param MetaRepository          $posts     The SEO documents of posts.
	 * @param Access                  $access    The object rights.
	 * @param Lazy                    $technical The technical module's management service (the right on the robots fields and the tag they write).
	 * @param Closure                 $key       Receives nothing, answers the secret the tokens are keyed with.
	 * @param SettingsRepository|null $settings  The site settings, which say which template variables of the ACF mappings the templates of a post may use; the settings of this site when null.
	 *
	 * @phpstan-param Lazy<TechnicalManagement> $technical
	 * @phpstan-param Closure(): string $key
	 */
	public function __construct(
		private readonly MetaRepository $posts,
		private readonly Access $access,
		private readonly Lazy $technical,
		private readonly Closure $key,
		private readonly ?SettingsRepository $settings = null,
	) {
	}

	/**
	 * The variable names of the ACF mappings that the templates of a post may use: the mappings of the current settings whose scope holds the post type of the post, none for a post that is
	 * not there. The same list every other writer of the document uses, so the sidebar, the classic box, the REST routes and the tools all judge a template alike.
	 *
	 * @param int $post_id The post.
	 * @return list<string>
	 */
	public function variables( int $post_id ): array {
		$type = get_post_type( $post_id );

		return is_string( $type ) ? ( $this->settings ?? new SettingsRepository() )->get()->acf_tokens( $type ) : array();
	}

	/**
	 * What the sidebar shows of the document of a post: the token of the exact basis, the fourteen base fields and the eight robots fields (the robots ones only for a person who has the right
	 * to them), with what the robots fields would write.
	 *
	 * @param int $post_id The post.
	 * @return array{meta: array<string, mixed>, robots: array<string, mixed>, document: array<string, string|bool>}
	 */
	public function read( int $post_id ): array {
		$allowed = $this->access->edit_post( $post_id );

		if ( $allowed instanceof WP_Error ) {
			return array(
				'meta'     => array( 'state' => self::refusal( $allowed ) ),
				'robots'   => array( 'state' => self::refusal( $allowed ) ),
				'document' => array(),
			);
		}

		$basis = $this->posts->fresh( $post_id );

		if ( MetaRepository::FRESH_UNAVAILABLE === $basis['state'] ) {
			return array(
				'meta'     => array( 'state' => Outcome::UNAVAILABLE ),
				'robots'   => array( 'state' => Outcome::UNAVAILABLE ),
				'document' => array(),
			);
		}

		if ( MetaRepository::FRESH_BLOCKED === $basis['state'] ) {
			$reason = null === $basis['blocker'] ? 'corrupt_document' : $basis['blocker']->code;

			return array(
				'meta'     => array(
					'state'  => Outcome::BLOCKED,
					'reason' => $reason,
				),
				'robots'   => array(
					'state'  => Outcome::BLOCKED,
					'reason' => $reason,
				),
				'document' => array(),
			);
		}

		$document = $basis['document'];
		$expanded = MetaSchema::expand( $document );

		return array(
			'meta'     => array(
				'state'     => 'ok',
				'token'     => $this->token( $post_id, $basis ),
				'fields'    => array_intersect_key( $expanded, array_flip( FieldGroups::base() ) ),
				'variables' => $this->variables( $post_id ),
			),
			'robots'   => $this->robots( $post_id, $expanded ),
			'document' => $document,
		);
	}

	/**
	 * Judges the fields of a request before anything is written: the rights (the base ones for every request, the robots one for a request that names a robots field) and the whole patch
	 * against the rules of the document (nothing is cut: a value that the document would shorten or drop is refused here).
	 *
	 * @param int                                 $post_id The post.
	 * @param array<string, string|bool|int|null> $fields  The fields of the request.
	 * @return array{outcome: string, issues: list<Issue>} The outcome is empty when the request may go on.
	 */
	public function check( int $post_id, array $fields ): array {
		$allowed = $this->access->edit_post( $post_id );

		if ( $allowed instanceof WP_Error ) {
			return array(
				'outcome' => self::refusal( $allowed ),
				'issues'  => array(),
			);
		}

		if ( FieldGroups::has_robots( $fields ) && ! $this->robots_allowed( $post_id ) ) {
			return array(
				'outcome' => Outcome::FORBIDDEN,
				'issues'  => array(),
			);
		}

		$issues = array();

		// ONE snapshot of the variable names judges the fields and gives each sentence its language, before the path is prefixed (the original issue objects are never changed).
		$variables = $this->variables( $post_id );

		foreach ( MetaSchema::validate( $fields, $variables ) as $issue ) {
			$issues[] = new Issue( 'meta.fields.' . $issue->path, $issue->code, MetaIssueMessages::message( $issue, $fields, $variables ) );
		}

		return array(
			'outcome' => array() === $issues ? '' : Outcome::INVALID,
			'issues'  => $issues,
		);
	}

	/**
	 * Writes the fields of a request in ONE compare-and-swap, from a fresh read of the row, only while the token of that read is the token the request carries.
	 *
	 * @param int                                 $post_id The post.
	 * @param string                              $token   The token of the document the edits are based on.
	 * @param array<string, string|bool|int|null> $fields  The fields to change (null unsets one).
	 * @return array{outcome: string, note: string, events: bool}
	 */
	public function write( int $post_id, string $token, array $fields ): array {
		$checked = $this->check( $post_id, $fields );

		if ( '' !== $checked['outcome'] ) {
			return self::answer( $checked['outcome'] );
		}

		$basis = $this->posts->fresh( $post_id );

		if ( MetaRepository::FRESH_UNAVAILABLE === $basis['state'] ) {
			return self::answer( Outcome::UNAVAILABLE );
		}

		if ( MetaRepository::FRESH_BLOCKED === $basis['state'] ) {
			return self::answer( Outcome::BLOCKED, null === $basis['blocker'] ? 'corrupt_document' : $basis['blocker']->code );
		}

		// The first check: the document is the one the edits were made on. The second is the compare-and-swap on the exact bytes below.
		if ( ! Token::matches( $this->token( $post_id, $basis ), $token ) ) {
			return self::answer( Outcome::CONFLICT );
		}

		$written = $this->posts->patch_from( $post_id, $basis, MetaSchema::normalize_patch( $fields ) );

		return match ( $written['status'] ) {
			MetaRepository::WRITE_WRITTEN => self::answer( Outcome::SAVED, '', $written['events'] ),
			MetaRepository::WRITE_UNCHANGED => self::answer( Outcome::UNCHANGED ),
			MetaRepository::WRITE_STALE => self::answer( Outcome::CONFLICT ),
			MetaRepository::WRITE_BLOCKED => self::answer( Outcome::BLOCKED, 'blocked_basis' ),
			default => self::answer( Outcome::FAILED, $written['note'] ),
		};
	}

	/**
	 * The token of the exact basis fresh() answered.
	 *
	 * @param int                  $post_id The post.
	 * @param array<string, mixed> $basis   What MetaRepository::fresh() answered (a row or no row).
	 */
	private function token( int $post_id, array $basis ): string {
		$state  = is_string( $basis['state'] ?? null ) ? $basis['state'] : '';
		$meta   = is_int( $basis['meta_id'] ?? null ) ? $basis['meta_id'] : 0;
		$raw    = is_string( $basis['raw'] ?? null ) ? $basis['raw'] : null;
		$secret = ( $this->key )();

		return Token::of( $post_id, $state, $meta, $raw, is_string( $secret ) ? $secret : '' );
	}

	/**
	 * The robots part of a read: the eight fields of the document and what they write, for a person who has the right to them.
	 *
	 * @param int                  $post_id  The post.
	 * @param array<string, mixed> $expanded The document with every field present (null for unset).
	 * @return array<string, mixed>
	 */
	private function robots( int $post_id, array $expanded ): array {
		$result = $this->technical->get()->object_robots( 'post', $post_id );

		if ( TechnicalResult::FORBIDDEN === $result->code || TechnicalResult::NOT_FOUND === $result->code ) {
			return array( 'state' => Outcome::FORBIDDEN );
		}

		$fields = array_intersect_key( $expanded, array_flip( FieldGroups::robots() ) );

		if ( TechnicalResult::BLOCKED === $result->code ) {
			return array( 'state' => Outcome::BLOCKED );
		}

		if ( ! $result->is_ok() ) {
			return array(
				'state'  => 'ok',
				'fields' => $fields,
				'tag'    => null,
			);
		}

		return array(
			'state'          => 'ok',
			'fields'         => $fields,
			'tag'            => $result->data['tag'] ?? array(),
			'effective'      => $result->data['effective'] ?? array(),
			'module_enabled' => true === ( $result->data['module_enabled'] ?? false ),
		);
	}

	/**
	 * Whether the current person may read and change the robots fields of the post (the technical module asks the WordPress right on the post and the content permission, in that order).
	 *
	 * @param int $post_id The post.
	 */
	private function robots_allowed( int $post_id ): bool {
		$code = $this->technical->get()->object_robots( 'post', $post_id )->code;

		return TechnicalResult::FORBIDDEN !== $code && TechnicalResult::NOT_FOUND !== $code;
	}

	/**
	 * The outcome word of a refusal of the object right.
	 *
	 * @param WP_Error $error What Access answered.
	 */
	private static function refusal( WP_Error $error ): string {
		return 'magneroseo_not_found' === $error->get_error_code() ? Outcome::NOT_FOUND : Outcome::FORBIDDEN;
	}

	/**
	 * The answer of a write.
	 *
	 * @param string $outcome One of the Outcome constants.
	 * @param string $note    A fixed word that says what is known when the outcome is not a good one (never a stored value).
	 * @param bool   $events  Whether every listener of the write ran.
	 * @return array{outcome: string, note: string, events: bool}
	 */
	private static function answer( string $outcome, string $note = '', bool $events = true ): array {
		return array(
			'outcome' => $outcome,
			'note'    => $note,
			'events'  => $events,
		);
	}
}
