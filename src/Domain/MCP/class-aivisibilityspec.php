<?php
/**
 * The tools of the llms.txt guide and the brand sampling.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\MCP;

use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Domain\AIVisibility\Group;
use MagneroSEO\Domain\AIVisibility\Limits;

/**
 * Definitions only (see Tool). The settings decide what a site names to machines and what may leave it (a sample sends a prompt to a provider and spends tokens of the same budget as every AI call), so every tool needs
 * the connections permission, which only an administrator holds and no role policy can delegate; the MCP server's own switches and the write switch come first, exactly as for every other tool. The family has its own handler and
 * services: it is not part of any other family, whose services it never touches (the sampling shares the key, the budget and the model of the AI family only through its gateway).
 *
 * What no tool does:
 *
 *  - write a file: the guide is virtual and nothing is written to the web root; a physical llms.txt there would be answered by the web server before WordPress, and the tools only report whether one was found (present,
 *    absent or unknown, and never a claim that the virtual guide is being served);
 *  - name a page that is not public in the guide: the guide is made at every request from what is public now, through the shared indexing decision (a draft, a private or protected page, a noindex page, a page whose
 *    canonical is elsewhere, a site that asks not to be indexed and a home address with a path name nothing), and a guide that cannot be made has no text and a state word, never a half guide or a healthy empty one;
 *  - claim a visibility effect: Google Search does not need llms.txt and it has no effect on ranking or visibility there, and no system is promised to read it;
 *  - send a prompt by itself or take a prompt that is not stored: a sample is ONE prompt that an administrator wrote, previewed as exact text and sent only with confirm:true and the digest and worst-case ceiling of
 *    that preview, once per consent. A sample is one answer of one model to one prompt at one time on a model with no web search: it is not search visibility, not a Google position and not a trend, a brand word that occurs is
 *    not a recommendation, and addresses in an answer are what the model reported, unverified and never fetched;
 *  - take or return a key, a request body, a header, an address of a server or a model: they belong to the AI family.
 *
 * Its family word is "ai-visibility": the composition adds it to the families of the catalog (Tool::FAMILY_AI_VISIBILITY and the list of the screen) when it wires the family.
 */
final class AiVisibilitySpec {

	/**
	 * The family of these tools.
	 */
	public const FAMILY = 'ai-visibility';

