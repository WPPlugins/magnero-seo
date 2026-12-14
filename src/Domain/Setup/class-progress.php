<?php
/**
 * The progress of the setup guide: the versioned document that makes the guide resumable.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Setup;

use InvalidArgumentException;
use MagneroSEO\Domain\CustomFields\Variables;
use MagneroSEO\Domain\SettingsSchema;
use MagneroSEO\Domain\TemplateEngine;
use MagneroSEO\Domain\Text;

/**
 * The progress of the setup guide (the option "magneroseo_setup_state"): for each of the three steps whether it is still to do, answered, skipped or applied;
 * the answers that wait for the review (the draft, a map of settings to already validated values, where null puts a setting back to its default); who started the guide, what was applied and when,
 * and whether it was finished. A pure value, no WordPress call; the store decodes, encodes and writes it.
 *
 * What a state word means, and what the screen must therefore say:
 *  - "pending": the step was never answered or skipped;
 *  - "saved": the step was answered and the answers wait in the draft; nothing of them is in the settings yet;
 *  - "skipped": the step was passed over on purpose, and nothing of it will be applied;
 *  - "applied": the answers of the step were written to the settings by the review.
 * The guide is "finished" only after the review wrote the answers (how "applied") or after the owner finished without a change (how "unchanged");
 * a finished guide takes no further answer until it is restarted. Restarting forgets the progress and the draft, and never touches the settings or
 * any other SEO data.
 *
 * The stored document is canonical and strict (exactly its keys, every value of its type); a draft may only hold settings of the steps that are
 * "saved", each in the exact form the settings schema would store it. A newer or damaged document is read as an unstarted guide and is never
 * overwritten (inspect() tells which it is). The revision counts the writes: every form carries the revision it was printed from, and a write
 * against another revision is refused as stale, so a second tab cannot silently overwrite the first.
 */
final class Progress {

	/**
	 * The format of the document.
	 */
	public const VERSION = 1;

	public const DOC_ABSENT  = 'absent';
	public const DOC_CURRENT = 'current';
	public const DOC_NEWER   = 'newer';
	public const DOC_INVALID = 'invalid';

	public const PENDING = 'pending';
	public const SAVED   = 'saved';
	public const SKIPPED = 'skipped';
	public const APPLIED = 'applied';

	public const HOW_APPLIED   = 'applied';
	public const HOW_UNCHANGED = 'unchanged';

	/**
	 * The most settings an "applied" record lists; the guide has fewer settings than this.
	 */
	private const MAX_FIELDS = 32;

	/**
	 * The keys of the stored document.
	 */
	private const KEYS = array( 'version', 'revision', 'steps', 'draft', 'started', 'applied', 'completed', 'restarts' );

	/**
	 * Creates the progress from values that are already canonical.
	 *
	 * @param int                                                   $revision  How many times the progress was written; 0 for none stored.
	 * @param array<string, array{state: string, at: int, by: int}> $steps     The state of each step that answers settings.
	 * @param array<string, mixed>                                  $draft     The answers that wait for the review.
	 * @param array{at: int, by: int}|null                          $started   When and by whom the guide was started.
	 * @param array{at: int, by: int, fields: list<string>}|null    $applied   What the review applied.
	 * @param array{at: int, by: int, how: string}|null             $completed When, by whom and how the guide was finished.
	 * @param int                                                   $restarts  How many times the guide was restarted.
	 */
	private function __construct(
		private readonly int $revision,
		private readonly array $steps,
		private readonly array $draft,
		private readonly ?array $started,
		private readonly ?array $applied,
		private readonly ?array $completed,
		private readonly int $restarts,
	) {
	}

	/**
	 * The progress of a guide that was never started: every step pending, nothing waiting.
	 */
	public static function fresh(): self {
		return new self( 0, self::pending_steps(), array(), null, null, null, 0 );
	}

