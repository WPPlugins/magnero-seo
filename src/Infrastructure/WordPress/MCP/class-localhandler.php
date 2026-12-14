<?php
/**
 * The tools of the local business locations and the shop module.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\MCP;

use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\Commerce\CommercePrefs;
use MagneroSEO\Domain\Local\Location;
use MagneroSEO\Domain\Local\LocalPrefs;
use MagneroSEO\Domain\MCP\Outcome;
use MagneroSEO\Infrastructure\WordPress\Commerce\CommerceManagement;
use MagneroSEO\Infrastructure\WordPress\Local\LocationManagement;
use MagneroSEO\Infrastructure\WordPress\Local\ManagementResult;

/**
 * Delegates to LocationManagement and CommerceManagement, which carry their own authorization (the local permission), strict domain validation and the
 * real revision of the list of locations: a change is made from a fresh read, only when the caller's revision is the stored one, and written by
 * compare-and-swap, so a stale revision is refused atomically. The two preference documents are changed by their choices, not by a revision: a call names only the
 * choices to change, and the management applies them to ONE fresh read of the stored preferences and writes the result by compare-and-swap on the bytes of that read, applying
 * the same choices again to a newer document a bounded number of times when another writer won (so what that writer changed in the other choices is kept), then answers
 * stale. The dry run reads the same way and writes nothing. The reads (local-get, commerce-status) give the preferences together with "preferences_revision", made from the
 * same read as the document.
 */
final class LocalHandler implements Handler {

	/**
	 * Creates the handler.
	 *
	 * @param Services $services The services.
	 */
	public function __construct( private readonly Services $services ) {
	}

	/**
	 * Runs one tool.
	 *
	 * @param string               $tool The tool name.
	 * @param array<string, mixed> $args The validated input.
	 * @param bool                 $dry  Whether the call is a dry run.
	 */
	public function call( string $tool, array $args, bool $dry ): Outcome {
		if ( str_starts_with( $tool, 'commerce-' ) ) {
			$shop = $this->services->commerce();

			return null === $shop ? Outcome::refused( Outcome::UNAVAILABLE ) : $this->shop( $shop, $tool, $args, $dry );
		}

		$locations = $this->services->local();

		return null === $locations ? Outcome::refused( Outcome::UNAVAILABLE ) : $this->locations( $locations, $tool, $args, $dry );
	}

	/**
	 * The tools of the locations.
	 *
	 * @param LocationManagement   $locations The management of the locations.
	 * @param string               $tool      The tool name.
	 * @param array<string, mixed> $args      The validated input.
	 * @param bool                 $dry       Whether the call is a dry run.
	 */
	private function locations( LocationManagement $locations, string $tool, array $args, bool $dry ): Outcome {
		if ( 'local-get' === $tool ) {
			$snapshot = $locations->snapshot();

			return null === $snapshot ? Outcome::refused( Outcome::FORBIDDEN ) : Outcome::read( array( 'local' => $snapshot ) );
		}

		if ( 'local-preferences-save' === $tool ) {
			return $this->local_preferences( $locations, (array) $args['preferences'], $dry );
		}

		$revision = (string) $args['expected_revision'];

		return match ( $tool ) {
			'local-location-create' => $dry ? self::location_preview( (array) $args['location'], 0 ) : self::result( $locations->create( (array) $args['location'], $revision ) ),
			'local-location-update' => $dry ? self::location_preview( (array) $args['location'], (int) $args['id'] ) : self::result( $locations->update( (int) $args['id'], (array) $args['location'], $revision ) ),
			'local-location-delete' => self::result( $locations->delete( (int) $args['id'], $revision ) ),
			'local-location-set-primary' => self::result( $locations->set_primary( (int) $args['id'], $revision ) ),
			default => Outcome::refused( Outcome::UNAVAILABLE ),
		};
	}

	/**
	 * The tools of the shop module.
	 *
	 * @param CommerceManagement   $shop The management of the shop settings.
	 * @param string               $tool The tool name.
	 * @param array<string, mixed> $args The validated input.
	 * @param bool                 $dry  Whether the call is a dry run.
	 */
	private function shop( CommerceManagement $shop, string $tool, array $args, bool $dry ): Outcome {
		return match ( $tool ) {
			'commerce-status' => $this->shop_status( $shop ),
			'commerce-inventory' => $this->shop_inventory( $shop, $args ),
			'commerce-product' => $this->shop_product( $shop, $args ),
			'commerce-preferences-save' => $this->shop_preferences( $shop, (array) $args['preferences'], $dry ),
			default => Outcome::refused( Outcome::UNAVAILABLE ),
		};
	}

	/**
	 * Reads the state of the shop plugins, their special pages and the preferences.
	 *
	 * @param CommerceManagement $shop The management of the shop settings.
	 */
	private function shop_status( CommerceManagement $shop ): Outcome {
		$status = $shop->status();

		return null === $status ? Outcome::refused( Outcome::FORBIDDEN ) : Outcome::read( array( 'shop' => $status ) );
	}

	/**
	 * Reads one page of the inventory of an active shop plugin.
	 *
	 * @param CommerceManagement   $shop The management of the shop settings.
	 * @param array<string, mixed> $args The validated input.
	 */
	private function shop_inventory( CommerceManagement $shop, array $args ): Outcome {
		$list = $shop->inventory( (string) $args['provider'], isset( $args['page'] ) ? (int) $args['page'] : 1 );

		return null === $list ? Outcome::refused( Outcome::NOT_FOUND, array(), false, 'provider_inactive' ) : Outcome::read( array( 'inventory' => $list ) );
	}

