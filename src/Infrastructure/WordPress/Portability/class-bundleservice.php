<?php
/**
 * The settings file: the export of what a person configured, and the preview of an import of such a file.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\Commerce\CommercePrefs;
use MagneroSEO\Domain\Crawler\Config as CrawlerConfig;
use MagneroSEO\Domain\Local\LocalPrefs;
use MagneroSEO\Domain\Migration\Checkpoint;
use MagneroSEO\Domain\NotFound\MonitorSettings;
use MagneroSEO\Domain\Portability\Bundle;
use MagneroSEO\Domain\Portability\Canon;
use MagneroSEO\Domain\Portability\Capacity;
use MagneroSEO\Domain\Portability\Code;
use MagneroSEO\Domain\Portability\FieldChange;
use MagneroSEO\Domain\Portability\Item;
use MagneroSEO\Domain\Portability\Loss;
use MagneroSEO\Domain\Portability\ModulePrefs;
use MagneroSEO\Domain\Portability\Operation;
use MagneroSEO\Domain\Portability\Provider;
use MagneroSEO\Domain\Portability\RuleDefinition;
use MagneroSEO\Domain\Portability\SettingsDiff;
use MagneroSEO\Domain\Schema\Advanced\Limits;
use MagneroSEO\Domain\Schema\Advanced\Template;
use MagneroSEO\Domain\Schema\Advanced\TemplateDocument;
use MagneroSEO\Domain\Settings;
use MagneroSEO\Domain\SpecialSitemaps\Config as SpecialConfig;
use MagneroSEO\Domain\SpecialSitemaps\Limits as SpecialLimits;
use MagneroSEO\Domain\Technical\Limits as TechnicalLimits;
use MagneroSEO\Domain\Technical\TechnicalSettings;
use MagneroSEO\Domain\VersionDecision;
use MagneroSEO\Domain\Versioning;
use MagneroSEO\Infrastructure\Queue\Clock;
use MagneroSEO\Infrastructure\WordPress\Local\JsonOption;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use MagneroSEO\Infrastructure\WordPress\Redirects\Repository;
use MagneroSEO\Infrastructure\WordPress\Redirects\SchemaVersionStore;
use MagneroSEO\Infrastructure\WordPress\SpecialSitemaps\PostJudge;

/**
 * EXPORT (export()). Reads, fresh from the database, only the documents of the fixed allowlist of Bundle (never a name from a request), each through the strict
 * reader of the module that owns it, and the redirect rules page by page through the rule repository (a part of at most REDIRECTS_PART rules, with the cursor of the
 * next part). A document that is absent is left out (nothing was configured); a document of a newer version or a damaged one is NOT exported and is named in "skipped"
 * (nothing is guessed). Nothing that is a secret, a token or an identity can get in: the allowlist holds none, the identity of the site and four more settings are
 * left out by Bundle::settings_for_file(), and the redirect rules are exported without their hit counters. The person needs the right to change the settings of the
 * site (the same one the import needs): the permission of the kind AND the settings entitlement on the settings document, asked first and asked AGAIN after the last read
 * of the database, the last call of the clock and the encoding of the text, immediately before the file is returned. A person who lost either meanwhile gets the refusal
 * and nothing of the file: no text, no section, no value (may_export() is the one question, and the facade asks it once more before it answers).
 *
 * The three sections of version 2 (the technical module, the link checker, the news, video and podcast outputs: Bundle::MODULE_SECTIONS) are exported as the portable
 * projection of the stored document (ModulePrefs::project()): never the switch of a module, a verification code, the identity of a publication or of a podcast channel, or
 * the revision, epoch and queue of the link checker. They are read like the other documents (fresh from the database, through the module's own strict reader): a document
 * that is absent is left out, one of a newer version is not exported and is named (future_document), one that is damaged is not exported and is named (corrupt_document), one
 * that could not be read is named (read_failed). A file that holds none of them is version 1, exactly as before.
 *
 * IMPORT (plan_import()). The whole file is read first and strictly (Bundle::parse(): one bad key, section, value or version refuses ALL of it, and nothing has been
 * read from any option yet). Each document section is then planned against the document that is stored right now, read fresh (an unreadable database, a document of a
 * newer version or a damaged one refuses ALL of it): the same one-item shape as every settings write of this module (the exact stored text before and the exact text
 * the product itself stores after, compare-and-swap by the engine, rollback only while the row still holds what the operation wrote), and the redirect rules go through
 * the same judgement as an import from another plugin (rule domain, identity, duplicates, chains). In the mode "keep" (the default) a document or a setting that the
 * person already set is not overwritten and is named; in "overwrite" it is replaced. The preview lists every setting that changes (and how many more there are),
 * the sections that are unchanged or kept, and what a file carried that is never copied.
 *
 * The three sections of version 2 are MERGED, never replaced: the file's portable fields (ModulePrefs) are put into a fresh, valid copy of the document that is stored on this
 * site now, so the switch of the module, the verification codes, the identity of the publication and the channel, and the revision, epoch and state of the link checker stay
 * as they are (a gap that changes counts the revision up through the module's own change and touches nothing queued, running or kept). The item is the same one-item shape as
 * every other document: the exact stored text before (null when nothing is stored: the row is then created, and autoloaded again) and the exact text the module itself stores
 * after, so the engine's compare-and-swap and its rollback work on the bytes, and a rollback puts the earlier text back only while the row still holds what the operation
 * wrote. A document of a newer version or a damaged one refuses ALL of the file (future_document, corrupt_document), a document that cannot be read refuses it (read_failed),
 * and nothing is written in any of those cases. The post types of the file are judged against this site's own (the supported ones that are registered and viewable): a type this
 * site does not have is left out and reported, never created.
 *
 * Honest limit, stated where it matters: the items of one file are written one after the other by the engine, each with its own compare-and-swap, and are NOT one
 * database transaction. A run that stops half way leaves the items it finished applied, resumes from the journal, and can be taken back item by item (a rollback puts
 * the earlier text back only while the option still holds exactly what the operation wrote). The failure is reported as it is, never as a success.
 */
