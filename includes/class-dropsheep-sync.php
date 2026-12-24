<?php
/**
 * Sincronização de stock e preços de todos os fornecedores, em lotes no Action Scheduler.
 *
 * Um fornecedor cujo feed falhe (ou venha incompleto) fica de fora da execução: os produtos
 * dele não são tocados, e os dos outros fornecedores continuam a ser sincronizados.
 */

defined( 'ABSPATH' ) || exit;

final class Ship_Sheep_Sync {

	const BATCH    = 100;
	const MAX_RUNS = 40;
	const HOOK     = 'dropsheep_batch';

	/**
	 * Inicia uma sincronização.
	 *
	 * @param string $type   stock | price.
	 * @param bool   $dry    Simulação.
	 * @param bool   $force  Ignora a proteção contra variações anormais de preço.
	 * @param bool   $inline Processa tudo no mesmo pedido (WP-CLI).
	 * @param int    $only   Só este fornecedor (0 = todos os ativos).
	 * @return array|WP_Error
	 */
	public static function start( $type, $dry = false, $force = false, $inline = false, $only = 0 ) {
		$type = 'price' === $type ? 'price' : 'stock';

		if ( get_transient( 'dropsheep_lock_' . $type ) ) {
			return new WP_Error( 'dropsheep_locked', __( 'A sync of this type is already running.', 'ship-sheep-supplier-feed-sync' ) );
		}
		set_transient( 'dropsheep_lock_' . $type, 1, 2 * HOUR_IN_SECONDS );
		if ( function_exists( 'wc_set_time_limit' ) ) {
			wc_set_time_limit( 600 );
		}
		wp_raise_memory_limit( 'admin' );

		$run = array(
			'id'        => gmdate( 'YmdHis' ) . '-' . $type . '-' . strtolower( wp_generate_password( 32, false, false ) ),
			'type'      => $type,
			'dry'       => (bool) $dry,
			'started'   => time(),
			'finished'  => 0,
			'status'    => 'running',
			'total'     => 0,
			'processed' => 0,
			'unmatched' => 0,
			'changed'   => 0,
			'skipped'   => 0,
			'errors'    => 0,
			'switched'  => 0,
			'message'   => '',
			'suppliers' => array(),
			'ok'        => array(),
		);
		self::save_run( $run );

		// 1. Feeds de cada fornecedor.
		$suppliers = Ship_Sheep_Suppliers::all( true );
		if ( $only ) {
			$suppliers = isset( $suppliers[ $only ] ) ? array( $only => $suppliers[ $only ] ) : array();
		}
		if ( ! $suppliers ) {
			return self::fail( $run, __( 'There are no active suppliers.', 'ship-sheep-supplier-feed-sync' ) );
		}
		$problems = array();
		foreach ( $suppliers as $sid => $s ) {
			$res = self::refresh_supplier( $s, $type );
			$run['suppliers'][ $sid ] = $res;
			if ( $res['ok'] ) {
				$run['ok'][] = (int) $sid;
			} else {
				$problems[] = $s['name'] . ': ' . $res['msg'];
			}
		}
		if ( ! $run['ok'] ) {
			return self::fail( $run, implode( "\n", $problems ) );
		}
		if ( $problems ) {
			$run['message'] = __( 'Suppliers skipped in this run: ', 'ship-sheep-supplier-feed-sync' ) . implode( ' | ', $problems );
			Ship_Sheep_Plugin::notify( __( 'Supplier feed with errors', 'ship-sheep-supplier-feed-sync' ), implode( "\n", $problems ) );
		}

		// 2. Associação.
		$stocks = self::stocks_for( $run['ok'] );
		$prods  = self::products_for( $run['ok'] );
		$list   = array();
		foreach ( Ship_Sheep_Matcher::store_items() as $item ) {
			$offers = Ship_Sheep_Offers::for_item( $item, $stocks, $prods );
			if ( ! $offers ) {
				++$run['unmatched'];
				continue;
			}
			$keys = array();
			foreach ( $offers as $o ) {
				$keys[] = array( $o['sid'], $o['key'] );
			}
			$list[] = array( (int) $item['id'], (int) $item['parent'], (string) $item['sku'], $keys );
		}
		$run['total'] = count( $list );

		Ship_Sheep_Plugin::write_json( self::list_file( $run['id'] ), $list );
		self::save_run( $run );

		if ( ! $list ) {
			self::finish( $run );
			return self::get_run( $run['id'] );
		}
		if ( $inline ) {
			for ( $o = 0; $o < count( $list ); $o += self::BATCH ) {
				self::process_batch( $run['id'], $o, false );
			}
			return self::get_run( $run['id'] );
		}
		as_enqueue_async_action( self::HOOK, array( $run['id'], 0 ), SHIP_SHEEP_GROUP );
		return $run;
	}

