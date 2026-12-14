<?php
/**
 * The one service that reads, previews and changes the special sitemaps.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\SpecialSitemaps;

use Closure;
use InvalidArgumentException;
use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\SpecialSitemaps\Config;
use MagneroSEO\Domain\SpecialSitemaps\Fields;
use MagneroSEO\Domain\SpecialSitemaps\Limits;
use MagneroSEO\Domain\SpecialSitemaps\PostDocument;
use MagneroSEO\Domain\SpecialSitemaps\Report;
use MagneroSEO\Domain\SpecialSitemaps\Result;
use MagneroSEO\Domain\SpecialSitemaps\Revision;
use MagneroSEO\Domain\SpecialSitemaps\Route;
use MagneroSEO\Domain\SpecialSitemaps\Site;
use MagneroSEO\Domain\SpecialSitemaps\SpecialError;
use MagneroSEO\Domain\SpecialSitemaps\Xml;
use MagneroSEO\Infrastructure\WordPress\MetaRepository;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use RuntimeException;
use WP_Post;

/**
 * Read, preview and change the configuration of the news sitemap, the video sitemap and the podcast feed, and what each post says for them, with no
 * transport: the settings screen, the editor box and the MCP tools use the same methods and the same rules, so they cannot disagree.
 *
 * Rights, asked first by every call (a refusal is FORBIDDEN and nothing was read or changed): the configuration and its diagnostics need the SETTINGS
 * permission (Rights::settings(), an administrator today); anything about one post needs the WordPress right on that very post and the CONTENT
 * permission after it (Rights::post()), the same for a media library item an episode refers to. The nonce of a form and the switches of a tool are the
 * transport's own checks at its own boundary; they never replace these. A person may prepare the data of a post while an output is off; whether anything
 * is published is decided later, for every request, by the switch and by the shared indexing policy.
 *
 * Reads and previews and a dry run never write. A change is made from a fresh read and carries the revision the caller read (20 hexadecimal digits of the
 * canonical document): a stored document that is not at that revision is refused as STALE and the revision of the stored one is given back, so a newer
 * document is never overwritten. A stored document of a newer version or a damaged one is BLOCKED and never replaced. The write is a compare-and-swap on
 * the exact stored text, read back before it is called OK. The input is read strictly: an unknown field, a value of another type, an address that is not
 * public in form, a list over its bound refuses the WHOLE change with issues that name the fields, and nothing is applied, cut or repaired.
 *
 * After a write that really changed something and was read back, the action Names::EVENT is fired once (by its text, written out in the call because the
 * hook-name check of the plugin tools reads literal names only) with the scope ("config" or "post") and the post ID, for whatever keeps a copy of an output. It never fires for a refused, stale, blocked or failed write or for one that changed nothing. Nothing is
 * scheduled, no rewrite rule is flushed and nothing is sent to any server.
 */
final class Management {

	/**
	 * Creates the service. Nothing is read here.
	 *
	 * @param ConfigStore      $config      The stored configuration.
	 * @param PostDocuments    $docs        The stored documents of the posts.
	 * @param Rights           $rights      Who may do what.
	 * @param Sources          $sources     The three sources and the facts of a build.
	 * @param Candidates       $candidates  The keyset statements (the preview asks them whether the meta rows of the post are duplicated).
	 * @param ObjectSupport    $support     The post types that carry Magnero SEO data.
	 * @param LocalAttachments $attachments The reader of what the media library knows.
	 * @param Closure          $facts       Returns the facts of the request: array{home: string, pretty: bool, public: bool, owns: bool}.
	 * @param Closure          $now         Returns the moment, Unix seconds UTC.
	 * @param Closure          $uuid        Returns a new random GUID (a lower case UUID version 4).
	 */
	public function __construct(
		private readonly ConfigStore $config,
		private readonly PostDocuments $docs,
		private readonly Rights $rights,
		private readonly Sources $sources,
		private readonly Candidates $candidates,
		private readonly ObjectSupport $support,
		private readonly LocalAttachments $attachments,
		private readonly Closure $facts,
		private readonly Closure $now,
		private readonly Closure $uuid,
	) {
	}

