<?php
/**
 * The advanced robots directives of the technical module, for the projection of an explicit page.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Presentation;

use MagneroSEO\Domain\Resolution;
use MagneroSEO\Domain\Robots;
use MagneroSEO\Domain\Technical\Directives;
use MagneroSEO\Infrastructure\WordPress\Technical\SettingsStore as TechnicalSettings;

/**
 * Adds what the technical module adds to the one robots tag of a page (RobotsOutput) to the directive map of a projection, with the very same pure rules: the object's own choice over the
 * site's (Directives::over()), merged by the restrictive union of Robots::merge_directives(). The object's choice is the document the shared resolution already counted for the page
 * (Resolution::$meta, empty for content that is not public), so nothing is read from a post that may not be described. It is not a second policy and it hooks nothing: the module's own
 * switch decides, read from its own stored settings, and without the module (or with it off, or with a document this build cannot read) the map is returned as it came.
 */
final class AdvancedRobots {

	/**
	 * Creates the reader.
	 *
	 * @param TechnicalSettings|null $technical The stored settings of the technical module, null while the module is not wired.
	 */
	public function __construct( private readonly ?TechnicalSettings $technical = null ) {
	}

	/**
	 * The directive map with the advanced directives of the technical module added.
	 *
	 * @param array<string, mixed> $base       The directives so far.
	 * @param Resolution           $resolution The shared resolution of the page.
	 * @return array<string, mixed>
	 */
	public function merge( array $base, Resolution $resolution ): array {
		if ( null === $this->technical ) {
			return $base;
		}

		$settings = $this->technical->settings();

		if ( null === $settings || ! $settings->enabled() ) {
			return $base;
		}

		$chosen = Directives::from_meta( $resolution->meta )->over( $settings->robots() );

		return $chosen->is_empty() ? $base : Robots::merge_directives( $base, $chosen );
	}
}
