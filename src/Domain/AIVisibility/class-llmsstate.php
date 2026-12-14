<?php
/**
 * The states of the llms.txt guide.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AIVisibility;

/**
 * The fixed words that say what the guide is right now. They are what the status, the preview and the endpoint report, so that nothing is told as "served" that was not.
 *
 *  - OK: the guide was made and fits its bounds.
 *  - DISABLED: the module or the guide is off, or no group is chosen. Nothing is served and nothing is read.
 *  - SITE_PRIVATE: the site asks search engines not to index it, so the guide is not published (the same protection every public output of the product has).
 *  - SUBPATH_HOME: the site's address has a path: this build serves the guide only at the root of the home address, so it is not served (a guide at a sub path is not offered).
 *  - NO_CONTENT: nothing public was left to name. An empty guide is not published as a healthy file.
 *  - OVER_BUDGET: more entries or bytes than the bounds allow. The guide is not cut and served half.
 *  - SCAN_LIMIT: a group could not be completed inside the rows that may be scanned for it; the guide is not served as if it were complete.
 *  - UNREADABLE: a reader failed (the query, the stored rows, the settings).
 *
 * The physical file is a separate fact: a file named llms.txt in the web root is answered by the web server before WordPress runs, so the guide of this product is then never seen at that address. The product can only
 * ask whether such a file exists in the folders it can look at (FILE_* words), and when it cannot look the answer is UNKNOWN: a served virtual guide is never claimed in that case.
 */
final class LlmsState {

	/**
	 * The states of the guide.
	 */
	public const OK           = 'ok';
	public const DISABLED     = 'disabled';
	public const SITE_PRIVATE = 'site_private';
	public const SUBPATH_HOME = 'subpath_home';
	public const NO_CONTENT   = 'no_content';
	public const OVER_BUDGET  = 'over_budget';
	public const SCAN_LIMIT   = 'scan_limit';
	public const UNREADABLE   = 'unreadable';

	/**
	 * The answers about a physical file.
	 */
	public const FILE_PRESENT = 'present';
	public const FILE_ABSENT  = 'absent';
	public const FILE_UNKNOWN = 'unknown';
}