	/**
	 * Reads the facts of one product of an active shop plugin: the same answer as the product drawer of the shop screen (CommerceManagement::product(), which asks the local permission and
	 * the right to edit that very post again, after the guard asked them for the post_id of the call). A product that is not there, is not of that shop plugin, is not readable or may not be
	 * edited by the caller is ONE answer ("product_unavailable"), so the tool tells nobody whether a post exists.
	 *
	 * @param CommerceManagement   $shop The management of the shop settings.
	 * @param array<string, mixed> $args The validated input.
	 */
	private function shop_product( CommerceManagement $shop, array $args ): Outcome {
		$product = $shop->product( (string) $args['provider'], (int) $args['post_id'] );

		return null === $product ? Outcome::refused( Outcome::NOT_FOUND, array(), false, 'product_unavailable' ) : Outcome::read( array( 'product' => $product ) );
	}

	/**
	 * Changes the shop preferences.
	 *
	 * @param CommerceManagement   $shop    The management of the shop settings.
	 * @param array<string, mixed> $choices The choices to change.
	 * @param bool                 $dry     Whether the call is a dry run.
	 */
	private function shop_preferences( CommerceManagement $shop, array $choices, bool $dry ): Outcome {
		if ( ! $dry ) {
			return self::preferences_result( $shop->change_preferences( $choices ) );
		}

		$view = $shop->preferences_view();

		if ( null === $view ) {
			return Outcome::refused( Outcome::FORBIDDEN );
		}

		$current = $view['preferences'];

		if ( null === $current ) {
			return Outcome::refused( Outcome::BLOCKED, array(), false, 'preferences_unreadable' );
		}

		$read = CommercePrefs::from_input( array_replace( $current->choices(), $choices ) );

		return null === $read['prefs'] ? Outcome::refused( Outcome::INVALID, $read['issues'] ) : Outcome::preview(
			array(
				'dry_run' => true,
				'current' => $current->choices(),
				'result'  => $read['prefs']->choices(),
			)
		);
	}

	/**
	 * Changes the Local SEO preferences.
	 *
	 * @param LocationManagement   $locations The management of the locations.
	 * @param array<string, mixed> $choices   The choices to change.
	 * @param bool                 $dry       Whether the call is a dry run.
	 */
	private function local_preferences( LocationManagement $locations, array $choices, bool $dry ): Outcome {
		if ( ! $dry ) {
			return self::preferences_result( $locations->change_preferences( $choices ) );
		}

		$view = $locations->preferences_view();

		if ( null === $view ) {
			return Outcome::refused( Outcome::FORBIDDEN );
		}

		$current = $view['preferences'];

		if ( null === $current ) {
			return Outcome::refused( Outcome::BLOCKED, array(), false, 'preferences_unreadable' );
		}

		$read = LocalPrefs::from_input( array_replace( $current->choices(), $choices ) );

		return null === $read['prefs'] ? Outcome::refused( Outcome::INVALID, $read['issues'] ) : Outcome::preview(
			array(
				'dry_run' => true,
				'current' => $current->choices(),
				'result'  => $read['prefs']->choices(),
			)
		);
	}

	/**
	 * The outcome of a change of the preferences: the answer of ManagementResult, except that stored preferences that cannot be read (newer or damaged) keep the one reason the tools always gave
	 * for them and are not retryable.
	 *
	 * @param ManagementResult $result What the management answered.
	 */
	private static function preferences_result( ManagementResult $result ): Outcome {
		return ManagementResult::BLOCKED === $result->code ? Outcome::refused( Outcome::BLOCKED, array(), false, 'preferences_unreadable' ) : self::result( $result );
	}

	/**
	 * Validates a location with the domain rules (the logo and page checks of WordPress run on the real write only) and previews it.
	 *
	 * @param array<string, mixed> $input The fields of the location.
	 * @param int                  $id    The ID of the location that is replaced, 0 for a new one.
	 */
	private static function location_preview( array $input, int $id ): Outcome {
		$read = Location::from_input( $input, $id );

		if ( null === $read['location'] ) {
			return Outcome::refused( Outcome::INVALID, $read['issues'] );
		}

		return Outcome::preview(
			array(
				'dry_run'  => true,
				'valid'    => true,
				'location' => $read['location']->to_array(),
			)
		);
	}

	/**
	 * The outcome of a ManagementResult.
	 *
	 * @param ManagementResult $result What the management answered.
	 */
	private static function result( ManagementResult $result ): Outcome {
		$issues = array_values( array_filter( $result->issues, static fn ( mixed $issue ): bool => $issue instanceof Issue ) );

		return match ( $result->code ) {
			ManagementResult::OK => Outcome::done(
				array_filter(
					array(
						'id'       => $result->id > 0 ? $result->id : null,
						'revision' => '' === $result->revision ? null : $result->revision,
					),
					static fn ( mixed $value ): bool => null !== $value
				)
			),
			ManagementResult::FORBIDDEN => Outcome::refused( Outcome::FORBIDDEN ),
			ManagementResult::INVALID => Outcome::refused( Outcome::INVALID, $issues ),
			ManagementResult::NOT_FOUND => Outcome::refused( Outcome::NOT_FOUND ),
			ManagementResult::STALE => Outcome::refused( Outcome::STALE, array(), true ),
			ManagementResult::BLOCKED => Outcome::refused( Outcome::BLOCKED, array(), true ),
			default => Outcome::refused( Outcome::FAILED, array(), true ),
		};
	}
}
