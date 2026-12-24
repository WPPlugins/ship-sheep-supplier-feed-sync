<?php
/**
 * Catálogo unificado de todos os fornecedores, numa tabela própria, para navegar e filtrar.
 *
 * Uma linha por produto do fornecedor (as variantes ficam agregadas no JSON «data»). O mesmo
 * produto em vários fornecedores é reconhecido pelo EAN (coluna «grp»): na vista agrupada aparece
 * uma só vez, com o fornecedor mais barato (com stock) e a indicação dos outros.
 *
 * A importação de cada fornecedor grava por cima das linhas existentes e apaga no fim as que
 * desapareceram, para o catálogo nunca ficar vazio a meio.
 */

defined( 'ABSPATH' ) || exit;

final class Ship_Sheep_Catalog {

	const HOOK_CRON    = 'dropsheep_cron_catalog';
	const HOOK_IMPORT  = 'dropsheep_catalog_import';
	const HOOK_REPRICE = 'dropsheep_catalog_reprice';
	const META         = 'dropsheep_catalog_meta';
	const STORE_CACHE  = 'dropsheep_catalog_store_map';

	public static function init() {
		add_action( self::HOOK_CRON, array( __CLASS__, 'cron' ) );
		add_action( self::HOOK_IMPORT, array( __CLASS__, 'import' ) );
		add_action( self::HOOK_REPRICE, array( __CLASS__, 'reprice' ) );
		add_action( 'ship_sheep_feed_refreshed', array( __CLASS__, 'on_feed_refreshed' ), 10, 3 );
		add_action( 'admin_init', array( __CLASS__, 'ensure' ) );
		add_action( 'woocommerce_update_product', array( __CLASS__, 'flush_store_map' ) );
		add_action( 'woocommerce_new_product', array( __CLASS__, 'flush_store_map' ) );
		add_action( 'trashed_post', array( __CLASS__, 'flush_store_map' ) );
	}

	public static function table() {
		return Ship_Sheep_Plugin::table( 'catalog' );
	}

