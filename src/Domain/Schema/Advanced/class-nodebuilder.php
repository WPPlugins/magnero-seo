<?php
/**
 * Builds the graph node of one advanced schema entry.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Schema\Advanced;

/**
 * Turns one entry, whose placeholders are already filled and whose visibility is already settled, into one candidate node for the shared graph
 * validator, or says in fixed diagnostics why it cannot. It is a pure function: it reads no setting, request, clock or global (the time is an argument),
 * calls no callback and keeps nothing between calls.
 *
 * What it does, in this order: an entry that is switched off gives no node; the items of the lists that miss a required member are left out with a fixed
 * note (a question without an answer is never written half); the local minimum of the type is checked (Types::missing()) and an entry that misses
 * anything gives no node and one diagnostic for each missing field; a reference to the identity of the site needs an explicit owner node on the page
 * and gives no node without it; a job posting whose "validThrough" has passed gives no node. Everything else is copied, field for field, into the
 * node of the type, and nothing is invented: no rating, no offer, no price, no VIN, no review, no author, no date and no default of any kind.
 *
 * The node has a stable identifier ("<page address>#magneroseo-adv-<p or t and the template>-<entry>", see Identity and Entry::key()), the "@type" of
 * the entry (the chosen business type for a LocalBusiness) and, last, a flat "mainEntityOfPage" reference to the page node of the graph when the page
 * has one. The node is only a candidate: the graph validator has the last word on its shape, its identifier and its references.
 */
final class NodeBuilder {

	/**
	 * Builds the node of an entry.
	 *
	 * @param Entry     $entry  The entry.
	 * @param PageFacts $facts  The facts of the page.
	 * @param string    $origin "post", or "template:" and the identifier of the template (the origin of the diagnostics and of the identifier).
	 * @param int       $now    The current Unix time, for the expiry of a job posting.
	 * @return array{node: array<string, mixed>|null, diagnostics: list<Diagnostic>}
	 */
	public static function build( Entry $entry, PageFacts $facts, string $origin, int $now ): array {
		if ( ! $entry->enabled ) {
			return self::refused( array( new Diagnostic( $origin, $entry->id, $entry->type, Diagnostic::DISABLED ) ) );
		}

		$diagnostics = array();
		$values      = self::complete_items( $entry, $origin, $diagnostics );
		$missing     = Types::missing( $entry->type, $values );

		if ( array() !== $missing ) {
			foreach ( $missing as $field ) {
				$diagnostics[] = new Diagnostic( $origin, $entry->id, $entry->type, Diagnostic::MISSING_REQUIRED, $field );
			}

			return self::refused( $diagnostics );
		}

		if ( 'JobPosting' === $entry->type && self::expired( $values, $now ) ) {
			$diagnostics[] = new Diagnostic( $origin, $entry->id, $entry->type, Diagnostic::EXPIRED, 'validThrough' );

			return self::refused( $diagnostics );
		}

		$key = 'post' === $origin ? 'p' : 't' . substr( $origin, strlen( Diagnostic::ORIGIN_TEMPLATE ) );
		$id  = $facts->id( $entry->key( $key ) );

		if ( null === $id ) {
			$diagnostics[] = new Diagnostic( $origin, $entry->id, $entry->type, Diagnostic::INVALID_ID );

			return self::refused( $diagnostics );
		}

		$unresolved = array();
		$body       = self::body( $entry->type, $values, $facts, $unresolved, $diagnostics, $origin, $entry->id );

		if ( array() !== $unresolved ) {
			foreach ( $unresolved as $field ) {
				$diagnostics[] = new Diagnostic( $origin, $entry->id, $entry->type, Diagnostic::UNRESOLVED_REFERENCE, $field );
			}

			return self::refused( $diagnostics );
		}

		$node = array_merge(
			array(
				'@id'   => $id,
				'@type' => 'LocalBusiness' === $entry->type && isset( $values['businessType'] ) ? (string) $values['businessType'] : $entry->type,
			),
			$body
		);

		if ( null !== $facts->page_id ) {
			$node['mainEntityOfPage'] = array( '@id' => $facts->page_id );
		}

		return array(
			'node'        => $node,
			'diagnostics' => $diagnostics,
		);
	}

