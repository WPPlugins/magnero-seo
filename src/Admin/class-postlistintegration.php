<?php
/**
 * The SEO columns, the row action and the native bulk action of the WordPress post lists.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use MagneroSEO\Domain\Portability\Capacity;
use MagneroSEO\Domain\Portability\Code;
use MagneroSEO\Domain\Portability\Operation;
use MagneroSEO\Infrastructure\Lazy;
use MagneroSEO\Infrastructure\WordPress\Analysis\PanelKit;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use MagneroSEO\Infrastructure\WordPress\Portability\Services;
use Throwable;
use WP_Post;
use WP_Query;
use WP_Screen;

/**
 * Adds to the post list of a supported post type (the screen "edit.php" of that type) three read-only columns with the real stored values of the SEO document (the SEO title, the meta
 * description, the robots switches), a row action and a native bulk action that both open the bulk editor of the Data screen for exactly the posts that were picked. It edits nothing itself and
 * has no write path of its own: a person who wants to change a value is taken to the bulk editor, whose form posts to the one preview of the portability family (the same journal, the same
 * digest and revision confirmation, the same rollback, the same check of the stored value that the person saw), and every write there asks the right of the person on that very post again.
 *
 * What it keeps. It is not hooked at all on a multisite network, for a post type that the object support does not list, for a person who may not run a bulk edit, or when the facade cannot be
 * built (nothing is shown instead of a guess). The facade is built only when the list screen of a supported post type is opened. The values come from ONE bounded call per hundred posts
 * of the page (Services::bulk_selection(), a read), never from a loop of reads; a post that the person may not edit is not a row of that call, so its columns are empty and it gets no row
 * action, and a post whose stored document cannot be read safely says so and gets no row action either. The IDs of the bulk action are taken from the request that core already checked with
 * its nonce, are made whole numbers without repeats, and at most Capacity::BULK_PAGE_MAX of them are taken (a bigger selection is refused with a notice, never cut silently); the link they
 * make is a plain GET of a screen that only reads, and the facade asks the right on every ID again there. No value of the SEO document is ever put into a link.
 *
 * Who gets the row action and the bulk action: a person who holds the own right to edit the posts of the supported type of the list (its own capability, which a custom post type names for itself;
 * the facade has said the person may run a bulk edit at all). An administrator is linked to the bulk editor of the Tools & data screen; any other person to the hidden editor of the post list
 * (PostListEditor), which has no other door into that screen and no whole-list view.
 */
final class PostListIntegration {

	/**
	 * The name of the native bulk action.
	 */
	public const BULK_ACTION = 'magneroseo_edit_seo';

	/**
	 * The query argument of the notice that a selection was too big, and its only value.
	 */
	private const NOTICE_ARG = 'magneroseo_seo_selection';

	/**
	 * The ids of the three columns.
	 */
	private const COLUMN_TITLE       = 'magneroseo_seo_title';
	private const COLUMN_DESCRIPTION = 'magneroseo_seo_description';
	private const COLUMN_ROBOTS      = 'magneroseo_seo_robots';

	/**
	 * The rows of the page, by post ID: a row of the facade for a post the person may edit, nothing for any other.
	 *
	 * @var array<int, array{id: int, title: string, state: string, blocked: string, doc: array<string, string|bool>}>
	 */
	private array $rows = array();

	/**
	 * The IDs that were asked of the facade already, so that none is asked twice.
	 *
	 * @var array<int, true>
	 */
	private array $asked = array();

	/**
	 * Creates the integration.
	 *
	 * @param ObjectSupport $support   The supported post types.
	 * @param Lazy          $services  The handle of the portability facade (built when the list of a supported type is opened).
	 * @param bool          $supported Whether this site may use the portability family (false on a multisite network).
	 *
	 * @phpstan-param Lazy<Services> $services
	 */
	public function __construct(
		private readonly ObjectSupport $support,
		private readonly Lazy $services,
		private readonly bool $supported,
	) {
	}

