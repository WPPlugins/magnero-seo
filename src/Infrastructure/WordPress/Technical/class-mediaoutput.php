<?php
/**
 * The text of images, made when the owner left it out and asked for it.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Technical;

use MagneroSEO\Domain\Technical\Limits;
use MagneroSEO\Domain\Technical\MediaText;
use MagneroSEO\Domain\Technical\TechnicalSettings;
use MagneroSEO\Domain\Text;
use WP_HTML_Tag_Processor;
use WP_Post;

/**
 * Gives an image on the page an "alt" and a "title" from a template, at the moment the page is built, when the owner switched that on (each one on its own) and there is PROOF that the image
 * has none. Nothing is stored: no attachment, no post, no block, no meta row is written, so switching it off puts every page back exactly as it was. It is off by default; with both switches
 * off (or the module off) nothing is hooked.
 *
 * The owner's own decision is never changed, and where a decision can not be told from a missing value the image is left as it is. Three places an image is made:
 *
 *  - The images in the text of a post, a widget or a block (the filter "the_content", after core added its own attributes): read with the HTML reader of WordPress (WP_HTML_Tag_Processor), never with a
 *    regular expression over the whole text. An "alt" attribute that is there, empty or not, is never changed (the empty one is the author's decision for a decorative image); one that is not there is given
 *    the text, when the attachment has no stored alt row either. A "title" that is not there is given the text. Only the attributes of an <img> tag are touched and everything else is returned byte for byte.
 *  - The featured image (the filter "post_thumbnail_html"), because that filter carries the ORIGINAL attributes the caller passed: an alt the caller passed, empty or not, is the decision and is kept; with no alt
 *    passed, and no stored alt row, the empty alt in the markup is WordPress's own and is given the text.
 *  - Any other image made by wp_get_attachment_image() (the filter "wp_get_attachment_image_attributes"): that filter sees only the MERGED attributes, and WordPress fills an empty alt itself when no text is
 *    stored, so an empty alt there is the same whether the caller said nothing or deliberately asked for an empty one (a decorative image). It can not be told, so the empty alt is KEPT and a diagnostic
 *    (alt_empty_unproven) is kept for the request. The alt is given there only when the attributes hold no alt key at all and no row is stored. A title is given when the attributes hold none (WordPress
 *    never fills one, so its absence is proof). A real fix for the empty alt of these calls needs a seam that hands the original attributes of the call to the filter (a wrapper the theme calls, or a change
 *    in WordPress); none is invented here.
 *
 * Which attachment an image is, is decided with evidence, never by a name that looks alike: the "wp-image-ID" class names a CANDIDATE, and the image is tied to it only when the attachment exists, is an image, is
 * public (its status, through its chain of parents, is published, and no link of the chain has a password), and the address of the image is on the same origin as the address WordPress gives the attachment (scheme,
 * host and port, no user information; a path alone is read against that origin) in the same directory with a file name that is the name of the file of the attachment, of one of its generated sizes or of its original
 * image, all from the stored data of the attachment. An address that does not fit, a remote image, a CDN address that the attachment's own address does not use, an unknown source: the image is left as it is, and a
 * remote image is never fetched or looked at. {title} is the title of the ATTACHMENT, never of the page, and only a public attachment gives it.
 *
 * Every fact about an attachment (its row and the rows of its parents, its stored file, its stored alt row, its stored metadata) comes from AttachmentFacts, which reads it by its exact key within budgets and
 * never through the functions of WordPress that load the whole meta of an attachment (metadata_exists(), get_post_meta(), wp_get_attachment_metadata(), wp_attachment_is_image(), wp_get_attachment_url() and
 * get_post_status() are not called here); see that class for what is read, what is refused and which filters are still applied. A fact that could not be established, a stored value that is doubled, over its
 * bound or damaged, a parent that is missing or a chain that loops: the image is left as it is, and nothing of it ever counts as "no alt" or as an attachment that is not tied to the image.
 *
 * Bounds: a text over Limits::CONTENT_BYTES, with more than Limits::IMAGES_PER_CONTENT images or naming more than Limits::ATTACHMENTS_PER_CONTENT different attachments is returned exactly as it came, with the reason
 * kept as a diagnostic (see rewrite() and diagnostics()); so is a text whose attachments could not be read within the budgets of the request (Limits::FACT_ATTACHMENTS_PER_REQUEST, FACT_ROWS_PER_REQUEST,
 * FACT_BYTES_PER_REQUEST) or whose read failed (media_budget, media_facts_failed); a text is changed only after every image of it was counted and every attachment of it was read, so a bound or an error never leaves
 * a text half changed. What is read for an attachment is kept for the request, so an image that appears again reads nothing again. It runs only on an ordinary page of the front end that Magnero SEO owns the head
 * of (FrontGate): not in the admin, a feed, a preview, a REST or AJAX call. A text that comes out empty is not written. The values are set through the reader of WordPress, which escapes them.
 *
 * What is NOT bounded, and is said so: the work that WordPress, the theme and other plugins do before the filters of this class run (the filters of core that add the attributes of an image may load
 * the meta of the attachments of a text before the filter "the_content" of this class runs; that was not traced and nothing is claimed about it), and what the callbacks of the filters that
 * AttachmentFacts applies read or allocate.
 *
 * @phpstan-import-type Fact from AttachmentFacts
 */
