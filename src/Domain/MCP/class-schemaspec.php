<?php
/**
 * The tools of the advanced schema: typed entries of a post and the template library.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\MCP;

use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Domain\Schema\Advanced\Condition;
use MagneroSEO\Domain\Schema\Advanced\Limits;
use MagneroSEO\Domain\Schema\Advanced\PostDocument;
use MagneroSEO\Domain\Schema\Advanced\Types;
use MagneroSEO\Domain\Schema\Advanced\Values;
use MagneroSEO\Domain\Url;

/**
 * Definitions only (see Tool). Sixteen fixed, typed tools over the three services of the advanced schema; a handler binds them by name
 * (SchemaHandler). Nothing in them takes a type name, a property name, JSON-LD, an option name, a hook or an address as free input: an entry is one of the
 * fourteen types with the fields of the field table, and every list and every text has a bound.
 *
 *  - Entries of one post (the permission CONTENT and the WordPress right to edit that very post, asked first by the Guard): schema-types-list (the
 *    catalog), schema-post-get, schema-post-preview (what a change would write, nothing stored), schema-diagnostics (what the stored entries and the
 *    templates write for the post, and why anything is left out), schema-post-patch (remove, upsert, add and the choice about the templates, in one write;
 *    dry_run supported) and schema-post-delete (remove entries; destructive, confirm required).
 *  - The template library (the permission SETTINGS, which only an administrator holds today): schema-templates-list, schema-template-preview,
 *    schema-template-create, schema-template-update, schema-template-delete (destructive), schema-template-entry-save and schema-template-entry-delete
 *    (destructive). An entry of a template is saved with its own tool because its fields are nested deeper than the input checker of the server reads in
 *    one call.
 *  - The work that carries a change of the schema output to the sitemap dates (the permission SETTINGS): schema-propagation-status, schema-propagation-cancel
 *    (destructive) and schema-propagation-resume (idempotent). They read and end the tasks of the propagation (PropagationManagement); nothing in them names a post.
 *
 * Every write carries "expected_revision" (the revision the read returned: 20 hexadecimal digits of the canonical document); a stored document at another
 * revision is refused as stale and nothing is written, so a newer document is never overwritten. dry_run only checks the input with the domain rules and
 * previews; it needs the read switch only. A stored document of a newer version or a damaged one is refused as blocked.
 *
 * No tool states or implies that a type is eligible for any search appearance, and no tool is a validator of any search engine's rules.
 */
final class SchemaSpec {

	/**
	 * The family of the tools, the word the Services of the server bind a handler to. The tools are listed under it by name ("schema-..."); the family
	 * constant of Tool is added by the owner of the catalog.
	 */
	public const FAMILY = 'schema';