	/**
	 * What the screen and the tools may show about the configuration and the files: the state and the revision of the stored document, each family with its
	 * settings and, while it is on and complete, the addresses of its files; whether the site is public and whether the product owns the front end (an
	 * output is written only then); the limits the code enforces. No post is read. Null when the caller may not manage the configuration.
	 *
	 * @return array<string, mixed>|null
	 */
	public function status(): ?array {
		if ( ! $this->rights->settings() ) {
			return null;
		}

		$basis  = $this->config->fresh();
		$config = $basis['config'] ?? Config::defaults();
		$facts  = $this->request_facts();

		$families = array();

		foreach ( Config::FAMILIES as $family ) {
			$families[ $family ] = array(
				'enabled'  => $config->family_enabled( $family ),
				'ready'    => $config->family_ready( $family ),
				'settings' => self::settings_of( $config, $family ),
				'files'    => $config->family_ready( $family ) ? $this->urls( $family, $facts ) : array(),
			);
		}

		return array(
			'state'     => $basis['state'],
			'readable'  => null !== $basis['config'],
			'revision'  => $config->revision(),
			'enabled'   => $config->any_enabled(),
			'families'  => $families,
			'serving'   => array(
				'site_public'   => $facts['public'],
				'owns_frontend' => $facts['owns'],
				'permalinks'    => $facts['pretty'] ? 'pretty' : 'plain',
			),
			'limits'    => Limits::to_array(),
			'statement' => 'The files are written only while the family is on and complete, the site is public and this product owns the front end of the site, and only for pages that the shared indexing policy accepts. They make no promise about what any search engine or directory shows, accepts or ranks.',
		);
	}

	/**
	 * Changes the configuration. The change is an object with any of the keys news, video and podcast; the keys of a family that are not given stay.
	 *
	 * @param array<array-key, mixed> $patch    The change.
	 * @param string                  $revision The revision of the configuration the caller read.
	 * @param bool                    $dry      Whether to only check and preview the change.
	 */
	public function config_patch( array $patch, string $revision, bool $dry = false ): Result {
		if ( ! $this->rights->settings() ) {
			return new Result( Result::FORBIDDEN );
		}

		$basis   = $this->config->fresh();
		$current = $basis['config'];

		if ( null === $current ) {
			return new Result( Result::BLOCKED );
		}

		if ( ! Revision::is_valid( $revision ) || ! hash_equals( $current->revision(), $revision ) ) {
			return new Result( Result::STALE, array(), $current->revision() );
		}

		$issues = array();
		$next   = $current->patched( $patch, $issues );

		if ( null !== $next ) {
			$this->check_runtime( $next, $issues );
		}

		if ( null === $next || array() !== $issues ) {
			return new Result( Result::INVALID, $issues );
		}

		$changed = self::changed_families( $current, $next );

		if ( array() === $changed ) {
			return new Result( Result::UNCHANGED, array(), $current->revision() );
		}

		if ( $dry ) {
			return new Result(
				Result::OK,
				array(),
				$current->revision(),
				array(
					'dry_run'     => true,
					'changed'     => $changed,
					'would_be'    => $next->revision(),
					'config'      => $next->to_array(),
					'any_enabled' => $next->any_enabled(),
				)
			);
		}

		$code = $this->config->write( $next, $basis );

		if ( Result::OK !== $code ) {
			$stored = Result::STALE === $code ? $this->config->fresh()['config'] : null;

			return new Result( $code, array(), null === $stored ? '' : $stored->revision() );
		}

		do_action( 'magneroseo_special_written', 'config', 0 );

		return new Result(
			Result::OK,
			array(),
			$next->revision(),
			array(
				'changed'     => $changed,
				'any_enabled' => $next->any_enabled(),
			)
		);
	}

