<?php
/**
 * The social image policy: which image a page shows on social networks.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain;

/**
 * The one policy of the social image, for the resolver and for the diagnostics alike, so what an administrator is told
 * is exactly what the page does.
 *
 * Open Graph chooses, strongest first: the custom Open Graph image, the featured image, the first usable image of the
 * content, the global default. Twitter chooses: the custom Twitter image, the custom Open Graph image, the featured
 * image, the content, the global default. An image that cannot be used never stops the chain: the next candidate is
 * tried. Nothing is changed or cleaned in what the editor stored; only the choice of the output is checked.
 *
 * A candidate is usable when it is tied to a registered media library image (see ImageCatalog), is a JPEG, PNG, WebP or
 * GIF and measures at least 200 pixels on both sides. These numbers are the product's own policy, not the minimum of
 * any protocol or network. The large Twitter card is only kept for an image of at least 300 by 200 pixels; anything
 * smaller gets the small card. Whether a crawler can really fetch the file is not something this policy promises.
 *
 * Content that is not public (a draft, a private or password protected post...) contributes no candidate of its own
 * and its content is never looked at; only the global default can stand in for it.
 *
 * The result carries machine codes only: a fixed source, status and reason vocabulary that never holds a URL, a path,
 * an attachment ID or any content.
 */
final class SocialImage {

	/**
	 * Smallest side of an image, in pixels. Product policy.
	 */
	public const MIN_SIZE = 200;

	/**
	 * Smallest width of an image that keeps the large Twitter card, in pixels. Product policy.
	 */
	public const CARD_MIN_WIDTH = 300;

	/**
	 * Smallest height of an image that keeps the large Twitter card, in pixels. Product policy.
	 */
	public const CARD_MIN_HEIGHT = 200;

	/**
	 * Images of the content that are looked at: the first sixteen IMG tags.
	 */
	public const MAX_CONTENT_IMAGES = 16;

	/**
	 * Bytes of the content that are looked at: the first 256 KiB.
	 */
	public const MAX_CONTENT_BYTES = 262144;

	/**
	 * The supported MIME types and the file extensions that are consistent with each.
	 */
	public const MIME_EXTENSIONS = array(
		'image/jpeg' => array( 'jpg', 'jpeg', 'jpe' ),
		'image/png'  => array( 'png' ),
		'image/webp' => array( 'webp' ),
		'image/gif'  => array( 'gif' ),
	);

	public const SOURCE_OG_IMAGE = 'og_image';

	public const SOURCE_TWITTER_IMAGE = 'twitter_image';

	public const SOURCE_FEATURED = 'featured';

	public const SOURCE_CONTENT = 'content';

	public const SOURCE_DEFAULT = 'default';

	/**
	 * Not an absolute http(s) URL (or not one the output may carry).
	 */
	public const REASON_INVALID_URL = 'invalid_url';

	/**
	 * Not the registered URL of a media library image or of one of its generated sizes.
	 */
	public const REASON_NOT_MEDIA = 'not_media';

	/**
	 * The attachment, or the post it is attached to, is not public.
	 */
	public const REASON_NOT_PUBLIC = 'not_public';

	/**
	 * The media library holds no size (or no file) for the image.
	 */
	public const REASON_NO_METADATA = 'no_metadata';

	/**
	 * The stored type, size, file name and URL contradict each other, or are not valid values.
	 */
	public const REASON_INCONSISTENT = 'inconsistent';

	/**
	 * Not a JPEG, PNG, WebP or GIF.
	 */
	public const REASON_TYPE_UNSUPPORTED = 'type_unsupported';

	/**
	 * Smaller than 200 pixels on a side.
	 */
	public const REASON_TOO_SMALL = 'too_small';

	/**
	 * Every reason code, the whole vocabulary.
	 */
	public const REASONS = array(
		self::REASON_INVALID_URL,
		self::REASON_NOT_MEDIA,
		self::REASON_NOT_PUBLIC,
		self::REASON_NO_METADATA,
		self::REASON_INCONSISTENT,
		self::REASON_TYPE_UNSUPPORTED,
		self::REASON_TOO_SMALL,
	);

