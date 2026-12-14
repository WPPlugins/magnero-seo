<?php
/**
 * The one place that validates and makes changes to the locations and the local preferences.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Local;

use Closure;
use MagneroSEO\Domain\ImageCatalog;
use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\Local\LocalPrefs;
use MagneroSEO\Domain\Local\Location;
use MagneroSEO\Domain\Local\LocationBook;
use MagneroSEO\Domain\Schema\SiteLogo;
use MagneroSEO\Infrastructure\WordPress\Localization\LocalIssueMessages;
use Throwable;

/**
 * Create, update, delete, make primary and save preferences, with no transport: an admin screen, a REST route or an MCP tool use the
 * same methods and rules. The caller is authorized by a closure the transport gives; every call asks it first (FORBIDDEN, nothing read
 * or changed). Beyond the domain rules it checks with WordPress that the logo is an image (and passes the logo policy when a catalog
 * was given) and that the page is an existing post of a public type. A change is made from a fresh read, only when the caller's
 * revision is the stored one, and written by compare-and-swap (STALE otherwise); newer or damaged data answers BLOCKED.
 *
 * The preferences have a revision of their own, apart from the revision of the list of locations: a hash of the exact bytes of the stored preferences (LocalPrefsStore::revision_of()), given only
 * together with the document it was made from, by ONE fresh read (preferences_view(), snapshot()). A screen that shows the whole preferences form carries it and saves with
 * save_preferences_from() (STALE when the stored preferences are no longer the ones it showed, so an old form never writes its old values over a newer change); a caller that changes only some
 * choices uses change_preferences(), which applies just those choices to the document it reads at that moment. save_preferences() is the unversioned full replacement for a trusted caller that has
 * no screen to be stale against; no form or tool of this plugin reaches it.
 */
final class LocationManagement {

	/**
	 * How many times a partial change of the preferences reads the stored preferences and tries to write them, in all, when another writer wins the compare-and-swap each time.
	 */
	public const PREFERENCE_ATTEMPTS = 3;

	/**
	 * Creates the service.
	 *
	 * @param LocationRepository $locations The stored locations.
	 * @param LocalPrefsStore    $prefs     The stored preferences.
	 * @param Closure            $authorize Returns whether the caller may manage the local data.
	 * @param ImageCatalog|null  $images    Media library facts, to apply the logo policy at save time; null checks only that the ID is an image.
	 */
	public function __construct(
		private readonly LocationRepository $locations,
		private readonly LocalPrefsStore $prefs,
		private readonly Closure $authorize,
		private readonly ?ImageCatalog $images = null,
	) {
	}

	/**
	 * The stored locations and preferences for a caller who is allowed to see them, or null. "revision" is the revision of the list of locations; "preferences_revision" is the one of the
	 * preferences (an empty text while they cannot be read), made from the very read that gave "preferences".
	 *
	 * @return array{state: string, revision: string, primary_id: int, locations: array<int, array<string, mixed>>, preferences: array<string, mixed>|null, preferences_revision: string}|null
	 */
	public function snapshot(): ?array {
		if ( ! $this->allowed() ) {
			return null;
		}

		$book  = $this->locations->book();
		$prefs = $this->read_preferences();

		return array(
			'state'                => $this->locations->state(),
			'revision'             => $book->revision(),
			'primary_id'           => $book->primary_id(),
			'locations'            => array_map( static fn ( Location $location ): array => $location->to_array(), $book->all() ),
			'preferences'          => null === $prefs['preferences'] ? null : $prefs['preferences']->to_array(),
			'preferences_revision' => $prefs['revision'],
		);
	}

	/**
	 * The stored preferences for a caller who is allowed to see them, or null: the document, what it is and its revision, all from ONE fresh read of the stored row (never from the options cache,
	 * which another request may have outdated). The preferences are null and the revision is an empty text while the stored value is newer or damaged; nothing can be saved over it.
	 *
	 * @return array{state: string, revision: string, preferences: LocalPrefs|null}|null
	 */
	public function preferences_view(): ?array {
		return $this->allowed() ? $this->read_preferences() : null;
	}

	/**
	 * Adds a location.
	 *
	 * @param array<array-key, mixed> $input    The fields of the location.
	 * @param string                  $revision The revision of the list the caller based the change on.
	 */
	public function create( array $input, string $revision ): ManagementResult {
		return $this->change( $revision, fn ( LocationBook $book ): array => $this->with_location( $book, 0, $input ) );
	}