	/**
	 * Descarrega os feeds de um fornecedor e verifica os mínimos de segurança.
	 *
	 * @return array ['ok' => bool, 'msg' => string, 'rows' => int]
	 */
	private static function refresh_supplier( array $s, $type ) {
		$sid   = (int) $s['id'];
		$stock = Ship_Sheep_Feed::refresh_stock( $sid );
		if ( is_wp_error( $stock ) ) {
			return array( 'ok' => false, 'msg' => $stock->get_error_message(), 'rows' => 0 );
		}
		$min = (int) $s['min_stock_rows'];
		if ( $min && $stock['rows'] < $min ) {
			return array( 'ok' => false, 'msg' => sprintf( /* translators: %1$d: number, %2$d: number */ __( 'stock has only %1$d rows (configured minimum: %2$d)', 'ship-sheep-supplier-feed-sync' ), $stock['rows'], $min ), 'rows' => $stock['rows'] );
		}
		if ( 'price' === $type && Ship_Sheep_Suppliers::feed_ready( $s, 'stock' ) ) {
			$prods = Ship_Sheep_Feed::refresh_products( $sid );
			if ( is_wp_error( $prods ) ) {
				return array( 'ok' => false, 'msg' => $prods->get_error_message(), 'rows' => 0 );
			}
		}
		if ( 'price' === $type ) {
			$prods = Ship_Sheep_Feed::load( $sid, 'products' );
			$minp  = (int) $s['min_products'];
			if ( ! $prods || ( $minp && count( $prods ) < $minp ) ) {
				return array( 'ok' => false, 'msg' => sprintf( /* translators: %1$d: number, %2$d: number */ __( 'the product feed has only %1$d items (minimum: %2$d)', 'ship-sheep-supplier-feed-sync' ), $prods ? count( $prods ) : 0, $minp ), 'rows' => 0 );
			}
		}
		return array( 'ok' => true, 'msg' => '', 'rows' => (int) $stock['rows'] );
	}

	private static function stocks_for( array $sids ) {
		$out = array();
		foreach ( $sids as $sid ) {
			$st = Ship_Sheep_Feed::load( $sid, 'stock' );
			if ( $st ) {
				$out[ (int) $sid ] = $st;
			}
		}
		return $out;
	}

	private static function products_for( array $sids ) {
		$out = array();
		foreach ( $sids as $sid ) {
			$p = Ship_Sheep_Feed::load( $sid, 'products' );
			if ( $p ) {
				$out[ (int) $sid ] = $p;
			}
		}
		return $out;
	}

	private static function offers_from_keys( array $keys, array $stocks, array $prods ) {
		$out = array();
		foreach ( $keys as $k ) {
			list( $sid, $key ) = $k;
			if ( ! isset( $stocks[ $sid ] ) ) {
				continue;
			}
			$out[] = array(
				'sid'   => (int) $sid,
				'key'   => (string) $key,
				'stock' => Ship_Sheep_Feed::stock_of( $key, $stocks[ $sid ] ),
				'row'   => isset( $prods[ $sid ] ) ? Ship_Sheep_Feed::row_of( $key, $stocks[ $sid ], $prods[ $sid ] ) : null,
			);
		}
		return $out;
	}

