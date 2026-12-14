<?php
/**
 * The preview of an import of the site settings of another SEO plugin: one settings document, judged by the strict schema of the settings.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Domain\Portability\Canon;
use MagneroSEO\Domain\Portability\Capacity;
use MagneroSEO\Domain\Portability\Code;
use MagneroSEO\Domain\Portability\ConvertOptions;
use MagneroSEO\Domain\Portability\FieldChange;
use MagneroSEO\Domain\Portability\Item;
use MagneroSEO\Domain\Portability\Loss;
use MagneroSEO\Domain\Portability\Provider;
use MagneroSEO\Domain\Portability\SettingsConverter;
use MagneroSEO\Domain\Portability\SettingsDiff;
use MagneroSEO\Domain\Settings;
use MagneroSEO\Domain\VersionDecision;
use MagneroSEO\Domain\Versioning;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;

/**
 * What one preview does, in this order, and what it never does:
 *
 *  1. It reads the options of the source that hold its site settings (a bounded, read-only SELECT of fixed option names, never unserialized: the reader
 *     decodes them without objects) and converts them with SettingsConverter: only what has a field in the settings of Magnero SEO, each value judged by the
 *     same strict schema as a save of the settings screen, one value at a time, so one value that is refused leaves out that value and nothing else. The
 *     identity of the site is never copied.
 *  2. It reads the settings document of this site fresh from the database (an unreadable database is a refusal, never "no document"; a document of a newer
 *     version, a damaged one, or one a write would change is a refusal, never replaced), applies the converted patch in the mode "keep" (a setting that
 *     already has a value of its own is not overwritten and is named) or "overwrite", and lists what really changes, setting by setting.
 *  3. It makes ONE item: the exact stored text of the settings option before (null when there is none) and the exact text the product itself would store
 *     after (the complete, normalised document), written later by the engine with a compare-and-swap on the exact bytes, so that a rollback puts the earlier
 *     text back only while the option still holds what this operation wrote. The right to change the settings is asked of the person.
 *
 * It writes nothing, anywhere. Nothing is ever written to the source, and no code, hook or option API of the source is used.
 */
final class SettingsPlanner {

	/**
	 * The most settings kept (not overwritten) that the summary of the request names.
	 */
	private const KEPT_MAX = 40;

	/**
	 * Creates the planner.
	 *
	 * @param Sources       $sources The readers of the four sources.
	 * @param ObjectSupport $support The supported post types and taxonomies.
	 * @param Rights        $rights  Who may write what.
	 * @param int           $blog    The ID of this site.
	 * @param string        $site    The short hash of the home address of this site.
	 */
	public function __construct(
		private readonly Sources $sources,
		private readonly ObjectSupport $support,
		private readonly Rights $rights,
		private readonly int $blog,
		private readonly string $site,
	) {
	}

