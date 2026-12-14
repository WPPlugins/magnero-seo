<?php
/**
 * Builds the whole portability family from the few collaborators that only the plugin's own boot knows.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\AI\Contract;
use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Domain\Portability\Bundle;
use MagneroSEO\Infrastructure\WordPress\AI\AttachmentReader;
use MagneroSEO\Infrastructure\WordPress\AI\BatchApprovals;
use MagneroSEO\Infrastructure\WordPress\AI\ContentReader;
use MagneroSEO\Infrastructure\WordPress\Connections\Context;
use MagneroSEO\Infrastructure\WordPress\AI\Names as AiNames;
use MagneroSEO\Infrastructure\WordPress\AI\PortabilityApplier;
use MagneroSEO\Infrastructure\WordPress\AI\Services as AiServices;
use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Infrastructure\Queue\Clock;
use MagneroSEO\Infrastructure\WordPress\Access;
use MagneroSEO\Infrastructure\WordPress\Access\Gate;
use MagneroSEO\Infrastructure\WordPress\Analysis\OptionDocuments;
use MagneroSEO\Infrastructure\WordPress\Analysis\Policy\ContentLocale;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use MagneroSEO\Infrastructure\WordPress\Redirects\Repository;
use MagneroSEO\Infrastructure\WordPress\Redirects\SchemaVersionStore;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\PostManagement;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;

/**
 * One place that knows how the parts fit, so that the boot of the plugin (which owns the objects below and nothing else of this family) makes ONE call and gets
 * the facade, and so that no second wiring of the engine, its targets or its rights can drift from this one. Nothing is read or written here, no hook is added
 * (Services::register() does that, once), and nothing runs until the facade is asked something.
 *
 * What the targets of the engine are, by the key of Targets (see Targets for how an item finds its target):
 *
 *  - "seo:import", "seo:csv", "seo:bulk", "seo:restore" and "seo:rollback": the SEO document of a post or a term, one target for each way it can be written, each
 *    announcing its writes under its own source (WriteContext), so that a revision says whether a change came from an import, a CSV file, a bulk edit, a restore
 *    or a rollback;
 *  - "focus" and "focus:restore": the focus document of a post (focus keyphrase, additional keyphrases, cornerstone), one target for an import and one for the restore
 *    of a revision (Targets chooses by the kind of the operation), each announcing its writes for the typed history under its own source;
 *  - "schema" and "schema:restore": the typed schema entries of a post, only when the service of the advanced schema is given (an item for it is refused with a
 *    reason otherwise): the first adds entries and takes exactly those back (an import), the second puts earlier values back entry by entry (the restore of a
 *    revision); the service itself announces every write for the typed history;
 *  - "attachment_alt:ai" and "attachment_alt:rollback": the alternative text of an attachment, ONLY while Contract::images() is true. The first is the typed target behind the guard of the AI write (never the plain
 *    target), the second the exact typed take-back target; the same typed target is the planner's ALT target. With the contract false none of them, no image reader and no planner capability exists;
 *  - "rule": the redirect rules, through the rule repository;
 *  - "option": the documents of the fixed allowlist of the settings file (Bundle::allowed_options()), nothing else.
 */
final class Wiring {

