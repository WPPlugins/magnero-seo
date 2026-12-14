<?php
/**
 * Builds the special sitemap services of a site.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\SpecialSitemaps;

use Closure;
use MagneroSEO\Domain\PageDefaults;
use MagneroSEO\Infrastructure\WordPress\Analysis\MetaDocuments;
use MagneroSEO\Infrastructure\WordPress\Connections\OptionDocuments;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use MagneroSEO\Infrastructure\WordPress\PluginInspector;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use MagneroSEO\Infrastructure\WordPress\Sitemap\MetaRows;
use MagneroSEO\Infrastructure\WordPress\Sitemap\PostRows;
use WP_Rewrite;

/**
 * The one place that puts the services of the news sitemap, the video sitemap and the podcast feed together, so the bootstrap names the two stored
 * names (the registered option of the configuration and the registered post meta key of the documents), the optional meta key of the schema document and
 * the one permission object, and gets the services back. Nothing is read, written, hooked or queried here: every object is only built, except that the
 * metadata reader of the posts is MetaRows::pinned() of the global database, bound to the site this was called on before anything else is built (its metadata reader refuses with a fixed
 * error when it is reached on another site; a site that cannot be proven gives a reader that is closed for good, and a missing database is a TypeError of that factory). That binds this one reader only: a path that never reaches it is not refused, and the candidates, the rows, the judge, the
 * option and the permission are not guarded by that frame. No storage name is written in this class: they are all arguments.
 *
 * - management: every read and every change of the module (the settings screen, the editor box and the MCP tools share it);
 * - output: the files themselves, hooked by the module only while it is on;
 * - sources: the three sources and the facts of a build (what the editor shows as a preview and what the files list are the very same objects);
 * - docs: the storage of the document of a post, for the editor box;
 * - config: the storage of the configuration (cached reads for the switch).
 */
final class Services {

	/**
	 * Creates the holder.
	 *
	 * @param ConfigStore   $config     The stored configuration.
	 * @param PostDocuments $docs       The stored documents of the posts.
	 * @param Sources       $sources    The three sources.
	 * @param Management    $management The reads and the changes.
	 * @param Output        $output     The files.
	 */
	public function __construct(
		public readonly ConfigStore $config,
		public readonly PostDocuments $docs,
		public readonly Sources $sources,
		public readonly Management $management,
		public readonly Output $output,
	) {
	}

	/**
	 * The store of the switch alone: what the bootstrap reads once, from one autoloaded row, to give the module registry its choice. Nothing else of the
	 * module is built for it.
	 *
	 * @param string $option The registered name of the configuration row.
	 */
	public static function config_store( string $option ): ConfigStore {
		return new ConfigStore( new OptionDocuments( $option, true ) );
	}

	/**
	 * The services of the running site.
	 *
	 * @param array{config: string, doc: string} $names      The registered names of the two stored rows: the option of the configuration and the post meta key of the documents.
	 * @param string|null                        $schema_key The post meta key of the advanced schema document, null when the schema videos are not available.
	 * @param Rights                             $rights     Who may do what (Rights::for_site() with the gate and the object rights).
	 * @param SettingsRepository                 $settings   The site settings.
	 * @param PluginInspector                    $inspector  Detector of other SEO plugins.
	 * @param ObjectSupport                      $support    The post types that carry Magnero SEO data.
	 * @param PageDefaults|null                  $defaults   The defaults of the pages of the optional modules (the very object the head and the sitemaps ask); null for none.
	 * @param Closure|null                       $redirected Takes an absolute path and returns whether a redirect rule of the product claims it; null when none is asked.
	 * @param Closure|null                       $now        Returns the moment, Unix seconds UTC; the time of the server when none is given.
	 * @param Closure|null                       $uuid       Returns a new random GUID; a version 4 UUID of WordPress when none is given.
	 * @param Closure|null                       $finish     Ends the request after a file was served; exit when none is given.
	 */
	public static function for_site( array $names, ?string $schema_key, Rights $rights, SettingsRepository $settings, PluginInspector $inspector, ObjectSupport $support, ?PageDefaults $defaults = null, ?Closure $redirected = null, ?Closure $now = null, ?Closure $uuid = null, ?Closure $finish = null ): self {
		global $wpdb;

		$meta_rows = MetaRows::pinned( $wpdb );

		$now  ??= static fn (): int => time();
		$uuid ??= static fn (): string => strtolower( wp_generate_uuid4() );

		$home       = static fn (): string => home_url( '/' );
		$public     = static fn (): bool => (bool) get_option( 'blog_public' );
		$candidates = new Candidates( $wpdb );
		$loader     = new RowLoader( $wpdb, new PostRows( $wpdb ) );
		$reader     = new Reader( $meta_rows );
		$judge      = new PostJudge( $support, $defaults, $redirected );
		$schema     = null === $schema_key ? null : new SchemaVideos( $schema_key );
		$sources    = new Sources(
			new NewsSource( $candidates, $loader, $reader, $judge, $names['doc'] ),
			new VideoSource( $candidates, $loader, $reader, $judge, $names['doc'], $schema ),
			new PodcastSource( $candidates, $loader, $reader, $judge, $names['doc'] ),
			$settings,
			$home,
			$public
		);
		$config     = self::config_store( $names['config'] );
		$docs       = new PostDocuments( new MetaDocuments(), $names['doc'] );
		$facts      = static function () use ( $home, $public, $inspector ): array {
			global $wp_rewrite;

			return array(
				'home'   => $home(),
				'pretty' => $wp_rewrite instanceof WP_Rewrite && $wp_rewrite->using_permalinks(),
				'public' => $public(),
				'owns'   => $inspector->owns_frontend(),
			);
		};

		return new self(
			$config,
			$docs,
			$sources,
			new Management( $config, $docs, $rights, $sources, $candidates, $support, new LocalAttachments(), $facts, $now, $uuid ),
			new Output( $config, $sources, $inspector, $now, $finish )
		);
	}
}
