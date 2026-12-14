<?php
/**
 * The one facade of the ads.txt file: every change and every read, for administrators.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\AdsTxt;

use Closure;
use MagneroSEO\Domain\AdsTxt\Content;
use MagneroSEO\Domain\AdsTxt\Lines;
use MagneroSEO\Domain\AdsTxt\Limits;
use MagneroSEO\Domain\AdsTxt\Settings;
use MagneroSEO\Domain\AdsTxt\Status;
use MagneroSEO\Domain\Tracking\Result;
use MagneroSEO\Infrastructure\WordPress\Tracking\Store;

/**
 * Everything the screen does with the ads.txt file goes through this class, and every call of it asks the one permission closure of the code that composes the plugin (the connections permission, which only an
 * administrator holds: what is in the file decides which companies may sell the ads of the site). Nothing is read for a caller who is not allowed.
 *
 *  - save() takes the switch and the lines the administrator added in one change. The lines are checked as a whole by Lines (nothing is repaired or cut: the first wrong line is named) and the change must be based on the
 *    revision the caller saw; it is written by compare-and-swap on the exact stored text, so a form opened on an older revision, or a competing write, is STALE and changes nothing. After a change was stored the action
 *    "magneroseo_ads_txt_settings_changed" fires with the new revision only, so that a page cache can drop its copy of the file.
 *  - snapshot() reads, and sends nothing: the stored choices, the state of the address (Status), the line made for the saved AdSense publisher ID, whether a physical file was found in the web root and the text the file
 *    would carry now. Nothing is requested to make it, and it cannot say that the address really reaches WordPress (a server or a cache may answer first).
 *
 * Every answer of save() is a Result: a fixed code, a fixed detail word, the revision to base the next change on and, for a refused text, the number of the wrong line. It never holds the typed text.
 */
final class Management {

	/**
	 * Creates the management.
	 *
	 * @param Store   $settings   The store of the settings.
	 * @param Closure $publisher  Returns the saved AdSense publisher ID, or null for none.
	 * @param Closure $home       Returns the configured home address (home_url( '/' )).
	 * @param File    $file       The look for a physical file.
	 * @param Closure $can_manage Returns whether the current person may manage the file (the connections permission); anything but true is no.
	 *
	 * @phpstan-param Store<Settings> $settings
	 * @phpstan-param Closure(): (string|null) $publisher
	 * @phpstan-param Closure(): string $home
	 * @phpstan-param Closure(): bool $can_manage
	 */
	public function __construct(
		private readonly Store $settings,
		private readonly Closure $publisher,
		private readonly Closure $home,
		private readonly File $file,
		private readonly Closure $can_manage,
	) {
	}

	/**
	 * Everything a screen shows of the file, or null when the caller may not look.
	 *
	 * @return array{state: string, enabled: bool, revision: int, extra: string, status: string, address: string, line: string, publisher: bool, file: string, at_root: bool, content: string, limits: array<string, int>}|null
	 */
	public function snapshot(): ?array {
		if ( ! $this->allowed() ) {
			return null;
		}

		$read      = $this->settings->read( true );
		$settings  = $read['doc'];
		$publisher = ( $this->publisher )();
		$publisher = is_string( $publisher ) ? $publisher : null;
		$home      = (string) ( $this->home )();
		$at_root   = Status::at_root( $home );
		$file      = $this->file->state();
		$enabled   = null !== $settings && $settings->enabled();
		$content   = Content::compose( $publisher, null === $settings ? '' : $settings->extra() );

		return array(
			'state'     => $read['state'],
			'enabled'   => $enabled,
			'revision'  => null === $settings ? 0 : $settings->revision(),
			'extra'     => null === $settings ? '' : $settings->extra(),
			'status'    => Status::of( $enabled, '' !== $content, $at_root, $file ),
			'address'   => rtrim( (string) strtok( $home, '?#' ), '/' ) . '/ads.txt',
			'line'      => (string) Content::google_line( $publisher ),
			'publisher' => null !== $publisher,
			'file'      => $file,
			'at_root'   => $at_root,
			'content'   => $content,
			'limits'    => array(
				'extra_bytes' => Limits::EXTRA_BYTES,
				'extra_lines' => Limits::EXTRA_LINES,
				'line_bytes'  => Limits::LINE_BYTES,
			),
		);
	}

	/**
	 * Saves the switch and the added lines.
	 *
	 * @param bool  $enabled  Whether the plugin answers the address of the file.
	 * @param mixed $extra    The lines as they were typed (an empty text for none).
	 * @param int   $revision The revision of the settings the caller saw.
	 */
	public function save( bool $enabled, mixed $extra, int $revision ): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		$lines = Lines::parse( $extra );

		if ( ! $lines['ok'] ) {
			return new Result( Result::INVALID, $lines['reason'], 0, array( 'line' => $lines['line'] ) );
		}

		$text  = $lines['text'];
		$basis = $this->settings->read( true );

		if ( null === $basis['doc'] ) {
			return Store::UNAVAILABLE === $basis['state'] ? new Result( Result::FAILED, 'unavailable' ) : new Result( Result::BLOCKED, $basis['state'] );
		}

		if ( $basis['doc']->revision() !== $revision ) {
			return new Result( Result::STALE, '', $basis['doc']->revision() );
		}

		$made = $basis['doc']->with_choices( $enabled, $text );

		if ( null === $made ) {
			return new Result( Result::INVALID, 'input', $basis['doc']->revision() );
		}

		if ( $made->same_choices( $basis['doc'] ) ) {
			return new Result( Result::NOTHING, '', $basis['doc']->revision() );
		}

		$done = $this->settings->update(
			static function ( Settings $found ) use ( $revision, $enabled, $text ): ?Settings {
				if ( $found->revision() !== $revision ) {
					return null;
				}

				$out = $found->with_choices( $enabled, $text );

				return null !== $out && ! $out->same_choices( $found ) ? $out->settled( $found ) : null;
			}
		);

		if ( Store::APPLIED !== $done['status'] || null === $done['doc'] ) {
			return match ( $done['status'] ) {
				Store::BLOCKED => new Result( Result::BLOCKED, $done['state'] ),
				Store::FAILED => new Result( Result::FAILED ),
				default => new Result( Result::STALE, '', null === $done['doc'] ? 0 : $done['doc']->revision() ),
			};
		}

		/**
		 * Fires after a change of the ads.txt settings was stored. A cache that holds the file still holds the old one until it is dropped, so a cache that wants the change to show at once drops its copy of the
		 * address here. Nothing about the lines is passed: only the new revision.
		 *
		 * @param int $revision The revision of the settings that are stored now.
		 */
		do_action( 'magneroseo_ads_txt_settings_changed', $done['doc']->revision() );

		return new Result( Result::OK, '', $done['doc']->revision() );
	}

	/**
	 * Whether the caller may manage the file: only when the permission closure answers exactly true.
	 */
	private function allowed(): bool {
		return true === ( $this->can_manage )();
	}
}
