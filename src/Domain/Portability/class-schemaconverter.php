<?php
/**
 * The structured data of the three sources that keep any, converted to the typed entries of the advanced schema of Magnero SEO.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Portability;

use MagneroSEO\Domain\Schema\Advanced\Types;
use MagneroSEO\Domain\Text;
use MagneroSEO\Domain\Url;

/**
 * Only two of the fourteen types of the advanced schema are converted: FAQPage and HowTo, the two that the three sources store in a shape that maps
 * field by field (a list of question and answer, a name with steps, supplies and tools). Every other type the sources keep (an article, a product, a
 * recipe, an event, a local business, a person, a course and the like), every custom or block graph and every raw or nested structure is reported as not
 * imported, by name: nothing is converted by guessing, and nothing is claimed to be supported that is not. What is converted is only a draft of an
 * entry: the entry is then read STRICTLY by the typed model of the advanced schema (Entry::read), which refuses anything outside its field table, and the
 * entry gets the default way of proving that its content is on the page (the shortcode of the entry), which is reported.
 *
 * Text is plain text in the entries: the markup of an answer, a step or a description is removed (reported once per entry), a text that is longer than
 * its field takes is not cut: the item is left out and reported, and an entry with nothing left to say (no question, no step) is not made.
 *
 * WHERE EACH SOURCE KEEPS IT:
 *  - Rank Math: one post meta row per schema, "rank_math_schema_<Type>", a PHP array: FAQPage {mainEntity: [{name, acceptedAnswer: {text}}]} and
 *    HowTo {name, description, totalTime, step: [{name, text | itemListElement: {text}, url}], supply: [{name}], tool: [{name}]};
 *  - All in One SEO: the JSON column "schema" of the row, {graphs: [{graphName, properties}]}: FAQPage {name, questions: [{question, answer}]} and
 *    HowTo {name, description, totalTime: {days, hours, minutes}, steps: [{name, text, url}], supplies and tools as JSON texts of [{value}]}; the graphs
 *    "blockGraphs" and "customGraphs" are reported as not imported;
 *  - SEOPress Pro: the post meta "_seopress_pro_rich_snippets_type" ("faq") and "_seopress_pro_rich_snippets_faq" (a list of {question, answer}).
 */
final class SchemaConverter {

	/**
	 * The schema rows of Rank Math a reader looks up (post meta keys "rank_math_schema_<Type>"), exactly.
	 */
	public const RANKMATH_TYPES = array(
		'Article',
		'BlogPosting',
		'NewsArticle',
		'Book',
		'Course',
		'Event',
		'FAQPage',
		'HowTo',
		'JobPosting',
		'Music',
		'Person',
		'Product',
		'Recipe',
		'Restaurant',
		'Service',
		'SoftwareApplication',
		'VideoObject',
		'Review',
		'Dataset',
		'ProductGroup',
		'PodcastEpisode',
	);

	/**
	 * The meta keys of the schema rows of Rank Math.
	 *
	 * @return list<string>
	 */
	public static function rankmath_keys(): array {
		return array_map( static fn ( string $type ): string => 'rank_math_schema_' . $type, self::RANKMATH_TYPES );
	}

	/**
	 * Converts the schema rows of Rank Math of one post.
	 *
	 * @param Draft       $draft The draft that collects the entries and the losses.
	 * @param SourceFacts $facts The values of the post (the keys of rankmath_keys()).
	 */
	public static function rankmath( Draft $draft, SourceFacts $facts ): void {
		foreach ( self::RANKMATH_TYPES as $type ) {
			$key   = 'rank_math_schema_' . $type;
			$value = $facts->get( $key );

			if ( ! $facts->has( $key ) || null === $value || '' === $value || array() === $value ) {
				continue;
			}

			if ( ! is_array( $value ) ) {
				$draft->loss( Code::SOURCE_UNREADABLE, '', Loss::safe( $key ) );

				continue;
			}

			if ( 'FAQPage' === $type ) {
				$pairs = array();

				foreach ( is_array( $value['mainEntity'] ?? null ) ? $value['mainEntity'] : array() as $question ) {
					if ( is_array( $question ) ) {
						$pairs[] = array(
							'question' => $question['name'] ?? null,
							'answer'   => is_array( $question['acceptedAnswer'] ?? null ) ? ( $question['acceptedAnswer']['text'] ?? null ) : null,
						);
					}
				}

				self::faq( $draft, $value['name'] ?? null, $pairs );
			} elseif ( 'HowTo' === $type ) {
				$steps = array();

				foreach ( is_array( $value['step'] ?? null ) ? $value['step'] : array() as $step ) {
					if ( ! is_array( $step ) ) {
						continue;
					}

					$text = $step['text'] ?? null;

					if ( null === $text && is_array( $step['itemListElement'] ?? null ) ) {
						$element = $step['itemListElement'];
						$text    = array_is_list( $element ) ? ( is_array( $element[0] ?? null ) ? ( $element[0]['text'] ?? null ) : null ) : ( $element['text'] ?? null );
					}

					$steps[] = array(
						'name' => $step['name'] ?? null,
						'text' => $text,
						'url'  => $step['url'] ?? null,
					);
				}

				self::how_to(
					$draft,
					$value['name'] ?? null,
					$value['description'] ?? null,
					$value['totalTime'] ?? null,
					$steps,
					self::names( $value['supply'] ?? null ),
					self::names( $value['tool'] ?? null )
				);
			} else {
				$draft->loss( Code::SCHEMA_TYPE, '', Loss::safe( $type ) );
			}
		}
	}

