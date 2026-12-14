<?php
/**
 * The one service behind the technical settings and the advanced robots directives of an object.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Technical;

use ArgumentCountError;
use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\MetaSchema;
use MagneroSEO\Domain\Robots;
use MagneroSEO\Domain\Technical\AttachmentPolicy;
use MagneroSEO\Domain\Technical\Directives;
use MagneroSEO\Domain\Technical\FeedTemplate;
use MagneroSEO\Domain\Technical\Limits;
use MagneroSEO\Domain\Technical\MediaText;
use MagneroSEO\Domain\Technical\TechnicalSettings;
use MagneroSEO\Domain\Technical\Verification;
use MagneroSEO\Infrastructure\WordPress\MetaRepository;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use ValueError;
use WP_Post;
use WP_Term;

/**
 * What the admin screen of the module, the box of an editor, and the MCP tools all call, so that the three cannot disagree. It adds no rule of its own: the rules are the domain's
 * (TechnicalSettings and MetaSchema validate everything, nothing is taken as typed text without being read), the rights are the closures of Rights, and every write is made from a fresh read.
 *
 * The site settings (snapshot(), update()): read and changed only with the SETTINGS permission, and the verification codes only by an administrator (manage_options) on top of that, for a read
 * as well as a write. A change carries the revision it was based on (the first twenty digits of the SHA-256 of the exact stored text); a stored document at another revision refuses the change as
 * STALE and nothing is written, and the write itself is a compare-and-swap on the exact stored bytes (SettingsStore), so a second writer can only cost a STALE, never an overwrite. The WHOLE patch is
 * read before anything is written: one refused value refuses the patch and names every refused field (INVALID). A stored document of a newer version, a damaged one or one that is not exactly
 * what this build writes is BLOCKED: it is shown as blocked, never read for output and never replaced. dry_run does the same checks and writes nothing.
 *
 * The directives of an object (object_robots(), update_object_robots()): the eight "robots_*" fields of the SEO document that the product already keeps for a post or a term (MetaSchema), read and
 * changed only by a person who has the WordPress right on THAT object and the content permission (Rights::post(), Rights::term()), asked first, for a preview and a dry run as well. A change
 * carries the revision of the eight fields it was based on, and a read, a revision and a write all use the same fresh read of the row (MetaRepository::fresh(), never the cache). The revision covers
 * the eight robots fields only, and that is enough because every write is a compare-and-swap on the exact bytes of the WHOLE row (MetaRepository::patch_from()): a change of the robots fields
 * since the caller read them is STALE and nothing is written; a change of any other SEO field in the same instant only makes the write refuse, and the next attempt (at most three, each with a fresh
 * read and a fresh check of the revision) merges the change into the document as it is then, so the other field is kept. A caller's stale intent is never applied on top of a newer robots state, and
 * only a write that was refused as stale (the row is proven to differ from what was read) is attempted again: a write that failed or whose outcome is ambiguous (the row may or may not have changed, the
 * database did not answer, a competing insert may remain) is never retried. A document of a newer, unknown, damaged, doubled, NULL or oversize row is BLOCKED and never rewritten; a database that did not
 * answer provably (a read or the readback of a write) is FAILED, never "no row", and a failed or ambiguous write is FAILED and announces nothing; a change that changes nothing is UNCHANGED. A
 * dry run reads and writes nothing else. The only announcement is the product's "magneroseo_meta_written", once, after the row was read back; whether every listener of it ran is in the answer of the
 * repository (events) and is not passed on here. Limit: a writer that still uses MetaRepository::patch() (the SEO box, the REST route, the MCP object tools) reads and merges through the cache and can
 * overwrite this write in its own window; this method cannot prevent that. Fields other than the eight are refused here (the other SEO fields have their own tools).
 *
 * Nothing here writes on a read, requests anything over the network or takes a name of an option, a hook or a table as input.
 */
final class Management {

	/**
	 * How many times a change of an object's robots fields is tried when the row changed between the read and the write (each attempt reads again and checks the revision again).
	 */
	private const WRITE_ATTEMPTS = 3;

	/**
	 * Creates the service.
	 *
	 * @param SettingsStore  $store   The settings of the module.
	 * @param Rights         $rights  Who may do what.
	 * @param MetaRepository $posts   The SEO documents of posts.
	 * @param MetaRepository $terms   The SEO documents of terms.
	 * @param ObjectSupport  $support The supported post types and taxonomies.
	 */
	public function __construct(
		private readonly SettingsStore $store,
		private readonly Rights $rights,
		private readonly MetaRepository $posts,
		private readonly MetaRepository $terms,
		private readonly ObjectSupport $support,
	) {
	}