	/**
	 * Processa um lote e agenda o seguinte (encadeado, nunca em paralelo).
	 */
	public static function process_batch( $run_id, $offset, $chain = true ) {
		$run = self::get_run( $run_id );
		if ( ! $run || 'running' !== $run['status'] || ! in_array( $run['type'], array( 'stock', 'price' ), true ) ) {
			return;
		}
		$file = self::list_file( $run_id );
		$list = Ship_Sheep_Plugin::read_json( $file );
		if ( ! is_array( $list ) ) {
			self::fail( $run, __( 'The run\'s product list is gone.', 'ship-sheep-supplier-feed-sync' ) );
			return;
		}
		wp_raise_memory_limit( 'admin' );
		$stocks = self::stocks_for( $run['ok'] );
		// Os preços também servem na sincronização de stock, para escolher o fornecedor mais barato.
		$prods = self::products_for( $run['ok'] );

		$parents = array();
		foreach ( array_slice( $list, (int) $offset, self::BATCH ) as $it ) {
			list( $pid, $parent, $sku, $keys ) = $it;
			try {
				$choice = Ship_Sheep_Offers::choose( self::offers_from_keys( $keys, $stocks, $prods ), $parent ? $parent : $pid );
				if ( ! $choice ) {
					++$run['skipped'];
					continue;
				}
				$res = 'price' === $run['type']
					? self::apply_price( $pid, $sku, $choice, $run )
					: self::apply_stock( $pid, $sku, $choice, $run );
			} catch ( Throwable $e ) {
				++$run['errors'];
				self::log( $run['id'], $pid, $sku, 'erro', '', '', $e->getMessage() );
				continue;
			}
			if ( 'changed' === $res ) {
				++$run['changed'];
				if ( $parent ) {
					$parents[ $parent ] = true;
				}
			} elseif ( 'skipped' === $res ) {
				++$run['skipped'];
			}
		}

		if ( ! $run['dry'] ) {
			foreach ( array_keys( $parents ) as $parent_id ) {
				WC_Product_Variable::sync( $parent_id );
				wc_delete_product_transients( $parent_id );
			}
		}

		$run['processed'] = min( count( $list ), (int) $offset + self::BATCH );
		$next             = (int) $offset + self::BATCH;
		if ( $next < count( $list ) ) {
			self::save_run( $run );
			if ( $chain ) {
				as_enqueue_async_action( self::HOOK, array( $run_id, $next ), SHIP_SHEEP_GROUP );
			}
		} else {
			self::finish( $run );
		}
	}

	private static function locked( WC_Product $p, $what ) {
		$meta = '_dropsheep_lock_' . $what;
		if ( 'yes' === $p->get_meta( $meta ) ) {
			return true;
		}
		return $p->get_parent_id() && 'yes' === get_post_meta( $p->get_parent_id(), $meta, true );
	}

	/**
	 * Regista a mudança de fornecedor (o mais barato passou a ser outro).
	 */
	private static function track_switch( WC_Product $p, $sku, array $choice, array &$run ) {
		$new = $choice['best']['sid'] . '|' . $choice['best']['key'];
		$old = (string) $p->get_meta( '_dropsheep_active' );
		if ( '' !== $old && $old !== $new ) {
			++$run['switched'];
			$oid = (int) $old;
			self::log( $run['id'], $p->get_id(), $sku, 'fornecedor', Ship_Sheep_Suppliers::name( $oid ), Ship_Sheep_Suppliers::name( $choice['best']['sid'] ), __( 'Switched to the cheapest supplier with stock', 'ship-sheep-supplier-feed-sync' ), $choice['best']['sid'] );
		}
	}

