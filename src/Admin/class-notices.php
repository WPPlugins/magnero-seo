<?php
/**
 * One shot admin notices.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Infrastructure\WordPress\Localization\MetaIssueMessages;
use MagneroSEO\Infrastructure\WordPress\Localization\NoticeMessages;
use MagneroSEO\Infrastructure\WordPress\Localization\SchemaIssueMessages;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\Result as SchemaResult;
use MagneroSEO\Infrastructure\WordPress\Technical\Result;

/**
 * One-shot error notices that survive the redirect after a metabox or term form save. Messages are kept
 * in a short lived transient per user and shown (escaped) on the next admin page. The messages are stored exactly as they were given (canonical English for the fixed sentences of the metabox and of a blocked
 * stored document); NoticeMessages gives a known one the language of the person when it is shown, and any other string is shown as it was stored.
 *
 * The one other kind of record is the tagged descriptor of add_meta_issues(): a compact, versioned array (see MetaIssueMessages) for an issue of the per object SEO fields that is recognized as one of the ten
 * validation branches of MetaSchema. It holds the rule, the path, the unknown token names and the canonical English sentence, and never a submitted value; MetaIssueMessages::render() checks it and makes the
 * sentence in the language of the person when it is shown.
 *
 * The third kind is the closed status record of add_technical_status(): exactly three keys (the marker TECHNICAL_KIND, the version 1 and a code of Result) for the refusal of the technical editor that has no issue to name.
 * It holds no sentence: render() accepts it only when the keys, the version and the declared code agree and then asks TechnicalPanel::message() for the sentence in the language of the person at that moment.
 *
 * The fourth and fifth kinds belong to the classic structured data box (add_schema_issues()): the closed status record of its refusal (exactly three keys, the marker SCHEMA_STATUS_KIND, the version 1 and a refusing code of the
 * advanced schema Result; render() asks SchemaEditor::message() for the sentence at that moment) and, after it, one descriptor of SchemaIssueMessages for each issue it recognizes (it holds the path, the code and the canonical
 * English sentence, never a submitted value; SchemaIssueMessages::render() checks it and says it in the language of the person when it is shown), or the issue as the classic string when it recognizes none.
 * A record that is none of these (not a string, not a descriptor or status record this version accepts) shows nothing.
 */
final class Notices {

	/**
	 * The marker of the status record of the technical editor.
	 */
	public const TECHNICAL_KIND = 'magneroseo.technical_status';

	/**
	 * The version of the status record shape.
	 */
	public const TECHNICAL_VERSION = 1;

	/**
	 * The marker of the status record of the structured data box.
	 */
	public const SCHEMA_STATUS_KIND = 'magneroseo.schema_status';

	/**
	 * The version of the structured data status record shape.
	 */
	public const SCHEMA_STATUS_VERSION = 1;

	private const LIFETIME = 120;

	/**
	 * The codes of Result that a status record may carry.
	 */
	private const TECHNICAL_CODES = array(
		Result::OK,
		Result::UNCHANGED,
		Result::FORBIDDEN,
		Result::NOT_FOUND,
		Result::INVALID,
		Result::STALE,
		Result::BLOCKED,
		Result::FAILED,
	);

	/**
	 * The codes of the advanced schema Result that a structured data status record may carry (the refusals: a change that was made or that changed nothing is never recorded).
	 */
	private const SCHEMA_CODES = array(
		SchemaResult::FORBIDDEN,
		SchemaResult::INVALID,
		SchemaResult::NOT_FOUND,
		SchemaResult::STALE,
		SchemaResult::BLOCKED,
		SchemaResult::OVER_CAPACITY,
		SchemaResult::FAILED,
	);

	/**
	 * Hooks the notice output.
	 */
	public function register(): void {
		add_action( 'admin_notices', array( $this, 'render' ) );
	}

	/**
	 * Stores error messages of the current user for the next admin page.
	 *
	 * @param string[] $messages Messages to show.
	 */
	public static function add( array $messages ): void {
		$user = get_current_user_id();

		if ( $user < 1 || array() === $messages ) {
			return;
		}

		set_transient( self::key( $user ), array_values( $messages ), self::LIFETIME );
	}

	/**
	 * Stores the validation issues of a patch of the per object SEO fields for the next admin page: the issues that MetaIssueMessages recognizes as a branch of MetaSchema as tagged descriptors (so the sentence
	 * has the language of the page that shows it), every other issue as its message, exactly as add() stores a string. Same user guard, key and lifetime as add(); no value of the patch is stored.
	 *
	 * @param Issue[]                 $issues     The issues that MetaSchema::validate() returned for $patch.
	 * @param array<array-key, mixed> $patch      The patch that was validated.
	 * @param array<array-key, mixed> $additional The registered variable names that the validation used.
	 */
	public static function add_meta_issues( array $issues, array $patch, array $additional = array() ): void {
		$user = get_current_user_id();

		if ( $user < 1 || array() === $issues ) {
			return;
		}

		$records = array();

		foreach ( $issues as $issue ) {
			$records[] = MetaIssueMessages::describe( $issue, $patch, $additional ) ?? $issue->message;
		}

		set_transient( self::key( $user ), $records, self::LIFETIME );
	}