	/**
	 * Runs one bounded build of a family and says what came of it, with the fixed words of every post that was left out: the counts and the first few cases.
	 * It writes nothing and sends nothing. The family has to be complete enough to build (its fields are there), on or not, so a person can see the effect
	 * before switching it on.
	 *
	 * @param string $family One of the Config::FAMILY_ words.
	 */
	public function diagnostics( string $family ): Result {
		if ( ! $this->rights->settings() ) {
			return new Result( Result::FORBIDDEN );
		}

		if ( ! in_array( $family, Config::FAMILIES, true ) ) {
			return new Result( Result::INVALID, array( Fields::issue( 'family', Fields::INVALID_CHOICE ) ) );
		}

		$config = $this->config->fresh()['config'];

		if ( null === $config ) {
			return new Result( Result::BLOCKED );
		}

		$report = new Report();
		$data   = array(
			'family'  => $family,
			'enabled' => $config->family_enabled( $family ),
		);

		if ( ! self::complete( $config, $family ) ) {
			$data['built']  = false;
			$data['reason'] = 'incomplete';
			$data['report'] = $report->to_array();

			return new Result( Result::OK, array(), $config->revision(), $data );
		}

		$scope = $this->sources->scope( $this->moment() );

		try {
			$data += $this->build( $family, $config, $scope, $report );
		} catch ( RuntimeException | InvalidArgumentException ) {
			return new Result( Result::FAILED );
		}

		$data['built']  = true;
		$data['report'] = $report->to_array();

		return new Result( Result::OK, array(), $config->revision(), $data );
	}

	/**
	 * What is stored for a post: the state, the revision a change has to carry, the news choice, the videos, the episode fields, what each is still missing
	 * and which families take the post type. A caller that may not edit the post gets FORBIDDEN and nothing is read.
	 *
	 * @param int $post_id The post ID.
	 */
	public function object_get( int $post_id ): Result {
		$post = $this->readable_post( $post_id );

		if ( $post instanceof Result ) {
			return $post;
		}

		$basis    = $this->docs->fresh( $post_id );
		$document = $basis['document'];
		$config   = $this->config->cached()['config'] ?? Config::defaults();

		return new Result( Result::OK, array(), $document->revision(), $this->document_view( $post, $document, $basis['state'], $config ) );
	}

	/**
	 * What the post would be in each output, now or after a change: for each family whether it is on, whether the post type is chosen, whether the post
	 * would be listed and the fixed words of why not. With a change it is checked like a real one (every issue refuses the preview) and the post is judged
	 * with the document as it would be afterwards; nothing is stored. Reads only.
	 *
	 * @param int                     $post_id The post ID.
	 * @param array<array-key, mixed> $patch   The change, empty for none.
	 */
	public function object_preview( int $post_id, array $patch = array() ): Result {
		$post = $this->readable_post( $post_id );

		if ( $post instanceof Result ) {
			return $post;
		}

		$basis = $this->docs->fresh( $post_id );

		if ( PostDocument::BLOCKED === $basis['state'] || PostDocument::CORRUPT === $basis['state'] ) {
			return new Result( Result::BLOCKED );
		}

		$document = $basis['document'];

		if ( array() !== $patch ) {
			$issues = array();
			$made   = $this->made( $document, $patch, $issues );

			if ( null === $made ) {
				return new Result( Result::INVALID, $issues );
			}

			$document = $made;
		}

		$config = $this->config->cached()['config'] ?? Config::defaults();
		$data   = $this->document_view( $post, $document, $basis['state'], $config );

		$data['would_change'] = $document->to_array() !== $basis['document']->to_array();
		$data['outputs']      = $this->outputs( $post, $document, $basis['state'], $config );

		return new Result( Result::OK, array(), $basis['document']->revision(), $data );
	}

