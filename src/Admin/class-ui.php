<?php
/**
 * Shared pieces of the Magnero SEO admin screens.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use Closure;

/**
 * The parts that every Magnero SEO screen prints the same way: a state (empty, failed, loading, not allowed, not connected,
 * offline), a number, a table with a name and a scroll area that takes focus, a list toolbar, a dialog or a drawer, a bar of
 * template tokens, an information bubble and a block of code, and the words the script of the interface (ui-enhancements.js)
 * speaks. Everything prints at once and escapes what it prints; nothing here reads data, calls a service or changes anything.
 *
 * Every part works without the script: a dialog is a card in the flow of the page, a table is scrollable with the keyboard
 * and has a name, a state has its link. The controls that only make sense with the script (the filter of a list, the buttons of
 * a token bar) are printed hidden, and the script shows them once it can answer them, so that there is never a button that does
 * nothing.
 */
final class Ui {

	/**
	 * How many information bubbles of this request took an id of the counter (see tip_html()).
	 *
	 * @var int
	 */
	private static int $tips = 0;

	/**
	 * The kinds of state a state block can have.
	 */
	private const STATES = array( 'empty', 'error', 'loading', 'locked', 'disconnected', 'offline' );

	/**
	 * The tones a number can have; an empty text is a plain number.
	 */
	private const TONES = array( 'success', 'warning', 'danger', 'absent' );

	/**
	 * Prints a state block: an icon, a title, one sentence and the actions that help.
	 *
	 * @param string $kind         One of empty, error, loading, locked, disconnected and offline.
	 * @param string $title        What the state is, in a few words.
	 * @param string $text         Why, in one sentence; empty for none.
	 * @param string $action_label Words of the one link that helps; empty for none (a retry is a visit of the same address).
	 * @param string $action_url   Address of that link.
	 * @param bool   $inline       Whether the block is small and left aligned, to sit inside a card.
	 */
	public static function state( string $kind, string $title, string $text = '', string $action_label = '', string $action_url = '', bool $inline = false ): void {
		$kind = in_array( $kind, self::STATES, true ) ? $kind : 'empty';
		$role = match ( $kind ) {
			'error', 'offline' => 'alert',
			'loading' => 'status',
			default => '',
		};

		echo '<div class="magneroseo-state is-' . esc_attr( $kind ) . ( $inline ? ' is-inline' : '' ) . '"' . ( '' === $role ? '' : ' role="' . esc_attr( $role ) . '"' ) . '>';
		echo '<span class="magneroseo-state-icon" aria-hidden="true"></span>';
		echo '<p class="magneroseo-state-title">' . esc_html( $title ) . '</p>';

		if ( '' !== $text ) {
			echo '<p class="magneroseo-state-text">' . esc_html( $text ) . '</p>';
		}

		if ( '' !== $action_label && '' !== $action_url ) {
			echo '<div class="magneroseo-state-actions"><a class="button button-small" href="' . esc_url( $action_url ) . '">' . esc_html( $action_label ) . '</a></div>';
		}

		echo '</div>';
	}

	/**
	 * Opens the row of numbers.
	 */
	public static function metrics_open(): void {
		echo '<div class="magneroseo-metrics">';
	}

	/**
	 * Closes the row of numbers.
	 */
	public static function metrics_close(): void {
		echo '</div>';
	}

	/**
	 * Prints one number with its name and a note. A value that is not known is not printed as a figure: pass an empty value and the
	 * card says that nothing is known.
	 *
	 * @param string $label Name of the number.
	 * @param string $value The number or word; empty when nothing is known.
	 * @param string $note  One sentence under the number; empty for none.
	 * @param string $tone  success, warning, danger or an empty text.
	 */
	public static function metric( string $label, string $value, string $note = '', string $tone = '' ): void {
		$tone = '' === $value ? 'absent' : ( in_array( $tone, self::TONES, true ) ? $tone : '' );

		echo '<div class="magneroseo-metric' . ( '' === $tone ? '' : ' is-' . esc_attr( $tone ) ) . '">';
		echo '<p class="magneroseo-metric-label">' . esc_html( $label ) . '</p>';
		echo '<p class="magneroseo-metric-value">' . esc_html( '' === $value ? __( 'Not known', 'magnero-seo' ) : $value ) . '</p>';

		if ( '' !== $note ) {
			echo '<p class="magneroseo-metric-note">' . esc_html( $note ) . '</p>';
		}

		echo '</div>';
	}