final class MediaOutput {

	/**
	 * The attribute of the alt text and of the title.
	 */
	private const ALT   = 'alt';
	private const TITLE = 'title';

	/**
	 * The diagnostics of this request, a fixed word each, at most Limits::DIAGNOSTICS.
	 *
	 * @var list<string>
	 */
	private array $diagnostics = array();

	/**
	 * Creates the output.
	 *
	 * @param SettingsStore        $store The settings of the module.
	 * @param FrontGate            $gate  The gate of the front end.
	 * @param AttachmentFacts|null $facts The reader of the facts of attachments, one for the request; null for the one of this site, made when it is first needed.
	 */
	public function __construct(
		private readonly SettingsStore $store,
		private readonly FrontGate $gate,
		private ?AttachmentFacts $facts = null,
	) {
	}

	/**
	 * Hooks the filters, only when the module is on and one of the two switches is on.
	 */
	public function register(): void {
		$settings = $this->store->settings();

		if ( null === $settings || ! $settings->enabled() || ( ! $settings->media_alt() && ! $settings->media_title() ) ) {
			return;
		}

		add_filter( 'wp_get_attachment_image_attributes', array( $this, 'attributes' ), 10, 3 );
		add_filter( 'the_content', array( $this, 'content' ), 14 );

		if ( $settings->media_alt() ) {
			add_filter( 'post_thumbnail_html', array( $this, 'thumbnail' ), 20, 5 );
		}
	}

	/**
	 * The diagnostics of this request: the fixed words of what was left alone and why (content_too_large, too_many_images, too_many_attachments, alt_empty_unproven, and the reasons of AttachmentFacts:
	 * media_budget, media_facts_failed, media_facts_duplicate, media_facts_oversize, media_facts_corrupt, media_chain_unproven, media_address_unproven).
	 *
	 * @return list<string>
	 */
	public function diagnostics(): array {
		return $this->diagnostics;
	}

	/**
	 * Fills the attributes of an attachment image when there is proof that it has none (see the class comment).
	 *
	 * @param mixed $attr       The merged attributes of the image.
	 * @param mixed $attachment The attachment (a WP_Post).
	 * @param mixed $size       The size (not looked at).
	 */
	public function attributes( mixed $attr, mixed $attachment = null, mixed $size = null ): mixed {
		unset( $size );

		$settings = $this->settings();

		if ( null === $settings || ! is_array( $attr ) || ! $attachment instanceof WP_Post ) {
			return $attr;
		}

		$fact = $this->fact( (int) $attachment->ID, $settings->media_alt() );

		if ( null === $fact ) {
			return $attr;
		}

		$has_row = $fact['alt_row'];

		if ( MediaText::fills_alt_of_attributes( $settings->media_alt(), $has_row, array_key_exists( self::ALT, $attr ) ) ) {
			$text = $this->text( $settings->media_alt_template(), $fact, Limits::ALT_CHARS );

			if ( '' !== $text ) {
				$attr[ self::ALT ] = $text;
			}
		} elseif ( $settings->media_alt() && ! $has_row && '' === ( $attr[ self::ALT ] ?? null ) ) {
			$this->note( 'alt_empty_unproven' );
		}

		if ( MediaText::fills_title( $settings->media_title(), $attr[ self::TITLE ] ?? null ) ) {
			$text = $this->text( $settings->media_title_template(), $fact, Limits::TITLE_CHARS );

			if ( '' !== $text ) {
				$attr[ self::TITLE ] = $text;
			}
		}

		return $attr;
	}

