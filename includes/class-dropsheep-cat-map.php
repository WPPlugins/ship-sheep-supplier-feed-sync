<?php
/**
 * Mapeamento categorias do fornecedor → categorias da loja: sugestões automáticas.
 *
 * O mapeamento em si é guardado por Ship_Sheep_Creator (opção dropsheep_cat_map, por fornecedor). Sugestões:
 *  1. Pelo nome: nome do fornecedor (original e traduzido) igual ou contido no nome de uma categoria
 *     da loja, de preferência dentro da categoria para onde vai a categoria-mãe.
 *  2. Pelos produtos que já estão na loja: categoria (mais específica) onde estão quase todos
 *     os produtos que, no fornecedor, pertencem a essa categoria.
 *
 * Uma categoria sem mapeamento não é um problema quando a categoria-mãe está mapeada: os produtos
 * recebem as categorias de todos os níveis do fornecedor (o feed costuma incluir os antepassados).
 */

defined( 'ABSPATH' ) || exit;

final class Ship_Sheep_Cat_Map {

	const TR_OPT = 'dropsheep_cat_tr_';

	const STOP = array( 'de', 'del', 'la', 'el', 'los', 'las', 'y', 'e', 'o', 'a', 'para', 'com', 'con', 'do', 'da', 'dos', 'das', 'em', 'en', 'por', 'the', 'and', 'of', 'no', 'na', 'nos', 'nas', 'al', 'as', 'os' );

	/* ------------------------------------------------------------------ */
	/* Utilitários                                                         */
	/* ------------------------------------------------------------------ */

	public static function norm( $s ) {
		$s = remove_accents( html_entity_decode( (string) $s, ENT_QUOTES, 'UTF-8' ) );
		$s = strtolower( $s );
		return trim( preg_replace( '/[^a-z0-9]+/', ' ', $s ) );
	}

	/** Palavras significativas, no singular aproximado. */
	public static function tokens( $s ) {
		$out = array();
		foreach ( explode( ' ', self::norm( $s ) ) as $w ) {
			if ( '' === $w || in_array( $w, self::STOP, true ) ) {
				continue;
			}
			if ( strlen( $w ) > 4 && 'es' === substr( $w, -2 ) && ! in_array( substr( $w, -3, 1 ), array( 'a', 'e', 'i', 'o', 'u' ), true ) ) {
				$w = substr( $w, 0, -2 ); // dildoes, collares → collar
			} elseif ( strlen( $w ) > 3 && 's' === substr( $w, -1 ) ) {
				$w = substr( $w, 0, -1 );
			}
			$out[ $w ] = true;
		}
		return array_keys( $out );
	}

