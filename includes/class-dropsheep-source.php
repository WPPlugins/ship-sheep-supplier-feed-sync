<?php
/**
 * Leitura das fontes dos fornecedores: ficheiros CSV e XML, e APIs JSON (com paginação e autenticação).
 *
 * O resultado é sempre uma sequência de registos «em bruto», um por produto/linha:
 *  - CSV:  array [nome da coluna em minúsculas => valor];
 *  - XML:  SimpleXMLElement do elemento do produto;
 *  - JSON: array associativo do produto.
 * O Ship_Sheep_Mapper transforma cada registo nos campos normalizados do plugin.
 */

defined( 'ABSPATH' ) || exit;

final class Ship_Sheep_Source {

	const UA = 'Ship Sheep/%s; %s';

	/* ------------------------------------------------------------------ */
	/* Download                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Aplica a autenticação configurada ao URL e aos cabeçalhos.
	 *
	 * @return array [url, headers]
	 */
	public static function auth( $url, array $auth ) {
		$headers = array();
		switch ( $auth['type'] ?? 'none' ) {
			case 'basic':
				$headers['Authorization'] = 'Basic ' . base64_encode( (string) $auth['user'] . ':' . (string) $auth['pass'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic auth / SVG data URI.
				break;
			case 'bearer':
				$headers['Authorization'] = 'Bearer ' . (string) $auth['value'];
				break;
			case 'header':
				if ( '' !== trim( (string) $auth['name'] ) ) {
					$headers[ trim( (string) $auth['name'] ) ] = (string) $auth['value'];
				}
				break;
			case 'query':
				if ( '' !== trim( (string) $auth['name'] ) ) {
					$url = add_query_arg( rawurlencode( trim( (string) $auth['name'] ) ), rawurlencode( (string) $auth['value'] ), $url );
				}
				break;
		}
		return array( $url, $headers );
	}

	private static function request_args( array $headers, $file = null ) {
		$args = array(
			'timeout'     => 180,
			'redirection' => 5,
			'headers'     => array_merge( array( 'Accept' => '*/*' ), $headers ),
			'user-agent'  => sprintf( self::UA, SHIP_SHEEP_VERSION, home_url() ),
		);
		if ( $file ) {
			$args['stream']   = true;
			$args['filename'] = $file;
		}
		return $args;
	}

	/**
	 * Nome do ficheiro local de um feed.
	 */
	public static function file( $sid, $feed, $ext = null ) {
		$ext = $ext ? $ext : 'raw';
		return Ship_Sheep_Plugin::ensure_dir() . '/feed-s' . (int) $sid . '-' . sanitize_key( $feed ) . '.' . $ext;
	}

	/**
	 * Descarrega um feed para a pasta protegida.
	 *
	 * @param array  $cfg  Configuração do feed.
	 * @param int    $sid  ID do fornecedor.
	 * @param string $feed products | stock | categories.
	 * @param int    $max_pages Limite de páginas (APIs), útil nos testes.
	 * @return string|WP_Error Caminho do ficheiro.
	 */
	public static function download( array $cfg, $sid, $feed, $max_pages = 0 ) {
		$url = trim( (string) $cfg['url'] );
		if ( '' === $url ) {
			return new WP_Error( 'dropsheep_no_url', __( 'The URL is not set up.', 'ship-sheep-supplier-feed-sync' ) );
		}
		list( $url, $headers ) = self::auth( $url, (array) $cfg['auth'] );
		$final = self::file( $sid, $feed );
		$tmp   = $final . '.tmp';
		$res   = wp_remote_get( $url, self::request_args( $headers, $tmp ) );
		if ( is_wp_error( $res ) ) {
			wp_delete_file( $tmp );
			return new WP_Error( 'dropsheep_http', __( 'No connection to the supplier: ', 'ship-sheep-supplier-feed-sync' ) . $res->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( 200 !== $code ) {
			wp_delete_file( $tmp );
			return new WP_Error( 'dropsheep_http', self::http_message( $code ) );
		}
		clearstatcache();
		if ( ! file_exists( $tmp ) || filesize( $tmp ) < 16 ) {
			wp_delete_file( $tmp );
			return new WP_Error( 'dropsheep_empty', __( 'The downloaded file is empty.', 'ship-sheep-supplier-feed-sync' ) );
		}
		if ( ! self::fs()->move( $tmp, $final, true ) ) {
			wp_delete_file( $tmp );
			return new WP_Error( 'dropsheep_move', __( 'Could not save the downloaded file.', 'ship-sheep-supplier-feed-sync' ) );
		}
		return $final;
	}

	/**
	 * Acesso direto ao disco (pasta do plugin em uploads), pela API de ficheiros do WordPress.
	 *
	 * @return WP_Filesystem_Direct
	 */
	private static function fs() {
		return Ship_Sheep_Plugin::fs();
	}

	public static function http_message( $code ) {
		$map = array(
			400 => __( 'bad request', 'ship-sheep-supplier-feed-sync' ),
			401 => __( 'access denied: check the authentication', 'ship-sheep-supplier-feed-sync' ),
			403 => __( 'access forbidden: check the key or username', 'ship-sheep-supplier-feed-sync' ),
			404 => __( 'the address does not exist', 'ship-sheep-supplier-feed-sync' ),
			429 => __( 'too many requests in a row', 'ship-sheep-supplier-feed-sync' ),
			500 => __( 'supplier internal error', 'ship-sheep-supplier-feed-sync' ),
			502 => __( 'the supplier\'s server did not respond', 'ship-sheep-supplier-feed-sync' ),
			503 => __( 'service temporarily unavailable', 'ship-sheep-supplier-feed-sync' ),
		);
		return sprintf( /* translators: %1$d: number, %2$s: value */ __( 'The supplier responded HTTP %1$d (%2$s).', 'ship-sheep-supplier-feed-sync' ), $code, $map[ $code ] ?? __( 'error', 'ship-sheep-supplier-feed-sync' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Leitura                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * Percorre os registos do ficheiro descarregado.
	 *
	 * @param array  $cfg  Configuração do feed.
	 * @param string $file Caminho do ficheiro.
	 * @return Generator|WP_Error
	 */
	public static function records( array $cfg, $file ) {
		if ( ! file_exists( $file ) ) {
			return new WP_Error( 'dropsheep_nofile', __( 'The feed file has not been downloaded yet.', 'ship-sheep-supplier-feed-sync' ) );
		}
		switch ( $cfg['source'] ) {
			case 'xml':
				if ( ! class_exists( 'XMLReader' ) ) {
					return new WP_Error( 'dropsheep_xml', __( 'The server\'s PHP does not have the XMLReader extension.', 'ship-sheep-supplier-feed-sync' ) );
				}
				$item = trim( (string) $cfg['xml_item'] );
				if ( '' === $item ) {
					$item = self::xml_detect_item( $file );
				}
				if ( '' === $item ) {
					return new WP_Error( 'dropsheep_xml', __( 'Could not identify each product\'s element in the XML. Set it in the feed settings.', 'ship-sheep-supplier-feed-sync' ) );
				}
				return self::xml_records( $file, $item );
			default:
				$h = fopen( $file, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- reads a large feed line by line.
				if ( ! $h ) {
					return new WP_Error( 'dropsheep_open', __( 'Could not open the feed file.', 'ship-sheep-supplier-feed-sync' ) );
				}
				$delim = self::csv_delimiter( $cfg, $h );
				$enc   = (string) $cfg['encoding'];
				$encl  = '' !== (string) $cfg['csv_enclosure'] ? substr( (string) $cfg['csv_enclosure'], 0, 1 ) : '"';
				$head  = fgetcsv( $h, 0, $delim, $encl, '' );
				if ( ! $head ) {
					fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- reads a large feed line by line.
					return new WP_Error( 'dropsheep_header', __( 'The CSV file has no header.', 'ship-sheep-supplier-feed-sync' ) );
				}
				$cols = array();
				foreach ( $head as $i => $name ) {
					$name       = preg_replace( '/^\xEF\xBB\xBF/', '', (string) $name );
					$cols[ $i ] = mb_strtolower( trim( self::to_utf8( $name, $enc ) ) );
				}
				return self::csv_records( $h, $cols, $delim, $encl, $enc );
		}
	}

	private static function csv_records( $h, array $cols, $delim, $encl, $enc ) {
		while ( false !== ( $r = fgetcsv( $h, 0, $delim, $encl, '' ) ) ) {
			if ( array( null ) === $r ) {
				continue; // Linha vazia.
			}
			$row = array();
			foreach ( $cols as $i => $name ) {
				$row[ $name ] = isset( $r[ $i ] ) ? self::to_utf8( (string) $r[ $i ], $enc ) : '';
			}
			yield $row;
		}
		fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- reads a large feed line by line.
	}

	private static function xml_records( $file, $item ) {
		$r = new XMLReader();
		if ( ! $r->open( $file, null, LIBXML_NONET | LIBXML_NOCDATA | LIBXML_COMPACT | LIBXML_PARSEHUGE ) ) {
			return;
		}
		$prev = libxml_use_internal_errors( true );
		$ok = $r->read();
		while ( $ok ) {
			if ( XMLReader::ELEMENT === $r->nodeType && $r->localName === $item ) {
				$xml = $r->readOuterXml();
				// Os prefixos de namespace atrapalham os caminhos: retiram-se.
				$xml  = preg_replace( '/(<\/?)[a-zA-Z0-9_-]+:/', '$1', $xml );
				$xml  = preg_replace( '/\sxmlns(:[a-zA-Z0-9_-]+)?="[^"]*"/', '', $xml );
				$node = simplexml_load_string( $xml, 'SimpleXMLElement', LIBXML_NOCDATA | LIBXML_NONET );
				if ( $node ) {
					yield $node;
				}
				$ok = $r->next(); // Salta para o elemento seguinte, sem entrar neste.
				continue;
			}
			$ok = $r->read();
		}
		$r->close();
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
	}

	/**
	 * Separador do CSV: o configurado ou o mais frequente na primeira linha.
	 */
	private static function csv_delimiter( array $cfg, $h ) {
		$d = (string) $cfg['csv_delimiter'];
		if ( '\t' === $d || 'tab' === $d ) {
			return "\t";
		}
		if ( '' !== $d && 'auto' !== $d ) {
			return substr( $d, 0, 1 );
		}
		$line = (string) fgets( $h );
		rewind( $h );
		$best = ';';
		$max  = -1;
		foreach ( array( ';', ',', "\t", '|' ) as $c ) {
			$n = substr_count( $line, $c );
			if ( $n > $max ) {
				$max  = $n;
				$best = $c;
			}
		}
		return $best;
	}

	/**
	 * Converte para UTF-8 de acordo com a codificação configurada (auto = deteta pelo próprio texto).
	 */
	public static function to_utf8( $s, $enc = 'auto' ) {
		$s = (string) $s;
		if ( '' === $s ) {
			return $s;
		}
		if ( 'UTF-8' === $enc ) {
			return $s;
		}
		if ( 'auto' === $enc || '' === $enc ) {
			if ( ! function_exists( 'mb_check_encoding' ) || mb_check_encoding( $s, 'UTF-8' ) ) {
				return $s;
			}
			$enc = 'Windows-1252';
		}
		if ( function_exists( 'mb_convert_encoding' ) ) {
			$out = @mb_convert_encoding( $s, 'UTF-8', $enc ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- invalid input from the feed is handled below.
			return false === $out ? $s : $out;
		}
		return $s;
	}

	/**
	 * Elemento mais frequente no segundo nível do XML (o «produto»).
	 */
	public static function xml_detect_item( $file ) {
		if ( ! class_exists( 'XMLReader' ) ) {
			return '';
		}
		$r = new XMLReader();
		if ( ! $r->open( $file, null, LIBXML_NONET ) ) {
			return '';
		}
		$prev  = libxml_use_internal_errors( true );
		$count = array(); // [profundidade => [nome => n]].
		$seen  = 0;
		while ( $r->read() && $seen < 3000 ) {
			if ( XMLReader::ELEMENT === $r->nodeType && $r->depth >= 1 && $r->depth <= 3 ) {
				$count[ $r->depth ][ $r->localName ] = ( $count[ $r->depth ][ $r->localName ] ?? 0 ) + 1;
				++$seen;
			}
		}
		$r->close();
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		// O elemento repetido menos profundo: <products><product>… ou <catalog><products><product>…
		ksort( $count );
		foreach ( $count as $names ) {
			arsort( $names );
			if ( reset( $names ) > 1 ) {
				return (string) key( $names );
			}
		}
		return '';
	}

	/* ------------------------------------------------------------------ */
	/* Teste (ecrã do fornecedor)                                          */
	/* ------------------------------------------------------------------ */

	/**
	 * Descarrega o feed e devolve os campos disponíveis e alguns registos, para o mapeamento.
	 *
	 * @return array|WP_Error ['columns' => [caminho => exemplo], 'records' => [...], 'count' => n, 'item' => elemento XML]
	 */
	public static function inspect( array $cfg, $sid, $feed, $sample = 5 ) {
		$file = self::download( $cfg, $sid, $feed . '-test', 2 );
		if ( is_wp_error( $file ) ) {
			return $file;
		}
		if ( 'xml' === $cfg['source'] && '' === trim( (string) $cfg['xml_item'] ) ) {
			$cfg['xml_item'] = self::xml_detect_item( $file );
		}
		$gen = self::records( $cfg, $file );
		if ( is_wp_error( $gen ) ) {
			wp_delete_file( $file );
			return $gen;
		}
		$cols  = array();
		$raw   = array();
		$count = 0;
		foreach ( $gen as $rec ) {
			if ( $count < 50 ) {
				foreach ( self::paths( $rec, $cfg['source'] ) as $path => $example ) {
					if ( ! isset( $cols[ $path ] ) || '' === $cols[ $path ] ) {
						$cols[ $path ] = $example;
					}
				}
			}
			if ( $count < $sample ) {
				$raw[] = $rec;
			}
			++$count;
			if ( $count >= 20000 ) {
				break; // Chega para contar.
			}
		}
		wp_delete_file( $file );
		return array(
			'columns' => $cols,
			'records' => $raw,
			'count'   => $count,
			'item'    => 'xml' === $cfg['source'] ? $cfg['xml_item'] : '',
			'more'    => $count >= 20000,
		);
	}

	/**
	 * Caminhos disponíveis num registo, com um valor de exemplo.
	 */
	public static function paths( $rec, $source ) {
		$out = array();
		if ( $rec instanceof SimpleXMLElement ) {
			foreach ( $rec->attributes() as $k => $v ) {
				$out[ '@' . $k ] = mb_substr( (string) $v, 0, 60 );
			}
			foreach ( $rec->children() as $name => $child ) {
				if ( $child->count() ) {
					foreach ( $child->children() as $sub => $leaf ) {
						$out[ $name . '/' . $sub ] = $out[ $name . '/' . $sub ] ?? mb_substr( trim( (string) $leaf ), 0, 60 );
						foreach ( $leaf->attributes() as $k => $v ) {
							$out[ $name . '/' . $sub . '/@' . $k ] = mb_substr( (string) $v, 0, 60 );
						}
					}
				} else {
					$out[ $name ] = $out[ $name ] ?? mb_substr( trim( (string) $child ), 0, 60 );
				}
				foreach ( $child->attributes() as $k => $v ) {
					$out[ $name . '/@' . $k ] = mb_substr( (string) $v, 0, 60 );
				}
			}
			return $out;
		}
		foreach ( (array) $rec as $k => $v ) {
			$out[ $k ] = mb_substr( wp_strip_all_tags( (string) $v ), 0, 60 );
		}
		return $out;
	}
}
