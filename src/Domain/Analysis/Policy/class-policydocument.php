<?php
/**
 * The stored analysis policy: a strict, versioned, bounded document, and the validation of a change to it.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis\Policy;

use MagneroSEO\Domain\Analysis\Document;
use MagneroSEO\Domain\Analysis\RuleCatalog;

/**
 * ANA-04. What an administrator chose, and only that: the rules whose state or weight differs from the catalog, the way the text is chosen and whether a save asks for a
 * new analysis. Stored as {"v":1,"rev":3,"rm":"rendered","au":true,"r":{"keyword_in_title":{"e":false},"content_length":{"w":12}}}: "rev" is the revision (it grows by one
 * with every change that really changes something, and is what a writer must name to change the document), "e" and "w" are only present for what differs from the default.
 *
 * Reading is strict and fail-closed: a document of a later format, an id that is not a rule of this build, a weight that is not a whole number from 0 to 100, a flag that is
 * not a boolean or any key this class does not write makes the document "invalid" or "newer", and neither is ever overwritten or silently read as the defaults by a writer
 * (see PolicyStore). A bundle of changes is checked as a whole before anything is written: one unknown id, one duplicate, one malformed value refuses all of it.
 *
 * Only the rules that carry weight by default can be changed. The hints (weight 0 in the catalog: the keyphrase hint, the scope notes) are not part of the score and not
 * configurable.
 */
final class PolicyDocument {

	public const FORMAT = 1;

	/**
	 * The largest revision (the counter stops here and refuses further changes instead of wrapping).
	 */
	public const MAX_REVISION = 2000000000;

	public const ERROR_TYPE      = 'invalid_type';
	public const ERROR_KEYS      = 'unknown_key';
	public const ERROR_UNKNOWN   = 'unknown_rule';
	public const ERROR_FIXED     = 'not_configurable';
	public const ERROR_DUPLICATE = 'duplicate_rule';
	public const ERROR_ENABLED   = 'invalid_enabled';
	public const ERROR_WEIGHT    = 'invalid_weight';
	public const ERROR_MODE      = 'invalid_mode';
	public const ERROR_AUTO      = 'invalid_auto';
	public const ERROR_REVISION  = 'revision_exhausted';
	public const ERROR_NOTHING   = 'nothing_given';
	public const ERROR_TOO_MANY  = 'too_many';

	/**
	 * The keys of the stored document.
	 */
	private const KEYS = array( 'v', 'rev', 'rm', 'au', 'r' );

	/**
	 * Creates the value; blank(), from_document() and plan() are the way in.
	 *
	 * @param int                                                $revision    The revision, 0 for the document that was never stored.
	 * @param array<string, array{enabled?: bool, weight?: int}> $overrides   What differs from the catalog, by rule id, in catalog order.
	 * @param string                                             $render_mode One of EffectivePolicy::RENDER_MODES.
	 * @param bool                                               $auto        Whether a save asks for a new analysis.
	 */
	private function __construct(
		public readonly int $revision,
		public readonly array $overrides,
		public readonly string $render_mode,
		public readonly bool $auto,
	) {
	}

	/**
	 * The document of a site that changed nothing (revision 0: it was never stored). The automatic analysis after a save is OFF: it renders and analyses pages in the
	 * background, so it is something an administrator opts into, never a default.
	 */
	public static function blank(): self {
		return new self( 0, array(), EffectivePolicy::RENDER_RENDERED, false );
	}

	/**
	 * What a stored value is: Document::ABSENT, CURRENT, NEWER or INVALID (a document of this format that this class would not have written is invalid).
	 *
	 * @param mixed $raw Stored value, null when absent.
	 */
	public static function state( mixed $raw ): string {
		$document = Document::decode( $raw, self::FORMAT );

		if ( Document::CURRENT !== $document['state'] ) {
			return $document['state'];
		}

		return null === self::from_document( $raw ) ? Document::INVALID : Document::CURRENT;
	}

	/**
	 * The document of a stored value, or null when the value is not exactly a document this class wrote.
	 *
	 * @param mixed $raw Stored value, null when absent.
	 */
	public static function from_document( mixed $raw ): ?self {
		$document = Document::decode( $raw, self::FORMAT );

		if ( Document::CURRENT !== $document['state'] ) {
			return null;
		}

		$data = $document['data'];

		if ( array() !== array_diff( array_keys( $data ), self::KEYS ) ) {
			return null;
		}

		$revision = Document::int( $data['rev'] ?? null, 1, self::MAX_REVISION );
		$mode     = $data['rm'] ?? null;
		$auto     = $data['au'] ?? null;
		$rules    = $data['r'] ?? null;

		if ( null === $revision || ! is_string( $mode ) || ! in_array( $mode, EffectivePolicy::RENDER_MODES, true ) || ! is_bool( $auto ) || ! is_array( $rules ) ) {
			return null;
		}

		if ( array() !== $rules && array_is_list( $rules ) ) {
			return null;
		}

		$overrides = self::read_overrides( $rules );

		return null === $overrides ? null : new self( $revision, $overrides, $mode, $auto );
	}

