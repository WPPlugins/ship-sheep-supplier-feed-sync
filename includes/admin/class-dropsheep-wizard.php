<?php
/**
 * Assistente de configuração inicial (aparece depois de ativar o plugin).
 *
 * Passos: boas-vindas → fornecedor → teste e colunas → preços → concluir.
 */

defined( 'ABSPATH' ) || exit;

final class Ship_Sheep_Wizard {

	const SLUG = 'dropsheep-setup';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'admin_init', array( __CLASS__, 'maybe_redirect' ) );
		add_action( 'admin_post_dropsheep_wizard', array( __CLASS__, 'save' ) );
	}

	public static function url( $step = 'inicio', array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::SLUG, 'step' => $step ), $args ), admin_url( 'admin.php' ) );
	}

	public static function menu() {
		add_submenu_page( Ship_Sheep_Admin::SLUG, __( 'Wizard', 'ship-sheep-supplier-feed-sync' ), __( 'Wizard', 'ship-sheep-supplier-feed-sync' ), Ship_Sheep_Plugin::CAP, self::SLUG, array( __CLASS__, 'page' ) );
	}

	public static function maybe_redirect() {
		if ( ! get_transient( 'dropsheep_wizard_redirect' ) ) {
			return;
		}
		delete_transient( 'dropsheep_wizard_redirect' );
		if ( wp_doing_ajax() || is_network_admin() || isset( $_GET['activate-multi'] ) || ! current_user_can( Ship_Sheep_Plugin::CAP ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		if ( Ship_Sheep_Plugin::get( 'wizard_done' ) || Ship_Sheep_Suppliers::all() ) {
			return;
		}
		wp_safe_redirect( self::url() );
		exit;
	}

	private static function steps() {
		return array(
			'inicio'     => __( 'Welcome', 'ship-sheep-supplier-feed-sync' ),
			'fornecedor' => __( 'Supplier', 'ship-sheep-supplier-feed-sync' ),
			'teste'      => __( 'Test', 'ship-sheep-supplier-feed-sync' ),
			'precos'     => __( 'Prices', 'ship-sheep-supplier-feed-sync' ),
			'fim'        => __( 'Finish', 'ship-sheep-supplier-feed-sync' ),
		);
	}

	private static function sid() {
		$sid = (int) get_option( 'dropsheep_wizard_sid', 0 );
		if ( $sid && Ship_Sheep_Suppliers::get( $sid ) ) {
			return $sid;
		}
		// Lite: um só fornecedor. Se já existir, o assistente trabalha com ele.
		return (int) array_key_first( Ship_Sheep_Suppliers::all() );
	}

	/* ------------------------------------------------------------------ */
	/* Gravação de cada passo                                              */
	/* ------------------------------------------------------------------ */

	public static function save() {
		if ( ! current_user_can( Ship_Sheep_Plugin::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'ship-sheep-supplier-feed-sync' ) );
		}
		check_admin_referer( 'dropsheep_wizard' );
		$step = isset( $_POST['step'] ) ? sanitize_key( wp_unslash( $_POST['step'] ) ) : '';
		$in   = isset( $_POST['w'] ) && is_array( $_POST['w'] ) ? map_deep( wp_unslash( $_POST['w'] ), 'sanitize_text_field' ) : array();
		$next = 'inicio';

		switch ( $step ) {
			case 'inicio':
				$next = 'fornecedor';
				break;

			case 'fornecedor':
				$preset = sanitize_key( (string) ( $in['preset'] ?? 'csv' ) );
				$preset = Ship_Sheep_Presets::usable( $preset ) ? $preset : 'csv';
				$sid    = self::sid();
				$s      = $sid ? Ship_Sheep_Suppliers::get( $sid ) : Ship_Sheep_Presets::get( $preset );
				if ( $sid && $preset && $preset !== $s['preset'] ) {
					$s = array_merge( Ship_Sheep_Presets::get( $preset ), array( 'priority' => $s['priority'] ) );
				}
				$s['name']    = sanitize_text_field( (string) ( $in['name'] ?? '' ) );
				$s['name']    = '' !== $s['name'] ? $s['name'] : __( 'Supplier', 'ship-sheep-supplier-feed-sync' );
				$s['enabled'] = 1;
				$url          = esc_url_raw( trim( (string) ( $in['url'] ?? '' ) ), array( 'http', 'https' ) );
				if ( '' !== $url ) {
					$s['feeds']['products']['url'] = $url;
				}
				$auth = (string) ( $in['auth_type'] ?? 'none' );
				if ( array_key_exists( $auth, Ship_Sheep_Suppliers::auth_types() ) ) {
					$s['feeds']['products']['auth']['type'] = $auth;
					if ( 'basic' === $auth ) {
						$s['feeds']['products']['auth']['user'] = sanitize_text_field( (string) ( $in['auth_user'] ?? '' ) );
					} elseif ( in_array( $auth, array( 'header', 'query' ), true ) ) {
						$s['feeds']['products']['auth']['name'] = preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) ( $in['auth_name'] ?? '' ) );
					}
					$secret = trim( (string) ( $in['auth_secret'] ?? '' ) );
					if ( '' !== $secret ) {
						$s['feeds']['products']['auth'][ 'basic' === $auth ? 'pass' : 'value' ] = $secret;
					}
				}
				$new = Ship_Sheep_Suppliers::save( $s, $sid );
				update_option( 'dropsheep_wizard_sid', $new, false );
				$next = 'teste';
				break;

			case 'teste':
				$sid = self::sid();
				if ( $sid && ! empty( $in['apply_guess'] ) ) {
					$s    = Ship_Sheep_Suppliers::get( $sid );
					$cols = get_transient( 'dropsheep_wizard_cols_' . $sid );
					if ( is_array( $cols ) ) {
						$guess = Ship_Sheep_Admin_Suppliers::guess_map( $cols, 'products' );
						foreach ( $guess as $k => $v ) {
							if ( empty( $s['feeds']['products']['map'][ $k ] ) ) {
								$s['feeds']['products']['map'][ $k ] = $v;
							}
						}
						Ship_Sheep_Suppliers::save( $s, $sid );
						Ship_Sheep_Admin::notice( 'success', sprintf( /* translators: %d: number */ __( '%d columns filled in automatically. Check the preview.', 'ship-sheep-supplier-feed-sync' ), count( $guess ) ) );
					}
					$next = 'teste';
				} else {
					$next = 'precos';
				}
				break;

			case 'precos':
				Ship_Sheep_Plugin::update(
					array(
						'markup'    => max( 0, (float) str_replace( ',', '.', (string) ( $in['markup'] ?? 100 ) ) ),
						'store_tax' => min( 50, max( 0, (float) str_replace( ',', '.', (string) ( $in['store_tax'] ?? 23 ) ) ) ),
						'rounding'  => isset( Ship_Sheep_Pricing::roundings()[ $in['rounding'] ?? '' ] ) ? (string) $in['rounding'] : '90',
					)
				);
				$sid = self::sid();
				if ( $sid && isset( $in['tax_from'] ) ) {
					$s   = Ship_Sheep_Suppliers::get( $sid );
					$map = array();
					foreach ( (array) $in['tax_from'] as $i => $from ) {
						$to = trim( (string) ( $in['tax_to'][ $i ] ?? '' ) );
						if ( '' !== trim( (string) $from ) && '' !== $to ) {
							$map[ (string) (int) $from ] = (float) str_replace( ',', '.', $to );
						}
					}
					$s['tax_map'] = $map;
					Ship_Sheep_Suppliers::save( $s, $sid );
				}
				$next = 'fim';
				break;

			case 'fim':
				Ship_Sheep_Plugin::update(
					array(
						'stock_enabled' => empty( $in['stock_enabled'] ) ? 0 : 1,
						'price_enabled' => empty( $in['price_enabled'] ) ? 0 : 1,
						'wizard_done'   => 1,
					)
				);
				Ship_Sheep_Scheduler::reschedule();
				Ship_Sheep_Catalog::reschedule();
				delete_option( 'dropsheep_wizard_sid' );
				if ( ! empty( $in['import'] ) ) {
					Ship_Sheep_Catalog::queue_import( 0 );
					Ship_Sheep_Admin::notice( 'success', __( 'Setup complete. The catalog import has been scheduled and runs in the background.', 'ship-sheep-supplier-feed-sync' ) );
					wp_safe_redirect( admin_url( 'admin.php?page=' . Ship_Sheep_Catalog_Admin::SLUG ) );
					exit;
				}
				Ship_Sheep_Admin::notice( 'success', __( 'Setup complete.', 'ship-sheep-supplier-feed-sync' ) );
				Ship_Sheep_Admin::redirect( 'painel' );
				break;
		}
		wp_safe_redirect( self::url( $next ) );
		exit;
	}

	/* ------------------------------------------------------------------ */
	/* Página                                                              */
	/* ------------------------------------------------------------------ */

	public static function page() {
		if ( ! current_user_can( Ship_Sheep_Plugin::CAP ) ) {
			return;
		}
		$steps = self::steps();
		$step  = isset( $_GET['step'] ) ? sanitize_key( wp_unslash( $_GET['step'] ) ) : 'inicio'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation.
		$step  = isset( $steps[ $step ] ) ? $step : 'inicio';
		$keys  = array_keys( $steps );
		$pos   = array_search( $step, $keys, true );

		echo '<div class="wrap dropsheep-wrap dropsheep-wizard">';
		Ship_Sheep_Admin::brand( __( 'Setup wizard', 'ship-sheep-supplier-feed-sync' ) );
		$n = get_transient( 'dropsheep_notice_' . get_current_user_id() );
		if ( $n ) {
			delete_transient( 'dropsheep_notice_' . get_current_user_id() );
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $n[0] ), esc_html( $n[1] ) );
		}
		echo '<ol class="dropsheep-steps" aria-label="' . esc_attr__( 'Steps', 'ship-sheep-supplier-feed-sync' ) . '">';
		foreach ( $keys as $i => $k ) {
			printf( '<li class="%s"%s><span>%s</span></li>', $i < $pos ? 'done' : ( $i === $pos ? 'current' : '' ), $i === $pos ? ' aria-current="step"' : '', esc_html( $steps[ $k ] ) );
		}
		echo '</ol><div class="dropsheep-card dropsheep-wizard-card">';
		call_user_func( array( __CLASS__, 'step_' . $step ) );
		echo '</div>';
		if ( 'fim' !== $step ) {
			echo '<p class="dropsheep-wizard-exit"><a href="' . esc_url( Ship_Sheep_Admin::url( 'painel' ) ) . '">' . esc_html__( 'Exit the wizard', 'ship-sheep-supplier-feed-sync' ) . '</a> · ' . esc_html__( 'you can come back to it in Ship Sheep → Wizard.', 'ship-sheep-supplier-feed-sync' ) . '</p>';
		}
		echo '</div>';
	}

	private static function open( $step ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'dropsheep_wizard' );
		echo '<input type="hidden" name="action" value="dropsheep_wizard"><input type="hidden" name="step" value="' . esc_attr( $step ) . '">';
	}

	private static function nav( $back, $label = '' ) {
		if ( '' === $label ) {
			$label = __( 'Continue', 'ship-sheep-supplier-feed-sync' );
		}
		echo '<p class="dropsheep-wizard-nav">';
		if ( $back ) {
			echo '<a class="button" href="' . esc_url( self::url( $back ) ) . '">' . esc_html__( 'Back', 'ship-sheep-supplier-feed-sync' ) . '</a> ';
		}
		echo '<button class="button button-primary button-large">' . esc_html( $label ) . '</button></p></form>';
	}

	private static function step_inicio() {
		self::open( 'inicio' );
		?>
		<h2><?php esc_html_e( 'Welcome to Ship Sheep', 'ship-sheep-supplier-feed-sync' ); ?></h2>
		<p><?php esc_html_e( 'Ship Sheep connects your WooCommerce store to a dropshipping supplier:', 'ship-sheep-supplier-feed-sync' ); ?></p>
		<ul class="dropsheep-list">
			<li><?php esc_html_e( 'reads the supplier’s products from a CSV or XML file;', 'ship-sheep-supplier-feed-sync' ); ?></li>
			<li><?php esc_html_e( 'shows a catalog where you pick products and create them in your store;', 'ship-sheep-supplier-feed-sync' ); ?></li>
			<li><?php esc_html_e( 'keeps stock and prices up to date every day.', 'ship-sheep-supplier-feed-sync' ); ?></li>
		</ul>
		<p><?php esc_html_e( 'In 4 steps your supplier is connected. You can change everything later.', 'ship-sheep-supplier-feed-sync' ); ?></p>
		<p class="dropsheep-muted"><?php echo esc_html__( 'Need several suppliers, API connections or automatic translation? That’s in the Pro version.', 'ship-sheep-supplier-feed-sync' ) . ' '; ?><a href="<?php echo esc_url( Ship_Sheep_Admin::url( 'pro' ) ); ?>"><?php esc_html_e( 'Compare Lite and Pro', 'ship-sheep-supplier-feed-sync' ); ?></a></p>
		<?php
		self::nav( '', __( 'Start', 'ship-sheep-supplier-feed-sync' ) );
	}

	private static function step_fornecedor() {
		$sid     = self::sid();
		$s       = $sid ? Ship_Sheep_Suppliers::get( $sid ) : null;
		$presets = Ship_Sheep_Presets::all();
		$cur     = $s && Ship_Sheep_Presets::usable( $s['preset'] ) ? $s['preset'] : 'csv';
		$p       = $s ? $s['feeds']['products'] : Ship_Sheep_Suppliers::feed_defaults();
		self::open( 'fornecedor' );
		?>
		<h2><?php esc_html_e( 'Supplier', 'ship-sheep-supplier-feed-sync' ); ?></h2>
		<p><?php esc_html_e( 'Choose the supplier. Pre-configured ones already include the format and columns; with a custom connection you choose the columns in the next step.', 'ship-sheep-supplier-feed-sync' ); ?></p>
		<div class="dropsheep-presets-radio"><?php echo wp_kses( Ship_Sheep_Presets::picker( 'radio', $cur, 'w[preset]' ), ship_sheep_allowed_html() ); ?></div>
		<table class="form-table">
			<tr><th><?php esc_html_e( 'Supplier name', 'ship-sheep-supplier-feed-sync' ); ?></th><td><input type="text" name="w[name]" class="regular-text" required value="<?php echo esc_attr( $s ? $s['name'] : '' ); ?>"></td></tr>
			<tr><th><?php esc_html_e( 'Product feed URL', 'ship-sheep-supplier-feed-sync' ); ?></th><td><input type="url" name="w[url]" class="large-text code" placeholder="<?php esc_attr_e( 'https://…', 'ship-sheep-supplier-feed-sync' ); ?>" value="<?php echo esc_attr( $p['url'] ); ?>">
				<p class="description"><?php esc_html_e( 'If the URL contains your customer code, treat it like a password.', 'ship-sheep-supplier-feed-sync' ); ?></p></td></tr>
			<tr><th><?php esc_html_e( 'Authentication', 'ship-sheep-supplier-feed-sync' ); ?></th><td>
				<select name="w[auth_type]" class="dropsheep-auth"><?php foreach ( Ship_Sheep_Suppliers::auth_types() as $k => $l ) { printf( '<option value="%s" %s>%s</option>', esc_attr( $k ), selected( $p['auth']['type'], $k, false ), esc_html( $l ) ); } ?></select>
				<div class="dropsheep-auth-f" data-show="basic"><?php esc_html_e( 'Username', 'ship-sheep-supplier-feed-sync' ); ?> <input type="text" name="w[auth_user]" value="<?php echo esc_attr( $p['auth']['user'] ); ?>" autocomplete="off"></div>
				<div class="dropsheep-auth-f" data-show="header query"><?php esc_html_e( 'Name', 'ship-sheep-supplier-feed-sync' ); ?> <input type="text" name="w[auth_name]" value="<?php echo esc_attr( $p['auth']['name'] ); ?>" class="code" placeholder="X-Api-Key"></div>
				<div class="dropsheep-auth-f" data-show="basic bearer header query"><?php esc_html_e( 'Password / key', 'ship-sheep-supplier-feed-sync' ); ?> <input type="password" name="w[auth_secret]" autocomplete="new-password" placeholder="<?php echo esc_attr( ( $p['auth']['pass'] || $p['auth']['value'] ) ? __( 'saved — leave blank to keep it', 'ship-sheep-supplier-feed-sync' ) : '' ); ?>"></div>
			</td></tr>
		</table>
		<p class="description"><?php esc_html_e( 'The stock feed, SKU prefix and other options are on the supplier page (Ship Sheep → Suppliers).', 'ship-sheep-supplier-feed-sync' ); ?></p>
		<?php
		self::nav( 'inicio' );
	}

	private static function step_teste() {
		$sid = self::sid();
		if ( ! $sid ) {
			echo '<p>' . esc_html__( 'Go back to the previous step to create the supplier.', 'ship-sheep-supplier-feed-sync' ) . '</p><p><a class="button" href="' . esc_url( self::url( 'fornecedor' ) ) . '">' . esc_html__( '← Back', 'ship-sheep-supplier-feed-sync' ) . '</a></p>';
			return;
		}
		$s   = Ship_Sheep_Suppliers::get( $sid );
		$cfg = $s['feeds']['products'];
		echo '<h2>' . esc_html__( 'Connection test:', 'ship-sheep-supplier-feed-sync' ) . ' ' . esc_html( $s['name'] ) . '</h2>';
		if ( '' === trim( (string) $cfg['url'] ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The product feed URL is missing.', 'ship-sheep-supplier-feed-sync' ) . '</p></div>';
			self::open( 'teste' );
			self::nav( 'fornecedor', __( 'Skip for now', 'ship-sheep-supplier-feed-sync' ) );
			return;
		}
		if ( function_exists( 'wc_set_time_limit' ) ) {
			wc_set_time_limit( 300 );
		}
		$r = Ship_Sheep_Source::inspect( $cfg, $sid, 'products', 3 );
		if ( is_wp_error( $r ) ) {
			echo '<div class="notice notice-error inline"><p><strong>' . esc_html__( 'Could not read the feed:', 'ship-sheep-supplier-feed-sync' ) . '</strong> ' . esc_html( $r->get_error_message() ) . '</p></div>';
			echo '<p>' . esc_html__( 'Check the URL and authentication.', 'ship-sheep-supplier-feed-sync' ) . ' <a href="' . esc_url( self::url( 'fornecedor' ) ) . '">' . esc_html__( 'Go back and fix it', 'ship-sheep-supplier-feed-sync' ) . '</a>.</p>';
			self::open( 'teste' );
			self::nav( 'fornecedor', __( 'Continue anyway', 'ship-sheep-supplier-feed-sync' ) );
			return;
		}
		set_transient( 'dropsheep_wizard_cols_' . $sid, array_keys( $r['columns'] ), HOUR_IN_SECONDS );
		if ( 'xml' === $cfg['source'] && $r['item'] && '' === $cfg['xml_item'] ) {
			$s['feeds']['products']['xml_item'] = $r['item'];
			Ship_Sheep_Suppliers::save( $s, $sid );
			$cfg = $s['feeds']['products'];
		}

		echo '<p><span class="dropsheep-pill done">' . esc_html__( 'Connection OK', 'ship-sheep-supplier-feed-sync' ) . '</span> &nbsp; ' . esc_html( number_format_i18n( $r['count'] ) ) . ( $r['more'] ? '+' : '' ) . ' ' . esc_html__( 'records', 'ship-sheep-supplier-feed-sync' ) . ', ' . (int) count( $r['columns'] ) . ' ' . esc_html__( 'columns', 'ship-sheep-supplier-feed-sync' ) . '.</p>';

		$fields  = Ship_Sheep_Suppliers::fields( 'products' );
		$missing = array();
		foreach ( $fields as $k => $f ) {
			if ( $f[1] && empty( $cfg['map'][ $k ] ) ) {
				$missing[] = $f[0];
			}
		}
		$guess = Ship_Sheep_Admin_Suppliers::guess_map( array_keys( $r['columns'] ), 'products' );
		$new   = array_diff_key( $guess, array_filter( $cfg['map'] ) );

		if ( $missing ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Required fields missing:', 'ship-sheep-supplier-feed-sync' ) . ' <strong>' . esc_html( implode( ', ', $missing ) ) . '</strong>.</p></div>';
		}
		if ( $new ) {
			self::open( 'teste' );
			echo '<input type="hidden" name="w[apply_guess]" value="1"><p>' . esc_html( sprintf( /* translators: %d: number */ __( 'Ship Sheep recognized %d columns by name:', 'ship-sheep-supplier-feed-sync' ), count( $new ) ) ) . ' ';
			$list = array();
			foreach ( $new as $k => $col ) {
				$list[] = esc_html( $fields[ $k ][0] ) . ' = <code>' . esc_html( $col ) . '</code>';
			}
			echo wp_kses( implode( ', ', $list ), ship_sheep_allowed_html() ) . '. <button class="button button-primary">' . esc_html__( 'Use these columns', 'ship-sheep-supplier-feed-sync' ) . '</button></p></form>';
		}

		// Pré-visualização dos registos já mapeados.
		echo '<h3>' . esc_html__( 'How products will be read', 'ship-sheep-supplier-feed-sync' ) . '</h3>';
		Ship_Sheep_Admin::table_open( 'widefat striped dropsheep-table', array( 'ID', __( 'Name', 'ship-sheep-supplier-feed-sync' ), __( 'Brand', 'ship-sheep-supplier-feed-sync' ), 'EAN', __( 'Cost', 'ship-sheep-supplier-feed-sync' ), __( 'RRP', 'ship-sheep-supplier-feed-sync' ), __( 'Stock', 'ship-sheep-supplier-feed-sync' ), __( 'Store price', 'ship-sheep-supplier-feed-sync' ) ) );
		$shown = 0;
		foreach ( $r['records'] as $rec ) {
			$m = Ship_Sheep_Mapper::product( $rec, $cfg, $s );
			if ( ! $m ) {
				continue;
			}
			$calc = Ship_Sheep_Pricing::calculate( array( 'c' => $m['cost'], 'p' => $m['rrp'], 't' => $m['tax'] ), 0, $s );
			printf(
				'<tr><td><code>%s</code></td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td><strong>%s</strong></td></tr>',
				esc_html( Ship_Sheep_Feed::key( $m['id'], $m['vid'] ) ),
				esc_html( mb_substr( $m['name'], 0, 70 ) ),
				esc_html( $m['brand'] ),
				esc_html( $m['ean'] ),
				esc_html( wc_format_localized_price( $m['cost'] ) ),
				esc_html( wc_format_localized_price( $m['rrp'] ) ),
				null === $m['stock'] ? '—' : (int) $m['stock'],
				$calc ? wp_kses_post( wc_price( $calc['gross'] ) ) : '—'
			);
			++$shown;
		}
		if ( ! $shown ) {
			Ship_Sheep_Admin::table_empty( 8, __( 'Products cannot be read yet: the product ID column is missing.', 'ship-sheep-supplier-feed-sync' ) );
		}
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( 'To pick the columns by hand or connect the stock feed, open the supplier settings (new tab) and then come back here.', 'ship-sheep-supplier-feed-sync' ) . ' <a href="' . esc_url( Ship_Sheep_Admin_Suppliers::edit_url( $sid ) ) . '" target="_blank">' . esc_html__( 'Open the supplier settings', 'ship-sheep-supplier-feed-sync' ) . '</a></p>';
		self::open( 'teste' );
		self::nav( 'fornecedor' );
	}

	private static function step_precos() {
		$s   = Ship_Sheep_Plugin::settings();
		$sid = self::sid();
		$sup = $sid ? Ship_Sheep_Suppliers::get( $sid ) : null;
		self::open( 'precos' );
		?>
		<h2><?php esc_html_e( 'Selling prices', 'ship-sheep-supplier-feed-sync' ); ?></h2>
		<p><?php esc_html_e( 'Selling price = supplier cost + your margin, with your store’s VAT.', 'ship-sheep-supplier-feed-sync' ); ?></p>
		<table class="form-table">
			<tr><th><?php esc_html_e( 'Markup on cost', 'ship-sheep-supplier-feed-sync' ); ?></th><td><input type="number" step="0.1" min="0" name="w[markup]" value="<?php echo esc_attr( $s['markup'] ); ?>" class="small-text"> %</td></tr>
			<tr><th><?php esc_html_e( 'Rounding', 'ship-sheep-supplier-feed-sync' ); ?></th><td><select name="w[rounding]"><?php foreach ( Ship_Sheep_Pricing::roundings() as $k => $l ) { printf( '<option value="%s" %s>%s</option>', esc_attr( $k ), selected( $s['rounding'], $k, false ), esc_html( $l ) ); } ?></select></td></tr>
			<tr><th><?php esc_html_e( 'Store VAT', 'ship-sheep-supplier-feed-sync' ); ?></th><td><input type="number" step="0.1" min="0" max="50" name="w[store_tax]" value="<?php echo esc_attr( $s['store_tax'] ); ?>" class="small-text"> %</td></tr>
			<?php if ( $sup ) : ?>
			<tr><th><?php echo esc_html( sprintf( /* translators: %s: value */ __( '%s VAT', 'ship-sheep-supplier-feed-sync' ), $sup['name'] ) ); ?></th><td>
				<?php
				$tm = (array) $sup['tax_map'];
				for ( $i = count( $tm ); $i < 3; $i++ ) {
					$tm[ 'x' . $i ] = '';
				}
				foreach ( $tm as $from => $to ) {
					echo '<p><input type="number" step="0.1" name="w[tax_from][]" value="' . esc_attr( 0 === strpos( (string) $from, 'x' ) ? '' : $from ) . '" class="small-text"> % ' . esc_html__( 'at the supplier', 'ship-sheep-supplier-feed-sync' ) . ' → <input type="number" step="0.1" name="w[tax_to][]" value="' . esc_attr( $to ) . '" class="small-text"> % ' . esc_html__( 'in the store', 'ship-sheep-supplier-feed-sync' ) . '</p>';
				}
				?>
				<p class="description"><?php esc_html_e( 'E.g.: a Spanish supplier sells with 21%; in Portugal the same product pays 23%.', 'ship-sheep-supplier-feed-sync' ); ?></p></td></tr>
			<?php endif; ?>
		</table>
		<p class="description"><?php esc_html_e( 'Sale prices and rounding are in Ship Sheep → Prices. RRP-based pricing, minimum margin and category rules are in the Pro version.', 'ship-sheep-supplier-feed-sync' ); ?></p>
		<?php
		self::nav( 'teste' );
	}

	private static function step_fim() {
		$s = Ship_Sheep_Plugin::settings();
		self::open( 'fim' );
		?>
		<h2><?php esc_html_e( 'Almost done', 'ship-sheep-supplier-feed-sync' ); ?></h2>
		<table class="form-table">
			<tr><th><?php esc_html_e( 'Catalog', 'ship-sheep-supplier-feed-sync' ); ?></th><td><label><input type="checkbox" name="w[import]" value="1" checked> <?php esc_html_e( 'Import the supplier\'s catalog now', 'ship-sheep-supplier-feed-sync' ); ?></label>
				<p class="description"><?php esc_html_e( 'Runs in the background. Then, in the Catalog, choose the products and click “Create in store”.', 'ship-sheep-supplier-feed-sync' ); ?></p></td></tr>
			<tr><th><?php esc_html_e( 'Stock', 'ship-sheep-supplier-feed-sync' ); ?></th><td><label><input type="checkbox" name="w[stock_enabled]" value="1" <?php checked( $s['stock_enabled'] ); ?>> <?php esc_html_e( 'Sync stock automatically every day', 'ship-sheep-supplier-feed-sync' ); ?></label></td></tr>
			<tr><th><?php esc_html_e( 'Prices', 'ship-sheep-supplier-feed-sync' ); ?></th><td><label><input type="checkbox" name="w[price_enabled]" value="1" <?php checked( $s['price_enabled'] ); ?>> <?php esc_html_e( 'Update prices automatically every day', 'ship-sheep-supplier-feed-sync' ); ?></label>
				<p class="description"><?php esc_html_e( 'Recommended: turn on only after checking the result in Ship Sheep → Preview.', 'ship-sheep-supplier-feed-sync' ); ?></p></td></tr>
		</table>
		<?php
		self::nav( 'precos', __( 'Finish', 'ship-sheep-supplier-feed-sync' ) );
	}
}
