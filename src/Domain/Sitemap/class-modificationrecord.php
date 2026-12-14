<?php
/**
 * The derived modification record of one post: the fingerprint of its last meaningful state and when that state was seen.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Sitemap;

use InvalidArgumentException;

/**
 * What the product keeps, per post, so that a sitemap lastmod can move only for a meaningful change: the fingerprint of the
 * last meaningful state that was seen (MeaningfulChange::fingerprint(), a hash: never the text of the post, an SEO value or
 * a secret) and the Unix time at which it was seen to change. It is derived data: whatever is lost, the post and its SEO
 * document are unharmed and the sitemap falls back to the modification time that WordPress keeps for the post.
 *
 * The stored text is one of two exact forms, 128 bytes at most, written by hand and read back by one strict pattern each, so a
 * text that is not exactly one of them (another version, a reordered or padded text, a fraction, a sign, a leading zero, a
 * second key, a damaged one, a recipe this build does not know) is not a record at all, and decoding and encoding again always
 * give the same bytes:
 *
 *  - {"v":1,"h":"<64 lower case hex digits>","t":<seconds>}: the form every record had before the advanced schema, whose hash was
 *    made by the recipe 1 of MeaningfulChange (the recipe is implied). It is read, never written by this build, except to give
 *    back the bytes it was read from;
 *  - {"v":2,"r":<recipe>,"h":"<64 lower case hex digits>","t":<seconds>}: the form of the recipe 2 on, which names the recipe the
 *    hash was made by (a whole number from 2 to MeaningfulChange::VERSION: 2, the form the records of the advanced schema have, 3,
 *    the form of the advanced robots fields, 4, the form of the nodes of the schema templates, and 5, the form of the shop facts that
 *    everything new is written in). The version of the text is not the version of the recipe and is not raised for one: a recipe is a
 *    number inside this form.
 *
 * The hash is a SHA-256 and the time a whole number of seconds from 1 to Lastmod::MAX_TIMESTAMP. A record is therefore always
 * known by the recipe of its hash: a hash can only be compared with a fingerprint of the same recipe.
 *
 * Moving to a new recipe never moves a date by itself. A record of an OLDER recipe (1, 2, 3 or 4) is settled inside the same compare and swap
 * of its row (advance(), reconcile(), propagate()), by the caller handing in the fingerprints of the CURRENT state by the OLD recipes, as the exact
 * evidence map of MeaningfulChange::historical_fingerprints() (keys 1 to 4), or, for a caller that only ever knew the first recipe, as the
 * one unlabelled text of MeaningfulChange::legacy_fingerprint(), which is the evidence of the recipe 1 and never of any other recipe. The
 * callback chooses, from the record that is stored in that very compare and swap, the evidence of THE RECIPE OF THAT RECORD (a record of the recipe
 * 2 is never judged by the recipe 1 text, nor the reverse: the two hashes are of different inputs and a difference of them is no change):
 * when it equals the recorded hash, nothing the old recipe could see has changed, and the record is rewritten in the current form with its
 * stamp untouched; when it differs there was a change nobody announced, and the record is stamped with the time it was seen, exactly as a
 * record of the current recipe would be; when the caller proves a change ($changed, an event that was seen) it is stamped as well; and when
 * no evidence of the recipe of the record is given the old record can not be judged at all and it is left exactly as it is, byte for byte
 * (missing evidence is never inferred from other evidence, and never invents a date). The old recipe is compared on the fields it covers:
 * equality means that those fields have not changed, NOT that everything the current recipe sees is equal, so a state that exists only in
 * the current recipe (the advanced schema digest for the recipe 1, the robots fields for the recipes 1 and 2, the nodes of the schema templates
 * for the recipes 1 to 3, the shop facts for every older recipe, and so their introduction with every field empty) is adopted with the old date
 * at the first event that does not prove a change, never given a date that was not seen; an event that proves a change (the product's own
 * announcement of a schema write, a write of the SEO document whose document before and after differ, robots fields included, a commit of the
 * template library whose nodes for the page differ before and after, a shop event whose facts for the page differ from the ones the record holds)
 * stamps with the clock, or, for the commit of the library, with the time of the commit (propagate()). The evidence
 * is checked as a whole before anything is decided: a map with a key other than 1, 2, 3 or 4, more than four entries, a value that is not a
 * fingerprint, or a recipe 1 value that contradicts the unlabelled text, is refused (false) and nothing is written. A record that is read for
 * the sitemap (lastmod_of()) is valid in either form and is never written by reading.
 *
 * Every function is pure: the time is always an argument (the product's clock is injected where it is read), nothing is
 * read from a setting, a request or a global, and nothing depends on the PHP default timezone. There is no allowance for a
 * future: a stamp later than the clock is not a date that has happened, and it is neither published nor overwritten. The
 * writing functions are the callbacks of one compare-and-swap of the stored text, and make these promises: a record that is
 * not a valid one of this version, or whose stamp is after the clock, is refused (false) and never overwritten (it is somebody
 * else's, newer, damaged or from a clock that ran ahead, and the caller stops); a stamp never moves back (a record is only
 * ever replaced when its stamp is not after the clock, so the new stamp, the clock, is not before it); and null means "nothing
 * to write", so an unchanged state costs no write.
 *
 * What a reader may use: lastmod_of() gives the canonical lastmod of a record that is valid and whose stamp is not after the
 * clock, and null for everything else, so an unreliable record is never published and the caller falls back to the date
 * WordPress keeps. (Two servers whose clocks differ can therefore disagree for the few seconds of the difference: the one
 * that is behind reads the other's fresh record as not yet happened and uses the date WordPress keeps.)
 */