	/**
	 * The stored text of the document, or null when it cannot be encoded (a blank document is never stored).
	 */
	public function to_document(): ?string {
		if ( $this->revision < 1 ) {
			return null;
		}

		$rules = array();

		foreach ( $this->overrides as $id => $change ) {
			$entry = array();

			if ( array_key_exists( 'enabled', $change ) ) {
				$entry['e'] = $change['enabled'];
			}

			if ( array_key_exists( 'weight', $change ) ) {
				$entry['w'] = $change['weight'];
			}

			$rules[ $id ] = $entry;
		}

		return Document::encode(
			array(
				'v'   => self::FORMAT,
				'rev' => $this->revision,
				'rm'  => $this->render_mode,
				'au'  => $this->auto,
				'r'   => $rules,
			)
		);
	}

	/**
	 * The complete policy this document means.
	 */
	public function effective(): EffectivePolicy {
		return EffectivePolicy::build( $this->overrides, $this->render_mode, $this->auto, $this->revision );
	}

	/**
	 * Plans a change: checks the whole bundle and gives the document that results, without writing anything.
	 *
	 * @param self|null $current     The document that is stored now, null when there is none.
	 * @param mixed     $rules       A list of {rule, enabled?, weight?} (at least one of the two settings in each); null for none.
	 * @param bool      $reset       Whether to start from the defaults (every rule, the render mode and the flag) before the changes apply.
	 * @param mixed     $render_mode The way the text is chosen, null to keep it.
	 * @param mixed     $auto        Whether a save asks for a new analysis, null to keep it.
	 * @return array{ok: bool, errors: array<string, string>, document: self|null, changed: list<string>} On success the document (the same one when nothing changes, else with the next revision) and what changed (rule ids, "render_mode", "auto"); on refusal the code of every refused field and no document.
	 */
	public static function plan( ?self $current, mixed $rules, bool $reset, mixed $render_mode, mixed $auto ): array {
		$base   = $current ?? self::blank();
		$errors = array();
		$edits  = self::edits( $rules, $errors );

		if ( null !== $render_mode && ( ! is_string( $render_mode ) || ! in_array( $render_mode, EffectivePolicy::RENDER_MODES, true ) ) ) {
			$errors['render_mode'] = self::ERROR_MODE;
		}

		if ( null !== $auto && ! is_bool( $auto ) ) {
			$errors['auto'] = self::ERROR_AUTO;
		}

		if ( array() !== $errors ) {
			return array(
				'ok'       => false,
				'errors'   => $errors,
				'document' => null,
				'changed'  => array(),
			);
		}

		$overrides = $reset ? array() : $base->overrides;

		foreach ( $edits as $id => $change ) {
			$overrides[ $id ] = array_merge( $overrides[ $id ] ?? array(), $change );
		}

		$overrides = self::normalised( $overrides );
		$mode      = is_string( $render_mode ) ? $render_mode : ( $reset ? EffectivePolicy::RENDER_RENDERED : $base->render_mode );
		$flag      = is_bool( $auto ) ? $auto : ( $reset ? false : $base->auto );
		$changed   = self::difference( $base, $overrides, $mode, $flag );

		if ( array() === $changed ) {
			return array(
				'ok'       => true,
				'errors'   => array(),
				'document' => $base,
				'changed'  => array(),
			);
		}

		if ( $base->revision >= self::MAX_REVISION ) {
			return array(
				'ok'       => false,
				'errors'   => array( 'revision' => self::ERROR_REVISION ),
				'document' => null,
				'changed'  => array(),
			);
		}

		return array(
			'ok'       => true,
			'errors'   => array(),
			'document' => new self( $base->revision + 1, $overrides, $mode, $flag ),
			'changed'  => $changed,
		);
	}

	/**
	 * The rules that can be configured: the ones that weigh something in the catalog.
	 *
	 * @return list<string>
	 */
	public static function configurable(): array {
		return array_values( array_filter( RuleCatalog::ids(), static fn ( string $id ): bool => RuleCatalog::weight( $id ) > 0 ) );
	}

	/**
	 * The overrides of a stored "r" value, or null when anything in it is not exactly what this class writes.
	 *
	 * @param array<array-key, mixed> $rules The decoded value.
	 * @return array<string, array{enabled?: bool, weight?: int}>|null
	 */
	private static function read_overrides( array $rules ): ?array {
		$overrides = array();
		$allowed   = array_flip( self::configurable() );

		foreach ( $rules as $id => $entry ) {
			if ( ! is_string( $id ) || ! isset( $allowed[ $id ] ) || ! is_array( $entry ) || array() === $entry || array() !== array_diff( array_keys( $entry ), array( 'e', 'w' ) ) ) {
				return null;
			}

			$change = array();

			if ( array_key_exists( 'e', $entry ) ) {
				if ( ! is_bool( $entry['e'] ) ) {
					return null;
				}

				$change['enabled'] = $entry['e'];
			}

			if ( array_key_exists( 'w', $entry ) ) {
				$weight = Document::int( $entry['w'], 0, 100 );

				if ( null === $weight ) {
					return null;
				}

				$change['weight'] = $weight;
			}

			$overrides[ $id ] = $change;
		}

		return self::ordered( $overrides );
	}

