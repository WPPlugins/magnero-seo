<?php
/**
 * One fixed tool of the MCP server, as plain data.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\MCP;

/**
 * The definition of one tool: its fixed name, the words a client reads, its input schema, and what a person needs to call it. It holds no behavior and
 * calls nothing: the handler that does the work is bound by name elsewhere, and the rules of who may call it are applied by the Guard from the
 * fields below.
 *
 * - mode: MODE_READ never changes anything; MODE_WRITE can (and then also needs the write switch, except for a dry run that only checks and previews).
 * - permission: the Permission of the role policy the caller holds, or null when the tool follows the WordPress right on the object alone.
 * - capability: a WordPress capability the caller needs besides, for a tool that is not tied to one object (a search among posts).
 * - target: OBJECT_POST or OBJECT_TERM when the call names one post or term whose own edit right is asked first; null otherwise.
 * - family: the module the tool belongs to; the family decides whether the tool exists at all (a family that is not wired is listed, never registered).
 */
final class Tool {

	public const MODE_READ  = 'read';
	public const MODE_WRITE = 'write';

	public const OBJECT_POST = 'post';
	public const OBJECT_TERM = 'term';

	public const FAMILY_SITE             = 'site';
	public const FAMILY_SEO              = 'seo';
	public const FAMILY_REDIRECTS        = 'redirects';
	public const FAMILY_LOCAL            = 'local';
	public const FAMILY_ANALYSIS         = 'analysis';
	public const FAMILY_CONNECTIONS      = 'connections';
	public const FAMILY_INDEXNOW         = 'indexnow';
	public const FAMILY_ACCESS           = 'access';
	public const FAMILY_SCHEMA           = 'schema';
	public const FAMILY_TECHNICAL        = 'technical';
	public const FAMILY_CRAWLER          = 'crawler';
	public const FAMILY_SPECIAL_SITEMAPS = 'special-sitemaps';
	public const FAMILY_PORTABILITY      = 'portability';
	public const FAMILY_DIAGNOSTICS      = 'diagnostics';
	public const FAMILY_PRESENTATION     = 'presentation';
	public const FAMILY_AI               = 'ai';
	public const FAMILY_AI_VISIBILITY    = 'ai-visibility';
	public const FAMILY_NOTIFICATIONS    = 'notifications';
	public const FAMILY_TRACKING         = 'tracking';

	/**
	 * Creates the definition.
	 *
	 * @param string               $name        The fixed name, lowercase words joined by hyphens (the ability is "magneroseo/<name>").
	 * @param string               $family      One of the FAMILY constants.
	 * @param string               $mode        MODE_READ or MODE_WRITE.
	 * @param string               $label       The short title a client shows.
	 * @param string               $description What the tool does, what it needs and what it never does.
	 * @param array<string, mixed> $input       The input schema (an object schema).
	 * @param string|null          $permission  A Permission constant, or null for the object right alone.
	 * @param string|null          $capability  A WordPress capability needed besides, or null.
	 * @param string|null          $target      OBJECT_POST, OBJECT_TERM or null.
	 * @param bool                 $destructive Whether the tool deletes or clears something (it then asks for an explicit confirmation).
	 * @param bool                 $idempotent  Whether repeating the same call changes nothing more.
	 */
	public function __construct(
		public readonly string $name,
		public readonly string $family,
		public readonly string $mode,
		public readonly string $label,
		public readonly string $description,
		public readonly array $input,
		public readonly ?string $permission = null,
		public readonly ?string $capability = null,
		public readonly ?string $target = null,
		public readonly bool $destructive = false,
		public readonly bool $idempotent = true,
	) {
	}

	/**
	 * Whether the tool can change something.
	 */
	public function is_write(): bool {
		return self::MODE_WRITE === $this->mode;
	}

	/**
	 * The name of the ability that carries the tool.
	 */
	public function ability(): string {
		return Catalog::NAMESPACE . '/' . $this->name;
	}

	/**
	 * The name a client calls: the ability name with the slash written as a hyphen, the way the MCP adapter derives it.
	 */
	public function tool_name(): string {
		return Catalog::NAMESPACE . '-' . $this->name;
	}

	/**
	 * Whether the call can be a dry run: the tool has the "dry_run" field.
	 */
	public function has_dry_run(): bool {
		return isset( $this->input['properties']['dry_run'] );
	}
}
