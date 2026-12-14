<?php
/**
 * Output-time automatic links: a transformation of the page that is sent to a visitor, never of what is stored.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis\LinkEditing;

use MagneroSEO\Domain\Analysis\Fold;
use MagneroSEO\Domain\Analysis\LinkEditing\Capacity;
use MagneroSEO\Domain\Analysis\LinkEditing\Patch;
use MagneroSEO\Domain\Analysis\LinkEditing\RuleSet;
use MagneroSEO\Infrastructure\WordPress\Analysis\Policy\ContentLocale;
use Throwable;
use WP_Post;

/**
 * The optional "link the phrases of my rules while the page is built" mode. It is OFF unless the site owner switched it on in the rule settings, it never writes anything
 * (no post, no option, no meta, no cache, no cron event, no request to another address) and it is bounded so that it can sit on the path of a page view:
 *
 *  - gates, in this order, each one cheap: the front end only (not the admin, a feed, an AJAX or REST request or a cron run); the main content of a singular page in the loop of the
 *    main query; a post of a supported type that is published and not password protected; the page itself is indexable by the very rules the head and the sitemaps use (a
 *    noindex page, a page whose canonical is another page or a page an own redirect claims gets no extra links); the rules are readable and the switch is on;
 *  - bounds: one run per post per request, a body of at most Capacity::RENDER_CONTENT_BYTES (a longer one is shown as it is), at most Capacity::RENDER_LINKS links added (and
 *    the smaller number the owner chose), the targets of at most Capacity::RENDER_RESOLVED rules resolved (the first enabled rules, in their order, whose first word is found in
 *    the page), the work of HtmlEditor (a text node over its limit is not read; a page whose phrases have too many matches is shown as it is);
 *  - what it links is what a stored preview would link, by the same HtmlEditor: whole words in plain text, never inside a link, heading, code, form control, shortcode or
 *    template token, never across tags, never to the page itself, at most the per-target number of links to one target (the links the page already has count).
 *
 * The one read it makes is one option row (the rules), once per singular page view, because the rules are not kept in the autoloaded options; a page view never scans the site,
 * and the targets are only looked at for rules that can match this very page. Whatever goes wrong, the page is shown without the extra links.
 */
final class RenderLinker {

	/**
	 * The posts this request already handled, by ID.
	 *
	 * @var array<int, true>
	 */
	private array $done = array();

	/**
	 * The rules of this request, once they were read (null when they can not be read).
	 *
	 * @var RuleSet|null
	 */
	private ?RuleSet $rules = null;

	/**
	 * Whether the rules were read in this request.
	 *
	 * @var bool
	 */
	private bool $read = false;

	/**
	 * Creates the linker.
	 *
	 * @param RuleStore          $store   The saved rules.
	 * @param TargetPolicy       $targets Which posts a link may be written to (also asked about the page itself).
	 * @param HtmlEditor         $editor  Plans the links.
	 * @param ContentLocale|null $locale  The locale of the content of a post: the page is matched in its own locale; null for the site locale.
	 */
	public function __construct(
		private readonly RuleStore $store,
		private readonly TargetPolicy $targets,
		private readonly HtmlEditor $editor,
		private readonly ?ContentLocale $locale = null,
	) {
	}

	/**
	 * Hooks the filter of the content. Hooking it again changes nothing.
	 */
	public function register(): void {
		if ( false === has_filter( 'the_content', array( $this, 'filter' ) ) ) {
			// After the blocks, the shortcodes and the automatic paragraphs of WordPress: this reads the HTML that is about to be sent.
			add_filter( 'the_content', array( $this, 'filter' ), 20 );
		}
	}

