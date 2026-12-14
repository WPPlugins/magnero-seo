<?php
/**
 * What an administrator chose for the AI suggestions.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AI;

/**
 * The versioned document of the choices, as plain data with no secret in it: the module switch (OFF until somebody turns it on), the model (one of Models, empty until chosen), the pairing of the stored API key (whether
 * one is stored and the binding it was saved under, never the key, never a part of it and never a digest of it), the ceiling of the tokens of an answer, the post types whose content may be sent (empty: none), the budget
 * in tokens (a cap per day and a cap per month, UTC; 0 means nothing may be spent), the optional prices an administrator typed (only ever an estimate), the days a draft is kept and the choice of the images (OFF until
 * somebody turns it on: the module switch, a model, a key or a text consent never stand for it, and no mutator and no import changes it except with_images()).
 *
 * Nothing is sent because of a stored choice alone. A call needs the module on, a model, a stored key that is paired with these settings, a post type that was chosen for the object, a budget that has room, and (for each
 * call) the consent of a person to the exact payload and its cost ceiling. A budget of 0 is not "unlimited": it is nothing, so a new site spends nothing until somebody sets a cap. Every change makes the revision grow by
 * one, so a form opened on an older revision is refused; every writer also names the exact stored text it is based on (Store).
 *
 * The prices are micro dollars for a million tokens (a typed "2.5" is 2,500,000), 0 for "not typed". They are an administrator's own statement: the product does not know a price, and a number made from them is shown as an
 * estimate that may be wrong and never as a limit; the limit is the budget.
 *
 * A stored value that is not exactly what to_array() writes (another version, another shape, a model that is not in the table) is not a Settings: from_stored() answers null and the caller keeps what is stored and refuses
 * to replace it. The one exception is the strict document of the version before the images (LEGACY_VERSION): it is read as the same choices with the images OFF, without any write; its revision, key, budget and prices
 * survive, and the first explicit change (which is written by compare-and-swap on the exact stored text of that row) is the one that writes the current version.
 */
final class Settings implements Document {

	/**
	 * The version of the document.
	 */
	public const VERSION = 2;

	/**
	 * The version before the choice of the images existed: a document of exactly that shape is read as the same choices with the images OFF. It is never rewritten by a read; the first explicit change writes the current version.
	 */
	public const LEGACY_VERSION = 1;

	/**
	 * The keys of a document of the legacy version, in order; the current version has one more, "images", at the end.
	 */
	private const LEGACY_KEYS = array( 'version', 'revision', 'enabled', 'armed_at', 'model', 'key', 'max_tokens', 'scope', 'budget', 'prices', 'retention' );

	/**
	 * Creates the value; defaults() and from_stored() are the way in.
	 *
	 * @param int    $revision   The revision.
	 * @param bool   $enabled    The module switch.
	 * @param int    $armed_at   The time the module was last switched on (0 for never).
	 * @param string $model      The model, empty for none.
	 * @param bool   $key_stored Whether a key is stored for these settings.
	 * @param string $binding    The binding the key was saved under, empty for none.
	 * @param int    $saved_at   The time the key was saved, 0 for none.
	 * @param int    $max_tokens The ceiling of the tokens of an answer.
	 * @param array  $types      The post types whose content may be sent.
	 * @param int    $day_cap    The cap of tokens a day (UTC), 0 for nothing.
	 * @param int    $month_cap  The cap of tokens a month (UTC), 0 for nothing.
	 * @param int    $price_in   The typed price of a million input tokens in micro dollars, 0 for none.
	 * @param int    $price_out  The typed price of a million output tokens in micro dollars, 0 for none.
	 * @param int    $priced_at  The time the prices were typed, 0 for never.
	 * @param int    $days       The days a draft is kept.
	 * @param bool   $images     Whether the images of attachments may be sent (a choice of its own, OFF until an administrator says so).
	 *
	 * @phpstan-param list<string> $types
	 */
	private function __construct(
		private readonly int $revision,
		private readonly bool $enabled,
		private readonly int $armed_at,
		private readonly string $model,
		private readonly bool $key_stored,
		private readonly string $binding,
		private readonly int $saved_at,
		private readonly int $max_tokens,
		private readonly array $types,
		private readonly int $day_cap,
		private readonly int $month_cap,
		private readonly int $price_in,
		private readonly int $price_out,
		private readonly int $priced_at,
		private readonly int $days,
		private readonly bool $images,
	) {
	}