	/**
	 * What a stored document is and the progress it gives: the absent one and a newer or damaged one give the fresh guide (and are reported as
	 * such, so that nothing is written over them); only a current, strictly valid document is honoured.
	 *
	 * @param mixed $document The decoded stored document; null when nothing is stored.
	 * @return array{state: string, progress: self}
	 */
	public static function inspect( mixed $document ): array {
		if ( null === $document ) {
			return self::result( self::DOC_ABSENT );
		}

		$version = is_array( $document ) ? ( $document['version'] ?? null ) : null;

		if ( ! is_array( $document ) || ! is_int( $version ) || $version < 1 ) {
			return self::result( self::DOC_INVALID );
		}

		if ( $version > self::VERSION ) {
			return self::result( self::DOC_NEWER );
		}

		$keys     = array_keys( $document );
		$expected = self::KEYS;

		sort( $keys );
		sort( $expected );

		$parsed = $keys === $expected ? self::parse( $document ) : null;

		return null === $parsed ? self::result( self::DOC_INVALID ) : array(
			'state'    => self::DOC_CURRENT,
			'progress' => $parsed,
		);
	}

	/**
	 * Reads a document whose keys are exactly the expected ones.
	 *
	 * @param array<array-key, mixed> $document The decoded document.
	 */
	private static function parse( array $document ): ?self {
		$revision = $document['revision'];
		$restarts = $document['restarts'];
		$steps    = self::read_steps( $document['steps'] );
		$draft    = self::read_draft( $document['draft'], $steps );
		$started  = self::read_event( $document['started'], array( 'at', 'by' ) );
		$applied  = self::read_event( $document['applied'], array( 'at', 'by', 'fields' ) );
		$done     = self::read_event( $document['completed'], array( 'at', 'by', 'how' ) );

		if ( ! is_int( $revision ) || $revision < 1 || ! is_int( $restarts ) || $restarts < 0 || null === $steps || null === $draft || false === $started || false === $applied || false === $done ) {
			return null;
		}

		if ( null !== $applied && ! self::valid_fields( $applied['fields'] ) ) {
			return null;
		}

		if ( null !== $done && ! in_array( $done['how'], array( self::HOW_APPLIED, self::HOW_UNCHANGED ), true ) ) {
			return null;
		}

		return new self(
			$revision,
			$steps,
			$draft,
			null === $started ? null : self::event( (int) $started['at'], (int) $started['by'] ),
			null === $applied ? null : array(
				'at'     => (int) $applied['at'],
				'by'     => (int) $applied['by'],
				'fields' => array_values( array_map( 'strval', (array) $applied['fields'] ) ),
			),
			null === $done ? null : array(
				'at'  => (int) $done['at'],
				'by'  => (int) $done['by'],
				'how' => (string) $done['how'],
			),
			$restarts
		);
	}

	/**
	 * The three steps of a stored document, or null when they are not exactly the steps of the guide with a valid state each.
	 *
	 * @param mixed $stored The stored steps.
	 * @return array<string, array{state: string, at: int, by: int}>|null
	 */
	private static function read_steps( mixed $stored ): ?array {
		if ( ! is_array( $stored ) ) {
			return null;
		}

		$ids      = array_keys( $stored );
		$expected = Steps::data_steps();

		sort( $ids );
		sort( $expected );

		if ( $ids !== $expected ) {
			return null;
		}

		$steps = array();

		foreach ( Steps::data_steps() as $id ) {
			$step = $stored[ $id ];

			if ( ! is_array( $step ) || array( 'state', 'at', 'by' ) !== array_keys( $step ) || ! in_array( $step['state'], array( self::PENDING, self::SAVED, self::SKIPPED, self::APPLIED ), true ) ) {
				return null;
			}

			if ( ! is_int( $step['at'] ) || ! is_int( $step['by'] ) || $step['at'] < 0 || $step['by'] < 0 ) {
				return null;
			}

			$steps[ $id ] = array(
				'state' => (string) $step['state'],
				'at'    => $step['at'],
				'by'    => $step['by'],
			);
		}

		return $steps;
	}

