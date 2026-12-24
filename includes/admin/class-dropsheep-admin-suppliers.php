<?php
/**
 * Fornecedores: lista, formulário (acessos, feeds e mapeamento de colunas) e teste de ligação.
 */

defined( 'ABSPATH' ) || exit;

final class Ship_Sheep_Admin_Suppliers {

	const SECRET = '__dropsheep_keep__';

	public static function init() {
		add_action( 'admin_post_dropsheep_supplier_save', array( __CLASS__, 'save' ) );
		add_action( 'admin_post_dropsheep_supplier_delete', array( __CLASS__, 'delete' ) );
		add_action( 'admin_post_dropsheep_supplier_toggle', array( __CLASS__, 'toggle' ) );
	}

	public static function edit_url( $id, array $args = array() ) {
		return Ship_Sheep_Admin::url( 'fornecedores', array_merge( array( 'edit' => (int) $id ), $args ) );
	}

	/* ------------------------------------------------------------------ */
	/* Limpeza dos dados do formulário                                     */
	/* ------------------------------------------------------------------ */

	private static function num( $v, $min = null, $max = null, $blank = false ) {
		$v = trim( (string) $v );
		if ( $blank && '' === $v ) {
			return '';
		}
		$n = (float) str_replace( ',', '.', $v );
		if ( null !== $min ) {
			$n = max( $min, $n );
		}
		if ( null !== $max ) {
			$n = min( $max, $n );
		}
		return $n;
	}

	private static function pick( $v, array $allowed, $default ) {
		$v = (string) $v;
		return in_array( $v, $allowed, true ) ? $v : $default;
	}

	/**
	 * Configuração completa a partir do formulário. Os segredos deixados em branco mantêm o valor gravado.
	 *
	 * @param array      $in    Dados do formulário (já sem barras).
	 * @param array|null $saved Fornecedor gravado (ou null).
	 * @return array
	 */
	/**
	 * A short list separator (e.g. "," "|" ">"): plain text, no tags, at most 5 characters.
	 */
	private static function separator( $value, $fallback ) {
		$v = mb_substr( sanitize_text_field( (string) $value ), 0, 5 );
		return '' === $v ? $fallback : $v;
	}

	public static function sanitize( array $in, $saved = null ) {
		$base = $saved ? $saved : Ship_Sheep_Presets::get( sanitize_key( (string) ( $in['preset'] ?? '' ) ) );
		$out  = Ship_Sheep_Suppliers::defaults();

		$out['name']           = sanitize_text_field( (string) ( $in['name'] ?? ( $base['name'] ?? '' ) ) );
		$out['enabled']        = empty( $in['enabled'] ) ? 0 : 1;
		$out['priority']       = 10;
		$out['preset']         = sanitize_key( (string) ( $in['preset'] ?? ( $base['preset'] ?? '' ) ) );
		$out['lang']           = '';
		$out['match_mode']     = self::pick( $in['match_mode'] ?? 'id', array( 'id', 'ref', 'ean', 'none' ), 'id' );
		$out['sku_prefix']     = mb_substr( preg_replace( '/\s+/', '', sanitize_text_field( (string) ( $in['sku_prefix'] ?? '' ) ) ), 0, 20 );
		$out['rrp_tax']        = empty( $in['rrp_tax'] ) ? 0 : 1;
		$out['tax_default']    = self::num( $in['tax_default'] ?? 21, 0, 50 );
		$out['price_adjust']   = '';
		$out['markup']         = '';
		$out['min_stock_rows'] = 0;
		$out['min_products']   = 0;
		$out['cat_mode']       = 'names'; // Categorias por ID (com feed de categorias): the Pro version.
		$out['cat_path_sep']   = self::separator( $in['cat_path_sep'] ?? '>', '>' );
		$out['image_mode']     = self::pick( $in['image_mode'] ?? 'none', array( 'none', 'prestashop' ), 'none' );
		$out['product_url']    = esc_url_raw( trim( (string) ( $in['product_url'] ?? '' ) ) );
		$out['variant_attr']   = sanitize_text_field( (string) ( $in['variant_attr'] ?? '' ) );
		$out['stock_text_qty'] = (int) self::num( $in['stock_text_qty'] ?? 10, 0, 100000 );
		$color                 = sanitize_hex_color( (string) ( $in['color'] ?? '' ) );
		$out['color']          = $color ? $color : '';

		$tax = array();
		$tm  = (array) ( $in['tax_map'] ?? array() );
		foreach ( (array) ( $tm['from'] ?? array() ) as $i => $from ) {
			$from = trim( (string) $from );
			$to   = trim( (string) ( $tm['to'][ $i ] ?? '' ) );
			if ( '' !== $from && '' !== $to ) {
				$tax[ (string) (int) round( (float) str_replace( ',', '.', $from ) ) ] = (float) str_replace( ',', '.', $to );
			}
		}
		$out['tax_map'] = $tax;

		foreach ( array( 'products', 'stock' ) as $feed ) {
			$f    = (array) ( $in['feeds'][ $feed ] ?? array() );
			$old  = $base['feeds'][ $feed ] ?? Ship_Sheep_Suppliers::feed_defaults();
			$cfg  = Ship_Sheep_Suppliers::feed_defaults();

			$cfg['enabled']       = 'products' === $feed ? 1 : ( empty( $f['enabled'] ) ? 0 : 1 );
			$cfg['source']        = self::pick( $f['source'] ?? 'csv', array_keys( Ship_Sheep_Suppliers::sources() ), 'csv' );
			$cfg['url']           = esc_url_raw( trim( (string) ( $f['url'] ?? '' ) ), array( 'http', 'https' ) );
			$cfg['csv_delimiter'] = self::pick( $f['csv_delimiter'] ?? 'auto', array( 'auto', ';', ',', 'tab', '|' ), 'auto' );
			$cfg['encoding']      = self::pick( $f['encoding'] ?? 'auto', array( 'auto', 'UTF-8', 'ISO-8859-1', 'Windows-1252' ), 'auto' );
			$cfg['xml_item']      = preg_replace( '/[^A-Za-z0-9_:\-.]/', '', (string) ( $f['xml_item'] ?? '' ) );
			$cfg['json_items']    = preg_replace( '/[^A-Za-z0-9_.*\-]/', '', (string) ( $f['json_items'] ?? '' ) );
			$cfg['pagination']    = self::pick( $f['pagination'] ?? 'none', array( 'none', 'page', 'offset', 'next' ), 'none' );
			$cfg['page_param']    = sanitize_key( (string) ( $f['page_param'] ?? 'page' ) );
			$cfg['page_start']    = (int) self::num( $f['page_start'] ?? 1, 0, 1000 );
			$cfg['size_param']    = sanitize_key( (string) ( $f['size_param'] ?? '' ) );
			$cfg['page_size']     = (int) self::num( $f['page_size'] ?? 100, 1, 10000 );
			$cfg['next_path']     = preg_replace( '/[^A-Za-z0-9_.\-]/', '', (string) ( $f['next_path'] ?? '' ) );
			$cfg['max_pages']     = (int) self::num( $f['max_pages'] ?? 200, 1, 5000 );

			$a        = (array) ( $f['auth'] ?? array() );
			$olda     = (array) ( $old['auth'] ?? array() );
			$secret   = function ( $k ) use ( $a, $olda ) {
				$v = trim( (string) ( $a[ $k ] ?? '' ) );
				if ( ! empty( $a[ $k . '_clear' ] ) ) {
					return '';
				}
				return ( '' === $v || self::SECRET === $v ) ? (string) ( $olda[ $k ] ?? '' ) : $v;
			};
			$cfg['auth'] = array(
				'type'  => self::pick( $a['type'] ?? 'none', array_keys( Ship_Sheep_Suppliers::auth_types() ), 'none' ),
				'user'  => sanitize_text_field( (string) ( $a['user'] ?? '' ) ),
				'pass'  => $secret( 'pass' ),
				'name'  => preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) ( $a['name'] ?? '' ) ),
				'value' => $secret( 'value' ),
			);