	/**
	 * Replaces the fields of a location.
	 *
	 * @param int                     $id       The ID of the location.
	 * @param array<array-key, mixed> $input    The new fields.
	 * @param string                  $revision The revision of the list the caller based the change on.
	 */
	public function update( int $id, array $input, string $revision ): ManagementResult {
		return $this->change( $revision, fn ( LocationBook $book ): array => $this->with_location( $book, $id, $input ) );
	}

	/**
	 * Deletes a location.
	 *
	 * @param int    $id       The ID of the location.
	 * @param string $revision The revision of the list the caller based the change on.
	 */
	public function delete( int $id, string $revision ): ManagementResult {
		return $this->change(
			$revision,
			static function ( LocationBook $book ) use ( $id ): array {
				$book = $book->remove( $id );

				return array(
					'book'   => $book,
					'id'     => $id,
					'issues' => array(),
				);
			}
		);
	}

	/**
	 * Chooses the primary location.
	 *
	 * @param int    $id       The ID of the location.
	 * @param string $revision The revision of the list the caller based the change on.
	 */
	public function set_primary( int $id, string $revision ): ManagementResult {
		return $this->change(
			$revision,
			static function ( LocationBook $book ) use ( $id ): array {
				return array(
					'book'   => $book->with_primary( $id ),
					'id'     => $id,
					'issues' => array(),
				);
			}
		);
	}

	/**
	 * Saves the whole preferences of the module (the switch included) from the form that showed them: the form's revision (the one preferences_view() gave when it was printed) must be the
	 * revision of the stored preferences now, so a form that was opened before another change was saved is refused (STALE) and writes nothing, however many of its values would have been
	 * the same. A form with no revision, or one that is no revision this plugin makes, is refused (INVALID, path "revision"). Newer or damaged stored data answers BLOCKED. The permission is asked
	 * again right before the write.
	 *
	 * @param array<array-key, mixed> $input    The choices as real booleans and "map_provider"; a missing choice keeps its default.
	 * @param string                  $revision The revision of the stored preferences that the form was made from.
	 */
	public function save_preferences_from( array $input, string $revision ): ManagementResult {
		if ( ! $this->allowed() ) {
			return new ManagementResult( ManagementResult::FORBIDDEN );
		}

		$unusable = self::revision_issue( $revision );

		if ( null !== $unusable ) {
			return new ManagementResult( ManagementResult::INVALID, array( $unusable ) );
		}

		$read = LocalPrefs::from_input( $input );

		if ( null === $read['prefs'] ) {
			return new ManagementResult( ManagementResult::INVALID, LocalIssueMessages::preferences( $read['issues'], $input ) );
		}

		$basis = $this->prefs->fresh();

		if ( ! self::readable( $basis['state'] ) ) {
			return new ManagementResult( ManagementResult::BLOCKED );
		}

		if ( ! hash_equals( LocalPrefsStore::revision_of( $basis['raw'] ), $revision ) ) {
			return new ManagementResult( ManagementResult::STALE );
		}

		if ( ! $this->allowed() ) {
			return new ManagementResult( ManagementResult::FORBIDDEN );
		}

		return self::preference_result( $this->prefs->save( $read['prefs'], $basis ) );
	}

	/**
	 * Changes only the choices that are given and keeps every other choice as it is stored at that moment: the stored preferences are read fresh, the given choices are applied to that document
	 * and the result is written by compare-and-swap on the exact bytes that were read. When another writer won in between, the same choices are applied to the new document and written again,
	 * at most PREFERENCE_ATTEMPTS times in all (then STALE), so what the other writer changed in the choices that are not given is kept. Nothing is retried for any other reason: newer or damaged
	 * stored data answers BLOCKED, a choice that cannot be read answers INVALID, and the permission is asked again right before every write.
	 *
	 * @param array<array-key, mixed> $choices The choices to change, as real booleans and "map_provider".
	 */
	public function change_preferences( array $choices ): ManagementResult {
		if ( ! $this->allowed() ) {
			return new ManagementResult( ManagementResult::FORBIDDEN );
		}

		for ( $attempt = 1; $attempt <= self::PREFERENCE_ATTEMPTS; ++$attempt ) {
			$basis = $this->prefs->fresh();

			if ( ! self::readable( $basis['state'] ) || null === $basis['prefs'] ) {
				return new ManagementResult( ManagementResult::BLOCKED );
			}

			// The merged choices are judged and presented as one value: a message is explained against exactly what was parsed.
			$merged = array_replace( $basis['prefs']->choices(), $choices );
			$read   = LocalPrefs::from_input( $merged );

			if ( null === $read['prefs'] ) {
				return new ManagementResult( ManagementResult::INVALID, LocalIssueMessages::preferences( $read['issues'], $merged ) );
			}

			if ( ! $this->allowed() ) {
				return new ManagementResult( ManagementResult::FORBIDDEN );
			}

			$saved = $this->prefs->save( $read['prefs'], $basis );

			if ( LocalPrefsStore::STALE !== $saved ) {
				return self::preference_result( $saved );
			}
		}

		return new ManagementResult( ManagementResult::STALE );
	}

