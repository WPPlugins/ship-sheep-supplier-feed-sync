<?php
/**
 * Agendamentos com o Action Scheduler (incluído no WooCommerce), todos no grupo «dropsheep».
 */

defined( 'ABSPATH' ) || exit;

final class Ship_Sheep_Scheduler {

	const STOCK = 'dropsheep_cron_stock';
	const PRICE = 'dropsheep_cron_price';
	const START = 'dropsheep_start';

	public static function init() {
		add_action( self::STOCK, array( __CLASS__, 'cron_stock' ) );
		add_action( self::PRICE, array( __CLASS__, 'cron_price' ) );
		add_action( self::START, array( __CLASS__, 'manual_start' ), 10, 4 );
		add_action( Ship_Sheep_Sync::HOOK, array( 'Ship_Sheep_Sync', 'process_batch' ), 10, 2 );
		add_action( 'admin_init', array( __CLASS__, 'ensure' ) );
	}

	public static function cron_stock() {
		Ship_Sheep_Sync::start( 'stock' );
	}

	public static function cron_price() {
		Ship_Sheep_Sync::start( 'price' );
	}

	public static function manual_start( $type, $dry = 0, $force = 1, $only = 0 ) {
		Ship_Sheep_Sync::start( $type, (bool) $dry, (bool) $force, false, (int) $only );
	}

	/**
	 * Agenda uma execução manual em segundo plano.
	 */
	public static function queue( $type, $dry = false, $only = 0 ) {
		as_enqueue_async_action( self::START, array( $type, $dry ? 1 : 0, 1, (int) $only ), SHIP_SHEEP_GROUP );
	}

	/**
	 * Garante que os agendamentos existem de acordo com as definições.
	 */
	public static function ensure() {
		if ( ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}
		$has_supplier = (bool) Ship_Sheep_Suppliers::enabled_ids();

		if ( Ship_Sheep_Plugin::get( 'stock_enabled' ) && $has_supplier ) {
			if ( ! as_has_scheduled_action( self::STOCK ) ) {
				$interval = DAY_IN_SECONDS;
				as_schedule_recurring_action( time() + 5 * MINUTE_IN_SECONDS, $interval, self::STOCK, array(), SHIP_SHEEP_GROUP );
			}
		} elseif ( as_has_scheduled_action( self::STOCK ) ) {
			as_unschedule_all_actions( self::STOCK );
		}

		if ( Ship_Sheep_Plugin::get( 'price_enabled' ) && $has_supplier ) {
			if ( ! as_has_scheduled_action( self::PRICE ) ) {
				$utc = Ship_Sheep_Plugin::utc_hour( Ship_Sheep_Plugin::get( 'price_hour' ) );
				as_schedule_cron_action( time(), sprintf( '15 %d * * *', $utc ), self::PRICE, array(), SHIP_SHEEP_GROUP );
			}
		} elseif ( as_has_scheduled_action( self::PRICE ) ) {
			as_unschedule_all_actions( self::PRICE );
		}
	}

	public static function reschedule() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::STOCK );
			as_unschedule_all_actions( self::PRICE );
		}
		self::ensure();
	}

	public static function next( $hook ) {
		return function_exists( 'as_next_scheduled_action' ) ? as_next_scheduled_action( $hook ) : false;
	}
}