	/**
	 * Gives the featured image an alt text when the caller passed none (see the class comment: this filter carries the original attributes of the call).
	 *
	 * @param mixed $html         The markup of the featured image.
	 * @param mixed $post_id      The post (not looked at).
	 * @param mixed $thumbnail_id The attachment of the featured image.
	 * @param mixed $size         The size (not looked at).
	 * @param mixed $attr         The attributes the caller passed (an array, or a query string).
	 */
	public function thumbnail( mixed $html, mixed $post_id = null, mixed $thumbnail_id = null, mixed $size = null, mixed $attr = null ): mixed {
		unset( $post_id, $size );

		$settings = $this->settings();

		if ( null === $settings || ! $settings->media_alt() || ! is_string( $html ) || '' === $html || strlen( $html ) > Limits::CONTENT_BYTES || ! is_numeric( $thumbnail_id ) ) {
			return $html;
		}

		$given     = is_array( $attr ) ? $attr : ( is_string( $attr ) && '' !== $attr ? wp_parse_args( $attr ) : array() );
		$processor = new WP_HTML_Tag_Processor( $html );

		if ( ! $processor->next_tag( array( 'tag_name' => 'IMG' ) ) ) {
			return $html;
		}

		$caller = array_key_exists( self::ALT, $given );
		$markup = $processor->get_attribute( self::ALT );

		// What the caller and the markup say decides first, with the stored row assumed absent: a caller's alt (empty or not) and an alt in the markup are never changed, so the attachment is only read when the alt
		// could be given at all. The stored row is asked in the second decision, which is the same function with the row that was found.
		if ( ! MediaText::fills_alt_of_thumbnail( true, false, $caller, $markup ) ) {
			return $html;
		}

		$fact = $this->fact( (int) $thumbnail_id, true );

		if ( null === $fact || ! MediaText::fills_alt_of_thumbnail( true, $fact['alt_row'], $caller, $markup ) ) {
			return $html;
		}

		$text = $this->text( $settings->media_alt_template(), $fact, Limits::ALT_CHARS );

		if ( '' === $text ) {
			return $html;
		}

		$processor->set_attribute( self::ALT, $text );

		return $processor->get_updated_html();
	}

	/**
	 * Fills the images in a text that have none.
	 *
	 * @param mixed $content The text (HTML), after the filters of core that add the attributes of an image.
	 */
	public function content( mixed $content ): mixed {
		$settings = $this->settings();

		if ( null === $settings || ! is_string( $content ) || '' === $content || false === stripos( $content, '<img' ) ) {
			return $content;
		}

		return $this->rewrite( $content, $settings )['html'];
	}

