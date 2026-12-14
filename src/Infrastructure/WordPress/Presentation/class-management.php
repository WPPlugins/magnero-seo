<?php
/**
 * The one service behind the settings and the diagnostics of the public SEO projection.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Presentation;

use MagneroSEO\Domain\Presentation\Answer;
use MagneroSEO\Domain\Presentation\BindingRules;
use MagneroSEO\Domain\Presentation\Fields;
use MagneroSEO\Domain\Presentation\Limits;
use MagneroSEO\Domain\Presentation\PresentationSettings;
use MagneroSEO\Domain\Presentation\Reason;
use MagneroSEO\Domain\Presentation\Subject;
use MagneroSEO\Infrastructure\WordPress\RestController;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;

/**
 * What the admin screen of the projection and the MCP tools both call, so that the two cannot disagree. It adds no rule of its own: the rules are the domain's (PresentationSettings
 * validates every switch, the projection service decides every page), the rights are the closures of Rights, and every write is made from a fresh read.
 *
 * The settings (snapshot(), update()): read and changed only with the SETTINGS permission. A change carries the revision it was based on (the first twenty digits of the SHA-256 of the exact
 * stored text); a stored document at another revision refuses the change as STALE and nothing is written, and the write itself is a compare-and-swap on the exact stored bytes
 * (SettingsStore), so a second writer can only cost a STALE, never an overwrite. The WHOLE patch is read before anything is written: one refused value refuses the patch and names every refused
 * field (INVALID). A stored document of a newer version, a damaged one or one that is not exactly what this build writes is BLOCKED: it is shown as blocked, never read for output and never
 * replaced. dry_run does the same checks and writes nothing. No switch here turns on the metadata, social or schema module of the site: the projection only describes the parts that are on.
 *
 * What the projection is (status(), with the REPORTS permission): the switches and what they make true, the modules of the site it depends on, the routes, the fields and the limits.
 *
 * What the projection says about a page (project_url(), preview_post(), preview_term()): the same Projection the route gives, with the diagnostics of an authorized person. The address of any
 * page needs the SETTINGS permission (its reasons tell a draft exists there); a post or a term needs the WordPress right on that very object and the CONTENT permission, asked first, and a
 * post that is not public is then described as what it is. Nothing here requests an address, writes, caches or schedules anything, whatever the module switches say: reading what the projection
 * WOULD say before it is switched on is the point of the diagnostics.
 */
final class Management {

	/**
	 * Creates the service.
	 *
	 * @param SettingsStore      $store         The settings of the projection.
	 * @param Rights             $rights        Who may do what.
	 * @param ProjectionService  $projection    The one service that projects a page.
	 * @param SettingsRepository $site_settings The settings of the site (which of the three parts are on).
	 */
	public function __construct(
		private readonly SettingsStore $store,
		private readonly Rights $rights,
		private readonly ProjectionService $projection,
		private readonly SettingsRepository $site_settings,
	) {
	}

	/**
	 * The words and lists the screens and the tools offer: nothing is stored here.
	 *
	 * @return array<string, mixed>
	 */
	public static function catalog(): array {
		return array(
			'fields'    => Fields::KINDS,
			'source'    => BindingRules::SOURCE,
			'blocks'    => BindingRules::BLOCKS,
			'contexts'  => array(
				'supported'   => array( 'post, page and custom post type, published and public (and the pages of a post split with the nextpage marker)', 'the front page and the posts page', 'the posts index (and its pages)', 'term archives of public taxonomies (and their pages)', 'archives of public post types (and their pages)', 'author archives (and their pages)', 'date archives (the first page, when a published post is there)' ),
				'unsupported' => array( 'search results', 'feeds', 'embeds', 'attachment pages', 'pages of comments', 'several terms at once', 'later pages of a date archive', 'admin, login, REST and other internal paths', 'preview addresses' ),
			),
			'limits'    => array(
				'url_bytes'      => Limits::URL_BYTES,
				'text_bytes'     => Limits::TEXT_BYTES,
				'html_bytes'     => Limits::HTML_BYTES,
				'schema_nodes'   => Limits::SCHEMA_NODES,
				'schema_bytes'   => Limits::SCHEMA_BYTES,
				'response_bytes' => Limits::RESPONSE_BYTES,
				'public_max_age' => Limits::PUBLIC_MAX_AGE,
			),
			'refusals'  => Reason::ALL,
			'not_built' => array( 'support for every page builder, WPML, Polylang or multisite is not claimed', 'the robots tag of a real page also carries the directives of core and of other code' ),
		);
	}

