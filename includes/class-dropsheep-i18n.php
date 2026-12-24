<?php
/**
 * Idioma do plugin.
 *
 * Strings are written in English (en_US). Other languages come from the translate.wordpress.org language
 * packs (wp-content/languages/plugins/ship-sheep-supplier-feed-sync-{locale}.mo); no translation files ship with the plugin.
 * By default the plugin follows the WordPress profile language; each user can pick another installed
 * language in the plugin header.
 */

defined( 'ABSPATH' ) || exit;

class Ship_Sheep_I18n {

	const DOMAIN = 'ship-sheep-supplier-feed-sync';
	const META   = 'dropsheep_ui_lang';

	/** Locale efetivamente carregado. */
	private static $locale = null;

	public static function init() {
		self::load();
		add_action( 'admin_post_dropsheep_ui_lang', array( __CLASS__, 'save_choice' ) );
		// Se o WordPress mudar de locale (ex.: emails noutra língua), volta a carregar.
		add_action( 'change_locale', array( __CLASS__, 'load' ), 1 );
	}

	/**
	 * Línguas incluídas, com o nome na própria língua.
	 */
	public static function languages() {
		return array(
			'pt_PT' => 'Português',
			'en_US' => 'English',
			'es_ES' => 'Español',
			'fr_FR' => 'Français',
			'de_DE' => 'Deutsch',
			'it_IT' => 'Italiano',
			'nl_NL' => 'Nederlands',
			'pl_PL' => 'Polski',
		);
	}

	/**
	 * Escolha guardada do utilizador atual ('' = automático).
	 */
	public static function choice() {
		$uid = function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0;
		$c   = $uid ? (string) get_user_meta( $uid, self::META, true ) : '';
		return isset( self::languages()[ $c ] ) ? $c : '';
	}

	/**
	 * Converte um locale do WordPress na língua do Dropsheep mais próxima.
	 */
	public static function match( $wp_locale ) {
		$lang = strtolower( substr( (string) $wp_locale, 0, 2 ) );
		foreach ( array_keys( self::languages() ) as $l ) {
			if ( substr( $l, 0, 2 ) === $lang ) {
				return $l;
			}
		}
		return 'en_US';
	}

	public static function locale() {
		if ( null !== self::$locale ) {
			return self::$locale;
		}
		$c = self::choice();
		if ( '' === $c ) {
			$c = self::match( function_exists( 'determine_locale' ) ? determine_locale() : get_locale() );
		}
		return $c;
	}

	/**
	 * Formato BCP 47 (para o Intl do JavaScript e o atributo lang).
	 */
	public static function bcp47() {
		return str_replace( '_', '-', self::locale() );
	}

	public static function load() {
		$loc          = self::locale();
		self::$locale = $loc;
		unload_textdomain( self::DOMAIN );
		if ( 'en_US' === $loc ) {
			return; // Língua de origem.
		}
		// Os ficheiros são registados no locale ativo do WordPress (e não no do
		// Dropsheep), porque é nesse que o WordPress procura as traduções.
		$wp_loc = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
		// Language packs from translate.wordpress.org (wp-content/languages/plugins/).
		load_textdomain( self::DOMAIN, WP_LANG_DIR . '/plugins/' . self::DOMAIN . '-' . $loc . '.mo', $wp_loc );
	}

	/**
	 * Escolha no cabeçalho do plugin.
	 */
	/**
	 * Languages that can be chosen: English plus those with an installed language pack.
	 */
	public static function available() {
		$out = array();
		foreach ( self::languages() as $l => $name ) {
			$mo = WP_LANG_DIR . '/plugins/' . self::DOMAIN . '-' . $l . '.mo';
			if ( 'en_US' === $l || is_readable( $mo ) || is_readable( substr( $mo, 0, -3 ) . '.l10n.php' ) ) {
				$out[ $l ] = $name;
			}
		}
		return $out;
	}

	public static function switcher() {
		$avail = self::available();
		if ( count( $avail ) < 2 ) {
			return '';
		}
		$cur  = self::choice();
		$auto = self::languages()[ self::match( function_exists( 'determine_locale' ) ? determine_locale() : get_locale() ) ];
		$h    = '<form class="dropsheep-lang" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$h   .= wp_nonce_field( 'dropsheep_ui_lang', '_wpnonce', true, false );
		$h   .= '<input type="hidden" name="action" value="dropsheep_ui_lang">';
		$h   .= '<span class="dashicons dashicons-translation" aria-hidden="true"></span>';
		$h   .= '<select name="lang" aria-label="' . esc_attr__( 'Plugin language', 'ship-sheep-supplier-feed-sync' ) . '" class="dropsheep-lang-select">';
		/* translators: %s: name of the language that follows the WordPress profile. */
		$h .= '<option value="">' . esc_html( sprintf( __( 'Automatic (%s)', 'ship-sheep-supplier-feed-sync' ), $auto ) ) . '</option>';
		foreach ( $avail as $l => $name ) {
			$h .= '<option value="' . esc_attr( $l ) . '" lang="' . esc_attr( str_replace( '_', '-', $l ) ) . '"' . selected( $cur, $l, false ) . '>' . esc_html( $name ) . '</option>';
		}
		$h .= '</select><noscript><button class="button button-small">OK</button></noscript></form>';
		return $h;
	}

	public static function save_choice() {
		check_admin_referer( 'dropsheep_ui_lang' );
		if ( ! current_user_can( Ship_Sheep_Plugin::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'ship-sheep-supplier-feed-sync' ) );
		}
		$l = isset( $_POST['lang'] ) ? sanitize_text_field( wp_unslash( $_POST['lang'] ) ) : '';
		if ( '' === $l || ! isset( self::languages()[ $l ] ) ) {
			delete_user_meta( get_current_user_id(), self::META );
		} else {
			update_user_meta( get_current_user_id(), self::META, $l );
		}
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=dropsheep' ) );
		exit;
	}

	/**
	 * Traduções dos textos do JavaScript (só os que mudam).
	 */
	public static function js() {
		if ( 'en_US' === self::locale() ) {
			return new stdClass();
		}
		$strings = include SHIP_SHEEP_DIR . 'includes/i18n-js.php';
		$out     = array();
		foreach ( (array) $strings as $s ) {
			$t = translate( $s, self::DOMAIN ); // phpcs:ignore WordPress.WP.I18n
			if ( $t !== $s ) {
				$out[ $s ] = $t;
			}
		}
		return $out ? $out : new stdClass();
	}
}
