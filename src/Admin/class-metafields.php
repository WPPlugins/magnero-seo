<?php
/**
 * Per object SEO form fields.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use MagneroSEO\Domain\CustomFields\Variables;
use MagneroSEO\Domain\MetaSchema;
use MagneroSEO\Domain\TemplateEngine;

/**
 * The per-object SEO form fields, shared by the post metabox and the term screens (edit and add). They are the same fields with the same names and ids as ever
 * (magneroseo[title], magneroseo-title, ...); what changed is how they are laid out: three tabs (general, advanced, social), the character count of the title and
 * the description, a preview of the search result made from the real page, the card of a shared page, and the media library for the two image fields. Every part
 * works without the script: the tabs are three groups one after the other, and the fields post exactly as before. The wrapper carries the classes that the
 * stylesheets of the plugin are scoped to, so nothing else of the editor is restyled.
 *
 * Order (the first approved design). General: the search result preview, then the SEO title and the meta description it is made from (each with its count), then the variables of the mapped fields. Advanced: the
 * canonical address and the two visibility choices, with the sentence that a page's own settings override the defaults of its type. Social: the Open Graph fields, the share card they feed, the Open Graph image, then the X
 * (Twitter) fields. The compact inline editing of the title, the description and the slug on the Google card belongs to the block editor sidebar (editor-sidebar.js); this form keeps its separate fields.
 */
final class MetaFields {

	/**
	 * Name of the posted array: magneroseo[title], magneroseo[noindex], ...
	 */
	public const INPUT = 'magneroseo';

	/**
	 * Prints every field with the current $document values.
	 *
	 * The context is what the preview needs, all of it facts about the real page: preview (the token values and the address of the post or term), title_fallbacks and
	 * description_fallbacks (the templates that apply when the field is empty: the type's, then the site's), separator, title_source (the id of the field of the
	 * editor that holds the title or the name, which the preview follows while it is typed), site (the name of the site) and the template engine's rules.
	 *
	 * @param array<string, string|bool> $document Stored document of the object.
	 * @param bool                       $term     True for the term screens, false for the post box.
	 * @param array<string, mixed>       $context  What the preview is made from; empty for a preview without a page.
	 */
	public static function render( array $document, bool $term, array $context = array() ): void {
		$groups = array(
			'general'  => __( 'General', 'magnero-seo' ),
			'advanced' => __( 'Advanced', 'magnero-seo' ),
			'social'   => __( 'Social', 'magnero-seo' ),
		);

		echo '<div class="magneroseo-admin magneroseo-embedded magneroseo-metafields"><div data-magneroseo-tabset data-magneroseo-label="' . esc_attr__( 'SEO fields', 'magnero-seo' ) . '">';

		foreach ( $groups as $group => $label ) {
			echo '<div class="magneroseo-metapanel" id="magneroseo-metapanel-' . esc_attr( $group ) . '" data-magneroseo-tabpanel data-label="' . esc_attr( $label ) . '">';

			// The order of the original design: the search result preview comes first, then the two fields it is made from, then what the fields may use (General); the Open Graph fields, then the share card they
			// feed, then the image, then the X fields (Social). The ids, names and values of the fields are the ones they always were; only their place changed.
			if ( 'general' === $group ) {
				self::print_preview( $document, $term, $context );
			}

			foreach ( self::definitions() as $field => $definition ) {
				if ( $group !== $definition['group'] ) {
					continue;
				}

				if ( 'social' === $group && in_array( $field, array( 'og_title', 'twitter_title' ), true ) ) {
					echo '<h4 class="magneroseo-metaheading">' . esc_html( 'og_title' === $field ? __( 'Facebook: Open Graph', 'magnero-seo' ) : __( 'X (Twitter) card', 'magnero-seo' ) ) . '</h4>';
				}

				self::print_field( $field, $definition, $document[ $field ] ?? null );

				if ( 'og_description' === $field ) {
					Ui::social_card(
						(string) ( $context['site'] ?? '' ),
						array(
							'data-magneroseo-og-title' => 'magneroseo-og_title',
							'data-magneroseo-og-description' => 'magneroseo-og_description',
							'data-magneroseo-og-image' => 'magneroseo-og_image',
						)
					);
				}
			}

			if ( 'general' === $group ) {
				self::print_variables( $context );
			} elseif ( 'advanced' === $group ) {
				echo '<p class="magneroseo-note">' . esc_html( $term ? __( 'Settings on this page override the defaults of its taxonomy.', 'magnero-seo' ) : __( 'Settings on this page override the defaults of its content type. The advanced robots directives (nosnippet, max-snippet and the others) and the structured data have their own forms.', 'magnero-seo' ) ) . '</p>';
			}

			echo '</div>';
		}

		echo '</div></div>';
	}