	/**
	 * Changes what the outputs know about a post. The change is an object with any of the keys news, upsert_videos, remove_videos, episode and
	 * remove_episode (see PostDocument::apply()). An episode that gets data and has no GUID gets a new one now, here, once.
	 *
	 * @param int                     $post_id  The post ID.
	 * @param array<array-key, mixed> $patch    The change.
	 * @param string                  $revision The revision of the document the caller read.
	 * @param bool                    $dry      Whether to only check and preview the change.
	 */
	public function object_patch( int $post_id, array $patch, string $revision, bool $dry = false ): Result {
		$post = $this->readable_post( $post_id );

		if ( $post instanceof Result ) {
			return $post;
		}

		if ( array() === $patch ) {
			return new Result( Result::INVALID, array( Fields::issue( 'patch', Fields::REQUIRED ) ) );
		}

		if ( ! Revision::is_valid( $revision ) ) {
			return new Result( Result::INVALID, array( Fields::issue( 'expected_revision', Fields::INVALID_VALUE ) ) );
		}

		$issues = array();
		$make   = function ( PostDocument $before ) use ( $patch, &$issues ): ?PostDocument {
			$issues = array();

			return $this->made( $before, $patch, $issues );
		};

		if ( $dry ) {
			return $this->dry_run( $post, $revision, $make, $issues );
		}

		$done = $this->docs->apply( $post_id, $revision, $make );

		return $this->settled( $post_id, $done, $issues );
	}

	/**
	 * Removes what the outputs know about a post: videos by their identifiers and/or the episode fields (with the GUID). It cannot be undone, and the caller
	 * confirms it by the transport's own explicit step.
	 *
	 * @param int                $post_id        The post ID.
	 * @param array<int, string> $remove_videos  The identifiers of the videos to remove.
	 * @param bool               $remove_episode Whether the episode fields are removed.
	 * @param string             $revision       The revision of the document the caller read.
	 */
	public function object_delete( int $post_id, array $remove_videos, bool $remove_episode, string $revision ): Result {
		$patch = array();

		if ( array() !== $remove_videos ) {
			$patch['remove_videos'] = array_values( $remove_videos );
		}

		if ( $remove_episode ) {
			$patch['remove_episode'] = true;
		}

		return $this->object_patch( $post_id, $patch, $revision, false );
	}

	/**
	 * The public addresses of the files of a family, for the status and for the screen.
	 *
	 * @param string               $family One of the Config::FAMILY_ words.
	 * @param array<string, mixed> $facts  The facts of the request (see request_facts()).
	 * @return array<string, string> The word of the file ("file", "index") and its address; empty when the home address cannot be used.
	 */
	public function urls( string $family, array $facts ): array {
		try {
			$urls = array( 'file' => Route::file( $family )->url( $facts['home'], $facts['pretty'] ) );

			if ( Config::FAMILY_PODCAST !== $family ) {
				$urls['index'] = Route::index( $family )->url( $facts['home'], $facts['pretty'] );
			}

			return $urls;
		} catch ( InvalidArgumentException ) {
			return array();
		}
	}

	/**
	 * The facts of the request: the home address, the form of the addresses, whether the site is public and whether the product owns the front end.
	 *
	 * @return array{home: string, pretty: bool, public: bool, owns: bool}
	 */
	public function request_facts(): array {
		$facts = ( $this->facts )();

		return array(
			'home'   => is_string( $facts['home'] ?? null ) ? $facts['home'] : '',
			'pretty' => true === ( $facts['pretty'] ?? false ),
			'public' => true === ( $facts['public'] ?? false ),
			'owns'   => true === ( $facts['owns'] ?? false ),
		);
	}

	/**
	 * The post of an ID when the caller may read and change what the outputs know about it, or the refusal.
	 *
	 * @param int $post_id The post ID.
	 */
	private function readable_post( int $post_id ): WP_Post|Result {
		if ( ! $this->rights->post( $post_id ) ) {
			return new Result( Result::FORBIDDEN );
		}

		$post = get_post( $post_id );

		if ( ! $post instanceof WP_Post ) {
			return new Result( Result::NOT_FOUND );
		}

		if ( ! PostJudge::is_usable_type( (string) $post->post_type ) || ! $this->support->supports_post_type( (string) $post->post_type ) ) {
			return new Result( Result::INVALID, array( Fields::issue( 'post_id', Fields::NOT_AVAILABLE ) ) );
		}

		return $post;
	}

