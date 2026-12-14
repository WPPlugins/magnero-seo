<?php
/**
 * The one service that reads, previews and changes the schema templates of the site.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Schema\Advanced;

use Closure;
use MagneroSEO\Domain\CustomFields\Variables;
use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\Schema\Advanced\Condition;
use MagneroSEO\Domain\Schema\Advanced\Diagnostic;
use MagneroSEO\Domain\Schema\Advanced\Entry;
use MagneroSEO\Domain\Schema\Advanced\FieldSet;
use MagneroSEO\Domain\Schema\Advanced\Limits;
use MagneroSEO\Domain\Schema\Advanced\Template;
use MagneroSEO\Domain\Schema\Advanced\TemplateDocument;
use MagneroSEO\Domain\Schema\Advanced\Tokens;
use MagneroSEO\Domain\Schema\Advanced\Values;
use Throwable;

/**
 * Create, read, update, delete and preview the named schema templates of the site, with no transport: the screen of the schema settings and the MCP
 * tools use the same methods and the same rules. Every call asks Rights::settings() first (the SETTINGS permission, which only an administrator holds
 * today), so a caller that is not allowed gets FORBIDDEN and nothing is read or changed; previewing against a post also needs the right to edit that
 * post. The nonce of a form and the switches of a tool are the transport's own checks at its own boundary and never replace this one.
 *
 * A template is a name, a switch, a priority (0 to 1000), up to 8 conditions (all must hold; a template without a condition applies to nothing) or one
 * rule (groups "all of" and "any of" of such conditions, at most 3 levels, 8 items in a group and 16 conditions in all) and up to 8 typed entries whose
 * text and address fields may use the placeholders of Tokens. The collection is one document of at most 100 templates and 256 KiB; nothing is cut and
 * nothing of any post is stored in it. A template has the flat list or a rule, never both: a change that would replace a rule with a list is refused
 * unless it clears the rule too ("rule": null), so that a form that only knows the list cannot delete a rule by accident. The document is stored as version 2
 * only while a rule is in it (see Limits::TEMPLATE_GROUP_VERSION).
 *
 * Order of the templates that apply to a post: the specificity of the conditions (a post 100, a term 10, a post type 1, summed), then the priority, then
 * the identifier. Per type, the first template in that order that has an entry of the type wins; an enabled entry of the post itself of the same type
 * overrides every template, and a post can set the templates to "off". The diagnostics of a preview name each skipped entry (see Composer).
 *
 * Reads and previews never write. A change is made from a fresh read of the option and carries the revision the caller read: a stored collection at
 * another revision is refused as STALE (with the stored revision) and a newer one is never overwritten; a collection of a newer version or damaged is
 * BLOCKED and never replaced; every field is read strictly and the whole change is refused on any issue; the write is a compare-and-swap on the exact
 * stored text, read back before it is called OK. This service announces nothing itself and invents no modification date: a change that was really
 * stored is announced by the storage (TemplateStore::save() hands the library before and after to its listener), which is what lets the sitemap dates
 * of the posts it changes follow (see Propagation). A preview, an unchanged, failed or stale write never reaches that listener.
 *
 * The placeholders of an entry are the seven of Tokens and, besides them, the variables of the ACF mappings that the site has registered at the moment of the write
 * (the closure the service is given, asked on every change; none without it): a variable that is not registered is refused like any unknown placeholder, and a
 * stored template is read the other way (see TemplateDocument::from_array()), so that taking a mapping away never erases the text of a template.
 */
final class TemplateManagement {

	/**
	 * The keys of the settings of a template, which a create or an update may carry.
	 */
	private const SETTINGS = array( 'name', 'enabled', 'priority', 'conditions', 'rule' );

	/**
	 * Creates the service.
	 *
	 * @param TemplateStore $store     The storage of the template document.
	 * @param AdvancedGraph $graph     The runtime, for the preview of what the templates would write.
	 * @param Rights        $rights    Who may manage the templates and edit a post.
	 * @param Closure|null  $variables Answers the names of the template variables of the registered ACF mappings, asked on every write; null for none.
	 *
	 * @phpstan-param (Closure(): list<string>)|null $variables
	 */
	public function __construct(
		private readonly TemplateStore $store,
		private readonly AdvancedGraph $graph,
		private readonly Rights $rights,
		private readonly ?Closure $variables = null,
	) {
	}