	/**
	 * The settings of a site that chose nothing: everything off, no model, no key, no post type, no budget, no image.
	 */
	public static function defaults(): self {
		return new self( 0, false, 0, '', false, '', 0, Limits::MAX_TOKENS_DEFAULT, array(), 0, 0, 0, 0, 0, Limits::RETENTION_DEFAULT, false );
	}

	/**
	 * The state of a stored document by its version: "current" for a document of the current version and for one of the legacy version that has exactly the legacy keys (it is read with the images OFF, see from_stored()),
	 * "newer" for a larger whole number, "invalid" for anything else (another shape of the legacy version, an older number, no number). This is the classification the store asks BEFORE it parses, so a strict legacy row
	 * is not locked out and a future or damaged one is never read as a default.
	 *
	 * @param array<array-key, mixed> $document The decoded document.
	 */
	public static function version_state( array $document ): string {
		$stored = $document['version'] ?? null;

		if ( ! is_int( $stored ) ) {
			return 'invalid';
		}

		if ( self::LEGACY_VERSION === $stored ) {
			return Shape::exact( $document, self::LEGACY_KEYS ) ? 'current' : 'invalid';
		}

		return Shape::version_state( $document, self::VERSION );
	}

	/**
	 * Reads a stored document; null when it is not exactly what to_array() writes (or the strict legacy document, which has no choice of the images and so has them OFF; nothing is written by reading it).
	 *
	 * @param array<array-key, mixed> $document The decoded document.
	 */
	public static function from_stored( array $document ): ?self {
		$images = false;

		if ( Shape::exact( $document, self::LEGACY_KEYS ) && self::LEGACY_VERSION === $document['version'] ) {
			$images = false;
		} elseif ( Shape::exact( $document, array( 'version', 'revision', 'enabled', 'armed_at', 'model', 'key', 'max_tokens', 'scope', 'budget', 'prices', 'retention', 'images' ) ) && self::VERSION === $document['version'] ) {
			$choice = $document['images'];

			if ( ! Shape::exact( $choice, array( 'enabled' ) ) || ! is_bool( $choice['enabled'] ) ) {
				return null;
			}

			$images = $choice['enabled'];
		} else {
			return null;
		}

		$key       = $document['key'];
		$scope     = $document['scope'];
		$budget    = $document['budget'];
		$prices    = $document['prices'];
		$retention = $document['retention'];

		if ( ! Shape::whole( $document['revision'], 0, 2147483647 ) || ! is_bool( $document['enabled'] ) || ! Shape::whole( $document['armed_at'], 0, 4102444800 ) || ! is_string( $document['model'] ) || ! Shape::whole( $document['max_tokens'], Limits::MAX_TOKENS_MIN, Limits::MAX_TOKENS_MAX ) ) {
			return null;
		}

		if ( '' !== $document['model'] && ! Models::has( $document['model'] ) ) {
			return null;
		}

		if ( ! Shape::exact( $key, array( 'stored', 'binding', 'saved_at' ) ) || ! is_bool( $key['stored'] ) || ! is_string( $key['binding'] ) || ! Shape::whole( $key['saved_at'], 0, 4102444800 ) || ( $key['stored'] ? 1 !== preg_match( '/^[0-9a-f]{16}$/D', $key['binding'] ) : '' !== $key['binding'] ) ) {
			return null;
		}

		if ( ! Shape::exact( $scope, array( 'types' ) ) || ! Shape::list_of( $scope['types'], Limits::TYPES_MAX ) || ! Shape::exact( $budget, array( 'day', 'month' ) ) || ! Shape::whole( $budget['day'], 0, Limits::CAP_MAX ) || ! Shape::whole( $budget['month'], 0, Limits::CAP_MAX ) ) {
			return null;
		}

		if ( ! Shape::exact( $prices, array( 'input', 'output', 'set_at' ) ) || ! Shape::whole( $prices['input'], 0, Limits::PRICE_MAX ) || ! Shape::whole( $prices['output'], 0, Limits::PRICE_MAX ) || ! Shape::whole( $prices['set_at'], 0, 4102444800 ) ) {
			return null;
		}

		if ( ! Shape::exact( $retention, array( 'days' ) ) || ! Shape::whole( $retention['days'], Limits::RETENTION_MIN, Limits::RETENTION_MAX ) ) {
			return null;
		}

		$types = array();

		foreach ( $scope['types'] as $type ) {
			if ( ! is_string( $type ) || 1 !== preg_match( '/^[a-z0-9_-]{1,32}$/D', $type ) || in_array( $type, $types, true ) ) {
				return null;
			}

			$types[] = $type;
		}

		return new self( $document['revision'], $document['enabled'], $document['armed_at'], $document['model'], $key['stored'], $key['binding'], $key['saved_at'], $document['max_tokens'], $types, $budget['day'], $budget['month'], $prices['input'], $prices['output'], $prices['set_at'], $retention['days'], $images );
	}