	/**
	 * Applies a change to a document in memory: the media library values of an episode are filled in first, then PostDocument::apply() reads everything
	 * strictly.
	 *
	 * @param PostDocument            $before The document the change is based on.
	 * @param array<array-key, mixed> $patch  The change.
	 * @param array<int, Issue>       $issues The issues; this call appends to it.
	 */
	private function made( PostDocument $before, array $patch, array &$issues ): ?PostDocument {
		$filled = $this->filled( $patch, $before, $issues );

		if ( array() !== $issues ) {
			return null;
		}

		return $before->apply( $filled, (string) ( $this->uuid )(), $issues );
	}

	/**
	 * Fills the address, the length and the media type of an episode from the media library item the change names, for the values the change does not give
	 * itself. When the item is another one than the stored episode's, the values that cannot be filled (the library did not store the size, say) are cleared
	 * rather than kept from the old item: a length of another file is never left behind. Nothing is measured and nothing is requested.
	 *
	 * @param array<array-key, mixed> $patch  The change.
	 * @param PostDocument            $before The document the change is based on.
	 * @param array<int, Issue>       $issues The issues; this call appends to it.
	 * @return array<array-key, mixed> The change, with the values filled in.
	 */
	private function filled( array $patch, PostDocument $before, array &$issues ): array {
		$episode = $patch['episode'] ?? null;

		if ( ! is_array( $episode ) || ! isset( $episode['attachment_id'] ) || ! is_int( $episode['attachment_id'] ) || $episode['attachment_id'] < 1 ) {
			return $patch;
		}

		$id      = $episode['attachment_id'];
		$current = $before->episode();

		if ( null !== $current && $current->attachment_id === $id ) {
			return $patch;
		}

		$facts = $this->rights->post( $id ) ? $this->attachments->describe( $id ) : null;

		if ( null === $facts ) {
			$issues[] = Fields::issue( 'episode.attachment_id', Fields::NOT_AVAILABLE );

			return $patch;
		}

		$values = array(
			'audio_url' => $facts['url'],
			'length'    => $facts['length'] > 0 ? $facts['length'] : null,
			'mime'      => '' === $facts['mime'] ? null : $facts['mime'],
		);

		foreach ( $values as $key => $value ) {
			if ( ! isset( $episode[ $key ] ) ) {
				$episode[ $key ] = $value;
			}
		}

		$patch['episode'] = $episode;

		return $patch;
	}

	/**
	 * The answer of a dry run of a change of a post: the same checks as a real change, nothing stored.
	 *
	 * @param WP_Post           $post     The post.
	 * @param string            $revision The revision the caller read.
	 * @param Closure           $make     Makes the new document from the stored one; it fills the issues.
	 * @param array<int, Issue> $issues   The issues the closure fills.
	 */
	private function dry_run( WP_Post $post, string $revision, Closure $make, array &$issues ): Result {
		$basis = $this->docs->fresh( (int) $post->ID );

		if ( PostDocument::BLOCKED === $basis['state'] || PostDocument::CORRUPT === $basis['state'] ) {
			return new Result( Result::BLOCKED );
		}

		$before = $basis['document'];

		if ( ! hash_equals( $before->revision(), $revision ) ) {
			return new Result( Result::STALE, array(), $before->revision() );
		}

		$after = $make( $before );

		if ( null === $after ) {
			return new Result( Result::INVALID, $issues );
		}

		if ( $after->to_array() === $before->to_array() ) {
			return new Result( Result::UNCHANGED, array(), $before->revision() );
		}

		$config = $this->config->cached()['config'] ?? Config::defaults();
		$data   = $this->document_view( $post, $after, $basis['state'], $config );

		$data['dry_run']  = true;
		$data['would_be'] = $after->revision();
		$data['outputs']  = $this->outputs( $post, $after, $basis['state'], $config );

		return new Result( Result::OK, array(), $before->revision(), $data );
	}