	/**
	 * The values without the items that miss a required member; each left out item is one fixed note.
	 *
	 * @param Entry                  $entry       The entry.
	 * @param string                 $origin      The origin of the diagnostics.
	 * @param array<int, Diagnostic> $diagnostics The diagnostics so far; this call appends to it.
	 * @return array<string, mixed>
	 */
	private static function complete_items( Entry $entry, string $origin, array &$diagnostics ): array {
		$values = $entry->values;

		foreach ( Types::incomplete_items( $entry->type, $values ) as $name => $indexes ) {
			foreach ( $indexes as $index ) {
				unset( $values[ $name ][ $index ] );

				$diagnostics[] = new Diagnostic( $origin, $entry->id, $entry->type, Diagnostic::INVALID_OPTIONAL, $name . '.' . $index, Diagnostic::DROPPED );
			}

			$values[ $name ] = array_values( $values[ $name ] );

			if ( array() === $values[ $name ] ) {
				unset( $values[ $name ] );
			}
		}

		return $values;
	}

	/**
	 * Whether the "validThrough" of a job posting has passed. A day is valid to the end of that day in UTC.
	 *
	 * @param array<string, mixed> $values The values of the entry.
	 * @param int                  $now    The current Unix time.
	 */
	private static function expired( array $values, int $now ): bool {
		$until = $values['validThrough'] ?? null;

		if ( ! is_string( $until ) ) {
			return false;
		}

		$time = Values::is_date( $until ) ? strtotime( $until . ' 23:59:59 UTC' ) : strtotime( $until );

		return false !== $time && $time < $now;
	}

	/**
	 * The properties of the node of a type, after "@id" and "@type" and before the reference to the page.
	 *
	 * @param string                 $type        The type.
	 * @param array<string, mixed>   $v           The values of the entry.
	 * @param PageFacts              $facts       The facts of the page.
	 * @param array<int, string>     $unresolved  The fields whose reference to the owner of the site cannot be written; this call appends to it.
	 * @param array<int, Diagnostic> $diagnostics The diagnostics so far; this call appends to it.
	 * @param string                 $origin      The origin of the diagnostics.
	 * @param string                 $entry_id    The identifier of the entry.
	 * @return array<string, mixed>
	 */
	private static function body( string $type, array $v, PageFacts $facts, array &$unresolved, array &$diagnostics, string $origin, string $entry_id ): array {
		return match ( $type ) {
			'Product' => self::product( $v ),
			'LocalBusiness' => self::local_business( $v ),
			'FAQPage' => self::faq( $v ),
			'HowTo' => self::how_to( $v ),
			'Recipe' => self::recipe( $v ),
			'VideoObject' => self::copy( $v, array( 'name', 'description', 'uploadDate' ) ) + array( 'thumbnailUrl' => $v['thumbnailUrl'] ) + self::copy( $v, array( 'contentUrl', 'embedUrl', 'duration' ) ),
			'Event' => self::event( $v, $diagnostics, $origin, $entry_id ),
			'JobPosting' => self::job_posting( $v, $facts, $unresolved ),
			'Course' => self::course( $v, $facts, $unresolved ),
			'Book' => self::book( $v ),
			'SoftwareApplication' => self::software( $v ),
			'Car' => self::car( $v ),
			'Dataset' => self::dataset( $v ),
			default => self::movie( $v ),
		};
	}

	/**
	 * The properties of a Product.
	 *
	 * @param array<string, mixed> $v The values.
	 * @return array<string, mixed>
	 */
	private static function product( array $v ): array {
		$node = self::copy( $v, array( 'name', 'description', 'sku', 'mpn' ) );

		if ( isset( $v['brand'] ) ) {
			$node['brand'] = self::named( 'Brand', $v['brand'] );
		}

		return $node + self::common( $v );
	}