	/**
	 * The document that is stored.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'version'    => self::VERSION,
			'revision'   => $this->revision,
			'enabled'    => $this->enabled,
			'armed_at'   => $this->armed_at,
			'model'      => $this->model,
			'key'        => array(
				'stored'   => $this->key_stored,
				'binding'  => $this->binding,
				'saved_at' => $this->saved_at,
			),
			'max_tokens' => $this->max_tokens,
			'scope'      => array( 'types' => $this->types ),
			'budget'     => array(
				'day'   => $this->day_cap,
				'month' => $this->month_cap,
			),
			'prices'     => array(
				'input'  => $this->price_in,
				'output' => $this->price_out,
				'set_at' => $this->priced_at,
			),
			'retention'  => array( 'days' => $this->days ),
			'images'     => array( 'enabled' => $this->images ),
		);
	}

	/**
	 * The revision.
	 */
	public function revision(): int {
		return $this->revision;
	}

	/**
	 * The module switch.
	 */
	public function enabled(): bool {
		return $this->enabled;
	}

	/**
	 * The time the module was last switched on, 0 for never.
	 */
	public function armed_at(): int {
		return $this->armed_at;
	}

	/**
	 * The model, an empty text for none.
	 */
	public function model(): string {
		return $this->model;
	}

	/**
	 * Whether a key is stored for these settings.
	 */
	public function key_stored(): bool {
		return $this->key_stored;
	}

	/**
	 * The binding the key was saved under, an empty text for none.
	 */
	public function binding(): string {
		return $this->binding;
	}

	/**
	 * The time the key was saved, 0 for none.
	 */
	public function saved_at(): int {
		return $this->saved_at;
	}

	/**
	 * The ceiling of the tokens of an answer.
	 */
	public function max_tokens(): int {
		return $this->max_tokens;
	}

	/**
	 * The post types whose content may be sent.
	 *
	 * @return list<string>
	 */
	public function types(): array {
		return $this->types;
	}

	/**
	 * The cap of tokens a day (UTC), 0 for nothing.
	 */
	public function day_cap(): int {
		return $this->day_cap;
	}

	/**
	 * The cap of tokens a month (UTC), 0 for nothing.
	 */
	public function month_cap(): int {
		return $this->month_cap;
	}

