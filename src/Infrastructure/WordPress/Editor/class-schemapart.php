<?php
/**
 * The typed schema entries of a post, as the sidebar of the block editor reads and writes them.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Editor;

use LogicException;
use MagneroSEO\Domain\Editor\Outcome;
use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\Schema\Advanced\FormInput;
use MagneroSEO\Infrastructure\Lazy;
use MagneroSEO\Infrastructure\WordPress\Localization\SchemaIssueMessages;
use MagneroSEO\Infrastructure\WordPress\Localization\SchemaPreviewMessages;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\Management as SchemaManagement;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\Result;
use stdClass;

/**
 * A thin door to the service of the entries of a post (PostManagement, behind the handle of the advanced schema): it adds no rule and no storage of its own. Every call of that service asks
 * the right first (the WordPress right on the post, then the content permission), so a person without it gets FORBIDDEN and nothing is read or changed; the nonce of the transport never
 * replaces it.
 *
 *  - read(): the stored entries with the revision a change must carry back (20 hexadecimal digits of the canonical document), the choice about the templates, and what the SAVED entries
 *    write for the post (the nodes and the fixed diagnostics of everything left out). Nothing is written and nothing is requested over the network.
 *  - check(): the whole change judged by the service as a dry run (the entries are read strictly: an unknown field, an invalid value, a half-filled group or item refuses the change with issues
 *    that name the field; a document over 16 entries or 64 KiB is OVER_CAPACITY; nothing is cut). A revision that is no longer the stored one is NOT refused here (the write reports it as a
 *    CONFLICT), so one stale part never keeps another part from being judged.
 *  - write(): the same change with the revision, as one compare-and-swap of the service. A stored document that is not at that revision is a CONFLICT and nothing is written; a document of a
 *    newer version or a damaged one is BLOCKED and never replaced.
 *
 * The part is only a view of the service's own answers: the codes of the service are mapped to the fixed words of Outcome, and the issues keep the path and the code of the domain (none of them
 * holds the input). The sentence of an issue is the fixed sentence of the domain in the language of the person (SchemaIssueMessages; any sentence it does not know stays as the domain wrote it).
 */
final class SchemaPart {

	/**
	 * Creates the part.
	 *
	 * @param Lazy $schema The handle of the advanced schema services.
	 *
	 * @phpstan-param Lazy<SchemaManagement> $schema
	 */
	public function __construct( private readonly Lazy $schema ) {
	}

	/**
	 * What the sidebar shows of the entries of a post.
	 *
	 * @param int $post_id The post.
	 * @return array<string, mixed>
	 */
	public function read( int $post_id ): array {
		$posts    = $this->management()->posts;
		$snapshot = $posts->snapshot( $post_id );

		// The service answers nothing for a person who may not change the entries of this post.
		if ( null === $snapshot ) {
			return array( 'state' => Outcome::FORBIDDEN );
		}

		$entries = array();

		foreach ( $snapshot['entries'] as $entry ) {
			$entry['fields'] = array() === $entry['fields'] ? new stdClass() : $entry['fields'];
			$entries[]       = $entry;
		}

		$part = array(
			'state'          => $snapshot['writable'] ? 'ok' : Outcome::BLOCKED,
			'reason'         => $snapshot['writable'] ? '' : $snapshot['state'],
			'document_state' => $snapshot['state'],
			'revision'       => $snapshot['revision'],
			'templates'      => $snapshot['templates'],
			'entries'        => $entries,
			'limits'         => $snapshot['limits'],
		);

		if ( $snapshot['writable'] ) {
			$part['saved'] = self::saved( $posts->diagnostics( $post_id ) );
		}

		return $part;
	}

	/**
	 * Judges the change of a request as a dry run: nothing is written.
	 *
	 * @param int                  $post_id The post.
	 * @param array<string, mixed> $schema  The schema part of the request.
	 * @return array{outcome: string, issues: list<Issue>} The outcome is empty when the change may go on.
	 *
	 * @phpstan-param array{revision: string, changes: array<string, mixed>} $schema
	 */
	public function check( int $post_id, array $schema ): array {
		$result = $this->management()->posts->apply( $post_id, self::form( $schema['changes'] ), $schema['revision'], true );

		return match ( $result->code ) {
			Result::INVALID => array(
				'outcome' => Outcome::INVALID,
				'issues'  => self::issues( $result ),
			),
			Result::OVER_CAPACITY => array(
				'outcome' => Outcome::OVER_CAPACITY,
				'issues'  => array(),
			),
			Result::FORBIDDEN => array(
				'outcome' => Outcome::FORBIDDEN,
				'issues'  => array(),
			),
			Result::NOT_FOUND => array(
				'outcome' => Outcome::NOT_FOUND,
				'issues'  => array(),
			),
			// A stale revision, a blocked document and a failed preview are answers of the write, not refusals of the input.
			default => array(
				'outcome' => '',
				'issues'  => array(),
			),
		};
	}