	/**
	 * The draft of a stored document: only settings of steps that are "saved", each exactly as the settings schema stores it. Null when it is not.
	 *
	 * @param mixed                                                      $stored The stored draft.
	 * @param array<string, array{state: string, at: int, by: int}>|null $steps  The steps of the document.
	 * @return array<string, mixed>|null
	 */
	private static function read_draft( mixed $stored, ?array $steps ): ?array {
		if ( null === $steps || ! is_array( $stored ) || ( array() !== $stored && array_is_list( $stored ) ) ) {
			return null;
		}

		$draft = array();

		foreach ( $stored as $field => $value ) {
			$step = is_string( $field ) ? Steps::step_of( $field ) : null;

			if ( null === $step || self::SAVED !== $steps[ $step ]['state'] || ! self::stored_exactly( $field, $value ) ) {
				return null;
			}

			$draft[ $field ] = $value;
		}

		return $draft;
	}

	/**
	 * Whether the settings schema takes the value for the setting as it is, without changing it (null, the reset to the default, included).
	 *
	 * @param string $field The setting key.
	 * @param mixed  $value The value.
	 */
	private static function stored_exactly( string $field, mixed $value ): bool {
		$parsed = SettingsSchema::parse( array( $field => $value ), null, null );

		if ( array() === $parsed['issues'] ) {
			return array_key_exists( $field, $parsed['patch'] ) && $parsed['patch'][ $field ] === $value;
		}

		// A template field saved while ACF mappings exist carries {acf_*} tokens that SettingsSchema::parse() without a settings basis cannot see; Guide::apply() re-validates them against the live settings.
		if ( 1 === count( $parsed['issues'] ) && 'unknown_token' === $parsed['issues'][0]->code && is_string( $value ) && Text::plain( $value ) === $value ) {
			$unknown = TemplateEngine::unknown_tokens( $value );

			if ( array() !== $unknown ) {
				foreach ( $unknown as $token ) {
					if ( ! Variables::is_name( $token ) ) {
						return false;
					}
				}

				return true;
			}
		}

		return false;
	}

	/**
	 * An event of a stored document: null when there was none, the values when it has exactly the keys asked for and whole non-negative numbers for at
	 * and by, false when it is anything else.
	 *
	 * @param mixed    $stored The stored value.
	 * @param string[] $keys   The keys it must have, in order.
	 * @return array<string, mixed>|null|false
	 */
	private static function read_event( mixed $stored, array $keys ): array|null|false {
		if ( null === $stored ) {
			return null;
		}

		if ( ! is_array( $stored ) || array_keys( $stored ) !== $keys || ! is_int( $stored['at'] ) || ! is_int( $stored['by'] ) || $stored['at'] < 0 || $stored['by'] < 0 ) {
			return false;
		}

		return $stored;
	}

