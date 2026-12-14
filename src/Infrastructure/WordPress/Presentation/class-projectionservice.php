<?php
/**
 * The one service that projects the head of a page of this site.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Presentation;

use InvalidArgumentException;
use MagneroSEO\Domain\Context;
use MagneroSEO\Domain\Multilingual\CachePart;
use MagneroSEO\Domain\Presentation\Answer;
use MagneroSEO\Domain\Presentation\Budget;
use MagneroSEO\Domain\Presentation\Limits;
use MagneroSEO\Domain\Presentation\Projection;
use MagneroSEO\Domain\Presentation\Reason;
use MagneroSEO\Domain\Presentation\RobotsTag;
use MagneroSEO\Domain\Presentation\Subject;
use MagneroSEO\Domain\Resolution;
use MagneroSEO\Domain\Resolver;
use MagneroSEO\Domain\Robots;
use MagneroSEO\Domain\Settings;
use MagneroSEO\Domain\TagBuilder;
use MagneroSEO\Infrastructure\Schema\JsonLd;
use MagneroSEO\Infrastructure\WordPress\MediaCatalog;
use MagneroSEO\Infrastructure\WordPress\MetaRepository;
use MagneroSEO\Infrastructure\WordPress\Multilingual\SubjectFrame;
use MagneroSEO\Infrastructure\WordPress\PluginInspector;
use MagneroSEO\Infrastructure\WordPress\SchemaHeadOutput;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use RuntimeException;
use Throwable;

/**
 * What the REST route, the preview route, the block bindings source, the admin screen and the MCP tools all call, so that the five cannot disagree: it takes ONE page (a Subject, or an
 * address that the route resolver turns into one) and answers with a Projection of its head, or with one fixed reason.
 *
 * It describes a page the way the head output describes it and from the same pieces, with nothing of its own to decide. The context is built from the stored object and explicit values
 * (ExplicitContexts); the title, the description, the address, the social values and the robots decision are the shared resolver's (Resolver, Indexing, the same settings and the same
 * stored SEO document); the head tags are the shared tag builder's (TagBuilder), written and escaped per tag (HeadHtml); the advanced robots directives are the technical module's own
 * (AdvancedRobots); the structured data is the shared graph (SchemaHeadOutput::graph_for(), asked for the explicit page: the same owner, choice, article image, logo, trail and advanced,
 * shop and local nodes as the page prints, validated by the same validator and written by the same JSON-LD writer). It reads no main query, no conditional tag, no global post, runs no
 * wp_head and no output buffer, fetches nothing, and writes, schedules and caches nothing: a read of a public page changes no row, no option and no event. Nothing of it is stored; the
 * memo (see by_subject()) lives for one request and is bounded.
 *
 * Gates, in this order, before anything of a page is read: another full SEO plugin owns the head (PROVIDER_ACTIVE: this product does not present itself as the output provider of a site it
 * does not own), then, for the public answer, a site that asks not to be indexed (SITE_PRIVATE: a closed site gives nothing). The public answer then describes only what a visitor may see
 * (ExplicitContexts: a draft, a private, a scheduled, a trashed or a password protected post, a type the product does not describe, an object that does not exist and a page that does not
 * exist are refused before their SEO data is read, whoever asks, an administrator included). The preview answer is for a caller that proved the right to edit that object: it describes a post
 * that is not public as what it is (noindex, nofollow, nothing of its body, author or images), never as if it were published, and it is not offered for a closed site's public answer.
 *
 * The three parts follow the switches that own them and apply independently: the metadata part (title, description, canonical address, robots) while the metadata module is on, the social part
 * while the social module is on, the structured data while the schema module is on. A part that is off is null and says "off" in the scope; none of them switches another on, and the
 * projection enables nothing. A noindex page that a visitor may see stays a described page with the robots decision noindex (never turned into a not found), with the same canonical and
 * schema rules as the head. Every bound of Limits is enforced on the result: a text, an address, the head tags, the nodes or the script over its bound make the whole answer OVER_BUDGET, and
 * nothing is cut. Any failure while building ends as UNAVAILABLE, never as a partial answer.
 *
 * Known limits, stated and not hidden: the robots tag of a real page also carries the directives of core and of other code (for example max-image-preview), which no projection can
 * know; the structured data of the shop and local modules is only included while those modules are on and under their own gates; the projection of a page is only as current as the stored
 * data it reads, and the real page remains the reference.
 */
final class ProjectionService {

	/**
	 * The projections of this request that the memo keeps: each with the settings object and the native generations it was made under.
	 *
	 * @var array<string, array{settings: Settings, generation: string, answer: Answer}>
	 */
	private array $memo = array();

