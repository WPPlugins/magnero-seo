<?php
/**
 * The fixed catalog of the MCP tools.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\MCP;

/**
 * Every tool the plugin can offer, in one fixed list that is the same on every request: the abilities, the screen and the tests all read it, so
 * what a client is told, what the server enforces and what the administrator sees cannot drift apart. A family whose service is not wired into the
 * site is still listed (and shown as "not wired") but is never registered.
 */
final class Catalog {

	/**
	 * The namespace of the abilities ("magnero-seo/<tool>") and the prefix of the tool names a client calls ("magnero-seo-<tool>").
	 */
	public const NAMESPACE = 'magnero-seo';

	/**
	 * The id, the REST namespace and the route of the one MCP server of the plugin (/wp-json/magnero-seo-mcp/v1/server).
	 */
	public const SERVER_ID       = 'magnero-seo-mcp-server';
	public const ROUTE_NAMESPACE = 'magnero-seo-mcp/v1';
	public const ROUTE           = 'server';

	/**
	 * What the families are called on the screen.
	 */
	public const FAMILIES = array(
		Tool::FAMILY_SITE             => 'Site: status, settings, diagnostics, data migration',
		Tool::FAMILY_ACCESS           => 'Security choices, role policy, setup guide',
		Tool::FAMILY_SEO              => 'SEO data of posts and terms',
		Tool::FAMILY_REDIRECTS        => 'Redirect rules and the 404 log',
		Tool::FAMILY_LOCAL            => 'Local business and shop',
		Tool::FAMILY_ANALYSIS         => 'Content analysis, links, site audit and jobs',
		Tool::FAMILY_CONNECTIONS      => 'Google connections and reports',
		Tool::FAMILY_INDEXNOW         => 'IndexNow: key, queue, history and sending',
		Tool::FAMILY_SCHEMA           => 'Advanced schema: typed entries and templates',
		Tool::FAMILY_TECHNICAL        => 'Technical SEO: advanced robots directives of the site, posts and terms, links between pages, image text, attachment pages, verification codes and feeds',
		Tool::FAMILY_CRAWLER          => 'Link checker: queue, results, robots.txt aware checks of the links in your content and redirect rules for broken internal links',
		Tool::FAMILY_SPECIAL_SITEMAPS => 'News sitemap, video sitemap and podcast feed: settings and the data of a post',
		Tool::FAMILY_PORTABILITY      => 'Import from other SEO plugins, the settings file, CSV, the bulk editor, field revisions and the journal of every such operation (preview, confirm, resume, cancel, rollback, release)',
		Tool::FAMILY_DIAGNOSTICS      => 'Diagnostics: virtual robots.txt rules, the robots.txt and sitemaps the site really serves, the live (HTTP) phase of the site audit, and the visible breadcrumb',
		Tool::FAMILY_PRESENTATION     => 'Public SEO output: the switches of the public head route and the block bindings source, and the projection of an address, a post or a term',
		Tool::FAMILY_AI               => 'AI suggestions: settings, key and token budget, previews with two consents, batches, drafts and their approval (an approved suggestion is written only through the journalled, conditional write engine of its kind, where that engine is wired; otherwise nothing is written and the draft stays pending; image suggestions (ALT text) are a documented interface that is off by default, no permission and no proof of account access or quality, and need the separate images switch, the chosen types, a public unprotected attachment, a consent to its exact pixels and a separate reviewed conditional write)',
		Tool::FAMILY_AI_VISIBILITY    => 'AI visibility: the llms.txt guide and the brand sampling (a sample is one consented, budgeted call)',
		Tool::FAMILY_NOTIFICATIONS    => 'Notifications: email and Slack summaries and alerts about the SEO state, their recipients, schedule, outbox and history',
		Tool::FAMILY_TRACKING         => 'Visitor measurement and ad tags: GA4, Matomo, Clarity, AdSense and Google Ads settings and the consent status (nothing starts before a visitor explicitly allows it; no tool reads or grants any visitor consent)',
	);

	/**
	 * Features of the plugin that have no tool because they are not built (never silently left out).
	 */
	public const REMAINING = array(
		'AI adapter for approved writes (conditional): the AI suggestions, the llms.txt guide, the brand sampling, the notifications and the visitor measurement are wired and off until an administrator switches them on; an approved AI suggestion is written only through a journalled, conditional engine of its kind, only for the kinds and the accounts that engine accepts and only where it is wired, and the draft stays pending with an unavailable answer (nothing is called applied) wherever it is not; image suggestions (kind alt) are an implemented, documented interface that is off by default and is neither a permission nor proof of account access or quality: they need the separate images switch, the chosen types of a public, unprotected attachment and of its parent, the right to edit the attachment, the acknowledgment of the exact pixel digest, the consent, key and budget of the request and a separate reviewed conditional write, and where the typed attachment apply engine is not available the draft stays pending and unavailable, never applied',
		'Automatic analysis when a post is saved (built but switched off on purpose)',
		'The central panel for several sites (a separate application, not part of this plugin)',
		'Scheduled or automatic import, export or backup (the portability tools run one step only when a person or an assistant asks for it, and nothing about them is scheduled)',
		'A recorded history for the site settings, the redirect rules and the template library as such (only the SEO fields of a post or a term, and the focus keyphrases and the schema entries of a post, keep field revisions; an operation of the portability tools journals its own changes and can take them back)',
	);

