<?php
/**
 * The explicit organization or person that owns the site, as one pure value.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Schema;

use MagneroSEO\Domain\Text;
use MagneroSEO\Domain\Url;

/**
 * One immutable value for the owner of the site: an Organization or a Person that was chosen on purpose, with a public name
 * that was typed on purpose and the home URL of the site. It is the input of the site owner node of the schema graph and of the
 * "publisher" references of the WebSite and of a BlogPosting; nothing else of the product depends on it.
 *
 * What it is: a pure, stateless value. The only way to get one is the factory from_values(); the constructor is private and
 * every property is read only, so a value cannot be changed or filled with something else afterwards. The factory reads no
 * setting, option, request, user, clock, environment or global, performs no I/O, adds no hook, keeps nothing between calls
 * and calls no method of what it receives: the three values are only looked at with type checks, so an object (a Stringable,
 * JsonSerializable, Countable or magic-call one, a closure or a callable array included) is never converted, counted,
 * iterated or called. Every result is built fresh.
 *
 * What it is not: it is not the author of any post. The owner of the site is never the author of an article, and nothing
 * here looks anybody up: no user, login, e-mail address, biography, site title or tagline is read or guessed as a name, and
 * nothing falls back to one, but for the one explicit door of from_values_or_site_name(): an Organization without a name takes the site title the caller hands over
 * (an organisation site is named after the site; a Person never is). Whatever the caller does not give explicitly stays absent. It is no logo, no social profile
 * and no contact point, and it promises no rich result or knowledge panel in any search engine; this is the data of one node
 * and not a claim that WordPress, a setting or the HTTP output uses it yet.
 *
 * The contract of from_values( $type, $name, $home_url ), in the order it is applied:
 *  - Closed: a type of null or the string "none" means that the owner is off. The result is {"entity": null, "diagnostics": []}
 *    and nothing is reported and nothing else is looked at: the name and the URL are not read, so a broken name next to a
 *    closed type says nothing.
 *  - Type: only the exact strings "Organization" and "Person" select an owner. Anything else (another spelling or letter case,
 *    padding, an empty string, a number, a boolean, an array, an object) gives no entity and the one code "invalid_type", and
 *    the name and the URL are not looked at. Nothing is converted.
 *  - Name: an explicit public preference, so it is never taken from anywhere else. It must be a string of valid UTF-8 and at
 *    most 8,192 bytes (measured before anything is normalised, so no cost grows with a huge value), is normalised once with
 *    the shared Text::from_html() (no markup, no control characters, entities decoded, single spaces), must not be empty
 *    after that, must still be at most 8,192 bytes, and must be stable: a name that a second Text::from_html() would change
 *    (for example the double encoded "&amp;amp;") is refused, because the shared GraphValidator normalises every name once
 *    more and would print another spelling than the one checked here. It is kept whole and never cut; "0", Turkish and any
 *    other Unicode text are text. Invalid UTF-8 is refused and never repaired, because a repaired name is a name nobody
 *    typed. Unlike the automatic public display name of an author (ArticleAuthor), the name of the owner is allowed to hold an
 *    "@": an explicit company name or address-like brand is the owner's own choice, and the product's rule against
 *    publishing an e-mail address by accident is about names it takes from a WordPress user, which this never does.
 *    A refusal gives the one code "invalid_name".
 *  - URL: the home URL of the site, accepted by the shared Url::sanitize() (absolute http(s), no credentials, at most 2,047
 *    characters, no control or markup characters) and kept in its trimmed spelling; a refusal, or an identifier that would not
 *    pass the same rules, gives the one code "invalid_url".
 *  - A name and a URL that are both refused give both codes, name first. Any refusal gives no entity.
 *
 * Identity: the "@id" is Identity::from_url( the accepted home URL, "owner" ): the home URL without its fragment, then
 * "#magneroseo-owner". It does not depend on the type or the name, so changing one of them keeps the identifier and the nodes
 * that already refer to it; the identifiers of the WebSite ("site"), the WebPage ("page") and the BlogPosting ("article")
 * are other keys of the same function and are not touched. No other "@id" can be given: node() takes no argument.
 *
 * Output: node() is a fresh plain array with exactly "@id", "@type" ("Organization" or "Person"), "name" and "url" in that
 * order, and nothing else (no logo, no description, no same-as profile). The shared GraphValidator has the last word on it.
 * The diagnostics are fixed codes that hold nothing of the input: no name, URL, identifier, type text or exception.
 */
final class SiteEntity {

	/**
	 * The type of an organization owner.
	 */
	public const ORGANIZATION = 'Organization';

	/**
	 * The type of a person owner.
	 */
	public const PERSON = 'Person';

	/**
	 * The type string that switches the owner off, like null.
	 */
	public const NONE = 'none';

	/**
	 * The stable key of the identifier of the owner node.
	 */
	public const OWNER_KEY = 'owner';

	/**
	 * Longest name in bytes, before and after the normalisation; the bound of the shared validator's text.
	 */
	public const MAX_NAME_BYTES = 8192;

	/**
	 * The diagnostic of a type that is neither closed nor exactly "Organization" or "Person".
	 */
	public const INVALID_TYPE = 'invalid_type';