	/**
	 * The variable names of the registered ACF mappings that a template written now may use: asked fresh, only names with the exact shape of a variable name count, and an
	 * answer that is not a list (or a closure that fails) is none, so a write never accepts a name nobody registered.
	 *
	 * @return list<string>
	 */
	public function registered(): array {
		if ( null === $this->variables ) {
			return array();
		}

		try {
			$names = ( $this->variables )();
		} catch ( Throwable ) {
			return array();
		}

		return is_array( $names ) ? Variables::only_names( $names ) : array();
	}

	/**
	 * Every template with the state, the revision a change has to carry and the limits. Null for a caller that is not allowed.
	 *
	 * @return array{state: string, revision: string, writable: bool, templates: array<int, array<string, mixed>>, tokens: list<string>, custom_tokens: list<string>, limits: array<string, int>}|null
	 */
	public function snapshot(): ?array {
		if ( ! $this->rights->settings() ) {
			return null;
		}

		$basis    = $this->store->fresh();
		$document = $basis['document'];

		return array(
			'state'         => $basis['state'],
			'revision'      => $document->revision(),
			'writable'      => TemplateDocument::BLOCKED !== $basis['state'] && TemplateDocument::CORRUPT !== $basis['state'],
			'templates'     => array_map( static fn ( Template $template ): array => self::summary( $template ), $document->all() ),
			'tokens'        => Tokens::NAMES,
			'custom_tokens' => $this->registered(),
			'limits'        => array(
				'templates'            => Limits::TEMPLATES,
				'bytes'                => Limits::TEMPLATE_DOCUMENT_BYTES,
				'entries_per_template' => Limits::ENTRIES_PER_TEMPLATE,
				'conditions'           => Limits::CONDITIONS,
				'term_conditions'      => Limits::TERM_CONDITIONS,
				'priority_max'         => Limits::PRIORITY_MAX,
			),
		);
	}

	/**
	 * One template with its conditions and entries, or null for a caller that is not allowed or an identifier that no template has.
	 *
	 * @param string $id The identifier of the template.
	 * @return array<string, mixed>|null
	 */
	public function get( string $id ): ?array {
		if ( ! $this->rights->settings() ) {
			return null;
		}

		$template = $this->store->fresh()['document']->get( $id );

		return null === $template ? null : $template->to_array() + array( 'specificity' => $template->specificity() );
	}

	/**
	 * What the templates would write for a post, and whether one template applies to it: the nodes that would print and the diagnostics of everything
	 * left out, with the templates that apply in the order they are used. Reads only.
	 *
	 * @param string $template_id The identifier of the template asked about.
	 * @param int    $post_id     The post ID.
	 */
	public function preview( string $template_id, int $post_id ): Result {
		if ( ! $this->rights->settings() || ! $this->rights->post( $post_id ) ) {
			return new Result( Result::FORBIDDEN );
		}

		$library = $this->store->fresh()['document'];

		if ( null === $library->get( $template_id ) ) {
			return new Result( Result::NOT_FOUND );
		}

		return $this->previewed( $library, $post_id, $template_id );
	}

	/**
	 * Adds a template with a name and its settings. Its entries are added one at a time with save_entry().
	 *
	 * @param array<array-key, mixed> $input    The settings: "name" (required), "enabled", "priority", "conditions" and "rule".
	 * @param string                  $revision The revision of the collection the change is based on.
	 * @param bool                    $dry      Whether to only check the change and preview it.
	 * @param int                     $post_id  The post a dry run is previewed against, 0 for none.
	 */
	public function create( array $input, string $revision, bool $dry = false, int $post_id = 0 ): Result {
		return $this->change(
			$revision,
			$dry,
			$post_id,
			function ( TemplateDocument $document ) use ( $input ): array {
				$issues = $this->unknown_keys( $input );
				$raw    = array(
					'id'         => $document->next_id(),
					'name'       => $input['name'] ?? null,
					'enabled'    => $input['enabled'] ?? true,
					'priority'   => $input['priority'] ?? Limits::PRIORITY_DEFAULT,
					'conditions' => $input['conditions'] ?? array(),
					'rule'       => $input['rule'] ?? null,
					'entries'    => array(),
				);

				return $this->settled( $document, $raw, $issues );
			}
		);
	}