final class BundleService {

	/**
	 * The most redirect rules one file holds (the rest of the operation's items are the documents).
	 */
	public const REDIRECTS_PART = 90;

	/**
	 * The room an operation keeps for its header and the summary of the request.
	 */
	private const HEADER_ROOM = 40960;

	/**
	 * The most notes a request keeps.
	 */
	private const NOTES_MAX = 40;

	/**
	 * Creates the service.
	 *
	 * @param ObjectSupport      $support    The supported post types and taxonomies.
	 * @param Rights             $rights     Who may write what.
	 * @param RedirectPlanner    $redirects  The planner of redirect rules (the same judgement as an import from another plugin).
	 * @param Repository         $repository The repository of the redirect rules (only read here).
	 * @param SchemaVersionStore $marker     The marker of the redirect schema.
	 * @param Clock              $clock      The clock.
	 * @param int                $blog       The ID of this site.
	 * @param string             $site       The short hash of the home address of this site.
	 */
	public function __construct(
		private readonly ObjectSupport $support,
		private readonly Rights $rights,
		private readonly RedirectPlanner $redirects,
		private readonly Repository $repository,
		private readonly SchemaVersionStore $marker,
		private readonly Clock $clock,
		private readonly int $blog,
		private readonly string $site,
	) {
	}

	/**
	 * Makes a settings file.
	 *
	 * @param int  $user            The user who asks.
	 * @param bool $documents       Whether the documents (settings, 404 monitor, module preferences, template library) are included; a continuation part leaves them out.
	 * @param int  $redirects_after The ID the redirect rules continue after, 0 for the first part.
	 * @return array{ok: bool, code: string, json: string, part: int, next_after: int|null, sections: list<string>, skipped: list<array{section: string, code: string}>}
	 */
	public function export( int $user, bool $documents, int $redirects_after ): array {
		$none = array(
			'ok'         => false,
			'code'       => '',
			'json'       => '',
			'part'       => 1,
			'next_after' => null,
			'sections'   => array(),
			'skipped'    => array(),
		);

		if ( ! $this->may_export( $user ) ) {
			return array_replace( $none, array( 'code' => Code::NOT_PERMITTED ) );
		}

		$sections = array();
		$skipped  = array();

		if ( $documents ) {
			foreach ( array_keys( Bundle::OPTIONS ) as $section ) {
				$read = $this->read_section( $section );

				if ( 'ok' === $read['status'] ) {
					$sections[ $section ] = $read['doc'];
				} elseif ( 'skipped' === $read['status'] ) {
					$skipped[] = array(
						'section' => $section,
						'code'    => $read['code'],
					);
				}
			}
		}

		$next = null;

		if ( Checkpoint::STATE_CURRENT === $this->marker->state() ) {
			$page = $this->repository->page( $redirects_after, self::REDIRECTS_PART );

			if ( Repository::OK === $page['status'] ) {
				$rules = array();

				foreach ( $page['items'] as $row ) {
					if ( null === $row['stored'] ) {
						// A row that is not a valid rule is not exported and not hidden.
						$skipped[] = array(
							'section' => Bundle::SECTION_REDIRECTS,
							'code'    => Code::CORRUPT_DOCUMENT,
						);

						continue;
					}

					$rules[] = RuleDefinition::of( $row['stored']['rule'], $row['stored']['schedule'] );
				}

				if ( array() !== $rules ) {
					$sections[ Bundle::SECTION_REDIRECTS ] = $rules;
				}

				$next = $page['next_after'];
			} else {
				$skipped[] = array(
					'section' => Bundle::SECTION_REDIRECTS,
					'code'    => Code::SCHEMA_UNAVAILABLE,
				);
			}
		}

		$skipped = array_slice( $skipped, 0, self::NOTES_MAX );

		if ( array() === $sections ) {
			return array_replace(
				$none,
				array(
					'code'    => Code::NOTHING_TO_DO,
					'skipped' => $skipped,
				)
			);
		}

		$part = $documents ? 1 : 2;
		$json = Bundle::to_json( $sections, $part, gmdate( 'Y-m-d\TH:i:s\Z', $this->clock->now() ) );

		if ( null === $json ) {
			return array_replace(
				$none,
				array(
					'code'    => Code::CAPACITY,
					'skipped' => $skipped,
				)
			);
		}

		// The last look at the right of the person: every read that could run a hook of another plugin, the clock and the encoding are behind us, and nothing hookable
		// happens between this question and the return. A person who lost the right meanwhile gets the refusal and nothing of what was read.
		if ( ! $this->may_export( $user ) ) {
			return array_replace( $none, array( 'code' => Code::NOT_PERMITTED ) );
		}

		return array(
			'ok'         => true,
			'code'       => '',
			'json'       => $json,
			'part'       => $part,
			'next_after' => $next,
			'sections'   => array_keys( $sections ),
			'skipped'    => $skipped,
		);
	}

