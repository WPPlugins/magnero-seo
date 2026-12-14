<?php
/**
 * The storage names of the analysis, link, audit and queue modules.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\Queue;

use InvalidArgumentException;

/**
 * The exact option names, post meta keys and cron hooks these modules use. They are given by the one place that owns the list of
 * stored names (OwnedData), so that uninstall deletes exactly what is written; nothing here names a row itself. The constructor
 * refuses a name that is not a plain product name or is used twice.
 */
final class StorageNames {

	/**
	 * Creates the names.
	 *
	 * @param string $jobs_option    Option of the queue document (jobs and history).
	 * @param string $lock_option    Option of the queue lock.
	 * @param string $links_option   Option of the link scan state (generation).
	 * @param string $audit_option   Option of the audit summary and history.
	 * @param string $ignored_option Option of the audit ignore list.
	 * @param string $focus_meta     Post meta key of the focus keyphrases and cornerstone mark.
	 * @param string $analysis_meta  Post meta key of the stored analysis result.
	 * @param string $links_meta     Post meta key of the links and images of a post.
	 * @param string $audit_meta     Post meta key of the audit issues of a post.
	 * @param string $tick_hook      Cron hook of the queue tick.
	 * @param string $post_hook      Cron hook of the single post re-analysis after a save.
	 * @throws InvalidArgumentException When a name is not a plain product name or is used twice.
	 */
	public function __construct(
		public readonly string $jobs_option,
		public readonly string $lock_option,
		public readonly string $links_option,
		public readonly string $audit_option,
		public readonly string $ignored_option,
		public readonly string $focus_meta,
		public readonly string $analysis_meta,
		public readonly string $links_meta,
		public readonly string $audit_meta,
		public readonly string $tick_hook,
		public readonly string $post_hook,
	) {
		$all = array( $jobs_option, $lock_option, $links_option, $audit_option, $ignored_option, $focus_meta, $analysis_meta, $links_meta, $audit_meta, $tick_hook, $post_hook );

		foreach ( array( $jobs_option, $lock_option, $links_option, $audit_option, $ignored_option, $tick_hook, $post_hook ) as $name ) {
			if ( 1 !== preg_match( '/^magneroseo_[a-z0-9_]{1,50}$/D', $name ) ) {
				throw new InvalidArgumentException( 'A storage name is not a plain product name.' );
			}
		}

		foreach ( array( $focus_meta, $analysis_meta, $links_meta, $audit_meta ) as $key ) {
			if ( 1 !== preg_match( '/^_magneroseo_[a-z0-9_]{1,50}$/D', $key ) ) {
				throw new InvalidArgumentException( 'A meta key is not a plain product key.' );
			}
		}

		if ( count( $all ) !== count( array_unique( $all ) ) ) {
			throw new InvalidArgumentException( 'A storage name is used twice.' );
		}
	}
}