	/**
	 * The tools of the advanced schema.
	 *
	 * @return list<Tool>
	 */
	public static function tools(): array {
		$post     = array( 'post_id' => Schema::id( 'The ID of the post, page or other supported content.' ) );
		$revision = array( 'expected_revision' => Schema::revision() );
		$changes  = self::changes();
		$content  = Permission::CONTENT;
		$settings = Permission::SETTINGS;
		$template = array( 'template_id' => self::identifier( 'The identifier of the template (t1, t2 and so on).' ) );
		$sample   = array( 'preview_post_id' => Schema::id( 'A post to preview the result against (it needs the right to edit it).' ) );

		return array(
			new Tool( 'schema-types-list', self::FAMILY, Tool::MODE_READ, 'List the advanced schema types', 'Lists the fourteen types an entry can have (Product, LocalBusiness, FAQPage, HowTo, Recipe, VideoObject, Event, JobPosting, Course, Book, SoftwareApplication, Car, Dataset, Movie) with every field, its kind, its limits and what is required, the placeholders of the templates, the limits of the documents and how the content of an entry has to be visible. The minimums are the local rules of this product, not the required properties of any search engine.', Schema::object(), $content ),
			new Tool(
				'schema-post-get',
				self::FAMILY,
				Tool::MODE_READ,
				'Read the schema entries of a post',
				'Reads the typed entries stored for one post, the choice about the templates and the revision every write has to carry. Needs the right to edit that post.',
				Schema::object( $post, array( 'post_id' ) ),
				$content,
				null,
				Tool::OBJECT_POST
			),
			new Tool(
				'schema-diagnostics',
				self::FAMILY,
				Tool::MODE_READ,
				'Read what the schema of a post writes',
				'Shows the nodes the stored entries and the templates that apply would write for one post, as the shared graph validator judges them, and a fixed code for everything that is left out (missing required field, content not visible, expired, overridden by the post, template conflict, an automatic source). The page graph of the core is not part of it. Needs the right to edit that post.',
				Schema::object( $post, array( 'post_id' ) ),
				$content,
				null,
				Tool::OBJECT_POST
			),
			new Tool(
				'schema-post-preview',
				self::FAMILY,
				Tool::MODE_READ,
				'Preview a change of the schema entries of a post',
				'Checks a change (remove, upsert, add, templates) with the same strict rules as a real one and shows what the post would write afterwards. Nothing is stored. Needs the right to edit that post.',
				Schema::object( $post + $changes, array( 'post_id' ) ),
				$content,
				null,
				Tool::OBJECT_POST
			),
			new Tool(
				'schema-post-patch',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Change the schema entries of a post',
				'Removes entries (remove), replaces or adds whole entries (upsert: an entry with the identifier of a stored one replaces it, one without an id is new), adds blank entries of a type (add) and sets the choice about the templates (templates: inherit or off), in one write. At most 16 entries and 64 KiB per post; nothing is cut. The revision of schema-post-get is required: a stale one is refused and nothing is written, so on that answer read again. Every field is checked strictly and the whole change is refused on any problem. FAQ, HowTo and Recipe entries, and every offer, are written only when their content is shown on the page (see schema-types-list). With dry_run it only checks and previews. Needs the right to edit that post.',
				Schema::object( $post + $changes + $revision + array( 'dry_run' => Schema::dry_run() ), array( 'post_id', 'expected_revision' ) ),
				$content,
				null,
				Tool::OBJECT_POST
			),
			new Tool(
				'schema-post-delete',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Delete schema entries of a post',
				'Deletes the entries with the given identifiers for good. The revision of schema-post-get is required. Needs confirm:true and the right to edit that post.',
				Schema::object(
					$post + $revision + array(
						'entry_ids' => Schema::array_of( self::identifier( 'The identifier of an entry.' ), Limits::ENTRIES_PER_POST, 'The entries to delete.', 1, true ),
						'confirm'   => Schema::confirm( 'Confirms that the entries are deleted for good.' ),
					),
					array( 'post_id', 'entry_ids', 'expected_revision', 'confirm' )
				),
				$content,
				null,
				Tool::OBJECT_POST,
				true
			),
			new Tool( 'schema-templates-list', self::FAMILY, Tool::MODE_READ, 'List the schema templates', 'Lists the named templates (conditions, priority, the types of their entries), the placeholders they may use, the limits and the revision every template write has to carry. Administrators only.', Schema::object(), $settings ),
			new Tool(
				'schema-template-preview',
				self::FAMILY,
				Tool::MODE_READ,
				'Preview a schema template on a post',
				'Shows whether a stored template applies to a post (its conditions, in the documented order: specificity, then priority, then identifier) and what the templates would write for that post, with a fixed code for every entry that is left out. Nothing is stored. Administrators only, and the right to edit the post.',
				Schema::object(
					$template + $post,
					array( 'template_id', 'post_id' )
				),
				$settings
			),
			new Tool(
				'schema-template-create',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Create a schema template',
				'Creates a named template with its switch, its priority (0 to 1000), and either up to 8 conditions that must all hold (post type, a term of a taxonomy, one post; a template without a condition applies to nothing) or one rule of "all of" and "any of" groups of those conditions. Entries are added with schema-template-entry-save. At most 100 templates and 256 KiB. The revision of schema-templates-list is required; a stale one is refused. With dry_run it only checks and previews (optionally against a post). Administrators only.',
				Schema::object( self::template_settings( true ) + $revision + $sample + array( 'dry_run' => Schema::dry_run() ), array( 'name', 'expected_revision' ) ),
				$settings,
				null,
				null,
				false,
				false
			),
			new Tool(
				'schema-template-update',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Change a schema template',
				'Changes the name, the switch, the priority, the conditions or the rule of a template (the ones given; a given list of conditions replaces the whole list, a given rule replaces the list or the earlier rule) and keeps its entries. A list of conditions sent to a template that has a rule is refused unless the same call clears the rule ("rule": null). The revision of schema-templates-list is required. With dry_run it only checks and previews (optionally against a post). Administrators only.',
				Schema::object( $template + self::template_settings( false ) + $revision + $sample + array( 'dry_run' => Schema::dry_run() ), array( 'template_id', 'expected_revision' ) ),
				$settings
			),
			new Tool(
				'schema-template-delete',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Delete a schema template',
				'Deletes a template with its entries for good. The revision of schema-templates-list is required. Needs confirm:true. Administrators only.',
				Schema::object( $template + $revision + array( 'confirm' => Schema::confirm( 'Confirms that the template is deleted for good.' ) ), array( 'template_id', 'expected_revision', 'confirm' ) ),
				$settings,
				null,
				null,
				true
			),
			new Tool(
				'schema-template-entry-save',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Save an entry of a schema template',
				'Adds an entry to a template, or replaces the entry with the same id (one without an id is new; at most 8 entries per template). The text and address fields may use the placeholders {title}, {excerpt}, {site_title}, {url}, {image}, {date_published} and {date_modified} (a text may hold them; an address or a date may only be one as a whole; write {{ and }} for a literal brace); every brace is checked and an unknown placeholder refuses the entry. An entry of a template cannot hold an offer, and its content can only be checked against the text of the post. The revision of schema-templates-list is required. With dry_run it only checks and previews (optionally against a post). Administrators only.',
				Schema::object( $template + array( 'entry' => self::entry( false ) ) + $revision + $sample + array( 'dry_run' => Schema::dry_run() ), array( 'template_id', 'entry', 'expected_revision' ) ),
				$settings
			),
			new Tool(
				'schema-template-entry-delete',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Delete an entry of a schema template',
				'Deletes one entry of a template for good. The revision of schema-templates-list is required. Needs confirm:true. Administrators only.',
				Schema::object(
					$template + $revision + array(
						'entry_id' => self::identifier( 'The identifier of the entry.' ),
						'confirm'  => Schema::confirm( 'Confirms that the entry is deleted for good.' ),
					),
					array( 'template_id', 'entry_id', 'expected_revision', 'confirm' )
				),
				$settings,
				null,
				null,
				true
			),
			new Tool( 'schema-propagation-status', self::FAMILY, Tool::MODE_READ, 'Read how schema changes reach the sitemap dates', 'Reads the work that carries a change of the schema output to the lastmod of the pages it changed when no page was saved (a committed template library, the schema switch, a deleted term a template depends on): the tasks that wait with their state, what they have counted so far (seen, stamped, same, skipped, failed), what the last one did and the job of the shared queue that works them. It holds no post, template or value. Administrators only.', Schema::object(), $settings ),
			new Tool(
				'schema-propagation-cancel',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Cancel a propagation task',
				'Ends one task of that work for good (the identifier comes from schema-propagation-status). What it already did stays done; the pages it did not reach are settled by their own next event, and their dates never move on account of the cancelled task. Needs confirm:true. Administrators only.',
				Schema::object(
					array(
						'task_id' => Schema::text( 11, 'The identifier of the task (p1, p2 and so on).', 2 ),
						'confirm' => Schema::confirm( 'Confirms that the task is ended for good.' ),
					),
					array( 'task_id', 'confirm' )
				),
				$settings,
				null,
				null,
				true
			),
			new Tool(
				'schema-propagation-resume',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Resume a paused propagation task',
				'Lets a paused task of that work run again, from the place it stopped (one task by its identifier, or every paused task when none is given), and makes sure a job of the shared queue is waiting to run it. A task pauses when the template library cannot be read; it does nothing else by itself. Repeating the call changes nothing more. Administrators only.',
				Schema::object( array( 'task_id' => Schema::text( 11, 'The identifier of the task; every paused task when it is not given.', 2 ) ) ),
				$settings,
				null,
				null,
				false,
				true
			),
		);
	}

