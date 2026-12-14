<?php
/**
 * The claim token of a batch: the proof, stored on a row, of which batch holds the post.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis\LinkEditing;

/**
 * A claim is forty-eight lower-case hex digits. The token of a batch that writes is the sixteen digits of the run it was started for followed by thirty-two random digits
 * (128 bits): the run in front names the operation's run the batch belongs to, the random digits can not be guessed or met by chance. The token of a recovery (which writes
 * nothing through the fence) is forty-eight random digits. Nothing else may stand on a row.
 */
final class Claim {

	public const LENGTH = 48;

	/**
	 * The token of a batch of a run.
	 *
	 * @param string $run The run token (sixteen hex digits).
	 */
	public static function for_run( string $run ): string {
		return $run . bin2hex( random_bytes( 16 ) );
	}

	/**
	 * The token of a recovery, which belongs to no run.
	 */
	public static function detached(): string {
		return bin2hex( random_bytes( 24 ) );
	}

	/**
	 * Whether a stored value is exactly a claim token.
	 *
	 * @param string $claim The value.
	 */
	public static function is_valid( string $claim ): bool {
		return 1 === preg_match( '/^[0-9a-f]{48}$/D', $claim );
	}

	/**
	 * Whether a claim token was made for a run (its first sixteen digits are the run).
	 *
	 * @param string $claim The claim.
	 * @param string $run   The run token.
	 */
	public static function belongs_to( string $claim, string $run ): bool {
		return 1 === preg_match( '/^[0-9a-f]{16}$/D', $run ) && self::is_valid( $claim ) && str_starts_with( $claim, $run );
	}
}