	/**
	 * The typed price of a million input tokens in micro dollars, 0 for none.
	 */
	public function price_in(): int {
		return $this->price_in;
	}

	/**
	 * The typed price of a million output tokens in micro dollars, 0 for none.
	 */
	public function price_out(): int {
		return $this->price_out;
	}

	/**
	 * The time the prices were typed, 0 for never.
	 */
	public function priced_at(): int {
		return $this->priced_at;
	}

	/**
	 * The days a draft is kept.
	 */
	public function days(): int {
		return $this->days;
	}

	/**
	 * Whether the images of attachments may be sent: the explicit choice of an administrator, separate from the module switch (a generic switch and a text consent never stand for it).
	 */
	public function images_enabled(): bool {
		return $this->images;
	}

	/**
	 * Whether another value holds exactly the same choices (the revision is not a choice).
	 *
	 * @param self $other The other settings.
	 */
	public function same_choices( self $other ): bool {
		$mine   = $this->to_array();
		$theirs = $other->to_array();

		unset( $mine['revision'], $theirs['revision'] );

		return $mine === $theirs;
	}

	/**
	 * The same choices with the revision that follows the revision of the settings a write was based on: a change made of several steps still grows the revision by exactly one.
	 *
	 * @param self $base The settings the change was based on.
	 */
	public function settled( self $base ): self {
		return $this->with_revision( $base->revision + 1 );
	}

	/**
	 * Why a call cannot be made under these settings, as a fixed word, or an empty text when nothing in the settings stands in the way: "disabled", "no_model", "no_key" or "no_budget". It says nothing about the content, the
	 * consent or the room that is left in the budget (the ledger knows that).
	 */
	public function blocker(): string {
		if ( ! $this->enabled ) {
			return 'disabled';
		}

		if ( '' === $this->model ) {
			return 'no_model';
		}

		if ( ! $this->key_stored ) {
			return 'no_key';
		}

		return $this->day_cap < 1 || $this->month_cap < 1 ? 'no_budget' : '';
	}

	/**
	 * Whether the content of a post type may be sent.
	 *
	 * @param string $type The post type.
	 */
	public function allows_type( string $type ): bool {
		return in_array( $type, $this->types, true );
	}

	/**
	 * The settings with the module switch changed; switching it on records the time.
	 *
	 * @param bool $enabled The module switch.
	 * @param int  $now     The Unix time.
	 */
	public function with_enabled( bool $enabled, int $now ): self {
		return $this->made( $enabled ? ( $this->enabled ? $this->armed_at : $now ) : $this->armed_at, $enabled, $this->model, $this->key_stored, $this->binding, $this->saved_at, $this->max_tokens, $this->types, $this->day_cap, $this->month_cap, $this->price_in, $this->price_out, $this->priced_at, $this->days, $this->images );
	}

	/**
	 * The settings with another model (an empty text takes it away); null when it is not a model of the table.
	 *
	 * @param mixed $model The model as it was typed.
	 */
	public function with_model( mixed $model ): ?self {
		$name = is_string( $model ) ? trim( $model ) : null;

		if ( null === $name || ( '' !== $name && ! Models::has( $name ) ) ) {
			return null;
		}

		return $this->made( $this->armed_at, $this->enabled, $name, $this->key_stored, $this->binding, $this->saved_at, $this->max_tokens, $this->types, $this->day_cap, $this->month_cap, $this->price_in, $this->price_out, $this->priced_at, $this->days, $this->images );
	}

	/**
	 * The settings with the key stored under a binding.
	 *
	 * @param string $binding The binding of the key (16 hexadecimal characters).
	 * @param int    $now     The Unix time.
	 */
	public function with_key( string $binding, int $now ): ?self {
		if ( 1 !== preg_match( '/^[0-9a-f]{16}$/D', $binding ) ) {
			return null;
		}

		return $this->made( $this->armed_at, $this->enabled, $this->model, true, $binding, $now, $this->max_tokens, $this->types, $this->day_cap, $this->month_cap, $this->price_in, $this->price_out, $this->priced_at, $this->days, $this->images );
	}

