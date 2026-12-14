<?php
/**
 * The tools of the public SEO projection: its status, its switches and the projection of an address, a post or a term.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\MCP;

use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Domain\Presentation\Limits;

/**
 * Definitions only (see Tool). Six fixed tools over the one service of the public SEO projection (Management), which the admin screen uses too, so the two cannot disagree. The projection itself is the
 * one that the public REST route and the block bindings source use: the title, the description, the canonical address, the robots decisions, the social values and the structured data of ONE page, in the
 * closed shape of Projection, only for the parts whose module is on, and only for a page that a visitor may see (a preview of an object that the caller may edit is the one exception).
 *
 *  - presentation-status (the permission REPORTS): what the projection is on this site: its switches and what they make true, the modules of the site it describes, the routes, the nine block fields, the
 *    closed matrix of blocks and attributes, the supported and unsupported kinds of page and the limits. Nothing about any page;
 *  - presentation-settings-get and presentation-settings-update (the permission SETTINGS, which only an administrator holds today): the four switches (the module, the public route, the preview route and
 *    the block bindings source), all off by default. An update carries "expected_revision" (the revision the read returned); a stored document at another revision is refused as stale and nothing is written.
 *    The whole input is read before anything is written, so one refused field refuses the call and names every refused field; null puts a switch back to off. dry_run only checks and previews. A switch of this
 *    family never turns the metadata, social or schema module of the site on or off. A stored document of a newer version or a damaged one is refused as blocked and never replaced;
 *  - presentation-url-get (the permission SETTINGS): the projection of the page that an address of this site names, with the exact reason when there is none (a draft exists there, the address is of another
 *    site, the type is not described) and the fixed notes of the resolver. The address is only read, never requested; it is no input to any request. It is for an administrator because the reasons tell what
 *    exists privately, which the public route never does;
 *  - presentation-post-preview and presentation-term-preview (the permission CONTENT and the WordPress right on that very post or term, asked first by the Guard and again by the service): the projection of
 *    one object as it is now, for a person who may edit it. A post that is not public is described as what it is (noindex and nofollow, nothing of its body, author or images), never as if it were published.
 *
 * Every one of them is a read: none writes, schedules, caches or requests anything, and none takes an option name, a hook, a header, a tag name, HTML, a script or an address to request as input.
 */
final class PresentationSpec {

	/**
	 * The family of the tools, the word the Services of the server bind a handler to. The tools are listed under it by name ("presentation-..."); the family constant of Tool is added by the owner of the
	 * catalog.
	 */
	public const FAMILY = 'presentation';

	/**
	 * The slug pattern of a taxonomy.
	 */
	private const SLUG = '^[a-z0-9_-]{1,32}$';

	/**
	 * The tools of the public SEO projection.
	 *
	 * @return list<Tool>
	 */
	public static function tools(): array {
		$revision = array( 'expected_revision' => Schema::revision() );
		$dry      = array( 'dry_run' => Schema::dry_run() );
		$post     = array( 'post_id' => Schema::id( 'The ID of the post, page or other supported content.' ) );
		$term     = array(
			'taxonomy' => array(
				'type'        => 'string',
				'pattern'     => self::SLUG,
				'description' => 'The taxonomy slug, for example category.',
			),
			'term_id'  => Schema::id( 'The ID of the term.' ),
		);

		return array(
			new Tool(
				'presentation-status',
				self::FAMILY,
				Tool::MODE_READ,
				'Read the status of the public SEO projection',
				'Reads what the public SEO projection is on this site: its four switches (all off by default) and what they make true, which of the metadata, social and schema modules of the site are on (the projection only describes the parts that are on), whether another SEO plugin owns the head, the routes, the nine fields a block can be bound to, the blocks and attributes they can be bound to, the kinds of page it describes and the ones it does not, and its limits. Reads nothing about any page and starts nothing. Needs the reports permission.',
				Schema::object(),
				Permission::REPORTS
			),
			new Tool(
				'presentation-settings-get',
				self::FAMILY,
				Tool::MODE_READ,
				'Read the switches of the public SEO projection',
				'Reads the four switches of the public SEO projection with their revision: the module, the public route that gives the head of an address of this site, the separately authorized preview route and the block bindings source. All are off until they are changed. Needs the settings permission.',
				Schema::object(),
				Permission::SETTINGS
			),
			new Tool(
				'presentation-settings-update',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Change the switches of the public SEO projection',
				'Changes the switches given and leaves the others as they are; null puts a switch back to off. A switch of a feature only counts while the module switch is on. The whole input is checked before anything is written, and a refused field refuses the call and is named. Needs expected_revision (from presentation-settings-get); a stored document at another revision is refused as stale. With dry_run it only checks and previews. No switch here turns the metadata, social or schema module of the site on or off: the projection only describes the parts that are on. Needs the settings permission.',
				Schema::object(
					$revision + $dry + array(
						'enabled' => Schema::nullable( Schema::flag( 'The switch of the module.' ) ),
						'rest'    => Schema::nullable( Schema::flag( 'The public route that gives the head of an address of this site, with no sign-in, for a page that a visitor may see.' ) ),
						'preview' => Schema::nullable( Schema::flag( 'The separate route that gives the head of one object to a signed in person who may edit it.' ) ),
						'blocks'  => Schema::nullable( Schema::flag( 'The block bindings source that lets a block show a value of the head of its page.' ) ),
					),
					array( 'expected_revision' )
				),
				Permission::SETTINGS
			),
			new Tool(
				'presentation-url-get',
				self::FAMILY,
				Tool::MODE_READ,
				'Read the projection of an address',
				'Reads the projection (the head tags as HTML, the typed title, description, canonical address, robots, social values and structured data, the scope and the revision) of the page that an address of this site names, with the exact reason when there is none (a draft or private page exists there, the address is of another site, the type is not described, a page number is beyond the last page) and the fixed notes of the address reader. The address is only read: nothing is requested, no page is rendered and nothing is written, cached or scheduled. It works whatever the module switches say, so that the projection can be read before a route is switched on. Needs the settings permission.',
				Schema::object(
					array( 'url' => Schema::text( Limits::URL_BYTES, 'An address of this site, http or https, for example the permalink of a page. Not another site, not an admin, login or REST path, not a preview address.', 1 ) ),
					array( 'url' )
				),
				Permission::SETTINGS
			),
			new Tool(
				'presentation-post-preview',
				self::FAMILY,
				Tool::MODE_READ,
				'Read the projection of a post',
				'Reads the projection of one post as it is now, for a person who may edit it: the same closed answer the public route gives, with the diagnostics of the resolver. A post that is not public (a draft, pending, scheduled, private or password protected post) is described as what it is: noindex and nofollow, nothing of its body, author or images, and no address, never as if it were published. Writes nothing. Needs the right to edit that post.',
				Schema::object( $post, array( 'post_id' ) ),
				Permission::CONTENT,
				null,
				Tool::OBJECT_POST
			),
			new Tool(
				'presentation-term-preview',
				self::FAMILY,
				Tool::MODE_READ,
				'Read the projection of a term',
				'Reads the projection of the archive of one term as it is now, for a person who may edit it: the same closed answer the public route gives, with the diagnostics of the resolver. Writes nothing. Needs the right to edit that term.',
				Schema::object( $term, array( 'taxonomy', 'term_id' ) ),
				Permission::CONTENT,
				null,
				Tool::OBJECT_TERM
			),
		);
	}
}