	/**
	 * Creates the service. Nothing is read.
	 *
	 * @param SettingsRepository $settings  The stored settings.
	 * @param MetaRepository     $post_meta The SEO documents of posts.
	 * @param MetaRepository     $term_meta The SEO documents of terms.
	 * @param PluginInspector    $inspector Detector of other full SEO plugins.
	 * @param ExplicitContexts   $contexts  The builder of the context of an explicit page.
	 * @param RouteResolver      $routes    The resolver of an address to a page.
	 * @param SchemaHeadOutput   $schema    The shared graph composition (graph_for()).
	 * @param AdvancedRobots     $robots    The advanced robots directives of the technical module.
	 */
	public function __construct(
		private readonly SettingsRepository $settings,
		private readonly MetaRepository $post_meta,
		private readonly MetaRepository $term_meta,
		private readonly PluginInspector $inspector,
		private readonly ExplicitContexts $contexts,
		private readonly RouteResolver $routes,
		private readonly SchemaHeadOutput $schema,
		private readonly AdvancedRobots $robots,
	) {
	}

	/**
	 * Whether another full SEO plugin owns the head of the site.
	 */
	public function provider_active(): bool {
		return ! $this->inspector->owns_frontend();
	}

	/**
	 * The public projection of the page that an address names.
	 *
	 * @param string $url The address, a bounded http(s) address of this site; nothing is fetched.
	 * @return array{answer: Answer, subject: Subject|null, notes: list<string>} The answer, the page that was found and the fixed notes of the address reader.
	 */
	public function by_url( string $url ): array {
		$gate = $this->gate( false );

		if ( '' !== $gate ) {
			return array(
				'answer'  => Answer::refused( $gate ),
				'subject' => null,
				'notes'   => array(),
			);
		}

		$resolved = $this->routes->resolve( $url );

		if ( null === $resolved['subject'] ) {
			return array(
				'answer'  => Answer::refused( $resolved['reason'] ),
				'subject' => null,
				'notes'   => $resolved['notes'],
			);
		}

		return array(
			'answer'  => $this->by_subject( $resolved['subject'], false ),
			'subject' => $resolved['subject'],
			'notes'   => $resolved['notes'],
		);
	}

	/**
	 * The projection of a page.
	 *
	 * With $memo the answer is kept for the rest of this request (at most Limits::MEMO_ENTRIES of them) and handed out again for as long as nothing it was made from has changed: the
	 * settings object (the repository hands out a new one whenever the stored option changes) and the native generations of posts, terms and users (WordPress moves one on every post, term,
	 * user and meta write). It is for a reader that asks for the same page many times in one request (the blocks of a page); a route or a tool asks without it and always reads again.
	 *
	 * @param Subject $subject The page.
	 * @param bool    $preview Whether the caller proved the right to edit the object (a post that is not public is then described as what it is). The caller must have asked that right.
	 * @param bool    $memo    Whether to keep and reuse the answer for this request.
	 */
	public function by_subject( Subject $subject, bool $preview = false, bool $memo = false ): Answer {
		$gate = $this->gate( $preview );

		if ( '' !== $gate ) {
			return Answer::refused( $gate );
		}

		$settings = $this->settings->get();
		$frame    = null;

		// With a language layer in use, the page is located and judged by the gates and its language is asked ONCE, here, before any key is made or any record is read: the frame is what the key,
		// the context, the SEO row and the structured data of this operation are all made from (a refused page is refused here, with no language asked and no row read). Without one nothing is
		// asked and nothing is located earlier than it always was.
		try {
			if ( $this->contexts->language_active() ) {
				$captured = $this->contexts->language_frame( $subject, $preview );
				$frame    = $captured['frame'];

				if ( null === $frame ) {
					return Answer::refused( $captured['reason'] );
				}
			}
		} catch ( Throwable ) {
			return Answer::refused( Reason::UNAVAILABLE );
		}

		$part = $frame?->snapshot?->part();
		$key  = self::memo_key( $subject->key(), $preview, $part );

		// While the ACF mapping is on, a projection may hold the text of a field. The native generations do not see such a value change, so the memo is neither used nor
		// filled: every ask reads again, and a page can never be served a value of this class's own old answer. The same for an operation whose language could not be settled.
		$memo = self::memoizable( $memo, $settings->acf_active(), $part );

		if ( $memo && isset( $this->memo[ $key ] ) && $this->memo[ $key ]['settings'] === $settings && self::generation() === $this->memo[ $key ]['generation'] ) {
			return $this->memo[ $key ]['answer'];
		}

		try {
			$answer = $this->build( $subject, $settings, $preview, $frame );
		} catch ( Throwable ) {
			$answer = Answer::refused( Reason::UNAVAILABLE );
		}

		if ( $memo ) {
			if ( count( $this->memo ) >= Limits::MEMO_ENTRIES ) {
				array_shift( $this->memo );
			}

			$this->memo[ $key ] = array(
				'settings'   => $settings,
				'generation' => self::generation(),
				'answer'     => $answer,
			);
		}

		return $answer;
	}

