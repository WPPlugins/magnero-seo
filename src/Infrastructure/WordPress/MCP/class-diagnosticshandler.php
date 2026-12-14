<?php
/**
 * The tools of the diagnostics.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\MCP;

use MagneroSEO\Domain\Diagnostics\Result;
use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\MCP\Outcome;
use MagneroSEO\Infrastructure\WordPress\Diagnostics\Management;

/**
 * Delegates to the one management service of the diagnostics, which is handed in (never found through a global, a request or an option): the very object the audit screen uses.
 * The management asks WHO is calling for every call (the permission of each operation, the right "manage_options" for everything that changes the site, and the right to edit the
 * post of every page a call names), carries the real revisions (compare-and-swap, STALE otherwise) and holds every rule; the tools add none of their own, so the screen and the
 * tools cannot disagree. A tool never takes an option name, a query, a file or the address of a page: the answer carries counters, fixed words and cleaned values, never a
 * response body, a header or a message of another server.
 *
 * The Guard has already applied the server's switches (read-only mode, dry runs allowed) and the permission of the tool; this class only maps the answers.
 */
final class DiagnosticsHandler implements Handler {

	/**
	 * Creates the handler.
	 *
	 * @param Management $management The management service of the diagnostics.
	 */
	public function __construct( private readonly Management $management ) {
	}

	/**
	 * Runs one tool.
	 *
	 * @param string               $tool The tool name.
	 * @param array<string, mixed> $args The validated input.
	 * @param bool                 $dry  Whether the call is a dry run.
	 */
	public function call( string $tool, array $args, bool $dry ): Outcome {
		$revision = isset( $args['expected_revision'] ) && is_int( $args['expected_revision'] ) ? $args['expected_revision'] : 0;
		$confirm  = true === ( $args['confirm'] ?? false );
		$text     = isset( $args['text'] ) && is_string( $args['text'] ) ? $args['text'] : '';
		$post_id  = isset( $args['post_id'] ) && is_int( $args['post_id'] ) ? $args['post_id'] : 0;
		$job_id   = isset( $args['job_id'] ) && is_string( $args['job_id'] ) ? $args['job_id'] : '';
		$rule     = isset( $args['rule'] ) && is_string( $args['rule'] ) ? $args['rule'] : '';
		$restore  = true === ( $args['restore'] ?? false );

		return match ( $tool ) {
			'diagnostics-status' => $this->status(),
			'diagnostics-findings' => $this->findings( $args ),
			'diagnostics-rules-get' => $this->rules_get(),
			'diagnostics-rules-preview' => self::result( $this->management->rules_preview( $text ), false, true ),
			'diagnostics-rules-save' => self::result( $this->management->rules_save( $text, $revision, $dry, $confirm ), $dry ),
			'diagnostics-rules-restore' => self::result( $this->management->rules_restore( isset( $args['revision_id'] ) && is_int( $args['revision_id'] ) ? $args['revision_id'] : 0, $revision, $dry, $confirm ), $dry ),
			'diagnostics-rules-import-preview' => self::result( $this->management->import_preview( isset( $args['url'] ) && is_string( $args['url'] ) ? $args['url'] : '', $confirm ) ),
			'diagnostics-rules-import-apply' => self::result( $this->management->import_apply( isset( $args['digest'] ) && is_string( $args['digest'] ) ? $args['digest'] : '', $revision, $dry, $confirm ), $dry ),
			'diagnostics-configure' => self::result( $this->management->configure( array_key_exists( 'enabled', $args ) ? (bool) $args['enabled'] : null, array_key_exists( 'http', $args ) ? (bool) $args['http'] : null, isset( $args['gap'] ) && is_int( $args['gap'] ) ? $args['gap'] : null, $revision, $confirm ) ),
			'diagnostics-crumbs' => self::result( $this->management->crumbs( true === ( $args['on'] ?? false ), isset( $args['home'] ) && is_string( $args['home'] ) ? $args['home'] : '', isset( $args['separator'] ) && is_string( $args['separator'] ) ? $args['separator'] : '', $revision ) ),
			'diagnostics-check-robots' => self::result( $this->management->check_robots( $confirm ) ),
			'diagnostics-check-sitemaps' => self::result( $this->management->check_sitemaps( $confirm ) ),
			'diagnostics-check-page' => self::result( $this->management->check_page( $post_id, $confirm ) ),
			'diagnostics-live-start' => self::result( $this->management->live_start( $confirm ) ),
			'diagnostics-live-tick' => self::result( $this->management->live_tick( $confirm ) ),
			'diagnostics-live-cancel' => self::result( $this->management->live_cancel( $job_id ) ),
			'diagnostics-live-retry' => self::result( $this->management->live_retry( $job_id ) ),
			'diagnostics-ignore-rule' => self::result( $this->management->ignore( $restore ? 'unignore_rule' : 'ignore_rule', $rule, 0 ) ),
			'diagnostics-ignore-post' => self::result( $this->management->ignore( $restore ? 'unignore_post' : 'ignore_post', $rule, $post_id ) ),
			'diagnostics-breadcrumb' => self::result( $this->management->breadcrumb_preview( $post_id ), false, true ),
			default => Outcome::refused( Outcome::UNAVAILABLE ),
		};
	}