	/**
	 * The four operations of a change of the entries of a post.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function changes(): array {
		return array(
			'remove'    => Schema::array_of( self::identifier( 'The identifier of an entry to remove.' ), Limits::ENTRIES_PER_POST, 'The entries to remove.', 0, true ),
			'upsert'    => Schema::array_of( self::entry( true ), Limits::ENTRIES_PER_POST, 'Whole entries to add or replace.' ),
			'add'       => Schema::array_of( Schema::choice( Types::names() ), Limits::ENTRIES_PER_POST, 'Types of blank entries to add; each gets the next free identifier.' ),
			'templates' => Schema::choice( array( PostDocument::TEMPLATES_INHERIT, PostDocument::TEMPLATES_OFF ), 'inherit uses the templates that apply, off ignores them for this post.' ),
		);
	}

	/**
	 * The settings of a template.
	 *
	 * @param bool $create Whether the settings are those of a new template (the name is then described as required by the caller).
	 * @return array<string, array<string, mixed>>
	 */
	private static function template_settings( bool $create ): array {
		$condition = Schema::object(
			array(
				'kind'      => Schema::choice( Condition::KINDS, 'post_type (needs post_type), term (needs taxonomy and term_id) or post (needs post_id).' ),
				'post_type' => Schema::text( 20, 'The slug of a post type.', 1 ),
				'taxonomy'  => Schema::text( 32, 'The slug of a taxonomy.', 1 ),
				'term_id'   => Schema::id( 'The ID of a term.' ),
				'post_id'   => Schema::id( 'The ID of a post.' ),
			),
			array( 'kind' ),
			'One condition. At most one post type, one post and four terms in a template; none twice.'
		);

		return array(
			'name'       => Schema::text( Limits::NAME_CHARS, $create ? 'The name of the template.' : 'The new name of the template.', 1 ),
			'enabled'    => Schema::flag( 'Whether the template is on.' ),
			'priority'   => Schema::whole( 0, Limits::PRIORITY_MAX, 'The priority from 0 to 1000; the larger one wins among templates of the same specificity.' ),
			'conditions' => Schema::array_of( $condition, Limits::CONDITIONS, 'The conditions; all of them must hold. Use either this list or a rule, never both.' ),
			'rule'       => Schema::nullable(
				Schema::object(
					array(
						'all' => Schema::array_of( self::rule_item( 2, $condition ), Limits::GROUP_ITEMS, 'The items that must all hold.', 1 ),
						'any' => Schema::array_of( self::rule_item( 2, $condition ), Limits::GROUP_ITEMS, 'The items of which at least one must hold.', 1 ),
					),
					array(),
					'A rule instead of the list of conditions: exactly one key, "all" or "any", whose value is a list of items; an item is a condition (kind and its values) or a group of the same shape, at most 3 levels, 8 items in a group and 16 conditions in all. In an "all" group at most one post type, one post and four terms; none twice in a group. The specificity of the template is the weight of what actually holds for a page (an "any" group counts the largest alternative that holds). null removes the rule of a template (and leaves it without conditions unless "conditions" is given in the same call). A template with a rule is stored in the second version of the library document.'
				)
			),
		);
	}

