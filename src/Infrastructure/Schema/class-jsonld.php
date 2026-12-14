<?php
/**
 * Safe JSON-LD writer: encodes a list of node arrays into one inline script.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\Schema;

use InvalidArgumentException;
use JsonException;
use RuntimeException;

/**
 * Turns a list of schema node arrays into the JSON text of one "@graph" document and into the one inline script that
 * carries it. It is a syntax and safe encoding step and nothing else: it does not decide whether a node has its minimum
 * fields, whether a reference points at a node of the graph, whether the content is visible on the page or whether the
 * type may be used at all, and it claims nothing about how a search engine treats the result. Those gates belong to the
 * semantic validator that hands its nodes over; this class trusts the list it is given to have passed them.
 *
 * Pure and stateless: no WordPress function, hook, global, setting, file, network, cache or storage, and no static
 * state. Nothing is fetched (the schema.org context is only named), and nothing is echoed, added or removed; script()
 * returns a string for the caller to print.
 *
 * Input contract: a list (keys 0 to n-1) of nodes, each an associative array (at least one key, every key a string) whose
 * values are JSON values written as PHP arrays and scalars only: null, bool, int, finite float, string, and arrays that are
 * either lists or maps with string keys only. Objects are not accepted, whatever they are: an object (a JsonSerializable or
 * Stringable one included) is refused without calling any of its methods, and so is a resource. Values, types, null, numbers
 * and order are kept as given: nothing is cast, de-duplicated, sorted, repaired or HTML-escaped, a float stays a float
 * (2.0 is written 2.0) and the escaping happens once, in the encoder. An empty array value is written as an empty JSON
 * array, because a PHP array cannot stand for an empty object.
 *
 * Depth: the node itself is level 1 and every array inside it one level more; at most 64 levels are accepted. The check
 * stops there, so an array that contains itself through a reference fails with the fixed error instead of looping, and
 * nothing is copied while it runs. It does not limit how many values a graph holds, and an array that shares one nested
 * array many times over is as large as its expansion: the caller builds small graphs.
 *
 * Output: exactly {"@context":"https://schema.org","@graph":[...]} with the slashes escaped, built with fixed flags
 * (JSON_HEX_TAG, JSON_HEX_AMP, JSON_HEX_APOS, JSON_HEX_QUOT, JSON_PRESERVE_ZERO_FRACTION, JSON_THROW_ON_ERROR) and no flag
 * from the caller. Non-ASCII text is written as \uXXXX escapes, so the output is plain ASCII, and the line and paragraph
 * separators cannot appear raw. "<", ">", "&", "'" and '"' inside any key or value are written as hexadecimal escapes, so
 * the payload holds no literal "</script" and no "<!--"; the only closing tag is the one script() writes itself. The
 * decoded payload equals the input list.
 *
 * Errors, all fixed texts that hold nothing of the input, with no previous exception and code 0:
 * - InvalidArgumentException: the list is not a list, or a node is not an array, is an empty array or is a list (the
 *   caller's shape mistake, found before any value is looked at);
 * - RuntimeException: a value cannot be written (an object, a resource, a key that is not a string in a map at any level
 *   a node's own keys included, INF or NAN, invalid UTF-8, more than 64 levels, a self-referencing array). An object that
 *   is a node itself is a node that is not an array, so it is the first kind. Nothing partial or substituted is returned.
 *
 * It uses json_encode() directly rather than wp_json_encode() on purpose: the writer must stay pure PHP, throw on failure
 * and not depend on WordPress, and it must never repair or substitute content, while wp_json_encode() belongs to WordPress
 * and retries a failed encoding on a sanitised copy of the data.
 */
final class JsonLd {

	/**
	 * The context of the document. It is written, never fetched.
	 */
	public const CONTEXT = 'https://schema.org';

	/**
	 * Most levels of arrays accepted inside a node; the node itself is level 1.
	 */
	public const MAX_DEPTH = 64;

	/**
	 * The opening tag of the one script this writer produces.
	 */
	public const SCRIPT_OPEN = '<script type="application/ld+json" class="magnero-seo-schema">';

	/**
	 * The closing tag of that script.
	 */
	public const SCRIPT_CLOSE = '</script>';

	/**
	 * The flags of the encoder: the four hexadecimal escapes that keep the payload from ending or confusing the script, the
	 * zero fraction that keeps a float a float, and an exception instead of a false result. The caller cannot change them.
	 */
	private const FLAGS = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

	/**
	 * The flags to print a decoded document again with wp_json_encode(): the same bytes as the writer's own.
	 */
	public const OUTPUT_FLAGS = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_PRESERVE_ZERO_FRACTION;

	/**
	 * The fixed text of the refusal of a list that is not a list of associative node arrays; it holds nothing of the input.
	 */
	private const INVALID_NODES = 'The JSON-LD nodes must be a list of associative arrays.';

	/**
	 * The fixed text of the failure to write a value; it holds nothing of the input.
	 */
	private const UNWRITABLE = 'The JSON-LD nodes cannot be written as safe JSON.';