	/**
	 * Opens a table in a wrapper that has a name and takes focus, so that a person who uses the keyboard can scroll it.
	 *
	 * @param string $label   Name of the table, for screen readers.
	 * @param string $id      Element id of the table; empty for none.
	 * @param string $classes Classes of the table.
	 */
	public static function table_open( string $label, string $id = '', string $classes = 'widefat striped magneroseo-table' ): void {
		echo '<div class="magneroseo-table-wrap" role="region" tabindex="0" aria-label="' . esc_attr( $label ) . '"><table class="' . esc_attr( $classes ) . '"' . ( '' === $id ? '' : ' id="' . esc_attr( $id ) . '"' ) . '>';
	}

	/**
	 * Closes the table and its wrapper.
	 */
	public static function table_close(): void {
		echo '</table></div>';
	}

	/**
	 * Prints the tool bar of a list: a filter of the rows that are on the page (the script shows it) and the number of rows shown. The
	 * server decides which rows are on the page; this only narrows them, and it says so.
	 *
	 * @param string $scope       Element id of the table or the container whose rows are filtered.
	 * @param string $placeholder Words in the search box.
	 * @param string $selector    CSS selector of the items below the scope (tbody tr by default).
	 */
	public static function list_tools( string $scope, string $placeholder, string $selector = 'tbody tr' ): void {
		echo '<div class="magneroseo-toolbar" data-magneroseo-filter="' . esc_attr( $scope ) . '" data-magneroseo-filter-items="' . esc_attr( $selector ) . '" hidden>';
		echo '<div class="magneroseo-toolbar-group"><span class="magneroseo-search"><label class="screen-reader-text" for="' . esc_attr( $scope . '-filter' ) . '">' . esc_html( $placeholder ) . '</label>';
		echo '<input type="search" id="' . esc_attr( $scope . '-filter' ) . '" data-magneroseo-filter-search placeholder="' . esc_attr( $placeholder ) . '" autocomplete="off" /></span></div>';
		echo '<p class="magneroseo-result-count magneroseo-toolbar-end" data-magneroseo-filter-count role="status"></p>';
		echo '</div>';
	}

	/**
	 * Opens a dialog or a drawer. It is a card in the flow of the page until the script runs; then it is hidden until a button with
	 * data-magneroseo-open="<id>" opens it. Close it with layer_close().
	 *
	 * @param string $id    Element id.
	 * @param string $title Heading of the layer.
	 * @param string $kind  dialog or drawer.
	 */
	public static function layer_open( string $id, string $title, string $kind = 'dialog' ): void {
		$base = 'drawer' === $kind ? 'magneroseo-drawer' : 'magneroseo-dialog';

		echo '<div class="' . esc_attr( $base ) . '" id="' . esc_attr( $id ) . '" role="group" aria-labelledby="' . esc_attr( $id . '-title' ) . '" data-magneroseo-layer="' . esc_attr( 'drawer' === $kind ? 'drawer' : 'dialog' ) . '">';
		echo '<div class="' . esc_attr( $base ) . '-panel" tabindex="-1"><header class="' . esc_attr( $base ) . '-head"><h3 id="' . esc_attr( $id . '-title' ) . '">' . esc_html( $title ) . '</h3>';
		echo '<button type="button" class="magneroseo-icon-button" data-magneroseo-close aria-label="' . esc_attr__( 'Close', 'magnero-seo' ) . '">×</button></header>';
		echo '<div class="' . esc_attr( $base ) . '-body">';
	}

	/**
	 * Ends the body of a dialog or a drawer and opens its foot (where the buttons go).
	 *
	 * @param string $kind dialog or drawer, the same as layer_open() was given.
	 */
	public static function layer_foot( string $kind = 'dialog' ): void {
		$base = 'drawer' === $kind ? 'magneroseo-drawer' : 'magneroseo-dialog';

		echo '</div><footer class="' . esc_attr( $base ) . '-foot">';
	}

	/**
	 * Closes a dialog or a drawer.
	 *
	 * @param bool $with_foot Whether layer_foot() was called.
	 */
	public static function layer_close( bool $with_foot = false ): void {
		if ( $with_foot ) {
			echo '</footer></div></div>';

			return;
		}

		echo '</div></div></div>';
	}

