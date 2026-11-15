<?php
/**
 * Skosmos REST API implementation.
 *
 * Maps Skosmos REST API paths to WordPress taxonomy data:
 *
 *   GET /skosmos/rest/v1/vocabularies
 *   GET /skosmos/rest/v1/{vocab}/
 *   GET /skosmos/rest/v1/{vocab}/topConcepts
 *   GET /skosmos/rest/v1/{vocab}/lookup?label=X&lang=en
 *   GET /skosmos/rest/v1/{vocab}/data?uri=X
 *   GET /skosmos/rest/v1/search?query=X&vocab={v}&lang=en
 *
 * {vocab} maps to an enabled WP taxonomy slug.
 *
 * @package WP_SKOS
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Skosmos REST API implementation.
 *
 * @since 1.0.0
 */
class WPSKOS_Skosmos_API {

	/**
	 * Hook the API's rewrite rule, query var and request handler.
	 *
	 * @since 1.0.0
	 */
	public static function register(): void {
		add_action( 'init', array( __CLASS__, 'add_rewrite_rules' ) );
		add_filter( 'query_vars', array( __CLASS__, 'add_query_vars' ) );
		add_action( 'template_redirect', array( __CLASS__, 'dispatch' ) );
	}

	/**
	 * Route /skosmos/rest/v1/ requests to the API handler.
	 *
	 * @since 1.0.0
	 */
	public static function add_rewrite_rules(): void {
		// Single catch-all rule; path parsing happens in dispatch().
		add_rewrite_rule( '^' . preg_quote( WPSKOS_SKOSMOS_PREFIX, '#' ) . '/(.*)$', 'index.php?wpskos_skosmos_path=$matches[1]', 'top' );
	}

	/**
	 * Register the query var that holds the API path.
	 *
	 * @since 1.0.0
	 * @param array $vars Query variables.
	 */
	public static function add_query_vars( array $vars ): array {
		$vars[] = 'wpskos_skosmos_path';
		return $vars;
	}

	/**
	 * Route the request to the appropriate handler.
	 *
	 * @since 1.0.0
	 */
	public static function dispatch(): void {
		$path = get_query_var( 'wpskos_skosmos_path' );
		if ( '' === $path || false === $path ) {
			return;
		}

		// Normalize: trim slashes, remove query string (handled via $_GET).
		$path  = trim( $path, '/' );
		$parts = explode( '/', $path );

		$first = $parts[0] ?? '';

		// /vocabularies
		if ( 'vocabularies' === $first ) {
			self::vocabularies();
		}

		// /search (cross-vocabulary)
		if ( 'search' === $first ) {
			self::search();
		}

		// Paths that start with a vocabulary name.
		$vocab = sanitize_key( $first );
		if ( ! WPSKOS_Settings::is_taxonomy_enabled( $vocab ) ) {
			WPSKOS_Builder::error_response( __( 'Unknown vocabulary', 'wp-skos' ), 404 );
		}

		$endpoint = $parts[1] ?? '';

		switch ( $endpoint ) {
			case '':
				self::vocab_info( $vocab );
				break;
			case 'topConcepts':
				self::top_concepts( $vocab );
				break;
			case 'lookup':
				self::lookup( $vocab );
				break;
			case 'data':
				self::data( $vocab );
				break;
			default:
				WPSKOS_Builder::error_response( __( 'Unknown endpoint', 'wp-skos' ), 404 );
		}
	}

	// -------------------------------------------------------------------------
	// Endpoints
	// -------------------------------------------------------------------------

	/**
	 * GET /skosmos/rest/v1/vocabularies
	 *
	 * @since 1.0.0
	 */
	private static function vocabularies(): void {
		$default_lang = WPSKOS_Settings::get_default_language();
		$vocabs       = array();

		foreach ( WPSKOS_Settings::get_enabled_taxonomies() as $taxonomy ) {
			$tax_obj = get_taxonomy( $taxonomy );
			if ( ! $tax_obj ) {
				continue;
			}
			$vocabs[] = array(
				'uri'             => self::api_base( $taxonomy ),
				'id'              => $taxonomy,
				'title'           => $tax_obj->label,
				'defaultLanguage' => $default_lang,
				'languages'       => array( $default_lang ),
			);
		}

		self::json_response( array(
			'@context'    => self::skosmos_context(),
			'uri'         => home_url( '/' . WPSKOS_SKOSMOS_PREFIX . '/vocabularies' ),
			'vocabularies' => $vocabs,
		) );
	}