	/**
	 * The properties of a LocalBusiness.
	 *
	 * @param array<string, mixed> $v The values.
	 * @return array<string, mixed>
	 */
	private static function local_business( array $v ): array {
		$node = self::copy( $v, array( 'name', 'url' ) );

		$node['address'] = self::address( $v['address'] );

		if ( isset( $v['telephone'] ) ) {
			$node['telephone'] = $v['telephone'];
		}

		if ( isset( $v['geo'] ) ) {
			$node['geo'] = array(
				'@type'     => 'GeoCoordinates',
				'latitude'  => $v['geo']['latitude'],
				'longitude' => $v['geo']['longitude'],
			);
		}

		if ( isset( $v['priceRange'] ) ) {
			$node['priceRange'] = $v['priceRange'];
		}

		if ( isset( $v['image'] ) ) {
			$node['image'] = $v['image'];
		}

		if ( isset( $v['openingHours'] ) ) {
			$hours = array();

			foreach ( $v['openingHours'] as $line ) {
				$hours[] = array(
					'@type'     => 'OpeningHoursSpecification',
					'dayOfWeek' => array( $line['dayOfWeek'] ),
					'opens'     => $line['opens'],
					'closes'    => $line['closes'],
				);
			}

			$node['openingHoursSpecification'] = $hours;
		}

		return $node;
	}

	/**
	 * The properties of a FAQPage: each question with its accepted answer.
	 *
	 * @param array<string, mixed> $v The values.
	 * @return array<string, mixed>
	 */
	private static function faq( array $v ): array {
		$node      = self::copy( $v, array( 'name' ) );
		$questions = array();

		foreach ( $v['questions'] as $item ) {
			$questions[] = array(
				'@type'          => 'Question',
				'name'           => $item['question'],
				'acceptedAnswer' => array(
					'@type' => 'Answer',
					'text'  => $item['answer'],
				),
			);
		}

		$node['mainEntity'] = $questions;

		return $node;
	}

	/**
	 * The properties of a HowTo.
	 *
	 * @param array<string, mixed> $v The values.
	 * @return array<string, mixed>
	 */
	private static function how_to( array $v ): array {
		$node  = self::copy( $v, array( 'name', 'description', 'totalTime' ) );
		$steps = array();

		foreach ( $v['steps'] as $item ) {
			$steps[] = self::step( $item );
		}

		$node['step'] = $steps;

		if ( isset( $v['supply'] ) ) {
			$node['supply'] = self::named_list( 'HowToSupply', $v['supply'] );
		}

		if ( isset( $v['tool'] ) ) {
			$node['tool'] = self::named_list( 'HowToTool', $v['tool'] );
		}

		if ( isset( $v['image'] ) ) {
			$node['image'] = $v['image'];
		}

		return $node;
	}

	/**
	 * The properties of a Recipe.
	 *
	 * @param array<string, mixed> $v The values.
	 * @return array<string, mixed>
	 */
	private static function recipe( array $v ): array {
		$node = self::copy( $v, array( 'name', 'description' ) );

		$node['recipeIngredient'] = $v['recipeIngredient'];

		$instructions = array();

		foreach ( $v['recipeInstructions'] as $item ) {
			$instructions[] = self::step( $item );
		}

		$node['recipeInstructions'] = $instructions;
		$node                      += self::copy( $v, array( 'prepTime', 'cookTime', 'totalTime', 'recipeYield', 'recipeCategory', 'recipeCuisine' ) );

		if ( isset( $v['keywords'] ) ) {
			$node['keywords'] = implode( ', ', $v['keywords'] );
		}

		if ( isset( $v['image'] ) ) {
			$node['image'] = $v['image'];
		}

		return $node;
	}

