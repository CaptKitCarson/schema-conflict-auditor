<?php
/**
 * Auditor — orchestrates scanning a set of URLs and returning a report.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class SCA_Auditor {

	/**
	 * Audit a list of URLs.
	 *
	 * @param string[] $urls
	 * @return array<int,array{url:string,ok:bool,error:?string,blocks_count:int,entities_count:int,conflicts:array,sources:array}>
	 */
	public function audit_urls( $urls ) {
		$fetcher    = new SCA_Fetcher();
		$parser     = new SCA_Parser();
		$identifier = new SCA_Source_Identifier();
		$detector   = new SCA_Detector( $parser, $identifier );

		$report = array();

		foreach ( $urls as $url ) {
			$html = $fetcher->fetch( $url );
			if ( is_wp_error( $html ) ) {
				$report[] = array(
					'url'             => $url,
					'ok'              => false,
					'error'           => $html->get_error_message(),
					'blocks_count'    => 0,
					'entities_count'  => 0,
					'conflicts'       => array(),
					'sources'         => array(),
				);
				continue;
			}

			$blocks   = $parser->extract_blocks( $html );
			$entities = $parser->flatten_entities( $blocks );

			$sources = array();
			foreach ( $blocks as $block ) {
				$src = $identifier->identify( $block );
				if ( ! isset( $sources[ $src ] ) ) {
					$sources[ $src ] = 0;
				}
				$sources[ $src ]++;
			}

			$report[] = array(
				'url'            => $url,
				'ok'             => true,
				'error'          => null,
				'blocks_count'   => count( $blocks ),
				'entities_count' => count( $entities ),
				'conflicts'      => $detector->detect( $blocks, $entities ),
				'sources'        => $sources,
			);
		}

		return $report;
	}

	/**
	 * Build the sample URL set based on plugin settings.
	 *
	 * @return string[]
	 */
	public function build_sample_urls() {
		$settings = wp_parse_args( get_option( 'sca_settings', array() ), array(
			'sample_size'      => 10,
			'include_home'     => 1,
			'include_posts'    => 1,
			'include_pages'    => 1,
			'include_products' => 1,
		) );

		$urls = array();

		if ( ! empty( $settings['include_home'] ) ) {
			$urls[] = home_url( '/' );
		}

		$sample = max( 1, (int) $settings['sample_size'] );
		$per_type = max( 1, (int) floor( $sample / 3 ) );

		if ( ! empty( $settings['include_posts'] ) ) {
			$posts = get_posts( array(
				'numberposts' => $per_type,
				'post_type'   => 'post',
				'post_status' => 'publish',
				'orderby'     => 'date',
				'order'       => 'DESC',
			) );
			foreach ( $posts as $p ) {
				$urls[] = get_permalink( $p );
			}
		}

		if ( ! empty( $settings['include_pages'] ) ) {
			$pages = get_posts( array(
				'numberposts' => $per_type,
				'post_type'   => 'page',
				'post_status' => 'publish',
				'orderby'     => 'date',
				'order'       => 'DESC',
			) );
			foreach ( $pages as $p ) {
				$urls[] = get_permalink( $p );
			}
		}

		if ( ! empty( $settings['include_products'] ) && post_type_exists( 'product' ) ) {
			$products = get_posts( array(
				'numberposts' => $per_type,
				'post_type'   => 'product',
				'post_status' => 'publish',
				'orderby'     => 'date',
				'order'       => 'DESC',
			) );
			foreach ( $products as $p ) {
				$urls[] = get_permalink( $p );
			}
		}

		return array_values( array_unique( array_filter( $urls ) ) );
	}
}
