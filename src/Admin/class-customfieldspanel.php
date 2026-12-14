<?php
/**
 * The panel of the mapping of ACF fields to template variables, on the Titles screen.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use MagneroSEO\Domain\CustomFields\Limits;
use MagneroSEO\Domain\CustomFields\Mapping;
use MagneroSEO\Domain\CustomFields\Variables;
use MagneroSEO\Domain\Settings;
use MagneroSEO\Infrastructure\WordPress\CustomFields\Catalog;

/**
 * One card inside the settings form of an administrator (the form is printed for administrators only, and the whole document is saved by the one settings writer with its fingerprint and
 * its conditional write, so this panel has no form, no nonce and no writer of its own): the switch of the mapping and one row for each mapping, with its variable name, the registered field
 * it reads, the type of that field and the content types it applies to. Nothing of it is a payload text: every control is a plain field of the form and a row that is left blank is an empty row.
 *
 * What is offered is only what ACF has registered (Catalog: the definitions of the top level fields of the active groups, never a value of any post), and what is said is said plainly:
 *  - the mapping reads only DIRECT, top level fields of an active field group that applies to the post; a field inside a repeater, a flexible content or a clone is not available;
 *  - a value is only read for a published post of a public content type, never for a draft, a private or a protected post;
 *  - while ACF is not active the stored mappings stay exactly as they are (their rows are posted back unchanged, so a save never drops them), the rows are shown as stored with the plain
 *    sentence that ACF is missing, and no field is offered or listed;
 *  - switching the mapping off keeps the mappings and every template that uses a variable: only the reading stops.
 * The script (custom-fields.js) is a convenience: it adds a row, clears a row and sets the type of the chosen field. Without it every mapping can be added (a blank row is always printed) and
 * changed, and a row is removed by emptying its name.
 */
final class CustomFieldsPanel {

	/**
	 * Creates the panel.
	 *
	 * @param Catalog $catalog The registered ACF fields a mapping may name.
	 */
	public function __construct( private readonly Catalog $catalog ) {
	}