	/**
	 * The properties of an Event.
	 *
	 * @param array<string, mixed>   $v           The values.
	 * @param array<int, Diagnostic> $diagnostics The diagnostics so far; this call appends to it.
	 * @param string                 $origin      The origin of the diagnostics.
	 * @param string                 $entry_id    The identifier of the entry.
	 * @return array<string, mixed>
	 */
	private static function event( array $v, array &$diagnostics, string $origin, string $entry_id ): array {
		$node = self::copy( $v, array( 'name', 'startDate', 'endDate' ) );

		if ( isset( $v['eventStatus'] ) ) {
			$node['eventStatus'] = 'https://schema.org/' . $v['eventStatus'];
		}

		if ( isset( $v['eventAttendanceMode'] ) ) {
			$node['eventAttendanceMode'] = 'https://schema.org/' . $v['eventAttendanceMode'] . 'EventAttendanceMode';
		}

		$places = array();

		if ( isset( $v['placeName'] ) ) {
			$place = array(
				'@type' => 'Place',
				'name'  => $v['placeName'],
			);

			if ( isset( $v['placeAddress'] ) ) {
				$place['address'] = self::address( $v['placeAddress'] );
			}

			$places[] = $place;
		} elseif ( isset( $v['placeAddress'] ) ) {
			$diagnostics[] = new Diagnostic( $origin, $entry_id, 'Event', Diagnostic::INVALID_OPTIONAL, 'placeAddress', Diagnostic::DROPPED );
		}

		if ( isset( $v['onlineUrl'] ) ) {
			$places[] = array(
				'@type' => 'VirtualLocation',
				'url'   => $v['onlineUrl'],
			);
		}

		$node['location'] = 1 === count( $places ) ? $places[0] : $places;

		if ( isset( $v['description'] ) ) {
			$node['description'] = $v['description'];
		}

		if ( isset( $v['image'] ) ) {
			$node['image'] = $v['image'];
		}

		if ( isset( $v['organizer'] ) ) {
			$organizer = array(
				'@type' => 'Organization',
				'name'  => $v['organizer']['name'],
			);

			if ( isset( $v['organizer']['url'] ) ) {
				$organizer['url'] = $v['organizer']['url'];
			}

			$node['organizer'] = $organizer;
		}

		if ( isset( $v['offers'] ) ) {
			$node['offers'] = self::offer( $v['offers'] );
		}

		return $node;
	}

	/**
	 * The properties of a JobPosting.
	 *
	 * @param array<string, mixed> $v          The values.
	 * @param PageFacts            $facts      The facts of the page.
	 * @param array<int, string>   $unresolved The fields whose reference cannot be written; this call appends to it.
	 * @return array<string, mixed>
	 */
	private static function job_posting( array $v, PageFacts $facts, array &$unresolved ): array {
		$node = self::copy( $v, array( 'title', 'description', 'datePosted', 'validThrough', 'employmentType' ) );
		$org  = self::organization( $v['hiringOrganization'], $facts );

		if ( null === $org ) {
			$unresolved[] = 'hiringOrganization';
		} else {
			$node['hiringOrganization'] = $org;
		}

		if ( isset( $v['jobLocation'] ) ) {
			$node['jobLocation'] = array(
				'@type'   => 'Place',
				'address' => self::address( $v['jobLocation'] ),
			);
		}

		if ( isset( $v['remote'] ) ) {
			$node['jobLocationType'] = 'TELECOMMUTE';
		}

		if ( isset( $v['baseSalary'] ) ) {
			$salary = $v['baseSalary'];
			$amount = array( '@type' => 'QuantitativeValue' );

			foreach ( array( 'value', 'minValue', 'maxValue' ) as $name ) {
				if ( isset( $salary[ $name ] ) ) {
					$amount[ $name ] = self::number( (string) $salary[ $name ] );
				}
			}

			$amount['unitText'] = $salary['unitText'];

			$node['baseSalary'] = array(
				'@type'    => 'MonetaryAmount',
				'currency' => $salary['currency'],
				'value'    => $amount,
			);
		}

		return $node;
	}

	/**
	 * The properties of a Course.
	 *
	 * @param array<string, mixed> $v          The values.
	 * @param PageFacts            $facts      The facts of the page.
	 * @param array<int, string>   $unresolved The fields whose reference cannot be written; this call appends to it.
	 * @return array<string, mixed>
	 */
	private static function course( array $v, PageFacts $facts, array &$unresolved ): array {
		$node = self::copy( $v, array( 'name', 'description' ) );
		$org  = self::organization( $v['provider'], $facts );

		if ( null === $org ) {
			$unresolved[] = 'provider';
		} else {
			$node['provider'] = $org;
		}

		return $node + self::copy( $v, array( 'url', 'courseCode' ) ) + ( isset( $v['image'] ) ? array( 'image' => $v['image'] ) : array() );
	}