			$fields = Ship_Sheep_Suppliers::fields( $feed );
			$map    = array();
			foreach ( (array) ( $f['map'] ?? array() ) as $k => $v ) {
				$v = trim( wp_strip_all_tags( (string) $v ) );
				if ( isset( $fields[ $k ] ) && '' !== $v ) {
					$map[ $k ] = mb_substr( $v, 0, 200 );
				}
			}
			$cfg['map'] = $map;
			$cfg['sep'] = array(
				'images'     => self::separator( $f['sep']['images'] ?? ',', ',' ),
				'categories' => self::separator( $f['sep']['categories'] ?? '#', '#' ),
			);
			$out['feeds'][ $feed ] = $cfg;
		}
		return $out;
	}

	/**
	 * Sugestão de colunas pelos nomes mais comuns (PT, ES, EN, FR).
	 *
	 * @return array [campo => coluna]
	 */
	public static function guess_map( array $cols, $feed ) {
		$syn = array(
			'id'            => array( 'id', 'idproducto', 'idproduct', 'productid', 'idproduto', 'produtoid', 'product_id', 'id_product', 'sku_id', 'itemid', 'articleid', 'idarticulo' ),
			'variant_id'    => array( 'idcombinacion', 'combinationid', 'variantid', 'variationid', 'idvariante', 'idproductattribute', 'id_product_attribute', 'idcombinacao' ),
			'variant_label' => array( 'combinacion', 'combination', 'variant', 'variante', 'variantname', 'attributes', 'atributos', 'option', 'size', 'talla', 'tamanho' ),
			'ref'           => array( 'reference', 'referencia', 'ref', 'sku', 'mpn', 'codigo', 'code', 'productcode', 'articlenumber', 'modelo', 'model' ),
			'ean'           => array( 'ean13', 'ean', 'gtin', 'gtin13', 'barcode', 'upc', 'codigobarras', 'codigodebarras' ),
			'name'          => array( 'nombre', 'name', 'title', 'nome', 'titulo', 'productname', 'nom', 'designation', 'descripcioncorta' ),
			'description'   => array( 'descripcionlarga', 'description', 'descripcion', 'descricao', 'longdescription', 'body', 'html', 'content' ),
			'short'         => array( 'descripcioncorta', 'shortdescription', 'short', 'resumen', 'summary', 'descricaocurta' ),
			'brand'         => array( 'fabricante', 'brand', 'marca', 'manufacturer', 'marque', 'vendor' ),
			'cost'          => array( 'preciodescuento', 'cost', 'coste', 'pricenet', 'netcost', 'purchaseprice', 'precocompra', 'costprice', 'wholesale', 'wholesaleprice', 'precio', 'preciocoste', 'precocusto', 'custo', 'price', 'netprice', 'prixachat', 'buyprice', 'dealerprice' ),
			'rrp'           => array( 'pvprexterno', 'pvpr', 'pvp', 'rrp', 'priceretail', 'retail', 'pricegross', 'saleprice', 'msrp', 'retailprice', 'pvprecomendado', 'recommendedprice', 'srp', 'prixpublic' ),
			'tax'           => array( 'tax', 'iva', 'vat', 'taxrate', 'vatrate', 'impuesto', 'tva' ),
			'stock'         => array( 'stock', 'quantity', 'qty', 'quantidade', 'cantidad', 'inventory', 'stocklevel', 'available', 'disponible' ),
			'active'        => array( 'active', 'activo', 'ativo', 'enabled', 'status', 'estado' ),
			'weight'        => array( 'peso', 'weight', 'poids', 'gewicht' ),
			'categories'    => array( 'categorias', 'categories', 'category', 'cats', 'catscat', 'categoriescategory', 'categoria', 'categoryids', 'categorypath', 'categorie' ),
			'images'        => array( 'imagenes', 'images', 'image', 'imagessrc', 'imagesurl', 'imagesimage', 'imagens', 'imagem', 'imageurl', 'imageurls', 'pictures', 'photos', 'img', 'mainimage' ),
			'parent'        => array( 'idpadre', 'parent', 'parentid', 'idparent', 'pai', 'idpai', 'padre' ),
		);
		if ( 'stock' === $feed ) {
			$syn['id'] = array_merge( $syn['id'], array( 'idproducto' ) );
		}
		if ( 'categories' === $feed ) {
			$syn['id']   = array( 'idcategoria', 'idcategory', 'categoryid', 'id', 'category_id', 'id_category' );
			$syn['name'] = array( 'nombre', 'name', 'nome', 'title', 'categoryname' );
		}
		// Cada coluna é conhecida pelo último segmento («prices/cost» → «cost») e pelo caminho
		// inteiro sem separadores («price.net» → «pricenet», «images.*.src» → «imagessrc»).
		$keys = function ( $c ) {
			$parts = array_values( array_filter( preg_split( '#[/.]#', (string) $c ), function ( $p ) {
				return '' !== $p && '*' !== $p;
			} ) );
			$clean = function ( $x ) {
				return preg_replace( '/[^a-z0-9]/', '', remove_accents( mb_strtolower( (string) $x ) ) );
			};
			$out = array( $clean( end( $parts ) ), $clean( implode( '', $parts ) ) );
			return array_unique( array_filter( $out, 'strlen' ) );
		};
		$idx = array();
		foreach ( $cols as $c ) {
			foreach ( $keys( $c ) as $n ) {
				if ( ! isset( $idx[ $n ] ) ) {
					$idx[ $n ] = (string) $c;
				}
			}
		}
		$out  = array();
		$used = array();
		foreach ( array_keys( Ship_Sheep_Suppliers::fields( $feed ) ) as $field ) {
			foreach ( $syn[ $field ] ?? array() as $cand ) {
				if ( isset( $idx[ $cand ] ) && ! isset( $used[ $idx[ $cand ] ] ) ) {
					$out[ $field ]          = $idx[ $cand ];
					$used[ $idx[ $cand ] ] = true;
					break;
				}
			}
		}
		// Sem coluna de ID: a referência (SKU) costuma servir de identificador.
		if ( ! isset( $out['id'] ) && isset( $out['ref'] ) && 'categories' !== $feed ) {
			$out['id'] = $out['ref'];
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Ações                                                               */
	/* ------------------------------------------------------------------ */

	private static function guard() {
		if ( ! current_user_can( Ship_Sheep_Plugin::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission.', 'ship-sheep-supplier-feed-sync' ) );
		}
	}

	public static function save() {
		self::guard();
		check_admin_referer( 'dropsheep_supplier_save' );
		$id    = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		$in    = isset( $_POST['s'] ) && is_array( $_POST['s'] ) ? map_deep( wp_unslash( $_POST['s'] ), 'sanitize_text_field' ) : array();
		$saved = $id ? Ship_Sheep_Suppliers::get( $id ) : null;
		$data  = self::sanitize( $in, $saved );
		$new   = Ship_Sheep_Suppliers::save( $data, $id );
		Ship_Sheep_Scheduler::ensure();
		if ( ! $new ) {
			Ship_Sheep_Admin::notice( 'warning', __( 'Ship Sheep connects one supplier. To combine several suppliers and always sell at the cheapest price, upgrade to the Pro version.', 'ship-sheep-supplier-feed-sync' ) );
			Ship_Sheep_Admin::redirect( 'pro' );
		}

		$s    = Ship_Sheep_Suppliers::get( $new );
		$warn = array();
		if ( $s && ! Ship_Sheep_Suppliers::feed_ready( $s, 'products' ) ) {
			$warn[] = __( 'the product feed is missing the URL or the “Product ID” column', 'ship-sheep-supplier-feed-sync' );
		}
		if ( $s && '' === trim( (string) ( $s['feeds']['products']['map']['cost'] ?? '' ) ) ) {
			$warn[] = __( 'without a cost price column, prices can only use the RRP', 'ship-sheep-supplier-feed-sync' );
		}
		Ship_Sheep_Admin::notice( $warn ? 'warning' : 'success', __( 'Supplier saved.', 'ship-sheep-supplier-feed-sync' ) . ( $warn ? __( ' Note: ', 'ship-sheep-supplier-feed-sync' ) . implode( '; ', $warn ) . '.' : '' ) );

		if ( ! empty( $_POST['then_import'] ) && $s && Ship_Sheep_Suppliers::feed_ready( $s, 'products' ) ) {
			Ship_Sheep_Catalog::queue_import( $new );
			Ship_Sheep_Admin::notice( 'success', __( 'Supplier saved. The catalog import has been scheduled.', 'ship-sheep-supplier-feed-sync' ) );
		}
		wp_safe_redirect( self::edit_url( $new ) );
		exit;
	}

	public static function delete() {
		self::guard();
		check_admin_referer( 'dropsheep_supplier_delete' );
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		if ( $id && Ship_Sheep_Suppliers::get( $id ) ) {
			$name = Ship_Sheep_Suppliers::name( $id );
			Ship_Sheep_Suppliers::delete( $id );
			Ship_Sheep_Scheduler::ensure();
			Ship_Sheep_Admin::notice( 'success', sprintf( /* translators: %s: value */ __( 'Supplier “%s” deleted. Store products were not changed.', 'ship-sheep-supplier-feed-sync' ), $name ) );
		}
		Ship_Sheep_Admin::redirect( 'fornecedores' );
	}

	public static function toggle() {
		self::guard();
		check_admin_referer( 'dropsheep_supplier_toggle' );
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		$s  = $id ? Ship_Sheep_Suppliers::get( $id ) : null;
		if ( $s ) {
			$s['enabled'] = $s['enabled'] ? 0 : 1;
			Ship_Sheep_Suppliers::save( $s, $id );
			Ship_Sheep_Scheduler::ensure();
		}
		Ship_Sheep_Admin::redirect( 'fornecedores' );
	}

	/* ------------------------------------------------------------------ */
	/* Ecrãs                                                               */
	/* ------------------------------------------------------------------ */

	public static function render() {
		// phpcs:ignore WordPress.Security.NonceVerification
		if ( isset( $_GET['edit'] ) ) {
			self::form( absint( $_GET['edit'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation.
			return;
		}
		self::table();
	}

	private static function post_button( $action, $id, $label, $class = 'button-link', $confirm = '' ) {
		$h  = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline"' . ( $confirm ? ' data-confirm="' . esc_attr( $confirm ) . '"' : '' ) . '>';
		$h .= wp_nonce_field( $action, '_wpnonce', true, false );
		$h .= '<input type="hidden" name="action" value="' . esc_attr( $action ) . '"><input type="hidden" name="id" value="' . (int) $id . '">';
		$h .= '<button class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button></form>';
		return $h;
	}

	private static function table() {
		$all = Ship_Sheep_Suppliers::all();
		if ( ! $all ) {
			echo '<div class="dropsheep-card dropsheep-empty">' . wp_kses( Ship_Sheep_Admin::logo( 72 ), ship_sheep_allowed_html() ) . '<h2>' . esc_html__( 'No suppliers yet', 'ship-sheep-supplier-feed-sync' ) . '</h2><p>' . esc_html__( 'Connect your first supplier in a few minutes. The wizard guides you step by step; or pick the supplier straight away.', 'ship-sheep-supplier-feed-sync' ) . '</p>';
			echo '<p class="dropsheep-empty-actions"><a class="button button-primary button-hero" href="' . esc_url( Ship_Sheep_Wizard::url() ) . '">' . esc_html__( 'Open the wizard', 'ship-sheep-supplier-feed-sync' ) . '</a> <a class="button button-hero" href="' . esc_url( self::edit_url( 0 ) ) . '">' . esc_html__( 'Choose supplier', 'ship-sheep-supplier-feed-sync' ) . '</a></p></div>';
			return;
		}
		echo '<div class="dropsheep-card dropsheep-card-flush"><div class="dropsheep-head"><div><h2>' . esc_html( sprintf( /* translators: %d: number */ _n( '%d supplier', '%d suppliers', count( $all ), 'ship-sheep-supplier-feed-sync' ), count( $all ) ) ) . '</h2></div>' . wp_kses( Ship_Sheep_Admin::pro_add_supplier_button(), ship_sheep_allowed_html() ) . '</div>';
		echo '<div class="dropsheep-scroll"><table class="widefat dropsheep-table"><thead><tr><th>' . esc_html__( 'Supplier', 'ship-sheep-supplier-feed-sync' ) . '</th><th>' . esc_html__( 'Products', 'ship-sheep-supplier-feed-sync' ) . '</th><th>' . esc_html__( 'Stock', 'ship-sheep-supplier-feed-sync' ) . '</th><th>' . esc_html__( 'Status', 'ship-sheep-supplier-feed-sync' ) . '</th><th><span class="screen-reader-text">' . esc_html__( 'Actions', 'ship-sheep-supplier-feed-sync' ) . '</span></th></tr></thead><tbody>';
		$src     = Ship_Sheep_Suppliers::sources();
		$presets = Ship_Sheep_Presets::all();
		foreach ( $all as $id => $s ) {
			$feed = function ( $f ) use ( $s, $src ) {
				if ( ! Ship_Sheep_Suppliers::feed_ready( $s, $f ) ) {
					return '<span class="dropsheep-muted">—</span>';
				}
				return esc_html( $src[ $s['feeds'][ $f ]['source'] ] ?? $s['feeds'][ $f ]['source'] );
			};
			echo wp_kses( sprintf(
				'<tr><td><span class="dropsheep-dot" style="background:%1$s"></span><a class="dropsheep-strong" href="%2$s">%3$s</a>%4$s</td><td>%5$s</td><td>%6$s</td><td>%7$s</td><td class="dropsheep-row-actions"><a href="%8$s">%11$s</a> %9$s %10$s</td></tr>',
				esc_attr( $s['color'] ),
				esc_url( self::edit_url( $id ) ),
				esc_html( $s['name'] ),
				$s['preset'] && isset( $presets[ $s['preset'] ] ) && 'generic' !== $presets[ $s['preset'] ]['group'] && $presets[ $s['preset'] ]['label'] !== $s['name'] ? ' <span class="dropsheep-muted">· ' . esc_html( $presets[ $s['preset'] ]['label'] ) . '</span>' : '',
				$feed( 'products' ),
				$feed( 'stock' ),
				$s['enabled'] ? '<span class="dropsheep-pill done">' . esc_html__( 'Active', 'ship-sheep-supplier-feed-sync' ) . '</span>' : '<span class="dropsheep-pill">' . esc_html__( 'Off', 'ship-sheep-supplier-feed-sync' ) . '</span>',
				esc_url( self::edit_url( $id ) ),
				self::post_button( 'dropsheep_supplier_toggle', $id, $s['enabled'] ? __( 'Turn off', 'ship-sheep-supplier-feed-sync' ) : __( 'Turn on', 'ship-sheep-supplier-feed-sync' ) ),
				/* translators: %s: supplier name */
				self::post_button( 'dropsheep_supplier_delete', $id, __( 'Delete', 'ship-sheep-supplier-feed-sync' ), 'button-link dropsheep-danger', sprintf( __( 'Delete supplier “%s”? Its catalog and category mapping are deleted. Store products stay as they are.', 'ship-sheep-supplier-feed-sync' ), $s['name'] ) ),
				esc_html__( 'Edit', 'ship-sheep-supplier-feed-sync' )
			), ship_sheep_allowed_html() );
		}
		echo '</tbody></table></div></div>';
		Ship_Sheep_Admin::pro_card(
			__( 'More suppliers with the Pro version', 'ship-sheep-supplier-feed-sync' ),
			__( 'Add as many suppliers as you like. The same product (EAN) from several suppliers shows up only once, and your store always sells through the cheapest one with stock.', 'ship-sheep-supplier-feed-sync' ),
			array(
				__( 'Unlimited suppliers, each with its own credentials', 'ship-sheep-supplier-feed-sync' ),
				__( 'Automatic choice of the cheapest supplier with stock', 'ship-sheep-supplier-feed-sync' ),
				__( 'API/JSON connections and preconfigured suppliers (AliExpress, Shopify, BrandsGateway, Wholesale2B)', 'ship-sheep-supplier-feed-sync' ),
				__( 'Supplier priorities and per-supplier margins', 'ship-sheep-supplier-feed-sync' ),
			)
		);
	}

	private static function field_row( $label, $html, $help = '' ) {
		echo '<tr><th>' . esc_html( $label ) . '</th><td>' . wp_kses( $html, ship_sheep_allowed_html() ) . ( $help ? '<p class="description">' . wp_kses_post( $help ) . '</p>' : '' ) . '</td></tr>';
	}

	private static function sel( $name, array $opts, $cur, $attrs = '' ) {
		$h = '<select name="' . esc_attr( $name ) . '"' . $attrs . '>';
		foreach ( $opts as $k => $l ) {
			$h .= sprintf( '<option value="%s"%s>%s</option>', esc_attr( $k ), selected( (string) $cur, (string) $k, false ), esc_html( $l ) );
		}
		return $h . '</select>';
	}

	private static function input( $name, $value, $attrs = 'class="regular-text"', $type = 'text' ) {
		return sprintf( '<input type="%s" name="%s" value="%s" %s>', esc_attr( $type ), esc_attr( $name ), esc_attr( (string) $value ), $attrs );
	}

	private static function secret( $name, $value, $placeholder = '' ) {
		$has = '' !== (string) $value;
		$h   = sprintf(
			'<input type="password" name="%s" value="" class="regular-text code" autocomplete="new-password" placeholder="%s">',
			esc_attr( $name ),
			esc_attr( $has ? Ship_Sheep_Suppliers::mask( $value ) . ' ' . __( '(saved)', 'ship-sheep-supplier-feed-sync' ) : $placeholder )
		);
		if ( $has ) {
			$h .= ' <label><input type="checkbox" name="' . esc_attr( preg_replace( '/\]$/', '_clear]', $name ) ) . '" value="1"> ' . esc_html__( 'delete', 'ship-sheep-supplier-feed-sync' ) . '</label>';
		}
		return $h;
	}

	private static function form( $id ) {
		$saved = $id ? Ship_Sheep_Suppliers::get( $id ) : null;
		if ( $id && ! $saved ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Supplier not found.', 'ship-sheep-supplier-feed-sync' ) . '</p></div>';
			return;
		}
		$presets = Ship_Sheep_Presets::all();
		// phpcs:ignore WordPress.Security.NonceVerification
		$preset = isset( $_GET['preset'] ) ? sanitize_key( wp_unslash( $_GET['preset'] ) ) : '';
		if ( ! $saved && Ship_Sheep_Suppliers::all() ) {
			// Lite: só um fornecedor.
			Ship_Sheep_Admin::pro_card(
				__( 'Ship Sheep connects one supplier', 'ship-sheep-supplier-feed-sync' ),
				__( 'You already have a supplier connected. To combine several suppliers and always sell at the cheapest price, upgrade to the Pro version: your supplier, products and settings stay exactly as they are.', 'ship-sheep-supplier-feed-sync' ),
				array()
			);
			return;
		}
		if ( ! $saved && ( ! $preset || ! Ship_Sheep_Presets::usable( $preset ) ) ) {
			self::preset_picker( $presets );
			return;
		}
		$s = $saved ? $saved : Ship_Sheep_Presets::get( $preset );
		if ( ! $saved ) {
			$s['name']     = Ship_Sheep_Presets::default_name( $preset );
			$s['enabled']  = 1;
			$s['priority'] = 10 * ( count( Ship_Sheep_Suppliers::all() ) + 1 );
		}

		$p = $presets[ $s['preset'] ?? '' ] ?? null;
		echo '<div class="dropsheep-formhead"><a class="dropsheep-back" href="' . esc_url( Ship_Sheep_Admin::url( 'fornecedores' ) ) . '"><span class="dashicons dashicons-arrow-left-alt2" aria-hidden="true"></span>' . esc_html__( 'Suppliers', 'ship-sheep-supplier-feed-sync' ) . '</a>';
		echo '<div class="dropsheep-formhead-title">' . ( $p && 'generic' !== $p['group'] ? '<span class="dropsheep-preset-mono" style="color:' . esc_attr( $p['color'] ) . '" aria-hidden="true">' . esc_html( Ship_Sheep_Presets::initials( $p['label'] ) ) . '</span>' : '' );
		echo '<div><h2>' . esc_html( $id ? $s['name'] : __( 'New supplier', 'ship-sheep-supplier-feed-sync' ) ) . '</h2>' . ( $p && empty( $p['hidden'] ) ? '<p>' . esc_html( ( 'generic' === $p['group'] ? __( 'Custom connection', 'ship-sheep-supplier-feed-sync' ) : __( 'Pre-configured', 'ship-sheep-supplier-feed-sync' ) ) . ' · ' . $p['label'] . ' (' . $p['format'] . ')' ) . '</p>' : '' ) . '</div></div></div>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="dropsheep-supplier-form" data-supplier="' . (int) $id . '">';
		wp_nonce_field( 'dropsheep_supplier_save' );
		echo '<input type="hidden" name="action" value="dropsheep_supplier_save"><input type="hidden" name="id" value="' . (int) $id . '"><input type="hidden" name="s[preset]" value="' . esc_attr( $s['preset'] ?? $preset ) . '">';

		if ( ! $id && $p && $p['help'] ) {
			echo '<div class="dropsheep-callout"><span class="dashicons dashicons-lightbulb" aria-hidden="true"></span><p>' . esc_html( $p['help'] ) . '</p></div>';
		}

		echo '<div class="dropsheep-card"><h2><span class="dropsheep-step">1</span>' . esc_html__( 'Details', 'ship-sheep-supplier-feed-sync' ) . '</h2><table class="form-table">';
		self::field_row( __( 'Name', 'ship-sheep-supplier-feed-sync' ), self::input( 's[name]', $s['name'], 'class="regular-text" required' ) . ' &nbsp; ' . esc_html__( 'Color', 'ship-sheep-supplier-feed-sync' ) . ' ' . self::input( 's[color]', $s['color'], 'class="dropsheep-color"', 'color' ) );
		self::field_row( __( 'Active', 'ship-sheep-supplier-feed-sync' ), '<label><input type="checkbox" name="s[enabled]" value="1" ' . checked( $s['enabled'], true, false ) . '> ' . esc_html__( 'Include in syncs and in the catalog', 'ship-sheep-supplier-feed-sync' ) . '</label>' );
		Ship_Sheep_Admin::pro_row( __( 'Automatic translation', 'ship-sheep-supplier-feed-sync' ), __( 'Translates names and descriptions from the supplier’s language into your store’s language, with DeepL or Azure.', 'ship-sheep-supplier-feed-sync' ) );
		echo '</table></div>';

		// Feeds.
		$labels = array( 'products' => __( 'Product feed', 'ship-sheep-supplier-feed-sync' ), 'stock' => __( 'Stock feed (optional)', 'ship-sheep-supplier-feed-sync' ) );
		echo '<div class="dropsheep-card"><h2><span class="dropsheep-step">2</span>' . esc_html__( 'Connection and columns', 'ship-sheep-supplier-feed-sync' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'The product feed is required. If the supplier has a more frequent stock file, connect it in the second tab; otherwise stock comes from the product feed. After entering the URL, use “Test connection” to see the columns and choose each field.', 'ship-sheep-supplier-feed-sync' ) . '</p>';
		echo '<nav class="dropsheep-subtabs">';
		foreach ( $labels as $f => $l ) {
			$ready = $saved && Ship_Sheep_Suppliers::feed_ready( $s, $f );
			printf( '<a href="#dropsheep-feed-%1$s" data-feed="%1$s" class="%2$s">%3$s%4$s</a>', esc_attr( $f ), 'products' === $f ? 'active' : '', esc_html( $l ), $ready ? ' <span class="dropsheep-ok">●</span>' : '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup.
		}
		echo '<a href="' . esc_url( Ship_Sheep_Admin::url( 'pro' ) ) . '" class="dropsheep-subtab-pro" title="' . esc_attr__( 'The supplier’s category tree, for categories that come as numbers (IDs).', 'ship-sheep-supplier-feed-sync' ) . '">' . esc_html__( 'Category feed', 'ship-sheep-supplier-feed-sync' ) . ' <span class="dropsheep-pro-badge">Pro</span></a>';
		echo '</nav>';
		foreach ( array_keys( $labels ) as $f ) {
			self::feed_panel( $f, $s['feeds'][ $f ], $s );
		}
		echo '</div>';

		// Preços e associação.
		echo '<div class="dropsheep-card"><h2><span class="dropsheep-step">3</span>' . esc_html__( 'Prices and VAT for this supplier', 'ship-sheep-supplier-feed-sync' ) . '</h2><table class="form-table">';
		self::field_row( __( 'RRP', 'ship-sheep-supplier-feed-sync' ), '<label><input type="checkbox" name="s[rrp_tax]" value="1" ' . checked( $s['rrp_tax'], true, false ) . '> ' . esc_html__( 'The feed RRP already includes the supplier\'s VAT', 'ship-sheep-supplier-feed-sync' ) . '</label>' );
		self::field_row( __( 'Default VAT', 'ship-sheep-supplier-feed-sync' ), self::input( 's[tax_default]', $s['tax_default'], 'class="small-text" step="0.1" min="0" max="50"', 'number' ) . ' %', __( 'Supplier rate when the feed does not state it.', 'ship-sheep-supplier-feed-sync' ) );
		$rows = '';
		$tm   = (array) $s['tax_map'];
		$tm[''] = '';
		foreach ( $tm as $from => $to ) {
			$rows .= '<tr><td>' . self::input( 's[tax_map][from][]', $from, 'class="small-text" step="0.1"', 'number' ) . ' %</td><td>→ ' . self::input( 's[tax_map][to][]', $to, 'class="small-text" step="0.1"', 'number' ) . ' %</td></tr>';
		}
		self::field_row( __( 'VAT table', 'ship-sheep-supplier-feed-sync' ), '<table class="dropsheep-mini" id="dropsheep-taxmap"><thead><tr><th>' . esc_html__( 'Supplier VAT', 'ship-sheep-supplier-feed-sync' ) . '</th><th>' . esc_html__( 'Store VAT', 'ship-sheep-supplier-feed-sync' ) . '</th></tr></thead><tbody>' . $rows . '</tbody></table><button type="button" class="button-link" id="dropsheep-taxmap-add">' . esc_html__( '+ row', 'ship-sheep-supplier-feed-sync' ) . '</button>', __( 'E.g.: Spanish supplier 21 → 23, 10 → 13, 4 → 6. Rates with no match use the store VAT (Prices tab).', 'ship-sheep-supplier-feed-sync' ) );
		Ship_Sheep_Admin::pro_row( __( 'Own markup', 'ship-sheep-supplier-feed-sync' ), __( 'A margin and price adjustment for this supplier only, different from the general margin.', 'ship-sheep-supplier-feed-sync' ) );
		echo '</table></div>';

		echo '<details class="dropsheep-card dropsheep-adv"><summary><span class="dropsheep-adv-t"><span class="dropsheep-step">4</span>' . esc_html__( 'Advanced options', 'ship-sheep-supplier-feed-sync' ) . '</span><span class="dropsheep-muted">' . esc_html__( 'Matching store products, categories, variants, images and protection', 'ship-sheep-supplier-feed-sync' ) . '</span></summary><table class="form-table">';
		self::field_row(
			__( 'Matching by SKU', 'ship-sheep-supplier-feed-sync' ),
			self::sel(
				's[match_mode]',
				array(
					'id'   => __( 'SKU = product ID at the supplier (or id:variant)', 'ship-sheep-supplier-feed-sync' ),
					'ref'  => __( 'SKU = supplier reference', 'ship-sheep-supplier-feed-sync' ),
					'ean'  => 'SKU = EAN',
					'none' => __( 'Only products linked by hand (“Supplier key” field)', 'ship-sheep-supplier-feed-sync' ),
				),
				$s['match_mode']
			),
			__( 'How to find this supplier in products already in the store. If nothing is found with the chosen mode, it tries the reference and the EAN. Products created by the plugin are always linked.', 'ship-sheep-supplier-feed-sync' )
		);
		self::field_row( __( 'SKU prefix', 'ship-sheep-supplier-feed-sync' ), self::input( 's[sku_prefix]', $s['sku_prefix'], 'class="small-text" style="width:90px"' ), __( 'E.g.: “LC-”. Must be different for each supplier when IDs may repeat between them.', 'ship-sheep-supplier-feed-sync' ) );
		self::field_row( __( 'Categories', 'ship-sheep-supplier-feed-sync' ), esc_html__( 'Names or text paths', 'ship-sheep-supplier-feed-sync' ) . ' &nbsp; ' . esc_html__( 'level separator', 'ship-sheep-supplier-feed-sync' ) . ' ' . self::input( 's[cat_path_sep]', $s['cat_path_sep'], 'class="small-text" style="width:50px"' ), __( 'With names, “Home > Kitchen > Pots” creates three levels. Use the separator the supplier uses.', 'ship-sheep-supplier-feed-sync' ) );
		Ship_Sheep_Admin::pro_row( __( 'Categories by ID', 'ship-sheep-supplier-feed-sync' ), __( 'For suppliers that give categories as numbers, read from a category feed.', 'ship-sheep-supplier-feed-sync' ) );
		self::field_row( __( 'Variant attribute', 'ship-sheep-supplier-feed-sync' ), self::input( 's[variant_attr]', $s['variant_attr'], 'class="regular-text" style="width:140px"' ), __( 'Name used when the feed does not state the attribute (e.g.: Talla, Size).', 'ship-sheep-supplier-feed-sync' ) );
		self::field_row( __( 'Stock without quantity', 'ship-sheep-supplier-feed-sync' ), self::input( 's[stock_text_qty]', $s['stock_text_qty'], 'class="small-text"', 'number' ) . ' ' . esc_html__( 'units', 'ship-sheep-supplier-feed-sync' ), __( 'When the feed only says “available / yes”, assume this quantity.', 'ship-sheep-supplier-feed-sync' ) );
		self::field_row( __( 'Images', 'ship-sheep-supplier-feed-sync' ), self::sel( 's[image_mode]', array( 'none' => __( 'Use the URLs as they come', 'ship-sheep-supplier-feed-sync' ), 'prestashop' => __( 'PrestaShop store: use thumbnails in the catalog', 'ship-sheep-supplier-feed-sync' ) ), $s['image_mode'] ) );
		self::field_row( __( 'Product link', 'ship-sheep-supplier-feed-sync' ), self::input( 's[product_url]', $s['product_url'], 'class="large-text code"', 'url' ), __( 'Optional. Product page on the supplier\'s site, with {id} in place of the ID. Shown in the catalog.', 'ship-sheep-supplier-feed-sync' ) );
		Ship_Sheep_Admin::pro_row( __( 'Protection against truncated feeds', 'ship-sheep-supplier-feed-sync' ), __( 'Minimum number of rows: if the supplier publishes a truncated file, the sync leaves your store untouched and you get an email.', 'ship-sheep-supplier-feed-sync' ) );
		echo '</table></details>';

		echo '<div class="dropsheep-savebar"><label><input type="checkbox" name="then_import" value="1"' . checked( ! $id, true, false ) . '> ' . esc_html__( 'Import the catalog next', 'ship-sheep-supplier-feed-sync' ) . '</label><span class="dropsheep-savebar-sp"></span><a class="button" href="' . esc_url( Ship_Sheep_Admin::url( 'fornecedores' ) ) . '">' . esc_html__( 'Cancel', 'ship-sheep-supplier-feed-sync' ) . '</a><button class="button button-primary">' . esc_html__( 'Save supplier', 'ship-sheep-supplier-feed-sync' ) . '</button></div>';
		echo '</form>';
	}

	private static function preset_picker( array $presets ) {
		echo '<div class="dropsheep-formhead"><a class="dropsheep-back" href="' . esc_url( Ship_Sheep_Admin::url( 'fornecedores' ) ) . '"><span class="dashicons dashicons-arrow-left-alt2" aria-hidden="true"></span>' . esc_html__( 'Suppliers', 'ship-sheep-supplier-feed-sync' ) . '</a>';
		echo '<div class="dropsheep-formhead-title"><div><h2>' . esc_html__( 'New supplier', 'ship-sheep-supplier-feed-sync' ) . '</h2><p>' . esc_html__( 'Choose the supplier. If it is not on the list, use a custom connection.', 'ship-sheep-supplier-feed-sync' ) . '</p></div></div></div>';
		echo '<div class="dropsheep-card">' . wp_kses( Ship_Sheep_Presets::picker( 'link' ), ship_sheep_allowed_html() ) . '</div>';
	}

	private static function feed_panel( $feed, array $cfg, array $s ) {
		$n      = 's[feeds][' . $feed . ']';
		$fields = Ship_Sheep_Suppliers::fields( $feed );
		printf( '<div class="dropsheep-feed" id="dropsheep-feed-%1$s" data-feed="%1$s"%2$s>', esc_attr( $feed ), 'products' === $feed ? '' : ' hidden' );
		echo '<table class="form-table">';
		if ( 'products' !== $feed ) {
			$help = 'stock' === $feed ? __( 'File with quantities only, usually updated more often than the product file.', 'ship-sheep-supplier-feed-sync' ) : __( 'File with the category tree (ID, parent category ID and name). Without it, use categories by name.', 'ship-sheep-supplier-feed-sync' );
			self::field_row( __( 'Use', 'ship-sheep-supplier-feed-sync' ), '<label><input type="checkbox" name="' . esc_attr( $n ) . '[enabled]" value="1" ' . checked( $cfg['enabled'], true, false ) . '> ' . esc_html__( 'Connect this feed', 'ship-sheep-supplier-feed-sync' ) . '</label>', $help );
		}
		self::field_row( __( 'Format', 'ship-sheep-supplier-feed-sync' ), str_replace( '</select>', '<option disabled>' . esc_html__( 'API / JSON (Pro)', 'ship-sheep-supplier-feed-sync' ) . '</option></select>', self::sel( $n . '[source]', Ship_Sheep_Suppliers::sources(), $cfg['source'], ' class="dropsheep-source"' ) ) );
		self::field_row( 'URL', self::input( $n . '[url]', $cfg['url'], 'class="large-text code" placeholder="https://…"', 'url' ), 'products' === $feed ? __( 'If the URL contains your customer code, treat it like a password: it gives access to your cost prices.', 'ship-sheep-supplier-feed-sync' ) : '' );

		$a = $cfg['auth'];
		self::field_row(
			__( 'Authentication', 'ship-sheep-supplier-feed-sync' ),
			self::sel( $n . '[auth][type]', Ship_Sheep_Suppliers::auth_types(), $a['type'], ' class="dropsheep-auth"' )
			. '<div class="dropsheep-auth-f" data-show="basic">' . esc_html__( 'Username', 'ship-sheep-supplier-feed-sync' ) . ' ' . self::input( $n . '[auth][user]', $a['user'], 'class="regular-text" autocomplete="off"' ) . ' ' . esc_html__( 'Password', 'ship-sheep-supplier-feed-sync' ) . ' ' . self::secret( $n . '[auth][pass]', $a['pass'] ) . '</div>'
			. '<div class="dropsheep-auth-f" data-show="header query">' . esc_html__( 'Name', 'ship-sheep-supplier-feed-sync' ) . ' ' . self::input( $n . '[auth][name]', $a['name'], 'class="regular-text code" style="width:160px" placeholder="X-Api-Key / apikey"' ) . '</div>'
			. '<div class="dropsheep-auth-f" data-show="bearer header query">' . esc_html__( 'Value', 'ship-sheep-supplier-feed-sync' ) . ' ' . self::secret( $n . '[auth][value]', $a['value'] ) . '</div>',
			__( 'Secrets are stored in the site database and never shown in full. Leave blank to keep the saved value.', 'ship-sheep-supplier-feed-sync' )
		);
		self::field_row(
			'CSV',
			esc_html__( 'Separator', 'ship-sheep-supplier-feed-sync' ) . ' ' . self::sel( $n . '[csv_delimiter]', array( 'auto' => __( 'automatic', 'ship-sheep-supplier-feed-sync' ), ';' => __( 'semicolon (;)', 'ship-sheep-supplier-feed-sync' ), ',' => __( 'comma (,)', 'ship-sheep-supplier-feed-sync' ), 'tab' => __( 'tab', 'ship-sheep-supplier-feed-sync' ), '|' => __( 'pipe (|)', 'ship-sheep-supplier-feed-sync' ) ), $cfg['csv_delimiter'] )
			. ' &nbsp; ' . esc_html__( 'Encoding', 'ship-sheep-supplier-feed-sync' ) . ' ' . self::sel( $n . '[encoding]', array( 'auto' => __( 'auto-detect', 'ship-sheep-supplier-feed-sync' ), 'UTF-8' => 'UTF-8', 'ISO-8859-1' => 'ISO-8859-1 (Latin-1)', 'Windows-1252' => 'Windows-1252' ), $cfg['encoding'] ),
			''
		);
		echo '<tr class="dropsheep-src" data-src="xml"><th>XML</th><td>' . esc_html__( 'Element of each record', 'ship-sheep-supplier-feed-sync' ) . ' ';
		echo wp_kses( self::input( $n . '[xml_item]', $cfg['xml_item'], 'class="regular-text code" style="width:180px" placeholder="' . esc_attr__( 'automatic (e.g.: product)', 'ship-sheep-supplier-feed-sync' ) . '"' ), ship_sheep_allowed_html() );
		echo '<p class="description">' . esc_html__( 'Fields are given as XPath paths relative to the element, for example:', 'ship-sheep-supplier-feed-sync' ) . ' <code>name</code>, <code>prices/cost</code>, <code>@id</code>, <code>images/image</code>.</p></td></tr>';
		echo '</table>';

		echo '<div class="dropsheep-test-bar"><button type="button" class="button dropsheep-test" data-feed="' . esc_attr( $feed ) . '">' . esc_html__( 'Test connection and see columns', 'ship-sheep-supplier-feed-sync' ) . '</button> <span class="dropsheep-test-msg"></span> <button type="button" class="button-link dropsheep-guess" hidden>' . esc_html__( 'Use the suggestions in empty fields', 'ship-sheep-supplier-feed-sync' ) . '</button></div>';
		echo '<div class="dropsheep-test-out"></div>';

		echo '<h3>' . esc_html__( 'Columns', 'ship-sheep-supplier-feed-sync' ) . '</h3>';
		Ship_Sheep_Admin::table_open( 'widefat dropsheep-map', array( __( 'Field', 'ship-sheep-supplier-feed-sync' ), __( 'Column / path in the feed', 'ship-sheep-supplier-feed-sync' ), __( 'Example', 'ship-sheep-supplier-feed-sync' ) ) );
		foreach ( $fields as $k => $f ) {
			list( $label, $req, $help ) = $f;
			$extra = '';
			if ( 'images' === $k || 'categories' === $k ) {
				$extra = ' &nbsp; ' . esc_html__( 'separator', 'ship-sheep-supplier-feed-sync' ) . ' ' . self::input( $n . '[sep][' . $k . ']', $cfg['sep'][ $k ] ?? '', 'class="small-text" style="width:40px"' );
			}
			printf(
				'<tr data-field="%s"><td><strong>%s</strong>%s%s</td><td><input type="text" name="%s" value="%s" class="regular-text code dropsheep-map-in" list="dropsheep-cols-%s" autocomplete="off">%s</td><td class="dropsheep-ex"></td></tr>',
				esc_attr( $k ),
				esc_html( $label ),
				$req ? ' <span class="dropsheep-req" title="' . esc_attr__( 'Required', 'ship-sheep-supplier-feed-sync' ) . '">*</span>' : '',
				$help ? '<br><small class="dropsheep-muted">' . esc_html( $help ) . '</small>' : '',
				esc_attr( $n . '[map][' . $k . ']' ),
				esc_attr( $cfg['map'][ $k ] ?? '' ),
				esc_attr( $feed ),
				wp_kses( $extra, ship_sheep_allowed_html() )
			);
		}
		echo '</tbody></table><datalist id="dropsheep-cols-' . esc_attr( $feed ) . '"></datalist>';
		echo '<p class="description">' . esc_html__( 'Type the column name exactly as it appears in the test. For a fixed value, use quotes, for example:', 'ship-sheep-supplier-feed-sync' ) . ' <code>"21"</code>.</p>';
		echo '</div>';
	}
}
