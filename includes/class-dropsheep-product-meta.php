<?php
/**
 * Campos na ficha do produto (separador Inventário): fornecedor e chave, bloqueios e as ofertas
 * de cada fornecedor para o mesmo produto.
 */

defined( 'ABSPATH' ) || exit;

final class Ship_Sheep_Product_Meta {

	public static function init() {
		add_action( 'woocommerce_product_options_inventory_product_data', array( __CLASS__, 'render' ) );
		add_action( 'woocommerce_admin_process_product_object', array( __CLASS__, 'save' ) );
		add_action( 'woocommerce_variation_options_inventory', array( __CLASS__, 'render_variation' ), 10, 3 );
		add_action( 'woocommerce_admin_process_variation_object', array( __CLASS__, 'save_variation' ), 10, 2 );
	}

	private static function supplier_options() {
		$opts = array( '' => __( '— automatic (by SKU) —', 'ship-sheep-supplier-feed-sync' ) );
		foreach ( Ship_Sheep_Suppliers::all() as $id => $s ) {
			$opts[ $id ] = $s['name'] . ( $s['enabled'] ? '' : __( ' (off)', 'ship-sheep-supplier-feed-sync' ) );
		}
		return $opts;
	}

	public static function render() {
		global $product_object;
		if ( ! Ship_Sheep_Suppliers::all() ) {
			return;
		}
		$p    = $product_object;
		$cost = $p ? $p->get_meta( '_dropsheep_cost' ) : '';

		echo '<div class="options_group dropsheep-options">';
		wp_nonce_field( 'dropsheep_product_meta', 'dropsheep_product_nonce' );
		echo '<p class="form-field"><strong>Ship Sheep</strong>';
		if ( '' !== $cost ) {
			echo ' &nbsp;<span style="color:#646970">' . esc_html__( 'Cost:', 'ship-sheep-supplier-feed-sync' ) . ' ' . wp_kses_post( wc_price( $cost ) ) . ' ' . esc_html__( 'excl. VAT', 'ship-sheep-supplier-feed-sync' ) . '</span>';
		}
		echo '</p>';

		woocommerce_wp_select(
			array(
				'id'          => '_dropsheep_supplier',
				'label'       => __( 'Supplier', 'ship-sheep-supplier-feed-sync' ),
				'options'     => self::supplier_options(),
				'desc_tip'    => true,
				'description' => __( 'Main supplier of this product. With “automatic”, the plugin looks it up by SKU at each supplier.', 'ship-sheep-supplier-feed-sync' ),
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'          => '_dropsheep_key',
				'label'       => __( 'Supplier key', 'ship-sheep-supplier-feed-sync' ),
				'placeholder' => __( 'automatic by SKU', 'ship-sheep-supplier-feed-sync' ),
				'desc_tip'    => true,
				'description' => __( 'Format product_id:variant_id (e.g.: 29860:0), or product_id:* to group all variants into a simple product. Empty = automatic matching.', 'ship-sheep-supplier-feed-sync' ),
			)
		);
		woocommerce_wp_checkbox(
			array(
				'id'          => '_dropsheep_lock_price',
				'label'       => __( 'Lock price', 'ship-sheep-supplier-feed-sync' ),
				'description' => __( 'Do not update this product\'s price', 'ship-sheep-supplier-feed-sync' ),
			)
		);
		woocommerce_wp_checkbox(
			array(
				'id'          => '_dropsheep_lock_stock',
				'label'       => __( 'Lock stock', 'ship-sheep-supplier-feed-sync' ),
				'description' => __( 'Do not update this product\'s stock', 'ship-sheep-supplier-feed-sync' ),
			)
		);

		if ( $p && $p->get_id() ) {
			self::offers_box( $p->get_id(), $p->is_type( 'variable' ) );
		}
		echo '</div>';
	}