	/**
	 * The key of a projection in the memo: the page and the mode, and, when a language was asked for the page, the text of its snapshot (so two languages, two identities of one locale and an object
	 * and a request identity never share a record). Without a language part it is the key it always was. Pure.
	 *
	 * @param string         $subject_key The key of the Subject.
	 * @param bool           $preview     Whether the answer is a preview.
	 * @param CachePart|null $part        The language part, null for none.
	 */
	public static function memo_key( string $subject_key, bool $preview, ?CachePart $part ): string {
		return $subject_key . '|' . ( $preview ? 'preview' : 'public' ) . ( null === $part ? '' : '|' . $part->token );
	}

	/**
	 * Whether an operation may read and write the memo: it was asked for, the ACF mapping is off (a value of a field is invisible to every generation) and the language of the page, when there is
	 * one, was settled (an unresolved answer neither reads nor writes). Pure; the proof that a memo is skipped is the flow of by_subject(), not this.
	 *
	 * @param bool           $memo       Whether the caller asked for the memo.
	 * @param bool           $acf_active Whether the ACF mapping is on.
	 * @param CachePart|null $part       The language part, null for none.
	 */
	public static function memoizable( bool $memo, bool $acf_active, ?CachePart $part ): bool {
		return $memo && ! $acf_active && ( null === $part || $part->cacheable );
	}

	/**
	 * The gates that come before anything of a page is read.
	 *
	 * @param bool $preview Whether the answer is a preview for a caller who proved the right to edit the object.
	 * @return string An empty text when the page may be looked at, else one of the reason constants.
	 */
	private function gate( bool $preview ): string {
		if ( ! $this->inspector->owns_frontend() ) {
			return Reason::PROVIDER_ACTIVE;
		}

		if ( ! $preview && ! (bool) get_option( 'blog_public' ) ) {
			return Reason::SITE_PRIVATE;
		}

		return '';
	}

	/**
	 * The native generations that a projection is current for: the blog and the "last changed" of posts, terms and users.
	 */
	private static function generation(): string {
		return implode( '|', array( get_current_blog_id(), wp_cache_get_last_changed( 'posts' ), wp_cache_get_last_changed( 'terms' ), wp_cache_get_last_changed( 'users' ) ) );
	}

	/**
	 * Builds the projection of a page, once the gates passed.
	 *
	 * @param Subject           $subject  The page.
	 * @param Settings          $settings The stored settings.
	 * @param bool              $preview  Whether the caller proved the right to edit the object.
	 * @param SubjectFrame|null $frame    The frame of the operation (the located object and its language), null when no language layer is in use.
	 */
	private function build( Subject $subject, Settings $settings, bool $preview, ?SubjectFrame $frame ): Answer {
		$made = $this->contexts->for_subject( $subject, $settings, $preview, $frame, true );

		if ( null === $made['context'] ) {
			return Answer::refused( $made['reason'] );
		}

		$context = $made['context'];

		// The SEO document of the object, and only of content that is public: the document of a draft or a protected post is not even read.
		$repository = match ( $context->type ) {
			Context::SINGULAR => $this->post_meta,
			Context::TERM => $this->term_meta,
			default => null,
		};

		$meta       = null === $repository || $context->is_restricted() ? array() : $repository->get( $context->object_id );
		$social_on  = $settings->social_enabled();
		$resolution = ( new Resolver() )->resolve( $context, $settings, $meta, $social_on ? new MediaCatalog() : null );

		$directives = RobotsTag::closed( $this->robots->merge( Robots::merge( array(), $resolution->noindex, $resolution->nofollow ), $resolution ) );
		$noindex    = $resolution->noindex || Robots::is_noindex( $directives );
		$metadata   = $settings->metadata_enabled();

		$html = '';

		if ( $metadata ) {
			$html .= HeadHtml::title( $resolution->title ) . HeadHtml::robots( RobotsTag::content( $directives ) ) . HeadHtml::tags( TagBuilder::metadata( $resolution, $noindex ) );
		}

		if ( $social_on ) {
			$html .= HeadHtml::tags( TagBuilder::social( $resolution ) );
		}

		$structured = $this->structured( $subject, $settings, $resolution, $preview, $frame );

		if ( null === $structured ) {
			return Answer::refused( Reason::OVER_BUDGET );
		}

		$html .= $structured['script'];

		$canonical = $noindex ? null : $resolution->url;
		$social    = $social_on ? array(
			'open_graph' => $resolution->og,
			'twitter'    => $resolution->twitter,
		) : null;

		if ( ! Budget::texts_fit( array( $resolution->title, $resolution->description, ...array_values( $resolution->og ), ...array_values( $resolution->twitter ) ) ) || ! Budget::urls_fit( array( $canonical, $resolution->url ) ) || ! Budget::html_fits( $html ) ) {
			return Answer::refused( Reason::OVER_BUDGET );
		}

		return Answer::projected(
			new Projection(
				$html,
				$metadata ? $resolution->title : null,
				$metadata ? $resolution->description : null,
				$metadata ? $canonical : null,
				$metadata ? self::robots_of( $resolution, $directives, $noindex ) : null,
				$social,
				$structured['document'],
				array(
					'kind'      => $subject->kind,
					'subtype'   => $context->subtype,
					'object_id' => $context->object_id,
					'page'      => $subject->page,
					'url'       => $context->url,
					'sections'  => array(
						'metadata' => $metadata ? 'on' : 'off',
						'social'   => $social_on ? 'on' : 'off',
						'schema'   => $structured['state'],
					),
					'preview'   => $preview,
				),
				self::notes( $resolution )
			)
		);
	}