	/**
	 * Whether the person may make a settings file RIGHT NOW: the permission of the kind (the security permission, which only an administrator holds) and the settings
	 * entitlement on the settings documents (the question every item of an import asks about its own option, here asked once about the settings document, which names only
	 * the site). Both are asked of the person given; nothing is cached, and nobody is impersonated. The rights are read live and can change between two questions, so the answer is not
	 * a pure function of the argument (the second question of export() is real).
	 *
	 * @param int $user The user who asks.
	 *
	 * @phpstan-impure
	 */
	public function may_export( int $user ): bool {
		if ( ! $this->rights->may_run( Operation::KIND_SETTINGS, $user ) ) {
			return false;
		}

		$probe = Item::make( 1, Item::TARGET_OPTION, Item::OBJECT_SITE, 0, Bundle::OPTIONS[ Bundle::SECTION_SETTINGS ], array( new FieldChange( 'doc', null, '{}', Bundle::SECTION_SETTINGS, 'a' ) ), '', $this->blog, 0, array( Bundle::SECTION_SETTINGS ), $this->site, array() );

		return '' === $this->rights->refusal( $probe, $user );
	}

	/**
	 * Plans the import of a settings file: one operation part (at most Capacity::OBJECTS items), or a refusal of the whole file.
	 *
	 * @param string $json The text of the file.
	 * @param string $mode Provider::KEEP or Provider::OVERWRITE.
	 * @param int    $user The user who asks.
	 */
	public function plan_import( string $json, string $mode, int $user ): Plan {
		$mode    = in_array( $mode, Provider::MODES, true ) ? $mode : Provider::KEEP;
		$request = array(
			'op'    => 'bundle',
			'scope' => 'bundle',
			'mode'  => $mode,
		);

		if ( ! $this->rights->may_run( Operation::KIND_SETTINGS, $user ) ) {
			return Plan::refused( Code::NOT_PERMITTED, $request );
		}

		$types  = $this->support->post_types();
		$parsed = Bundle::parse( $json, $types, $this->support->taxonomies(), self::usable_special_types( $types ) );

		if ( ! $parsed['ok'] ) {
			return Plan::refused( $parsed['code'], $request + array( 'issues' => $parsed['issues'] ) );
		}

		$request['version'] = $parsed['version'];
		$request['part']    = $parsed['part'];

		// The templates of a file are NEW data of this site: each is judged strictly against the registry of ACF variables the site will have once the file is applied (the mapping of
		// its settings section when that is applied in this mode, else the mapping the site has now), whatever the order of the sections of the file. The stored library is read
		// the other way (a variable whose mapping is gone stays as written), but a file never brings one in.
		$problem = $this->template_problem( $parsed['sections'], $mode );

		if ( null !== $problem ) {
			return Plan::refused( $problem['code'], $request + array( 'issues' => $problem['issues'] ) );
		}

		$items   = array();
		$changes = array();
		$more    = 0;
		$kept    = array();
		$status  = array();
		$notes   = $parsed['notes'];

		foreach ( $parsed['sections'] as $section => $value ) {
			if ( Bundle::SECTION_REDIRECTS === $section ) {
				continue;
			}

			$made = $this->document_item( $section, $value, $mode, count( $items ) + 1 );

			if ( null !== $made['code'] ) {
				return Plan::refused( $made['code'], $request + array( 'section' => $section ) );
			}

			$status[ $section ] = $made['status'];

			foreach ( $made['changes'] as $change ) {
				if ( count( $changes ) < SettingsDiff::MAX_CHANGES ) {
					$changes[] = $change;
				} else {
					++$more;
				}
			}

			$more += $made['more'];
			$kept  = array_merge( $kept, $made['kept'] );

			foreach ( $made['losses'] as $loss ) {
				$notes[] = $loss;
			}

			if ( null !== $made['item'] ) {
				$items[] = $made['item'];
			}
		}

		if ( isset( $parsed['sections'][ Bundle::SECTION_REDIRECTS ] ) && is_array( $parsed['sections'][ Bundle::SECTION_REDIRECTS ] ) ) {
			$plan = $this->redirects->plan_definitions( $parsed['sections'][ Bundle::SECTION_REDIRECTS ], count( $items ) + 1, 'bundle' );

			if ( ! $plan->is_ok() ) {
				return Plan::refused( $plan->code, $request + array( 'section' => Bundle::SECTION_REDIRECTS ) );
			}

			$status[ Bundle::SECTION_REDIRECTS ] = array() === $plan->items ? 'unchanged' : 'changed';
			$request['redirects']                = $plan->request['redirects'] ?? array();

			foreach ( $plan->items as $item ) {
				$items[] = $item;
			}
		}

		$request['sections'] = $status;
		$request['changes']  = $changes;
		$request['more']     = $more;
		$request['kept']     = array_slice( $kept, 0, self::NOTES_MAX );
		$request['ignored']  = array_map(
			static fn ( Loss $loss ): array => array(
				'code'  => $loss->code,
				'field' => $loss->field,
			),
			array_slice( $notes, 0, self::NOTES_MAX )
		);

		if ( array() === $items ) {
			return Plan::refused( Code::NOTHING_TO_DO, $request );
		}

		if ( count( $items ) > Capacity::OBJECTS ) {
			return Plan::refused( Code::CAPACITY, $request );
		}

		$bytes = 0;

		foreach ( $items as $item ) {
			// All or nothing: one object or document the person may not write refuses the whole file, before anything is stored.
			if ( '' !== $this->rights->refusal( $item, $user ) ) {
				return Plan::refused( Code::NOT_PERMITTED, $request );
			}

			if ( $item->size() > Capacity::ITEM_BYTES ) {
				return Plan::refused( Code::ITEM_TOO_LARGE, $request );
			}

			$bytes += $item->size();
		}

		if ( $bytes > Capacity::item_budget() - self::HEADER_ROOM ) {
			return Plan::refused( Code::CAPACITY, $request );
		}

		// Items are indexed in order, from 1.
		$ordered = array();

		foreach ( $items as $position => $item ) {
			$ordered[] = $item->with( array( 'index' => $position + 1 ) );
		}

		return Plan::ok( $ordered, $request, null );
	}