	/**
	 * The text with the missing "alt" and "title" attributes of its images given, and the diagnostic when it was left as it is.
	 *
	 * @param string            $content  The text (HTML).
	 * @param TechnicalSettings $settings The settings.
	 * @return array{html: string, diagnostic: string|null} The text (the very same string when nothing was changed or a bound was met) and the fixed word of the bound that was met, null for none.
	 */
	public function rewrite( string $content, TechnicalSettings $settings ): array {
		if ( strlen( $content ) > Limits::CONTENT_BYTES ) {
			return $this->unchanged( $content, 'content_too_large' );
		}

		// First pass: count the images and collect the attachments they name; nothing is changed yet, so a bound that is met leaves the text as it came.
		$counter = new WP_HTML_Tag_Processor( $content );
		$images  = 0;
		$ids     = array();

		while ( $counter->next_tag( array( 'tag_name' => 'IMG' ) ) ) {
			++$images;

			if ( $images > Limits::IMAGES_PER_CONTENT ) {
				return $this->unchanged( $content, 'too_many_images' );
			}

			$id = self::attachment_id( $counter->get_attribute( 'class' ) );

			if ( $id > 0 ) {
				$ids[ $id ] = $id;
			}

			if ( count( $ids ) > Limits::ATTACHMENTS_PER_CONTENT ) {
				return $this->unchanged( $content, 'too_many_attachments' );
			}
		}

		if ( array() === $ids ) {
			return array(
				'html'       => $content,
				'diagnostic' => null,
			);
		}

		// The facts of every named attachment, all of them before anything is changed: in a fixed number of statements, within the budgets of the request, and kept for the request (see AttachmentFacts). When
		// they can not all be read (a budget is spent, or the database fails) the text is returned exactly as it came: a text is never half changed.
		$facts = $this->facts();

		if ( null === $facts ) {
			return $this->unchanged( $content, AttachmentFacts::FAILED );
		}

		$refusal = $facts->load( array_values( $ids ), $settings->media_alt(), true );

		if ( null !== $refusal ) {
			return $this->unchanged( $content, $refusal );
		}

		$processor = new WP_HTML_Tag_Processor( $content );
		$changed   = false;

		while ( $processor->next_tag( array( 'tag_name' => 'IMG' ) ) ) {
			$id   = self::attachment_id( $processor->get_attribute( 'class' ) );
			$fact = $id > 0 ? $facts->describe( $id, $settings->media_alt(), true ) : null;

			if ( null === $fact || AttachmentFacts::READY !== $fact['state'] ) {
				if ( null !== $fact && AttachmentFacts::UNKNOWN === $fact['state'] ) {
					$this->note( $fact['reason'] );
				}

				continue;
			}

			if ( ! self::source_is_attachment( $fact, $processor->get_attribute( 'src' ) ) ) {
				continue;
			}

			if ( MediaText::fills_alt_of_markup( $settings->media_alt(), $fact['alt_row'], $processor->get_attribute( self::ALT ) ) ) {
				$text = $this->text( $settings->media_alt_template(), $fact, Limits::ALT_CHARS );

				if ( '' !== $text ) {
					$processor->set_attribute( self::ALT, $text );

					$changed = true;
				}
			}

			if ( MediaText::fills_title( $settings->media_title(), $processor->get_attribute( self::TITLE ) ) ) {
				$text = $this->text( $settings->media_title_template(), $fact, Limits::TITLE_CHARS );

				if ( '' !== $text ) {
					$processor->set_attribute( self::TITLE, $text );

					$changed = true;
				}
			}
		}

		return array(
			'html'       => $changed ? $processor->get_updated_html() : $content,
			'diagnostic' => null,
		);
	}

	/**
	 * The settings, when this request is an ordinary page of the front end that Magnero SEO owns the head of and the module is on with one of the switches; null otherwise.
	 */
	private function settings(): ?TechnicalSettings {
		$settings = $this->store->settings();

		if ( null === $settings || ! $settings->enabled() || ( ! $settings->media_alt() && ! $settings->media_title() ) || ! $this->gate->html_page() ) {
			return null;
		}

		return $settings;
	}

	/**
	 * The reader of the facts of attachments: the one given, else the one of this site, made once.
	 */
	private function facts(): ?AttachmentFacts {
		$this->facts ??= AttachmentFacts::for_site();

		return $this->facts;
	}

	/**
	 * The facts of ONE attachment for the filters that see one image at a time (the attributes of an image and the featured image), when it is a public image whose facts were all established; null otherwise,
	 * and then the image is left as it is. A reason (the attachment's own, or a read that failed or a budget that is spent) is kept as a diagnostic; an attachment that is simply not a public image is not.
	 *
	 * @param int  $id  The attachment.
	 * @param bool $alt Whether the stored alt row is needed.
	 * @return array<string, mixed>|null
	 *
	 * @phpstan-return Fact|null
	 */
	private function fact( int $id, bool $alt ): ?array {
		if ( $id < 1 ) {
			return null;
		}

		$facts = $this->facts();

		if ( null === $facts ) {
			$this->note( AttachmentFacts::FAILED );

			return null;
		}

		$refusal = $facts->load( array( $id ), $alt, false );

		if ( null !== $refusal ) {
			$this->note( $refusal );

			return null;
		}

		$fact = $facts->describe( $id, $alt, false );

		if ( AttachmentFacts::READY === $fact['state'] ) {
			return $fact;
		}

		if ( AttachmentFacts::UNKNOWN === $fact['state'] ) {
			$this->note( $fact['reason'] );
		}

		return null;
	}

	/**
	 * The text of a template for an attachment: its title and the name of its file, as they were read within their bounds. Empty when the template is not acceptable (the store only keeps acceptable ones; this
	 * is defence in depth) or gives nothing.
	 *
	 * @param string               $template The template.
	 * @param array<string, mixed> $fact     The facts of the attachment (see AttachmentFacts::describe()).
	 * @param int                  $max      The most characters.
	 *
	 * @phpstan-param Fact $fact
	 */
	private function text( string $template, array $fact, int $max ): string {
		if ( null !== MediaText::issue( $template ) ) {
			return '';
		}

		return MediaText::render(
			$template,
			Text::from_html( $fact['title'] ),
			MediaText::filename_text( $fact['file'] ),
			$max
		);
	}