	/**
	 * Tabela com os fornecedores que têm este produto.
	 */
	public static function offers_box( $pid, $variable = false ) {
		if ( $variable ) {
			echo '<p class="form-field"><span class="description">' . esc_html__( 'Product with variations: the supplier and offers are shown in each variation.', 'ship-sheep-supplier-feed-sync' ) . '</span></p>';
			return;
		}
		$offers = Ship_Sheep_Offers::summary( $pid );
		if ( ! $offers ) {
			return;
		}
		$active = Ship_Sheep_Offers::active( $pid );
		echo '<div class="form-field" style="padding:0 12px 12px 162px"><table class="widefat striped" style="max-width:520px"><thead><tr><th>' . esc_html__( 'Supplier', 'ship-sheep-supplier-feed-sync' ) . '</th><th>' . esc_html__( 'Key', 'ship-sheep-supplier-feed-sync' ) . '</th><th style="text-align:right">' . esc_html__( 'Stock', 'ship-sheep-supplier-feed-sync' ) . '</th><th style="text-align:right">' . esc_html__( 'Cost', 'ship-sheep-supplier-feed-sync' ) . '</th><th style="text-align:right">' . esc_html__( 'Calculated price', 'ship-sheep-supplier-feed-sync' ) . '</th></tr></thead><tbody>';
		foreach ( $offers as $o ) {
			$is = $active && (int) $active[0] === (int) $o['s'] && (string) $active[1] === (string) $o['k'];
			printf(
				'<tr%s><td>%s%s</td><td><code>%s</code></td><td style="text-align:right">%s</td><td style="text-align:right">%s</td><td style="text-align:right">%s</td></tr>',
				$is ? ' style="font-weight:600"' : '',
				esc_html( Ship_Sheep_Suppliers::name( $o['s'] ) ),
				$is ? ' ✓' : '',
				esc_html( $o['k'] ),
				null === $o['q'] ? '—' : (int) $o['q'],
				null === $o['c'] ? '—' : wp_kses_post( wc_price( $o['c'] ) ),
				null === $o['g'] ? '—' : wp_kses_post( wc_price( $o['g'] ) )
			);
		}
		echo '</tbody></table><p class="description">' . esc_html__( '✓ = supplier in use (price and stock). Updated on sync.', 'ship-sheep-supplier-feed-sync' ) . '</p></div>';
	}

	public static function save( $product ) {
		if ( ! isset( $_POST['dropsheep_product_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['dropsheep_product_nonce'] ) ), 'dropsheep_product_meta' ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_product', $product->get_id() ) ) {
			return;
		}
		if ( ! isset( $_POST['_dropsheep_supplier'] ) && ! isset( $_POST['_dropsheep_key'] ) ) {
			return;
		}
		$sid = isset( $_POST['_dropsheep_supplier'] ) ? absint( $_POST['_dropsheep_supplier'] ) : 0;
		$key = isset( $_POST['_dropsheep_key'] ) ? sanitize_text_field( wp_unslash( $_POST['_dropsheep_key'] ) ) : '';
		$product->update_meta_data( '_dropsheep_supplier', $sid && Ship_Sheep_Suppliers::get( $sid ) ? $sid : '' );
		$product->update_meta_data( '_dropsheep_key', self::clean_key( $key ) );
		$product->update_meta_data( '_dropsheep_lock_price', isset( $_POST['_dropsheep_lock_price'] ) ? 'yes' : 'no' );
		$product->update_meta_data( '_dropsheep_lock_stock', isset( $_POST['_dropsheep_lock_stock'] ) ? 'yes' : 'no' );
		Ship_Sheep_Catalog::flush_store_map();
	}

	public static function clean_key( $key ) {
		$key = trim( (string) $key );
		if ( '' === $key ) {
			return '';
		}
		return false === strpos( $key, ':' ) ? $key . ':0' : $key;
	}

	public static function render_variation( $loop, $variation_data, $variation ) {
		if ( ! Ship_Sheep_Suppliers::all() ) {
			return;
		}
		woocommerce_wp_select(
			array(
				'id'            => "_dropsheep_supplier{$loop}",
				'name'          => "_dropsheep_supplier[{$loop}]",
				'value'         => get_post_meta( $variation->ID, '_dropsheep_supplier', true ),
				'label'         => __( 'Supplier', 'ship-sheep-supplier-feed-sync' ),
				'options'       => self::supplier_options(),
				'wrapper_class' => 'form-row form-row-first',
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'            => "_dropsheep_key{$loop}",
				'name'          => "_dropsheep_key[{$loop}]",
				'value'         => get_post_meta( $variation->ID, '_dropsheep_key', true ),
				'label'         => __( 'Supplier key', 'ship-sheep-supplier-feed-sync' ),
				'placeholder'   => __( 'automatic by SKU', 'ship-sheep-supplier-feed-sync' ),
				'desc_tip'      => true,
				'description'   => __( 'Format product_id:variant_id.', 'ship-sheep-supplier-feed-sync' ),
				'wrapper_class' => 'form-row form-row-last',
			)
		);
		echo '<div style="clear:both"></div>';
		wp_nonce_field( 'dropsheep_product_meta', 'dropsheep_product_nonce' );
		self::offers_box( $variation->ID );
	}

	public static function save_variation( $variation, $i ) {
		if ( ! isset( $_POST['dropsheep_product_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['dropsheep_product_nonce'] ) ), 'dropsheep_product_meta' ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_product', $variation->get_id() ) ) {
			return;
		}
		if ( ! isset( $_POST['_dropsheep_key'][ $i ] ) ) {
			return;
		}
		$sid = isset( $_POST['_dropsheep_supplier'][ $i ] ) ? absint( $_POST['_dropsheep_supplier'][ $i ] ) : 0;
		$key = sanitize_text_field( wp_unslash( $_POST['_dropsheep_key'][ $i ] ) );
		$variation->update_meta_data( '_dropsheep_supplier', $sid && Ship_Sheep_Suppliers::get( $sid ) ? $sid : '' );
		$variation->update_meta_data( '_dropsheep_key', self::clean_key( $key ) );
	}
}
