<?php
/**
 * The state of one post as the modification tracker needs it, from fresh and proven reads of the current graph.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Sitemap;

use Closure;
use MagneroSEO\Domain\Commerce\CommercePrefs;
use MagneroSEO\Domain\Connections\Documents;
use MagneroSEO\Domain\Schema\Advanced\Limits;
use MagneroSEO\Domain\Schema\Advanced\PostDocument;
use MagneroSEO\Domain\Schema\Advanced\TemplateDocument;
use MagneroSEO\Infrastructure\WordPress\Access\AuthorityContext;
use MagneroSEO\Infrastructure\WordPress\Commerce\CommercePolicyRead;
use MagneroSEO\Infrastructure\WordPress\Commerce\Functions;
use MagneroSEO\Infrastructure\WordPress\Connections\OptionDocuments;
use MagneroSEO\Infrastructure\WordPress\Local\JsonOption;
use MagneroSEO\Infrastructure\WordPress\MetaRepository;
use MagneroSEO\Infrastructure\WordPress\Portability\SafeData;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\Names;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\PostDocuments;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\TemplateEffects;
use RuntimeException;
use stdClass;
use Throwable;
use WP_Post;
use wpdb;

/**
 * Reads the whole state of one post that the modification tracker fingerprints (the row, the SEO document, the featured image and the digests of the advanced schema, of the template nodes and of the shop facts)
 * from the sources of the current graph and tells a post that is known not to be tracked from a state that is not known. The old reader of the tracker (ModificationTracker::for_site()) took the post and the metadata from
 * the object and meta caches and turned every failure into "nothing"; this one reads the stored row (StoredPostRead), the metadata rows (MetaRepository::fresh() and exact_rows()), the schema document and the template library
 * through their positively observed reads, and answers an unknown as UNAVAILABLE, never as an empty digest, an absent document or a post that is not tracked. A typed read is not a durable acknowledgement: nothing is
 * written, cached, announced or queued here, and no hash is made.
 *
 * What read() answers: exactly {status: string, reason: string, state: array|null}. TRACKED has an empty reason and the full state of the tracker (post, document, thumbnail, advanced, known, templates, templates_known, commerce,
 * commerce_known, the three flags literally true). EXCLUDED has a state of null and one of the closed reasons: missing (the stored row is proven absent), attachment, unpublished (the status is not "publish" and is not the closed
 * public status of a bbPress topic) and not_viewable (the post type is not viewable). UNAVAILABLE has the fixed reason unreadable and a state of null: a refusal, a failure, a malformed answer, an unreadable part, a changed
 * endpoint, a re-entered call, an ID below one, or anything that throws. Nothing of a failure (no text, no exception, no status of a source) leaves the class. reader() is the same answer as a closure for the tracker:
 * the state of a tracked post, null of an excluded one, and a fixed RuntimeException for an unavailable one, which the tracker's own catch makes a FAILED outcome (never SKIPPED).
 *
 * The order. (1) The policy (CommercePolicyRead: the schema switch, the commerce preferences, a revision of the exact rows) and the stored post (StoredPostRead) are read. An unavailable one is unavailable; an absent post is
 * the candidate "missing" and no metadata or provider is asked. (2) An attachment is excluded. A post with the literal status "publish" is published; any other status is judged by one short monitor of the Functions door: bbPress
 * functions that are not both present are a known "no exception"; both present need a non-empty text for the topic type and a text for the closed status, which must be the stored type and status, a plain slug of 1 to 20
 * characters that is not "publish", and registered (get_post_status_object, a stdClass, name the slug, public exactly true, private, protected and internal exactly false); a function that throws, a nonsense answer or a
 * malformed object is unknown, everything else that does not match is a known "unpublished" (the same predicate as BbPressPublication, without a helper that turns a throw into a refusal). (3) is_post_type_viewable() is asked
 * in its own short monitor and must answer a literal bool. No monitor wraps the commerce reader, which has its own. (4) The metadata row of the SEO document (MetaRepository::fresh(): only an absent row or one row with a
 * normalised document is accepted) and the featured image (exact_rows() of _thumbnail_id, at most 128 bytes: no row is 0, one text row is decoded by SafeData::stored() and converted exactly as the old reader did,
 * duplicates, other kinds and oversize rows are unknown). (5) With the schema switch off the advanced and template digests are known empty and the schema document and the library are not read; with it on, the schema document is
 * observed (PostDocuments::observed(): only ABSENT and CURRENT) and its digest is the advanced one, and, when the templates are asked for, the library is read fresh, its raw text and document proven against each other and decoded as
 * TemplateStore does, and TemplateEffects::digest_observed() makes the template digest from the two observed models. With the templates not asked for (the propagation brings its own) they are a known empty digest and
 * neither the library nor the effects are read. (6) The commerce digest is the closure's (CommerceDigestRead::reader(), which reads its own known policy and typed product): it must answer a text, null is unknown.
 *
 * The endpoints. Before ANY known answer, tracked or excluded, the policy and the stored post are read again and must be what they were (the same revision, the same status, the same validated row; absent stays absent). For a tracked
 * post the metadata row, the featured image rows, the schema document and the library (when they were read) are read again first and must be the same observation (state, meta_id, exact bytes, normalised document). Nothing of the
 * preview, the commerce facts or the digests is computed twice, and nothing is read again after the first unknown. Models are compared by their arrays and raw bytes, never by object identity. This proves that the endpoints
 * were the same observation. It does not prove one atomic snapshot of the whole graph, a change away and back between two reads, or the internal caches that a preview or a shop plugin used.
 *
 * The origin and the order of reads. The object keeps its own clone of an AuthorityContext, reads no environment and pins no site. The whole frame is captured once and proven before and after EVERY outside call; the
 * posts and postmeta tables of the database object must be exactly the captured prefix followed by "posts" and "postmeta", plain names of at most 64 characters (a different table is unknown), and the origin is proven once
 * more after the table getters. A latch is set before the first outside call; a read() that arrives while another runs (from a source, a monitor, a database hook or an origin callback) is UNAVAILABLE, even with an invalid ID, and poisons the running
 * call for good, which looks at the poison after every outside call. An independent ID below one is UNAVAILABLE and nothing is asked of anything. The latch and the poison are cleared in finally, for the next independent call. A
 * refusal or a Throwable ends the call at once, with no later read. No context is reset and no cache is cleared.
 *
 * Known limits, as everywhere around the context: the frame and the tables are proven by reads that are not atomic with the statements; a switch away and back inside one outside call, a source that lies consistently, a post or a
 * row changed away and back between the endpoints, and the cached facts a preview or a shop plugin may use are not seen here.
 */
