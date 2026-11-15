<?php
/**
 * Handles stable concept, scheme, and vocabulary property URIs.
 *
 *   /wp-skos/concept/{taxonomy}/{term-slug}   → skos:Concept JSON-LD (or 303 to archive for browsers)
 *   /wp-skos/scheme/{taxonomy}                → skos:ConceptScheme JSON-LD
 *   /wp-skos/vocab/{slug}                     → OWL property declaration JSON-LD
 *
 * @package WP_SKOS
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles stable concept, scheme, and vocabulary property URIs.
 *
 * @since 1.0.0
 */
class WPSKOS_Concept_URI {

	/**
	 * Hook the URI rewrite rules, query vars and request handler.
	 *
	 * @since 1.0.0
	 */
	public static function register(): void {
		add_action( 'init', array( __CLASS__, 'add_rewrite_rules' ) );
		add_filter( 'query_vars', array( __CLASS__, 'add_query_vars' ) );
		add_action( 'template_redirect', array( __CLASS__, 'dispatch' ) );
	}

	/**
	 * Add rewrite rules for concept, collection, scheme and vocabulary property URIs.
	 *
	 * @since 1.0.0
	 */
	public static function add_rewrite_rules(): void {
		add_rewrite_rule( '^wp-skos/concept/([^/]+)/([^/]+)/?$', 'index.php?wpskos_concept_tax=$matches[1]&wpskos_concept=$matches[2]', 'top' );
		add_rewrite_rule( '^wp-skos/collection/([^/]+)/?$', 'index.php?wpskos_collection=$matches[1]', 'top' );
		add_rewrite_rule( '^wp-skos/scheme/([^/]+)/?$', 'index.php?wpskos_scheme=$matches[1]', 'top' );
		add_rewrite_rule( '^wp-skos/vocab/([^/]+)/?$', 'index.php?wpskos_vocab=$matches[1]', 'top' );
	}

	/**
	 * Register the query vars those rewrite rules set.
	 *
	 * @since 1.0.0
	 * @param array $vars Query variables.
	 */
	public static function add_query_vars( array $vars ): array {
		$vars[] = 'wpskos_concept_tax';
		$vars[] = 'wpskos_concept';
		$vars[] = 'wpskos_collection';
		$vars[] = 'wpskos_scheme';
		$vars[] = 'wpskos_vocab';
		return $vars;
	}

	/**
	 * Serve the concept, collection, scheme or property document the request asks for.
	 *
	 * @since 1.0.0
	 */
	public static function dispatch(): void {
		$concept     = get_query_var( 'wpskos_concept' );
		$concept_tax = get_query_var( 'wpskos_concept_tax' );
		$collection  = get_query_var( 'wpskos_collection' );
		$scheme      = get_query_var( 'wpskos_scheme' );
		$vocab       = get_query_var( 'wpskos_vocab' );

		if ( '' !== $concept && false !== $concept ) {
			// Slugs are not passed through sanitize_text_field(), which strips percent-encoded
			// octets: get_term_by() sanitizes them, for a lookup only.
			self::handle_concept(
				sanitize_key( rawurldecode( (string) $concept_tax ) ),
				rawurldecode( (string) $concept )
			);
		} elseif ( '' !== $collection && false !== $collection ) {
			self::handle_collection( rawurldecode( (string) $collection ) );
		} elseif ( '' !== $scheme && false !== $scheme ) {
			self::handle_scheme( sanitize_key( $scheme ) );
		} elseif ( '' !== $vocab && false !== $vocab ) {
			self::handle_vocab_property( sanitize_key( $vocab ) );
		}
	}

