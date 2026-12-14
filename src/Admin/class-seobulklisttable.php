<?php
/**
 * The list table of the bulk editor: one editable row for every eligible post or term.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use MagneroSEO\Domain\MetaSchema;
use MagneroSEO\Domain\Portability\Code;
use MagneroSEO\Domain\Portability\Item;
use MagneroSEO\Domain\Portability\FieldValues;
use WP_List_Table;

/**
 * A real WP_List_Table (core builds the table, the header, the footer and the row markup), filled from ONE page of the list that the facade made (a keyset page of
 * objects the person may edit, with the stored values of their SEO fields; see BulkLister). It is never given a query, so it cannot load the site: it displays the rows
 * it was handed, and it has no pagination of its own (there is no total and no page number, only a cursor, which the panel prints as links).
 *
 * Every row carries, for each editable field, the input of the new value (name "edits[ID][field]") and a hidden copy of what the person SAW (name "saw[ID][field]"):
 * a field whose input still equals what was seen is not an edit, one that differs is, and the copy of what was seen is what the engine compares with the stored value
 * when the change is written, so a field that somebody else changed since this page was opened is a conflict and is never overwritten. A switch is a select of
 * "not set", true and false. An object whose stored document cannot be read as one is shown without inputs and with its reason.
 *
 * What it does not do: the core nonce field of a bulk action (its id would repeat the one of the settings form of the page; the panel prints the nonce of the
 * form itself, without an id), bulk actions, sorting and column choices. Every id it prints is unique (the ids of the columns are prefixed, and the ids of the inputs
 * carry the ID of the object).
 *
 * The panel prints it inside a named scroll area (the original design's table), with the filter of the rows on the page above it; the table keeps the classes of core and
 * adds the one of the tables of this plugin ("magneroseo-table", styled already). Its columns, its editable fields and the hidden copy of what was seen are what they always were.
 */
final class SeoBulkListTable extends WP_List_Table {

	/**
	 * The fields of the SEO document that the table edits.
	 */
	public const EDITABLE = array( 'title', 'description', 'canonical', 'noindex', 'nofollow' );

	/**
	 * Creates the table.
	 *
	 * @param list<array{id: int, title: string, state: string, blocked: string, doc: array<string, string|bool>}> $rows The page of the list.
	 * @param string                                                                                               $type Item::OBJECT_POST or Item::OBJECT_TERM.
	 */
	public function __construct(
		private readonly array $rows,
		private readonly string $type,
	) {
		parent::__construct(
			array(
				'singular' => 'object',
				'plural'   => 'objects',
				'ajax'     => false,
				'screen'   => 'magneroseo-bulk',
			)
		);
	}

	/**
	 * The columns, with ids that cannot repeat an id of the page.
	 *
	 * @return array<string, string>
	 */
	public function get_columns(): array {
		return array(
			'mb_object'      => Item::OBJECT_TERM === $this->type ? __( 'Term', 'magnero-seo' ) : __( 'Post', 'magnero-seo' ),
			'mb_title'       => __( 'SEO title', 'magnero-seo' ),
			'mb_description' => __( 'Meta description', 'magnero-seo' ),
			'mb_canonical'   => __( 'Canonical address', 'magnero-seo' ),
			'mb_noindex'     => __( 'Noindex', 'magnero-seo' ),
			'mb_nofollow'    => __( 'Nofollow', 'magnero-seo' ),
		);
	}

	/**
	 * Hands the rows to the table.
	 */
	public function prepare_items(): void {
		$this->_column_headers = array( $this->get_columns(), array(), array() );
		$this->items           = $this->rows;
	}

	/**
	 * The classes of the table: the ones core gives a list table, and the one of the tables of this plugin (the panel prints the table inside a named, focusable scroll area).
	 *
	 * @return array<int, string>
	 */
	protected function get_table_classes() {
		return array_merge( parent::get_table_classes(), array( 'magneroseo-table' ) );
	}

	/**
	 * The text of an object: its title, its ID and its status.
	 *
	 * @param array<string, mixed> $item The row.
	 */
	protected function column_mb_object( $item ): string {
		$text = '<strong>' . esc_html( '' === $item['title'] ? __( '(no title)', 'magnero-seo' ) : (string) $item['title'] ) . '</strong><br /><span class="description">' . esc_html( sprintf( /* translators: 1: ID of the object, 2: status of a post */ __( 'ID %1$d %2$s', 'magnero-seo' ), (int) $item['id'], (string) $item['state'] ) ) . '</span>';

		if ( '' !== $item['blocked'] ) {
			$text .= '<br /><span class="description">' . esc_html( Code::message( (string) $item['blocked'] ) ) . '</span>';
		}

		return $text;
	}