	/**
	 * What the projection is on this site, with the revision of its settings; null when the current person may not read the reports.
	 *
	 * @return array<string, mixed>|null
	 */
	public function status(): ?array {
		if ( ! $this->rights->reports() ) {
			return null;
		}

		$settings = $this->store->settings();
		$site     = $this->site_settings->get();
		$shown    = null === $settings ? PresentationSettings::defaults() : $settings;

		return array(
			'state'     => $this->store->state(),
			'revision'  => $this->store->revision(),
			'switches'  => self::switches( $shown ),
			'effective' => array(
				'rest'    => null !== $settings && $settings->rest_on(),
				'preview' => null !== $settings && $settings->preview_on(),
				'blocks'  => null !== $settings && $settings->blocks_on(),
			),
			'site'      => array(
				'metadata_module' => $site->metadata_enabled(),
				'social_module'   => $site->social_enabled(),
				'schema_module'   => $site->schema_enabled(),
				'indexable'       => (bool) get_option( 'blog_public' ),
				'other_provider'  => $this->projection->provider_active(),
			),
			'routes'    => array(
				'public'  => rest_url( RestController::ROUTE_NAMESPACE . RestRoutes::HEAD ),
				'preview' => rest_url( RestController::ROUTE_NAMESPACE . RestRoutes::PREVIEW ),
				'status'  => rest_url( RestController::ROUTE_NAMESPACE . RestRoutes::STATUS ),
			),
			'catalog'   => self::catalog(),
		);
	}

	/**
	 * The settings as they are stored, with their revision; null when the current person may not read them.
	 *
	 * @return array<string, mixed>|null
	 */
	public function snapshot(): ?array {
		if ( ! $this->rights->settings() ) {
			return null;
		}

		$fresh = $this->store->fresh();

		return array(
			'state'    => $fresh['state'],
			'revision' => SettingsStore::revision_of( $fresh['raw'] ),
			'settings' => null === $fresh['settings'] ? null : self::switches( $fresh['settings'] ),
		);
	}

	/**
	 * Changes the switches, or checks and previews the change with $dry.
	 *
	 * @param array<array-key, mixed> $patch             The switches to change (see PresentationSettings).
	 * @param string                  $expected_revision The revision the change is based on.
	 * @param bool                    $dry               Whether to only check and preview.
	 */
	public function update( array $patch, string $expected_revision, bool $dry ): Result {
		if ( ! $this->rights->settings() ) {
			return new Result( Result::FORBIDDEN );
		}

		$basis = $this->store->fresh();

		if ( null === $basis['settings'] || ! in_array( $basis['state'], array( PresentationSettings::ABSENT, PresentationSettings::CURRENT ), true ) ) {
			return new Result( Result::BLOCKED );
		}

		$revision = SettingsStore::revision_of( $basis['raw'] );

		if ( ! hash_equals( $revision, $expected_revision ) ) {
			return new Result( Result::STALE, array(), array(), $revision );
		}

		$applied = $basis['settings']->with_patch( $patch );

		if ( null === $applied['settings'] ) {
			return new Result( Result::INVALID, array(), $applied['issues'], $revision );
		}

		$after = $applied['settings'];
		$data  = array(
			'changed'  => $after->to_array() !== $basis['settings']->to_array(),
			'settings' => self::switches( $after ),
		);

		if ( ! $data['changed'] ) {
			return new Result( Result::UNCHANGED, $data, array(), $revision );
		}

		if ( $dry ) {
			return new Result( Result::OK, array( 'dry_run' => true ) + $data, array(), $revision );
		}

		$saved = $this->store->save( $after, $basis );

		if ( SettingsStore::SAVED !== $saved ) {
			return new Result(
				match ( $saved ) {
					SettingsStore::BLOCKED => Result::BLOCKED,
					SettingsStore::STALE => Result::STALE,
					default => Result::FAILED,
				},
				array(),
				array(),
				SettingsStore::revision_of( $this->store->fresh()['raw'] )
			);
		}

		return new Result( Result::OK, $data, array(), SettingsStore::revision_of( $this->store->fresh()['raw'] ) );
	}

