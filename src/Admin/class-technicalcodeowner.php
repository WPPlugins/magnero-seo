<?php
/**
 * The Google verification code of the technical module, as "add this site to Search Console" writes it.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use MagneroSEO\Infrastructure\WordPress\Connections\Broker\SiteCodeOwner;
use MagneroSEO\Infrastructure\WordPress\Technical\Management;
use MagneroSEO\Infrastructure\WordPress\Technical\Result;

/**
 * The seam between the broker's site verification and the one owner of the verification codes: the same service call (Management::update(), with its own right, revision and checks) that the verification form of the
 * Manual setup card uses, so the token lands in the very field of that form and the home page prints it through the module's own output. It stores nothing itself.
 *
 * Saving the token also switches the module on (the module prints no tag while it is off). Switching it on changes nothing else: every other choice of the module is off or empty until the owner says otherwise.
 * A change is made only when the Google code is empty; the code of another account's verification is never replaced (the caller refuses first).
 */
final class TechnicalCodeOwner implements SiteCodeOwner {

	/**
	 * Creates the owner.
	 *
	 * @param Management $management The service that makes every change of the technical module.
	 */
	public function __construct( private readonly Management $management ) {
	}

	/**
	 * The saved Google code: the empty text for none; null when the person may not read the settings (only an administrator reads the codes) or the stored settings cannot be used.
	 */
	public function current(): ?string {
		$snapshot = $this->management->snapshot();

		if ( null === $snapshot || ! is_array( $snapshot['settings'] ?? null ) || ! isset( $snapshot['settings']['verification'] ) ) {
			return null;
		}

		$code = ( (array) $snapshot['settings']['verification'] )['google'] ?? '';

		return is_string( $code ) ? $code : null;
	}

	/**
	 * Saves the Google code and switches the module on.
	 *
	 * @param string $code The token.
	 */
	public function save( string $code ): string {
		$snapshot = $this->management->snapshot();

		// The snapshot is null only for a person who may not use the technical settings.
		if ( null === $snapshot ) {
			return 'forbidden';
		}

		if ( ! is_string( $snapshot['revision'] ?? null ) ) {
			return 'blocked';
		}

		$result = $this->management->update(
			array(
				'enabled'      => true,
				'verification' => array( 'google' => $code ),
			),
			$snapshot['revision'],
			false
		);

		return match ( $result->code ) {
			Result::OK => 'ok',
			Result::UNCHANGED => 'unchanged',
			Result::FORBIDDEN => 'forbidden',
			Result::STALE => 'stale',
			Result::BLOCKED => 'blocked',
			Result::INVALID => 'invalid',
			default => 'failed',
		};
	}
}
