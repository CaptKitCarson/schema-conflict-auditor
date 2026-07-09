<?php
/**
 * Detector — takes flattened entities from Parser and returns conflicts.
 *
 * Conflict severities:
 *   error   — Google will drop or mis-render rich results
 *   warning — likely SEO harm; Google may pick "the wrong" entity
 *   info    — non-canonical but tolerated
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class SCA_Detector {

	/** @var SCA_Parser */
	private $parser;

	/** @var SCA_Source_Identifier */
	private $identifier;

	public function __construct( SCA_Parser $parser, SCA_Source_Identifier $identifier ) {
		$this->parser     = $parser;
		$this->identifier = $identifier;
	}

	/**
	 * Detect conflicts across a URL's parsed blocks + entities.
	 *
	 * @param array $blocks   Output of SCA_Parser::extract_blocks().
	 * @param array $entities Output of SCA_Parser::flatten_entities().
	 * @return array<int,array{severity:string,code:string,message:string,affected:array,sources:array}>
	 */
	public function detect( $blocks, $entities ) {
		$conflicts = array();

		// Malformed / invalid JSON blocks.
		foreach ( $blocks as $idx => $block ) {
			if ( ! empty( $block['error'] ) ) {
				$conflicts[] = array(
					'severity' => 'error',
					'code'     => 'invalid_json_ld',
					'message'  => sprintf(
						/* translators: %s: parser error message */
						__( 'Block %1$d contains malformed JSON-LD: %2$s. Google will silently discard this block.', 'schema-conflict-auditor' ),
						$idx + 1,
						$block['error']
					),
					'affected' => array( 'block_' . $idx ),
					'sources'  => array( $this->identifier->identify( $block ) ),
				);
			}
		}

		// Group entities by canonical type.
		$by_type = array();
		foreach ( $entities as $entity ) {
			$types = $this->parser->get_types( $entity );
			foreach ( $types as $type ) {
				$by_type[ $type ][] = $entity;
			}
		}

		// Root-entity duplicates that hurt.
		$root_singletons = array(
			'Organization'   => 'warning',
			'LocalBusiness'  => 'error',
			'WebSite'        => 'warning',
			'BreadcrumbList' => 'error',
			'FAQPage'        => 'error',
		);

		foreach ( $root_singletons as $type => $severity ) {
			// Include subtypes of LocalBusiness (Restaurant, Store, etc.)
			$matched = $this->collect_type_and_subtypes( $by_type, $type );
			if ( count( $matched ) > 1 ) {
				$sources = array_unique( array_map( function ( $entity ) use ( $blocks ) {
					$idx = isset( $entity['_sca_block_index'] ) ? $entity['_sca_block_index'] : null;
					return null !== $idx && isset( $blocks[ $idx ] )
						? $this->identifier->identify( $blocks[ $idx ] )
						: 'unknown';
				}, $matched ) );

				$conflicts[] = array(
					'severity' => $severity,
					'code'     => 'duplicate_' . strtolower( $type ),
					'message'  => sprintf(
						/* translators: 1: schema type, 2: count */
						__( '%2$d competing %1$s blocks found. Google picks one and may drop the others. Merge them into a single @graph with shared @id references.', 'schema-conflict-auditor' ),
						$type,
						count( $matched )
					),
					'affected' => $this->entity_labels( $matched ),
					'sources'  => array_values( $sources ),
				);
			}
		}

		// Article family conflict: Article + NewsArticle + BlogPosting on same page.
		$article_types_present = array();
		foreach ( array( 'Article', 'NewsArticle', 'BlogPosting', 'ScholarlyArticle' ) as $t ) {
			if ( isset( $by_type[ $t ] ) && count( $by_type[ $t ] ) > 0 ) {
				$article_types_present[ $t ] = $by_type[ $t ];
			}
		}
		if ( count( $article_types_present ) > 1 ) {
			$flat = array();
			foreach ( $article_types_present as $list ) {
				$flat = array_merge( $flat, $list );
			}
			$sources = array_unique( array_map( function ( $entity ) use ( $blocks ) {
				$idx = isset( $entity['_sca_block_index'] ) ? $entity['_sca_block_index'] : null;
				return null !== $idx && isset( $blocks[ $idx ] )
					? $this->identifier->identify( $blocks[ $idx ] )
					: 'unknown';
			}, $flat ) );

			$conflicts[] = array(
				'severity' => 'error',
				'code'     => 'article_type_conflict',
				'message'  => sprintf(
					/* translators: %s: comma-separated types */
					__( 'Multiple Article subtypes on one page (%s). Pick one — Article, NewsArticle, or BlogPosting — or Google will show mixed signals.', 'schema-conflict-auditor' ),
					implode( ', ', array_keys( $article_types_present ) )
				),
				'affected' => $this->entity_labels( $flat ),
				'sources'  => array_values( $sources ),
			);
		}

		// Product duplicates (Woo + SEO plugin double-emit).
		$products = $this->collect_type_and_subtypes( $by_type, 'Product' );
		if ( count( $products ) > 1 ) {
			$sources = array_unique( array_map( function ( $entity ) use ( $blocks ) {
				$idx = isset( $entity['_sca_block_index'] ) ? $entity['_sca_block_index'] : null;
				return null !== $idx && isset( $blocks[ $idx ] )
					? $this->identifier->identify( $blocks[ $idx ] )
					: 'unknown';
			}, $products ) );
			$conflicts[] = array(
				'severity' => 'error',
				'code'     => 'duplicate_product',
				'message'  => sprintf(
					__( '%d competing Product schema blocks found. WooCommerce and your SEO plugin are both emitting Product — disable one to prevent price/availability rich-result glitches.', 'schema-conflict-auditor' ),
					count( $products )
				),
				'affected' => $this->entity_labels( $products ),
				'sources'  => array_values( $sources ),
			);
		}

		// WebPage duplicates (@id collision or missing @id).
		if ( isset( $by_type['WebPage'] ) && count( $by_type['WebPage'] ) > 1 ) {
			$conflicts[] = array(
				'severity' => 'warning',
				'code'     => 'duplicate_webpage',
				'message'  => __( 'Multiple WebPage entities found. Consolidate to one WebPage per URL and use @id to link to it from Article/Product.', 'schema-conflict-auditor' ),
				'affected' => $this->entity_labels( $by_type['WebPage'] ),
				'sources'  => array(),
			);
		}

		// Missing @id references — Article referencing publisher/isPartOf that don't resolve.
		$id_index = array();
		foreach ( $entities as $entity ) {
			if ( isset( $entity['@id'] ) && is_string( $entity['@id'] ) ) {
				$id_index[ $entity['@id'] ] = true;
			}
		}
		$broken_refs = array();
		foreach ( $entities as $entity ) {
			foreach ( array( 'publisher', 'isPartOf', 'author', 'mainEntityOfPage', 'about' ) as $key ) {
				if ( isset( $entity[ $key ]['@id'] ) && is_string( $entity[ $key ]['@id'] ) ) {
					$ref = $entity[ $key ]['@id'];
					if ( ! isset( $id_index[ $ref ] ) ) {
						$broken_refs[] = array(
							'entity' => $this->entity_label( $entity ),
							'field'  => $key,
							'ref'    => $ref,
						);
					}
				}
			}
		}
		if ( ! empty( $broken_refs ) ) {
			$msgs = array_map( function ( $r ) {
				return sprintf( '%s.%s → %s', $r['entity'], $r['field'], $r['ref'] );
			}, array_slice( $broken_refs, 0, 5 ) );
			$conflicts[] = array(
				'severity' => 'warning',
				'code'     => 'broken_id_ref',
				'message'  => sprintf(
					/* translators: %s: list of broken references */
					__( '%d unresolved @id reference(s) between entities. Example: %s. Emit the referenced entity somewhere on the page or drop the reference.', 'schema-conflict-auditor' ),
					count( $broken_refs ),
					implode( '; ', $msgs )
				),
				'affected' => array_map( function ( $r ) { return $r['entity']; }, $broken_refs ),
				'sources'  => array(),
			);
		}

		return $conflicts;
	}

	/**
	 * Collect entities whose @type matches or is a known subtype of the given type.
	 */
	private function collect_type_and_subtypes( $by_type, $parent ) {
		$subtypes = array(
			'LocalBusiness' => array(
				'AnimalShelter', 'ArchiveOrganization', 'AutomotiveBusiness', 'ChildCare',
				'Dentist', 'DryCleaningOrLaundry', 'EmergencyService', 'EmploymentAgency',
				'EntertainmentBusiness', 'FinancialService', 'FoodEstablishment', 'Restaurant',
				'CafeOrCoffeeShop', 'Bakery', 'BarOrPub', 'FastFoodRestaurant', 'IceCreamShop',
				'Winery', 'GovernmentOffice', 'HealthAndBeautyBusiness', 'DaySpa', 'HairSalon',
				'HomeAndConstructionBusiness', 'Electrician', 'GeneralContractor', 'HVACBusiness',
				'HousePainter', 'Locksmith', 'MovingCompany', 'Plumber', 'RoofingContractor',
				'InternetCafe', 'LegalService', 'Attorney', 'Notary', 'Library', 'LodgingBusiness',
				'BedAndBreakfast', 'Campground', 'Hostel', 'Hotel', 'Motel', 'Resort',
				'MedicalBusiness', 'ProfessionalService', 'RadioStation', 'RealEstateAgent',
				'RecyclingCenter', 'SelfStorage', 'ShoppingCenter', 'SportsActivityLocation',
				'Store', 'AutoPartsStore', 'BikeStore', 'BookStore', 'ClothingStore',
				'ComputerStore', 'ConvenienceStore', 'DepartmentStore', 'ElectronicsStore',
				'Florist', 'FurnitureStore', 'GardenStore', 'GroceryStore', 'HardwareStore',
				'HobbyShop', 'HomeGoodsStore', 'JewelryStore', 'LiquorStore', 'MensClothingStore',
				'MobilePhoneStore', 'MovieRentalStore', 'MusicStore', 'OfficeEquipmentStore',
				'OutletStore', 'PawnShop', 'PetStore', 'ShoeStore', 'SportingGoodsStore',
				'TireShop', 'ToyStore', 'WholesaleStore', 'TelevisionStation', 'TouristInformationCenter',
				'TravelAgency',
			),
			'Organization' => array(
				'Airline', 'Consortium', 'Corporation', 'EducationalOrganization', 'FundingScheme',
				'GovernmentOrganization', 'LibrarySystem', 'MedicalOrganization', 'NGO',
				'NewsMediaOrganization', 'PerformingGroup', 'Project', 'ResearchOrganization',
				'SportsOrganization', 'WorkersUnion',
			),
			'Product' => array( 'IndividualProduct', 'ProductCollection', 'ProductGroup', 'ProductModel', 'SomeProducts', 'Vehicle', 'Car' ),
		);

		$matched = isset( $by_type[ $parent ] ) ? $by_type[ $parent ] : array();
		if ( isset( $subtypes[ $parent ] ) ) {
			foreach ( $subtypes[ $parent ] as $sub ) {
				if ( isset( $by_type[ $sub ] ) ) {
					$matched = array_merge( $matched, $by_type[ $sub ] );
				}
			}
		}
		return $matched;
	}

	private function entity_label( $entity ) {
		$parts = array();
		$types = $this->parser->get_types( $entity );
		if ( ! empty( $types ) ) {
			$parts[] = implode( '/', $types );
		}
		if ( isset( $entity['name'] ) && is_string( $entity['name'] ) ) {
			$parts[] = '"' . mb_substr( $entity['name'], 0, 40 ) . '"';
		} elseif ( isset( $entity['@id'] ) && is_string( $entity['@id'] ) ) {
			$parts[] = $entity['@id'];
		}
		return implode( ' ', $parts );
	}

	private function entity_labels( $entities ) {
		return array_map( array( $this, 'entity_label' ), $entities );
	}
}