	/**
	 * The words and lists the screens and the tools offer: nothing is stored here.
	 *
	 * @return array<string, mixed>
	 */
	public static function catalog(): array {
		return array(
			'robots'       => array(
				'flags'          => Directives::FLAGS,
				'image_previews' => Directives::IMAGE_PREVIEWS,
				'number_max'     => Directives::NUMBER_MAX,
				'note'           => 'noarchive is a historical directive that Google no longer uses; it is kept because other engines may read it.',
			),
			'attachments'  => array(
				'policies'  => AttachmentPolicy::POLICIES,
				'fallbacks' => AttachmentPolicy::FALLBACKS,
			),
			'media'        => array(
				'tokens'         => MediaText::TOKENS,
				'template_chars' => Limits::MEDIA_TEMPLATE_CHARS,
			),
			'verification' => array(
				'providers' => Verification::PROVIDERS,
				'labels'    => Verification::LABELS,
				'max_bytes' => Limits::VERIFICATION_CODE_BYTES,
			),
			'feed'         => array(
				'tokens'         => FeedTemplate::TOKENS,
				'robots'         => FeedTemplate::ROBOTS,
				'template_chars' => Limits::FEED_TEMPLATE_CHARS,
			),
			'links'        => array(
				'prefixes_max' => Limits::LINK_PREFIXES,
				'prefix_bytes' => Limits::LINK_PREFIX_BYTES,
				'hosts_max'    => Limits::LINK_HOSTS,
				'host_bytes'   => Limits::LINK_HOST_BYTES,
				'list_bytes'   => Limits::LINK_LIST_BYTES,
				'note'         => 'Only links in the content of posts on public pages are changed, when the page is shown. A target the author wrote is kept; relative paths such as "page" or "../page" are left as they are.',
			),
		);
	}

	/**
	 * The settings as they are stored, with their revision; null when the current person may not read them.
	 *
	 * @return array<string, mixed>|null
	 */
	public function snapshot(): ?array {
		if ( ! $this->rights->settings() ) {
			return null;
		}

		$fresh = $this->store->fresh();

		return array(
			'state'    => $fresh['state'],
			'revision' => SettingsStore::revision_of( $fresh['raw'] ),
			'settings' => null === $fresh['settings'] ? null : $this->shape( $fresh['settings'] ),
		);
	}

	/**
	 * Changes the settings of the site, or checks and previews the change with $dry.
	 *
	 * @param array<array-key, mixed> $patch             The keys to change (see TechnicalSettings).
	 * @param string                  $expected_revision The revision the change is based on.
	 * @param bool                    $dry               Whether to only check and preview.
	 */
	public function update( array $patch, string $expected_revision, bool $dry ): Result {
		if ( ! $this->rights->settings() || ( array_key_exists( 'verification', $patch ) && ! $this->rights->administrator() ) ) {
			return new Result( Result::FORBIDDEN );
		}

		$basis = $this->store->fresh();

		if ( null === $basis['settings'] || ! in_array( $basis['state'], array( TechnicalSettings::ABSENT, TechnicalSettings::CURRENT ), true ) ) {
			return new Result( Result::BLOCKED );
		}

		$revision = SettingsStore::revision_of( $basis['raw'] );

		if ( ! hash_equals( $revision, $expected_revision ) ) {
			return new Result( Result::STALE, array(), array(), $revision );
		}

		$applied = $basis['settings']->with_patch( $patch );

		if ( null === $applied['settings'] ) {
			return new Result( Result::INVALID, array(), $applied['issues'], $revision );
		}

		$after = $applied['settings'];
		$data  = array(
			'changed'  => $after->to_array() !== $basis['settings']->to_array(),
			'settings' => $this->shape( $after ),
		);

		if ( ! $data['changed'] ) {
			return new Result( Result::UNCHANGED, $data, array(), $revision );
		}

		if ( $dry ) {
			return new Result( Result::OK, array( 'dry_run' => true ) + $data, array(), $revision );
		}

		$saved = $this->store->save( $after, $basis );

		if ( SettingsStore::SAVED !== $saved ) {
			return new Result(
				match ( $saved ) {
					SettingsStore::BLOCKED => Result::BLOCKED,
					SettingsStore::STALE => Result::STALE,
					default => Result::FAILED,
				},
				array(),
				array(),
				SettingsStore::revision_of( $this->store->fresh()['raw'] )
			);
		}

		return new Result( Result::OK, $data, array(), SettingsStore::revision_of( $this->store->fresh()['raw'] ) );
	}

