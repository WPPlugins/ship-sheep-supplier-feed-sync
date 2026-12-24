<?php
/**
 * Modelos de configuração de fornecedores. Só pré-preenchem o formulário: tudo continua editável
 * e nenhum modelo traz URLs privados nem credenciais (cada cliente cola os seus).
 *
 * Grupos:
 *  - «supplier»: fornecedores de dropshipping conhecidos, com formato e colunas já definidos;
 *  - «generic»:  ligação personalizada (CSV ou XML) para qualquer outro fornecedor.
 * Um modelo com «pro» só existe no Dropsheep Pro: aparece com a etiqueta «Pro» e não pode ser escolhido.
 *
 * Para acrescentar um modelo noutro plugin ou no tema: filtro «dropsheep_presets».
 */

defined( 'ABSPATH' ) || exit;

final class Ship_Sheep_Presets {

	public static function all() {
		$presets = array(
			// Fornecedores conhecidos.
			'vidaxl'         => array(
				'group'   => 'supplier',
				'label'   => 'vidaXL',
				'format'  => 'CSV',
				'color'   => '#0f6e6e',
				'tagline' => __( 'Home, garden and furniture. Over 90,000 items.', 'ship-sheep-supplier-feed-sync' ),
				'help'    => __( 'Once your dropshipping account is active, vidaXL sends you the link to your country\'s CSV file. Paste it in the product feed URL: the columns are already set.', 'ship-sheep-supplier-feed-sync' ),
				'data'    => self::vidaxl(),
			),
			'google'         => array(
				'group'   => 'supplier',
				'label'   => __( 'Google Shopping feed', 'ship-sheep-supplier-feed-sync' ),
				'format'  => 'XML',
				'color'   => '#1a73e8',
				'tagline' => __( 'The format many wholesalers already publish for Google Merchant.', 'ship-sheep-supplier-feed-sync' ),
				'help'    => __( 'Ask the supplier for the link to their Google Shopping product feed (RSS or Atom). The feed price is the selling price: adjust the markup in the prices section.', 'ship-sheep-supplier-feed-sync' ),
				'data'    => self::google(),
			),
			// Só no Dropsheep Pro: aparecem com a etiqueta «Pro» e levam à comparação Lite vs Pro.
			'aliexpress'     => array(
				'group'   => 'supplier',
				'label'   => 'AliExpress',
				'format'  => 'API',
				'color'   => '#ff4747',
				'tagline' => __( 'AliExpress dropshipping program.', 'ship-sheep-supplier-feed-sync' ),
				'pro'     => true,
			),
			'shopify'        => array(
				'group'   => 'supplier',
				'label'   => __( 'Supplier\'s Shopify store', 'ship-sheep-supplier-feed-sync' ),
				'format'  => 'API',
				'color'   => '#5e8e3e',
				'tagline' => __( 'Reads the public catalog of a wholesaler that sells on Shopify.', 'ship-sheep-supplier-feed-sync' ),
				'pro'     => true,
			),
			'brandsgateway'  => array(
				'group'   => 'supplier',
				'label'   => 'BrandsGateway',
				'format'  => 'CSV',
				'color'   => '#b08d57',
				'tagline' => __( 'European fashion and luxury brands.', 'ship-sheep-supplier-feed-sync' ),
				'pro'     => true,
			),
			'wholesale2b'    => array(
				'group'   => 'supplier',
				'label'   => 'Wholesale2B',
				'format'  => 'CSV',
				'color'   => '#1f6fb2',
				'tagline' => __( 'Over a million products from many wholesalers.', 'ship-sheep-supplier-feed-sync' ),
				'pro'     => true,
			),

			// Ligação personalizada.
			'csv'            => array(
				'group'   => 'generic',
				'label'   => __( 'CSV file', 'ship-sheep-supplier-feed-sync' ),
				'format'  => 'CSV',
				'icon'    => 'media-spreadsheet',
				'tagline' => __( 'A sheet with one row per product.', 'ship-sheep-supplier-feed-sync' ),
				'help'    => __( 'CSV file with a header. Choose the columns after testing the connection.', 'ship-sheep-supplier-feed-sync' ),
				'data'    => self::generic( 'csv' ),
			),
			'xml'            => array(
				'group'   => 'generic',
				'label'   => __( 'XML file', 'ship-sheep-supplier-feed-sync' ),
				'format'  => 'XML',
				'icon'    => 'media-code',
				'tagline' => __( 'One element per product, e.g.: <product>.', 'ship-sheep-supplier-feed-sync' ),
				'help'    => __( 'XML file with one element per product (e.g.: <product>…</product>).', 'ship-sheep-supplier-feed-sync' ),
				'data'    => self::generic( 'xml' ),
			),
			'json'           => array(
				'group'   => 'generic',
				'label'   => 'API / JSON',
				'format'  => 'API',
				'icon'    => 'rest-api',
				'tagline' => __( 'Endpoint with pagination and API key.', 'ship-sheep-supplier-feed-sync' ),
				'pro'     => true,
			),
		);
		/**
		 * Modelos de fornecedores disponíveis no assistente e no formulário.
		 *
		 * @param array $presets [slug => ['group','label','format','tagline','help','color'|'icon','soon','hidden','data' => configuração parcial]].
		 */
		$presets = (array) apply_filters( 'ship_sheep_presets', $presets );
		foreach ( $presets as $slug => $p ) {
			$presets[ $slug ] = array_merge(
				array(
					'group'   => 'supplier',
					'label'   => $slug,
					'format'  => '',
					'tagline' => '',
					'help'    => '',
					'color'   => '#111111',
					'icon'    => '',
					'soon'    => false,
					'pro'     => false,
					'hidden'  => false,
					'data'    => array(),
				),
				(array) $p
			);
		}
		return $presets;
	}

