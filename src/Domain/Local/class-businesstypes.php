<?php
/**
 * The business types a local business location may have.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Local;

/**
 * The closed list of schema.org types a location may have: LocalBusiness and a bounded set of subtypes. Any other value is refused,
 * never guessed. Pure and stateless.
 */
final class BusinessTypes {

	/**
	 * The generic type, used when nothing more specific is chosen.
	 */
	public const DEFAULT = 'LocalBusiness';

	/**
	 * The accepted types, in the order they are offered.
	 */
	private const TYPES = array(
		'LocalBusiness',
		'AccountingService',
		'Attorney',
		'AutoBodyShop',
		'AutoDealer',
		'AutoPartsStore',
		'AutoRental',
		'AutoRepair',
		'AutoWash',
		'Bakery',
		'BarOrPub',
		'BeautySalon',
		'BikeStore',
		'BookStore',
		'CafeOrCoffeeShop',
		'Campground',
		'ChildCare',
		'ClothingStore',
		'ComputerStore',
		'DaySpa',
		'Dentist',
		'Electrician',
		'ElectronicsStore',
		'EntertainmentBusiness',
		'ExerciseGym',
		'FastFoodRestaurant',
		'FinancialService',
		'Florist',
		'FurnitureStore',
		'GasStation',
		'GeneralContractor',
		'GolfCourse',
		'GroceryStore',
		'HairSalon',
		'HardwareStore',
		'HealthClub',
		'HomeGoodsStore',
		'Hotel',
		'HousePainter',
		'HVACBusiness',
		'IceCreamShop',
		'InsuranceAgency',
		'JewelryStore',
		'LegalService',
		'Library',
		'Locksmith',
		'LodgingBusiness',
		'MedicalClinic',
		'MobilePhoneStore',
		'Motel',
		'MovingCompany',
		'MusicStore',
		'NailSalon',
		'Notary',
		'OfficeEquipmentStore',
		'Optician',
		'PetStore',
		'Pharmacy',
		'Physician',
		'Plumber',
		'ProfessionalService',
		'RealEstateAgent',
		'Restaurant',
		'RoofingContractor',
		'ShoeStore',
		'SportingGoodsStore',
		'Store',
		'TattooParlor',
		'TireShop',
		'ToyStore',
		'TravelAgency',
		'VeterinaryCare',
	);

	/**
	 * Every accepted type, in the order they are offered.
	 *
	 * @return string[]
	 */
	public static function all(): array {
		return self::TYPES;
	}

	/**
	 * Whether the value is exactly one of the accepted types (same spelling, same letter case, no padding).
	 *
	 * @param mixed $type Candidate, any type.
	 */
	public static function is_valid( mixed $type ): bool {
		return is_string( $type ) && in_array( $type, self::TYPES, true );
	}

	/**
	 * The words of a type for people: "CafeOrCoffeeShop" is "Cafe Or Coffee Shop". Plain English vocabulary, not translated.
	 *
	 * @param string $type An accepted type.
	 */
	public static function words( string $type ): string {
		return trim( (string) preg_replace( '/(?<=[a-z])(?=[A-Z])/', ' ', $type ) );
	}
}
