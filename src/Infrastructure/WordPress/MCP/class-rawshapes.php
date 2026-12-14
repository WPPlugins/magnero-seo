<?php
/**
 * Remembers, for the request of the MCP server that is being served, which JSON objects of the tool arguments only LOOK like lists once they are PHP arrays.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\MCP;

use MagneroSEO\Domain\MCP\Tool;
use stdClass;

/**
 * The adapter reads the body of a tool call as JSON (objects stay objects) and hands the ability the arguments as PHP arrays. In a PHP array the JSON object {"0": {...}} and the JSON list
 * [{...}] are the same value, and so are {} and []: by the time an ability runs, the difference the client wrote is gone, and a typed schema that asks for a list can no longer tell a list
 * from an object that only has the keys of one. This class keeps that one fact, and nothing else of the body, for the one request that is served: the PLACES (the keys on the way down)
 * of every object of the arguments whose keys are exactly 0, 1, 2 … (or none: the empty object). It never stores or reports a value, a key name that is not on such a place, or any other part of the body.
 *
 * The body is read where the server's own request arrives (the REST dispatch of the server route), before the adapter looks at it, and forgotten again when that dispatch ends. A call is matched
 * to its arguments by the tool name together with a digest of the arguments as the adapter hands them over (the same conversion), else by being the only call of that tool in the body. A call
 * that has no remembered places (an ability called from PHP, a body that was not a tool call, a body that is not JSON) has no provenance: its arguments keep the typed meaning a PHP caller gives
 * them and nothing is said about numeric keys that nobody wrote. A server request whose body could NOT be read (larger than MAX_BODY, nested deeper than MAX_DEPTH, more than MAX_CALLS tool calls)
 * is another matter: the adapter accepts such a body, so its provenance is unknown rather than absent, and the request is marked unverifiable. Nothing here decides, refuses or writes anything:
 * Runner refuses every tool of an unverifiable request (a read as much as a change, after the Guard and before any handler) and hands the places of any other call to the Validator, which judges.
 */
final class RawShapes {

	/**
	 * The largest body that is read, in bytes (a larger one is not read: the request is marked unverifiable).
	 */
	private const MAX_BODY = 2097152;

	/**
	 * The deepest nesting that is read.
	 */
	private const MAX_DEPTH = 32;

	/**
	 * The most tool calls of one body that are remembered.
	 */
	private const MAX_CALLS = 64;

	/**
	 * The calls of the body being served: the tool name, the digest of the arguments and the places.
	 *
	 * @var list<array{tool: string, digest: string, places: array<string, true>}>
	 */
	private array $calls = array();

	/**
	 * Whether the body of the request being served could NOT be read for its shapes although the adapter may accept it: larger than this class looks at, nested deeper than it reads, or with more
	 * tool calls than it remembers. The request is then a server request whose provenance is unknown, which is not the same as a PHP caller that has none: every tool of such a request is refused
	 * (Runner), a read as much as a change, whatever the arguments look like.
	 *
	 * @var bool
	 */
	private bool $unverifiable = false;

	/**
	 * Reads the places of the tool calls of a request body. A body that is not JSON or holds no tool call leaves nothing remembered (the adapter refuses a body that is not JSON itself); a body that
	 * is too large, too deeply nested or holds too many calls to be read leaves the request marked as unverifiable.
	 *
	 * @param string $body The raw body of the request.
	 */
	public function capture( #[\SensitiveParameter] string $body ): void {
		$this->calls        = array();
		$this->unverifiable = false;

		if ( '' === $body ) {
			return;
		}

		if ( strlen( $body ) > self::MAX_BODY ) {
			$this->unverifiable = true;

			return;
		}

		$decoded = json_decode( $body, false, self::MAX_DEPTH );

		if ( null === $decoded && JSON_ERROR_NONE !== json_last_error() ) {
			$this->unverifiable = JSON_ERROR_DEPTH === json_last_error();

			return;
		}

		foreach ( is_array( $decoded ) ? $decoded : array( $decoded ) as $message ) {
			if ( count( $this->calls ) >= self::MAX_CALLS ) {
				$this->unverifiable = true;

				return;
			}

			$call = self::call_of( $message );

			if ( null !== $call ) {
				$this->calls[] = $call;
			}
		}
	}

	/**
	 * Forgets everything that was remembered.
	 */
	public function forget(): void {
		$this->calls        = array();
		$this->unverifiable = false;
	}

	/**
	 * Whether the shapes of the request being served could not be read (see the property): true only between the capture of such a body and the end of that dispatch.
	 */
	public function unverifiable(): bool {
		return $this->unverifiable;
	}

