<?php
/**
 * Reads the content of an image of the media library that may be sent to the model.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\AI;

use Closure;
use MagneroSEO\Domain\AI\Content;
use MagneroSEO\Domain\AI\ImagePreparation;
use MagneroSEO\Domain\AI\Kind;
use MagneroSEO\Domain\AI\Limits;
use MagneroSEO\Domain\AI\Settings;
use MagneroSEO\Domain\AI\SourceImage;
use MagneroSEO\Domain\AI\VisionImage;
use MagneroSEO\Domain\Portability\Capacity;
use MagneroSEO\Domain\Text;
use MagneroSEO\Infrastructure\WordPress\AI\Images\NativePreparation;
use MagneroSEO\Infrastructure\WordPress\Analysis\Policy\ContentLocale;
use MagneroSEO\Infrastructure\WordPress\ObjectFacts;
use MagneroSEO\Infrastructure\WordPress\Portability\AltTarget;
use MagneroSEO\Infrastructure\WordPress\Portability\AltValue;
use MagneroSEO\Infrastructure\WordPress\Portability\VerifiedReads;
use Throwable;
use WP_Post;

/**
 * The only place that turns an image of the media library into something that can leave the site: the four text parts of the attachment and the verified bytes of ONE file of it (Content with a VisionImage). It applies
 * the protections BEFORE the metadata, the path or a single byte of a file is read, in this order, and answers with a fixed word the first time one fails: "not_found" (no such post, or it is not an attachment),
 * "forbidden" (the person may not edit the attachment, or one of its ancestors: the right is the one of WordPress on the object, asked for the person given), "not_public" (the chain of parents is broken, cyclic or longer than
 * 16 (walked from the raw fields BEFORE any status helper of WordPress, which would recurse through it), or an ancestor is missing, not published, protected by a password, hidden by bbPress or of a type without a front end,
 * or the attachment itself is restricted), "type_not_chosen" (the post type of an ancestor was not chosen in the settings; for an attachment WITHOUT a parent, the type
 * "attachment" was not chosen), "not_image" (the stored media type is not an image) and "unsupported" (an image of a format that is not taken). A "forbidden" is answered before anything about the status is told.
 *
 * An attachment without a parent can be sent only when the type "attachment" was chosen. The screens to make that choice are not part of this class (the settings of the family and the admin come in a later task), so until
 * they exist the choice can only be made by the stored settings and no administrator is offered it.
 *
 * Only after the protections: the fingerprint of the alternative text the attachment holds now (one fresh, proven read of the rows of the meta "_wp_attachment_image_alt" straight from the database, never through the
 * cache of the meta: no row is a proven absence, one row is decoded by AltValue, and more than one row, a read that is not proven, a cell over the bound or a cell that is not exactly one text is "unavailable"; the text is
 * only hashed, never kept or sent, and an absent text and an explicit empty one have two fingerprints), the title, the caption, the description and the title of the parent (plain text, each cut at Limits::FIELD_CHARS and
 * named when cut; never an address, the body of a post or a prompt), the language (the locale of the content of the attachment when a ContentLocale was given, else the one of the site) and the file.
 *
 * The file is ONLY the current canonical file of the attachment (the unfiltered path of WordPress): the complete frame of what the attachment is now, even when a person edited it on purpose. No registered size, no
 * crop, no backup and no original_image is looked at or substituted, and no address is fetched. The bytes are one bounded snapshot of at most SourceImage::MAX_BYTES (8 MiB), made a SourceImage (closed type, edges and
 * pixels inside the bounds of the snapshot), whose media type must be the stored one and whose edges must be the recorded ones when WordPress recorded them. Only then an ImagePreparation (the given one, or the native
 * one made on first need) turns the whole source into the ONE image of the request, which must be a PNG inside the bounds of VisionImage; the content is derived from exactly that image, the fresh ALT fingerprint and
 * the fingerprint of the source bytes, so another original that is reduced to the same small image is another content. A fixed refusal of the preparation is answered unchanged, an exception or an answer that is not
 * one of the fixed words is "unavailable", and nothing about the file, the error or the path is in an answer. The reader grants no consent and enables nothing: the capability is separate.
 *
 * The file is read from disk only: a real path under the real uploads directory of the current site, no wrapper, no traversal, no link, a regular readable file, one bounded read of at most one byte more than the
 * snapshot bound, and the same identity of the file (device, inode, size, modification time) before and after the read. A file that is not on the disk (an offload to a remote service, a missing file), a path that fails
 * any of these checks or a file that changed while it was read is "unavailable" (a regular file over the byte bound is "too_large", and is not read), and no address is ever fetched. No raw path appears in an answer.
 * The check is not an atomic proof against an owner of the file system who swaps files on purpose between two calls; no such claim is made. Nothing is written: no row, no meta, no file, no cache.
 */
