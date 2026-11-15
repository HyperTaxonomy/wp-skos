---
title: HyperTaxonomy Integration
parent: Developer Reference
nav_order: 5
---

# HyperTaxonomy integration

WP-SKOS calls HyperTaxonomy through function-existence-guarded wrappers. It has no direct knowledge of TermConnect, As the Crow Flies, or any other plugin — all integrations are accessed through HyperTaxonomy's public API. HyperTaxonomy documents these functions in its Developer Reference: [Query Expansion API](https://hypertaxonomy.org/hypertaxonomy/developer-reference/query-expansion.html), [Relationship Data API](https://hypertaxonomy.org/hypertaxonomy/developer-reference/relationship-data.html), [Handling Hidden Terms](https://hypertaxonomy.org/hypertaxonomy/developer-reference/hidden-terms.html), [Search Ranking & Notices](https://hypertaxonomy.org/hypertaxonomy/developer-reference/search-ranking.html#strength-models) and [Cross-Plugin Data](https://hypertaxonomy.org/hypertaxonomy/developer-reference/cross-plugin-data.html).

## Functions called

| HyperTaxonomy function | Purpose |
|---|---|
| `htax_is_term_hidden( $term_id )` | Leave hidden terms out of every output for every viewer, the same rule as HyperTaxonomy's REST relationship fields: a hidden concept or group returns 404, and hidden terms are dropped from relationships, a scheme's top concepts, Collections, the Skosmos API, the export and document search. Output is then the same for everyone and safe to cache. Relationships also leave out terms in taxonomies not enabled in WP-SKOS settings |
| `htax_get_included_terms( $term )` | Inclusions&nbsp;→ `skos:related` and the `wpskos:includes` sub-property |
| `htax_get_container_terms( $term )` | Containers (reverse inclusions)&nbsp;→ `skos:related` and the `wpskos:container` sub-property |
| `htax_get_synonym_terms( $term )` | Mutual inclusions&nbsp;→ `skos:related` and the `wpskos:synonym` sub-property |
| `htax_get_related_terms( $term_id, $type_slug )` | Custom relationship types (forward)&nbsp;→ `skos:related` and typed sub-properties |
| `htax_get_reverse_related_terms( $term_id, $type_slug )` | Custom relationship types (reverse)&nbsp;→ typed `_reverse` sub-properties |
| `htax_get_registered_relationship_types( true )` | Enumerate custom relationship types and read their metadata (label, symmetry, source site) |
| `htax_get_redirect_target( $term_id )` | Detect redirect terms for `owl:deprecated` + `dct:isReplacedBy`, only while HyperTaxonomy's **Redirects** is on for the taxonomy (`dct:isReplacedBy` is left out when the target is hidden or in a taxonomy not enabled here) |
| `htax_get_term_uris( $term_id )` | External URIs&nbsp;→ `skos:closeMatch` (TermConnect populates via `htax_term_uris` filter) |
| `htax_get_term_locations( $term_id )` | Raw location rows&nbsp;→ formatted to `schema:Place` objects inside wp-skos (As the Crow Flies provides the underlying data, none while its **Share location data** setting is off) |
| `htax_taxonomy_has_feature( $taxonomy, $feature )` | Gate output on the taxonomy's HyperTaxonomy features; see [Feature flags checked](#feature-flags-checked). Returns false for taxonomies HyperTaxonomy isn't enabled for |
| `htax_get_expanded_term_ids( $term_id, true )` | Concept&nbsp;→ expanded post set for the document search tax_query. The `true` flag also folds in terms that redirect to the concept, so a target concept's documents include those tagged with its redirecting (deprecated) terms — matching the relevance index |
| `htax_remove_hidden_term_ids( $term_ids )` | Drop hidden terms from the document search's expanded term set and from the set `dct:modified` is computed over, for every viewer |
| `htax_get_term_external_posts( $term_id, $args = array() )` | Related peer-site documents&nbsp;→ `foaf:Document` results in document search; `$args` carries scope hints (platforms, foaf_depth, per_page) (TermConnect populates via `htax_term_external_posts`; HyperTaxonomy gates visibility, so hidden concepts contribute nothing) |
| `htax_strength_model_sql()` | Restrict document search relevance to the scoring model HyperTaxonomy uses for search |