final class ModificationRecord {

	/**
	 * The version of the stored text that is written today (it names the recipe of its hash; the recipes 2, 3, 4 and 5 are all written in it).
	 */
	public const VERSION = 2;

	/**
	 * The version of the stored text of the records that were made before the advanced schema: their recipe is the first one and is not named.
	 */
	public const LEGACY_VERSION = 1;

	/**
	 * The most bytes a stored record may have.
	 */
	public const MAX_BYTES = 128;

	/**
	 * The fixed text of the refusal of a fingerprint, a stamp or a recipe that is not valid.
	 */
	private const INVALID = 'A modification record needs a SHA-256 fingerprint, a stamp from 1 to 253402300799 and a known recipe.';

	/**
	 * Creates the record; use create() or decode().
	 *
	 * @param string $fingerprint The fingerprint of the last meaningful state: 64 lower case hex digits.
	 * @param int    $stamp       When that state was seen to change: Unix seconds, 1 or more.
	 * @param int    $recipe      The recipe of MeaningfulChange the fingerprint was made by: LEGACY_VERSION to MeaningfulChange::VERSION.
	 */
	private function __construct( public readonly string $fingerprint, public readonly int $stamp, public readonly int $recipe ) {
	}

	/**
	 * Makes a record of a fingerprint and a stamp.
	 *
	 * @param string $fingerprint The fingerprint: 64 lower case hex digits.
	 * @param int    $stamp       Unix seconds from 1 to Lastmod::MAX_TIMESTAMP.
	 * @param int    $recipe      The recipe the fingerprint was made by; the current one when omitted.
	 * @return self The record.
	 * @throws InvalidArgumentException When the fingerprint, the stamp or the recipe is not valid.
	 */
	public static function create( string $fingerprint, int $stamp, int $recipe = MeaningfulChange::VERSION ): self {
		if ( ! self::is_fingerprint( $fingerprint ) || $stamp < 1 || $stamp > Lastmod::MAX_TIMESTAMP || $recipe < MeaningfulChange::LEGACY_VERSION || $recipe > MeaningfulChange::VERSION ) {
			$error = new InvalidArgumentException( self::INVALID );

			throw $error;
		}

		return new self( $fingerprint, $stamp, $recipe );
	}

