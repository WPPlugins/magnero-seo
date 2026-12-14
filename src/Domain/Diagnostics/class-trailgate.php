<?php
/**
 * Whether a page may carry a breadcrumb trail, and the visible form of that trail (TEC-04).
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Diagnostics;

use MagneroSEO\Domain\Context;
use MagneroSEO\Domain\Schema\Breadcrumb;
use MagneroSEO\Domain\Schema\Choice;

/**
 * The context gate and the trail of the visible breadcrumb, built on the SAME pieces as the breadcrumb of the structured data (SCH-05): the ancestors come from the real
 * hierarchy of the content (the caller reads them with the schema adapter PageOptions, which both outputs use), the items come from Breadcrumb::items() (so a trail that the
 * graph would refuse, an ancestor on another origin or a repeated address, is refused or left out the same way), and the per page choice is the schema choice (Choice::$breadcrumb:
 * the one switch that turns the trail off for both outputs). Nothing here decides what the hierarchy is.
 *
 * The gate restates the one of the graph builder for the trail (its trail contexts, page one, the choice) and adds the two facts the structured data checks before it builds
 * anything at all: the content is public (a draft, a private, a scheduled or a password protected page has no trail) and the site is public. An author archive needs an eligible
 * author, as in the graph. A search, a 404, the home page, a date archive and every context the adapter could not describe have none, and the answer is then the same everywhere:
 * no trail, no output.
 *
 * What differs from the structured data on purpose: the LAST item of the visible trail is the page itself as plain text with no address (the caller marks it as the current page),
 * while the graph keeps the address of the last item; the first item may carry the label the site chose instead of the name of the site. Pure: no WordPress call, no output.
 */
final class TrailGate {

	/**
	 * The contexts that may carry a trail: the ones of the graph builder (every context but the home page, the date archives, the search and the error page).
	 */
	public const CONTEXTS = array(
		Context::SINGULAR,
		Context::TERM,
		Context::POST_TYPE_ARCHIVE,
		Context::AUTHOR,
	);

	/**
	 * Whether the page of a context may carry a trail.
	 *
	 * @param Context     $context The context.
	 * @param Choice|null $choice  What the owner of the page chose; null for no choice at all.
	 */
	public static function allows( Context $context, ?Choice $choice ): bool {
		if ( ! in_array( $context->type, self::CONTEXTS, true ) || 1 !== $context->page || ! $context->site_public || $context->is_restricted() ) {
			return false;
		}

		if ( Context::AUTHOR === $context->type && ! $context->author_eligible ) {
			return false;
		}

		return null === $choice || $choice->breadcrumb;
	}

	/**
	 * The visible items of the trail of a page, or null when there is none.
	 *
	 * @param Context                                $context    The context of the page.
	 * @param Choice|null                            $choice     What the owner of the page chose, null for no choice.
	 * @param string                                 $home_url   The home address of the site.
	 * @param array<int, array<string, string>>|null $ancestors  The ancestors the schema adapter read (name and url), outermost first; null when the adapter has none to give.
	 * @param string                                 $page_name  The plain name of the page.
	 * @param string                                 $home_label The label of the first item, empty for the name of the site.
	 * @return array<int, array<string, string|null>>|null The items (name and url), the last one with no address.
	 *
	 * @phpstan-param array<int, array{name: string, url: string}>|null $ancestors
	 * @phpstan-return array<int, array{name: string, url: string|null}>|null
	 */
	public static function items( Context $context, ?Choice $choice, string $home_url, ?array $ancestors, string $page_name, string $home_label ): ?array {
		if ( null === $ancestors || ! self::allows( $context, $choice ) || null === $context->url ) {
			return null;
		}

		$trail = Breadcrumb::items( $context->site_title, $home_url, $ancestors, $page_name, $context->url );

		if ( null === $trail ) {
			return null;
		}

		$last  = count( $trail ) - 1;
		$items = array();

		foreach ( $trail as $index => $item ) {
			$items[] = array(
				'name' => 0 === $index && '' !== $home_label ? $home_label : $item['name'],
				'url'  => $index === $last ? null : $item['item'],
			);
		}

		return $items;
	}
}