	/**
	 * What is refused by design and has no tool, so nobody has to look for it.
	 */
	public const NOT_EXPOSED = array(
		'Reading any secret, token or the client secret (a credential can only be written, never read)',
		'The IndexNow key and the address of its key file, whose name is the key: no admin screen and no tool answer ever returns either. The plain-text key file that the site itself serves while IndexNow is on is a separate, exact protocol file and is public on purpose',
		'The MCP switches themselves (they are changed on this screen by an administrator only)',
		'Completing the Google consent (it needs the browser of the signed-in person)',
		'Creating, changing or removing WordPress roles and capabilities',
		'Option names, SQL, files, plugin installation, hook names and any address or REST route that the server would request, as input. The address of a link in the link editing tools, the address fields of an advanced schema entry and the video, thumbnail and audio addresses of the news, video and podcast data of a post are only text that is checked and then written into a post or a document; the server does not request them because of the call (what the link checker may ask later is described in the next item)',
		'An address for the diagnostics to request, as input, except the one administrator-only preview of a robots.txt to import: the diagnostics request the robots.txt and the sitemaps at the root of the home address and the public pages of this site, and a page only by the ID of a post the caller may edit, at the address the product advertises for it. Every request goes over the pinned safe connection of the link checker (never a private or local address, never a login, a cookie or a referrer), needs the module and the explicit opt-in, and only a write call with a confirmation can lead to one, never a read tool, a status or a dry run. No tool says who served a robots.txt, that a search engine selected a canonical, or that a page is indexed or ranked',
		'An address for the link checker to ask, as input: its tools queue posts and read results, and every address it asks is read from the stored content of a post of this site. Only a write call (queueing posts, a recheck, a run or a resume) can lead to a request, never a read tool, a status, a dry run or a switch; it never asks addresses on private networks, never sends a login, a cookie or a referrer and obeys the robots.txt of the other site',
		'The verification codes of the technical module are read and changed by administrators only; no tool asks a search engine or a directory whether an account is verified, and none says that a directive, a sitemap or a feed is accepted, indexed or ranked by anybody',
		'The podcast feed is an RSS feed, not an XML sitemap, and no tool lists it as one. The GUID of an episode, once it exists, is never replaced through a tool',
		'The key of the AI provider and the Slack webhook of the notifications are written on the screen and stored encrypted; no tool takes or returns either (a tool can only remove one), and no tool takes an address of a server, a header or the text of a message or a prompt',
		'The consent of a visitor: no tool of the visitor measurement reads, records, grants or takes back it, a cookie value or a decision of a consent plugin, and none says that anything is measured; a tool shows what is stored and what a page would carry, and requests no address',
		'The public SEO output: its tools read the projection of an address that is only text (it is never requested, rendered or cached), of a post or a term the caller may edit (a post that is not public is described as what it is, with nothing of its body, author or images), and change its four switches only with the settings permission. No tool reads the stored document of the focus keyphrases, the schema entries, a journal or a token, and the public route and the block source are not tools',
	);

	/**
	 * The tools, all families, in a fixed order.
	 *
	 * @var list<Tool>|null
	 */
	private static ?array $tools = null;

	/**
	 * Every tool.
	 *
	 * @return list<Tool>
	 */
	public static function tools(): array {
		if ( null === self::$tools ) {
			self::$tools = array_merge( SiteSpec::tools(), AccessSpec::tools(), ObjectSpec::tools(), RedirectSpec::tools(), LocalSpec::tools(), AnalysisSpec::tools(), ConnectionSpec::tools(), IndexNowSpec::tools(), SchemaSpec::tools(), TechnicalSpec::tools(), CrawlerSpec::tools(), SpecialSitemapsSpec::tools(), PortabilitySpec::tools(), DiagnosticsSpec::tools(), PresentationSpec::tools(), AiSpec::tools(), AiVisibilitySpec::tools(), NotificationsSpec::tools(), TrackingSpec::tools() );
		}

		return self::$tools;
	}

	/**
	 * The tool of a name, null when there is none.
	 *
	 * @param string $name The tool name without the namespace.
	 */
	public static function find( string $name ): ?Tool {
		foreach ( self::tools() as $tool ) {
			if ( $tool->name === $name ) {
				return $tool;
			}
		}

		return null;
	}

	/**
	 * The tools of one family.
	 *
	 * @param string $family One of the Tool::FAMILY constants.
	 * @return list<Tool>
	 */
	public static function of_family( string $family ): array {
		return array_values( array_filter( self::tools(), static fn ( Tool $tool ): bool => $tool->family === $family ) );
	}
}