	/**
	 * Keeps a diagnostic of this request, once.
	 *
	 * @param string $word The fixed word.
	 */
	private function note( string $word ): void {
		if ( count( $this->diagnostics ) < Limits::DIAGNOSTICS && ! in_array( $word, $this->diagnostics, true ) ) {
			$this->diagnostics[] = $word;
		}
	}

	/**
	 * Keeps a diagnostic of this request and answers the text as it came.
	 *
	 * @param string $content The text.
	 * @param string $word    The fixed word of the bound.
	 * @return array{html: string, diagnostic: string}
	 */
	private function unchanged( string $content, string $word ): array {
		$this->note( $word );

		return array(
			'html'       => $content,
			'diagnostic' => $word,
		);
	}

	/**
	 * The attachment a "wp-image-ID" class names, 0 for none.
	 *
	 * @param mixed $classes The value of the class attribute of the tag (a text, true for an attribute without a value, null when there is none).
	 */
	private static function attachment_id( mixed $classes ): int {
		return is_string( $classes ) && 1 === preg_match( '/(?:^|\s)wp-image-([1-9][0-9]{0,9})(?:\s|$)/', $classes, $found ) ? (int) $found[1] : 0;
	}

	/**
	 * Whether the address of an image is an address of the attachment, proved from what is stored about the attachment: the address WordPress gives it (which a CDN plugin filters like any other
	 * code) and the file names of the attachment (the file, its generated sizes and its original image), both established by AttachmentFacts within their bounds. The origin (scheme, host, port) and the
	 * directory have to be the same, there may be no user information, and the file name has to be exactly one of the names; a path alone is read against the origin of the attachment. Anything else, a name
	 * that only starts alike included, is no match.
	 *
	 * @param array<string, mixed> $fact The facts of the attachment, with its address and its file names.
	 * @param mixed                $src  The src attribute of the tag.
	 *
	 * @phpstan-param Fact $fact
	 */
	private static function source_is_attachment( array $fact, mixed $src ): bool {
		$want = '' === $fact['url'] ? null : self::location( $fact['url'], null );
		$have = is_string( $src ) && null !== $want ? self::location( $src, $want ) : null;

		if ( null === $want || null === $have || $want['scheme'] !== $have['scheme'] || $want['host'] !== $have['host'] || $want['port'] !== $have['port'] || dirname( $want['path'] ) !== dirname( $have['path'] ) ) {
			return false;
		}

		$names = array_values( array_unique( array_filter( array_merge( array( basename( $want['path'] ) ), $fact['names'] ), static fn ( string $name ): bool => '' !== $name ) ) );

		return in_array( basename( $have['path'] ), $names, true );
	}

	/**
	 * The origin and the path of an address: lower case scheme and host, the port (the default of the scheme when none is given) and the path, without the query and the fragment. An address with user
	 * information, with no path, with a scheme that is not http or https, or with no host that can be found (a path alone, or a "//" address, takes the origin of the base) is null.
	 *
	 * @param string                    $url  The address.
	 * @param array<string, mixed>|null $base The location the address is read against, null for none.
	 * @return array{scheme: string, host: string, port: int, path: string}|null
	 *
	 * @phpstan-param array{scheme: string, host: string, port: int, path: string}|null $base
	 */
	private static function location( string $url, ?array $base ): ?array {
		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || ! isset( $parts['path'] ) || ! is_string( $parts['path'] ) || '' === $parts['path'] ) {
			return null;
		}

		$has_host = isset( $parts['host'] ) && is_string( $parts['host'] ) && '' !== $parts['host'];
		$scheme   = isset( $parts['scheme'] ) && is_string( $parts['scheme'] ) ? strtolower( $parts['scheme'] ) : ( null === $base ? '' : $base['scheme'] );
		$host     = $has_host ? strtolower( (string) $parts['host'] ) : ( null === $base ? '' : $base['host'] );

		if ( '' === $host || ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return null;
		}

		if ( isset( $parts['port'] ) ) {
			$port = (int) $parts['port'];
		} elseif ( ! $has_host && null !== $base ) {
			$port = $base['port'];
		} else {
			$port = 'https' === $scheme ? 443 : 80;
		}

		return array(
			'scheme' => $scheme,
			'host'   => $host,
			'port'   => $port,
			'path'   => $parts['path'],
		);
	}
}