	/**
	 * Prints a button that opens a dialog or a drawer. Without the script the layer is on the page, so the button is printed hidden: the script shows
	 * it, and only then.
	 *
	 * @param string $target  Element id of the layer.
	 * @param string $label   Words on the button.
	 * @param string $classes Classes of the button.
	 * @param string $name    The full name of the button for screen readers (what it opens), empty for its words alone.
	 */
	public static function layer_button( string $target, string $label, string $classes = 'button button-small', string $name = '' ): void {
		echo '<button type="button" class="' . esc_attr( $classes ) . '" data-magneroseo-open="' . esc_attr( $target ) . '" aria-haspopup="dialog"' . ( '' === $name ? '' : ' aria-label="' . esc_attr( $name ) . '"' ) . ' hidden>' . esc_html( $label ) . '</button>';
	}

	/**
	 * Prints what opens a layer for a person with the script and for one without: a link to the layer where it stands on the page (which the script hides)
	 * and the button that opens it as a layer (which the script shows).
	 *
	 * @param string $target Element id of the layer.
	 * @param string $label  Words of the link and of the button.
	 * @param string $name   The full name for screen readers (what it opens), empty for the words alone.
	 */
	public static function layer_link( string $target, string $label, string $name = '' ): void {
		echo '<a class="magneroseo-link" href="#' . esc_attr( $target ) . '" data-magneroseo-fallback' . ( '' === $name ? '' : ' aria-label="' . esc_attr( $name ) . '"' ) . '>' . esc_html( $label ) . '</a>';
		self::layer_button( $target, $label, 'button button-small', $name );
	}

	/**
	 * Prints the pager of a list that is read a page at a time: first, previous, the numbers around the current page, next and last. A page that does not exist
	 * is not a link.
	 *
	 * @param int     $page  The current page, 1-based.
	 * @param int     $pages The number of pages.
	 * @param Closure $url   Gives the address of a page number.
	 */
	public static function pager( int $page, int $pages, Closure $url ): void {
		if ( $pages < 2 ) {
			return;
		}

		$page  = max( 1, min( $page, $pages ) );
		$shown = array_values( array_unique( array_filter( array( 1, $page - 2, $page - 1, $page, $page + 1, $page + 2, $pages ), static fn ( int $n ): bool => $n >= 1 && $n <= $pages ) ) );
		$last  = 0;

		sort( $shown );

		echo '<nav class="magneroseo-pager" aria-label="' . esc_attr__( 'Pages', 'magnero-seo' ) . '"><ul class="magneroseo-pages">';

		if ( $page > 1 ) {
			echo '<li><a href="' . esc_url( $url( $page - 1 ) ) . '" aria-label="' . esc_attr__( 'Previous page', 'magnero-seo' ) . '">‹</a></li>';
		}

		foreach ( $shown as $number ) {
			if ( $last > 0 && $number > $last + 1 ) {
				echo '<li><span aria-hidden="true">…</span></li>';
			}

			if ( $number === $page ) {
				echo '<li><span aria-current="page">' . esc_html( (string) $number ) . '</span></li>';
			} else {
				echo '<li><a href="' . esc_url( $url( $number ) ) . '" aria-label="' . esc_attr( sprintf( /* translators: %d: page number */ __( 'Page %d', 'magnero-seo' ), $number ) ) . '">' . esc_html( (string) $number ) . '</a></li>';
			}

			$last = $number;
		}

		if ( $page < $pages ) {
			echo '<li><a href="' . esc_url( $url( $page + 1 ) ) . '" aria-label="' . esc_attr__( 'Next page', 'magnero-seo' ) . '">›</a></li>';
		}

		echo '</ul></nav>';
	}

	/**
	 * Prints the bar of template tokens that puts a token into a field (the script shows it; without the script the tokens are read from
	 * the sentence that lists them).
	 *
	 * @param string   $target Element id of the field the tokens go into.
	 * @param string[] $tokens The token names, without braces.
	 */
	public static function token_bar( string $target, array $tokens ): void {
		echo '<p class="magneroseo-tokens magneroseo-actions" data-magneroseo-tokens="' . esc_attr( $target ) . '" hidden><span class="magneroseo-muted">' . esc_html__( 'Add a token:', 'magnero-seo' ) . '</span>';

		foreach ( $tokens as $token ) {
			echo '<button type="button" class="magneroseo-token" data-magneroseo-token="' . esc_attr( '{' . $token . '}' ) . '">' . esc_html( '{' . $token . '}' ) . '</button>';
		}

		echo '</p>';
	}