	/**
	 * Stores the refusal of the technical editor that names no issue for the next admin page, as a closed status record (never as a sentence, so the page that shows it speaks the language of the person at that moment).
	 * A code that Result does not declare is stored as Result::FAILED, which shows the generic sentence TechnicalPanel::message() gives any code it does not know. Same user guard, key and lifetime as add().
	 *
	 * @param string $code A code of Result.
	 */
	public static function add_technical_status( string $code ): void {
		$user = get_current_user_id();

		if ( $user < 1 ) {
			return;
		}

		set_transient(
			self::key( $user ),
			array(
				array(
					'kind' => self::TECHNICAL_KIND,
					'v'    => self::TECHNICAL_VERSION,
					'code' => in_array( $code, self::TECHNICAL_CODES, true ) ? $code : Result::FAILED,
				),
			),
			self::LIFETIME
		);
	}

	/**
	 * Stores the refusal of the classic structured data box for the next admin page: first the closed status record of the code (never its sentence), then each issue as the descriptor of SchemaIssueMessages, or as the
	 * classic string (the path, a colon and the message) when that class does not recognize it or its path is too long. Nothing is translated here, so the page that shows the notice speaks the language of the person at that
	 * moment. A change that was made or that changed nothing (OK, UNCHANGED) stores nothing, and a code that is not a refusal of the advanced schema Result is stored as FAILED. Entries that are not issues are skipped. The caller
	 * has already cut the list to the most it lists. Same user guard, key, lifetime and one-shot overwrite as add(); nothing of the submitted form is stored beyond the words, the path and the code of the issues.
	 *
	 * @param string                  $code   A code of the advanced schema Result.
	 * @param array<array-key, mixed> $issues The issues of the refusal.
	 */
	public static function add_schema_issues( string $code, array $issues ): void {
		$user = get_current_user_id();

		if ( $user < 1 || SchemaResult::OK === $code || SchemaResult::UNCHANGED === $code ) {
			return;
		}

		$records = array(
			array(
				'kind' => self::SCHEMA_STATUS_KIND,
				'v'    => self::SCHEMA_STATUS_VERSION,
				'code' => in_array( $code, self::SCHEMA_CODES, true ) ? $code : SchemaResult::FAILED,
			),
		);

		foreach ( $issues as $issue ) {
			if ( $issue instanceof Issue ) {
				$records[] = SchemaIssueMessages::describe( $issue ) ?? ( '' === $issue->path ? '' : $issue->path . ': ' ) . $issue->message;
			}
		}

		set_transient( self::key( $user ), $records, self::LIFETIME );
	}

	/**
	 * Prints and clears the stored messages of the current user.
	 */
	public function render(): void {
		$user = get_current_user_id();

		if ( $user < 1 ) {
			return;
		}

		$messages = get_transient( self::key( $user ) );

		if ( ! is_array( $messages ) || array() === $messages ) {
			return;
		}

		delete_transient( self::key( $user ) );

		echo '<div class="notice notice-error is-dismissible"><p><strong>'
			. esc_html__( 'Magnero SEO: the SEO fields were not saved.', 'magnero-seo' )
			. '</strong></p><ul>';

		foreach ( $messages as $message ) {
			if ( is_string( $message ) ) {
				echo '<li>' . esc_html( NoticeMessages::message( $message ) ) . '</li>';
			} elseif ( is_array( $message ) ) {
				$text = MetaIssueMessages::render( $message ) ?? self::technical_text( $message ) ?? self::schema_status_text( $message ) ?? SchemaIssueMessages::render( $message );

				if ( null !== $text ) {
					echo '<li>' . esc_html( $text ) . '</li>';
				}
			}
		}

		echo '</ul></div>';
	}

	/**
	 * The sentence of a recorded technical status in the language of the moment, or null when the record is not a closed status record of this version with a declared code.
	 *
	 * @param array<array-key, mixed> $record A recorded array.
	 */
	private static function technical_text( array $record ): ?string {
		$keys = array_keys( $record );

		sort( $keys );

		if ( array( 'code', 'kind', 'v' ) !== $keys || self::TECHNICAL_KIND !== $record['kind'] || self::TECHNICAL_VERSION !== $record['v'] ) {
			return null;
		}

		$code = $record['code'];

		return is_string( $code ) && in_array( $code, self::TECHNICAL_CODES, true ) ? TechnicalPanel::message( $code ) : null;
	}

	/**
	 * The sentence of a recorded structured data status in the language of the moment, or null when the record is not a closed status record of this version with a refusing code.
	 *
	 * @param array<array-key, mixed> $record A recorded array.
	 */
	private static function schema_status_text( array $record ): ?string {
		$keys = array_keys( $record );

		sort( $keys );

		if ( array( 'code', 'kind', 'v' ) !== $keys || self::SCHEMA_STATUS_KIND !== $record['kind'] || self::SCHEMA_STATUS_VERSION !== $record['v'] ) {
			return null;
		}

		$code = $record['code'];

		return is_string( $code ) && in_array( $code, self::SCHEMA_CODES, true ) ? SchemaEditor::message( $code ) : null;
	}

	/**
	 * The transient name of the notices of a user.
	 *
	 * @param int $user User ID.
	 */
	private static function key( int $user ): string {
		return OwnedData::NOTICE_TRANSIENT_PREFIX . $user;
	}
}
