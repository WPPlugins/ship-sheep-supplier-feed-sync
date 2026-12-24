<?php
/**
 * Criação na loja dos produtos selecionados no catálogo (de qualquer fornecedor).
 *
 * - Cada artigo do catálogo tem um uid «sid-idProduto».
 * - Sem variantes → produto simples (_dropsheep_key = id:0). Com variantes → produto variável,
 *   uma variação por variante (_dropsheep_key = id:variante).
 * - O produto fica ligado ao fornecedor de origem (_dropsheep_supplier). Se o mesmo EAN existir
 *   noutros fornecedores, a sincronização trata da escolha da melhor oferta.
 * - Tradução da língua do fornecedor para a língua da loja, se for diferente.
 * - Categorias pelo mapeamento do fornecedor → WooCommerce, guardado para as vezes seguintes.
 * - Execução em lotes encadeados no Action Scheduler, com registo.
 */

defined( 'ABSPATH' ) || exit;

final class Ship_Sheep_Creator {

	const HOOK_BATCH = 'dropsheep_create_batch';
	const MAP_OPT    = 'dropsheep_cat_map';
	const LOCK       = 'dropsheep_lock_create';
	const MAX_IDS    = 500;

	/** @var array Cache do stock por fornecedor durante um lote. */
	private static $stock = array();

	public static function init() {
		add_action( self::HOOK_BATCH, array( __CLASS__, 'process_batch' ), 10, 2 );
	}

	public static function statuses() {
		return array(
			'draft'   => __( 'Draft', 'ship-sheep-supplier-feed-sync' ),
			'pending' => __( 'Pending review', 'ship-sheep-supplier-feed-sync' ),
			'publish' => __( 'Published', 'ship-sheep-supplier-feed-sync' ),
		);
	}

	public static function sku_modes() {
		return array(
			'prefixed' => __( 'Supplier prefix + ID (e.g.: LC-29860)', 'ship-sheep-supplier-feed-sync' ),
			'id'       => __( 'Supplier ID (e.g.: 29860)', 'ship-sheep-supplier-feed-sync' ),
			'ref'      => __( 'Supplier reference (if any; otherwise prefix + ID)', 'ship-sheep-supplier-feed-sync' ),
		);
	}

	/* ------------------------------------------------------------------ */
	/* Preparação                                                          */
	/* ------------------------------------------------------------------ */

	public static function sanitize_uids( $uids ) {
		$out = array();
		foreach ( (array) $uids as $u ) {
			$u = trim( (string) $u );
			if ( preg_match( '/^\d+-[^\s]{1,64}$/', $u ) ) {
				$out[ $u ] = true;
			}
		}
		return array_slice( array_keys( $out ), 0, self::MAX_IDS );
	}

	private static function split_uid( $uid ) {
		$p = strpos( (string) $uid, '-' );
		return array( (int) substr( $uid, 0, $p ), (string) substr( $uid, $p + 1 ) );
	}

