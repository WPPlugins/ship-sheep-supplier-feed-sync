<?php
/**
 * Dropsheep → Catálogo.
 * A interface é uma aplicação em JavaScript (assets/catalog.js) que fala com a API dropsheep/v1.
 */

defined( 'ABSPATH' ) || exit;

final class Ship_Sheep_Catalog_Admin {

	const SLUG = 'dropsheep-catalog';

	/** @var string */
	private static $hook = '';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 56 ); // Depois do menu principal (55), senão a página fica sem permissão.
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	public static function menu() {
		self::$hook = add_submenu_page( Ship_Sheep_Admin::SLUG, __( 'Supplier catalog', 'ship-sheep-supplier-feed-sync' ), __( 'Catalog', 'ship-sheep-supplier-feed-sync' ), Ship_Sheep_Plugin::CAP, self::SLUG, array( __CLASS__, 'page' ) );
	}

	/**
	 * Junta as marcas de todos os fornecedores ativos.
	 */
	private static function brands( array $sids ) {
		$all = array();
		foreach ( $sids as $sid ) {
			$f = Ship_Sheep_Catalog::facets( $sid );
			foreach ( (array) ( $f['brands'] ?? array() ) as $name => $count ) {
				$name         = (string) $name;
				$all[ $name ] = ( $all[ $name ] ?? 0 ) + (int) $count;
			}
		}
		uksort( $all, 'strnatcasecmp' );
		$out = array();
		foreach ( $all as $n => $c ) {
			$out[] = array(
				'n'     => $n,
				'count' => $c,
			);
		}
		return $out;
	}

	/**
	 * Uma árvore por fornecedor; os ids das categorias passam a «sid:id».
	 */
	private static function cats( array $sids ) {
		$prefix = function ( array $nodes, $sid ) use ( &$prefix ) {
			$out = array();
			foreach ( $nodes as $n ) {
				$out[] = array(
					'id'       => $sid . ':' . $n['id'],
					'n'        => (string) $n['n'],
					'count'    => (int) ( $n['count'] ?? 0 ),
					'children' => $prefix( (array) ( $n['children'] ?? array() ), $sid ),
				);
			}
			return $out;
		};
		$roots  = array();
		foreach ( $sids as $sid ) {
			$s = Ship_Sheep_Suppliers::get( $sid );
			$f = Ship_Sheep_Catalog::facets( $sid );
			if ( ! $s || empty( $f['cats'] ) ) {
				continue;
			}
			$roots[] = array(
				'id'       => 'sup:' . $sid,
				'n'        => $s['name'],
				'root'     => true,
				'color'    => $s['color'],
				'count'    => 0,
				'children' => $prefix( $f['cats'], $sid ),
			);
		}
		return $roots;
	}

	public static function assets( $hook ) {
		if ( $hook !== self::$hook ) {
			return;
		}
		$ver = SHIP_SHEEP_VERSION . '-' . filemtime( SHIP_SHEEP_DIR . 'assets/catalog.js' );
		wp_enqueue_style( 'dropsheep-catalog', SHIP_SHEEP_URL . 'assets/catalog.css', array(), $ver );
		wp_enqueue_script( 'dropsheep-catalog', SHIP_SHEEP_URL . 'assets/catalog.js', array(), $ver, true );

		$s         = Ship_Sheep_Plugin::settings();
		$suppliers = array();
		foreach ( Ship_Sheep_Suppliers::all() as $id => $sup ) {
			$suppliers[] = array(
				'id'      => (int) $id,
				'name'    => $sup['name'],
				'color'   => $sup['color'],
				'enabled' => (bool) $sup['enabled'],
			);
		}
		$sids = Ship_Sheep_Suppliers::enabled_ids();

		wp_localize_script(
			'dropsheep-catalog',
			'SHIP_SHEEP_CATALOG',
			array(
				'api'          => esc_url_raw( rest_url( Ship_Sheep_REST::NS . '/' ) ),
				'locale'       => Ship_Sheep_I18n::bcp47(),
				'i18n'         => Ship_Sheep_I18n::js(),
				'nonce'        => wp_create_nonce( 'wp_rest' ),
				'slug'         => self::SLUG,
				'currency'     => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'EUR',
				'suppliers'    => $suppliers,
				'meta'         => array_values( Ship_Sheep_Catalog::meta() ),
				'brands'       => self::brands( $sids ),
				'cats'         => self::cats( $sids ),
				'sorts'        => Ship_Sheep_Catalog::sorts(),
				'pricing'      => array(
					'mode'     => Ship_Sheep_Pricing::modes()['markup'],
					'rounding' => Ship_Sheep_Pricing::roundings()[ $s['rounding'] ] ?? $s['rounding'],
					'url'      => Ship_Sheep_Admin::url( 'precos' ),
				),
				'suppliersUrl' => Ship_Sheep_Admin::url( 'fornecedores' ),
				'createRun'    => Ship_Sheep_Creator::current_run(),
				'proUrl'       => Ship_Sheep_Admin::url( 'pro' ),
				'productsUrl'  => admin_url( 'edit.php?post_type=product&post_status=' . $s['create_status'] . '&orderby=date&order=desc' ),
			)
		);
	}

	public static function page() {
		if ( ! current_user_can( Ship_Sheep_Plugin::CAP ) ) {
			return;
		}
		echo '<div class="wrap dropsheep-wrap dropsheep-cat-wrap">';
		Ship_Sheep_Admin::brand(
			__( 'Supplier catalog', 'ship-sheep-supplier-feed-sync' ),
			'<a class="button" href="' . esc_url( Ship_Sheep_Admin::url( 'painel' ) ) . '"><span class="dashicons dashicons-dashboard" aria-hidden="true"></span>' . esc_html__( 'Dashboard', 'ship-sheep-supplier-feed-sync' ) . '</a>'
			. '<a class="button" href="' . esc_url( Ship_Sheep_Admin::url( 'fornecedores' ) ) . '"><span class="dashicons dashicons-groups" aria-hidden="true"></span>' . esc_html__( 'Suppliers', 'ship-sheep-supplier-feed-sync' ) . '</a>'
		);
		echo '<div id="dropsheep-catalog-app" class="dropsheep-cat"><p class="dropsheep-cat-boot">' . esc_html__( 'Loading the catalog…', 'ship-sheep-supplier-feed-sync' ) . '</p></div></div>';
	}
}
