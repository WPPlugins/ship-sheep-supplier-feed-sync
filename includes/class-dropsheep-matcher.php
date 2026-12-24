<?php
/**
 * Associa produtos/variações do WooCommerce a artigos dos fornecedores.
 *
 * Para cada fornecedor (pela ordem de prioridade):
 *  1. Ligação guardada no produto: _dropsheep_supplier + _dropsheep_key (criados pelo plugin ou indicados à mão).
 *  2. Pelo SKU, conforme o modo do fornecedor (com o prefixo de SKU, se tiver):
 *     - «id»:  SKU = ID do produto (ou «id:variante»), depois referência, depois EAN;
 *     - «ref»: SKU = referência, depois EAN;
 *     - «ean»: SKU = EAN, depois referência;
 *     - «none»: só pela ligação guardada.
 * Um produto ligado a um fornecedor não é associado a outro pelo SKU (evita colisões de IDs);
 * os outros fornecedores entram só pelo EAN (ver Ship_Sheep_Offers).
 */

defined( 'ABSPATH' ) || exit;

final class Ship_Sheep_Matcher {

	/**
	 * Produtos simples e variações da loja (exclui os produtos «pai» variáveis).
	 *
	 * @return array[] [id, type, parent, sku, sid, dkey, gtin]
	 */
	public static function store_items() {
		global $wpdb;
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			"SELECT p.ID AS id, p.post_type AS type, p.post_parent AS parent,
				MAX(CASE WHEN m.meta_key = '_sku' THEN m.meta_value END) AS sku,
				MAX(CASE WHEN m.meta_key = '_dropsheep_supplier' THEN m.meta_value END) AS sid,
				MAX(CASE WHEN m.meta_key = '_dropsheep_key' THEN m.meta_value END) AS dkey,
				MAX(CASE WHEN m.meta_key = '_global_unique_id' THEN m.meta_value END) AS gtin
			FROM {$wpdb->posts} p
			LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key IN ('_sku','_dropsheep_supplier','_dropsheep_key','_global_unique_id')
			WHERE p.post_type IN ('product','product_variation')
			AND p.post_status NOT IN ('trash','auto-draft')
			GROUP BY p.ID
			ORDER BY p.ID ASC",
			ARRAY_A
		);

		$parents = array();
		foreach ( $rows as $r ) {
			if ( 'product_variation' === $r['type'] ) {
				$parents[ (int) $r['parent'] ] = true;
			}
		}
		$out = array();
		foreach ( $rows as $r ) {
			if ( 'product' === $r['type'] && isset( $parents[ (int) $r['id'] ] ) ) {
				continue;
			}
			$r['sid']  = (int) $r['sid'];
			$r['dkey'] = (string) $r['dkey'];
			$r['sku']  = (string) $r['sku'];
			$r['gtin'] = (string) $r['gtin'];
			$out[]     = $r;
		}
		return $out;
	}

	/**
	 * Chave do artigo no fornecedor $sid, ou null.
	 */
	public static function resolve( array $item, array $supplier, array $stock ) {
		$sid = (int) $supplier['id'];
		$map = $stock['map'];

		if ( $item['sid'] ) {
			if ( $item['sid'] !== $sid ) {
				return null; // Ligado a outro fornecedor.
			}
			$k = $item['dkey'];
			if ( '' !== $k && ( isset( $map[ $k ] ) || ( Ship_Sheep_Feed::is_aggregate( $k ) && Ship_Sheep_Feed::combo_keys( $k, $stock ) ) ) ) {
				return $k;
			}
			// Ligado a este fornecedor mas a chave já não existe no feed: tenta ainda pelo SKU.
		}

		$mode = (string) $supplier['match_mode'];
		if ( 'none' === $mode ) {
			return null;
		}
		$sku = trim( $item['sku'] );
		if ( '' === $sku ) {
			return null;
		}
		$prefix = (string) $supplier['sku_prefix'];
		if ( '' !== $prefix ) {
			if ( 0 !== stripos( $sku, $prefix ) ) {
				return null;
			}
			$sku = substr( $sku, strlen( $prefix ) );
		}

		if ( 'id' === $mode ) {
			// «id:variante» ou «id-variante».
			if ( preg_match( '/^(.+)[:](.+)$/', $sku, $m ) && isset( $map[ Ship_Sheep_Feed::key( $m[1], $m[2] ) ] ) ) {
				return Ship_Sheep_Feed::key( $m[1], $m[2] );
			}
			if ( isset( $map[ Ship_Sheep_Feed::key( $sku, '0' ) ] ) ) {
				return Ship_Sheep_Feed::key( $sku, '0' );
			}
			// Artigo com variantes no fornecedor, vendido na loja como produto simples.
			if ( 'product' === $item['type'] && ! empty( $stock['combos'][ $sku ] ) && 'ignore' !== Ship_Sheep_Plugin::get( 'combo_stock' ) ) {
				return $sku . ':*';
			}
		}

		$order = 'ean' === $mode ? array( 'ean', 'ref' ) : array( 'ref', 'ean' );
		foreach ( $order as $idx ) {
			if ( ! empty( $stock[ $idx ][ $sku ] ) ) {
				return $stock[ $idx ][ $sku ];
			}
		}
		return null;
	}

	/**
	 * Fornecedor e chave principais de um produto: o primeiro fornecedor (por prioridade) que o reconhece.
	 *
	 * @param array $stocks [sid => cache de stock].
	 * @return array|null [sid, chave]
	 */
	public static function primary( array $item, array $stocks ) {
		$suppliers = Ship_Sheep_Suppliers::all( true );
		// O fornecedor ligado primeiro, mesmo que não seja o de maior prioridade.
		if ( $item['sid'] && isset( $suppliers[ $item['sid'] ], $stocks[ $item['sid'] ] ) ) {
			$k = self::resolve( $item, $suppliers[ $item['sid'] ], $stocks[ $item['sid'] ] );
			if ( $k ) {
				return array( $item['sid'], $k );
			}
		}
		foreach ( $suppliers as $sid => $s ) {
			if ( $sid === $item['sid'] || empty( $stocks[ $sid ] ) ) {
				continue;
			}
			$k = self::resolve( $item, $s, $stocks[ $sid ] );
			if ( $k ) {
				return array( $sid, $k );
			}
		}
		return null;
	}

	/**
	 * Caches de stock de todos os fornecedores ativos (os que existirem).
	 *
	 * @return array [sid => cache]
	 */
	public static function stocks() {
		$out = array();
		foreach ( Ship_Sheep_Suppliers::enabled_ids() as $sid ) {
			$st = Ship_Sheep_Feed::load( $sid, 'stock' );
			if ( $st && ! empty( $st['map'] ) ) {
				$out[ $sid ] = $st;
			}
		}
		return $out;
	}
}
