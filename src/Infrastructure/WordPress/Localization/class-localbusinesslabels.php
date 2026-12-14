<?php
/**
 * The words of a business type of a location, in the language of the person who sees them.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Localization;

use MagneroSEO\Domain\Local\BusinessTypes;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The WordPress side of BusinessTypes::words(): the domain keeps the schema.org type codes ("CafeOrCoffeeShop") and their plain English words, and this class gives each of the accepted codes its own literal text of the
 * plugin domain, so the extractor and the catalog see it. The English of every label is exactly what BusinessTypes::words() gives for that code (including the one code that has no word break, "HVACBusiness").
 *
 * Only the label that people read is presented. The code is what the form posts, what a select option carries as its value, what is stored and what is written as structured data; none of that goes through here. A value that is
 * not one of the accepted codes (a stored value from outside, a text that merely looks like a label such as "Cafe Or Coffee Shop") is NOT handed to gettext, so no variable ever becomes a translation key: it gets the same
 * words as before, from the domain. No hook, option, transient, cache or locale switch is used.
 */
final class LocalBusinessLabels {

	/**
	 * The label of a business type for people.
	 *
	 * @param string $type The type code, as stored.
	 */
	public static function words( string $type ): string {
		return match ( $type ) {
			'LocalBusiness' => __( 'Local Business', 'magnero-seo' ),
			'AccountingService' => __( 'Accounting Service', 'magnero-seo' ),
			'Attorney' => __( 'Attorney', 'magnero-seo' ),
			'AutoBodyShop' => __( 'Auto Body Shop', 'magnero-seo' ),
			'AutoDealer' => __( 'Auto Dealer', 'magnero-seo' ),
			'AutoPartsStore' => __( 'Auto Parts Store', 'magnero-seo' ),
			'AutoRental' => __( 'Auto Rental', 'magnero-seo' ),
			'AutoRepair' => __( 'Auto Repair', 'magnero-seo' ),
			'AutoWash' => __( 'Auto Wash', 'magnero-seo' ),
			'Bakery' => __( 'Bakery', 'magnero-seo' ),
			'BarOrPub' => __( 'Bar Or Pub', 'magnero-seo' ),
			'BeautySalon' => __( 'Beauty Salon', 'magnero-seo' ),
			'BikeStore' => __( 'Bike Store', 'magnero-seo' ),
			'BookStore' => __( 'Book Store', 'magnero-seo' ),
			'CafeOrCoffeeShop' => __( 'Cafe Or Coffee Shop', 'magnero-seo' ),
			'Campground' => __( 'Campground', 'magnero-seo' ),
			'ChildCare' => __( 'Child Care', 'magnero-seo' ),
			'ClothingStore' => __( 'Clothing Store', 'magnero-seo' ),
			'ComputerStore' => __( 'Computer Store', 'magnero-seo' ),
			'DaySpa' => __( 'Day Spa', 'magnero-seo' ),
			'Dentist' => __( 'Dentist', 'magnero-seo' ),
			'Electrician' => __( 'Electrician', 'magnero-seo' ),
			'ElectronicsStore' => __( 'Electronics Store', 'magnero-seo' ),
			'EntertainmentBusiness' => __( 'Entertainment Business', 'magnero-seo' ),
			'ExerciseGym' => __( 'Exercise Gym', 'magnero-seo' ),
			'FastFoodRestaurant' => __( 'Fast Food Restaurant', 'magnero-seo' ),
			'FinancialService' => __( 'Financial Service', 'magnero-seo' ),
			'Florist' => __( 'Florist', 'magnero-seo' ),
			'FurnitureStore' => __( 'Furniture Store', 'magnero-seo' ),
			'GasStation' => __( 'Gas Station', 'magnero-seo' ),
			'GeneralContractor' => __( 'General Contractor', 'magnero-seo' ),
			'GolfCourse' => __( 'Golf Course', 'magnero-seo' ),
			'GroceryStore' => __( 'Grocery Store', 'magnero-seo' ),
			'HairSalon' => __( 'Hair Salon', 'magnero-seo' ),
			'HardwareStore' => __( 'Hardware Store', 'magnero-seo' ),
			'HealthClub' => __( 'Health Club', 'magnero-seo' ),
			'HomeGoodsStore' => __( 'Home Goods Store', 'magnero-seo' ),
			'Hotel' => __( 'Hotel', 'magnero-seo' ),
			'HousePainter' => __( 'House Painter', 'magnero-seo' ),
			'HVACBusiness' => __( 'HVACBusiness', 'magnero-seo' ),
			'IceCreamShop' => __( 'Ice Cream Shop', 'magnero-seo' ),
			'InsuranceAgency' => __( 'Insurance Agency', 'magnero-seo' ),
			'JewelryStore' => __( 'Jewelry Store', 'magnero-seo' ),
			'LegalService' => __( 'Legal Service', 'magnero-seo' ),
			'Library' => __( 'Library', 'magnero-seo' ),
			'Locksmith' => __( 'Locksmith', 'magnero-seo' ),
			'LodgingBusiness' => __( 'Lodging Business', 'magnero-seo' ),
			'MedicalClinic' => __( 'Medical Clinic', 'magnero-seo' ),
			'MobilePhoneStore' => __( 'Mobile Phone Store', 'magnero-seo' ),
			'Motel' => __( 'Motel', 'magnero-seo' ),
			'MovingCompany' => __( 'Moving Company', 'magnero-seo' ),
			'MusicStore' => __( 'Music Store', 'magnero-seo' ),
			'NailSalon' => __( 'Nail Salon', 'magnero-seo' ),
			'Notary' => __( 'Notary', 'magnero-seo' ),
			'OfficeEquipmentStore' => __( 'Office Equipment Store', 'magnero-seo' ),
			'Optician' => __( 'Optician', 'magnero-seo' ),
			'PetStore' => __( 'Pet Store', 'magnero-seo' ),
			'Pharmacy' => __( 'Pharmacy', 'magnero-seo' ),
			'Physician' => __( 'Physician', 'magnero-seo' ),
			'Plumber' => __( 'Plumber', 'magnero-seo' ),
			'ProfessionalService' => __( 'Professional Service', 'magnero-seo' ),
			'RealEstateAgent' => __( 'Real Estate Agent', 'magnero-seo' ),
			'Restaurant' => __( 'Restaurant', 'magnero-seo' ),
			'RoofingContractor' => __( 'Roofing Contractor', 'magnero-seo' ),
			'ShoeStore' => __( 'Shoe Store', 'magnero-seo' ),
			'SportingGoodsStore' => __( 'Sporting Goods Store', 'magnero-seo' ),
			'Store' => __( 'Store', 'magnero-seo' ),
			'TattooParlor' => __( 'Tattoo Parlor', 'magnero-seo' ),
			'TireShop' => __( 'Tire Shop', 'magnero-seo' ),
			'ToyStore' => __( 'Toy Store', 'magnero-seo' ),
			'TravelAgency' => __( 'Travel Agency', 'magnero-seo' ),
			'VeterinaryCare' => __( 'Veterinary Care', 'magnero-seo' ),
			default => BusinessTypes::words( $type ),
		};
	}
}