final class ModificationStateRead {

	/**
	 * The post is tracked: the answer carries its state.
	 */
	public const TRACKED = 'tracked';

	/**
	 * The post is known not to be tracked: the answer carries a closed reason.
	 */
	public const EXCLUDED = 'excluded';

	/**
	 * Nothing is known.
	 */
	public const UNAVAILABLE = 'unavailable';

	/**
	 * The reasons of an excluded post.
	 */
	public const MISSING      = 'missing';
	public const ATTACHMENT   = 'attachment';
	public const UNPUBLISHED  = 'unpublished';
	public const NOT_VIEWABLE = 'not_viewable';

	/**
	 * The reason of an unavailable answer.
	 */
	public const UNREADABLE = 'unreadable';

	/**
	 * The meta key of the featured image.
	 */
	private const THUMBNAIL_KEY = '_thumbnail_id';

	/**
	 * The most bytes of the value of the featured image row (a post ID is a few digits).
	 */
	private const THUMBNAIL_BYTES = 128;

	/**
	 * The text a post status slug must be (WordPress limits it to 20 characters).
	 */
	private const SLUG = '/\A[a-z0-9_-]{1,20}\z/';

	/**
	 * The pattern of a table name and a prefix: 1 to 64 letters, digits and underscores.
	 */
	private const PLAIN = '/\A[A-Za-z0-9_]{1,64}\z/D';

	/**
	 * The stored post reader (it keeps its own origin and latch).
	 *
	 * @var StoredPostRead
	 */
	private StoredPostRead $posts;

	/**
	 * The metadata repository of posts.
	 *
	 * @var MetaRepository
	 */
	private MetaRepository $meta;

	/**
	 * The storage of the schema documents of posts.
	 *
	 * @var PostDocuments
	 */
	private PostDocuments $schema;

	/**
	 * The template effects reader.
	 *
	 * @var TemplateEffects
	 */
	private TemplateEffects $effects;

	/**
	 * The storage of the template library.
	 *
	 * @var Documents
	 */
	private Documents $templates;

	/**
	 * The commerce policy reader (it keeps its own origin and latch).
	 *
	 * @var CommercePolicyRead
	 */
	private CommercePolicyRead $policy;

	/**
	 * The commerce digest reader: the post ID to a text, null when it is not known.
	 *
	 * @var Closure
	 */
	private Closure $commerce;

	/**
	 * The door to the functions of optional plugins and of WordPress that are read under a monitor.
	 *
	 * @var Functions
	 */
	private Functions $api;

	/**
	 * This object's own copy of the origin that every outside call is proven against.
	 *
	 * @var AuthorityContext
	 */
	private AuthorityContext $origin;

	/**
	 * Whether a read is running on this instance.
	 *
	 * @var bool
	 */
	private bool $busy = false;

	/**
	 * Whether a read arrived while the running one was outside of this class. Sticky until the running call ends.
	 *
	 * @var bool
	 */
	private bool $poisoned = false;

