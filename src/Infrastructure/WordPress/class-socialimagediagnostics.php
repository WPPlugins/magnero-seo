<?php
/**
 * The social image diagnostics of the site's default image, one post or one term.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress;

use Closure;
use MagneroSEO\Domain\Context;
use MagneroSEO\Domain\ImageCatalog;
use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\SocialImage;
use MagneroSEO\Modules\Registry;
use WP_Error;
use WP_Post;
use WP_Term;

/**
 * What the social image policy (SocialImage::choose) chooses for the default image, for a post or for a term, with the same
 * answer for every caller: the REST route GET /diagnostics and the MCP tool "diagnostics-get" both ask this one object.
 *
 * It only reads. The caller must be able to manage the settings, and for an object it must be able to edit that very object (the
 * administrator check comes first, then the ordinary object check: 404 for a missing object, 403 for one the caller may not edit),
 * so a caller that is refused has caused no catalog, meta or context read. The module being off is answered without looking at any
 * image or at any stored meta. The answer is built from the same catalog, the same context factory and the same policy as the front
 * end (a post that is not public is a restricted context, and its meta is not read), carries fixed codes only (no URL, no file path,
 * no attachment ID, nothing of the content), and never changes the main query, a global, an option, a record or a queue, nor does it
 * request anything over the network.
 */
final class SocialImageDiagnostics {

	/**
	 * The error code of a request that names the objects wrongly.
	 */
	public const INVALID_CODE = 'magneroseo_invalid_diagnostics';

	/**
	 * The error code of an object that does not exist.
	 */
	public const NOT_FOUND_CODE = 'magneroseo_not_found';

	/**
	 * The error code of a service that cannot answer (the module registry is missing or of the wrong type), never an answer "module_off".
	 */
	public const UNAVAILABLE_CODE = 'magneroseo_unavailable';

	/**
	 * Creates the service.
	 *
	 * @param Access              $access    Capability checks.
	 * @param SettingsRepository  $settings  Settings repository.
	 * @param MetaRepository      $post_meta Post meta repository.
	 * @param MetaRepository      $term_meta Term meta repository.
	 * @param Closure             $modules   Gives the module Registry, called only after the caller was allowed.
	 * @param ImageCatalog|null   $images    Media library facts; null uses the media catalog of the product.
	 * @param ContextFactory|null $contexts  Builder of the post context; null uses a plain one.
	 */
	public function __construct(
		private readonly Access $access,
		private readonly SettingsRepository $settings,
		private readonly MetaRepository $post_meta,
		private readonly MetaRepository $term_meta,
		private readonly Closure $modules,
		private readonly ?ImageCatalog $images = null,
		private readonly ?ContextFactory $contexts = null,
	) {
	}

	/**
	 * The issues of the identifiers of a request: one that was sent and is not a positive whole number (false), and both together.
	 *
	 * @param int|false|null $post_id Post ID, null when not sent, false (or an integer below one) when sent as anything else than a positive whole number.
	 * @param int|false|null $term_id Term ID, null when not sent, false (or an integer below one) when sent as anything else than a positive whole number.
	 * @return list<Issue>
	 */
	public static function issues( int|false|null $post_id, int|false|null $term_id ): array {
		$issues = array();

		foreach ( array(
			'post_id' => $post_id,
			'term_id' => $term_id,
		) as $name => $value ) {
			if ( false === $value || ( is_int( $value ) && $value < 1 ) ) {
				$issues[] = new Issue(
					$name,
					'invalid_id',
					sprintf(
						/* translators: %s: the name of the request parameter, post_id or term_id, exactly as it is sent; it is a technical name and stays as it is */
						__( '"%s" must be a positive whole number.', 'magnero-seo' ),
						$name
					)
				);
			}
		}

		if ( null !== $post_id && null !== $term_id ) {
			$issues[] = new Issue(
				'term_id',
				'conflicting_parameters',
				/* translators: post_id and term_id are the names of the two request parameters; they are technical names and stay as they are */
				__( 'Ask for "post_id" or "term_id", not both.', 'magnero-seo' )
			);
		}

		return $issues;
	}

	/**
	 * The report for the default image (no identifier), one post or one term.
	 *
	 * @param int|null $post_id Post ID or null; an integer below one is a 400 before any object is looked up.
	 * @param int|null $term_id Term ID or null; an integer below one is a 400 before any object is looked up.
	 * @return array<string, mixed>|WP_Error
	 */
	public function report( ?int $post_id = null, ?int $term_id = null ): array|WP_Error {
		$allowed = $this->access->manage_settings();

		if ( $allowed instanceof WP_Error ) {
			return $allowed;
		}

		$issues = self::issues( $post_id, $term_id );

		if ( array() !== $issues ) {
			return new WP_Error(
				self::INVALID_CODE,
				__( 'The request contains invalid fields.', 'magnero-seo' ),
				array(
					'status' => 400,
					'issues' => array_map( static fn ( Issue $issue ): array => $issue->to_array(), $issues ),
				)
			);
		}

		$post  = null;
		$term  = null;
		$scope = 'default';

		if ( is_int( $post_id ) ) {
			$allowed = $this->access->edit_post( $post_id );

			if ( $allowed instanceof WP_Error ) {
				return $allowed;
			}

			$found = get_post( $post_id );
			$post  = $found instanceof WP_Post ? $found : null;
			$scope = 'post';
		} elseif ( is_int( $term_id ) ) {
			$found   = get_term( $term_id );
			$allowed = $this->access->edit_term( $found instanceof WP_Term ? (string) $found->taxonomy : '', $term_id );

			if ( $allowed instanceof WP_Error ) {
				return $allowed;
			}

			$term  = $found instanceof WP_Term ? $found : null;
			$scope = 'term';
		}

		if ( ( 'post' === $scope && null === $post ) || ( 'term' === $scope && null === $term ) ) {
			return new WP_Error( self::NOT_FOUND_CODE, __( 'The requested object does not exist.', 'magnero-seo' ), array( 'status' => 404 ) );
		}

		$registry = ( $this->modules )();

		if ( ! $registry instanceof Registry ) {
			return new WP_Error( self::UNAVAILABLE_CODE, __( 'The module registry is not available.', 'magnero-seo' ), array( 'status' => 503 ) );
		}

		if ( true !== ( $registry->status()['social']['active'] ?? false ) ) {
			return array(
				'status' => 'module_off',
				'scope'  => $scope,
			);
		}

		$settings = $this->settings->get();
		$context  = new Context( Context::OTHER );
		$meta     = array();

		if ( null !== $post ) {
			$context = ( $this->contexts ?? new ContextFactory() )->for_social_images( $post, $settings );
			$meta    = $context->is_restricted() ? array() : $this->post_meta->get( $post->ID );
		} elseif ( null !== $term ) {
			$context = new Context( type: Context::TERM, subtype: (string) $term->taxonomy, object_id: (int) $term->term_id );
			$meta    = $this->term_meta->get( (int) $term->term_id );
		}

		$choice = SocialImage::choose( $this->images ?? new MediaCatalog(), $context, $meta, $settings );
		$answer = array(
			'status' => 'ok',
			'scope'  => $scope,
		);

		if ( null !== $post ) {
			$answer['restricted'] = $context->is_restricted();
		}

		return $answer + $choice->report();
	}
}