	/**
	 * The projection of the page that an address names, with the reason and the notes of an authorized person.
	 *
	 * @param string $url The address, a bounded http(s) address of this site; nothing is requested.
	 */
	public function project_url( string $url ): Result {
		if ( ! $this->rights->settings() ) {
			return new Result( Result::FORBIDDEN );
		}

		$run = $this->projection->by_url( $url );

		return new Result( Result::OK, self::shown( $run['answer'], $run['subject'], $run['notes'] ) );
	}

	/**
	 * The projection of one post as it is now, for a person who may edit it: a post that is not public is described as what it is.
	 *
	 * @param int $post_id The post ID.
	 */
	public function preview_post( int $post_id ): Result {
		if ( ! $this->rights->post( $post_id ) ) {
			return new Result( Result::FORBIDDEN );
		}

		$subject = Subject::singular( $post_id );

		if ( null === $subject ) {
			return new Result( Result::NOT_FOUND );
		}

		return new Result( Result::OK, self::shown( $this->projection->by_subject( $subject, true ), $subject, array() ) );
	}

	/**
	 * The projection of one term as it is now, for a person who may edit it.
	 *
	 * @param int    $term_id  The term ID.
	 * @param string $taxonomy The taxonomy of the term.
	 */
	public function preview_term( int $term_id, string $taxonomy ): Result {
		if ( ! $this->rights->term( $term_id ) ) {
			return new Result( Result::FORBIDDEN );
		}

		$subject = Subject::term( $term_id, $taxonomy );

		if ( null === $subject ) {
			return new Result( Result::NOT_FOUND );
		}

		return new Result( Result::OK, self::shown( $this->projection->by_subject( $subject, true ), $subject, array() ) );
	}

	/**
	 * What a projection call shows an authorized person: whether there is a projection, the exact reason when there is none, the page, the notes and the projection with its diagnostics.
	 * An answer that is over the bound of the whole answer is refused here too (nothing is cut).
	 *
	 * @param Answer             $answer  The answer of the projection service.
	 * @param Subject|null       $subject The page that was found, null when none was.
	 * @param array<int, string> $notes   The fixed notes of the address reader.
	 * @return array<string, mixed>
	 *
	 * @phpstan-param list<string> $notes
	 */
	private static function shown( Answer $answer, ?Subject $subject, array $notes ): array {
		$data = array(
			'available'   => $answer->is_ok(),
			'reason'      => $answer->reason,
			'page'        => null === $subject ? null : $subject->to_array(),
			'notes'       => $notes,
			'projection'  => null,
			'diagnostics' => array(),
		);

		if ( null !== $answer->projection ) {
			$public = $answer->projection->public_array();
			$text   = wp_json_encode( $public );

			if ( ! is_string( $text ) || strlen( $text ) > Limits::RESPONSE_BYTES ) {
				$data['available'] = false;
				$data['reason']    = Reason::OVER_BUDGET;

				return $data;
			}

			$data['projection']  = $public;
			$data['diagnostics'] = $answer->projection->diagnostics;
		}

		return $data;
	}

	/**
	 * The switches as the screens and the tools show them (the version of the document is not a switch).
	 *
	 * @param PresentationSettings $settings The settings.
	 * @return array<string, bool>
	 */
	private static function switches( PresentationSettings $settings ): array {
		return array(
			'enabled' => $settings->enabled(),
			'rest'    => $settings->rest(),
			'preview' => $settings->preview(),
			'blocks'  => $settings->blocks(),
		);
	}
}