	public static function create_table() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			'CREATE TABLE ' . self::table() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			supplier_id int(10) unsigned NOT NULL,
			pid varchar(64) NOT NULL,
			uid varchar(80) NOT NULL,
			name varchar(255) NOT NULL DEFAULT '',
			brand varchar(100) NOT NULL DEFAULT '',
			ref varchar(64) NOT NULL DEFAULT '',
			ean varchar(20) NOT NULL DEFAULT '',
			grp varchar(20) NOT NULL DEFAULT '',
			cost_min decimal(12,4) NOT NULL DEFAULT 0,
			cost_max decimal(12,4) NOT NULL DEFAULT 0,
			rrp decimal(12,2) NOT NULL DEFAULT 0,
			tax decimal(5,2) NOT NULL DEFAULT 0,
			price decimal(12,2) NOT NULL DEFAULT 0,
			stock int(11) NOT NULL DEFAULT 0,
			combos smallint(5) unsigned NOT NULL DEFAULT 0,
			cats varchar(1000) NOT NULL DEFAULT '',
			image varchar(500) NOT NULL DEFAULT '',
			data longtext NOT NULL,
			seen varchar(20) NOT NULL DEFAULT '',
			updated datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY sp (supplier_id,pid),
			UNIQUE KEY uid (uid),
			KEY grp (grp,price),
			KEY brand (brand),
			KEY stock (stock),
			KEY price (price)
			) {$charset};"
		);
	}

	public static function uid( $sid, $pid ) {
		return (int) $sid . '-' . (string) $pid;
	}

	/* ------------------------------------------------------------------ */
	/* Agendamento                                                         */
	/* ------------------------------------------------------------------ */

	public static function ensure() {
		if ( ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}
		if ( Ship_Sheep_Plugin::get( 'catalog_enabled' ) && Ship_Sheep_Suppliers::enabled_ids() ) {
			if ( ! as_has_scheduled_action( self::HOOK_CRON ) ) {
				$utc = Ship_Sheep_Plugin::utc_hour( Ship_Sheep_Plugin::get( 'catalog_hour' ) );
				as_schedule_cron_action( time(), sprintf( '0 %d * * *', $utc ), self::HOOK_CRON, array(), SHIP_SHEEP_GROUP );
			}
		} elseif ( as_has_scheduled_action( self::HOOK_CRON ) ) {
			as_unschedule_all_actions( self::HOOK_CRON );
		}
	}

	public static function reschedule() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK_CRON );
		}
		self::ensure();
	}

	/**
	 * Importação diária: um fornecedor de cada vez, em ações separadas.
	 */
	public static function cron() {
		foreach ( Ship_Sheep_Suppliers::enabled_ids() as $sid ) {
			self::queue_import( $sid );
		}
	}

	/**
	 * Agenda a importação de um fornecedor (0 = todos os ativos).
	 */
	public static function queue_import( $sid = 0 ) {
		$ids = $sid ? array( (int) $sid ) : Ship_Sheep_Suppliers::enabled_ids();
		if ( ! $ids ) {
			return new WP_Error( 'dropsheep_no_supplier', __( 'There are no active suppliers.', 'ship-sheep-supplier-feed-sync' ) );
		}
		$meta = self::meta_all();
		foreach ( $ids as $id ) {
			if ( get_transient( 'dropsheep_lock_catalog_' . $id ) ) {
				continue;
			}
			if ( ! as_has_scheduled_action( self::HOOK_IMPORT, array( $id ), SHIP_SHEEP_GROUP ) ) {
				as_enqueue_async_action( self::HOOK_IMPORT, array( $id ), SHIP_SHEEP_GROUP );
			}
			$meta[ $id ]['status'] = 'queued';
		}
		update_option( self::META, $meta, false );
		return true;
	}

	public static function meta_all() {
		$m = get_option( self::META, array() );
		return is_array( $m ) ? $m : array();
	}

	/**
	 * Estado da importação de cada fornecedor (com deteção de importações interrompidas).
	 */
	public static function meta( $sid = null ) {
		$all     = self::meta_all();
		$changed = false;
		$out     = array();
		foreach ( Ship_Sheep_Suppliers::all() as $id => $s ) {
			$m      = wp_parse_args(
				$all[ $id ] ?? array(),
				array(
					'status'   => 'empty',
					'time'     => 0,
					'products' => 0,
					'combos'   => 0,
					'duration' => 0,
					'message'  => '',
				)
			);
			$locked = (bool) get_transient( 'dropsheep_lock_catalog_' . $id );
			$dead   = ( 'running' === $m['status'] && ! $locked )
				|| ( 'queued' === $m['status'] && ! $locked && function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( self::HOOK_IMPORT, array( $id ), SHIP_SHEEP_GROUP ) );
			if ( $dead ) {
				$m['status']  = 'error';
				$m['message'] = __( 'The import stopped before finishing. Try again; if it happens again, check the PHP error log (memory may be short).', 'ship-sheep-supplier-feed-sync' );
				$all[ $id ]   = $m;
				$changed      = true;
			}
			$m['id']      = (int) $id;
			$m['name']    = $s['name'];
			$m['enabled'] = $s['enabled'];
			$m['color']   = $s['color'];
			$out[ $id ]   = $m;
		}
		if ( $changed ) {
			update_option( self::META, $all, false );
		}
		return null === $sid ? $out : ( $out[ (int) $sid ] ?? null );
	}

	private static function set_meta( $sid, array $m ) {
		$all         = self::meta_all();
		$all[ $sid ] = array_merge( $all[ $sid ] ?? array(), $m );
		update_option( self::META, $all, false );
	}

	/* ------------------------------------------------------------------ */
	/* Importação                                                          */
	/* ------------------------------------------------------------------ */

	/**
	 * Importa o catálogo de um fornecedor.
	 *
	 * @return array|WP_Error
	 */
	public static function import( $sid, $refresh = true ) {
		global $wpdb;
		$sid = (int) $sid;
		$s   = Ship_Sheep_Suppliers::get( $sid );
		if ( ! $s ) {
			return new WP_Error( 'dropsheep_supplier', __( 'Supplier not found.', 'ship-sheep-supplier-feed-sync' ) );
		}
		$lock = 'dropsheep_lock_catalog_' . $sid;
		if ( get_transient( $lock ) ) {
			return new WP_Error( 'dropsheep_locked', __( 'A catalog import for this supplier is already running.', 'ship-sheep-supplier-feed-sync' ) );
		}
		set_transient( $lock, 1, 30 * MINUTE_IN_SECONDS );
		if ( function_exists( 'wc_set_time_limit' ) ) {
			wc_set_time_limit( 900 );
		}
		wp_raise_memory_limit( 'admin' );
		$t0 = microtime( true );
		self::set_meta( $sid, array( 'status' => 'running', 'message' => '' ) );

		$fail = function ( $msg ) use ( $sid, $lock, $s ) {
			self::set_meta( $sid, array( 'status' => 'error', 'message' => $msg ) );
			delete_transient( $lock );
			Ship_Sheep_Plugin::notify( __( 'Catalog import failed (', 'ship-sheep-supplier-feed-sync' ) . $s['name'] . ')', $msg );
			return new WP_Error( 'dropsheep_catalog', $msg );
		};

		// 1. Feeds.
		if ( ! Ship_Sheep_Suppliers::feed_ready( $s, 'products' ) ) {
			return $fail( __( 'The product feed is not set up.', 'ship-sheep-supplier-feed-sync' ) );
		}
		$file = Ship_Sheep_Source::file( $sid, 'products' );
		if ( $refresh || ! file_exists( $file ) ) {
			$r = Ship_Sheep_Feed::refresh_products( $sid );
			if ( is_wp_error( $r ) ) {
				return $fail( __( 'Product feed: ', 'ship-sheep-supplier-feed-sync' ) . $r->get_error_message() );
			}
		}
		$stock = Ship_Sheep_Feed::load( $sid, 'stock' );
		if ( ! $stock || ( $refresh && Ship_Sheep_Suppliers::feed_ready( $s, 'stock' ) ) ) {
			$stock = Ship_Sheep_Feed::refresh_stock( $sid );
			if ( is_wp_error( $stock ) ) {
				$stock = array( 'map' => array() ); // O catálogo usa o stock do feed de produtos.
			}
		}
		Ship_Sheep_Mapper::$name_cats = array();
		$cat_tree              = 'names' === $s['cat_mode'] ? array() : self::load_categories( $s, $refresh );

		// 2. Leitura e agregação.
		$items = self::parse( $s, $file, (array) $stock['map'] );
		if ( is_wp_error( $items ) ) {
			return $fail( $items->get_error_message() );
		}
		$minp = (int) $s['min_products'];
		if ( $minp && count( $items ) < $minp ) {
			return $fail( sprintf( /* translators: %1$d: number, %2$d: number */ __( 'The feed has only %1$d active products (configured minimum: %2$d). Import aborted for safety.', 'ship-sheep-supplier-feed-sync' ), count( $items ), $minp ) );
		}
		if ( 'names' === $s['cat_mode'] ) {
			$cat_tree = Ship_Sheep_Mapper::$name_cats;
		}

		// 3. Gravação (por cima das linhas existentes).
		$table  = self::table();
		$token  = substr( md5( uniqid( '', true ) ), 0, 16 );
		$now    = current_time( 'mysql', true );
		$buffer = array();
		$combos = 0;
		$facets = array(
			'brands' => array(),
			'cats'   => array(),
		);
		foreach ( $items as $pid => $it ) {
			$pid     = (string) $pid;
			$combos += count( $it['sizes'] );
			if ( '' !== $it['brand'] ) {
				$facets['brands'][ $it['brand'] ] = ( $facets['brands'][ $it['brand'] ] ?? 0 ) + 1;
			}
			foreach ( $it['cats'] as $c ) {
				$facets['cats'][ $c ] = ( $facets['cats'][ $c ] ?? 0 ) + 1;
			}
			$cost  = 'min' === Ship_Sheep_Plugin::get( 'combo_price' ) ? $it['cost_min'] : $it['cost_max'];
			$calc  = Ship_Sheep_Pricing::calculate(
				array(
					'c' => $cost,
					'p' => $it['rrp'],
					't' => $it['tax'],
				),
				0,
				$s
			);
			$ean   = $it['sizes'] ? '' : $it['ean'];
			$cats  = $it['cats'] ? '#' . implode( '#', $it['cats'] ) . '#' : '';
			$buffer[] = $wpdb->prepare(
				'(%d,%s,%s,%s,%s,%s,%s,%s,%f,%f,%f,%f,%f,%d,%d,%s,%s,%s,%s,%s)',
				$sid,
				$pid,
				self::uid( $sid, $pid ),
				mb_substr( $it['name'], 0, 255 ),
				mb_substr( $it['brand'], 0, 100 ),
				mb_substr( $it['ref'], 0, 64 ),
				$ean,
				$ean,
				$it['cost_min'],
				$it['cost_max'],
				$it['rrp'],
				$it['tax'],
				$calc ? $calc['gross'] : 0,
				$it['stock'],
				count( $it['sizes'] ),
				mb_substr( $cats, 0, 1000 ),
				mb_substr( $it['images'] ? $it['images'][0] : '', 0, 500 ),
				wp_json_encode(
					array(
						'images' => $it['images'],
						'sizes'  => $it['sizes'],
						'desc'   => $it['desc'],
						'short'  => $it['short'],
						'weight' => $it['weight'],
					)
				),
				$token,
				$now
			);
			if ( count( $buffer ) >= 100 && ! self::flush_insert( $buffer ) ) {
				return $fail( __( 'Error saving the catalog: ', 'ship-sheep-supplier-feed-sync' ) . $wpdb->last_error );
			}
		}
		if ( $buffer && ! self::flush_insert( $buffer ) ) {
			return $fail( __( 'Error saving the catalog: ', 'ship-sheep-supplier-feed-sync' ) . $wpdb->last_error );
		}
		$count = count( $items );
		unset( $items );
		// Produtos que saíram do feed.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE supplier_id = %d AND seen <> %s", $sid, $token ) ); // phpcs:ignore WordPress.DB -- plugin table, values prepared.

		// 4. Facetas.
		ksort( $facets['brands'], SORT_NATURAL | SORT_FLAG_CASE );
		update_option(
			'dropsheep_facets_' . $sid,
			array(
				'brands' => $facets['brands'],
				'cats'   => self::build_tree( $cat_tree, $facets['cats'] ),
			),
			false
		);

		self::set_meta(
			$sid,
			array(
				'status'   => 'done',
				'time'     => time(),
				'products' => $count,
				'combos'   => $combos,
				'duration' => round( microtime( true ) - $t0, 1 ),
				'message'  => '',
			)
		);
		self::flush_store_map();
		delete_transient( $lock );
		do_action( 'ship_sheep_catalog_imported', $sid );
		return self::meta( $sid );
	}

	private static function flush_insert( array &$buffer ) {
		global $wpdb;
		$sql    = 'INSERT INTO ' . self::table() . ' (supplier_id,pid,uid,name,brand,ref,ean,grp,cost_min,cost_max,rrp,tax,price,stock,combos,cats,image,data,seen,updated) VALUES '
			. implode( ',', $buffer )
			. ' ON DUPLICATE KEY UPDATE name=VALUES(name),brand=VALUES(brand),ref=VALUES(ref),ean=VALUES(ean),grp=VALUES(grp),cost_min=VALUES(cost_min),cost_max=VALUES(cost_max),rrp=VALUES(rrp),tax=VALUES(tax),price=VALUES(price),stock=VALUES(stock),combos=VALUES(combos),cats=VALUES(cats),image=VALUES(image),data=VALUES(data),seen=VALUES(seen),updated=VALUES(updated)';
		$ok     = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB -- plugin table, values prepared.
		$buffer = array();
		return false !== $ok;
	}

	/**
	 * Lê o feed de produtos completo e agrega as variantes por produto.
	 *
	 * @return array|WP_Error [id => item]
	 */
	public static function parse( array $s, $file, array $stock_map = array() ) {
		$cfg = $s['feeds']['products'];
		$gen = Ship_Sheep_Source::records( $cfg, $file );
		if ( is_wp_error( $gen ) ) {
			return $gen;
		}
		$items = array();
		foreach ( $gen as $rec ) {
			$row = Ship_Sheep_Mapper::product( $rec, $cfg, $s );
			if ( ! $row || ! $row['active'] ) {
				continue;
			}
			$id    = $row['id'];
			$vid   = $row['vid'];
			$key   = Ship_Sheep_Feed::key( $id, $vid );
			$stock = isset( $stock_map[ $key ] ) ? (int) $stock_map[ $key ] : (int) $row['stock'];
			$desc  = self::clean_html( $row['desc'] );

			if ( ! isset( $items[ $id ] ) ) {
				$items[ $id ] = array(
					'name'     => $row['name'],
					'brand'    => $row['brand'],
					'ref'      => '0' === $vid ? $row['ref'] : '',
					'ean'      => '0' === $vid ? $row['ean'] : '',
					'desc'     => $desc,
					'short'    => self::clean_html( $row['short'] ),
					'tax'      => $row['tax'],
					'weight'   => $row['weight'],
					'cats'     => $row['cats'],
					'images'   => $row['images'],
					'cost_min' => $row['cost'],
					'cost_max' => $row['cost'],
					'rrp'      => $row['rrp'],
					'stock'    => 0,
					'sizes'    => array(),
				);
			}
			$it = &$items[ $id ];
			// Nos produtos com variantes, imagens e descrição vêm muitas vezes só numa das linhas.
			if ( ! $it['images'] && $row['images'] ) {
				$it['images'] = $row['images'];
			}
			if ( '' === $it['desc'] && '' !== $desc ) {
				$it['desc'] = $desc;
			}
			if ( ! $it['cats'] && $row['cats'] ) {
				$it['cats'] = $row['cats'];
			}
			if ( ! $it['weight'] ) {
				$it['weight'] = $row['weight'];
			}
			if ( '' === $it['brand'] ) {
				$it['brand'] = $row['brand'];
			}

			if ( '0' !== $vid ) {
				$it['sizes'][] = array(
					'c' => $vid,
					'a' => '' !== $row['vattr'] ? $row['vattr'] : (string) $s['variant_attr'],
					'v' => '' !== $row['vlabel'] ? $row['vlabel'] : $vid,
					'r' => $row['ref'],
					'e' => $row['ean'],
					'k' => $row['cost'],
					'p' => $row['rrp'],
					's' => $stock,
				);
				if ( 1 === count( $it['sizes'] ) ) {
					$it['cost_min'] = $row['cost'];
					$it['cost_max'] = $row['cost'];
					$it['rrp']      = $row['rrp'];
					$it['stock']    = 0;
				}
				$it['cost_min'] = min( $it['cost_min'], $row['cost'] );
				$it['cost_max'] = max( $it['cost_max'], $row['cost'] );
				$it['rrp']      = max( $it['rrp'], $row['rrp'] );
				$it['stock']   += $stock;
			} else {
				$it['stock'] = $stock;
			}
			unset( $it );
		}
		return $items;
	}

	/**
	 * Limpa o HTML das descrições: «\n» literais, estilos, spans e parágrafos vazios.
	 */
	public static function clean_html( $html ) {
		$html = str_replace( array( '\\r\\n', '\\n', '\\r', '\\t' ), array( "\n", "\n", '', ' ' ), (string) $html );
		$html = preg_replace( '/\s(style|class|id|lang|dir|align)="[^"]*"/i', '', $html );
		$html = preg_replace( '#</?span[^>]*>#i', '', $html );
		$html = wp_kses(
			$html,
			array_fill_keys( array( 'p', 'br', 'strong', 'b', 'em', 'i', 'u', 'ul', 'ol', 'li', 'h2', 'h3', 'h4', 'table', 'tr', 'td', 'th', 'tbody', 'thead' ), array() )
		);
		$html = preg_replace( '#<p>(\s|&nbsp;|<br\s*/?>)*</p>#i', '', $html );
		$html = preg_replace( "/\n{3,}/", "\n\n", $html );
		return trim( $html );
	}

	/* ------------------------------------------------------------------ */
	/* Categorias                                                          */
	/* ------------------------------------------------------------------ */

	/**
	 * @return array [id => ['p' => pai, 'n' => nome]]
	 */
	private static function load_categories( array $s, $refresh ) {
		if ( ! Ship_Sheep_Suppliers::feed_ready( $s, 'categories' ) ) {
			return array();
		}
		$cfg  = $s['feeds']['categories'];
		$file = Ship_Sheep_Source::file( $s['id'], 'categories' );
		if ( $refresh || ! file_exists( $file ) ) {
			$r = Ship_Sheep_Source::download( $cfg, $s['id'], 'categories' );
			if ( is_wp_error( $r ) && ! file_exists( $file ) ) {
				return array();
			}
		}
		$gen = Ship_Sheep_Source::records( $cfg, $file );
		if ( is_wp_error( $gen ) ) {
			return array();
		}
		$out = array();
		foreach ( $gen as $rec ) {
			$row = Ship_Sheep_Mapper::category_row( $rec, $cfg );
			if ( $row ) {
				$out[ $row['id'] ] = array(
					'p' => $row['p'],
					'n' => $row['n'],
				);
			}
		}
		return $out;
	}

	/**
	 * Árvore de categorias com contagens, só com as que têm produtos.
	 * Categorias usadas pelos produtos mas sem entrada no feed de categorias aparecem na raiz.
	 */
	private static function build_tree( array $cats, array $counts ) {
		foreach ( $counts as $id => $n ) {
			if ( ! isset( $cats[ $id ] ) ) {
				$cats[ $id ] = array(
					'p' => '',
					'n' => 'Categoria ' . $id,
				);
			}
		}
		$children = array();
		foreach ( $cats as $id => $c ) {
			$p                       = isset( $cats[ $c['p'] ] ) && (string) $c['p'] !== (string) $id ? (string) $c['p'] : '';
			$children[ $p ][]        = (string) $id;
		}
		// Contagem de uma categoria = os seus produtos (o feed já costuma incluir os antepassados).
		$build = function ( $parent, $depth ) use ( &$build, $cats, $children, $counts ) {
			$out = array();
			if ( $depth > 12 ) {
				return $out;
			}
			foreach ( $children[ $parent ] ?? array() as $id ) {
				$kids = $build( $id, $depth + 1 );
				$n    = (int) ( $counts[ $id ] ?? 0 );
				if ( ! $n && ! $kids ) {
					continue;
				}
				$out[] = array(
					'id'       => (string) $id,
					'n'        => $cats[ $id ]['n'],
					'count'    => $n,
					'children' => $kids,
				);
			}
			usort(
				$out,
				function ( $a, $b ) {
					return strnatcasecmp( $a['n'], $b['n'] );
				}
			);
			return $out;
		};
		return $build( '', 0 );
	}

	/**
	 * Caminho completo de cada categoria de um fornecedor.
	 *
	 * @return array [id => ['name','path','parent','depth']]
	 */
	public static function cat_paths( $sid ) {
		$out  = array();
		$walk = function ( $nodes, $parent, $trail ) use ( &$walk, &$out ) {
			foreach ( $nodes as $n ) {
				$t                      = array_merge( $trail, array( $n['n'] ) );
				$out[ (string) $n['id'] ] = array(
					'name'   => $n['n'],
					'path'   => implode( ' › ', $t ),
					'parent' => (string) $parent,
					'depth'  => count( $t ),
				);
				$walk( $n['children'] ?? array(), $n['id'], $t );
			}
		};
		$f = get_option( 'dropsheep_facets_' . (int) $sid, array() );
		$walk( $f['cats'] ?? array(), '', array() );
		return $out;
	}

	public static function facets( $sid ) {
		$f = get_option( 'dropsheep_facets_' . (int) $sid, array() );
		if ( ! is_array( $f ) ) {
			return array();
		}
		// Categorias que o fornecedor só identifica por número («Categoria 12»): se já estiverem
		// mapeadas, mostra-se o nome da categoria da loja.
		if ( ! empty( $f['cats'] ) && class_exists( 'Ship_Sheep_Creator' ) ) {
			$map  = Ship_Sheep_Creator::map( $sid );
			$tr   = 'pt_PT' !== Ship_Sheep_I18n::locale();
			if ( $map || $tr ) {
				$name = function ( array $nodes ) use ( &$name, $map ) {
					foreach ( $nodes as $i => $n ) {
						$id = (string) $n['id'];
						// «Categoria 12» é gravado em português na importação (ver import_cats).
						if ( 'Categoria ' . $id === (string) $n['n'] ) {
							$t = ! empty( $map[ $id ] ) ? get_term( (int) $map[ $id ], 'product_cat' ) : null;
							/* translators: %s: category ID at the supplier. */
							$nodes[ $i ]['n'] = $t && ! is_wp_error( $t ) ? $t->name : sprintf( __( 'Category %s', 'ship-sheep-supplier-feed-sync' ), $id );
						}
						if ( ! empty( $n['children'] ) ) {
							$nodes[ $i ]['children'] = $name( $n['children'] );
						}
					}
					return $nodes;
				};
				$f['cats'] = $name( $f['cats'] );
			}
		}
		return $f;
	}

	/* ------------------------------------------------------------------ */
	/* Stock e preços                                                      */
	/* ------------------------------------------------------------------ */

	/**
	 * Mantém o stock do catálogo atualizado sempre que o stock de um fornecedor é lido.
	 */
	public static function on_feed_refreshed( $sid, $type, $data ) {
		if ( 'stock' === $type && ! empty( $data['map'] ) ) {
			self::update_stock( (int) $sid, $data );
		}
	}

	public static function update_stock( $sid, array $stock ) {
		global $wpdb;
		$table = self::table();
		if ( ! (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE supplier_id = %d", $sid ) ) ) { // phpcs:ignore WordPress.DB -- plugin table, values prepared.
			return;
		}
		$totals = array();
		foreach ( $stock['map'] as $key => $qty ) {
			list( $id, $vid ) = Ship_Sheep_Feed::split_key( $key );
			if ( '0' !== $vid ) {
				$totals[ $id ] = ( $totals[ $id ] ?? 0 ) + (int) $qty;
			} elseif ( ! isset( $stock['combos'][ $id ] ) ) {
				$totals[ $id ] = (int) $qty;
			}
		}
		foreach ( array_chunk( $totals, 500, true ) as $chunk ) {
			$case = '';
			$in   = array();
			foreach ( $chunk as $id => $qty ) {
				$case .= $wpdb->prepare( ' WHEN %s THEN %d', (string) $id, $qty );
				$in[]  = $wpdb->prepare( '%s', (string) $id );
			}
			$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET stock = CASE pid{$case} ELSE stock END WHERE supplier_id = %d AND pid IN (" . implode( ',', $in ) . ')', $sid ) ); // phpcs:ignore WordPress.DB -- plugin table, values prepared.
		}
	}

	/**
	 * Recalcula a coluna «price» (depois de mudar as regras de preço). Em lotes, no Action Scheduler.
	 */
	public static function queue_reprice() {
		if ( function_exists( 'as_enqueue_async_action' ) && ! as_has_scheduled_action( self::HOOK_REPRICE ) ) {
			as_enqueue_async_action( self::HOOK_REPRICE, array( 0 ), SHIP_SHEEP_GROUP );
		}
	}

	public static function reprice( $from = 0 ) {
		global $wpdb;
		$table = self::table();
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, supplier_id, cost_min, cost_max, rrp, tax FROM {$table} WHERE id > %d ORDER BY id ASC LIMIT 2000", (int) $from ), ARRAY_A ); // phpcs:ignore WordPress.DB -- plugin table, values prepared.
		if ( ! $rows ) {
			return;
		}
		$min  = 'min' === Ship_Sheep_Plugin::get( 'combo_price' );
		$case = '';
		$ids  = array();
		foreach ( $rows as $r ) {
			$calc  = Ship_Sheep_Pricing::calculate(
				array(
					'c' => (float) ( $min ? $r['cost_min'] : $r['cost_max'] ),
					'p' => (float) $r['rrp'],
					't' => (float) $r['tax'],
				),
				0,
				Ship_Sheep_Suppliers::get( $r['supplier_id'] )
			);
			$case .= sprintf( ' WHEN %d THEN %F', (int) $r['id'], $calc ? $calc['gross'] : 0 );
			$ids[] = (int) $r['id'];
		}
		$wpdb->query( "UPDATE {$table} SET price = CASE id{$case} ELSE price END WHERE id IN (" . implode( ',', $ids ) . ')' ); // phpcs:ignore WordPress.DB -- plugin table, values prepared.
		if ( count( $rows ) === 2000 ) {
			as_enqueue_async_action( self::HOOK_REPRICE, array( end( $ids ) ), SHIP_SHEEP_GROUP );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Produtos que já existem na loja                                     */
	/* ------------------------------------------------------------------ */

	/**
	 * @return array [uid => product_id] (o produto «pai» no caso das variações)
	 */
	public static function store_map() {
		$map = get_transient( self::STORE_CACHE );
		if ( is_array( $map ) ) {
			return $map;
		}
		$map    = array();
		$stocks = Ship_Sheep_Matcher::stocks();
		$prods  = array();
		foreach ( array_keys( $stocks ) as $sid ) {
			$p = Ship_Sheep_Feed::load( $sid, 'products' );
			if ( $p ) {
				$prods[ $sid ] = $p;
			}
		}
		if ( $stocks ) {
			foreach ( Ship_Sheep_Matcher::store_items() as $item ) {
				$pid = (int) $item['parent'] ? (int) $item['parent'] : (int) $item['id'];
				foreach ( Ship_Sheep_Offers::for_item( $item, $stocks, $prods ) as $o ) {
					$uid = self::uid( $o['sid'], Ship_Sheep_Feed::item_id( $o['key'] ) );
					if ( ! isset( $map[ $uid ] ) ) {
						$map[ $uid ] = $pid;
					}
				}
			}
		}
		// Produtos criados pelo plugin (inclui variáveis cujo stock ainda não foi lido).
		global $wpdb;
		$rows = $wpdb->get_results( "SELECT post_id, meta_value FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = '_dropsheep_uid' AND p.post_status NOT IN ('trash','auto-draft')", ARRAY_A ); // phpcs:ignore WordPress.DB -- plugin table, values prepared.
		foreach ( (array) $rows as $r ) {
			if ( ! isset( $map[ $r['meta_value'] ] ) ) {
				$map[ $r['meta_value'] ] = (int) $r['post_id'];
			}
		}
		set_transient( self::STORE_CACHE, $map, 10 * MINUTE_IN_SECONDS );
		return $map;
	}

	public static function flush_store_map() {
		delete_transient( self::STORE_CACHE );
	}

	/* ------------------------------------------------------------------ */
	/* Consultas                                                           */
	/* ------------------------------------------------------------------ */

	public static function sorts() {
		return array(
			'new'        => __( 'Newest', 'ship-sheep-supplier-feed-sync' ),
			'name'       => __( 'Name (A–Z)', 'ship-sheep-supplier-feed-sync' ),
			'price_asc'  => __( 'Price: low to high', 'ship-sheep-supplier-feed-sync' ),
			'price_desc' => __( 'Price: high to low', 'ship-sheep-supplier-feed-sync' ),
			'stock'      => __( 'Most stock', 'ship-sheep-supplier-feed-sync' ),
			'margin'     => __( 'Highest margin', 'ship-sheep-supplier-feed-sync' ),
		);
	}

	/**
	 * @param array $a Filtros: s, supplier[], brand[], cat[] («sid:id»), stock, store, price_min, price_max, group, sort, page, per_page.
	 */
	public static function query( array $a ) {
		global $wpdb;
		$t = self::table();
		$a = wp_parse_args(
			$a,
			array(
				's'         => '',
				'supplier'  => array(),
				'brand'     => array(),
				'cat'       => array(),
				'stock'     => 0,
				'store'     => 'all',
				'price_min' => '',
				'price_max' => '',
				'group'     => 1,
				'sort'      => 'new',
				'page'      => 1,
				'per_page'  => 48,
			)
		);

		$enabled = Ship_Sheep_Suppliers::enabled_ids();
		if ( ! $enabled ) {
			return array( 'total' => 0, 'pages' => 0, 'page' => 1, 'items' => array() );
		}
		$en    = implode( ',', array_map( 'intval', $enabled ) );
		$where = array( "c.supplier_id IN ({$en})" );
		$args  = array();

		$sup = array_values( array_intersect( array_map( 'intval', (array) $a['supplier'] ), $enabled ) );
		if ( $sup ) {
			$where[] = 'c.supplier_id IN (' . implode( ',', $sup ) . ')';
		}

		$s = trim( (string) $a['s'] );
		if ( '' !== $s ) {
			if ( preg_match( '/^[\w\-.]+$/u', $s ) && ! preg_match( '/\s/', $s ) && ( ctype_digit( $s ) || strlen( $s ) <= 20 ) ) {
				$where[] = '(c.pid = %s OR c.ean = %s OR c.ref = %s OR c.name LIKE %s OR c.brand LIKE %s)';
				array_push( $args, $s, $s, $s, '%' . $wpdb->esc_like( $s ) . '%', '%' . $wpdb->esc_like( $s ) . '%' );
			} else {
				$parts = array();
				foreach ( preg_split( '/\s+/', $s ) as $w ) {
					$parts[] = '(c.name LIKE %s OR c.brand LIKE %s OR c.ref = %s)';
					array_push( $args, '%' . $wpdb->esc_like( $w ) . '%', '%' . $wpdb->esc_like( $w ) . '%', $w );
				}
				$where[] = implode( ' AND ', $parts );
			}
		}

		$brands = array_filter( array_map( 'strval', (array) $a['brand'] ), 'strlen' );
		if ( $brands ) {
			$where[] = 'c.brand IN (' . implode( ',', array_fill( 0, count( $brands ), '%s' ) ) . ')';
			$args    = array_merge( $args, $brands );
		}

		$or = array();
		foreach ( (array) $a['cat'] as $c ) {
			$c = (string) $c;
			$p = strpos( $c, ':' );
			if ( false === $p ) {
				continue;
			}
			$or[]   = '(c.supplier_id = %d AND c.cats LIKE %s)';
			$args[] = (int) substr( $c, 0, $p );
			$args[] = '%#' . $wpdb->esc_like( substr( $c, $p + 1 ) ) . '#%';
		}
		if ( $or ) {
			$where[] = '(' . implode( ' OR ', $or ) . ')';
		}

		if ( ! empty( $a['stock'] ) ) {
			$where[] = 'c.stock > 0';
		}
		if ( '' !== $a['price_min'] && is_numeric( $a['price_min'] ) ) {
			$where[] = 'c.price >= %f';
			$args[]  = (float) $a['price_min'];
		}
		if ( '' !== $a['price_max'] && is_numeric( $a['price_max'] ) ) {
			$where[] = 'c.price <= %f';
			$args[]  = (float) $a['price_max'];
		}

		$store = self::store_map();
		if ( 'new' === $a['store'] || 'existing' === $a['store'] ) {
			$uids = array_keys( $store );
			if ( $uids ) {
				$list    = implode( ',', array_map( function ( $u ) use ( $wpdb ) { return $wpdb->prepare( '%s', $u ); }, $uids ) );
				$where[] = ( 'new' === $a['store'] ? 'c.uid NOT IN (' : 'c.uid IN (' ) . $list . ')';
			} elseif ( 'existing' === $a['store'] ) {
				$where[] = '1=0';
			}
		}

		// Vista agrupada: o mesmo EAN noutro fornecedor só aparece uma vez (o mais barato com stock).
		$grouped = ! empty( $a['group'] ) && ! $sup;
		if ( $grouped ) {
			$pr      = 'IF(%1$s.price > 0, %1$s.price, 99999999)';
			$where[] = "(c.grp = '' OR NOT EXISTS (SELECT 1 FROM {$t} c2 WHERE c2.grp = c.grp AND c2.supplier_id IN ({$en}) AND c2.id <> c.id AND ("
				. '(c2.stock > 0) > (c.stock > 0) OR ((c2.stock > 0) = (c.stock > 0) AND (' . sprintf( $pr, 'c2' ) . ' < ' . sprintf( $pr, 'c' ) . ' OR (' . sprintf( $pr, 'c2' ) . ' = ' . sprintf( $pr, 'c' ) . ' AND c2.id < c.id))))))';
		}

		switch ( $a['sort'] ) {
			case 'name':
				$order = 'c.name ASC';
				break;
			case 'price_asc':
				$order = 'c.price = 0, c.price ASC, c.name ASC';
				break;
			case 'price_desc':
				$order = 'c.price DESC, c.name ASC';
				break;
			case 'stock':
				$order = 'c.stock DESC, c.id DESC';
				break;
			case 'margin':
				$order = '(c.price / (1 + c.tax / 100)) / NULLIF(c.cost_max, 0) DESC';
				break;
			default:
				$order = 'c.id DESC';
		}

		$sql_where = implode( ' AND ', $where );
		$per       = max( 1, min( 200, (int) $a['per_page'] ) );
		$page      = max( 1, (int) $a['page'] );

		$count_sql = "SELECT COUNT(*) FROM {$t} c WHERE {$sql_where}";
		$total     = (int) $wpdb->get_var( $args ? $wpdb->prepare( $count_sql, $args ) : $count_sql ); // phpcs:ignore WordPress.DB -- plugin table, values prepared.
		$list_sql  = "SELECT c.id,c.supplier_id,c.pid,c.uid,c.name,c.brand,c.ref,c.ean,c.grp,c.cost_min,c.cost_max,c.rrp,c.tax,c.price,c.stock,c.combos,c.cats,c.image FROM {$t} c WHERE {$sql_where} ORDER BY {$order} LIMIT %d OFFSET %d";
		$rows      = $wpdb->get_results( $wpdb->prepare( $list_sql, array_merge( $args, array( $per, ( $page - 1 ) * $per ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB -- plugin table, values prepared.

		$others = self::siblings( wp_list_pluck( $rows, 'grp' ) );
		$items  = array();
		foreach ( $rows as $r ) {
			$items[] = self::format( $r, $store, $others );
		}
		return array(
			'total'   => $total,
			'pages'   => (int) ceil( $total / $per ),
			'page'    => $page,
			'grouped' => $grouped,
			'items'   => $items,
		);
	}

	/**
	 * Produtos com o mesmo EAN noutros fornecedores.
	 *
	 * @return array [grp => [linhas]]
	 */
	private static function siblings( array $grps ) {
		global $wpdb;
		$grps = array_values( array_unique( array_filter( array_map( 'strval', $grps ), 'strlen' ) ) );
		$en   = Ship_Sheep_Suppliers::enabled_ids();
		if ( ! $grps || ! $en ) {
			return array();
		}
		$in   = implode( ',', array_map( function ( $g ) use ( $wpdb ) { return $wpdb->prepare( '%s', $g ); }, $grps ) );
		$rows = $wpdb->get_results( 'SELECT uid, supplier_id, pid, grp, price, stock, cost_max FROM ' . self::table() . " WHERE grp IN ({$in}) AND supplier_id IN (" . implode( ',', array_map( 'intval', $en ) ) . ')', ARRAY_A ); // phpcs:ignore WordPress.DB -- plugin table, values prepared.
		$out  = array();
		foreach ( $rows as $r ) {
			$out[ $r['grp'] ][] = $r;
		}
		return $out;
	}

	public static function row( $uid ) {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE uid = %s', (string) $uid ), ARRAY_A ); // phpcs:ignore WordPress.DB -- plugin table, values prepared.
		return $r ? $r : null;
	}

	/**
	 * Detalhe de um produto, com stock por variante atualizado a partir do feed de stock.
	 */
	public static function get( $uid ) {
		$r = self::row( $uid );
		if ( ! $r ) {
			return null;
		}
		$sid   = (int) $r['supplier_id'];
		$s     = Ship_Sheep_Suppliers::get( $sid );
		$out   = self::format( $r, self::store_map(), self::siblings( array( $r['grp'] ) ) );
		$data  = json_decode( (string) $r['data'], true );
		$data  = is_array( $data ) ? $data : array();
		$stock = Ship_Sheep_Feed::load( $sid, 'stock' );

		$sizes = array();
		foreach ( (array) ( $data['sizes'] ?? array() ) as $sz ) {
			$key     = Ship_Sheep_Feed::key( $r['pid'], $sz['c'] );
			$calc    = Ship_Sheep_Pricing::calculate( array( 'c' => $sz['k'], 'p' => $sz['p'], 't' => $r['tax'] ), 0, $s );
			$sizes[] = array(
				'comb'  => (string) $sz['c'],
				'attr'  => $sz['a'],
				'value' => $sz['v'],
				'ref'   => $sz['r'],
				'ean'   => $sz['e'],
				'cost'  => (float) $sz['k'],
				'rrp'   => (float) $sz['p'],
				'price' => $calc ? $calc['gross'] : null,
				'stock' => $stock && isset( $stock['map'][ $key ] ) ? (int) $stock['map'][ $key ] : (int) $sz['s'],
			);
		}

		$paths = self::cat_paths( $sid );
		$cats  = array();
		foreach ( array_filter( explode( '#', $r['cats'] ), 'strlen' ) as $c ) {
			if ( isset( $paths[ $c ] ) ) {
				$cats[] = array( 'id' => $sid . ':' . $c, 'n' => $paths[ $c ]['name'] );
			}
		}
		$imgs = (array) ( $data['images'] ?? array() );

		$out['images']      = array_map(
			function ( $u ) use ( $s ) {
				return self::image_size( $u, 'large_default', $s );
			},
			$imgs
		);
		$out['images_full'] = $imgs;
		$out['description'] = wp_kses_post( (string) ( $data['desc'] ?? '' ) );
		$out['weight']      = (float) ( $data['weight'] ?? 0 );
		$out['sizes']       = $sizes;
		$out['categories']  = $cats;
		$out['link']        = $s ? Ship_Sheep_Suppliers::product_link( $s, $r['pid'] ) : '';
		$out['lang']        = $s ? (string) $s['lang'] : '';
		return $out;
	}

	/**
	 * Linha da tabela → resposta da API.
	 */
	private static function format( array $r, array $store, array $siblings ) {
		$sid  = (int) $r['supplier_id'];
		$s    = Ship_Sheep_Suppliers::get( $sid );
		$cost = 'min' === Ship_Sheep_Plugin::get( 'combo_price' ) ? (float) $r['cost_min'] : (float) $r['cost_max'];
		$calc = Ship_Sheep_Pricing::calculate(
			array(
				'c' => $cost,
				'p' => (float) $r['rrp'],
				't' => (float) $r['tax'],
			),
			0,
			$s
		);
		$pid    = $store[ $r['uid'] ] ?? 0;
		$others = array();
		foreach ( $siblings[ $r['grp'] ] ?? array() as $o ) {
			if ( $o['uid'] === $r['uid'] ) {
				continue;
			}
			if ( ! $pid && isset( $store[ $o['uid'] ] ) ) {
				$pid = $store[ $o['uid'] ];
			}
			$others[] = array(
				'uid'      => $o['uid'],
				'supplier' => (int) $o['supplier_id'],
				'name'     => Ship_Sheep_Suppliers::name( $o['supplier_id'] ),
				'price'    => (float) $o['price'] > 0 ? (float) $o['price'] : null,
				'cost'     => (float) $o['cost_max'],
				'stock'    => (int) $o['stock'],
			);
		}
		usort(
			$others,
			function ( $a, $b ) {
				return ( $a['price'] ?? INF ) <=> ( $b['price'] ?? INF );
			}
		);
		return array(
			'uid'       => $r['uid'],
			'pid'       => $r['pid'],
			'supplier'  => $sid,
			'sname'     => $s ? $s['name'] : '',
			'scolor'    => $s ? $s['color'] : '#777',
			'name'      => $r['name'],
			'brand'     => $r['brand'],
			'ref'       => $r['ref'],
			'ean'       => $r['ean'],
			'cost'      => $cost,
			'cost_min'  => (float) $r['cost_min'],
			'rrp'       => (float) $r['rrp'],
			'tax'       => (float) $r['tax'],
			'price'     => $calc ? $calc['gross'] : null,
			'margin'    => $calc && null !== $calc['margin'] ? round( $calc['margin'], 1 ) : null,
			'stock'     => (int) $r['stock'],
			'combos'    => (int) $r['combos'],
			'thumb'     => self::image_size( $r['image'], 'home_default', $s ),
			'in_store'  => $pid,
			'edit_link' => $pid ? admin_url( 'post.php?post=' . $pid . '&action=edit' ) : '',
			'others'    => $others,
		);
	}

	/**
	 * Miniatura de uma imagem. Para lojas PrestaShop: /123/nome.jpg → /123-home_default/nome.jpg.
	 */
	public static function image_size( $url, $size, $supplier = null ) {
		if ( ! $url ) {
			return '';
		}
		if ( $supplier && 'prestashop' === $supplier['image_mode'] ) {
			return preg_replace( '#^(https?://[^/]+/)(\d+)/#', '$1$2-' . $size . '/', $url );
		}
		return $url;
	}
}
