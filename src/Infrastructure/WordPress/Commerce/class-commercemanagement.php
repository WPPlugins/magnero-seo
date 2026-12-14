<?php
/**
 * The one place that reads the commerce state and changes the commerce preferences.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Commerce;

use Closure;
use MagneroSEO\Domain\Commerce\CommercePrefs;
use MagneroSEO\Domain\Commerce\InventoryRow;
use MagneroSEO\Domain\Commerce\ProductSchema;
use MagneroSEO\Domain\Commerce\ProductSource;
use MagneroSEO\Domain\Commerce\Variant;
use MagneroSEO\Domain\Commerce\VariantAxis;
use MagneroSEO\Domain\Issue;
use MagneroSEO\Infrastructure\WordPress\Local\ManagementResult;
use MagneroSEO\Infrastructure\WordPress\Localization\CommerceIssueMessages;
use Throwable;

/**
 * Read the shop plugins' state, the shop's special pages, the bounded inventory and ONE product's facts, and save the commerce preferences, with no
 * transport: the admin screen, a REST route or an MCP tool use the same methods and rules. The caller is authorized by a closure; each
 * call asks it first (null for a read, FORBIDDEN for a write). Preferences are strict and written by compare-and-swap from a fresh
 * read (STALE for a concurrent writer; BLOCKED for newer or damaged data). No order or customer is read.
 *
 * The preferences have a revision (CommercePrefsStore::revision_of(): a hash of the exact stored bytes), given only together with the document it was made from, by ONE fresh read (preferences_view(),
 * status()). A screen that shows the whole preferences form carries it and saves with save_preferences_from() (STALE when the stored preferences are no longer the ones it showed, so an old form
 * never writes its old values over a newer change); a caller that changes only some choices uses change_preferences(), which applies just those choices to the document it reads at that moment.
 * save_preferences() is the unversioned full replacement for a trusted caller that has no screen to be stale against; no form or tool of this plugin reaches it.
 *
 * The methods product() (one product, read now) and describe() (a line of the inventory that was already read: the product drawers of a page of the inventory) are the commerce half of the product
 * drawer: both need the module permission AND the right to edit that very post (the same pair the editor route's own permission checks for the SEO fields), and both only read. Changing the
 * SEO fields of the product is NOT done here: the drawer writes them through the one authorized object route ("editor/{id}", staged POST, with the token it read) like every other editor
 * surface, so there is no second write path for the same fields.
 */
final class CommerceManagement {

	/**
	 * How many times a partial change of the preferences reads the stored preferences and tries to write them, in all, when another writer wins the compare-and-swap each time.
	 */
	public const PREFERENCE_ATTEMPTS = 3;

	/**
	 * Creates the service.
	 *
	 * @param CommercePrefsStore $prefs        The stored preferences.
	 * @param Dependencies       $dependencies The detector of the shop plugins.
	 * @param PageIds            $pages        The reader of the shop plugins' special pages.
	 * @param InventoryReader    $inventory    The reader of the product inventory.
	 * @param ProductSource[]    $sources      The shop plugin adapters.
	 * @param Closure            $authorize    Returns whether the caller may manage the commerce data.
	 * @param Closure|null       $edit_post    Returns whether the caller may edit one post, with its ID; without one the right to edit the post is asked of WordPress (current_user_can( 'edit_post' )).
	 *
	 * @phpstan-param (Closure(int): bool)|null $edit_post
	 */
	public function __construct(
		private readonly CommercePrefsStore $prefs,
		private readonly Dependencies $dependencies,
		private readonly PageIds $pages,
		private readonly InventoryReader $inventory,
		private readonly array $sources,
		private readonly Closure $authorize,
		private readonly ?Closure $edit_post = null,
	) {
	}