	/**
	 * This source won.
	 */
	public const STATUS_SELECTED = 'selected';

	/**
	 * This source has a usable image, but a stronger source won.
	 */
	public const STATUS_USABLE = 'usable';

	/**
	 * Every candidate of this source was rejected; the reason says why (the first one for the content).
	 */
	public const STATUS_REJECTED = 'rejected';

	/**
	 * This source has no candidate.
	 */
	public const STATUS_UNSET = 'unset';

	/**
	 * Start of every diagnostic code this policy adds to a resolution: "social_image:" source ":" reason.
	 */
	public const CODE_PREFIX = 'social_image:';

	/**
	 * The large card was asked for, but the chosen image is too small for it.
	 */
	public const CARD_DOWNGRADED = 'social_image:twitter_card_downgraded';

	private const OPEN_GRAPH_CHAIN = array( self::SOURCE_OG_IMAGE, self::SOURCE_FEATURED, self::SOURCE_CONTENT, self::SOURCE_DEFAULT );

	private const TWITTER_CHAIN = array( self::SOURCE_TWITTER_IMAGE, self::SOURCE_OG_IMAGE, self::SOURCE_FEATURED, self::SOURCE_CONTENT, self::SOURCE_DEFAULT );

	/**
	 * Creates the result; use choose().
	 *
	 * @param ImageFacts|null                     $open_graph The image Open Graph shows, null for none.
	 * @param ImageFacts|null                     $twitter    The image Twitter shows, null for none.
	 * @param string                              $card       The Twitter card to print.
	 * @param string[]                            $codes      Diagnostic codes of the candidates that were tried and rejected.
	 * @param array<string, array<string, mixed>> $report     The structured report of both chains.
	 */
	private function __construct(
		private readonly ?ImageFacts $open_graph,
		private readonly ?ImageFacts $twitter,
		private readonly string $card,
		private readonly array $codes,
		private readonly array $report,
	) {
	}

	/**
	 * Chooses the images of one request (or of one stored object) through the catalog.
	 *
	 * Every candidate is looked at once, in one batch, and only candidates that exist are asked for: no candidate, no
	 * call. A restricted context (see Context::is_restricted()) offers the global default only.
	 *
	 * @param ImageCatalog            $catalog  Media library facts.
	 * @param Context                 $context  Everything known about the object; its featured image and content images are the candidates.
	 * @param array<array-key, mixed> $meta     Stored per-object meta; only the custom images are read.
	 * @param Settings                $settings Site wide settings: the default image and the preferred card.
	 */
	public static function choose( ImageCatalog $catalog, Context $context, array $meta, Settings $settings ): self {
		$entries = self::entries( $context, $meta, $settings->default_social_image() );
		$asked   = array();
		$reasons = array();
		$facts   = array();

		foreach ( $entries as $index => $entry ) {
			$url = $entry['url'];

			if ( '' !== $url ) {
				$url = Url::sanitize( $url );

				if ( null === $url ) {
					$reasons[ $index ] = self::REASON_INVALID_URL;
					continue;
				}
			}

			$asked[ $index ] = array(
				'url' => $url,
				'id'  => $entry['id'],
			);
		}

		$answers = array() === $asked ? array() : $catalog->inspect( $asked );

		foreach ( array_keys( $asked ) as $index ) {
			$answer = $answers[ $index ] ?? null;

			if ( ! $answer instanceof ImageFacts ) {
				$reasons[ $index ] = self::REASON_NOT_MEDIA;
				continue;
			}

			$reason            = self::judge( $answer );
			$reasons[ $index ] = '' === $reason || in_array( $reason, self::REASONS, true ) ? $reason : self::REASON_NOT_MEDIA;
			$facts[ $index ]   = $answer;
		}

		$by_source = array();

		foreach ( $entries as $index => $entry ) {
			$by_source[ $entry['source'] ][] = $index;
		}

		$codes      = array();
		$open_graph = self::walk( self::OPEN_GRAPH_CHAIN, $by_source, $reasons, $facts, $codes );
		$twitter    = self::walk( self::TWITTER_CHAIN, $by_source, $reasons, $facts, $codes );
		$card       = 'summary';
		$chosen     = $twitter['image'];

		if ( null !== $chosen ) {
			$card = $settings->twitter_card();

			if ( 'summary_large_image' === $card && ( $chosen->width < self::CARD_MIN_WIDTH || $chosen->height < self::CARD_MIN_HEIGHT ) ) {
				$card    = 'summary';
				$codes[] = self::CARD_DOWNGRADED;
			}
		}

		$report = array(
			'open_graph' => self::summary( $open_graph ),
			'twitter'    => self::summary( $twitter ) + array( 'card' => $card ),
		);

		return new self( $open_graph['image'], $twitter['image'], $card, array_values( array_unique( $codes ) ), $report );
	}

