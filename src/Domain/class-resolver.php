<?php
/**
 * Pure SEO resolver.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain;

/**
 * Pure SEO resolution: context + settings + stored object meta in, one Resolution out.
 *
 * The social images are chosen by SocialImage through an ImageCatalog (a port to the media library). Without a
 * catalog (the social module is off) no image is looked at, chosen or reported.
 *
 * Precedence, strongest first:
 *  1. site/environment privacy and content visibility (draft, private, password...): force noindex,
 *     nofollow and ignore every piece of custom data of that content;
 *  2. the editor's explicit value on the object;
 *  3. the post type / taxonomy / archive setting;
 *  4. the global default.
 * A lower layer can never loosen a higher one; an explicit `noindex = false` only overrides layer 3 and 4.
 *
 * An author archive of an author who is not eligible (Context::$author_eligible, false while unknown) is noindex too,
 * whatever the setting or the object's own value says: it belongs to layer 1. That barrier is about indexing only and
 * never changes nofollow.
 *
 * The decision itself (noindex, nofollow, the address the page declares and the custom canonical rule) is made by
 * Indexing::decide(), the one policy every output that has to agree with the head asks; this class keeps the text
 * (title, description) and the social tags.
 */
final class Resolver {

	/**
	 * Resolves the SEO values of one request.
	 *
	 * @param Context                 $context  Everything known about the request.
	 * @param Settings                $settings Site wide settings.
	 * @param array<array-key, mixed> $meta     Stored per-object meta (ignored for restricted content).
	 * @param ImageCatalog|null       $images   Media library facts for the social images; null for no social images at all.
	 */
	public function resolve( Context $context, Settings $settings, array $meta = array(), ?ImageCatalog $images = null ): Resolution {
		$decision    = Indexing::decide( $context, $settings, $meta );
		$restricted  = $context->is_restricted();
		$meta        = $decision->meta;
		$separator   = $settings->separator();
		$diagnostics = array();

		$page      = max( 1, $context->page );
		$page_text = $page > 1 ? $context->page_text : '';

		$values = array(
			'title'      => $context->title,
			'site_title' => $context->site_title,
			'page'       => $page_text,
			'excerpt'    => $restricted ? '' : $context->excerpt,
			'term'       => $context->term,
			'author'     => $restricted ? '' : $context->author,
		);

		// The registered variables of the mappings are known to every template (an unknown one is noted), but only a public singular page of a mapped type, with the
		// mapping switched on, has values: the entry of the context is used for a variable that the settings register for this very type, and for no other name.
		$variables = $settings->acf_tokens();

		if ( $settings->acf_enabled() && Context::SINGULAR === $context->type && ! $restricted ) {
			foreach ( $settings->acf_tokens( $context->subtype ) as $name ) {
				if ( isset( $context->custom[ $name ] ) && is_string( $context->custom[ $name ] ) ) {
					$values[ $name ] = $context->custom[ $name ];
				}
			}
		}

		$title = $this->title( $context, $settings, $meta, $values, $page_text, $diagnostics, $variables );

		$description = '';

		if ( ! $restricted ) {
			$description = $this->first_rendered( $this->description_sources( $context, $settings, $meta ), $values, $separator, $diagnostics, $variables );
		}

		// The address, the custom canonical rule and the robots decision are the shared indexing policy's; its notes join
		// the diagnostics here, after the ones of the templates and before the ones of the social images, as they always did.
		$diagnostics = array_merge( $diagnostics, $decision->diagnostics );

		$url      = $decision->url;
		$noindex  = $decision->noindex;
		$nofollow = $decision->nofollow;

		$custom = static fn ( string $field ): string => isset( $meta[ $field ] )
			? TemplateEngine::render( (string) $meta[ $field ], $values, $separator, $variables )
			: '';

		$social = null === $images ? null : SocialImage::choose( $images, $context, $meta, $settings );

		if ( null !== $social ) {
			$diagnostics = array_merge( $diagnostics, $social->diagnostics() );
		}

		$og_image      = $social?->open_graph();
		$twitter_image = $social?->twitter();

		$og_title       = $this->first( $custom( 'og_title' ), $title );
		$og_description = $this->first( $custom( 'og_description' ), $description );

		$keep = static fn ( string $value ): bool => '' !== $value;

		$og = array_filter(
			array(
				'title'        => $og_title,
				'description'  => $og_description,
				'url'          => $url ?? '',
				'type'         => $context->article ? 'article' : 'website',
				'site_name'    => $context->site_title,
				'locale'       => $context->locale,
				'image'        => $og_image->url ?? '',
				'image:type'   => $og_image->mime ?? '',
				'image:width'  => null === $og_image ? '' : (string) $og_image->width,
				'image:height' => null === $og_image ? '' : (string) $og_image->height,
			),
			$keep
		);

		$twitter = array_filter(
			array(
				'card'        => $social?->card() ?? 'summary',
				'title'       => $this->first( $custom( 'twitter_title' ), $og_title ),
				'description' => $this->first( $custom( 'twitter_description' ), $og_description ),
				'image'       => $twitter_image->url ?? '',
			),
			$keep
		);

		return new Resolution(
			title: $title,
			description: $description,
			url: $url,
			noindex: $noindex,
			nofollow: $nofollow,
			og: $og,
			twitter: $twitter,
			diagnostics: array_values( array_unique( $diagnostics ) ),
			meta: $meta,
		);
	}