	/**
	 * The properties of a Book.
	 *
	 * @param array<string, mixed> $v The values.
	 * @return array<string, mixed>
	 */
	private static function book( array $v ): array {
		$node           = self::copy( $v, array( 'name' ) );
		$node['author'] = self::named_list( 'Person', $v['author'] );
		$node          += self::copy( $v, array( 'isbn', 'bookEdition', 'datePublished' ) );

		if ( isset( $v['numberOfPages'] ) ) {
			$node['numberOfPages'] = $v['numberOfPages'];
		}

		$node += self::copy( $v, array( 'inLanguage' ) );

		if ( isset( $v['publisher'] ) ) {
			$node['publisher'] = self::named( 'Organization', $v['publisher'] );
		}

		return $node + self::copy( $v, array( 'description' ) ) + self::common( $v, false );
	}

	/**
	 * The properties of a SoftwareApplication.
	 *
	 * @param array<string, mixed> $v The values.
	 * @return array<string, mixed>
	 */
	private static function software( array $v ): array {
		$node = self::copy( $v, array( 'name', 'applicationCategory', 'operatingSystem', 'softwareVersion', 'downloadUrl', 'description' ) );

		return $node + self::common( $v );
	}

	/**
	 * The properties of a Car.
	 *
	 * @param array<string, mixed> $v The values.
	 * @return array<string, mixed>
	 */
	private static function car( array $v ): array {
		$node = self::copy( $v, array( 'name' ) );

		if ( isset( $v['brand'] ) ) {
			$node['brand'] = self::named( 'Brand', $v['brand'] );
		}

		$node += self::copy( $v, array( 'model', 'vehicleIdentificationNumber', 'description' ) );

		return $node + self::common( $v );
	}

	/**
	 * The properties of a Dataset.
	 *
	 * @param array<string, mixed> $v The values.
	 * @return array<string, mixed>
	 */
	private static function dataset( array $v ): array {
		$node = self::copy( $v, array( 'name', 'description', 'url', 'license' ) );

		if ( isset( $v['keywords'] ) ) {
			$node['keywords'] = $v['keywords'];
		}

		if ( isset( $v['distribution'] ) ) {
			$downloads = array();

			foreach ( $v['distribution'] as $item ) {
				$download = array(
					'@type'      => 'DataDownload',
					'contentUrl' => $item['contentUrl'],
				);

				foreach ( array( 'encodingFormat', 'name' ) as $name ) {
					if ( isset( $item[ $name ] ) ) {
						$download[ $name ] = $item[ $name ];
					}
				}

				$downloads[] = $download;
			}

			$node['distribution'] = $downloads;
		}

		return $node;
	}

	/**
	 * The properties of a Movie.
	 *
	 * @param array<string, mixed> $v The values.
	 * @return array<string, mixed>
	 */
	private static function movie( array $v ): array {
		$node = self::copy( $v, array( 'name' ) );

		if ( isset( $v['director'] ) ) {
			$node['director'] = self::named_list( 'Person', $v['director'] );
		}

		return $node + self::copy( $v, array( 'dateCreated', 'duration', 'description' ) ) + self::common( $v );
	}

	/**
	 * The image list, the address and the offer that several types share, in this order.
	 *
	 * @param array<string, mixed> $v     The values.
	 * @param bool                 $offer Whether the type has an offer.
	 * @return array<string, mixed>
	 */
	private static function common( array $v, bool $offer = true ): array {
		$node = array();

		if ( isset( $v['image'] ) ) {
			$node['image'] = $v['image'];
		}

		if ( isset( $v['url'] ) ) {
			$node['url'] = $v['url'];
		}

		if ( $offer && isset( $v['offers'] ) ) {
			$node['offers'] = self::offer( $v['offers'] );
		}

		return $node;
	}

