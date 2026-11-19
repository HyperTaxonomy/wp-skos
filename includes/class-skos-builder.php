<?php
/**
 * Builds SKOS data structures from WordPress taxonomy and term data.
 *
 * HT integration is entirely guarded by function_exists() checks — this class
 * degrades gracefully when HyperTaxonomy is absent or deactivated.
 *
 * @package WP_SKOS
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPSKOS_Builder {

	/**
	 * How long concept and scheme documents stay cached, in seconds.
	 *
	 * Expiring keeps entries from older generations from piling up, and stops them
	 * loading on every page, as transients with no expiry do.
	 */
	const CACHE_TTL = DAY_IN_SECONDS;

	// -------------------------------------------------------------------------
	// URIs
	// -------------------------------------------------------------------------

	/**
	 * URI of a term's concept.
	 *
	 * @since 1.0.0
	 * @param string $taxonomy  Taxonomy slug.
	 * @param string $term_slug Term slug.
	 */
	public static function concept_uri( string $taxonomy, string $term_slug ): string {
		return home_url( '/wp-skos/concept/' . rawurlencode( $taxonomy ) . '/' . self::uri_segment( $term_slug ) );
	}

	/**
	 * A term slug as a URI path segment.
	 *
	 * WordPress stores non-Latin slugs percent-encoded (%d0%bf...): decode first, so the
	 * segment is encoded once (%D0%BF...), not twice (%25d0%25bf...).
	 *
	 * @since 1.0.0
	 * @param string $slug Term slug as stored.
	 * @return string
	 */
	public static function uri_segment( string $slug ): string {
		return rawurlencode( rawurldecode( $slug ) );
	}

	/**
	 * The term a concept URI names, in an enabled taxonomy, or null.
	 *
	 * The one parser for concept URIs: the Skosmos data route and document search use it.
	 * The concept URI route itself gets the same parts from its rewrite rule.
	 *
	 * @since 1.0.0
	 * @param string $uri Concept URI.
	 * @return WP_Term|null
	 */
	public static function resolve_concept_uri( string $uri ): ?WP_Term {
		// Use ~ as the delimiter: the character classes contain '#'.
		$pattern = '~^' . preg_quote( rtrim( home_url(), '/' ) . '/wp-skos/concept/', '~' ) . '([^/?#]+)/([^/?#]+)~';
		if ( ! preg_match( $pattern, $uri, $m ) ) {
			return null;
		}
		return self::term_by_uri_parts( rawurldecode( $m[1] ), rawurldecode( $m[2] ) );
	}

	/**
	 * The term for a decoded taxonomy and slug taken from a concept URI, or null when the
	 * taxonomy isn't enabled or there is no such term.
	 *
	 * The slug may be decoded (проверка) or as stored (%d0%bf...): get_term_by() sanitizes
	 * it to the stored form either way.
	 *
	 * @since 1.0.0
	 * @param string $taxonomy Taxonomy.
	 * @param string $slug     Slug.
	 * @return WP_Term|null
	 */
	public static function term_by_uri_parts( string $taxonomy, string $slug ): ?WP_Term {
		$taxonomy = sanitize_key( $taxonomy );
		if ( '' === $slug || ! WPSKOS_Settings::is_taxonomy_enabled( $taxonomy ) ) {
			return null;
		}
		$term = get_term_by( 'slug', $slug, $taxonomy );
		return $term instanceof WP_Term ? $term : null;
	}

	/**
	 * URI of a taxonomy's concept scheme.
	 *
	 * @since 1.0.0
	 * @param string $taxonomy Taxonomy slug.
	 */
	public static function scheme_uri( string $taxonomy ): string {
		return home_url( '/wp-skos/scheme/' . $taxonomy );
	}

	/**
	 * URI for a term-group collection.
	 *
	 * Groups live only in the htax_group taxonomy, so the slug alone identifies the
	 * collection — no taxonomy segment is required.
	 *
	 * @since 1.0.0
	 * @param string $group_slug Group term slug.
	 */
	public static function collection_uri( string $group_slug ): string {
		return home_url( '/wp-skos/collection/' . self::uri_segment( $group_slug ) );
	}

	/**
	 * URI for a vocabulary property declaration.
	 * Built-in types (includes, container, synonym) use the stable cross-site namespace.
	 * Local custom types use home_url(). TC-delegated types use the source site's URL.
	 *
	 * @since 1.0.0
	 * @param string $slug        Relationship type slug.
	 * @param string $source_site Origin of the site the term comes from.
	 */
	public static function vocab_property_uri( string $slug, string $source_site = '' ): string {
		if ( in_array( $slug, array( 'includes', 'container', 'synonym' ), true ) ) {
			return WPSKOS_VOCAB_NS . $slug;
		}
		$base = $source_site !== '' ? rtrim( $source_site, '/' ) : rtrim( home_url(), '/' );
		return $base . '/wp-skos/vocab/' . $slug;
	}

	// -------------------------------------------------------------------------
	// Cache
	// -------------------------------------------------------------------------

	/**
	 * The current cache generation, which is part of every cache key.
	 *
	 * A concept document also holds its neighbors' URIs and visibility, so one term's
	 * change can affect many documents. Moving to a new generation retires them all, and
	 * the old entries expire on their own.
	 *
	 * @since 1.0.0
	 */
	private static function cache_generation(): int {
		return null !== self::$pending_generation ? self::$pending_generation : (int) get_option( 'wpskos_cache_generation', 1 );
	}

	/**
	 * A generation set during this request and not saved yet; see flush_cache().
	 *
	 * @var int|null
	 */
	private static $pending_generation = null;

	/**
	 * Transient key for a cached concept document. The document is the same for every viewer,
	 * because hidden terms are left out for everyone.
	 *
	 * @since 1.0.0
	 * @param int $term_id Term ID.
	 */
	public static function cache_key_concept( int $term_id ): string {
		return 'wpskos_cpt_' . self::cache_generation() . '_' . $term_id;
	}

	/**
	 * Transient key for a cached scheme document.
	 *
	 * @since 1.0.0
	 * @param string $taxonomy Taxonomy slug.
	 */
	public static function cache_key_scheme( string $taxonomy ): string {
		return 'wpskos_sch_' . self::cache_generation() . '_' . md5( $taxonomy );
	}

	/**
	 * Retire every cached document by moving to a new cache generation.
	 *
	 * Takes effect at once for this request; the option is written once, at shutdown, so a
	 * bulk change (an import saving thousands of terms) doesn't rewrite it for every term.
	 *
	 * @since 1.0.0
	 */
	public static function flush_cache(): void {
		if ( null === self::$pending_generation ) {
			add_action( 'shutdown', array( __CLASS__, 'save_cache_generation' ) );
		}
		self::$pending_generation = self::cache_generation() + 1;
	}

	/**
	 * Save the generation flush_cache() moved to during this request.
	 *
	 * @since 1.0.0
	 */
	public static function save_cache_generation(): void {
		if ( null !== self::$pending_generation ) {
			update_option( 'wpskos_cache_generation', self::$pending_generation );
		}
	}

	// -------------------------------------------------------------------------
	// Labels
	// -------------------------------------------------------------------------

	/**
	 * Build prefLabel map keyed by BCP 47 language tag.
	 *
	 * Returns at minimum one entry using the site's default language.
	 * Adds translated labels from Polylang or WPML when available.
	 *
	 * @since 1.0.0
	 * @param WP_Term $term Term object.
	 * @return array<string, string>  e.g. ['en' => 'React', 'fr' => 'Réagir']
	 */
	public static function get_pref_labels( WP_Term $term ): array {
		$labels   = array();
		$own_lang = self::term_language( $term );

		// Own term's label in its detected language.
		$labels[ $own_lang ] = $term->name;

		// Polylang.
		if ( function_exists( 'pll_get_term_translations' ) ) {
			$translations = pll_get_term_translations( $term->term_id );
			foreach ( $translations as $lang => $trans_id ) {
				$lang = sanitize_key( $lang );
				if ( (int) $trans_id === $term->term_id || $lang === '' ) {
					continue;
				}
				$t = get_term( (int) $trans_id );
				if ( $t instanceof WP_Term && ! self::is_hidden( $t->term_id ) ) {
					$labels[ $lang ] = $t->name;
				}
			}
		}

		// WPML.
		if ( defined( 'ICL_SYSLANGS' ) ) {
			$translations = apply_filters( 'wpml_get_element_translations', null, $term->term_taxonomy_id, 'tax_' . $term->taxonomy );
			if ( is_array( $translations ) ) {
				foreach ( $translations as $lang => $trans ) {
					$lang = sanitize_key( (string) $lang );
					if ( $lang === '' || ! isset( $trans->element_id ) ) {
						continue;
					}
					$t = get_term( (int) $trans->element_id );
					if ( $t instanceof WP_Term && $t->term_id !== $term->term_id && ! self::is_hidden( $t->term_id ) ) {
						$labels[ $lang ] = $t->name;
					}
				}
			}
		}

		return $labels;
	}

	/**
	 * Detect the BCP 47 language tag for a term: its Polylang or WPML language, else the
	 * default language from Settings.
	 *
	 * @since 1.0.0
	 * @param WP_Term $term Term object.
	 */
	private static function term_language( WP_Term $term ): string {
		if ( function_exists( 'pll_get_term_language' ) ) {
			$lang = pll_get_term_language( $term->term_id );
			if ( $lang ) {
				return sanitize_key( $lang );
			}
		}
		if ( defined( 'ICL_SYSLANGS' ) ) {
			$lang = apply_filters( 'wpml_element_language_code', null, array(
				'element_id'   => $term->term_taxonomy_id,
				'element_type' => 'tax_' . $term->taxonomy,
			) );
			if ( is_string( $lang ) && $lang !== '' ) {
				return sanitize_key( $lang );
			}
		}
		return WPSKOS_Settings::get_default_language();
	}

	// -------------------------------------------------------------------------
	// SKOS relations
	// -------------------------------------------------------------------------

	/**
	 * Fetch the raw HT relationship data (inclusions, containers, synonyms, custom
	 * types) for a term once, so get_related_terms() and get_typed_relations() don't
	 * each independently re-issue the same HT lookups when both are called for the
	 * same term (as build_concept() does).
	 *
	 * @since 1.0.0
	 * @param WP_Term $term Term object.
	 * @return array{included: WP_Term[], containers: WP_Term[], synonyms: WP_Term[], custom: array<string, array{forward: WP_Term[], reverse: WP_Term[]}>}
	 */
	private static function fetch_relationship_data( WP_Term $term ): array {
		$data = array(
			'included'   => array(),
			'containers' => array(),
			'synonyms'   => array(),
			'custom'     => array(),
		);

		if ( ! function_exists( 'htax_get_included_terms' ) ) {
			return $data;
		}

		$data['included']   = htax_get_included_terms( $term );
		$data['containers'] = htax_get_container_terms( $term );
		$data['synonyms']   = function_exists( 'htax_get_synonym_terms' )
			? htax_get_synonym_terms( $term )
			: array();

		if ( function_exists( 'htax_get_registered_relationship_types' ) && function_exists( 'htax_get_related_terms' ) ) {
			foreach ( htax_get_registered_relationship_types( true ) as $slug => $type ) {
				if ( $type['is_core'] ?? false ) {
					continue;
				}
				$data['custom'][ $slug ] = array(
					'forward' => htax_get_related_terms( $term->term_id, $slug ),
					'reverse' => function_exists( 'htax_get_reverse_related_terms' )
						? htax_get_reverse_related_terms( $term->term_id, $slug )
						: array(),
				);
			}
		}

		return $data;
	}

	/**
	 * All terms with any semantic relationship to $term, keyed by term_id.
	 * Excludes parent/child (WP hierarchy) — those are skos:broader/narrower.
	 *
	 * Hidden HT terms, and terms in taxonomies not enabled in WP-SKOS, are omitted for
	 * every viewer, as hidden terms are in skos:broader/narrower in
	 * build_concept() — otherwise a hidden term's existence would leak through skos:related.
	 *
	 * @since 1.0.0
	 * @param WP_Term    $term     Term.
	 * @param array|null $rel_data Pre-fetched relationship data from fetch_relationship_data(),
	 *                             to avoid re-querying HT when the caller already has it
	 *                             (build_concept() shares one fetch with get_typed_relations()).
	 * @return WP_Term[]
	 */
	public static function get_related_terms( WP_Term $term, ?array $rel_data = null ): array {
		if ( ! function_exists( 'htax_get_included_terms' ) ) {
			return array();
		}

		$rel_data ??= self::fetch_relationship_data( $term );
		$related    = array();

		// Built-in: inclusions and containers (cross-branch only; HT excludes ancestors/descendants).
		foreach ( $rel_data['included'] as $t_id => $t ) {
			$related[ $t_id ] = $t;
		}
		foreach ( $rel_data['containers'] as $t_id => $t ) {
			$related[ $t_id ] = $t;
		}

		// All registered custom types (both directions).
		foreach ( $rel_data['custom'] as $dirs ) {
			foreach ( $dirs['forward'] as $t_id => $t ) {
				$related[ $t_id ] = $t;
			}
			foreach ( $dirs['reverse'] as $t_id => $t ) {
				$related[ $t_id ] = $t;
			}
		}

		foreach ( $related as $t_id => $t ) {
			if ( ! self::is_exposed( $t ) ) {
				unset( $related[ $t_id ] );
			}
		}

		return $related;
	}

	/**
	 * Relations organized by typed sub-property, for emitting wpskos:* triples.
	 *
	 * Returns:
	 *   [
	 *     'includes'      => [ term_id => WP_Term ],
	 *     'container'     => [ term_id => WP_Term ],
	 *     'synonym'       => [ term_id => WP_Term ],
	 *     '{custom-slug}' => [ term_id => WP_Term ],  // forward direction
	 *     '{custom-slug}|reverse' => [ ... ],          // reverse direction ('|' can't occur in a slug)
	 *   ]
	 *
	 * Hidden HT terms, and terms in taxonomies not enabled in WP-SKOS, are omitted for
	 * every viewer, as hidden terms are in skos:broader/narrower in
	 * build_concept() — otherwise a hidden term's existence would leak through a wpskos:* sub-property.
	 *
	 * @since 1.0.0
	 * @param WP_Term    $term     Term.
	 * @param array|null $rel_data Pre-fetched relationship data; see get_related_terms().
	 * @return array Related terms keyed by relationship type slug.
	 */
	public static function get_typed_relations( WP_Term $term, ?array $rel_data = null ): array {
		if ( ! function_exists( 'htax_get_included_terms' ) ) {
			return array();
		}

		$rel_data ??= self::fetch_relationship_data( $term );
		$typed      = array();

		// Synonyms: mutual inclusions. HT exposes a dedicated helper if available.
		$synonyms = $rel_data['synonyms'];
		if ( ! empty( $synonyms ) ) {
			$typed['synonym'] = $synonyms;
		}

		// Inclusions (A includes B, excluding mutual/synonym pairs).
		$synonym_ids = array_keys( $synonyms );
		$one_way     = array_filter( $rel_data['included'], fn( $t_id ) => ! in_array( $t_id, $synonym_ids, true ), ARRAY_FILTER_USE_KEY );
		if ( ! empty( $one_way ) ) {
			$typed['includes'] = $one_way;
		}

		// Containers (reverse direction of one-way inclusions).
		// Exclude containers that are also synonyms.
		$one_way_containers = array_filter( $rel_data['containers'], fn( $t_id ) => ! in_array( $t_id, $synonym_ids, true ), ARRAY_FILTER_USE_KEY );
		if ( ! empty( $one_way_containers ) ) {
			$typed['container'] = $one_way_containers;
		}

		// Custom types.
		foreach ( $rel_data['custom'] as $slug => $dirs ) {
			$forward = $dirs['forward'];
			if ( ! empty( $forward ) ) {
				$typed[ $slug ] = $forward;
			}
			$reverse = $dirs['reverse'];
			if ( ! empty( $reverse ) ) {
				$typed[ $slug . '|reverse' ] = $reverse;
			}
		}

		// Filter out hidden terms per sub-property, dropping any sub-property that
		// becomes empty as a result (same convention used when building each above).
		foreach ( $typed as $slug => $terms ) {
			foreach ( $terms as $t_id => $t ) {
				if ( ! self::is_exposed( $t ) ) {
					unset( $terms[ $t_id ] );
				}
			}
			if ( empty( $terms ) ) {
				unset( $typed[ $slug ] );
			} else {
				$typed[ $slug ] = $terms;
			}
		}

		return $typed;
	}

	/**
	 * External KB URIs for skos:closeMatch.
	 *
	 * Returns [ ['url' => '...', 'label' => '...', 'is_wikidata' => bool], ... ]
	 *
	 * @since 1.0.0
	 * @param int $term_id Term ID.
	 */
	public static function get_close_matches( int $term_id ): array {
		if ( ! function_exists( 'htax_get_term_uris' ) ) {
			return array();
		}

		$uris    = htax_get_term_uris( $term_id );
		$matches = array();

		foreach ( $uris as $uri_data ) {
			// htax_term_uris implementations may return plain URL strings or arrays.
			if ( is_string( $uri_data ) ) {
				$url   = $uri_data;
				$label = '';
			} else {
				$url   = (string) ( $uri_data['url'] ?? '' );
				$label = (string) ( $uri_data['label'] ?? '' );
			}
			// URIs come from other plugins' term data: http(s) only.
			$url = esc_url_raw( $url, array( 'http', 'https' ) );

			if ( $url === '' ) {
				continue;
			}

			// Wikidata: document URL uses /wiki/Q…; entity URI for closeMatch is /entity/Q….
			// www. is optional — wikidata.org/wiki/... without the subdomain is equally valid.
			$is_wikidata     = (bool) preg_match( '#^https?://(?:www\.)?wikidata\.org/wiki/(Q\d+)#', $url, $m );
			$close_match_uri = $is_wikidata
				? 'http://www.wikidata.org/entity/' . $m[1]
				: $url;

			$matches[] = array(
				'close_match_uri' => $close_match_uri,
				'see_also_url'    => $url,
				'label'           => $label,
				'is_wikidata'     => $is_wikidata,
			);
		}

		return $matches;
	}

	/**
	 * Physical locations for a concept, formatted as schema:Place JSON-LD objects.
	 *
	 * Delegates to HT's htax_get_term_locations(), which returns raw location rows
	 * (associative arrays). Each non-empty row is mapped to a schema:Place object,
	 * omitting empty fields and skipping rows with no usable data.
	 *
	 * @since 1.0.0
	 * @param WP_Term $term Term object.
	 */
	public static function get_locations( WP_Term $term ): array {
		if ( ! function_exists( 'htax_get_term_locations' ) ) {
			return array();
		}

		// Respect HT's per-taxonomy "share locations" feature flag: if HT is active
		// and isn't enabled for the term's taxonomy, or share_locations is off there,
		// omit schema:location entirely. When HT does not expose this check, fall back to
		// the existing behavior (htax_get_term_locations() already returns [] when HT
		// is inactive).
		if ( function_exists( 'htax_taxonomy_has_feature' )
			&& ! htax_taxonomy_has_feature( $term->taxonomy, 'share_locations' ) ) {
			return array();
		}

		$rows   = htax_get_term_locations( $term->term_id );
		$places = array();

		foreach ( (array) $rows as $row ) {
			$place = array( '@type' => 'schema:Place' );

			$label = isset( $row['label'] ) ? trim( (string) $row['label'] ) : '';
			if ( '' !== $label ) {
				$place['schema:name'] = $label;
			}

			$address      = array( '@type' => 'schema:PostalAddress' );
			$address_keys = array(
				'street_address' => 'schema:streetAddress',
				'locality'       => 'schema:addressLocality',
				'region'         => 'schema:addressRegion',
				'postal_code'    => 'schema:postalCode',
				'country'        => 'schema:addressCountry',
			);
			foreach ( $address_keys as $src => $dest ) {
				$value = isset( $row[ $src ] ) ? trim( (string) $row[ $src ] ) : '';
				if ( '' !== $value ) {
					$address[ $dest ] = $value;
				}
			}
			if ( count( $address ) > 1 ) {
				$place['schema:address'] = $address;
			}

			$lat = isset( $row['lat'] ) ? $row['lat'] : null;
			$lng = isset( $row['lng'] ) ? $row['lng'] : null;
			if ( null !== $lat && null !== $lng ) {
				$place['schema:geo'] = array(
					'@type'           => 'schema:GeoCoordinates',
					'schema:latitude'  => (float) $lat,
					'schema:longitude' => (float) $lng,
				);
			}

			// Skip rows that carried no usable data beyond the @type.
			if ( count( $place ) > 1 ) {
				$places[] = $place;
			}
		}

		return $places;
	}

	// -------------------------------------------------------------------------
	// Data builders
	// -------------------------------------------------------------------------

	/**
	 * Whether a term is hidden in HyperTaxonomy, and so left out of every output for every
	 * viewer, the same rule as HyperTaxonomy's REST relationship fields. Output is then the
	 * same for all viewers and safe to cache and share.
	 *
	 * @since 1.0.0
	 * @param int $term_id Term ID.
	 * @return bool
	 */
	public static function is_hidden( int $term_id ): bool {
		if ( function_exists( 'htax_is_term_hidden' ) ) {
			return htax_is_term_hidden( $term_id );
		}
		// HyperTaxonomy inactive: its flag is still stored. Keep hidden terms hidden rather
		// than publish them the moment HyperTaxonomy is deactivated.
		return (bool) get_term_meta( $term_id, '_htax_is_hidden', true );
	}

	/**
	 * IDs of every hidden term, for get_terms( 'exclude' ): limits then apply to visible
	 * terms only, the same for every viewer.
	 *
	 * @since 1.0.0
	 * @return int[]
	 */
	public static function hidden_term_ids(): array {
		if ( function_exists( 'htax_get_all_hidden_term_ids' ) ) {
			return array_map( 'intval', (array) htax_get_all_hidden_term_ids() );
		}
		global $wpdb;
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
			"SELECT term_id FROM {$wpdb->termmeta} WHERE meta_key = %s AND meta_value = %s",
			'_htax_is_hidden',
			'1'
		) ) );
	}

	/**
	 * Whether a related term may appear in the output: its taxonomy is enabled in
	 * WP-SKOS settings and it is not hidden. Relationships can cross taxonomies, so a
	 * concept in an enabled taxonomy can point at a term in one that isn't.
	 *
	 * @since 1.0.0
	 * @param WP_Term $term Term.
	 * @return bool
	 */
	public static function is_exposed( WP_Term $term ): bool {
		return WPSKOS_Settings::is_taxonomy_enabled( $term->taxonomy ) && ! self::is_hidden( $term->term_id );
	}

	/**
	 * JSON-LD references to the non-hidden concepts among some term IDs.
	 *
	 * @since 1.0.0
	 * @param int[]  $term_ids Term IDs; their term cache should already be primed.
	 * @param string $taxonomy Their taxonomy.
	 * @return array[] Each entry: { @id }.
	 */
	private static function concept_refs( array $term_ids, string $taxonomy ): array {
		$refs = array();
		foreach ( $term_ids as $term_id ) {
			if ( self::is_hidden( (int) $term_id ) ) {
				continue;
			}
			$term = get_term( (int) $term_id, $taxonomy );
			if ( $term instanceof WP_Term ) {
				$refs[] = array( '@id' => self::concept_uri( $taxonomy, $term->slug ) );
			}
		}
		return $refs;
	}

	/**
	 * Build the full SKOS data array for a concept.
	 *
	 * Returns null when the taxonomy is not enabled or the term is hidden (for every viewer).
	 *
	 * @since 1.0.0
	 * @param WP_Term $term Term object.
	 */
	public static function build_concept( WP_Term $term ): ?array {
		if ( ! WPSKOS_Settings::is_taxonomy_enabled( $term->taxonomy ) || self::is_hidden( $term->term_id ) ) {
			return null;
		}

		$taxonomy    = $term->taxonomy;
		$concept_uri = self::concept_uri( $taxonomy, $term->slug );
		$scheme_uri  = self::scheme_uri( $taxonomy );
		$pref_labels = self::get_pref_labels( $term );

		$data = array(
			'@type'        => 'skos:Concept',
			'@id'          => $concept_uri,
			'skos:inScheme' => array( '@id' => $scheme_uri ),
			'skos:prefLabel' => self::labels_to_jsonld( $pref_labels ),
			'skos:notation' => $term->slug,
		);

		if ( ! empty( $term->description ) ) {
			// Plain-text descriptions become skos:definition; HTML gets scopeNote.
			$is_plain      = ( $term->description === wp_strip_all_tags( $term->description ) );
			$prop          = $is_plain ? 'skos:definition' : 'skos:scopeNote';
			$data[ $prop ] = array(
				'@value' => wp_strip_all_tags( $term->description ),
				'@language' => self::term_language( $term ),
			);
		}

		// Hierarchy. Hidden terms (HT) are omitted for every viewer so the hierarchy
		// does not reveal hidden concepts.
		if ( $term->parent ) {
			$parent = get_term( $term->parent, $taxonomy );
			if ( $parent instanceof WP_Term && ! self::is_hidden( $parent->term_id ) ) {
				$data['skos:broader'] = array( '@id' => self::concept_uri( $taxonomy, $parent->slug ) );
			}
		}

		$children = get_terms( array(
			'taxonomy'   => $taxonomy,
			'parent'     => $term->term_id,
			'hide_empty' => false,
			// Polylang: every language, so the shared, cached output doesn't depend on the request's.
			'lang'       => '',
		) );
		if ( ! empty( $children ) && ! is_wp_error( $children ) ) {
			$narrower = array();
			foreach ( $children as $child ) {
				if ( self::is_hidden( $child->term_id ) ) {
					continue;
				}
				$narrower[] = array( '@id' => self::concept_uri( $taxonomy, $child->slug ) );
			}
			if ( ! empty( $narrower ) ) {
				$data['skos:narrower'] = $narrower;
			}
		}

		// Transitive hierarchy (all ancestors / all descendants). Additive to the
		// direct skos:broader / skos:narrower above.
		$ancestor_ids = get_ancestors( $term->term_id, $taxonomy, 'taxonomy' );
		if ( ! empty( $ancestor_ids ) ) {
			// Prime the term cache once so the per-ancestor get_term() calls below
			// hit cache instead of issuing a query each (same data, fewer queries).
			_prime_term_caches( array_map( 'intval', $ancestor_ids ) );
			$broader_transitive = self::concept_refs( $ancestor_ids, $taxonomy );
			if ( ! empty( $broader_transitive ) ) {
				$data['skos:broaderTransitive'] = $broader_transitive;
			}
		}

		$descendant_ids = get_term_children( $term->term_id, $taxonomy );
		if ( ! empty( $descendant_ids ) && ! is_wp_error( $descendant_ids ) ) {
			// Prime the term cache once (see note above) before the per-descendant loop.
			_prime_term_caches( array_map( 'intval', $descendant_ids ) );
			$narrower_transitive = self::concept_refs( $descendant_ids, $taxonomy );
			if ( ! empty( $narrower_transitive ) ) {
				$data['skos:narrowerTransitive'] = $narrower_transitive;
			}
		}

		// Fetch HT relationship data once and share it between get_related_terms()
		// and get_typed_relations() below, instead of each independently re-querying
		// the same inclusions/containers/synonyms/custom-type data.
		$rel_data = function_exists( 'htax_get_included_terms' ) ? self::fetch_relationship_data( $term ) : null;

		// skos:related — union of all HT relationship paths.
		$related = self::get_related_terms( $term, $rel_data );
		if ( ! empty( $related ) ) {
			$data['skos:related'] = array_values( array_map(
				fn( $t ) => array( '@id' => self::concept_uri( $t->taxonomy, $t->slug ) ),
				$related
			) );
		}

		// Typed sub-properties (wpskos:includes, wpskos:container, wpskos:synonym, custom).
		$typed = self::get_typed_relations( $term, $rel_data );
		foreach ( $typed as $slug => $terms ) {
			$is_reverse = '|reverse' === substr( $slug, -8 );
			$base_slug  = $is_reverse ? substr( $slug, 0, -8 ) : $slug;
			$prop_uri   = self::vocab_property_uri( $base_slug, self::type_source_site( $base_slug ) );

			if ( $is_reverse ) {
				// Emit reverse only if no symmetric declaration (custom non-symmetric).
				$prop_uri = self::vocab_property_uri( $base_slug . '_reverse', self::type_source_site( $base_slug ) );
			}

			$data[ $prop_uri ] = array_values( array_map(
				fn( $t ) => array( '@id' => self::concept_uri( $t->taxonomy, $t->slug ) ),
				$terms
			) );
		}

		// Redirect (owl:deprecated + dct:isReplacedBy), only while HT's Redirects is on for the taxonomy.
		if ( function_exists( 'htax_get_redirect_target' )
			&& function_exists( 'htax_taxonomy_has_feature' )
			&& htax_taxonomy_has_feature( $term->taxonomy, 'redirects' ) ) {
			$target = htax_get_redirect_target( $term->term_id );
			if ( $target instanceof WP_Term ) {
				$data['owl:deprecated'] = true;
				// Name the replacement only if it has a concept URI of its own here.
				if ( self::is_exposed( $target ) ) {
					$data['dct:isReplacedBy'] = array( '@id' => self::concept_uri( $target->taxonomy, $target->slug ) );
				}
			}
		}

		// skos:closeMatch to external KB URIs.
		$close_matches = self::get_close_matches( $term->term_id );
		if ( ! empty( $close_matches ) ) {
			$data['skos:closeMatch'] = array();
			$data['rdfs:seeAlso']    = array();
			foreach ( $close_matches as $cm ) {
				$data['skos:closeMatch'][] = array( '@id' => $cm['close_match_uri'] );
				if ( $cm['is_wikidata'] || $cm['see_also_url'] !== $cm['close_match_uri'] ) {
					$see_also = array(
						'@id'   => $cm['see_also_url'],
						'@type' => 'foaf:Document',
					);
					if ( '' !== $cm['label'] ) {
						$see_also['rdfs:label'] = $cm['label'];
					}
					$data['rdfs:seeAlso'][] = $see_also;
				}
			}
			if ( empty( $data['rdfs:seeAlso'] ) ) {
				unset( $data['rdfs:seeAlso'] );
			}
		}

		// Physical locations via HT's location API (ATCF or any other provider).
		$locations = self::get_locations( $term );
		if ( ! empty( $locations ) ) {
			$data['schema:location'] = $locations;
		}

		// Term archive URL.
		$archive_url = get_term_link( $term );
		if ( ! is_wp_error( $archive_url ) ) {
			$data['rdfs:seeAlso'][] = array(
				'@id' => $archive_url,
				'@type' => 'foaf:Document',
			);
		}

		// Discovery link to document search endpoint.
		$data['_links'] = array(
			'posts' => add_query_arg(
				array( 'concept' => $concept_uri ),
				rest_url( 'wp-skos/v1/posts' )
			),
		);

		// dct:modified is injected live at output by inject_modified() — it reflects the
		// most recently modified post in the concept's archive, which changes when posts
		// are edited, so it must not be baked into the cached concept document.

		return $data;
	}

	/**
	 * The term IDs that make up a concept's archive: with HyperTaxonomy, its expansion
	 * (descendants, inclusions, group-based expansion, and terms that redirect to it, as in
	 * the search index) without hidden terms; without it, the term and its children.
	 * Terms in taxonomies not enabled here are left out.
	 *
	 * Shared by document search and dct:modified, which must describe the same archive.
	 *
	 * @since 1.0.0
	 * @param WP_Term $term Concept term.
	 * @return int[]
	 */
	public static function archive_term_ids( WP_Term $term ): array {
		$ids = array();
		if ( function_exists( 'htax_get_expanded_term_ids' ) ) {
			$ids = array_map( 'intval', (array) htax_get_expanded_term_ids( $term->term_id, true ) );
			if ( ! empty( $ids ) && function_exists( 'htax_remove_hidden_term_ids' ) ) {
				$ids = htax_remove_hidden_term_ids( $ids );
			}
		} else {
			$ids      = array( $term->term_id );
			$children = is_taxonomy_hierarchical( $term->taxonomy ) ? get_term_children( $term->term_id, $term->taxonomy ) : array();
			if ( ! is_wp_error( $children ) ) {
				$ids = array_merge( $ids, array_map( 'intval', $children ) );
			}
		}

		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
		if ( empty( $ids ) ) {
			return array();
		}
		_prime_term_caches( $ids );
		return array_values( array_filter(
			$ids,
			static function ( int $id ): bool {
				$t = get_term( $id );
				return $t instanceof WP_Term && WPSKOS_Settings::is_taxonomy_enabled( $t->taxonomy );
			}
		) );
	}

	/**
	 * Most recent post-modified time across the concept's archive, as ISO 8601 (GMT),
	 * or null when the archive has no published posts.
	 *
	 * "Archive" = posts assigned to the term, plus its HyperTaxonomy expansion
	 * (descendants + inclusions) when HT is active — the same set that makes up the
	 * term's archive page. Computed live (one indexed MAX query); see inject_modified().
	 *
	 * @since 1.0.0
	 * @param WP_Term $term Term object.
	 */
	public static function get_modified_date( WP_Term $term ): ?string {
		global $wpdb;

		$term_ids = self::archive_term_ids( $term );
		if ( empty( $term_ids ) ) {
			return null;
		}

		$placeholders = implode( ',', array_fill( 0, count( $term_ids ), '%d' ) );
		// post_type is restricted to 'post', matching the document-search endpoint's
		// hardcoded post_type=post — both represent "the concept's archive" and must
		// reflect the same post set, or dct:modified could reflect edits to posts the
		// archive and document search don't actually surface.
		$modified = $wpdb->get_var( $wpdb->prepare(
			"SELECT MAX( p.post_modified_gmt )
			 FROM {$wpdb->posts} p
			 INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID
			 INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
			 WHERE tt.term_id IN ($placeholders)
			   AND p.post_status = 'publish'
			   AND p.post_type = 'post'",
			$term_ids
		) );

		if ( empty( $modified ) || '0000-00-00 00:00:00' === $modified ) {
			return null;
		}
		$ts = strtotime( $modified . ' UTC' );
		return false !== $ts ? gmdate( 'c', $ts ) : null;
	}

	/**
	 * A JSON-LD document holding one node: the @context plus a one-node @graph.
	 *
	 * @since 1.0.0
	 * @param array $node JSON-LD node.
	 * @return array
	 */
	public static function jsonld_document( array $node ): array {
		return array(
			'@context' => self::jsonld_context(),
			'@graph'   => array( $node ),
		);
	}

	/**
	 * A taxonomy's concept scheme document, cached like concept documents.
	 *
	 * @since 1.0.0
	 * @param string $taxonomy Taxonomy.
	 * @return array|null Null when the taxonomy isn't enabled.
	 */
	public static function scheme_document( string $taxonomy ): ?array {
		$cache_key = self::cache_key_scheme( $taxonomy );
		$document  = get_transient( $cache_key );
		if ( false === $document ) {
			$data = self::build_scheme( $taxonomy );
			if ( null === $data ) {
				return null;
			}
			$document = self::jsonld_document( $data );
			set_transient( $cache_key, $document, self::CACHE_TTL );
		}
		return $document;
	}

	/**
	 * A concept's JSON-LD document, from the cache or freshly built and cached.
	 *
	 * Shared by the concept URI and the Skosmos API's data endpoint. The cached copy
	 * is stored without dct:modified, which inject_modified() adds on every read.
	 *
	 * @since 1.0.0
	 * @param WP_Term $term Concept term.
	 * @return array|null The document, or null when the term can't be built as a concept.
	 */
	public static function concept_document( WP_Term $term ): ?array {
		// Before the cache: a term hidden without HyperTaxonomy's hook firing (an import,
		// WP-CLI, a direct meta update) must not be served from a cached document.
		if ( self::is_hidden( $term->term_id ) ) {
			return null;
		}
		$cache_key = self::cache_key_concept( $term->term_id );
		$document  = get_transient( $cache_key );
		if ( false === $document ) {
			$data = self::build_concept( $term );
			if ( null === $data ) {
				return null;
			}
			$document = self::jsonld_document( $data );
			set_transient( $cache_key, $document, self::CACHE_TTL );
		}
		return self::inject_modified( $document, $term );
	}

	/**
	 * Inject a live dct:modified into a (possibly cached) concept response.
	 *
	 * The concept document is cached with no expiry and invalidated only on term-level
	 * events, but dct:modified depends on post edits — so it is added here, after cache
	 * retrieval, on every response. Operates on the first node of the response @graph.
	 *
	 * @since 1.0.0
	 * @param array   $response Concept JSON-LD document.
	 * @param WP_Term $term     Term object.
	 */
	public static function inject_modified( array $response, WP_Term $term ): array {
		$modified = self::get_modified_date( $term );
		if ( null !== $modified && isset( $response['@graph'][0] ) && is_array( $response['@graph'][0] ) ) {
			$response['@graph'][0]['dct:modified'] = $modified;
		}
		return $response;
	}

	/**
	 * Build the SKOS ConceptScheme for a taxonomy.
	 *
	 * @since 1.0.0
	 * @param string $taxonomy Taxonomy slug.
	 */
	public static function build_scheme( string $taxonomy ): ?array {
		$tax_obj = get_taxonomy( $taxonomy );
		if ( ! $tax_obj ) {
			return null;
		}

		$scheme_uri = self::scheme_uri( $taxonomy );

		$top_terms = get_terms( array(
			'taxonomy'   => $taxonomy,
			'parent'     => 0,
			'hide_empty' => false,
			// Polylang: every language, so the shared, cached output doesn't depend on the request's.
			'lang'       => '',
		) );
		if ( is_wp_error( $top_terms ) ) {
			$top_terms = array();
		}

		$has_top_concepts = array_map(
			fn( $t ) => array( '@id' => self::concept_uri( $taxonomy, $t->slug ) ),
			array_values( array_filter( $top_terms, fn( $t ) => ! self::is_hidden( $t->term_id ) ) )
		);

		$lang = WPSKOS_Settings::get_default_language();

		return array(
			'@type'             => 'skos:ConceptScheme',
			'@id'               => $scheme_uri,
			'skos:prefLabel'    => array(
				'@value' => $tax_obj->label,
				'@language' => $lang,
			),
			'skos:hasTopConcept' => $has_top_concepts,
		);
	}

	/**
	 * Build the SKOS Collection for a term group.
	 *
	 * Term groups are terms in the htax_group taxonomy with native WP parent/child
	 * hierarchy. A Collection's members combine:
	 *   - direct child groups (each a nested skos:Collection), and
	 *   - direct member concepts (terms with a 'member_of' relationship to this group).
	 *
	 * The group hierarchy is NOT expanded for members: child groups are listed as
	 * nested Collections, so flattening would duplicate their members here.
	 *
	 * Returns null when the htax_group taxonomy isn't registered (HT is absent), or when the
	 * group is hidden (for every viewer).
	 *
	 * @since 1.0.0
	 * @param WP_Term $group Group term object.
	 */
	public static function build_collection( WP_Term $group ): ?array {
		if ( ! taxonomy_exists( 'htax_group' ) ) {
			return null;
		}

		if ( self::is_hidden( $group->term_id ) ) {
			return null;
		}

		$pref_labels = self::get_pref_labels( $group );

		$data = array(
			'@type'          => 'skos:Collection',
			'@id'            => self::collection_uri( $group->slug ),
			'skos:prefLabel' => self::labels_to_jsonld( $pref_labels ),
		);

		$members = array();

		// (a) Direct child groups → nested Collections.
		$child_groups = get_terms( array(
			'taxonomy'   => 'htax_group',
			'parent'     => $group->term_id,
			'hide_empty' => false,
			// Polylang: every language, so the shared, cached output doesn't depend on the request's.
			'lang'       => '',
		) );
		if ( ! is_wp_error( $child_groups ) ) {
			foreach ( $child_groups as $child ) {
				if ( self::is_hidden( $child->term_id ) ) {
					continue;
				}
				$members[] = array( '@id' => self::collection_uri( $child->slug ) );
			}
		}

		// (b) Direct member concepts (member_of → this group). Members can live in
		// any taxonomy, so query without a source-taxonomy filter and resolve each
		// member's taxonomy from the loaded term.
		//
		// This is a direct query against an internal HyperTaxonomy table — the one
		// documented exception to the function_exists()-guarded integration pattern
		// (see docs/hypertaxonomy-integration.md). Guarded with SHOW TABLES LIKE,
		// matching the same exception in class-document-search.php, so a schema
		// change in HT degrades to "no members" instead of a fatal error.
		global $wpdb;
		$table = $wpdb->prefix . 'htax_term_relationships';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) ) {
			$member_ids = $wpdb->get_col( $wpdb->prepare(
				"SELECT source_term_id FROM {$table}
				 WHERE target_term_id = %d
				   AND target_taxonomy = %s
				   AND relationship_type = 'member_of'",
				$group->term_id,
				'htax_group'
			) );
		} else {
			$member_ids = array();
		}

		foreach ( $member_ids as $member_id ) {
			$member = get_term( (int) $member_id );
			if ( ! ( $member instanceof WP_Term ) ) {
				continue;
			}
			if ( ! WPSKOS_Settings::is_taxonomy_enabled( $member->taxonomy ) ) {
				continue;
			}
			// HyperTaxonomy ignores a taxonomy's stored memberships while its Group Assignment is off.
			if ( function_exists( 'htax_taxonomy_has_feature' ) && ! htax_taxonomy_has_feature( $member->taxonomy, 'group_assignment' ) ) {
				continue;
			}
			if ( self::is_hidden( $member->term_id ) ) {
				continue;
			}
			$members[] = array( '@id' => self::concept_uri( $member->taxonomy, $member->slug ) );
		}

		if ( ! empty( $members ) ) {
			$data['skos:member'] = $members;
		}

		return $data;
	}

	/**
	 * Build the OWL property declaration for a vocabulary property.
	 *
	 * @since 1.0.0
	 * @param string $slug Relationship type slug.
	 */
	public static function build_vocab_property( string $slug ): ?array {
		$uri = self::vocab_property_uri( $slug );

		switch ( $slug ) {
			case 'includes':
				return array(
					'@id'                    => $uri,
					'@type'                  => 'owl:ObjectProperty',
					'rdfs:subPropertyOf'     => array( '@id' => 'http://www.w3.org/2004/02/skos/core#semanticRelation' ),
					'owl:inverseOf'          => array( '@id' => self::vocab_property_uri( 'container' ) ),
					'rdfs:label'             => 'includes',
					'rdfs:comment'           => 'HyperTaxonomy inclusion: the subject term\'s archive incorporates posts tagged with the object term.',
				);

			case 'container':
				return array(
					'@id'                    => $uri,
					'@type'                  => 'owl:ObjectProperty',
					'rdfs:subPropertyOf'     => array( '@id' => 'http://www.w3.org/2004/02/skos/core#semanticRelation' ),
					'owl:inverseOf'          => array( '@id' => self::vocab_property_uri( 'includes' ) ),
					'rdfs:label'             => 'container',
					'rdfs:comment'           => 'Inverse of wpskos:includes.',
				);

			case 'synonym':
				return array(
					'@id'                    => $uri,
					'@type'                  => array( 'owl:ObjectProperty', 'owl:SymmetricProperty' ),
					'rdfs:subPropertyOf'     => array( '@id' => 'http://www.w3.org/2004/02/skos/core#related' ),
					'rdfs:label'             => 'synonym',
					'rdfs:comment'           => 'HyperTaxonomy mutual inclusion: both terms incorporate each other\'s posts.',
				);

			default:
				// Custom relationship type.
				if ( ! function_exists( 'htax_get_registered_relationship_types' ) ) {
					return null;
				}
				$types = htax_get_registered_relationship_types( true );

				// Reverse (inverse) property of a non-symmetric custom type:
				// /wp-skos/vocab/{base}_reverse declares the owl:inverseOf the base. A type
				// whose own slug ends in _reverse is served as itself.
				if ( ! isset( $types[ $slug ] ) && '_reverse' === substr( $slug, -8 ) ) {
					$base_slug = substr( $slug, 0, -8 );
					if ( ! isset( $types[ $base_slug ] ) ) {
						return null;
					}
					$base_type = $types[ $base_slug ];
					// A symmetric property is its own inverse — it has no distinct reverse property.
					if ( ! empty( $base_type['symmetric'] ) ) {
						return null;
					}
					$base_label = $base_type['label'] ?? $base_slug;

					return array(
						'@id'                => $uri,
						'@type'              => 'owl:ObjectProperty',
						'rdfs:subPropertyOf' => array( '@id' => 'http://www.w3.org/2004/02/skos/core#semanticRelation' ),
						'owl:inverseOf'      => array( '@id' => self::vocab_property_uri( $base_slug, self::type_source_site( $base_slug ) ) ),
						'rdfs:label'         => $base_label . ' (reverse)',
						'rdfs:comment'       => 'Inverse of ' . $base_label . '.',
					);
				}

				if ( ! isset( $types[ $slug ] ) ) {
					return null;
				}
				$type         = $types[ $slug ];
				$is_symmetric = (bool) ( $type['symmetric'] ?? false );
				$parent_prop  = $is_symmetric
					? 'http://www.w3.org/2004/02/skos/core#related'
					: 'http://www.w3.org/2004/02/skos/core#semanticRelation';

				$def = array(
					'@id'                => $uri,
					'@type'              => $is_symmetric
						? array( 'owl:ObjectProperty', 'owl:SymmetricProperty' )
						: 'owl:ObjectProperty',
					'rdfs:subPropertyOf' => array( '@id' => $parent_prop ),
					'rdfs:label'         => $type['label'] ?? $slug,
				);

				if ( ! empty( $type['description'] ) ) {
					$def['rdfs:comment'] = $type['description'];
				}

				if ( ! $is_symmetric ) {
					$def['owl:inverseOf'] = array( '@id' => self::vocab_property_uri( $slug . '_reverse' ) );
				}

				return $def;
		}
	}

	// -------------------------------------------------------------------------
	// JSON-LD helpers
	// -------------------------------------------------------------------------

	/**
	 * Standard @context for concept/scheme JSON-LD responses.
	 *
	 * @since 1.0.0
	 */
	public static function jsonld_context(): array {
		return array(
			'skos'   => 'http://www.w3.org/2004/02/skos/core#',
			'owl'    => 'http://www.w3.org/2002/07/owl#',
			'rdfs'   => 'http://www.w3.org/2000/01/rdf-schema#',
			'dct'    => 'http://purl.org/dc/terms/',
			'foaf'   => 'http://xmlns.com/foaf/0.1/',
			'schema' => 'https://schema.org/',
			'wpskos' => WPSKOS_VOCAB_NS,
		);
	}

	/**
	 * Convert a [ lang => label ] map to JSON-LD language-tagged literal array.
	 *
	 * @since 1.0.0
	 * @param array $labels Labels, keyed by language code.
	 */
	public static function labels_to_jsonld( array $labels ): array {
		$out = array();
		foreach ( $labels as $lang => $value ) {
			$out[] = array(
				'@value' => $value,
				'@language' => $lang,
			);
		}
		return $out;
	}

	// -------------------------------------------------------------------------
	// Internal helpers
	// -------------------------------------------------------------------------

	/**
	 * Return the source_site for a custom type, if it was delegated from a TC peer.
	 *
	 * @since 1.0.0
	 * @param string $slug Relationship type slug.
	 */
	private static function type_source_site( string $slug ): string {
		if ( ! function_exists( 'htax_get_registered_relationship_types' ) ) {
			return '';
		}
		$types = htax_get_registered_relationship_types( true );
		return (string) ( $types[ $slug ]['source_site'] ?? '' );
	}

	// -------------------------------------------------------------------------
	// Shared HTTP responses
	// -------------------------------------------------------------------------

	/**
	 * The request path relative to the site's home URL, without a trailing slash.
	 *
	 * @since 1.0.0
	 * @return string
	 */
	public static function request_path(): string {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$home = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );

		if ( '' !== $home && 0 === strpos( $path, $home . '/' ) ) {
			$path = substr( $path, strlen( $home ) );
		}

		return rtrim( $path, '/' );
	}

	/**
	 * Whether this is a HEAD request (headers only).
	 *
	 * @since 1.0.0
	 * @return bool
	 */
	public static function is_head_request(): bool {
		return isset( $_SERVER['REQUEST_METHOD'] ) && 'HEAD' === $_SERVER['REQUEST_METHOD'];
	}

	/**
	 * Send headers for a successful response, replacing the no-cache headers of the 404.
	 *
	 * @since 1.0.0
	 * @param string $content_type Content-Type header value.
	 */
	public static function send_success_headers( string $content_type ): void {
		status_header( 200 );
		header_remove( 'Expires' );
		header_remove( 'Pragma' );
		header( 'Content-Type: ' . $content_type );
		header( 'Cache-Control: public, max-age=3600' );
		header( 'X-Content-Type-Options: nosniff' );
	}

	/**
	 * Send a JSON-LD response and stop.
	 *
	 * @since 1.0.0
	 * @param array $data   Response body.
	 * @param int   $status HTTP status code.
	 */
	public static function jsonld_response( array $data, int $status = 200 ): void {
		status_header( $status );
		header( 'Content-Type: application/ld+json; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );
		// Concept URIs answer browsers with a redirect to the archive: vary on Accept.
		header( 'Vary: Accept' );
		echo wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		exit;
	}

	/**
	 * Send a JSON error response and stop.
	 *
	 * @since 1.0.0
	 * @param string $message Error message.
	 * @param int    $status  HTTP status code.
	 */
	public static function error_response( string $message, int $status = 404 ): void {
		status_header( $status );
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );
		echo wp_json_encode( array( 'error' => $message ) );
		exit;
	}
}

