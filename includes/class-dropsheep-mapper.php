<?php
/**
 * Mapeamento: transforma um registo em bruto (CSV, XML ou JSON) nos campos normalizados do plugin,
 * de acordo com o «mapa de campos» configurado em cada feed do fornecedor.
 *
 * Caminhos aceites no mapa:
 *  - CSV:  nome da coluna (sem distinguir maiúsculas), ex.: «PVPR Externo»; várias com « + ».
 *  - XML:  caminho relativo ao elemento do produto, ex.: «price», «images/image», «@id», «stock/@qty».
 *  - JSON: caminho com pontos, ex.: «price.cost», «images.*.src» (o * percorre listas).
 *  - Em qualquer fonte, um valor fixo entre aspas: «"21"».
 */

defined( 'ABSPATH' ) || exit;

final class Ship_Sheep_Mapper {

	/** @var array Categorias criadas a partir de nomes (modo «names»): [id => ['p' => pai, 'n' => nome]]. */
	public static $name_cats = array();

	/* ------------------------------------------------------------------ */
	/* Valores                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * Todos os valores encontrados num caminho (lista de strings).
	 */
	public static function values( $rec, $path, $source ) {
		$path = trim( (string) $path );
		if ( '' === $path ) {
			return array();
		}
		// Valor fixo.
		if ( strlen( $path ) >= 2 && '"' === $path[0] && '"' === substr( $path, -1 ) ) {
			return array( substr( $path, 1, -1 ) );
		}
		if ( $rec instanceof SimpleXMLElement ) {
			$nodes = @$rec->xpath( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- invalid input from the feed is handled below.
			$out   = array();
			foreach ( (array) $nodes as $n ) {
				$out[] = trim( (string) $n );
			}
			return $out;
		}
		// CSV: várias colunas juntam-se com « + » (ex.: «Image 1 + Image 2»).
		$out = array();
		foreach ( false !== strpos( $path, ' + ' ) ? explode( ' + ', $path ) : array( $path ) as $col ) {
			$k = mb_strtolower( trim( $col ) );
			if ( isset( $rec[ $k ] ) && '' !== trim( (string) $rec[ $k ] ) ) {
				$out[] = (string) $rec[ $k ];
			}
		}
		return $out;
	}

	public static function first( $rec, $path, $source ) {
		$v = self::values( $rec, $path, $source );
		return $v ? (string) $v[0] : '';
	}

	/**
	 * Separa uma lista («a,b,c») e limpa os elementos vazios.
	 */
	public static function split( array $values, $sep ) {
		$out = array();
		foreach ( $values as $v ) {
			$parts = '' === (string) $sep ? array( $v ) : explode( (string) $sep, (string) $v );
			foreach ( $parts as $p ) {
				$p = trim( $p );
				if ( '' !== $p ) {
					$out[] = $p;
				}
			}
		}
		return array_values( array_unique( $out ) );
	}

	public static function truthy( $v ) {
		$v = mb_strtolower( trim( (string) $v ) );
		if ( '' === $v ) {
			return true;
		}
		// «out of stock», «out_of_stock» e «out-of-stock» contam como «outofstock».
		$v = preg_replace( '/[\s_\-]+/u', '', $v );
		return ! in_array( $v, array( '0', 'false', 'no', 'não', 'nao', 'n', 'off', 'inactive', 'inativo', 'disabled', 'outofstock', 'soldout', 'agotado', 'esgotado', 'discontinued', 'descontinuado' ), true );
	}

	public static function ean( $v ) {
		$v = preg_replace( '/\D/', '', (string) $v );
		return strlen( $v ) >= 8 && strlen( $v ) <= 14 && ! preg_match( '/^0+$/', $v ) ? $v : '';
	}

	public static function stock( $v, $text_qty = 10 ) {
		$v = trim( (string) $v );
		if ( '' === $v ) {
			return 0;
		}
		if ( preg_match( '/-?\d+/', $v, $m ) ) {
			return max( 0, (int) $m[0] );
		}
		// Sem número: «disponível» / «sí» / «true» conta como a quantidade configurada.
		return self::truthy( $v ) ? max( 0, (int) $text_qty ) : 0;
	}

	/* ------------------------------------------------------------------ */
	/* Registos normalizados                                               */
	/* ------------------------------------------------------------------ */

	/**
	 * Registo do feed de produtos.
	 *
	 * @return array|null
	 */
	public static function product( $rec, array $cfg, array $supplier ) {
		$m   = (array) $cfg['map'];
		$src = $cfg['source'];
		$g   = function ( $k ) use ( $rec, $m, $src ) {
			return isset( $m[ $k ] ) ? self::first( $rec, $m[ $k ], $src ) : '';
		};

		$id = trim( $g( 'id' ) );
		if ( '' === $id ) {
			return null;
		}
		$vid = trim( $g( 'variant_id' ) );
		$vid = '' === $vid ? '0' : $vid;

		// Variante: «Talla: M» → atributo «Talla», valor «M».
		$vlabel = trim( $g( 'variant_label' ) );
		$vattr  = '';
		if ( false !== strpos( $vlabel, ':' ) ) {
			list( $vattr, $vlabel ) = array_map( 'trim', explode( ':', $vlabel, 2 ) );
			$vattr                  = trim( preg_replace( '/\s*\(interno\)\s*/iu', '', $vattr ) );
		}
		if ( '0' !== $vid && '' === $vattr ) {
			$vattr = (string) $supplier['variant_attr'];
		}

		$tax = trim( $g( 'tax' ) );
		$tax = '' === $tax ? (float) $supplier['tax_default'] : Ship_Sheep_Plugin::num( $tax );

		$images = array();
		if ( ! empty( $m['images'] ) ) {
			foreach ( self::split( self::values( $rec, $m['images'], $src ), $cfg['sep']['images'] ?? ',' ) as $u ) {
				$u = esc_url_raw( $u );
				if ( $u && ! in_array( $u, $images, true ) ) {
					$images[] = $u;
				}
			}
		}

		$stock_raw = $g( 'stock' );
		return array(
			'id'     => mb_substr( $id, 0, 64 ),
			'vid'    => mb_substr( $vid, 0, 64 ),
			'vattr'  => $vattr,
			'vlabel' => $vlabel,
			'ref'    => trim( $g( 'ref' ) ),
			'ean'    => self::ean( $g( 'ean' ) ),
			'name'   => trim( preg_replace( '/\s+/u', ' ', html_entity_decode( $g( 'name' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ),
			'desc'   => $g( 'description' ),
			'short'  => $g( 'short' ),
			'brand'  => trim( html_entity_decode( $g( 'brand' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ),
			'cost'   => round( Ship_Sheep_Plugin::num( $g( 'cost' ) ), 4 ),
			'rrp'    => round( Ship_Sheep_Plugin::num( $g( 'rrp' ) ), 2 ),
			'tax'    => $tax,
			'stock'  => '' === trim( $stock_raw ) && empty( $m['stock'] ) ? null : self::stock( $stock_raw, $supplier['stock_text_qty'] ?? 10 ),
			'active' => isset( $m['active'] ) && '' !== trim( (string) $m['active'] ) ? self::truthy( $g( 'active' ) ) : true,
			'weight' => round( Ship_Sheep_Plugin::num( $g( 'weight' ) ), 3 ),
			'cats'   => self::categories( $rec, $cfg, $supplier ),
			'images' => $images,
		);
	}

	/**
	 * IDs das categorias de um produto. No modo «names» os IDs são gerados a partir do caminho
	 * («Brinquedos > Vibradores» → ID de «Brinquedos» e ID de «Brinquedos > Vibradores»).
	 */
	private static function categories( $rec, array $cfg, array $supplier ) {
		$path = $cfg['map']['categories'] ?? '';
		if ( '' === trim( (string) $path ) ) {
			return array();
		}
		$list = self::split( self::values( $rec, $path, $cfg['source'] ), $cfg['sep']['categories'] ?? '#' );
		$out  = array();
		if ( 'names' !== $supplier['cat_mode'] ) {
			foreach ( $list as $c ) {
				$c = trim( $c );
				if ( '' !== $c ) {
					$out[] = mb_substr( $c, 0, 40 );
				}
			}
			return array_values( array_unique( $out ) );
		}
		$sep = (string) $supplier['cat_path_sep'];
		foreach ( $list as $c ) {
			$levels = '' === $sep ? array( $c ) : array_filter( array_map( 'trim', explode( $sep, $c ) ), 'strlen' );
			$trail  = array();
			$parent = '0';
			foreach ( $levels as $name ) {
				$name    = html_entity_decode( $name, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				$trail[] = mb_strtolower( $name );
				$id      = 'n' . sprintf( '%u', crc32( implode( '>', $trail ) ) );
				if ( ! isset( self::$name_cats[ $id ] ) ) {
					self::$name_cats[ $id ] = array(
						'p' => $parent,
						'n' => $name,
					);
				}
				$out[]  = $id;
				$parent = $id;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Registo do feed de stock.
	 */
	public static function stock_row( $rec, array $cfg, array $supplier ) {
		$m   = (array) $cfg['map'];
		$src = $cfg['source'];
		$id  = isset( $m['id'] ) ? trim( self::first( $rec, $m['id'], $src ) ) : '';
		if ( '' === $id ) {
			return null;
		}
		$vid = isset( $m['variant_id'] ) ? trim( self::first( $rec, $m['variant_id'], $src ) ) : '';
		return array(
			'id'    => mb_substr( $id, 0, 64 ),
			'vid'   => '' === $vid ? '0' : mb_substr( $vid, 0, 64 ),
			'ref'   => isset( $m['ref'] ) ? trim( self::first( $rec, $m['ref'], $src ) ) : '',
			'ean'   => isset( $m['ean'] ) ? self::ean( self::first( $rec, $m['ean'], $src ) ) : '',
			'stock' => self::stock( isset( $m['stock'] ) ? self::first( $rec, $m['stock'], $src ) : '', $supplier['stock_text_qty'] ?? 10 ),
		);
	}

	/**
	 * Registo do feed de categorias.
	 */
	public static function category_row( $rec, array $cfg ) {
		$m   = (array) $cfg['map'];
		$src = $cfg['source'];
		$id  = isset( $m['id'] ) ? trim( self::first( $rec, $m['id'], $src ) ) : '';
		if ( '' === $id ) {
			return null;
		}
		return array(
			'id'   => mb_substr( $id, 0, 40 ),
			'p'    => isset( $m['parent'] ) ? trim( self::first( $rec, $m['parent'], $src ) ) : '',
			'n'    => isset( $m['name'] ) ? trim( html_entity_decode( self::first( $rec, $m['name'], $src ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) : $id,
		);
	}
}