	/**
	 * Reads a stored text strictly.
	 *
	 * @param mixed $raw The stored value, any type.
	 * @return self|null The record, null when the value is not exactly the stored text of a record of this version.
	 */
	public static function decode( mixed $raw ): ?self {
		if ( ! is_string( $raw ) || strlen( $raw ) > self::MAX_BYTES ) {
			return null;
		}

		$parts = array();

		if ( 1 === preg_match( '/\A\{"v":' . self::LEGACY_VERSION . ',"h":"([0-9a-f]{64})","t":([1-9][0-9]{0,11})\}\z/D', $raw, $parts ) ) {
			$stamp = (int) $parts[2];

			return $stamp > Lastmod::MAX_TIMESTAMP ? null : new self( $parts[1], $stamp, MeaningfulChange::LEGACY_VERSION );
		}

		if ( 1 !== preg_match( '/\A\{"v":' . self::VERSION . ',"r":([1-9][0-9]{0,2}),"h":"([0-9a-f]{64})","t":([1-9][0-9]{0,11})\}\z/D', $raw, $parts ) ) {
			return null;
		}

		$recipe = (int) $parts[1];
		$stamp  = (int) $parts[3];

		// The recipe 1 has its own form, and a recipe this build does not know (a number above MeaningfulChange::VERSION) is a newer build's record: neither is read from this form.
		// What is left is the recipes 2, 3, 4 and 5, so a future record is not a record here: it is never adopted, replaced or deleted by this build.
		if ( $recipe <= MeaningfulChange::LEGACY_VERSION || $recipe > MeaningfulChange::VERSION || $stamp > Lastmod::MAX_TIMESTAMP ) {
			return null;
		}

		return new self( $parts[2], $stamp, $recipe );
	}

	/**
	 * The stored text of the record: the form that names no recipe for a record of the first recipe (so that reading and writing back gives the same bytes), the
	 * form that names the recipe for every other.
	 */
	public function encode(): string {
		if ( MeaningfulChange::LEGACY_VERSION === $this->recipe ) {
			return '{"v":' . self::LEGACY_VERSION . ',"h":"' . $this->fingerprint . '","t":' . $this->stamp . '}';
		}

		return '{"v":' . self::VERSION . ',"r":' . $this->recipe . ',"h":"' . $this->fingerprint . '","t":' . $this->stamp . '}';
	}

	/**
	 * The stamp as a canonical sitemap lastmod.
	 */
	public function lastmod(): string {
		return (string) Lastmod::parse( $this->stamp );
	}

	/**
	 * The canonical lastmod of a stored record for a reader, or null when the record cannot be trusted: not a valid record of
	 * this version, or a stamp after the clock. Nothing is written and nothing is repaired.
	 *
	 * @param mixed $raw The stored value, any type.
	 * @param int   $now The clock, Unix seconds.
	 */
	public static function lastmod_of( mixed $raw, int $now ): ?string {
		$record = self::decode( $raw );

		if ( null === $record || $record->stamp > $now ) {
			return null;
		}

		return $record->lastmod();
	}

	/**
	 * The callback of the compare-and-swap that records a meaningful state: the text to store for the exact text that is
	 * stored now.
	 *
	 * With nothing stored the record is created, stamped with the clock. With a record of the current recipe stored, it is
	 * replaced only when the caller knows the state changed ($changed) or the fingerprint is another than the one recorded; the
	 * new stamp is the clock. With a record of an OLDER recipe stored (its hash can not be compared with this fingerprint), see
	 * migrated(): the caller's proof of a change stamps with the clock; otherwise the fingerprint of the current state by THE RECIPE OF
	 * THE STORED RECORD (the evidence of that recipe, chosen here from the exact text that is stored) decides, equal keeps the stamp and
	 * upgrades the record, different stamps with the clock, and no evidence of that recipe leaves the record as it is. A stored text that is
	 * not a valid record, or whose stamp is after the clock, is never replaced.
	 *
	 * @param string|null                  $current     The exact stored text, null when nothing is stored.
	 * @param string                       $fingerprint The fingerprint of the state that was seen, by the current recipe.
	 * @param int                          $now         The clock, Unix seconds.
	 * @param bool                         $changed     Whether the caller has proof that the state differs from the one before the event.
	 * @param string|null                  $legacy      The fingerprint of the SAME state by the FIRST recipe (MeaningfulChange::legacy_fingerprint()), computed from the same post, SEO document and featured image: the evidence of the recipe 1 and of no other recipe (it is never used for a record of the recipe 2); null for none. It stays as it was for the callers that only know the first recipe.
	 * @param array<array-key, mixed>|null $historical  The exact evidence map of the recipes that are no longer current (MeaningfulChange::historical_fingerprints()): at most the keys 1, 2, 3 and 4, each one the fingerprint of the SAME state by that recipe, computed from the same post, SEO document, featured image, schema digest and digest of the template nodes; null or an empty array for none. A key that is missing is no evidence for that recipe (nothing is inferred), and a recipe 1 value that differs from $legacy is a contradiction.
	 * @return string|false|null The text to store; null for nothing to write; false to refuse (the stored text is not this version's to replace, or the arguments, the evidence included, are not valid).
	 */
	public static function advance( ?string $current, string $fingerprint, int $now, bool $changed, ?string $legacy = null, ?array $historical = null ): string|false|null {
		$evidence = self::evidence( $legacy, $historical );

		if ( null === $evidence || ! self::is_fingerprint( $fingerprint ) || $now < 1 || $now > Lastmod::MAX_TIMESTAMP ) {
			return false;
		}

		if ( null === $current ) {
			return self::create( $fingerprint, $now )->encode();
		}

		$stored = self::decode( $current );

		if ( null === $stored || $stored->stamp > $now ) {
			return false;
		}

		if ( MeaningfulChange::VERSION !== $stored->recipe ) {
			return self::migrated( $stored, $fingerprint, $now, $changed, $evidence );
		}

		if ( ! $changed && $stored->fingerprint === $fingerprint ) {
			return null;
		}

		$next = self::create( $fingerprint, $now )->encode();

		return $next === $current ? null : $next;
	}

