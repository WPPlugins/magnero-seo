<?php
/**
 * The tools of the business locations and of the shop preferences.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\MCP;

use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Domain\Local\Hours;
use MagneroSEO\Domain\Local\Location;
use MagneroSEO\Domain\Url;

/**
 * Definitions only (see Tool). The local and shop tools need the local permission and delegate to the management services of the Local SEO and shop
 * modules, which keep their own strict revision: a write over a location list carries the revision the read returned and is refused as stale when
 * somebody changed the list meanwhile (the service compares and swaps atomically). "commerce-product" names ONE product (post_id), so the guard asks the WordPress right on
 * that post as well as the local permission, and CommerceManagement::product() asks both again.
 */
final class LocalSpec {

	/**
	 * The shop plugins whose inventory can be listed.
	 */
	public const PROVIDERS = array( 'woocommerce', 'edd' );

	/**
	 * The preference switches of the shop module, in the order the module stores them.
	 */
	public const SHOP_CHOICES = array( 'enabled', 'product_schema', 'replace_core_schema', 'include_reviews', 'noindex_cart', 'noindex_checkout', 'noindex_account', 'noindex_filters' );

	/**
	 * The tools of the locations and the shop.
	 *
	 * @return list<Tool>
	 */
	public static function tools(): array {
		$perm     = Permission::LOCAL;
		$id       = array( 'id' => Schema::id( 'The ID of the location.' ) );
		$revision = array( 'expected_revision' => Schema::revision() );
		$location = array( 'location' => self::location() );

		return array(
			new Tool( 'local-get', Tool::FAMILY_LOCAL, Tool::MODE_READ, 'Read the business locations', 'Reads the stored business locations, the primary one, the Local SEO preferences and the revision every change has to carry.', Schema::object(), $perm ),
			new Tool(
				'local-location-create',
				Tool::FAMILY_LOCAL,
				Tool::MODE_WRITE,
				'Add a business location',
				'Adds one location (at most 50). The revision of local-get is required and a stale one is refused atomically. With dry_run it validates the fields with the domain rules (the logo and page checks of WordPress run on the real write only).',
				Schema::object( $location + $revision + array( 'dry_run' => Schema::dry_run() ), array( 'location', 'expected_revision' ) ),
				$perm,
				null,
				null,
				false,
				false
			),
			new Tool(
				'local-location-update',
				Tool::FAMILY_LOCAL,
				Tool::MODE_WRITE,
				'Replace a business location',
				'Replaces every field of one location (give the whole location). The revision of local-get is required and a stale one is refused atomically. With dry_run it validates the fields with the domain rules.',
				Schema::object( $id + $location + $revision + array( 'dry_run' => Schema::dry_run() ), array( 'id', 'location', 'expected_revision' ) ),
				$perm
			),
			new Tool(
				'local-location-delete',
				Tool::FAMILY_LOCAL,
				Tool::MODE_WRITE,
				'Delete a business location',
				'Deletes one location for good. The revision of local-get is required. Needs confirm:true.',
				Schema::object( $id + $revision + array( 'confirm' => Schema::confirm( 'Confirms that the location is deleted for good.' ) ), array( 'id', 'expected_revision', 'confirm' ) ),
				$perm,
				null,
				null,
				true
			),
			new Tool( 'local-location-set-primary', Tool::FAMILY_LOCAL, Tool::MODE_WRITE, 'Choose the primary location', 'Makes one location the primary one. The revision of local-get is required.', Schema::object( $id + $revision, array( 'id', 'expected_revision' ) ), $perm ),
			new Tool(
				'local-preferences-save',
				Tool::FAMILY_LOCAL,
				Tool::MODE_WRITE,
				'Change the Local SEO preferences',
				'Changes the preferences given in "preferences" and keeps the current value of the others (the module switch included). Strict booleans and one map provider.',
				Schema::object(
					array(
						'preferences' => Schema::object(
							array(
								'enabled'           => Schema::flag( 'The module switch.' ),
								'output_home'       => Schema::flag( 'Write the primary location on the home page.' ),
								'output_pages'      => Schema::flag( 'Write a location on its own page.' ),
								'shortcodes'        => Schema::flag( 'Let the public shortcodes answer.' ),
								'map_provider'      => Schema::choice( array( 'none', 'openstreetmap', 'google' ), 'The plain outward map link.' ),
								'link_organization' => Schema::flag( 'Let a location name the Organization of the site identity as its parent.' ),
							),
							array(),
							'The preferences to change.'
						),
						'dry_run'     => Schema::dry_run(),
					),
					array( 'preferences' )
				),
				$perm
			),
			new Tool( 'commerce-status', Tool::FAMILY_LOCAL, Tool::MODE_READ, 'Read the shop module status', 'Reads the state of WooCommerce and Easy Digital Downloads (active, installed, missing, version), their special pages and the shop preferences. Nothing about orders or customers.', Schema::object(), $perm ),
			new Tool(
				'commerce-inventory',
				Tool::FAMILY_LOCAL,
				Tool::MODE_READ,
				'List the product inventory',
				'Lists one page (20 products) of the products of an ACTIVE shop plugin with the facts the product schema would use. A product that has variants states the range of their prices, how many variants were read and how many the shop reports (at most 50 are read for each product, and "variants_capped" is true for a product with more). Capped at 50 pages.',
				Schema::object(
					array(
						'provider' => Schema::choice( self::PROVIDERS, 'The shop plugin.' ),
						'page'     => Schema::page( 50 ),
					),
					array( 'provider' )
				),
				$perm
			),
			new Tool(
				'commerce-product',
				Tool::FAMILY_LOCAL,
				Tool::MODE_READ,
				'Read the facts of one product',
				'Reads ONE product of an ACTIVE shop plugin as the product schema would state it: its inventory line (price, stock, identifiers, brand, images, the SEO fields the editor set and what is missing), its variants (at most 50; "capped" says when the shop has more, in which case no product group is written and the shop plugin\'s own data stays), the notes of what was left out of the facts and whether a Product node would be written (without the reviews). Needs the local permission AND the right to edit that product. Nothing about orders, customers or downloads is read and nothing is written; the SEO fields of the product are read and changed with post-seo-get and post-seo-update.',
				Schema::object(
					array(
						'provider' => Schema::choice( self::PROVIDERS, 'The shop plugin the product belongs to.' ),
						'post_id'  => Schema::id( 'The ID of the product post.' ),
					),
					array( 'provider', 'post_id' )
				),
				$perm,
				null,
				Tool::OBJECT_POST
			),
			new Tool(
				'commerce-preferences-save',
				Tool::FAMILY_LOCAL,
				Tool::MODE_WRITE,
				'Change the shop preferences',
				'Changes the preferences given in "preferences" and keeps the current value of the others (the module switch included). Strict booleans.',
				Schema::object(
					array(
						'preferences' => Schema::object(
							array_fill_keys( self::SHOP_CHOICES, Schema::flag() ),
							array(),
							'The shop preferences to change: enabled, product_schema, replace_core_schema, include_reviews, noindex_cart, noindex_checkout, noindex_account, noindex_filters.'
						),
						'dry_run'     => Schema::dry_run(),
					),
					array( 'preferences' )
				),
				$perm
			),
		);
	}

