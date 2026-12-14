<?php
/**
 * Reads what SEOPress stored, without touching the plugin.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\Portability\Capacity;
use MagneroSEO\Domain\Portability\Provider;
use MagneroSEO\Domain\Portability\RedirectConverter;
use MagneroSEO\Domain\Portability\SeopressConverter;
use MagneroSEO\Domain\Portability\SourceFacts;

/**
 * The places, all by exact name: the post meta and term meta "_seopress_*" (SeopressConverter::KEYS; the key "yes" means a directive is ON); the settings
 * in the option "seopress_titles_option_name"; the redirects as posts of the type "seopress_404" (the title is the source) with the post meta
 * "_seopress_redirections_enabled", "_enabled_regex", "_type", "_value" and "_param", read by keyset on the post ID. The manual rich snippet of SEOPress Pro
 * ("_seopress_pro_rich_snippets_type" and "_faq") is a serialized value: it is unserialized without classes. Nothing of SEOPress is loaded, called or
 * hooked, and nothing is written.
 */
final class SeopressReader implements SourceReader {

	private const OPTION        = 'seopress_titles_option_name';
	private const REDIRECT      = 'seopress_404';
	private const REDIRECT_KEYS = array(
		'_seopress_redirections_enabled',
		'_seopress_redirections_enabled_regex',
		'_seopress_redirections_type',
		'_seopress_redirections_value',
		'_seopress_redirections_param',
	);

	/**
	 * The keys that hold a serialized value.
	 */
	private const SERIALIZED = array( '_seopress_pro_rich_snippets_faq' );

	/**
	 * Creates the reader.
	 *
	 * @param SourceDb $db The bounded database reads.
	 */
	public function __construct( private readonly SourceDb $db ) {
	}

	/**
	 * The identifier of the source.
	 */
	public function provider(): string {
		return Provider::SEOPRESS;
	}

	/**
	 * What SEOPress has on this site.
	 *
	 * @return array{posts: bool, terms: bool, settings: bool, redirects: bool}
	 */
	public function detect(): array {
		$keys = array( '_seopress_titles_title', '_seopress_titles_desc', '_seopress_robots_index', '_seopress_robots_canonical', '_seopress_analysis_target_kw' );

		return array(
			'posts'     => $this->db->any_meta( 'post', $keys ),
			'terms'     => $this->db->any_meta( 'term', $keys ),
			'settings'  => SourceDb::OPTION_ABSENT !== $this->db->option( self::OPTION, 1 )['state'],
			'redirects' => 0 !== count( $this->redirect_ids( 0, 1 ) ?? array() ),
		);
	}

	/**
	 * SEOPress has a site title of its own only as a template, not as a variable that differs from the name of the site.
	 */
	public function site_name_overridden(): bool {
		return false;
	}

	/**
	 * The stored values of up to one page of posts.
	 *
	 * @param array<int, int> $ids The post IDs.
	 * @return array<int, SourceFacts>
	 *
	 * @phpstan-param list<int> $ids
	 */
	public function post_facts( array $ids ): array {
		$out = array();

		foreach ( $this->db->meta( 'post', $ids, SeopressConverter::KEYS ) as $id => $rows ) {
			$values = FactBuilder::meta( $rows, self::SERIALIZED );
			$values = FactBuilder::with_image( $values, '_seopress_social_fb_img', '_seopress_social_fb_img_attachment_id' );
			$values = FactBuilder::with_image( $values, '_seopress_social_twitter_img', '_seopress_social_twitter_img_attachment_id' );

			$out[ $id ] = new SourceFacts( $values );
		}

		return $out;
	}

	/**
	 * The stored values of up to one page of terms.
	 *
	 * @param string          $taxonomy The taxonomy (every term ID is globally unique, so it only names the page).
	 * @param array<int, int> $ids      The term IDs.
	 * @return array<int, SourceFacts>
	 *
	 * @phpstan-param list<int> $ids
	 */
	public function term_facts( string $taxonomy, array $ids ): array {
		$out = array();

		foreach ( $this->db->meta( 'term', $ids, SeopressConverter::KEYS ) as $id => $rows ) {
			$values = FactBuilder::meta( $rows );
			$values = FactBuilder::with_image( $values, '_seopress_social_fb_img', '_seopress_social_fb_img_attachment_id' );
			$values = FactBuilder::with_image( $values, '_seopress_social_twitter_img', '_seopress_social_twitter_img_attachment_id' );

			$out[ $id ] = new SourceFacts( $values );
		}

		return $out;
	}

	/**
	 * The decoded settings option.
	 *
	 * @return array{status: string, source: array<string, mixed>}
	 */
	public function settings(): array {
		$read = $this->db->option( self::OPTION );

		if ( SourceDb::OPTION_ABSENT === $read['state'] ) {
			return array(
				'status' => 'absent',
				'source' => array(),
			);
		}

		if ( SourceDb::OPTION_LARGE === $read['state'] ) {
			return array(
				'status' => 'large',
				'source' => array(),
			);
		}

		// A database that failed is not an option that is absent: it is unreadable.
		$decoded = SourceDb::OPTION_OK === $read['state'] ? SafeData::stored( (string) $read['raw'] ) : array(
			'ok'    => false,
			'value' => null,
		);

		if ( ! $decoded['ok'] || ! is_array( $decoded['value'] ) ) {
			return array(
				'status' => 'unreadable',
				'source' => array(),
			);
		}

		return array(
			'status' => 'ok',
			'source' => array( 'titles' => $decoded['value'] ),
		);
	}

