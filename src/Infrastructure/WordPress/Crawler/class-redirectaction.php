<?php
/**
 * CRL-03: turning a broken link of this site into a redirect rule, through the redirect management and nothing else.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Crawler;

use Closure;
use MagneroSEO\Domain\Crawler\Reason;
use MagneroSEO\Domain\Crawler\Result;
use MagneroSEO\Domain\Crawler\ResultState;
use MagneroSEO\Domain\Crawler\Target;
use MagneroSEO\Infrastructure\WordPress\Redirects\Management as RedirectsManagement;

/**
 * The redirect action of a result, in one place for the screen and the tools. It never writes a rule by itself, never touches SQL, an option, a route or a
 * file: the rule goes through the existing redirect management, whose own validation (the same one the rule screen uses: source, target, status, a rule
 * that redirects to itself) decides, and whose own permission closure asks the redirects permission again for the current person.
 *
 * The source of the rule is derived on the server from the stored result, never taken from the caller:
 *
 *  - only a result of an address ON THIS SITE whose answer was 404 or 410 (category "broken") is offered; a broken link to another site is never turned
 *    into a local rule (it would redirect visitors of this site's own path, which that link never was);
 *  - the person needs the CONTENT permission and the right to edit the source post, and the REDIRECTS permission; every check is answered the same way
 *    for a result that does not exist and one the person may not know about;
 *  - the link must still be in the source and the source must be the one the result was found in (the hash): a result whose link disappeared or whose source
 *    changed since the check is refused as stale, and the rule is never created from an outdated finding;
 *  - the rule is an exact rule for the path and the query of the broken address (a query is matched as written), with the status the caller chooses among
 *    the ones the rule model accepts, and the redirects module must be running: while it is not, a rule would never apply and the call is refused
 *    (redirects_off) instead of pretending the link is fixed;
 *  - a dry run builds and validates the rule exactly as a real call does and writes nothing; a real call needs an explicit confirmation.
 *
 * The target of the rule is text the person gives; it is never fetched or checked over the network here.
 */
final class RedirectAction {

	/**
	 * Creates the action.
	 *
	 * @param Store        $results   The stored history.
	 * @param SourceReader $sources   The reader of source posts.
	 * @param Rights       $rights    Who may do what.
	 * @param Closure      $redirects Returns the redirect management service (built on first use).
	 * @param Closure      $running   Returns whether the redirects module is running on this site.
	 * @phpstan-param Store<ResultState>             $results
	 * @phpstan-param Closure(): RedirectsManagement $redirects
	 * @phpstan-param Closure(): bool                $running
	 */
	public function __construct(
		private readonly Store $results,
		private readonly SourceReader $sources,
		private readonly Rights $rights,
		private readonly Closure $redirects,
		private readonly Closure $running,
	) {
	}

	/**
	 * Builds and validates the rule for a result and says what a real call would write. Nothing is written and nothing is sent.
	 *
	 * @param int    $user   The person.
	 * @param string $rid    The identifier of the result.
	 * @param string $target The target of the rule (a root-relative path or an absolute address).
	 * @param int    $status The status of the rule: 301, 302, 307, 308 or 410.
	 */
	public function preview( int $user, string $rid, string $target, int $status ): Result {
		$plan = $this->plan( $user, $rid, $target, $status );

		return $plan instanceof Result ? $plan : new Result(
			Result::OK,
			'preview',
			0,
			array(
				'source' => $plan['source'],
				'query'  => $plan['query'],
				'status' => $status,
				'target' => $target,
			)
		);
	}