	/**
	 * Creates the reader. Observes no environment and reads nothing.
	 *
	 * @param StoredPostRead     $posts     The stored post reader.
	 * @param MetaRepository     $meta      The metadata repository of posts.
	 * @param PostDocuments      $schema    The storage of the schema documents of posts.
	 * @param TemplateEffects    $effects   The template effects reader.
	 * @param Documents          $templates The storage of the template library; it must work in the same origin.
	 * @param CommercePolicyRead $policy    The commerce policy reader.
	 * @param Closure            $commerce  The commerce digest reader: the post ID to a text, null when not known.
	 * @param Functions          $api       The door to the functions that are read under a monitor.
	 * @param AuthorityContext   $origin    The origin of every read (a clone is kept).
	 *
	 * @phpstan-param Closure(int): (string|null) $commerce
	 */
	public function __construct( StoredPostRead $posts, MetaRepository $meta, PostDocuments $schema, TemplateEffects $effects, Documents $templates, CommercePolicyRead $policy, Closure $commerce, Functions $api, AuthorityContext $origin ) {
		$this->posts     = $posts;
		$this->meta      = $meta;
		$this->schema    = $schema;
		$this->effects   = $effects;
		$this->templates = $templates;
		$this->policy    = $policy;
		$this->commerce  = $commerce;
		$this->api       = $api;
		$this->origin    = clone $origin;
	}

	/**
	 * The reader of a site. Builds the metadata repository of posts and the storage of the template library over a frame of the given origin; reads no row and never pins a site.
	 *
	 * @param StoredPostRead     $posts    The stored post reader.
	 * @param PostDocuments      $schema   The storage of the schema documents of posts.
	 * @param TemplateEffects    $effects  The template effects reader.
	 * @param CommercePolicyRead $policy   The commerce policy reader.
	 * @param Closure            $commerce The commerce digest reader: the post ID to a text, null when not known.
	 * @param Functions          $api      The door to the functions that are read under a monitor.
	 * @param AuthorityContext   $origin   The origin of every read.
	 *
	 * @phpstan-param Closure(int): (string|null) $commerce
	 */
	public static function for_site( StoredPostRead $posts, PostDocuments $schema, TemplateEffects $effects, CommercePolicyRead $policy, Closure $commerce, Functions $api, AuthorityContext $origin ): self {
		return new self(
			$posts,
			MetaRepository::for_posts(),
			$schema,
			$effects,
			new OptionDocuments( Names::OPTION_TEMPLATES, false, Limits::TEMPLATE_DOCUMENT_BYTES, $origin->option_frame() ),
			$policy,
			$commerce,
			$api,
			$origin
		);
	}

	/**
	 * The state of the post as a reader of the tracker: the state of a tracked post, null of an excluded one, a fixed RuntimeException of an unavailable one (the tracker's catch makes it a FAILED outcome).
	 *
	 * @return Closure(int, bool): (array<string, mixed>|null)
	 */
	public function reader(): Closure {
		return function ( int $post_id, bool $with_templates = true ): ?array {
			$answer = $this->read( $post_id, $with_templates );

			if ( self::TRACKED === $answer['status'] ) {
				return $answer['state'];
			}

			if ( self::EXCLUDED === $answer['status'] ) {
				return null;
			}

			throw new RuntimeException( 'The modification state of the post is not readable.' );
		};
	}

	/**
	 * The state of a post, known or not (see the class comment).
	 *
	 * @param int  $post_id        The post ID.
	 * @param bool $with_templates Whether the digest of the template nodes is read (false when the caller brings its own: it is then a known empty digest).
	 * @return array{status: string, reason: string, state: array<string, mixed>|null}
	 */
	public function read( int $post_id, bool $with_templates = true ): array {
		// A nested call poisons the running one whatever its ID is, an invalid one included.
		if ( $this->busy ) {
			$this->poisoned = true;

			return self::unavailable();
		}

		if ( $post_id < 1 ) {
			return self::unavailable();
		}

		$this->busy     = true;
		$this->poisoned = false;

		try {
			return $this->observe( $post_id, $with_templates );
		} catch ( Throwable ) {
			return self::unavailable();
		} finally {
			$this->busy     = false;
			$this->poisoned = false;
		}
	}

	/**
	 * The reads in order, the endpoints last. The latch is already set.
	 *
	 * @param int  $id             The post ID, at least 1.
	 * @param bool $with_templates Whether the template digest is read.
	 * @return array{status: string, reason: string, state: array<string, mixed>|null}
	 *
	 * @phpstan-impure
	 */
	private function observe( int $id, bool $with_templates ): array {
		$frame = $this->origin->enter();

		if ( null === $frame || ! $this->holds( $frame ) ) {
			return self::unavailable();
		}

		$policy = $this->policy_seen( $frame );

		if ( null === $policy ) {
			return self::unavailable();
		}

		$stored = $this->stored_seen( $frame, $id );

		if ( null === $stored ) {
			return self::unavailable();
		}

		$post = $stored['post'];

		if ( null === $post ) {
			return $this->settled( $frame, $id, $policy, $stored, null, self::excluded( self::MISSING ) );
		}

		if ( 'attachment' === $post->post_type ) {
			return $this->settled( $frame, $id, $policy, $stored, null, self::excluded( self::ATTACHMENT ) );
		}

		$published = $this->published( $frame, $post );

		if ( null === $published ) {
			return self::unavailable();
		}

		if ( ! $published ) {
			return $this->settled( $frame, $id, $policy, $stored, null, self::excluded( self::UNPUBLISHED ) );
		}

		$viewable = $this->viewable( $frame, $post->post_type );

		if ( null === $viewable ) {
			return self::unavailable();
		}

		if ( ! $viewable ) {
			return $this->settled( $frame, $id, $policy, $stored, null, self::excluded( self::NOT_VIEWABLE ) );
		}

		$current = $this->current( $frame, $id, $post, $policy['schema_enabled'], $with_templates );

		if ( null === $current ) {
			return self::unavailable();
		}

		return $this->settled( $frame, $id, $policy, $stored, $current['witness'], self::tracked( $current['state'] ) );
	}