	/**
	 * GET /skosmos/rest/v1/{vocab}/
	 *
	 * @since 1.0.0
	 * @param string $vocab Vocabulary (taxonomy) slug from the request.
	 */
	private static function vocab_info( string $vocab ): void {
		$tax_obj = get_taxonomy( $vocab );
		if ( ! $tax_obj ) {
			WPSKOS_Builder::error_response( __( 'Taxonomy not found', 'wp-skos' ), 404 );
		}

		$scheme_uri = WPSKOS_Builder::scheme_uri( $vocab );

		self::json_response( array(
			'@context'        => self::skosmos_context(),
			'uri'             => self::api_base( $vocab ),
			'id'              => $vocab,
			'title'           => $tax_obj->label,
			'defaultLanguage' => WPSKOS_Settings::get_default_language(),
			'languages'       => array( WPSKOS_Settings::get_default_language() ),
			'conceptschemes'  => array(
				array(
					'uri'       => $scheme_uri,
					'prefLabel' => $tax_obj->label,
				),
			),
		) );
	}

	/**
	 * GET /skosmos/rest/v1/{vocab}/topConcepts?lang=en
	 *
	 * @since 1.0.0
	 * @param string $vocab Vocabulary (taxonomy) slug from the request.
	 */
	private static function top_concepts( string $vocab ): void {
		$lang = sanitize_key( wp_unslash( $_GET['lang'] ?? WPSKOS_Settings::get_default_language() ) );

		$terms = get_terms( array(
			'taxonomy'   => $vocab,
			'parent'     => 0,
			'hide_empty' => false,
			// Polylang: every language, so the shared, cached output doesn't depend on the request's.
			'lang'       => '',
			// Before the limit, so it counts visible terms only, the same for every viewer.
			'exclude'    => WPSKOS_Builder::hidden_term_ids(),
			'number'     => 500,
		) );

		if ( is_wp_error( $terms ) ) {
			$terms = array();
		}

		// Leave hidden terms out (for every viewer), then resolve hasChildren for all
		// visible roots in one batched query (avoids an N+1 of one children lookup per root).
		$visible = array();
		foreach ( $terms as $term ) {
			if ( WPSKOS_Builder::is_hidden( $term->term_id ) ) {
				continue;
			}
			$visible[] = $term;
		}

		$child_map = self::visible_children_map( $vocab, wp_list_pluck( $visible, 'term_id' ) );

		$top = array();
		foreach ( $visible as $term ) {
			$top[] = array(
				'uri'         => WPSKOS_Builder::concept_uri( $vocab, $term->slug ),
				'prefLabel'   => self::pref_label_for_lang( $term, $lang ),
				'hasChildren' => $child_map[ $term->term_id ] ?? false,
			);
		}

		self::json_response( array(
			'@context'    => self::skosmos_context(),
			'uri'         => self::api_base( $vocab ),
			'scheme'      => WPSKOS_Builder::scheme_uri( $vocab ),
			'topconcepts' => $top,
		) );
	}

	/**
	 * GET /skosmos/rest/v1/{vocab}/lookup?label=X&lang=en
	 *
	 * Finds concepts by exact or partial label match.
	 *
	 * @since 1.0.0
	 * @param string $vocab Vocabulary (taxonomy) slug from the request.
	 */
	private static function lookup( string $vocab ): void {
		$label = sanitize_text_field( wp_unslash( $_GET['label'] ?? '' ) );
		$lang  = sanitize_key( wp_unslash( $_GET['lang'] ?? WPSKOS_Settings::get_default_language() ) );

		if ( '' === $label ) {
			WPSKOS_Builder::error_response( __( 'Missing label parameter', 'wp-skos' ), 400 );
		}

		$terms = get_terms( array(
			'taxonomy'   => $vocab,
			'name__like' => $label,
			'hide_empty' => false,
			// Polylang: every language, so the shared, cached output doesn't depend on the request's.
			'lang'       => '',
			// Before the limit, so it counts visible terms only, the same for every viewer.
			'exclude'    => WPSKOS_Builder::hidden_term_ids(),
			'number'     => 50,
		) );

		if ( is_wp_error( $terms ) ) {
			$terms = array();
		}

		$results = array();
		foreach ( $terms as $term ) {
			if ( WPSKOS_Builder::is_hidden( $term->term_id ) ) {
				continue;
			}
			$results[] = array(
				'uri'       => WPSKOS_Builder::concept_uri( $vocab, $term->slug ),
				'type'      => array( 'skos:Concept' ),
				'prefLabel' => self::pref_label_for_lang( $term, $lang ),
				'lang'      => $lang,
			);
		}

		self::json_response( array(
			'@context' => self::skosmos_context(),
			'result'   => $results,
		) );
	}

