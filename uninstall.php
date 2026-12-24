<?php
/**
 * Desinstalação do Dropsheep Lite.
 *
 * Só apaga dados se a opção «Ao desinstalar: apagar…» estiver ligada no Painel.
 * Os produtos criados na loja nunca são apagados (ficam como produtos normais do WooCommerce).
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// O Dropsheep Pro usa os mesmos dados: se estiver instalado, não se apaga nada.
if ( file_exists( WP_PLUGIN_DIR . '/dropsheep/dropsheep.php' ) ) {
	return;
}

global $wpdb;

$ship_sheep_settings = get_option( 'dropsheep_settings', array() );

// Tarefas agendadas: removem-se sempre, para não ficarem a correr sem o plugin.
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( '', array(), 'dropsheep' );
}
foreach ( array( 'dropsheep_cron_stock', 'dropsheep_cron_price', 'dropsheep_cron_catalog' ) as $ship_sheep_hook ) {
	wp_clear_scheduled_hook( $ship_sheep_hook );
}

if ( empty( $ship_sheep_settings['uninstall_delete'] ) ) {
	return;
}

// Tabelas.
foreach ( array( 'dropsheep_log', 'dropsheep_suppliers', 'dropsheep_catalog', 'dropsheep_tr_cache' ) as $ship_sheep_table ) {
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}{$ship_sheep_table}" ); // phpcs:ignore WordPress.DB -- plugin table, values prepared.
}

// Opções e transientes (prefixo dropsheep_).
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'dropsheep\\_%' OR option_name LIKE '\\_transient\\_dropsheep\\_%' OR option_name LIKE '\\_transient\\_timeout\\_dropsheep\\_%'" ); // phpcs:ignore WordPress.DB -- plugin table, values prepared.

// Metadados de ligação nos produtos, imagens e linhas de encomenda (os produtos ficam).
$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE '\\_dropsheep\\_%'" ); // phpcs:ignore WordPress.DB -- plugin table, values prepared.
$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_order_itemmeta WHERE meta_key LIKE '\\_dropsheep\\_%'" ); // phpcs:ignore WordPress.DB -- plugin table, values prepared.

// Per-user choices.
delete_metadata( 'user', 0, 'dropsheep_ui_lang', '', true );
delete_metadata( 'user', 0, 'dropsheep_setup_notice_dismissed', '', true );

// Private folder in uploads (feed copies and temporary files).
require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
$ship_sheep_uploads = wp_upload_dir( null, false );
$ship_sheep_fs      = new WP_Filesystem_Direct( null );
$ship_sheep_fs->rmdir( trailingslashit( $ship_sheep_uploads['basedir'] ) . 'ship-sheep-supplier-feed-sync', true );
