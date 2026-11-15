<?php
/**
 * Admin settings page.
 *
 * @package WP_SKOS
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin settings page.
 *
 * @since 1.0.0
 */
class WPSKOS_Settings {

	const OPTION = 'wpskos_settings';

	/**
	 * Hook the settings page and its settings.
	 *
	 * @since 1.0.0
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_head-settings_page_wp-skos', array( __CLASS__, 'justify_help_text' ) );
	}

	/**
	 * Justify the help text on the settings page, such as the paragraphs above tables and
	 * forms, without splitting words. Field descriptions in table cells, and notices, are
	 * left as they are.
	 *
	 * @since 1.0.0
	 */
	public static function justify_help_text(): void {
		wp_register_style( 'wpskos-admin-help-text', false, array(), WPSKOS_VERSION );
		wp_add_inline_style( 'wpskos-admin-help-text', '.wrap p:not(td p):not(th p):not(.notice p), .wrap p:has(+ table) { text-align: justify; hyphens: none; }' );
		wp_print_styles( 'wpskos-admin-help-text' );
	}

	/**
	 * Add Settings → WP-SKOS.
	 *
	 * @since 1.0.0
	 */
	public static function add_menu(): void {
		add_options_page(
			__( 'WP-SKOS', 'wp-skos' ),
			__( 'WP-SKOS', 'wp-skos' ),
			'manage_options',
			'wp-skos',
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Register the settings and their fields.
	 *
	 * @since 1.0.0
	 */
	public static function register_settings(): void {
		register_setting( 'wpskos', self::OPTION, array( __CLASS__, 'sanitize' ) );
		add_settings_section( 'wpskos_main', '', '__return_null', 'wp-skos' );

		add_settings_field(
			'enabled_taxonomies',
			__( 'Enabled taxonomies', 'wp-skos' ),
			array( __CLASS__, 'field_enabled_taxonomies' ),
			'wp-skos',
			'wpskos_main'
		);

		add_settings_field(
			'default_language',
			__( 'Default language tag', 'wp-skos' ),
			array( __CLASS__, 'field_default_language' ),
			'wp-skos',
			'wpskos_main'
		);
	}

	/**
	 * Render the enabled taxonomies checkboxes.
	 *
	 * @since 1.0.0
	 */
	public static function field_enabled_taxonomies(): void {
		$enabled = self::get_enabled_taxonomies();
		$all     = get_taxonomies( array(
			'public' => true,
			'show_ui' => true,
		), 'objects' );
		foreach ( $all as $taxonomy ) {
			$checked = in_array( $taxonomy->name, $enabled, true );
			printf(
				'<label><input type="checkbox" name="%s[enabled_taxonomies][]" value="%s"%s> %s <code>(%s)</code></label><br>',
				esc_attr( self::OPTION ),
				esc_attr( $taxonomy->name ),
				checked( $checked, true, false ),
				esc_html( $taxonomy->label ),
				esc_html( $taxonomy->name )
			);
		}
		echo '<p class="description">' . esc_html__( 'Only enabled taxonomies are exposed via the Skosmos API and concept URIs.', 'wp-skos' ) . '</p>';
	}

	/**
	 * Render the default language field.
	 *
	 * @since 1.0.0
	 */
	public static function field_default_language(): void {
		$lang = self::get_default_language();
		printf(
			'<input type="text" name="%s[default_language]" value="%s" size="6">',
			esc_attr( self::OPTION ),
			esc_attr( $lang )
		);
		echo '<p class="description">' . wp_kses(
			__( 'BCP 47 language tag for terms with no language of their own, and for vocabulary titles (e.g. <code>en</code>, <code>fr</code>).', 'wp-skos' ),
			array( 'code' => array() )
		) . '</p>';
	}

	/**
	 * Render the settings page.
	 *
	 * @since 1.0.0
	 */
	public static function render_page(): void {
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'WP-SKOS Settings', 'wp-skos' ); ?></h1>
			<form method="post" action="options.php">
				<?php
				settings_fields( 'wpskos' );
				do_settings_sections( 'wp-skos' );
				submit_button();
				?>
			</form>
		</div>
		<?php
	}

	/**
	 * Sanitize the saved settings.
	 *
	 * @since 1.0.0
	 * @param mixed $raw Submitted settings.
	 */
	public static function sanitize( $raw ): array {
		$raw = is_array( $raw ) ? $raw : array();
		$out = array();

		$out['enabled_taxonomies'] = array();
		if ( ! empty( $raw['enabled_taxonomies'] ) && is_array( $raw['enabled_taxonomies'] ) ) {
			// Only the taxonomies the settings page offers: public ones with an admin UI.
			$offered = get_taxonomies( array(
				'public'  => true,
				'show_ui' => true,
			) );
			foreach ( $raw['enabled_taxonomies'] as $slug ) {
				$slug = is_string( $slug ) ? sanitize_key( $slug ) : '';
				if ( isset( $offered[ $slug ] ) ) {
					$out['enabled_taxonomies'][] = $slug;
				}
			}
		}

		// A BCP 47 language tag such as en, de-CH or zh-Hant: it becomes @language in JSON-LD.
		$out['default_language'] = 'en';
		if ( ! empty( $raw['default_language'] ) ) {
			$language = sanitize_text_field( $raw['default_language'] );
			if ( preg_match( '/^[a-zA-Z]{2,3}(-[a-zA-Z0-9]{2,8})*$/', $language ) ) {
				$out['default_language'] = $language;
			} else {
				$out['default_language'] = self::get_default_language();
				add_settings_error(
					'wpskos_settings',
					'wpskos_default_language',
					/* translators: %s: the language tag that was entered */
					sprintf( __( '"%s" is not a language tag such as en or de-CH, so the default language was not changed.', 'wp-skos' ), $language )
				);
			}
		}

		return $out;
	}

	/**
	 * Taxonomies exposed as SKOS vocabularies.
	 *
	 * @since 1.0.0
	 */
	public static function get_enabled_taxonomies(): array {
		$opts = get_option( self::OPTION, array() );
		// Checked at use, not only at save: a taxonomy can be unregistered or made private
		// after it was enabled, and is then no longer exposed.
		return array_values( array_filter(
			(array) ( $opts['enabled_taxonomies'] ?? array() ),
			static function ( $taxonomy ): bool {
				$object = is_string( $taxonomy ) ? get_taxonomy( $taxonomy ) : false;
				return $object && $object->public;
			}
		) );
	}

	/**
	 * Language tag for labels when no multilingual plugin is active.
	 *
	 * @since 1.0.0
	 */
	public static function get_default_language(): string {
		$opts = get_option( self::OPTION, array() );
		return (string) ( $opts['default_language'] ?? 'en' );
	}

	/**
	 * Whether a taxonomy is exposed as a SKOS vocabulary.
	 *
	 * @since 1.0.0
	 * @param string $taxonomy Taxonomy slug.
	 */
	public static function is_taxonomy_enabled( string $taxonomy ): bool {
		return in_array( $taxonomy, self::get_enabled_taxonomies(), true );
	}
}