	/**
	 * Prints the card.
	 *
	 * @param Settings              $settings The current settings (the switch and the mappings).
	 * @param array<string, string> $types    The content types a mapping may apply to: slug to label.
	 * @param string                $option   Name of the settings option the fields are posted under.
	 */
	public function render( Settings $settings, array $types, string $option ): void {
		$fields    = $this->catalog->fields();
		$available = $fields['available'];
		$mappings  = $settings->acf_mappings()->to_list();
		$by_key    = array();

		foreach ( $fields['fields'] as $field ) {
			$by_key[ $field['key'] ] = $field;
		}

		echo '<div class="magneroseo-card magneroseo-acf" data-magneroseo-acf data-magneroseo-acf-max="' . esc_attr( (string) Limits::MAX_MAPPINGS ) . '">';
		echo '<header><h4>' . esc_html__( 'ACF fields as variables', 'magnero-seo' );
		Ui::tip( __( 'Map a registered Advanced Custom Fields field to a variable, then use it in the title and description templates and in the schema templates: the alias "hero" becomes {acf_hero}. The text of the field is read for each published page of the content types you choose; it is never typed again here.', 'magnero-seo' ), __( 'ACF fields as variables', 'magnero-seo' ), 'magneroseo-acf-about' );
		echo '</h4></header>';

		echo '<table class="form-table" role="presentation"><tr><th scope="row">' . esc_html__( 'Field variables', 'magnero-seo' ) . '</th><td>';
		echo '<input type="hidden" name="' . esc_attr( $option . '[acf_enabled]' ) . '" value="0" />';
		echo '<label class="magneroseo-toggle-label"><input type="checkbox" name="' . esc_attr( $option . '[acf_enabled]' ) . '" value="1"' . checked( $settings->acf_enabled(), true, false ) . ' /> ' . esc_html__( 'Read the mapped fields into the templates', 'magnero-seo' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'Off by default. Switching it off keeps the mappings below and every template that uses a variable; only the reading of the fields stops, and the variables then make no text.', 'magnero-seo' ) . '</p>';
		echo '</td></tr></table>';

		if ( ! $available ) {
			echo '<p class="magneroseo-note" role="status">' . esc_html__( 'Advanced Custom Fields is not active, so no field can be offered now. The mappings below are kept exactly as they are and make no text until ACF is active again.', 'magnero-seo' ) . '</p>';
		} elseif ( $fields['truncated'] ) {
			echo '<p class="magneroseo-note" role="status">' . esc_html__( 'The site has more field groups or fields than are listed here. Only the first ones are offered.', 'magnero-seo' ) . '</p>';
		}

		echo '<p class="description">' . esc_html__( 'Only direct fields of an active field group can be mapped (text, text area, editor and relationship). A field inside a repeater, a flexible content or a clone is not available. A value is only read for a published page of a public content type: never for a draft, a private or a password protected page. A relationship gives the titles of the related published pages.', 'magnero-seo' ) . '</p>';

		Ui::table_open( __( 'Field mappings', 'magnero-seo' ), 'magneroseo-acf-table' );
		echo '<thead><tr><th scope="col">' . esc_html__( 'Variable', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Registered field', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Type', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Content types', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'State', 'magnero-seo' ) . '</th></tr></thead>';
		echo '<tbody data-magneroseo-acf-rows>';

		foreach ( $mappings as $index => $mapping ) {
			$this->row( $option, (string) $index, $mapping, $types, $by_key, $available );
		}

		$next = count( $mappings );

		// One empty row is always printed while the list has room (and ACF is there to choose from), so a mapping can be added without the script.
		if ( $available && $next < Limits::MAX_MAPPINGS ) {
			$this->row(
				$option,
				(string) $next,
				array(
					'alias'      => '',
					'key'        => '',
					'type'       => 'text',
					'post_types' => array(),
				),
				$types,
				$by_key,
				true
			);
		}

		echo '</tbody>';
		Ui::table_close();

		if ( $available ) {
			echo '<template data-magneroseo-acf-template>';
			$this->row(
				$option,
				'__INDEX__',
				array(
					'alias'      => '',
					'key'        => '',
					'type'       => 'text',
					'post_types' => array(),
				),
				$types,
				$by_key,
				true
			);
			echo '</template>';
			echo '<p class="magneroseo-actions"><button type="button" class="button" data-magneroseo-acf-add hidden>' . esc_html__( 'Add another field', 'magnero-seo' ) . '</button></p>';
		}

		echo '<p class="description">' . esc_html__( 'To remove a mapping, clear its name and its field and save. A template that still uses the variable of a mapping you remove stops the save and names that template: change the template in the same save.', 'magnero-seo' ) . '</p>';
		echo '<p class="description">' . esc_html__( 'Nothing here stores the text of a field: only the names of the mapping are saved.', 'magnero-seo' ) . '</p>';

		$names = Variables::names( $settings->acf_mappings() );

		if ( array() !== $names ) {
			echo '<p>' . esc_html__( 'Variables you can use in templates:', 'magnero-seo' ) . ' ';

			foreach ( $names as $name ) {
				echo '<code>{' . esc_html( $name ) . '}</code> ';
			}

			echo '</p>';
		}

		echo '</div>';
	}

	/**
	 * Prints one row, as a row of the table (an editable one while ACF is there, the stored one as plain text with its values posted back unchanged while it is not).
	 *
	 * @param string                                                                        $option    Name of the settings option the fields are posted under.
	 * @param string                                                                        $index     The index of the row in the posted list.
	 * @param array{alias: string, key: string, type: string, post_types: list<string>}     $mapping   The mapping of the row (an empty one for a blank row).
	 * @param array<string, string>                                                         $types     The content types a mapping may apply to: slug to label.
	 * @param array<string, array{key: string, label: string, type: string, group: string}> $by_key    The registered fields by key.
	 * @param bool                                                                          $available Whether ACF is there.
	 */
	private function row( string $option, string $index, array $mapping, array $types, array $by_key, bool $available ): void {
		$base = $option . '[acf_mappings][' . $index . ']';

		echo '<tr data-magneroseo-acf-row>';

		if ( ! $available ) {
			$this->frozen_row( $base, $mapping, $types );
			echo '</tr>';

			return;
		}

		$alias_id = 'magneroseo-acf-alias-' . $index;
		$key_id   = 'magneroseo-acf-key-' . $index;
		$type_id  = 'magneroseo-acf-type-' . $index;

		echo '<td><label class="screen-reader-text" for="' . esc_attr( $alias_id ) . '">' . esc_html__( 'Variable name', 'magnero-seo' ) . '</label>';
		echo '<code>{acf_</code><input type="text" id="' . esc_attr( $alias_id ) . '" name="' . esc_attr( $base . '[alias]' ) . '" value="' . esc_attr( $mapping['alias'] ) . '" maxlength="' . esc_attr( (string) Limits::MAX_ALIAS ) . '" size="14" autocomplete="off" spellcheck="false" pattern="[a-z][a-z0-9_]*" /><code>}</code></td>';

		echo '<td><label class="screen-reader-text" for="' . esc_attr( $key_id ) . '">' . esc_html__( 'Registered field', 'magnero-seo' ) . '</label>';
		echo '<select id="' . esc_attr( $key_id ) . '" name="' . esc_attr( $base . '[key]' ) . '" data-magneroseo-acf-key><option value="">' . esc_html__( 'Choose a field', 'magnero-seo' ) . '</option>';

		foreach ( $by_key as $field ) {
			echo '<option value="' . esc_attr( $field['key'] ) . '" data-type="' . esc_attr( $field['type'] ) . '"' . selected( $mapping['key'], $field['key'], false ) . '>' . esc_html( ( '' === $field['group'] ? '' : $field['group'] . ' › ' ) . $field['label'] . ' (' . $field['type'] . ')' ) . '</option>';
		}

		if ( '' !== $mapping['key'] && ! isset( $by_key[ $mapping['key'] ] ) ) {
			echo '<option value="' . esc_attr( $mapping['key'] ) . '" selected="selected">' . esc_html( $mapping['key'] ) . '</option>';
		}

		echo '</select></td>';

		echo '<td><label class="screen-reader-text" for="' . esc_attr( $type_id ) . '">' . esc_html__( 'Type of the field', 'magnero-seo' ) . '</label>';
		echo '<select id="' . esc_attr( $type_id ) . '" name="' . esc_attr( $base . '[type]' ) . '" data-magneroseo-acf-type>';

		foreach ( Mapping::TYPES as $type ) {
			echo '<option value="' . esc_attr( $type ) . '"' . selected( $mapping['type'], $type, false ) . '>' . esc_html( $this->type_label( $type ) ) . '</option>';
		}

		echo '</select></td>';

		echo '<td><fieldset class="magneroseo-acf-types"><legend class="screen-reader-text">' . esc_html__( 'Content types', 'magnero-seo' ) . '</legend>';

		foreach ( $types as $slug => $label ) {
			echo '<label class="magneroseo-toggle-label"><input type="checkbox" name="' . esc_attr( $base . '[post_types][]' ) . '" value="' . esc_attr( $slug ) . '"' . checked( in_array( $slug, $mapping['post_types'], true ), true, false ) . ' /> ' . esc_html( $label ) . '</label> ';
		}

		// A scope on a type that is no longer offered is kept and said, so a save does not drop it silently.
		foreach ( $mapping['post_types'] as $slug ) {
			if ( ! isset( $types[ $slug ] ) ) {
				echo '<label class="magneroseo-toggle-label"><input type="checkbox" name="' . esc_attr( $base . '[post_types][]' ) . '" value="' . esc_attr( $slug ) . '" checked="checked" /> ' . esc_html( $slug ) . '</label> ';
			}
		}

		echo '</fieldset></td>';

		echo '<td><span class="magneroseo-muted">' . esc_html( $this->state_of( $mapping, $by_key ) ) . '</span> <button type="button" class="button-link" data-magneroseo-acf-clear hidden>' . esc_html__( 'Remove', 'magnero-seo' ) . '</button></td>';
		echo '</tr>';
	}

	/**
	 * Prints the cells of a stored row while ACF is not there: the values as plain text, and the same values as hidden fields, so that saving the form changes nothing of the row.
	 *
	 * @param string                                                                    $base    The name of the row in the posted list.
	 * @param array{alias: string, key: string, type: string, post_types: list<string>} $mapping The stored mapping.
	 * @param array<string, string>                                                     $types   The content types a mapping may apply to: slug to label.
	 */
	private function frozen_row( string $base, array $mapping, array $types ): void {
		$labels = array();

		foreach ( $mapping['post_types'] as $slug ) {
			$labels[] = $types[ $slug ] ?? $slug;
		}

		echo '<td><code>{' . esc_html( Variables::name( $mapping['alias'] ) ) . '}</code>';
		echo '<input type="hidden" name="' . esc_attr( $base . '[alias]' ) . '" value="' . esc_attr( $mapping['alias'] ) . '" />';
		echo '<input type="hidden" name="' . esc_attr( $base . '[key]' ) . '" value="' . esc_attr( $mapping['key'] ) . '" />';
		echo '<input type="hidden" name="' . esc_attr( $base . '[type]' ) . '" value="' . esc_attr( $mapping['type'] ) . '" /></td>';
		echo '<td><code>' . esc_html( $mapping['key'] ) . '</code></td>';
		echo '<td>' . esc_html( $this->type_label( $mapping['type'] ) ) . '</td>';
		echo '<td>' . esc_html( implode( ', ', $labels ) );

		foreach ( $mapping['post_types'] as $slug ) {
			echo '<input type="hidden" name="' . esc_attr( $base . '[post_types][]' ) . '" value="' . esc_attr( $slug ) . '" />';
		}

		echo '</td>';
		echo '<td><span class="magneroseo-muted">' . esc_html__( 'ACF is not active', 'magnero-seo' ) . '</span></td>';
	}

	/**
	 * What is known about a mapping, in words: that its field is registered with the type the mapping says, is registered with another type, or is not found.
	 *
	 * @param array{alias: string, key: string, type: string, post_types: list<string>}     $mapping The mapping.
	 * @param array<string, array{key: string, label: string, type: string, group: string}> $by_key  The registered fields by key.
	 */
	private function state_of( array $mapping, array $by_key ): string {
		if ( '' === $mapping['key'] ) {
			return '';
		}

		if ( ! isset( $by_key[ $mapping['key'] ] ) ) {
			return __( 'Field not found', 'magnero-seo' );
		}

		if ( $by_key[ $mapping['key'] ]['type'] !== $mapping['type'] ) {
			/* translators: %s: the type ACF says the field has */
			return sprintf( __( 'The field is a %s, not this type', 'magnero-seo' ), $by_key[ $mapping['key'] ]['type'] );
		}

		return __( 'Registered', 'magnero-seo' );
	}

	/**
	 * The name of a type of field as a person says it.
	 *
	 * @param string $type One of Mapping::TYPES.
	 */
	private function type_label( string $type ): string {
		return match ( $type ) {
			'text' => __( 'Text', 'magnero-seo' ),
			'textarea' => __( 'Text area', 'magnero-seo' ),
			'wysiwyg' => __( 'Editor', 'magnero-seo' ),
			'relationship' => __( 'Relationship', 'magnero-seo' ),
			default => $type,
		};
	}
}
