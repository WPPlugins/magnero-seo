<?php
/**
 * The index status of posts from the stored URL Inspection results, and the one inspection of a post the editor can ask for.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analytics\GoogleTools;

use Closure;
use MagneroSEO\Domain\Analytics\GoogleTools\IndexStatus;
use MagneroSEO\Domain\Connections\Result;
use Throwable;

/**
 * The thin door the "Google index" column of the post lists and the box of the block editor use over the Google tools services (the very objects of the Analytics screen and the MCP tools: no second
 * store, client, token or queue). It adds no right and no read of its own:
 *
 *  - read() is Management::inspection_posts(): ONE read of the stored results for all the posts that are asked for (the REPORTS permission, the right on each post and the public address of each are
 *    asked there, under the direct and under the central backend alike), reduced to the few members the two surfaces show: the status word (IndexStatus), the verdict, the coverage sentence Google gave,
 *    the time of the last crawl, the time the result was observed, whether it is older than the tools keep it fresh and the link to the Search Console page. Nothing is asked of Google.
 *  - order() is the same read for every stored post, ranked by IndexStatus::rank() (and the newest result first inside a rank), the order a sorted list needs; nothing else is kept.
 *  - inspect() is Actions::inspect() for ONE post, the existing inspection flow with its own budget (400 a day, 20 a minute), its entitlement, its address policy and its storing. Under the direct backend the
 *    request is made now and the stored result is read again; under the central backend the unit is queued and the answer says "queued" (it is never shown as finished).
 *
 * The services are asked for through a closure and only when a surface needs them; when they do not exist, every answer is "not available" and the surface shows nothing instead of a guess.
 */
final class IndexStatusService implements IndexStatusSource {

	/**
	 * Creates the door.
	 *
	 * @param Closure $services Gives the Google tools services of the site, or null when they do not exist on this request.
	 *
	 * @phpstan-param Closure(): (Services|null) $services
	 */
	public function __construct( private readonly Closure $services ) {
	}

	/**
	 * The stored status of some posts (or of every stored post).
	 *
	 * @param list<int>|null $ids The post IDs, null for every stored post.
	 * @return array{ok: bool, code: string, rows: array<int, array<string, mixed>>} Not ok: the code of the refusal (or "unavailable"), no rows.
	 */
	public function read( ?array $ids ): array {
		$tools = $this->tools();

		if ( null === $tools ) {
			return self::refusal( 'unavailable' );
		}

		try {
			$answer = $tools->management->inspection_posts( $ids );
		} catch ( Throwable ) {
			return self::refusal( Result::FAILED );
		}

		if ( ! $answer->is_ok() ) {
			return self::refusal( $answer->result->code );
		}

		$rows = array();
		$list = is_array( $answer->data['posts'] ?? null ) ? $answer->data['posts'] : array();

		foreach ( $list as $id => $view ) {
			if ( is_int( $id ) && is_array( $view ) ) {
				$rows[ $id ] = self::slim( $view );
			}
		}

		return array(
			'ok'   => true,
			'code' => '',
			'rows' => $rows,
		);
	}

	/**
	 * The IDs of every post that has a stored result, in the order of a sorted list: ascending puts the pages that need a look first (not indexed, indexed with issues, indexed, unknown), descending the reverse.
	 *
	 * @param bool $ascending Whether the order is ascending.
	 * @return list<int>
	 */
	public function order( bool $ascending ): array {
		$read = $this->read( null );

		if ( ! $read['ok'] ) {
			return array();
		}

		return self::ranked( $read['rows'], $ascending );
	}

	/**
	 * The post IDs of some rows in the order of a sorted list: by IndexStatus::rank(), the newest result first inside a rank and the lower ID first after that (so the order never depends on the order the rows came
	 * in); descending is exactly the reverse.
	 *
	 * @param array<int, array<string, mixed>> $rows      The slim rows by post ID.
	 * @param bool                             $ascending Whether the order is ascending.
	 * @return list<int>
	 */
	public static function ranked( array $rows, bool $ascending ): array {
		$ids = array_keys( $rows );

		usort(
			$ids,
			static function ( int $a, int $b ) use ( $rows ): int {
				$by_rank = IndexStatus::rank( (string) $rows[ $a ]['status'] ) <=> IndexStatus::rank( (string) $rows[ $b ]['status'] );

				if ( 0 !== $by_rank ) {
					return $by_rank;
				}

				$by_age = (int) $rows[ $b ]['observed_at'] <=> (int) $rows[ $a ]['observed_at'];

				return 0 !== $by_age ? $by_age : $a <=> $b;
			}
		);

		return $ascending ? $ids : array_reverse( $ids );
	}

	/**
	 * Inspects one post now (or queues the inspection under the central backend), through the existing flow.
	 *
	 * @param int $id The post ID.
	 * @return array{ok: bool, queued: bool, code: string, detail: string} The outcome: ok with queued true for a queued unit, not ok with the code and the detail word of the refusal.
	 */
	public function inspect( int $id ): array {
		$tools = $this->tools();

		if ( null === $tools || $id < 1 ) {
			return array(
				'ok'     => false,
				'queued' => false,
				'code'   => null === $tools ? 'unavailable' : Result::INVALID,
				'detail' => '',
			);
		}

		try {
			$answer = $tools->actions->inspect( 'post', $id, false );
		} catch ( Throwable ) {
			return array(
				'ok'     => false,
				'queued' => false,
				'code'   => Result::FAILED,
				'detail' => '',
			);
		}

		return array(
			'ok'     => $answer->is_ok(),
			'queued' => $answer->is_ok() && 'queued' === $answer->result->detail,
			'code'   => $answer->is_ok() ? '' : $answer->result->code,
			'detail' => $answer->result->detail,
		);
	}

	/**
	 * What a surface shows of one stored result.
	 *
	 * @param array<array-key, mixed> $view A stored view (Views::inspection() or Views::central_inspection()).
	 * @return array{status: string, verdict: string, coverage: string, last_crawl: int, observed_at: int, stale: bool, link: string, backend: string}
	 */
	public static function slim( array $view ): array {
		$result = is_array( $view['result'] ?? null ) ? $view['result'] : array();
		$crawl  = $result['last_crawl'] ?? null;

		return array(
			'status'      => IndexStatus::of_array( $result ),
			'verdict'     => is_string( $result['verdict'] ?? null ) ? $result['verdict'] : 'unknown',
			'coverage'    => is_string( $result['coverage'] ?? null ) ? $result['coverage'] : '',
			'last_crawl'  => is_int( $crawl ) ? $crawl : 0,
			'observed_at' => is_int( $view['observed_at'] ?? null ) ? $view['observed_at'] : 0,
			'stale'       => true === ( $view['stale'] ?? null ),
			'link'        => is_string( $result['link'] ?? null ) ? $result['link'] : '',
			'backend'     => 'central' === ( $view['backend'] ?? null ) ? 'central' : 'direct',
		);
	}

	/**
	 * The services, or null when they do not exist.
	 *
	 * @return Services|null
	 */
	private function tools(): ?Services {
		try {
			$tools = ( $this->services )();
		} catch ( Throwable ) {
			return null;
		}

		return $tools instanceof Services ? $tools : null;
	}

	/**
	 * A refusal without rows.
	 *
	 * @param string $code The code.
	 * @return array{ok: bool, code: string, rows: array<int, array<string, mixed>>}
	 */
	private static function refusal( string $code ): array {
		return array(
			'ok'   => false,
			'code' => $code,
			'rows' => array(),
		);
	}
}