	private static function apply_stock( $pid, $sku, array $choice, array &$run ) {
		$p = wc_get_product( $pid );
		if ( ! $p || self::locked( $p, 'stock' ) ) {
			return 'skipped';
		}
		$dry   = $run['dry'];
		$sid   = (int) $choice['best']['sid'];
		$qty   = $choice['stock'];
		$force = (bool) Ship_Sheep_Plugin::get( 'stock_force_manage' );

		self::track_switch( $p, $sku, $choice, $run );
		$meta_changed = Ship_Sheep_Offers::store( $p, $choice, $dry );

		if ( null === $qty ) {
			if ( 'ignore' === Ship_Sheep_Plugin::get( 'stock_missing' ) ) {
				if ( $meta_changed && ! $dry ) {
					$p->save();
				}
				return 'skipped';
			}
			$new = 0;
		} else {
			$new = max( 0, (int) $qty - (int) Ship_Sheep_Plugin::get( 'stock_offset' ) );
		}

		$changed = false;
		if ( ! $p->get_manage_stock() && ! $force ) {
			$status = $new > 0 ? 'instock' : 'outofstock';
			if ( $p->get_stock_status() !== $status ) {
				self::log( $run['id'], $pid, $sku, 'estado', $p->get_stock_status(), $status, '', $sid );
				if ( ! $dry ) {
					$p->set_stock_status( $status );
				}
				$changed = true;
			}
		} else {
			if ( ! $p->get_manage_stock() ) {
				self::log( $run['id'], $pid, $sku, 'gerir_stock', __( 'no', 'ship-sheep-supplier-feed-sync' ), __( 'yes', 'ship-sheep-supplier-feed-sync' ), '', $sid );
				if ( ! $dry ) {
					$p->set_manage_stock( true );
				}
				$changed = true;
			}
			$old = $p->get_stock_quantity();
			if ( null === $old || (int) $old !== $new ) {
				self::log( $run['id'], $pid, $sku, 'stock', null === $old ? '—' : (string) $old, (string) $new, '', $sid );
				if ( ! $dry ) {
					$p->set_stock_quantity( $new );
				}
				$changed = true;
			}
		}
		if ( ( $changed || $meta_changed ) && ! $dry ) {
			$p->save();
		}
		return $changed ? 'changed' : 'same';
	}

	private static function apply_price( $pid, $sku, array $choice, array &$run ) {
		$calc = $choice['best']['calc'];
		if ( ! $calc ) {
			return 'skipped'; // Sem preço no feed (descontinuado ou inativo).
		}
		$p = wc_get_product( $pid );
		if ( ! $p || self::locked( $p, 'price' ) ) {
			return 'skipped';
		}
		$dry  = $run['dry'];
		$sid  = (int) $choice['best']['sid'];
		$new  = $calc['price'];
		$old  = $p->get_regular_price();
		$note = count( $choice['offers'] ) > 1 ? sprintf( /* translators: %1$s: value, %2$d: number */ __( '%1$s (the cheapest of %2$d suppliers)', 'ship-sheep-supplier-feed-sync' ), Ship_Sheep_Suppliers::name( $sid ), count( $choice['offers'] ) ) : '';

		self::track_switch( $p, $sku, $choice, $run );
		$save    = Ship_Sheep_Offers::store( $p, $choice, $dry );
		$changed = false;

		if ( '' === $old || abs( (float) $old - $new ) > 0.004 ) {
			self::log( $run['id'], $pid, $sku, __( 'price', 'ship-sheep-supplier-feed-sync' ), '' === $old ? '—' : wc_format_decimal( $old, 2 ), wc_format_decimal( $new, 2 ), $note, $sid );
			if ( ! $dry ) {
				$p->set_regular_price( wc_format_decimal( $new ) );
			}
			$changed = true;
		}

		$sale   = $p->get_sale_price();
		$policy = Ship_Sheep_Plugin::get( 'sale_policy' );
		if ( '' !== $sale && ( 'clear' === $policy || ( 'clear_if_higher' === $policy && (float) $sale >= $new ) ) ) {
			self::log( $run['id'], $pid, $sku, __( 'sale', 'ship-sheep-supplier-feed-sync' ), wc_format_decimal( $sale, 2 ), '—', __( 'Sale price removed', 'ship-sheep-supplier-feed-sync' ), $sid );
			if ( ! $dry ) {
				$p->set_sale_price( '' );
				$p->set_date_on_sale_from( null );
				$p->set_date_on_sale_to( null );
			}
			$changed = true;
		}

		if ( ! $dry ) {
			if ( (string) $p->get_meta( '_dropsheep_cost' ) !== (string) $calc['cost'] ) {
				$p->update_meta_data( '_dropsheep_cost', $calc['cost'] );
				$save = true;
			}
			if ( method_exists( $p, 'set_cogs_value' ) && 'yes' === get_option( 'woocommerce_feature_cost_of_goods_sold_enabled' ) ) {
				if ( (float) $p->get_cogs_value() !== (float) $calc['cost'] ) {
					$p->set_cogs_value( (float) $calc['cost'] );
					$save = true;
				}
			}
		}
		if ( ( $changed || $save ) && ! $dry ) {
			$p->save();
		}
		return $changed ? 'changed' : 'same';
	}

