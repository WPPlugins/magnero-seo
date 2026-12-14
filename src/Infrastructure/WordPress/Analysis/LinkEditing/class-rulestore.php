<?php
/**
 * The stored link rules: read, and changed only by compare-and-swap.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis\LinkEditing;

use Closure;
use MagneroSEO\Domain\Analysis\Document;
use MagneroSEO\Domain\Analysis\LinkEditing\Code;
use MagneroSEO\Domain\Analysis\LinkEditing\RuleSet;
use MagneroSEO\Infrastructure\WordPress\Analysis\OptionDocuments;

/**
 * The one option that holds the automatic link rules and their site-wide settings (a non-autoloaded, versioned JSON text), changed the same way as the ledger:
 * a compare-and-swap on the exact stored text, with the callback seeing the fresh set. A set of a newer version or a damaged one is never read and never replaced.
 */
final class RuleStore {

	public const APPLIED   = 'applied';
	public const UNCHANGED = 'unchanged';
	public const REFUSED   = 'refused';
	public const CONFLICT  = 'conflict';
	public const BLOCKED   = 'blocked';

	/**
	 * Creates the store.
	 *
	 * @param OptionDocuments $options Option documents.
	 * @param string          $option  Option name (from LinkEditNames).
	 */
	public function __construct( private readonly OptionDocuments $options, private readonly string $option ) {
	}

	/**
	 * The rule set as stored (fresh from the database), null when it is of a newer version or damaged.
	 */
	public function read(): ?RuleSet {
		return RuleSet::from_document( $this->options->read( $this->option ) );
	}

	/**
	 * The rule set as stored, read through the WordPress option cache for front-end output; null when it is of a newer version or damaged.
	 */
	public function read_cached(): ?RuleSet {
		$raw = get_option( $this->option, null );

		if ( null === $raw ) {
			return RuleSet::from_document( null );
		}

		if ( ! is_string( $raw ) ) {
			return null;
		}

		return RuleSet::from_document( $raw );
	}

	/**
	 * What the stored rule set is (a Document constant).
	 */
	public function state(): string {
		return Document::decode( $this->options->read( $this->option ), RuleSet::VERSION )['state'];
	}

	/**
	 * Changes the rule set.
	 *
	 * @param Closure $change Receives the fresh RuleSet and returns the new one, null for no change, or a Code word to refuse; it may run more than once, so it must have no effect of its own.
	 * @return array{status: string, rules: RuleSet|null, code: string} APPLIED (the new set), UNCHANGED (the current one), REFUSED (the word), CONFLICT or BLOCKED (the stored set is not this build's to change).
	 *
	 * @phpstan-param Closure(RuleSet): (RuleSet|string|null) $change
	 */
	public function update( Closure $change ): array {
		$result  = null;
		$code    = '';
		$current = null;

		$status = $this->options->update(
			$this->option,
			static function ( ?string $raw ) use ( $change, &$result, &$code, &$current ): string|false|null {
				$rules   = RuleSet::from_document( $raw );
				$result  = null;
				$current = $rules;

				if ( null === $rules ) {
					$code = Code::RULES_BLOCKED;

					return false;
				}

				$next = $change( $rules );

				if ( is_string( $next ) ) {
					$code = $next;

					return false;
				}

				if ( null === $next ) {
					return null;
				}

				$text = $next->to_document();

				if ( null === $text ) {
					$code = Code::RULES_FULL;

					return false;
				}

				$result = $next;

				return $text;
			}
		);

		if ( OptionDocuments::APPLIED === $status ) {
			return $this->answer( self::APPLIED, $result, '' );
		}

		if ( OptionDocuments::UNCHANGED === $status ) {
			return $this->answer( self::UNCHANGED, $current, '' );
		}

		if ( OptionDocuments::REFUSED === $status ) {
			return $this->answer( null === $current ? self::BLOCKED : self::REFUSED, $current, '' === $code ? Code::STORE_FAILED : $code );
		}

		return $this->answer( self::CONFLICT, null, Code::BUSY );
	}

	/**
	 * The answer of an update.
	 *
	 * @param string       $status One of the status constants.
	 * @param RuleSet|null $rules  The set the answer is about.
	 * @param string       $code   A Code word, empty for none.
	 * @return array{status: string, rules: RuleSet|null, code: string}
	 */
	private function answer( string $status, ?RuleSet $rules, string $code ): array {
		return array(
			'status' => $status,
			'rules'  => $rules,
			'code'   => $code,
		);
	}
}
