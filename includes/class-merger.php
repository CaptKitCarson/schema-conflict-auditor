<?php
/**
 * Auto-Merger — Pro feature.
 *
 * Takes the flattened entity list from a URL scan and produces a single,
 * deduped @graph block. Merges entities by canonical key:
 *   - If two entities share an @id, they merge (later wins for scalar
 *     fields, arrays concatenate uniquely).
 *   - If two entities share @type + (name or url), they merge under a
 *     generated stable @id.
 *   - Article-family types (Article, NewsArticle, BlogPosting) collapse
 *     to the most specific one seen.
 *   - Multiple LocalBusiness / Organization blocks collapse to one.
 *
 * Output is a valid JSON-LD @graph the user can:
 *   - copy-paste into their theme's functions.php or a snippets plugin
 *   - download as a .json file
 *   - keep as reference before disabling one of the conflicting sources.
 *
 * The merger is INTENTIONALLY non-destructive — it does not modify the
 * site's actual output. Users apply the merged @graph deliberately.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class SCA_Merger {

	/** @var SCA_Parser */
	private $parser;

	public function __construct( SCA_Parser $parser = null ) {
		$this->parser = $parser ? $parser : new SCA_Parser();
	}

	/**
	 * Merge entities into a single @graph.
	 *
	 * Algorithm:
	 *   1. Collapse Article-family types to the most specific present.
	 *   2. Bucket entities by semantic identity — (canonical_type, name-or-url).
	 *      Semantic identity beats @id: two Organizations with the same name
	 *      but different @ids from Yoast + Rank Math should merge.
	 *   3. Merge each bucket. Pick the shortest @id as canonical for the
	 *      surviving node. Build a rewrite map for the losers.
	 *   4. Rewrite every inner {"@id":"..."} reference in the final graph
	 *      so cross-entity references (publisher, author, isPartOf) point
	 *      at the canonical @id.
	 *
	 * @param array $entities Output of SCA_Parser::flatten_entities().
	 * @param string $url     Canonical URL of the page being merged.
	 * @return array{merged:array,discarded_count:int,notes:string[]}
	 */
	public function merge( $entities, $url ) {
		$notes = array();
		if ( empty( $entities ) ) {
			return array( 'merged' => $this->wrap( array() ), 'discarded_count' => 0, 'notes' => array( __( 'No entities to merge.', 'schema-conflict-auditor' ) ) );
		}

		// 1. Collapse article-family types.
		$article_family = array( 'BlogPosting', 'NewsArticle', 'Article' );
		$article_types_present = array();
		foreach ( $entities as $entity ) {
			$types = $this->parser->get_types( $entity );
			foreach ( $article_family as $t ) {
				if ( in_array( $t, $types, true ) ) {
					$article_types_present[ $t ] = true;
				}
			}
		}
		$canonical_article = null;
		foreach ( $article_family as $t ) {
			if ( isset( $article_types_present[ $t ] ) ) {
				$canonical_article = $t;
				break;
			}
		}
		if ( $canonical_article && count( $article_types_present ) > 1 ) {
			$notes[] = sprintf(
				/* translators: 1: preserved type, 2: dropped types */
				__( 'Collapsed article types to %1$s (dropped %2$s).', 'schema-conflict-auditor' ),
				$canonical_article,
				implode( ', ', array_diff( array_keys( $article_types_present ), array( $canonical_article ) ) )
			);
		}

		// 2. Bucket by semantic identity.
		$buckets = array();
		foreach ( $entities as $entity ) {
			if ( $canonical_article ) {
				$types = $this->parser->get_types( $entity );
				foreach ( $article_family as $t ) {
					if ( in_array( $t, $types, true ) ) {
						$entity['@type'] = $canonical_article;
						break;
					}
				}
			}
			$key = $this->semantic_key( $entity );
			$buckets[ $key ][] = $entity;
		}

		// 3. Merge buckets, produce rewrite map for @id references.
		$merged_entities = array();
		$id_rewrites     = array();
		$original_count  = count( $entities );
		foreach ( $buckets as $bucket ) {
			$merged      = $this->deep_merge_entities( $bucket );
			$merged      = $this->strip_internals( $merged );
			$all_ids     = $this->collect_ids( $bucket );
			$canonicalId = $this->pick_canonical_id( $all_ids, $merged, $url );
			// Loser @ids all point to canonical.
			foreach ( $all_ids as $id ) {
				if ( $id !== $canonicalId ) {
					$id_rewrites[ $id ] = $canonicalId;
				}
			}
			$merged['@id'] = $canonicalId;
			$merged_entities[] = $merged;
		}

		// 4. Rewrite inner @id references across the whole graph.
		if ( ! empty( $id_rewrites ) ) {
			$merged_entities = array_map( function ( $e ) use ( $id_rewrites ) {
				return $this->rewrite_id_refs( $e, $id_rewrites );
			}, $merged_entities );
			$notes[] = sprintf(
				/* translators: %d: reference rewrite count */
				__( 'Reconciled %d @id reference(s) so entities link to the canonical node.', 'schema-conflict-auditor' ),
				count( $id_rewrites )
			);
		}

		// 5. Note total collapse.
		if ( count( $merged_entities ) < $original_count ) {
			$notes[] = sprintf(
				/* translators: 1: entity count after merge, 2: original count */
				__( 'Merged %2$d entities into %1$d canonical nodes.', 'schema-conflict-auditor' ),
				count( $merged_entities ),
				$original_count
			);
		}

		return array(
			'merged'          => $this->wrap( $merged_entities ),
			'discarded_count' => max( 0, $original_count - count( $merged_entities ) ),
			'notes'           => $notes,
		);
	}

	/**
	 * Serialize the merged output as a pretty-printed JSON-LD script block.
	 */
	public function to_script_block( array $merged_payload ) {
		$json = wp_json_encode( $merged_payload, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE );
		return "<script type=\"application/ld+json\">\n" . $json . "\n</script>";
	}

	// ── Internal ──────────────────────────────────────────────────────

	private function wrap( array $entities ) {
		return array(
			'@context' => 'https://schema.org',
			'@graph'   => array_values( $entities ),
		);
	}

	/**
	 * Semantic identity key. Entities that share this key are considered
	 * the same thing and get merged, regardless of @id.
	 *
	 * Preference order:
	 *   - type + name (case-insensitive)
	 *   - type + url
	 *   - type + headline (Article-family)
	 *   - type + @id  (fallback when no other signal)
	 *   - type + hash-of-content (anonymous — never collapse)
	 *
	 * Singleton root types (Organization, WebSite, WebPage, LocalBusiness,
	 * BreadcrumbList, FAQPage) collapse to just the type when a signal is
	 * absent — Google expects exactly one of these per page.
	 */
	private function semantic_key( array $entity ) {
		$types = $this->parser->get_types( $entity );
		$type  = ! empty( $types ) ? $types[0] : 'Thing';

		$singletons = array( 'Organization', 'WebSite', 'WebPage', 'LocalBusiness', 'BreadcrumbList', 'FAQPage' );

		if ( isset( $entity['name'] ) && is_string( $entity['name'] ) && '' !== $entity['name'] ) {
			return $type . '|name:' . mb_strtolower( trim( $entity['name'] ) );
		}
		if ( isset( $entity['url'] ) && is_string( $entity['url'] ) && '' !== $entity['url'] ) {
			return $type . '|url:' . rtrim( $entity['url'], '/' );
		}
		if ( isset( $entity['headline'] ) && is_string( $entity['headline'] ) && '' !== $entity['headline'] ) {
			return $type . '|hd:' . mb_strtolower( trim( $entity['headline'] ) );
		}
		if ( in_array( $type, $singletons, true ) ) {
			return $type . '|singleton';
		}
		if ( isset( $entity['@id'] ) && is_string( $entity['@id'] ) && '' !== $entity['@id'] ) {
			return $type . '|id:' . $entity['@id'];
		}
		return $type . '|hash:' . substr( md5( wp_json_encode( $entity ) ), 0, 8 );
	}

	private function collect_ids( array $bucket ) {
		$ids = array();
		foreach ( $bucket as $entity ) {
			if ( isset( $entity['@id'] ) && is_string( $entity['@id'] ) && '' !== $entity['@id'] ) {
				$ids[] = $entity['@id'];
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Pick the canonical @id for a merged bucket.
	 * Preference: shortest existing @id → generate a new one from URL + type.
	 */
	private function pick_canonical_id( array $ids, array $merged, $url ) {
		if ( ! empty( $ids ) ) {
			usort( $ids, function ( $a, $b ) { return strlen( $a ) - strlen( $b ); } );
			return $ids[0];
		}
		return $this->generate_id( $merged, $url );
	}

	/**
	 * Walk any array/object structure and rewrite `@id` string values found
	 * in nested references (publisher, author, isPartOf, mainEntityOfPage,
	 * about, etc.) based on the given map. Does NOT rewrite the top-level
	 * @id of the entity itself (that was already set by the caller).
	 */
	private function rewrite_id_refs( $value, array $map, $depth = 0 ) {
		if ( ! is_array( $value ) ) return $value;
		foreach ( $value as $k => $v ) {
			if ( is_array( $v ) ) {
				// If this is a reference stub {@id: "..."} — rewrite it.
				if ( isset( $v['@id'] ) && is_string( $v['@id'] ) && isset( $map[ $v['@id'] ] ) ) {
					$v['@id'] = $map[ $v['@id'] ];
				}
				$value[ $k ] = $this->rewrite_id_refs( $v, $map, $depth + 1 );
			}
		}
		return $value;
	}

	/**
	 * Merge a list of entities that share a merge key. Later entries win on
	 * scalar conflicts; arrays concatenate with uniqueness where possible.
	 */
	private function deep_merge_entities( array $entities ) {
		if ( count( $entities ) === 1 ) return $entities[0];
		$acc = array();
		foreach ( $entities as $entity ) {
			$acc = $this->deep_merge_pair( $acc, $entity );
		}
		return $acc;
	}

	private function deep_merge_pair( $a, $b ) {
		if ( ! is_array( $a ) ) return $b;
		if ( ! is_array( $b ) ) return $a;

		$out = $a;
		foreach ( $b as $k => $v ) {
			if ( ! array_key_exists( $k, $out ) ) {
				$out[ $k ] = $v;
				continue;
			}
			$existing = $out[ $k ];

			// @type: union of types.
			if ( '@type' === $k ) {
				$types = array_unique( array_merge(
					is_array( $existing ) ? $existing : array( $existing ),
					is_array( $v ) ? $v : array( $v )
				) );
				$out[ $k ] = count( $types ) === 1 ? $types[0] : array_values( $types );
				continue;
			}

			// Both arrays.
			if ( is_array( $existing ) && is_array( $v ) ) {
				// If numeric arrays, uniquely concatenate. If assoc, recurse.
				if ( $this->is_list( $existing ) && $this->is_list( $v ) ) {
					$out[ $k ] = $this->unique_list_merge( $existing, $v );
				} else {
					$out[ $k ] = $this->deep_merge_pair( $existing, $v );
				}
				continue;
			}

			// Prefer non-empty scalar; later wins on tie.
			if ( is_scalar( $existing ) && is_scalar( $v ) ) {
				$out[ $k ] = ( $v === '' || $v === null ) ? $existing : $v;
				continue;
			}

			// Fallback: later wins.
			$out[ $k ] = $v;
		}
		return $out;
	}

	private function is_list( array $arr ) {
		if ( empty( $arr ) ) return true;
		$i = 0;
		foreach ( $arr as $k => $_ ) {
			if ( $k !== $i ) return false;
			$i++;
		}
		return true;
	}

	private function unique_list_merge( array $a, array $b ) {
		$out = $a;
		foreach ( $b as $item ) {
			$found = false;
			foreach ( $a as $existing ) {
				if ( $this->loose_equal( $existing, $item ) ) {
					$found = true;
					break;
				}
			}
			if ( ! $found ) $out[] = $item;
		}
		return array_values( $out );
	}

	private function loose_equal( $a, $b ) {
		if ( is_array( $a ) && is_array( $b ) ) {
			$sa = wp_json_encode( $a );
			$sb = wp_json_encode( $b );
			return $sa === $sb;
		}
		return $a === $b;
	}

	private function strip_internals( array $entity ) {
		// Drop the parser's book-keeping key before publishing.
		unset( $entity['_sca_block_index'] );
		foreach ( $entity as $k => $v ) {
			if ( is_array( $v ) ) {
				$entity[ $k ] = $this->strip_internals( $v );
			}
		}
		return $entity;
	}

	private function generate_id( array $entity, $url ) {
		$types = $this->parser->get_types( $entity );
		$type  = ! empty( $types ) ? $types[0] : 'Thing';
		$base  = trim( $url, '/' );
		if ( '' === $base ) $base = home_url( '/' );
		return $base . '#' . strtolower( preg_replace( '/[^a-zA-Z0-9]/', '', $type ) );
	}
}