	/**
	 * Prints an information bubble: a small question mark that shows a sentence (see tip_html()).
	 *
	 * @param string $text  The sentence.
	 * @param string $label What the bubble is about, for screen readers.
	 * @param string $id    The id of the sentence, unique in the page (see tip_html()).
	 */
	public static function tip( string $text, string $label = '', string $id = '' ): void {
		if ( '' === $text ) {
			return;
		}

		[ $id, $label ] = self::tip_names( $label, $id );

		printf( '<span class="magneroseo-tip"><button type="button" class="magneroseo-tip-button" aria-label="%1$s" aria-describedby="%2$s">?</button><span class="magneroseo-tip-bubble" role="tooltip" id="%2$s">%3$s</span></span>', esc_attr( $label ), esc_attr( $id ), esc_html( $text ) );
	}

	/**
	 * The markup of an information bubble, for the side of a heading: a small question mark button that shows the sentence while the pointer is on it or the button has the focus,
	 * and hides it again with Escape. The sentence stays in the page as the description of the button (aria-describedby), so a screen reader reads it with the button. Plain
	 * text only: a sentence with a link stays visible on the screen instead, because a link inside a bubble that shows on hover cannot be reached. Empty text gives no bubble.
	 *
	 * @param string $text  The sentence, plain.
	 * @param string $label What the bubble is about, for screen readers; "More information" when empty.
	 * @param string $id    The id of the sentence, unique in the page: a fixed id keeps the same screen the same markup on every load; empty takes the next one of a counter of the request.
	 */
	public static function tip_html( string $text, string $label = '', string $id = '' ): string {
		if ( '' === $text ) {
			return '';
		}

		[ $id, $label ] = self::tip_names( $label, $id );

		return sprintf( '<span class="magneroseo-tip"><button type="button" class="magneroseo-tip-button" aria-label="%1$s" aria-describedby="%2$s">?</button><span class="magneroseo-tip-bubble" role="tooltip" id="%2$s">%3$s</span></span>', esc_attr( $label ), esc_attr( $id ), esc_html( $text ) );
	}

	/**
	 * The id and the name of the button of an information bubble: the given id, or the next one of the counter of the request; "More information", or "More information:" and the heading.
	 *
	 * @param string $label What the bubble is about; empty for nothing.
	 * @param string $id    The fixed id; empty for the counter.
	 * @return array{0: string, 1: string}
	 */
	private static function tip_names( string $label, string $id ): array {
		return array(
			'' === $id ? 'magneroseo-tip-' . ( ++self::$tips ) : $id,
			'' === $label ? __( 'More information', 'magnero-seo' ) : sprintf( /* translators: %s: name of the heading the bubble is next to */ __( 'More information: %s', 'magnero-seo' ), $label ),
		);
	}

	/**
	 * Prints a block of code that scrolls and takes focus.
	 *
	 * @param string $code  The text, as it is.
	 * @param string $label Name of the block, for screen readers.
	 * @param string $id    Element id; empty for none.
	 */
	public static function code( string $code, string $label, string $id = '' ): void {
		echo '<pre class="magneroseo-code" role="region" tabindex="0" aria-label="' . esc_attr( $label ) . '"' . ( '' === $id ? '' : ' id="' . esc_attr( $id ) . '"' ) . '><code>' . esc_html( $code ) . '</code></pre>';
	}