	/**
	 * Plans the import of the settings of a source.
	 *
	 * @param string               $provider A Provider identifier.
	 * @param array<string, mixed> $params   mode (keep or overwrite), accept_semantic (bool).
	 * @param int                  $user     The user who asks.
	 */
	public function plan( string $provider, array $params, int $user ): Plan {
		$reader = $this->sources->reader( $provider );

		if ( null === $reader ) {
			return Plan::refused( Code::PROVIDER_UNKNOWN );
		}

		$mode    = isset( $params['mode'] ) && in_array( $params['mode'], Provider::MODES, true ) ? (string) $params['mode'] : Provider::KEEP;
		$accept  = true === ( $params['accept_semantic'] ?? false );
		$request = array(
			'op'     => 'import',
			'scope'  => Provider::SCOPE_SETTINGS,
			'mode'   => $mode,
			'accept' => $accept,
		);

		$read = $reader->settings();

		if ( 'ok' !== $read['status'] ) {
			return Plan::refused( self::source_code( $read['status'] ), $request );
		}

		$options    = new ConvertOptions( $accept, $reader->site_name_overridden(), array( Provider::TARGET_SEO ) );
		$conversion = SettingsConverter::convert( $provider, $read['source'], $options, $this->support->post_types(), $this->support->taxonomies() );

		if ( array() === $conversion['patch'] ) {
			return Plan::refused( Code::NOTHING_TO_DO, $request + array( 'stats' => self::stats( $conversion['keys'], $conversion['losses'] ) ) );
		}

		$stored = VerifiedReads::option( OwnedData::OPTION_SETTINGS );

		if ( ! $stored['ok'] ) {
			return Plan::refused( Code::READ_FAILED, $request );
		}

		$raw     = $stored['value'];
		$decoded = null === $raw ? array(
			'ok'    => true,
			'value' => null,
		) : SafeData::stored( $raw );

		// The stored text is decoded as plain data (no class is ever built from it) before the version of the document is judged; a text that cannot be read that way
		// is a damaged document, never "no document".
		if ( ! $decoded['ok'] ) {
			return Plan::refused( Code::CORRUPT_DOCUMENT, $request );
		}

		$value = $decoded['value'];

		$decision = Versioning::settings( $value, true );

		if ( $decision->is_blocked() ) {
			return Plan::refused( self::blocked_code( $decision ), $request );
		}

		$current = Settings::from_stored( $value );
		$applied = SettingsDiff::apply( $current, $conversion['patch'], $mode );
		$diff    = SettingsDiff::changes( $current->to_array(), $applied['doc'], 'settings' );
		$losses  = $conversion['losses'];

		foreach ( $applied['kept'] as $path ) {
			$losses[] = new Loss( Code::TARGET_HAS_VALUE, substr( $path, 0, Loss::FIELD_MAX ) );
		}

		$request['stats'] = self::stats( $conversion['keys'], $losses );

		if ( array() === $diff['changes'] ) {
			return Plan::refused( Code::NOTHING_TO_DO, $request + array( 'kept' => array_slice( $applied['kept'], 0, self::KEPT_MAX ) ) );
		}

		$after = maybe_serialize( $applied['doc'] );

		if ( Canon::same( $raw, $after ) ) {
			return Plan::refused( Code::NOTHING_TO_DO, $request );
		}

		$request['changes'] = $diff['changes'];
		$request['more']    = $diff['more'];
		$request['kept']    = array_slice( $applied['kept'], 0, self::KEPT_MAX );

		$item = Item::make( 1, Item::TARGET_OPTION, Item::OBJECT_SITE, 0, OwnedData::OPTION_SETTINGS, array( new FieldChange( 'doc', $raw, $after, 'settings', 'a' ) ), $provider, $this->blog, 0, $conversion['keys'], $this->site, $losses );

		if ( '' !== $this->rights->refusal( $item, $user ) ) {
			return Plan::refused( Code::NOT_PERMITTED, $request );
		}

		if ( $item->size() > Capacity::ITEM_BYTES ) {
			return Plan::refused( Code::ITEM_TOO_LARGE, $request );
		}

		return Plan::ok( array( $item ), $request, null );
	}

	/**
	 * The refusal word of a reader's status.
	 *
	 * @param string $status "absent", "large" or "unreadable".
	 */
	private static function source_code( string $status ): string {
		return match ( $status ) {
			'absent' => Code::PROVIDER_ABSENT,
			'large' => Code::SOURCE_TOO_LARGE,
			default => Code::SOURCE_UNREADABLE,
		};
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

	/**
	 * The counters of a conversion: how many values were converted and how many losses each word has.
	 *
	 * @param array<int, string> $keys   The keys of the source that supplied a value.
	 * @param array<int, Loss>   $losses The losses and notes.
	 * @return array{converted: int, losses: array<string, int>}
	 *
	 * @phpstan-param list<string> $keys
	 * @phpstan-param list<Loss>   $losses
	 */
	private static function stats( array $keys, array $losses ): array {
		$count = array();

		foreach ( $losses as $loss ) {
			$count[ $loss->code ] = ( $count[ $loss->code ] ?? 0 ) + 1;
		}

		return array(
			'converted' => count( $keys ),
			'losses'    => $count,
		);
	}
}