	/**
	 * Converts the JSON column "schema" of a row of All in One SEO.
	 *
	 * @param Draft       $draft The draft that collects the entries and the losses.
	 * @param SourceFacts $facts The values of the post (the key "row.schema").
	 */
	public static function aioseo( Draft $draft, SourceFacts $facts ): void {
		$value = $facts->get( 'row.schema' );

		if ( ! $facts->has( 'row.schema' ) || null === $value || '' === $value ) {
			return;
		}

		$schema = is_array( $value ) ? $value : ( is_string( $value ) && strlen( $value ) <= Capacity::SOURCE_VALUE_BYTES * 4 ? json_decode( $value, true, 12 ) : null );

		if ( ! is_array( $schema ) ) {
			$draft->loss( Code::SOURCE_UNREADABLE, '', 'schema' );

			return;
		}

		foreach ( array( 'blockGraphs', 'customGraphs' ) as $group ) {
			if ( ! empty( $schema[ $group ] ) ) {
				$draft->loss( Code::SCHEMA_NESTED, '', Loss::safe( $group ) );
			}
		}

		foreach ( is_array( $schema['graphs'] ?? null ) ? $schema['graphs'] : array() as $graph ) {
			if ( ! is_array( $graph ) || ! isset( $graph['graphName'] ) || ! is_string( $graph['graphName'] ) ) {
				continue;
			}

			$name       = $graph['graphName'];
			$properties = is_array( $graph['properties'] ?? null ) ? $graph['properties'] : array();

			if ( 'FAQPage' === $name ) {
				$pairs = array();

				foreach ( is_array( $properties['questions'] ?? null ) ? $properties['questions'] : array() as $question ) {
					if ( is_array( $question ) ) {
						$pairs[] = array(
							'question' => $question['question'] ?? null,
							'answer'   => $question['answer'] ?? null,
						);
					}
				}

				self::faq( $draft, $properties['name'] ?? null, $pairs );
			} elseif ( 'HowTo' === $name ) {
				$steps = array();

				foreach ( is_array( $properties['steps'] ?? null ) ? $properties['steps'] : array() as $step ) {
					if ( is_array( $step ) ) {
						$steps[] = array(
							'name' => $step['name'] ?? null,
							'text' => $step['text'] ?? null,
							'url'  => $step['url'] ?? null,
						);
					}
				}

				self::how_to(
					$draft,
					$properties['name'] ?? null,
					$properties['description'] ?? null,
					self::duration( $properties['totalTime'] ?? null ),
					$steps,
					self::json_values( $properties['supplies'] ?? null ),
					self::json_values( $properties['tools'] ?? null )
				);
			} elseif ( '' !== $name && 'Article' !== $name && 'WebPage' !== $name && 'WebSite' !== $name && 'BreadcrumbList' !== $name ) {
				$draft->loss( Code::SCHEMA_TYPE, '', Loss::safe( $name ) );
			}
		}
	}