	/**
	 * The settings without a key: nothing can be sent any more and the module switch goes off in the same change, so the document never says "on" without something to send with.
	 */
	public function without_key(): self {
		return $this->made( $this->armed_at, false, $this->model, false, '', 0, $this->max_tokens, $this->types, $this->day_cap, $this->month_cap, $this->price_in, $this->price_out, $this->priced_at, $this->days, $this->images );
	}

	/**
	 * The settings with another ceiling of the tokens of an answer; null when it is out of bounds.
	 *
	 * @param mixed $tokens The number.
	 */
	public function with_max_tokens( mixed $tokens ): ?self {
		if ( ! Shape::whole( $tokens, Limits::MAX_TOKENS_MIN, Limits::MAX_TOKENS_MAX ) ) {
			return null;
		}

		return $this->made( $this->armed_at, $this->enabled, $this->model, $this->key_stored, $this->binding, $this->saved_at, $tokens, $this->types, $this->day_cap, $this->month_cap, $this->price_in, $this->price_out, $this->priced_at, $this->days, $this->images );
	}

	/**
	 * The settings with the post types whose content may be sent; null when it is not a list of at most TYPES_MAX plain type names with no repeat.
	 *
	 * @param mixed $types The list.
	 */
	public function with_types( mixed $types ): ?self {
		if ( ! Shape::list_of( $types, Limits::TYPES_MAX ) ) {
			return null;
		}

		$clean = array();

		foreach ( $types as $type ) {
			if ( ! is_string( $type ) || 1 !== preg_match( '/^[a-z0-9_-]{1,32}$/D', $type ) || in_array( $type, $clean, true ) ) {
				return null;
			}

			$clean[] = $type;
		}

		return $this->made( $this->armed_at, $this->enabled, $this->model, $this->key_stored, $this->binding, $this->saved_at, $this->max_tokens, $clean, $this->day_cap, $this->month_cap, $this->price_in, $this->price_out, $this->priced_at, $this->days, $this->images );
	}

	/**
	 * The settings with the caps of the budget; null when one is not a whole number from 0 to CAP_MAX.
	 *
	 * @param mixed $day   The cap of tokens a day.
	 * @param mixed $month The cap of tokens a month.
	 */
	public function with_budget( mixed $day, mixed $month ): ?self {
		if ( ! Shape::whole( $day, 0, Limits::CAP_MAX ) || ! Shape::whole( $month, 0, Limits::CAP_MAX ) ) {
			return null;
		}

		return $this->made( $this->armed_at, $this->enabled, $this->model, $this->key_stored, $this->binding, $this->saved_at, $this->max_tokens, $this->types, $day, $month, $this->price_in, $this->price_out, $this->priced_at, $this->days, $this->images );
	}

	/**
	 * The settings with the prices an administrator typed (dollars for a million tokens as a number or as text of digits with at most six decimals; 0 or an empty text for none); null when one is not a price.
	 *
	 * @param mixed $input  The price of a million input tokens.
	 * @param mixed $output The price of a million output tokens.
	 * @param int   $now    The Unix time.
	 */
	public function with_prices( mixed $input, mixed $output, int $now ): ?self {
		$in  = self::micro( $input );
		$out = self::micro( $output );

		if ( null === $in || null === $out ) {
			return null;
		}

		return $this->made( $this->armed_at, $this->enabled, $this->model, $this->key_stored, $this->binding, $this->saved_at, $this->max_tokens, $this->types, $this->day_cap, $this->month_cap, $in, $out, 0 === $in && 0 === $out ? 0 : $now, $this->days, $this->images );
	}

