<?php
/**
 * The three sources of the special outputs and the facts of a build.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\SpecialSitemaps;

use Closure;
use MagneroSEO\Domain\Settings;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use MagneroSEO\Infrastructure\WordPress\Sitemap\OperationGuard;
use RuntimeException;

/**
 * One holder for the news source, the video source and the podcast source, and the one place that reads the facts of a build (Scope): the settings of the
 * product, the posts excluded by hand, the home address, whether the site is public, and the clock. It is only a holder: it reads nothing at construction
 * and has no rule of its own; the output, the editor, the admin screen and the MCP tools are built from the same object and so cannot disagree.
 *
 * A routed operation works on a guarded copy (with_guard()): the three sources of the copy answer under the same proof as the copy itself, and scope() asks the settings, the home address and the privacy of the site as
 * three separate, proved questions. The holder that was not copied keeps answering exactly as before.
 */
final class Sources {

	/**
	 * The fixed text of the refusal of a reentrant scope() of a guarded holder.
	 */
	private const REENTERED = 'The special sitemap facts are already being read.';

	/**
	 * Whether scope() is running under a guard, so that a callback that asks it again is refused.
	 *
	 * @var bool
	 */
	private bool $scoping = false;

	/**
	 * Creates the holder.
	 *
	 * @param NewsSource          $news        The news source.
	 * @param VideoSource         $video       The video source.
	 * @param PodcastSource       $podcast     The podcast source.
	 * @param SettingsRepository  $settings    The site settings.
	 * @param Closure             $home        Returns the absolute home address (home_url( '/' )).
	 * @param Closure             $site_public Returns whether WordPress considers the site public.
	 * @param OperationGuard|null $guard       The proof of a routed operation, null for none.
	 */
	public function __construct(
		public readonly NewsSource $news,
		public readonly VideoSource $video,
		public readonly PodcastSource $podcast,
		private readonly SettingsRepository $settings,
		private readonly Closure $home,
		private readonly Closure $site_public,
		private readonly ?OperationGuard $guard = null,
	) {
	}

	/**
	 * A copy of this holder whose three sources are guarded copies under the SAME guard (a guard they had is replaced) and that proves its own questions with it. Nothing is asked here and this holder is not changed.
	 *
	 * @param OperationGuard $guard The proof of the operation.
	 */
	public function with_guard( OperationGuard $guard ): self {
		return new self( $this->news->with_guard( $guard ), $this->video->with_guard( $guard ), $this->podcast->with_guard( $guard ), $this->settings, $this->home, $this->site_public, $guard );
	}

	/**
	 * The facts of a build for a moment.
	 *
	 * Under a guard the operation is proved before anything is asked and before the facts are handed on, and the settings, the home address (only when none is given) and the privacy of the site are each one proved call,
	 * in that order, so a refusal after one of them stops the next: it is never asked. A refused operation gives the fixed RuntimeException of the guard and no facts; reentry into this method of the same holder is
	 * refused with a fixed RuntimeException before anything is asked.
	 *
	 * @param int         $now  The moment, Unix seconds UTC.
	 * @param string|null $home The absolute home address the request was answered on, null for the one WordPress reports now.
	 * @throws RuntimeException With a fixed text when a guard proof fails or the call is reentrant.
	 */
	public function scope( int $now, ?string $home = null ): Scope {
		if ( null === $this->guard ) {
			$settings = $this->settings->get();

			return new Scope( $settings, array_flip( $settings->sitemap_excluded_posts() ), $home ?? (string) ( $this->home )(), true === ( $this->site_public )(), $now );
		}

		if ( $this->scoping ) {
			$error = new RuntimeException( self::REENTERED );

			throw $error;
		}

		$this->scoping = true;

		try {
			$this->guard->check();

			$settings = $this->guard->run( fn (): Settings => $this->settings->get() );
			$excluded = array_flip( $settings->sitemap_excluded_posts() );
			$base     = $home ?? (string) $this->guard->run( fn (): mixed => ( $this->home )() );
			$public   = true === $this->guard->run( fn (): mixed => ( $this->site_public )() );

			$this->guard->check();

			return new Scope( $settings, $excluded, $base, $public, $now );
		} finally {
			$this->scoping = false;
		}
	}
}