Relevance ordering in the document search is **not** produced by a HyperTaxonomy function — wp-skos joins a prepared SQL subquery on the `wp_htax_search_terms` index table to the search's `WP_Query`, summing each post's `strength` over the expanded term set. The index stores strength per scoring model, so the query restricts rows to the model HyperTaxonomy uses for search (`htax_strength_model_sql()`). It also gates `relationship_type` per the concept's taxonomy enabled features (mirroring HyperTaxonomy's own scoring), and combines rows sharing a `(post, term)` pair via noisy-OR (`1 − Π(1 − strength)`, regardless of `source_term` or `relationship_type`) before summing across terms — matching HyperTaxonomy's term-strength scorers exactly: a term reached by only one path is unaffected, while a term reached by several distinct source terms scores higher without the combined value ever reaching the ceiling a single direct row can hit.

Collections exist only while HyperTaxonomy's `htax_group` taxonomy is registered (`taxonomy_exists( 'htax_group' )`); otherwise their URIs return 404. Collection membership (`WPSKOS_Builder::build_collection()`) is the other direct SQL exception: it queries the `wp_htax_term_relationships` table for `member_of` rows pointing at the group, since HyperTaxonomy exposes no public function for "all terms that declare membership in this group." Both direct queries are guarded with `SHOW TABLES LIKE` before running, so a HyperTaxonomy schema change degrades to an empty result (no relevance ordering / no Collection members) rather than a fatal error.

## Feature flags checked

| Flag | Effect when disabled |
|---|---|
| `redirects` | No `owl:deprecated` or `dct:isReplacedBy`; the document search doesn't count posts of terms that redirect to the concept |
| `term_relationships` | The document search doesn't count posts of included terms (`container` rows) |
| `group_assignment` | The taxonomy's terms are left out of Collections |

## Cache

Concept and scheme documents are cached as WordPress transients for one day:

| Key pattern | Content |
|---|---|
| `wpskos_cpt_{generation}_{term_id}` | Concept JSON-LD |
| `wpskos_sch_{generation}_{md5(taxonomy)}` | ConceptScheme JSON-LD |

There is one cached document per concept: hidden linked terms are left out of `skos:narrower`, `skos:related` and the other relationships for every viewer, so every viewer gets the same document.

A [concept document](concept-uris.html#concept-document) also holds its neighbors' URIs and visibility, so one term's change can affect many documents. Instead of working out which, any relevant change moves to a new generation (the `wpskos_cache_generation` option), which retires every cached document:

| Hook | Fired by |
|---|---|
| `saved_term`, `delete_term` | WordPress core |
| `update_option_wpskos_settings` | WordPress core, when WP-SKOS settings are saved |
| `htax_includes_changed`, `htax_containers_changed` | HyperTaxonomy |
| `htax_excludes_changed`, `htax_included_groups_changed`, `htax_container_groups_changed`, `htax_custom_inclusions_changed` | HyperTaxonomy (other changes to a term's inclusions and containers) |
| `htax_term_groups_changed` | HyperTaxonomy (Term Group membership, which changes inclusions that come through groups) |
| `htax_relationship_saved`, `htax_relationship_deleted` | HyperTaxonomy |
| `htax_redirect_changed`, `htax_redirect_removed` | HyperTaxonomy |
| `htax_after_merge_terms` | HyperTaxonomy, once a merge is committed (its source terms are deleted inside a database transaction) |
| `htax_term_visibility_changed` | HyperTaxonomy |
| `htax_term_uris_changed` | HyperTaxonomy (relayed from TermConnect) |
| `htax_term_locations_changed` | HyperTaxonomy (relayed from As the Crow Flies) |
| `update_option_htax_settings` | WordPress, when HyperTaxonomy's settings are saved (its feature flags, such as Group Assignment) |

Anything else is picked up when the cache expires.

WP-SKOS does not depend on TermConnect or As the Crow Flies directly. HyperTaxonomy listens for `tconn_term_uris_changed` and `atcf_term_location_changed` and [re-fires them](https://hypertaxonomy.org/hypertaxonomy/developer-reference/actions-filters.html#external-uris-or-locations-changed) under its own namespace so downstream plugins only need to depend on HyperTaxonomy.

All transients, the `wpskos_settings` option and the `wpskos_cache_generation` option are deleted when the plugin is uninstalled via the WordPress Plugins screen.

For multilingual labels, which come from Polylang or WPML rather than HyperTaxonomy, see [Concepts & Data Model](../user-guide/concepts.html#multilingual-labels).