	/**
	 * The state of the shop plugins, the special pages and the preferences for an authorized caller, or null. "state", "preferences" and "preferences_revision" (an empty text while the preferences
	 * cannot be read) all come from ONE fresh read of the stored preferences.
	 *
	 * @return array{state: string, preferences: array<string, mixed>|null, preferences_revision: string, dependencies: array<string, array{state: string, version: string}>, pages: array<string, int[]>}|null
	 */
	public function status(): ?array {
		if ( ! $this->allowed() ) {
			return null;
		}

		$dependencies = array();

		foreach ( $this->dependencies->all() as $id => $dependency ) {
			$dependencies[ $id ] = array(
				'state'   => $dependency->state,
				'version' => $dependency->version,
			);
		}

		$prefs = $this->read_preferences();

		return array(
			'state'                => $prefs['state'],
			'preferences'          => null === $prefs['preferences'] ? null : $prefs['preferences']->to_array(),
			'preferences_revision' => $prefs['revision'],
			'dependencies'         => $dependencies,
			'pages'                => $this->pages->ids(),
		);
	}

	/**
	 * The stored preferences for a caller who is allowed to see them, or null: the document, what it is and its revision, all from ONE fresh read of the stored row (never from the options cache,
	 * which another request may have outdated). The preferences are null and the revision is an empty text while the stored value is newer or damaged; nothing can be saved over it.
	 *
	 * @return array{state: string, revision: string, preferences: CommercePrefs|null}|null
	 */
	public function preferences_view(): ?array {
		return $this->allowed() ? $this->read_preferences() : null;
	}

	/**
	 * One page of the product inventory of an active shop plugin for an authorized caller, or null (not allowed, unknown or inactive plugin).
	 *
	 * @param string $provider The shop plugin id: woocommerce or edd.
	 * @param int    $page     The page, from 1.
	 * @return array{rows: array<int, array<string, mixed>>, total: int, pages: int, page: int, capped: bool}|null
	 */
	public function inventory( string $provider, int $page ): ?array {
		if ( ! $this->allowed() ) {
			return null;
		}

		foreach ( $this->sources as $source ) {
			if ( $source->provider() === $provider && $source->is_available() ) {
				$list = $this->inventory->page( $source, $page );

				return array(
					'rows'   => array_map( static fn ( $row ): array => $row->to_array(), $list['rows'] ),
					'total'  => $list['total'],
					'pages'  => $list['pages'],
					'page'   => $list['page'],
					'capped' => $list['capped'],
				);
			}
		}

		return null;
	}

	/**
	 * The facts of ONE product for the product drawer, for a caller that may manage the commerce data and may edit that product, or null (not allowed, unknown or inactive plugin, a post that
	 * is no product of that plugin). It is the line of the inventory (the very same keys: the price, the identifiers, the SEO fields the editor set, the issues), the variants of the
	 * product as the structured data would state them (at most the bound; "capped" says when the shop has more, in which case no ProductGroup is written and the shop plugin's own output
	 * stays), the notes of what the facts dropped, and whether a Product node would be made from them and, if not, why (what the structured data WOULD say now, from the price and the
	 * variants, without the reviews, which the drawer does not read: it says nothing about what a page printed). No order, customer or download file is read, and nothing is written.
	 *
	 * @param string $provider The shop plugin id: woocommerce or edd.
	 * @param int    $post_id  The product post ID.
	 * @return array{product: array<string, mixed>, variants: array<int, array<string, mixed>>, axes: array<int, array{key: string, label: string, property: string}>, capped: bool, notes: string[], schema: array{node: bool, reasons: string[]}}|null
	 */
	public function product( string $provider, int $post_id ): ?array {
		if ( ! $this->allowed() || ! $this->may_edit( $post_id ) ) {
			return null;
		}

		foreach ( $this->sources as $source ) {
			if ( $source->provider() !== $provider || ! $source->is_available() ) {
				continue;
			}

			$row = $this->inventory->row( $source, $post_id );

			return null === $row ? null : $this->view_of( $row );
		}

		return null;
	}

	/**
	 * The same answer as product() for a line of the inventory that the caller has ALREADY read (a page of the inventory prints one drawer for each of its lines: reading every product a
	 * second time would double the bounded reads of the page). The same two rights are asked first (the module's and the right to edit that very post), the provider must be an active one,
	 * and the line must be the one of a product of that provider's post type; nothing is read again and nothing is written.
	 *
	 * @param string       $provider The shop plugin id of the inventory the line is from: woocommerce or edd.
	 * @param InventoryRow $row      A line of that inventory.
	 * @return array{product: array<string, mixed>, variants: array<int, array<string, mixed>>, axes: array<int, array{key: string, label: string, property: string}>, capped: bool, notes: string[], schema: array{node: bool, reasons: string[]}}|null
	 */
	public function describe( string $provider, InventoryRow $row ): ?array {
		if ( ! $this->allowed() || ! $this->may_edit( $row->id ) ) {
			return null;
		}

		foreach ( $this->sources as $source ) {
			if ( $source->provider() === $provider && $source->is_available() && get_post_type( $row->id ) === $source->post_type() ) {
				return $this->view_of( $row );
			}
		}

		return null;
	}