	/**
	 * The "location" object: the fields of a location as the module's own form takes them.
	 *
	 * @return array<string, mixed>
	 */
	private static function location(): array {
		$properties = array(
			'name'        => Schema::text( 120, 'The name of the business.', 1 ),
			'type'        => Schema::text( 80, 'A schema.org business type of the module list; the default is LocalBusiness. local-get shows the current one.' ),
			'url'         => Schema::text( Url::MAX_LENGTH, 'An absolute http or https address.' ),
			'phone'       => Schema::text( 40, 'The telephone number.' ),
			'street'      => Schema::text( 200, 'The street address.', 1 ),
			'locality'    => Schema::text( 100, 'The city or town.', 1 ),
			'region'      => Schema::text( 100 ),
			'postal_code' => Schema::text( 20 ),
			'country'     => Schema::text( 2, 'The two letters of the country.', 2 ),
			'latitude'    => Schema::text( 20, 'A plain decimal such as 41.0082; together with longitude or not at all.' ),
			'longitude'   => Schema::text( 20, 'A plain decimal such as 28.9784; together with latitude or not at all.' ),
			'logo_id'     => Schema::whole( 0, Schema::MAX_ID, 'Media library attachment ID of an image, 0 for none.' ),
			'price_range' => Schema::text( 40 ),
			'currencies'  => Schema::array_of( Schema::text( 3, 'ISO 4217 code.', 3 ), Location::MAX_CURRENCIES, 'Accepted currencies.', 0, true ),
			'payments'    => Schema::array_of( Schema::text( 40, 'A payment method id.', 1 ), 20, 'Accepted payment methods.', 0, true ),
			'page_id'     => Schema::whole( 0, Schema::MAX_ID, 'The page of this location, 0 for none.' ),
			'output'      => Schema::flag( 'Whether the location is written as structured data; the default is true.' ),
		);

		foreach ( Hours::DAYS as $day ) {
			$properties[ 'hours_' . $day ] = Schema::text( Hours::MAX_DAY_BYTES, 'Empty = not stated (never "closed"), "closed", "24h" or up to four intervals on a 24-hour clock such as 09:00-12:00,13:00-18:00. A closing time earlier than the opening time (18:00-03:00) closes the NEXT day; an equal time is refused ("24h" is the whole day); intervals that overlap, the tail of a night into the first interval of the next day included, are refused.' );
		}

		$properties['hours_exceptions'] = Schema::text( Hours::MAX_EXCEPTIONS_BYTES, 'One line per exception: date | state | note. The date is written YYYY-MM-DD, the state is "closed", "24h" or intervals under the same rules as a day (18:00-03:00 closes the next day), the note is optional; at most 40 lines, one line for a date.' );

		return Schema::object( $properties, array( 'name', 'street', 'locality', 'country' ), 'The location. Fields: ' . implode( ', ', Location::INPUT_KEYS ) . '.' );
	}
}