	/**
	 * What an object states about the advanced robots directives, what the site states, what holds for the object and the directives it adds on top of an empty tag.
	 *
	 * @param string $type "post" or "term".
	 * @param int    $id   The post or term ID.
	 */
	public function object_robots( string $type, int $id ): Result {
		$checked = $this->checked( $type, $id );

		if ( $checked instanceof Result ) {
			return $checked;
		}

		$basis = $checked->fresh( $id );

		// The database did not answer provably: this is not an object without a row, so nothing is shown as if it were.
		if ( MetaRepository::FRESH_UNAVAILABLE === $basis['state'] ) {
			return new Result( Result::FAILED );
		}

		if ( MetaRepository::FRESH_BLOCKED === $basis['state'] ) {
			return new Result( Result::BLOCKED );
		}

		return new Result( Result::OK, $this->object_data( $basis['document'] ), array(), self::fields_revision( $basis['document'] ) );
	}

	/**
	 * Changes the advanced robots directives of an object, or checks and previews the change with $dry.
	 *
	 * @param string                  $type              "post" or "term".
	 * @param int                     $id                The post or term ID.
	 * @param array<array-key, mixed> $fields            The robots fields to change by their name in the SEO document ("robots_nosnippet" ...); null or an empty text unsets.
	 * @param string                  $expected_revision The revision of the eight fields the change is based on.
	 * @param bool                    $dry               Whether to only check and preview.
	 */
	public function update_object_robots( string $type, int $id, array $fields, string $expected_revision, bool $dry ): Result {
		$repository = $this->checked( $type, $id );

		if ( $repository instanceof Result ) {
			return $repository;
		}

		$issues = array();

		foreach ( array_keys( $fields ) as $key ) {
			if ( ! is_string( $key ) || ! in_array( $key, MetaSchema::ROBOTS_FIELDS, true ) ) {
				$issues[] = new Issue( (string) $key, 'unknown_key', self::unknown_field_message( (string) $key ) );
			}
		}

		$issues = array_merge( $issues, MetaSchema::validate( array_intersect_key( $fields, array_flip( MetaSchema::ROBOTS_FIELDS ) ) ) );
		$patch  = array() === $issues ? MetaSchema::normalize_patch( $fields ) : array();

		// Every attempt starts from a fresh read of the row. The revision of the eight fields is checked on that read each time, so the change is never applied on top of robots fields somebody
		// changed since the caller read them (STALE); the write itself is a compare-and-swap on the exact bytes of the whole row, so a change of any other SEO field in between costs a refused
		// write, and the next attempt merges the change into the document as it is now (nothing else is dropped). Only a write that was refused as stale (WRITE_STALE: the row is proven to differ from
		// the basis, nothing of the write remains) is attempted again, at most WRITE_ATTEMPTS times; anything the repository could not prove ends the call (FAILED, or BLOCKED) with nothing retried.
		for ( $attempt = 1; $attempt <= self::WRITE_ATTEMPTS; ++$attempt ) {
			$basis = $repository->fresh( $id );

			// The database did not answer provably: nothing is known about the row, so nothing is written, and it is not the same as an object without a row.
			if ( MetaRepository::FRESH_UNAVAILABLE === $basis['state'] ) {
				return new Result( Result::FAILED );
			}

			if ( MetaRepository::FRESH_BLOCKED === $basis['state'] ) {
				return new Result( Result::BLOCKED );
			}

			$document = $basis['document'];
			$revision = self::fields_revision( $document );

			if ( array() !== $issues ) {
				return new Result( Result::INVALID, array(), $issues, $revision );
			}

			if ( ! hash_equals( $revision, $expected_revision ) ) {
				return new Result( Result::STALE, array(), array(), $revision );
			}

			$after = MetaSchema::merge( $document, $patch );
			$data  = array( 'changed' => $after !== $document ) + $this->object_data( $after );

			if ( ! $data['changed'] ) {
				return new Result( Result::UNCHANGED, $data, array(), $revision );
			}

			if ( $dry ) {
				return new Result( Result::OK, array( 'dry_run' => true ) + $data, array(), $revision );
			}

			$written = $repository->patch_from( $id, $basis, $patch );

			if ( MetaRepository::WRITE_STALE === $written['status'] ) {
				continue;
			}

			return match ( $written['status'] ) {
				MetaRepository::WRITE_WRITTEN => new Result( Result::OK, array( 'changed' => true ) + $this->object_data( $written['document'] ), array(), self::fields_revision( $written['document'] ) ),
				MetaRepository::WRITE_UNCHANGED => new Result( Result::UNCHANGED, $data, array(), $revision ),
				MetaRepository::WRITE_BLOCKED => new Result( Result::BLOCKED ),
				default => new Result( Result::FAILED, array(), array(), self::current_revision( $repository, $id ) ),
			};
		}

		return new Result( Result::STALE, array(), array(), self::current_revision( $repository, $id ) );
	}

