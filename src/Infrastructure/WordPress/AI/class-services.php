<?php
/**
 * Builds the AI services of a site.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\AI;

use Closure;
use MagneroSEO\Domain\AI\Applier;
use MagneroSEO\Domain\AI\Contract;
use MagneroSEO\Domain\AI\Drafts;
use MagneroSEO\Domain\AI\Ledger;
use MagneroSEO\Domain\AI\Limits;
use MagneroSEO\Domain\AI\NullApplier;
use MagneroSEO\Domain\AI\Settings;
use MagneroSEO\Domain\AI\Shape;
use MagneroSEO\Domain\Connections\CredentialVault;
use MagneroSEO\Domain\Connections\KeyMaterial;
use MagneroSEO\Domain\Connections\ServiceCredential;
use MagneroSEO\Infrastructure\Http\GuardedTransport;
use MagneroSEO\Infrastructure\Http\Transport;
use MagneroSEO\Infrastructure\Http\WordPressTransport;
use MagneroSEO\Infrastructure\WordPress\Analysis\Policy\ContentLocale;
use MagneroSEO\Infrastructure\WordPress\Connections\CompositionScope;
use MagneroSEO\Infrastructure\WordPress\Connections\Context;
use MagneroSEO\Infrastructure\WordPress\Connections\KeySource;
use MagneroSEO\Infrastructure\WordPress\Connections\OptionDocuments;
use MagneroSEO\Infrastructure\WordPress\OptionRowFrame;

/**
 * The one place that puts the AI services together, so the bootstrap names the four stored rows (the registered option names), the two permission closures, the right on a post and the applier and gets the services back.
 * No owned row is read or written and nothing is sent here: every object is only built. What is read is the configured identity (the current site and the configured home address) when no scope is given, and only under a site frame
 * pinned before that read: the four stored rows are then bound to that very frame, so a graph made on one site and first used on another answers "cannot say" instead of mixing the two. A failed, unknown or drifted
 * identity read gives permanently closed row stores, never stores that bind later. The transport is the guarded WordPress one (held to the two addresses of AnthropicPolicy, whatever transport is given); the key material comes from the
 * server unless a test gives one. No storage name is written in this class: they are all arguments. This guards the four owned rows only, not the readers of the content of a post, the permission closures or any other callback.
 *
 * - management: the settings, the key and the budget, for administrators (the closure the bootstrap gives: the connections permission);
 * - suggestions: preview, consent and run, batches, drafts, approval and rejection, for the people who may use the AI (the second closure);
 * - gateway: the one door to the model (kept so that the AI visibility family makes its calls through it, under the same consent, budget and key).
 *
 * What the composition has to do (it is not done here): list the four rows (settings autoloaded, the others not) in the register of owned data, register the module under the id "ai" with the switch that enabled() reads,
 * give the approved writer from the shared portability engine (NullApplier remains the safe fallback when no writer is available), and name the tools of AiSpec in the MCP
 * catalog with the handler that takes these services.
 */
final class Services {

	/**
	 * Creates the holder.
	 *
	 * @param Management          $management  The settings, the key and the budget.
	 * @param Suggestions         $suggestions The suggestions.
	 * @param Gateway             $gateway     The one door to the model.
	 * @param Store               $settings    The store of the settings (read by the AI visibility family to know whether a call can be made).
	 * @param BatchApprovals|null $batch The approval of a reviewed batch of drafts, the very instance of the one portability graph; null when that graph is not wired (the tool then answers "unavailable").
	 *
	 * @phpstan-param Store<Settings> $settings
	 */
	public function __construct(
		public readonly Management $management,
		public readonly Suggestions $suggestions,
		public readonly Gateway $gateway,
		public readonly Store $settings,
		public readonly ?BatchApprovals $batch = null,
	) {
	}

	/**
	 * The store of the settings: what the bootstrap reads once, from one autoloaded row, to give the module registry its choice. Nothing else of the module is built for it.
	 *
	 * @param string              $option The registered name of the settings row.
	 * @param OptionRowFrame|null $frame  The site frame the row is bound to (copied, never shared); the lazy binding of the first use when none is given.
	 * @return Store<Settings>
	 */
	public static function settings_store( string $option, ?OptionRowFrame $frame = null ): Store {
		return new Store(
			new OptionDocuments( $option, true, Limits::SETTINGS_BYTES, $frame ),
			static fn (): Settings => Settings::defaults(),
			static fn ( array $document ): ?Settings => Settings::from_stored( $document ),
			static fn ( array $document ): string => Settings::version_state( $document )
		);
	}

