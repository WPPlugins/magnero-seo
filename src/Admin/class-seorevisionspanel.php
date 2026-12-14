<?php
/**
 * The revisions of one post or term: what its last edits changed (SEO fields, focus keyphrases, structured data entries), and the restore of one of them.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use Closure;
use MagneroSEO\Domain\MetaSchema;
use MagneroSEO\Domain\Portability\Canon;
use MagneroSEO\Domain\Portability\Code;
use MagneroSEO\Domain\Portability\FieldValues;
use MagneroSEO\Domain\Portability\Item;
use MagneroSEO\Domain\Portability\Operation;
use MagneroSEO\Domain\Portability\TypedRevisionLog;
use MagneroSEO\Infrastructure\WordPress\Analysis\PanelKit;
use MagneroSEO\Infrastructure\WordPress\Portability\Services;

/**
 * MIG11 on the Data screen. It asks for ONE object (a post or a term, by its ID), and shows the entries of its revisions, newest first, each with the fields it
 * changed and the value before and after. A person who may not edit that object is refused and sees nothing of it; there is no list across objects.
 *
 * Three documents have a history, and each entry says which one it is about (the SEO history and the typed history of the focus and the structured data number their entries independently of each other): the SEO fields of a post or a term, the
 * focus keyphrases and the cornerstone mark of a post, and the structured data entries of a post together with the choice of THAT post about the templates (never
 * the template library of the site). The last two need the content permission of the role policy besides the right to edit the post: a person who does not hold
 * it sees a plain "not shown" for them, no entry, no count and no value, and still sees the SEO history. A history that cannot be read says why and is never shown
 * as empty. The values of a structured data entry are not printed on this screen (a nested structure of a whole entry): the entry is named by its identifier and its
 * type, and what changed in it is named by the parts that differ; the values themselves are in the typed answer of the facade.
 *
 * Restoring is a preview, like everything else here (a POST that makes an operation of the kind "restore"; the preview names what would be put back, what is not
 * restored and why; nothing is written until that exact preview is confirmed on the operation page, and the restore can itself be taken back). A field is put
 * back to the value it had BEFORE the revision, and only while it still holds the value the revision wrote; a field that was changed since is shown as such, and it
 * is restored only when the person ticks "restore it anyway" for that field, which names the value it holds now (for the SEO fields the value itself, for a focus
 * or a structured data entry the hash of that value as this screen read it; the engine then compares with THAT value at the write, so a change that lands between
 * the preview and the confirmation is a conflict and not an overwrite). A field whose value was too large to keep cannot be restored and says so. A restored
 * structured data entry changes only that entry: the other entries of the post are not read as part of the restore and are kept, and an entry that was removed
 * comes back at the end of the list. A revision of an object that no longer exists is never restored: nothing is recreated.
 *
 * The revisions are recorded for every change that goes through the product (the editor, the REST fields, the tools, an import, a CSV file, a bulk edit, a restore, a
 * rollback), once the boot of the plugin has registered the recorder.
 *
 * Layout (the original design). The page is a card: the question (which object), and a table with one row for each revision (its number, what it is about, when, where it came from, how many fields it
 * changed). The detail of a revision, with the form that previews its restore, is a drawer (Ui::layer_open(): a card on the page without the script, a layer with it) that the row opens. The form
 * is printed whole inside its drawer, outside every other form, with the same names, fields and hidden values it always had ("fields", "anyway", "latest", "latest_hash"): a restore is still preview
 * first, and a field that changed since is restored only when the person ticks "restore it anyway" for it. A refusal of the preview comes back to this page with the name of the drawer ("mpl",
 * "rev", the document and the number, and as the fragment); the drawer prints the notice of that request inside itself, once, and the marker of the script opens it. When that drawer is not on the
 * page, the screen prints the notice above its navigation instead (the closure it is given prints it once).
 */
final class SeoRevisionsPanel {

