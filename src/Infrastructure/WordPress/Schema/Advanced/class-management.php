<?php
/**
 * The one door to the advanced schema services.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Schema\Advanced;

use Closure;
use MagneroSEO\Domain\Schema\Advanced\Limits;
use MagneroSEO\Domain\Schema\Advanced\Tokens;
use MagneroSEO\Domain\Schema\Advanced\Types;

/**
 * Holds the services of the advanced schema, the entries of a post (PostManagement), the template library of the site (TemplateManagement) and, when the site has it,
 * the work that carries a change of the template library to the sitemap dates (PropagationManagement), and the read-only catalog of the types, so that the editor box,
 * the template screen and the MCP handler are built from one object and ask the same rules. It is only a holder: it reads nothing at construction, adds no hook and has
 * no rule of its own.
 *
 * Built once by the bootstrap for the whole request: Management::over() puts the services together over the parts the bootstrap already has (the storage
 * of the documents, the runtime and the rights of the role gate and the object rights).
 */
final class Management {

	/**
	 * Creates the holder.
	 *
	 * @param PostManagement             $posts       The entries of a post.
	 * @param TemplateManagement         $templates   The template library.
	 * @param PropagationManagement|null $propagation The work that carries a change of the output to the sitemap dates, null for a site without it.
	 */
	public function __construct(
		public readonly PostManagement $posts,
		public readonly TemplateManagement $templates,
		public readonly ?PropagationManagement $propagation = null,
	) {
	}

	/**
	 * Builds the services over the shared parts. The runtime is the very object the schema head output uses, so a preview and a page cannot disagree.
	 *
	 * @param PostDocuments   $documents  The storage of the schema documents of the posts.
	 * @param TemplateStore   $store      The storage of the template document.
	 * @param AdvancedGraph   $graph      The runtime.
	 * @param Rights          $rights     Who may do what.
	 * @param Propagator|null $propagator The door to the propagation of changes to the sitemap dates, null for none.
	 * @param Closure|null    $variables  Answers the names of the template variables of the registered ACF mappings, asked on every write of a template (see TemplateManagement), null for none.
	 *
	 * @phpstan-param (Closure(): list<string>)|null $variables
	 */
	public static function over( PostDocuments $documents, TemplateStore $store, AdvancedGraph $graph, Rights $rights, ?Propagator $propagator = null, ?Closure $variables = null ): self {
		return new self( new PostManagement( $documents, $graph, $rights ), new TemplateManagement( $store, $graph, $rights, $variables ), null === $propagator ? null : new PropagationManagement( $propagator, $rights ) );
	}

	/**
	 * The catalog of the types as plain data: for each type its label, the row of the acceptance table, whether its content has to be visible, the ways
	 * it may prove that, the automatic source that can write the same entity and every field with its kind, its rules and what is required; the
	 * placeholders of the templates and the limits. Static data of this build: no setting, no post and no secret is in it.
	 *
	 * @return array<string, mixed>
	 */
	public static function catalog(): array {
		$types = array();

		foreach ( Types::names() as $name ) {
			$types[] = Types::describe( $name );
		}

		return array(
			'types'      => $types,
			'tokens'     => Tokens::NAMES,
			'limits'     => array(
				'entries_per_post'        => Limits::ENTRIES_PER_POST,
				'post_document_bytes'     => Limits::POST_DOCUMENT_BYTES,
				'templates'               => Limits::TEMPLATES,
				'template_document_bytes' => Limits::TEMPLATE_DOCUMENT_BYTES,
				'entries_per_template'    => Limits::ENTRIES_PER_TEMPLATE,
				'conditions'              => Limits::CONDITIONS,
				'nodes_per_page'          => Limits::NODES_PER_PAGE,
			),
			'statement'  => 'The fields and minimums are the local rules of this product. They are not the required properties of any search engine, and an entry that meets them does not mean that any search engine shows anything for the page.',
			'visibility' => 'FAQ, HowTo and Recipe entries, and every offer (price, currency, availability), are written only when their content is shown on the page: by the shortcode of the entry in the content of the post, or (not for offers) by the same text found in the visible text of the post. Content that a page builder, a theme or a dynamic field prints from elsewhere is not seen.',
		);
	}
}