	/**
	 * Changes the settings of a template (the keys that are given), keeping its entries.
	 *
	 * @param string                  $id       The identifier of the template.
	 * @param array<array-key, mixed> $input    The settings to change: "name", "enabled", "priority", "conditions" and "rule".
	 * @param string                  $revision The revision of the collection the change is based on.
	 * @param bool                    $dry      Whether to only check the change and preview it.
	 * @param int                     $post_id  The post a dry run is previewed against, 0 for none.
	 */
	public function update( string $id, array $input, string $revision, bool $dry = false, int $post_id = 0 ): Result {
		return $this->change(
			$revision,
			$dry,
			$post_id,
			function ( TemplateDocument $document ) use ( $id, $input ): array {
				$current = $document->get( $id );

				if ( null === $current ) {
					return self::absent();
				}

				$issues = $this->unknown_keys( $input );
				$raw    = array_replace( $current->to_array(), array_intersect_key( $input, array_flip( self::SETTINGS ) ) );

				// A template says which posts it applies to either with the flat list of conditions or with a rule (groups), never with both. Changing from one to the other is said in the
				// input; a list of conditions sent to a template that has a rule would silently delete the rule, so it is refused unless the rule is cleared in the same change ("rule": null).
				if ( $current->has_rule() && array_key_exists( 'conditions', $input ) && ! array_key_exists( 'rule', $input ) ) {
					$issues[] = Values::issue( 'conditions', FieldSet::CONFLICTING );
				}

				if ( array_key_exists( 'rule', $input ) && null !== $input['rule'] && ! array_key_exists( 'conditions', $input ) ) {
					$raw['conditions'] = array();
				}

				// Clearing the rule leaves the flat list as it is: the list of a template that never had a rule, or the empty one of a template whose rule was just cleared (a draft that applies to nothing).
				if ( array_key_exists( 'rule', $input ) && null === $input['rule'] ) {
					unset( $raw['rule'] );
				}

				return $this->settled( $document, $raw, $issues );
			}
		);
	}

	/**
	 * Removes a template with its entries.
	 *
	 * @param string $id       The identifier of the template.
	 * @param string $revision The revision of the collection the change is based on.
	 */
	public function delete( string $id, string $revision ): Result {
		return $this->change(
			$revision,
			false,
			0,
			static function ( TemplateDocument $document ) use ( $id ): array {
				if ( null === $document->get( $id ) ) {
					return self::absent();
				}

				return array(
					'document' => $document->without( $id ),
					'issues'   => array(),
					'status'   => '',
				);
			}
		);
	}

	/**
	 * Adds an entry to a template, or replaces the entry with the same identifier. An entry without an "id" is a new one and gets the next free one. The
	 * entry is read strictly with the placeholders of Tokens allowed.
	 *
	 * @param string                  $template_id The identifier of the template.
	 * @param array<array-key, mixed> $entry       The entry: "id", "type", "enabled", "visibility" and "fields".
	 * @param string                  $revision    The revision of the collection the change is based on.
	 * @param bool                    $dry         Whether to only check the change and preview it.
	 * @param int                     $post_id     The post a dry run is previewed against, 0 for none.
	 */
	public function save_entry( string $template_id, array $entry, string $revision, bool $dry = false, int $post_id = 0 ): Result {
		$variables = $this->registered();

		return $this->change(
			$revision,
			$dry,
			$post_id,
			static function ( TemplateDocument $document ) use ( $template_id, $entry, $variables ): array {
				$template = $document->get( $template_id );

				if ( null === $template ) {
					return self::absent();
				}

				if ( ! array_key_exists( 'id', $entry ) ) {
					$entry['id'] = $template->next_entry_id();
				}

				$read = Entry::read( $entry, true, 'entry', true, $variables );

				if ( null === $read['entry'] || array() !== $read['issues'] ) {
					return array(
						'document' => null,
						'issues'   => $read['issues'],
						'status'   => '',
					);
				}

				$changed = $template->with_entry( $read['entry'] );
				$next    = null === $changed ? null : $document->with( $changed );

				return array(
					'document' => $next,
					'issues'   => array(),
					'status'   => null === $next ? Result::OVER_CAPACITY : '',
				);
			}
		);
	}

