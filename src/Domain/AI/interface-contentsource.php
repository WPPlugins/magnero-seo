<?php
/**
 * The one door to the content of an object that may be sent to the model, as the live checks of an approval see it.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AI;

/**
 * What the live checks of an approval (the basis of a draft, the eligibility of a batch) need to know about an object: the content it holds NOW for a person, or the fixed word of why it cannot be read. An
 * implementation applies every protection (kind, rights, status, type) before it reads a word, grants no consent and writes nothing.
 */
interface ContentSource {

	/**
	 * Reads the content of an object for a kind of suggestion, or says why it cannot be read.
	 *
	 * @param string   $kind      The kind.
	 * @param int      $object_id The object (a post, or an attachment for the alternative text).
	 * @param Settings $settings  The settings (the post types that were chosen).
	 * @param int      $user      The person the content is read for.
	 * @return Content|string The content, or the word of the refusal.
	 */
	public function read( string $kind, int $object_id, Settings $settings, int $user ): Content|string;
}