// -------------------------------------------------------------------------
// Cache invalidation hooks
// -------------------------------------------------------------------------

// Anything that can change a concept document, including a neighbor's. Some of these
// are HyperTaxonomy's, and only fire when it's active; a HyperTaxonomy settings save covers
// its feature flags (such as Group Assignment), which decide what HyperTaxonomy reports.
// A merge deletes its source terms inside a database transaction, so delete_term flushes
// before the merge is committed: with a persistent object cache, a document built in that
// moment would hold the old data. htax_after_merge_terms flushes again once it is committed.
foreach ( array(
	'saved_term',
	'delete_term',
	'add_option_wpskos_settings',
	'update_option_wpskos_settings',
	'add_option_htax_settings',
	'update_option_htax_settings',
	'htax_includes_changed',
	'htax_containers_changed',
	'htax_excludes_changed',
	'htax_included_groups_changed',
	'htax_container_groups_changed',
	'htax_term_groups_changed',
	'htax_custom_inclusions_changed',
	'htax_relationship_saved',
	'htax_relationship_deleted',
	'htax_redirect_changed',
	'htax_redirect_removed',
	'htax_after_merge_terms',
	'htax_term_visibility_changed',
	'htax_term_uris_changed',
	'htax_term_locations_changed',
) as $wpskos_hook ) {
	add_action( $wpskos_hook, array( 'WPSKOS_Builder', 'flush_cache' ), 10, 0 );
}
unset( $wpskos_hook );

// dct:modified is computed live from the archive's most recent post-modified date —
// see WPSKOS_Builder::get_modified_date() / inject_modified(). No term meta is stored.
