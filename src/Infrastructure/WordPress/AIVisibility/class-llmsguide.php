<?php
/**
 * Builds the llms.txt guide from the public pages of the site.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\AIVisibility;

use MagneroSEO\Domain\AIVisibility\Group;
use MagneroSEO\Domain\AIVisibility\Limits;
use MagneroSEO\Domain\AIVisibility\LlmsDocument;
use MagneroSEO\Domain\AIVisibility\LlmsEntry;
use MagneroSEO\Domain\AIVisibility\LlmsState;
use MagneroSEO\Domain\AIVisibility\Settings;
use MagneroSEO\Domain\IndexDecision;
use MagneroSEO\Domain\Indexing;
use MagneroSEO\Domain\MetaSchema;
use MagneroSEO\Domain\PageDefaults;
use MagneroSEO\Domain\Settings as SiteSettings;
use MagneroSEO\Domain\Sitemap\Eligibility;
use MagneroSEO\Domain\Sitemap\Entry;
use MagneroSEO\Infrastructure\WordPress\MetaRepository;
use MagneroSEO\Infrastructure\WordPress\ObjectContexts;
use MagneroSEO\Infrastructure\WordPress\ObjectFacts;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use MagneroSEO\Infrastructure\WordPress\Sitemap\MetaRows;
use MagneroSEO\Infrastructure\WordPress\Sitemap\MetaScope;
use MagneroSEO\Infrastructure\WordPress\Sitemap\SourceQuery;
use Throwable;
use WP_Post;

/**
 * Makes the text of the guide for the groups an administrator chose, at the time it is asked for, from what is public NOW. It reuses the lower layers that the sitemap reads its pages with, and nothing of the sitemap's own
 * settings: the bounded post query (SourceQuery: published, no password, ID ascending, keyset, never unlimited), the bounded reader of the stored SEO document (MetaScope over MetaRows: only the exact key, within a byte
 * budget), the shared description of a page for the policy (ObjectContexts::policy_post), THE shared indexing decision (Indexing::decide with the real settings of the site and the stored document of the page) and the pure
 * sitemap eligibility that turns that decision into an address or a fixed reason (Eligibility::accept: noindex in any form, a canonical that is not the page itself, another host, outside the site path). No second
 * indexing rule is written here and no sitemap switch is read, written or faked: the guide is its own opt-in, so the sitemap being off never empties it and the sitemap being on never fills it.
 *
 * What it does before it reads a single page: the site has to be public (a site that asks search engines not to index it gets no guide: SITE_PRIVATE), and the home address has to be at the root of a host (a home address
 * with a path gets no guide: SUBPATH_HOME). Then, for each group in order: an explicit list is read post by post (at most Limits::GROUP_IDS), a type is scanned in identifier order at most Limits::SCAN_ROWS rows to find
 * the first pages that are eligible (at most the limit of the group); a post that is restricted (not published, protected by a password) is never read, and the page a post became since the last request decides: nothing
 * is remembered between requests, so a page that became private, protected or noindex is not named from an old copy.
 *
 * What comes back is a state word (LlmsState), the text and its numbers. A guide without one eligible page is NO_CONTENT (SCAN_LIMIT when a scan ran out of rows before finding any), a guide over its bounds is OVER_BUDGET,
 * a reader that failed is UNREADABLE: none of them is served as a healthy file. "partial" says that a group could not be completed inside its scan window or its byte budget (the guide lists what was found, in a fixed order,
 * and says so on the screen).
 */
final class LlmsGuide {

	/**
	 * The most rows one request of a scan asks for.
	 */
	private const STEP = 100;

	/**
	 * Creates the builder. It only stores what it is given.
	 *
	 * @param SourceQuery        $query    The bounded post query.
	 * @param MetaRows           $rows     The bounded reader of the stored per-post document.
	 * @param SettingsRepository $site     The settings of the site (what the indexing decision reads).
	 * @param PageDefaults|null  $defaults The defaults of single pages that optional modules know (the shop's cart, checkout and account pages), null for none.
	 */
	public function __construct(
		private readonly SourceQuery $query,
		private readonly MetaRows $rows,
		private readonly SettingsRepository $site,
		private readonly ?PageDefaults $defaults = null,
	) {
	}