	/**
	 * GET /skosmos/rest/v1/{vocab}/data?uri=X
	 *
	 * Returns full JSON-LD for a concept URI or scheme URI within this vocabulary.
	 *
	 * @since 1.0.0
	 * @param string $vocab Vocabulary (taxonomy) slug from the request.
	 */
	private static function data( string $vocab ): void {
		// A string only: esc_url_raw() fails on an array (?uri[]=...).
		$uri = isset( $_GET['uri'] ) && is_string( $_GET['uri'] ) ? esc_url_raw( wp_unslash( $_GET['uri'] ) ) : '';
		if ( '' === $uri ) {
			WPSKOS_Builder::error_response( __( 'Missing uri parameter', 'wp-skos' ), 400 );
		}

		$scheme_uri = WPSKOS_Builder::scheme_uri( $vocab );

		// ConceptScheme URI.
		if ( rtrim( $uri, '/' ) === rtrim( $scheme_uri, '/' ) ) {
			$document = WPSKOS_Builder::scheme_document( $vocab );
			if ( null === $document ) {
				WPSKOS_Builder::error_response( __( 'Scheme not found', 'wp-skos' ), 404 );
			}
			WPSKOS_Builder::jsonld_response( $document );
		}

		// Concept URI. Only enabled taxonomies are ever exposed; the taxonomy in the URI,
		// not the requested vocab, is authoritative.
		$term = WPSKOS_Builder::resolve_concept_uri( $uri );
		if ( ! ( $term instanceof WP_Term ) ) {
			WPSKOS_Builder::error_response( __( 'Concept not found', 'wp-skos' ), 404 );
		}

		$document = WPSKOS_Builder::concept_document( $term );
		if ( null === $document ) {
			WPSKOS_Builder::error_response( __( 'Concept not found', 'wp-skos' ), 404 );
		}
		WPSKOS_Builder::jsonld_response( $document );
	}