	/**
	 * The settings with the choice of the images changed. Choosing it never switches the module on and no other change chooses it.
	 *
	 * @param bool $enabled Whether the images of attachments may be sent.
	 */
	public function with_images( bool $enabled ): self {
		return $this->made( $this->armed_at, $this->enabled, $this->model, $this->key_stored, $this->binding, $this->saved_at, $this->max_tokens, $this->types, $this->day_cap, $this->month_cap, $this->price_in, $this->price_out, $this->priced_at, $this->days, $enabled );
	}

	/**
	 * The settings with the days a draft is kept; null when it is out of bounds.
	 *
	 * @param mixed $days The days.
	 */
	public function with_retention( mixed $days ): ?self {
		if ( ! Shape::whole( $days, Limits::RETENTION_MIN, Limits::RETENTION_MAX ) ) {
			return null;
		}

		return $this->made( $this->armed_at, $this->enabled, $this->model, $this->key_stored, $this->binding, $this->saved_at, $this->max_tokens, $this->types, $this->day_cap, $this->month_cap, $this->price_in, $this->price_out, $this->priced_at, $days, $this->images );
	}

	/**
	 * The micro dollars of a typed price (a number of dollars, or text of digits with at most six decimals), 0 for an empty text, null when it is not a price or is above PRICE_MAX.
	 *
	 * @param mixed $value The price as it was typed.
	 */
	public static function micro( mixed $value ): ?int {
		if ( is_int( $value ) ) {
			$value = (string) $value;
		}

		if ( is_float( $value ) ) {
			$value = rtrim( rtrim( number_format( $value, 6, '.', '' ), '0' ), '.' );
		}

		if ( ! is_string( $value ) ) {
			return null;
		}

		$text = trim( $value );

		if ( '' === $text ) {
			return 0;
		}

		if ( 1 !== preg_match( '/^([0-9]{1,5})(?:\.([0-9]{1,6}))?$/D', $text, $found ) ) {
			return null;
		}

		$micro = (int) $found[1] * 1000000 + (int) str_pad( $found[2] ?? '', 6, '0' );

		return $micro <= Limits::PRICE_MAX ? $micro : null;
	}

	/**
	 * The same document with another revision.
	 *
	 * @param int $revision The revision.
	 */
	private function with_revision( int $revision ): self {
		return new self( $revision, $this->enabled, $this->armed_at, $this->model, $this->key_stored, $this->binding, $this->saved_at, $this->max_tokens, $this->types, $this->day_cap, $this->month_cap, $this->price_in, $this->price_out, $this->priced_at, $this->days, $this->images );
	}

	/**
	 * Makes the next settings: the same document with one more revision.
	 *
	 * @param int    $armed_at   The time the module was last switched on.
	 * @param bool   $enabled    The module switch.
	 * @param string $model      The model.
	 * @param bool   $key_stored Whether a key is stored.
	 * @param string $binding    The binding of the key.
	 * @param int    $saved_at   The time the key was saved.
	 * @param int    $max_tokens The ceiling of the tokens of an answer.
	 * @param array  $types      The post types.
	 * @param int    $day_cap    The cap a day.
	 * @param int    $month_cap  The cap a month.
	 * @param int    $price_in   The typed input price.
	 * @param int    $price_out  The typed output price.
	 * @param int    $priced_at  The time the prices were typed.
	 * @param int    $days       The days a draft is kept.
	 * @param bool   $images     Whether the images of attachments may be sent.
	 *
	 * @phpstan-param list<string> $types
	 */
	private function made( int $armed_at, bool $enabled, string $model, bool $key_stored, string $binding, int $saved_at, int $max_tokens, array $types, int $day_cap, int $month_cap, int $price_in, int $price_out, int $priced_at, int $days, bool $images ): self {
		return new self( $this->revision + 1, $enabled, $armed_at, $model, $key_stored, $binding, $saved_at, $max_tokens, $types, $day_cap, $month_cap, $price_in, $price_out, $priced_at, $days, $images );
	}
}