	/**
	 * The documents a revision can be about.
	 */
	private const DOCUMENTS = array( 'seo', TypedRevisionLog::FOCUS, TypedRevisionLog::SCHEMA );

	/**
	 * The start of the id of the drawer of a revision (the document and the number follow).
	 */
	private const LAYER = 'magneroseo-port-layer-rev-';

	/**
	 * Creates the panel.
	 *
	 * @param Services $services The facade of the portability family.
	 * @param string   $slug     The admin page slug of the Data screen.
	 */
	public function __construct(
		private readonly Services $services,
		private readonly string $slug,
	) {
	}

	/**
	 * Hooks the form target.
	 */
	public function register(): void {
		add_action( 'admin_post_magneroseo_port_restore', array( $this, 'handle_restore' ) );
	}

	/**
	 * Prints the page. A GET: nothing here writes.
	 *
	 * @param int          $user   The user.
	 * @param Closure|null $notice Prints the notice of the request once (the screen's own); given, the drawer that owns the notice calls it inside itself.
	 */
	public function render( int $user, ?Closure $notice = null ): void {
		echo '<p><a href="' . esc_url( PanelKit::url( $this->slug, array() ) ) . '">' . esc_html__( 'Back', 'magnero-seo' ) . '</a></p>';

		if ( ! $this->services->can( Operation::KIND_RESTORE, $user ) ) {
			Ui::state( 'locked', __( 'You are not allowed to use the field revisions', 'magnero-seo' ), Code::message( Code::NOT_PERMITTED ) );

			return;
		}

		echo '<div class="magneroseo-card" id="magneroseo-rev-card"><header><h3>' . esc_html__( 'Revisions', 'magnero-seo' );
		Ui::tip( __( 'What the last edits of one post or term changed: its SEO fields (title, description, canonical address, robots choices, social fields and the schema choices) and, for a post, its focus keyphrases and cornerstone mark and its structured data entries together with the choice of the post about the templates. Only changed values are kept, a limited number of edits for a limited time; a value that is too large is named and not kept.', 'magnero-seo' ), __( 'Revisions', 'magnero-seo' ), 'magneroseo-rev-card-about' );
		echo '</h3></header>';

		$type = 'term' === PanelKit::query( 'rtype' ) ? Item::OBJECT_TERM : Item::OBJECT_POST;
		$id   = PanelKit::query_int( 'rid', 0 );
		$tax  = (string) ( PanelKit::query( 'rtax' ) ?? '' );

		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '"><input type="hidden" name="page" value="' . esc_attr( $this->slug ) . '" /><input type="hidden" name="view" value="revisions" />';
		echo '<p><label for="magneroseo-rev-type">' . esc_html__( 'Object', 'magnero-seo' ) . '</label> <select id="magneroseo-rev-type" name="rtype"><option value="post"' . selected( $type, Item::OBJECT_POST, false ) . '>' . esc_html__( 'Post', 'magnero-seo' ) . '</option><option value="term"' . selected( $type, Item::OBJECT_TERM, false ) . '>' . esc_html__( 'Term', 'magnero-seo' ) . '</option></select> ';
		echo '<label for="magneroseo-rev-id">' . esc_html__( 'ID', 'magnero-seo' ) . '</label> <input type="number" class="small-text" id="magneroseo-rev-id" name="rid" min="1" value="' . esc_attr( $id > 0 ? (string) $id : '' ) . '" /> ';
		echo '<label for="magneroseo-rev-tax">' . esc_html__( 'Taxonomy (terms only)', 'magnero-seo' ) . '</label> <input type="text" class="regular-text" id="magneroseo-rev-tax" name="rtax" value="' . esc_attr( $tax ) . '" /> ';
		submit_button( __( 'Show the revisions', 'magnero-seo' ), 'secondary', '', false, array( 'id' => 'magneroseo-rev-show' ) );
		echo '</p></form>';

		if ( $id < 1 ) {
			echo '</div>';

			return;
		}

		$read = $this->services->revisions( $user, $type, $id, Item::OBJECT_TERM === $type ? $tax : '' );

		if ( 'ok' !== $read['status'] ) {
			Ui::state( 'error', __( 'The revisions cannot be shown', 'magnero-seo' ), (string) $read['message'], '', '', true );
			echo '</div>';

			return;
		}

		if ( 'ok' !== $read['current_state'] ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( __( 'What the object holds now could not be read, so a field cannot be compared with its revision here.', 'magnero-seo' ) . ' ' . Code::message( (string) $read['current_code'] ) ) . '</p></div>';
		}

		foreach ( is_array( $read['documents'] ?? null ) ? $read['documents'] : array() as $document => $state ) {
			if ( is_array( $state ) && 'ok' !== ( $state['state'] ?? '' ) ) {
				echo '<div class="notice notice-warning inline"><p>' . esc_html( sprintf( /* translators: 1: the name of the document, 2: the reason */ __( 'The revisions of %1$s are not shown. %2$s', 'magnero-seo' ), self::label( (string) $document ), Code::message( (string) ( $state['code'] ?? '' ) ) ) ) . '</p></div>';
			}
		}

		if ( array() === $read['revisions'] ) {
			Ui::state( 'empty', __( 'No revision is recorded for this object.', 'magnero-seo' ), '', '', '', true );
			echo '</div>';

			return;
		}

		$this->render_summary( $read['revisions'] );

		echo '</div>';

		foreach ( $read['revisions'] as $entry ) {
			$this->render_entry( $entry, $read, $type, $id, $tax, $notice );
		}
	}

