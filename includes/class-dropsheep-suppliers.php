<?php
/**
 * Fornecedores: cada um tem os seus feeds (produtos, stock, categorias), acessos e mapeamento de campos.
 *
 * Guardados na tabela {prefix}dropsheep_suppliers, com a configuração em JSON. Nada é fixo no código:
 * os «presets» (Ship_Sheep_Presets) só pré-preenchem o formulário.
 */

defined( 'ABSPATH' ) || exit;

final class Ship_Sheep_Suppliers {

	/** @var array|null Cache dos fornecedores durante o pedido. */
	private static $cache = null;

	public static function table() {
		return Ship_Sheep_Plugin::table( 'suppliers' );
	}

	public static function create_table() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			'CREATE TABLE ' . self::table() . " (
			id int(10) unsigned NOT NULL AUTO_INCREMENT,
			name varchar(100) NOT NULL DEFAULT '',
			enabled tinyint(1) NOT NULL DEFAULT 1,
			priority smallint(5) NOT NULL DEFAULT 10,
			preset varchar(40) NOT NULL DEFAULT '',
			config longtext NOT NULL,
			created datetime NOT NULL,
			updated datetime NOT NULL,
			PRIMARY KEY  (id)
			) {$charset};"
		);
	}

	/* ------------------------------------------------------------------ */
	/* Estrutura                                                           */
	/* ------------------------------------------------------------------ */

	/**
	 * Campos de cada tipo de feed: chave => [rótulo, obrigatório, ajuda].
	 */
	public static function fields( $feed ) {
		switch ( $feed ) {
			case 'stock':
				return array(
					'id'         => array( __( 'Product ID', 'ship-sheep-supplier-feed-sync' ), true, __( 'Product identifier at the supplier (the same as in the product feed).', 'ship-sheep-supplier-feed-sync' ) ),
					'variant_id' => array( __( 'Variant ID', 'ship-sheep-supplier-feed-sync' ), false, __( 'Size/color identifier, if any. Empty or 0 = product without variants.', 'ship-sheep-supplier-feed-sync' ) ),
					'ref'        => array( __( 'Reference', 'ship-sheep-supplier-feed-sync' ), false, '' ),
					'ean'        => array( 'EAN', false, '' ),
					'stock'      => array( __( 'Stock', 'ship-sheep-supplier-feed-sync' ), true, __( 'Available quantity.', 'ship-sheep-supplier-feed-sync' ) ),
				);
			case 'categories':
				return array(
					'id'     => array( __( 'Category ID', 'ship-sheep-supplier-feed-sync' ), true, '' ),
					'parent' => array( __( 'Parent category ID', 'ship-sheep-supplier-feed-sync' ), false, '' ),
					'name'   => array( __( 'Name', 'ship-sheep-supplier-feed-sync' ), true, '' ),
				);
			default:
				return array(
					'id'            => array( __( 'Product ID', 'ship-sheep-supplier-feed-sync' ), true, __( 'Unique product identifier at the supplier.', 'ship-sheep-supplier-feed-sync' ) ),
					'variant_id'    => array( __( 'Variant ID', 'ship-sheep-supplier-feed-sync' ), false, __( 'For products with sizes/colors: one row per variant, with the same product ID.', 'ship-sheep-supplier-feed-sync' ) ),
					'variant_label' => array( __( 'Variant name', 'ship-sheep-supplier-feed-sync' ), false, __( 'E.g.: “Talla: M”. The text before “:” is the attribute.', 'ship-sheep-supplier-feed-sync' ) ),
					'ref'           => array( __( 'Reference', 'ship-sheep-supplier-feed-sync' ), false, '' ),
					'ean'           => array( 'EAN / GTIN', false, __( 'Used to find the same product at other suppliers.', 'ship-sheep-supplier-feed-sync' ) ),
					'name'          => array( __( 'Name', 'ship-sheep-supplier-feed-sync' ), true, '' ),
					'description'   => array( __( 'Description', 'ship-sheep-supplier-feed-sync' ), false, __( 'May contain HTML.', 'ship-sheep-supplier-feed-sync' ) ),
					'short'         => array( __( 'Short description', 'ship-sheep-supplier-feed-sync' ), false, '' ),
					'brand'         => array( __( 'Brand', 'ship-sheep-supplier-feed-sync' ), false, '' ),
					'cost'          => array( __( 'Cost price (excl. VAT)', 'ship-sheep-supplier-feed-sync' ), true, __( 'The price you pay the supplier.', 'ship-sheep-supplier-feed-sync' ) ),
					'rrp'           => array( __( 'RRP', 'ship-sheep-supplier-feed-sync' ), false, __( 'Retail price recommended by the supplier.', 'ship-sheep-supplier-feed-sync' ) ),
					'tax'           => array( __( 'VAT rate', 'ship-sheep-supplier-feed-sync' ), false, __( 'In %, e.g.: 21. Empty = the supplier\'s default rate.', 'ship-sheep-supplier-feed-sync' ) ),
					'stock'         => array( __( 'Stock', 'ship-sheep-supplier-feed-sync' ), false, __( 'If there is a separate stock feed, that one takes precedence.', 'ship-sheep-supplier-feed-sync' ) ),
					'active'        => array( __( 'Active', 'ship-sheep-supplier-feed-sync' ), false, __( '1/0, yes/no. Empty = active.', 'ship-sheep-supplier-feed-sync' ) ),
					'weight'        => array( __( 'Weight (kg)', 'ship-sheep-supplier-feed-sync' ), false, '' ),
					'categories'    => array( __( 'Categories', 'ship-sheep-supplier-feed-sync' ), false, __( 'IDs (with category feed) or names.', 'ship-sheep-supplier-feed-sync' ) ),
					'images'        => array( __( 'Images', 'ship-sheep-supplier-feed-sync' ), false, __( 'One or more URLs.', 'ship-sheep-supplier-feed-sync' ) ),
				);
		}
	}

	public static function sources() {
		return array(
			'csv'  => __( 'CSV file', 'ship-sheep-supplier-feed-sync' ),
			'xml'  => __( 'XML file', 'ship-sheep-supplier-feed-sync' ),
		);
	}

	public static function auth_types() {
		return array(
			'none'   => __( 'No authentication (public URL)', 'ship-sheep-supplier-feed-sync' ),
			'basic'  => __( 'Username and password (HTTP Basic)', 'ship-sheep-supplier-feed-sync' ),
			'bearer' => 'Token (Authorization: Bearer)',
			'header' => __( 'Custom header (e.g.: X-Api-Key)', 'ship-sheep-supplier-feed-sync' ),
			'query'  => __( 'URL parameter (e.g.: ?apikey=…)', 'ship-sheep-supplier-feed-sync' ),
		);
	}

	/**
	 * Configuração por omissão de um feed.
	 */
	public static function feed_defaults() {
		return array(
			'enabled'       => 0,
			'source'        => 'csv',
			'url'           => '',
			'auth'          => array(
				'type'  => 'none',
				'user'  => '',
				'pass'  => '',
				'name'  => '',
				'value' => '',
			),
			'csv_delimiter' => 'auto',
			'csv_enclosure' => '"',
			'encoding'      => 'auto',   // auto | UTF-8 | ISO-8859-1 | Windows-1252.
			'xml_item'      => '',       // Nome do elemento de cada produto (ex.: product).
			'json_items'    => '',       // Caminho até à lista de produtos (ex.: data.products).
			'pagination'    => 'none',   // none | page | offset | next.
			'page_param'    => 'page',
			'page_start'    => 1,
			'size_param'    => '',
			'page_size'     => 100,
			'next_path'     => '',
			'max_pages'     => 200,
			'map'           => array(),
			'sep'           => array(
				'images'     => ',',
				'categories' => '#',
			),
		);
	}

	/**
	 * Configuração por omissão de um fornecedor.
	 */
	public static function defaults() {
		$feed                     = self::feed_defaults();
		$products                 = $feed;
		$products['enabled']      = 1;
		return array(
			'lang'            => '',            // Língua dos textos do fornecedor ('' = não traduzir).
			'match_mode'      => 'id',          // id | ref | ean | none — associação aos produtos que já existem na loja.
			'sku_prefix'      => '',            // Prefixo dos SKUs na loja (ex.: «LC-»). Vazio = só o ID.
			'rrp_tax'         => 1,             // O PVP recomendado inclui IVA.
			'tax_default'     => 21,            // Taxa de IVA do fornecedor quando o feed não a tem.
			'tax_map'         => array(),       // Taxa do fornecedor => taxa da loja (vazio = IVA da loja).
			'price_adjust'    => '',            // Ajuste extra em % só para este fornecedor.
			'markup'          => '',            // Margem própria (vazio = a geral).
			'min_stock_rows'  => 0,             // Aborta a sincronização se o feed de stock tiver menos linhas.
			'min_products'    => 10,            // Idem, para o feed de produtos.
			'cat_mode'        => 'ids',         // ids (com feed de categorias) | names (caminhos de texto).
			'cat_path_sep'    => '>',           // Separador dos níveis quando as categorias vêm por nome.
			'image_mode'      => 'none',        // none | prestashop (miniaturas «-home_default»).
			'product_url'     => '',            // Link para o produto no site do fornecedor, com {id}.
			'variant_attr'    => 'Talla',       // Atributo das variantes quando o feed não o indica.
			'stock_text_qty'  => 10,            // Stock a usar quando o feed só diz «disponível» (sem quantidade).
			'color'           => '',
			'feeds'           => array(
				'products'   => $products,
				'stock'      => $feed,
				'categories' => $feed,
			),
		);
	}

	/* ------------------------------------------------------------------ */
	/* Leitura                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * @return array[] [id => fornecedor]
	 */
	public static function all( $only_enabled = false ) {
		global $wpdb;
		if ( null === self::$cache ) {
			self::$cache = array();
			// A versão Lite trabalha com um só fornecedor. Se a tabela tiver mais (vindos da versão Pro),
			// usa o primeiro e deixa os outros intactos.
			$rows        = $wpdb->get_results( 'SELECT * FROM ' . self::table() . ' ORDER BY id ASC LIMIT 1', ARRAY_A ); // phpcs:ignore WordPress.DB -- plugin table, values prepared.
			foreach ( (array) $rows as $r ) {
				self::$cache[ (int) $r['id'] ] = self::hydrate( $r );
			}
		}
		if ( ! $only_enabled ) {
			return self::$cache;
		}
		return array_filter(
			self::$cache,
			function ( $s ) {
				return $s['enabled'];
			}
		);
	}

	public static function get( $id ) {
		$all = self::all();
		return $all[ (int) $id ] ?? null;
	}

	public static function enabled_ids() {
		return array_keys( self::all( true ) );
	}

	public static function flush() {
		self::$cache = null;
	}

	private static function hydrate( array $r ) {
		$cfg = json_decode( (string) $r['config'], true );
		$cfg = self::merge( self::defaults(), is_array( $cfg ) ? $cfg : array() );
		$i   = (int) $r['id'];
		if ( '' === $cfg['color'] ) {
			$palette      = array( '#2271b1', '#b26200', '#008a20', '#8c2bb5', '#c9356e', '#007c89', '#6b6b00', '#a5281b' );
			$cfg['color'] = $palette[ ( $i - 1 ) % count( $palette ) ];
		}
		return array_merge(
			$cfg,
			array(
				'id'       => $i,
				'name'     => (string) $r['name'],
				'enabled'  => (bool) $r['enabled'],
				'priority' => (int) $r['priority'],
				'preset'   => (string) $r['preset'],
			)
		);
	}

	/**
	 * Junta recursivamente a configuração guardada com os valores por omissão.
	 * As listas (mapas de campos, tabelas de IVA) substituem, não juntam.
	 */
	public static function merge( array $def, array $in ) {
		foreach ( $in as $k => $v ) {
			if ( in_array( $k, array( 'map', 'tax_map' ), true ) ) {
				$def[ $k ] = is_array( $v ) ? $v : array();
			} elseif ( isset( $def[ $k ] ) && is_array( $def[ $k ] ) && is_array( $v ) ) {
				$def[ $k ] = self::merge( $def[ $k ], $v );
			} else {
				$def[ $k ] = $v;
			}
		}
		return $def;
	}

	/* ------------------------------------------------------------------ */
	/* Gravação                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Cria ou atualiza um fornecedor.
	 *
	 * @return int ID.
	 */
	public static function save( array $data, $id = 0 ) {
		global $wpdb;
		$id     = (int) $id;
		$name   = sanitize_text_field( (string) ( $data['name'] ?? '' ) );
		$name   = '' !== $name ? $name : __( 'Supplier', 'ship-sheep-supplier-feed-sync' );
		$config = $data;
		foreach ( array( 'id', 'name', 'enabled', 'priority', 'preset' ) as $k ) {
			unset( $config[ $k ] );
		}
		$row = array(
			'name'     => mb_substr( $name, 0, 100 ),
			'enabled'  => empty( $data['enabled'] ) ? 0 : 1,
			'priority' => (int) ( $data['priority'] ?? 10 ),
			'preset'   => sanitize_key( (string) ( $data['preset'] ?? '' ) ),
			'config'   => wp_json_encode( $config ),
			'updated'  => current_time( 'mysql', true ),
		);
		if ( $id && self::get( $id ) ) {
			$wpdb->update( self::table(), $row, array( 'id' => $id ) ); // phpcs:ignore WordPress.DB -- plugin table, values prepared.
		} elseif ( self::all() ) {
			// Lite: só um fornecedor. Vários fornecedores existem no Dropsheep Pro.
			return 0;
		} else {
			$row['created'] = $row['updated'];
			$wpdb->insert( self::table(), $row ); // phpcs:ignore WordPress.DB -- plugin table, values prepared.
			$id = (int) $wpdb->insert_id;
		}
		self::flush();
		Ship_Sheep_Catalog::flush_store_map();
		do_action( 'ship_sheep_supplier_saved', $id );
		return $id;
	}

	/**
	 * Apaga o fornecedor e os seus dados (catálogo, caches). Os produtos da loja ficam intactos.
	 */
	public static function delete( $id ) {
		global $wpdb;
		$id = (int) $id;
		$wpdb->delete( self::table(), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB -- plugin table, values prepared.
		$wpdb->delete( Ship_Sheep_Catalog::table(), array( 'supplier_id' => $id ) ); // phpcs:ignore WordPress.DB -- plugin table, values prepared.
		foreach ( glob( Ship_Sheep_Plugin::ensure_dir() . '/*-s' . $id . '-*' ) ?: array() as $f ) {
			wp_delete_file( $f );
		}
		delete_option( 'dropsheep_facets_' . $id );
		delete_option( 'dropsheep_feed_meta_' . $id );
		$map = get_option( Ship_Sheep_Creator::MAP_OPT, array() );
		if ( is_array( $map ) && isset( $map[ $id ] ) ) {
			unset( $map[ $id ] );
			update_option( Ship_Sheep_Creator::MAP_OPT, $map, false );
		}
		self::flush();
		Ship_Sheep_Catalog::flush_store_map();
	}

	/* ------------------------------------------------------------------ */
	/* Utilitários                                                         */
	/* ------------------------------------------------------------------ */

	public static function name( $id ) {
		$s = self::get( $id );
		return $s ? $s['name'] : __( 'Supplier #', 'ship-sheep-supplier-feed-sync' ) . (int) $id;
	}

	/**
	 * O feed está configurado (com URL e o campo obrigatório «id» mapeado).
	 */
	public static function feed_ready( array $supplier, $feed ) {
		$f = $supplier['feeds'][ $feed ] ?? null;
		if ( ! $f || ( 'products' !== $feed && empty( $f['enabled'] ) ) ) {
			return false;
		}
		return '' !== trim( (string) $f['url'] ) && '' !== trim( (string) ( $f['map']['id'] ?? '' ) );
	}

	/**
	 * Valor mascarado de um segredo, para mostrar no formulário.
	 */
	public static function mask( $v ) {
		$v = (string) $v;
		if ( '' === $v ) {
			return '';
		}
		if ( strlen( $v ) < 10 ) {
			return str_repeat( '•', 6 );
		}
		return substr( $v, 0, 3 ) . str_repeat( '•', 8 ) . substr( $v, -3 );
	}

	/**
	 * URL do produto no site do fornecedor.
	 */
	public static function product_link( array $supplier, $pid ) {
		$tpl = (string) $supplier['product_url'];
		return '' !== $tpl ? str_replace( '{id}', rawurlencode( (string) $pid ), $tpl ) : '';
	}
}
