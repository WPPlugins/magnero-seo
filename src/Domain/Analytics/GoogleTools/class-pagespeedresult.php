<?php
/**
 * One PageSpeed Insights measurement as a bounded typed value.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analytics\GoogleTools;

/**
 * What the product keeps of ONE Lighthouse run (one strategy, one category) and of the field data that came with it: the addresses (as text, never fetched), the versions and the
 * times, the score of the category (null when Lighthouse gave none: never 0), the few performance audits whose figures are kept, the warnings, the runtime error (code and a cleaned
 * sentence), the captcha word and the field data, which is kept APART from the lab result: a result without a "loadingExperience" has no field data (available false), which is not a
 * failed score, not a zero and not a CrUX figure of the product's own (Google has announced that it plans to remove the field data from this API). No full Lighthouse report, no
 * screenshot, no base64 text, no embedded page and no asset is read, kept or downloaded; every text is cleaned and cut at a bound, and the lists have their own bounds. The time
 * the run was observed is not part of the value: it is the time of the stored entry (Results) or of the snapshot.
 *
 * It is built only from an answer (from_response()) or from a stored copy (from_array()), both read strictly: an answer that is not what the request asked for (another form factor,
 * a Lighthouse result missing) is not a measurement.
 */
final class PageSpeedResult {

	/**
	 * The category words of the field data.
	 */
	public const FIELD_WORDS = array( 'FAST', 'AVERAGE', 'SLOW', 'NONE' );

	/**
	 * The captcha words.
	 */
	public const CAPTCHA = array( 'none', 'not_needed', 'needed', 'blocked', 'unknown' );

	/**
	 * Most warnings, most field metrics and the longest texts kept.
	 */
	public const MAX_WARNINGS = 5;
	public const MAX_FIELD    = 8;
	public const MAX_ADDRESS  = 2000;
	public const MAX_SENTENCE = 200;

	/**
	 * Creates the value; use from_response() or from_array().
	 *
	 * @param string                                                                                                                           $strategy      One of PageSpeedRequest::STRATEGIES.
	 * @param string                                                                                                                           $category      One of PageSpeedRequest::CATEGORIES.
	 * @param string                                                                                                                           $requested_url The address Lighthouse says it was asked for.
	 * @param string                                                                                                                           $final_url     The address Lighthouse says it ended on, empty when none was reported.
	 * @param int|null                                                                                                                         $fetched_at    The time Lighthouse says it fetched the page.
	 * @param int|null                                                                                                                         $analyzed_at   The time Google says the analysis was made.
	 * @param string                                                                                                                           $lighthouse    The Lighthouse version.
	 * @param float|null                                                                                                                       $score         The score of the category, from 0 to 1; null when there is none.
	 * @param list<array{id: string, score: float|null, value: float|null, display: string}>                                                   $metrics       The performance audits.
	 * @param array{code: string, message: string}|null                                                                                        $runtime_error The runtime error, null for none.
	 * @param array<int, string>                                                                                                               $warnings      The warnings.
	 * @param string                                                                                                                           $captcha       One of CAPTCHA.
	 * @param array{available: bool, level: string, overall: string, metrics: list<array{id: string, percentile: int|null, category: string}>} $field The field data.
	 *
	 * @phpstan-param list<string> $warnings
	 */
	private function __construct(
		public readonly string $strategy,
		public readonly string $category,
		public readonly string $requested_url,
		public readonly string $final_url,
		public readonly ?int $fetched_at,
		public readonly ?int $analyzed_at,
		public readonly string $lighthouse,
		public readonly ?float $score,
		public readonly array $metrics,
		public readonly ?array $runtime_error,
		public readonly array $warnings,
		public readonly string $captcha,
		public readonly array $field,
	) {
	}