	/**
	 * Writes the change of a request with the revision it was based on, in one write of the service.
	 *
	 * @param int                  $post_id The post.
	 * @param array<string, mixed> $schema  The schema part of the request.
	 * @return array{outcome: string, issues: list<array{path: string, code: string, message: string}>, note: string}
	 *
	 * @phpstan-param array{revision: string, changes: array<string, mixed>} $schema
	 */
	public function write( int $post_id, array $schema ): array {
		$result = $this->management()->posts->apply( $post_id, self::form( $schema['changes'] ), $schema['revision'] );

		$issues = array();

		foreach ( self::issues( $result ) as $issue ) {
			$issues[] = $issue->to_array();
		}

		return array(
			'outcome' => match ( $result->code ) {
				Result::OK => Outcome::SAVED,
				Result::UNCHANGED => Outcome::UNCHANGED,
				Result::STALE => Outcome::CONFLICT,
				Result::INVALID => Outcome::INVALID,
				Result::OVER_CAPACITY => Outcome::OVER_CAPACITY,
				Result::BLOCKED => Outcome::BLOCKED,
				Result::FORBIDDEN => Outcome::FORBIDDEN,
				Result::NOT_FOUND => Outcome::NOT_FOUND,
				default => Outcome::FAILED,
			},
			'issues'  => $issues,
			'note'    => '',
		);
	}

	/**
	 * The change with its entries read as the forms of the product read them (FormInput, the one translation between what a browser sends and what the strict reader takes): an empty text
	 * is absent, a flag is stored only when it is true, the blank spare rows of a list are left out. The same class the structured data box of the classic editor uses, so an entry means the
	 * same thing whichever door it comes through. The values themselves are judged afterwards, strictly, by the service.
	 *
	 * @param array<string, mixed> $changes The change as the request carries it.
	 * @return array<string, mixed>
	 */
	private static function form( array $changes ): array {
		if ( isset( $changes['upsert'] ) && is_array( $changes['upsert'] ) ) {
			$entries = array();

			foreach ( $changes['upsert'] as $entry ) {
				$entries[] = is_array( $entry ) ? FormInput::entry( $entry ) : $entry;
			}

			$changes['upsert'] = $entries;
		}

		return $changes;
	}

	/**
	 * The services of the advanced schema.
	 *
	 * @throws LogicException When the handle holds another object than the services of the advanced schema.
	 */
	private function management(): SchemaManagement {
		$management = $this->schema->get();

		return $management instanceof SchemaManagement ? $management : throw new LogicException( 'The handle of the advanced schema holds another object.' );
	}

	/**
	 * What the saved entries write for the post, from the answer of the diagnostics.
	 *
	 * @param Result $result What PostManagement::diagnostics() answered.
	 * @return array<string, mixed>
	 */
	private static function saved( Result $result ): array {
		if ( Result::OK !== $result->code ) {
			return array( 'state' => $result->code );
		}

		return array(
			'state'       => 'ok',
			'public'      => false !== ( $result->data['public'] ?? true ),
			'nodes'       => is_array( $result->data['nodes'] ?? null ) ? array_values( $result->data['nodes'] ) : array(),
			'diagnostics' => SchemaPreviewMessages::rows( is_array( $result->data['diagnostics'] ?? null ) ? array_values( $result->data['diagnostics'] ) : array() ),
			'notes'       => SchemaPreviewMessages::notes( is_array( $result->data['notes'] ?? null ) ? array_values( $result->data['notes'] ) : array() ),
		);
	}

	/**
	 * The issues of an answer, with the paths made relative to the schema part of the request ("upsert.0.fields.name" becomes "schema.changes.upsert.0.fields.name"). The sentence is presented from
	 * the issue the service returned, before the path is prefixed.
	 *
	 * @param Result $result What the service answered.
	 * @return list<Issue>
	 */
	private static function issues( Result $result ): array {
		$issues = array();

		foreach ( $result->issues as $issue ) {
			if ( $issue instanceof Issue ) {
				$issues[] = new Issue( '' === $issue->path ? 'schema.changes' : 'schema.changes.' . $issue->path, $issue->code, SchemaIssueMessages::message( $issue ) );
			}
		}

		return $issues;
	}
}