	/**
	 * What a record that was made by an older recipe becomes. Its hash says nothing about this recipe's fingerprint, so a difference of the two is no change at all; the only
	 * thing that can be compared is the state of now by the recipe that made the record, and that recipe is the one of the record that is stored in this very compare and
	 * swap (this function runs inside the callback, on the exact text the row holds, again when the row changed in between):
	 *
	 *  - the caller proves that the state changed ($changed): stamped with the clock, in the current form;
	 *  - no evidence of the recipe of the record (and no proof of a change): the old record can not be judged, so nothing is written and it keeps being read as it is, byte for
	 *    byte; missing evidence never invents a date on a recipe upgrade, and the evidence of another recipe is never used in its place (the one unlabelled text is the recipe 1
	 *    and is never looked at for a record of the recipe 2);
	 *  - the fingerprint of the state now by the recipe of the record equals the recorded hash: nothing that the old recipe could see has changed since the record was made, so the
	 *    record is rewritten in the current form with the SAME stamp (a date is never invented, and a save that changed nothing moves no date). This is a statement about
	 *    the fields the old recipe covers only: what only the current recipe sees (an advanced schema digest for a record of the recipe 1, the robots fields for a record of
	 *    the recipe 1 or 2, the nodes of the schema templates for a record of the recipe 1, 2 or 3, the shop facts for any) is adopted at this old date, not given a new one, and the first appearance of those, every one of them empty, moves no date;
	 *  - it differs: the state changed since the record was made without an event that was seen, so the record is replaced with the fingerprint and the clock, the time the
	 *    change was seen, exactly as a record of the current recipe would be.
	 *
	 * @param self               $stored      The record that is stored, of an older recipe, valid and not after the clock.
	 * @param string             $fingerprint The fingerprint of the state that was seen, by the current recipe.
	 * @param int                $now         The clock, Unix seconds.
	 * @param bool               $changed     Whether the caller has proof that the state differs from the one before the event.
	 * @param array<int, string> $evidence    The checked evidence (evidence()): the fingerprint of the same state by the recipe of each key, none for a recipe that was not given.
	 * @return string|null The text to store, null for nothing to write.
	 */
	private static function migrated( self $stored, string $fingerprint, int $now, bool $changed, array $evidence ): ?string {
		if ( $changed ) {
			return self::create( $fingerprint, $now )->encode();
		}

		$same = $evidence[ $stored->recipe ] ?? null;

		if ( null === $same ) {
			return null;
		}

		return self::create( $fingerprint, $stored->fingerprint === $same ? $stored->stamp : $now )->encode();
	}

