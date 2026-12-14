<?php
/**
 * The one extra question the Guard asks about an image of the media library.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\MCP;

use WP_Error;

/**
 * An optional seam beside Rights: whether the current user may edit ONE attachment of the media library, and holds the permission when one is given. It exists only for the preview of an image suggestion (the tool
 * ai-suggestion-preview with kind alt), whose post_id names an attachment: the general post right (Rights::edit_post) is made for the post types of the SEO data and must stay as it is, so an attachment is never
 * judged by it and never reaches the ordinary post tools. A Rights that does not also implement this interface cannot answer the question, and the Guard then refuses the image preview (absence denies).
 * An answer other than exactly true is a refusal (a WP_Error with its HTTP status).
 */
interface AttachmentRights {

	/**
	 * Whether the current user may edit one attachment, and holds the permission when one is given. The object right comes first.
	 *
	 * @param int         $id         The attachment ID.
	 * @param string|null $permission A Permission constant, null for the object right alone.
	 */
	public function edit_attachment( int $id, ?string $permission ): true|WP_Error;
}