final class AttachmentReader {

	/**
	 * The words of a refusal of the preparation or of the snapshot that are passed on unchanged; any other word is "unavailable".
	 */
	private const REFUSALS = array( 'invalid', 'unsupported', 'too_large', 'unavailable', 'resource_limit' );

	/**
	 * The most parents of an attachment that are walked; a longer chain is "not_public".
	 */
	private const MAX_DEPTH = 16;

	/**
	 * The mask and the value of the type of a regular file in the mode of a stat call.
	 */
	private const TYPE_MASK    = 0170000;
	private const TYPE_REGULAR = 0100000;

	/**
	 * Creates the reader.
	 *
	 * @param Closure               $can_edit    Takes a person's ID and a post ID and returns whether that person may edit that post.
	 * @param ContentLocale|null    $locale      The locale of the content of a post, asked for only after every protection passed; null for the site locale.
	 * @param ImagePreparation|null $preparation The preparation of the source image; null makes the native one, only after every protection and the source passed.
	 *
	 * @phpstan-param Closure(int, int): bool $can_edit
	 */
	public function __construct( private readonly Closure $can_edit, private readonly ?ContentLocale $locale = null, private readonly ?ImagePreparation $preparation = null ) {
	}

	/**
	 * Reads the content of the image of an attachment for the alternative text, or says why it cannot be read.
	 *
	 * @param int      $attachment_id The attachment.
	 * @param Settings $settings      The settings (the post types that were chosen).
	 * @param int      $user          The person the content is read for.
	 * @return Content|string The content, or the word of the refusal ("unavailable", "invalid" and "too_large" say that no usable file was found).
	 */
	public function read( int $attachment_id, Settings $settings, int $user ): Content|string {
		$post = $attachment_id > 0 ? get_post( $attachment_id ) : null;

		if ( ! $post instanceof WP_Post || 'attachment' !== $post->post_type ) {
			return 'not_found';
		}

		if ( true !== ( $this->can_edit )( $user, $post->ID ) ) {
			return 'forbidden';
		}

		// The status helper of WordPress follows an attachment that inherits through its parents, and through the parents of those that are attachments too, with no bound of its own: a cycle or a very long chain
		// would recurse before any file is read. The chain is therefore walked FIRST, from the raw fields, with the identifiers seen and a bound, and the helper is asked only on a chain that is proven finite.
		$ancestors = self::ancestors( $post );

		if ( null === $ancestors ) {
			return 'not_public';
		}

		foreach ( $ancestors as $ancestor ) {
			if ( true !== ( $this->can_edit )( $user, $ancestor->ID ) ) {
				return 'forbidden';
			}

			if ( ObjectFacts::visibility( $ancestor )['restricted'] || ! is_post_type_viewable( $ancestor->post_type ) ) {
				return 'not_public';
			}

			if ( ! $settings->allows_type( $ancestor->post_type ) ) {
				return 'type_not_chosen';
			}
		}

		$parent = $ancestors[0] ?? null;

		if ( ObjectFacts::visibility( $post )['restricted'] || ! is_post_type_viewable( 'attachment' ) ) {
			return 'not_public';
		}

		if ( null === $parent && ! $settings->allows_type( 'attachment' ) ) {
			return 'type_not_chosen';
		}

		$mime = (string) $post->post_mime_type;

		if ( ! str_starts_with( $mime, 'image/' ) ) {
			return 'not_image';
		}

		if ( ! in_array( $mime, VisionImage::mimes(), true ) ) {
			return 'unsupported';
		}

		// Only here, after the attachment was found, the person may edit it (and its parent), it is public and its type was chosen: the alternative text is fingerprinted from a fresh proven read, the metadata, the
		// path and the file are read, the image is prepared, and the language is asked for.
		$alt = self::alt_fingerprint( $post->ID );

		if ( null === $alt ) {
			return 'unavailable';
		}

		$source = self::source( $post, $mime );

		if ( ! $source instanceof SourceImage ) {
			return $source;
		}

		$image = $this->prepared( $source );

		if ( ! $image instanceof VisionImage ) {
			return $image;
		}

		$language = str_replace( ' ', '', null === $this->locale ? get_locale() : $this->locale->of( $post ) );
		$cut      = array();
		$parts    = array(
			'title'        => self::part( $post->post_title, 'title', $cut ),
			'caption'      => self::part( $post->post_excerpt, 'caption', $cut ),
			'description'  => self::part( self::body( $post->post_content ), 'description', $cut ),
			'parent_title' => null === $parent ? '' : self::part( $parent->post_title, 'parent_title', $cut ),
		);

		return Content::make( Kind::ALT, 'attachment', $post->ID, '' === $language ? 'en_US' : $language, $parts, $cut, $image, $alt, $source->fingerprint() ) ?? 'empty';
	}

