<?php
/**
 * Feeds de cada fornecedor: download, leitura e cache (JSON na pasta protegida de uploads).
 *
 * Caches por fornecedor:
 *  - stock:    ['rows', 'map' => [chave => stock], 'ref' => [ref => chave|false], 'ean' => [ean => chave|false], 'combos' => [id => [chaves]]]
 *  - products: [chave => ['c' => custo, 'p' => PVP, 't' => IVA, 'a' => ativo, 'n' => nome, 'b' => marca, 'e' => EAN, 'r' => ref]]
 *
 * Chave de um artigo: «id_produto:id_variante» (variante «0» = produto sem variantes);
 * «id_produto:*» agrega todas as variantes de um artigo vendido na loja como produto simples.
 * Se o fornecedor não tiver feed de stock separado, o stock vem do feed de produtos.
 */

defined( 'ABSPATH' ) || exit;

final class Ship_Sheep_Feed {

	/** @var array Cache em memória durante o pedido: [sid][tipo] => dados. */
	private static $mem = array();

	public static function key( $id, $vid = '0' ) {
		$vid = (string) $vid;
		return (string) $id . ':' . ( '' === $vid ? '0' : $vid );
	}

	/**
	 * @return array [id, variante]
	 */
	public static function split_key( $key ) {
		$key = (string) $key;
		$p   = strrpos( $key, ':' );
		if ( false === $p ) {
			return array( $key, '0' );
		}
		return array( substr( $key, 0, $p ), substr( $key, $p + 1 ) );
	}

	public static function item_id( $key ) {
		return self::split_key( $key )[0];
	}

	public static function is_aggregate( $key ) {
		return '*' === substr( (string) $key, -1 );
	}

	/* ------------------------------------------------------------------ */
	/* Refresh                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * Atualiza o stock de um fornecedor (pelo feed de stock, ou pelo de produtos se não houver).
	 *
	 * @return array|WP_Error Cache de stock.
	 */
	public static function refresh_stock( $sid ) {
		$s = Ship_Sheep_Suppliers::get( $sid );
		if ( ! $s ) {
			return new WP_Error( 'dropsheep_supplier', __( 'Supplier not found.', 'ship-sheep-supplier-feed-sync' ) );
		}
		if ( ! Ship_Sheep_Suppliers::feed_ready( $s, 'stock' ) ) {
			$r = self::refresh_products( $sid );
			return is_wp_error( $r ) ? $r : self::load( $sid, 'stock' );
		}

		$cfg  = $s['feeds']['stock'];
		$file = Ship_Sheep_Source::download( $cfg, $sid, 'stock' );
		if ( is_wp_error( $file ) ) {
			self::meta( $sid, 'stock', array( 'error' => $file->get_error_message() ) );
			return $file;
		}
		$gen = Ship_Sheep_Source::records( $cfg, $file );
		if ( is_wp_error( $gen ) ) {
			self::meta( $sid, 'stock', array( 'error' => $gen->get_error_message() ) );
			return $gen;
		}
		$out = self::empty_stock();
		foreach ( $gen as $rec ) {
			$row = Ship_Sheep_Mapper::stock_row( $rec, $cfg, $s );
			if ( $row ) {
				self::add_stock( $out, $row );
			}
		}
		if ( ! $out['rows'] ) {
			$e = new WP_Error( 'dropsheep_cols', __( 'The stock feed has no valid rows. Check the mapping of the “Product ID” and “Stock” columns.', 'ship-sheep-supplier-feed-sync' ) );
			self::meta( $sid, 'stock', array( 'error' => $e->get_error_message() ) );
			return $e;
		}
		self::save( $sid, 'stock', $out );
		self::meta(
			$sid,
			'stock',
			array(
				'time'  => time(),
				'rows'  => $out['rows'],
				'size'  => filesize( $file ),
				'error' => '',
			)
		);
		do_action( 'ship_sheep_feed_refreshed', $sid, 'stock', $out );
		return $out;
	}