	/**
	 * Saves the preferences of the module (the switch included) as a full replacement that is not based on any screen: the stored preferences are read once, now, and the document of $input
	 * (a missing choice keeps its default) is written over them by compare-and-swap. It is for a trusted caller that has no form to be stale against; a form must use save_preferences_from()
	 * and a caller that changes only some choices must use change_preferences(), because this one replaces every choice that is not given with its default.
	 *
	 * @param array<array-key, mixed> $input The choices as real booleans and "map_provider"; a missing choice keeps its default.
	 */
	public function save_preferences( array $input ): ManagementResult {
		if ( ! $this->allowed() ) {
			return new ManagementResult( ManagementResult::FORBIDDEN );
		}

		$read = LocalPrefs::from_input( $input );

		if ( null === $read['prefs'] ) {
			return new ManagementResult( ManagementResult::INVALID, LocalIssueMessages::preferences( $read['issues'], $input ) );
		}

		$basis = $this->prefs->fresh();

		return self::preference_result( $this->prefs->save( $read['prefs'], $basis ) );
	}

	/**
	 * Makes one change to the list: authorization, a fresh read, the revision check, the change itself, then the compare-and-swap write.
	 *
	 * @param string                                                                           $revision The revision the caller based the change on.
	 * @param callable(LocationBook): array{book: LocationBook|null, id: int, issues: Issue[]} $change   Makes the change; a null book with no issue means the ID was not found.
	 */
	private function change( string $revision, callable $change ): ManagementResult {
		if ( ! $this->allowed() ) {
			return new ManagementResult( ManagementResult::FORBIDDEN );
		}

		$basis = $this->locations->fresh();

		if ( ! in_array( $basis['state'], array( LocationBook::ABSENT, LocationBook::CURRENT ), true ) ) {
			return new ManagementResult( ManagementResult::BLOCKED );
		}

		if ( ! hash_equals( $basis['book']->revision(), $revision ) ) {
			return new ManagementResult( ManagementResult::STALE );
		}

		$made = $change( $basis['book'] );

		if ( null === $made['book'] ) {
			return array() === $made['issues'] ? new ManagementResult( ManagementResult::NOT_FOUND ) : new ManagementResult( ManagementResult::INVALID, $made['issues'] );
		}

		return match ( $this->locations->save( $made['book'], $basis ) ) {
			LocationRepository::SAVED => new ManagementResult( ManagementResult::OK, array(), $made['id'], $made['book']->revision() ),
			LocationRepository::BLOCKED => new ManagementResult( ManagementResult::BLOCKED ),
			LocationRepository::STALE => new ManagementResult( ManagementResult::STALE ),
			default => new ManagementResult( ManagementResult::FAILED ),
		};
	}

	/**
	 * The list with a location added (ID 0) or replaced, or the issues that refused it.
	 *
	 * @param LocationBook            $book  The stored list.
	 * @param int                     $id    The ID to replace, 0 to add.
	 * @param array<array-key, mixed> $input The fields.
	 * @return array{book: LocationBook|null, id: int, issues: Issue[]}
	 */
	private function with_location( LocationBook $book, int $id, array $input ): array {
		if ( $id > 0 && null === $book->get( $id ) ) {
			return array(
				'book'   => null,
				'id'     => 0,
				'issues' => array(),
			);
		}

		$read = Location::from_input( $input );

		if ( null === $read['location'] ) {
			return array(
				'book'   => null,
				'id'     => 0,
				'issues' => LocalIssueMessages::location( $read['issues'], $input ),
			);
		}

		$issues = $this->wordpress_issues( $read['location'] );

		if ( array() !== $issues ) {
			return array(
				'book'   => null,
				'id'     => 0,
				'issues' => $issues,
			);
		}

		return $id > 0 ? $book->replace( $id, $read['location'] ) : $book->add( $read['location'] );
	}