	/**
	 * Builds the guide.
	 *
	 * @param Settings $config    The settings (the guide's title, summary and groups).
	 * @param string   $site_name The name of the site, the title of a guide that has none of its own.
	 * @return array{state: string, text: string, bytes: int, entries: int, sections: int, partial: bool}
	 */
	public function build( Settings $config, string $site_name ): array {
		$none = static fn ( string $state, bool $partial = false ): array => array(
			'state'    => $state,
			'text'     => '',
			'bytes'    => 0,
			'entries'  => 0,
			'sections' => 0,
			'partial'  => $partial,
		);

		if ( ! $config->llms_ready() ) {
			return $none( LlmsState::DISABLED );
		}

		if ( ! (bool) get_option( 'blog_public' ) ) {
			return $none( LlmsState::SITE_PRIVATE );
		}

		$home = home_url( '/' );
		$path = wp_parse_url( $home, PHP_URL_PATH );

		if ( is_string( $path ) && '/' !== $path && '' !== $path ) {
			return $none( LlmsState::SUBPATH_HOME );
		}

		$partial  = false;
		$sections = array();

		try {
			$site = $this->site->get();

			foreach ( $config->groups() as $group ) {
				$sections[] = array(
					'title'   => $group->title,
					'entries' => array_values( Group::IDS === $group->kind ? $this->listed( $group, $site, $home, $partial ) : $this->scanned( $group, $site, $home, $partial ) ),
				);
			}
		} catch ( Throwable ) {
			// A reader that fails (the query, the stored rows, a budget that cannot take even the first row) is "unreadable": the guide is not served and nothing of the error is shown.
			return $none( LlmsState::UNREADABLE );
		}

		$rendered = LlmsDocument::render( '' !== $config->title() ? $config->title() : $site_name, $config->summary(), $sections );

		if ( is_string( $rendered ) ) {
			$state = match ( $rendered ) {
				'no_content' => $partial ? LlmsState::SCAN_LIMIT : LlmsState::NO_CONTENT,
				'over_budget' => LlmsState::OVER_BUDGET,
				default => LlmsState::UNREADABLE,
			};

			return $none( $state, $partial );
		}

		return array(
			'state'    => LlmsState::OK,
			'text'     => $rendered['text'],
			'bytes'    => $rendered['bytes'],
			'entries'  => $rendered['entries'],
			'sections' => $rendered['sections'],
			'partial'  => $partial,
		);
	}

	/**
	 * The entries of an explicit group: each post that is given, in the order of the list, that is public now.
	 *
	 * @param Group        $group   The group.
	 * @param SiteSettings $site    The settings of the site.
	 * @param string       $home    The absolute home address.
	 * @param bool         $partial Set to true when the byte budget of the stored rows ended before every post was judged.
	 * @return array<int, LlmsEntry>
	 */
	private function listed( Group $group, SiteSettings $site, string $home, bool &$partial ): array {
		$posts = array();

		foreach ( $group->ids as $id ) {
			$post = get_post( $id );

			if ( $post instanceof WP_Post && 'attachment' !== $post->post_type && is_post_type_viewable( $post->post_type ) ) {
				$posts[] = $post;
			}
		}

		$found = $this->judged( $posts, $site, $home, $partial );
		$out   = array();

		foreach ( $group->ids as $id ) {
			if ( isset( $found[ $id ] ) ) {
				$out[ $id ] = $found[ $id ];
			}
		}

		return $out;
	}