	/**
	 * The structured data of the page: the script, the document that the script carries and the state of the part. Null when the graph is over a bound.
	 *
	 * The graph is the shared one (SchemaHeadOutput::graph_for(), for the explicit page), built from a context made with the social switch off, as the page's own script is. The part is "off"
	 * while the schema module is off, "empty" when it is on and the page has no graph (a noindex page, a page that is not public), "unavailable" when the graph could not be written (the
	 * page prints nothing then either), and "on" with the script and the document otherwise.
	 *
	 * @param Subject           $subject    The page.
	 * @param Settings          $settings   The stored settings.
	 * @param Resolution        $resolution The shared resolution of the page.
	 * @param bool              $preview    Whether the caller proved the right to edit the object.
	 * @param SubjectFrame|null $frame      The frame of the operation: the second context is made from the same located object and language, and nothing is asked again.
	 * @return array{script: string, document: array<string, mixed>|null, state: string}|null
	 */
	private function structured( Subject $subject, Settings $settings, Resolution $resolution, bool $preview, ?SubjectFrame $frame ): ?array {
		$none = array(
			'script'   => '',
			'document' => null,
			'state'    => 'off',
		);

		if ( ! $settings->schema_enabled() ) {
			return $none;
		}

		$quiet = $settings->with_patch( array( 'social_enabled' => false ) );
		$made  = $this->contexts->for_subject( $subject, $quiet, $preview, $frame, true );

		if ( null === $made['context'] ) {
			return array(
				'script'   => '',
				'document' => null,
				'state'    => 'unavailable',
			);
		}

		$graph = $this->schema->graph_for( $made['context'], $resolution, $settings, true );
		$nodes = $graph['nodes'];

		if ( array() === $nodes ) {
			return array(
				'script'   => '',
				'document' => null,
				'state'    => 'empty',
			);
		}

		if ( ! Budget::nodes_fit( $nodes ) ) {
			return null;
		}

		try {
			$script = JsonLd::script( $nodes );
		} catch ( InvalidArgumentException | RuntimeException ) {
			return array(
				'script'   => '',
				'document' => null,
				'state'    => 'unavailable',
			);
		}

		if ( ! Budget::script_fits( $script ) ) {
			return null;
		}

		return array(
			'script'   => $script,
			'document' => array(
				'@context' => JsonLd::CONTEXT,
				'@graph'   => $nodes,
			),
			'state'    => 'on',
		);
	}

	/**
	 * The robots decisions of the projection: the two decisions, the directives this product contributes to the robots tag and the text of the tag.
	 *
	 * @param Resolution                 $resolution The shared resolution.
	 * @param array<string, string|true> $directives The closed directive map.
	 * @param bool                       $noindex    The final noindex decision (the resolution's, or a directive of the map).
	 * @return array<string, mixed>
	 */
	private static function robots_of( Resolution $resolution, array $directives, bool $noindex ): array {
		return array(
			'noindex'    => $noindex,
			'nofollow'   => $resolution->nofollow || Robots::is_nofollow( $directives ),
			'directives' => $directives,
			'content'    => RobotsTag::content( $directives ),
		);
	}

	/**
	 * The fixed notes of the resolver, closed: at most Limits::DIAGNOSTICS, each a short word of lowercase letters, digits and the characters of a code.
	 *
	 * @param Resolution $resolution The shared resolution.
	 * @return list<string>
	 */
	private static function notes( Resolution $resolution ): array {
		$notes = array();

		foreach ( $resolution->diagnostics as $note ) {
			if ( 1 === preg_match( '/\A[a-z0-9_:.-]{1,64}\z/D', $note ) ) {
				$notes[] = $note;
			}

			if ( count( $notes ) >= Limits::DIAGNOSTICS ) {
				break;
			}
		}

		return $notes;
	}
}