	/**
	 * Checks the evidence a caller handed in about the state by the recipes that are no longer current, and puts it in one shape: the fingerprint of the SAME state by the
	 * recipe of each key. The one unlabelled text is the recipe 1 and nothing else. The map is bounded (at most one entry for each recipe that is kept, only the keys of
	 * MeaningfulChange::HISTORICAL_VERSIONS, whole numbers; a text key such as "1" is a whole number key in PHP already) and every value must be a fingerprint. Two
	 * statements of the same recipe that differ are a contradiction, and nothing is chosen between them. A recipe that is not given stays missing: it is never copied from another one.
	 *
	 * @param string|null                  $legacy     The unlabelled text, the evidence of the recipe 1, null for none.
	 * @param array<array-key, mixed>|null $historical The map by recipe, null for none.
	 * @return array<int, string>|null The evidence by recipe, an empty array for none; null when it is not valid.
	 */
	private static function evidence( ?string $legacy, ?array $historical ): ?array {
		$known = array();

		if ( null !== $legacy ) {
			if ( ! self::is_fingerprint( $legacy ) ) {
				return null;
			}

			$known[ MeaningfulChange::LEGACY_VERSION ] = $legacy;
		}

		if ( null === $historical ) {
			return $known;
		}

		if ( count( $historical ) > count( MeaningfulChange::HISTORICAL_VERSIONS ) ) {
			return null;
		}

		foreach ( $historical as $recipe => $hash ) {
			if ( ! is_int( $recipe ) || ! in_array( $recipe, MeaningfulChange::HISTORICAL_VERSIONS, true ) || ! is_string( $hash ) || ! self::is_fingerprint( $hash ) ) {
				return null;
			}

			if ( isset( $known[ $recipe ] ) && $known[ $recipe ] !== $hash ) {
				return null;
			}

			$known[ $recipe ] = $hash;
		}

		return $known;
	}

	/**
	 * The callback of the compare-and-swap that pins a known date to a post that has no record yet: when a save changed
	 * nothing meaningful, the date the sitemap showed before it is kept as the stamp, so the later change of the date that
	 * WordPress keeps for the post cannot move the lastmod. Whatever is stored is left as it is.
	 *
	 * @param string|null $current     The exact stored text, null when nothing is stored.
	 * @param string      $fingerprint The fingerprint of the state that was seen.
	 * @param int         $stamp       The date to pin, Unix seconds.
	 * @param int         $now         The clock, Unix seconds.
	 * @return string|false|null The text to store (only when nothing is stored); null to leave what is stored; false to refuse arguments that are not valid or a date after the clock.
	 */
	public static function adopt( ?string $current, string $fingerprint, int $stamp, int $now ): string|false|null {
		if ( null !== $current ) {
			return null;
		}

		if ( ! self::is_fingerprint( $fingerprint ) || $now < 1 || $now > Lastmod::MAX_TIMESTAMP || $stamp < 1 || $stamp > $now ) {
			return false;
		}

		return self::create( $fingerprint, $stamp )->encode();
	}

	/**
	 * The callback of the compare-and-swap for a save that changed nothing meaningful between the post before the save and
	 * the post after it, decided on the exact text that is stored now:
	 *
	 *  - nothing stored: the date the sitemap showed before the save is pinned (adopt()), when there is one; with no date
	 *    there is nothing to write and no date is invented;
	 *  - a record that holds the fingerprint of the state: nothing to write;
	 *  - a record that holds another fingerprint: the state changed since the record was made, without an event that was
	 *    seen (the product was not running, or the change did not announce itself), so the record is replaced with the
	 *    fingerprint of the state and the clock, which is the time the change was seen (advance());
	 *  - a record of an OLDER recipe (its hash is not comparable with this fingerprint): judged by THAT recipe (migrated()), with the evidence of the recipe of the record that is
	 *    stored now. The fingerprint of the state now by the old recipe equal to the recorded hash means nothing it could see has changed: the record takes the current form and
	 *    keeps its date, so adding a recipe moves no date; a different one is a change that was seen late and is stamped with the clock; no evidence of the recipe of the record
	 *    leaves the record as it is, byte for byte;
	 *  - a stored text that is not this version's to replace, or whose stamp is after the clock: refused, left as it is.
	 *
	 * @param string|null                  $current     The exact stored text, null when nothing is stored.
	 * @param string                       $fingerprint The fingerprint of the state, the same before and after the save.
	 * @param int|null                     $pin         The date to pin when nothing is stored (Unix seconds), null for none.
	 * @param int                          $now         The clock, Unix seconds.
	 * @param string|null                  $legacy      The fingerprint of the same state by the first recipe (MeaningfulChange::legacy_fingerprint()), the evidence of the recipe 1 only; null for none.
	 * @param array<array-key, mixed>|null $historical  The exact evidence map of the recipes that are no longer current, keys 1 to 4 (see advance()); null for none.
	 * @return string|false|null The text to store; null for nothing to write; false to refuse (also invalid evidence, which is checked whenever a record is stored: with nothing stored the evidence is not used).
	 */
	public static function reconcile( ?string $current, string $fingerprint, ?int $pin, int $now, ?string $legacy = null, ?array $historical = null ): string|false|null {
		if ( null === $current ) {
			return null === $pin ? null : self::adopt( null, $fingerprint, $pin, $now );
		}

		return self::advance( $current, $fingerprint, $now, false, $legacy, $historical );
	}

