<?php
/**
 * The bounds of the technical module.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Technical;

/**
 * Every number the technical module bounds itself by, in one place. A value over a bound is refused or left alone, never cut into something the owner did not write.
 */
final class Limits {

	/**
	 * The most bytes the stored document of the technical settings takes.
	 */
	public const DOCUMENT_BYTES = 8192;

	/**
	 * The most bytes one verification code takes. A product bound for a value that goes into one attribute, not the length of any provider's code.
	 */
	public const VERIFICATION_CODE_BYTES = 512;

	/**
	 * The most characters a template of the text of an image takes.
	 */
	public const MEDIA_TEMPLATE_CHARS = 200;

	/**
	 * The most characters the text that is written into an "alt" attribute takes, and into a "title" attribute.
	 */
	public const ALT_CHARS = 200;

	public const TITLE_CHARS = 200;

	/**
	 * The most bytes of a text (a post, a block) the image filter reads, and the most images of one text it changes. A text over either bound is returned exactly as it
	 * came, and the reason is kept as a diagnostic.
	 */
	public const CONTENT_BYTES = 524288;

	public const IMAGES_PER_CONTENT = 1000;

	/**
	 * The most DIFFERENT attachments one text may name before the image filter leaves it as it came (the facts of the attachments are read in batches of a fixed number of statements, so
	 * what is read is bounded by this number and not by the number of images), and the most generated sizes one attachment may have: an attachment with more is not read partly, its
	 * images are left as they are.
	 */
	public const ATTACHMENTS_PER_CONTENT = 50;

	public const SIZES_PER_ATTACHMENT = 64;

	/**
	 * What the reader of the facts of attachments (AttachmentFacts) may take from the database in ONE request, whatever the number of texts and images of the request: the most
	 * different attachments it describes, the most rows of posts it reads (the attachments and the parents it follows), and the most bytes of text it moves into PHP (titles, stored
	 * file names and stored metadata, counted before they are moved). A request that meets one of them leaves the images it has not described as they are, and nothing more is read.
	 */
	public const FACT_ATTACHMENTS_PER_REQUEST = 200;

	public const FACT_ROWS_PER_REQUEST = 800;

	public const FACT_BYTES_PER_REQUEST = 2097152;

	/**
	 * The most bytes one stored value of an attachment may have for the reader to take it: the stored file path, the title of the attachment (the post column that a template uses) and
	 * the stored metadata. A value over its bound is never moved into PHP and never cut: the attachment is left as it is. The metadata may also have at most METADATA_ENTRIES entries
	 * at its top level and at most SIZES_PER_ATTACHMENT generated sizes, and no file name in it may be longer than FILE_NAME_BYTES.
	 */
	public const FILE_BYTES = 1024;

	public const TITLE_BYTES = 2048;

	public const METADATA_BYTES = 65536;

	public const METADATA_ENTRIES = 64;

	public const FILE_NAME_BYTES = 255;

	/**
	 * The most characters a template of the text before or after a post in a feed takes, and the most characters one value of a placeholder may bring.
	 */
	public const FEED_TEMPLATE_CHARS = 500;

	public const FEED_VALUE_CHARS = 300;

	/**
	 * The most parents of attachments that are followed to find the page an attachment belongs to (an attachment of an attachment of ...): the loop of the attachment page policy goes up to
	 * PARENT_HOPS + 1 parents, and the proof that an attachment is public (AttachmentFacts) follows the same number of parents, one statement for each step.
	 */
	public const PARENT_HOPS = 3;

	/**
	 * The lists of the links group of the settings: the most path prefixes that make a link sponsored and the most bytes of one, the most hosts that are never treated as external and the
	 * most bytes of one (the length of a DNS name), and the most bytes all the entries of ONE list take together (so the stored document stays within DOCUMENT_BYTES).
	 */
	public const LINK_PREFIXES = 20;

	public const LINK_PREFIX_BYTES = 100;

	public const LINK_HOSTS = 20;

	public const LINK_HOST_BYTES = 253;

	public const LINK_LIST_BYTES = 2048;

	/**
	 * The most links one text (a post, a block) the link filter reads. A text with more, or over CONTENT_BYTES, is returned exactly as it came, and the reason is kept as a diagnostic.
	 */
	public const LINKS_PER_CONTENT = 2000;

	/**
	 * The most diagnostics one request keeps.
	 */
	public const DIAGNOSTICS = 20;
}