	/**
	 * Prints the preview of a search result: the address, the title and the description as a search result shows them, with their lengths. What it prints is already
	 * made by the caller from the saved templates; the script makes it again, with the same rules, while a field is typed (data-magneroseo-preview names the context).
	 *
	 * @param string                $url         The address of the page, empty for none.
	 * @param string                $title       The title; empty when the template makes none.
	 * @param string                $description The description; empty when the template makes none.
	 * @param string                $note        One sentence under the preview, about where its values come from.
	 * @param array<string, string> $attributes  Attributes for the script, by name (every name starts with data-magneroseo-).
	 */
	public static function snippet( string $url, string $title, string $description, string $note, array $attributes ): void {
		$empty = __( 'Nothing to show: the template is empty or has no value yet.', 'magnero-seo' );

		echo '<div class="magneroseo-snippet"';

		foreach ( $attributes as $name => $value ) {
			if ( str_starts_with( $name, 'data-magneroseo-' ) ) {
				echo ' ' . esc_attr( $name ) . '="' . esc_attr( $value ) . '"';
			}
		}

		echo '>';
		echo '<p class="magneroseo-snippet-label">' . esc_html__( 'Preview of a search result', 'magnero-seo' ) . '</p>';
		echo '<p class="magneroseo-snippet-url" data-magneroseo-preview-url>' . esc_html( $url ) . '</p>';
		echo '<p class="magneroseo-snippet-title' . ( '' === $title ? ' is-empty' : '' ) . '" data-magneroseo-preview-title>' . esc_html( '' === $title ? $empty : $title ) . '</p>';
		echo '<p class="magneroseo-snippet-description' . ( '' === $description ? ' is-empty' : '' ) . '" data-magneroseo-preview-description>' . esc_html( '' === $description ? $empty : $description ) . '</p>';
		echo '<p class="magneroseo-snippet-meta"><span data-magneroseo-preview-title-length>' . esc_html( sprintf( /* translators: %d: number of characters */ __( '%d characters', 'magnero-seo' ), self::characters( $title ) ) ) . '</span> · <span data-magneroseo-preview-description-length>' . ( '' === $description ? '' : esc_html( sprintf( /* translators: %d: number of characters */ __( '%d characters', 'magnero-seo' ), self::characters( $description ) ) ) ) . '</span></p>';

		if ( '' !== $note ) {
			echo '<p class="description">' . esc_html( $note ) . '</p>';
		}

		echo '</div>';
	}

	/**
	 * Prints the card that shows how a page looks when it is shared: the image (only one that is in the uploads of this site is requested), the site, the title and
	 * the description. The script fills it from the Open Graph fields of the same form, falling back on the search title and description, as the plugin does.
	 *
	 * @param string                $site       The name of the site.
	 * @param array<string, string> $attributes Attributes for the script, by name (every name starts with data-magneroseo-).
	 */
	public static function social_card( string $site, array $attributes ): void {
		$uploads = wp_get_upload_dir();

		echo '<div class="magneroseo-socialcard" data-magneroseo-social data-magneroseo-uploads="' . esc_attr( (string) ( $uploads['baseurl'] ?? '' ) ) . '"';

		foreach ( $attributes as $name => $value ) {
			if ( str_starts_with( $name, 'data-magneroseo-' ) ) {
				echo ' ' . esc_attr( $name ) . '="' . esc_attr( $value ) . '"';
			}
		}

		echo '>';
		echo '<div class="magneroseo-socialcard-image"><img alt="" data-magneroseo-social-image hidden /><span data-magneroseo-social-noimage>' . esc_html__( 'No image from this site', 'magnero-seo' ) . '</span></div>';
		echo '<div class="magneroseo-socialcard-body"><p class="magneroseo-socialcard-site">' . esc_html( $site ) . '</p><p class="magneroseo-socialcard-title" data-magneroseo-social-title></p><p class="magneroseo-socialcard-description" data-magneroseo-social-description></p></div></div>';
	}

	/**
	 * Prints the count of characters under a field (the script fills it while the field is typed in).
	 *
	 * @param string $field Element id of the field.
	 */
	public static function counter( string $field ): void {
		echo '<p class="magneroseo-field-counter" data-magneroseo-counter="' . esc_attr( $field ) . '"></p>';
	}

	/**
	 * The number of characters of a text, as a person counts them.
	 *
	 * @param string $value A text.
	 */
	private static function characters( string $value ): int {
		return function_exists( 'mb_strlen' ) ? (int) mb_strlen( $value, 'UTF-8' ) : strlen( $value );
	}