	/**
	 * The callback of the compare-and-swap that records the effect of a commit of the schema template library on one post: the text to store for the exact text that is stored
	 * now. The date of such a change is the time of the commit ($at), not the time the post is looked at, so the work can be done late, in parts, and again after a crash, and
	 * always gives the same text: the stamp is a function of the arguments and the stored text, a second run finds the fingerprint it wrote and answers null, and a date never
	 * moves back (the new stamp is the later of $at and the stored one) nor into the future (an $at after the clock is the clock).
	 *
	 * $proof says that the caller compared the template nodes of the page before and after the commit and they differ. Decided on the record found:
	 *
	 *  - nothing stored: with proof the record is created with the later of $at and $floor (the date the sitemap shows for a post without a record, the modification time WordPress
	 *    keeps: a record must never show an earlier date than the one it replaces), capped at the clock; without proof nothing is written and nothing is invented;
	 *  - a stored text that is not a valid record, or whose stamp is after the clock: refused (false), never replaced;
	 *  - a record of the current recipe: the same fingerprint is nothing to write (whatever the proof, the work was done); another fingerprint with proof is stamped with the later of
	 *    $at and the stored stamp, and without proof it is a change that was not seen when it happened and is stamped with the clock, as advance() does;
	 *  - a record of an older recipe, without proof: judged by that recipe exactly as advance() does (migrated()): equal evidence upgrades the record and keeps its date, different
	 *    evidence stamps with the clock, no evidence leaves the record as it is; with proof: the later of $at and the stored stamp, unless the evidence of the recipe of the record
	 *    says that something its recipe covers changed too, which was seen only now and is stamped with the clock.
	 *
	 * @param string|null                  $current     The exact stored text, null when nothing is stored.
	 * @param string                       $fingerprint The fingerprint of the state of the page now, by the current recipe, the template nodes under the live library included.
	 * @param int                          $at          The time of the commit that changed the nodes, Unix seconds, 1 or more.
	 * @param int                          $now         The clock, Unix seconds.
	 * @param bool                         $proof       Whether the template nodes of the page differ before and after the commit.
	 * @param array<array-key, mixed>|null $historical  The exact evidence map of the recipes that are no longer current (see advance()); null for none.
	 * @param int|null                     $floor       The date the sitemap shows for the post without a record, Unix seconds; null for none.
	 * @return string|false|null The text to store; null for nothing to write; false to refuse (the stored text is not this version's to replace, or the arguments are not valid).
	 */
	public static function propagate( ?string $current, string $fingerprint, int $at, int $now, bool $proof, ?array $historical = null, ?int $floor = null ): string|false|null {
		$evidence = self::evidence( null, $historical );

		if ( null === $evidence || ! self::is_fingerprint( $fingerprint ) || $now < 1 || $now > Lastmod::MAX_TIMESTAMP || $at < 1 || ( null !== $floor && $floor < 0 ) ) {
			return false;
		}

		$at = min( $at, $now );

		if ( null === $current ) {
			return $proof ? self::create( $fingerprint, min( $now, max( $at, $floor ?? 0 ) ) )->encode() : null;
		}

		$stored = self::decode( $current );

		if ( null === $stored || $stored->stamp > $now ) {
			return false;
		}

		if ( MeaningfulChange::VERSION !== $stored->recipe ) {
			if ( ! $proof ) {
				return self::migrated( $stored, $fingerprint, $now, false, $evidence );
			}

			$same = $evidence[ $stored->recipe ] ?? null;
			$next = self::create( $fingerprint, null !== $same && $stored->fingerprint !== $same ? $now : max( $at, $stored->stamp ) )->encode();

			return $next === $current ? null : $next;
		}

		if ( $stored->fingerprint === $fingerprint ) {
			return null;
		}

		$next = self::create( $fingerprint, $proof ? max( $at, $stored->stamp ) : $now )->encode();

		return $next === $current ? null : $next;
	}

	/**
	 * Whether a text is a fingerprint: 64 lower case hexadecimal digits.
	 *
	 * @param string $value The candidate.
	 */
	private static function is_fingerprint( string $value ): bool {
		return 1 === preg_match( '/\A[0-9a-f]{64}\z/D', $value );
	}
}