	/**
	 * Categorias da loja: [id => ['id','name','parent','path','depth','anc' => [ids dos antepassados]]].
	 */
	public static function wc_tree() {
		$terms = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false ) );
		if ( is_wp_error( $terms ) ) {
			return array();
		}
		$by = array();
		foreach ( $terms as $t ) {
			$by[ (int) $t->term_id ] = $t;
		}
		$out = array();
		foreach ( $by as $id => $t ) {
			$anc  = array();
			$path = array( $t->name );
			$p    = (int) $t->parent;
			$g    = 0;
			while ( $p && isset( $by[ $p ] ) && $g++ < 10 ) {
				$anc[] = $p;
				array_unshift( $path, $by[ $p ]->name );
				$p = (int) $by[ $p ]->parent;
			}
			$out[ $id ] = array(
				'id'     => $id,
				'name'   => html_entity_decode( $t->name, ENT_QUOTES, 'UTF-8' ),
				'parent' => (int) $t->parent,
				'path'   => html_entity_decode( implode( ' › ', $path ), ENT_QUOTES, 'UTF-8' ),
				'depth'  => count( $path ),
				'anc'    => $anc,
				'root'   => $anc ? end( $anc ) : $id,
				'count'  => (int) $t->count,
				'tok'    => self::tokens( $t->name ),
				'norm'   => self::norm( $t->name ),
			);
		}
		return $out;
	}

	/**
	 * Nomes das categorias do fornecedor traduzidos (guardados para não gastar quota).
	 *
	 * @param bool $fetch Traduzir os que faltam, se o serviço estiver disponível.
	 * @return array [id => nome traduzido]
	 */
	public static function translated( $sid, array $paths, $fetch = true ) {
		// Tradução automática dos nomes das categorias: Dropsheep Pro.
		$tr = get_option( self::TR_OPT . (int) $sid, array() );
		return is_array( $tr ) ? $tr : array();
	}

	/**
	 * Em que categorias da loja estão os produtos que já existem, por categoria do fornecedor.
	 *
	 * @return array [ 'pairs' => [cat => [wc => n]], 'total' => [cat => n] ]
	 */
	public static function cooccurrence( $sid ) {
		global $wpdb;
		$pairs  = array();
		$total  = array();
		$prefix = (int) $sid . '-';
		$store  = array();
		foreach ( Ship_Sheep_Catalog::store_map() as $uid => $pid ) {
			if ( 0 === strpos( (string) $uid, $prefix ) ) {
				$store[ (string) $uid ] = (int) $pid;
			}
		}
		if ( ! $store ) {
			return array( 'pairs' => $pairs, 'total' => $total );
		}
		$seen = array();
		foreach ( array_chunk( array_keys( $store ), 500 ) as $chunk ) {
			$in   = implode( ',', array_map( function ( $u ) use ( $wpdb ) { return $wpdb->prepare( '%s', $u ); }, $chunk ) );
			$rows = $wpdb->get_results( 'SELECT uid, cats FROM ' . Ship_Sheep_Catalog::table() . " WHERE uid IN ({$in})", ARRAY_A ); // phpcs:ignore WordPress.DB -- plugin table, values prepared.
			foreach ( $rows as $r ) {
				$pid = $store[ $r['uid'] ];
				if ( isset( $seen[ $pid ] ) ) {
					continue;
				}
				$seen[ $pid ] = true;
				$wcs          = array_unique( array_map( 'intval', wc_get_product_term_ids( $pid, 'product_cat' ) ) );
				foreach ( array_unique( array_filter( explode( '#', (string) $r['cats'] ), 'strlen' ) ) as $c ) {
					$total[ $c ] = ( $total[ $c ] ?? 0 ) + 1;
					foreach ( $wcs as $w ) {
						$pairs[ $c ][ $w ] = ( $pairs[ $c ][ $w ] ?? 0 ) + 1;
					}
				}
			}
		}
		return array(
			'pairs' => $pairs,
			'total' => $total,
		);
	}

	/** Número de artigos do catálogo em cada categoria do fornecedor. */
	public static function catalog_counts( $sid ) {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT cats FROM ' . Ship_Sheep_Catalog::table() . ' WHERE supplier_id = %d', $sid ) ) as $cs ) { // phpcs:ignore WordPress.DB -- plugin table, values prepared.
			foreach ( array_unique( array_filter( explode( '#', (string) $cs ), 'strlen' ) ) as $c ) {
				$out[ $c ] = ( $out[ $c ] ?? 0 ) + 1;
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Sugestões                                                           */
	/* ------------------------------------------------------------------ */

	/**
	 * Sugestão para cada categoria do fornecedor.
	 *
	 * @return array [cat => ['id' => wc_term_id, 'why' => 'nome'|'produtos', 'note' => texto]]
	 */
	public static function suggestions( array $paths, array $wc, array $tr, array $co, array $map ) {
		// Processa por profundidade: a sugestão do pai orienta a dos filhos.
		uasort(
			$paths,
			function ( $a, $b ) {
				return $a['depth'] <=> $b['depth'];
			}
		);
		$out = array();
		foreach ( $paths as $lc => $p ) {
			$par    = (string) $p['parent'];
			$par_wc = 0;
			if ( '' !== $par ) {
				if ( ! empty( $map[ $par ] ) ) {
					$par_wc = (int) $map[ $par ];
				} elseif ( ! empty( $out[ $par ]['id'] ) ) {
					$par_wc = (int) $out[ $par ]['id'];
				}
			}
			// Ordem: nome igual > quase todos os produtos da loja numa categoria > nome parecido > produtos.
			$name = self::by_name( $p['name'], $tr[ $lc ] ?? '', $wc, $par_wc );
			$prod = self::by_products( $lc, $co, $wc, $par_wc );
			$s    = null;
			if ( $name && $name['base'] >= 6 ) {
				$s = $name;
			} elseif ( $prod && $prod['strong'] ) {
				$s = $prod;
			} elseif ( $name ) {
				$s = $name;
			} elseif ( $prod ) {
				$s = $prod;
			}
			if ( $s ) {
				unset( $s['score'], $s['base'], $s['strong'] );
				$out[ $lc ] = $s;
			}
		}
		return $out;
	}

	private static function by_name( $es, $pt, array $wc, $par_wc ) {
		$names = array_values( array_filter( array_unique( array( self::norm( $es ), self::norm( $pt ) ) ) ) );
		$toks  = array();
		foreach ( array( $es, $pt ) as $n ) {
			if ( '' !== trim( (string) $n ) ) {
				$toks[] = self::tokens( $n );
			}
		}
		// «Sin …» / «Sem …» é o contrário do nome (ex.: «Sin Dildo» não é «Dildos»).
		foreach ( $toks as $t ) {
			if ( array_intersect( $t, array( 'sin', 'sem' ) ) ) {
				return null;
			}
		}
		$par      = $par_wc && isset( $wc[ $par_wc ] ) ? $wc[ $par_wc ] : null;
		$grand    = $par && $par['parent'] ? $par['parent'] : 0;
		$best     = null;
		$score    = 0;
		$best_b   = 0;
		foreach ( $wc as $w ) {
			if ( $w['id'] === $par_wc || 'sem categoria' === $w['norm'] || 'uncategorized' === $w['norm'] ) {
				continue;
			}
			$s = 0;
			if ( in_array( $w['norm'], $names, true ) ) {
				$s = 10;
			} else {
				foreach ( $toks as $t ) {
					if ( ! $t || ! $w['tok'] ) {
						continue;
					}
					$common = count( array_intersect( $t, $w['tok'] ) );
					if ( ! $common ) {
						continue;
					}
					$j = $common / count( array_unique( array_merge( $t, $w['tok'] ) ) );
					if ( $common === count( $w['tok'] ) ) {
						// O nome da loja está todo contido no do fornecedor (ex.: «Vibradores Punto G» ⊃ «Ponto-G»).
						// Com as mesmas palavras, vale 6.
						$s = max( $s, 5 + $j );
					} elseif ( $j > 0.5 ) {
						$s = max( $s, 3 + $j );
					}
				}
				// Grafias muito próximas (ex.: «Monodosis» / «Monodoses»).
				$wj = implode( ' ', $w['tok'] );
				foreach ( $toks as $t ) {
					$n = implode( ' ', $t );
					if ( strlen( $n ) >= 6 && strlen( $wj ) >= 6 ) {
						similar_text( $n, $wj, $pct );
						if ( $pct >= 85 ) {
							$s = max( $s, 4.5 );
						}
					}
				}
			}
			if ( ! $s ) {
				continue;
			}
			$base = $s;
			if ( $par ) {
				if ( in_array( $par_wc, $w['anc'], true ) ) {
					$s += 4; // Dentro da categoria para onde vai a categoria-mãe.
					$s -= 0.01 * ( $w['depth'] - $par['depth'] ); // O mais próximo dela.
				} elseif ( $grand && in_array( $grand, $w['anc'], true ) ) {
					$s += 2; // Ao lado (mesma categoria de cima).
				} elseif ( $s >= 10 && $w['root'] === $par['root'] ) {
					$s += 0; // Nome igual, no mesmo ramo principal.
				} else {
					continue; // Noutro ramo da loja: não sugerir (ex.: «Acessórios» de BDSM ≠ Lingerie › Acessórios).
				}
			} else {
				$s -= 0.01 * $w['depth'];
			}
			if ( $s > $score ) {
				$score  = $s;
				$best   = $w;
				$best_b = $base;
			}
		}
		if ( ! $best ) {
			return null;
		}
		return array(
			'id'    => $best['id'],
			'why'   => 'nome',
			'note'  => $best_b >= 6 ? __( 'same name', 'ship-sheep-supplier-feed-sync' ) : __( 'similar name', 'ship-sheep-supplier-feed-sync' ),
			'score' => $score,
			'base'  => $best_b,
		);
	}

	private static function by_products( $lc, array $co, array $wc, $par_wc ) {
		$total = (int) ( $co['total'][ $lc ] ?? 0 );
		if ( $total < 2 || empty( $co['pairs'][ $lc ] ) ) {
			return null;
		}
		$best = null;
		foreach ( $co['pairs'][ $lc ] as $w => $n ) {
			if ( ! isset( $wc[ $w ] ) || $n < 2 || $n / $total < 0.75 || 'sem categoria' === $wc[ $w ]['norm'] ) {
				continue;
			}
			// A mais específica: mais funda; depois a que tem mais destes produtos; depois a mais pequena.
			if ( null === $best ) {
				$best = $w;
				continue;
			}
			$bd = $wc[ $best ]['depth'];
			$bn = $co['pairs'][ $lc ][ $best ];
			if ( $wc[ $w ]['depth'] > $bd || ( $wc[ $w ]['depth'] === $bd && ( $n > $bn || ( $n === $bn && $wc[ $w ]['count'] < $wc[ $best ]['count'] ) ) ) ) {
				$best = $w;
			}
		}
		if ( null === $best ) {
			return null;
		}
		// Se for a mesma categoria (ou uma de cima) da categoria-mãe, não acrescenta nada.
		if ( $par_wc && ( $best === $par_wc || ( isset( $wc[ $par_wc ] ) && in_array( $best, $wc[ $par_wc ]['anc'], true ) ) ) ) {
			return null;
		}
		$n = (int) $co['pairs'][ $lc ][ $best ];
		return array(
			'id'     => $best,
			'why'    => 'produtos',
			'note'   => sprintf( /* translators: %1$d: number, %2$d: number */ __( '%1$d of %2$d store products are here', 'ship-sheep-supplier-feed-sync' ), $n, $total ),
			'strong' => $n >= 5 && $n / $total >= 0.9,
		);
	}

	/**
	 * Todos os dados do ecrã de mapeamento de um fornecedor.
	 */
	public static function screen_data( $sid, $fetch_tr = true ) {
		$paths  = Ship_Sheep_Catalog::cat_paths( $sid );
		$wc     = self::wc_tree();
		$map    = Ship_Sheep_Creator::map( $sid );
		$tr     = self::translated( $sid, $paths, $fetch_tr );
		$co     = self::cooccurrence( $sid );
		$counts = self::catalog_counts( $sid );
		$sug    = self::suggestions( $paths, $wc, $tr, $co, $map );

		$rows = array();
		foreach ( $paths as $c => $p ) {
			$rows[] = array(
				'id'    => (string) $c,
				'name'  => $p['name'],
				'pt'    => isset( $tr[ $c ] ) && self::norm( $tr[ $c ] ) !== self::norm( $p['name'] ) ? $tr[ $c ] : '',
				'path'  => $p['path'],
				'depth' => (int) $p['depth'],
				'cnt'   => (int) ( $counts[ $c ] ?? 0 ),
				'store' => (int) ( $co['total'][ $c ] ?? 0 ),
				'map'   => array_key_exists( $c, $map ) ? (int) $map[ $c ] : null,
				'sug'   => isset( $sug[ $c ] ) ? (int) $sug[ $c ]['id'] : null,
				'why'   => isset( $sug[ $c ] ) ? $sug[ $c ]['note'] : '',
			);
		}
		usort(
			$rows,
			function ( $a, $b ) {
				return strnatcasecmp( $a['path'], $b['path'] );
			}
		);

		$wc_list = array_values(
			array_map(
				function ( $w ) {
					return array( 'id' => $w['id'], 'path' => $w['path'] );
				},
				$wc
			)
		);
		usort(
			$wc_list,
			function ( $a, $b ) {
				return strnatcasecmp( $a['path'], $b['path'] );
			}
		);
		return array(
			'rows' => $rows,
			'wc'   => $wc_list,
		);
	}
}
