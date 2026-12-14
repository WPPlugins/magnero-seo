<?php
/**
 * The block bindings source of the public SEO projection.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Presentation;

use MagneroSEO\Domain\Presentation\BindingRules;
use MagneroSEO\Domain\Presentation\Fields;
use MagneroSEO\Domain\Presentation\Subject;
use MagneroSEO\Domain\Url;
use MagneroSEO\Infrastructure\WordPress\Hooks;
use WP_Block;
use WP_Block_Type;

/**
 * Registers the source "magnero-seo/seo" of the Block Bindings API of WordPress and answers it from the one projection service, so that a block can show what the head of its page says: the
 * title, the description, the canonical address and the Open Graph and Twitter texts and images, and nothing else.
 *
 * Registration. On "init", only while the module and the source are switched on, only when the API exists (register_block_bindings_source() and get_block_bindings_source(): read in WordPress 7.1.3,
 * with no claim about another version) and only once. The source asks for the context of the block it is used in: "postId" and "postType" (and "termId" and "taxonomy" where a block has them).
 *
 * The value of a binding (value()), in the order the checks are made, and the one distinction that matters:
 *  - the arguments must be exactly {"field": "<one of the nine fields>"}, and the field must be compatible with the block and the attribute (BindingRules: a text only to a text attribute, an address
 *    only to an address attribute, only the blocks and attributes of the matrix). Anything else (an unknown block, an attribute that is not listed, another field, another argument) fails closed with
 *    NULL: the source gives no value and the block keeps its own content. Nothing of an object is read for it;
 *  - the object is the one of the block's CONTEXT (postId with postType, or termId with taxonomy), never the global post or the main query. A block that has no object, a context that names a post
 *    and a term at once and a context that is not well formed are NULL as well (there is nothing to describe, or no way to tell which object is meant);
 *  - the object must be one that a visitor may see, judged again at the moment of the read (ProjectionService, public mode, with the same site visibility and provider rules as the route):
 *    a draft, a private, a scheduled, a trashed or a password protected post, a type the product does not describe, an object that does not exist, a post whose type is not the one the context says,
 *    a closed site and a site another SEO plugin owns all give an explicit EMPTY text, never NULL. This is the distinction: NULL keeps the saved content of the block, and a saved content can hold
 *    something that must not be shown now (a value that was a copy of a field of a page that has since become private); EMPTY replaces it with nothing;
 *  - an object that may be shown but has no value for the field (the module that owns it is off, the page has no such value, a noindex page has no canonical address) is NULL: the block keeps its own content,
 *    which is what its author wrote.
 *
 * The value is escaped the way core uses it, and not twice. Core writes the value of a rich text attribute (content, text, caption) as HTML after wp_kses_post(), so it is given as esc_html() text
 * (a "<" in a title stays text, and an entity already in the text is not encoded again); core writes the value of an attribute of a tag (alt, title, url) with its own escaping (set_attribute() escapes
 * the characters of an attribute, and an address through esc_url()), so it is given as the plain text and the plain, valid address; a block that renders by a function reads the plain value and escapes it
 * itself. The attributes that are rich text and that are plain are read from the block's own definition, not guessed. No raw stored document, no setting, no secret and no identifier of another
 * object is ever a value.
 *
 * It reads and writes nothing of its own: it is a read of the projection, which writes, schedules and caches nothing.
 */
final class BlockSource {

	/**
	 * The context a binding uses.
	 */
	public const CONTEXT = array( 'postId', 'postType', 'termId', 'taxonomy' );

	/**
	 * Creates the source. Nothing is read or hooked here.
	 *
	 * @param SettingsStore     $store      The settings of the projection.
	 * @param ProjectionService $projection The one service that projects a page.
	 */
	public function __construct(
		private readonly SettingsStore $store,
		private readonly ProjectionService $projection,
	) {
	}

	/**
	 * Adds the registration (on init, or at once when init already ran). It only hooks.
	 */
	public function register(): void {
		Hooks::on_action( 'init', array( $this, 'register_source' ) );
	}

	/**
	 * Registers the source with core, when the module and the source are on and the API is there. Registering twice changes nothing.
	 */
	public function register_source(): void {
		if ( ! function_exists( 'register_block_bindings_source' ) || ! function_exists( 'get_block_bindings_source' ) ) {
			return;
		}

		$settings = $this->store->settings();

		if ( null === $settings || ! $settings->blocks_on() || null !== get_block_bindings_source( BindingRules::SOURCE ) ) {
			return;
		}

		register_block_bindings_source(
			BindingRules::SOURCE,
			array(
				'label'              => __( 'Magnero SEO', 'magnero-seo' ),
				'get_value_callback' => array( $this, 'value' ),
				'uses_context'       => self::CONTEXT,
			)
		);
	}