	/**
	 * The SEO title.
	 *
	 * @param array<string, mixed> $item The row.
	 */
	protected function column_mb_title( $item ): string {
		return $this->text_input( $item, 'title' );
	}

	/**
	 * The meta description.
	 *
	 * @param array<string, mixed> $item The row.
	 */
	protected function column_mb_description( $item ): string {
		return $this->text_input( $item, 'description', true );
	}

	/**
	 * The canonical address.
	 *
	 * @param array<string, mixed> $item The row.
	 */
	protected function column_mb_canonical( $item ): string {
		return $this->text_input( $item, 'canonical' );
	}

	/**
	 * The noindex switch.
	 *
	 * @param array<string, mixed> $item The row.
	 */
	protected function column_mb_noindex( $item ): string {
		return $this->switch_input( $item, 'noindex' );
	}

	/**
	 * The nofollow switch.
	 *
	 * @param array<string, mixed> $item The row.
	 */
	protected function column_mb_nofollow( $item ): string {
		return $this->switch_input( $item, 'nofollow' );
	}

	/**
	 * Nothing falls back to a default column: every column has its own method.
	 *
	 * @param array<string, mixed> $item        The row.
	 * @param string               $column_name The column.
	 */
	protected function column_default( $item, $column_name ): string {
		return '';
	}

	/**
	 * The area around the table: no nonce field of a bulk action and no pagination (the panel prints the cursor).
	 *
	 * @param string $which top or bottom.
	 */
	protected function display_tablenav( $which ): void {
	}

	/**
	 * The input of a text field, with a hidden copy of what was seen.
	 *
	 * @param array<string, mixed> $item     The row.
	 * @param string               $field    The field.
	 * @param bool                 $multiline Whether the input is a text area.
	 */
	private function text_input( array $item, string $field, bool $multiline = false ): string {
		if ( '' !== $item['blocked'] ) {
			return '';
		}

		$seen = FieldValues::to_text( $item['doc'][ $field ] ?? null );
		$id   = 'magneroseo-bulk-' . $field . '-' . (int) $item['id'];
		$name = 'edits[' . (int) $item['id'] . '][' . $field . ']';
		$hid  = '<input type="hidden" name="saw[' . (int) $item['id'] . '][' . esc_attr( $field ) . ']" value="' . esc_attr( $seen ) . '" />';
		$max  = isset( MetaSchema::TEXT_LIMITS[ $field ] ) ? (int) MetaSchema::TEXT_LIMITS[ $field ] : 2000;

		$label = '<label class="screen-reader-text" for="' . esc_attr( $id ) . '">' . esc_html( sprintf( /* translators: 1: field, 2: object ID */ __( '%1$s of object %2$d', 'magnero-seo' ), $field, (int) $item['id'] ) ) . '</label>';

		if ( $multiline ) {
			return $label . '<textarea class="large-text" rows="2" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" maxlength="' . esc_attr( (string) $max ) . '">' . esc_textarea( $seen ) . '</textarea>' . $hid;
		}

		return $label . '<input type="text" class="large-text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $seen ) . '" maxlength="' . esc_attr( (string) $max ) . '" />' . $hid;
	}

	/**
	 * The select of a switch ("not set", true, false), with a hidden copy of what was seen.
	 *
	 * @param array<string, mixed> $item  The row.
	 * @param string               $field The field.
	 */
	private function switch_input( array $item, string $field ): string {
		if ( '' !== $item['blocked'] ) {
			return '';
		}

		$seen = FieldValues::to_text( $item['doc'][ $field ] ?? null );
		$id   = 'magneroseo-bulk-' . $field . '-' . (int) $item['id'];
		$out  = '<label class="screen-reader-text" for="' . esc_attr( $id ) . '">' . esc_html( sprintf( /* translators: 1: field, 2: object ID */ __( '%1$s of object %2$d', 'magnero-seo' ), $field, (int) $item['id'] ) ) . '</label>';
		$out .= '<select id="' . esc_attr( $id ) . '" name="edits[' . (int) $item['id'] . '][' . esc_attr( $field ) . ']">';

		foreach ( array(
			''      => __( 'Not set', 'magnero-seo' ),
			'true'  => __( 'Yes', 'magnero-seo' ),
			'false' => __( 'No', 'magnero-seo' ),
		) as $value => $label ) {
			$out .= '<option value="' . esc_attr( $value ) . '"' . selected( $value, $seen, false ) . '>' . esc_html( $label ) . '</option>';
		}

		return $out . '</select><input type="hidden" name="saw[' . (int) $item['id'] . '][' . esc_attr( $field ) . ']" value="' . esc_attr( $seen ) . '" />';
	}
}
