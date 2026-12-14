<?php
/**
 * A group of commands: a name that only holds the commands below it.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\CLI;

/**
 * An object with no public method. Registered under a name ("magnero-seo", "magnero-seo import") it makes that name a parent that has no action of its own, so that the commands
 * below it ("magnero-seo import preview") are registered one by one, each with the synopsis, the description and the examples written in the Registrar and nothing read from a
 * comment.
 */
final class Group {
}
