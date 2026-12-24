<?php
/**
 * Página de administração: menu Dropsheep.
 */

defined( 'ABSPATH' ) || exit;

final class Ship_Sheep_Admin {

	const SLUG = 'dropsheep';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 55 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_dropsheep_save', array( __CLASS__, 'save' ) );
		add_action( 'admin_post_dropsheep_run', array( __CLASS__, 'run' ) );
		add_action( 'admin_post_dropsheep_refresh', array( __CLASS__, 'refresh' ) );
		add_action( 'admin_notices', array( __CLASS__, 'global_notices' ) );
		add_action( 'admin_post_dropsheep_dismiss_setup', array( __CLASS__, 'dismiss_setup' ) );
		add_filter( 'admin_body_class', array( __CLASS__, 'body_class' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( SHIP_SHEEP_FILE ), array( __CLASS__, 'links' ) );
	}

	public static function links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url( 'painel' ) ) . '">' . esc_html__( 'Settings', 'ship-sheep-supplier-feed-sync' ) . '</a>' );
		$links[] = '<a href="' . esc_url( self::url( 'pro' ) ) . '" style="font-weight:600">' . esc_html__( 'Upgrade to Pro', 'ship-sheep-supplier-feed-sync' ) . '</a>';
		return $links;
	}

	/* ------------------------------------------------------------------ */
	/* Dropsheep Pro: o que a versão Lite não tem                          */
	/* ------------------------------------------------------------------ */

	/**
	 * Página do Dropsheep Pro em dropsheep.site.
	 */
	public static function pro_url( $campaign = 'upgrade' ) {
		return add_query_arg(
			array(
				'utm_source'   => 'shipsheep',
				'utm_medium'   => 'plugin',
				'utm_campaign' => sanitize_key( $campaign ),
			),
			'https://infinityplugins.com/ship-sheep/'
		);
	}

	public static function pro_badge() {
		return '<span class="dropsheep-pro-badge">Pro</span>';
	}

	/**
	 * Linha de formulário de uma opção que só existe no Dropsheep Pro (a cinzento, sem campo).
	 */
	public static function pro_row( $label, $text ) {
		echo '<tr class="dropsheep-pro-row"><th>' . esc_html( $label ) . ' <span class="dropsheep-pro-badge">Pro</span></th><td><p class="description">' . esc_html( $text ) . ' <a href="' . esc_url( self::url( 'pro' ) ) . '">' . esc_html__( 'Available in the Pro version', 'ship-sheep-supplier-feed-sync' ) . '</a></p></td></tr>';
	}

	/**
	 * Cartão com funções do Dropsheep Pro.
	 */
	public static function pro_card( $title, $text, array $items = array() ) {
		echo '<div class="dropsheep-card dropsheep-pro-card"><h2>' . esc_html( $title ) . ' <span class="dropsheep-pro-badge">Pro</span></h2><p>' . esc_html( $text ) . '</p>';
		if ( $items ) {
			echo '<ul class="dropsheep-pro-list">';
			foreach ( $items as $it ) {
				echo '<li><span class="dashicons dashicons-yes" aria-hidden="true"></span>' . esc_html( $it ) . '</li>';
			}
			echo '</ul>';
		}
		echo '<p class="dropsheep-pro-actions"><a class="button button-primary" href="' . esc_url( self::pro_url( 'card' ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Discover the Pro version', 'ship-sheep-supplier-feed-sync' ) . '</a> <a class="button-link" href="' . esc_url( self::url( 'pro' ) ) . '">' . esc_html__( 'Compare Lite and Pro', 'ship-sheep-supplier-feed-sync' ) . '</a></p></div>';
	}

	/**
	 * Botão «Adicionar fornecedor»: na Lite só há um.
	 */
	public static function pro_add_supplier_button() {
		if ( ! Ship_Sheep_Suppliers::all() ) {
			return '<a class="button button-primary" href="' . esc_url( Ship_Sheep_Admin_Suppliers::edit_url( 0 ) ) . '"><span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span>' . esc_html__( 'Add supplier', 'ship-sheep-supplier-feed-sync' ) . '</a>';
		}
		return '<a class="button dropsheep-btn-pro" href="' . esc_url( self::url( 'pro' ) ) . '" title="' . esc_attr__( 'Multiple suppliers: Pro version', 'ship-sheep-supplier-feed-sync' ) . '"><span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span>' . esc_html__( 'Add supplier', 'ship-sheep-supplier-feed-sync' ) . ' ' . self::pro_badge() . '</a>';
	}

	public static function menu() {
		// Ícone do menu: a ovelha do logótipo (o WordPress recolore o SVG conforme o esquema de cores).
		$svg  = (string) Ship_Sheep_Plugin::fs()->get_contents( SHIP_SHEEP_DIR . 'assets/img/menu-icon.svg' );
		$icon = $svg ? 'data:image/svg+xml;base64,' . base64_encode( $svg ) : 'dashicons-cloud'; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic auth / SVG data URI.
		add_menu_page( 'Ship Sheep', 'Ship Sheep', Ship_Sheep_Plugin::CAP, self::SLUG, array( __CLASS__, 'page' ), $icon, 56 );
		add_submenu_page( self::SLUG, 'Ship Sheep', __( 'Dashboard', 'ship-sheep-supplier-feed-sync' ), Ship_Sheep_Plugin::CAP, self::SLUG, array( __CLASS__, 'page' ) );
		add_submenu_page( self::SLUG, __( 'Suppliers', 'ship-sheep-supplier-feed-sync' ), __( 'Suppliers', 'ship-sheep-supplier-feed-sync' ), Ship_Sheep_Plugin::CAP, self::SLUG . '&tab=fornecedores', '__return_null' );
	}

	/**
	 * Logótipo em SVG (inline, sem pedidos extra).
	 */
	public static function logo( $size = 40 ) {
		return '<img class="dropsheep-logo" src="' . esc_url( SHIP_SHEEP_URL . 'assets/img/logo.svg' ) . '" width="' . (int) $size . '" height="' . (int) $size . '" alt="">';
	}

	/**
	 * Cabeçalho comum a todos os ecrãs do Dropsheep.
	 *
	 * @param string $sub     Linha por baixo do nome.
	 * @param string $actions HTML dos botões à direita (já escapado).
	 */
	public static function brand( $sub = '', $actions = '' ) {
		/**
		 * Topo das páginas do Dropsheep, antes do cabeçalho (aviso do site dropsheep.site, entre outros).
		 */
		do_action( 'ship_sheep_admin_top' );
		echo '<header class="dropsheep-brand">' . wp_kses( self::logo( 44 ), ship_sheep_allowed_html() );
		echo '<div class="dropsheep-brand-txt"><h1>Ship Sheep <span class="dropsheep-lite-badge">Lite</span> <span class="dropsheep-ver">v' . esc_html( SHIP_SHEEP_VERSION ) . '</span></h1>';
		echo '<p>' . esc_html( $sub ? $sub : __( 'Dropshipping for WooCommerce', 'ship-sheep-supplier-feed-sync' ) ) . '</p></div>';
		echo '<div class="dropsheep-brand-actions">' . wp_kses( Ship_Sheep_I18n::switcher() . $actions, ship_sheep_allowed_html() ) . '</div>';
		echo '</header><hr class="wp-header-end">';
	}

	public static function body_class( $classes ) {
		return self::is_screen() ? $classes . ' dropsheep-screen' : $classes;
	}

	public static function url( $tab, array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::SLUG, 'tab' => $tab ), $args ), admin_url( 'admin.php' ) );
	}

	public static function is_screen() {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		return 0 === strpos( $page, 'dropsheep' );
	}

	public static function assets() {
		if ( ! self::is_screen() ) {
			return;
		}
		wp_enqueue_style( 'dropsheep-admin', SHIP_SHEEP_URL . 'assets/admin.css', array(), SHIP_SHEEP_VERSION );
		wp_enqueue_script( 'dropsheep-admin', SHIP_SHEEP_URL . 'assets/admin.js', array(), SHIP_SHEEP_VERSION, true );
		wp_localize_script(
			'dropsheep-admin',
			'SHIP_SHEEP_ADMIN',
			array(
				'rest'   => esc_url_raw( rest_url( Ship_Sheep_REST::NS . '/' ) ),
				'nonce'  => wp_create_nonce( 'wp_rest' ),
				'locale' => Ship_Sheep_I18n::bcp47(),
				'i18n'   => Ship_Sheep_I18n::js(),
			)
		);
	}

	public static function notice( $type, $msg ) {
		set_transient( 'dropsheep_notice_' . get_current_user_id(), array( $type, $msg ), 120 );
	}

	public static function redirect( $tab, array $args = array() ) {
		wp_safe_redirect( self::url( $tab, $args ) );
		exit;
	}

	private static function guard() {
		if ( ! current_user_can( Ship_Sheep_Plugin::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'ship-sheep-supplier-feed-sync' ) );
		}
	}

	/**
	 * The only notice outside the plugin's own pages: a setup reminder, shown on the Plugins
	 * screen only, while no supplier exists, until the user dismisses it. It never advertises Pro.
	 */
	public static function global_notices() {
		if ( ! current_user_can( Ship_Sheep_Plugin::CAP ) || self::is_screen() ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'plugins' !== $screen->id ) {
			return;
		}
		if ( get_user_meta( get_current_user_id(), 'dropsheep_setup_notice_dismissed', true ) ) {
			return;
		}
		if ( Ship_Sheep_Plugin::get( 'wizard_done' ) || Ship_Sheep_Suppliers::all() ) {
			return;
		}
		$dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=dropsheep_dismiss_setup' ), 'dropsheep_dismiss_setup' );
		echo '<div class="notice notice-info"><p><strong>Ship Sheep:</strong> ' . esc_html__( 'the first supplier still needs to be set up.', 'ship-sheep-supplier-feed-sync' ) . ' <a href="' . esc_url( Ship_Sheep_Wizard::url() ) . '">' . esc_html__( 'Open the wizard', 'ship-sheep-supplier-feed-sync' ) . '</a> · <a href="' . esc_url( $dismiss ) . '">' . esc_html__( 'Dismiss', 'ship-sheep-supplier-feed-sync' ) . '</a></p></div>';
	}

	public static function dismiss_setup() {
		check_admin_referer( 'dropsheep_dismiss_setup' );
		if ( ! current_user_can( Ship_Sheep_Plugin::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'ship-sheep-supplier-feed-sync' ) );
		}
		update_user_meta( get_current_user_id(), 'dropsheep_setup_notice_dismissed', 1 );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'plugins.php' ) );
		exit;
	}

	/* ------------------------------------------------------------------ */
	/* Ações                                                               */
	/* ------------------------------------------------------------------ */

	public static function save() {
		self::guard();
		check_admin_referer( 'dropsheep_save' );

		$tab = isset( $_POST['tab'] ) ? sanitize_key( wp_unslash( $_POST['tab'] ) ) : 'painel';
		$in  = isset( $_POST['dropsheep'] ) && is_array( $_POST['dropsheep'] ) ? map_deep( wp_unslash( $_POST['dropsheep'] ), 'sanitize_text_field' ) : array();
		$new = array();

		$f   = function ( $k, $min = null, $max = null ) use ( $in ) {
			$v = isset( $in[ $k ] ) ? (float) str_replace( ',', '.', (string) $in[ $k ] ) : 0;
			if ( null !== $min ) {
				$v = max( $min, $v );
			}
			if ( null !== $max ) {
				$v = min( $max, $v );
			}
			return $v;
		};
		$opt = function ( $k, array $allowed, $default ) use ( $in ) {
			return isset( $in[ $k ] ) && in_array( (string) $in[ $k ], $allowed, true ) ? (string) $in[ $k ] : $default;
		};
		$chk = function ( $k ) use ( $in ) {
			return empty( $in[ $k ] ) ? 0 : 1;
		};

		switch ( $tab ) {
			case 'painel':
				$new['notify_email']    = sanitize_email( (string) ( $in['notify_email'] ?? '' ) );
				$new['catalog_enabled'] = $chk( 'catalog_enabled' );
				$new['catalog_hour']    = (int) $f( 'catalog_hour', 0, 23 );
				$new['uninstall_delete'] = $chk( 'uninstall_delete' );
				break;

			case 'stock':
				$new['stock_enabled']      = $chk( 'stock_enabled' );
				$new['stock_offset']       = (int) $f( 'stock_offset', 0, 100 );
				$new['stock_missing']      = $opt( 'stock_missing', array( 'outofstock', 'ignore' ), 'outofstock' );
				$new['stock_force_manage'] = $chk( 'stock_force_manage' );
				$new['combo_stock']        = $opt( 'combo_stock', array( 'max', 'sum', 'ignore' ), 'max' );
				$new['combo_price']        = $opt( 'combo_price', array( 'max', 'min' ), 'max' );
				break;

			case 'precos':
				$new['price_enabled']      = $chk( 'price_enabled' );
				$new['price_hour']         = (int) $f( 'price_hour', 0, 23 );
				$new['markup']             = $f( 'markup', 0, 1000 );
				$new['markup_fixed']       = $f( 'markup_fixed', 0, 1000 );
				$new['store_tax']          = $f( 'store_tax', 0, 50 );
				$new['rounding']           = $opt( 'rounding', array_map( 'strval', array_keys( Ship_Sheep_Pricing::roundings() ) ), '90' );
				$new['sale_policy']        = $opt( 'sale_policy', array( 'keep', 'clear_if_higher', 'clear' ), 'clear_if_higher' );
				break;
			case 'criacao':
				$new['create_status']      = $opt( 'create_status', array_keys( Ship_Sheep_Creator::statuses() ), 'draft' );
				$new['create_images']      = (int) $f( 'create_images', 0, 10 );
				$new['create_default_cat'] = (int) $f( 'create_default_cat', 0 );
				$new['create_brand']       = $chk( 'create_brand' );
				$new['create_batch']       = (int) $f( 'create_batch', 1, 20 );
				$new['create_sku']         = $opt( 'create_sku', array_keys( Ship_Sheep_Creator::sku_modes() ), 'prefixed' );
				break;

			case 'categorias':
				$sid    = isset( $_POST['sid'] ) ? absint( $_POST['sid'] ) : 0;
				$in_map = array();
				if ( $sid && isset( $_POST['dropsheep_map'] ) && is_array( $_POST['dropsheep_map'] ) ) {
					// Only category paths that exist in this supplier's catalog are accepted.
					$known = Ship_Sheep_Catalog::cat_paths( $sid );
					$raw   = map_deep( wp_unslash( $_POST['dropsheep_map'] ), 'sanitize_text_field' );
					foreach ( $raw as $c => $v ) {
						$c = (string) $c;
						if ( ! isset( $known[ $c ] ) || is_array( $v ) ) {
							continue;
						}
						$v              = (string) $v;
						$in_map[ $c ]   = 'new' === $v ? 'new' : ( '' === $v ? '' : absint( $v ) );
					}
				}
				if ( $sid && Ship_Sheep_Suppliers::get( $sid ) ) {
					$map = Ship_Sheep_Creator::save_map( $sid, $in_map );
					self::notice( 'success', sprintf( /* translators: %1$d: number, %2$s: value */ __( 'Mapping saved: %1$d categories from %2$s with a decision.', 'ship-sheep-supplier-feed-sync' ), count( $map ), Ship_Sheep_Suppliers::name( $sid ) ) );
				}
				$args = array( 'sid' => $sid );
				if ( isset( $_POST['dropsheep_filter'] ) ) {
					$args['f'] = sanitize_key( wp_unslash( $_POST['dropsheep_filter'] ) );
				}
				self::redirect( 'categorias', $args );
				break;

			default:
				self::redirect( 'painel' );
		}

		$before = Ship_Sheep_Plugin::settings();
		Ship_Sheep_Plugin::update( $new );
		Ship_Sheep_Scheduler::reschedule();
		Ship_Sheep_Catalog::reschedule();
		if ( 'precos' === $tab || 'stock' === $tab ) {
			foreach ( array( 'markup', 'markup_fixed', 'store_tax', 'rounding', 'combo_price' ) as $k ) {
				if ( array_key_exists( $k, $new ) && $before[ $k ] != $new[ $k ] ) { // phpcs:ignore Universal.Operators.StrictComparisons
					Ship_Sheep_Catalog::queue_reprice();
					break;
				}
			}
		}
		self::notice( 'success', __( 'Settings saved.', 'ship-sheep-supplier-feed-sync' ) );
		self::redirect( $tab );
	}

	public static function run() {
		self::guard();
		check_admin_referer( 'dropsheep_run' );
		$type = isset( $_POST['type'] ) && 'price' === $_POST['type'] ? 'price' : 'stock';
		$dry  = ! empty( $_POST['dry'] );
		$only = isset( $_POST['supplier'] ) ? absint( $_POST['supplier'] ) : 0;

		if ( ! Ship_Sheep_Suppliers::enabled_ids() ) {
			self::notice( 'error', __( 'Turn on at least one supplier first.', 'ship-sheep-supplier-feed-sync' ) );
			self::redirect( 'fornecedores' );
		}
		if ( get_transient( 'dropsheep_lock_' . $type ) ) {
			self::notice( 'warning', __( 'A sync of this type is already running.', 'ship-sheep-supplier-feed-sync' ) );
			self::redirect( 'registo' );
		}
		Ship_Sheep_Scheduler::queue( $type, $dry, $only );
		self::notice( 'success', sprintf( /* translators: %1$s: value, %2$s: value */ __( '%1$s of %2$s scheduled. It starts in a moment; follow it here.', 'ship-sheep-supplier-feed-sync' ), $dry ? __( 'Dry run', 'ship-sheep-supplier-feed-sync' ) : __( 'Sync', 'ship-sheep-supplier-feed-sync' ), 'price' === $type ? __( 'prices', 'ship-sheep-supplier-feed-sync' ) : 'stock' ) );
		self::redirect( 'registo' );
	}

	public static function refresh() {
		self::guard();
		check_admin_referer( 'dropsheep_refresh' );
		if ( function_exists( 'wc_set_time_limit' ) ) {
			wc_set_time_limit( 600 );
		}
		$only = isset( $_POST['supplier'] ) ? absint( $_POST['supplier'] ) : 0;
		$ids  = $only ? array( $only ) : Ship_Sheep_Suppliers::enabled_ids();
		$msgs = array();
		$ok   = true;
		foreach ( $ids as $sid ) {
			$s = Ship_Sheep_Suppliers::get( $sid );
			if ( ! $s ) {
				continue;
			}
			$p = Ship_Sheep_Feed::refresh_products( $sid );
			if ( is_wp_error( $p ) ) {
				$ok     = false;
				$msgs[] = $s['name'] . __( ' (products): ', 'ship-sheep-supplier-feed-sync' ) . $p->get_error_message();
			} else {
				$msgs[] = $s['name'] . __( ' (products): ', 'ship-sheep-supplier-feed-sync' ) . number_format_i18n( count( $p ) ) . ' ' . __( 'rows', 'ship-sheep-supplier-feed-sync' );
			}
			if ( Ship_Sheep_Suppliers::feed_ready( $s, 'stock' ) ) {
				$st = Ship_Sheep_Feed::refresh_stock( $sid );
				if ( is_wp_error( $st ) ) {
					$ok     = false;
					$msgs[] = $s['name'] . __( ' (stock): ', 'ship-sheep-supplier-feed-sync' ) . $st->get_error_message();
				} else {
					$msgs[] = $s['name'] . __( ' (stock): ', 'ship-sheep-supplier-feed-sync' ) . number_format_i18n( $st['rows'] ) . ' ' . __( 'rows', 'ship-sheep-supplier-feed-sync' );
				}
			}
		}
		Ship_Sheep_Catalog::flush_store_map();
		self::notice( $ok ? 'success' : 'error', __( 'Feeds read — ', 'ship-sheep-supplier-feed-sync' ) . ( $msgs ? implode( ' · ', $msgs ) : __( 'no active supplier.', 'ship-sheep-supplier-feed-sync' ) ) );
		self::redirect( isset( $_POST['back'] ) ? sanitize_key( $_POST['back'] ) : 'preview' );
	}

	/* ------------------------------------------------------------------ */
	/* Página                                                              */
	/* ------------------------------------------------------------------ */

	public static function tabs() {
		return array(
			'painel'       => __( 'Dashboard', 'ship-sheep-supplier-feed-sync' ),
			'fornecedores' => __( 'Suppliers', 'ship-sheep-supplier-feed-sync' ),
			'precos'       => __( 'Prices', 'ship-sheep-supplier-feed-sync' ),
			'stock'        => __( 'Stock', 'ship-sheep-supplier-feed-sync' ),
			'criacao'      => __( 'Product creation', 'ship-sheep-supplier-feed-sync' ),
			'categorias'   => __( 'Categories', 'ship-sheep-supplier-feed-sync' ),
			'traducao'     => __( 'Translation', 'ship-sheep-supplier-feed-sync' ),
			'preview'      => __( 'Preview', 'ship-sheep-supplier-feed-sync' ),
			'registo'      => __( 'Log', 'ship-sheep-supplier-feed-sync' ),
			'pro'          => __( 'Lite vs Pro', 'ship-sheep-supplier-feed-sync' ),
		);
	}

	/**
	 * Ícone (dashicon) e frase de ajuda de cada separador.
	 */
	private static function tab_info( $tab ) {
		$info = array(
			'painel'       => array( 'dashboard', __( 'Sync and supplier status at a glance.', 'ship-sheep-supplier-feed-sync' ) ),
			'fornecedores' => array( 'groups', __( 'Connect your supplier by CSV or XML and pick the columns.', 'ship-sheep-supplier-feed-sync' ) ),
			'precos'       => array( 'tag', __( 'How the selling price is calculated from each supplier\'s cost.', 'ship-sheep-supplier-feed-sync' ) ),
			'stock'        => array( 'archive', __( 'How often and how the store stock follows the suppliers.', 'ship-sheep-supplier-feed-sync' ) ),
			'criacao'      => array( 'plus-alt', __( 'How products created in the store from the catalog are set up.', 'ship-sheep-supplier-feed-sync' ) ),
			'categorias'   => array( 'category', __( 'Match supplier categories to store categories.', 'ship-sheep-supplier-feed-sync' ) ),
			'traducao'     => array( 'translation', __( 'Automatic translation of names and descriptions into your store’s language. Available in the Pro version.', 'ship-sheep-supplier-feed-sync' ) ),
			'preview'      => array( 'visibility', __( 'See what changes in the store before syncing.', 'ship-sheep-supplier-feed-sync' ) ),
			'registo'      => array( 'list-view', __( 'History of syncs and errors.', 'ship-sheep-supplier-feed-sync' ) ),
			'pro'          => array( 'star-filled', __( 'What the Lite version includes and what the Pro version adds.', 'ship-sheep-supplier-feed-sync' ) ),
		);
		return $info[ $tab ] ?? array( 'admin-generic', '' );
	}

	public static function page() {
		if ( ! current_user_can( Ship_Sheep_Plugin::CAP ) ) {
			return;
		}
		$tabs = self::tabs();
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'painel'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation.
		$tab  = isset( $tabs[ $tab ] ) ? $tab : 'painel';

		echo '<div class="wrap dropsheep-wrap">';
		self::brand(
			'',
			'<a class="button" href="' . esc_url( admin_url( 'admin.php?page=' . Ship_Sheep_Catalog_Admin::SLUG ) ) . '"><span class="dashicons dashicons-screenoptions" aria-hidden="true"></span>' . esc_html__( 'Catalog', 'ship-sheep-supplier-feed-sync' ) . '</a>'
			. '<a class="button button-primary" href="' . esc_url( self::pro_url( 'header' ) ) . '" target="_blank" rel="noopener"><span class="dashicons dashicons-star-filled" aria-hidden="true"></span>' . esc_html__( 'Upgrade to Pro', 'ship-sheep-supplier-feed-sync' ) . '</a>'
		);

		echo '<nav class="dropsheep-nav" aria-label="' . esc_attr__( 'Ship Sheep sections', 'ship-sheep-supplier-feed-sync' ) . '">';
		foreach ( $tabs as $k => $label ) {
			$i = self::tab_info( $k );
			printf(
				'<a href="%s" class="%s"%s><span class="dashicons dashicons-%s" aria-hidden="true"></span>%s%s</a>',
				esc_url( self::url( $k ) ),
				esc_attr( trim( ( $k === $tab ? 'is-active' : '' ) . ( 'pro' === $k ? ' dropsheep-nav-pro' : '' ) ) ),
				$k === $tab ? ' aria-current="page"' : '',
				esc_attr( $i[0] ),
				esc_html( $label ),
				'traducao' === $k ? ' ' . wp_kses( self::pro_badge(), ship_sheep_allowed_html() ) : ''
			);
		}
		echo '</nav>';

		$n = get_transient( 'dropsheep_notice_' . get_current_user_id() );
		if ( $n ) {
			delete_transient( 'dropsheep_notice_' . get_current_user_id() );
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $n[0] ), esc_html( $n[1] ) );
		}

		$i = self::tab_info( $tab );
		echo '<div class="dropsheep-body">';
		// phpcs:ignore WordPress.Security.NonceVerification
		if ( ! ( 'fornecedores' === $tab && isset( $_GET['edit'] ) ) ) {
			echo '<div class="dropsheep-pagehead"><h2>' . esc_html( $tabs[ $tab ] ) . '</h2>' . ( $i[1] ? '<p>' . esc_html( $i[1] ) . '</p>' : '' ) . '</div>';
		}

		if ( 'fornecedores' === $tab ) {
			Ship_Sheep_Admin_Suppliers::render();
		} else {
			call_user_func( array( __CLASS__, 'tab_' . $tab ) );
		}

		echo '</div></div>';
	}

	public static function form_open( $tab, $extra = '' ) {
		echo wp_kses( '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"' . $extra . '>', ship_sheep_allowed_html() );
		wp_nonce_field( 'dropsheep_save' );
		echo '<input type="hidden" name="action" value="dropsheep_save"><input type="hidden" name="tab" value="' . esc_attr( $tab ) . '">';
	}

	private static function run_button( $type, $label, $dry = false, $primary = false, $supplier = 0 ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'dropsheep_run' );
		printf(
			'<input type="hidden" name="action" value="dropsheep_run"><input type="hidden" name="type" value="%s"><input type="hidden" name="dry" value="%d"><input type="hidden" name="supplier" value="%d"><button class="button %s">%s</button></form>',
			esc_attr( $type ),
			$dry ? 1 : 0,
			(int) $supplier,
			$primary ? 'button-primary' : '',
			esc_html( $label )
		);
	}

	private static function refresh_button( $label = null, $back = 'preview', $supplier = 0 ) {
		$label = $label ?? __( 'Read feeds now', 'ship-sheep-supplier-feed-sync' );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'dropsheep_refresh' );
		printf(
			'<input type="hidden" name="action" value="dropsheep_refresh"><input type="hidden" name="back" value="%s"><input type="hidden" name="supplier" value="%d"><button class="button">%s</button></form>',
			esc_attr( $back ),
			(int) $supplier,
			esc_html( $label )
		);
	}

	public static function when( $ts ) {
		if ( ! $ts ) {
			return '—';
		}
		return esc_html( wp_date( 'd/m/Y H:i', (int) $ts ) );
	}

	/**
	 * Opening of a table with escaped column headings.
	 *
	 * @param string $class   Table classes.
	 * @param array  $heads   Column headings (plain text).
	 */
	public static function table_open( $class, array $heads ) {
		echo '<table class="' . esc_attr( $class ) . '"><thead><tr>';
		foreach ( $heads as $h ) {
			echo '<th>' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
	}

	/**
	 * Table row with a single message spanning all columns.
	 */
	public static function table_empty( $cols, $text ) {
		echo '<tr><td colspan="' . (int) $cols . '">' . esc_html( $text ) . '</td></tr>';
	}

	private static function select( $name, array $options, $current, $attrs = '' ) {
		$h = '<select name="' . esc_attr( $name ) . '"' . $attrs . '>';
		foreach ( $options as $k => $l ) {
			$h .= sprintf( '<option value="%s"%s>%s</option>', esc_attr( $k ), selected( (string) $current, (string) $k, false ), esc_html( $l ) );
		}
		return $h . '</select>';
	}

	/* -------------------------- Painel ------------------------------- */

	private static function tab_painel() {
		$s         = Ship_Sheep_Plugin::settings();
		$suppliers = Ship_Sheep_Suppliers::all();
		$runs      = Ship_Sheep_Sync::runs();
		$last      = array( 'stock' => null, 'price' => null );
		foreach ( $runs as $r ) {
			if ( isset( $last[ $r['type'] ] ) && ! $last[ $r['type'] ] && ! $r['dry'] ) {
				$last[ $r['type'] ] = $r;
			}
		}

		if ( ! $suppliers ) {
			echo '<div class="dropsheep-card dropsheep-hero">' . wp_kses( self::logo( 88 ), ship_sheep_allowed_html() ) . '<div><h2>' . esc_html__( 'Welcome to Ship Sheep', 'ship-sheep-supplier-feed-sync' ) . '</h2><p>' . esc_html__( 'Start by connecting your supplier. The wizard guides you through 4 steps: supplier, feed test, prices and catalog.', 'ship-sheep-supplier-feed-sync' ) . '</p>';
			echo '<p><a class="button button-primary button-hero" href="' . esc_url( Ship_Sheep_Wizard::url() ) . '">' . esc_html__( 'Open the setup wizard', 'ship-sheep-supplier-feed-sync' ) . '</a> <a class="button button-hero" href="' . esc_url( Ship_Sheep_Admin_Suppliers::edit_url( 0 ) ) . '">' . esc_html__( 'Choose supplier', 'ship-sheep-supplier-feed-sync' ) . '</a></p></div></div>';
		}

		echo '<div class="dropsheep-card"><h2>' . esc_html__( 'Sync', 'ship-sheep-supplier-feed-sync' ) . '</h2><div class="dropsheep-grid">';
		foreach ( array( 'stock' => __( 'Stock', 'ship-sheep-supplier-feed-sync' ), 'price' => __( 'Prices', 'ship-sheep-supplier-feed-sync' ) ) as $t => $label ) {
			$r       = $last[ $t ];
			$enabled = 'stock' === $t ? $s['stock_enabled'] : $s['price_enabled'];
			echo '<div class="dropsheep-stat">' . esc_html( $label ) . ' — ';
			echo $enabled ? '<span class="dropsheep-pill done">' . esc_html__( 'automatic', 'ship-sheep-supplier-feed-sync' ) . '</span>' : '<span class="dropsheep-pill">' . esc_html__( 'manual only', 'ship-sheep-supplier-feed-sync' ) . '</span>';
			echo '<b>' . ( $r ? '<span class="dropsheep-pill ' . esc_attr( $r['status'] ) . '">' . esc_html( self::status_label( $r['status'] ) ) . '</span> ' . wp_kses( self::when( $r['started'] ), ship_sheep_allowed_html() ) : '—' ) . '</b>';
			echo '<span class="dropsheep-muted">' . esc_html__( 'Next:', 'ship-sheep-supplier-feed-sync' ) . ' ' . wp_kses( self::when( Ship_Sheep_Scheduler::next( 'stock' === $t ? Ship_Sheep_Scheduler::STOCK : Ship_Sheep_Scheduler::PRICE ) ), ship_sheep_allowed_html() ) . '</span></div>';
		}
		echo '</div><div class="dropsheep-actions">';
		self::run_button( 'stock', __( 'Sync stock now', 'ship-sheep-supplier-feed-sync' ), false, true );
		self::run_button( 'price', __( 'Sync prices now', 'ship-sheep-supplier-feed-sync' ) );
		self::run_button( 'price', __( 'Simulate prices (no changes)', 'ship-sheep-supplier-feed-sync' ), true );
		echo '<a class="button" href="' . esc_url( admin_url( 'admin.php?page=' . Ship_Sheep_Catalog_Admin::SLUG ) ) . '">' . esc_html__( 'Open the catalog', 'ship-sheep-supplier-feed-sync' ) . '</a>';
		echo '</div></div>';

		if ( $suppliers ) {
			$cat = Ship_Sheep_Catalog::meta();
			echo '<div class="dropsheep-card"><h2>' . esc_html__( 'Suppliers', 'ship-sheep-supplier-feed-sync' ) . '</h2><table class="widefat striped dropsheep-table"><thead><tr><th>' . esc_html__( 'Supplier', 'ship-sheep-supplier-feed-sync' ) . '</th><th>' . esc_html__( 'Product feed', 'ship-sheep-supplier-feed-sync' ) . '</th><th>' . esc_html__( 'Stock feed', 'ship-sheep-supplier-feed-sync' ) . '</th><th>' . esc_html__( 'Catalog', 'ship-sheep-supplier-feed-sync' ) . '</th><th></th></tr></thead><tbody>';
			foreach ( $suppliers as $id => $sup ) {
				$mp = Ship_Sheep_Feed::meta( $id, 'products' );
				$ms = Ship_Sheep_Feed::meta( $id, 'stock' );
				$mc = $cat[ $id ] ?? array();
				$fm = function ( $m, $ready ) {
					if ( ! $ready ) {
						return '<span class="dropsheep-muted">' . esc_html__( 'not set up', 'ship-sheep-supplier-feed-sync' ) . '</span>';
					}
					if ( ! empty( $m['error'] ) ) {
						return '<span class="dropsheep-down" title="' . esc_attr( $m['error'] ) . '">' . esc_html__( 'error', 'ship-sheep-supplier-feed-sync' ) . '</span><br><small>' . esc_html( wp_trim_words( $m['error'], 12 ) ) . '</small>';
					}
					return isset( $m['rows'] ) ? esc_html( number_format_i18n( $m['rows'] ) ) . ' ' . esc_html__( 'rows', 'ship-sheep-supplier-feed-sync' ) . '<br><small class="dropsheep-muted">' . self::when( $m['time'] ?? 0 ) . '</small>' : '<span class="dropsheep-muted">' . esc_html__( 'not read yet', 'ship-sheep-supplier-feed-sync' ) . '</span>';
				};
				$row  = '<tr><td><span class="dropsheep-dot" style="background:' . esc_attr( $sup['color'] ) . '"></span><strong>' . esc_html( $sup['name'] ) . '</strong>';
				$row .= $sup['enabled'] ? '' : ' <span class="dropsheep-pill">' . esc_html__( 'off', 'ship-sheep-supplier-feed-sync' ) . '</span>';
				$row .= '</td><td>' . $fm( $mp, Ship_Sheep_Suppliers::feed_ready( $sup, 'products' ) ) . '</td><td>';
				$row .= Ship_Sheep_Suppliers::feed_ready( $sup, 'stock' ) ? $fm( $ms, true ) : '<span class="dropsheep-muted">' . esc_html__( 'uses the product feed', 'ship-sheep-supplier-feed-sync' ) . '</span>';
				$row .= '</td><td>';
				$row .= isset( $mc['status'] ) && 'done' === $mc['status'] ? esc_html( number_format_i18n( $mc['products'] ) ) . ' ' . esc_html__( 'products', 'ship-sheep-supplier-feed-sync' ) . '<br><small class="dropsheep-muted">' . self::when( $mc['time'] ) . '</small>' : esc_html( array( 'empty' => __( 'not imported yet', 'ship-sheep-supplier-feed-sync' ), 'queued' => __( 'queued', 'ship-sheep-supplier-feed-sync' ), 'running' => __( 'importing…', 'ship-sheep-supplier-feed-sync' ), 'error' => __( 'error', 'ship-sheep-supplier-feed-sync' ) )[ $mc['status'] ?? '' ] ?? ( $mc['status'] ?? '—' ) );
				$row .= '</td><td><a href="' . esc_url( Ship_Sheep_Admin_Suppliers::edit_url( $id ) ) . '">' . esc_html__( 'Edit', 'ship-sheep-supplier-feed-sync' ) . '</a></td></tr>';
				echo wp_kses( $row, ship_sheep_allowed_html() );
			}
			echo '</tbody></table><div class="dropsheep-actions">';
			self::refresh_button( __( 'Read all feeds now', 'ship-sheep-supplier-feed-sync' ), 'painel' );
			echo wp_kses( self::pro_add_supplier_button(), ship_sheep_allowed_html() ) . '</div></div>';
		}

		self::pro_card(
			__( 'Do more with the Pro version', 'ship-sheep-supplier-feed-sync' ),
			__( 'Multiple suppliers, the cheapest one picked automatically, hourly stock and products translated into your store’s language.', 'ship-sheep-supplier-feed-sync' ),
			array(
				__( 'Multiple suppliers, with the same product (EAN) grouped and sold through the cheapest one with stock', 'ship-sheep-supplier-feed-sync' ),
				__( 'Stock updated every hour', 'ship-sheep-supplier-feed-sync' ),
				__( 'Variable products (sizes and colors)', 'ship-sheep-supplier-feed-sync' ),
				__( 'Automatic translation with DeepL or Azure', 'ship-sheep-supplier-feed-sync' ),
			)
		);

		self::form_open( 'painel' );
		?>
		<div class="dropsheep-card"><h2><?php esc_html_e( 'General', 'ship-sheep-supplier-feed-sync' ); ?></h2>
		<table class="form-table">
			<tr><th><?php esc_html_e( 'Catalog', 'ship-sheep-supplier-feed-sync' ); ?></th>
				<td><label><input type="checkbox" name="dropsheep[catalog_enabled]" value="1" <?php checked( $s['catalog_enabled'] ); ?>> <?php esc_html_e( 'Update the supplier catalog every day at', 'ship-sheep-supplier-feed-sync' ); ?></label>
				<input type="number" name="dropsheep[catalog_hour]" min="0" max="23" style="width:60px" value="<?php echo esc_attr( $s['catalog_hour'] ); ?>"> h
				<p class="description"><?php esc_html_e( 'Catalog stock is updated every time the stock sync runs.', 'ship-sheep-supplier-feed-sync' ); ?></p></td></tr>
			<tr><th><label for="dropsheep_email"><?php esc_html_e( 'Alert email', 'ship-sheep-supplier-feed-sync' ); ?></label></th>
				<td><input type="email" id="dropsheep_email" name="dropsheep[notify_email]" class="regular-text" value="<?php echo esc_attr( $s['notify_email'] ); ?>">
				<p class="description"><?php esc_html_e( 'Get notified when a feed fails, a sync is aborted or ends with errors.', 'ship-sheep-supplier-feed-sync' ); ?></p></td></tr>
			<tr><th><?php esc_html_e( 'On uninstall', 'ship-sheep-supplier-feed-sync' ); ?></th>
				<td><label><input type="checkbox" name="dropsheep[uninstall_delete]" value="1" <?php checked( $s['uninstall_delete'] ); ?>> <?php esc_html_e( 'Delete Ship Sheep\'s suppliers, catalog and settings', 'ship-sheep-supplier-feed-sync' ); ?></label>
				<p class="description"><?php esc_html_e( 'Products created in the store are never deleted. Without this option, the data is kept for a reinstall.', 'ship-sheep-supplier-feed-sync' ); ?></p></td></tr>
		</table></div>
		<?php
		submit_button( __( 'Save', 'ship-sheep-supplier-feed-sync' ) );
		echo '</form>';
	}

	/* -------------------------- Preços ------------------------------- */

	private static function tab_precos() {
		$s     = Ship_Sheep_Plugin::settings();
		$modes = Ship_Sheep_Pricing::modes();
		$help  = array(
			'rrp_store' => __( 'Supplier RRP without its VAT, plus the store VAT. E.g.: RRP €49.95 with 21% VAT → €50.78 with 23% VAT.', 'ship-sheep-supplier-feed-sync' ),
			'rrp'       => __( 'Uses the supplier RRP without conversion.', 'ship-sheep-supplier-feed-sync' ),
			'markup'    => __( '(Cost × (1 + markup) + fixed amount) × (1 + store VAT). E.g.: cost €16.43 with 100% → €40.42.', 'ship-sheep-supplier-feed-sync' ),
		);
		self::form_open( 'precos' );
		?>
		<div class="dropsheep-card"><h2><?php esc_html_e( 'Automatic price sync', 'ship-sheep-supplier-feed-sync' ); ?></h2>
		<table class="form-table">
			<tr><th><?php esc_html_e( 'Enable', 'ship-sheep-supplier-feed-sync' ); ?></th><td><label><input type="checkbox" name="dropsheep[price_enabled]" value="1" <?php checked( $s['price_enabled'] ); ?>> <?php esc_html_e( 'Update prices automatically once a day', 'ship-sheep-supplier-feed-sync' ); ?></label>
				<p class="description"><?php esc_html_e( 'Before enabling, check the result in the tab', 'ship-sheep-supplier-feed-sync' ); ?> <a href="<?php echo esc_url( self::url( 'preview' ) ); ?>"><?php esc_html_e( 'Preview', 'ship-sheep-supplier-feed-sync' ); ?></a>.</p></td></tr>
			<tr><th><?php esc_html_e( 'Time', 'ship-sheep-supplier-feed-sync' ); ?></th><td><select name="dropsheep[price_hour]"><?php for ( $h = 0; $h < 24; $h++ ) { printf( '<option value="%1$d" %2$s>%1$02d:15</option>', (int) $h, selected( (int) $s['price_hour'], $h, false ) ); } ?></select>
				<p class="description"><?php esc_html_e( 'Site local time. Pick a time after the suppliers\' feeds are updated.', 'ship-sheep-supplier-feed-sync' ); ?></p></td></tr>
		</table></div>

		<div class="dropsheep-card"><h2><?php esc_html_e( 'How to calculate the selling price', 'ship-sheep-supplier-feed-sync' ); ?></h2>
		<div class="dropsheep-modes">
			<label><input type="radio" checked disabled> <strong><?php echo esc_html( $modes['markup'] ); ?></strong><small><?php echo esc_html( $help['markup'] ); ?></small></label>
			<label class="dropsheep-pro-opt"><input type="radio" disabled> <strong><?php echo esc_html( $modes['rrp_store'] ); ?> <?php echo wp_kses( self::pro_badge(), ship_sheep_allowed_html() ); ?></strong><small><?php echo esc_html( $help['rrp_store'] ); ?></small></label>
			<label class="dropsheep-pro-opt"><input type="radio" disabled> <strong><?php echo esc_html( $modes['rrp'] ); ?> <?php echo wp_kses( self::pro_badge(), ship_sheep_allowed_html() ); ?></strong><small><?php echo esc_html( $help['rrp'] ); ?></small></label>
		</div>
		<table class="form-table">
			<tr><th><?php esc_html_e( 'Markup on cost', 'ship-sheep-supplier-feed-sync' ); ?></th><td><input type="number" step="0.1" min="0" name="dropsheep[markup]" value="<?php echo esc_attr( $s['markup'] ); ?>" class="small-text"> %
				&nbsp; + <input type="number" step="0.01" min="0" name="dropsheep[markup_fixed]" value="<?php echo esc_attr( $s['markup_fixed'] ); ?>" class="small-text"> <?php esc_html_e( '€ fixed (excl. VAT)', 'ship-sheep-supplier-feed-sync' ); ?></td></tr>
			<tr><th><?php esc_html_e( 'Rounding', 'ship-sheep-supplier-feed-sync' ); ?></th><td><?php echo wp_kses( self::select( 'dropsheep[rounding]', Ship_Sheep_Pricing::roundings(), $s['rounding'] ), ship_sheep_allowed_html() ); ?></td></tr>
			<tr><th><?php esc_html_e( 'Sale prices', 'ship-sheep-supplier-feed-sync' ); ?></th><td><?php echo wp_kses( self::select( 'dropsheep[sale_policy]', array( 'clear_if_higher' => __( 'Keep, but remove if equal to or above the new price', 'ship-sheep-supplier-feed-sync' ), 'keep' => __( 'Always keep', 'ship-sheep-supplier-feed-sync' ), 'clear' => __( 'Always remove', 'ship-sheep-supplier-feed-sync' ) ), $s['sale_policy'] ), ship_sheep_allowed_html() ); ?></td></tr>
			<tr><th><?php esc_html_e( 'Store VAT', 'ship-sheep-supplier-feed-sync' ); ?></th><td><input type="number" step="0.1" min="0" name="dropsheep[store_tax]" value="<?php echo esc_attr( $s['store_tax'] ); ?>" class="small-text"> %
				<p class="description"><?php esc_html_e( 'Used when the supplier rate has no match in the supplier\'s VAT table. The store saves prices', 'ship-sheep-supplier-feed-sync' ); ?> <?php if ( wc_prices_include_tax() ) : ?><strong><?php esc_html_e( 'including VAT', 'ship-sheep-supplier-feed-sync' ); ?></strong><?php else : ?><strong><?php esc_html_e( 'excluding VAT', 'ship-sheep-supplier-feed-sync' ); ?></strong> <?php esc_html_e( '(the plugin converts automatically)', 'ship-sheep-supplier-feed-sync' ); ?><?php endif; ?>.</p></td></tr>
			<?php
			self::pro_row( __( 'Final adjustment', 'ship-sheep-supplier-feed-sync' ), __( 'A percentage applied to all prices, for example to sell 5% below the recommended retail price.', 'ship-sheep-supplier-feed-sync' ) );
			self::pro_row( __( 'Minimum margin', 'ship-sheep-supplier-feed-sync' ), __( 'Makes sure no product is sold below cost plus a margin you choose.', 'ship-sheep-supplier-feed-sync' ) );
			self::pro_row( __( 'Category rules', 'ship-sheep-supplier-feed-sync' ), __( 'Different margins and pricing methods per store category.', 'ship-sheep-supplier-feed-sync' ) );
			self::pro_row( __( 'Protection against price jumps', 'ship-sheep-supplier-feed-sync' ), __( 'If many prices change at once, the sync stops and emails you before touching your store.', 'ship-sheep-supplier-feed-sync' ) );
			?>
		</table></div>
		<?php
		submit_button( __( 'Save price settings', 'ship-sheep-supplier-feed-sync' ) );
		echo '</form>';
	}

	/* -------------------------- Stock -------------------------------- */

	private static function tab_stock() {
		$s = Ship_Sheep_Plugin::settings();
		self::form_open( 'stock' );
		?>
		<div class="dropsheep-card"><h2><?php esc_html_e( 'Stock sync', 'ship-sheep-supplier-feed-sync' ); ?></h2>
		<table class="form-table">
			<tr><th><?php esc_html_e( 'Enable', 'ship-sheep-supplier-feed-sync' ); ?></th><td><label><input type="checkbox" name="dropsheep[stock_enabled]" value="1" <?php checked( $s['stock_enabled'] ); ?>> <?php esc_html_e( 'Update stock automatically once a day', 'ship-sheep-supplier-feed-sync' ); ?></label>
				<p class="description"><?php esc_html_e( 'You can also sync whenever you like with the “Sync stock now” button on the Dashboard.', 'ship-sheep-supplier-feed-sync' ); ?></p></td></tr>
			<?php self::pro_row( __( 'Hourly stock', 'ship-sheep-supplier-feed-sync' ), __( 'Sync every 1, 2, 3, 4, 6 or 12 hours, so you never sell what the supplier has already sold out.', 'ship-sheep-supplier-feed-sync' ) ); ?>
			<tr><th><?php esc_html_e( 'Safety margin', 'ship-sheep-supplier-feed-sync' ); ?></th><td><?php esc_html_e( 'Subtract', 'ship-sheep-supplier-feed-sync' ); ?> <input type="number" min="0" max="100" name="dropsheep[stock_offset]" value="<?php echo esc_attr( $s['stock_offset'] ); ?>" class="small-text"> <?php esc_html_e( 'units from the supplier\'s stock', 'ship-sheep-supplier-feed-sync' ); ?>
				<p class="description"><?php esc_html_e( 'E.g.: with 1, a product with 1 unit at the supplier shows as out of stock in the store.', 'ship-sheep-supplier-feed-sync' ); ?></p></td></tr>
			<tr><th><?php esc_html_e( 'Products that disappear from the feed', 'ship-sheep-supplier-feed-sync' ); ?></th><td><?php echo wp_kses( self::select( 'dropsheep[stock_missing]', array( 'outofstock' => __( 'Set stock to 0', 'ship-sheep-supplier-feed-sync' ), 'ignore' => __( 'Leave as is', 'ship-sheep-supplier-feed-sync' ) ), $s['stock_missing'] ), ship_sheep_allowed_html() ); ?></td></tr>
			<tr><th><?php esc_html_e( 'Stock management', 'ship-sheep-supplier-feed-sync' ); ?></th><td><label><input type="checkbox" name="dropsheep[stock_force_manage]" value="1" <?php checked( $s['stock_force_manage'] ); ?>> <?php esc_html_e( 'Turn on “Manage stock” for linked products that have it off', 'ship-sheep-supplier-feed-sync' ); ?></label></td></tr>
			<tr><th><?php esc_html_e( 'Items with variants sold as a simple product', 'ship-sheep-supplier-feed-sync' ); ?></th><td>
				<p style="margin-top:0"><?php esc_html_e( 'At the supplier they have one row per size/color; in the store they are a single simple product (key', 'ship-sheep-supplier-feed-sync' ); ?> <code>id:*</code>).</p>
				<?php esc_html_e( 'Stock:', 'ship-sheep-supplier-feed-sync' ); ?> <?php echo wp_kses( self::select( 'dropsheep[combo_stock]', array( 'max' => __( 'Stock of the variant with most units', 'ship-sheep-supplier-feed-sync' ), 'sum' => __( 'Sum of all variants', 'ship-sheep-supplier-feed-sync' ), 'ignore' => __( 'Do not sync these products', 'ship-sheep-supplier-feed-sync' ) ), $s['combo_stock'] ), ship_sheep_allowed_html() ); ?>
				<?php esc_html_e( '&nbsp; Price based on the variant with', 'ship-sheep-supplier-feed-sync' ); ?> <?php echo wp_kses( self::select( 'dropsheep[combo_price]', array( 'max' => __( 'highest cost', 'ship-sheep-supplier-feed-sync' ), 'min' => __( 'lowest cost', 'ship-sheep-supplier-feed-sync' ) ), $s['combo_price'] ), ship_sheep_allowed_html() ); ?></td></tr>
		</table>
		<p class="description"><?php esc_html_e( 'Protection against empty or truncated feeds (minimum number of rows) is set for each supplier.', 'ship-sheep-supplier-feed-sync' ); ?></p></div>
		<?php
		submit_button( __( 'Save stock settings', 'ship-sheep-supplier-feed-sync' ) );
		echo '</form>';
	}

	/* ---------------------- Criação de produtos ---------------------- */

	private static function tab_criacao() {
		$s       = Ship_Sheep_Plugin::settings();
		$wc_cats = Ship_Sheep_Creator::wc_categories();
		$brands  = taxonomy_exists( 'product_brand' );

		echo '<div class="dropsheep-card"><p style="margin:0">' . esc_html__( 'Products are chosen in the Catalog: select them and click “Create in store”. These are the defaults for that creation.', 'ship-sheep-supplier-feed-sync' ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=' . Ship_Sheep_Catalog_Admin::SLUG ) ) . '">' . esc_html__( 'Open the catalog', 'ship-sheep-supplier-feed-sync' ) . '</a></p></div>';

		self::form_open( 'criacao' );
		?>
		<div class="dropsheep-card"><h2><?php esc_html_e( 'Defaults', 'ship-sheep-supplier-feed-sync' ); ?></h2>
		<table class="form-table">
			<tr><th><?php esc_html_e( 'Status of created products', 'ship-sheep-supplier-feed-sync' ); ?></th><td><?php echo wp_kses( self::select( 'dropsheep[create_status]', Ship_Sheep_Creator::statuses(), $s['create_status'] ), ship_sheep_allowed_html() ); ?>
				<p class="description"><?php esc_html_e( 'With “Published”, products go on sale right away. To be safe, products without a price stay as drafts.', 'ship-sheep-supplier-feed-sync' ); ?></p></td></tr>
			<tr><th>SKU</th><td><?php echo wp_kses( self::select( 'dropsheep[create_sku]', Ship_Sheep_Creator::sku_modes(), $s['create_sku'] ), ship_sheep_allowed_html() ); ?>
				<p class="description"><?php esc_html_e( 'The prefix is set for each supplier. Created products are linked to the supplier by the key, so the SKU can be changed later.', 'ship-sheep-supplier-feed-sync' ); ?></p></td></tr>
			<tr><th><?php esc_html_e( 'Images', 'ship-sheep-supplier-feed-sync' ); ?></th><td><?php esc_html_e( 'Download up to', 'ship-sheep-supplier-feed-sync' ); ?> <input type="number" min="0" max="10" name="dropsheep[create_images]" value="<?php echo esc_attr( $s['create_images'] ); ?>" class="small-text"> <?php esc_html_e( 'images per product', 'ship-sheep-supplier-feed-sync' ); ?>
				<p class="description"><?php esc_html_e( 'The first becomes the product image and the rest go to the gallery. 0 = do not download.', 'ship-sheep-supplier-feed-sync' ); ?></p></td></tr>
			<?php self::pro_row( __( 'Variable products', 'ship-sheep-supplier-feed-sync' ), __( 'Items with sizes or colors are created as variable products, with one variation per supplier variant, each with its own stock and price.', 'ship-sheep-supplier-feed-sync' ) ); ?>
			<tr><th><?php esc_html_e( 'Unmapped category', 'ship-sheep-supplier-feed-sync' ); ?></th><td><select name="dropsheep[create_default_cat]"><option value="0"><?php esc_html_e( 'The WooCommerce default', 'ship-sheep-supplier-feed-sync' ); ?></option><?php foreach ( $wc_cats as $c ) { printf( '<option value="%d" %s>%s</option>', (int) $c['id'], selected( (int) $s['create_default_cat'], (int) $c['id'], false ), esc_html( $c['path'] ) ); } ?></select>
				<p class="description"><?php esc_html_e( 'Used when none of the supplier\'s categories is mapped (tab', 'ship-sheep-supplier-feed-sync' ); ?> <a href="<?php echo esc_url( self::url( 'categorias' ) ); ?>"><?php esc_html_e( 'Categories', 'ship-sheep-supplier-feed-sync' ); ?></a>).</p></td></tr>
			<tr><th><?php esc_html_e( 'Brand', 'ship-sheep-supplier-feed-sync' ); ?></th><td><label><input type="checkbox" name="dropsheep[create_brand]" value="1" <?php checked( $s['create_brand'] ); ?> <?php disabled( ! $brands ); ?>> <?php esc_html_e( 'Assign the supplier\'s brand (Products → Brands)', 'ship-sheep-supplier-feed-sync' ); ?></label>
				<?php if ( ! $brands ) : ?><p class="description"><?php esc_html_e( 'This WooCommerce version has no brands (added in 9.6).', 'ship-sheep-supplier-feed-sync' ); ?></p><?php endif; ?></td></tr>
			<tr><th><?php esc_html_e( 'Batch', 'ship-sheep-supplier-feed-sync' ); ?></th><td><input type="number" min="1" max="20" name="dropsheep[create_batch]" value="<?php echo esc_attr( $s['create_batch'] ); ?>" class="small-text"> <?php esc_html_e( 'products at a time', 'ship-sheep-supplier-feed-sync' ); ?>
				<p class="description"><?php esc_html_e( 'Lower this number if your hosting cuts long processes.', 'ship-sheep-supplier-feed-sync' ); ?></p></td></tr>
		</table></div>
		<?php
		submit_button( __( 'Save creation settings', 'ship-sheep-supplier-feed-sync' ) );
		echo '</form>';
	}

	/* -------------------------- Categorias --------------------------- */

	private static function tab_categorias() {
		$suppliers = Ship_Sheep_Suppliers::all();
		if ( ! $suppliers ) {
			echo '<div class="dropsheep-card"><p style="margin:0">' . esc_html__( 'No suppliers yet.', 'ship-sheep-supplier-feed-sync' ) . '</p></div>';
			return;
		}
		$sid = isset( $_GET['sid'] ) ? absint( $_GET['sid'] ) : (int) array_key_first( $suppliers ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation.
		$sid = isset( $suppliers[ $sid ] ) ? $sid : (int) array_key_first( $suppliers );

		echo '<div class="dropsheep-card dropsheep-sup-pick"><strong>' . esc_html__( 'Supplier:', 'ship-sheep-supplier-feed-sync' ) . '</strong> ';
		foreach ( $suppliers as $id => $sup ) {
			printf( '<a class="button %s" href="%s"><span class="dropsheep-dot" style="background:%s"></span>%s</a> ', $id === $sid ? 'button-primary' : '', esc_url( self::url( 'categorias', array( 'sid' => $id ) ) ), esc_attr( $sup['color'] ), esc_html( $sup['name'] ) );
		}
		echo '</div>';

		$d = Ship_Sheep_Cat_Map::screen_data( $sid );
		if ( ! $d['rows'] ) {
			echo '<div class="dropsheep-card"><p style="margin:0">' . esc_html__( 'This supplier has no categories yet. Fill in the “Categories” field of the product feed and run “Update catalog” in the Catalog.', 'ship-sheep-supplier-feed-sync' ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=' . Ship_Sheep_Catalog_Admin::SLUG ) ) . '">' . esc_html__( 'Open the catalog', 'ship-sheep-supplier-feed-sync' ) . '</a></p></div>';
			return;
		}
		$mapped = 0;
		$sugg   = 0;
		foreach ( $d['rows'] as $r ) {
			if ( null !== $r['map'] ) {
				++$mapped;
			} elseif ( null !== $r['sug'] ) {
				++$sugg;
			}
		}
		$s   = Ship_Sheep_Plugin::settings();
		$def = (int) $s['create_default_cat'] ? (int) $s['create_default_cat'] : (int) get_option( 'default_product_cat' );
		$dt  = $def ? get_term( $def, 'product_cat' ) : null;
		$f   = isset( $_GET['f'] ) ? sanitize_key( wp_unslash( $_GET['f'] ) ) : ( $sugg ? 'sug' : 'all' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation.
		?>
		<div class="dropsheep-card">
			<p style="margin-top:0"><?php esc_html_e( 'For each category of', 'ship-sheep-supplier-feed-sync' ); ?> <strong><?php echo esc_html( $suppliers[ $sid ]['name'] ); ?></strong><?php esc_html_e( ', choose the store category where the products should go. It is saved and used every time you create products from the catalog.', 'ship-sheep-supplier-feed-sync' ); ?></p>
			<ul style="list-style:disc;margin-left:20px">
				<li><?php esc_html_e( 'Each product gets the store categories of', 'ship-sheep-supplier-feed-sync' ); ?> <strong><?php esc_html_e( 'all levels', 'ship-sheep-supplier-feed-sync' ); ?></strong> <?php esc_html_e( 'of the supplier category it belongs to: an unmapped subcategory is fine if the one above is mapped.', 'ship-sheep-supplier-feed-sync' ); ?></li>
				<li><?php esc_html_e( 'With no category mapped, the product goes to “', 'ship-sheep-supplier-feed-sync' ); ?><?php echo esc_html( $dt && ! is_wp_error( $dt ) ? $dt->name : __( 'Uncategorized', 'ship-sheep-supplier-feed-sync' ) ); ?><?php esc_html_e( '” (set in', 'ship-sheep-supplier-feed-sync' ); ?> <a href="<?php echo esc_url( self::url( 'criacao' ) ); ?>"><?php esc_html_e( 'Product creation', 'ship-sheep-supplier-feed-sync' ); ?></a>).</li>
				<li>As <strong><?php esc_html_e( 'suggestions', 'ship-sheep-supplier-feed-sync' ); ?></strong> <?php esc_html_e( 'come from the name and from where products of that category sit in your store today. Review them before saving.', 'ship-sheep-supplier-feed-sync' ); ?></li>
				<li><?php esc_html_e( '“Ignore” = the category is never used. “Create new category” creates it with the same name, inside the parent category.', 'ship-sheep-supplier-feed-sync' ); ?></li>
			</ul>
			<div class="dropsheep-grid">
				<div class="dropsheep-stat"><?php esc_html_e( 'Supplier categories', 'ship-sheep-supplier-feed-sync' ); ?><b><?php echo (int) count( $d['rows'] ); ?></b></div>
				<div class="dropsheep-stat"><?php esc_html_e( 'With a saved decision', 'ship-sheep-supplier-feed-sync' ); ?><b><?php echo (int) $mapped; ?></b></div>
				<div class="dropsheep-stat"><?php esc_html_e( 'With a suggestion to apply', 'ship-sheep-supplier-feed-sync' ); ?><b><?php echo (int) $sugg; ?></b></div>
			</div>
		</div>

		<?php self::form_open( 'categorias', ' id="dropsheep-cm-form"' ); ?>
		<input type="hidden" name="sid" value="<?php echo (int) $sid; ?>">
		<input type="hidden" name="dropsheep_filter" id="dropsheep-cm-f-keep" value="<?php echo esc_attr( $f ); ?>">
		<div class="dropsheep-card">
			<div class="dropsheep-cm-bar">
				<select id="dropsheep-cm-filter">
					<option value="sug" <?php selected( $f, 'sug' ); ?>><?php esc_html_e( 'With a suggestion to apply', 'ship-sheep-supplier-feed-sync' ); ?></option>
					<option value="unmapped" <?php selected( $f, 'unmapped' ); ?>><?php esc_html_e( 'Unmapped', 'ship-sheep-supplier-feed-sync' ); ?></option>
					<option value="mapped" <?php selected( $f, 'mapped' ); ?>><?php esc_html_e( 'Mapped', 'ship-sheep-supplier-feed-sync' ); ?></option>
					<option value="changed" <?php selected( $f, 'changed' ); ?>><?php esc_html_e( 'Changed (unsaved)', 'ship-sheep-supplier-feed-sync' ); ?></option>
					<option value="all" <?php selected( $f, 'all' ); ?>><?php esc_html_e( 'All categories', 'ship-sheep-supplier-feed-sync' ); ?></option>
				</select>
				<input type="search" id="dropsheep-cm-q" placeholder="<?php esc_attr_e( 'Search category…', 'ship-sheep-supplier-feed-sync' ); ?>">
				<button type="button" class="button" id="dropsheep-cm-apply"><?php esc_html_e( 'Apply suggestions to unmapped categories', 'ship-sheep-supplier-feed-sync' ); ?></button>
				<span class="dropsheep-cm-changes"></span>
				<span style="flex:1"></span>
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Save mapping', 'ship-sheep-supplier-feed-sync' ); ?></button>
			</div>
			<table class="widefat dropsheep-cm">
				<thead><tr><th><?php echo esc_html( $suppliers[ $sid ]['name'] ); ?></th><th class="num" title="<?php esc_attr_e( 'Items in the catalog / already in the store', 'ship-sheep-supplier-feed-sync' ); ?>"><?php esc_html_e( 'Items', 'ship-sheep-supplier-feed-sync' ); ?></th><th><?php esc_html_e( 'Store category', 'ship-sheep-supplier-feed-sync' ); ?></th><th><?php esc_html_e( 'Suggestion', 'ship-sheep-supplier-feed-sync' ); ?></th></tr></thead>
				<tbody id="dropsheep-cm-body"></tbody>
			</table>
			<p class="dropsheep-cm-empty" hidden><?php esc_html_e( 'No categories in this filter.', 'ship-sheep-supplier-feed-sync' ); ?></p>
			<p style="text-align:right;margin-bottom:0"><button type="submit" class="button button-primary"><?php esc_html_e( 'Save mapping', 'ship-sheep-supplier-feed-sync' ); ?></button></p>
		</div>
		</form>
		<script type="application/json" id="dropsheep-cm-data"><?php echo wp_json_encode( $d ); ?></script>
		<?php
	}

	/* -------------------------- Tradução ----------------------------- */

	private static function tab_traducao() {
		self::pro_card(
			__( 'Automatic translation', 'ship-sheep-supplier-feed-sync' ),
			__( 'Many suppliers publish their products in English, Spanish or German. The Pro version translates names, descriptions and categories into your store’s language when it creates the products.', 'ship-sheep-supplier-feed-sync' ),
			array(
				__( 'DeepL or Microsoft Azure Translator, with your own key', 'ship-sheep-supplier-feed-sync' ),
				__( 'Cache: you never pay twice for the same text', 'ship-sheep-supplier-feed-sync' ),
				__( 'Custom dictionary and protected brand names', 'ship-sheep-supplier-feed-sync' ),
				__( 'Products kept as drafts until they are translated', 'ship-sheep-supplier-feed-sync' ),
			)
		);
	}

	/* --------------------------- Pro --------------------------------- */

	private static function tab_pro() {
		$rows = array(
			array( __( 'Suppliers', 'ship-sheep-supplier-feed-sync' ), '1', __( 'Unlimited', 'ship-sheep-supplier-feed-sync' ) ),
			array( __( 'CSV and XML files, with column mapping and connection test', 'ship-sheep-supplier-feed-sync' ), true, true ),
			array( __( 'Preconfigured: vidaXL and Google Shopping feed', 'ship-sheep-supplier-feed-sync' ), true, true ),
			array( __( 'API/JSON connections (authentication and pagination)', 'ship-sheep-supplier-feed-sync' ), false, true ),
			array( __( 'Preconfigured: AliExpress, Shopify, BrandsGateway and Wholesale2B', 'ship-sheep-supplier-feed-sync' ), false, true ),
			array( __( 'Catalog with search and filters', 'ship-sheep-supplier-feed-sync' ), true, true ),
			array( __( 'The same product (EAN) from several suppliers, sold through the cheapest one with stock', 'ship-sheep-supplier-feed-sync' ), false, true ),
			array( __( 'Bulk creation of simple products, with images, brand, EAN and categories', 'ship-sheep-supplier-feed-sync' ), true, true ),
			array( __( 'Variable products (sizes and colors)', 'ship-sheep-supplier-feed-sync' ), false, true ),
			array( __( 'Stock sync', 'ship-sheep-supplier-feed-sync' ), __( 'Daily + manual', 'ship-sheep-supplier-feed-sync' ), __( 'Hourly', 'ship-sheep-supplier-feed-sync' ) ),
			array( __( 'Price sync', 'ship-sheep-supplier-feed-sync' ), __( 'Daily + manual', 'ship-sheep-supplier-feed-sync' ), __( 'Daily + manual', 'ship-sheep-supplier-feed-sync' ) ),
			array( __( 'Price = cost + margin, with rounding', 'ship-sheep-supplier-feed-sync' ), true, true ),
			array( __( 'Supplier RRP converted to your store’s VAT, minimum margin, final adjustment and category rules', 'ship-sheep-supplier-feed-sync' ), false, true ),
			array( __( 'Protection against truncated feeds and price jumps', 'ship-sheep-supplier-feed-sync' ), false, true ),
			array( __( 'Category mapping by name', 'ship-sheep-supplier-feed-sync' ), true, true ),
			array( __( 'Categories by ID, with a category feed', 'ship-sheep-supplier-feed-sync' ), false, true ),
			array( __( 'Automatic translation (DeepL or Azure)', 'ship-sheep-supplier-feed-sync' ), false, true ),
			array( __( 'Status of each product at the supplier (active, sold out, discontinued)', 'ship-sheep-supplier-feed-sync' ), false, true ),
			array( __( 'Orders with line items grouped by supplier', 'ship-sheep-supplier-feed-sync' ), false, true ),
			array( __( 'WP-CLI', 'ship-sheep-supplier-feed-sync' ), false, true ),
			array( __( 'Automatic updates and email support', 'ship-sheep-supplier-feed-sync' ), false, true ),
		);
		$cell = function ( $v ) {
			if ( true === $v ) {
				return '<span class="dropsheep-yes" role="img" aria-label="' . esc_attr__( 'Yes', 'ship-sheep-supplier-feed-sync' ) . '">✓</span>';
			}
			if ( false === $v ) {
				return '<span class="dropsheep-muted" aria-label="' . esc_attr__( 'No', 'ship-sheep-supplier-feed-sync' ) . '">—</span>';
			}
			return esc_html( $v );
		};
		echo '<div class="dropsheep-card dropsheep-pro-hero"><div><h2>' . esc_html__( 'Pro version', 'ship-sheep-supplier-feed-sync' ) . ' <span class="dropsheep-pro-badge">Pro</span></h2>';
		echo '<p>' . esc_html__( 'All your suppliers in one store, always sold at the best price. Lifetime license for one site, with updates.', 'ship-sheep-supplier-feed-sync' ) . '</p>';
		echo '<p>' . esc_html__( 'You lose nothing when you upgrade: the supplier, the products you created and your Lite settings stay exactly as they are.', 'ship-sheep-supplier-feed-sync' ) . '</p></div>';
		echo '<p><a class="button button-primary button-hero" href="' . esc_url( self::pro_url( 'compare' ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Buy the Pro version', 'ship-sheep-supplier-feed-sync' ) . '</a></p></div>';
		echo '<div class="dropsheep-card dropsheep-card-flush"><div class="dropsheep-scroll"><table class="widefat dropsheep-table dropsheep-compare"><thead><tr><th>' . esc_html__( 'Feature', 'ship-sheep-supplier-feed-sync' ) . '</th><th class="num">Lite</th><th class="num">Pro</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			echo wp_kses( '<tr><td>' . esc_html( $r[0] ) . '</td><td class="num">' . $cell( $r[1] ) . '</td><td class="num">' . $cell( $r[2] ) . '</td></tr>', ship_sheep_allowed_html() );
		}
		echo '</tbody></table></div></div>';
	}

	/* ----------------------- Pré-visualização ------------------------ */

	private static function tab_preview() {
		$stocks = Ship_Sheep_Matcher::stocks();
		$prods  = array();
		foreach ( array_keys( $stocks ) as $sid ) {
			$p = Ship_Sheep_Feed::load( $sid, 'products' );
			if ( $p ) {
				$prods[ $sid ] = $p;
			}
		}

		echo '<div class="dropsheep-card"><p style="margin-top:0">' . esc_html__( 'Shows what the sync would do with the current settings, without changing anything, using the feeds last read:', 'ship-sheep-supplier-feed-sync' ) . '</p><ul class="dropsheep-inline">';
		foreach ( Ship_Sheep_Suppliers::all( true ) as $id => $sup ) {
			$ms = Ship_Sheep_Feed::meta( $id, 'stock' );
			$mp = Ship_Sheep_Feed::meta( $id, 'products' );
			echo '<li><span class="dropsheep-dot" style="background:' . esc_attr( $sup['color'] ) . '"></span>' . esc_html( $sup['name'] ) . ': ' . esc_html__( 'stock', 'ship-sheep-supplier-feed-sync' ) . ' ' . esc_html( self::when( $ms['time'] ?? 0 ) ) . ' · ' . esc_html__( 'products', 'ship-sheep-supplier-feed-sync' ) . ' ' . esc_html( self::when( $mp['time'] ?? 0 ) ) . '</li>';
		}
		echo '</ul><div class="dropsheep-actions">';
		self::refresh_button();
		echo '</div></div>';

		if ( ! $stocks ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'No feeds read yet. Set up a supplier and click “Read feeds now”.', 'ship-sheep-supplier-feed-sync' ) . '</p></div>';
			return;
		}

		$offset = (int) Ship_Sheep_Plugin::get( 'stock_offset' );
		$rows   = array();
		$sum    = array( 'total' => 0, 'unmatched' => 0, 'up' => 0, 'down' => 0, 'same' => 0, 'noprice' => 0, 'stock' => 0, 'multi' => 0, 'switch' => 0 );

		foreach ( Ship_Sheep_Matcher::store_items() as $it ) {
			++$sum['total'];
			$pid    = (int) $it['id'];
			$offers = Ship_Sheep_Offers::for_item( $it, $stocks, $prods );
			$row    = array( 'id' => $pid, 'parent' => (int) $it['parent'], 'sku' => $it['sku'], 'best' => null, 'n' => count( $offers ), 'old' => get_post_meta( $pid, '_regular_price', true ), 'new' => null, 'calc' => null, 'st_old' => get_post_meta( $pid, '_stock', true ), 'st_new' => null, 'name' => '', 'switch' => false, 'state' => '' );
			if ( ! $offers ) {
				++$sum['unmatched'];
				$row['state'] = 'unmatched';
				$rows[]       = $row;
				continue;
			}
			if ( count( $offers ) > 1 ) {
				++$sum['multi'];
			}
			$choice      = Ship_Sheep_Offers::choose( $offers, $row['parent'] ? $row['parent'] : $pid );
			$best        = $choice['best'];
			$row['best'] = $best;
			$active      = Ship_Sheep_Offers::active( $pid );
			if ( $active && ( (int) $active[0] !== $best['sid'] || (string) $active[1] !== $best['key'] ) && count( $offers ) > 1 ) {
				$row['switch'] = true;
				++$sum['switch'];
			}
			$row['st_new'] = null === $choice['stock'] ? null : max( 0, (int) $choice['stock'] - $offset );
			if ( null !== $row['st_new'] && ( '' === $row['st_old'] || (int) $row['st_old'] !== $row['st_new'] ) ) {
				++$sum['stock'];
			}
			if ( ! $best['calc'] ) {
				++$sum['noprice'];
				$row['state'] = 'noprice';
			} else {
				$row['name'] = $best['row']['n'] ?? '';
				$row['calc'] = $best['calc'];
				$row['new']  = $best['calc']['price'];
				$old         = (float) $row['old'];
				if ( abs( $old - $row['new'] ) < 0.005 ) {
					$row['state'] = 'same';
					++$sum['same'];
				} elseif ( $row['new'] > $old ) {
					$row['state'] = 'up';
					++$sum['up'];
				} else {
					$row['state'] = 'down';
					++$sum['down'];
				}
			}
			$rows[] = $row;
		}

		echo '<div class="dropsheep-grid" style="margin-bottom:16px">';
		$stats = array(
			__( 'Products in store', 'ship-sheep-supplier-feed-sync' )    => $sum['total'],
			__( 'No match', 'ship-sheep-supplier-feed-sync' ) => $sum['unmatched'],
			__( 'Price goes up', 'ship-sheep-supplier-feed-sync' )          => $sum['up'],
			__( 'Price goes down', 'ship-sheep-supplier-feed-sync' )         => $sum['down'],
			__( 'Same price', 'ship-sheep-supplier-feed-sync' )         => $sum['same'],
			__( 'No price in the feed', 'ship-sheep-supplier-feed-sync' )   => $sum['noprice'],
			__( 'Stock to change', 'ship-sheep-supplier-feed-sync' )     => $sum['stock'],
		);
		foreach ( $stats as $l => $v ) {
			echo '<div class="dropsheep-stat">' . esc_html( $l ) . '<b>' . esc_html( number_format_i18n( $v ) ) . '</b></div>';
		}
		echo '</div>';

		$filters = array( 'changes' => __( 'With a price change', 'ship-sheep-supplier-feed-sync' ), 'up' => __( 'Price goes up', 'ship-sheep-supplier-feed-sync' ), 'down' => __( 'Price goes down', 'ship-sheep-supplier-feed-sync' ), 'all' => __( 'All', 'ship-sheep-supplier-feed-sync' ), 'unmatched' => __( 'No match', 'ship-sheep-supplier-feed-sync' ), 'noprice' => __( 'No price in the feed', 'ship-sheep-supplier-feed-sync' ), 'stock' => __( 'Stock to change', 'ship-sheep-supplier-feed-sync' ) );
		$filter  = isset( $_GET['f'] ) ? sanitize_key( wp_unslash( $_GET['f'] ) ) : 'changes'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter.
		$filter  = isset( $filters[ $filter ] ) ? $filter : 'changes';
		$links   = array();
		foreach ( $filters as $k => $l ) {
			$links[] = sprintf( '<li><a href="%s" class="%s">%s</a>', esc_url( self::url( 'preview', array( 'f' => $k ) ) ), $k === $filter ? 'current' : '', esc_html( $l ) );
		}
		echo wp_kses( '<ul class="subsubsub" style="float:none;margin-bottom:8px">' . implode( ' | </li>', $links ) . '</li></ul>', ship_sheep_allowed_html() );

		$rows = array_values(
			array_filter(
				$rows,
				function ( $r ) use ( $filter ) {
					switch ( $filter ) {
						case 'all':
							return true;
						case 'changes':
							return in_array( $r['state'], array( 'up', 'down' ), true );
						case 'multi':
							return $r['n'] > 1;
						case 'switch':
							return $r['switch'];
						case 'stock':
							return null !== $r['st_new'] && ( '' === $r['st_old'] || (int) $r['st_old'] !== $r['st_new'] );
						default:
							return $r['state'] === $filter;
					}
				}
			)
		);

		$per   = 50;
		$pages = max( 1, (int) ceil( count( $rows ) / $per ) );
		$page  = isset( $_GET['p'] ) ? min( $pages, max( 1, absint( $_GET['p'] ) ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only pagination.
		$slice = array_slice( $rows, ( $page - 1 ) * $per, $per );

		self::table_open( 'widefat striped dropsheep-table', array( __( 'Product', 'ship-sheep-supplier-feed-sync' ), 'SKU', __( 'Supplier', 'ship-sheep-supplier-feed-sync' ), __( 'Cost excl. VAT', 'ship-sheep-supplier-feed-sync' ), __( 'RRP', 'ship-sheep-supplier-feed-sync' ), __( 'Current price', 'ship-sheep-supplier-feed-sync' ), __( 'New price', 'ship-sheep-supplier-feed-sync' ), __( 'Change', 'ship-sheep-supplier-feed-sync' ), __( 'Margin', 'ship-sheep-supplier-feed-sync' ), __( 'Stock', 'ship-sheep-supplier-feed-sync' ) ) );
		if ( ! $slice ) {
			self::table_empty( 10, __( 'Nothing to show in this filter.', 'ship-sheep-supplier-feed-sync' ) );
		}
		foreach ( $slice as $r ) {
			$edit  = get_edit_post_link( $r['parent'] ? $r['parent'] : $r['id'] );
			$title = get_the_title( $r['parent'] ? $r['parent'] : $r['id'] ) . ( $r['parent'] ? ' (#' . $r['id'] . ')' : '' );
			$c     = $r['calc'];
			$old   = (float) $r['old'];
			$var   = ( $c && $old > 0 ) ? ( $r['new'] - $old ) / $old * 100 : null;
			$sup   = $r['best'] ? '<code>' . esc_html( Ship_Sheep_Suppliers::name( $r['best']['sid'] ) . ' · ' . $r['best']['key'] ) . '</code>' . ( $r['n'] > 1 ? ' <span class="dropsheep-pill" title="' . esc_attr( sprintf( /* translators: %d: number of suppliers */ __( 'Available from %d suppliers', 'ship-sheep-supplier-feed-sync' ), (int) $r['n'] ) ) . '">+' . ( (int) $r['n'] - 1 ) . '</span>' : '' ) . ( $r['switch'] ? ' <span class="dropsheep-pill running">' . esc_html__( 'switch', 'ship-sheep-supplier-feed-sync' ) . '</span>' : '' ) : '<span class="dropsheep-down">—</span>';
			echo '<tr>';
			echo '<td><a href="' . esc_url( $edit ) . '">' . esc_html( $title ) . '</a>' . ( $r['name'] ? '<br><span class="dropsheep-muted">' . esc_html( $r['name'] ) . '</span>' : '' ) . '</td>';
			echo '<td><code>' . esc_html( $r['sku'] ) . '</code></td>';
			echo '<td>' . wp_kses( $sup, ship_sheep_allowed_html() ) . '</td>';
			echo '<td>' . ( $c ? wp_kses_post( wc_price( $c['cost'] ) ) : '—' ) . '</td>';
			echo '<td>' . ( $c && $c['rrp'] ? wp_kses_post( wc_price( $c['rrp'] ) ) : '—' ) . '</td>';
			echo '<td>' . ( '' !== $r['old'] ? wp_kses_post( wc_price( $old ) ) : '—' ) . '</td>';
			echo '<td><strong>' . ( null !== $r['new'] ? wp_kses_post( wc_price( $r['new'] ) ) : '—' ) . '</strong></td>';
			echo '<td>' . ( null !== $var ? '<span class="' . ( $var >= 0 ? 'dropsheep-up' : 'dropsheep-down' ) . '">' . esc_html( sprintf( '%+.1f%%', $var ) ) . '</span>' : '—' ) . '</td>';
			echo '<td>' . ( $c && null !== $c['margin'] ? esc_html( sprintf( '%.0f%%', $c['margin'] ) ) : '—' ) . '</td>';
			echo '<td>' . esc_html( '' === $r['st_old'] ? '—' : (string) (int) $r['st_old'] ) . ( null !== $r['st_new'] ? ' → ' . esc_html( (string) $r['st_new'] ) : '' ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';

		if ( $pages > 1 ) {
			echo '<p class="dropsheep-pages">';
			for ( $i = 1; $i <= $pages; $i++ ) {
				printf( $i === $page ? '<strong>%2$d</strong>' : '<a href="%1$s">%2$d</a>', esc_url( self::url( 'preview', array( 'f' => $filter, 'p' => $i ) ) ), (int) $i );
			}
			echo '</p>';
		}
	}

	/* -------------------------- Registo ------------------------------ */

	public static function type_label( $t ) {
		$l = array( 'price' => __( 'Prices', 'ship-sheep-supplier-feed-sync' ), 'stock' => __( 'Stock', 'ship-sheep-supplier-feed-sync' ), 'create' => __( 'Product creation', 'ship-sheep-supplier-feed-sync' ) );
		return $l[ $t ] ?? $t;
	}

	public static function status_label( $s ) {
		$l = array( 'running' => __( 'running', 'ship-sheep-supplier-feed-sync' ), 'done' => __( 'finished', 'ship-sheep-supplier-feed-sync' ), 'error' => __( 'error', 'ship-sheep-supplier-feed-sync' ) );
		return $l[ $s ] ?? $s;
	}

	private static function tab_registo() {
		global $wpdb;
		$run_id = isset( $_GET['run'] ) ? sanitize_text_field( wp_unslash( $_GET['run'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation.

		if ( $run_id ) {
			$run = Ship_Sheep_Sync::get_run( $run_id );
			echo '<p><a href="' . esc_url( self::url( 'registo' ) ) . '">' . esc_html__( '← All runs', 'ship-sheep-supplier-feed-sync' ) . '</a></p>';
			if ( $run && 'create' === $run['type'] ) {
				echo '<div class="dropsheep-card"><h2>' . esc_html( self::type_label( $run['type'] ) ) . '</h2><p><span class="dropsheep-pill ' . esc_attr( $run['status'] ) . '">' . esc_html( self::status_label( $run['status'] ) ) . '</span> &nbsp; ' . esc_html( self::when( $run['started'] ) ) . ' · ';
				echo esc_html(
					sprintf(
						/* translators: %1$d: products, %2$d: created, %3$d: skipped, %4$d: errors */
						__( '%1$d products · %2$d created · %3$d skipped · %4$d errors', 'ship-sheep-supplier-feed-sync' ),
						(int) $run['total'],
						(int) $run['changed'],
						(int) $run['skipped'],
						(int) $run['errors']
					)
				);
				echo '</p>' . ( $run['message'] ? '<p><strong>' . esc_html( $run['message'] ) . '</strong></p>' : '' ) . '</div>';
			} elseif ( $run ) {
				$sups = array();
				foreach ( (array) ( $run['suppliers'] ?? array() ) as $sid => $res ) {
					$sups[] = esc_html( Ship_Sheep_Suppliers::name( $sid ) ) . ': ' . ( ! empty( $res['ok'] ) ? '<span class="dropsheep-up">ok</span>' . ( isset( $res['rows'] ) ? ' (' . esc_html( number_format_i18n( $res['rows'] ) ) . ' ' . esc_html__( 'rows', 'ship-sheep-supplier-feed-sync' ) . ')' : '' ) : '<span class="dropsheep-down">' . esc_html( $res['msg'] ?? __( 'error', 'ship-sheep-supplier-feed-sync' ) ) . '</span>' );
				}
				echo '<div class="dropsheep-card"><h2>' . esc_html( self::type_label( $run['type'] ) ) . ( $run['dry'] ? ' ' . esc_html__( '(dry run)', 'ship-sheep-supplier-feed-sync' ) : '' ) . '</h2><p><span class="dropsheep-pill ' . esc_attr( $run['status'] ) . '">' . esc_html( self::status_label( $run['status'] ) ) . '</span> &nbsp; ' . esc_html( self::when( $run['started'] ) ) . ' · ';
				echo esc_html(
					sprintf(
						/* translators: %1$d: linked, %2$d: changed, %3$d: skipped, %4$d: without match, %5$d: errors */
						__( '%1$d linked · %2$d changed · %3$d skipped · %4$d without match · %5$d errors', 'ship-sheep-supplier-feed-sync' ),
						(int) $run['total'],
						(int) $run['changed'],
						(int) $run['skipped'],
						(int) $run['unmatched'],
						(int) $run['errors']
					)
				);
				echo '</p>';
				if ( $sups ) {
					echo wp_kses( '<p>' . implode( ' · ', $sups ) . '</p>', ship_sheep_allowed_html() );
				}
				echo ( $run['message'] ? '<p><strong>' . esc_html( $run['message'] ) . '</strong></p>' : '' ) . '</div>';
			}
			$logs = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Ship_Sheep_Plugin::table( 'log' ) . ' WHERE run_id = %s ORDER BY id ASC LIMIT 2000', $run_id ) ); // phpcs:ignore WordPress.DB -- plugin table, values prepared.
			self::table_open( 'widefat striped', array( __( 'Product', 'ship-sheep-supplier-feed-sync' ), 'SKU', __( 'Supplier', 'ship-sheep-supplier-feed-sync' ), __( 'Field', 'ship-sheep-supplier-feed-sync' ), __( 'Before', 'ship-sheep-supplier-feed-sync' ), __( 'After', 'ship-sheep-supplier-feed-sync' ), __( 'Note', 'ship-sheep-supplier-feed-sync' ) ) );
			if ( ! $logs ) {
				self::table_empty( 7, __( 'No changes recorded.', 'ship-sheep-supplier-feed-sync' ) );
			}
			foreach ( $logs as $l ) {
				$parent = $l->product_id ? wp_get_post_parent_id( $l->product_id ) : 0;
				$target = $parent ? $parent : (int) $l->product_id;
				printf(
					'<tr><td>%s</td><td><code>%s</code></td><td>%s</td><td>%s</td><td>%s</td><td><strong>%s</strong></td><td>%s</td></tr>',
					wp_kses( $target ? '<a href="' . esc_url( (string) get_edit_post_link( $target ) ) . '">#' . (int) $l->product_id . '</a> ' . esc_html( get_the_title( $target ) ) : '—', ship_sheep_allowed_html() ),
					esc_html( $l->sku ),
					$l->supplier_id ? esc_html( Ship_Sheep_Suppliers::name( $l->supplier_id ) ) : '',
					esc_html( $l->field ),
					esc_html( $l->old_value ),
					esc_html( $l->new_value ),
					esc_html( $l->note )
				);
			}
			echo '</tbody></table>';
			return;
		}

		$runs    = Ship_Sheep_Sync::runs();
		$running = array_filter(
			$runs,
			function ( $r ) {
				return 'running' === $r['status'];
			}
		);
		if ( $running ) {
			echo '<div data-dropsheep-reload="8000"></div>';
		}

		self::table_open( 'widefat striped', array( __( 'Start', 'ship-sheep-supplier-feed-sync' ), __( 'Type', 'ship-sheep-supplier-feed-sync' ), __( 'Status', 'ship-sheep-supplier-feed-sync' ), __( 'Progress', 'ship-sheep-supplier-feed-sync' ), __( 'Changed', 'ship-sheep-supplier-feed-sync' ), __( 'Skipped', 'ship-sheep-supplier-feed-sync' ), __( 'No match', 'ship-sheep-supplier-feed-sync' ), __( 'Errors', 'ship-sheep-supplier-feed-sync' ), __( 'Duration', 'ship-sheep-supplier-feed-sync' ), '' ) );
		if ( ! $runs ) {
			self::table_empty( 10, __( 'No syncs yet.', 'ship-sheep-supplier-feed-sync' ) );
		}
		foreach ( $runs as $r ) {
			$dur = $r['finished'] ? human_time_diff( $r['started'], $r['finished'] ) : __( '…', 'ship-sheep-supplier-feed-sync' );
			printf(
				'<tr><td>%1$s</td><td>%2$s%3$s</td><td><span class="dropsheep-pill %4$s">%5$s</span>%6$s</td><td>%7$d / %8$d</td><td>%9$d</td><td>%10$d</td><td>%11$d</td><td>%12$d</td><td>%13$s</td><td><a href="%14$s">%15$s</a></td></tr>',
				esc_html( self::when( $r['started'] ) ),
				esc_html( self::type_label( $r['type'] ) ),
				$r['dry'] ? ' <span class="dropsheep-pill">' . esc_html__( 'dry run', 'ship-sheep-supplier-feed-sync' ) . '</span>' : '',
				esc_attr( $r['status'] ),
				esc_html( self::status_label( $r['status'] ) ),
				$r['message'] ? '<br><small>' . esc_html( $r['message'] ) . '</small>' : '',
				(int) $r['processed'],
				(int) $r['total'],
				(int) $r['changed'],
				(int) $r['skipped'],
				(int) $r['unmatched'],
				(int) $r['errors'],
				esc_html( $dur ),
				esc_url( self::url( 'registo', array( 'run' => $r['id'] ) ) ),
				esc_html__( 'Details', 'ship-sheep-supplier-feed-sync' )
			);
		}
		echo '</tbody></table>';
	}
}