	/**
	 * The edits of a bundle, checked: by rule id, each with only the settings that were given. Every refusal is recorded by its field.
	 *
	 * @param mixed                 $rules  The bundle as given.
	 * @param array<string, string> $errors The refusals so far, added to.
	 * @return array<string, array{enabled?: bool, weight?: int}>
	 */
	private static function edits( mixed $rules, array &$errors ): array {
		if ( null === $rules ) {
			return array();
		}

		if ( ! is_array( $rules ) || ! array_is_list( $rules ) ) {
			$errors['rules'] = self::ERROR_TYPE;

			return array();
		}

		if ( count( $rules ) > count( RuleCatalog::ids() ) ) {
			$errors['rules'] = self::ERROR_TOO_MANY;

			return array();
		}

		$allowed = array_flip( self::configurable() );
		$edits   = array();

		foreach ( $rules as $position => $entry ) {
			$field = 'rules.' . $position;

			if ( ! is_array( $entry ) ) {
				$errors[ $field ] = self::ERROR_TYPE;

				continue;
			}

			if ( array() !== array_diff( array_keys( $entry ), array( 'rule', 'enabled', 'weight' ) ) ) {
				$errors[ $field ] = self::ERROR_KEYS;

				continue;
			}

			$id = $entry['rule'] ?? null;

			if ( ! is_string( $id ) || ! RuleCatalog::has( $id ) ) {
				$errors[ $field ] = self::ERROR_UNKNOWN;

				continue;
			}

			if ( ! isset( $allowed[ $id ] ) ) {
				$errors[ $field ] = self::ERROR_FIXED;

				continue;
			}

			if ( isset( $edits[ $id ] ) ) {
				$errors[ $field ] = self::ERROR_DUPLICATE;

				continue;
			}

			$edit = array();

			if ( array_key_exists( 'enabled', $entry ) ) {
				if ( ! is_bool( $entry['enabled'] ) ) {
					$errors[ $field . '.enabled' ] = self::ERROR_ENABLED;

					continue;
				}

				$edit['enabled'] = $entry['enabled'];
			}

			if ( array_key_exists( 'weight', $entry ) ) {
				if ( ! is_int( $entry['weight'] ) || $entry['weight'] < 0 || $entry['weight'] > 100 ) {
					$errors[ $field . '.weight' ] = self::ERROR_WEIGHT;

					continue;
				}

				$edit['weight'] = $entry['weight'];
			}

			if ( array() === $edit ) {
				$errors[ $field ] = self::ERROR_NOTHING;

				continue;
			}

			$edits[ $id ] = $edit;
		}

		return $edits;
	}

	/**
	 * The overrides without what equals the default (an enabled rule, the catalog weight), in catalog order.
	 *
	 * @param array<string, array{enabled?: bool, weight?: int}> $overrides The overrides.
	 * @return array<string, array{enabled?: bool, weight?: int}>
	 */
	private static function normalised( array $overrides ): array {
		$kept = array();

		foreach ( $overrides as $id => $change ) {
			if ( ( $change['enabled'] ?? true ) ) {
				unset( $change['enabled'] );
			}

			if ( isset( $change['weight'] ) && RuleCatalog::weight( $id ) === $change['weight'] ) {
				unset( $change['weight'] );
			}

			if ( array() !== $change ) {
				$kept[ $id ] = $change;
			}
		}

		return self::ordered( $kept );
	}

	/**
	 * The overrides in catalog order.
	 *
	 * @param array<string, array{enabled?: bool, weight?: int}> $overrides The overrides.
	 * @return array<string, array{enabled?: bool, weight?: int}>
	 */
	private static function ordered( array $overrides ): array {
		$ordered = array();

		foreach ( RuleCatalog::ids() as $id ) {
			if ( isset( $overrides[ $id ] ) ) {
				$ordered[ $id ] = $overrides[ $id ];
			}
		}

		return $ordered;
	}

	/**
	 * What differs between the document that is stored and the one a plan would store: the ids of the rules whose state or weight differs, and "render_mode" and "auto".
	 *
	 * @param self                                               $base      The document that is stored now.
	 * @param array<string, array{enabled?: bool, weight?: int}> $overrides The new overrides.
	 * @param string                                             $mode      The new render mode.
	 * @param bool                                               $auto      The new flag.
	 * @return list<string>
	 */
	private static function difference( self $base, array $overrides, string $mode, bool $auto ): array {
		$old     = $base->effective()->rules();
		$new     = EffectivePolicy::build( $overrides, $mode, $auto, 1 )->rules();
		$changed = array();

		foreach ( $new as $id => $rule ) {
			if ( $old[ $id ] !== $rule ) {
				$changed[] = $id;
			}
		}

		if ( $base->render_mode !== $mode ) {
			$changed[] = 'render_mode';
		}

		if ( $base->auto !== $auto ) {
			$changed[] = 'auto';
		}

		return $changed;
	}
}