	/**
	 * The values of some names that are given, in the order of the names.
	 *
	 * @param array<string, mixed> $v     The values.
	 * @param array<int, string>   $names The names.
	 * @return array<string, mixed>
	 *
	 * @phpstan-param list<string> $names
	 */
	private static function copy( array $v, array $names ): array {
		$out = array();

		foreach ( $names as $name ) {
			if ( isset( $v[ $name ] ) ) {
				$out[ $name ] = $v[ $name ];
			}
		}

		return $out;
	}

	/**
	 * An object of a type with a name.
	 *
	 * @param string $type The type.
	 * @param mixed  $name The name.
	 * @return array{'@type': string, name: mixed}
	 */
	private static function named( string $type, mixed $name ): array {
		return array(
			'@type' => $type,
			'name'  => $name,
		);
	}

	/**
	 * A list of objects of a type, one for each name.
	 *
	 * @param string             $type  The type.
	 * @param array<int, string> $names The names.
	 * @return list<array{'@type': string, name: mixed}>
	 *
	 * @phpstan-param list<string> $names
	 */
	private static function named_list( string $type, array $names ): array {
		return array_map( static fn ( mixed $name ): array => self::named( $type, $name ), $names );
	}

	/**
	 * A step of a how-to or a recipe.
	 *
	 * @param array<string, mixed> $item The values of the step.
	 * @return array<string, mixed>
	 */
	private static function step( array $item ): array {
		$step = array( '@type' => 'HowToStep' );

		foreach ( array( 'name', 'text', 'url', 'image' ) as $name ) {
			if ( isset( $item[ $name ] ) ) {
				$step[ $name ] = $item[ $name ];
			}
		}

		return $step;
	}

	/**
	 * A postal address.
	 *
	 * @param array<string, mixed> $address The values of the address.
	 * @return array<string, mixed>
	 */
	private static function address( array $address ): array {
		$node = array( '@type' => 'PostalAddress' );

		foreach ( array( 'streetAddress', 'addressLocality', 'addressRegion', 'postalCode', 'addressCountry' ) as $name ) {
			if ( isset( $address[ $name ] ) ) {
				$node[ $name ] = $address[ $name ];
			}
		}

		return $node;
	}

	/**
	 * An offer.
	 *
	 * @param array<string, mixed> $offer The values of the offer.
	 * @return array<string, mixed>
	 */
	private static function offer( array $offer ): array {
		$node = array(
			'@type'         => 'Offer',
			'price'         => $offer['price'],
			'priceCurrency' => $offer['priceCurrency'],
		);

		if ( isset( $offer['availability'] ) ) {
			$node['availability'] = 'https://schema.org/' . $offer['availability'];
		}

		return $node + self::copy( $offer, array( 'url', 'priceValidUntil' ) );
	}

	/**
	 * The organization of a hiring organization or a course provider: a reference to the owner node of the site when the entry names the identity of
	 * the site (null when the page has no such node), else an inline Organization with the name, the website and the logo that were given.
	 *
	 * @param array<string, mixed> $group The values of the group.
	 * @param PageFacts            $facts The facts of the page.
	 * @return array<string, mixed>|null
	 */
	private static function organization( array $group, PageFacts $facts ): ?array {
		if ( true === ( $group['siteIdentity'] ?? false ) ) {
			return null === $facts->owner_id ? null : array( '@id' => $facts->owner_id );
		}

		$node = self::named( 'Organization', $group['name'] );

		if ( isset( $group['url'] ) ) {
			$node['sameAs'] = $group['url'];
		}

		if ( isset( $group['logo'] ) ) {
			$node['logo'] = $group['logo'];
		}

		return $node;
	}

	/**
	 * A decimal text as a number: a whole number as an integer, else a float.
	 *
	 * @param string $price A price that Values accepted.
	 */
	private static function number( string $price ): int|float {
		return str_contains( $price, '.' ) ? (float) $price : (int) $price;
	}

	/**
	 * The answer of a refusal.
	 *
	 * @param array<int, Diagnostic> $diagnostics The diagnostics.
	 * @return array{node: null, diagnostics: list<Diagnostic>}
	 *
	 * @phpstan-param list<Diagnostic> $diagnostics
	 */
	private static function refused( array $diagnostics ): array {
		return array(
			'node'        => null,
			'diagnostics' => $diagnostics,
		);
	}
}