	/**
	 * Turns what the store said into the answer of a change, and announces a change that was stored.
	 *
	 * @param int                  $post_id The post ID.
	 * @param array<string, mixed> $done    The answer of PostDocuments::apply().
	 * @param array<int, Issue>    $issues  The issues the change made.
	 */
	private function settled( int $post_id, array $done, array $issues ): Result {
		$status   = is_string( $done['status'] ) ? $done['status'] : Result::FAILED;
		$revision = is_string( $done['revision'] ) ? $done['revision'] : '';

		if ( Result::INVALID === $status ) {
			return new Result( Result::INVALID, $issues );
		}

		if ( Result::OK !== $status && Result::UNCHANGED !== $status ) {
			return new Result( $status, array(), $revision );
		}

		$after  = $done['document'] instanceof PostDocument ? $done['document'] : null;
		$before = $done['before'] instanceof PostDocument ? $done['before'] : null;

		if ( Result::OK === $status && null !== $after && null !== $before && $after->to_array() !== $before->to_array() ) {
			do_action( 'magneroseo_special_written', 'post', $post_id );
		}

		return new Result( $status, array(), null === $after ? $revision : $after->revision() );
	}

	/**
	 * The stored document of a post as plain data for a read or a preview.
	 *
	 * @param WP_Post      $post     The post.
	 * @param PostDocument $document The document to show.
	 * @param string       $state    The state of the stored document.
	 * @param Config       $config   The configuration.
	 * @return array<string, mixed>
	 */
	private function document_view( WP_Post $post, PostDocument $document, string $state, Config $config ): array {
		$missing = array();

		foreach ( $document->videos() as $video ) {
			if ( ! $video->is_complete() ) {
				$missing['videos'][ $video->id ] = $video->missing();
			}
		}

		$episode = $document->episode();

		if ( null !== $episode && ! $episode->is_complete() ) {
			$missing['episode'] = $episode->missing();
		}

		$type = (string) $post->post_type;

		return array(
			'post_id'  => (int) $post->ID,
			'state'    => $state,
			'writable' => PostDocument::BLOCKED !== $state && PostDocument::CORRUPT !== $state,
			'document' => $document->to_array(),
			'news'     => $document->news(),
			'missing'  => $missing,
			'applies'  => array(
				Config::FAMILY_NEWS    => in_array( $type, $config->post_types( Config::FAMILY_NEWS ), true ),
				Config::FAMILY_VIDEO   => in_array( $type, $config->post_types( Config::FAMILY_VIDEO ), true ),
				Config::FAMILY_PODCAST => in_array( $type, $config->post_types( Config::FAMILY_PODCAST ), true ),
			),
			'limits'   => array(
				'videos_per_post' => Limits::VIDEOS_PER_POST,
				'document_bytes'  => Limits::POST_DOCUMENT_BYTES,
			),
		);
	}

	/**
	 * What the post would be in each output with a document: for each family whether it is on, whether the post type is chosen, whether the post would be
	 * listed now and the fixed words of why not. A post that a family would list says what is written about it (never a secret). The stored meta of the post
	 * is read as a build reads it, duplicate rows included: a post with two rows of a key it depends on is not listed, and the reason says which.
	 *
	 * @param WP_Post      $post     The post.
	 * @param PostDocument $document The document to judge with.
	 * @param string       $state    The state of the stored document.
	 * @param Config       $config   The configuration.
	 * @return array<string, array<string, mixed>>
	 */
	private function outputs( WP_Post $post, PostDocument $document, string $state, Config $config ): array {
		$post_id = (int) $post->ID;
		$type    = (string) $post->post_type;
		$out     = array();

		try {
			$scope      = $this->sources->scope( $this->moment() );
			$schema_key = $config->video->from_schema ? $this->sources->video->schema_key() : null;
			$keys       = array( MetaRepository::KEY, $this->docs->key() );

			if ( null !== $schema_key ) {
				$keys[] = $schema_key;
			}

			$stored = MetaFacts::read( $post, $this->docs->key(), $schema_key, $this->candidates->duplicated( array( $post_id ), $keys )[ $post_id ] ?? array() );
			$facts  = new MetaFacts( $stored->seo, $stored->seo_duplicated, $document, $state, $stored->schema_raw, $stored->schema_duplicated );
		} catch ( RuntimeException | InvalidArgumentException ) {
			$scope = null;
			$facts = null;
		}

		foreach ( Config::FAMILIES as $family ) {
			$report   = new Report();
			$selected = in_array( $type, $config->post_types( $family ), true );
			$written  = null;

			if ( $selected && null !== $scope && null !== $facts ) {
				$written = $this->written( $family, $post, $facts, $config, $scope, $report );
			} elseif ( $selected ) {
				$report->add( 'source_failed', $post_id );
			}

			$out[ $family ] = array(
				'enabled'  => $config->family_enabled( $family ),
				'ready'    => $config->family_ready( $family ),
				'selected' => $selected,
				'listed'   => $selected && null !== $written && $config->family_ready( $family ),
				'reasons'  => array_keys( $report->counts() ),
				'written'  => $written,
			);
		}

		return $out;
	}

