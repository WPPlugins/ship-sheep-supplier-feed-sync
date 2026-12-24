<?php
/**
 * API REST interna (dropsheep/v1), usada pelas páginas do backoffice.
 * Todas as rotas exigem a permissão manage_woocommerce.
 */

defined( 'ABSPATH' ) || exit;

final class Ship_Sheep_REST {

	const NS = 'dropsheep/v1';

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function can() {
		return current_user_can( Ship_Sheep_Plugin::CAP );
	}

	/**
	 * Adds a sanitize callback to every text argument (strings, lists of strings and objects).
	 */
	private static function with_sanitizers( array $args ) {
		foreach ( $args as $k => $a ) {
			if ( isset( $a['sanitize_callback'] ) || ! isset( $a['type'] ) ) {
				continue;
			}
			if ( 'string' === $a['type'] ) {
				$args[ $k ]['sanitize_callback'] = 'sanitize_text_field';
			} elseif ( 'array' === $a['type'] && 'string' === ( $a['items']['type'] ?? '' ) ) {
				$args[ $k ]['sanitize_callback'] = array( __CLASS__, 'sanitize_strings' );
			} elseif ( 'object' === $a['type'] ) {
				$args[ $k ]['sanitize_callback'] = array( __CLASS__, 'sanitize_object' );
			}
		}
		return $args;
	}

	public static function sanitize_strings( $value ) {
		return array_values( array_map( 'sanitize_text_field', array_filter( (array) $value, 'is_scalar' ) ) );
	}

	public static function sanitize_object( $value ) {
		return is_array( $value ) ? map_deep( $value, 'sanitize_text_field' ) : array();
	}

	private static function route( $path, $methods, $cb, array $args = array() ) {
		$args = self::with_sanitizers( $args );
		register_rest_route(
			self::NS,
			$path,
			array(
				'methods'             => $methods,
				'permission_callback' => array( __CLASS__, 'can' ),
				'callback'            => array( __CLASS__, $cb ),
				'args'                => $args,
			)
		);
	}

	public static function routes() {
		$strings = array(
			'type'    => 'array',
			'items'   => array( 'type' => 'string' ),
			'default' => array(),
		);
		self::route(
			'/catalog',
			'GET',
			'list_items',
			array(
				's'         => array( 'type' => 'string', 'default' => '' ),
				'supplier'  => array( 'type' => 'array', 'items' => array( 'type' => 'integer' ), 'default' => array() ),
				'brand'     => $strings,
				'cat'       => $strings,
				'stock'     => array( 'type' => 'boolean', 'default' => false ),
				'group'     => array( 'type' => 'boolean', 'default' => true ),
				'store'     => array( 'type' => 'string', 'enum' => array( 'all', 'new', 'existing' ), 'default' => 'all' ),
				'price_min' => array( 'type' => 'string', 'default' => '' ),
				'price_max' => array( 'type' => 'string', 'default' => '' ),
				'sort'      => array( 'type' => 'string', 'default' => 'new' ),
				'page'      => array( 'type' => 'integer', 'default' => 1, 'minimum' => 1 ),
				'per_page'  => array( 'type' => 'integer', 'default' => 48, 'minimum' => 1, 'maximum' => 200 ),
			)
		);
		self::route( '/catalog/item', 'GET', 'get_item', array( 'uid' => array( 'type' => 'string', 'required' => true ) ) );
		self::route( '/catalog/items', 'POST', 'get_many', array( 'uids' => array_merge( $strings, array( 'required' => true ) ) ) );
		self::route( '/catalog/import', 'GET', 'import_status' );
		self::route( '/catalog/import', 'POST', 'import_start', array( 'supplier' => array( 'type' => 'integer', 'default' => 0 ) ) );

		self::route( '/create/prepare', 'POST', 'create_prepare', array( 'uids' => array_merge( $strings, array( 'required' => true ) ) ) );
		self::route(
			'/create',
			'POST',
			'create_start',
			array(
				'uids' => array_merge( $strings, array( 'required' => true ) ),
				'map'  => array( 'type' => 'object', 'default' => array() ),
			)
		);
		self::route( '/create/run/(?P<id>[A-Za-z0-9\-]+)', 'GET', 'create_progress' );

		self::route(
			'/suppliers/inspect',
			'POST',
			'supplier_inspect',
			array(
				'supplier' => array( 'type' => 'integer', 'default' => 0 ),
				'feed'     => array( 'type' => 'string', 'enum' => array( 'products', 'stock', 'categories' ), 'default' => 'products' ),
				'config'   => array( 'type' => 'object', 'default' => array() ),
			)
		);
	}