	/**
	 * Resolves the document title.
	 *
	 * @param Context                    $context      Everything known about the request.
	 * @param Settings                   $settings     Site wide settings.
	 * @param array<string, string|bool> $meta         Stored per object meta.
	 * @param array<string, string>      $values       Token values keyed by token name.
	 * @param string                     $page_text    Page label, empty on page one.
	 * @param string[]                   &$diagnostics Notes about ignored input; appended to.
	 * @param string[]                   $variables    Variable names of the registered ACF mappings that the templates know.
	 */
	private function title( Context $context, Settings $settings, array $meta, array $values, string $page_text, array &$diagnostics, array $variables = array() ): string {
		$sources = match ( $context->type ) {
			Context::HOME => array( $settings->home_title_template(), $settings->title_template() ),
			Context::SINGULAR => array( (string) ( $meta['title'] ?? '' ), $settings->post_type_template( $context->subtype, 'title' ), $settings->title_template() ),
			Context::TERM => array( (string) ( $meta['title'] ?? '' ), $settings->taxonomy_template( $context->subtype, 'title' ), $settings->title_template() ),
			default => array( $settings->title_template() ),
		};

		foreach ( $sources as $template ) {
			if ( '' === $template ) {
				continue;
			}

			$this->note_unknown_tokens( $template, $diagnostics, $variables );
			$rendered = TemplateEngine::render( $template, $values, $settings->separator(), $variables );

			if ( '' !== $rendered ) {
				return $this->with_page( $rendered, $template, $page_text );
			}
		}

		$fallback = '' !== $context->title ? $context->title : $context->site_title;

		return $this->with_page( $fallback, '', $page_text );
	}

	/**
	 * Lists the description templates in order of precedence.
	 *
	 * @param Context                    $context  Everything known about the request.
	 * @param Settings                   $settings Site wide settings.
	 * @param array<string, string|bool> $meta     Stored per object meta.
	 * @return string[]
	 */
	private function description_sources( Context $context, Settings $settings, array $meta ): array {
		return match ( $context->type ) {
			Context::HOME => array( $settings->home_description_template(), $settings->description_template() ),
			Context::SINGULAR => array( (string) ( $meta['description'] ?? '' ), $settings->post_type_template( $context->subtype, 'description' ), $settings->description_template() ),
			Context::TERM => array( (string) ( $meta['description'] ?? '' ), $settings->taxonomy_template( $context->subtype, 'description' ), $settings->description_template() ),
			default => array( $settings->description_template() ),
		};
	}

	/**
	 * Renders the first template that yields text.
	 *
	 * @param string[]              $sources      Templates in order of precedence.
	 * @param array<string, string> $values       Token values keyed by token name.
	 * @param string                $separator    Title separator.
	 * @param string[]              &$diagnostics Notes about ignored input; appended to.
	 * @param string[]              $variables    Variable names of the registered ACF mappings that the templates know.
	 */
	private function first_rendered( array $sources, array $values, string $separator, array &$diagnostics, array $variables = array() ): string {
		foreach ( $sources as $template ) {
			if ( '' === $template ) {
				continue;
			}

			$this->note_unknown_tokens( $template, $diagnostics, $variables );
			$rendered = TemplateEngine::render( $template, $values, $separator, $variables );

			if ( '' !== $rendered ) {
				return $rendered;
			}
		}

		return '';
	}

	/**
	 * Paged titles always carry the page number, even when the template has no {page} token.
	 *
	 * @param string $title     Rendered title.
	 * @param string $template  Template the title came from.
	 * @param string $page_text Page label, empty on page one.
	 */
	private function with_page( string $title, string $template, string $page_text ): string {
		if ( '' === $page_text || TemplateEngine::uses_token( $template, 'page' ) ) {
			return $title;
		}

		return trim( $title . ' ' . $page_text );
	}

	/**
	 * Records the unknown tokens of a template as diagnostics.
	 *
	 * @param string   $template     Template text.
	 * @param string[] &$diagnostics Notes about ignored input; appended to.
	 * @param string[] $variables    Variable names of the registered ACF mappings that the templates know.
	 */
	private function note_unknown_tokens( string $template, array &$diagnostics, array $variables = array() ): void {
		foreach ( TemplateEngine::unknown_tokens( $template, $variables ) as $name ) {
			$diagnostics[] = 'unknown_token:' . $name;
		}
	}

	/**
	 * The first non-empty candidate, or an empty string.
	 *
	 * @param string ...$candidates Candidate strings in order.
	 */
	private function first( string ...$candidates ): string {
		foreach ( $candidates as $candidate ) {
			if ( '' !== $candidate ) {
				return $candidate;
			}
		}

		return '';
	}
}