	/**
	 * Creates the rule.
	 *
	 * @param int    $user    The person.
	 * @param string $rid     The identifier of the result.
	 * @param string $target  The target of the rule.
	 * @param int    $status  The status of the rule.
	 * @param bool   $confirm The explicit confirmation.
	 */
	public function create( int $user, string $rid, string $target, int $status, bool $confirm ): Result {
		$plan = $this->plan( $user, $rid, $target, $status );

		if ( $plan instanceof Result ) {
			return $plan;
		}

		if ( true !== $confirm ) {
			return new Result( Result::INVALID, 'confirm' );
		}

		$made = ( $this->redirects )()->create( $plan['input'] );

		if ( 'ok' !== $made['status'] ) {
			return match ( $made['status'] ) {
				'forbidden' => new Result( Result::FORBIDDEN ),
				'invalid_input' => new Result( Result::INVALID, self::issue_word( $made['issues'] ?? array() ) ),
				'duplicate' => new Result( Result::INVALID, 'duplicate' ),
				'schema' => new Result( Result::UNAVAILABLE, 'schema' ),
				default => new Result( Result::FAILED, 'redirect_rule' ),
			};
		}

		$rule_id = is_int( $made['id'] ?? null ) ? $made['id'] : 0;
		$marked  = 0;

		// Best effort: the row remembers which rule came from it, so the screen does not offer the action twice. The rule itself is already stored.
		if ( $rule_id > 0 ) {
			$done   = $this->results->update(
				static fn ( ResultState $history ): ?ResultState => $history->with_rule( $rid, $rule_id )
			);
			$marked = Store::settled( $done['status'] ) ? 1 : 0;
		}

		return new Result(
			Result::OK,
			'',
			0,
			array(
				'rule_id'    => $rule_id,
				'row_marked' => $marked,
			)
		);
	}

	/**
	 * Judges everything about the call and builds the rule input.
	 *
	 * @param int    $user   The person.
	 * @param string $rid    The identifier of the result.
	 * @param string $target The target of the rule.
	 * @param int    $status The status of the rule.
	 * @return Result|array{source: string, query: string, input: array<string, mixed>} The refusal, or the rule that would be written.
	 */
	private function plan( int $user, string $rid, string $target, int $status ): Result|array {
		$parts = ResultState::parse_rid( $rid );

		if ( null === $parts || ! $this->rights->content( $user ) || ! $this->rights->redirects( $user ) || ! $this->rights->post( $user, $parts[0] ) ) {
			return new Result( Result::FORBIDDEN );
		}

		$history = $this->results->read()['document'];

		if ( ! $history instanceof ResultState ) {
			return new Result( Result::BLOCKED, 'results' );
		}

		$row = $history->row( $rid );

		if ( null === $row ) {
			return new Result( Result::NOT_FOUND );
		}

		if ( true !== ( $this->running )() ) {
			return new Result( Result::UNAVAILABLE, 'redirects_off' );
		}

		if ( ! Reason::is_broken( $row['cl'] ) ) {
			return new Result( Result::INVALID, 'not_broken' );
		}

		if ( 1 !== $row['i'] ) {
			return new Result( Result::INVALID, 'not_internal' );
		}

		if ( $row['rd'] > 0 ) {
			return new Result( Result::INVALID, 'already_redirected' );
		}

		// The finding must still be true of the source: the same content and address, and the link still in it.
		$scan = $this->sources->read( $parts[0] );

		if ( ! $scan->ok() || $scan->hash !== $row['sh'] || ! isset( $scan->candidates[ $parts[1] ] ) || ! $scan->candidates[ $parts[1] ]->internal ) {
			return new Result( Result::STALE, 'source_changed' );
		}

		$address = Target::parse( $row['u'] );

		if ( is_string( $address ) || $address->key() !== $parts[1] ) {
			return new Result( Result::STALE, 'source_changed' );
		}

		$input = array(
			'source'      => $address->path,
			'target'      => $target,
			'status'      => $status,
			'match_type'  => 'exact',
			'query'       => $address->query ?? '',
			'query_mode'  => 'exact',
			'ignore_case' => false,
			'enabled'     => true,
		);

		$parsed = RedirectsManagement::parse( $input );

		if ( null === $parsed['rule'] || null === $parsed['schedule'] ) {
			return new Result( Result::INVALID, self::issue_word( $parsed['issues'] ) );
		}

		return array(
			'source' => $address->path,
			'query'  => $address->query ?? '',
			'input'  => $input,
		);
	}

	/**
	 * The fixed word of the first issue of a refused rule (the codes of the rule model, never its message or the value that was refused).
	 *
	 * @param array<array-key, mixed> $issues The issues.
	 */
	private static function issue_word( array $issues ): string {
		foreach ( $issues as $issue ) {
			$code = is_object( $issue ) && isset( $issue->code ) && is_string( $issue->code ) ? $issue->code : '';

			if ( Reason::is_word( $code ) ) {
				return $code;
			}
		}

		return 'rule';
	}
}