	/**
	 * What a family would write about a post, or null when it would not list it (the report has the reasons).
	 *
	 * @param string    $family One of the Config::FAMILY_ words.
	 * @param WP_Post   $post   The post.
	 * @param MetaFacts $facts  What the stored meta of the post says (with the document to judge).
	 * @param Config    $config The configuration.
	 * @param Scope     $scope  The facts of the build.
	 * @param Report    $report The report; this call appends to it.
	 * @return array<string, mixed>|null
	 */
	private function written( string $family, WP_Post $post, MetaFacts $facts, Config $config, Scope $scope, Report $report ): ?array {
		if ( Config::FAMILY_NEWS === $family ) {
			$item = $this->sources->news->evaluate( $post, $facts, $config->news, $scope, $report );

			return null === $item ? null : array(
				'address'   => $item->loc,
				'title'     => $item->title,
				'published' => Xml::w3c( $item->published ),
			);
		}

		if ( Config::FAMILY_VIDEO === $family ) {
			$page = $this->sources->video->evaluate( $post, $facts, $config->video, $scope, $report );

			return null === $page ? null : array(
				'address' => $page->loc,
				'videos'  => count( $page->videos ),
			);
		}

		$episode = $this->sources->podcast->evaluate( $post, $facts, $config->podcast, $scope, $report );

		return null === $episode ? null : array(
			'address'   => $episode->link,
			'published' => Xml::rfc822( $episode->published ),
			'length'    => $episode->length,
			'type'      => $episode->mime,
		);
	}

	/**
	 * One bounded build of a family for the diagnostics.
	 *
	 * @param string $family One of the Config::FAMILY_ words.
	 * @param Config $config The configuration.
	 * @param Scope  $scope  The facts of the build.
	 * @param Report $report The report of the build; this call appends to it.
	 * @return array<string, mixed>
	 * @throws InvalidArgumentException When a post type is not valid.
	 * @throws RuntimeException         When the database fails or an answer is not what was asked for.
	 */
	private function build( string $family, Config $config, Scope $scope, Report $report ): array {
		if ( Config::FAMILY_NEWS === $family ) {
			$stop = Limits::NEWS_ENTRIES * Limits::NEWS_MAX_FILES + 1;
			$got  = $this->sources->news->collect( $config->news, $scope, 0, 0, $stop, $report );
			$seen = min( $got['seen'], $stop - 1 );
			$fail = $got['seen'] >= $stop ? SpecialError::CAPACITY_FILES : ( $got['scan_capped'] ? SpecialError::SCAN_LIMIT : '' );

			return array(
				'listed'      => $seen,
				'files'       => (int) ceil( $seen / Limits::NEWS_ENTRIES ),
				'cut'         => '' !== $fail,
				'scanned'     => $got['scanned'],
				'scan_capped' => $got['scan_capped'],
				'would_fail'  => $fail,
				'window'      => Limits::NEWS_WINDOW_SECONDS,
			);
		}

		if ( Config::FAMILY_VIDEO === $family ) {
			$files = $this->sources->video->files( $config->video, $report );
			$first = $this->sources->video->page( $config->video, $scope, 1, $report );

			return array(
				'candidates'   => $files['candidates'],
				'files'        => $files['files'],
				'cut'          => $files['truncated'],
				'would_fail'   => $files['truncated'] ? SpecialError::CAPACITY_FILES : '',
				'first_pages'  => count( $first['entries'] ),
				'first_looked' => $first['candidates'],
			);
		}

		$feed = $this->sources->podcast->feed( $config->podcast, $scope, $report );

		return array(
			'listed'        => $feed['shown'],
			'stored'        => $feed['stored'],
			'not_listed'    => max( 0, $feed['stored'] - $feed['shown'] ),
			'retention_cut' => $feed['retention_cut'],
			'scan_capped'   => $feed['scan_capped'],
			'would_fail'    => $feed['scan_capped'] ? SpecialError::SCAN_LIMIT : '',
			'scanned'       => $feed['scanned'],
			'retention'     => Limits::EPISODES,
		);
	}