	/**
	 * The drawer's view of a line of the inventory (see product()).
	 *
	 * @param InventoryRow $row The line.
	 * @return array{product: array<string, mixed>, variants: array<int, array<string, mixed>>, axes: array<int, array{key: string, label: string, property: string}>, capped: bool, notes: string[], schema: array{node: bool, reasons: string[]}}
	 */
	private function view_of( InventoryRow $row ): array {
		$set     = $row->facts?->variants;
		$url     = get_permalink( $row->id );
		$reasons = null === $row->facts || ! is_string( $url ) ? array() : ProductSchema::node( $row->facts, $url, false )['diagnostics'];

		return array(
			'product'  => $row->to_array(),
			'variants' => null === $set ? array() : array_map( array( self::class, 'variant_view' ), $set->variants ),
			'axes'     => null === $set ? array() : array_map( array( self::class, 'axis_view' ), $set->axes ),
			'capped'   => $set->capped ?? false,
			'notes'    => $row->facts->notes ?? array(),
			'schema'   => array(
				'node'    => null !== $row->facts && is_string( $url ) && array() === $reasons,
				'reasons' => $reasons,
			),
		);
	}

	/**
	 * One axis of the variants as plain data.
	 *
	 * @param VariantAxis $axis The axis.
	 * @return array{key: string, label: string, property: string}
	 */
	private static function axis_view( VariantAxis $axis ): array {
		return array(
			'key'      => $axis->key,
			'label'    => $axis->label,
			'property' => $axis->property,
		);
	}

	/**
	 * One variant as plain data: the public facts of it and nothing else.
	 *
	 * @param Variant $variant The variant.
	 * @return array{id: int, name: string, sku: string, gtin: string, url: string, image: string, price: string, currency: string, availability: string, values: array<string, string>}
	 */
	private static function variant_view( Variant $variant ): array {
		return array(
			'id'           => $variant->id,
			'name'         => $variant->name,
			'sku'          => $variant->sku,
			'gtin'         => $variant->gtin,
			'url'          => $variant->url,
			'image'        => $variant->image,
			'price'        => $variant->offer->price,
			'currency'     => $variant->offer->currency,
			'availability' => $variant->offer->availability,
			'values'       => $variant->values,
		);
	}