	/**
	 * The parents of an attachment, nearest first, as far as they matter to its status: the parent, and again the parent of it while that is an attachment too, up to the first post that is not an attachment (the status
	 * of a post that is not an attachment does not follow its own parent). Null when the chain is not proven finite and complete: a parent that does not exist, an identifier that was already seen (a cycle, a post that is
	 * its own parent included) or more than MAX_DEPTH parents. Only the raw fields of the posts are read; no status helper, no metadata and no file is asked for.
	 *
	 * @param WP_Post $post The attachment.
	 * @return list<WP_Post>|null
	 */
	private static function ancestors( WP_Post $post ): ?array {
		$seen    = array( $post->ID => true );
		$list    = array();
		$current = $post;

		while ( (int) $current->post_parent > 0 ) {
			$id = (int) $current->post_parent;

			if ( isset( $seen[ $id ] ) || count( $list ) >= self::MAX_DEPTH ) {
				return null;
			}

			$parent = get_post( $id );

			if ( ! $parent instanceof WP_Post || $parent->ID !== $id ) {
				return null;
			}

			$seen[ $id ] = true;
			$list[]      = $parent;

			if ( 'attachment' !== $parent->post_type ) {
				break;
			}

			$current = $parent;
		}

		return $list;
	}

	/**
	 * The fingerprint of the alternative text the attachment holds NOW, from a fresh proven read of the rows of its meta straight from the database (never the cache of the meta): the SHA-256 of the canonical text of the
	 * list of the texts (an empty list for a proven absence, a list of one text for one row, so an absent text and an explicit empty one differ). A read that is not proven or whose cell is over the bound, more than one row,
	 * and a cell that AltValue does not take as exactly one text (a serialized array, a text that is not valid UTF-8, and the like) are null (the caller says "unavailable"). Nothing is unserialized and the text itself is never kept or sent.
	 *
	 * @param int $attachment_id The attachment (every protection passed).
	 */
	private static function alt_fingerprint( int $attachment_id ): ?string {
		$rows = VerifiedReads::meta_rows_of_object( 'post', $attachment_id, AltTarget::META_KEY, Capacity::SOURCE_VALUE_BYTES );

		if ( null === $rows || count( $rows ) > 1 ) {
			return null;
		}

		$value = null;

		if ( array() !== $rows ) {
			$value = AltValue::from_raw( $rows[0]['meta_value'] );

			if ( null === $value ) {
				return null;
			}
		}

		$fingerprint = AltValue::fingerprint( $value );

		return '' === $fingerprint ? null : $fingerprint;
	}