	/**
	 * One document of the allowlist as a file holds it.
	 *
	 * @param string $section One of Bundle::OPTIONS' keys.
	 * @return array{status: string, doc: array<string, mixed>, code: string} status "ok", "absent" (nothing is stored: left out) or "skipped" (stored, and not exported: the code says why).
	 */
	private function read_section( string $section ): array {
		$none = array(
			'status' => 'absent',
			'doc'    => array(),
			'code'   => '',
		);
		$read = VerifiedReads::option( Bundle::OPTIONS[ $section ] );

		if ( ! $read['ok'] ) {
			return array_replace(
				$none,
				array(
					'status' => 'skipped',
					'code'   => Code::READ_FAILED,
				)
			);
		}

		if ( null === $read['value'] ) {
			return $none;
		}

		$skipped = array_replace(
			$none,
			array(
				'status' => 'skipped',
				'code'   => Code::BLOCKED_DOCUMENT,
			)
		);

		if ( Bundle::SECTION_SETTINGS === $section ) {
			$decoded = SafeData::stored( $read['value'] );

			return ! $decoded['ok'] || Versioning::settings( $decoded['value'], false )->is_blocked() ? $skipped : array(
				'status' => 'ok',
				'doc'    => Bundle::settings_for_file( Settings::from_stored( $decoded['value'] ) ),
				'code'   => '',
			);
		}

		if ( Bundle::SECTION_NOTFOUND === $section ) {
			$decoded = SafeData::stored( $read['value'] );

			return $decoded['ok'] && MonitorSettings::STATE_CURRENT === MonitorSettings::state( $decoded['value'] ) ? array(
				'status' => 'ok',
				'doc'    => MonitorSettings::from_stored( $decoded['value'] )->to_array(),
				'code'   => '',
			) : $skipped;
		}

		if ( in_array( $section, Bundle::MODULE_SECTIONS, true ) ) {
			$module = self::module_state( $section, $read['value'] );

			if ( '' !== $module['code'] || null === $module['object'] ) {
				return array_replace(
					$none,
					array(
						'status' => 'skipped',
						'code'   => '' !== $module['code'] ? $module['code'] : Code::CORRUPT_DOCUMENT,
					)
				);
			}

			return array(
				'status' => 'ok',
				'doc'    => ModulePrefs::project( $section, $module['object']->to_array() ),
				'code'   => '',
			);
		}

		$document = JsonOption::interpret( $read['value'] )['document'];

		if ( null === $document ) {
			return $skipped;
		}

		if ( Bundle::SECTION_LOCAL === $section ) {
			$prefs = LocalPrefs::from_stored( $document );

			return null === $prefs ? $skipped : array(
				'status' => 'ok',
				'doc'    => $prefs->to_array(),
				'code'   => '',
			);
		}

		if ( Bundle::SECTION_COMMERCE === $section ) {
			$prefs = CommercePrefs::from_stored( $document );

			return null === $prefs ? $skipped : array(
				'status' => 'ok',
				'doc'    => $prefs->to_array(),
				'code'   => '',
			);
		}

		$templates = TemplateDocument::from_array( $document );

		return TemplateDocument::CURRENT === $templates['state'] ? array(
			'status' => 'ok',
			'doc'    => $templates['document']->to_array(),
			'code'   => '',
		) : $skipped;
	}