	/**
	 * The checks of a configuration that need WordPress: the post types are registered, public and carry Magnero SEO data, and the link of the channel is on
	 * this site.
	 *
	 * @param Config            $next   The configuration to judge.
	 * @param array<int, Issue> $issues The issues; this call appends to it.
	 */
	private function check_runtime( Config $next, array &$issues ): void {
		foreach ( Config::FAMILIES as $family ) {
			foreach ( $next->post_types( $family ) as $index => $type ) {
				if ( ! PostJudge::is_usable_type( $type ) || ! $this->support->supports_post_type( $type ) ) {
					$path     = Config::FAMILY_PODCAST === $family ? 'podcast.post_type' : $family . '.post_types.' . $index;
					$issues[] = Fields::issue( $path, Fields::NOT_AVAILABLE );
				}
			}
		}

		$link = $next->podcast->link;

		if ( '' !== $link && ! Site::admits( $this->request_facts()['home'], $link ) ) {
			$issues[] = Fields::issue( 'podcast.link', Fields::NOT_ON_SITE );
		}
	}

	/**
	 * Whether a family has what a build needs, on or off: the news needs its name, language and post types, the video its post types, the podcast its
	 * channel and post type.
	 *
	 * @param Config $config The configuration.
	 * @param string $family One of the Config::FAMILY_ words.
	 */
	private static function complete( Config $config, string $family ): bool {
		return match ( $family ) {
			Config::FAMILY_NEWS => '' !== $config->news->name && '' !== $config->news->language && array() !== $config->news->post_types,
			Config::FAMILY_VIDEO => array() !== $config->video->post_types,
			Config::FAMILY_PODCAST => '' !== $config->podcast->title && '' !== $config->podcast->link && '' !== $config->podcast->description && '' !== $config->podcast->language && '' !== $config->podcast->post_type,
			default => false,
		};
	}

	/**
	 * The families whose settings differ between two configurations.
	 *
	 * @param Config $before The configuration before.
	 * @param Config $after  The configuration after.
	 * @return array<int, string>
	 */
	private static function changed_families( Config $before, Config $after ): array {
		$changed = array();

		foreach ( Config::FAMILIES as $family ) {
			if ( self::settings_of( $before, $family ) !== self::settings_of( $after, $family ) ) {
				$changed[] = $family;
			}
		}

		return $changed;
	}

	/**
	 * The settings of one family as plain data.
	 *
	 * @param Config $config The configuration.
	 * @param string $family One of the Config::FAMILY_ words.
	 * @return array<string, mixed>
	 */
	private static function settings_of( Config $config, string $family ): array {
		return match ( $family ) {
			Config::FAMILY_NEWS => $config->news->to_array(),
			Config::FAMILY_VIDEO => $config->video->to_array(),
			default => $config->podcast->to_array(),
		};
	}

	/**
	 * The moment of the build, Unix seconds UTC.
	 */
	private function moment(): int {
		return (int) ( $this->now )();
	}
}
