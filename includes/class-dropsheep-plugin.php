<?php
/**
 * Arranque, definições globais e instalação.
 *
 * As definições de cada fornecedor (URLs, acessos, mapeamento de colunas) ficam na tabela
 * {prefix}dropsheep_suppliers (ver Ship_Sheep_Suppliers). Aqui ficam só as regras gerais da loja.
 */

defined( 'ABSPATH' ) || exit;

final class Ship_Sheep_Plugin {

	const OPT        = 'dropsheep_settings';
	const DB_VERSION = '1';
	const CAP        = 'manage_woocommerce';

	/** @var array|null */
	private static $settings = null;

	/**
	 * Valores por omissão das definições gerais.
	 */
	public static function defaults() {
		return array(
			'notify_email'       => get_option( 'admin_email' ),
			'uninstall_delete'   => 0,          // Apagar os dados do plugin ao desinstalar.

			// Catálogo.
			'catalog_enabled'    => 1,
			'catalog_hour'       => 7,

			// Criação de produtos.
			'create_status'      => 'publish',  // draft | pending | publish.
			'create_images'      => 5,
			'create_default_cat' => 0,
			'create_size_attr'   => 'global',   // global | local.
			'size_attr_name'     => 'Tamanho',
			'create_brand'       => 1,
			'create_batch'       => 4,
			'create_sku'         => 'prefixed', // prefixed ({prefixo}{id}) | id | ref.

			// Stock.
			'stock_enabled'      => 0,
			'stock_offset'       => 0,
			'stock_missing'      => 'outofstock', // outofstock | ignore.
			'stock_force_manage' => 1,
			'combo_stock'        => 'max',      // max | sum | ignore.
			'combo_price'        => 'max',      // max | min.

			// Preços.
			'price_enabled'      => 0,
			'price_hour'         => 7,
			'markup'             => 100,
			'markup_fixed'       => 0,
			'store_tax'          => 23,          // IVA da loja (%), usado quando o fornecedor não tem tabela própria.
			'rounding'           => '90',
			'sale_policy'        => 'clear_if_higher',

			'wizard_done'        => 0,
		);
	}

	/**
	 * Opções que só o Dropsheep Pro usa. A Lite não as lê nem as grava, para que, se o cliente
	 * já usou a Pro, os valores dele fiquem intactos na base de dados.
	 */
	public static function pro_keys() {
		return array_flip( array( 'multi_ean', 'multi_mode', 'multi_stock', 'stock_interval', 'price_mode', 'adjust_pct', 'min_margin_enabled', 'min_margin', 'cat_rules', 'price_guard_pct', 'price_guard_delta' ) );
	}

	public static function settings() {
		if ( null === self::$settings ) {
			$saved          = get_option( self::OPT, array() );
			self::$settings = wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
		}
		return self::$settings;
	}

	public static function get( $key ) {
		$s = self::settings();
		return isset( $s[ $key ] ) ? $s[ $key ] : null;
	}

	public static function update( array $values ) {
		$saved = get_option( self::OPT, array() );
		$saved = array_merge( is_array( $saved ) ? $saved : array(), array_diff_key( $values, self::pro_keys() ) );
		update_option( self::OPT, $saved, false );
		self::$settings = null;
	}

