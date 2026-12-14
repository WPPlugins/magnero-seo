<?php
/**
 * The user and the site one MCP call was started under.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\MCP;

use Throwable;

/**
 * Two facts, seen twice and found equal when the call began: who is signed in (0 for nobody) and which site is current. A call keeps ONE of these from its first question to its last, and asks holds() before it
 * trusts an answer that an outside callback could have given from somewhere else (a switch of site, a change of the signed-in user).
 *
 * This is an observation of the actor and the site, nothing more. It is not the identity of a database or of a table, it grants nothing (the rights of a positive user are still asked live, every time), it caches no
 * permission and it cannot be told which user or site to expect: capture() only reports what WordPress says now. The class has no code of its own that reads an option, a row, a file or the network, or that adds or runs
 * a hook; it only calls the two WordPress getters. It does NOT promise that those are free of effects: in WordPress the user getter may itself set up the current user (wp_get_current_user, the determine_current_user
 * filter, wp_set_current_user and the set_current_user action), so the first look can do that work earlier than the old code did. A change that is undone before the next look is not seen, a different site with the
 * same number is the same site here, and an effect hidden inside the very last getter after its last returned fact cannot be seen by any number of repeated looks.
 */
final class CallIdentity {

	/**
	 * Keeps the two facts.
	 *
	 * @param int $user The ID of the signed-in user, 0 for nobody.
	 * @param int $blog The ID of the current site.
	 */
	private function __construct( public readonly int $user, public readonly int $blog ) {
	}

	/**
	 * What the call sees now, or null when that cannot be said for sure: a fact that is missing, is not a whole number in range (a user from 0, a site from 1), cannot be read without an error, or is not the same
	 * in two looks one after the other. The error of a failed read is never kept or told.
	 *
	 * @phpstan-impure
	 */
	public static function capture(): ?self {
		$first = self::observe();

		if ( null === $first ) {
			return null;
		}

		$second = self::observe();

		if ( null === $second || $first !== $second ) {
			return null;
		}

		return new self( $first[0], $first[1] );
	}

	/**
	 * Whether the same two facts are seen again now: a whole new capture (two observations that are equal to each other) that equals this one, so a move that shows only in the second observation is a no. A fact that
	 * cannot be read or is malformed is a no, never an error.
	 *
	 * @phpstan-impure
	 */
	public function holds(): bool {
		$now = self::capture();

		return null !== $now && $now->user === $this->user && $now->blog === $this->blog;
	}

	/**
	 * One look at the two facts: the user and the site, as raw whole numbers, or null.
	 *
	 * @return array{0: int, 1: int}|null
	 *
	 * @phpstan-impure
	 */
	private static function observe(): ?array {
		try {
			/** @var mixed $user */
			$user = get_current_user_id();
			/** @var mixed $blog */
			$blog = get_current_blog_id();
		} catch ( Throwable ) {
			return null;
		}

		if ( ! is_int( $user ) || $user < 0 || ! is_int( $blog ) || $blog < 1 ) {
			return null;
		}

		return array( $user, $blog );
	}
}