	/**
	 * Removes one entry of a template.
	 *
	 * @param string $template_id The identifier of the template.
	 * @param string $entry_id    The identifier of the entry.
	 * @param string $revision    The revision of the collection the change is based on.
	 */
	public function delete_entry( string $template_id, string $entry_id, string $revision ): Result {
		return $this->change(
			$revision,
			false,
			0,
			static function ( TemplateDocument $document ) use ( $template_id, $entry_id ): array {
				$template = $document->get( $template_id );

				if ( null === $template || null === $template->entry( $entry_id ) ) {
					return self::absent();
				}

				$next = $document->with( $template->without_entry( $entry_id ) );

				return array(
					'document' => $next,
					'issues'   => array(),
					'status'   => null === $next ? Result::OVER_CAPACITY : '',
				);
			}
		);
	}

	/**
	 * Makes one change to the collection: authorization, a fresh read, the revision check, the change, then the compare-and-swap write.
	 *
	 * @param string   $revision The revision the caller based the change on.
	 * @param bool     $dry      Whether to only check and preview.
	 * @param int      $post_id  The post a dry run is previewed against, 0 for none.
	 * @param callable $make     Receives the TemplateDocument and gives array{document: TemplateDocument|null, issues: list<Issue>, status: string}: the new collection, the issues that refuse it and a Result code that overrides ("" for none).
	 */
	private function change( string $revision, bool $dry, int $post_id, callable $make ): Result {
		if ( ! $this->rights->settings() ) {
			return new Result( Result::FORBIDDEN );
		}

		$basis = $this->store->fresh();

		if ( TemplateDocument::BLOCKED === $basis['state'] || TemplateDocument::CORRUPT === $basis['state'] ) {
			return new Result( Result::BLOCKED );
		}

		$before = $basis['document'];

		if ( ! hash_equals( $before->revision(), $revision ) ) {
			return new Result( Result::STALE, array(), $before->revision() );
		}

		$made = $make( $before );

		if ( Result::NOT_FOUND === $made['status'] ) {
			return new Result( Result::NOT_FOUND );
		}

		if ( array() !== $made['issues'] ) {
			return new Result( Result::INVALID, $made['issues'] );
		}

		if ( null === $made['document'] ) {
			return new Result( Result::OVER_CAPACITY );
		}

		$after = $made['document'];

		if ( $dry ) {
			return $this->dry( $after, $post_id );
		}

		if ( $after->to_array() === $before->to_array() ) {
			return new Result( Result::UNCHANGED, array(), $before->revision() );
		}

		$status = $this->store->save( $after, $basis['raw'] );

		if ( TemplateStore::STALE === $status ) {
			return new Result( Result::STALE, array(), $this->store->fresh()['document']->revision() );
		}

		if ( TemplateStore::OVER_CAPACITY === $status ) {
			return new Result( Result::OVER_CAPACITY );
		}

		return TemplateStore::SAVED === $status ? new Result( Result::OK, array(), $after->revision() ) : new Result( Result::FAILED );
	}

	/**
	 * The answer of a dry run: the collection as it would be (the revision it would have and the templates), and, when a post is named, what it would
	 * write for that post.
	 *
	 * @param TemplateDocument $after   The collection as it would be.
	 * @param int              $post_id The post to preview against, 0 for none.
	 */
	private function dry( TemplateDocument $after, int $post_id ): Result {
		$data = array(
			'dry_run'   => true,
			'templates' => array_map( static fn ( Template $template ): array => self::summary( $template ), $after->all() ),
		);

		if ( $post_id > 0 ) {
			if ( ! $this->rights->post( $post_id ) ) {
				return new Result( Result::FORBIDDEN );
			}

			$preview = $this->graph->preview( $post_id, null, $after );

			if ( null === $preview ) {
				return new Result( Result::NOT_FOUND );
			}

			$data['preview'] = self::view( $preview );
		}

		return new Result( Result::OK, array(), $after->revision(), $data );
	}

