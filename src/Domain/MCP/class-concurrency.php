<?php
/**
 * The one name of the "what did you read" parameter of the MCP write tools.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\MCP;

use MagneroSEO\Domain\Issue;

/**
 * A write tool says which state of the data it was planned against. Historically the tools of the post, term and settings families call that value "expected_fingerprint", while the
 * tools of the queues, the modules and the Google families call it "expected_revision". Both are the same idea (the value the read tool returned, checked before the write), so ONE name is
 * accepted everywhere: "expected_fingerprint". "expected_revision" stays a valid alias wherever a tool has it today. A call that sends both with different values is refused; the same value twice is fine.
 *
 * Nothing here changes a tool, its schema or its validation: the tools stay exactly as the catalog defines them. normalize() turns the alias into the name the tool defines before the
 * strict Validator looks at the input, and advertise() is the copy of an input schema a client is shown (the alias added, "required" relaxed to "one of the two", which the runner then enforces).
 */
final class Concurrency {

	public const NAME   = 'expected_fingerprint';
	public const LEGACY = 'expected_revision';

	/**
	 * The tools whose read tool does not follow from their name.
	 */
	private const READ_TOOLS = array(
		'schema-template-create'       => 'schema-templates-list',
		'schema-template-update'       => 'schema-templates-list',
		'schema-template-delete'       => 'schema-templates-list',
		'schema-template-entry-save'   => 'schema-templates-list',
		'schema-template-entry-delete' => 'schema-templates-list',
		'llms-configure'               => 'ai-visibility-status',
		'brand-sampling-configure'     => 'ai-visibility-status',
	);

	/**
	 * Whether the tool defines the old name (and not the new one): the only tools that need the alias.
	 *
	 * @param Tool $tool The tool.
	 */
	public static function has_alias( Tool $tool ): bool {
		return isset( $tool->input['properties'][ self::LEGACY ] ) && ! isset( $tool->input['properties'][ self::NAME ] );
	}

	/**
	 * The name the tool itself defines, null when it takes neither.
	 *
	 * @param Tool $tool The tool.
	 */
	public static function own_name( Tool $tool ): ?string {
		return match ( true ) {
			isset( $tool->input['properties'][ self::NAME ] ) => self::NAME,
			isset( $tool->input['properties'][ self::LEGACY ] ) => self::LEGACY,
			default => null,
		};
	}

	/**
	 * The arguments with the alias resolved to the name the tool defines, and an issue when both names were sent with different values. Arguments that are not a list of named values, and
	 * tools that take no old name, come back as they are.
	 *
	 * @param Tool  $tool The tool.
	 * @param mixed $args The arguments as they arrived.
	 * @return array{0: mixed, 1: list<Issue>}
	 */
	public static function normalize( Tool $tool, mixed $args ): array {
		if ( ! is_array( $args ) || ! self::has_alias( $tool ) || ! array_key_exists( self::NAME, $args ) ) {
			return array( $args, array() );
		}

		$value = $args[ self::NAME ];

		unset( $args[ self::NAME ] );

		if ( array_key_exists( self::LEGACY, $args ) && $args[ self::LEGACY ] !== $value ) {
			return array(
				$args,
				array( new Issue( self::NAME, 'conflicts_with_' . self::LEGACY, 'expected_fingerprint and expected_revision name the same value; send only expected_fingerprint.' ) ),
			);
		}

		$args[ self::LEGACY ] = $value;

		return array( $args, array() );
	}

	/**
	 * The input schema a client is shown: the old name's property is copied under the new one, and the old name is no longer "required" at the first level (either of the two satisfies it; the
	 * runner enforces that one of them is there).
	 *
	 * @param Tool                 $tool   The tool.
	 * @param array<string, mixed> $schema The schema to present (the canonical one, or its translated or shortened copy).
	 * @return array<string, mixed>
	 */
	public static function advertise( Tool $tool, array $schema ): array {
		if ( ! self::has_alias( $tool ) || ! isset( $schema['properties'][ self::LEGACY ] ) || ! is_array( $schema['properties'][ self::LEGACY ] ) ) {
			return $schema;
		}

		// The new name carries the whole property (limits and help text); the old name stays as a bare property of the same kind, so the list does not say everything twice.
		$old = $schema['properties'][ self::LEGACY ];

		$schema['properties'][ self::NAME ]   = $old;
		$schema['properties'][ self::LEGACY ] = array( 'type' => $old['type'] ?? 'string' );

		if ( isset( $schema['required'] ) && is_array( $schema['required'] ) ) {
			$schema['required'] = array_values( array_diff( $schema['required'], array( self::LEGACY ) ) );

			if ( array() === $schema['required'] ) {
				unset( $schema['required'] );
			}
		}

		return $schema;
	}

	/**
	 * Whether the tool needs the value (it is "required" in the canonical schema).
	 *
	 * @param Tool $tool The tool.
	 */
	public static function is_required( Tool $tool ): bool {
		$name = self::own_name( $tool );

		return null !== $name && in_array( $name, $tool->input['required'] ?? array(), true );
	}

	/**
	 * The read tool whose answer carries the value a tool expects, null when none is found. The tool name is shortened one word at a time and "-get", "-status" and "-list" are tried; the
	 * first READ tool of the catalog that exists wins ("technical-settings-update" asks "technical-settings-get", "local-location-update" asks "local-get").
	 *
	 * @param Tool $tool The tool.
	 */
	public static function read_tool( Tool $tool ): ?string {
		if ( isset( self::READ_TOOLS[ $tool->name ] ) ) {
			return Catalog::find( self::READ_TOOLS[ $tool->name ] )?->tool_name();
		}

		$parts = explode( '-', $tool->name );

		for ( $keep = count( $parts ) - 1; $keep >= 1; $keep-- ) {
			$prefix = implode( '-', array_slice( $parts, 0, $keep ) );

			foreach ( array( 'get', 'status', 'list' ) as $suffix ) {
				$found = Catalog::find( $prefix . '-' . $suffix );

				if ( null !== $found && ! $found->is_write() && $found->name !== $tool->name ) {
					return $found->tool_name();
				}
			}
		}

		return null;
	}
}