	/**
	 * The JSON text of the document for the given nodes, or an empty string when there are none.
	 *
	 * @param array<int|string, mixed> $nodes A list of node arrays (associative arrays of JSON values) from the semantic validator.
	 * @return string The JSON document, or '' for an empty list (never an empty "@graph").
	 * @throws InvalidArgumentException When $nodes is not a list or a node is not an associative array.
	 * @throws RuntimeException When a value cannot be written as JSON (see the class description).
	 */
	public static function encode( array $nodes ): string {
		if ( array() === $nodes ) {
			return '';
		}

		if ( ! array_is_list( $nodes ) ) {
			$error = new InvalidArgumentException( self::INVALID_NODES );

			throw $error;
		}

		foreach ( $nodes as $node ) {
			if ( ! is_array( $node ) || array_is_list( $node ) ) {
				$error = new InvalidArgumentException( self::INVALID_NODES );

				throw $error;
			}
		}

		foreach ( $nodes as $node ) {
			self::check( $node, 1 );
		}

		$document = array(
			'@context' => self::CONTEXT,
			'@graph'   => $nodes,
		);

		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure PHP writer with a throwing, WordPress-free contract; wp_json_encode() depends on WordPress and retries a failed encoding on a sanitised copy instead of throwing.
			$json = json_encode( $document, self::FLAGS );
		} catch ( JsonException ) {
			$error = self::unwritable();

			throw $error;
		}

		return $json;
	}

	/**
	 * The decoded JSON of a script this writer produced, so the caller can print it again through wp_json_encode().
	 *
	 * @param string $markup A script from script() (or a module's own with the same layout), with its trailing newline or without.
	 * @param string $open   The opening tag the markup must start with.
	 * @return mixed The decoded document (objects stay stdClass).
	 * @throws JsonException When the markup is not exactly an opening tag, JSON and the closing tag.
	 */
	public static function data( string $markup, string $open ): mixed {
		$close = self::SCRIPT_CLOSE;

		if ( '' === $open || ! str_starts_with( $markup, $open ) ) {
			throw new JsonException( 'Not a JSON-LD script of this writer.' );
		}

		$rest = substr( $markup, strlen( $open ) );

		if ( str_ends_with( $rest, $close . "\n" ) ) {
			$rest = substr( $rest, 0, -strlen( $close ) - 1 );
		} elseif ( str_ends_with( $rest, $close ) ) {
			$rest = substr( $rest, 0, -strlen( $close ) );
		} else {
			throw new JsonException( 'Not a JSON-LD script of this writer.' );
		}

		// Objects stay stdClass so an empty object stays {}.
		return json_decode( $rest, false, 512, JSON_THROW_ON_ERROR );
	}

	/**
	 * The one inline script that carries the nodes, or an empty string when it is off or there is nothing to write.
	 *
	 * When $enabled is false it returns '' at once: the nodes are not looked at, encoded or validated, so even a malformed or
	 * self-referencing list gives no error. Otherwise an empty list gives '' and a non-empty one gives exactly one
	 * script of type application/ld+json and class magnero-seo-schema followed by a newline.
	 *
	 * @param array<int|string, mixed> $nodes   A list of node arrays; see encode().
	 * @param bool                     $enabled Whether the module that owns the output is on.
	 * @return string The script element and a newline, or ''.
	 * @throws InvalidArgumentException When enabled and $nodes is not a list or a node is not an associative array.
	 * @throws RuntimeException When enabled and a value cannot be written as JSON.
	 */
	public static function script( array $nodes, bool $enabled = true ): string {
		if ( ! $enabled ) {
			return '';
		}

		$json = self::encode( $nodes );

		if ( '' === $json ) {
			return '';
		}

		return self::SCRIPT_OPEN . $json . self::SCRIPT_CLOSE . "\n";
	}

	/**
	 * Refuses everything that is not a plain JSON value, and arrays deeper than the limit.
	 *
	 * Arrays are walked with their own keys and values only. Nothing is called on a value: an object is refused by its
	 * type before any of its methods could run, so nothing can change the data between this check and the encoder.
	 *
	 * @param mixed $value The value to check.
	 * @param int   $depth The level of $value when it is an array; a node is level 1.
	 * @throws RuntimeException When the value is an object, a resource, a non-finite number or an array that is too deep or has a key that is not a string in a map.
	 */
	private static function check( mixed $value, int $depth ): void {
		if ( is_array( $value ) ) {
			if ( $depth > self::MAX_DEPTH ) {
				$error = self::unwritable();

				throw $error;
			}

			$is_list = array_is_list( $value );

			foreach ( $value as $key => $item ) {
				if ( ! $is_list && ! is_string( $key ) ) {
					$error = self::unwritable();

					throw $error;
				}

				self::check( $item, $depth + 1 );
			}

			return;
		}

		if ( is_float( $value ) ) {
			if ( ! is_finite( $value ) ) {
				$error = self::unwritable();

				throw $error;
			}

			return;
		}

		if ( null === $value || is_bool( $value ) || is_int( $value ) || is_string( $value ) ) {
			return;
		}

		$error = self::unwritable();

		throw $error;
	}

	/**
	 * The fixed failure of a value that cannot be written; no previous exception, code 0, nothing of the input.
	 *
	 * @return RuntimeException The exception to throw.
	 */
	private static function unwritable(): RuntimeException {
		return new RuntimeException( self::UNWRITABLE );
	}
}