	/**
	 * Reads the answer of the API for a request; null when it is not an answer to that request.
	 *
	 * @param array<array-key, mixed> $body    The decoded body.
	 * @param PageSpeedRequest        $request The request that was sent.
	 */
	public static function from_response( array $body, PageSpeedRequest $request ): ?self {
		$lighthouse = $body['lighthouseResult'] ?? null;

		if ( ! is_array( $lighthouse ) ) {
			return null;
		}

		$settings = $lighthouse['configSettings'] ?? null;
		$factor   = is_array( $settings ) ? ( $settings['formFactor'] ?? null ) : null;

		// A measurement of another form factor than the one asked for is not an answer to this request.
		if ( null !== $factor && ( ! is_string( $factor ) || strtolower( $factor ) !== strtolower( $request->strategy ) ) ) {
			return null;
		}

		$categories = $lighthouse['categories'] ?? null;
		$category   = is_array( $categories ) && is_array( $categories[ $request->key() ] ?? null ) ? $categories[ $request->key() ] : null;
		$score      = null === $category ? null : self::fraction( $category['score'] ?? null, 4 );
		$final      = Shape::clean( $lighthouse['finalUrl'] ?? ( $lighthouse['finalDisplayedUrl'] ?? ( $body['id'] ?? '' ) ), self::MAX_ADDRESS );

		return new self(
			$request->strategy,
			$request->category,
			Shape::clean( $lighthouse['requestedUrl'] ?? '', self::MAX_ADDRESS ),
			$final,
			Shape::time( $lighthouse['fetchTime'] ?? null ),
			Shape::time( $body['analysisUTCTimestamp'] ?? null ),
			Shape::clean( $lighthouse['lighthouseVersion'] ?? '', 20 ),
			$score,
			'PERFORMANCE' === $request->category ? self::audits( $lighthouse['audits'] ?? null ) : array(),
			self::runtime_error( $lighthouse['runtimeError'] ?? null ),
			self::warnings( $lighthouse['runWarnings'] ?? null ),
			self::captcha( $body['captchaResult'] ?? null ),
			self::field_data( $body['loadingExperience'] ?? null )
		);
	}

	/**
	 * Reads a stored copy; null when it is not exactly what to_array() writes.
	 *
	 * @param array<array-key, mixed> $stored The decoded copy.
	 */
	public static function from_array( array $stored ): ?self {
		$keys = array( 'strategy', 'category', 'requested_url', 'final_url', 'fetched_at', 'analyzed_at', 'lighthouse', 'score', 'metrics', 'runtime_error', 'warnings', 'captcha', 'field' );

		if ( ! Shape::exact( $stored, $keys ) ) {
			return null;
		}

		$valid = Shape::word( $stored['strategy'], PageSpeedRequest::STRATEGIES ) && Shape::word( $stored['category'], PageSpeedRequest::CATEGORIES )
			&& Shape::text( $stored['requested_url'], self::MAX_ADDRESS ) && Shape::text( $stored['final_url'], self::MAX_ADDRESS )
			&& ( null === $stored['fetched_at'] || Shape::whole( $stored['fetched_at'], 946684800, 4102444800 ) )
			&& ( null === $stored['analyzed_at'] || Shape::whole( $stored['analyzed_at'], 946684800, 4102444800 ) )
			&& Shape::text( $stored['lighthouse'], 20 )
			&& ( null === $stored['score'] || ( is_float( $stored['score'] ) && $stored['score'] >= 0.0 && $stored['score'] <= 1.0 ) )
			&& Shape::word( $stored['captcha'], self::CAPTCHA );

		$metrics = self::read_metrics( $stored['metrics'] );
		$error   = self::read_error( $stored['runtime_error'] );
		$words   = self::read_warnings( $stored['warnings'] );
		$field   = self::read_field( $stored['field'] );

		if ( ! $valid || null === $metrics || false === $error || null === $words || null === $field ) {
			return null;
		}

		return new self(
			(string) $stored['strategy'],
			(string) $stored['category'],
			(string) $stored['requested_url'],
			(string) $stored['final_url'],
			$stored['fetched_at'],
			$stored['analyzed_at'],
			(string) $stored['lighthouse'],
			$stored['score'],
			$metrics,
			$error,
			$words,
			(string) $stored['captcha'],
			$field
		);
	}

	/**
	 * The value as it is stored.
	 *
	 * @return array{strategy: string, category: string, requested_url: string, final_url: string, fetched_at: int|null, analyzed_at: int|null, lighthouse: string, score: float|null, metrics: list<array{id: string, score: float|null, value: float|null, display: string}>, runtime_error: array{code: string, message: string}|null, warnings: list<string>, captcha: string, field: array{available: bool, level: string, overall: string, metrics: list<array{id: string, percentile: int|null, category: string}>}}
	 */
	public function to_array(): array {
		return array(
			'strategy'      => $this->strategy,
			'category'      => $this->category,
			'requested_url' => $this->requested_url,
			'final_url'     => $this->final_url,
			'fetched_at'    => $this->fetched_at,
			'analyzed_at'   => $this->analyzed_at,
			'lighthouse'    => $this->lighthouse,
			'score'         => $this->score,
			'metrics'       => $this->metrics,
			'runtime_error' => $this->runtime_error,
			'warnings'      => $this->warnings,
			'captcha'       => $this->captcha,
			'field'         => $this->field,
		);
	}

	/**
	 * What the lab result says: "runtime_error" (Lighthouse reported one), "captcha" (the service asked for or blocked on a captcha), "no_score" (there is no score for the category) or "scored".
	 */
	public function state(): string {
		if ( null !== $this->runtime_error ) {
			return 'runtime_error';
		}

		if ( in_array( $this->captcha, array( 'needed', 'blocked' ), true ) ) {
			return 'captcha';
		}

		return null === $this->score ? 'no_score' : 'scored';
	}