	/**
	 * Converts the manual rich snippet of SEOPress Pro.
	 *
	 * @param Draft       $draft The draft that collects the entries and the losses.
	 * @param SourceFacts $facts The values of the post.
	 */
	public static function seopress( Draft $draft, SourceFacts $facts ): void {
		$type = $facts->get( '_seopress_pro_rich_snippets_type' );

		if ( ! $facts->has( '_seopress_pro_rich_snippets_type' ) || null === $type || '' === $type ) {
			return;
		}

		if ( 'faq' !== $type ) {
			$draft->loss( Code::SCHEMA_TYPE, '', Loss::safe( is_string( $type ) ? $type : 'type' ) );

			return;
		}

		$list  = $facts->get( '_seopress_pro_rich_snippets_faq' );
		$pairs = array();

		// The older format stored the list one level deeper (a list that holds the list).
		if ( is_array( $list ) && isset( $list[0] ) && is_array( $list[0] ) && array_is_list( $list[0] ) ) {
			$list = $list[0];
		}

		foreach ( is_array( $list ) ? $list : array() as $row ) {
			if ( is_array( $row ) ) {
				$pairs[] = array(
					'question' => $row['question'] ?? null,
					'answer'   => $row['answer'] ?? null,
				);
			}
		}

		self::faq( $draft, null, $pairs );
	}

	/**
	 * Adds a FAQPage entry.
	 *
	 * @param Draft                                       $draft The draft.
	 * @param mixed                                       $name  The name of the page, any type.
	 * @param list<array{question: mixed, answer: mixed}> $pairs The questions and answers as stored.
	 */
	private static function faq( Draft $draft, mixed $name, array $pairs ): void {
		$changed   = false;
		$questions = array();

		foreach ( $pairs as $pair ) {
			$question = self::plain( $pair['question'], 500, $changed );
			$answer   = self::plain( $pair['answer'], 4000, $changed );

			if ( null === $question || null === $answer ) {
				if ( null !== $pair['question'] && null !== $pair['answer'] && '' !== self::raw( $pair['question'] ) && '' !== self::raw( $pair['answer'] ) ) {
					$draft->loss( Code::SCHEMA_FIELD, '', 'faq_item_not_imported' );
				}

				continue;
			}

			$questions[] = array(
				'question' => $question,
				'answer'   => $answer,
			);
		}

		if ( array() === $questions ) {
			$draft->loss( Code::SCHEMA_NESTED, '', 'FAQPage' );

			return;
		}

		if ( count( $questions ) > 50 ) {
			$draft->loss( Code::SCHEMA_FIELD, '', 'faq_over_the_most' );
			$questions = array_slice( $questions, 0, 50 );
		}

		$fields = array( 'questions' => $questions );
		$title  = self::plain( $name, 200, $changed );

		if ( null !== $title ) {
			$fields['name'] = $title;
		}

		self::entry( $draft, 'FAQPage', $fields, $changed );
	}

	/**
	 * Adds a HowTo entry.
	 *
	 * @param Draft                                             $draft       The draft.
	 * @param mixed                                             $name        The name, any type.
	 * @param mixed                                             $description The description, any type.
	 * @param mixed                                             $total_time  The total time as an ISO 8601 duration text, any type.
	 * @param list<array{name: mixed, text: mixed, url: mixed}> $steps       The steps as stored.
	 * @param array<int, mixed>                                 $supplies    The supplies as stored.
	 * @param array<int, mixed>                                 $tools       The tools as stored.
	 *
	 * @phpstan-param list<mixed> $supplies
	 * @phpstan-param list<mixed> $tools
	 */
	private static function how_to( Draft $draft, mixed $name, mixed $description, mixed $total_time, array $steps, array $supplies, array $tools ): void {
		$changed = false;
		$title   = self::plain( $name, 200, $changed );
		$list    = array();

		foreach ( $steps as $step ) {
			$text = self::plain( $step['text'], 2000, $changed );

			if ( null === $text ) {
				$draft->loss( Code::SCHEMA_FIELD, '', 'howto_step_not_imported' );

				continue;
			}

			$item   = array( 'text' => $text );
			$label  = self::plain( $step['name'], 150, $changed );
			$target = is_string( $step['url'] ?? null ) ? Url::sanitize( $step['url'] ) : null;

			if ( null !== $label ) {
				$item['name'] = $label;
			}

			if ( null !== $target ) {
				$item['url'] = $target;
			}

			$list[] = $item;
		}

		if ( null === $title || array() === $list ) {
			$draft->loss( Code::SCHEMA_NESTED, '', 'HowTo' );

			return;
		}

		if ( count( $list ) > 50 ) {
			$draft->loss( Code::SCHEMA_FIELD, '', 'howto_over_the_most' );
			$list = array_slice( $list, 0, 50 );
		}

		$fields = array(
			'name'  => $title,
			'steps' => $list,
		);

		$summary = self::plain( $description, 2000, $changed );

		if ( null !== $summary ) {
			$fields['description'] = $summary;
		}

		if ( is_string( $total_time ) && 1 === preg_match( '/^P(?:\d+D)?(?:T(?:\d+H)?(?:\d+M)?)?$/D', $total_time ) && 'P' !== $total_time && 'PT' !== $total_time ) {
			$fields['totalTime'] = $total_time;
		} elseif ( null !== $total_time && '' !== $total_time ) {
			$draft->loss( Code::SCHEMA_FIELD, '', 'howto_total_time' );
		}

		foreach ( array(
			'supply' => $supplies,
			'tool'   => $tools,
		) as $field => $values ) {
			$texts = array();

			foreach ( $values as $value ) {
				$text = self::plain( $value, 100, $changed );

				if ( null !== $text && count( $texts ) < 30 ) {
					$texts[] = $text;
				}
			}

			if ( array() !== $texts ) {
				$fields[ $field ] = $texts;
			}
		}

		self::entry( $draft, 'HowTo', $fields, $changed );
	}