	/**
	 * The tools of the llms.txt guide and the brand sampling.
	 *
	 * @return list<Tool>
	 */
	public static function tools(): array {
		$perm     = Permission::CONNECTIONS;
		$settings = array( 'expected_revision' => Schema::counter( 'The revision of the AI visibility settings that ai-visibility-status returned.' ) );
		$digest   = array(
			'type'        => 'string',
			'pattern'     => '^[0-9a-f]{64}$',
			'description' => 'The digest the preview returned, 64 lower case hexadecimal characters.',
		);
		$group    = Schema::object(
			array(
				'title' => Schema::text( Limits::GROUP_TITLE, 'The name of the group, plain text.', 1 ),
				'kind'  => Schema::choice( array( Group::IDS, Group::TYPE ), 'ids: exactly the listed posts, in the order of the list. type: the first pages of one post type by identifier.' ),
				'ids'   => Schema::array_of( Schema::id( 'The ID of a post.' ), Limits::GROUP_IDS, 'The posts of an ids group (no repeat).', 0, true ),
				'type'  => Schema::text( 32, 'The post type of a type group.' ),
				'limit' => Schema::whole( 1, Limits::GROUP_ITEMS, 'The most pages of a type group.' ),
			),
			array( 'title', 'kind' ),
			'One group of the guide.'
		);

		return array(
			new Tool( 'ai-visibility-status', self::FAMILY, Tool::MODE_READ, 'Read the AI visibility settings', 'Reads the state of the llms.txt guide and the brand sampling: the module switch and the revision every change must carry, the guide (its switch, whether it is ready, its title, summary and groups, its address at the root of the site, whether a physical llms.txt was found and a fixed note that no served guide is claimed, and what Google says about the file), the sampling choices (brand names, prompts, ceiling of an answer, days kept, how many samples are kept and what a sample is and is not) and every limit the code enforces. Sends nothing, builds no guide and calls no model. Administrators only.', Schema::object(), $perm ),
			new Tool( 'llms-preview', self::FAMILY, Tool::MODE_READ, 'Preview the llms.txt guide', 'Builds the guide exactly as the endpoint would serve it right now, from what is public now, and returns its state (ok, disabled, site_private, subpath_home, no_content, over_budget, scan_limit or unreadable), its text (empty unless the state is ok), its size, how many entries and sections it has, whether a group could not be completed inside its scan window, whether a physical llms.txt was found and the address. It reads stored pages through the shared bounded readers and the shared indexing decision, writes nothing and calls no other server. Administrators only.', Schema::object(), $perm ),
			new Tool(
				'llms-configure',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Change the llms.txt guide',
				'Changes the module switch, the switch of the guide, its title and plain summary (an empty text means the name of the site and no summary) and its groups (an empty list takes them all away) (give at least one). Everything is off and empty until set; a guide that is on with no group serves nothing. At most ' . Limits::GROUPS_MAX . ' groups, each an explicit list of at most ' . Limits::GROUP_IDS . ' posts or one post type with at most ' . Limits::GROUP_ITEMS . ' pages, ' . Limits::TOTAL_ENTRIES . ' entries in all. A text that is not plain, is too long or holds an angle bracket is refused, never cut. Nothing is written to the web root. Administrators only.',
				Schema::object(
					$settings + array(
						'enabled'      => Schema::flag( 'True switches the AI visibility module on, false off.' ),
						'llms_enabled' => Schema::flag( 'True switches the llms.txt guide on, false off.' ),
						'title'        => Schema::text( Limits::TITLE_CHARS, 'The title of the guide; empty for the name of the site.' ),
						'summary'      => Schema::text( Limits::SUMMARY_CHARS, 'The plain summary of the guide; empty for none.' ),
						'groups'       => Schema::array_of( $group, Limits::GROUPS_MAX, 'The groups of the guide, in order.' ),
					),
					array( 'expected_revision' )
				),
				$perm
			),
			new Tool(
				'brand-sampling-configure',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Change the brand sampling choices',
				'Changes the brand names to look for (at most ' . Limits::BRANDS_MAX . '), the prompts (at most ' . Limits::PROMPTS_MAX . ' texts of at most ' . Limits::PROMPT_CHARS . ' characters; a prompt whose text is the same keeps its number), the ceiling of the tokens of an answer and the days a sample is kept (give at least one). Nothing is sent by this call. Administrators only.',
				Schema::object(
					$settings + array(
						'brands'     => Schema::array_of( Schema::text( Limits::BRAND_CHARS, 'A brand name.', 1 ), Limits::BRANDS_MAX, 'The brand names.', 0, true ),
						'prompts'    => Schema::array_of( Schema::text( Limits::PROMPT_CHARS, 'The text of a prompt.', 1 ), Limits::PROMPTS_MAX, 'The prompts.', 0, true ),
						'max_tokens' => Schema::whole( Limits::TOKENS_MIN, Limits::TOKENS_MAX, 'The most tokens an answer may have.' ),
						'retention'  => Schema::whole( Limits::RETENTION_MIN, Limits::RETENTION_MAX, 'The days a sample is kept.' ),
					),
					array( 'expected_revision' )
				),
				$perm
			),
			new Tool(
				'brand-sampling-preview',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Preview a brand sample',
				'Makes the exact payload of ONE prompt (the fixed system text and the prompt as written, nothing of the site) and records a preview of it for ' . intdiv( Limits::PREVIEW_TTL, 60 ) . ' minutes: both requests that would be sent as exact text, the worst-case tokens and, when prices were typed, an estimate of the cost in the worst case. It needs the module on and the AI family ready (a model, a stored key, a budget). Nothing is sent, nothing is spent and nothing is counted at the provider. The answer holds the digest and the ceiling that brand-sampling-run needs.',
				Schema::object( array( 'prompt' => Schema::counter( 'The number of the prompt, as ai-visibility-status lists it.' ) ), array( 'prompt' ) ),
				$perm
			),
			new Tool(
				'brand-sampling-run',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Take a brand sample',
				'Sends the previewed prompt to the model provider and keeps the answer as a SAMPLE. It sends text to another company and spends tokens of the budget of the AI family, so it needs confirm:true, which must be given only when the person who asked has been shown the exact payload and the cost ceiling of the preview and agreed, and it must carry the digest and the ceiling of that preview. The payload is made again now and only one with the same digest is sent; one consent pays for one call and a call that ends without a usable answer is not repeated by itself. A sample is one answer of one model to one prompt at one time on a model with no web search: not search visibility, not a Google position, not a trend; a brand word that occurs is not a recommendation; addresses in the answer are unverified and never fetched.',
				Schema::object(
					array(
						'preview' => Schema::counter( 'The number of the preview brand-sampling-preview returned.' ),
						'digest'  => $digest,
						'ceiling' => Schema::counter( 'The worst-case tokens the preview returned (the cost ceiling that was shown).' ),
						'confirm' => Schema::confirm( 'Confirms that this exact payload is sent to the model provider and that up to the ceiling of tokens may be spent.' ),
					),
					array( 'preview', 'digest', 'ceiling', 'confirm' )
				),
				$perm,
				null,
				null,
				false,
				false
			),
			new Tool( 'brand-samples', self::FAMILY, Tool::MODE_READ, 'Read the brand samples', 'Reads one page (' . Limits::PAGE_ROWS . ' rows, newest first) of the samples: the number, the date, the prompt as it was sent, the model, the version of the sampling prompts, the tokens it cost, the answer as plain text (cut at ' . Limits::ANSWER_CHARS . ' characters, and whether it was cut), how many times each brand word occurs in it and the addresses it named (unverified), with the days the samples are kept and the fixed text of what a sample is and is not. Nothing is called.', Schema::object( array( 'page' => Schema::page( (int) ceil( Limits::SAMPLES_MAX / Limits::PAGE_ROWS ) ) ) ), $perm ),
			new Tool(
				'brand-sample-forget',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Delete one brand sample',
				'Deletes one sample. It needs confirm:true.',
				Schema::object(
					array(
						'sample'  => Schema::counter( 'The number of the sample.' ),
						'confirm' => Schema::confirm( 'Confirms that the sample is deleted.' ),
					),
					array( 'sample', 'confirm' )
				),
				$perm,
				null,
				null,
				true
			),
			new Tool(
				'brand-samples-clear',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Delete every brand sample',
				'Deletes every sample and every preview that is not running. The settings, the budget and the ledger are not touched. It needs confirm:true.',
				Schema::object(
					array( 'confirm' => Schema::confirm( 'Confirms that every sample is deleted.' ) ),
					array( 'confirm' )
				),
				$perm,
				null,
				null,
				true
			),
		);
	}
}