	/**
	 * Judges the templates of a file against the ACF variables the site will have after the file is applied. Nothing is written. A file without a library, or with a library whose templates
	 * use no unregistered variable, has no problem (null). The registry is the one of the settings document as it would be stored after the settings section of the same file is applied in
	 * this mode (SettingsDiff::apply(), so "keep" leaves a mapping the site already has), else the registry of the stored settings. An unreadable or unwritable stored settings document is a
	 * refusal of the whole file, as it is for the settings section itself.
	 *
	 * @param array<string, mixed> $sections The sections as Bundle::parse() read them.
	 * @param string               $mode     Provider::KEEP or Provider::OVERWRITE.
	 * @return array{code: string, issues: list<array{path: string, code: string}>}|null
	 */
	private function template_problem( array $sections, string $mode ): ?array {
		$library = $sections[ Bundle::SECTION_TEMPLATES ] ?? null;

		if ( ! is_array( $library ) || ! is_array( $library['templates'] ?? null ) || array() === $library['templates'] ) {
			return null;
		}

		$stored = VerifiedReads::option( Bundle::OPTIONS[ Bundle::SECTION_SETTINGS ] );

		if ( ! $stored['ok'] ) {
			return array(
				'code'   => Code::READ_FAILED,
				'issues' => array(),
			);
		}

		$decoded = null === $stored['value'] ? array(
			'ok'    => true,
			'value' => null,
		) : SafeData::stored( $stored['value'] );

		if ( ! $decoded['ok'] ) {
			return array(
				'code'   => Code::CORRUPT_DOCUMENT,
				'issues' => array(),
			);
		}

		$verdict = Versioning::settings( $decoded['value'], true );

		if ( $verdict->is_blocked() ) {
			return array(
				'code'   => self::blocked_code( $verdict ),
				'issues' => array(),
			);
		}

		$settings = Settings::from_stored( $decoded['value'] );
		$patch    = $sections[ Bundle::SECTION_SETTINGS ] ?? null;
		$after    = is_array( $patch ) ? Settings::from_stored( SettingsDiff::apply( $settings, $patch, $mode )['doc'] ) : $settings;
		$names    = $after->acf_tokens();
		$groups   = 2 === ( $library['v'] ?? 1 );
		$issues   = array();

		foreach ( $library['templates'] as $position => $template ) {
			$read = Template::read( $template, 'sections.schema_templates.templates.' . $position, true, $groups, $names );

			foreach ( $read['issues'] as $issue ) {
				if ( 'unknown_token' === $issue->code && count( $issues ) < 12 ) {
					$issues[] = array(
						'path' => $issue->path,
						'code' => $issue->code,
					);
				}
			}
		}

		return array() === $issues ? null : array(
			'code'   => Code::BUNDLE_INVALID,
			'issues' => $issues,
		);
	}