	/**
	 * Serve a concept document.
	 *
	 * Content negotiation:
	 *   Accept: text/html                 → 303 See Other to term archive
	 *   Accept: application/ld+json       → JSON-LD directly
	 *   Default (no Accept / other)       → JSON-LD
	 *
	 * @since 1.0.0
	 * @param string $taxonomy Taxonomy slug.
	 * @param string $slug     Term slug.
	 */
	private static function handle_concept( string $taxonomy, string $slug ): void {
		// Resolve the term within its own taxonomy (URIs are taxonomy-qualified).
		$term = WPSKOS_Builder::term_by_uri_parts( $taxonomy, $slug );
		if ( ! ( $term instanceof WP_Term ) ) {
			WPSKOS_Builder::error_response( __( 'Not found', 'wp-skos' ) );
		}

		// Hidden term check (HT) — mirror build_concept() so the redirect path does not
		// reveal a hidden term. Hidden terms are left out for every viewer.
		if ( WPSKOS_Builder::is_hidden( $term->term_id ) ) {
			WPSKOS_Builder::error_response( __( 'Not found', 'wp-skos' ) );
		}

		// Browser redirect.
		if ( self::prefers_html() ) {
			$archive = get_term_link( $term );
			if ( ! is_wp_error( $archive ) ) {
				// The response depends on Accept: caches must keep the two apart.
				header( 'Vary: Accept' );
				wp_safe_redirect( $archive, 303 );
				exit;
			}
		}

		$document = WPSKOS_Builder::concept_document( $term );
		if ( null === $document ) {
			WPSKOS_Builder::error_response( __( 'Not found', 'wp-skos' ) );
		}
		WPSKOS_Builder::jsonld_response( $document );
	}

	/**
	 * Serve a ConceptScheme document.
	 *
	 * @since 1.0.0
	 * @param string $taxonomy Taxonomy slug.
	 */
	private static function handle_scheme( string $taxonomy ): void {
		if ( ! WPSKOS_Settings::is_taxonomy_enabled( $taxonomy ) ) {
			WPSKOS_Builder::error_response( __( 'Not found', 'wp-skos' ) );
		}

		// There is no single public "archive" for an entire taxonomy the way there is
		// for one term, so there is nowhere public to send an HTML-preferring visitor.
		// Only redirect someone who can actually use the admin Terms screen (the taxonomy's
		// manage_terms capability); everyone else gets the JSON-LD response rather than
		// being bounced into a login wall.
		$tax_object = get_taxonomy( $taxonomy );
		if ( self::prefers_html() && $tax_object && current_user_can( $tax_object->cap->manage_terms ) ) {
			// Only for this logged-in user: never let a shared cache keep it.
			nocache_headers();
			wp_safe_redirect( admin_url( 'edit-tags.php?taxonomy=' . $taxonomy ), 303 );
			exit;
		}

		$document = WPSKOS_Builder::scheme_document( $taxonomy );
		if ( null === $document ) {
			WPSKOS_Builder::error_response( __( 'Not found', 'wp-skos' ) );
		}
		WPSKOS_Builder::jsonld_response( $document );
	}

	/**
	 * Serve a term-group Collection document.
	 *
	 * Always serves JSON-LD: groups have no public archive, so there is no HTML
	 * 303 redirect. Collections are built on demand (not cached): each one takes a few
	 * quick queries, so caching would add little.
	 *
	 * @since 1.0.0
	 * @param string $slug Group term slug.
	 */
	private static function handle_collection( string $slug ): void {
		// Term Groups are HyperTaxonomy's htax_group taxonomy; without it there are no collections.
		if ( ! taxonomy_exists( 'htax_group' ) ) {
			WPSKOS_Builder::error_response( __( 'Not found', 'wp-skos' ) );
		}

		$group = get_term_by( 'slug', $slug, 'htax_group' );
		if ( ! ( $group instanceof WP_Term ) ) {
			WPSKOS_Builder::error_response( __( 'Not found', 'wp-skos' ) );
		}

		$data = WPSKOS_Builder::build_collection( $group );
		if ( null === $data ) {
			WPSKOS_Builder::error_response( __( 'Not found', 'wp-skos' ) );
		}

		WPSKOS_Builder::jsonld_response( WPSKOS_Builder::jsonld_document( $data ) );
	}

	/**
	 * Serve a vocabulary property declaration.
	 *
	 * @since 1.0.0
	 * @param string $slug Relationship type slug.
	 */
	private static function handle_vocab_property( string $slug ): void {
		$data = WPSKOS_Builder::build_vocab_property( $slug );
		if ( null === $data ) {
			WPSKOS_Builder::error_response( __( 'Not found', 'wp-skos' ) );
		}

		$response = WPSKOS_Builder::jsonld_document( $data );

		WPSKOS_Builder::jsonld_response( $response );
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	/**
	 * True when the request explicitly prefers text/html over application/ld+json.
	 *
	 * @since 1.0.0
	 */
	private static function prefers_html(): bool {
		$accept       = isset( $_SERVER['HTTP_ACCEPT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT'] ) ) : '';
		$wants_html   = strpos( $accept, 'text/html' ) !== false;
		$wants_jsonld = strpos( $accept, 'application/ld+json' ) !== false;
		return $wants_html && ! $wants_jsonld;
	}
}
