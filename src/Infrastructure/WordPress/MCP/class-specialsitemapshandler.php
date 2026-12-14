<?php
/**
 * The tools of the news sitemap, the video sitemap and the podcast feed.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\MCP;

use Closure;
use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\MCP\Outcome;
use MagneroSEO\Domain\SpecialSitemaps\Config;
use MagneroSEO\Domain\SpecialSitemaps\Fields;
use MagneroSEO\Domain\SpecialSitemaps\Result;
use MagneroSEO\Infrastructure\WordPress\SpecialSitemaps\Management;

/**
 * Delegates to the one management service of the special sitemaps, which carries its own authorization (the SETTINGS permission for the configuration, and the
 * WordPress right on the post with the CONTENT permission for a post), the strict domain validation of every field, the real revision of the configuration and
 * of the document of a post, and the compare-and-swap writes: a change is made from a fresh read, only when the caller's revision is the stored one, so a stale
 * revision is refused atomically and a newer document is never overwritten. This handler adds no rule of its own: it maps the tools to the calls and the
 * answers of the service to Outcomes, so the admin screen, the editor box and the tools cannot disagree. No tool here takes an address to fetch, a path, an option
 * name, a meta key, a query or a hook; no refusal carries a typed value.
 *
 * The service is built by the one that wires the server, on first use: the handler gets a closure that answers it, or null when the module is not wired (every
 * tool then answers "unavailable"; the family is listed and never registered).
 *
 * Bound by tool name: "special-sitemaps-status", "special-sitemaps-config-get", "special-sitemaps-config-patch", "special-sitemaps-diagnostics",
 * "special-sitemaps-object-get", "special-sitemaps-object-preview", "special-sitemaps-object-patch" and "special-sitemaps-object-delete" (see SpecialSitemapsSpec).
 * A dry run and a preview write nothing. A stale or blocked answer carries no data: the caller reads again for the new revision.
 */
final class SpecialSitemapsHandler implements Handler {

	/**
	 * The keys of a change of the data of one post that a tool may carry.
	 */
	private const OBJECT_KEYS = array( 'news', 'upsert_videos', 'remove_videos', 'episode', 'remove_episode' );

	/**
	 * Creates the handler.
	 *
	 * @param Closure $management Answers the management service, null when the module is not wired.
	 *
	 * @phpstan-param Closure(): ?Management $management
	 */
	public function __construct( private readonly Closure $management ) {
	}

	/**
	 * Runs one tool.
	 *
	 * @param string               $tool The tool name.
	 * @param array<string, mixed> $args The validated input.
	 * @param bool                 $dry  Whether the call is a dry run.
	 */
	public function call( string $tool, array $args, bool $dry ): Outcome {
		$management = ( $this->management )();

		if ( ! $management instanceof Management ) {
			return Outcome::refused( Outcome::UNAVAILABLE );
		}

		return match ( $tool ) {
			'special-sitemaps-status' => self::status( $management, false ),
			'special-sitemaps-config-get' => self::status( $management, true ),
			'special-sitemaps-config-patch' => self::config_patch( $management, $args, $dry ),
			'special-sitemaps-diagnostics' => self::read( $management->diagnostics( (string) $args['family'] ) ),
			'special-sitemaps-object-get' => self::read( $management->object_get( (int) $args['post_id'] ) ),
			'special-sitemaps-object-preview' => self::read( $management->object_preview( (int) $args['post_id'], self::changes( $args ) ) ),
			'special-sitemaps-object-patch' => self::object_patch( $management, $args, $dry ),
			'special-sitemaps-object-delete' => self::object_delete( $management, $args ),
			default => Outcome::refused( Outcome::UNAVAILABLE ),
		};
	}

	/**
	 * The state of the outputs, or the settings alone.
	 *
	 * @param Management $management    The service.
	 * @param bool       $settings_only Whether only the stored settings are answered.
	 */
	private static function status( Management $management, bool $settings_only ): Outcome {
		$status = $management->status();

		if ( null === $status ) {
			return Outcome::refused( Outcome::FORBIDDEN );
		}

		if ( ! $settings_only ) {
			return Outcome::read( array( 'special_sitemaps' => $status ) );
		}

		$settings = array();

		foreach ( Config::FAMILIES as $family ) {
			$settings[ $family ] = $status['families'][ $family ]['settings'] ?? array();
		}

		return Outcome::read(
			array(
				'special_sitemaps' => array(
					'state'    => $status['state'],
					'readable' => $status['readable'],
					'revision' => $status['revision'],
					'enabled'  => $status['enabled'],
					'settings' => $settings,
				),
			)
		);
	}

