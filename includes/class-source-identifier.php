<?php
/**
 * Source Identifier — best-effort attribution of a JSON-LD block to the
 * plugin/theme that emitted it. Uses HTML-comment sniffing on the 500 chars
 * of HTML preceding each block, plus structural fingerprints in the payload.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class SCA_Source_Identifier {

	/**
	 * Identify the source of a block.
	 *
	 * @param array $block  Block dict from SCA_Parser::extract_blocks().
	 * @return string One of: yoast, rankmath, aioseo, seopress, woocommerce,
	 *                schema-pro, jetpack, wpseo-local, theme, unknown.
	 */
	public function identify( $block ) {
		$preceding = strtolower( $block['preceding_html'] );
		$data      = $block['data'];
		$json_cs  = '';  // Case-sensitive original JSON.
		$json_lc  = '';  // Lowercased copy for case-insensitive checks.
		if ( is_array( $data ) ) {
			$encoded = wp_json_encode( $data );
			if ( is_string( $encoded ) ) {
				$json_cs = $encoded;
				$json_lc = strtolower( $encoded );
			}
		}

		// Strong structural fingerprints win over comment proximity — comments
		// can easily bleed in from prior blocks and mis-attribute output.
		if ( '' !== $json_lc ) {
			// WooCommerce owns Product schema. SKU + offers on a Product is Woo.
			if ( false !== strpos( $json_lc, '"@type":"product"' )
				&& false !== strpos( $json_lc, '"sku"' )
				&& false !== strpos( $json_lc, '"offers"' ) ) {
				return 'woocommerce';
			}
			// Rank Math @id conventions use CAPITALIZED fragments (#Organization).
			// Check case-sensitive first so we don't misroute to Yoast.
			if ( preg_match( '~"@id":"[^"]+\#(Organization|Person|BreadcrumbList|Article|Product|WebPage|WebSite)"~', $json_cs ) ) {
				return 'rankmath';
			}
			// Yoast @id conventions use LOWERCASE fragments (#organization / #website / #person).
			if ( preg_match( '~"@id":"[^"]+\#(website|organization|person|primaryimage|webpage)"~', $json_cs ) ) {
				return 'yoast';
			}
		}

		// Comment fingerprints — use rightmost match so the closest comment
		// (immediately preceding the block) wins over an earlier one.
		$candidates = array(
			'yoast'      => array( 'yoast seo', 'wpseo' ),
			'rankmath'   => array( 'rank math', 'rankmath' ),
			'aioseo'     => array( 'all in one seo', 'aioseo' ),
			'seopress'   => array( 'seopress' ),
			'schema-pro' => array( 'schema pro', 'wp-schema-pro' ),
			'jetpack'    => array( 'jetpack' ),
		);
		$best_source = null;
		$best_pos    = -1;
		foreach ( $candidates as $source => $needles ) {
			foreach ( $needles as $needle ) {
				$pos = strrpos( $preceding, $needle );
				if ( false !== $pos && $pos > $best_pos ) {
					$best_pos    = $pos;
					$best_source = $source;
				}
			}
		}
		if ( null !== $best_source ) {
			return $best_source;
		}

		// If it's just sitting in the <body>, likely theme-emitted.
		if ( false !== strpos( $preceding, '<body' ) || false !== strpos( $preceding, '</header>' ) ) {
			return 'theme';
		}

		return 'unknown';
	}

	/**
	 * Human-readable source label.
	 */
	public function label( $source ) {
		$labels = array(
			'yoast'       => 'Yoast SEO',
			'rankmath'    => 'Rank Math',
			'aioseo'      => 'All in One SEO',
			'seopress'    => 'SEOPress',
			'woocommerce' => 'WooCommerce',
			'schema-pro'  => 'Schema Pro',
			'jetpack'     => 'Jetpack',
			'theme'       => 'Theme (unattributed)',
			'unknown'     => 'Unknown source',
		);
		return isset( $labels[ $source ] ) ? $labels[ $source ] : 'Unknown source';
	}
}
