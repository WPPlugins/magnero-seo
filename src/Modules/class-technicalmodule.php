<?php
/**
 * The technical module: advanced robots directives, prev and next links, image text, attachment pages, verification tags, feeds and the attributes of the links of a text.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Modules;

use MagneroSEO\Contracts\Module;
use MagneroSEO\Infrastructure\WordPress\Technical\AttachmentPages;
use MagneroSEO\Infrastructure\WordPress\Technical\FeedOutput;
use MagneroSEO\Infrastructure\WordPress\Technical\LinkOutput;
use MagneroSEO\Infrastructure\WordPress\Technical\MediaOutput;
use MagneroSEO\Infrastructure\WordPress\Technical\PaginationOutput;
use MagneroSEO\Infrastructure\WordPress\Technical\RobotsOutput;
use MagneroSEO\Infrastructure\WordPress\Technical\VerificationOutput;

/**
 * Adapter of the six outputs of the technical module (and the seventh, the links of a text, when the composition gives it) to the module registry. It needs no other module: every output asks the shared head ownership (HeadOutput::should_run(), the answer
 * the head itself asks) and the stored settings of the module, and none reads anything of another module. The outputs of an HTML page ask it directly (the robots output)
 * or through the HTML-page gate (FrontGate::html_page(), which refuses feeds on purpose; the links output too); the feed output is a different request context and is given a feed gate of its own by the composition
 * (the same head answer plus the guards that make a feed safe), which it asks again at every use and without which it does nothing. Construction does nothing; register() only asks each output to hook what the
 * stored choices ask for, so with the module off nothing of it is hooked, read, queried or printed, and with the module on a feature that was not chosen hooks nothing either (a
 * changed choice takes effect on the next request). The module's switch is the "enabled" key of its settings document (off by default); the bootstrap hands it to the registry as the
 * override for the id "technical", and every output checks it again itself, so a registry without that override still prints and changes nothing while the document says off.
 */
final class TechnicalModule implements Module {

	/**
	 * Creates the module.
	 *
	 * @param RobotsOutput       $robots       The advanced robots directives.
	 * @param PaginationOutput   $pagination   The prev and next links.
	 * @param MediaOutput        $media        The text of images.
	 * @param AttachmentPages    $attachments  The policy of attachment pages.
	 * @param VerificationOutput $verification The verification tags.
	 * @param FeedOutput         $feed         The feed text and robots header.
	 * @param LinkOutput|null    $links        The target and rel of the links of a text; null for none (a module built without it hooks nothing for links).
	 */
	public function __construct(
		private readonly RobotsOutput $robots,
		private readonly PaginationOutput $pagination,
		private readonly MediaOutput $media,
		private readonly AttachmentPages $attachments,
		private readonly VerificationOutput $verification,
		private readonly FeedOutput $feed,
		private readonly ?LinkOutput $links = null,
	) {
	}

	/**
	 * The stable id of the module.
	 */
	public function id(): string {
		return 'technical';
	}

	/**
	 * The module needs no other module.
	 *
	 * @return string[]
	 */
	public function dependencies(): array {
		return array();
	}

	/**
	 * Asks every output to hook what the stored choices ask for. Nothing else.
	 */
	public function register(): void {
		$this->robots->register();
		$this->pagination->register();
		$this->media->register();
		$this->attachments->register();
		$this->verification->register();
		$this->feed->register();
		$this->links?->register();
	}
}