	/**
	 * The preview of a stored collection for a post.
	 *
	 * @param TemplateDocument $library     The collection.
	 * @param int              $post_id     The post ID.
	 * @param string           $template_id The template asked about.
	 */
	private function previewed( TemplateDocument $library, int $post_id, string $template_id ): Result {
		$preview = $this->graph->preview( $post_id, null, $library );

		if ( null === $preview ) {
			return new Result( Result::NOT_FOUND );
		}

		$data            = self::view( $preview );
		$data['applies'] = in_array( $template_id, $preview['templates'], true );

		return new Result( Result::OK, array(), $library->revision(), $data );
	}

	/**
	 * Reads the settings of a template, with its entries kept, and makes the new collection.
	 *
	 * @param TemplateDocument     $document The collection.
	 * @param array<string, mixed> $raw      The whole template as it would be.
	 * @param array<int, Issue>    $issues   The issues found so far.
	 * @return array{document: TemplateDocument|null, issues: list<Issue>, status: string}
	 */
	private function settled( TemplateDocument $document, array $raw, array $issues ): array {
		// The entries here are never typed by the caller: a create has none and an update keeps the stored ones, so they are read the way storage is (a variable that
		// is not registered any more stays as it was written and has no value on a page). A new or changed entry goes through save_entry(), which judges its
		// variables against the registry of the moment.
		$read = Template::read( $raw, '', true, true, null );

		foreach ( $read['issues'] as $issue ) {
			$issues[] = $issue;
		}

		if ( array() !== $issues || null === $read['template'] ) {
			return array(
				'document' => null,
				'issues'   => array_values( $issues ),
				'status'   => '',
			);
		}

		// A template without a condition applies to nothing; that is allowed (a draft) and said on the screen, not refused.
		$next = $document->with( $read['template'] );

		return array(
			'document' => $next,
			'issues'   => array(),
			'status'   => null === $next ? Result::OVER_CAPACITY : '',
		);
	}

	/**
	 * The issues of the keys of a change that are not the settings of a template.
	 *
	 * @param array<array-key, mixed> $input The input.
	 * @return array<int, Issue>
	 */
	private function unknown_keys( array $input ): array {
		$issues = array();

		foreach ( array_keys( $input ) as $key ) {
			if ( ! is_string( $key ) || ! in_array( $key, self::SETTINGS, true ) ) {
				$issues[] = Values::issue( '?', FieldSet::UNKNOWN_FIELD );
			}
		}

		return $issues;
	}

	/**
	 * The answer for an identifier that nothing has.
	 *
	 * @return array{document: null, issues: array<int, Issue>, status: string}
	 */
	private static function absent(): array {
		return array(
			'document' => null,
			'issues'   => array(),
			'status'   => Result::NOT_FOUND,
		);
	}

	/**
	 * A template as plain data for a list: its settings, its specificity and the types of its entries.
	 *
	 * @param Template $template The template.
	 * @return array<string, mixed>
	 */
	private static function summary( Template $template ): array {
		return array(
			'id'          => $template->id,
			'name'        => $template->name,
			'enabled'     => $template->enabled,
			'priority'    => $template->priority,
			'specificity' => $template->specificity(),
			'conditions'  => array_map( static fn ( Condition $condition ): array => $condition->to_array(), $template->conditions ),
			'rule'        => null === $template->rule ? null : $template->rule->to_array(),
			'entries'     => array_map(
				static fn ( Entry $entry ): array => array(
					'id'      => $entry->id,
					'type'    => $entry->type,
					'enabled' => $entry->enabled,
				),
				$template->entries
			),
		);
	}

	/**
	 * A preview as plain data.
	 *
	 * @param array{nodes: array<int, array<string, mixed>>, diagnostics: list<Diagnostic>, public: bool, notes: list<string>, state: string, templates: list<string>} $preview What the runtime answered.
	 * @return array<string, mixed>
	 */
	private static function view( array $preview ): array {
		return array(
			'state'       => $preview['state'],
			'public'      => $preview['public'],
			'nodes'       => $preview['nodes'],
			'diagnostics' => array_map( static fn ( Diagnostic $diagnostic ): array => $diagnostic->to_array(), $preview['diagnostics'] ),
			'notes'       => $preview['notes'],
			'templates'   => $preview['templates'],
		);
	}
}