	/**
	 * A number from 0 to 1 rounded to $places; null when it is not one (Lighthouse gives null for a score it could not compute, which is never turned into a number).
	 *
	 * @param mixed $value  The value.
	 * @param int   $places The decimal places.
	 */
	private static function fraction( mixed $value, int $places ): ?float {
		return ( is_int( $value ) || is_float( $value ) ) && is_finite( (float) $value ) && $value >= 0 && $value <= 1 ? round( (float) $value, $places ) : null;
	}

	/**
	 * The kept performance audits of the answer, in the fixed order of PageSpeedRequest::AUDITS.
	 *
	 * @param mixed $audits The "audits" of the Lighthouse result.
	 * @return list<array{id: string, score: float|null, value: float|null, display: string}>
	 */
	private static function audits( mixed $audits ): array {
		$kept = array();

		foreach ( PageSpeedRequest::AUDITS as $id ) {
			$audit = is_array( $audits ) ? ( $audits[ $id ] ?? null ) : null;

			if ( ! is_array( $audit ) ) {
				continue;
			}

			$kept[] = array(
				'id'      => $id,
				'score'   => self::fraction( $audit['score'] ?? null, 4 ),
				'value'   => Shape::round( $audit['numericValue'] ?? null, 0.0 ),
				'display' => Shape::clean( $audit['displayValue'] ?? '', 40 ),
			);
		}

		return $kept;
	}

	/**
	 * The runtime error of the answer: code and a cleaned sentence; null when there is none.
	 *
	 * @param mixed $error The "runtimeError" of the Lighthouse result.
	 * @return array{code: string, message: string}|null
	 */
	private static function runtime_error( mixed $error ): ?array {
		if ( ! is_array( $error ) || array() === $error ) {
			return null;
		}

		$code = Shape::clean( $error['code'] ?? '', 60 );

		return array(
			'code'    => '' === $code ? 'UNKNOWN' : $code,
			'message' => Shape::clean( $error['message'] ?? '', self::MAX_SENTENCE ),
		);
	}

	/**
	 * The warnings of the answer, cleaned and cut.
	 *
	 * @param mixed $warnings The "runWarnings" of the Lighthouse result.
	 * @return list<string>
	 */
	private static function warnings( mixed $warnings ): array {
		$kept = array();

		foreach ( is_array( $warnings ) ? array_slice( $warnings, 0, 20 ) : array() as $warning ) {
			$text = Shape::clean( $warning, self::MAX_SENTENCE );

			if ( '' !== $text && count( $kept ) < self::MAX_WARNINGS ) {
				$kept[] = $text;
			}
		}

		return $kept;
	}

	/**
	 * The captcha word of the answer.
	 *
	 * @param mixed $word The "captchaResult" of the answer.
	 */
	private static function captcha( mixed $word ): string {
		if ( null === $word || '' === $word ) {
			return 'none';
		}

		return match ( $word ) {
			'CAPTCHA_NOT_NEEDED' => 'not_needed',
			'CAPTCHA_NEEDED' => 'needed',
			'CAPTCHA_BLOCKED' => 'blocked',
			default => 'unknown',
		};
	}

	/**
	 * The field data of the answer, kept apart from the lab result. Nothing here is a number the answer did not give; absent data is "available false".
	 *
	 * @param mixed $experience The "loadingExperience" of the answer.
	 * @return array{available: bool, level: string, overall: string, metrics: list<array{id: string, percentile: int|null, category: string}>}
	 */
	private static function field_data( mixed $experience ): array {
		$none = array(
			'available' => false,
			'level'     => '',
			'overall'   => '',
			'metrics'   => array(),
		);

		if ( ! is_array( $experience ) || ! is_array( $experience['metrics'] ?? null ) ) {
			return $none;
		}

		$list = $experience['metrics'];

		ksort( $list );

		$metrics = array();

		foreach ( $list as $name => $metric ) {
			if ( count( $metrics ) >= self::MAX_FIELD ) {
				break;
			}

			if ( ! is_string( $name ) || 1 !== preg_match( '/^[A-Z0-9_]{1,60}$/D', $name ) || ! is_array( $metric ) ) {
				continue;
			}

			$percentile = $metric['percentile'] ?? null;
			$category   = $metric['category'] ?? null;
			$metrics[]  = array(
				'id'         => $name,
				'percentile' => is_int( $percentile ) && $percentile >= 0 && $percentile <= 100000000 ? $percentile : null,
				'category'   => is_string( $category ) && in_array( $category, self::FIELD_WORDS, true ) ? $category : 'unknown',
			);
		}

		if ( array() === $metrics ) {
			return $none;
		}

		$overall = $experience['overall_category'] ?? null;

		return array(
			'available' => true,
			'level'     => true === ( $experience['origin_fallback'] ?? false ) ? 'origin' : 'url',
			'overall'   => is_string( $overall ) && in_array( $overall, self::FIELD_WORDS, true ) ? $overall : '',
			'metrics'   => $metrics,
		);
	}