	/**
	 * Atualiza os preços (e, se não houver feed de stock, o stock) de um fornecedor.
	 *
	 * @return array|WP_Error Cache de produtos.
	 */
	public static function refresh_products( $sid ) {
		$s = Ship_Sheep_Suppliers::get( $sid );
		if ( ! $s ) {
			return new WP_Error( 'dropsheep_supplier', __( 'Supplier not found.', 'ship-sheep-supplier-feed-sync' ) );
		}
		if ( ! Ship_Sheep_Suppliers::feed_ready( $s, 'products' ) ) {
			return new WP_Error( 'dropsheep_no_feed', __( 'The product feed is not set up (the URL or the ID column is missing).', 'ship-sheep-supplier-feed-sync' ) );
		}
		$cfg  = $s['feeds']['products'];
		$file = Ship_Sheep_Source::download( $cfg, $sid, 'products' );
		if ( is_wp_error( $file ) ) {
			self::meta( $sid, 'products', array( 'error' => $file->get_error_message() ) );
			return $file;
		}
		$gen = Ship_Sheep_Source::records( $cfg, $file );
		if ( is_wp_error( $gen ) ) {
			self::meta( $sid, 'products', array( 'error' => $gen->get_error_message() ) );
			return $gen;
		}
		$own_stock = ! Ship_Sheep_Suppliers::feed_ready( $s, 'stock' );
		$stock     = self::empty_stock();
		$out       = array();
		foreach ( $gen as $rec ) {
			$row = Ship_Sheep_Mapper::product( $rec, $cfg, $s );
			if ( ! $row ) {
				continue;
			}
			$k         = self::key( $row['id'], $row['vid'] );
			$name      = $row['name'];
			if ( '0' !== $row['vid'] && '' !== $row['vlabel'] ) {
				$name .= ' — ' . $row['vlabel'];
			}
			$out[ $k ] = array(
				'c' => $row['cost'],
				'p' => $row['rrp'],
				't' => $row['tax'],
				'a' => $row['active'] ? 1 : 0,
				'n' => mb_substr( $name, 0, 200 ),
				'b' => mb_substr( $row['brand'], 0, 80 ),
				'e' => $row['ean'],
				'r' => mb_substr( $row['ref'], 0, 64 ),
			);
			if ( $own_stock ) {
				self::add_stock(
					$stock,
					array(
						'id'    => $row['id'],
						'vid'   => $row['vid'],
						'ref'   => $row['ref'],
						'ean'   => $row['ean'],
						'stock' => $row['active'] ? (int) $row['stock'] : 0,
					)
				);
			}
		}
		if ( ! $out ) {
			$e = new WP_Error( 'dropsheep_cols', __( 'The product feed has no valid rows. Check the mapping of the “Product ID” column.', 'ship-sheep-supplier-feed-sync' ) );
			self::meta( $sid, 'products', array( 'error' => $e->get_error_message() ) );
			return $e;
		}
		self::save( $sid, 'products', $out );
		self::meta(
			$sid,
			'products',
			array(
				'time'  => time(),
				'rows'  => count( $out ),
				'size'  => filesize( $file ),
				'error' => '',
			)
		);
		if ( $own_stock ) {
			self::save( $sid, 'stock', $stock );
			self::meta(
				$sid,
				'stock',
				array(
					'time'  => time(),
					'rows'  => $stock['rows'],
					'size'  => 0,
					'error' => '',
				)
			);
			do_action( 'ship_sheep_feed_refreshed', $sid, 'stock', $stock );
		}
		do_action( 'ship_sheep_feed_refreshed', $sid, 'products', $out );
		return $out;
	}

	private static function empty_stock() {
		return array(
			'rows'   => 0,
			'map'    => array(),
			'ref'    => array(),
			'ean'    => array(),
			'combos' => array(),
		);
	}

	private static function add_stock( array &$out, array $row ) {
		$k                = self::key( $row['id'], $row['vid'] );
		$out['map'][ $k ] = max( 0, (int) $row['stock'] );
		++$out['rows'];
		if ( '0' !== (string) $row['vid'] ) {
			$out['combos'][ $row['id'] ][] = $k;
		}
		self::index( $out['ref'], trim( (string) $row['ref'] ), $k );
		self::index( $out['ean'], (string) $row['ean'], $k );
	}