	/**
	 * An item of a group of a rule at a level: a condition, and (while the groups may still go deeper) a group of the same shape. The input checker of the server refuses unknown fields;
	 * which of the two an item is, and every limit of the rule, is read by the domain (Rule::read()).
	 *
	 * @param int                  $level     The level of the item: the root group is level 1 and its items are level 2.
	 * @param array<string, mixed> $condition The schema of one condition.
	 * @return array<string, mixed>
	 */
	private static function rule_item( int $level, array $condition ): array {
		$properties = is_array( $condition['properties'] ?? null ) ? $condition['properties'] : array();

		if ( $level <= Limits::GROUP_DEPTH ) {
			$inner = self::rule_item( $level + 1, $condition );

			$properties['all'] = Schema::array_of( $inner, Limits::GROUP_ITEMS, 'The items of a group that must all hold.', 1 );
			$properties['any'] = Schema::array_of( $inner, Limits::GROUP_ITEMS, 'The items of a group of which at least one must hold.', 1 );
		}

		return Schema::object( $properties, array(), 'A condition (kind and its values) or a group (one key, all or any, with a list of items).' );
	}

	/**
	 * An entry: its identifier, its type, its switch, the way it proves that its content is visible and its fields.
	 *
	 * @param bool $post Whether the entry belongs to a post (it may then use the shortcode as proof) or to a template.
	 * @return array<string, mixed>
	 */
	private static function entry( bool $post ): array {
		return Schema::object(
			array(
				'id'         => self::identifier( 'The identifier of the entry to replace; leave it out for a new entry.' ),
				'type'       => Schema::choice( Types::names(), 'The type of the entry.' ),
				'enabled'    => Schema::flag( 'Whether the entry is on; the default is true.' ),
				'visibility' => Schema::choice( $post ? array( Types::VISIBILITY_NONE, Types::VISIBILITY_SHORTCODE, Types::VISIBILITY_POST_TEXT ) : array( Types::VISIBILITY_NONE, Types::VISIBILITY_POST_TEXT ), 'How the content is proven to be on the page: shortcode (the shortcode of the entry is in the content of the post; the only way for an offer), post_text (the same text is in the visible text of the post) or none (not allowed for FAQPage, HowTo and Recipe). The default is shortcode for an entry with an offer, shortcode for FAQ, HowTo and Recipe of a post, post_text for those of a template and none for the rest.' ),
				'fields'     => self::fields(),
			),
			array( 'type' ),
			'One typed entry. Which fields a type takes, and which are required, is listed by schema-types-list.'
		);
	}

