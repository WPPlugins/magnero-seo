<?php
/**
 * The tools of the AI suggestions.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\MCP;

use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Domain\AI\Kind;
use MagneroSEO\Domain\AI\Limits;
use MagneroSEO\Domain\AI\Models;

/**
 * Definitions only (see Tool). The settings, the budget and the key belong to the connections (the settings decide what leaves the site and the key is a credential), so those tools need the connections permission, which only
 * an administrator holds and no role policy can delegate; the suggestions follow the content permission and, for a call that names one post, the right of WordPress on that post, which a tool never widens. The MCP server's own
 * switches and the write switch come first, exactly as for every other tool. The family has its own handler and its own services: it is not part of any other family, whose services it never touches.
 *
 * What no tool does:
 *
 *  - take or return the API key (it is typed by an administrator on the screen and stored encrypted; a tool can only remove it), a request body, a header, an address of a server, a model that is not in the closed table or a
 *    prompt: the text that is sent is made by the product from the stored object, and a tool can only preview it;
 *  - send anything by itself. A call that sends content to the provider and spends tokens needs confirm:true AND the digest and the worst-case ceiling that the preview returned, so that what is consented to is exactly what was
 *    shown: a client must call it with confirm:true only when the person who asked has been shown that exact payload and cost and agreed. One consent pays for one call; a changed page, model or prompt sends nothing;
 *  - read, preview or send a draft, a private post, a post protected by a password or a post type that was not chosen, whatever the caller's right on it;
 *  - write a suggestion into an object by itself. A model answer is a DRAFT that a person approves separately (ai-draft-approve: the digest of that draft and confirm:true), and a draft is written only through the shared
 *    portability engine: a title or description always, a FAQ or how-to only when the advanced schema family is available, and an image alternative text only through its typed attachment target where image suggestions
 *    are wired (Contract::IMAGES is true, so the interface exists, default off; where the typed apply engine is unavailable the draft stays pending). A draft that cannot be written stays pending and the answer says so. Approving calls no provider;
 *  - call a tool of the model, fetch a link of an answer, open a page, call another provider or switch models by itself.
 *
 * Image text (kind alt) is the one kind whose payload holds the pixels of a media library image. Sending images needs its own switch (ai-configure images; mandatory in every case), the chosen post type of the parent post
 * when the image belongs to one (an unparented public image instead needs the separate attachment type among the chosen types), the right to edit that attachment, the build capability (Contract::IMAGES, true in this build: the interface is documented, which is
 * neither a permission nor proof of account access or quality, and the guards here still decide every send) and, for every image, the digest of its exact pixels handed back as an acknowledgment (ai-suggestion-run image_digest; one row for each member in
 * ai-batch-consent image_reviews). ai-suggestion-image returns those exact pixels to the connected client as native image content: it is an explicit disclosure to that client, a read, and neither a provider call nor an approval.
 * A call that names an attachment keeps the post_id field; the Guard then asks the right to edit that very attachment (AttachmentRights) instead of the right to edit a post.
 *
 * Its family word is "ai": the composition adds it to the families of the catalog (Tool::FAMILY_AI and the list of the screen) when it wires the family.
 */
final class AiSpec {

	/**
	 * The family of these tools.
	 */
	public const FAMILY = 'ai';