	/**
	 * The item of one document section against what is stored now.
	 *
	 * @param string $section One of Bundle::OPTIONS' keys.
	 * @param mixed  $value   The section as Bundle::parse() read it: for "settings" and the three sections of version 2 a patch, else the complete document.
	 * @param string $mode    Provider::KEEP or Provider::OVERWRITE.
	 * @param int    $index   The index the item gets.
	 * @return array{code: string|null, status: string, item: Item|null, changes: list<array{f: string, b: mixed, a: mixed, t: bool}>, more: int, kept: list<string>, losses: list<Loss>} "code" is a Code word when the whole file must be refused (the stored document cannot be read or written safely), null otherwise.
	 */
	private function document_item( string $section, mixed $value, string $mode, int $index ): array {
		$out = array(
			'code'    => null,
			'status'  => 'unchanged',
			'item'    => null,
			'changes' => array(),
			'more'    => 0,
			'kept'    => array(),
			'losses'  => array(),
		);

		if ( ! is_array( $value ) ) {
			return array_replace( $out, array( 'code' => Code::BUNDLE_INVALID ) );
		}

		$option = Bundle::OPTIONS[ $section ];
		$stored = VerifiedReads::option( $option );

		if ( ! $stored['ok'] ) {
			return array_replace( $out, array( 'code' => Code::READ_FAILED ) );
		}

		$raw    = $stored['value'];
		$before = array();
		$after  = array();
		$kept   = array();

		// The three sections of version 2 are merged into the document that is stored now, field by field (see module_item()).
		if ( in_array( $section, Bundle::MODULE_SECTIONS, true ) ) {
			return $this->module_item( $section, $value, $mode, $index, $option, $raw, $out );
		}

		if ( Bundle::SECTION_SETTINGS === $section ) {
			$decoded = null === $raw ? array(
				'ok'    => true,
				'value' => null,
			) : SafeData::stored( $raw );

			// The stored text is decoded as plain data before the version is judged; one that cannot be read that way is a damaged document, never "no document".
			if ( ! $decoded['ok'] ) {
				return array_replace( $out, array( 'code' => Code::CORRUPT_DOCUMENT ) );
			}

			$current = $decoded['value'];
			$verdict = Versioning::settings( $current, true );

			if ( $verdict->is_blocked() ) {
				return array_replace( $out, array( 'code' => self::blocked_code( $verdict ) ) );
			}

			$settings = Settings::from_stored( $current );
			$applied  = SettingsDiff::apply( $settings, $value, $mode );
			$before   = $settings->to_array();
			$after    = $applied['doc'];
			$kept     = $applied['kept'];

			// What the file would leave stored has to be a document that reads back as itself: in "keep" a mapping the site already has is not replaced, so a template of the file that
			// uses a variable of the mapping that was NOT applied is never written next to it.
			if ( Settings::from_stored( $after )->to_array() !== $after ) {
				return array_replace( $out, array( 'code' => Code::BUNDLE_INVALID ) );
			}
		} else {
			$read = $this->current_document( $section, $raw );

			if ( null === $read ) {
				return array_replace( $out, array( 'code' => Code::BLOCKED_DOCUMENT ) );
			}

			$before = $read['doc'];
			$after  = $value;

			if ( Bundle::SECTION_TEMPLATES === $section && ( ! isset( $value['templates'] ) || array() === $value['templates'] ) ) {
				// An empty library is nothing to import (replacing a library with nothing is the removal of every template, which is not what a file is for).
				return $out;
			}

			// Keep: a document that the person already configured (it exists and is not the default) is not replaced by a different one.
			if ( Provider::KEEP === $mode && $read['customised'] && ! Canon::same( $before, $after ) ) {
				return array_replace(
					$out,
					array(
						'status' => 'kept',
						'kept'   => array( $section ),
						'losses' => array( new Loss( Code::TARGET_HAS_VALUE, $section ) ),
					)
				);
			}
		}

		$text = Bundle::is_serialized( $section ) ? maybe_serialize( $after ) : JsonOption::encode( $after );

		if ( null === $text || ( Bundle::SECTION_TEMPLATES === $section && strlen( $text ) > Limits::TEMPLATE_DOCUMENT_BYTES ) ) {
			return array_replace( $out, array( 'code' => Code::CAPACITY ) );
		}

		$diff = SettingsDiff::changes( $before, $after, $section );

		if ( Canon::same( $raw, $text ) || array() === $diff['changes'] ) {
			return array_replace(
				$out,
				array(
					'kept'   => $kept,
					'losses' => self::kept_losses( $kept ),
				)
			);
		}

		$item = Item::make( $index, Item::TARGET_OPTION, Item::OBJECT_SITE, 0, $option, array( new FieldChange( 'doc', $raw, $text, $section, 'a' ) ), '', $this->blog, 0, array( $section ), $this->site, self::kept_losses( $kept ) );

		return array_replace(
			$out,
			array(
				'status'  => 'changed',
				'item'    => $item,
				'changes' => $diff['changes'],
				'more'    => $diff['more'],
				'kept'    => $kept,
				'losses'  => self::kept_losses( $kept ),
			)
		);
	}

	/**
	 * The document of a module as it is stored now (the default when nothing is stored), and whether the person configured it (it exists and is not the default).
	 * Null when what is stored cannot be written over safely (a newer version, damaged).
	 *
	 * @param string      $section One of Bundle::OPTIONS' keys (not "settings").
	 * @param string|null $raw     The exact stored text, null when there is none.
	 * @return array{doc: array<string, mixed>, customised: bool}|null
	 */
	private function current_document( string $section, ?string $raw ): ?array {
		if ( Bundle::SECTION_NOTFOUND === $section ) {
			$decoded = null === $raw ? array(
				'ok'    => true,
				'value' => null,
			) : SafeData::stored( $raw );

			if ( ! $decoded['ok'] ) {
				return null;
			}

			$value = $decoded['value'];
			$state = MonitorSettings::state( $value );

			if ( ! in_array( $state, array( MonitorSettings::STATE_ABSENT, MonitorSettings::STATE_CURRENT ), true ) ) {
				return null;
			}

			$doc = MonitorSettings::from_stored( $value )->to_array();

			return array(
				'doc'        => $doc,
				'customised' => MonitorSettings::STATE_CURRENT === $state && ! Canon::same( $doc, MonitorSettings::defaults() ),
			);
		}

		$document = null === $raw ? null : JsonOption::interpret( $raw )['document'];

		if ( null !== $raw && null === $document ) {
			return null;
		}

		if ( Bundle::SECTION_LOCAL === $section ) {
			$prefs = null === $document ? LocalPrefs::defaults() : LocalPrefs::from_stored( $document );

			return null === $prefs ? null : array(
				'doc'        => $prefs->to_array(),
				'customised' => null !== $document && ! Canon::same( $prefs->to_array(), LocalPrefs::defaults()->to_array() ),
			);
		}

		if ( Bundle::SECTION_COMMERCE === $section ) {
			$prefs = null === $document ? CommercePrefs::defaults() : CommercePrefs::from_stored( $document );

			return null === $prefs ? null : array(
				'doc'        => $prefs->to_array(),
				'customised' => null !== $document && ! Canon::same( $prefs->to_array(), CommercePrefs::defaults()->to_array() ),
			);
		}

		$templates = TemplateDocument::from_array( $document );

		if ( ! in_array( $templates['state'], array( TemplateDocument::ABSENT, TemplateDocument::CURRENT ), true ) ) {
			return null;
		}

		return array(
			'doc'        => $templates['document']->to_array(),
			'customised' => $templates['document']->count() > 0,
		);
	}