	/**
	 * Prints the control of a field that holds an image: the picture it stands for, the field itself (a Media Library ID or an address: the one writer of the
	 * value, always on the page, so a form saves without the script) and the buttons that open the media library (the script shows them, and only where the
	 * library is loaded). An ID that is not an image of this site's Media Library is said, never hidden, and an address is shown as a picture only when it is
	 * in the uploads folder of this site (no picture is requested from another host).
	 *
	 * @param string $id       Element id of the field.
	 * @param string $name     Name of the field.
	 * @param string $value    Current value: an attachment ID or an address; empty for none.
	 * @param string $kind     id or url: what the field holds.
	 * @param bool   $disabled Whether the field is disabled (nothing can be chosen, so no button is printed).
	 */
	public static function media_picker( string $id, string $name, string $value, string $kind, bool $disabled = false ): void {
		$thumb = '';
		$word  = __( 'No image chosen.', 'magnero-seo' );
		$bad   = false;

		if ( 'id' === $kind && (int) $value > 0 ) {
			$image = (int) $value;
			$thumb = wp_attachment_is_image( $image ) ? (string) wp_get_attachment_image_url( $image, 'thumbnail' ) : '';
			$bad   = '' === $thumb;

			if ( $bad ) {
				$word = sprintf(
					/* translators: %d: ID of an image that is not in the Media Library */
					__( 'The Media Library has no image with the ID %d. Choose another image or empty the field.', 'magnero-seo' ),
					$image
				);
			} else {
				$word = sprintf(
					/* translators: %d: ID of the image in the Media Library */
					__( 'Image %d from the Media Library.', 'magnero-seo' ),
					$image
				);
			}
		} elseif ( 'url' === $kind && '' !== $value ) {
			$uploads = wp_get_upload_dir();
			$base    = ! empty( $uploads['baseurl'] ) ? trailingslashit( (string) $uploads['baseurl'] ) : '';
			$thumb   = '' !== $base && str_starts_with( $value, $base ) ? $value : '';
			$word    = $value;
		}

		echo '<div class="magneroseo-media' . ( $bad ? ' has-error' : '' ) . '" data-magneroseo-media="' . esc_attr( $id ) . '" data-magneroseo-media-kind="' . esc_attr( 'url' === $kind ? 'url' : 'id' ) . '">';
		echo '<img class="magneroseo-media-thumb" data-magneroseo-media-thumb alt=""' . ( '' === $thumb ? ' hidden' : ' src="' . esc_url( $thumb ) . '"' ) . ' />';
		echo '<div class="magneroseo-media-main">';

		if ( 'url' === $kind ) {
			echo '<input type="url" class="large-text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '"' . ( $disabled ? ' disabled="disabled"' : '' ) . ' />';
		} else {
			echo '<input type="number" class="small-text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (int) $value > 0 ? (string) (int) $value : '' ) . '" min="0" step="1"' . ( $bad ? ' aria-invalid="true"' : '' ) . ( $disabled ? ' disabled="disabled"' : '' ) . ' />';
		}

		echo '<p class="magneroseo-media-label' . ( $bad ? ' is-error' : '' ) . '" data-magneroseo-media-label>' . esc_html( $word ) . '</p>';

		if ( ! $disabled ) {
			echo '<p class="magneroseo-actions"><button type="button" class="button button-small" data-magneroseo-media-pick data-magneroseo-media-ui hidden>' . esc_html( '' === $thumb && ! $bad ? __( 'Choose image', 'magnero-seo' ) : __( 'Change image', 'magnero-seo' ) ) . '</button>';
			echo '<button type="button" class="button button-small" data-magneroseo-media-clear data-magneroseo-media-ui hidden>' . esc_html__( 'Remove image', 'magnero-seo' ) . '</button></p>';
		}

		echo '</div></div>';
	}