	/**
	 * The entries of a type group: the first pages of the type, in identifier order, that are public now, at most the limit of the group, found inside at most Limits::SCAN_ROWS scanned rows.
	 *
	 * @param Group        $group   The group.
	 * @param SiteSettings $site    The settings of the site.
	 * @param string       $home    The absolute home address.
	 * @param bool         $partial Set to true when the scan ended (rows or bytes) before the group was complete.
	 * @return array<int, LlmsEntry>
	 */
	private function scanned( Group $group, SiteSettings $site, string $home, bool &$partial ): array {
		if ( 'attachment' === $group->type || ! post_type_exists( $group->type ) || ! is_post_type_viewable( $group->type ) ) {
			return array();
		}

		$out     = array();
		$have    = 0;
		$after   = 0;
		$scanned = 0;
		$ended   = false;

		while ( $have < $group->limit && $scanned < Limits::SCAN_ROWS ) {
			$batch = $this->query->posts( $group->type, $after, min( self::STEP, Limits::SCAN_ROWS - $scanned ), Limits::ROW_BUDGET );

			if ( array() === $batch['scanned_ids'] ) {
				$ended = true;

				break;
			}

			$found = $this->judged( $batch['posts'], $site, $home, $partial );

			foreach ( $batch['scanned_ids'] as $id ) {
				if ( isset( $found[ $id ] ) && $have < $group->limit ) {
					$out[ $id ] = $found[ $id ];

					++$have;
				}
			}

			$after    = (int) end( $batch['scanned_ids'] );
			$scanned += count( $batch['scanned_ids'] );

			if ( $batch['exhausted'] ) {
				$ended = true;

				break;
			}
		}

		if ( $have < $group->limit && ! $ended ) {
			$partial = true;
		}

		return $out;
	}

	/**
	 * Judges posts with the shared indexing decision and the sitemap eligibility: the entry of each one that is public now, by identifier.
	 *
	 * @param array        $posts   The posts.
	 * @param SiteSettings $site    The settings of the site.
	 * @param string       $home    The absolute home address.
	 * @param bool         $partial Set to true when the byte budget of the stored rows ended before every post was judged.
	 * @return array<int, LlmsEntry>
	 *
	 * @phpstan-param list<WP_Post> $posts
	 */
	private function judged( array $posts, SiteSettings $site, string $home, bool &$partial ): array {
		$pending = array();

		foreach ( $posts as $post ) {
			if ( ! ObjectFacts::visibility( $post )['restricted'] ) {
				$pending[] = $post;
			}
		}

		// The bounded reader of the stored rows takes its posts in ascending order of identifier.
		usort( $pending, static fn ( WP_Post $first, WP_Post $second ): int => $first->ID <=> $second->ID );

		$scope   = MetaScope::prepare( $this->rows, $pending, array( MetaRepository::KEY ), Limits::META_BUDGET );
		$covered = $scope->covered();
		$list    = array_slice( $pending, 0, $covered );
		$values  = array();

		$scope->run(
			static function () use ( $list, &$values ): void {
				foreach ( $list as $post ) {
					$values[ $post->ID ] = get_post_meta( $post->ID, MetaRepository::KEY, true );
				}
			}
		);

		if ( $covered < count( $pending ) ) {
			$partial = true;
		}

		$out = array();

		foreach ( $list as $post ) {
			$decision = Indexing::decide( ObjectContexts::policy_post( $post, true, null !== $this->defaults && $this->defaults->noindex( $post->ID ) ), $site, MetaSchema::from_stored( $values[ $post->ID ] ?? null ) );

			$entry = $this->accepted( $post->ID, $decision, $home );

			if ( null !== $entry ) {
				$out[ $post->ID ] = new LlmsEntry( $entry->loc, $post->post_title, $post->post_excerpt );
			}
		}

		return $out;
	}

	/**
	 * The entry of a page the eligibility accepts, null for a fixed reason.
	 *
	 * @param int           $id       The post.
	 * @param IndexDecision $decision The shared decision.
	 * @param string        $home     The absolute home address.
	 */
	private function accepted( int $id, IndexDecision $decision, string $home ): ?Entry {
		$entry = Eligibility::accept( $id, $decision, $home );

		return $entry instanceof Entry ? $entry : null;
	}
}