	/**
	 * The diagnostic of a name that is refused.
	 */
	public const INVALID_NAME = 'invalid_name';

	/**
	 * The diagnostic of a home URL that is refused.
	 */
	public const INVALID_URL = 'invalid_url';

	/**
	 * Creates the value from parts the factory already accepted.
	 *
	 * @param string $type The accepted type, "Organization" or "Person".
	 * @param string $name The accepted plain name.
	 * @param string $url  The accepted home URL.
	 * @param string $id   The identifier of the owner node.
	 */
	private function __construct(
		private readonly string $type,
		private readonly string $name,
		private readonly string $url,
		private readonly string $id
	) {
	}

	/**
	 * The owner of the site like from_values(), with one explicit fallback: an Organization whose name is empty (nothing was typed, or nothing but blanks or markup) takes the name the caller
	 * gives as the fallback (the title of the site, which an organisation site is named after). A Person never does (a person is not named after the site), and a name that was typed
	 * and is refused stays refused: it is never replaced. The caller reads the fallback; nothing is looked up here.
	 *
	 * @param mixed  $type          As in from_values().
	 * @param mixed  $name          As in from_values().
	 * @param mixed  $home_url      As in from_values().
	 * @param string $fallback_name The plain name used for an Organization without a name; empty for no fallback.
	 * @return array{entity: SiteEntity|null, diagnostics: string[]}
	 */
	public static function from_values_or_site_name( mixed $type, mixed $name, mixed $home_url, string $fallback_name ): array {
		if ( self::ORGANIZATION === $type && '' !== $fallback_name && is_string( $name ) && mb_check_encoding( $name, 'UTF-8' ) && '' === Text::from_html( $name ) ) {
			$name = $fallback_name;
		}

		return self::from_values( $type, $name, $home_url );
	}

	/**
	 * The owner of the site from the three values the caller chose, or no owner.
	 *
	 * @param mixed $type     Null or "none" for no owner, "Organization" or "Person" for an owner; anything else is refused.
	 * @param mixed $name     The explicit public name of the owner; not read for a closed type.
	 * @param mixed $home_url The home URL of the site; not read for a closed type.
	 * @return array{entity: SiteEntity|null, diagnostics: string[]} The entity and no notes for an accepted owner, no entity and no notes for a closed one, no entity and the fixed codes of what was refused otherwise.
	 */
	public static function from_values( mixed $type, mixed $name, mixed $home_url ): array {
		if ( null === $type || self::NONE === $type ) {
			return self::result( null, array() );
		}

		if ( self::ORGANIZATION !== $type && self::PERSON !== $type ) {
			return self::result( null, array( self::INVALID_TYPE ) );
		}

		$plain = self::plain_name( $name );
		$url   = Url::sanitize( $home_url );
		$id    = null === $url ? null : Identity::from_url( $url, self::OWNER_KEY );
		$notes = array();

		if ( null === $plain ) {
			$notes[] = self::INVALID_NAME;
		}

		if ( null === $id ) {
			$notes[] = self::INVALID_URL;
		}

		if ( null === $plain || null === $url || null === $id ) {
			return self::result( null, $notes );
		}

		return self::result( new self( $type, $plain, $url, $id ), array() );
	}

	/**
	 * The "@type" of the owner node: "Organization" or "Person".
	 */
	public function type(): string {
		return $this->type;
	}

	/**
	 * The accepted plain name of the owner.
	 */
	public function name(): string {
		return $this->name;
	}

	/**
	 * The accepted home URL of the site, in its trimmed spelling.
	 */
	public function url(): string {
		return $this->url;
	}

	/**
	 * The "@id" of the owner node: the home URL without its fragment and "#magneroseo-owner".
	 */
	public function id(): string {
		return $this->id;
	}

	/**
	 * The candidate node of the owner: a fresh plain array with "@id", "@type", "name" and "url" and nothing else.
	 *
	 * @return array{'@id': string, '@type': string, name: string, url: string}
	 */
	public function node(): array {
		return array(
			'@id'   => $this->id,
			'@type' => $this->type,
			'name'  => $this->name,
			'url'   => $this->url,
		);
	}

	/**
	 * The accepted plain name, or null.
	 *
	 * @param mixed $name The supplied name, any type.
	 */
	private static function plain_name( mixed $name ): ?string {
		if ( ! is_string( $name ) || strlen( $name ) > self::MAX_NAME_BYTES || ! mb_check_encoding( $name, 'UTF-8' ) ) {
			return null;
		}

		$plain = Text::from_html( $name );

		if ( '' === $plain || strlen( $plain ) > self::MAX_NAME_BYTES ) {
			return null;
		}

		return Text::from_html( $plain ) === $plain ? $plain : null;
	}

	/**
	 * The result of the factory.
	 *
	 * @param SiteEntity|null $entity      The accepted owner, or null.
	 * @param string[]        $diagnostics The fixed codes of what was refused.
	 * @return array{entity: SiteEntity|null, diagnostics: string[]}
	 */
	private static function result( ?SiteEntity $entity, array $diagnostics ): array {
		return array(
			'entity'      => $entity,
			'diagnostics' => $diagnostics,
		);
	}
}