	/**
	 * GET /skosmos/rest/v1/search?query=X&vocab={v}&lang=en&maxhits=N
	 *
	 * Full-text label search across one or all enabled vocabularies.
	 *
	 * @since 1.0.0
	 */
	private static function search(): void {
		$query   = sanitize_text_field( wp_unslash( $_GET['query'] ?? '' ) );
		$vocab   = sanitize_key( wp_unslash( $_GET['vocab'] ?? '' ) );
		$lang    = sanitize_key( wp_unslash( $_GET['lang'] ?? WPSKOS_Settings::get_default_language() ) );
		$maxhits = max( 1, min( 200, intval( wp_unslash( $_GET['maxhits'] ?? 50 ) ) ) );

		if ( '' === $query ) {
			WPSKOS_Builder::error_response( __( 'Missing query parameter', 'wp-skos' ), 400 );
		}

		// Strip trailing wildcard — WP doesn't need it.
		$search = rtrim( $query, '*' );

		// An unknown/disabled vocab is an error here, matching dispatch()'s handling
		// of a bad vocab in the path — it must not silently fall back to searching
		// every enabled taxonomy instead of the one the caller explicitly asked for.
		if ( '' !== $vocab && ! WPSKOS_Settings::is_taxonomy_enabled( $vocab ) ) {
			WPSKOS_Builder::error_response( __( 'Unknown vocabulary', 'wp-skos' ), 404 );
		}

		$taxonomies = '' !== $vocab
			? array( $vocab )
			: WPSKOS_Settings::get_enabled_taxonomies();

		$results = array();

		foreach ( $taxonomies as $taxonomy ) {
			$terms = get_terms( array(
				'taxonomy'   => $taxonomy,
				'name__like' => $search,
				'hide_empty' => false,
				// Polylang: every language, so the shared, cached output doesn't depend on the request's.
				'lang'       => '',
				// Before the limit, so it counts visible terms only, the same for every viewer.
				'exclude'    => WPSKOS_Builder::hidden_term_ids(),
				'number'     => $maxhits,
			) );

			if ( is_wp_error( $terms ) ) {
				continue;
			}

			foreach ( $terms as $term ) {
				if ( WPSKOS_Builder::is_hidden( $term->term_id ) ) {
					continue;
				}
				$results[] = array(
					'uri'       => WPSKOS_Builder::concept_uri( $taxonomy, $term->slug ),
					'type'      => array( 'skos:Concept' ),
					'prefLabel' => self::pref_label_for_lang( $term, $lang ),
					'lang'      => $lang,
					'vocab'     => $taxonomy,
					'notation'  => $term->slug,
				);
			}

			if ( count( $results ) >= $maxhits ) {
				break;
			}
		}

		self::json_response( array(
			'@context' => self::skosmos_context(),
			'results'  => array_slice( $results, 0, $maxhits ),
		) );
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	/**
	 * Base URL of a vocabulary in the Skosmos-compatible REST API.
	 *
	 * @since 1.0.0
	 * @param string $vocab Vocabulary (taxonomy) slug from the request.
	 */
	private static function api_base( string $vocab ): string {
		return home_url( '/' . WPSKOS_SKOSMOS_PREFIX . '/' . $vocab . '/' );
	}

	/**
	 * The JSON-LD @context of Skosmos API responses.
	 *
	 * @since 1.0.0
	 */
	private static function skosmos_context(): array {
		return array(
			'skos'      => 'http://www.w3.org/2004/02/skos/core#',
			'uri'       => '@id',
			'type'      => '@type',
			'lang'      => '@language',
			'prefLabel' => 'skos:prefLabel',
			'title'     => 'http://purl.org/dc/terms/title',
		);
	}

	/**
	 * Whether each of many parents has at least one visible child, in one query.
	 *
	 * Returns [ parent_id => bool ]; a child counts only if it is visible to the caller.
	 * Fetches all children in a single query instead of one per parent (avoids an
	 * N+1 in top_concepts()).
	 *
	 * @since 1.0.0
	 * @param string $vocab      Taxonomy slug.
	 * @param int[]  $parent_ids Parent term IDs.
	 * @return array<int,bool>
	 */
	private static function visible_children_map( string $vocab, array $parent_ids ): array {
		$parent_ids = array_values( array_unique( array_filter( array_map( 'intval', $parent_ids ) ) ) );
		$map        = array();
		if ( empty( $parent_ids ) ) {
			return $map;
		}

		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT term_id, parent FROM {$wpdb->term_taxonomy}
				 WHERE taxonomy = %s AND parent IN (" . implode( ',', array_fill( 0, count( $parent_ids ), '%d' ) ) . ')',
				array_merge( array( $vocab ), $parent_ids )
			)
		);

		$children = array();
		foreach ( $rows as $row ) {
			$children[ (int) $row->parent ][] = (int) $row->term_id;
		}

		// Hidden children don't count, for every viewer.
		$apply_hidden = function_exists( 'htax_is_term_hidden' );

		foreach ( $parent_ids as $pid ) {
			$kids = $children[ $pid ] ?? array();
			if ( empty( $kids ) ) {
				$map[ $pid ] = false;
				continue;
			}
			if ( ! $apply_hidden ) {
				$map[ $pid ] = true;
				continue;
			}
			$map[ $pid ] = false;
			foreach ( $kids as $cid ) {
				if ( ! htax_is_term_hidden( $cid ) ) {
					$map[ $pid ] = true;
					break;
				}
			}
		}

		return $map;
	}

	/**
	 * Return the best prefLabel string for a given language, falling back to the default language.
	 *
	 * @since 1.0.0
	 * @param WP_Term $term Term object.
	 * @param string  $lang Language code.
	 */
	private static function pref_label_for_lang( WP_Term $term, string $lang ): string {
		$labels = WPSKOS_Builder::get_pref_labels( $term );
		// Language tags are case-insensitive (de-CH = de-ch); $lang arrives lowercased.
		$labels = array_change_key_case( $labels, CASE_LOWER );
		return $labels[ strtolower( $lang ) ] ?? $labels[ strtolower( WPSKOS_Settings::get_default_language() ) ] ?? $term->name;
	}

	/**
	 * Send a JSON response and end the request.
	 *
	 * @since 1.0.0
	 * @param array $data   Response data.
	 * @param int   $status HTTP status code.
	 */
	private static function json_response( array $data, int $status = 200 ): void {
		status_header( $status );
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );
		echo wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		exit;
	}
}