	/**
	 * Reads the current canonical file of the attachment, once and bounded, and makes it a SourceImage that is the one that was recorded, or answers with the fixed word of the failure. Nothing but the main file is looked
	 * at: of the metadata only the recorded edges of the main file are read (the sizes are ignored, and none of their files is opened).
	 *
	 * @param WP_Post $post The attachment (every protection passed).
	 * @param string  $mime Its stored media type, one that is taken.
	 * @return SourceImage|string The snapshot, or "unavailable", "invalid", "too_large" or "unsupported".
	 */
	private static function source( WP_Post $post, string $mime ): SourceImage|string {
		$file = get_attached_file( $post->ID, true );
		$meta = wp_get_attachment_metadata( $post->ID, true );
		$dir  = wp_get_upload_dir();
		$base = is_array( $dir ) && empty( $dir['error'] ) && isset( $dir['basedir'] ) && is_string( $dir['basedir'] ) ? $dir['basedir'] : '';

		if ( ! is_string( $file ) || '' === $file || '' === $base ) {
			return 'unavailable';
		}

		$over  = false;
		$bytes = self::bytes( $file, $base, $over );

		if ( ! is_string( $bytes ) ) {
			return $over ? 'too_large' : 'unavailable';
		}

		$source = SourceImage::make( $bytes );

		unset( $bytes );

		if ( ! $source instanceof SourceImage ) {
			return self::refusal( $source );
		}

		$meta   = is_array( $meta ) ? $meta : array();
		$width  = self::whole( $meta['width'] ?? null );
		$height = self::whole( $meta['height'] ?? null );

		if ( $source->mime !== $mime || ( null !== $width && $width !== $source->width ) || ( null !== $height && $height !== $source->height ) ) {
			return 'unavailable';
		}

		return $source;
	}

	/**
	 * Prepares the whole source into the one image of the request (the given preparation, or the native one made only now), and checks what comes back: a PNG of VisionImage inside its bounds. A fixed refusal is passed on,
	 * an exception, a word that is not one of the fixed ones and any other answer are "unavailable"; nothing of an error is kept.
	 *
	 * @param SourceImage $source The snapshot (every protection and the source checks passed).
	 * @return VisionImage|string The image, or one of the fixed words.
	 */
	private function prepared( SourceImage $source ): VisionImage|string {
		try {
			$image = ( $this->preparation ?? new NativePreparation() )->prepare( $source );
		} catch ( Throwable ) {
			return 'unavailable';
		}

		if ( is_string( $image ) ) {
			return self::refusal( $image );
		}

		// ImagePreparation::prepare() has the native return type VisionImage|string (an answer of another type is a TypeError, caught above as "unavailable"), and the text was handled: only the image is left to judge.
		if ( 'image/png' !== $image->mime || $image->width > VisionImage::MAX_EDGE || $image->height > VisionImage::MAX_EDGE ) {
			return 'unavailable';
		}

		return $image;
	}

	/**
	 * A word of refusal that is passed on: one of the fixed words, else "unavailable".
	 *
	 * @param string $word The word of the snapshot or of the preparation.
	 */
	private static function refusal( string $word ): string {
		return in_array( $word, self::REFUSALS, true ) ? $word : 'unavailable';
	}