	/**
	 * The known answer, after the endpoints were read again: the parts of a tracked post first, then the policy and the stored post. Any difference or unknown is UNAVAILABLE and nothing is read after it.
	 *
	 * @param array      $frame   The captured site.
	 * @param int        $id      The post ID.
	 * @param array      $policy  The policy of the first read.
	 * @param array      $stored  The stored post of the first read.
	 * @param array|null $witness What a tracked answer was made of, null for an excluded one.
	 * @param array      $answer  The answer to give.
	 * @phpstan-param array{db: wpdb, blog: int, options: string, users: string, usermeta: string, prefix: string} $frame
	 * @phpstan-param array{schema_enabled: bool, prefs: CommercePrefs, revision: string} $policy
	 * @phpstan-param array{status: string, post: WP_Post|null} $stored
	 * @phpstan-param array{meta: array<string, mixed>, thumbnail: list<array<string, mixed>>, schema: array<string, mixed>|null, library: array<string, mixed>|null}|null $witness
	 * @phpstan-param array{status: string, reason: string, state: array<string, mixed>|null} $answer
	 * @return array{status: string, reason: string, state: array<string, mixed>|null}
	 *
	 * @phpstan-impure
	 */
	private function settled( array $frame, int $id, array $policy, array $stored, ?array $witness, array $answer ): array {
		if ( null !== $witness && ! $this->witnessed( $frame, $id, $witness ) ) {
			return self::unavailable();
		}

		$policy_again = $this->policy_seen( $frame );

		if ( null === $policy_again || $policy_again['revision'] !== $policy['revision'] || $policy_again['schema_enabled'] !== $policy['schema_enabled'] ) {
			return self::unavailable();
		}

		$stored_again = $this->stored_seen( $frame, $id );

		if ( null === $stored_again || $stored_again['status'] !== $stored['status'] ) {
			return self::unavailable();
		}

		if ( null !== $stored['post'] && ( null === $stored_again['post'] || get_object_vars( $stored_again['post'] ) !== get_object_vars( $stored['post'] ) ) ) {
			return self::unavailable();
		}

		return $answer;
	}