	/**
	 * Builds the facade.
	 *
	 * @param ObjectSupport           $support    The supported post types and taxonomies.
	 * @param Access                  $access     The object rights.
	 * @param Gate|null               $gate       The gate of the role policy (null delegates nothing: only administrators pass a permission).
	 * @param Clock                   $clock      The clock.
	 * @param Repository              $repository The repository of the redirect rules of this site.
	 * @param SchemaVersionStore      $marker     The marker of the schema of the redirect tables.
	 * @param PostManagement|null     $schema     The one service of the typed schema entries of a post, null when the advanced schema is not wired.
	 * @param int                     $blog       The ID of this site (blog).
	 * @param string                  $home_url   The home address of this site (its host and a short hash of it identify the site of an operation).
	 * @param SettingsRepository|null $settings   The settings the registered ACF variables are read from, the repository of the boot (a repository over this site when null).
	 * @param ContentLocale|null      $locale     The locale of the content of a post (the one resolver of the analysis): the focus document of a post is read and written in the locale of that post by both focus targets (import and restore), and the content of a post that the AI basis reads is read in it too. The same object goes to all three, and nothing here asks it; null for the site locale, as before.
	 */
	public static function services( ObjectSupport $support, Access $access, ?Gate $gate, Clock $clock, Repository $repository, SchemaVersionStore $marker, ?PostManagement $schema, int $blog, string $home_url, ?SettingsRepository $settings = null, ?ContentLocale $locale = null ): Services {
		$site     = Engine::site_hash( $home_url );
		$host     = (string) wp_parse_url( $home_url, PHP_URL_HOST );
		$rights   = new ObjectRights( $access, $support, $gate );
		$options  = new OptionDocuments();
		$allowed  = new AllowedVariables( $settings ?? new SettingsRepository() );
		$db       = new SourceDb();
		$sources  = new Sources( $db );
		$view     = new OperationView( $rights, $clock );
		$history  = new HistoryStore( $options );
		$importer = new SeoTarget( $support, $clock, WriteContext::IMPORT, $allowed );
		$restorer = new SeoTarget( $support, $clock, WriteContext::RESTORE, $allowed );
		$focus    = new FocusTarget( $support, $clock, WriteContext::IMPORT, $locale );
		$targets  = array(
			'seo:import'    => $importer,
			'seo:csv'       => new SeoTarget( $support, $clock, WriteContext::CSV, $allowed ),
			'seo:bulk'      => new SeoTarget( $support, $clock, WriteContext::BULK, $allowed ),
			'seo:restore'   => $restorer,
			'seo:rollback'  => new SeoTarget( $support, $clock, WriteContext::ROLLBACK, $allowed ),
			'focus'         => $focus,
			'focus:restore' => new FocusTarget( $support, $clock, WriteContext::RESTORE, $locale ),
			'rule'          => new RuleTarget( $repository, $marker, $clock ),
			'option'        => new OptionTarget( Bundle::allowed_options(), Bundle::autoloaded_options(), $clock ),
		);

		$schema_restore = null;

		if ( null !== $schema ) {
			$schema_restore            = new SchemaRestoreTarget( $schema, $clock, WriteContext::RESTORE );
			$targets['schema']         = new SchemaTarget( $schema, $clock, WriteContext::IMPORT );
			$targets['schema:restore'] = $schema_restore;
		}

		$slots      = new SlotStore( $options );
		$ai_names   = AiNames::of( OwnedData::OPTION_AI_SETTINGS, OwnedData::OPTION_AI_KEY, OwnedData::OPTION_AI_DRAFTS, OwnedData::OPTION_AI_LEDGER );
		$ai_planner = null;
		$ai_basis   = null;
		$ai_drafts  = null;
		$ai_batcher = null;
		$ai_config  = null;
		$ai_content = null;

		if ( null !== $ai_names ) {
			// The image path is closed with the contract: false installs no reader, no typed target, no planner capability and no route.
			$ai_seo            = new SeoTarget( $support, $clock, WriteContext::AI, $allowed );
			$ai_schema         = null === $schema ? null : new SchemaTarget( $schema, $clock, WriteContext::AI );
			$ai_entries        = null === $schema ? null : static fn ( int $post ) => $schema->snapshot( $post );
			$ai_can_edit       = static fn ( int $user, int $post ): bool => $access->user_can_edit_post_with( $user, $post, Permission::CONTENT );
			$ai_alt            = Contract::images() ? new AltTarget( $clock ) : null;
			$ai_images         = Contract::images() ? new AttachmentReader( $ai_can_edit, $locale ) : null;
			$ai_planner        = new AiPlanner( $ai_seo, $ai_schema, $ai_entries, $rights, $blog, $site, $ai_alt );
			$ai_drafts         = AiServices::drafts_store( $ai_names->drafts );
			$ai_config         = AiServices::settings_store( $ai_names->settings );
			$ai_content        = new ContentReader( $ai_can_edit, $locale, $ai_images );
			$ai_basis          = new AiBasis( $ai_content, $ai_config, $clock );
			$ai_batcher        = new AiBatchPlanner( $ai_planner, $ai_basis, $rights, $blog, $site );
			$ai_guard          = new AiWriteGuard( $slots, $ai_drafts, $ai_planner, $ai_basis, $rights, $clock, $ai_batcher );
			$targets['seo:ai'] = new AiTarget( $ai_seo, AiTarget::SEO, $ai_guard->check( ... ) );

			if ( null !== $ai_schema ) {
				$targets['schema:ai'] = new AiTarget( $ai_schema, AiTarget::SCHEMA, $ai_guard->check( ... ) );
			}

			// The typed ALT target is only ever reached for an AI write through the guarded wrapper; the take-back of the same typed target is the one other route. No plain AltTarget is an apply route.
			if ( null !== $ai_alt ) {
				$targets['attachment_alt:ai']       = new AiTarget( $ai_alt, AiTarget::ALT, $ai_guard->check( ... ) );
				$targets['attachment_alt:rollback'] = $ai_alt;
			}
		}

		$engine     = new Engine( $slots, $history, new Targets( $targets ), $rights, $clock, $blog, $site );
		$ai_applier = null !== $ai_planner && null !== $ai_basis && null !== $ai_drafts ? new PortabilityApplier( $engine, $ai_planner, $ai_basis, $ai_drafts, $rights ) : null;
		$ai_batch   = null !== $ai_batcher && null !== $ai_planner && null !== $ai_config && null !== $ai_drafts && null !== $ai_content ? new BatchApprovals( $engine, $ai_batcher, $ai_planner, $ai_config, $ai_drafts, $rights, Context::for_request( '' ), $ai_content ) : null;
		$redirects  = new RedirectPlanner( $sources, $repository, $marker, $blog, $site, $host );
		$edits      = new EditPlanner( $importer, $rights, $blog, $site );
		$uploads    = new UploadStore( $options, $clock, $allowed );
		$store      = new RevisionStore( $clock );
		$typed      = new TypedRevisionStore( $clock );

		// The redirect rule file child: the SAME engine, view, rights, option documents, clock, site and repository, its own store (one option, see Names) and a planner over the SAME rule planner.
		$redirect_csv = new RedirectCsvService(
			$engine,
			$view,
			$rights,
			new RedirectUploadStore( $options, $clock, $blog, $site ),
			new RedirectCsvPlanner( $redirects ),
			$repository
		);

		return new Services(
			$engine,
			$history,
			$view,
			$rights,
			$sources,
			new ImportPlanner( $sources, $db, $importer, $focus, $schema, $support, $rights, $blog, $site ),
			$redirects,
			new SettingsPlanner( $sources, $support, $rights, $blog, $site ),
			new BundleService( $support, $rights, $redirects, $repository, $marker, $clock, $blog, $site ),
			new CsvService( $edits, $uploads, $db, $support, $rights, $blog, $site, $allowed ),
			$uploads,
			new BulkLister( $db, $support, $rights, $blog, $site ),
			new BulkPlanner( $edits, $db, $support, $rights, $allowed ),
			new RevisionService( $store, $edits, $restorer, $rights, $blog, $site ),
			new TypedRevisionService( $typed, $focus, $schema_restore, $rights, $blog, $site ),
			new RevisionRecorder( $store, $typed, $clock ),
			new WxrFilters(),
			$ai_applier,
			$ai_batch,
			$redirect_csv
		);
	}
}