	/* ------------------------------------------------------------------ */
	/* Catálogo                                                            */
	/* ------------------------------------------------------------------ */

	public static function list_items( WP_REST_Request $req ) {
		return rest_ensure_response(
			Ship_Sheep_Catalog::query(
				array(
					's'         => $req['s'],
					'supplier'  => $req['supplier'],
					'brand'     => $req['brand'],
					'cat'       => $req['cat'],
					'stock'     => $req['stock'],
					'group'     => $req['group'],
					'store'     => $req['store'],
					'price_min' => $req['price_min'],
					'price_max' => $req['price_max'],
					'sort'      => array_key_exists( $req['sort'], Ship_Sheep_Catalog::sorts() ) ? $req['sort'] : 'new',
					'page'      => $req['page'],
					'per_page'  => $req['per_page'],
				)
			)
		);
	}

	public static function get_item( WP_REST_Request $req ) {
		$item = Ship_Sheep_Catalog::get( (string) $req['uid'] );
		if ( ! $item ) {
			return new WP_Error( 'dropsheep_not_found', __( 'Product not found in the catalog.', 'ship-sheep-supplier-feed-sync' ), array( 'status' => 404 ) );
		}
		return rest_ensure_response( $item );
	}

	public static function get_many( WP_REST_Request $req ) {
		global $wpdb;
		$uids = Ship_Sheep_Creator::sanitize_uids( (array) $req['uids'] );
		if ( ! $uids ) {
			return rest_ensure_response( array() );
		}
		$store = Ship_Sheep_Catalog::store_map();
		$in    = implode( ',', array_map( function ( $u ) use ( $wpdb ) { return $wpdb->prepare( '%s', $u ); }, $uids ) );
		$rows  = $wpdb->get_results( 'SELECT uid,supplier_id,pid,name,brand,image,combos,stock FROM ' . Ship_Sheep_Catalog::table() . " WHERE uid IN ({$in})", ARRAY_A ); // phpcs:ignore WordPress.DB -- plugin table, values prepared.
		$out   = array();
		foreach ( $rows as $r ) {
			$s     = Ship_Sheep_Suppliers::get( $r['supplier_id'] );
			$out[] = array(
				'uid'      => $r['uid'],
				'pid'      => $r['pid'],
				'sname'    => $s ? $s['name'] : '',
				'name'     => $r['name'],
				'brand'    => $r['brand'],
				'thumb'    => Ship_Sheep_Catalog::image_size( $r['image'], 'small_default', $s ),
				'combos'   => (int) $r['combos'],
				'stock'    => (int) $r['stock'],
				'in_store' => $store[ $r['uid'] ] ?? 0,
			);
		}
		return rest_ensure_response( $out );
	}

	public static function import_status() {
		return rest_ensure_response( array_values( Ship_Sheep_Catalog::meta() ) );
	}

	public static function import_start( WP_REST_Request $req ) {
		$r = Ship_Sheep_Catalog::queue_import( (int) $req['supplier'] );
		if ( is_wp_error( $r ) ) {
			return new WP_Error( $r->get_error_code(), $r->get_error_message(), array( 'status' => 409 ) );
		}
		return rest_ensure_response( array_values( Ship_Sheep_Catalog::meta() ) );
	}

	/* ------------------------------------------------------------------ */
	/* Criação                                                             */
	/* ------------------------------------------------------------------ */

	public static function create_prepare( WP_REST_Request $req ) {
		return rest_ensure_response( Ship_Sheep_Creator::prepare( (array) $req['uids'] ) );
	}