	/**
	 * The value of one binding, or null when the block keeps its own content (see the class comment).
	 *
	 * @param mixed $args      The arguments of the binding as the block holds them.
	 * @param mixed $block     The block instance.
	 * @param mixed $attribute The name of the bound attribute.
	 * @return string|null
	 */
	public function value( mixed $args, mixed $block, mixed $attribute ): ?string {
		if ( ! $block instanceof WP_Block || ! is_string( $attribute ) ) {
			return null;
		}

		$settings = $this->store->settings();

		// A source that is switched off shows nothing (it is not even registered then; this is for a switch that was turned off after the registration of this request).
		if ( null === $settings || ! $settings->blocks_on() ) {
			return '';
		}

		$field = BindingRules::field_of( $args );
		$name  = (string) $block->name;

		if ( null === $field || ! BindingRules::compatible( $field, $name, $attribute ) ) {
			return null;
		}

		$target = self::target( $block->context );

		if ( 'none' === $target['outcome'] ) {
			return null;
		}

		if ( 'empty' === $target['outcome'] || null === $target['subject'] ) {
			return '';
		}

		$answer = $this->projection->by_subject( $target['subject'], false, true );

		// A page that a visitor may not see, or that this product does not describe: nothing, never the saved content of the block.
		if ( null === $answer->projection ) {
			return '';
		}

		$value = Fields::value( $answer->projection, $field );

		return null === $value ? null : self::delivered( $value, $block, $attribute );
	}

	/**
	 * The object a block's context names: "ok" with its subject, "none" when the context names nothing or is ambiguous (the block keeps its content), "empty" when it names an object that cannot be
	 * the one meant (the post type is not the one of the post, a term that is not of the taxonomy).
	 *
	 * @param mixed $context The context of the block.
	 * @return array{subject: Subject|null, outcome: string}
	 */
	private static function target( mixed $context ): array {
		$context = is_array( $context ) ? $context : array();
		$post    = array_key_exists( 'postId', $context ) || array_key_exists( 'postType', $context );
		$term    = array_key_exists( 'termId', $context ) || array_key_exists( 'taxonomy', $context );

		// A context that names a post and a term at once, or neither, does not say which object is meant.
		if ( $post === $term ) {
			return array(
				'subject' => null,
				'outcome' => 'none',
			);
		}

		if ( $post ) {
			$id   = $context['postId'] ?? null;
			$type = $context['postType'] ?? null;

			if ( ! is_int( $id ) || $id < 1 || ! is_string( $type ) ) {
				return array(
					'subject' => null,
					'outcome' => 'none',
				);
			}

			// The post type of the context must be the stored one of that post: a context that disagrees is not a context that can be trusted.
			if ( get_post_type( $id ) !== $type ) {
				return array(
					'subject' => null,
					'outcome' => 'empty',
				);
			}

			return array(
				'subject' => Subject::singular( $id ),
				'outcome' => 'ok',
			);
		}

		$id       = $context['termId'] ?? null;
		$taxonomy = $context['taxonomy'] ?? null;

		if ( ! is_int( $id ) || $id < 1 || ! is_string( $taxonomy ) ) {
			return array(
				'subject' => null,
				'outcome' => 'none',
			);
		}

		return array(
			'subject' => Subject::term( $id, $taxonomy ),
			'outcome' => 'ok',
		);
	}

	/**
	 * The value in the form core wants it for the attribute: an address as the plain, valid address; a text of a rich text attribute as escaped text; a text of any other attribute as the plain text
	 * (core escapes it when it writes the attribute).
	 *
	 * @param string   $value     The value of the field.
	 * @param WP_Block $block     The block.
	 * @param string   $attribute The name of the bound attribute.
	 */
	private static function delivered( string $value, WP_Block $block, string $attribute ): ?string {
		if ( Fields::URL === BindingRules::attribute_kind( (string) $block->name, $attribute ) ) {
			return Url::sanitize( $value );
		}

		$type   = $block->block_type;
		$source = $type instanceof WP_Block_Type ? (string) ( $type->attributes[ $attribute ]['source'] ?? '' ) : '';

		return in_array( $source, array( 'html', 'rich-text' ), true ) ? esc_html( $value ) : $value;
	}
}