	/**
	 * Whether stored facts pass the policy: the reason code when they do not, an empty string when they do.
	 *
	 * @param ImageFacts $facts Facts, or a rejection, from the catalog.
	 */
	public static function judge( ImageFacts $facts ): string {
		if ( $facts->is_rejected() ) {
			return $facts->reason;
		}

		if ( null === Url::sanitize( $facts->url ) ) {
			return self::REASON_INVALID_URL;
		}

		if ( ! isset( self::MIME_EXTENSIONS[ $facts->mime ] ) ) {
			return self::REASON_TYPE_UNSUPPORTED;
		}

		if ( $facts->width < 1 || $facts->height < 1 ) {
			return self::REASON_NO_METADATA;
		}

		if ( $facts->width < self::MIN_SIZE || $facts->height < self::MIN_SIZE ) {
			return self::REASON_TOO_SMALL;
		}

		return '';
	}

	/**
	 * Whether the extension of a file name is one the MIME type goes with ("jpg", "jpeg" and "jpe" for image/jpeg).
	 *
	 * @param string $mime Lowercase MIME type.
	 * @param string $file File name or path.
	 */
	public static function extension_fits( string $mime, string $file ): bool {
		$dot = strrpos( $file, '.' );

		if ( false === $dot ) {
			return false;
		}

		return in_array( strtolower( substr( $file, $dot + 1 ) ), self::MIME_EXTENSIONS[ $mime ] ?? array(), true );
	}

	/**
	 * The image of Open Graph, null when none is usable.
	 */
	public function open_graph(): ?ImageFacts {
		return $this->open_graph;
	}

	/**
	 * The image of Twitter, null when none is usable.
	 */
	public function twitter(): ?ImageFacts {
		return $this->twitter;
	}

	/**
	 * The Twitter card to print: the preferred one, or the small card when there is no image or the image is too small
	 * for the large one.
	 */
	public function card(): string {
		return $this->card;
	}

	/**
	 * The codes of the candidates that were tried before an image was chosen (or all of them, when none was), plus the
	 * card downgrade. Machine codes only: "social_image:" source ":" reason.
	 *
	 * @return string[]
	 */
	public function diagnostics(): array {
		return $this->codes;
	}

	/**
	 * The structured report: per chain the source that won and a line per source with a candidate, for the Twitter
	 * chain also the card. Fixed codes only. The global default is always listed, so an administrator sees when it is
	 * missing.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function report(): array {
		return $this->report;
	}

	/**
	 * The report of one chain.
	 *
	 * @param array{image: ImageFacts|null, source: string, steps: array<int, array<string, string>>} $chain A chain, as walk() returns it.
	 * @return array<string, mixed>
	 */
	private static function summary( array $chain ): array {
		$steps = array();

		foreach ( $chain['steps'] as $step ) {
			if ( self::STATUS_UNSET !== $step['status'] || self::SOURCE_DEFAULT === $step['source'] ) {
				$steps[] = $step;
			}
		}

		return array(
			'selected'   => '' === $chain['source'] ? null : $chain['source'],
			'candidates' => $steps,
		);
	}

