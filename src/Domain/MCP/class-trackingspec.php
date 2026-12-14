<?php
/**
 * The tools of the visitor measurement.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\MCP;

use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Domain\Tracking\Category;
use MagneroSEO\Domain\Tracking\Limits;
use MagneroSEO\Domain\Tracking\Provider;

/**
 * Definitions only (see Tool). What is chosen here decides what runs in every visitor's browser, so every tool needs the connections permission, which only an administrator holds and no role policy can delegate;
 * the MCP server's own switches and the write switch come first, exactly as for every other tool. The family has its own handler and its own service (the management of the visitor measurement, the very object the
 * screen uses): it is not part of any other family.
 *
 * What no tool does:
 *
 *  - read, record, grant or take back the consent of a visitor, a cookie value or a decision of a consent plugin: the family knows no visitor, nothing it stores says "allowed", and no tool takes a visitor, a consent, a
 *    cookie or a "grant" parameter;
 *  - request any address: the preview shows the bootstrap a page would carry and the addresses a browser would ask for AFTER an explicit allow, and requests none of them;
 *  - switch a provider on by switching the module on, switch the module on by switching a provider on, or switch a provider on without its target, without the statement that nothing else on the site sends the same
 *    pageviews and without an established stop (a provider with no established stop, today Microsoft Clarity, is only shown in the status and has no tool that changes it);
 *  - report that anything is measured: the status says what is stored and what a page would carry, never what a visitor sent.
 *
 * Its family word is "tracking": the composition adds it to the families of the catalog (Tool::FAMILY_TRACKING and the list of the screen) when it wires the family.
 */
final class TrackingSpec {

	/**
	 * The family of these tools.
	 */
	public const FAMILY = 'tracking';

	/**
	 * The tools of the visitor measurement.
	 *
	 * @return list<Tool>
	 */
	public static function tools(): array {
		$perm     = Permission::CONNECTIONS;
		$revision = array( 'expected_revision' => Schema::counter( 'The revision tracking-status returned for the settings (0 while nothing is stored).' ) );
		$provider = Schema::choice( array( Provider::GA4, Provider::MATOMO, Provider::ADSENSE, Provider::GADS ), 'The provider: ga4 (Google Analytics 4), matomo, adsense (Google AdSense) or gads (Google Ads). Microsoft Clarity has no tool that changes it: its stop is not established.' );

		return array(
			new Tool( 'tracking-status', self::FAMILY, Tool::MODE_READ, 'Read the visitor measurement', 'Reads what is stored for the visitor measurement: the module switch and the revision every change must carry, the state of the stored document, the consent source (the one the browser reads, the types it knows, the rule "explicit allow" and whether the WP Consent API is present on this site; a consent management plugin is never taken as proven), one row per provider (its support state, whether it is on, its target, its Matomo site number, its consent category, its service name, whether the statement that nothing else sends the same pageviews is stored, its stop and the evidence for it, and what blocks it), the reasons a page is never measured, the fixed note that nothing is requested before an explicit allow, and every limit. It sends nothing, requests no address, reads no visitor and no consent. Administrators only.', Schema::object(), $perm ),
			new Tool( 'tracking-preview', self::FAMILY, Tool::MODE_READ, 'Preview what a page would carry', 'Shows the bootstrap a page that may carry the measurement would hold once the module is on (the same text for every visitor, at most ' . Limits::BOOTSTRAP_BYTES . ' bytes) and the exact addresses the browser would ask for after an explicit allow of the category of each provider. No address is requested to make it, no visitor is simulated and nothing is written; the module switch is reported beside it, not folded into it. Administrators only.', Schema::object(), $perm ),
			new Tool(
				'tracking-module',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Switch the visitor measurement module',
				'Switches the module on or off. Switching it on switches no provider on and starts no measurement by itself: a provider needs its own target, its own switch and an explicit allow of its category in the browser of each visitor; switching the module off leaves the choices of the providers as they are, and nothing is printed or measured while it is off. The change is made on the revision the caller saw (compare and swap): another revision is refused as stale. Administrators only.',
				Schema::object(
					$revision + array( 'enabled' => Schema::flag( 'True switches the module on, false off.' ) ),
					array( 'expected_revision', 'enabled' )
				),
				$perm
			),
			new Tool(
				'tracking-target',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Set the target of a provider',
				'Types the target of a provider: the GA4 measurement identifier (G- and letters and digits), the Matomo origin (https, a host name, an optional port) with its site number, the AdSense publisher identifier (ca-pub- and sixteen digits) or the Google Ads tag identifier (AW- and digits). The provider is switched off and its statement of ownership is taken back, so a changed target never keeps running on an old statement. The value is checked for its shape only; nothing is requested to check it. Administrators only.',
				Schema::object(
					$revision + array(
						'provider' => $provider,
						'target'   => Schema::text( Limits::ORIGIN_CHARS + 15, 'The GA4 measurement identifier (for example G-AB12CD34EF), the Matomo origin (for example https://stats.example.com), the AdSense publisher identifier (for example ca-pub-1234567890123456) or the Google Ads tag identifier (for example AW-123456789).', 1 ),
						'site'     => Schema::whole( 1, Limits::MATOMO_SITE_MAX, 'The Matomo site number (matomo only; every other provider ignores it).' ),
					),
					array( 'expected_revision', 'provider', 'target' )
				),
				$perm
			),
			new Tool(
				'tracking-category',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Set the consent category of a provider',
				'Ties a provider to the consent category the visitor has to allow for it: statistics or marketing (the stricter choice is always open, the looser never is; allowing one category never allows another). The provider is switched off. Administrators only.',
				Schema::object(
					$revision + array(
						'provider' => $provider,
						'category' => Schema::choice( Category::all(), 'statistics or marketing.' ),
					),
					array( 'expected_revision', 'provider', 'category' )
				),
				$perm
			),
			new Tool(
				'tracking-service',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Map a provider to a consent service name',
				'Maps a provider to the name of its service in the consent source, exactly as the consent management plugin registers it (never inferred; an empty text takes the mapping away). With a mapping, a denial the consent source records for that service wins over an allow of the category. The name is checked for its shape only (at most ' . Limits::SERVICE_CHARS . ' characters). The provider is switched off. Administrators only.',
				Schema::object(
					$revision + array(
						'provider' => $provider,
						'service'  => Schema::text( Limits::SERVICE_CHARS, 'The service name, or an empty text for no mapping.' ),
					),
					array( 'expected_revision', 'provider', 'service' )
				),
				$perm
			),
			new Tool(
				'tracking-switch',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Switch a provider on or off',
				'Switches one provider on or off. Switching on needs confirm:true and exclusive:true (the statement that nothing else on the site, no theme, plugin or tag manager, sends the same pageviews to the same property or site: it is a statement, not a measurement), the provider\'s target and an established stop of a running instance; a provider whose stop is not established is refused as unsupported. Switching on starts nothing by itself: the browser of a visitor asks for the provider\'s code only after an explicit allow of its category. Off is always possible. Administrators only.',
				Schema::object(
					$revision + array(
						'provider'  => $provider,
						'on'        => Schema::flag( 'True switches the provider on, false off.' ),
						'exclusive' => Schema::flag( 'The statement that nothing else on the site sends the same pageviews to the same property or site (needed, and true, to switch on).' ),
						'confirm'   => Schema::flag( 'Needed, and true, to switch a provider on: confirms that it may start measuring visitors who allow it.' ),
					),
					array( 'expected_revision', 'provider', 'on' )
				),
				$perm
			),
		);
	}
}
