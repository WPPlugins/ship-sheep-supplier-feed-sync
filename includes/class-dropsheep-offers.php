<?php
/**
 * O mesmo produto em vários fornecedores.
 *
 * Na versão Lite cada produto da loja tem um só fornecedor (Ship_Sheep_Matcher::primary).
 *
 * O resultado fica no produto: _dropsheep_active («sid|chave» do fornecedor escolhido, a quem encomendar)
 * e _dropsheep_offers (resumo de todas as ofertas, para a listagem e a ficha do produto).
 */

defined( 'ABSPATH' ) || exit;

final class Ship_Sheep_Offers {

	/**
	 * Ofertas de um produto da loja.
	 *
	 * @param array $item   Linha de Ship_Sheep_Matcher::store_items().
	 * @param array $stocks [sid => cache de stock].
	 * @param array $prods  [sid => cache de produtos] (pode estar incompleto).
	 * @return array[] [['sid','key','stock','row'], ...] (o primeiro é o principal)
	 */
	public static function for_item( array $item, array $stocks, array $prods = array() ) {
		$primary = Ship_Sheep_Matcher::primary( $item, $stocks );
		if ( ! $primary ) {
			return array();
		}
		list( $psid, $pkey ) = $primary;
		$out = array( self::offer( $psid, $pkey, $stocks, $prods ) );

		return $out;
	}

	private static function offer( $sid, $key, array $stocks, array $prods ) {
		return array(
			'sid'   => (int) $sid,
			'key'   => (string) $key,
			'stock' => isset( $stocks[ $sid ] ) ? Ship_Sheep_Feed::stock_of( $key, $stocks[ $sid ] ) : null,
			'row'   => isset( $prods[ $sid ], $stocks[ $sid ] ) ? Ship_Sheep_Feed::row_of( $key, $stocks[ $sid ], $prods[ $sid ] ) : null,
		);
	}

	/**
	 * Escolhe a oferta a usar e calcula o preço de cada uma.
	 *
	 * @return array|null ['best' => oferta, 'offers' => ofertas com 'calc', 'stock' => stock a aplicar]
	 */
	public static function choose( array $offers, $product_id ) {
		if ( ! $offers ) {
			return null;
		}
		foreach ( $offers as $i => $o ) {
			$supplier             = Ship_Sheep_Suppliers::get( $o['sid'] );
			$offers[ $i ]['calc'] = $o['row'] ? Ship_Sheep_Pricing::calculate( $o['row'], $product_id, $supplier ) : null;
		}
		$best = $offers[0];
		$stock = $best['stock'];
		return array(
			'best'   => $best,
			'offers' => $offers,
			'stock'  => $stock,
		);
	}

	/**
	 * Guarda o resumo no produto (só quando muda).
	 */
	public static function store( WC_Product $p, array $choice, $dry = false ) {
		$active = $choice['best']['sid'] . '|' . $choice['best']['key'];
		$sum    = array();
		foreach ( $choice['offers'] as $o ) {
			$sum[] = array(
				's' => $o['sid'],
				'k' => $o['key'],
				'q' => null === $o['stock'] ? null : (int) $o['stock'],
				'g' => $o['calc'] ? $o['calc']['gross'] : null,
				'c' => $o['calc'] ? $o['calc']['cost'] : null,
			);
		}
		$json    = wp_json_encode( $sum );
		$changed = false;
		if ( $p->get_meta( '_dropsheep_active' ) !== $active ) {
			$changed = true;
			if ( ! $dry ) {
				$p->update_meta_data( '_dropsheep_active', $active );
			}
		}
		// O resumo só é atualizado quando há preços (na sincronização de stock pode não haver).
		$has_prices = (bool) array_filter( wp_list_pluck( $sum, 'g' ) );
		if ( ( $has_prices || '' === (string) $p->get_meta( '_dropsheep_offers' ) ) && $p->get_meta( '_dropsheep_offers' ) !== $json ) {
			if ( ! $dry ) {
				$p->update_meta_data( '_dropsheep_offers', $json );
			}
			$changed = true;
		}
		return $changed;
	}

	/**
	 * Resumo guardado de um produto.
	 */
	public static function summary( $product_id ) {
		$d = json_decode( (string) get_post_meta( $product_id, '_dropsheep_offers', true ), true );
		return is_array( $d ) ? $d : array();
	}

	/**
	 * Fornecedor ativo de um produto: [sid, chave] ou null.
	 */
	public static function active( $product_id ) {
		$a = (string) get_post_meta( $product_id, '_dropsheep_active', true );
		if ( '' === $a ) {
			$sid = (int) get_post_meta( $product_id, '_dropsheep_supplier', true );
			$key = (string) get_post_meta( $product_id, '_dropsheep_key', true );
			return $sid ? array( $sid, $key ) : null;
		}
		$p = strpos( $a, '|' );
		return false === $p ? null : array( (int) substr( $a, 0, $p ), substr( $a, $p + 1 ) );
	}
}