	/**
	 * The tools of the AI suggestions.
	 *
	 * @return list<Tool>
	 */
	public static function tools(): array {
		$admin    = Permission::CONNECTIONS;
		$content  = Permission::CONTENT;
		$settings = array( 'expected_revision' => Schema::counter( 'The revision of the AI settings that ai-status returned.' ) );
		$digest   = array(
			'type'        => 'string',
			'pattern'     => '^[0-9a-f]{64}$',
			'description' => 'The digest the preview (or the draft) returned, 64 lower case hexadecimal characters.',
		);
		$kind     = Schema::choice( Kind::all(), 'title or description (the SEO fields), faq (the questions and answers of a FAQ entry), howto (the steps of a how-to entry) or alt (the alternative text of an image of the media library, which needs the image itself to be sent: it is off by default, needs the separate images switch and every consent of an image preview, and can be written only where its typed attachment target is wired). A FAQ or how-to approved where the advanced schema family is available is written as one new entry that is switched off, which a person still has to review and switch on before anything is printed on the page.' );
		$ceiling  = Schema::counter( 'The worst-case tokens the preview returned (the cost ceiling that was shown).' );
		$image    = array(
			'type'        => 'string',
			'pattern'     => '^[0-9a-f]{64}$',
			'description' => 'The SHA-256 of the exact image bytes that ai-suggestion-image returned for this preview, 64 lower case hexadecimal characters. It acknowledges those pixels; it is not proof of what a person saw.',
		);

		return array(
			new Tool( 'ai-status', self::FAMILY, Tool::MODE_READ, 'Read the AI settings', 'Reads the state of the AI suggestions: the module switch and the revision every change must carry, why a call cannot be made now (disabled, no model, no key, no budget), the model and the models the table knows, whether a key is stored (never the key), the ceiling of an answer, the post types whose content may be sent, the caps of the token budget (a cap of 0 means nothing may be spent) and what is used today and this month (reserved, spent and unknown tokens: a call whose usage is not known stays counted, never as zero), the typed prices (an estimate only), the days a draft is kept, what each kind needs and whether an approved one can be written yet, what is established about the provider and what is not, and every limit the code enforces. Sends nothing and calls no other server. Administrators only.', Schema::object(), $admin ),
			new Tool(
				'ai-configure',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Change the AI settings',
				'Changes the module switch, the model (only one of ' . implode( ', ', Models::ids() ) . '), the ceiling of the tokens of an answer (' . Limits::MAX_TOKENS_MIN . ' to ' . Limits::MAX_TOKENS_MAX . '), the post types whose content may be sent (an empty list sends none; an image that belongs to a post follows the chosen types of that parent, and only an unparented image needs the type attachment), whether images may be sent at all (images: a separate switch that is off until set and is never implied by enabled or by a type) and the days a draft is kept (give at least one). Everything is off and empty until set. Switching the module on sends nothing and spends nothing: a call needs a model, a stored key, a post type, a budget with room and a consent to the exact payload. The images choice is a stored switch that is off until set; images.available in ai-status only says whether the build documents the image interface, which is neither a permission nor proof of account access or quality, so every other guard and consent still decides. Administrators only.',
				Schema::object(
					$settings + array(
						'enabled'    => Schema::flag( 'True switches the AI suggestions on, false off.' ),
						'model'      => Schema::choice( Models::ids(), 'The model the suggestions are made with.' ),
						'max_tokens' => Schema::whole( Limits::MAX_TOKENS_MIN, Limits::MAX_TOKENS_MAX, 'The most tokens an answer may have. A small ceiling does not promise that a call finishes inside its time.' ),
						'types'      => Schema::array_of( Schema::text( 32, 'A post type name.', 1 ), Limits::TYPES_MAX, 'The post types whose content may be sent to the provider; an image that belongs to a post follows the chosen types of that parent, and only an unparented image of the media library needs the type attachment. A draft, a private post and a post protected by a password are never sent, whatever is chosen.', 0, true ),
						'images'     => Schema::flag( 'True allows the images of the media library that the chosen types admit to be sent to the provider, false does not. It is a separate choice: it is never implied by the module switch or by a type, and it is left as it is when the field is not given.' ),
						'retention'  => Schema::whole( Limits::RETENTION_MIN, Limits::RETENTION_MAX, 'The days a draft is kept.' ),
					),
					array( 'expected_revision' )
				),
				$admin
			),
			new Tool(
				'ai-budget',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Set the AI token budget',
				'Sets the caps of the budget, in tokens: a day and a month, both in UTC. 0 means that nothing may be spent in that window (it is not unlimited). The caps are the hard bound of the family: before every call the worst case of its tokens is held in the ledger and a call that does not fit is refused, and the tokens of a call whose usage is not known stay counted. Administrators only.',
				Schema::object(
					$settings + array(
						'day'   => Schema::whole( 0, Limits::CAP_MAX, 'The cap of tokens a day.' ),
						'month' => Schema::whole( 0, Limits::CAP_MAX, 'The cap of tokens a month.' ),
					),
					array( 'expected_revision', 'day', 'month' )
				),
				$admin
			),
			new Tool(
				'ai-prices',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Type the prices of the model',
				'Types the prices of a million input tokens and of a million output tokens in dollars (an empty text for none, up to six decimals). The product knows no price: these only make an estimate of the cost of a call, shown as an estimate of the worst case, and never decide whether a call may be made (the budget in tokens does). Administrators only.',
				Schema::object(
					$settings + array(
						'input'  => Schema::text( 12, 'The dollars for a million input tokens, for example 2 or 0.25; empty for none.' ),
						'output' => Schema::text( 12, 'The dollars for a million output tokens; empty for none.' ),
					),
					array( 'expected_revision', 'input', 'output' )
				),
				$admin
			),
			new Tool( 'ai-calls', self::FAMILY, Tool::MODE_READ, 'Read the AI call ledger', 'Reads one page (' . Limits::PAGE_ROWS . ' rows, newest first) of the calls of the ledger: the number, the time, the kind, the state (reserved, settled, unknown or released), the tokens that were held and, for a settled call, the input and output the answer reported and whether it used more than was held. A call whose usage is not known (a timeout, an error without usage) is listed as unknown and stays counted in the budget. No request, no key and no text. Administrators only.', Schema::object( array( 'page' => Schema::page( (int) ceil( Limits::CALLS_MAX / Limits::PAGE_ROWS ) ) ) ), $admin ),
			new Tool(
				'ai-key-remove',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Remove the AI key',
				'Removes the stored API key and switches the module off in the same change. A new key can only be typed on the settings screen: no tool takes or returns a key. It must carry the settings revision ai-status returned and needs confirm:true. Administrators only.',
				Schema::object(
					$settings + array( 'confirm' => Schema::confirm( 'Confirms that the stored key is removed.' ) ),
					array( 'expected_revision', 'confirm' )
				),
				$admin,
				null,
				null,
				true
			),
			new Tool( 'ai-suggestion-status', self::FAMILY, Tool::MODE_READ, 'Read what the AI suggestions can do', 'Tells whether a suggestion can be asked for now and, when not, why (disabled, no model, no key, no budget); the model, the post types that were chosen, what each kind needs (the image kind needs the images switch, the chosen types and the image capability of the build, which is documented here but is no permission and no proof of account access or quality; while the switch is off or the capability is not open the kind is reported as not available with its reason) and whether an approved suggestion can be written yet, and the room that is left in the budget today and this month, in tokens. Sends nothing and calls no other server.', Schema::object(), $content ),
			new Tool(
				'ai-suggestion-preview',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Preview an AI suggestion',
				'Makes the exact payload for one kind of suggestion for one post and records a preview of it for ' . intdiv( Limits::PREVIEW_TTL, 60 ) . ' minutes: both requests that would be sent (the count of the input and the message), as exact text, with the page text that is in them (the title, the explicit excerpt, the stored SEO title and description and the plain text of the body, each cut at a bound that is said), the worst-case tokens of the call and, when prices were typed, an estimate of the cost in the worst case. Nothing is sent, nothing is spent and nothing is counted at the provider. A draft, a private post, a post protected by a password and a type that was not chosen are refused, whatever the caller may edit. The answer holds the digest and the ceiling that ai-suggestion-run needs. For kind alt the post_id is the ID of an attachment of the media library: the caller must be allowed to edit that very attachment, which must be a public image whose parent post is of a chosen type (an unparented public image needs the type attachment to be chosen), and the preview describes the image without carrying its bytes (read them with ai-suggestion-image before consenting).',
				Schema::object(
					array(
						'kind'    => $kind,
						'post_id' => Schema::id( 'The ID of the post, or for kind alt the ID of the attachment.' ),
					),
					array( 'kind', 'post_id' )
				),
				$content,
				null,
				Tool::OBJECT_POST
			),
			new Tool(
				'ai-suggestion-image',
				self::FAMILY,
				Tool::MODE_READ,
				'Read the exact image of an AI preview',
				'Returns the exact prepared image that an open image preview would send (one image of one preview, never a list), as native image content (the media type and the bytes, which the MCP server encodes once), so that the person who asked can look at the very pixels before agreeing. This is an explicit disclosure of that image to the connected client; it is a read: it makes no call to the provider, spends nothing, consumes no consent and writes nothing, and it is not an approval. It needs the digest the preview returned. A preview that is not yours, expired, spent, changed or whose image sending is closed returns nothing. Its metadata (never the bytes) holds the preview, the digest of the exact pixels (the image_digest an image run or batch consent must hand back), the media type, the byte count, the two edges and the expiry. No other tool returns image bytes.',
				Schema::object(
					array(
						'preview' => Schema::id( 'The number of the preview ai-suggestion-preview returned (or of a member of a batch).' ),
						'digest'  => $digest,
					),
					array( 'preview', 'digest' )
				),
				$content
			),
			new Tool(
				'ai-suggestion-run',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Send a previewed AI suggestion',
				'Sends the previewed payload to the model provider and makes a DRAFT of the answer. It sends the content of a page to another company and spends tokens, so it needs confirm:true, which must be given only when the person who asked has been shown the exact payload and the cost ceiling of the preview and agreed, and it must carry the digest and the ceiling of that preview. The payload is made again from the stored post now and only a payload with the same digest is sent (a changed page, model, ceiling or prompt sends nothing); one consent pays for one call, and a call that ends without a usable answer is not repeated by itself. For an image preview (kind alt) image_digest is required: the SHA-256 of the exact bytes that ai-suggestion-image returned, an explicit acknowledgment of those pixels; an image that changed, a closed images switch or a closed image capability sends nothing. A text kind takes no image_digest. The answer is validated (plain text, no markup, no link, the bounds of the field, and for a FAQ or how-to the rules of the typed schema): a draft is made only from what passes. Nothing is written to the post.',
				Schema::object(
					array(
						'preview'      => Schema::counter( 'The number of the preview ai-suggestion-preview returned.' ),
						'digest'       => $digest,
						'ceiling'      => $ceiling,
						'image_digest' => $image,
						'confirm'      => Schema::confirm( 'Confirms that this exact payload is sent to the model provider and that up to the ceiling of tokens may be spent.' ),
					),
					array( 'preview', 'digest', 'ceiling', 'confirm' )
				),
				$content,
				null,
				null,
				false,
				false
			),
			new Tool(
				'ai-batch-preview',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Preview AI suggestions for several posts',
				'Makes the previews of one kind of suggestion for up to ' . Limits::GENERATION_ITEMS . ' posts and the batch that holds them, with one digest over all the payloads and one ceiling over all of them. A post the caller may not edit, that is not public or whose type was not chosen is left out and named with its reason; at least one has to remain. Nothing is sent and nothing is spent. The payloads are returned as exact text. For a compact summary and read-only exact pages use ai-batch-prepare followed by ai-batch-payloads.',
				Schema::object(
					array(
						'kind'     => $kind,
						'post_ids' => Schema::array_of( Schema::id( 'The ID of a post.' ), Limits::GENERATION_ITEMS, 'The posts.', 1, true ),
					),
					array( 'kind', 'post_ids' )
				),
				$content,
				null,
				null,
				false,
				false
			),
			new Tool(
				'ai-batch-prepare',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Prepare a compact AI generation job',
				'Creates one job for up to ' . Limits::GENERATION_ITEMS . ' posts and returns only its ordered preview IDs, digests, byte counts and total cost ceiling. Read every exact payload through ai-batch-payloads before explicitly consenting through ai-batch-consent. It sends nothing to the provider, spends nothing and writes no post content. Repeating creates another job. The summary is bounded; no payload is silently shortened.',
				Schema::object(
					array(
						'kind'     => $kind,
						'post_ids' => Schema::array_of( Schema::id( 'The ID of a post.' ), Limits::GENERATION_ITEMS, 'The posts.', 1, true ),
					),
					array( 'kind', 'post_ids' )
				),
				$content,
				null,
				null,
				false,
				false
			),
			new Tool(
				'ai-batch-payloads',
				self::FAMILY,
				Tool::MODE_READ,
				'Read one exact payload of an AI generation job',
				'Reads one existing open job member per page, with both exact provider request bodies, its cost estimate and content-cut flags. Pass the original whole-job digest and read every page before consenting. For a job of text every member is checked again for ownership, permissions, public content, expiry and exact digest; any changed or unavailable member closes the entire response. For a job of images a page checks the identity, owner, state, expiry and digest of the whole job and prepares and validates ONLY the member of that page (it does not claim that the other images were prepared again for this page): the complete selection is checked again when the batch is consented to (ai-batch-consent) and every send checks its own member again. It creates no preview, consent, provider request or content write. Expired, cancelled, consented and partially run jobs are refused. Payloads are never truncated; a response above the byte bound is refused.',
				Schema::object(
					array(
						'batch'  => Schema::id( 'The existing generation job.' ),
						'digest' => $digest,
						'page'   => Schema::whole( 1, Limits::GENERATION_ITEMS, 'One-based payload page; the job summary gives its exact page count.' ),
					),
					array( 'batch', 'digest', 'page' )
				),
				$content
			),
			new Tool(
				'ai-batch-consent',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Consent to a batch of AI suggestions',
				'Records the consent of the person to a whole batch: the one digest and the one ceiling that ai-batch-preview or ai-batch-prepare returned; with a compact job, first review every exact ai-batch-payloads page, and for a batch of images look at every member with ai-suggestion-image and hand back one image_reviews row for each. Every payload is made again from the stored posts now, and a batch with one that changed since the preview is refused as a whole. It needs confirm:true, which must be given only when the person who asked has been shown the exact payloads and the total ceiling and agreed. Nothing is sent by this call.',
				Schema::object(
					array(
						'batch'         => Schema::counter( 'The number of the batch ai-batch-preview returned.' ),
						'digest'        => $digest,
						'ceiling'       => $ceiling,
						'image_reviews' => Schema::array_of(
							Schema::object(
								array(
									'preview'      => Schema::id( 'The number of the preview of one member of the batch.' ),
									'image_digest' => $image,
								),
								array( 'preview', 'image_digest' )
							),
							Limits::GENERATION_ITEMS,
							'For a batch of images only: exactly one row for each member, in the order of the batch, each with the digest of the exact pixels ai-suggestion-image returned for that member. A missing, repeated, foreign or extra row refuses the whole consent, and the whole live selection is checked again when it is made; a batch of a text kind takes none.',
							1
						),
						'confirm'       => Schema::confirm( 'Confirms that these exact payloads may be sent to the model provider and that up to the total ceiling of tokens may be spent.' ),
					),
					array( 'batch', 'digest', 'ceiling', 'confirm' )
				),
				$content
			),
			new Tool(
				'ai-batch-run',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Run the next AI suggestions of a batch',
				'Runs the next previews of a consented batch (at most ' . Limits::BATCH_PER_RUN . ' a call), one call each, and stops where the budget, the settings, the key or the provider stop it. What was made is kept as drafts and nothing is written to a post because a batch ran. It sends content to the provider and spends tokens, so it needs confirm:true. It reports what was done, what is left and why it stopped.',
				Schema::object(
					array(
						'batch'   => Schema::counter( 'The number of a consented batch.' ),
						'confirm' => Schema::confirm( 'Confirms that the consented payloads of the batch are sent now.' ),
					),
					array( 'batch', 'confirm' )
				),
				$content,
				null,
				null,
				false,
				false
			),
			new Tool(
				'ai-batch-cancel',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Cancel unstarted AI suggestions',
				'Permanently cancels the unstarted previews of a batch owned by the caller. Needs confirm:true. An already claimed request may finish; its cost and existing drafts are preserved. No content is written, no provider is called and no budget is refunded. Works even when AI or its key is disabled. Repeating cancellation makes no further change.',
				Schema::object(
					array(
						'batch'   => Schema::id( 'The batch owned by the caller.' ),
						'confirm' => Schema::confirm( 'Confirms cancellation of all unstarted suggestions in this batch.' ),
					),
					array( 'batch', 'confirm' )
				),
				$content,
				null,
				null,
				true
			),
			new Tool( 'ai-drafts', self::FAMILY, Tool::MODE_READ, 'Read the AI drafts', 'Reads one page (' . Limits::PAGE_ROWS . ' rows, newest first) of the drafts of the caller (an administrator sees everybody\'s): the number, the kind, the post, the state (pending, applying, applied, unchanged, rejected or stale), the validated suggestion with its flags, the model and the version of the prompts it was made from, the tokens it cost and the digest an approval has to hand back, and the previews of the caller that still wait. A pending draft is only a suggestion: nothing in it is a statement of fact and it has not been written to a post. An applied draft reflects the fields that were actually written.', Schema::object( array( 'page' => Schema::page( (int) ceil( Limits::DRAFTS_MAX / Limits::PAGE_ROWS ) ) ) ), $content ),
			new Tool( 'ai-draft', self::FAMILY, Tool::MODE_READ, 'Read one AI draft', 'Reads one draft: the validated suggestion, its flags (for example that an answer is not word for word in the page text, or that a FAQ entry has to be put on the page by a person), what it was made from, the digest an approval has to hand back, whether it is still fresh (the content of the post, the model and the prompts are what they were) and whether it can be written now.', Schema::object( array( 'draft' => Schema::counter( 'The number of the draft.' ) ), array( 'draft' ) ), $content ),
			new Tool(
				'ai-draft-approve',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Approve an AI draft',
				'The second consent, to the write of ONE draft into ONE object: it must carry the digest of the draft that ai-draft returned and needs confirm:true, which must be given only when the person who asked has read the suggestion and agreed to it being written. A draft that is no longer what it was made from (the post changed, the model or the prompts changed) becomes stale and is not written. The write goes through the shared portability engine, as the person who approves, with its checks of the old value, the permission on that object and the conflict, and can be taken back by it. A title or description is written this way; a FAQ or how-to only when the advanced schema family is available; an image alternative text only through its typed attachment target, which exists only where image suggestions are wired and is a separate reviewed conditional write. When the kind cannot be written, for example where that typed attachment apply engine is unavailable, nothing is written, the answer says so, the draft stays pending and unavailable and is never called applied. Approving never calls the model provider.',
				Schema::object(
					array(
						'draft'   => Schema::counter( 'The number of the draft.' ),
						'digest'  => $digest,
						'confirm' => Schema::confirm( 'Confirms that this exact suggestion is written to its object.' ),
					),
					array( 'draft', 'digest', 'confirm' )
				),
				$content,
				null,
				null,
				false,
				false
			),
			new Tool( 'ai-draft-reject', self::FAMILY, Tool::MODE_WRITE, 'Reject an AI draft', 'Says no to a draft. It is kept as rejected for the days of the settings, never written and never offered again.', Schema::object( array( 'draft' => Schema::counter( 'The number of the draft.' ) ), array( 'draft' ) ), $content ),
			AiBatchSpec::tool(),
			AiBatchSpec::recovery_tool(),
		);
	}
}