	/**
	 * The fields of an entry: every field of every type, closed. The domain reads them again with the field table of the type of the entry and refuses
	 * any field that type does not have.
	 *
	 * @return array<string, mixed>
	 */
	private static function fields(): array {
		$merged = array();

		foreach ( Types::names() as $type ) {
			foreach ( Types::fields( $type ) as $field ) {
				$name = (string) $field['name'];

				if ( ! isset( $merged[ $name ] ) ) {
					$merged[ $name ] = $field;

					continue;
				}

				if ( isset( $field['max'], $merged[ $name ]['max'] ) && $field['max'] > $merged[ $name ]['max'] ) {
					$merged[ $name ]['max'] = $field['max'];
				}
			}
		}

		$properties = array();

		foreach ( $merged as $name => $field ) {
			$properties[ $name ] = self::schema_of( $field );
		}

		return Schema::object( $properties, array(), 'The fields of the entry, written with the names of schema.org. Texts are plain text without markup; addresses are absolute http or https addresses; dates are YYYY-MM-DD or, where a time is allowed, YYYY-MM-DDTHH:MM:SS with a zone; durations are ISO 8601 (PT30M); a price is a plain decimal text such as 19.90 and a coordinate a plain decimal text such as 41.0082.' );
	}

	/**
	 * The input schema of one field spec.
	 *
	 * @param array<string, mixed> $spec The field spec (or the spec of the item of a list).
	 * @return array<string, mixed>
	 */
	private static function schema_of( array $spec ): array {
		$kind = (string) $spec['kind'];

		return match ( $kind ) {
			'text' => Schema::text( (int) ( $spec['max'] ?? Values::TEXT_CHARS ), '', 1 ),
			'longtext' => Schema::text( (int) ( $spec['max'] ?? Values::LONGTEXT_CHARS ), '', 1 ),
			'url' => Schema::text( Url::MAX_LENGTH, '', 1 ),
			'date' => Schema::text( 10, '', 10 ),
			'datetime', 'when' => Schema::text( 32, '', 10 ),
			'duration' => Schema::text( 40, '', 3 ),
			'price' => Schema::text( 17, '', 1 ),
			'currency' => Schema::choice( Values::CURRENCIES ),
			'enum' => Schema::choice( array_values( (array) $spec['of'] ) ),
			'int' => Schema::whole( (int) ( $spec['min'] ?? 0 ), (int) ( $spec['max'] ?? 2147483647 ) ),
			'bool' => Schema::flag(),
			'decimal' => Schema::text( 20, '', 1 ),
			'isbn' => Schema::text( 20, '', 10 ),
			'vin' => Schema::text( 17, '', 17 ),
			'lang' => Schema::text( 20, '', 2 ),
			'mime' => Schema::text( 100, '', 3 ),
			'phone' => Schema::text( 40, '', 7 ),
			'country' => Schema::text( 2, '', 2 ),
			'time' => Schema::text( 5, '', 5 ),
			'list' => Schema::array_of( self::schema_of( (array) $spec['item'] ), (int) ( $spec['max_items'] ?? 100 ) ),
			default => self::group( (array) $spec['fields'] ),
		};
	}

	/**
	 * The schema of an object field.
	 *
	 * @param array<int, array<string, mixed>> $fields The field specs of its members.
	 * @return array<string, mixed>
	 */
	private static function group( array $fields ): array {
		$properties = array();

		foreach ( $fields as $field ) {
			$properties[ (string) $field['name'] ] = self::schema_of( $field );
		}

		return Schema::object( $properties );
	}

	/**
	 * An identifier of an entry or a template: a lower case letter and up to fifteen lower case letters or digits.
	 *
	 * @param string $description What it identifies.
	 * @return array<string, mixed>
	 */
	private static function identifier( string $description ): array {
		return array(
			'type'        => 'string',
			'pattern'     => '^[a-z][a-z0-9]{0,15}$',
			'description' => $description,
		);
	}
}
