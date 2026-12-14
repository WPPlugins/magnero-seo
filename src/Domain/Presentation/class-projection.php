<?php
/**
 * The public SEO projection of one page.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Presentation;

/**
 * What the head of ONE public page says, as closed typed data and as the HTML of its head tags: the title, the description, the canonical address, the robots directives,
 * the social values and the structured data, each of them only when the module that owns it is on (null otherwise), the scope of what was described and a revision.
 * It is a value: nothing in it is read from a request, a query or a global, and it holds no raw stored document, no secret, no SQL, no private identifier and no
 * private provenance of any value; the values are the ones the shared resolver and the shared graph decided, in the form they take on the page.
 *
 * The public answer (public_array()) has exactly nine keys and nothing else: "html", "title", "description", "canonical", "robots", "social", "schema", "scope" and "revision".
 *
 *  - html: the head tags of the page, in the order of the head (title, robots, description, canonical, Open Graph and Twitter tags, the structured data script), each tag whole
 *    and escaped for its own place; only the tags of the parts that are on. Never a full page and never a raw tag that somebody stored;
 *  - title, description: the plain text of the resolved values (description is an empty text when the page has none); canonical: the address of the canonical link, null when the
 *    page has none (a noindex page); each null as well while the metadata module is off;
 *  - robots: {noindex, nofollow, directives, content}: the two decisions and the directives this product contributes to the one robots tag of the page, and the text of that tag. Core
 *    and other code add their own directives to the same tag when the page is printed (for example max-image-preview), which no projection can know;
 *  - social: {open_graph, twitter}: the closed maps of the Open Graph and Twitter values, only while the social module is on;
 *  - schema: {"@context", "@graph"}: the structured data document that the script of the page carries, only while the schema module is on and the page has a graph;
 *  - scope: {kind, subtype, object_id, page, url, sections}: which page was described, its own address, and for each part whether it is "on", "off", "empty" (on, nothing to say for
 *    this page) or "unavailable" (on, and it could not be written);
 *  - revision: the first twenty characters of the SHA-256 of everything else, in a fixed spelling: it changes when and only when a value of the answer changes.
 *
 * The diagnostics are the fixed notes the resolver made about input it ignored; they are not part of the public answer, only of the answer to an authorized tool.
 */
final class Projection {

	/**
	 * Creates the projection.
	 *
	 * @param string                    $html        The head tags.
	 * @param string|null               $title       The resolved title, null while the metadata module is off.
	 * @param string|null               $description The resolved description, null while the metadata module is off.
	 * @param string|null               $canonical   The canonical address, null for none or while the metadata module is off.
	 * @param array<string, mixed>|null $robots      The robots decisions {noindex, nofollow, directives, content}, null while the metadata module is off.
	 * @param array<string, mixed>|null $social      The social values {open_graph, twitter}, null while the social module is off.
	 * @param array<string, mixed>|null $schema      The structured data {"@context", "@graph"}, null while the schema module is off or the page has none.
	 * @param array<string, mixed>      $scope       What was described {kind, subtype, object_id, page, url, sections, preview}.
	 * @param array<int, string>        $diagnostics The fixed notes of the resolver.
	 *
	 * @phpstan-param list<string> $diagnostics
	 */
	public function __construct(
		public readonly string $html,
		public readonly ?string $title,
		public readonly ?string $description,
		public readonly ?string $canonical,
		public readonly ?array $robots,
		public readonly ?array $social,
		public readonly ?array $schema,
		public readonly array $scope,
		public readonly array $diagnostics = array(),
	) {
	}

	/**
	 * The public answer: the nine keys and nothing else.
	 *
	 * @return array{html: string, title: string|null, description: string|null, canonical: string|null, robots: array<string, mixed>|null, social: array<string, mixed>|null, schema: array<string, mixed>|null, scope: array<string, mixed>, revision: string}
	 */
	public function public_array(): array {
		$body = array(
			'html'        => $this->html,
			'title'       => $this->title,
			'description' => $this->description,
			'canonical'   => $this->canonical,
			'robots'      => $this->robots,
			'social'      => $this->social,
			'schema'      => $this->schema,
			'scope'       => $this->scope,
		);

		return $body + array( 'revision' => $this->revision() );
	}

	/**
	 * The revision: the first twenty characters of the SHA-256 of the answer without it, in a fixed spelling (see canonical_text()).
	 */
	public function revision(): string {
		return substr(
			hash(
				'sha256',
				self::canonical_text(
					array(
						$this->html,
						$this->title,
						$this->description,
						$this->canonical,
						$this->robots,
						$this->social,
						$this->schema,
						$this->scope,
					)
				)
			),
			0,
			20
		);
	}

	/**
	 * A fixed spelling of a value made of null, booleans, whole numbers, texts and arrays: every value carries its type, every text its length and every array its entries in
	 * the order they have, so two different values never share a spelling. Pure.
	 *
	 * @param mixed $value The value.
	 */
	public static function canonical_text( mixed $value ): string {
		if ( null === $value ) {
			return 'n;';
		}

		if ( is_bool( $value ) ) {
			return $value ? 'b1;' : 'b0;';
		}

		if ( is_int( $value ) ) {
			return 'i' . $value . ';';
		}

		if ( is_string( $value ) ) {
			return 's' . strlen( $value ) . ':' . $value . ';';
		}

		if ( ! is_array( $value ) ) {
			return 'x;';
		}

		$text = 'a' . count( $value ) . '{';

		foreach ( $value as $key => $item ) {
			$text .= self::canonical_text( $key ) . self::canonical_text( $item );
		}

		return $text . '}';
	}
}
