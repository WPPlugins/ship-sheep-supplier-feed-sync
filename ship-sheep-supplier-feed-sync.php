<?php
/**
 * Plugin Name:       Ship Sheep Supplier Feed Sync for WooCommerce
 * Plugin URI:        https://infinityplugins.com/ship-sheep/
 * Description:       Connect your WooCommerce store to a dropshipping supplier with a CSV or XML feed: browse the supplier catalog, create products in bulk and keep stock and prices up to date.
 * Version:           1.0.3
 * Author:            Infinity Plugins
 * Author URI:        https://infinityplugins.com/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       ship-sheep-supplier-feed-sync
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * WC requires at least: 8.0
 *
 * @package Ship Sheep
 */

defined( 'ABSPATH' ) || exit;

define( 'SHIP_SHEEP_VERSION', '1.0.3' );
define( 'SHIP_SHEEP_FILE', __FILE__ );
define( 'SHIP_SHEEP_DIR', plugin_dir_path( __FILE__ ) );
define( 'SHIP_SHEEP_URL', plugin_dir_url( __FILE__ ) );
define( 'SHIP_SHEEP_GROUP', 'dropsheep' ); // Action Scheduler group (shared with the Pro version).

$ship_sheep_files = array(
	'class-dropsheep-i18n',
	'class-dropsheep-plugin',
	'class-dropsheep-suppliers',
	'class-dropsheep-presets',
	'class-dropsheep-source',
	'class-dropsheep-mapper',
	'class-dropsheep-feed',
	'class-dropsheep-matcher',
	'class-dropsheep-pricing',
	'class-dropsheep-offers',
	'class-dropsheep-sync',
	'class-dropsheep-scheduler',
	'class-dropsheep-product-meta',
	'class-dropsheep-catalog',
	'class-dropsheep-rest',
	'class-dropsheep-cat-map',
	'class-dropsheep-creator',
	'admin/class-dropsheep-admin',
	'admin/class-dropsheep-admin-suppliers',
	'admin/class-dropsheep-wizard',
	'admin/class-dropsheep-catalog-admin',
);
foreach ( $ship_sheep_files as $ship_sheep_file ) {
	require_once SHIP_SHEEP_DIR . 'includes/' . $ship_sheep_file . '.php';
}
unset( $ship_sheep_files, $ship_sheep_file );

register_activation_hook( __FILE__, array( 'Ship_Sheep_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Ship_Sheep_Plugin', 'deactivate' ) );

add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);

/**
 * Dropsheep Pro (the paid version) uses the same data. When it is active, Lite stays idle
 * and Pro deactivates it.
 */
function ship_sheep_pro_active() {
	return defined( 'DSP_VERSION' ) || class_exists( 'DSP_Plugin', false );
}

/**
 * HTML allowed in the plugin's admin output: post tags plus the form fields the screens use.
 *
 * @return array
 */
function ship_sheep_allowed_html() {
	static $tags = null;
	if ( null === $tags ) {
		$tags   = wp_kses_allowed_html( 'post' );
		$fields = array(
			'type'         => true,
			'name'         => true,
			'value'        => true,
			'checked'      => true,
			'disabled'     => true,
			'selected'     => true,
			'step'         => true,
			'min'          => true,
			'max'          => true,
			'placeholder'  => true,
			'size'         => true,
			'readonly'     => true,
			'required'     => true,
			'multiple'     => true,
			'for'          => true,
			'action'       => true,
			'method'       => true,
			'autocomplete' => true,
			'form'         => true,
			'class'        => true,
			'id'           => true,
			'style'        => true,
			'title'        => true,
		);
		foreach ( array( 'form', 'input', 'select', 'option', 'optgroup', 'button', 'textarea', 'label' ) as $tag ) {
			$tags[ $tag ] = array_merge( isset( $tags[ $tag ] ) ? $tags[ $tag ] : array(), $fields );
		}
		foreach ( array( 'progress', 'meter' ) as $tag ) {
			$tags[ $tag ] = array( 'value' => true, 'max' => true, 'class' => true );
		}
	}
	return $tags;
}

add_action(
	'plugins_loaded',
	function () {
		if ( ship_sheep_pro_active() ) {
			return;
		}
		add_action( 'init', array( 'Ship_Sheep_I18n', 'init' ), 0 );
		Ship_Sheep_Plugin::init();
	},
	20
);