	/**
	 * Hooks the one action that decides, on the post list screen, whether anything else is hooked.
	 */
	public function register(): void {
		if ( ! $this->supported ) {
			return;
		}

		add_action( 'load-edit.php', array( $this, 'on_list' ) );
	}

	/**
	 * The list screen is being loaded: hooks the columns, the row action and the bulk action of its post type, when the type is supported and the person may run a bulk edit.
	 */
	public function on_list(): void {
		$screen = get_current_screen();

		if ( ! $screen instanceof WP_Screen || '' === $screen->post_type || ! $this->support->supports_post_type( $screen->post_type ) ) {
			return;
		}

		$facade = $this->facade();

		if ( null === $facade || ! $facade->can( Operation::KIND_BULK, get_current_user_id() ) ) {
			return;
		}

		$type = $screen->post_type;

		add_filter( 'manage_' . $type . '_posts_columns', array( $this, 'columns' ) );
		add_action( 'manage_' . $type . '_posts_custom_column', array( $this, 'column' ), 10, 2 );

		// The row action and the bulk action are offered to a person who holds the own right to edit the posts of this type (the capability of the type itself, which a custom post type names for
		// itself): an administrator is taken to the bulk editor of the Tools & data screen, anybody else to the hidden SEO editor of the post list (PostListEditor), which opens for exactly the picked
		// posts and asks the right on each of them. A link to a screen that the person cannot open is never offered.
		if ( ! PostListEditor::holds_type_right( $this->support, $type, get_current_user_id() ) ) {
			return;
		}

		add_filter( 'post_row_actions', array( $this, 'row_actions' ), 10, 2 );
		add_filter( 'page_row_actions', array( $this, 'row_actions' ), 10, 2 );
		add_filter( 'bulk_actions-edit-' . $type, array( $this, 'bulk_actions' ) );
		add_filter( 'handle_bulk_actions-edit-' . $type, array( $this, 'handle_bulk' ), 10, 3 );
		add_action( 'admin_notices', array( $this, 'print_notice' ) );
	}

	/**
	 * Adds the three columns after the title.
	 *
	 * @param mixed $columns The columns of the list.
	 * @return mixed
	 */
	public function columns( mixed $columns ): mixed {
		if ( ! is_array( $columns ) ) {
			return $columns;
		}

		$new = array(
			self::COLUMN_TITLE       => __( 'SEO title', 'magnero-seo' ),
			self::COLUMN_DESCRIPTION => __( 'Meta description', 'magnero-seo' ),
			self::COLUMN_ROBOTS      => __( 'Robots', 'magnero-seo' ),
		);
		$out = array();
		$put = false;

		foreach ( $columns as $key => $label ) {
			$out[ $key ] = $label;

			if ( 'title' === $key ) {
				$out = array_merge( $out, $new );
				$put = true;
			}
		}

		return $put ? $out : array_merge( $out, $new );
	}

	/**
	 * Prints the value of one of the columns for one post: the stored value, as plain escaped text. Nothing is printed for a post the person may not edit.
	 *
	 * @param mixed $column  The column.
	 * @param mixed $post_id The post ID.
	 */
	public function column( mixed $column, mixed $post_id ): void {
		if ( ! is_string( $column ) || ! in_array( $column, array( self::COLUMN_TITLE, self::COLUMN_DESCRIPTION, self::COLUMN_ROBOTS ), true ) || ! is_int( $post_id ) ) {
			return;
		}

		$row = $this->row( $post_id );

		if ( null === $row ) {
			echo '<span aria-hidden="true">&mdash;</span>';

			return;
		}

		if ( '' !== $row['blocked'] ) {
			echo esc_html( Code::message( $row['blocked'] ) );

			return;
		}

		if ( self::COLUMN_ROBOTS === $column ) {
			$flags = array();

			if ( true === ( $row['doc']['noindex'] ?? null ) ) {
				$flags[] = 'noindex';
			}

			if ( true === ( $row['doc']['nofollow'] ?? null ) ) {
				$flags[] = 'nofollow';
			}

			echo array() === $flags ? '<span aria-hidden="true">&mdash;</span>' : esc_html( implode( ', ', $flags ) );

			return;
		}

		$value = $row['doc'][ self::COLUMN_TITLE === $column ? 'title' : 'description' ] ?? '';

		if ( ! is_string( $value ) || '' === $value ) {
			echo '<span aria-hidden="true">&mdash;</span>';

			return;
		}

		echo esc_html( wp_html_excerpt( $value, 160, '…' ) );
	}