	public static function init() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				function () {
					echo '<div class="notice notice-error"><p><strong>Ship Sheep</strong> ' . esc_html__( 'needs WooCommerce to be active.', 'ship-sheep-supplier-feed-sync' ) . '</p></div>';
				}
			);
			return;
		}

		if ( get_option( 'dropsheep_db_version' ) !== self::DB_VERSION ) {
			self::create_tables();
		}

		Ship_Sheep_Scheduler::init();
		Ship_Sheep_Product_Meta::init();
		Ship_Sheep_Catalog::init();
		Ship_Sheep_REST::init();
		Ship_Sheep_Creator::init();

		if ( is_admin() ) {
			Ship_Sheep_Admin::init();
			Ship_Sheep_Admin_Suppliers::init();
			Ship_Sheep_Wizard::init();
			Ship_Sheep_Catalog_Admin::init();
		}
	}

	public static function activate() {
		self::create_tables();
		self::ensure_dir();
		if ( false === get_option( self::OPT ) ) {
			add_option( self::OPT, self::defaults(), '', false );
		}
		// Abre o assistente na primeira ativação.
		if ( ! self::get( 'wizard_done' ) ) {
			set_transient( 'dropsheep_wizard_redirect', 1, 60 );
		}
	}

	public static function deactivate() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), SHIP_SHEEP_GROUP );
		}
		foreach ( array( 'stock', 'price', 'create', 'catalog' ) as $l ) {
			delete_transient( 'dropsheep_lock_' . $l );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Tabelas                                                             */
	/* ------------------------------------------------------------------ */

	public static function table( $name = 'log' ) {
		global $wpdb;
		return $wpdb->prefix . 'dropsheep_' . $name;
	}

	public static function create_tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();

		dbDelta(
			'CREATE TABLE ' . self::table( 'log' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			run_id varchar(48) NOT NULL,
			created datetime NOT NULL,
			supplier_id int(10) unsigned NOT NULL DEFAULT 0,
			product_id bigint(20) unsigned NOT NULL DEFAULT 0,
			sku varchar(100) NOT NULL DEFAULT '',
			field varchar(20) NOT NULL DEFAULT '',
			old_value varchar(64) NOT NULL DEFAULT '',
			new_value varchar(64) NOT NULL DEFAULT '',
			note varchar(255) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY run_id (run_id),
			KEY created (created)
			) {$charset};"
		);

		Ship_Sheep_Suppliers::create_table();
		Ship_Sheep_Catalog::create_table();
		update_option( 'dropsheep_db_version', self::DB_VERSION, false );
	}

	/* ------------------------------------------------------------------ */
	/* Ficheiros                                                           */
	/* ------------------------------------------------------------------ */

	/**
	 * Pasta protegida em uploads para feeds e ficheiros temporários.
	 */
	public static function ensure_dir() {
		static $dir = null;
		if ( null !== $dir ) {
			return $dir;
		}
		// uploads/ship-sheep-supplier-feed-sync/{long random key}/: the key is created once per site, so file names
		// cannot be guessed, and the folder also denies direct access.
		$key = (string) get_option( 'dropsheep_storage_key', '' );
		if ( ! preg_match( '/^[a-z0-9]{32}$/', $key ) ) {
			$key = strtolower( wp_generate_password( 32, false, false ) );
			update_option( 'dropsheep_storage_key', $key, false );
		}
		$base = self::base_dir();
		$dir  = $base . '/' . $key;
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		$fs = self::fs();
		foreach ( array( $base, $dir ) as $d ) {
			if ( ! $fs->exists( $d . '/index.php' ) ) {
				$fs->put_contents( $d . '/index.php', "<?php // Silence is golden.\n", self::file_mode() );
			}
			if ( ! $fs->exists( $d . '/.htaccess' ) ) {
				$fs->put_contents( $d . '/.htaccess', "Require all denied\nDeny from all\n", self::file_mode() );
			}
		}
		return $dir;
	}

	/**
	 * Folder of the plugin in uploads (resolved at runtime).
	 */
	public static function base_dir() {
		$up = wp_upload_dir( null, false );
		return trailingslashit( $up['basedir'] ) . 'ship-sheep-supplier-feed-sync';
	}

	/**
	 * Direct access to the disk through the WordPress filesystem API (only used inside the uploads folder).
	 *
	 * @return WP_Filesystem_Direct
	 */
	public static function fs() {
		static $fs = null;
		if ( null === $fs ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
			$fs = new WP_Filesystem_Direct( null );
		}
		return $fs;
	}

	private static function file_mode() {
		return defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644;
	}

	/**
	 * Writes a JSON file in the plugin's private folder.
	 */
	public static function write_json( $file, $data ) {
		return self::fs()->put_contents( $file, (string) wp_json_encode( $data ), self::file_mode() );
	}

	/**
	 * Reads a JSON file from the plugin's private folder.
	 *
	 * @return mixed|null
	 */
	public static function read_json( $file ) {
		$fs = self::fs();
		if ( ! $fs->exists( $file ) ) {
			return null;
		}
		return json_decode( (string) $fs->get_contents( $file ), true );
	}

	public static function notify( $subject, $message ) {
		$to = self::get( 'notify_email' );
		if ( $to && is_email( $to ) ) {
			wp_mail( $to, '[Ship Sheep] ' . $subject, $message . "\n\n" . admin_url( 'admin.php?page=dropsheep&tab=registo' ) );
		}
	}

	/**
	 * Converte "49,95", "16.43", "1.234,56" ou "1,234.56" em float.
	 */
	public static function num( $v ) {
		// Só algarismos, separadores e sinal: «12,99 €», «12.99 EUR» e «EUR 12.99» dão 12.99.
		$v = preg_replace( '/[^0-9,.\-]/', '', trim( (string) $v ) );
		if ( '' === $v ) {
			return 0.0;
		}
		$c = strrpos( $v, ',' );
		$d = strrpos( $v, '.' );
		if ( false !== $c && false !== $d ) {
			// O último separador é o decimal.
			if ( $c > $d ) {
				$v = str_replace( '.', '', $v );
				$v = str_replace( ',', '.', $v );
			} else {
				$v = str_replace( ',', '', $v );
			}
		} elseif ( false !== $c ) {
			$v = str_replace( ',', '.', $v );
		}
		return (float) $v;
	}

	/**
	 * Hora local do site → expressão cron em UTC para o Action Scheduler.
	 */
	public static function utc_hour( $local ) {
		$offset = (int) round( wp_timezone()->getOffset( new DateTime( 'now', new DateTimeZone( 'UTC' ) ) ) / HOUR_IN_SECONDS );
		return ( ( (int) $local - $offset ) % 24 + 24 ) % 24;
	}
}