	/**
	 * Reads the parts of a tracked post again and compares them with what the answer was made of.
	 *
	 * @param array $frame   The captured site.
	 * @param int   $id      The post ID.
	 * @param array $witness What the answer was made of.
	 * @phpstan-param array{db: wpdb, blog: int, options: string, users: string, usermeta: string, prefix: string} $frame
	 * @phpstan-param array{meta: array<string, mixed>, thumbnail: list<array<string, mixed>>, schema: array<string, mixed>|null, library: array<string, mixed>|null} $witness
	 *
	 * @phpstan-impure
	 */
	private function witnessed( array $frame, int $id, array $witness ): bool {
		$meta = $this->meta_seen( $frame, $id );

		if ( null === $meta || $meta !== $witness['meta'] ) {
			return false;
		}

		$thumbnail = $this->thumbnail_seen( $frame, $id );

		if ( null === $thumbnail || $thumbnail['rows'] !== $witness['thumbnail'] ) {
			return false;
		}

		if ( null !== $witness['schema'] ) {
			$schema = $this->schema_seen( $frame, $id );

			if ( null === $schema || $schema['stamp'] !== $witness['schema'] ) {
				return false;
			}
		}

		if ( null !== $witness['library'] ) {
			$library = $this->library_seen( $frame );

			if ( null === $library || $library['stamp'] !== $witness['library'] ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The parts of the state of a published post of a viewable type, each read fresh, with what they were made of (the stamps of the observations, for the endpoints).
	 *
	 * @param array{db: wpdb, blog: int, options: string, users: string, usermeta: string, prefix: string} $frame          The captured site.
	 * @param int                                                                                          $id             The post ID.
	 * @param WP_Post                                                                                      $post           The stored post.
	 * @param bool                                                                                         $schema_enabled The schema switch of the policy that was read.
	 * @param bool                                                                                         $with_templates Whether the template digest is read.
	 * @return array{state: array<string, mixed>, witness: array{meta: array<string, mixed>, thumbnail: list<array<string, mixed>>, schema: array<string, mixed>|null, library: array<string, mixed>|null}}|null
	 *
	 * @phpstan-impure
	 */
	private function current( array $frame, int $id, WP_Post $post, bool $schema_enabled, bool $with_templates ): ?array {
		$meta = $this->meta_seen( $frame, $id );

		if ( null === $meta ) {
			return null;
		}

		$thumbnail = $this->thumbnail_seen( $frame, $id );

		if ( null === $thumbnail ) {
			return null;
		}

		$advanced = '';
		$nodes    = '';
		$schema   = null;
		$library  = null;

		if ( $schema_enabled ) {
			$schema = $this->schema_seen( $frame, $id );

			if ( null === $schema ) {
				return null;
			}

			$advanced = PostDocument::CURRENT === $schema['stamp']['state'] ? $schema['model']->digest() : '';

			if ( $with_templates ) {
				$library = $this->library_seen( $frame );

				if ( null === $library ) {
					return null;
				}

				$digest = $this->fenced( $frame, fn (): mixed => $this->effects->digest_observed( $id, $schema['model'], $library['model'] ) );

				if ( ! $digest['ok'] || ! is_string( $digest['value'] ) ) {
					return null;
				}

				$nodes = $digest['value'];
			}
		}

		$shop = $this->fenced( $frame, fn (): mixed => ( $this->commerce )( $id ) );

		if ( ! $shop['ok'] || ! is_string( $shop['value'] ) ) {
			return null;
		}

		return array(
			'state'   => array(
				'post'            => $post,
				'document'        => $meta['document'],
				'thumbnail'       => $thumbnail['value'],
				'advanced'        => $advanced,
				'known'           => true,
				'templates'       => $nodes,
				'templates_known' => true,
				'commerce'        => $shop['value'],
				'commerce_known'  => true,
			),
			'witness' => array(
				'meta'      => $meta,
				'thumbnail' => $thumbnail['rows'],
				'schema'    => null === $schema ? null : $schema['stamp'],
				'library'   => null === $library ? null : $library['stamp'],
			),
		);
	}

	/**
	 * The policy, fenced, when it has exactly the expected shape.
	 *
	 * @param array{db: wpdb, blog: int, options: string, users: string, usermeta: string, prefix: string} $frame The captured site.
	 * @return array{schema_enabled: bool, prefs: CommercePrefs, revision: string}|null
	 *
	 * @phpstan-impure
	 */
	private function policy_seen( array $frame ): ?array {
		$read = $this->fenced( $frame, fn (): mixed => $this->policy->read() );
		$seen = $read['value'];

		if ( ! $read['ok'] || ! is_array( $seen ) || ! is_bool( $seen['schema_enabled'] ?? null ) || ! ( $seen['prefs'] ?? null ) instanceof CommercePrefs || ! is_string( $seen['revision'] ?? null ) ) {
			return null;
		}

		return array(
			'schema_enabled' => $seen['schema_enabled'],
			'prefs'          => $seen['prefs'],
			'revision'       => $seen['revision'],
		);
	}

	/**
	 * The stored post, fenced: PRESENT with the post of this ID or ABSENT with none. An unavailable answer and everything else is null.
	 *
	 * @param array{db: wpdb, blog: int, options: string, users: string, usermeta: string, prefix: string} $frame The captured site.
	 * @param int                                                                                          $id    The post ID.
	 * @return array{status: string, post: WP_Post|null}|null
	 *
	 * @phpstan-impure
	 */
	private function stored_seen( array $frame, int $id ): ?array {
		$read = $this->fenced( $frame, fn (): mixed => $this->posts->read( $id ) );
		$seen = $read['value'];

		if ( ! $read['ok'] || ! is_array( $seen ) || ! array_key_exists( 'status', $seen ) || ! array_key_exists( 'post', $seen ) ) {
			return null;
		}

		if ( StoredPostRead::ABSENT === $seen['status'] && null === $seen['post'] ) {
			return array(
				'status' => StoredPostRead::ABSENT,
				'post'   => null,
			);
		}

		if ( StoredPostRead::PRESENT === $seen['status'] && $seen['post'] instanceof WP_Post && $seen['post']->ID === $id ) {
			return array(
				'status' => StoredPostRead::PRESENT,
				'post'   => $seen['post'],
			);
		}

		return null;
	}

	/**
	 * Whether the post is published for the record: the literal status "publish", or the confirmed closed public status of a bbPress topic. Null when that is not known.
	 *
	 * @param array{db: wpdb, blog: int, options: string, users: string, usermeta: string, prefix: string} $frame The captured site.
	 * @param WP_Post                                                                                      $post  The stored post.
	 *
	 * @phpstan-impure
	 */
	private function published( array $frame, WP_Post $post ): ?bool {
		if ( 'publish' === $post->post_status ) {
			return true;
		}

		$type   = $post->post_type;
		$status = $post->post_status;
		$seen   = $this->monitored( $frame, fn (): string => $this->closed_public( $type, $status ) );

		if ( ! $seen['ok'] ) {
			return null;
		}

		return match ( $seen['value'] ) {
			'yes'   => true,
			'no'    => false,
			default => null,
		};
	}

	/**
	 * The closed public status of bbPress, judged by the functions of the door inside the monitor of the caller: "yes", "no" (a known refusal) or "unknown". A throw inside the door makes the whole monitor unknown.
	 *
	 * @param string $type   The stored post type.
	 * @param string $status The stored post status.
	 */
	private function closed_public( string $type, string $status ): string {
		// Without both functions bbPress is not (completely) there: a known "no exception".
		if ( ! $this->api->has( 'bbp_get_topic_post_type' ) || ! $this->api->has( 'bbp_get_closed_status_id' ) ) {
			return 'no';
		}

		$topic = $this->api->call( 'bbp_get_topic_post_type' );

		if ( ! is_string( $topic ) || '' === $topic ) {
			return 'unknown';
		}

		// Another post type is a known "no" before the closed status getter is asked: that getter is irrelevant to it and must not make an ordinary post unreadable.
		if ( $topic !== $type ) {
			return 'no';
		}

		$closed = $this->api->call( 'bbp_get_closed_status_id' );

		if ( ! is_string( $closed ) ) {
			return 'unknown';
		}

		if ( 'publish' === $closed || 1 !== preg_match( self::SLUG, $closed ) || $closed !== $status ) {
			return 'no';
		}

		if ( ! $this->api->has( 'get_post_status_object' ) ) {
			return 'unknown';
		}

		$registered = $this->api->call( 'get_post_status_object', array( $closed ) );

		// An unregistered status is a known "no"; any other object than the one WordPress keeps is unknown.
		if ( null === $registered ) {
			return 'no';
		}

		if ( ! $registered instanceof stdClass ) {
			return 'unknown';
		}

		$name      = $registered->name ?? null;
		$public    = $registered->public ?? null;
		$private   = $registered->private ?? null;
		$protected = $registered->protected ?? null;
		$internal  = $registered->internal ?? null;

		return $closed === $name && true === $public && false === $private && false === $protected && false === $internal ? 'yes' : 'no';
	}

	/**
	 * Whether a post type is viewable, from its own short monitor: the literal bool, null when it is not known.
	 *
	 * @param array{db: wpdb, blog: int, options: string, users: string, usermeta: string, prefix: string} $frame The captured site.
	 * @param string                                                                                       $type  The stored post type.
	 *
	 * @phpstan-impure
	 */
	private function viewable( array $frame, string $type ): ?bool {
		$seen = $this->monitored( $frame, fn (): mixed => $this->api->call( 'is_post_type_viewable', array( $type ) ) );

		return $seen['ok'] && is_bool( $seen['value'] ) ? $seen['value'] : null;
	}

	/**
	 * The metadata row of the SEO document of the post, fresh and fenced, as one comparable observation: only an absent row or one row with its normalised document. Null for everything else.
	 *
	 * @param array{db: wpdb, blog: int, options: string, users: string, usermeta: string, prefix: string} $frame The captured site.
	 * @param int                                                                                          $id    The post ID.
	 * @return array{state: string, meta_id: int, raw: string|null, document: array<string, string|bool>}|null
	 *
	 * @phpstan-impure
	 */
	private function meta_seen( array $frame, int $id ): ?array {
		$read = $this->fenced( $frame, fn (): mixed => $this->meta->fresh( $id ) );
		$seen = $read['value'];

		if ( ! $read['ok'] || ! is_array( $seen ) || 5 !== count( $seen ) ) {
			return null;
		}

		foreach ( array( 'state', 'blocker', 'meta_id', 'raw', 'document' ) as $key ) {
			if ( ! array_key_exists( $key, $seen ) ) {
				return null;
			}
		}

		$state    = $seen['state'];
		$meta_id  = $seen['meta_id'];
		$raw      = $seen['raw'];
		$document = $seen['document'];

		if ( null !== $seen['blocker'] || ! is_int( $meta_id ) || ! is_array( $document ) || ! self::normalised( $document ) ) {
			return null;
		}

		$positive = MetaRepository::FRESH_ABSENT === $state && null === $raw && 0 === $meta_id && array() === $document;
		$row      = MetaRepository::FRESH_ROW === $state && is_string( $raw ) && $meta_id > 0;

		if ( ! $positive && ! $row ) {
			return null;
		}

		return array(
			'state'    => $state,
			'meta_id'  => $meta_id,
			'raw'      => $raw,
			'document' => $document,
		);
	}

	/**
	 * The featured image of the post from the exact rows of the database, fenced: the converted value and the raw rows (for the endpoints). No row is 0; unknown for duplicates, rows that are not a text, an undecodable text and rows that are not as proven.
	 *
	 * @param array{db: wpdb, blog: int, options: string, users: string, usermeta: string, prefix: string} $frame The captured site.
	 * @param int                                                                                          $id    The post ID.
	 * @return array{value: int, rows: list<array<string, mixed>>}|null
	 *
	 * @phpstan-impure
	 */
	private function thumbnail_seen( array $frame, int $id ): ?array {
		$read = $this->fenced( $frame, fn (): mixed => MetaRepository::exact_rows( 'post', $id, self::THUMBNAIL_KEY, self::THUMBNAIL_BYTES ) );
		$rows = $read['value'];

		if ( ! $read['ok'] || ! is_array( $rows ) || ! array_is_list( $rows ) || count( $rows ) > 1 ) {
			return null;
		}

		if ( array() === $rows ) {
			return array(
				'value' => 0,
				'rows'  => array(),
			);
		}

		$row = $rows[0];

		if ( ! is_array( $row ) || ! is_int( $row['meta_id'] ?? null ) || $row['meta_id'] < 1 || ! is_int( $row['object_id'] ?? null ) || $row['object_id'] !== $id || MetaRepository::ROW_TEXT !== ( $row['kind'] ?? null ) || ! is_string( $row['value'] ?? null ) ) {
			return null;
		}

		$decoded = SafeData::stored( $row['value'] );

		if ( true !== $decoded['ok'] ) {
			return null;
		}

		return array(
			'value' => is_scalar( $decoded['value'] ) ? (int) $decoded['value'] : 0,
			'rows'  => array( $row ),
		);
	}

	/**
	 * The schema document of the post as one observation (PostDocuments::observed()), fenced: only ABSENT (no row, meta_id 0) and CURRENT (one row) with the model, the exact bytes and the meta_id. The stamp is what the endpoints compare.
	 *
	 * @param array{db: wpdb, blog: int, options: string, users: string, usermeta: string, prefix: string} $frame The captured site.
	 * @param int                                                                                          $id    The post ID.
	 * @return array{model: PostDocument, stamp: array{state: string, meta_id: int, raw: string|null, document: array<array-key, mixed>}}|null
	 *
	 * @phpstan-impure
	 */
	private function schema_seen( array $frame, int $id ): ?array {
		$read = $this->fenced( $frame, fn (): mixed => $this->schema->observed( $id ) );
		$seen = $read['value'];

		if ( ! $read['ok'] || ! is_array( $seen ) || ! ( $seen['document'] ?? null ) instanceof PostDocument || ! is_string( $seen['state'] ?? null ) || ! array_key_exists( 'raw', $seen ) || ! is_int( $seen['meta_id'] ?? null ) ) {
			return null;
		}

		$state   = $seen['state'];
		$raw     = $seen['raw'];
		$meta_id = $seen['meta_id'];

		$positive = PostDocument::ABSENT === $state && null === $raw && 0 === $meta_id;
		$row      = PostDocument::CURRENT === $state && is_string( $raw ) && $meta_id > 0;

		if ( ! $positive && ! $row ) {
			return null;
		}

		return array(
			'model' => $seen['document'],
			'stamp' => array(
				'state'    => $state,
				'meta_id'  => $meta_id,
				'raw'      => $raw,
				'document' => $seen['document']->to_array(),
			),
		);
	}

	/**
	 * The template library as one observation, fenced: the row read fresh and bounded, its bytes and document proven against each other and decoded as TemplateStore does. Only an absent row (no document, no bytes: the empty library)
	 * and a present canonical current document are accepted; the stamp is what the endpoints compare.
	 *
	 * @param array{db: wpdb, blog: int, options: string, users: string, usermeta: string, prefix: string} $frame The captured site.
	 * @return array{model: TemplateDocument, stamp: array{status: string, raw: string|null, document: array<array-key, mixed>|null}}|null
	 *
	 * @phpstan-impure
	 */
	private function library_seen( array $frame ): ?array {
		$read = $this->fenced( $frame, fn (): mixed => $this->templates->fresh() );
		$seen = $read['value'];

		if ( ! $read['ok'] || ! is_array( $seen ) || 3 !== count( $seen ) || ! array_key_exists( 'status', $seen ) || ! array_key_exists( 'document', $seen ) || ! array_key_exists( 'raw', $seen ) ) {
			return null;
		}

		$status   = $seen['status'];
		$document = $seen['document'];
		$raw      = $seen['raw'];

		if ( ! is_string( $status ) || ( null !== $document && ! is_array( $document ) ) || ( null !== $raw && ( ! is_string( $raw ) || strlen( $raw ) > Limits::TEMPLATE_DOCUMENT_BYTES ) ) ) {
			return null;
		}

		if ( Documents::ABSENT === $status ) {
			if ( null !== $document || null !== $raw ) {
				return null;
			}

			$model = TemplateDocument::empty();
		} elseif ( Documents::PRESENT === $status && is_array( $document ) && is_string( $raw ) ) {
			// The bytes must say the very document the port handed in.
			$again = JsonOption::interpret( $raw );

			if ( JsonOption::PRESENT !== $again['status'] || $again['document'] !== $document || $again['raw'] !== $raw ) {
				return null;
			}

			$decoded = TemplateDocument::from_array( $document );

			if ( TemplateDocument::CURRENT !== $decoded['state'] ) {
				return null;
			}

			$model = $decoded['document'];
		} else {
			return null;
		}

		return array(
			'model' => $model,
			'stamp' => array(
				'status'   => $status,
				'raw'      => $raw,
				'document' => $document,
			),
		);
	}

	/**
	 * One read of the door under its own short monitor, fenced by the whole origin: ok only when the read is known. Never wraps a commerce read.
	 *
	 * @param array{db: wpdb, blog: int, options: string, users: string, usermeta: string, prefix: string} $frame The captured site.
	 * @param Closure                                                                                      $read  The read of the door.
	 * @return array{ok: bool, value: mixed}
	 *
	 * @phpstan-impure
	 */
	private function monitored( array $frame, Closure $read ): array {
		$seen = $this->fenced( $frame, fn (): array => $this->api->monitor( $read, fn (): bool => $this->holds( $frame ) ) );

		if ( ! $seen['ok'] || ! is_array( $seen['value'] ) || true !== ( $seen['value']['known'] ?? null ) ) {
			return array(
				'ok'    => false,
				'value' => null,
			);
		}

		return array(
			'ok'    => true,
			'value' => $seen['value']['value'] ?? null,
		);
	}

	/**
	 * One outside call with the whole origin and the two tables proven before and after it. A refusal, a poison or a throw is not ok, and the caller does no later outside work.
	 *
	 * @param array{db: wpdb, blog: int, options: string, users: string, usermeta: string, prefix: string} $frame   The captured site.
	 * @param Closure                                                                                      $outside The outside call.
	 * @return array{ok: bool, value: mixed}
	 *
	 * @phpstan-impure
	 */
	private function fenced( array $frame, Closure $outside ): array {
		$failed = array(
			'ok'    => false,
			'value' => null,
		);

		if ( ! $this->holds( $frame ) ) {
			return $failed;
		}

		try {
			$value = $outside();
		} catch ( Throwable ) {
			return $failed;
		}

		if ( ! $this->holds( $frame ) ) {
			return $failed;
		}

		return array(
			'ok'    => true,
			'value' => $value,
		);
	}

	/**
	 * Whether the whole cloned origin still gives the captured frame, the posts and postmeta tables are the conventional ones and no read arrived meanwhile. Any Throwable is "no".
	 *
	 * @param array{db: wpdb, blog: int, options: string, users: string, usermeta: string, prefix: string} $frame The site captured at the start of the call.
	 *
	 * @phpstan-impure
	 */
	private function holds( array $frame ): bool {
		if ( $this->poisoned ) {
			return false;
		}

		try {
			$now = $this->origin->enter();

			if ( null === $now || $now !== $frame || ! self::tables( $frame ) ) {
				return false;
			}

			// The table getters are code outside of this class that could have moved the origin: it is proven once more, after them, so that it is the last outside proof.
			if ( $this->origin->enter() !== $frame ) {
				return false;
			}
		} catch ( Throwable ) {
			return false;
		}

		return ! $this->poisoned_now();
	}

	/**
	 * Whether a nested read arrived while the running one was outside of this class. The origin and the table getters are code outside of this class that can call read() again and set the latch, so the
	 * latch is observed again at the end of every check and is never concluded from the value seen at its start. It is a fresh read of the property at each call and writes nothing, so it is not marked impure: its
	 * purpose is that the end of holds() asks a new expression, not the property that the test at the start of holds() narrowed.
	 */
	private function poisoned_now(): bool {
		return $this->poisoned;
	}

	/**
	 * Whether the posts and postmeta tables of the database object are exactly the prefix of the frame and "posts" and "postmeta", plain names of at most 64 characters.
	 *
	 * @param array{db: wpdb, blog: int, options: string, users: string, usermeta: string, prefix: string} $frame The captured site.
	 *
	 * @phpstan-impure
	 */
	private static function tables( array $frame ): bool {
		$posts = $frame['db']->posts ?? null;
		$meta  = $frame['db']->postmeta ?? null;

		return is_string( $posts ) && is_string( $meta )
			&& $posts === $frame['prefix'] . 'posts' && $meta === $frame['prefix'] . 'postmeta'
			&& 1 === preg_match( self::PLAIN, $posts ) && 1 === preg_match( self::PLAIN, $meta );
	}

	/**
	 * Whether a document is a normalised one: text keys, text or bool values.
	 *
	 * @param array<array-key, mixed> $document The document.
	 */
	private static function normalised( array $document ): bool {
		foreach ( $document as $key => $value ) {
			if ( ! is_string( $key ) || ( ! is_string( $value ) && ! is_bool( $value ) ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The answer of a tracked post.
	 *
	 * @param array<string, mixed> $state The state.
	 * @return array{status: string, reason: string, state: array<string, mixed>}
	 */
	private static function tracked( array $state ): array {
		return array(
			'status' => self::TRACKED,
			'reason' => '',
			'state'  => $state,
		);
	}

	/**
	 * The answer of a post that is known not to be tracked.
	 *
	 * @param string $reason One of the closed reasons.
	 * @return array{status: string, reason: string, state: null}
	 */
	private static function excluded( string $reason ): array {
		return array(
			'status' => self::EXCLUDED,
			'reason' => $reason,
			'state'  => null,
		);
	}

	/**
	 * The answer of everything that is not known.
	 *
	 * @return array{status: string, reason: string, state: null}
	 */
	private static function unavailable(): array {
		return array(
			'status' => self::UNAVAILABLE,
			'reason' => self::UNREADABLE,
			'state'  => null,
		);
	}
}
