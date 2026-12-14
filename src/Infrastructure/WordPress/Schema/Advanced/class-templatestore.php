<?php
/**
 * The storage of the schema template document of the site.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Schema\Advanced;

use Closure;
use MagneroSEO\Domain\Schema\Advanced\Limits;
use MagneroSEO\Domain\Schema\Advanced\TemplateDocument;
use MagneroSEO\Infrastructure\WordPress\Local\JsonOption;
use MagneroSEO\Infrastructure\WordPress\Rows;
use Throwable;

/**
 * Keeps the template document of the site in one option (Names::OPTION_TEMPLATES) as canonical JSON, never autoloaded, written only by compare-and-swap
 * (JsonOption). Nothing is read when the object is built: the document is read the first time somebody asks, once per request (cached()), and only
 * for a page that has something to ask about (the head output asks after the cheap gates have passed).
 *
 * A stored value is a document only if decoding and re-encoding it gives the same bytes; anything else, a newer version, a damaged record, is
 * reported by TemplateDocument as BLOCKED or CORRUPT and never replaced. A write is based on fresh(), the database row itself, and is refused (STALE)
 * when the row is no longer the text the caller read. A document over Limits::TEMPLATE_DOCUMENT_BYTES bytes is refused (OVER_CAPACITY), never cut. An
 * empty collection is not stored: writing one removes the option.
 *
 * The one place every commit of the library passes: a listener (optional) is called after a write that was SAVED, with the library as it was before the write (the document the caller read,
 * decoded from the exact text it based the write on; an empty one when there was none), the library after and the time of the commit. It is how the dates of the pages that a template change
 * reaches are carried to the sitemap (see Propagation). A listener never decides anything about the write: it runs after it, and whatever it throws is dropped, so a commit that happened is
 * always reported as it happened. A write that was refused, stale or failed announces nothing; a write that changed nothing is SAVED and is announced as a commit whose before and after are the
 * same library, which the listener sees and ignores.
 */
final class TemplateStore {

	public const SAVED         = 'saved';
	public const STALE         = 'stale';
	public const FAILED        = 'failed';
	public const OVER_CAPACITY = 'over_capacity';

	/**
	 * The storage of the option.
	 *
	 * @var JsonOption
	 */
	private JsonOption $option;

	/**
	 * The document read in this request, keyed by current blog ID so multisite blog switches never reuse another site's templates.
	 *
	 * @var array<int, array{state: string, document: TemplateDocument}>
	 */
	private array $memo = array();

	/**
	 * Creates the store.
	 *
	 * @param Closure|null $committed Called after a write was SAVED, with the library before, the library after and the time of the commit in Unix seconds; null for none.
	 *
	 * @phpstan-param (Closure(TemplateDocument, TemplateDocument, int): void)|null $committed
	 */
	public function __construct( private readonly ?Closure $committed = null ) {
		$this->option = new JsonOption( Names::OPTION_TEMPLATES, false );
	}

	/**
	 * The document from the options cache, read once per request per site.
	 *
	 * @return array{state: string, document: TemplateDocument}
	 */
	public function cached(): array {
		$blog_id = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;

		if ( ! isset( $this->memo[ $blog_id ] ) ) {
			$this->memo[ $blog_id ] = self::decode( $this->option->cached() );
		}

		return $this->memo[ $blog_id ];
	}

	/**
	 * The document from the database row itself, the basis of a write, with the exact stored text (null when there is none).
	 *
	 * @return array{state: string, document: TemplateDocument, raw: string|null}
	 */
	public function fresh(): array {
		$read = $this->option->fresh();

		return self::decode( $read ) + array( 'raw' => $read['raw'] );
	}

	/**
	 * Writes the document: an empty one removes the option, any other replaces it, both only while the row still holds exactly the text the caller read
	 * (null when it found none).
	 *
	 * @param TemplateDocument $document     The document to store.
	 * @param string|null      $expected_raw The exact stored text the change is based on, null when there was none.
	 * @return string SAVED, STALE, FAILED or OVER_CAPACITY.
	 */
	public function save( TemplateDocument $document, ?string $expected_raw ): string {
		$status = $this->write( $document, $expected_raw );

		if ( self::SAVED === $status && null !== $this->committed ) {
			try {
				( $this->committed )( self::decode( JsonOption::interpret( $expected_raw ) )['document'], $document, time() );
			} catch ( Throwable ) {
				// A commit that happened is a commit, whatever the one that was told about it did.
				$this->memo = array();
			}
		}

		return $status;
	}

	/**
	 * Writes the document (the body of save()).
	 *
	 * @param TemplateDocument $document     The document to store.
	 * @param string|null      $expected_raw The exact stored text the change is based on, null when there was none.
	 * @return string SAVED, STALE, FAILED or OVER_CAPACITY.
	 */
	private function write( TemplateDocument $document, ?string $expected_raw ): string {
		$blog_id = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;

		unset( $this->memo[ $blog_id ] );

		if ( 0 === $document->count() ) {
			// Nothing to remove when the caller found no row: SAVED only if the database still has none (a fresh look, not a lock, since nothing is
			// written); a row that appeared since, of any state, is STALE.
			if ( null === $expected_raw ) {
				return JsonOption::ABSENT === $this->option->fresh()['status'] ? self::SAVED : self::STALE;
			}

			return Rows::delete_option( Names::OPTION_TEMPLATES, $expected_raw ) ? self::SAVED : self::STALE;
		}

		$json = JsonOption::encode( $document->to_array() );

		if ( null === $json ) {
			return self::FAILED;
		}

		if ( strlen( $json ) > Limits::TEMPLATE_DOCUMENT_BYTES ) {
			return self::OVER_CAPACITY;
		}

		return match ( $this->option->write( $document->to_array(), $expected_raw ) ) {
			JsonOption::SAVED => self::SAVED,
			JsonOption::STALE => self::STALE,
			default => self::FAILED,
		};
	}

	/**
	 * Reads what the option holds.
	 *
	 * @param array{status: string, document: array<array-key, mixed>|null, raw: string|null} $read What JsonOption found.
	 * @return array{state: string, document: TemplateDocument}
	 */
	private static function decode( array $read ): array {
		if ( JsonOption::ABSENT === $read['status'] ) {
			return TemplateDocument::from_array( null );
		}

		if ( JsonOption::PRESENT !== $read['status'] || null === $read['document'] ) {
			return array(
				'state'    => TemplateDocument::CORRUPT,
				'document' => TemplateDocument::empty(),
			);
		}

		return TemplateDocument::from_array( $read['document'] );
	}
}