	/**
	 * The sentence for a field that is not an advanced robots field, in the language of the person who sees it. The name is data: it is filled in after the gettext call, exactly as it was
	 * sent, and is never looked up or translated. A catalog sentence whose format makes sprintf() throw (ArgumentCountError or ValueError, for example two placeholders or a stray percent sign) falls back to the
	 * original English; a sentence that has no placeholder does not throw and is shown as the catalog has it. This is no validation of the catalog.
	 *
	 * @param string $key The name of the field as it was sent.
	 */
	private static function unknown_field_message( string $key ): string {
		try {
			return sprintf(
				/* translators: %s: the name of a field that was sent and is not an advanced robots field, exactly as it was sent; it is a technical name and stays as it is */
				__( '"%s" is not an advanced robots field.', 'magnero-seo' ),
				$key
			);
		} catch ( ArgumentCountError | ValueError ) {
			return '"' . $key . '" is not an advanced robots field.';
		}
	}

	/**
	 * The revision of the eight fields as the row holds them now (a fresh read), empty when the row can not be read (blocked, or the database did not answer provably).
	 *
	 * @param MetaRepository $repository The repository of the object.
	 * @param int            $id         The post or term ID.
	 */
	private static function current_revision( MetaRepository $repository, int $id ): string {
		$basis = $repository->fresh( $id );

		return MetaRepository::FRESH_ROW === $basis['state'] || MetaRepository::FRESH_ABSENT === $basis['state'] ? self::fields_revision( $basis['document'] ) : '';
	}

	/**
	 * The revision of the eight robots fields of a document: the first twenty digits of the SHA-256 of the fields that are set, in their fixed order.
	 *
	 * @param array<string, string|bool> $document The stored SEO document of the object.
	 */
	public static function fields_revision( array $document ): string {
		$set = array();

		foreach ( MetaSchema::ROBOTS_FIELDS as $field ) {
			if ( array_key_exists( $field, $document ) ) {
				$set[ $field ] = $document[ $field ];
			}
		}

		return substr( hash( 'sha256', (string) wp_json_encode( $set ) ), 0, 20 );
	}

	/**
	 * The directives, as the tag would carry them on top of an empty map, one text each ("nosnippet", "max-snippet:160").
	 *
	 * @param Directives $directives The directives.
	 * @return list<string>
	 */
	public static function tag_of( Directives $directives ): array {
		$tag = array();

		foreach ( Robots::merge_directives( array(), $directives ) as $name => $value ) {
			$tag[] = true === $value ? (string) $name : $name . ':' . (string) $value;
		}

		return $tag;
	}

	/**
	 * The repository of the object when the current person may use it and it can be written, else the refusal. The right on the object is asked FIRST, before anything about the object is
	 * looked at, so a person without it learns nothing, not even from a preview.
	 *
	 * @param string $type "post" or "term".
	 * @param int    $id   The post or term ID.
	 */
	private function checked( string $type, int $id ): MetaRepository|Result {
		if ( 'post' === $type ) {
			if ( ! $this->rights->post( $id ) ) {
				return new Result( Result::FORBIDDEN );
			}

			$post = get_post( $id );

			if ( ! $post instanceof WP_Post || ! $this->support->supports_post_type( $post->post_type ) ) {
				return new Result( Result::NOT_FOUND );
			}

			return $this->posts;
		}

		if ( 'term' !== $type || ! $this->rights->term( $id ) ) {
			return new Result( Result::FORBIDDEN );
		}

		$term = get_term( $id );

		if ( ! $term instanceof WP_Term || ! $this->support->supports_taxonomy( $term->taxonomy ) ) {
			return new Result( Result::NOT_FOUND );
		}

		return $this->terms;
	}

	/**
	 * What is shown about an object's directives.
	 *
	 * @param array<string, string|bool> $document The SEO document of the object.
	 * @return array<string, mixed>
	 */
	private function object_data( array $document ): array {
		$settings = $this->store->settings();
		$object   = Directives::from_meta( $document );
		$site     = null === $settings ? Directives::none() : $settings->robots();
		$chosen   = $object->over( $site );
		$expanded = MetaSchema::expand( $document );

		return array(
			'fields'         => array_intersect_key( $expanded, array_flip( MetaSchema::ROBOTS_FIELDS ) ),
			'site'           => $site->to_array(),
			'effective'      => $chosen->to_array(),
			'tag'            => self::tag_of( $chosen ),
			'module_enabled' => null !== $settings && $settings->enabled(),
		);
	}

	/**
	 * The settings as the screens and the tools show them: the verification codes only to an administrator.
	 *
	 * @param TechnicalSettings $settings The settings.
	 * @return array<string, mixed>
	 */
	private function shape( TechnicalSettings $settings ): array {
		$shape = $settings->to_array();

		unset( $shape['v'] );

		if ( ! $this->rights->administrator() ) {
			unset( $shape['verification'] );
		}

		return $shape;
	}
}
