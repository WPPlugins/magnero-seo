<?php
/**
 * The definition of the tool that approves one reviewed batch of AI drafts.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\MCP;

use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Domain\AI\Limits;

/**
 * Definition only (see Tool). It is registered once, in AiSpec::tools() and so in the Catalog; the AI handler (the branch of "ai-drafts-approve") calls the batch approval of the one portability graph behind it, and answers
 * "unavailable" on a site where that facade is not wired.
 *
 * What the answer counts: "processed" (the audited count of the call) is the number of result rows THIS call recorded for certain. A repeat of a finished approval reads the journal back and records nothing, so it is 0
 * although the receipt still says how many drafts were applied or already unchanged. A failed or busy call carries a closed receipt (written, stored, operation, warnings, processed and the counters done = applied, skipped = unchanged, wait = pending, unsettled =
 * uncertain), never a journal, a value or a text.
 *
 * What the tool will be: the explicit approval of exactly the selection that was reviewed (the draft numbers and the digest of each), run as one operation. For
 * every draft the current ownership and the current right on its post are checked again at the time of the call. A call that is cut off is repeated with the
 * same operation. It makes no call to the provider and spends no token.
 *
 * What it does not promise: it does not promise that a failure rolls everything back (it is not all-or-nothing).
 *
 * The schema checks the shape only. A draft number that appears twice is refused at run time by MagneroSEO\Domain\AI\BatchApproval::from_input(); no schema keyword is added for it.
 */
final class AiBatchSpec {

	/**
	 * The largest draft number a tool takes.
	 */
	private const MAX_DRAFT = 2147483647;

	/** The original group selection, read without changing an operation or sending content. */
	public static function recovery_tool(): Tool {
		return new Tool(
			'ai-drafts-recovery',
			Tool::FAMILY_AI,
			Tool::MODE_READ,
			'Read the original AI approval group',
			'Reads the complete original draft identifiers and digests for an approval operation. Every draft and current object permission is checked again; an unreadable or changed member closes the whole read. Nothing is written, claimed, resumed or sent to a provider. Review each draft with ai-draft before explicitly approving the same whole selection with ai-drafts-approve and confirm:true.',
			Schema::object(
				array(
					'operation_id' => array(
						'type'        => 'string',
						'pattern'     => '^[0-9a-f]{32}$',
						'minLength'   => 32,
						'maxLength'   => 32,
						'description' => 'The approval operation identifier reported by a draft or an interrupted approval.',
					),
				),
				array( 'operation_id' )
			),
			Permission::CONTENT
		);
	}

	/**
	 * The tool that approves a reviewed batch.
	 */
	public static function tool(): Tool {
		return new Tool(
			'ai-drafts-approve',
			Tool::FAMILY_AI,
			Tool::MODE_WRITE,
			'Approve a reviewed batch of AI drafts',
			'The explicit approval of the same selection that was reviewed: up to ' . Limits::BATCH_ITEMS . ' drafts, each with the digest ai-draft returned, run as one operation. It needs confirm:true, which must be given only when the person who asked has read the selection and agreed. For every draft the current ownership of the draft and the current right on its post are checked again when the call is made. A call that is cut off is repeated with the same operation. It sends nothing to the provider, makes no call to it and spends no token. It does not promise that everything is undone when one write fails (it is not all-or-nothing). The count of a call is the number of results that call recorded: a repeat of a finished approval counts 0 although their applied/unchanged totals remain. An unchanged suggestion stays in the original operation and is checked without writing its content; the result distinguishes applied and unchanged drafts. A failed or busy answer carries a small receipt (written, stored, operation, processed and counts: done is the applied drafts, skipped the unchanged ones, wait the pending ones, unsettled the uncertain ones).',
			Schema::object(
				array(
					'items'   => Schema::array_of(
						Schema::object(
							array(
								'draft'  => Schema::whole( 1, self::MAX_DRAFT, 'The number of the draft.' ),
								'digest' => array(
									'type'        => 'string',
									'pattern'     => '^[0-9a-f]{64}$',
									'description' => 'The digest of that draft that ai-draft returned, 64 lower case hexadecimal characters.',
								),
							),
							array( 'draft', 'digest' )
						),
						Limits::BATCH_ITEMS,
						'The drafts of the reviewed selection.',
						1
					),
					'confirm' => Schema::confirm( 'Confirms that exactly this reviewed selection is approved.' ),
				),
				array( 'items', 'confirm' )
			),
			Permission::CONTENT,
			null,
			null,
			false,
			true
		);
	}
}