	/**
	 * One page of redirect records, by keyset on the post ID.
	 *
	 * @param int    $after     The post ID after which the page continues.
	 * @param int    $limit     How many posts at most.
	 * @param string $home_host The host of this site.
	 * @return array{status: string, records: list<array<string, mixed>>, next: int|null, skipped: int, large: int}
	 */
	public function redirects( int $after, int $limit, string $home_host ): array {
		$limit = max( 1, min( Capacity::READ_PAGE, $limit ) );
		$posts = $this->redirect_ids( $after, $limit );

		// The posts of the redirect type could not be listed: unreadable, never "there are no redirects".
		if ( null === $posts ) {
			return array(
				'status'  => 'unreadable',
				'records' => array(),
				'next'    => null,
				'skipped' => 0,
				'large'   => 0,
			);
		}

		if ( array() === $posts ) {
			return array(
				'status'  => $after > 0 ? 'ok' : 'absent',
				'records' => array(),
				'next'    => null,
				'skipped' => 0,
				'large'   => 0,
			);
		}

		$meta    = $this->db->meta( 'post', array_keys( $posts ), self::REDIRECT_KEYS );
		$records = array();
		$skipped = 0;
		$large   = 0;
		$last    = $after;

		foreach ( $posts as $id => $post ) {
			$last   = $id;
			$values = FactBuilder::meta( $meta[ $id ] ?? array() );

			// The database failed for the meta of this page: the whole page is unreadable (no rule is imported from the posts alone).
			if ( isset( $values['~err'] ) ) {
				return array(
					'status'  => 'unreadable',
					'records' => array(),
					'next'    => null,
					'skipped' => 0,
					'large'   => 0,
				);
			}

			// A value over the bound was never sent (a title or a meta value), or the rows of the fixed keys overflowed: the rule is not imported, and the first is
			// counted as too large.
			if ( $post['big'] || isset( $values['~big'] ) || isset( $values['~overflow'] ) ) {
				++$skipped;
				$large += $post['big'] || isset( $values['~big'] ) ? 1 : 0;

				continue;
			}

			if ( isset( $values['~dup'] ) || isset( $values['~bad'] ) ) {
				++$skipped;

				continue;
			}

			$record = RedirectConverter::seopress(
				array(
					'id'      => $id,
					'title'   => $post['title'],
					'status'  => $post['status'],
					'enabled' => $values['_seopress_redirections_enabled'] ?? '',
					'regex'   => $values['_seopress_redirections_enabled_regex'] ?? '',
					'type'    => $values['_seopress_redirections_type'] ?? null,
					'value'   => $values['_seopress_redirections_value'] ?? '',
					'param'   => $values['_seopress_redirections_param'] ?? 'exact_match',
				),
				$home_host
			);

			if ( null === $record ) {
				++$skipped;

				continue;
			}

			$record['row'] = $id;
			$records[]     = $record;
		}

		return array(
			'status'  => 'ok',
			'records' => $records,
			'next'    => count( $posts ) >= $limit ? $last : null,
			'skipped' => $skipped,
			'large'   => $large,
		);
	}

	/**
	 * A page of the posts of the redirect type: ID => title, status and whether the title was over the bound of a cell (the title is then not sent). The answer is
	 * proven (Proof): an empty list is a statement that ran and matched nothing.
	 *
	 * @param int $after The ID after which the page continues.
	 * @param int $limit How many at most.
	 * @return array<int, array{title: string, status: string, big: bool}>|null Null when the answer is not proven or a row is not what was asked for (an empty list means there are no more).
	 */
	private function redirect_ids( int $after, int $limit ): ?array {
		global $wpdb;

		$token = Proof::token();

		Proof::begin();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A bounded keyset read (by the primary key) of the posts of the one fixed type that SEOPress keeps its redirects in, with the token of this call and the left join of a constant row; WP_Query would hydrate them and a post type that is not registered (the plugin may be off) is not queryable.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT %s AS proof, p.ID AS id, IF( LENGTH( p.post_title ) > %d, NULL, p.post_title ) AS post_title, ( LENGTH( p.post_title ) > %d ) AS title_big, p.post_status AS post_status FROM ( SELECT 1 AS one ) AS d LEFT JOIN %i AS p ON p.post_type = %s AND p.ID > %d AND p.post_status IN ( %s, %s, %s, %s ) ORDER BY p.ID ASC LIMIT %d', $token, Capacity::SOURCE_CELL_BYTES, Capacity::SOURCE_CELL_BYTES, $wpdb->posts, self::REDIRECT, $after, 'publish', 'draft', 'pending', 'private', $limit ), ARRAY_A );

		$proven = Proof::rows( $rows, $token );

		if ( null === $proven ) {
			return null;
		}

		if ( Proof::is_miss( $proven[0], 'id' ) ) {
			return 1 === count( $proven ) ? array() : null;
		}

		$out  = array();
		$prev = $after;

		foreach ( $proven as $row ) {
			$big = '1' === (string) ( $row['title_big'] ?? '0' );

			if ( ! Proof::is_id( $row['id'] ?? null ) || (int) $row['id'] <= $prev || ! is_string( $row['post_status'] ?? null ) || ( ! $big && ! is_string( $row['post_title'] ?? null ) ) ) {
				return null;
			}

			$prev = (int) $row['id'];

			$out[ $prev ] = array(
				'title'  => $big ? '' : (string) $row['post_title'],
				'status' => $row['post_status'],
				'big'    => $big,
			);
		}

		return $out;
	}
}