	/**
	 * The words of the script of the interface (ui-enhancements.js), translated here.
	 *
	 * @return array<string, string>
	 */
	public static function words(): array {
		return array(
			'close'          => __( 'Close', 'magnero-seo' ),
			'cancel'         => __( 'Cancel', 'magnero-seo' ),
			'confirm'        => __( 'Confirm', 'magnero-seo' ),
			'confirmTitle'   => __( 'Are you sure?', 'magnero-seo' ),
			'tableName'      => __( 'Table', 'magnero-seo' ),
			'codeName'       => __( 'Text', 'magnero-seo' ),
			'selectAll'      => __( 'Select all rows on this page', 'magnero-seo' ),
			'selectRow'      => __( 'Select this row', 'magnero-seo' ),
			'selected'       => /* translators: %d: number of rows that are picked */ __( '%d selected on this page', 'magnero-seo' ),
			'noneSelected'   => __( 'Nothing selected on this page', 'magnero-seo' ),
			'shown'          => /* translators: 1: number of items that match, 2: number of items on the page */ __( '%1$d of %2$d shown on this page', 'magnero-seo' ),
			'nothingMatches' => __( 'Nothing on this page matches.', 'magnero-seo' ),
			'notifications'  => __( 'Notifications', 'magnero-seo' ),
			'fieldInvalid'   => /* translators: %s: name of a field */ __( 'Check this field: %s', 'magnero-seo' ),
			'fieldInvalidAt' => __( 'Check this field.', 'magnero-seo' ),
			'summaryTitle'   => __( 'Some fields need your attention', 'magnero-seo' ),
			'unsaved'        => __( 'You have unsaved changes in this form.', 'magnero-seo' ),
			'saved'          => __( 'Nothing to save in this form.', 'magnero-seo' ),
			'shortcodeBad'   => __( 'Fix the highlighted field to get the shortcode.', 'magnero-seo' ),
			'condTaxonomy'   => __( 'Taxonomy slug', 'magnero-seo' ),
			'condPostType'   => __( 'Post type slug', 'magnero-seo' ),
			'condTermId'     => __( 'Term ID', 'magnero-seo' ),
			'condPostId'     => __( 'Post ID', 'magnero-seo' ),
			'hoursState'     => __( 'State of the day', 'magnero-seo' ),
			'hoursNone'      => __( 'Not stated', 'magnero-seo' ),
			'hoursClosed'    => __( 'Closed', 'magnero-seo' ),
			'hoursAll'       => __( 'Open 24 hours', 'magnero-seo' ),
			'hoursSet'       => __( 'Set hours', 'magnero-seo' ),
			'hoursKeep'      => __( 'Keep the text as written', 'magnero-seo' ),
			'hoursOpens'     => __( 'Opens', 'magnero-seo' ),
			'hoursCloses'    => __( 'Closes', 'magnero-seo' ),
			'hoursAdd'       => __( 'Add an interval', 'magnero-seo' ),
			'hoursRemove'    => __( 'Remove this interval', 'magnero-seo' ),
			'hoursOrder'     => __( 'The opening and the closing time cannot be the same. For a whole day choose "Open 24 hours".', 'magnero-seo' ),
			'hoursOverlap'   => __( 'These hours overlap another interval of the same day.', 'magnero-seo' ),
			'hoursSpill'     => __( 'These hours run past midnight into the next day, which opens before they end.', 'magnero-seo' ),
			'hoursNext'      => __( 'closes the next day', 'magnero-seo' ),
			'hoursUnread'    => __( 'This text could not be read here as hours. Choose a state to replace it, or edit the text.', 'magnero-seo' ),
			'excAdd'         => __( 'Add an exception', 'magnero-seo' ),
			'excDate'        => __( 'Date', 'magnero-seo' ),
			'excState'       => __( 'State', 'magnero-seo' ),
			'excTimes'       => __( 'Hours', 'magnero-seo' ),
			'excNote'        => __( 'Note (optional)', 'magnero-seo' ),
			'excRemove'      => __( 'Remove this exception', 'magnero-seo' ),
			'excNeedDate'    => __( 'Choose the date of this exception.', 'magnero-seo' ),
			'excSpill'       => __( 'The hours of this date overlap those of the date next to it.', 'magnero-seo' ),
			'excUnread'      => __( 'Some lines could not be read here. They are kept as text; edit them below.', 'magnero-seo' ),
			'copied'         => __( 'Copied.', 'magnero-seo' ),
			'copyFailed'     => __( 'Could not copy. Select the text and copy it by hand.', 'magnero-seo' ),
			'mediaTitle'     => __( 'Choose an image', 'magnero-seo' ),
			'mediaUse'       => __( 'Use this image', 'magnero-seo' ),
			'mediaChoose'    => __( 'Choose image', 'magnero-seo' ),
			'mediaChange'    => __( 'Change image', 'magnero-seo' ),
			'mediaRemove'    => __( 'Remove image', 'magnero-seo' ),
			'mediaNone'      => __( 'No image chosen.', 'magnero-seo' ),
			'mediaChosen'    => /* translators: %d: ID of the image in the Media Library */ __( 'Image %d from the Media Library.', 'magnero-seo' ),
			'refreshFailed'  => __( 'The status could not be refreshed. Reload the page to see it.', 'magnero-seo' ),
			'refreshStopped' => __( 'Automatic refresh stopped. Reload the page to see the latest status.', 'magnero-seo' ),
			'refreshed'      => __( 'Status refreshed.', 'magnero-seo' ),
			'length'         => /* translators: %d: number of characters of a title or a description */ __( '%d characters', 'magnero-seo' ),
			'previewEmpty'   => __( 'Nothing to show: the template is empty or has no value yet.', 'magnero-seo' ),
		);
	}
}