	/**
	 * The filter of the content: the body with the links of the rules, or the body as it is.
	 *
	 * @param mixed $content The content of the post being output.
	 * @return mixed
	 */
	public function filter( mixed $content ): mixed {
		if ( ! is_string( $content ) || '' === $content || strlen( $content ) > Capacity::RENDER_CONTENT_BYTES || ! $this->in_scope() ) {
			return $content;
		}

		$post = get_post();

		if ( ! $post instanceof WP_Post || isset( $this->done[ (int) $post->ID ] ) || (int) get_queried_object_id() !== (int) $post->ID ) {
			return $content;
		}

		$this->done[ (int) $post->ID ] = true;

		if ( 'publish' !== $post->post_status || post_password_required( $post ) ) {
			return $content;
		}

		$rules = $this->rules();

		if ( null === $rules || ! $rules->render || array() === $rules->enabled() ) {
			return $content;
		}

		try {
			return $this->link( $content, $post, $rules );
		} catch ( Throwable ) {
			return $content;
		}
	}

	/**
	 * Whether this is the main content of a page on the front end.
	 */
	private function in_scope(): bool {
		return ! is_admin() && ! is_feed() && ! wp_doing_ajax() && ! wp_doing_cron() && ! wp_is_json_request() && is_singular() && in_the_loop() && is_main_query();
	}

	/**
	 * The rules of this request, read once.
	 */
	private function rules(): ?RuleSet {
		if ( ! $this->read ) {
			$this->rules = $this->store->read_cached();
			$this->read  = true;
		}

		return $this->rules;
	}

	/**
	 * Adds the links of the rules to a body.
	 *
	 * @param string  $content The body.
	 * @param WP_Post $post    The post being output.
	 * @param RuleSet $rules   The rules (the switch is on).
	 */
	private function link( string $content, WP_Post $post, RuleSet $rules ): string {
		$page = $this->targets->check( (int) $post->ID, false );

		// A page that is not itself public and indexable gets nothing: it would be work for no visitor and no search engine.
		if ( ! $page instanceof Target ) {
			return $content;
		}

		$turkish  = Fold::is_turkish( null === $this->locale ? get_locale() : $this->locale->of( $post ) );
		$folded   = Fold::lower( html_entity_decode( $content, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), $turkish );
		$jobs     = array();
		$resolved = 0;

		foreach ( $rules->enabled() as $rule ) {
			if ( $resolved >= Capacity::RENDER_RESOLVED || $rule->target === (int) $post->ID ) {
				continue;
			}

			// Only a rule whose first word is in the page is worth looking at its target.
			if ( ! str_contains( $folded, Fold::lower( self::first_word( $rule->phrase ), $turkish ) ) ) {
				continue;
			}

			++$resolved;

			$target = $this->targets->check( $rule->target, false );

			if ( $target instanceof Target ) {
				$jobs[] = new InsertJob( $rule->phrase, $target->url, $target->id, $rule->is_sensitive(), $rule->limit() );
			}
		}

		if ( array() === $jobs ) {
			return $content;
		}

		$home = home_url();
		$keys = array();

		foreach ( $jobs as $job ) {
			$key = LinkKey::from_href( $job->url, '', $home );

			if ( '' !== $key ) {
				$keys[ $key ] = $job->target;
			}
		}

		$result = $this->editor->insert(
			$content,
			$jobs,
			$turkish,
			static function ( string $href ) use ( $home, $page, $keys ): ?int {
				$key = LinkKey::from_href( $href, $page->url, $home );

				return '' !== $key && isset( $keys[ $key ] ) ? $keys[ $key ] : null;
			},
			$rules->per_target,
			min( $rules->render_max, Capacity::RENDER_LINKS ),
			Capacity::RENDER_CONTENT_BYTES
		);

		if ( '' !== $result->code || $result->over || array() === $result->edits ) {
			return $content;
		}

		$patch = Patch::of( $result->edits );
		$out   = null === $patch ? null : $patch->apply( $content );

		return null === $out ? $content : $out;
	}

	/**
	 * The first word of a phrase (the part before the first space).
	 *
	 * @param string $phrase The phrase.
	 */
	private static function first_word( string $phrase ): string {
		$position = mb_strpos( $phrase, ' ', 0, 'UTF-8' );

		return false === $position ? $phrase : mb_substr( $phrase, 0, $position, 'UTF-8' );
	}
}