	/**
	 * The shared non-autoloaded draft store, also used by the portability write guard.
	 *
	 * @param string              $option The registered name of the draft row.
	 * @param OptionRowFrame|null $frame  The site frame the row is bound to (copied, never shared); the lazy binding of the first use when none is given.
	 * @return Store<Drafts>
	 */
	public static function drafts_store( string $option, ?OptionRowFrame $frame = null ): Store {
		return new Store(
			new OptionDocuments( $option, false, Limits::DRAFTS_BYTES, $frame ),
			static fn (): Drafts => Drafts::defaults(),
			static fn ( array $document ): ?Drafts => Drafts::from_stored( $document ),
			static fn ( array $document ): string => Drafts::version_state( $document )
		);
	}

	/**
	 * Whether the module switch is on, from the options cache (the row is autoloaded). A row that cannot be read, is damaged or is of a newer version is off: the module is on only for a document that says exactly so.
	 *
	 * @param string $option The registered name of the settings row.
	 */
	public static function enabled( string $option ): bool {
		$doc = self::settings_store( $option )->read( false )['doc'];

		return null !== $doc && true === $doc->enabled();
	}

	/**
	 * The services of the running site.
	 *
	 * @param Names               $names       The registered names of the rows.
	 * @param Closure             $can_manage  Returns whether the current person may manage the AI (the connections permission).
	 * @param Closure             $can_suggest Returns whether the current person may use the AI suggestions (a permission of the plugin's policy).
	 * @param Closure|null        $can_edit    Takes a person's ID and a post ID and returns whether that person may edit that post; the right "edit_post" of WordPress when none is given.
	 * @param Applier|null        $applier     The door through which an approved suggestion is written; NullApplier (nothing is written) when none is given.
	 * @param Transport|null      $transport   The transport that really sends; the WordPress one when none is given (held to the provider's two addresses either way).
	 * @param KeyMaterial|null    $key         The key material of the server; read from the server when none is given.
	 * @param string|null         $scope       The installation scope the key store is bound to; the blog ID and the configured origin when none is given (collected under the pinned frame; a given scope never skips the frame, the rows stay bound to the site this was called on).
	 * @param BatchApprovals|null $batch The batch approval of the shared portability graph, handed through unchanged; null (closed) when none is given.
	 * @param ContentLocale|null  $locale The locale of the content of a post, handed unchanged to the content reader of the suggestions (the content of a post is read in the locale of that post, asked only after the protections of the reader passed); null for the site locale, as before.
	 *
	 * @phpstan-param Closure(): bool $can_manage
	 * @phpstan-param Closure(): bool $can_suggest
	 * @phpstan-param (Closure(int, int): bool)|null $can_edit
	 */
	public static function for_site( Names $names, Closure $can_manage, Closure $can_suggest, ?Closure $can_edit = null, ?Applier $applier = null, ?Transport $transport = null, ?KeyMaterial $key = null, ?string $scope = null, ?BatchApprovals $batch = null, ?ContentLocale $locale = null ): self {
		$pinned   = OptionRowFrame::pinned();
		$context  = Context::for_request( '' );
		$source   = new KeySource();
		$captured = CompositionScope::capture( $pinned, $scope );
		$frame    = $captured->frame;
		$scope    = $captured->scope;
		$can_edit = $can_edit ?? static fn ( int $user, int $post ): bool => user_can( $user, 'edit_post', $post );
		$applier  = $applier ?? new NullApplier();
		$settings = self::settings_store( $names->settings, $frame );
		$drafts   = self::drafts_store( $names->drafts, $frame );
		$ledger   = new Store(
			new OptionDocuments( $names->ledger, false, Limits::LEDGER_BYTES, $frame ),
			static fn (): Ledger => Ledger::defaults(),
			static fn ( array $document ): ?Ledger => Ledger::from_stored( $document ),
			static fn ( array $document ): string => Shape::version_state( $document, Ledger::VERSION )
		);
		$vault    = new CredentialVault( new OptionDocuments( $names->key, false, OptionDocuments::SECRET_MAX_BYTES, $frame ), $key ?? $source->material( $scope ), ServiceCredential::ANTHROPIC_API, $names->key, $scope );
		$keys     = new KeyStore( $vault, $settings, $context );
		$client   = new AnthropicClient( new GuardedTransport( $transport ?? new WordPressTransport(), AnthropicPolicy::policy() ) );
		$gateway  = new Gateway( $settings, $ledger, $keys, $client, $context );
		// The reader of the image of an attachment is installed only while the provider's image interface is documented in the contract (Contract::images(), now true in this source; that is not an authorization: the separate default-off image setting, the explicit consent and the other guards still decide, and the reader is not run or accepted). It shares the right on a post and the locale with the text reader.
		$images = Contract::images() ? new AttachmentReader( $can_edit, $locale ) : null;

		return new self(
			new Management( $settings, $drafts, $ledger, $keys, $applier, $context, $can_manage ),
			new Suggestions( $settings, $drafts, $ledger, new ContentReader( $can_edit, $locale, $images ), $gateway, $applier, $context, $can_suggest, $can_manage ),
			$gateway,
			$settings,
			$batch
		);
	}
}