	/**
	 * Produto da loja que já corresponde a um artigo do catálogo (0 se não houver).
	 */
	public static function existing_product( $uid, $store = null ) {
		global $wpdb;
		$store = null === $store ? Ship_Sheep_Catalog::store_map() : $store;
		if ( ! empty( $store[ $uid ] ) ) {
			return (int) $store[ $uid ];
		}
		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB -- plugin table, values prepared.
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_dropsheep_uid' AND m.meta_value = %s
				WHERE p.post_type = 'product' AND p.post_status NOT IN ('trash','auto-draft') LIMIT 1",
				(string) $uid
			)
		);
	}

	/**
	 * Também existe na loja um produto com o mesmo EAN noutro fornecedor (evita duplicados).
	 */
	private static function existing_by_group( $grp, $store ) {
		global $wpdb;
		if ( '' === (string) $grp ) {
			return 0;
		}
		$uids = $wpdb->get_col( $wpdb->prepare( 'SELECT uid FROM ' . Ship_Sheep_Catalog::table() . ' WHERE grp = %s', $grp ) ); // phpcs:ignore WordPress.DB -- plugin table, values prepared.
		foreach ( $uids as $u ) {
			if ( ! empty( $store[ $u ] ) ) {
				return (int) $store[ $u ];
			}
		}
		if ( function_exists( 'wc_get_product_id_by_global_unique_id' ) ) {
			$pid = (int) wc_get_product_id_by_global_unique_id( $grp );
			if ( $pid ) {
				$parent = wp_get_post_parent_id( $pid );
				return $parent ? (int) $parent : $pid;
			}
		}
		return 0;
	}

	/**
	 * Dados para o ecrã de criação: resumo, categorias a mapear e estado da tradução.
	 */
	public static function prepare( array $uids ) {
		global $wpdb;
		$uids  = self::sanitize_uids( $uids );
		$store = Ship_Sheep_Catalog::store_map();
		$rows  = array();
		if ( $uids ) {
			$in   = implode( ',', array_map( function ( $u ) use ( $wpdb ) { return $wpdb->prepare( '%s', $u ); }, $uids ) );
			$rows = $wpdb->get_results( 'SELECT uid,supplier_id,pid,name,brand,image,combos,stock,cats,grp,data FROM ' . Ship_Sheep_Catalog::table() . " WHERE uid IN ({$in})", ARRAY_A ); // phpcs:ignore WordPress.DB -- plugin table, values prepared.
		}

		$items    = array();
		$new      = 0;
		$variable = 0;
		$tr_items = array();
		$use      = array(); // [sid => [cat => n]]

		foreach ( $rows as $r ) {
			$sid   = (int) $r['supplier_id'];
			$s     = Ship_Sheep_Suppliers::get( $sid );
			$exist = self::existing_product( $r['uid'], $store );
			if ( ! $exist ) {
				$exist = self::existing_by_group( $r['grp'], $store );
			}
			$items[] = array(
				'uid'      => $r['uid'],
				'pid'      => $r['pid'],
				'sname'    => $s ? $s['name'] : '',
				'name'     => $r['name'],
				'brand'    => $r['brand'],
				'thumb'    => Ship_Sheep_Catalog::image_size( $r['image'], 'small_default', $s ),
				'combos'   => (int) $r['combos'],
				'stock'    => (int) $r['stock'],
				'in_store' => $exist,
			);
			if ( $exist ) {
				continue;
			}
			++$new;
			if ( (int) $r['combos'] ) {
				++$variable;
			}
			foreach ( array_filter( explode( '#', (string) $r['cats'] ), 'strlen' ) as $c ) {
				$use[ $sid ][ $c ] = ( $use[ $sid ][ $c ] ?? 0 ) + 1;
			}
		}

		// Categorias a mapear, por fornecedor.
		$cats = array();
		$wc   = null;
		foreach ( $use as $sid => $counts ) {
			$paths = Ship_Sheep_Catalog::cat_paths( $sid );
			$map   = self::map( $sid );
			$sug   = array();
			if ( $counts ) {
				$wc  = null === $wc ? Ship_Sheep_Cat_Map::wc_tree() : $wc;
				$sug = Ship_Sheep_Cat_Map::suggestions( $paths, $wc, array(), Ship_Sheep_Cat_Map::cooccurrence( $sid ), $map );
			}
			foreach ( $counts as $c => $count ) {
				$c = (string) $c;
				if ( ! isset( $paths[ $c ] ) ) {
					continue;
				}
				$inherit = '';
				$up      = (string) $paths[ $c ]['parent'];
				$g       = 0;
				while ( '' !== $up && $g++ < 10 ) {
					if ( ! empty( $map[ $up ] ) ) {
						$t       = get_term( (int) $map[ $up ], 'product_cat' );
						$inherit = $t && ! is_wp_error( $t ) ? html_entity_decode( $t->name, ENT_QUOTES, 'UTF-8' ) : '';
						break;
					}
					$up = isset( $paths[ $up ] ) ? (string) $paths[ $up ]['parent'] : '';
				}
				$cats[] = array(
					'id'      => $sid . ':' . $c,
					'sid'     => $sid,
					'sname'   => Ship_Sheep_Suppliers::name( $sid ),
					'name'    => $paths[ $c ]['name'],
					'path'    => $paths[ $c ]['path'],
					'depth'   => $paths[ $c ]['depth'],
					'count'   => $count,
					'map'     => array_key_exists( $c, $map ) ? (int) $map[ $c ] : null,
					'sug'     => isset( $sug[ $c ] ) ? (int) $sug[ $c ]['id'] : null,
					'inherit' => $inherit,
				);
			}
		}
		usort(
			$cats,
			function ( $a, $b ) {
				return array( $a['sname'], $a['path'] ) <=> array( $b['sname'], $b['path'] );
			}
		);

		$s       = Ship_Sheep_Plugin::settings();
		$default = (int) $s['create_default_cat'] ? (int) $s['create_default_cat'] : (int) get_option( 'default_product_cat' );
		$dterm   = $default ? get_term( $default, 'product_cat' ) : null;

		return array(
			'items'    => $items,
			'new'      => $new,
			'existing' => count( $items ) - $new,
			'variable' => $variable,
			'missing'  => array_values( array_diff( $uids, wp_list_pluck( $rows, 'uid' ) ) ),
			'cats'     => $cats,
			'wc_cats'  => self::wc_categories(),
			'settings' => array(
				'status'      => self::statuses()[ $s['create_status'] ] ?? $s['create_status'],
				'images'      => (int) $s['create_images'],
				'default_cat' => $dterm && ! is_wp_error( $dterm ) ? $dterm->name : '',
				'url'         => Ship_Sheep_Admin::url( 'criacao' ),
				'pro_url'     => Ship_Sheep_Admin::url( 'pro' ),
				'cat_url'     => Ship_Sheep_Admin::url( 'categorias' ),
			),
			'running'  => self::current_run(),
		);
	}

	/**
	 * Categorias WooCommerce com o caminho completo, ordenadas pela árvore.
	 */
	public static function wc_categories() {
		$terms = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false ) );
		if ( is_wp_error( $terms ) ) {
			return array();
		}
		$by = array();
		foreach ( $terms as $t ) {
			$by[ $t->term_id ] = $t;
		}
		$out = array();
		foreach ( $terms as $t ) {
			$path = array( $t->name );
			$p    = $t->parent;
			$g    = 0;
			while ( $p && isset( $by[ $p ] ) && $g++ < 10 ) {
				array_unshift( $path, $by[ $p ]->name );
				$p = $by[ $p ]->parent;
			}
			$out[] = array(
				'id'   => (int) $t->term_id,
				'path' => html_entity_decode( implode( ' › ', $path ), ENT_QUOTES, 'UTF-8' ),
			);
		}
		usort(
			$out,
			function ( $a, $b ) {
				return strnatcasecmp( $a['path'], $b['path'] );
			}
		);
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Mapeamento de categorias (por fornecedor)                           */
	/* ------------------------------------------------------------------ */

	/**
	 * @return array [categoria do fornecedor => term_id] (0 = ignorar)
	 */
	public static function map( $sid ) {
		$all = get_option( self::MAP_OPT, array() );
		$m   = is_array( $all ) && isset( $all[ (int) $sid ] ) && is_array( $all[ (int) $sid ] ) ? $all[ (int) $sid ] : array();
		$out = array();
		foreach ( $m as $k => $v ) {
			$out[ (string) $k ] = (int) $v;
		}
		return $out;
	}

	/**
	 * Guarda o mapeamento de um fornecedor. «new» cria a categoria no WooCommerce com o nome
	 * traduzido, debaixo da categoria para onde está mapeado o pai (se houver).
	 *
	 * @param array $in [cat => term_id | 0 | 'new' | ''] ('' = sem decisão)
	 */
	public static function save_map( $sid, array $in ) {
		$sid   = (int) $sid;
		$map   = self::map( $sid );
		$paths = Ship_Sheep_Catalog::cat_paths( $sid );
		$new   = array();

		foreach ( $in as $c => $v ) {
			$c = (string) $c;
			if ( '' === $c || ! isset( $paths[ $c ] ) ) {
				continue; // Only categories that exist in this supplier's catalog.
			}
			if ( 'new' === $v ) {
				if ( isset( $paths[ $c ] ) ) {
					$new[ $c ] = $paths[ $c ]['depth'];
				}
			} elseif ( '' === $v || null === $v ) {
				unset( $map[ $c ] );
			} else {
				$tid = (int) $v;
				if ( 0 === $tid || term_exists( $tid, 'product_cat' ) ) {
					$map[ $c ] = $tid;
				}
			}
		}

		asort( $new );
		$tr = $new ? Ship_Sheep_Cat_Map::translated( $sid, array_intersect_key( $paths, $new ) ) : array();
		foreach ( array_keys( $new ) as $c ) {
			$c    = (string) $c;
			$name = isset( $tr[ $c ] ) && '' !== $tr[ $c ] ? $tr[ $c ] : $paths[ $c ]['name'];
			$name = self::ucfirst( $name );
			$par  = (string) $paths[ $c ]['parent'];
			$wpar = '' !== $par && ! empty( $map[ $par ] ) ? (int) $map[ $par ] : 0;

			$exists = term_exists( $name, 'product_cat', $wpar );
			if ( $exists ) {
				$map[ $c ] = (int) $exists['term_id'];
				continue;
			}
			$t = wp_insert_term( $name, 'product_cat', array( 'parent' => $wpar ) );
			if ( ! is_wp_error( $t ) ) {
				$map[ $c ] = (int) $t['term_id'];
			} elseif ( $t->get_error_data( 'term_exists' ) ) {
				$map[ $c ] = (int) $t->get_error_data( 'term_exists' );
			}
		}

		$all = get_option( self::MAP_OPT, array() );
		$all = is_array( $all ) ? $all : array();
		$all[ $sid ] = $map;
		update_option( self::MAP_OPT, $all, false );
		return $map;
	}

	/**
	 * Categorias WooCommerce de um artigo (as do fornecedor já incluem os antepassados).
	 */
	public static function map_categories( $sid, $cats ) {
		$map = self::map( $sid );
		$ids = array();
		foreach ( array_filter( explode( '#', (string) $cats ), 'strlen' ) as $c ) {
			$t = (int) ( $map[ (string) $c ] ?? 0 );
			if ( $t && term_exists( $t, 'product_cat' ) ) {
				$ids[] = $t;
			}
		}
		if ( ! $ids ) {
			$def = (int) Ship_Sheep_Plugin::get( 'create_default_cat' );
			$def = $def ? $def : (int) get_option( 'default_product_cat' );
			if ( $def ) {
				$ids[] = $def;
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/* ------------------------------------------------------------------ */
	/* Execução                                                            */
	/* ------------------------------------------------------------------ */

	private static function list_file( $run_id ) {
		return Ship_Sheep_Plugin::ensure_dir() . '/run-' . sanitize_file_name( $run_id ) . '.json';
	}

	public static function current_run() {
		foreach ( Ship_Sheep_Sync::runs() as $r ) {
			if ( 'create' === $r['type'] && 'running' === $r['status'] ) {
				return self::progress( $r['id'] );
			}
		}
		return null;
	}

	/**
	 * Inicia a criação dos produtos.
	 *
	 * @param string[] $uids   uids do catálogo.
	 * @param bool     $inline Processa tudo no mesmo pedido (WP-CLI).
	 * @return array|WP_Error
	 */
	public static function start( array $uids, $inline = false ) {
		if ( get_transient( self::LOCK ) && self::current_run() ) {
			return new WP_Error( 'dropsheep_locked', __( 'A product creation is already running. Wait for it to finish.', 'ship-sheep-supplier-feed-sync' ) );
		}
		$uids  = self::sanitize_uids( $uids );
		$store = Ship_Sheep_Catalog::store_map();
		$list  = array();
		foreach ( $uids as $uid ) {
			if ( ! self::existing_product( $uid, $store ) ) {
				$list[] = $uid;
			}
		}
		if ( ! $list ) {
			return new WP_Error( 'dropsheep_nothing', __( 'All selected products already exist in the store.', 'ship-sheep-supplier-feed-sync' ) );
		}

		set_transient( self::LOCK, 1, 3 * HOUR_IN_SECONDS );
		$run = array(
			'id'         => gmdate( 'YmdHis' ) . '-create-' . strtolower( wp_generate_password( 32, false, false ) ),
			'type'       => 'create',
			'dry'        => false,
			'started'    => time(),
			'updated'    => time(),
			'finished'   => 0,
			'status'     => 'running',
			'total'      => count( $list ),
			'processed'  => 0,
			'unmatched'  => 0,
			'changed'    => 0,
			'skipped'    => 0,
			'errors'     => 0,
			'pending_tr' => 0,
			'items'      => array(),
			'message'    => '',
		);
		Ship_Sheep_Plugin::write_json( self::list_file( $run['id'] ), $list );
		Ship_Sheep_Sync::save_run( $run );

		if ( $inline ) {
			$batch = self::batch_size();
			for ( $o = 0; $o < count( $list ); $o += $batch ) {
				self::process_batch( $run['id'], $o, false );
			}
			return self::progress( $run['id'] );
		}
		as_enqueue_async_action( self::HOOK_BATCH, array( $run['id'], 0 ), SHIP_SHEEP_GROUP );
		return self::progress( $run['id'] );
	}

	private static function batch_size() {
		return max( 1, min( 20, (int) Ship_Sheep_Plugin::get( 'create_batch' ) ) );
	}

	public static function process_batch( $run_id, $offset, $chain = true ) {
		$run = Ship_Sheep_Sync::get_run( $run_id );
		if ( ! $run || 'running' !== $run['status'] || 'create' !== $run['type'] ) {
			return;
		}
		$file = self::list_file( $run_id );
		$list = Ship_Sheep_Plugin::read_json( $file );
		if ( ! is_array( $list ) ) {
			self::finish( $run, __( 'The run\'s product list is gone.', 'ship-sheep-supplier-feed-sync' ) );
			return;
		}
		if ( function_exists( 'wc_set_time_limit' ) ) {
			wc_set_time_limit( 600 );
		}
		wp_raise_memory_limit( 'admin' );
		self::$stock = array();
		set_transient( self::LOCK, 1, 3 * HOUR_IN_SECONDS );

		$batch = self::batch_size();
		foreach ( array_slice( $list, (int) $offset, $batch ) as $uid ) {
			$uid = (string) $uid;
			try {
				$r = self::create_one( $uid, $run['id'] );
			} catch ( Throwable $e ) {
				$r = array(
					'state'   => 'error',
					'pid'     => 0,
					'name'    => '',
					'msg'     => $e->getMessage(),
					'pending' => false,
				);
				Ship_Sheep_Sync::log( $run['id'], 0, $uid, 'erro', '', '', $e->getMessage(), self::split_uid( $uid )[0] );
			}
			if ( 'created' === $r['state'] ) {
				++$run['changed'];
				if ( ! empty( $r['pending'] ) ) {
					++$run['pending_tr'];
				}
			} elseif ( 'skipped' === $r['state'] ) {
				++$run['skipped'];
			} else {
				++$run['errors'];
			}
			$run['items'][ $uid ] = $r;
			++$run['processed'];
		}
		$run['updated'] = time();

		$next = (int) $offset + $batch;
		if ( $next < count( $list ) ) {
			Ship_Sheep_Sync::save_run( $run );
			if ( $chain ) {
				as_enqueue_async_action( self::HOOK_BATCH, array( $run_id, $next ), SHIP_SHEEP_GROUP );
			}
		} else {
			self::finish( $run );
		}
	}

	private static function finish( array $run, $error = '' ) {
		$run['status']   = $error ? 'error' : 'done';
		$run['message']  = $error ? $error : '';
		$run['finished'] = time();
		$run['updated']  = time();
		Ship_Sheep_Sync::save_run( $run );
		delete_transient( self::LOCK );
		wp_delete_file( self::list_file( $run['id'] ) );
		Ship_Sheep_Catalog::flush_store_map();
		if ( $error || $run['errors'] ) {
			Ship_Sheep_Plugin::notify( __( 'Product creation with errors', 'ship-sheep-supplier-feed-sync' ), $error ? $error : sprintf( /* translators: %1$d: number, %2$s: value */ __( '%1$d errors in creation %2$s.', 'ship-sheep-supplier-feed-sync' ), $run['errors'], $run['id'] ) );
		}
	}

	public static function progress( $run_id ) {
		$run = Ship_Sheep_Sync::get_run( $run_id );
		if ( ! $run || 'create' !== $run['type'] ) {
			return null;
		}
		if ( 'running' === $run['status'] && time() - (int) ( $run['updated'] ?? $run['started'] ) > 15 * MINUTE_IN_SECONDS
			&& function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( self::HOOK_BATCH ) ) {
			self::finish( $run, __( 'The creation stopped before finishing (fatal error or out of memory). Products already created stay in the store; select the rest again.', 'ship-sheep-supplier-feed-sync' ) );
			$run = Ship_Sheep_Sync::get_run( $run_id );
		}
		$items = array();
		foreach ( (array) ( $run['items'] ?? array() ) as $uid => $it ) {
			$items[] = array(
				'uid'     => (string) $uid,
				'state'   => $it['state'],
				'pid'     => (int) $it['pid'],
				'name'    => $it['name'],
				'msg'     => $it['msg'],
				'pending' => ! empty( $it['pending'] ),
				'edit'    => $it['pid'] ? admin_url( 'post.php?post=' . (int) $it['pid'] . '&action=edit' ) : '',
			);
		}
		return array(
			'id'         => $run['id'],
			'status'     => $run['status'],
			'total'      => (int) $run['total'],
			'processed'  => (int) $run['processed'],
			'created'    => (int) $run['changed'],
			'skipped'    => (int) $run['skipped'],
			'errors'     => (int) $run['errors'],
			'pending_tr' => (int) ( $run['pending_tr'] ?? 0 ),
			'message'    => (string) $run['message'],
			'items'      => $items,
			'log'        => Ship_Sheep_Admin::url( 'registo', array( 'run' => $run['id'] ) ),
		);
	}

	/* ------------------------------------------------------------------ */
	/* Criação de um produto                                               */
	/* ------------------------------------------------------------------ */

	public static function clean_name( $name ) {
		$name = html_entity_decode( (string) $name, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return trim( preg_replace( '/\s+/u', ' ', $name ) );
	}

	public static function ucfirst( $s ) {
		$s = (string) $s;
		return mb_strtoupper( mb_substr( $s, 0, 1 ) ) . mb_substr( $s, 1 );
	}

	private static function stock_for( $sid, $pid, $vid, $fallback ) {
		if ( ! array_key_exists( $sid, self::$stock ) ) {
			self::$stock[ $sid ] = Ship_Sheep_Feed::load( $sid, 'stock' );
		}
		$st  = self::$stock[ $sid ];
		$key = Ship_Sheep_Feed::key( $pid, $vid );
		$qty = ( $st && isset( $st['map'][ $key ] ) ) ? (int) $st['map'][ $key ] : (int) $fallback;
		return max( 0, $qty - (int) Ship_Sheep_Plugin::get( 'stock_offset' ) );
	}

	/**
	 * SKU do produto conforme a definição «create_sku».
	 */
	public static function sku_for( array $s, $pid, $ref = '', $vid = '' ) {
		$mode   = (string) Ship_Sheep_Plugin::get( 'create_sku' );
		$prefix = (string) $s['sku_prefix'];
		$ref    = trim( (string) $ref );
		$base   = '' !== $vid && '0' !== (string) $vid ? $pid . ':' . $vid : (string) $pid;
		if ( 'ref' === $mode && '' !== $ref ) {
			return $prefix . $ref;
		}
		if ( 'id' === $mode ) {
			return $base;
		}
		return $prefix . $base;
	}

	/**
	 * Cria um produto a partir do catálogo.
	 *
	 * @return array ['state' => created|skipped|error, 'pid', 'name', 'msg', 'pending']
	 */
	public static function create_one( $uid, $run_id = '' ) {
		$out = array(
			'state'   => 'skipped',
			'pid'     => 0,
			'name'    => '',
			'msg'     => '',
			'pending' => false,
		);
		list( $sid ) = self::split_uid( $uid );

		$row = Ship_Sheep_Catalog::row( $uid );
		$sup = Ship_Sheep_Suppliers::get( $sid );
		if ( ! $row || ! $sup ) {
			$out['msg'] = __( 'No longer in the supplier\'s catalog.', 'ship-sheep-supplier-feed-sync' );
			Ship_Sheep_Sync::log( $run_id, 0, $uid, 'ignorado', '', '', $out['msg'], $sid );
			return $out;
		}
		$out['name'] = $row['name'];
		$pid_s       = (string) $row['pid'];

		$exist = self::existing_product( $uid );
		if ( ! $exist ) {
			$exist = self::existing_by_group( $row['grp'], Ship_Sheep_Catalog::store_map() );
		}
		if ( $exist ) {
			$out['pid'] = $exist;
			$out['msg'] = __( 'Already in the store.', 'ship-sheep-supplier-feed-sync' );
			Ship_Sheep_Sync::log( $run_id, $exist, $uid, 'ignorado', '', '', $out['msg'], $sid );
			return $out;
		}

		$s     = Ship_Sheep_Plugin::settings();
		$data  = json_decode( (string) $row['data'], true );
		$data  = is_array( $data ) ? $data : array();
		$sizes = (array) ( $data['sizes'] ?? array() );
		$brand = (string) $row['brand'];
		$name  = self::clean_name( $row['name'] );
		$desc  = (string) ( $data['desc'] ?? '' );
		$short = (string) ( $data['short'] ?? '' );
		$notes = array();

		// Produtos com variantes (tamanhos, cores): produto variável no Dropsheep Pro.
		if ( $sizes ) {
			$out['msg'] = __( 'Has variants: variable products are available in the Pro version.', 'ship-sheep-supplier-feed-sync' );
			Ship_Sheep_Sync::log( $run_id, 0, $uid, 'ignorado', '', '', $out['msg'], $sid );
			return $out;
		}

		$t_name  = $name;
		$t_desc  = $desc;
		$t_short = $short;
		// 2. Produto.
		$p = new WC_Product_Simple();
		$p->set_name( $t_name );
		$p->set_description( $t_desc );
		$p->set_short_description( $t_short );
		$p->set_status( isset( self::statuses()[ $s['create_status'] ] ) ? $s['create_status'] : 'draft' );
		$p->set_catalog_visibility( 'visible' );
		$p->set_category_ids( self::map_categories( $sid, $row['cats'] ) );
		$sku = self::sku_for( $sup, $pid_s, $row['ref'] );
		try {
			$p->set_sku( $sku );
		} catch ( WC_Data_Exception $e ) {
			$notes[] = 'SKU ' . $sku . __( ' already used by another product', 'ship-sheep-supplier-feed-sync' );
		}
		$weight = (float) ( $data['weight'] ?? 0 );
		if ( $weight > 0 ) {
			$unit = get_option( 'woocommerce_weight_unit', 'kg' );
			$p->set_weight( wc_format_decimal( 'kg' === $unit ? $weight : wc_get_weight( $weight, $unit, 'kg' ) ) );
		}

		$p->update_meta_data( '_dropsheep_uid', $uid );
		$p->update_meta_data( '_dropsheep_supplier', $sid );
		$p->update_meta_data( '_dropsheep_tr', 'none' );
		$p->update_meta_data( '_dropsheep_created', time() );
		$p->update_meta_data(
			'_dropsheep_src',
			wp_json_encode(
				array(
					'name'  => $name,
					'desc'  => $desc,
					'short' => $short,
					'brand' => $brand,
					'lang'  => '',
				),
				JSON_UNESCAPED_UNICODE
			)
		);

		$p->update_meta_data( '_dropsheep_key', Ship_Sheep_Feed::key( $pid_s, '0' ) );
		$p->set_manage_stock( true );
		$p->set_stock_quantity( self::stock_for( $sid, $pid_s, '0', $row['stock'] ) );
		self::set_gtin( $p, $row['ean'] );

		$pid = $p->save();
		if ( ! $pid ) {
			throw new Exception( esc_html__( 'WooCommerce did not save the product.', 'ship-sheep-supplier-feed-sync' ) );
		}
		$out['pid']  = $pid;
		$out['name'] = $t_name;

		// 3. Preço (depois de gravar, para as regras por categoria se aplicarem).
		$tax = (float) $row['tax'];
		$calc = Ship_Sheep_Pricing::calculate(
			array(
				'c' => (float) $row['cost_max'],
				'p' => (float) $row['rrp'],
				't' => $tax,
			),
			$pid,
			$sup
		);
		if ( $calc ) {
			$p->set_regular_price( wc_format_decimal( $calc['price'] ) );
			self::set_cost( $p, $calc['cost'] );
		} else {
			$notes[] = __( 'no price in the feed', 'ship-sheep-supplier-feed-sync' );
		}
		$p->save();

		// 4. Marca.
		if ( $s['create_brand'] && '' !== $brand && taxonomy_exists( 'product_brand' ) ) {
			$t = term_exists( $brand, 'product_brand' );
			if ( ! $t ) {
				$t = wp_insert_term( $brand, 'product_brand' );
			}
			if ( ! is_wp_error( $t ) && ! empty( $t['term_id'] ) ) {
				wp_set_object_terms( $pid, array( (int) $t['term_id'] ), 'product_brand' );
			}
		}

		// 5. Imagens.
		$max = max( 0, min( 10, (int) $s['create_images'] ) );
		if ( $max ) {
			$imgs = self::attach_images( $p, array_slice( (array) ( $data['images'] ?? array() ), 0, $max ), $t_name );
			if ( $imgs['errors'] ) {
				$notes[] = sprintf( /* translators: %d: number */ __( '%d images failed', 'ship-sheep-supplier-feed-sync' ), $imgs['errors'] );
			}
			/* translators: %d: number of images. */
			$notes[] = sprintf( _n( '%d image', '%d images', $imgs['ok'], 'ship-sheep-supplier-feed-sync' ), $imgs['ok'] );
		}

		// Sem preço não pode ser vendido: não fica publicado.
		if ( 'publish' === $p->get_status() ) {
			$chk = wc_get_product( $pid );
			if ( $chk && '' === (string) $chk->get_price() ) {
				$p->set_status( 'draft' );
				$p->save();
				$notes[] = __( 'no price: left as draft', 'ship-sheep-supplier-feed-sync' );
			}
		}

		wc_delete_product_transients( $pid );
		Ship_Sheep_Catalog::flush_store_map();

		$out['state']   = 'created';
		$out['pending'] = false;
		$out['msg']     = implode( '; ', $notes );
		Ship_Sheep_Sync::log( $run_id, $pid, $p->get_sku(), 'criado', '', self::statuses()[ $p->get_status() ] ?? $p->get_status(), $out['msg'], $sid );
		return $out;
	}

	private static function set_cost( WC_Product $p, $cost ) {
		$p->update_meta_data( '_dropsheep_cost', $cost );
		if ( method_exists( $p, 'set_cogs_value' ) && 'yes' === get_option( 'woocommerce_feature_cost_of_goods_sold_enabled' ) ) {
			$p->set_cogs_value( (float) $cost );
		}
	}

	/**
	 * EAN no campo GTIN nativo (WooCommerce 9.2+). Ignora EAN repetidos ou inválidos.
	 */
	private static function set_gtin( WC_Product $p, $ean ) {
		$ean = preg_replace( '/\D/', '', (string) $ean );
		if ( strlen( $ean ) < 8 || ! method_exists( $p, 'set_global_unique_id' ) ) {
			return;
		}
		try {
			$p->set_global_unique_id( $ean );
		} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
			// EAN já usado noutro produto: fica sem GTIN.
		}
	}

	/* ------------------------------------------------------------------ */
	/* Variações                                                           */
	/* ------------------------------------------------------------------ */

	/**
	 * Descarrega as imagens para a biblioteca: a primeira fica como imagem do produto,
	 * as restantes na galeria. Uma imagem já descarregada antes (mesmo URL) é reaproveitada.
	 */
	public static function attach_images( WC_Product $p, array $urls, $name ) {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$ids    = array();
		$errors = 0;
		$pid    = $p->get_id();
		$base   = sanitize_title( $name );
		$base   = '' !== $base ? mb_substr( $base, 0, 80 ) : 'produto-' . $pid;

		foreach ( array_values( $urls ) as $i => $url ) {
			$url = esc_url_raw( (string) $url );
			if ( ! $url ) {
				continue;
			}
			$att = (int) $wpdb->get_var( $wpdb->prepare( "SELECT pm.post_id FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = '_dropsheep_img_src' AND pm.meta_value = %s AND p.post_type = 'attachment' LIMIT 1", $url ) ); // phpcs:ignore WordPress.DB -- plugin table, values prepared.
			if ( ! $att ) {
				$tmp = download_url( $url, 60 );
				if ( is_wp_error( $tmp ) ) {
					++$errors;
					continue;
				}
				$ext = strtolower( pathinfo( (string) wp_parse_url( $url, PHP_URL_PATH ), PATHINFO_EXTENSION ) );
				$ext = in_array( $ext, array( 'jpg', 'jpeg', 'png', 'gif', 'webp' ), true ) ? $ext : 'jpg';
				$att = media_handle_sideload(
					array(
						'name'     => $base . '-' . ( $i + 1 ) . '.' . $ext,
						'tmp_name' => $tmp,
					),
					$pid,
					$name
				);
				if ( is_wp_error( $att ) ) {
					wp_delete_file( $tmp );
					++$errors;
					continue;
				}
				update_post_meta( $att, '_dropsheep_img_src', $url );
				update_post_meta( $att, '_wp_attachment_image_alt', $name );
			}
			$ids[] = (int) $att;
		}

		$ok = count( $ids );
		if ( $ids ) {
			$p->set_image_id( array_shift( $ids ) );
			$p->set_gallery_image_ids( $ids );
			$p->save();
		}
		return array(
			'ok'     => $ok,
			'errors' => $errors,
		);
	}
}