	/**
	 * What WordPress knows that the domain cannot: the logo is an acceptable image and the page is an existing post of a public type.
	 *
	 * @param Location $location A location that Location::from_input() accepted.
	 * @return Issue[]
	 */
	private function wordpress_issues( Location $location ): array {
		$issues = array();

		if ( $location->logo_id > 0 && ! $this->is_usable_logo( $location->logo_id ) ) {
			$issues[] = new Issue( 'logo_id', 'unknown_media', __( 'No image with this ID is in the Media Library, or it is not one the logo policy accepts (JPEG, PNG, WebP or GIF, at least 112 pixels each way).', 'magnero-seo' ) );
		}

		if ( $location->page_id > 0 ) {
			$type    = get_post_type( $location->page_id );
			$status  = function_exists( 'get_post_status' ) ? get_post_status( $location->page_id ) : 'publish';
			$allowed = ! function_exists( 'current_user_can' ) || current_user_can( 'read_post', $location->page_id );

			if ( false === $type || ! is_post_type_viewable( $type ) || false === $status || in_array( $status, array( 'trash', 'auto-draft' ), true ) || ! $allowed ) {
				$issues[] = new Issue( 'page_id', 'unknown_page', __( 'No public page or post has this ID.', 'magnero-seo' ) );
			}
		}

		return $issues;
	}

	/**
	 * Whether an attachment can be the logo: an image of the Media Library and, with a catalog, one the logo policy accepts.
	 *
	 * @param int $id The attachment ID.
	 */
	private function is_usable_logo( int $id ): bool {
		if ( ! wp_attachment_is_image( $id ) ) {
			return false;
		}

		if ( null === $this->images ) {
			return true;
		}

		try {
			return null !== SiteLogo::choose( $this->images, $id )['logo'];
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * One fresh read of the stored preferences, as the document, its state and its revision (made from the bytes of that same read).
	 *
	 * @return array{state: string, revision: string, preferences: LocalPrefs|null}
	 */
	private function read_preferences(): array {
		$basis    = $this->prefs->fresh();
		$readable = self::readable( $basis['state'] );

		return array(
			'state'       => $basis['state'],
			'revision'    => $readable ? LocalPrefsStore::revision_of( $basis['raw'] ) : '',
			'preferences' => $readable ? $basis['prefs'] : null,
		);
	}

	/**
	 * Whether a stored value of this state can be read and replaced: nothing stored yet, or a current document.
	 *
	 * @param string $state One of LocalPrefs::ABSENT, CURRENT, NEWER, INVALID.
	 */
	private static function readable( string $state ): bool {
		return in_array( $state, array( LocalPrefs::ABSENT, LocalPrefs::CURRENT ), true );
	}

	/**
	 * The issue of a revision of the preferences that cannot be a basis at all: none given, or not the form this plugin makes (64 lower case hexadecimal digits). Whether it is the stored one is
	 * decided against the stored bytes.
	 *
	 * @param string $revision The revision the caller gave.
	 */
	private static function revision_issue( string $revision ): ?Issue {
		if ( '' === $revision ) {
			return new Issue( 'revision', 'missing', __( 'The form carries no version of the stored preferences it was made from, so nothing was saved.', 'magnero-seo' ) );
		}

		return preg_match( '/\A[0-9a-f]{64}\z/', $revision ) === 1 ? null : new Issue( 'revision', 'malformed', __( 'The version of the stored preferences that the form carries is not one this plugin makes, so nothing was saved.', 'magnero-seo' ) );
	}

	/**
	 * The answer for what the store said about a write of the preferences.
	 *
	 * @param string $saved One of the codes of LocalPrefsStore.
	 */
	private static function preference_result( string $saved ): ManagementResult {
		return match ( $saved ) {
			LocalPrefsStore::SAVED => new ManagementResult( ManagementResult::OK ),
			LocalPrefsStore::BLOCKED => new ManagementResult( ManagementResult::BLOCKED ),
			LocalPrefsStore::STALE => new ManagementResult( ManagementResult::STALE ),
			default => new ManagementResult( ManagementResult::FAILED ),
		};
	}

	/**
	 * Whether the caller is authorized now. The closure is asked every time (a permission can be taken away between two calls, which is why a write asks again right before it), so the answer is not a constant.
	 *
	 * @phpstan-impure
	 */
	private function allowed(): bool {
		try {
			return true === ( $this->authorize )();
		} catch ( Throwable ) {
			return false;
		}
	}
}