	/**
	 * Changes the settings of the families, or checks and previews the change with dry_run.
	 *
	 * @param Management           $management The service.
	 * @param array<string, mixed> $args       The validated input.
	 * @param bool                 $dry        Whether the call is a dry run.
	 */
	private static function config_patch( Management $management, array $args, bool $dry ): Outcome {
		$patch = array_intersect_key( $args, array_flip( Config::FAMILIES ) );

		if ( array() === $patch ) {
			return Outcome::refused( Outcome::INVALID, array( Fields::issue( 'news', Fields::REQUIRED ) ) );
		}

		return self::write( $management->config_patch( $patch, (string) $args['expected_revision'], $dry ), $dry );
	}

	/**
	 * Changes the data of a post, or checks and previews the change with dry_run.
	 *
	 * @param Management           $management The service.
	 * @param array<string, mixed> $args       The validated input.
	 * @param bool                 $dry        Whether the call is a dry run.
	 */
	private static function object_patch( Management $management, array $args, bool $dry ): Outcome {
		$changes = self::changes( $args );

		if ( array() === $changes ) {
			return Outcome::refused( Outcome::INVALID, array( Fields::issue( 'news', Fields::REQUIRED ) ) );
		}

		return self::write( $management->object_patch( (int) $args['post_id'], $changes, (string) $args['expected_revision'], $dry ), $dry );
	}

	/**
	 * Removes videos and/or the episode data of a post.
	 *
	 * @param Management           $management The service.
	 * @param array<string, mixed> $args       The validated input.
	 */
	private static function object_delete( Management $management, array $args ): Outcome {
		$listed = isset( $args['remove_videos'] ) && is_array( $args['remove_videos'] ) ? $args['remove_videos'] : array();
		$videos = array();

		foreach ( $listed as $id ) {
			if ( is_string( $id ) ) {
				$videos[] = $id;
			}
		}

		$episode = true === ( $args['remove_episode'] ?? false );

		if ( array() === $videos && ! $episode ) {
			return Outcome::refused( Outcome::INVALID, array( Fields::issue( 'remove_videos', Fields::REQUIRED ) ) );
		}

		return self::write( $management->object_delete( (int) $args['post_id'], $videos, $episode, (string) $args['expected_revision'] ) );
	}

	/**
	 * The operations of a change of the data of a post that the input carries.
	 *
	 * @param array<string, mixed> $args The validated input.
	 * @return array<string, mixed>
	 */
	private static function changes( array $args ): array {
		return array_intersect_key( $args, array_flip( self::OBJECT_KEYS ) );
	}

	/**
	 * The outcome of a read or a preview: the data of the service, or its refusal.
	 *
	 * @param Result $result What the service answered.
	 */
	private static function read( Result $result ): Outcome {
		return Result::OK === $result->code ? Outcome::read( array( 'special_sitemaps' => $result->data + array( 'revision' => $result->revision ) ) ) : self::refusal( $result );
	}

	/**
	 * The outcome of a write, or of a dry run of one.
	 *
	 * @param Result $result What the service answered.
	 * @param bool   $dry    Whether the call is a dry run.
	 */
	private static function write( Result $result, bool $dry = false ): Outcome {
		if ( Result::OK === $result->code || Result::UNCHANGED === $result->code ) {
			$data = array( 'revision' => $result->revision ) + $result->data;

			if ( $dry ) {
				return Outcome::preview( array( 'dry_run' => true ) + $data );
			}

			return Result::UNCHANGED === $result->code ? Outcome::done( array( 'unchanged' => true ) + $data, 0 ) : Outcome::done( $data );
		}

		return self::refusal( $result );
	}

	/**
	 * The refusal of a service as an Outcome. Only a write that reached the service and did not end well is "attempted".
	 *
	 * @param Result $result What the service answered.
	 */
	private static function refusal( Result $result ): Outcome {
		$issues = array_values( array_filter( $result->issues, static fn ( mixed $issue ): bool => $issue instanceof Issue ) );

		return match ( $result->code ) {
			Result::FORBIDDEN => Outcome::refused( Outcome::FORBIDDEN ),
			Result::INVALID => Outcome::refused( Outcome::INVALID, $issues ),
			Result::NOT_FOUND => Outcome::refused( Outcome::NOT_FOUND ),
			Result::STALE => Outcome::refused( Outcome::STALE, array(), true, 'stale' ),
			Result::BLOCKED => Outcome::refused( Outcome::BLOCKED, array(), true, 'document_unreadable' ),
			Result::OVER_CAPACITY => Outcome::refused( Outcome::INVALID, array( new Issue( '', 'over_capacity', 'The change would take the document over its limits (16 videos and 64 KiB for a post, 256 KiB for the settings). Nothing was cut and nothing was written.' ) ) ),
			default => Outcome::refused( Outcome::FAILED, array(), true ),
		};
	}
}