	/**
	 * Reads the stored audits.
	 *
	 * @param mixed $value The stored list.
	 * @return list<array{id: string, score: float|null, value: float|null, display: string}>|null
	 */
	private static function read_metrics( mixed $value ): ?array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) > count( PageSpeedRequest::AUDITS ) ) {
			return null;
		}

		$clean = array();

		foreach ( $value as $metric ) {
			$valid = Shape::exact( $metric, array( 'id', 'score', 'value', 'display' ) ) && Shape::word( $metric['id'], PageSpeedRequest::AUDITS )
				&& ( null === $metric['score'] || ( is_float( $metric['score'] ) && $metric['score'] >= 0.0 && $metric['score'] <= 1.0 ) )
				&& ( null === $metric['value'] || ( is_float( $metric['value'] ) && is_finite( $metric['value'] ) && $metric['value'] >= 0.0 ) )
				&& Shape::text( $metric['display'], 40 );

			if ( ! $valid ) {
				return null;
			}

			$clean[] = array(
				'id'      => (string) $metric['id'],
				'score'   => $metric['score'],
				'value'   => $metric['value'],
				'display' => (string) $metric['display'],
			);
		}

		return $clean;
	}

	/**
	 * Reads the stored runtime error. False when it is not valid, null when there is none.
	 *
	 * @param mixed $value The stored value.
	 * @return array{code: string, message: string}|null|false
	 */
	private static function read_error( mixed $value ): array|null|false {
		if ( null === $value ) {
			return null;
		}

		if ( ! Shape::exact( $value, array( 'code', 'message' ) ) || ! Shape::text( $value['code'], 60 ) || '' === $value['code'] || ! Shape::text( $value['message'], self::MAX_SENTENCE ) ) {
			return false;
		}

		return array(
			'code'    => (string) $value['code'],
			'message' => (string) $value['message'],
		);
	}

	/**
	 * Reads the stored warnings.
	 *
	 * @param mixed $value The stored list.
	 * @return list<string>|null
	 */
	private static function read_warnings( mixed $value ): ?array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) > self::MAX_WARNINGS ) {
			return null;
		}

		$clean = array();

		foreach ( $value as $text ) {
			if ( ! is_string( $text ) || '' === $text || ! Shape::text( $text, self::MAX_SENTENCE ) ) {
				return null;
			}

			$clean[] = $text;
		}

		return $clean;
	}

	/**
	 * Reads the stored field data.
	 *
	 * @param mixed $value The stored value.
	 * @return array{available: bool, level: string, overall: string, metrics: list<array{id: string, percentile: int|null, category: string}>}|null
	 */
	private static function read_field( mixed $value ): ?array {
		if ( ! Shape::exact( $value, array( 'available', 'level', 'overall', 'metrics' ) ) || ! is_bool( $value['available'] ) || ! Shape::word( $value['level'], array( '', 'url', 'origin' ) ) || ! Shape::word( $value['overall'], array_merge( array( '' ), self::FIELD_WORDS ) ) || ! is_array( $value['metrics'] ) || ! array_is_list( $value['metrics'] ) || count( $value['metrics'] ) > self::MAX_FIELD ) {
			return null;
		}

		$metrics = array();

		foreach ( $value['metrics'] as $metric ) {
			$valid = Shape::exact( $metric, array( 'id', 'percentile', 'category' ) ) && is_string( $metric['id'] ) && 1 === preg_match( '/^[A-Z0-9_]{1,60}$/D', $metric['id'] )
				&& ( null === $metric['percentile'] || Shape::whole( $metric['percentile'], 0, 100000000 ) )
				&& Shape::word( $metric['category'], array_merge( self::FIELD_WORDS, array( 'unknown' ) ) );

			if ( ! $valid ) {
				return null;
			}

			$metrics[] = array(
				'id'         => (string) $metric['id'],
				'percentile' => $metric['percentile'],
				'category'   => (string) $metric['category'],
			);
		}

		// The field data is available exactly when it has a level and a metric: no metric of its own is ever invented for an absent one.
		$has_metric = array() !== $metrics;

		if ( $value['available'] !== $has_metric || ( $value['available'] && '' === $value['level'] ) || ( ! $value['available'] && '' !== $value['level'] ) ) {
			return null;
		}

		return array(
			'available' => $value['available'],
			'level'     => (string) $value['level'],
			'overall'   => (string) $value['overall'],
			'metrics'   => $metrics,
		);
	}
}