	/**
	 * The candidates of an object in the order the content gives them, each with its source.
	 *
	 * @param Context                 $context       Everything known about the object.
	 * @param array<array-key, mixed> $meta          Stored per-object meta.
	 * @param string                  $default_image The global default image URL, empty for none.
	 * @return array<int, array{source: string, url: string, id: int}>
	 */
	private static function entries( Context $context, array $meta, string $default_image ): array {
		$entries = array();

		if ( ! $context->is_restricted() ) {
			foreach ( array( self::SOURCE_OG_IMAGE, self::SOURCE_TWITTER_IMAGE ) as $field ) {
				$value = $meta[ $field ] ?? null;

				if ( is_string( $value ) && '' !== $value ) {
					$entries[] = array(
						'source' => $field,
						'url'    => $value,
						'id'     => 0,
					);
				}
			}

			$featured_url = (string) $context->featured_image;

			if ( '' !== $featured_url || $context->featured_image_id > 0 ) {
				$entries[] = array(
					'source' => self::SOURCE_FEATURED,
					'url'    => $featured_url,
					'id'     => max( 0, (int) $context->featured_image_id ),
				);
			}

			foreach ( array_slice( $context->content_images, 0, self::MAX_CONTENT_IMAGES ) as $image ) {
				if ( '' !== (string) $image['url'] || (int) $image['id'] > 0 ) {
					$entries[] = array(
						'source' => self::SOURCE_CONTENT,
						'url'    => (string) $image['url'],
						'id'     => max( 0, (int) $image['id'] ),
					);
				}
			}
		}

		if ( '' !== $default_image ) {
			$entries[] = array(
				'source' => self::SOURCE_DEFAULT,
				'url'    => $default_image,
				'id'     => 0,
			);
		}

		return $entries;
	}

	/**
	 * Walks one chain: the first source with a usable candidate wins, and a source whose candidates were all rejected
	 * is noted (as a code too, while nothing has won yet) and passed over.
	 *
	 * @param string[]               $order     Sources, strongest first.
	 * @param array<string, int[]>   $by_source Entry positions by source, in the order of the entries.
	 * @param array<int, string>     $reasons   Rejection reason by entry position, empty for a usable candidate.
	 * @param array<int, ImageFacts> $facts     Facts by entry position.
	 * @param string[]               &$codes    Diagnostic codes; appended to.
	 * @return array{image: ImageFacts|null, source: string, steps: array<int, array<string, string>>}
	 */
	private static function walk( array $order, array $by_source, array $reasons, array $facts, array &$codes ): array {
		$image  = null;
		$chosen = '';
		$steps  = array();

		foreach ( $order as $source ) {
			$positions = $by_source[ $source ] ?? array();

			if ( array() === $positions ) {
				$steps[] = self::step( $source, self::STATUS_UNSET, '' );
				continue;
			}

			$usable = null;
			$first  = '';

			foreach ( $positions as $position ) {
				$reason = $reasons[ $position ] ?? self::REASON_NOT_MEDIA;

				if ( '' === $reason ) {
					$usable = $position;
					break;
				}

				if ( '' === $first ) {
					$first = $reason;
				}
			}

			if ( null === $usable ) {
				$steps[] = self::step( $source, self::STATUS_REJECTED, $first );

				if ( null === $image ) {
					$codes[] = self::CODE_PREFIX . $source . ':' . $first;
				}

				continue;
			}

			if ( null !== $image ) {
				$steps[] = self::step( $source, self::STATUS_USABLE, '' );
				continue;
			}

			$image   = $facts[ $usable ] ?? null;
			$chosen  = null === $image ? '' : $source;
			$steps[] = self::step( $source, null === $image ? self::STATUS_UNSET : self::STATUS_SELECTED, '' );
		}

		return array(
			'image'  => $image,
			'source' => $chosen,
			'steps'  => $steps,
		);
	}

	/**
	 * One line of a chain report.
	 *
	 * @param string $source Source code.
	 * @param string $status Status code.
	 * @param string $reason Reason code, empty for none.
	 * @return array<string, string>
	 */
	private static function step( string $source, string $status, string $reason ): array {
		return array(
			'source' => $source,
			'status' => $status,
			'reason' => $reason,
		);
	}
}