	/**
	 * Adds the row action "Edit SEO fields" to a post that is a row of the facade (the person may edit it and its stored document can be read).
	 *
	 * @param mixed $actions The row actions.
	 * @param mixed $post    The post.
	 * @return mixed
	 */
	public function row_actions( mixed $actions, mixed $post ): mixed {
		if ( ! is_array( $actions ) || ! $post instanceof WP_Post ) {
			return $actions;
		}

		$row = $this->row( $post->ID );

		if ( null === $row || '' !== $row['blocked'] ) {
			return $actions;
		}

		$actions['magneroseo_seo'] = '<a href="' . esc_url( self::url( $post->post_type, array( $post->ID ) ) ) . '">' . esc_html__( 'Edit SEO fields', 'magnero-seo' ) . '</a>';

		return $actions;
	}

	/**
	 * Adds the native bulk action.
	 *
	 * @param mixed $actions The bulk actions.
	 * @return mixed
	 */
	public function bulk_actions( mixed $actions ): mixed {
		if ( ! is_array( $actions ) ) {
			return $actions;
		}

		$actions[ self::BULK_ACTION ] = __( 'Edit SEO fields', 'magnero-seo' );

		return $actions;
	}

	/**
	 * The native bulk action was chosen: core has checked its nonce and the right to edit posts; the picked IDs become a link to the bulk editor, which only reads (the person may edit the rows
	 * it shows, and every ID is asked again there). Nothing is written here. Any other action is left to core and to the others that hook this filter.
	 *
	 * @param mixed $redirect The address core redirects to.
	 * @param mixed $action   The chosen action.
	 * @param mixed $post_ids The picked post IDs.
	 * @return mixed
	 */
	public function handle_bulk( mixed $redirect, mixed $action, mixed $post_ids ): mixed {
		if ( self::BULK_ACTION !== $action || ! is_string( $redirect ) ) {
			return $redirect;
		}

		$screen = get_current_screen();
		$facade = $this->facade();
		$type   = $screen instanceof WP_Screen ? $screen->post_type : '';

		if ( null === $facade || '' === $type || ! PostListEditor::holds_type_right( $this->support, $type, get_current_user_id() ) || ! $facade->can( Operation::KIND_BULK, get_current_user_id() ) ) {
			return $redirect;
		}

		// Every picked ID must be a positive whole number (an int, or the digits of one) and none may repeat: a selection with anything else in it is refused whole, never cleaned into a smaller one.
		$ids = array();

		foreach ( is_array( $post_ids ) ? $post_ids : array() as $post_id ) {
			// A digit string must survive the cast unchanged (a number beyond the integer range does not: it would be clamped to another ID, so it is refused).
			$id = is_int( $post_id ) ? $post_id : ( is_string( $post_id ) && 1 === preg_match( '/^[1-9][0-9]{0,18}$/D', $post_id ) && (string) (int) $post_id === $post_id ? (int) $post_id : 0 );

			if ( $id < 1 || in_array( $id, $ids, true ) ) {
				return add_query_arg( self::NOTICE_ARG, 'invalid', $redirect );
			}

			$ids[] = $id;
		}

		if ( array() === $ids ) {
			return add_query_arg( self::NOTICE_ARG, 'none', $redirect );
		}

		if ( count( $ids ) > Capacity::BULK_PAGE_MAX ) {
			return add_query_arg( self::NOTICE_ARG, 'too_many', $redirect );
		}

		return self::url( $type, $ids );
	}