	/**
	 * Modelos que se podem mostrar, por grupo.
	 *
	 * @return array ['supplier' => [...], 'generic' => [...]]
	 */
	public static function grouped() {
		$out = array(
			'generic'  => array(),
			'supplier' => array(),
		);
		foreach ( self::all() as $slug => $p ) {
			if ( empty( $p['hidden'] ) ) {
				$out[ 'generic' === $p['group'] ? 'generic' : 'supplier' ][ $slug ] = $p;
			}
		}
		// Os disponíveis primeiro, os do Dropsheep Pro no fim.
		foreach ( array( 'supplier', 'generic' ) as $g ) {
			uasort(
				$out[ $g ],
				function ( $a, $b ) {
					return (int) $a['pro'] - (int) $b['pro'];
				}
			);
		}
		return $out;
	}

	public static function usable( $slug ) {
		$all = self::all();
		return isset( $all[ $slug ] ) && empty( $all[ $slug ]['soon'] ) && empty( $all[ $slug ]['pro'] );
	}

	public static function get( $slug ) {
		$all = self::all();
		if ( ! self::usable( $slug ) ) {
			return Ship_Sheep_Suppliers::defaults();
		}
		$data           = Ship_Sheep_Suppliers::merge( Ship_Sheep_Suppliers::defaults(), $all[ $slug ]['data'] );
		$data['preset'] = $slug;
		if ( '' === (string) ( $data['color'] ?? '' ) && 'generic' !== $all[ $slug ]['group'] ) {
			$data['color'] = $all[ $slug ]['color'];
		}
		return $data;
	}

	/**
	 * Nome sugerido para um fornecedor novo (vazio nos modelos genéricos).
	 */
	public static function default_name( $slug ) {
		$all = self::all();
		if ( ! isset( $all[ $slug ] ) || 'generic' === $all[ $slug ]['group'] ) {
			return '';
		}
		return (string) $all[ $slug ]['label'];
	}

	/**
	 * Monograma do cartão do fornecedor (ex.: «vidaXL» → «VX», «BigBuy» → «BB»).
	 */
	public static function initials( $label ) {
		$words = preg_split( '/[\s\-]+/u', trim( (string) $label ) );
		if ( count( $words ) > 1 ) {
			return mb_strtoupper( mb_substr( $words[0], 0, 1 ) . mb_substr( $words[1], 0, 1 ) );
		}
		// Uma só palavra: a primeira letra e a maiúscula seguinte, se houver.
		if ( preg_match( '/^(\p{L})\p{Ll}*(\p{Lu})/u', $label, $m ) ) {
			return mb_strtoupper( $m[1] . $m[2] );
		}
		return mb_strtoupper( mb_substr( (string) $label, 0, 2 ) );
	}