	public static function create_start( WP_REST_Request $req ) {
		$map = (array) $req['map'];
		if ( $map ) {
			// Chaves «sid:categoria».
			$by = array();
			foreach ( $map as $k => $v ) {
				$p = strpos( (string) $k, ':' );
				if ( false === $p ) {
					continue;
				}
				$by[ (int) substr( $k, 0, $p ) ][ substr( $k, $p + 1 ) ] = 'new' === $v ? 'new' : ( '' === $v || null === $v ? '' : (int) $v );
			}
			foreach ( $by as $sid => $m ) {
				Ship_Sheep_Creator::save_map( $sid, $m );
			}
		}
		$r = Ship_Sheep_Creator::start( (array) $req['uids'] );
		if ( is_wp_error( $r ) ) {
			return new WP_Error( $r->get_error_code(), $r->get_error_message(), array( 'status' => 409 ) );
		}
		return rest_ensure_response( $r );
	}

	public static function create_progress( WP_REST_Request $req ) {
		$r = Ship_Sheep_Creator::progress( sanitize_text_field( $req['id'] ) );
		if ( ! $r ) {
			return new WP_Error( 'dropsheep_not_found', __( 'Run not found.', 'ship-sheep-supplier-feed-sync' ), array( 'status' => 404 ) );
		}
		return rest_ensure_response( $r );
	}

	/* ------------------------------------------------------------------ */
	/* Teste de ligação ao fornecedor                                      */
	/* ------------------------------------------------------------------ */

	/**
	 * Descarrega o feed com a configuração do formulário (ainda por gravar) e devolve as colunas,
	 * alguns registos em bruto e os mesmos registos já mapeados.
	 */
	public static function supplier_inspect( WP_REST_Request $req ) {
		$sid   = (int) $req['supplier'];
		$feed  = (string) $req['feed'];
		$saved = $sid ? Ship_Sheep_Suppliers::get( $sid ) : null;
		$in    = Ship_Sheep_Admin_Suppliers::sanitize( (array) $req['config'], $saved );
		$cfg   = $in['feeds'][ $feed ];
		if ( '' === trim( (string) $cfg['url'] ) ) {
			return new WP_Error( 'dropsheep_no_url', __( 'Enter the URL first.', 'ship-sheep-supplier-feed-sync' ), array( 'status' => 400 ) );
		}
		$r = Ship_Sheep_Source::inspect( $cfg, $sid ? $sid : 0, $feed );
		if ( is_wp_error( $r ) ) {
			return new WP_Error( $r->get_error_code(), $r->get_error_message(), array( 'status' => 400 ) );
		}
		if ( 'xml' === $cfg['source'] && $r['item'] ) {
			$cfg['xml_item'] = $r['item'];
		}

		$mapped = array();
		$sup    = array_merge( $in, array( 'id' => $sid ) );
		foreach ( $r['records'] as $rec ) {
			if ( 'stock' === $feed ) {
				$m = Ship_Sheep_Mapper::stock_row( $rec, $cfg, $sup );
			} elseif ( 'categories' === $feed ) {
				$m = Ship_Sheep_Mapper::category_row( $rec, $cfg );
			} else {
				$m = Ship_Sheep_Mapper::product( $rec, $cfg, $sup );
				if ( $m ) {
					$m['desc']   = mb_substr( wp_strip_all_tags( $m['desc'] ), 0, 120 );
					$m['short']  = mb_substr( wp_strip_all_tags( $m['short'] ), 0, 80 );
					$m['images'] = array_slice( $m['images'], 0, 2 );
					$m['price']  = null;
					$calc        = Ship_Sheep_Pricing::calculate( array( 'c' => $m['cost'], 'p' => $m['rrp'], 't' => $m['tax'] ), 0, $sup );
					$m['price']  = $calc ? $calc['gross'] : null;
				}
			}
			$mapped[] = $m;
		}

		// Sugestão automática de colunas pelos nomes mais comuns.
		$guess = Ship_Sheep_Admin_Suppliers::guess_map( array_keys( $r['columns'] ), $feed );

		return rest_ensure_response(
			array(
				'count'   => $r['count'],
				'more'    => $r['more'],
				'item'    => $r['item'],
				'columns' => $r['columns'],
				'mapped'  => $mapped,
				'guess'   => $guess,
			)
		);
	}
}