	/**
	 * Índice que marca como ambíguo (false) um valor repetido em artigos diferentes.
	 */
	private static function index( array &$idx, $value, $key ) {
		if ( '' === $value ) {
			return;
		}
		if ( isset( $idx[ $value ] ) && $idx[ $value ] !== $key ) {
			$idx[ $value ] = false;
		} elseif ( ! isset( $idx[ $value ] ) ) {
			$idx[ $value ] = $key;
		}
	}

	/* ------------------------------------------------------------------ */
	/* Cache                                                               */
	/* ------------------------------------------------------------------ */

	public static function cache_file( $sid, $type ) {
		return Ship_Sheep_Plugin::ensure_dir() . '/cache-s' . (int) $sid . '-' . sanitize_key( $type ) . '.json';
	}

	public static function save( $sid, $type, $data ) {
		Ship_Sheep_Plugin::write_json( self::cache_file( $sid, $type ), $data );
		self::$mem[ (int) $sid ][ $type ] = $data;
	}

	/**
	 * @return array|null
	 */
	public static function load( $sid, $type ) {
		$sid = (int) $sid;
		if ( isset( self::$mem[ $sid ][ $type ] ) ) {
			return self::$mem[ $sid ][ $type ];
		}
		$d = Ship_Sheep_Plugin::read_json( self::cache_file( $sid, $type ) );
		if ( ! is_array( $d ) ) {
			return null;
		}
		// As chaves numéricas voltam como inteiros: normaliza para strings nos índices usados.
		self::$mem[ $sid ][ $type ] = $d;
		return $d;
	}

	public static function forget() {
		self::$mem = array();
	}

	public static function meta( $sid, $type, array $values = null ) {
		$opt = 'dropsheep_feed_meta_' . (int) $sid;
		$m   = get_option( $opt, array() );
		$m   = is_array( $m ) ? $m : array();
		if ( null === $values ) {
			return $m[ $type ] ?? array();
		}
		$m[ $type ] = array_merge( $m[ $type ] ?? array(), $values );
		update_option( $opt, $m, false );
		return $m[ $type ];
	}

	/* ------------------------------------------------------------------ */
	/* Artigos com variantes vendidos na loja como produto simples         */
	/* ------------------------------------------------------------------ */

	public static function combo_keys( $key, array $stock ) {
		$id = self::item_id( $key );
		return $stock['combos'][ $id ] ?? array();
	}

	public static function aggregate_stock( $key, array $stock ) {
		$vals = array();
		foreach ( self::combo_keys( $key, $stock ) as $k ) {
			$vals[] = (int) ( $stock['map'][ $k ] ?? 0 );
		}
		if ( ! $vals ) {
			return 0;
		}
		return 'sum' === Ship_Sheep_Plugin::get( 'combo_stock' ) ? array_sum( $vals ) : max( $vals );
	}

	public static function aggregate_row( $key, array $stock, array $products ) {
		$best = null;
		$max  = 'min' !== Ship_Sheep_Plugin::get( 'combo_price' );
		foreach ( self::combo_keys( $key, $stock ) as $k ) {
			if ( empty( $products[ $k ] ) ) {
				continue;
			}
			$row = $products[ $k ];
			if ( null === $best || ( $max ? $row['c'] > $best['c'] : $row['c'] < $best['c'] ) ) {
				$best = $row;
			}
		}
		if ( $best ) {
			$best['n'] = preg_replace( '/ — .*$/u', '', $best['n'] );
		}
		return $best;
	}

	/**
	 * Stock de uma chave (simples, variante ou agregada). null = não está no feed.
	 */
	public static function stock_of( $key, array $stock ) {
		if ( self::is_aggregate( $key ) ) {
			return self::combo_keys( $key, $stock ) ? self::aggregate_stock( $key, $stock ) : null;
		}
		return array_key_exists( $key, $stock['map'] ) ? (int) $stock['map'][ $key ] : null;
	}

	/**
	 * Linha de preço de uma chave (simples, variante ou agregada).
	 */
	public static function row_of( $key, array $stock, array $products ) {
		if ( self::is_aggregate( $key ) ) {
			return self::aggregate_row( $key, $stock, $products );
		}
		return $products[ $key ] ?? null;
	}
}