	/**
	 * Escolha de modelo: fornecedores pré-configurados + ligação personalizada.
	 *
	 * @param string $mode    «link» (cada cartão é um link) ou «radio» (assistente).
	 * @param string $current Modelo selecionado (modo «radio»).
	 * @param string $name    Nome do campo (modo «radio»).
	 */
	public static function picker( $mode = 'link', $current = '', $name = 'w[preset]' ) {
		$groups = self::grouped();
		$titles = array(
			'supplier' => array( __( 'Pre-configured suppliers', 'ship-sheep-supplier-feed-sync' ), __( 'Format and columns already set. You only need the link or key the supplier gives you.', 'ship-sheep-supplier-feed-sync' ) ),
			'generic'  => array( __( 'Custom connection', 'ship-sheep-supplier-feed-sync' ), __( 'For any other supplier. Test the connection and choose the columns on a guided screen.', 'ship-sheep-supplier-feed-sync' ) ),
		);
		$h = '';
		foreach ( $groups as $g => $items ) {
			if ( ! $items ) {
				continue;
			}
			$h .= '<section class="dropsheep-pick-group"><header><h3>' . esc_html( $titles[ $g ][0] ) . '</h3><p>' . esc_html( $titles[ $g ][1] ) . '</p></header>';
			$h .= '<div class="dropsheep-presets ' . ( 'generic' === $g ? 'is-generic' : '' ) . '">';
			$pro_open = false;
			foreach ( $items as $slug => $p ) {
				// Os do Dropsheep Pro ficam num bloco à parte.
				if ( $p['pro'] && ! $pro_open ) {
					$pro_open = true;
					$h       .= '</div><h4 class="dropsheep-soon-h">' . esc_html__( 'In the Pro version', 'ship-sheep-supplier-feed-sync' ) . '</h4><div class="dropsheep-presets is-soon-list">';
				}
				$badge = 'generic' === $g
					? '<span class="dropsheep-preset-ico dashicons dashicons-' . esc_attr( $p['icon'] ? $p['icon'] : 'media-default' ) . '" aria-hidden="true"></span>'
					: '<span class="dropsheep-preset-mono" style="color:' . esc_attr( $p['color'] ) . '" aria-hidden="true">' . esc_html( self::initials( $p['label'] ) ) . '</span>';
				$tags  = '<span class="dropsheep-tag-fmt">' . esc_html( $p['format'] ) . '</span>' . ( $p['pro'] ? Ship_Sheep_Admin::pro_badge() : '' );
				$body  = $badge . '<span class="dropsheep-preset-txt"><span class="dropsheep-preset-name"><strong>' . esc_html( $p['label'] ) . '</strong>' . $tags . '</span><span class="dropsheep-preset-line">' . esc_html( $p['tagline'] ? $p['tagline'] : $p['help'] ) . '</span></span>';
				if ( $p['pro'] ) {
					$h .= '<a class="dropsheep-preset is-soon is-pro" href="' . esc_url( Ship_Sheep_Admin::url( 'pro' ) ) . '" target="_blank" title="' . esc_attr__( 'Available in the Pro version', 'ship-sheep-supplier-feed-sync' ) . '">' . $body . '</a>';
				} elseif ( 'radio' === $mode ) {
					$h .= '<label class="dropsheep-preset"><input type="radio" class="screen-reader-text" name="' . esc_attr( $name ) . '" value="' . esc_attr( $slug ) . '" data-name="' . esc_attr( self::default_name( $slug ) ) . '"' . checked( $current, $slug, false ) . '>' . $body . '<span class="dropsheep-preset-check dashicons dashicons-yes" aria-hidden="true"></span></label>';
				} else {
					$h .= '<a class="dropsheep-preset" href="' . esc_url( Ship_Sheep_Admin_Suppliers::edit_url( 0, array( 'preset' => $slug ) ) ) . '">' . $body . '<span class="dropsheep-preset-go dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span></a>';
				}
			}
			$h .= '</div></section>';
		}
		return $h;
	}

	private static function generic( $source ) {
		return array(
			'lang'  => '',
			'feeds' => array(
				'products' => array(
					'enabled' => 1,
					'source'  => $source,
				),
			),
		);
	}

	/**
	 * vidaXL: CSV de dropshipping por país (o link chega por email depois de ativar a conta).
	 * Categoria em caminho de texto («Casa > Cozinha»), imagens em 12 colunas.
	 */
	private static function vidaxl() {
		$imgs = array();
		for ( $i = 1; $i <= 12; $i++ ) {
			$imgs[] = 'Image ' . $i;
		}
		return array(
			'name'           => 'vidaXL',
			'lang'           => '',
			'match_mode'     => 'ref',
			'rrp_tax'        => 1,
			'tax_default'    => 23,
			'min_products'   => 100,
			'cat_mode'       => 'names',
			'cat_path_sep'   => '>',
			'sku_prefix'     => 'VXL-',
			'feeds'          => array(
				'products' => array(
					'enabled'       => 1,
					'source'        => 'csv',
					'csv_delimiter' => 'auto',
					'encoding'      => 'auto',
					'map'           => array(
						'id'          => 'SKU',
						'ref'         => 'SKU',
						'ean'         => 'EAN',
						'name'        => 'Title',
						'description' => 'HTML_description',
						'brand'       => 'Brand',
						'cost'        => 'B2B price',
						'rrp'         => 'Webshop price',
						'stock'       => __( 'Stock', 'ship-sheep-supplier-feed-sync' ),
						'weight'      => 'Weight',
						'categories'  => 'Category',
						'images'      => implode( ' + ', $imgs ),
					),
					'sep'           => array(
						'images'     => '|',
						'categories' => '|',
					),
				),
			),
		);
	}

	/**
	 * Feed Google Shopping (RSS 2.0 ou Atom): um <item> por produto, campos g:*.
	 * O leitor de XML retira os prefixos, por isso «g:price» lê-se como «price».
	 */
	private static function google() {
		return array(
			'lang'         => '',
			'match_mode'   => 'ref',
			'rrp_tax'      => 1,
			'tax_default'  => 23,
			'cat_mode'     => 'names',
			'cat_path_sep' => '>',
			'feeds'        => array(
				'products' => array(
					'enabled'  => 1,
					'source'   => 'xml',
					'xml_item' => 'item',
					'map'      => array(
						'id'            => 'id',
						'ref'           => 'mpn',
						'ean'           => 'gtin',
						'name'          => 'title',
						'description'   => 'description',
						'brand'         => 'brand',
						'cost'          => 'price',
						'rrp'           => 'price',
						'stock'         => 'availability',
						'categories'    => 'product_type',
						'images'        => 'image_link | additional_image_link',
					),
					'sep'      => array(
						'images'     => ',',
						'categories' => '|',
					),
				),
			),
		);
	}
}