	/**
	 * The places of the arguments of a call whose JSON was an object with the keys of a list, as the Validator takes them: a place is the keys on the way down joined with the unit separator.
	 * Empty when nothing is remembered for the call.
	 *
	 * @param Tool  $tool The tool.
	 * @param mixed $args The arguments the ability was given.
	 * @return array<string, true>
	 */
	public function places_for( Tool $tool, mixed $args ): array {
		if ( array() === $this->calls || ! is_array( $args ) ) {
			return array();
		}

		$digest = self::digest( $args );
		$named  = array_values( array_filter( $this->calls, static fn ( array $call ): bool => $call['tool'] === $tool->tool_name() ) );

		// Calls whose arguments are the same PHP value share their places, the strictest of them: when a body holds a correct list and an object with the keys of that list as two calls of the
		// same tool, nothing can tell which one the ability is serving, and the call is judged as the object (the refusal is the safe side; the correct call is sent again alone).
		$same   = array_values( array_filter( $named, static fn ( array $call ): bool => $call['digest'] === $digest ) );
		$places = array();

		foreach ( $same as $call ) {
			$places += $call['places'];
		}

		if ( array() !== $same ) {
			return $places;
		}

		// The arguments reached the ability changed in a way this class does not know (another filter of the adapter): the only call of the tool in the body is still the one.
		return 1 === count( $named ) ? $named[0]['places'] : array();
	}

	/**
	 * The key of a place for a list of keys.
	 *
	 * @param array<int, string|int> $trail The keys on the way down.
	 */
	public static function place( array $trail ): string {
		return implode( "\x1f", array_map( 'strval', $trail ) );
	}

	/**
	 * The remembered call of one decoded message, null when the message is no tool call with arguments.
	 *
	 * @param mixed $message One decoded message of the body.
	 * @return array{tool: string, digest: string, places: array<string, true>}|null
	 */
	private static function call_of( mixed $message ): ?array {
		if ( ! $message instanceof stdClass || 'tools/call' !== ( $message->method ?? null ) || ! ( $message->params ?? null ) instanceof stdClass ) {
			return null;
		}

		$params = $message->params;
		$name   = $params->name ?? null;
		$args   = $params->arguments ?? null;

		if ( ! is_string( $name ) || ! $args instanceof stdClass ) {
			return null;
		}

		$places = array();

		self::walk( $args, array(), $places );

		return array(
			'tool'   => $name,
			'digest' => self::digest( self::plain( $args ) ),
			'places' => $places,
		);
	}

	/**
	 * Collects the places of the objects that only look like lists.
	 *
	 * @param mixed                  $value  A decoded JSON value.
	 * @param array<int, string|int> $trail  The keys on the way down.
	 * @param array<string, true>    $places What is collected.
	 */
	private static function walk( mixed $value, array $trail, array &$places ): void {
		if ( count( $trail ) > self::MAX_DEPTH ) {
			return;
		}

		if ( $value instanceof stdClass ) {
			$vars = get_object_vars( $value );

			if ( array_keys( $vars ) === ( array() === $vars ? array() : range( 0, count( $vars ) - 1 ) ) ) {
				$places[ self::place( $trail ) ] = true;
			}

			foreach ( $vars as $key => $item ) {
				self::walk( $item, array( ...$trail, (string) $key ), $places );
			}

			return;
		}

		if ( is_array( $value ) ) {
			foreach ( $value as $index => $item ) {
				self::walk( $item, array( ...$trail, (string) $index ), $places );
			}
		}
	}

	/**
	 * The arguments as the adapter hands them to an ability: objects become arrays, lists stay lists (the adapter's own conversion).
	 *
	 * @param mixed $value A decoded JSON value.
	 */
	private static function plain( mixed $value ): mixed {
		if ( $value instanceof stdClass ) {
			$out = array();

			foreach ( get_object_vars( $value ) as $key => $item ) {
				$out[ $key ] = self::plain( $item );
			}

			return $out;
		}

		return is_array( $value ) ? array_map( array( self::class, 'plain' ), $value ) : $value;
	}

	/**
	 * A digest of arguments: it says whether two argument values are the same value, and reveals nothing of it.
	 *
	 * @param mixed $args The arguments.
	 */
	private static function digest( mixed $args ): string {
		return hash( 'sha256', self::canonical( $args ) );
	}

	/**
	 * A text that is the same for two values exactly when they are the same typed value (an integer is not a float or a text, a key keeps its kind and its order): the arguments are read back from
	 * JSON, so only arrays, texts, numbers, flags and null occur. It is a plain walk, so no value ever goes through a serialiser.
	 *
	 * @param mixed $value The value.
	 */
	private static function canonical( mixed $value ): string {
		if ( is_array( $value ) ) {
			$parts = array();

			foreach ( $value as $key => $item ) {
				$parts[] = ( is_int( $key ) ? 'i' . $key : 's' . strlen( $key ) . ':' . $key ) . '=' . self::canonical( $item );
			}

			return 'a' . count( $parts ) . '[' . implode( ',', $parts ) . ']';
		}

		return match ( true ) {
			is_int( $value ) => 'i' . $value,
			is_float( $value ) => 'f' . sprintf( '%.17g', $value ),
			is_bool( $value ) => $value ? 'b1' : 'b0',
			is_string( $value ) => 's' . strlen( $value ) . ':' . $value,
			default => 'n',
		};
	}
}
