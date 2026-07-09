<?php
/**
 * Parser — extracts JSON-LD blocks from raw HTML and normalizes them into
 * a flat entity list. Handles single-object blocks, arrays, and @graph.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class SCA_Parser {

	/**
	 * Extract all JSON-LD script blocks from HTML.
	 * Returns an array of blocks, each with raw JSON string, decoded data,
	 * a position marker, and the ~500 chars of HTML preceding it (for
	 * source attribution via comment sniffing downstream).
	 *
	 * @param string $html
	 * @return array<int,array{raw:string,data:mixed,position:int,preceding_html:string,error:?string}>
	 */
	public function extract_blocks( $html ) {
		$blocks = array();

		// Match all <script type="application/ld+json"> blocks (attributes may
		// appear in any order, quotes may vary).
		$pattern = '#<script\b[^>]*type\s*=\s*["\']application/ld\+json["\'][^>]*>(.*?)</script>#is';
		if ( ! preg_match_all( $pattern, $html, $matches, PREG_OFFSET_CAPTURE ) ) {
			return $blocks;
		}

		foreach ( $matches[1] as $i => $capture ) {
			$raw      = trim( $capture[0] );
			$position = (int) $capture[1];

			// Preceding 500 chars for source-attribution (HTML comment sniff).
			$preceding_html = substr( $html, max( 0, $position - 500 ), min( 500, $position ) );

			$decoded = null;
			$error   = null;

			if ( '' === $raw ) {
				$error = 'empty_block';
			} else {
				$decoded = json_decode( $raw, true );
				if ( JSON_ERROR_NONE !== json_last_error() ) {
					$error = 'invalid_json: ' . json_last_error_msg();
				}
			}

			$blocks[] = array(
				'raw'            => $raw,
				'data'           => $decoded,
				'position'       => $position,
				'preceding_html' => $preceding_html,
				'error'          => $error,
			);
		}

		return $blocks;
	}

	/**
	 * Normalize a decoded block into a flat list of entities (one dict per
	 * distinct schema.org node). Handles:
	 *   - single object (return as-is)
	 *   - array of objects (flatten)
	 *   - @graph wrapper (extract graph)
	 *   - nested single-level (unwrap)
	 *
	 * Each returned entity gets `_sca_block_index` so we can trace it back
	 * to its source block.
	 *
	 * @param array $blocks Output of extract_blocks().
	 * @return array Flattened entities.
	 */
	public function flatten_entities( $blocks ) {
		$entities = array();

		foreach ( $blocks as $idx => $block ) {
			if ( ! is_array( $block['data'] ) ) {
				continue;
			}

			$roots = $this->unwrap_graph( $block['data'] );
			foreach ( $roots as $entity ) {
				if ( ! is_array( $entity ) ) {
					continue;
				}
				$entity['_sca_block_index'] = $idx;
				$entities[] = $entity;
			}
		}

		return $entities;
	}

	/**
	 * Take a single decoded JSON-LD payload and return an array of root
	 * entities. @graph wins if present; otherwise the payload itself is
	 * treated as a single (or array of) entity.
	 */
	private function unwrap_graph( $payload ) {
		// Numeric array of entities at the top level.
		if ( isset( $payload[0] ) ) {
			return $payload;
		}

		// @graph wrapper.
		if ( isset( $payload['@graph'] ) && is_array( $payload['@graph'] ) ) {
			return $payload['@graph'];
		}

		// Single entity.
		return array( $payload );
	}

	/**
	 * Extract normalized @type list from an entity. Handles string or array.
	 *
	 * @param array $entity
	 * @return string[]
	 */
	public function get_types( $entity ) {
		if ( ! isset( $entity['@type'] ) ) {
			return array();
		}
		$type = $entity['@type'];
		if ( is_string( $type ) ) {
			return array( $type );
		}
		if ( is_array( $type ) ) {
			return array_values( array_filter( $type, 'is_string' ) );
		}
		return array();
	}
}