	/**
	 * The item of one of the three sections of version 2: the portable fields of the file MERGED into the document that is stored now (a fresh, valid copy of it), so that what
	 * only the site decides (the switch of the module, the verification codes, the identity of the publication and the channel, the revision, the epoch and the queue of the
	 * link checker) is exactly what it was. Only what the module itself can store is stored, as the exact text it stores; the preview lists the portable fields that change and
	 * nothing else.
	 *
	 * @param string               $section One of Bundle::MODULE_SECTIONS.
	 * @param array<string, mixed> $patch   The portable fields of the file, as Bundle::parse() read them.
	 * @param string               $mode    Provider::KEEP or Provider::OVERWRITE.
	 * @param int                  $index   The index the item gets.
	 * @param string               $option  The option the section is stored in.
	 * @param string|null          $raw     The exact stored text, null when nothing is stored.
	 * @param array<string, mixed> $out     The empty answer of document_item().
	 * @return array{code: string|null, status: string, item: Item|null, changes: list<array{f: string, b: mixed, a: mixed, t: bool}>, more: int, kept: list<string>, losses: list<Loss>} "code" is a Code word when the whole file must be refused: the stored document is of a newer version, damaged, or the module refuses the result.
	 *
	 * @phpstan-param array{code: null, status: string, item: null, changes: list<array{f: string, b: mixed, a: mixed, t: bool}>, more: int, kept: list<string>, losses: list<Loss>} $out
	 */
	private function module_item( string $section, array $patch, string $mode, int $index, string $option, ?string $raw, array $out ): array {
		$module = self::module_state( $section, $raw );

		if ( '' !== $module['code'] || null === $module['object'] ) {
			return array_replace( $out, array( 'code' => '' !== $module['code'] ? $module['code'] : Code::CORRUPT_DOCUMENT ) );
		}

		$current = $module['object'];
		$merged  = match ( true ) {
			$current instanceof TechnicalSettings => ModulePrefs::merge_technical( $current, $patch, $mode ),
			$current instanceof CrawlerConfig => ModulePrefs::merge_crawler( $current, $patch, $mode ),
			$current instanceof SpecialConfig => ModulePrefs::merge_special( $current, $patch, $mode ),
			default => null,
		};

		// The module's own rules refused the merged document as a whole: nothing of this section is written and the whole file is refused.
		if ( null === $merged ) {
			return array_replace( $out, array( 'code' => Code::BUNDLE_INVALID ) );
		}

		$text = JsonOption::encode( $merged['doc'] );

		if ( null === $text || strlen( $text ) > self::module_limit( $section ) ) {
			return array_replace( $out, array( 'code' => Code::CAPACITY ) );
		}

		$kept = array_map( static fn ( string $path ): string => $section . '.' . $path, $merged['kept'] );
		$diff = SettingsDiff::changes( ModulePrefs::project( $section, $current->to_array() ), ModulePrefs::project( $section, $merged['doc'] ), $section );

		// Nothing portable differs: the stored text stays as it is (a document that is absent is not created just to hold the defaults).
		if ( array() === $diff['changes'] || Canon::same( $raw, $text ) ) {
			return array_replace(
				$out,
				array(
					'status' => array() === $kept ? 'unchanged' : 'kept',
					'kept'   => $kept,
					'losses' => self::kept_losses( $kept ),
				)
			);
		}

		$item = Item::make( $index, Item::TARGET_OPTION, Item::OBJECT_SITE, 0, $option, array( new FieldChange( 'doc', $raw, $text, $section, 'a' ) ), '', $this->blog, 0, array( $section ), $this->site, self::kept_losses( $kept ) );

		return array_replace(
			$out,
			array(
				'status'  => 'changed',
				'item'    => $item,
				'changes' => $diff['changes'],
				'more'    => $diff['more'],
				'kept'    => $kept,
				'losses'  => self::kept_losses( $kept ),
			)
		);
	}

	/**
	 * What is stored in the option of one of the three sections of version 2, read through the strict reader of its module: the document (the defaults when nothing is stored), or
	 * the word of why it cannot be used.
	 *
	 * @param string      $section One of Bundle::MODULE_SECTIONS.
	 * @param string|null $raw     The exact stored text, null when nothing is stored.
	 * @return array{code: string, object: TechnicalSettings|CrawlerConfig|SpecialConfig|null} "code" is empty when the document can be used, else future_document (a newer version) or corrupt_document (not a document of this release, or not the canonical text).
	 */
	private static function module_state( string $section, ?string $raw ): array {
		$read = JsonOption::interpret( $raw );

		if ( JsonOption::INVALID === $read['status'] ) {
			return self::module_answer( Code::CORRUPT_DOCUMENT, null );
		}

		return match ( $section ) {
			Bundle::SECTION_TECHNICAL => self::technical_state( $read['document'] ),
			Bundle::SECTION_CRAWLER => self::crawler_state( $read['document'] ),
			default => self::special_state( $read['document'] ),
		};
	}