	/**
	 * Tells why a selection was refused (the only notice of this class: it carries no value of a post).
	 */
	public function print_notice(): void {
		$why = PanelKit::query( self::NOTICE_ARG );

		if ( null === $why || ! in_array( $why, array( 'too_many', 'invalid', 'none' ), true ) ) {
			return;
		}

		$message = match ( $why ) {
			'too_many' => sprintf(
				/* translators: %d: the most posts that one selection may hold */
				__( 'Pick at most %d posts to edit their SEO fields at once. Nothing was changed.', 'magnero-seo' ),
				Capacity::BULK_PAGE_MAX
			),
			'invalid'  => __( 'The posts you picked could not be read as a valid selection (a post ID was invalid or repeated). Nothing was changed.', 'magnero-seo' ),
			default    => __( 'Pick at least one post to edit its SEO fields. Nothing was changed.', 'magnero-seo' ),
		};

		echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html( $message ) . '</p></div>';
	}

	/**
	 * The link to the editor of the picked posts of one type (a GET of a screen that only reads): the bulk editor of the Data screen for an administrator (who may open it), the hidden SEO editor
	 * of the post list for everybody else.
	 *
	 * @param string          $type The post type.
	 * @param array<int, int> $ids  The post IDs.
	 *
	 * @phpstan-param list<int> $ids
	 */
	private static function url( string $type, array $ids ): string {
		if ( ! current_user_can( 'manage_options' ) ) {
			return PostListEditor::url( $type, $ids );
		}

		return PanelKit::url(
			AdminNavigation::SLUG_PREFIX . AdminNavigation::TOOLS,
			array(
				'view'                          => 'bulk',
				'kind'                          => 'post:' . $type,
				PortabilityPanel::SELECTION_ARG => implode( ',', $ids ),
			)
		);
	}

	/**
	 * The row of one post, or null when the person may not edit it (or it is not on this list). The posts of the page of the list are read in chunks of Capacity::READ_PAGE on the first
	 * call; a post that is not of that page is asked on its own, once.
	 *
	 * @param int $id The post ID.
	 * @return array{id: int, title: string, state: string, blocked: string, doc: array<string, string|bool>}|null
	 */
	private function row( int $id ): ?array {
		if ( array() === $this->asked ) {
			$this->load( $this->page_ids() );
		}

		if ( ! isset( $this->asked[ $id ] ) ) {
			$this->load( array( $id ) );
		}

		return $this->rows[ $id ] ?? null;
	}

	/**
	 * The IDs of the posts of the page that the list shows (the main query of the screen).
	 *
	 * @return list<int>
	 */
	private function page_ids(): array {
		global $wp_query;

		$ids = array();

		foreach ( $wp_query instanceof WP_Query && is_array( $wp_query->posts ) ? $wp_query->posts : array() as $post ) {
			if ( $post instanceof WP_Post ) {
				$ids[] = $post->ID;
			} elseif ( is_int( $post ) ) {
				$ids[] = $post;
			}
		}

		return $ids;
	}

	/**
	 * Asks the facade for the rows of some posts, one chunk of Capacity::READ_PAGE at a time, and remembers that they were asked.
	 *
	 * @param array<int, int> $ids The post IDs.
	 *
	 * @phpstan-param list<int> $ids
	 */
	private function load( array $ids ): void {
		$facade = $this->facade();
		$screen = get_current_screen();
		$type   = $screen instanceof WP_Screen ? $screen->post_type : '';
		$user   = get_current_user_id();

		foreach ( $ids as $id ) {
			$this->asked[ $id ] = true;
		}

		if ( null === $facade || '' === $type ) {
			return;
		}

		foreach ( array_chunk( $ids, Capacity::READ_PAGE ) as $chunk ) {
			$answer = $facade->bulk_selection( $user, $type, $chunk );

			if ( 'ok' !== ( $answer['status'] ?? '' ) || ! is_array( $answer['rows'] ?? null ) ) {
				continue;
			}

			foreach ( $answer['rows'] as $row ) {
				$this->rows[ $row['id'] ] = $row;
			}
		}
	}

	/**
	 * The facade, or null when it cannot be built (nothing is shown then).
	 */
	private function facade(): ?Services {
		try {
			$services = $this->services->get();
		} catch ( Throwable ) {
			return null;
		}

		return $services instanceof Services ? $services : null;
	}
}