	/**
	 * The bytes of a file of the uploads directory, or null when anything about the file is not what is promised: the path, the place, the type, the size or the identity before and after the read.
	 *
	 * @param string $path The path of the file.
	 * @param string $base The uploads directory of the current site, as WordPress gives it.
	 * @param bool   $over Set to true when the file is a regular file larger than the source bound (the one reason that is not "unavailable").
	 */
	private static function bytes( string $path, string $base, bool &$over ): ?string {
		if ( str_contains( $path, "\0" ) || 1 === preg_match( '#^[A-Za-z][A-Za-z0-9+.\-]+:#', $path ) || 1 === preg_match( '#(^|[\\\\/])\.\.([\\\\/]|$)#', $path ) || str_contains( $base, "\0" ) ) {
			return null;
		}

		clearstatcache( true );

		$root = realpath( $base );
		$real = realpath( $path );

		if ( ! is_string( $root ) || ! is_string( $real ) || is_link( $path ) || ! str_starts_with( $real, rtrim( $root, '/\\' ) . DIRECTORY_SEPARATOR ) ) {
			return null;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- The file may vanish between the checks; the answer is the fixed word of the caller.
		$before = @stat( $real );

		if ( ! self::regular( $before ) ) {
			return null;
		}

		$over = $before['size'] > SourceImage::MAX_BYTES;

		if ( $over || $before['size'] < 1 ) {
			return null;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.PHP.NoSilencedErrors.Discouraged -- A bounded read of one regular file under the uploads directory of this site, and nothing else; the WordPress file system classes have no bounded read.
		$handle = @fopen( $real, 'rb' );

		if ( false === $handle ) {
			return null;
		}

		$open  = fstat( $handle );
		$bytes = self::same( $before, $open ) ? stream_get_contents( $handle, SourceImage::MAX_BYTES + 1 ) : false;
		$last  = fstat( $handle );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the handle above.
		fclose( $handle );

		clearstatcache( true );

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- The file may vanish between the checks; the answer is the fixed word of the caller.
		$after = @stat( $real );

		if ( ! is_string( $bytes ) || strlen( $bytes ) !== $before['size'] || ! self::same( $before, $last ) || ! self::same( $before, $after ) || realpath( $path ) !== $real || is_link( $path ) ) {
			return null;
		}

		return $bytes;
	}

	/**
	 * Whether a stat answer is that of a regular file.
	 *
	 * @param mixed $stat The answer of stat() or fstat().
	 *
	 * @phpstan-assert-if-true array{mode: int, size: int, dev: int, ino: int, mtime: int} $stat
	 */
	private static function regular( mixed $stat ): bool {
		return is_array( $stat ) && isset( $stat['mode'], $stat['size'], $stat['dev'], $stat['ino'], $stat['mtime'] ) && is_int( $stat['mode'] ) && self::TYPE_REGULAR === ( $stat['mode'] & self::TYPE_MASK );
	}

	/**
	 * Whether two stat answers name the same regular file in the same state: the device, the inode, the size and the modification time.
	 *
	 * @param mixed $first  The first answer.
	 * @param mixed $second The second answer.
	 */
	private static function same( mixed $first, mixed $second ): bool {
		if ( ! self::regular( $first ) || ! self::regular( $second ) ) {
			return false;
		}

		foreach ( array( 'dev', 'ino', 'size', 'mtime' ) as $field ) {
			if ( $first[ $field ] !== $second[ $field ] ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * A recorded number, only when it is a whole number of at least 1.
	 *
	 * @param mixed $value The recorded value.
	 */
	private static function whole( mixed $value ): ?int {
		return is_int( $value ) && $value >= 1 ? $value : null;
	}

	/**
	 * The plain text of the description: the shortcodes (registered or not), the tags and the entities taken out.
	 *
	 * @param string $content The stored text.
	 */
	private static function body( string $content ): string {
		return (string) preg_replace( '/\[\/?[A-Za-z0-9_-]+(?:\s[^\]]*)?\]/', ' ', strip_shortcodes( $content ) );
	}

	/**
	 * One part: plain text, cut at its bound; the name is added to the list of the cut parts when it was cut.
	 *
	 * @param string $raw  The stored text.
	 * @param string $name The name of the part.
	 * @param array  $cut  The list of the cut parts (added to).
	 *
	 * @phpstan-param list<string> $cut
	 */
	private static function part( string $raw, string $name, array &$cut ): string {
		$text = Text::from_html( $raw );

		if ( Text::length( $text ) <= Limits::FIELD_CHARS ) {
			return $text;
		}

		$cut[] = $name;

		return Text::truncate( $text, Limits::FIELD_CHARS );
	}
}