	/**
	 * Hands an entry to the draft, with the notes that belong to every imported entry.
	 *
	 * @param Draft                $draft   The draft.
	 * @param string               $type    One of the types of the advanced schema.
	 * @param array<string, mixed> $fields  The accepted fields.
	 * @param bool                 $changed Whether the markup of a text was removed.
	 */
	private static function entry( Draft $draft, string $type, array $fields, bool $changed ): void {
		$draft->entry(
			array(
				'type'       => $type,
				'enabled'    => true,
				'visibility' => Types::default_visibility( $type, false ),
				'fields'     => $fields,
			)
		);

		$draft->loss( Code::SCHEMA_VISIBILITY, '', $type );

		if ( $changed ) {
			$draft->loss( Code::SCHEMA_FIELD, '', 'markup_removed' );
		}
	}

	/**
	 * A text as plain text: markup removed (the flag is set when something was removed), nothing cut. Null for nothing, for a value that is not a
	 * text and for a text longer than the field takes.
	 *
	 * @param mixed $value   The stored value.
	 * @param int   $max     The most characters of the field.
	 * @param bool  $changed Set to true when markup was removed.
	 */
	private static function plain( mixed $value, int $max, bool &$changed ): ?string {
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return null;
		}

		if ( strlen( $value ) > Capacity::SOURCE_VALUE_BYTES ) {
			return null;
		}

		if ( 1 === preg_match( '/<[A-Za-z\/!][^>]*>/', $value ) ) {
			$changed = true;
		}

		$text = Text::from_html( $value );

		return '' === $text || Text::length( $text ) > $max ? null : $text;
	}

	/**
	 * The text of a value for a check of emptiness only.
	 *
	 * @param mixed $value The stored value.
	 */
	private static function raw( mixed $value ): string {
		return is_string( $value ) ? trim( $value ) : '';
	}

	/**
	 * The names of a list of {name} objects (supplies, tools).
	 *
	 * @param mixed $value The stored value.
	 * @return list<mixed>
	 */
	private static function names( mixed $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		$names = array();

		foreach ( $value as $item ) {
			$names[] = is_array( $item ) ? ( $item['name'] ?? null ) : $item;
		}

		return $names;
	}

	/**
	 * The values of a JSON text of [{value}] (the way All in One SEO keeps supplies and tools).
	 *
	 * @param mixed $value The stored value.
	 * @return list<mixed>
	 */
	private static function json_values( mixed $value ): array {
		$list = is_string( $value ) && strlen( $value ) <= Capacity::SOURCE_VALUE_BYTES ? json_decode( $value, true, 4 ) : $value;

		if ( ! is_array( $list ) ) {
			return array();
		}

		$values = array();

		foreach ( $list as $item ) {
			$values[] = is_array( $item ) ? ( $item['value'] ?? null ) : null;
		}

		return $values;
	}

	/**
	 * An ISO 8601 duration from the days, hours and minutes of All in One SEO; null when there are none.
	 *
	 * @param mixed $value The stored value ({days, hours, minutes}).
	 */
	private static function duration( mixed $value ): ?string {
		if ( ! is_array( $value ) ) {
			return null;
		}

		$days    = isset( $value['days'] ) ? (int) $value['days'] : 0;
		$hours   = isset( $value['hours'] ) ? (int) $value['hours'] : 0;
		$minutes = isset( $value['minutes'] ) ? (int) $value['minutes'] : 0;

		if ( $days < 0 || $hours < 0 || $minutes < 0 || 0 === $days + $hours + $minutes ) {
			return null;
		}

		return 'P' . ( $days > 0 ? $days . 'D' : '' ) . ( $hours + $minutes > 0 ? 'T' . ( $hours > 0 ? $hours . 'H' : '' ) . ( $minutes > 0 ? $minutes . 'M' : '' ) : '' );
	}
}