	/**
	 * Saves the whole preferences from the form that showed them: the form's revision (the one preferences_view() gave when it was printed) must be the revision of the stored preferences now, so a
	 * form that was opened before another change was saved is refused (STALE) and writes nothing, however many of its values would have been the same. A form with no revision, or one that is no
	 * revision this plugin makes, is refused (INVALID, path "revision"). Newer or damaged stored data answers BLOCKED. The permission is asked again right before the write.
	 *
	 * @param array<array-key, mixed> $input    The choices as real booleans; a missing choice keeps its default.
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

		$read = CommercePrefs::from_input( $input );

		if ( null === $read['prefs'] ) {
			return new ManagementResult( ManagementResult::INVALID, CommerceIssueMessages::preferences( $read['issues'], $input ) );
		}

		$basis = $this->prefs->fresh();

		if ( ! self::readable( $basis['state'] ) ) {
			return new ManagementResult( ManagementResult::BLOCKED );
		}

		if ( ! hash_equals( CommercePrefsStore::revision_of( $basis['raw'] ), $revision ) ) {
			return new ManagementResult( ManagementResult::STALE );
		}

		if ( ! $this->allowed() ) {
			return new ManagementResult( ManagementResult::FORBIDDEN );
		}

		return self::preference_result( $this->prefs->save( $read['prefs'], $basis ) );
	}

	/**
	 * Changes only the choices that are given and keeps every other choice as it is stored at that moment: the stored preferences are read fresh, the given choices are applied to that document and the
	 * result is written by compare-and-swap on the exact bytes that were read. When another writer won in between, the same choices are applied to the new document and written again, at most
	 * PREFERENCE_ATTEMPTS times in all (then STALE), so what the other writer changed in the choices that are not given is kept. Nothing is retried for any other reason: newer or damaged stored
	 * data answers BLOCKED, a choice that cannot be read answers INVALID, and the permission is asked again right before every write.
	 *
	 * @param array<array-key, mixed> $choices The choices to change, as real booleans.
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
			$read   = CommercePrefs::from_input( $merged );

			if ( null === $read['prefs'] ) {
				return new ManagementResult( ManagementResult::INVALID, CommerceIssueMessages::preferences( $read['issues'], $merged ) );
			}

			if ( ! $this->allowed() ) {
				return new ManagementResult( ManagementResult::FORBIDDEN );
			}

			$saved = $this->prefs->save( $read['prefs'], $basis );

			if ( CommercePrefsStore::STALE !== $saved ) {
				return self::preference_result( $saved );
			}
		}

		return new ManagementResult( ManagementResult::STALE );
	}

	/**
	 * Saves the preferences as a full replacement that is not based on any screen: the stored preferences are read once, now, and the document of $input (a missing choice keeps its default) is
	 * written over them by compare-and-swap. It is for a trusted caller that has no form to be stale against; a form must use save_preferences_from() and a caller that changes only some choices
	 * must use change_preferences(), because this one replaces every choice that is not given with its default.
	 *
	 * @param array<array-key, mixed> $input The choices as real booleans; a missing choice keeps its default.
	 */
	public function save_preferences( array $input ): ManagementResult {
		if ( ! $this->allowed() ) {
			return new ManagementResult( ManagementResult::FORBIDDEN );
		}

		$read = CommercePrefs::from_input( $input );

		if ( null === $read['prefs'] ) {
			return new ManagementResult( ManagementResult::INVALID, CommerceIssueMessages::preferences( $read['issues'], $input ) );
		}

		return self::preference_result( $this->prefs->save( $read['prefs'], $this->prefs->fresh() ) );
	}

	/**
	 * One fresh read of the stored preferences, as the document, its state and its revision (made from the bytes of that same read).
	 *
	 * @return array{state: string, revision: string, preferences: CommercePrefs|null}
	 */
	private function read_preferences(): array {
		$basis    = $this->prefs->fresh();
		$readable = self::readable( $basis['state'] );

		return array(
			'state'       => $basis['state'],
			'revision'    => $readable ? CommercePrefsStore::revision_of( $basis['raw'] ) : '',
			'preferences' => $readable ? $basis['prefs'] : null,
		);
	}

	/**
	 * Whether a stored value of this state can be read and replaced: nothing stored yet, or a current document.
	 *
	 * @param string $state One of CommercePrefs::ABSENT, CURRENT, NEWER, INVALID.
	 */
	private static function readable( string $state ): bool {
		return in_array( $state, array( CommercePrefs::ABSENT, CommercePrefs::CURRENT ), true );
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
	 * @param string $saved One of the codes of CommercePrefsStore.
	 */
	private static function preference_result( string $saved ): ManagementResult {
		return match ( $saved ) {
			CommercePrefsStore::SAVED => new ManagementResult( ManagementResult::OK ),
			CommercePrefsStore::BLOCKED => new ManagementResult( ManagementResult::BLOCKED ),
			CommercePrefsStore::STALE => new ManagementResult( ManagementResult::STALE ),
			default => new ManagementResult( ManagementResult::FAILED ),
		};
	}

	/**
	 * Whether the caller may edit one post now: the closure that was handed in, else WordPress's own right to edit the post.
	 *
	 * @param int $post_id The post ID.
	 */
	private function may_edit( int $post_id ): bool {
		if ( $post_id < 1 ) {
			return false;
		}

		try {
			return true === ( null === $this->edit_post ? current_user_can( 'edit_post', $post_id ) : ( $this->edit_post )( $post_id ) );
		} catch ( Throwable ) {
			return false;
		}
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