	/**
	 * The stored settings of the technical module.
	 *
	 * @param array<array-key, mixed>|null $document The decoded stored document, null when nothing is stored.
	 * @return array{code: string, object: TechnicalSettings|CrawlerConfig|SpecialConfig|null}
	 */
	private static function technical_state( ?array $document ): array {
		$state = TechnicalSettings::inspect( $document );

		if ( TechnicalSettings::ABSENT === $state ) {
			return self::module_answer( '', TechnicalSettings::defaults() );
		}

		if ( TechnicalSettings::NEWER === $state ) {
			return self::module_answer( Code::FUTURE_DOCUMENT, null );
		}

		$settings = TechnicalSettings::CURRENT === $state && null !== $document ? TechnicalSettings::from_document( $document ) : null;

		return null === $settings ? self::module_answer( Code::CORRUPT_DOCUMENT, null ) : self::module_answer( '', $settings );
	}

	/**
	 * The stored configuration of the link checker.
	 *
	 * @param array<array-key, mixed>|null $document The decoded stored document, null when nothing is stored.
	 * @return array{code: string, object: TechnicalSettings|CrawlerConfig|SpecialConfig|null}
	 */
	private static function crawler_state( ?array $document ): array {
		$state = CrawlerConfig::inspect( $document );

		if ( CrawlerConfig::ABSENT === $state ) {
			return self::module_answer( '', CrawlerConfig::defaults() );
		}

		if ( CrawlerConfig::NEWER === $state ) {
			return self::module_answer( Code::FUTURE_DOCUMENT, null );
		}

		$config = CrawlerConfig::CURRENT === $state ? CrawlerConfig::from_stored( $document ) : null;

		return null === $config ? self::module_answer( Code::CORRUPT_DOCUMENT, null ) : self::module_answer( '', $config );
	}

	/**
	 * The stored configuration of the news, video and podcast outputs.
	 *
	 * @param array<array-key, mixed>|null $document The decoded stored document, null when nothing is stored.
	 * @return array{code: string, object: TechnicalSettings|CrawlerConfig|SpecialConfig|null}
	 */
	private static function special_state( ?array $document ): array {
		$state = SpecialConfig::inspect( $document );

		if ( SpecialConfig::ABSENT === $state ) {
			return self::module_answer( '', SpecialConfig::defaults() );
		}

		if ( SpecialConfig::NEWER === $state ) {
			return self::module_answer( Code::FUTURE_DOCUMENT, null );
		}

		$config = SpecialConfig::CURRENT === $state ? SpecialConfig::from_stored( $document ) : null;

		return null === $config ? self::module_answer( Code::CORRUPT_DOCUMENT, null ) : self::module_answer( '', $config );
	}

	/**
	 * The answer of module_state().
	 *
	 * @param string                                             $code     Empty, or the word of why the document cannot be used.
	 * @param TechnicalSettings|CrawlerConfig|SpecialConfig|null $document The document, null when it cannot be used.
	 * @return array{code: string, object: TechnicalSettings|CrawlerConfig|SpecialConfig|null}
	 */
	private static function module_answer( string $code, TechnicalSettings|CrawlerConfig|SpecialConfig|null $document ): array {
		return array(
			'code'   => $code,
			'object' => $document,
		);
	}

	/**
	 * The most bytes the stored text of one of the three sections of version 2 may have: the module's own bound, and never more than an item of a journal holds.
	 *
	 * @param string $section One of Bundle::MODULE_SECTIONS.
	 */
	private static function module_limit( string $section ): int {
		return match ( $section ) {
			Bundle::SECTION_TECHNICAL => min( TechnicalLimits::DOCUMENT_BYTES, Capacity::ITEM_BYTES ),
			Bundle::SECTION_SPECIAL => min( SpecialLimits::CONFIG_BYTES, Capacity::ITEM_BYTES ),
			default => Capacity::ITEM_BYTES,
		};
	}

	/**
	 * The post types a news sitemap, a video sitemap or a podcast feed of this site may read: the supported ones that are registered, viewable and not the media library (the module's
	 * own question, PostJudge::is_usable_type()).
	 *
	 * @param array<int, string> $types The post types this site handles.
	 * @return list<string>
	 *
	 * @phpstan-param list<string> $types
	 */
	private static function usable_special_types( array $types ): array {
		return array_values( array_filter( $types, static fn ( string $type ): bool => PostJudge::is_usable_type( $type ) ) );
	}

	/**
	 * The notes for the settings that were kept.
	 *
	 * @param array<int, string> $kept The paths that were kept.
	 * @return list<Loss>
	 *
	 * @phpstan-param list<string> $kept
	 */
	private static function kept_losses( array $kept ): array {
		$losses = array();

		foreach ( $kept as $path ) {
			$losses[] = new Loss( Code::TARGET_HAS_VALUE, substr( $path, 0, Loss::FIELD_MAX ) );
		}

		return $losses;
	}

	/**
	 * The word of a decision that blocks writing the settings document.
	 *
	 * @param VersionDecision $decision A blocked decision.
	 */
	private static function blocked_code( VersionDecision $decision ): string {
		return match ( $decision->code ) {
			VersionDecision::FUTURE_VERSION => Code::FUTURE_DOCUMENT,
			VersionDecision::CORRUPT_DOCUMENT => Code::CORRUPT_DOCUMENT,
			default => Code::BLOCKED_DOCUMENT,
		};
	}
}