	/* ------------------------------------------------------------------ */
	/* Registo de execuções                                                */
	/* ------------------------------------------------------------------ */

	public static function list_file( $run_id ) {
		return Ship_Sheep_Plugin::ensure_dir() . '/run-' . sanitize_file_name( $run_id ) . '.json';
	}

	private static function fail( array $run, $message ) {
		$run['status']   = 'error';
		$run['message']  = $message;
		$run['finished'] = time();
		self::save_run( $run );
		delete_transient( 'dropsheep_lock_' . $run['type'] );
		wp_delete_file( self::list_file( $run['id'] ) );
		Ship_Sheep_Plugin::notify( 'price' === $run['type'] ? __( 'Price sync failed', 'ship-sheep-supplier-feed-sync' ) : __( 'Stock sync failed', 'ship-sheep-supplier-feed-sync' ), $message );
		return new WP_Error( 'dropsheep_failed', $message );
	}

	private static function finish( array $run ) {
		global $wpdb;
		$run['status']    = 'done';
		$run['finished']  = time();
		$run['processed'] = $run['total'];
		self::save_run( $run );
		delete_transient( 'dropsheep_lock_' . $run['type'] );
		wp_delete_file( self::list_file( $run['id'] ) );

		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Ship_Sheep_Plugin::table( 'log' ) . ' WHERE created < %s', gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB -- plugin table, values prepared.

		if ( $run['errors'] > 0 ) {
			Ship_Sheep_Plugin::notify( __( 'Sync finished with errors', 'ship-sheep-supplier-feed-sync' ), sprintf( /* translators: %1$d: number, %2$s: value */ __( '%1$d errors in sync %2$s.', 'ship-sheep-supplier-feed-sync' ), $run['errors'], $run['id'] ) );
		}
		/**
		 * Depois de uma sincronização terminar.
		 *
		 * @param array $run Registo da execução.
		 */
		do_action( 'ship_sheep_sync_finished', $run );
	}

	public static function save_run( array $run ) {
		update_option( 'dropsheep_run_' . $run['id'], $run, false );
		$ids = get_option( 'dropsheep_runs', array() );
		$ids = is_array( $ids ) ? $ids : array();
		if ( ! in_array( $run['id'], $ids, true ) ) {
			array_unshift( $ids, $run['id'] );
			foreach ( array_slice( $ids, self::MAX_RUNS ) as $old ) {
				delete_option( 'dropsheep_run_' . $old );
			}
			$ids = array_slice( $ids, 0, self::MAX_RUNS );
			update_option( 'dropsheep_runs', $ids, false );
		}
	}

	public static function get_run( $id ) {
		wp_cache_delete( 'dropsheep_run_' . $id, 'options' );
		$r = get_option( 'dropsheep_run_' . $id );
		return is_array( $r ) ? $r : null;
	}

	public static function runs() {
		$out = array();
		foreach ( (array) get_option( 'dropsheep_runs', array() ) as $id ) {
			$r = self::get_run( $id );
			if ( $r ) {
				$out[] = $r;
			}
		}
		return $out;
	}

	public static function log( $run_id, $pid, $sku, $field, $old, $new, $note = '', $sid = 0 ) {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB -- plugin table, values prepared.
			Ship_Sheep_Plugin::table( 'log' ),
			array(
				'run_id'      => $run_id,
				'created'     => current_time( 'mysql', true ),
				'supplier_id' => (int) $sid,
				'product_id'  => (int) $pid,
				'sku'         => mb_substr( (string) $sku, 0, 100 ),
				'field'       => mb_substr( (string) $field, 0, 20 ),
				'old_value'   => mb_substr( (string) $old, 0, 64 ),
				'new_value'   => mb_substr( (string) $new, 0, 64 ),
				'note'        => mb_substr( (string) $note, 0, 255 ),
			)
		);
	}
}