	/**
	 * The table of the revisions of the object, newest first, one row for each, with the link that opens the drawer of its detail.
	 *
	 * @param array<int, array<string, mixed>> $revisions The revisions the facade answered.
	 */
	private function render_summary( array $revisions ): void {
		Ui::list_tools( 'magneroseo-rev-table', __( 'Filter the revisions on this page', 'magnero-seo' ) );
		Ui::table_open( __( 'Revisions of this object', 'magnero-seo' ), 'magneroseo-rev-table' );
		echo '<thead><tr><th>' . esc_html__( 'Revision', 'magnero-seo' ) . '</th><th>' . esc_html__( 'About', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Time', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Source', 'magnero-seo' ) . '</th><th>' . esc_html__( 'User', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Fields changed', 'magnero-seo' ) . '</th><th></th></tr></thead><tbody>';

		foreach ( $revisions as $entry ) {
			$document = is_string( $entry['document'] ?? null ) && in_array( $entry['document'], self::DOCUMENTS, true ) ? $entry['document'] : 'seo';
			$number   = (int) $entry['id'];

			echo '<tr><td>' . esc_html( (string) $number ) . '</td><td>' . esc_html( self::label( $document ) ) . '</td><td>' . esc_html( PanelKit::time( (int) $entry['time'] ) ) . '</td><td>' . esc_html( (string) $entry['source'] ) . '</td><td>' . esc_html( (string) (int) $entry['user'] ) . '</td><td>' . esc_html( (string) count( (array) $entry['changes'] ) ) . '</td><td>';

			Ui::layer_link( self::LAYER . $document . '-' . $number, __( 'Review and restore', 'magnero-seo' ), sprintf( /* translators: 1: revision number, 2: what the revision is about */ __( 'Review and restore revision %1$d of %2$s', 'magnero-seo' ), $number, self::label( $document ) ) );

			echo '</td></tr>';
		}

		echo '</tbody>';
		Ui::table_close();
	}

	/**
	 * One revision: the drawer with the form that previews its restore.
	 *
	 * @param array<string, mixed> $entry  The revision.
	 * @param array<string, mixed> $read   What the facade answered (it carries what the object holds now).
	 * @param string               $type   Item::OBJECT_POST or Item::OBJECT_TERM.
	 * @param int                  $id     The object ID.
	 * @param string               $tax    The taxonomy of a term.
	 * @param Closure|null         $notice Prints the notice of the request once; called inside the drawer that owns it.
	 */
	private function render_entry( array $entry, array $read, string $type, int $id, string $tax, ?Closure $notice ): void {
		$document = is_string( $entry['document'] ?? null ) && in_array( $entry['document'], self::DOCUMENTS, true ) ? $entry['document'] : 'seo';
		$number   = (int) $entry['id'];
		$is_typed = 'seo' !== $document;
		$state    = array(
			'state'   => $read['current_state'],
			'current' => $read['current'],
			'hashes'  => array(),
		);

		if ( $is_typed ) {
			$state = is_array( $read['documents'][ $document ] ?? null ) ? $read['documents'][ $document ] : array();
		}

		$known   = 'ok' === ( $state['state'] ?? '' );
		$current = is_array( $state['current'] ?? null ) ? $state['current'] : array();
		$hashes  = is_array( $state['hashes'] ?? null ) ? $state['hashes'] : array();
		$layer   = self::LAYER . $document . '-' . $number;
		$owned   = 'rev-' . $document . '-' . $number === (string) ( PanelKit::query( 'mpl' ) ?? '' );

		Ui::layer_open( $layer, sprintf( /* translators: 1: revision number, 2: what the revision is about, 3: time, 4: where the change came from, 5: user ID */ __( 'Revision %1$d of %2$s, %3$s, %4$s (user %5$d)', 'magnero-seo' ), $number, self::label( $document ), PanelKit::time( (int) $entry['time'] ), (string) $entry['source'], (int) $entry['user'] ), 'drawer' );

		if ( $owned && null !== $notice ) {
			$notice();
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		PanelKit::print_form_fields( 'magneroseo_port_restore' );
		echo '<input type="hidden" name="type" value="' . esc_attr( $type ) . '" /><input type="hidden" name="id" value="' . esc_attr( (string) $id ) . '" /><input type="hidden" name="taxonomy" value="' . esc_attr( $tax ) . '" /><input type="hidden" name="document" value="' . esc_attr( $document ) . '" /><input type="hidden" name="number" value="' . esc_attr( (string) $number ) . '" />';
		Ui::table_open( __( 'Fields that can be restored', 'magnero-seo' ) );
		echo '<thead><tr><th>' . esc_html__( 'Restore', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Field', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Before this revision', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Written by it', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Holds now', 'magnero-seo' ) . '</th></tr></thead><tbody>';

		foreach ( $entry['changes'] as $change ) {
			$field    = (string) $change['field'];
			$box      = 'magneroseo-rev-' . $document . '-' . $number . '-' . $field;
			$now      = $known ? ( $current[ $field ] ?? null ) : null;
			$stale    = $known && ! $change['after_omitted'] && ! Canon::same( $now, $change['after'] );
			$can_back = (bool) $change['restorable'];

			echo '<tr><td>';

			if ( $can_back ) {
				echo '<input type="checkbox" id="' . esc_attr( $box ) . '" name="fields[]" value="' . esc_attr( $field ) . '"' . ( $stale || ! $known ? '' : ' checked="checked"' ) . ' /> <label for="' . esc_attr( $box ) . '">' . esc_html__( 'Restore', 'magnero-seo' ) . '</label>';

				if ( $stale || ( $known && $change['after_omitted'] ) ) {
					echo '<br /><input type="checkbox" id="' . esc_attr( $box . '-anyway' ) . '" name="anyway[]" value="' . esc_attr( $field ) . '" /> <label for="' . esc_attr( $box . '-anyway' ) . '">' . esc_html__( 'Restore it anyway (it was changed since)', 'magnero-seo' ) . '</label>';

					// The value the person names as the one it holds now: the value itself for a field of the SEO document, the hash of that value (as this screen read it) for the others.
					if ( $is_typed ) {
						echo '<input type="hidden" name="latest_hash[' . esc_attr( $field ) . ']" value="' . esc_attr( is_string( $hashes[ $field ] ?? null ) ? $hashes[ $field ] : Canon::hash( $now ) ) . '" />';
					} else {
						echo '<input type="hidden" name="latest[' . esc_attr( $field ) . ']" value="' . esc_attr( FieldValues::to_text( $now ) ) . '" />';
					}
				}
			} else {
				echo esc_html( Code::message( Code::REVISION_OMITTED ) );
			}

			$large = __( '(too large to keep)', 'magnero-seo' );

			echo '</td><td><code>' . esc_html( self::field_label( $document, $field ) ) . '</code></td><td>' . esc_html( $change['before_omitted'] ? $large : self::show( $document, $field, $change['before'] ) ) . '</td><td>' . esc_html( $change['after_omitted'] ? $large : self::show( $document, $field, $change['after'] ) ) . '</td><td>' . esc_html( $known ? self::show( $document, $field, $now ) : '-' ) . ( $stale ? ' <em>' . esc_html__( '(changed since)', 'magnero-seo' ) . '</em>' : '' ) . '</td></tr>';

			$delta = $change['before_omitted'] || $change['after_omitted'] ? '' : self::delta( $document, $field, $change['before'], $change['after'] );

			if ( '' !== $delta ) {
				echo '<tr><td></td><td colspan="4" class="description">' . esc_html( $delta ) . '</td></tr>';
			}
		}

		echo '</tbody>';
		Ui::table_close();
		echo '<p>';
		submit_button( __( 'Preview the restore', 'magnero-seo' ), 'secondary', '', false, array( 'id' => 'magneroseo-rev-restore-' . $document . '-' . $number ) );
		echo '</p></form>';

		Ui::layer_foot( 'drawer' );

		echo '<button type="button" class="button" data-magneroseo-close>' . esc_html__( 'Close', 'magnero-seo' ) . '</button>';

		Ui::layer_close( true );

		if ( $owned && null !== $notice ) {
			echo '<span hidden data-magneroseo-initial-layer="' . esc_attr( $layer ) . '"></span>';
		}
	}

	/**
	 * Previews the restore of the fields that were ticked.
	 */
	public function handle_restore(): void {
		$user = get_current_user_id();

		PanelKit::authorize( 'magneroseo_port_restore', $this->services->can( Operation::KIND_RESTORE, $user ) );

		$posted   = PanelKit::posted( 'document' );
		$document = is_string( $posted ) && in_array( $posted, self::DOCUMENTS, true ) ? $posted : 'seo';
		$type     = 'term' === PanelKit::posted( 'type' ) && 'seo' === $document ? Item::OBJECT_TERM : Item::OBJECT_POST;
		$tax      = PanelKit::posted( 'taxonomy' );
		$fields   = array();
		$latest   = array();
		$acks     = array();
		$ticked   = PanelKit::posted( 'fields' );
		$anyway   = PanelKit::posted( 'anyway' );
		$saw      = PanelKit::posted( 'latest' );
		$seen     = PanelKit::posted( 'latest_hash' );

		foreach ( is_array( $ticked ) ? $ticked : array() as $field ) {
			if ( is_string( $field ) && ( 'seo' === $document ? in_array( $field, MetaSchema::FIELDS, true ) : TypedRevisionLog::is_field( $document, $field ) ) ) {
				$fields[] = $field;
			}
		}

		// A field is judged against the value the person NAMED as its latest only when they ticked "restore it anyway" for that field.
		foreach ( is_array( $anyway ) ? $anyway : array() as $field ) {
			if ( ! is_string( $field ) || ! in_array( $field, $fields, true ) ) {
				continue;
			}

			if ( 'seo' === $document && is_array( $saw ) && is_string( $saw[ $field ] ?? null ) ) {
				$latest[ $field ] = $this->typed( $field, $saw[ $field ] );
			} elseif ( 'seo' !== $document && is_array( $seen ) && is_string( $seen[ $field ] ?? null ) && 1 === preg_match( '/^[0-9a-f]{32}$/D', $seen[ $field ] ) ) {
				$acks[ $field ] = $seen[ $field ];
			}
		}

		$result   = $this->services->restore_preview( $user, $type, PanelKit::posted_int( 'id' ) ?? 0, is_string( $tax ) ? $tax : '', PanelKit::posted_int( 'number' ) ?? 0, $fields, $latest, $document, $acks );
		$args     = array();
		$fragment = '';

		if ( isset( $result['operation']['id'] ) && is_string( $result['operation']['id'] ) ) {
			$args = array(
				'view' => 'operation',
				'op'   => $result['operation']['id'],
			);
		} else {
			$args = array(
				'view'  => 'revisions',
				'rtype' => $type,
				'rid'   => (string) ( PanelKit::posted_int( 'id' ) ?? 0 ),
				'rtax'  => is_string( $tax ) ? $tax : '',
			);

			// The refusal comes back to the drawer of the revision it was asked in: the address names that drawer (its document is one of DOCUMENTS and its number is a positive whole number).
			$number = PanelKit::posted_int( 'number' ) ?? 0;

			if ( $number > 0 ) {
				$args['mpl'] = 'rev-' . $document . '-' . $number;
				$fragment    = '#' . self::LAYER . $document . '-' . $number;
			}
		}

		$args['mps'] = in_array( $result['status'] ?? '', array( 'ok', 'partial', 'refused', 'failed', 'continue' ), true ) ? (string) $result['status'] : 'failed';
		$args['mpc'] = preg_replace( '/[^a-z0-9_]/', '', (string) ( $result['code'] ?? '' ) ) ?? '';

		wp_safe_redirect( PanelKit::url( $this->slug, $args ) . $fragment );
		exit;
	}

	/**
	 * The typed value of a field from the text the person's screen carried: empty is "not set", a switch is true or false, anything else a text.
	 *
	 * @param string $field A field of the SEO document.
	 * @param string $text  The text.
	 */
	private function typed( string $field, string $text ): mixed {
		if ( '' === $text ) {
			return null;
		}

		if ( in_array( $field, MetaSchema::BOOL_FIELDS, true ) && in_array( $text, array( 'true', 'false' ), true ) ) {
			return 'true' === $text;
		}

		return $text;
	}

	/**
	 * What a document is called on this screen.
	 *
	 * @param string $document One of DOCUMENTS.
	 */
	private static function label( string $document ): string {
		return match ( $document ) {
			TypedRevisionLog::FOCUS => __( 'the focus keyphrases', 'magnero-seo' ),
			TypedRevisionLog::SCHEMA => __( 'the structured data', 'magnero-seo' ),
			default => __( 'the SEO fields', 'magnero-seo' ),
		};
	}

	/**
	 * What a field is called on this screen: the name of a SEO field as it is, a plain name for a focus field, and for the structured data the entry (by its
	 * identifier) or the choice about the templates.
	 *
	 * @param string $document One of DOCUMENTS.
	 * @param string $field    The field.
	 */
	private static function field_label( string $document, string $field ): string {
		if ( 'seo' === $document ) {
			return $field;
		}

		if ( TypedRevisionLog::FOCUS === $document ) {
			return match ( $field ) {
				'primary' => __( 'Focus keyphrase', 'magnero-seo' ),
				'extra' => __( 'Additional keyphrases', 'magnero-seo' ),
				default => __( 'Cornerstone mark', 'magnero-seo' ),
			};
		}

		$entry = TypedRevisionLog::entry_of( $field );

		return null === $entry ? __( 'Templates of this post', 'magnero-seo' ) : sprintf( /* translators: %s: the identifier of an entry */ __( 'Entry %s', 'magnero-seo' ), $entry );
	}

	/**
	 * A stored value as text for a person: a text as it is (cut for the screen), a switch as true or false, a list of keyphrases joined, a structured data entry as its
	 * type and its switches (its values are not printed here).
	 *
	 * @param string $document One of DOCUMENTS.
	 * @param string $field    The field.
	 * @param mixed  $value    The value.
	 */
	private static function show( string $document, string $field, mixed $value ): string {
		if ( TypedRevisionLog::SCHEMA === $document && null !== TypedRevisionLog::entry_of( $field ) ) {
			if ( ! is_array( $value ) ) {
				return __( '(no such entry)', 'magnero-seo' );
			}

			return sprintf(
				/* translators: 1: the type of a structured data entry, 2: on or off, 3: how it proves its content is on the page */
				__( '%1$s (%2$s, %3$s)', 'magnero-seo' ),
				is_string( $value['type'] ?? null ) ? $value['type'] : '?',
				true === ( $value['enabled'] ?? null ) ? __( 'on', 'magnero-seo' ) : __( 'off', 'magnero-seo' ),
				is_string( $value['visibility'] ?? null ) ? $value['visibility'] : '?'
			);
		}

		if ( null === $value ) {
			return __( '(not set)', 'magnero-seo' );
		}

		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}

		if ( is_array( $value ) ) {
			$texts = array();

			foreach ( $value as $item ) {
				if ( is_string( $item ) ) {
					$texts[] = $item;
				}
			}

			return array() === $texts ? __( '(empty list)', 'magnero-seo' ) : self::cut( implode( ', ', $texts ) );
		}

		return self::cut( is_scalar( $value ) ? (string) $value : '' );
	}

	/**
	 * What differs between two versions of a structured data entry, as names (not values): its type, its switch, how it proves its content, and the fields that hold
	 * another value. Empty for every other kind of field.
	 *
	 * @param string $document One of DOCUMENTS.
	 * @param string $field    The field.
	 * @param mixed  $before   The entry before, or null.
	 * @param mixed  $after    The entry after, or null.
	 */
	private static function delta( string $document, string $field, mixed $before, mixed $after ): string {
		if ( TypedRevisionLog::SCHEMA !== $document || null === TypedRevisionLog::entry_of( $field ) || ! is_array( $before ) || ! is_array( $after ) ) {
			return '';
		}

		$names = array();

		foreach ( array( 'type', 'enabled', 'visibility' ) as $key ) {
			if ( ! Canon::same( $before[ $key ] ?? null, $after[ $key ] ?? null ) ) {
				$names[] = $key;
			}
		}

		$was = is_array( $before['fields'] ?? null ) ? $before['fields'] : array();
		$now = is_array( $after['fields'] ?? null ) ? $after['fields'] : array();

		foreach ( array_unique( array_merge( array_keys( $was ), array_keys( $now ) ) ) as $name ) {
			if ( ! Canon::same( $was[ $name ] ?? null, $now[ $name ] ?? null ) ) {
				$names[] = 'fields.' . $name;
			}
		}

		if ( array() === $names ) {
			return '';
		}

		$shown = array_slice( $names, 0, 12 );

		return sprintf( /* translators: %s: the names of the parts of an entry that changed */ __( 'Changed in this entry: %s', 'magnero-seo' ), implode( ', ', $shown ) . ( count( $names ) > count( $shown ) ? ', …' : '' ) );
	}

	/**
	 * A text cut for the screen.
	 *
	 * @param string $text The text.
	 */
	private static function cut( string $text ): string {
		return mb_strlen( $text, 'UTF-8' ) > 400 ? mb_substr( $text, 0, 400, 'UTF-8' ) . '…' : $text;
	}
}