	/**
	 * The fields this form has, by name: the only fields of the document a post of this form may carry. The other eleven of the twenty-two (the eight advanced robots directives and the three schema
	 * choices) have forms and rights of their own, so the form that does not show them does not accept them either.
	 *
	 * @return list<string>
	 */
	public static function fields(): array {
		return array_keys( self::definitions() );
	}

	/**
	 * Prints the hidden field that carries the basis a form was printed from (the proof of the stored document its fields were read from, see Metabox). It is no field of the document: it is
	 * not among fields() and it is posted outside the magneroseo[...] array, so a submission never "has" it as a field.
	 *
	 * @param string $name  Name of the posted field.
	 * @param string $token The basis.
	 */
	public static function print_basis( string $name, string $token ): void {
		echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $token ) . '" />';
	}

	/**
	 * Turns a posted magneroseo[...] array into a patch: the three-state selects send "" (inherit), "1" (true)
	 * or "0" (false). Anything else is passed on untouched so validation rejects it, and so does a field that
	 * this form does not have (see fields()), which the caller refuses. Returns null when
	 * nothing usable was posted.
	 *
	 * @param mixed $posted Raw posted magneroseo value.
	 * @return array<array-key, mixed>|null
	 */
	public static function patch_from_post( mixed $posted ): ?array {
		if ( ! is_array( $posted ) ) {
			return null;
		}

		$patch = array();

		foreach ( $posted as $field => $value ) {
			if ( in_array( $field, MetaSchema::BOOL_FIELDS, true ) ) {
				$value = match ( $value ) {
					'' => null,
					'1' => true,
					'0' => false,
					default => $value,
				};
			}

			$patch[ $field ] = $value;
		}

		return $patch;
	}

	/**
	 * Prints one field: its label, its control, its note and, for the title and the description, the count of characters.
	 *
	 * @param string                $field      The field.
	 * @param array<string, string> $definition What the field is: its label, type, note and tab.
	 * @param mixed                 $value      The stored value.
	 */
	private static function print_field( string $field, array $definition, mixed $value ): void {
		$id   = 'magneroseo-' . $field;
		$name = self::INPUT . '[' . $field . ']';

		echo '<div class="magneroseo-field"><label for="' . esc_attr( $id ) . '">' . esc_html( $definition['label'] ) . '</label>';

		switch ( $definition['type'] ) {
			case 'textarea':
				echo '<textarea class="large-text" rows="3" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '">' . esc_textarea( (string) $value ) . '</textarea>';
				break;
			case 'url':
				echo '<input type="url" class="large-text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '" />';
				break;
			case 'image':
				Ui::media_picker( $id, $name, (string) $value, 'url' );
				break;
			case 'noindex':
				self::tri_state( $id, $name, $value, __( 'noindex: keep out of search results', 'magnero-seo' ), __( 'index: explicitly allow indexing', 'magnero-seo' ) );
				break;
			case 'nofollow':
				self::tri_state( $id, $name, $value, __( 'nofollow: do not follow links', 'magnero-seo' ), __( 'follow: explicitly allow following', 'magnero-seo' ) );
				break;
			default:
				echo '<input type="text" class="large-text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '" />';
		}

		if ( in_array( $field, array( 'title', 'description' ), true ) ) {
			Ui::counter( $id );
		}

		if ( '' !== $definition['help'] ) {
			echo '<p class="magneroseo-field-hint">' . esc_html( $definition['help'] ) . '</p>';
		}

		echo '</div>';
	}

	/**
	 * Prints the preview of the search result of the real page, made from the stored fields and the saved templates by the template engine of the plugin (so it is right
	 * without the script); the script makes it again while the fields are typed in.
	 *
	 * @param array<string, string|bool> $document The stored document of the object.
	 * @param bool                       $term     True for a term, false for a post.
	 * @param array<string, mixed>       $context  What the preview is made from.
	 */
	private static function print_preview( array $document, bool $term, array $context ): void {
		$blank = array(
			'title'      => '',
			'site_title' => '',
			'page'       => '',
			'excerpt'    => '',
			'term'       => '',
			'author'     => '',
		);

		$preview = is_array( $context['preview'] ?? null ) ? $context['preview'] : array();
		$values  = array_merge( $blank, is_array( $preview['values'] ?? null ) ? $preview['values'] : array() );
		$address = (string) ( $preview['url'] ?? '' );

		$separator = (string) ( $context['separator'] ?? '|' );
		$titles    = array_values( array_filter( (array) ( $context['title_fallbacks'] ?? array() ), 'is_string' ) );
		$texts     = array_values( array_filter( (array) ( $context['description_fallbacks'] ?? array() ), 'is_string' ) );
		$names     = self::variables_of( $context );
		$title     = self::first_text( array_merge( array( (string) ( $document['title'] ?? '' ) ), $titles ), $values, $separator, $names );
		$text      = self::first_text( array_merge( array( (string) ( $document['description'] ?? '' ) ), $texts ), $values, $separator, $names );

		if ( '' === $title ) {
			$title = '' !== (string) $values['title'] ? (string) $values['title'] : (string) $values['site_title'];
		}

		$data = (string) wp_json_encode(
			array(
				'values' => $values,
				'url'    => $address,
			)
		);

		$attributes = array(
			'data-magneroseo-preview'               => 'object',
			'data-magneroseo-preview-data'          => $data,
			'data-magneroseo-title-input'           => 'magneroseo-title',
			'data-magneroseo-description-input'     => 'magneroseo-description',
			'data-magneroseo-title-fallbacks'       => (string) wp_json_encode( $titles ),
			'data-magneroseo-description-fallbacks' => (string) wp_json_encode( $texts ),
			'data-magneroseo-separator'             => $separator,
			'data-magneroseo-title-source'          => (string) ( $context['title_source'] ?? '' ),
		);

		if ( $term ) {
			$attributes['data-magneroseo-title-term'] = '1';
		}

		$note = '' !== (string) ( $preview['sample'] ?? '' )
			? __( 'Made from this page and the saved templates. It follows what you type here; nothing is saved until you update.', 'magnero-seo' )
			: __( 'Made from this site and the saved templates. It follows what you type here; nothing is saved until you save.', 'magnero-seo' );

		Ui::snippet( $address, $title, $text, $note, $attributes );
	}

	/**
	 * The variable names of the ACF mappings that apply to the object of a form, from the context the box was given: only names with the exact shape of a variable name, once each.
	 *
	 * @param array<string, mixed> $context What the preview is made from.
	 * @return list<string>
	 */
	private static function variables_of( array $context ): array {
		return Variables::only_names( is_array( $context['variables'] ?? null ) ? $context['variables'] : array() );
	}

	/**
	 * Names the variables the templates of this object may use, in one sentence under the preview: the variables of the ACF mappings that apply to its content type. Nothing is printed
	 * for an object that has none (and so for every term, and for every site that has no mapping).
	 *
	 * @param array<string, mixed> $context What the preview is made from.
	 */
	private static function print_variables( array $context ): void {
		$names = self::variables_of( $context );

		if ( array() === $names ) {
			return;
		}

		echo '<p class="magneroseo-field-hint">' . esc_html__( 'Variables of the mapped ACF fields that you can use in the title and the description:', 'magnero-seo' ) . ' ';

		foreach ( $names as $name ) {
			echo '<code>{' . esc_html( $name ) . '}</code> ';
		}

		echo '</p>';
	}

	/**
	 * The text the first template that makes any text gives, as the resolver of the plugin decides it.
	 *
	 * @param string[]              $templates  Templates in order of precedence.
	 * @param array<string, string> $values     Token values.
	 * @param string                $separator  Title separator.
	 * @param string[]              $additional The variable names of the ACF mappings that apply to the object (see TemplateEngine::render()); none by default.
	 */
	private static function first_text( array $templates, array $values, string $separator, array $additional = array() ): string {
		foreach ( $templates as $template ) {
			if ( '' === $template ) {
				continue;
			}

			$rendered = TemplateEngine::render( $template, $values, $separator, $additional );

			if ( '' !== $rendered ) {
				return $rendered;
			}
		}

		return '';
	}

	/**
	 * The form fields: label, input type, help text and tab per field.
	 *
	 * @return array<string, array{label: string, type: string, help: string, group: string}>
	 */
	private static function definitions(): array {
		return array(
			'title'               => array(
				'label' => __( 'SEO title', 'magnero-seo' ),
				'type'  => 'text',
				'help'  => __( 'Replaces the title template. Tokens: {title} {site_title} {separator} {page} {excerpt} {term} {author}.', 'magnero-seo' ),
				'group' => 'general',
			),
			'description'         => array(
				'label' => __( 'Meta description', 'magnero-seo' ),
				'type'  => 'textarea',
				'help'  => __( 'Leave empty to use the description template.', 'magnero-seo' ),
				'group' => 'general',
			),
			'canonical'           => array(
				'label' => __( 'Canonical URL', 'magnero-seo' ),
				'type'  => 'url',
				'help'  => __( 'Absolute http(s) URL. Only printed on the first page of indexable content.', 'magnero-seo' ),
				'group' => 'advanced',
			),
			'noindex'             => array(
				'label' => __( 'Search visibility', 'magnero-seo' ),
				'type'  => 'noindex',
				'help'  => __( 'Site privacy and non-public content always stay noindex.', 'magnero-seo' ),
				'group' => 'advanced',
			),
			'nofollow'            => array(
				'label' => __( 'Link following', 'magnero-seo' ),
				'type'  => 'nofollow',
				'help'  => '',
				'group' => 'advanced',
			),
			'og_title'            => array(
				'label' => __( 'Open Graph title', 'magnero-seo' ),
				'type'  => 'text',
				'help'  => '',
				'group' => 'social',
			),
			'og_description'      => array(
				'label' => __( 'Open Graph description', 'magnero-seo' ),
				'type'  => 'textarea',
				'help'  => '',
				'group' => 'social',
			),
			'og_image'            => array(
				'label' => __( 'Open Graph image URL', 'magnero-seo' ),
				'type'  => 'image',
				'help'  => __( 'Use the address of an image from the media library (JPEG, PNG, WebP or GIF, at least 200 x 200 pixels). If it cannot be used, the next available image is shown instead.', 'magnero-seo' ),
				'group' => 'social',
			),
			'twitter_title'       => array(
				'label' => __( 'Twitter title', 'magnero-seo' ),
				'type'  => 'text',
				'help'  => '',
				'group' => 'social',
			),
			'twitter_description' => array(
				'label' => __( 'Twitter description', 'magnero-seo' ),
				'type'  => 'textarea',
				'help'  => '',
				'group' => 'social',
			),
			'twitter_image'       => array(
				'label' => __( 'Twitter image URL', 'magnero-seo' ),
				'type'  => 'image',
				'help'  => __( 'Use the address of an image from the media library (JPEG, PNG, WebP or GIF, at least 200 x 200 pixels). If it cannot be used, the next available image is shown instead.', 'magnero-seo' ),
				'group' => 'social',
			),
		);
	}

	/**
	 * Prints a select with inherit, yes and no options for a boolean field.
	 *
	 * @param string $id        Element ID.
	 * @param string $name      Input name.
	 * @param mixed  $value     Stored value: true, false or null when unset.
	 * @param string $yes_label Label of the true option.
	 * @param string $no_label  Label of the false option.
	 */
	private static function tri_state( string $id, string $name, mixed $value, string $yes_label, string $no_label ): void {
		$options = array(
			array( '', __( 'Default', 'magnero-seo' ), null === $value ),
			array( '1', $yes_label, true === $value ),
			array( '0', $no_label, false === $value ),
		);

		echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '">';

		foreach ( $options as [$option_value, $label, $selected] ) {
			echo '<option value="' . esc_attr( $option_value ) . '"' . ( $selected ? ' selected="selected"' : '' ) . '>' . esc_html( $label ) . '</option>';
		}

		echo '</select>';
	}
}