	/**
	 * Whether a stored list of settings is a short list of the settings the guide may touch.
	 *
	 * @param mixed $fields The stored list.
	 */
	private static function valid_fields( mixed $fields ): bool {
		if ( ! is_array( $fields ) || ! array_is_list( $fields ) || count( $fields ) > self::MAX_FIELDS ) {
			return false;
		}

		foreach ( $fields as $field ) {
			if ( ! is_string( $field ) || null === Steps::step_of( $field ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The result of inspect() for a document that is not honoured.
	 *
	 * @param string $state One of the DOC_ words.
	 * @return array{state: string, progress: self}
	 */
	private static function result( string $state ): array {
		return array(
			'state'    => $state,
			'progress' => self::fresh(),
		);
	}

	/**
	 * Every step pending.
	 *
	 * @return array<string, array{state: string, at: int, by: int}>
	 */
	private static function pending_steps(): array {
		$steps = array();

		foreach ( Steps::data_steps() as $id ) {
			$steps[ $id ] = array(
				'state' => self::PENDING,
				'at'    => 0,
				'by'    => 0,
			);
		}

		return $steps;
	}

	// ---------------------------------------------------------------- the changes (each one is a new progress with the next revision)

	/**
	 * The progress after a step was answered: its answers join the draft (an answer replaces an earlier one of the same setting; a setting that was
	 * not answered stays as it was).
	 *
	 * @param string               $step  The step id.
	 * @param array<string, mixed> $patch The validated answers; only settings of the step.
	 * @param int                  $at    Unix time.
	 * @param int                  $by    User ID.
	 * @throws InvalidArgumentException When the step takes no answers or the patch has a setting that is not the step's.
	 */
	public function with_saved( string $step, array $patch, int $at, int $by ): self {
		$this->assert_open( $step );

		foreach ( array_keys( $patch ) as $field ) {
			if ( ! in_array( $field, Steps::fields( $step ), true ) ) {
				throw new InvalidArgumentException( 'A setting that is not of this step cannot be answered here.' );
			}
		}

		return $this->changed(
			$this->mark( $step, self::SAVED, $at, $by ),
			array_merge( $this->draft, $patch ),
			$this->started ?? self::event( $at, $by )
		);
	}

	/**
	 * The progress after a step was skipped: its state says so and none of its answers stays in the draft.
	 *
	 * @param string $step The step id.
	 * @param int    $at   Unix time.
	 * @param int    $by   User ID.
	 * @throws InvalidArgumentException When the step takes no answers or the guide is finished.
	 */
	public function with_skipped( string $step, int $at, int $by ): self {
		$this->assert_open( $step );

		return $this->changed(
			$this->mark( $step, self::SKIPPED, $at, $by ),
			array_diff_key( $this->draft, array_flip( Steps::fields( $step ) ) ),
			$this->started ?? self::event( $at, $by )
		);
	}

	/**
	 * The progress after the review wrote the answers to the settings: the answered steps are applied, the draft is empty and the guide is finished.
	 *
	 * @param string[] $fields The settings that were written (those whose value changed).
	 * @param int      $at     Unix time.
	 * @param int      $by     User ID.
	 */
	public function with_applied( array $fields, int $at, int $by ): self {
		$steps = array();

		foreach ( $this->steps as $id => $step ) {
			$steps[ $id ] = self::SAVED === $step['state'] ? array(
				'state' => self::APPLIED,
				'at'    => $at,
				'by'    => $by,
			) : $step;
		}

		return new self(
			$this->revision + 1,
			$steps,
			array(),
			$this->started ?? self::event( $at, $by ),
			array(
				'at'     => $at,
				'by'     => $by,
				'fields' => array_values( $fields ),
			),
			array(
				'at'  => $at,
				'by'  => $by,
				'how' => self::HOW_APPLIED,
			),
			$this->restarts
		);
	}

	/**
	 * The progress after the owner finished the guide without a change to the settings: the draft is dropped, the steps keep their state.
	 *
	 * @param int $at Unix time.
	 * @param int $by User ID.
	 */
	public function with_finished_unchanged( int $at, int $by ): self {
		return new self(
			$this->revision + 1,
			$this->steps,
			array(),
			$this->started ?? self::event( $at, $by ),
			null,
			array(
				'at'  => $at,
				'by'  => $by,
				'how' => self::HOW_UNCHANGED,
			),
			$this->restarts
		);
	}

	/**
	 * The progress after a restart: the steps pending, nothing waiting, nothing applied or finished. The settings and every other SEO value are not
	 * part of this document and are never touched.
	 *
	 * @param int $at Unix time.
	 * @param int $by User ID.
	 */
	public function with_restart( int $at, int $by ): self {
		return new self( $this->revision + 1, self::pending_steps(), array(), self::event( $at, $by ), null, null, $this->restarts + 1 );
	}

	/**
	 * Refuses a step that takes no answers and any answer to a finished guide.
	 *
	 * @param string $step The step id.
	 * @throws InvalidArgumentException When the guide cannot take an answer for the step.
	 */
	private function assert_open( string $step ): void {
		if ( ! Steps::is_data_step( $step ) ) {
			throw new InvalidArgumentException( 'This step takes no answers.' );
		}

		if ( null !== $this->completed ) {
			throw new InvalidArgumentException( 'The guide is finished: restart it to change an answer.' );
		}
	}

	/**
	 * The steps with one of them in a new state.
	 *
	 * @param string $step  The step id.
	 * @param string $state The new state.
	 * @param int    $at    Unix time.
	 * @param int    $by    User ID.
	 * @return array<string, array{state: string, at: int, by: int}>
	 */
	private function mark( string $step, string $state, int $at, int $by ): array {
		$steps          = $this->steps;
		$steps[ $step ] = array(
			'state' => $state,
			'at'    => $at,
			'by'    => $by,
		);

		return $steps;
	}

	/**
	 * The progress with other steps, draft and start, the next revision and the rest kept.
	 *
	 * @param array<string, array{state: string, at: int, by: int}> $steps   The steps.
	 * @param array<string, mixed>                                  $draft   The draft.
	 * @param array{at: int, by: int}                               $started The start.
	 */
	private function changed( array $steps, array $draft, array $started ): self {
		return new self( $this->revision + 1, $steps, $draft, $started, $this->applied, $this->completed, $this->restarts );
	}

	/**
	 * A start event.
	 *
	 * @param int $at Unix time.
	 * @param int $by User ID.
	 * @return array{at: int, by: int}
	 */
	private static function event( int $at, int $by ): array {
		return array(
			'at' => max( 0, $at ),
			'by' => max( 0, $by ),
		);
	}

	// ---------------------------------------------------------------- the reads

	/**
	 * How many times the progress was written; 0 when nothing was stored.
	 */
	public function revision(): int {
		return $this->revision;
	}

	/**
	 * The state of a step: pending, saved, skipped or applied; pending for anything that is no step.
	 *
	 * @param string $step The step id.
	 */
	public function state_of( string $step ): string {
		return $this->steps[ $step ]['state'] ?? self::PENDING;
	}

	/**
	 * When a step was last answered, skipped or applied, 0 when it was not.
	 *
	 * @param string $step The step id.
	 */
	public function at_of( string $step ): int {
		return $this->steps[ $step ]['at'] ?? 0;
	}

	/**
	 * The steps that were neither answered nor skipped, in the order of the guide.
	 *
	 * @return string[]
	 */
	public function pending(): array {
		return array_values( array_filter( Steps::data_steps(), fn ( string $step ): bool => self::PENDING === $this->state_of( $step ) ) );
	}

	/**
	 * The answers that wait for the review.
	 *
	 * @return array<string, mixed>
	 */
	public function draft(): array {
		return $this->draft;
	}

	/**
	 * Whether the guide was finished.
	 */
	public function is_finished(): bool {
		return null !== $this->completed;
	}

	/**
	 * When, by whom and how the guide was finished; null while it is not.
	 *
	 * @return array{at: int, by: int, how: string}|null
	 */
	public function completed(): ?array {
		return $this->completed;
	}

	/**
	 * What the review applied; null while it applied nothing.
	 *
	 * @return array{at: int, by: int, fields: list<string>}|null
	 */
	public function applied(): ?array {
		return $this->applied;
	}

	/**
	 * When and by whom the guide was started; null for a guide that was never touched.
	 *
	 * @return array{at: int, by: int}|null
	 */
	public function started(): ?array {
		return $this->started;
	}

	/**
	 * How many times the guide was restarted.
	 */
	public function restarts(): int {
		return $this->restarts;
	}

	/**
	 * The document to store.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'version'   => self::VERSION,
			'revision'  => $this->revision,
			'steps'     => $this->steps,
			'draft'     => $this->draft,
			'started'   => $this->started,
			'applied'   => $this->applied,
			'completed' => $this->completed,
			'restarts'  => $this->restarts,
		);
	}
}
