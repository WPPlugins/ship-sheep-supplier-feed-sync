<?php
/**
 * Cálculo do preço de venda (versão Lite): (custo × (1 + margem%) + valor fixo) × (1 + IVA da loja),
 * com arredondamento. Os cálculos são feitos com IVA incluído; se a loja guardar preços sem IVA,
 * o valor final é convertido.
 */

defined( 'ABSPATH' ) || exit;

final class Ship_Sheep_Pricing {

	public static function modes() {
		return array(
			'rrp_store' => __( 'RRP, converted to the store VAT', 'ship-sheep-supplier-feed-sync' ),
			'rrp'       => __( 'RRP as it comes from the supplier', 'ship-sheep-supplier-feed-sync' ),
			'markup'    => __( 'Cost + markup', 'ship-sheep-supplier-feed-sync' ),
		);
	}

	public static function roundings() {
		return array(
			'none' => __( 'No rounding (2 decimals)', 'ship-sheep-supplier-feed-sync' ),
			'05'   => __( 'To the nearest €0.05', 'ship-sheep-supplier-feed-sync' ),
			'int'  => __( 'To the nearest euro (xx.00)', 'ship-sheep-supplier-feed-sync' ),
			'90'   => __( 'End in .90', 'ship-sheep-supplier-feed-sync' ),
			'95'   => __( 'End in .95', 'ship-sheep-supplier-feed-sync' ),
			'99'   => __( 'End in .99', 'ship-sheep-supplier-feed-sync' ),
		);
	}

	/**
	 * IVA da loja para uma taxa do fornecedor.
	 */
	public static function store_tax( $supplier_rate, $supplier = null ) {
		$map = $supplier ? (array) $supplier['tax_map'] : array();
		$k   = (string) (int) round( (float) $supplier_rate );
		if ( isset( $map[ $k ] ) && '' !== $map[ $k ] ) {
			return (float) $map[ $k ];
		}
		return (float) Ship_Sheep_Plugin::get( 'store_tax' );
	}

	/**
	 * @param array      $row        ['c' => custo s/ IVA, 'p' => PVP, 't' => IVA do fornecedor].
	 * @param int        $product_id Produto (não usado na Lite; mantido pela assinatura comum).
	 * @param array|null $supplier   Fornecedor (tabela de IVA).
	 * @param array      $override   Definições a usar em vez das guardadas (pré-visualização).
	 * @return array|null ['price','gross','cost','rrp','tax','margin','mode']
	 */
	public static function calculate( array $row, $product_id = 0, $supplier = null, array $override = array() ) {
		$s    = array_merge( Ship_Sheep_Plugin::settings(), $override );
		$cost = (float) $row['c'];
		$rrp  = (float) $row['p'];
		$pt   = self::store_tax( $row['t'], $supplier ) / 100;

		$markup = (float) $s['markup'];
		$gross  = $cost > 0 ? ( $cost * ( 1 + $markup / 100 ) + (float) $s['markup_fixed'] ) * ( 1 + $pt ) : 0;
		if ( $gross <= 0 ) {
			return null;
		}
		$gross = self::round_price( $gross, $s['rounding'], 0 );

		$incl  = function_exists( 'wc_prices_include_tax' ) ? wc_prices_include_tax() : true;
		$price = $incl ? round( $gross, 2 ) : round( $gross / ( 1 + $pt ), 4 );
		$net   = $gross / ( 1 + $pt );

		return array(
			'price'  => $price,
			'gross'  => round( $gross, 2 ),
			'cost'   => $cost,
			'rrp'    => $rrp,
			'tax'    => $pt * 100,
			'margin' => $cost > 0 ? ( $net - $cost ) / $cost * 100 : null,
			'mode'   => 'markup',
		);
	}

	/**
	 * Arredonda para o valor mais próximo com a terminação escolhida, sem descer abaixo de $floor.
	 */
	public static function round_price( $v, $mode, $floor = 0 ) {
		switch ( (string) $mode ) {
			case '05':
				$r    = round( $v * 20 ) / 20;
				$step = 0.05;
				break;
			case 'int':
				$r    = round( $v );
				$step = 1;
				break;
			case '90':
			case '95':
			case '99':
				$end  = (int) $mode / 100;
				$base = floor( $v );
				$c1   = $base - 1 + $end;
				$c2   = $base + $end;
				$r    = ( $c1 > 0 && abs( $v - $c1 ) < abs( $v - $c2 ) ) ? $c1 : $c2;
				$step = 1;
				break;
			default:
				$r    = round( $v, 2 );
				$step = 0.01;
		}
		if ( $floor > 0 ) {
			$guard = 0;
			while ( $r + 0.0001 < $floor && $guard++ < 1000 ) {
				$r += $step;
			}
		}
		return round( $r, 2 );
	}
}