	/**
	 * The state of the diagnostics, with the times as UTC text.
	 */
	private function status(): Outcome {
		$snapshot = $this->management->snapshot();

		if ( null === $snapshot ) {
			return Outcome::refused( Outcome::FORBIDDEN );
		}

		$live = $snapshot['live'];

		if ( is_array( $live['job'] ?? null ) ) {
			$live['job']['created']  = Views::time( (int) $live['job']['created'] );
			$live['job']['finished'] = Views::time( (int) $live['job']['finished'] );
		}

		if ( is_array( $live['run'] ?? null ) ) {
			$live['run']['at'] = Views::time( (int) $live['run']['at'] );
		}

		if ( is_array( $live['last'] ?? null ) ) {
			$live['last']['at']  = Views::time( (int) $live['last']['at'] );
			$live['last']['end'] = Views::time( (int) $live['last']['end'] );
		}

		$live['history'] = array_map(
			static fn ( array $line ): array => array( 'at' => Views::time( (int) $line['at'] ) ) + $line,
			is_array( $live['history'] ?? null ) ? $live['history'] : array()
		);

		$snapshot['live'] = $live;

		if ( isset( $snapshot['stored']['finished'] ) && (int) $snapshot['stored']['finished'] > 0 ) {
			$snapshot['stored']['finished'] = Views::time( (int) $snapshot['stored']['finished'] );
		}

		return Outcome::read( array( 'diagnostics' => $snapshot ) );
	}

	/**
	 * One page of the findings the caller may see.
	 *
	 * @param array<string, mixed> $args The validated input.
	 */
	private function findings( array $args ): Outcome {
		$page = $this->management->results_page(
			isset( $args['page'] ) && is_int( $args['page'] ) ? $args['page'] : 1,
			isset( $args['rule'] ) && is_string( $args['rule'] ) ? $args['rule'] : '',
			isset( $args['status'] ) && is_string( $args['status'] ) ? $args['status'] : ''
		);

		if ( null === $page ) {
			return Outcome::refused( Outcome::FORBIDDEN );
		}

		foreach ( $page['rows'] as $index => $row ) {
			$page['rows'][ $index ]['at'] = Views::time( (int) $row['at'] );
		}

		return Outcome::read( array( 'findings' => $page ) );
	}

	/**
	 * The authored rules and their revisions.
	 */
	private function rules_get(): Outcome {
		$state = $this->management->rules_state();

		if ( null === $state ) {
			return Outcome::refused( Outcome::FORBIDDEN );
		}

		if ( isset( $state['at'] ) ) {
			$state['at'] = (int) $state['at'] > 0 ? Views::time( (int) $state['at'] ) : null;
		}

		$state['history'] = array_map(
			static fn ( array $entry ): array => array( 'at' => Views::time( (int) $entry['at'] ) ) + $entry,
			is_array( $state['history'] ?? null ) ? $state['history'] : array()
		);

		return Outcome::read( array( 'rules' => $state ) );
	}

	/**
	 * The outcome of a call: counters, fixed words and cleaned values, never a body, a header or a message of another server.
	 *
	 * @param Result $result What the management answered.
	 * @param bool   $dry    Whether the call was a dry run (a preview is not an attempted write).
	 * @param bool   $read   Whether the tool is a read tool.
	 */
	private static function result( Result $result, bool $dry = false, bool $read = false ): Outcome {
		$data = array( 'revision' => $result->revision ) + $result->data;

		if ( '' !== $result->detail ) {
			$data['note'] = $result->detail;
		}

		return match ( $result->code ) {
			Result::OK => $read ? Outcome::read( $data ) : ( $dry ? Outcome::preview( $data ) : Outcome::done( $data, 1 ) ),
			Result::NOTHING => Outcome::done( $data, 0 ),
			Result::FORBIDDEN => Outcome::refused( Outcome::FORBIDDEN ),
			Result::NOT_FOUND => Outcome::refused( Outcome::NOT_FOUND ),
			Result::INVALID => self::invalid( $result ),
			Result::STALE => Outcome::refused( Outcome::STALE, array(), true, $result->detail ),
			Result::BLOCKED => Outcome::refused( Outcome::BLOCKED, array(), true, $result->detail ),
			Result::BUSY => Outcome::refused( Outcome::BUSY, array(), true, $result->detail ),
			Result::DISABLED, Result::UNAVAILABLE => Outcome::refused( Outcome::UNAVAILABLE, array(), false, $result->detail ),
			default => Outcome::refused( Outcome::FAILED, array(), true, $result->detail ),
		};
	}

	/**
	 * The refusal of an input: the name of the field when the detail names one, the issues of a refused text, a fixed word otherwise.
	 *
	 * @param Result $result The answer.
	 */
	private static function invalid( Result $result ): Outcome {
		$field = match ( $result->detail ) {
			'confirm' => 'confirm',
			'nothing' => 'enabled',
			'gap' => 'gap',
			'home' => 'home',
			'separator' => 'separator',
			'url' => 'url',
			'rules', 'too_large' => 'text',
			'preview' => 'digest',
			'rule' => 'rule',
			default => '',
		};
		$issues = array();

		foreach ( array_slice( is_array( $result->data['issues'] ?? null ) ? $result->data['issues'] : array(), 0, 20 ) as $issue ) {
			if ( is_array( $issue ) && isset( $issue['code'], $issue['line'] ) ) {
				$issues[] = new Issue( 'text', 1 === preg_match( '/\A[a-z0-9_]{1,40}\z/D', (string) $issue['code'] ) ? (string) $issue['code'] : 'invalid', 'Line ' . (int) $issue['line'] . ' of the text was refused.' );
			}
		}

		if ( array() === $issues && '' !== $field ) {
			$issues[] = new Issue( $field, 'invalid', 'This field was refused.' );
		}

		return Outcome::refused( Outcome::INVALID, $issues, false, array() === $issues ? $result->detail : '' );
	}
}
