<?php
/**
 * Modul: Sklad z Eurofaktury – dva sklady pro různé zboží.
 *
 * Oficiální plugin Eurofaktura.cz umí brát stav jen z jednoho skladu (nebo součet).
 * Tento modul čte stav po skladech přes API (WarehouseGetArticleStockQuantity)
 * a každému produktu zapíše množství JEN z jeho skladu:
 *
 *   - lihoviny (kategorie v nastavení, např. Brandy a čača) → sklad lihovin (DS Kladno),
 *   - vše ostatní → hlavní sklad (Flash Services),
 *   - u produktu lze zdroj přepsat ručně (Zásoby → „Sklad v Eurofaktuře“).
 *
 * Párování: SKU produktu / varianty = kód artiklu v Eurofaktuře.
 * Produkt, jehož SKU Eurofaktura nezná, se nemění.
 *
 * Bezpečnost: při chybě API nebo neznámém kódu skladu se nic nezapisuje
 * (nikdy se omylem nevynuluje celý sortiment).
 */

defined( 'ABSPATH' ) || exit;

class ZG_B2B_Stock_Sync {

	const HOOK      = 'zg_b2b_stock_sync';
	const META      = '_zg_stk_source';
	const LAST      = 'zg_b2b_stk_last';
	const PREVIEW   = 'zg_b2b_stk_preview';
	const LOG       = 'zg-b2b-sklad';

	/** Probíhá zápis modulem (pro rozlišení od jiných změn skladu). */
	public static $writing = false;

	public static function defaults() {
		return array(
			'stk_module'     => 'no',
			'stk_wh_spirits' => array(),
			'stk_wh_main'    => array(),
			'stk_categories' => array(),
			'stk_qty_type'   => 'available',
			'stk_interval'   => '10',
			'stk_manage'     => 'yes',
			'stk_bo_main'    => 'no',
			'stk_only_instock' => 'yes',
			'stk_bo_spirits' => 'no',
			'stk_bo_text'    => 'Zboží je na cestě – objednávku přijmeme. Jakmile bude skladem, dáme vám vědět, kdy ho odešleme.',
			'stk_bo_text_en' => 'This item is on its way – you can still order it. We will let you know as soon as it is in stock and when we will ship it.',
			'stk_bo_label'    => 'Na cestě',
			'stk_show_qty'    => 'yes',
			'stk_qty_text'    => 'Skladem %d ks',
			'stk_qty_text_en' => 'In stock: %d pcs',
			'stk_bo_label_en' => 'On its way',
		);
	}

	public static function enabled() {
		return 'yes' === zg_b2b_opt( 'stk_module' ) && ! ( defined( 'ZG_B2B_STK_DISABLE' ) && ZG_B2B_STK_DISABLE ) && ZG_B2B_EF_Client::configured();
	}

	public static function init() {
		add_action( self::HOOK, array( __CLASS__, 'cron' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ), 25 );
		add_action( 'init', array( __CLASS__, 'migrate' ), 24 );

		// Na webu jen zboží skladem (bez předobjednávek a vyprodaného).
		add_action( 'pre_get_posts', array( __CLASS__, 'only_instock_query' ), 50 );
		add_filter( 'woocommerce_is_purchasable', array( __CLASS__, 'only_instock_purchasable' ), 50, 2 );
		add_filter( 'woocommerce_variation_is_purchasable', array( __CLASS__, 'only_instock_purchasable' ), 50, 2 );
		add_action( 'admin_post_zg_b2b_stk', array( __CLASS__, 'admin_action' ) );

		// Objednávka nad stav skladu (zboží na cestě) – texty pro zákazníka.
		add_filter( 'woocommerce_get_availability_text', array( __CLASS__, 'availability_text' ), 99, 2 );
		add_filter( 'woocommerce_product_is_in_stock', array( __CLASS__, 'main_in_stock' ), 999, 2 );
		add_filter( 'woocommerce_cart_item_backorder_notification', array( __CLASS__, 'cart_item_notice' ), 20, 2 );
		add_filter( 'woocommerce_backordered_item_meta_name', array( __CLASS__, 'order_meta_name' ), 20 );
		add_action( 'woocommerce_add_to_cart', array( __CLASS__, 'add_to_cart_notice' ), 20, 4 );
		add_action( 'woocommerce_before_cart', array( __CLASS__, 'cart_summary_notice' ), 5 );
		add_action( 'woocommerce_before_checkout_form', array( __CLASS__, 'cart_summary_notice' ), 5 );

		// Ruční volba skladu u produktu a varianty.
		add_action( 'woocommerce_product_options_stock_status', array( __CLASS__, 'product_field' ) );
		add_action( 'woocommerce_admin_process_product_object', array( __CLASS__, 'product_save' ) );
		add_action( 'woocommerce_variation_options_inventory', array( __CLASS__, 'variation_field' ), 10, 3 );
		add_action( 'woocommerce_admin_process_variation_object', array( __CLASS__, 'variation_save' ), 10, 2 );
	}

	/* ---------------------------------------------------------------------
	 * Plánování
	 * ------------------------------------------------------------------- */

	private static function interval() {
		$m = (int) zg_b2b_opt( 'stk_interval' );
		return in_array( $m, array( 5, 10, 15, 30, 60 ), true ) ? $m * MINUTE_IN_SECONDS : 10 * MINUTE_IN_SECONDS;
	}

	/**
	 * 1.35.0: objednávka nad stav (předobjednávka) vypnuta i u Flash Services –
	 * na webu jen zboží skladem. Jednorázově přepne uložené nastavení a hned spustí synchronizaci,
	 * která produktům vrátí „Nepovolit objednávky do vyprodání“.
	 */
	public static function migrate() {
		if ( ! get_option( 'zg_b2b_stk_mig_136' ) && function_exists( 'wc_get_product' ) ) {
			update_option( 'zg_b2b_stk_mig_136', 1, false );
			self::clear_backorders();
		}
		if ( get_option( 'zg_b2b_stk_mig_135' ) ) {
			return;
		}
		update_option( 'zg_b2b_stk_mig_135', 1, false );
		$s = get_option( 'zg_b2b_settings', array() );
		if ( is_array( $s ) && isset( $s['stk_bo_main'] ) && 'no' !== $s['stk_bo_main'] ) {
			$s['stk_bo_main'] = 'no';
			remove_all_filters( 'sanitize_option_zg_b2b_settings' ); // jen tato jednorázová změna, bez přepočtu celého formuláře
			update_option( 'zg_b2b_settings', $s );
			if ( self::enabled() && function_exists( 'as_enqueue_async_action' ) ) {
				as_enqueue_async_action( self::HOOK, array(), 'zg-b2b' );
			}
		}
	}

	private static function only_instock() {
		return 'yes' === zg_b2b_opt( 'stk_only_instock' );
	}

	/** Výpisy, vyhledávání, smyčky Bricks, související produkty… jen se stavem „Skladem“. */
	public static function only_instock_query( $q ) {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return;
		}
		if ( ! self::only_instock() || $q->get( 'zg_b2b_all_stock' ) || $q->is_singular() || ! empty( $q->get( 'p' ) ) ) {
			return;
		}
		$pt = (array) $q->get( 'post_type' );
		$is_products = in_array( 'product', $pt, true ) || $q->is_post_type_archive( 'product' ) || $q->is_tax( get_object_taxonomies( 'product' ) );
		if ( ! $is_products || in_array( 'product_variation', $pt, true ) ) {
			return;
		}
		$mq   = (array) $q->get( 'meta_query' );
		$mq[] = array( 'key' => '_stock_status', 'value' => 'instock' );
		$q->set( 'meta_query', $mq );
	}

	/** Předobjednávku ani vyprodané zboží nelze vložit do košíku (ani přes přímý odkaz). */
	public static function only_instock_purchasable( $ok, $product ) {
		if ( $ok && self::only_instock() && $product instanceof WC_Product && ! $product->is_type( 'variable' ) && 'instock' !== $product->get_stock_status() ) {
			return false;
		}
		return $ok;
	}

	/**
	 * Zrušit předobjednávky: všem produktům a variantám vypnout „objednávky do vyprodání“;
	 * produkty bez správy skladu se stavem „Na objednávku“ → „Není skladem“.
	 *
	 * @return int Počet upravených produktů.
	 */
	public static function clear_backorders() {
		global $wpdb;
		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			"SELECT DISTINCT p.ID FROM {$wpdb->posts} p
			 JOIN {$wpdb->postmeta} m ON m.post_id = p.ID
			 WHERE p.post_type IN ('product','product_variation') AND p.post_status NOT IN ('trash','auto-draft')
			   AND ( ( m.meta_key = '_backorders' AND m.meta_value <> 'no' ) OR ( m.meta_key = '_stock_status' AND m.meta_value = 'onbackorder' ) )"
		);
		$n = 0;
		foreach ( $ids as $id ) {
			$p = wc_get_product( (int) $id );
			if ( ! $p || $p->is_type( 'variable' ) ) {
				continue;
			}
			$p->set_backorders( 'no' );
			if ( ! $p->managing_stock() && 'onbackorder' === $p->get_stock_status() ) {
				$p->set_stock_status( 'outofstock' );
			}
			$p->save();
			++$n;
		}
		if ( $n ) {
			self::log( 'Zrušeny předobjednávky: ' . $n . ' produktů/variant.' );
		}
		return $n;
	}

	public static function schedule() {
		if ( ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}
		$next = as_next_scheduled_action( self::HOOK, array(), 'zg-b2b' );
		if ( ! self::enabled() ) {
			if ( $next ) {
				as_unschedule_all_actions( self::HOOK, array(), 'zg-b2b' );
			}
			return;
		}
		// Změna intervalu → přeplánovat.
		if ( $next && (int) get_option( 'zg_b2b_stk_interval_set' ) !== self::interval() ) {
			as_unschedule_all_actions( self::HOOK, array(), 'zg-b2b' );
			$next = false;
		}
		if ( ! $next ) {
			as_schedule_recurring_action( time() + 60, self::interval(), self::HOOK, array(), 'zg-b2b' );
			update_option( 'zg_b2b_stk_interval_set', self::interval(), false );
		}
	}

	public static function cron() {
		if ( self::enabled() ) {
			self::run( false );
		}
	}

	/* ---------------------------------------------------------------------
	 * Načtení stavu z Eurofaktury
	 * ------------------------------------------------------------------- */

	private static function num( $v ) {
		if ( is_int( $v ) || is_float( $v ) ) {
			return (float) $v;
		}
		return (float) str_replace( array( ' ', ',' ), array( '', '.' ), (string) $v );
	}

	/** Klíč bez prefixů XML→JSON převodu (@productCode, _productCode) v malých písmenech. */
	private static function norm( $k ) {
		return strtolower( ltrim( (string) $k, '@_-$' ) );
	}

	/** Záznam zploštěný: atributy z „@attributes“ / „attributes“ vytaženy na první úroveň. */
	private static function flat( array $row ) {
		$out = array();
		foreach ( $row as $k => $v ) {
			if ( is_array( $v ) && in_array( self::norm( $k ), array( 'attributes', 'attr' ), true ) ) {
				foreach ( $v as $ak => $av ) {
					if ( is_scalar( $av ) ) {
						$out[ self::norm( $ak ) ] = $av;
					}
				}
			} elseif ( is_scalar( $v ) ) {
				$out[ self::norm( $k ) ] = $v;
			}
		}
		return $out;
	}

	/** Hodnota klíče záznamu (bez ohledu na velikost písmen a prefixy, první z možných názvů). */
	private static function field( array $row, array $keys ) {
		$flat = self::flat( $row );
		foreach ( $keys as $k ) {
			$k = strtolower( $k );
			if ( isset( $flat[ $k ] ) && '' !== (string) $flat[ $k ] ) {
				return $flat[ $k ];
			}
		}
		return null;
	}

	/** Všechny záznamy s kódem artiklu kdekoli v odpovědi (list, jediný objekt, XML atributy). */
	private static function collect( $data, array &$out ) {
		if ( ! is_array( $data ) ) {
			return;
		}
		if ( null !== self::field( $data, array( 'productCode' ) ) ) {
			$out[] = $data;
			return;
		}
		foreach ( $data as $v ) {
			self::collect( $v, $out );
		}
	}

	private static function rows( $res ) {
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$list = array();
		self::collect( $res, $list );
		if ( ! $list ) {
			$raw = (string) wp_json_encode( $res );
			self::log( 'Odpověď bez artiklů (productCode): ' . ( strlen( $raw ) > 1500 ? substr( $raw, 0, 1500 ) . '…' : $raw ), 'warning' );
			update_option( 'zg_b2b_stk_raw', substr( $raw, 0, 3000 ), false );
		} else {
			delete_option( 'zg_b2b_stk_raw' );
		}
		return $list;
	}

	/**
	 * @return array|WP_Error [ 'known' => [sku => name], 'qty' => [sku => [wh => qty]], 'warehouses' => [wh => count] ]
	 */
	public static function fetch() {
		// 1) Všechny skladově vedené artikly (i s nulovým stavem) → které SKU Eurofaktura zná.
		$all = self::rows( ZG_B2B_EF_Client::call( 'WarehouseGetArticleStockQuantity', array(
			'queryType'                => 'cumulativeForAllWarehouses',
			'allStockTrackingProducts' => 'true',
		), 60 ) );
		if ( is_wp_error( $all ) ) {
			return $all;
		}
		$known = array();
		foreach ( $all as $r ) {
			$code = self::field( $r, array( 'productCode', 'code' ) );
			if ( null !== $code ) {
				$known[ (string) $code ] = (string) self::field( $r, array( 'productDescription', 'description', 'name' ) );
			}
		}
		$full = (bool) $known; // seznam všech skladových artiklů (i s nulou) k dispozici

		// 2) Stav po skladech (nenulové).
		$type = 'onstock' === zg_b2b_opt( 'stk_qty_type' ) ? 'perWarehouse' : 'perWarehouseAvailableStock';
		$per  = self::rows( ZG_B2B_EF_Client::call( 'WarehouseGetArticleStockQuantity', array( 'queryType' => $type ), 60 ) );
		if ( is_wp_error( $per ) ) {
			return $per;
		}
		$qty = array();
		$wh  = array();
		foreach ( $per as $r ) {
			$code = self::field( $r, array( 'productCode', 'code' ) );
			$w    = self::field( $r, array( 'warehouse', 'warehouseCode', 'warehouseName' ) );
			$q    = self::field( $r, array( 'quantityAvailable', 'availableQuantity', 'availableStock', 'quantityOnStock', 'quantity' ) );
			if ( null === $code || null === $w || null === $q ) {
				continue;
			}
			$code = (string) $code;
			$w    = (string) $w;
			$qty[ $code ][ $w ] = ( isset( $qty[ $code ][ $w ] ) ? $qty[ $code ][ $w ] : 0 ) + self::num( $q );
			$wh[ $w ]           = ( isset( $wh[ $w ] ) ? $wh[ $w ] : 0 ) + 1;
			if ( ! isset( $known[ $code ] ) ) {
				$known[ $code ] = (string) self::field( $r, array( 'productDescription', 'description', 'name' ) );
			}
		}
		if ( ! $known ) {
			return new WP_Error( 'zg_stk_empty', 'Eurofaktura nevrátila žádné skladové artikly – nic se nemění. Odpověď API je níže / v logu zg-b2b-sklad.' );
		}
		if ( ! $full ) {
			self::log( 'Souhrnný seznam artiklů je prázdný – synchronizují se jen artikly se zásobou alespoň v jednom skladu.', 'warning' );
		}
		ksort( $wh );
		update_option( 'zg_b2b_stk_warehouses', array_keys( $wh ), false );
		return array( 'known' => $known, 'qty' => $qty, 'warehouses' => $wh, 'type' => $type, 'full' => $full );
	}

	/* ---------------------------------------------------------------------
	 * Produkty a zdroj skladu
	 * ------------------------------------------------------------------- */

	/** Produkty a varianty s SKU (jen originály ve výchozím jazyce – sklad překladů synchronizuje WCML). */
	private static function products() {
		global $wpdb;
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			"SELECT p.ID, p.post_type, p.post_parent, m.meta_value AS sku
			 FROM {$wpdb->posts} p
			 JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_sku' AND m.meta_value <> ''
			 WHERE p.post_type IN ('product','product_variation') AND p.post_status NOT IN ('trash','auto-draft')"
		);
		$out = array();
		foreach ( $rows as $r ) {
			$id = (int) $r->ID;
			if ( zg_b2b_original_id( $id, $r->post_type ) !== $id ) {
				continue;
			}
			$out[] = array( 'id' => $id, 'parent' => (int) $r->post_parent, 'sku' => trim( (string) $r->sku ) );
		}
		return $out;
	}

	private static function in_categories( $pid, array $cats ) {
		if ( ! $cats ) {
			return false;
		}
		$terms = wp_get_post_terms( $pid, 'product_cat', array( 'fields' => 'ids' ) );
		if ( is_wp_error( $terms ) ) {
			return false;
		}
		foreach ( $terms as $t ) {
			$t = zg_b2b_original_id( $t, 'product_cat' );
			if ( in_array( (int) $t, $cats, true ) ) {
				return true;
			}
			foreach ( get_ancestors( $t, 'product_cat' ) as $a ) {
				if ( in_array( (int) $a, $cats, true ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/** Kategorie lihovin modulu; nikdy neuložené → převzít z modulu S&V. */
	public static function categories() {
		$s = get_option( 'zg_b2b_settings', array() );
		if ( is_array( $s ) && array_key_exists( 'stk_categories', $s ) ) {
			return array_map( 'intval', (array) $s['stk_categories'] );
		}
		return array_map( 'intval', (array) zg_b2b_opt( 'sv_categories' ) );
	}

	/** Seznam kódů skladů z nastavení (pole, nebo starší text oddělený čárkou). */
	private static function codes( $v ) {
		$list = is_array( $v ) ? $v : explode( ',', (string) $v );
		return array_values( array_unique( array_filter( array_map( 'trim', array_map( 'strval', $list ) ), 'strlen' ) ) );
	}

	/** Sklady lihovin; nevyplněno → sklad S&V z modulu S&V STOCK. */
	public static function whs_spirits() {
		$w = self::codes( zg_b2b_opt( 'stk_wh_spirits' ) );
		return $w ? $w : self::codes( zg_b2b_opt( 'sv_ef_wh_value' ) );
	}

	/** Sklady hlavního sortimentu (bez skladů lihovin). */
	public static function whs_main() {
		return array_values( array_diff( self::codes( zg_b2b_opt( 'stk_wh_main' ) ), self::whs_spirits() ) );
	}

	private static function label( array $codes, $fallback ) {
		return $codes ? implode( ' + ', $codes ) : $fallback;
	}

	/** spirits | main | none */
	public static function source( $id, $parent = 0 ) {
		$m = (string) get_post_meta( $id, self::META, true );
		if ( '' === $m && $parent ) {
			$m = (string) get_post_meta( $parent, self::META, true );
		}
		if ( in_array( $m, array( 'spirits', 'main', 'none' ), true ) ) {
			return $m;
		}
		return self::in_categories( $parent ? $parent : $id, self::categories() ) ? 'spirits' : 'main';
	}

	/* ---------------------------------------------------------------------
	 * Synchronizace
	 * ------------------------------------------------------------------- */

	/**
	 * @param bool $dry Jen náhled (nic nezapisovat).
	 * @return array|WP_Error
	 */
	public static function run( $dry = false ) {
		if ( ! $dry && get_transient( 'zg_b2b_stk_running' ) ) {
			return new WP_Error( 'zg_stk_busy', 'Synchronizace skladu už běží.' );
		}
		$whs = array( 'spirits' => self::whs_spirits(), 'main' => self::whs_main() );
		if ( ! $dry && ( ! $whs['spirits'] || ! $whs['main'] ) ) {
			return self::finish( $dry, new WP_Error( 'zg_stk_cfg', 'Vyberte sklad lihovin i sklad pro ostatní zboží (Bombora → B2B Agent → Sklad).' ) );
		}
		if ( ! $dry ) {
			set_transient( 'zg_b2b_stk_running', 1, 5 * MINUTE_IN_SECONDS );
		}

		$data = self::fetch();
		if ( is_wp_error( $data ) ) {
			return self::finish( $dry, $data );
		}

		// Neznámý kód skladu (překlep) → produkty toho skladu nechat být, ne vynulovat.
		$valid = array();
		foreach ( $whs as $k => $list ) {
			$valid[ $k ] = (bool) array_intersect( $list, array_keys( $data['warehouses'] ) );
		}
		$sum = function ( array $q, array $list ) {
			return array_sum( array_intersect_key( $q, array_flip( $list ) ) );
		};

		$rows    = array();
		$changed = 0;
		$skipped = 0;
		$manage  = 'yes' === zg_b2b_opt( 'stk_manage' );
		if ( ! $dry ) {
			self::$writing = true;
		}
		foreach ( self::products() as $p ) {
			if ( ! isset( $data['known'][ $p['sku'] ] ) ) {
				continue; // Eurofaktura artikl nezná (sady, balíčky…)
			}
			$product = wc_get_product( $p['id'] );
			if ( ! $product || $product->is_type( array( 'variable', 'grouped', 'external', 'woosb', 'bundle' ) ) ) {
				continue;
			}
			$src = self::source( $p['id'], $p['parent'] );
			$q   = isset( $data['qty'][ $p['sku'] ] ) ? $data['qty'][ $p['sku'] ] : array();
			$row = array(
				'id'      => $p['id'],
				'sku'     => $p['sku'],
				'name'    => $product->get_name(),
				'src'     => $src,
				'spirits' => $sum( $q, $whs['spirits'] ),
				'main'    => $sum( $q, $whs['main'] ),
				'old'     => $product->managing_stock() ? (float) $product->get_stock_quantity() : null,
				'new'     => null,
				'bo'      => null,
				'note'    => '',
			);
			if ( 'none' === $src ) {
				$row['note'] = 'ručně: nesynchronizovat';
				$rows[]      = $row;
				continue;
			}
			if ( ! $valid[ $src ] ) {
				$row['note'] = ! $whs[ $src ] ? 'nevybraný sklad – beze změny' : 'sklad „' . implode( ', ', $whs[ $src ] ) . '“ v odpovědi Eurofaktury není – beze změny';
				$rows[]      = $row;
				++$skipped;
				continue;
			}
			$new        = (int) floor( max( 0, $row[ $src ] ) );
			$row['new'] = $new;
			$needs_mgmt = ! $product->managing_stock();
			if ( $needs_mgmt && ! $manage ) {
				$row['note'] = 'správa skladu vypnutá – beze změny';
				$row['new']  = null;
				$rows[]      = $row;
				continue;
			}
			$bo_want    = self::backorders_for( $src );
			$bo_change  = null !== $bo_want && $product->get_backorders() !== $bo_want;
			$row['bo']  = null !== $bo_want ? $bo_want : $product->get_backorders();
			if ( $needs_mgmt || $bo_change || null === $row['old'] || (int) $row['old'] !== $new ) {
				$notes = array();
				if ( $needs_mgmt ) {
					$notes[] = 'zapnout správu skladu';
				} elseif ( null === $row['old'] || (int) $row['old'] !== $new ) {
					$notes[] = 'změna';
				}
				if ( $bo_change ) {
					$notes[] = 'no' === $bo_want ? 'zakázat objednávku nad stav' : 'povolit objednávku nad stav';
				}
				$row['note'] = implode( ', ', $notes );
				if ( ! $dry ) {
					if ( $needs_mgmt || $bo_change ) {
						$product->set_manage_stock( true );
						$product->set_stock_quantity( $new );
						if ( $bo_change ) {
							$product->set_backorders( $bo_want );
						}
						$product->save();
					} else {
						wc_update_product_stock( $product, $new, 'set' );
					}
				}
				++$changed;
			}
			$rows[] = $row;
		}
		self::$writing = false;

		usort( $rows, function ( $a, $b ) {
			return strcmp( $a['src'] . $a['name'], $b['src'] . $b['name'] );
		} );
		$res = array(
			'time'       => time(),
			'dry'        => $dry,
			'type'       => $data['type'],
			'whs'        => $whs,
			'warehouses' => $data['warehouses'],
			'valid'      => $valid,
			'changed'    => $changed,
			'skipped'    => $skipped,
			'count'      => count( $rows ),
			'rows'       => $rows,
		);
		if ( ! $dry ) {
			$log = array();
			foreach ( $rows as $r ) {
				if ( self::is_change( $r['note'] ) ) {
					$log[] = $r['sku'] . ' ' . ( null === $r['old'] ? '–' : $r['old'] ) . '→' . $r['new'] . ' (' . implode( '+', $whs[ $r['src'] ] ) . ')';
				}
			}
			self::log( 'Synchronizace: ' . count( $rows ) . ' produktů, změněno ' . $changed . ( $skipped ? ', přeskočeno ' . $skipped : '' ) . ( $log ? ' – ' . implode( '; ', $log ) : '' ) );
		}
		return self::finish( $dry, $res );
	}

	private static function finish( $dry, $res ) {
		if ( $dry ) {
			return $res;
		}
		delete_transient( 'zg_b2b_stk_running' );
		if ( is_wp_error( $res ) ) {
			self::log( 'Chyba: ' . $res->get_error_message(), 'error' );
			update_option( self::LAST, array( 'time' => time(), 'error' => $res->get_error_message() ), false );
		} else {
			$keep = $res;
			unset( $keep['rows'] );
			update_option( self::LAST, $keep, false );
		}
		return $res;
	}

	private static function log( $msg, $level = 'info' ) {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->log( $level, $msg, array( 'source' => self::LOG ) );
		}
	}

	/* ---------------------------------------------------------------------
	 * Administrace – produkt
	 * ------------------------------------------------------------------- */

	private static function is_change( $note ) {
		return (bool) preg_match( '/změna|zapnout|povolit|zakázat/u', (string) $note );
	}

	/** Požadované nastavení „Povolit objednávku nad stav“ pro skupinu skladu (null = neměnit). */
	private static function backorders_for( $src ) {
		if ( 'spirits' === $src ) {
			return 'yes' === zg_b2b_opt( 'stk_bo_spirits' ) ? 'notify' : 'no';
		}
		if ( 'main' === $src ) {
			return 'yes' === zg_b2b_opt( 'stk_bo_main' ) ? 'notify' : 'no';
		}
		return null;
	}

	/* ---------------------------------------------------------------------
	 * Zboží na cestě (objednávka nad stav skladu) – frontend
	 * ------------------------------------------------------------------- */

	private static function txt( $key ) {
		$en = function_exists( 'zg_b2b_is_en' ) && zg_b2b_is_en();
		$v  = (string) zg_b2b_opt( $en ? $key . '_en' : $key );
		if ( '' === trim( $v ) ) {
			$d = self::defaults();
			$v = $d[ $en ? $key . '_en' : $key ];
		}
		return $v;
	}

	/** Produkt se synchronizuje tímto modulem a smí se objednat nad stav? */
	private static function on_the_way( $product ) {
		return 'yes' === zg_b2b_opt( 'stk_module' ) && $product instanceof WC_Product && $product->managing_stock() && $product->backorders_allowed();
	}

	/** Zdroj skladu produktu (spirits | main | none) – s mezipamětí pro jeden požadavek. */
	private static function src_of( $product ) {
		static $cache = array();
		$id = $product->get_id();
		if ( ! isset( $cache[ $id ] ) ) {
			$orig         = zg_b2b_original_id( $id, $product->is_type( 'variation' ) ? 'product_variation' : 'product' );
			$parent       = $product->get_parent_id() ? zg_b2b_original_id( $product->get_parent_id(), 'product' ) : 0;
			$cache[ $id ] = self::source( $orig, $parent );
		}
		return $cache[ $id ];
	}

	/** Zboží hlavního skladu (Flash Services) se synchronizovaným stavem. */
	private static function is_main_synced( $product ) {
		return 'yes' === zg_b2b_opt( 'stk_module' ) && $product instanceof WC_Product && $product->managing_stock() && 'main' === self::src_of( $product );
	}

	public static function availability_text( $text, $product ) {
		if ( self::on_the_way( $product ) && $product->is_on_backorder( 1 ) ) {
			return self::txt( 'stk_bo_label' );
		}
		// Zboží z Flash Services: skutečné množství skladem („Skladem 30 ks“).
		if ( 'yes' === zg_b2b_opt( 'stk_show_qty' ) && self::is_main_synced( $product ) ) {
			$qty = (int) $product->get_stock_quantity();
			if ( $qty > 0 ) {
				return sprintf( self::txt( 'stk_qty_text' ), $qty );
			}
		}
		return $text;
	}

	/**
	 * Zboží z Flash Services s povolenou objednávkou nad stav je vždy objednatelné –
	 * přebije i pravidla typu „méně než celý karton = není skladem“.
	 */
	public static function main_in_stock( $in_stock, $product ) {
		if ( ! $in_stock && 'yes' === zg_b2b_opt( 'stk_bo_main' ) && self::is_main_synced( $product ) && $product->backorders_allowed() ) {
			return true;
		}
		return $in_stock;
	}

	/** Kolik kusů položky košíku není skladem. */
	private static function missing( $product, $qty ) {
		if ( ! self::on_the_way( $product ) ) {
			return 0;
		}
		$stock = max( 0, (int) $product->get_stock_quantity() );
		return max( 0, (int) $qty - $stock );
	}

	public static function cart_item_notice( $html, $product_id ) {
		$product = wc_get_product( $product_id );
		if ( ! self::on_the_way( $product ) || ! WC()->cart ) {
			return $html;
		}
		$qty = 0;
		foreach ( WC()->cart->get_cart() as $item ) {
			if ( (int) ( $item['variation_id'] ? $item['variation_id'] : $item['product_id'] ) === (int) $product->get_id() ) {
				$qty += (int) $item['quantity'];
			}
		}
		$miss  = self::missing( $product, $qty );
		$stock = $qty - $miss;
		$line  = zg_b2b_is_en()
			? sprintf( '%1$d pcs in stock, %2$d pcs on the way.', $stock, $miss )
			: sprintf( 'Skladem %1$d ks, %2$d ks na cestě.', $stock, $miss );
		return '<p class="backorder_notification zg-b2b-onway">' . esc_html( $line . ' ' . self::txt( 'stk_bo_text' ) ) . '</p>';
	}

	public static function order_meta_name( $name ) {
		return 'yes' === zg_b2b_opt( 'stk_module' ) ? ( zg_b2b_is_en() ? 'On its way (pcs)' : 'Na cestě (ks)' ) : $name;
	}

	public static function add_to_cart_notice( $key, $product_id, $qty, $variation_id ) {
		$product = wc_get_product( $variation_id ? $variation_id : $product_id );
		if ( ! self::on_the_way( $product ) || ! WC()->cart ) {
			return;
		}
		$item = WC()->cart->get_cart_item( $key );
		$miss = self::missing( $product, $item ? (int) $item['quantity'] : (int) $qty );
		if ( $miss > 0 ) {
			$msg = $product->get_name() . ': ' . ( zg_b2b_is_en() ? sprintf( '%d pcs on the way.', $miss ) : sprintf( '%d ks na cestě.', $miss ) ) . ' ' . self::txt( 'stk_bo_text' );
			if ( ! wc_has_notice( $msg, 'notice' ) ) {
				wc_add_notice( $msg, 'notice' );
			}
		}
	}

	/** Souhrn v košíku a pokladně, pokud je některé zboží na cestě. */
	public static function cart_summary_notice() {
		if ( 'yes' !== zg_b2b_opt( 'stk_module' ) || ! WC()->cart ) {
			return;
		}
		$names = array();
		foreach ( WC()->cart->get_cart() as $item ) {
			if ( ! empty( $item['data'] ) && self::missing( $item['data'], (int) $item['quantity'] ) > 0 ) {
				$names[] = $item['data']->get_name();
			}
		}
		if ( $names ) {
			echo '<div class="woocommerce-info zg-b2b-onway">' . esc_html( ( zg_b2b_is_en() ? 'On its way: ' : 'Na cestě: ' ) . implode( ', ', $names ) . '. ' . self::txt( 'stk_bo_text' ) ) . '</div>';
		}
	}

	private static function choices() {
		return array(
			''        => 'Automaticky (podle kategorie)',
			'spirits' => 'Sklad lihovin (' . self::label( self::whs_spirits(), 'DS Kladno' ) . ')',
			'main'    => 'Hlavní sklad (' . self::label( self::whs_main(), 'Flash Services' ) . ')',
			'none'    => 'Nesynchronizovat',
		);
	}

	public static function product_field() {
		if ( 'yes' !== zg_b2b_opt( 'stk_module' ) ) {
			return;
		}
		global $post;
		$id = $post ? (int) $post->ID : 0;
		woocommerce_wp_select( array(
			'id'          => self::META,
			'label'       => 'Sklad v Eurofaktuře',
			'options'     => self::choices(),
			'value'       => (string) get_post_meta( $id, self::META, true ),
			'desc_tip'    => true,
			'description' => 'Ze kterého skladu Eurofaktury se bere stav (párování podle SKU). Automaticky: kategorie lihovin → sklad lihovin, ostatní → hlavní sklad. Nyní: ' . ( 'spirits' === self::source( $id ) ? 'sklad lihovin' : ( 'none' === self::source( $id ) ? 'nesynchronizuje se' : 'hlavní sklad' ) ) . '.',
		) );
	}

	public static function product_save( $product ) {
		if ( isset( $_POST[ self::META ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- nonce ověřuje WooCommerce
			$v = sanitize_key( wp_unslash( $_POST[ self::META ] ) ); // phpcs:ignore WordPress.Security.NonceVerification
			$product->update_meta_data( self::META, in_array( $v, array( 'spirits', 'main', 'none' ), true ) ? $v : '' );
		}
	}

	public static function variation_field( $loop, $data, $variation ) {
		if ( 'yes' !== zg_b2b_opt( 'stk_module' ) ) {
			return;
		}
		$choices       = self::choices();
		$choices['']   = 'Jako nadřazený produkt';
		woocommerce_wp_select( array(
			'id'            => self::META . '_' . $loop,
			'name'          => self::META . '[' . $loop . ']',
			'label'         => 'Sklad v Eurofaktuře',
			'options'       => $choices,
			'value'         => (string) get_post_meta( $variation->ID, self::META, true ),
			'wrapper_class' => 'form-row form-row-full',
		) );
	}

	public static function variation_save( $variation, $i ) {
		if ( isset( $_POST[ self::META ][ $i ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$v = sanitize_key( wp_unslash( $_POST[ self::META ][ $i ] ) ); // phpcs:ignore WordPress.Security.NonceVerification
			$variation->update_meta_data( self::META, in_array( $v, array( 'spirits', 'main', 'none' ), true ) ? $v : '' );
		}
	}

	/* ---------------------------------------------------------------------
	 * Administrace – nastavení a nástroje
	 * ------------------------------------------------------------------- */

	public static function sanitize( $in, $old ) {
		$d   = self::defaults();
		$out = array();
		$out['stk_module'] = defined( 'ZG_B2B_STK_DISABLE' ) && ZG_B2B_STK_DISABLE ? ( isset( $old['stk_module'] ) ? $old['stk_module'] : 'no' ) : ( empty( $in['stk_module'] ) ? 'no' : 'yes' );
		if ( empty( $in['stk_categories_present'] ) ) {
			$out['stk_categories'] = self::categories();
		} else {
			$cats                  = array_filter( array_map( 'absint', isset( $in['stk_categories'] ) ? (array) $in['stk_categories'] : array() ) );
			$out['stk_categories'] = array_values( array_unique( array_map( function ( $c ) { return zg_b2b_original_id( $c, 'product_cat' ); }, $cats ) ) );
		}
		foreach ( array( 'stk_wh_spirits', 'stk_wh_main' ) as $k ) {
			if ( empty( $in['stk_categories_present'] ) ) {
				$out[ $k ] = self::codes( isset( $old[ $k ] ) ? $old[ $k ] : $d[ $k ] );
				continue;
			}
			$list = isset( $in[ $k ] ) ? (array) $in[ $k ] : array();
			if ( ! empty( $in[ $k . '_add' ] ) ) {
				$list = array_merge( $list, explode( ',', (string) $in[ $k . '_add' ] ) );
			}
			$out[ $k ] = self::codes( array_map( 'sanitize_text_field', $list ) );
		}
		// Sklad patří jen do jedné skupiny – lihoviny mají přednost.
		$out['stk_wh_main'] = array_values( array_diff( $out['stk_wh_main'], $out['stk_wh_spirits'] ) );
		$out['stk_qty_type'] = isset( $in['stk_qty_type'] ) && 'onstock' === $in['stk_qty_type'] ? 'onstock' : 'available';
		$out['stk_interval'] = isset( $in['stk_interval'] ) && in_array( (int) $in['stk_interval'], array( 5, 10, 15, 30, 60 ), true ) ? (string) (int) $in['stk_interval'] : $d['stk_interval'];
		foreach ( array( 'stk_bo_main', 'stk_bo_spirits' ) as $k ) {
			$out[ $k ] = isset( $in['stk_categories_present'] ) ? ( empty( $in[ $k ] ) ? 'no' : 'yes' ) : ( isset( $old[ $k ] ) ? $old[ $k ] : $d[ $k ] );
		}
		$out['stk_only_instock'] = isset( $in['stk_categories_present'] ) ? ( empty( $in['stk_only_instock'] ) ? 'no' : 'yes' ) : ( isset( $old['stk_only_instock'] ) ? $old['stk_only_instock'] : $d['stk_only_instock'] );
		$out['stk_show_qty'] = isset( $in['stk_categories_present'] ) ? ( empty( $in['stk_show_qty'] ) ? 'no' : 'yes' ) : ( isset( $old['stk_show_qty'] ) ? $old['stk_show_qty'] : $d['stk_show_qty'] );
		foreach ( array( 'stk_qty_text', 'stk_qty_text_en' ) as $k ) {
			$v         = isset( $in[ $k ] ) ? sanitize_text_field( $in[ $k ] ) : '';
			$out[ $k ] = false !== strpos( $v, '%d' ) ? $v : ( isset( $old[ $k ] ) ? $old[ $k ] : $d[ $k ] );
		}
		foreach ( array( 'stk_bo_text', 'stk_bo_text_en', 'stk_bo_label', 'stk_bo_label_en' ) as $k ) {
			$out[ $k ] = isset( $in[ $k ] ) && '' !== trim( $in[ $k ] ) ? sanitize_text_field( $in[ $k ] ) : ( isset( $old[ $k ] ) ? $old[ $k ] : $d[ $k ] );
		}
		$out['stk_manage']   = isset( $in['stk_categories_present'] ) ? ( empty( $in['stk_manage'] ) ? 'no' : 'yes' ) : ( isset( $old['stk_manage'] ) ? $old['stk_manage'] : $d['stk_manage'] );
		return $out;
	}

	private static function cat_tree( $selected, $parent = 0, $depth = 0 ) {
		$terms = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false, 'parent' => $parent, 'orderby' => 'name' ) );
		if ( is_wp_error( $terms ) || ! $terms ) {
			return;
		}
		foreach ( $terms as $t ) {
			printf(
				'<label style="display:block;margin:3px 0 3px %dpx"><input type="checkbox" name="zg_b2b_settings[stk_categories][]" value="%d" %s> %s</label>',
				(int) ( $depth * 22 ),
				(int) $t->term_id,
				checked( in_array( (int) $t->term_id, $selected, true ), true, false ),
				esc_html( $t->name )
			);
			self::cat_tree( $selected, $t->term_id, $depth + 1 );
		}
	}

	/** Zaškrtávací seznam skladů z Eurofaktury + ruční doplnění kódu. */
	private static function wh_checks( $key, array $selected, array $known ) {
		$all  = array_values( array_unique( array_merge( $known, $selected ) ) );
		$html = '';
		foreach ( $all as $w ) {
			$html .= '<label style="display:inline-block;margin:2px 18px 2px 0"><input type="checkbox" name="zg_b2b_settings[' . esc_attr( $key ) . '][]" value="' . esc_attr( $w ) . '" ' . checked( in_array( $w, $selected, true ), true, false ) . '> <code>' . esc_html( $w ) . '</code>'
				. ( $known && ! in_array( $w, $known, true ) ? ' <span style="color:#b32d2e">(Eurofaktura ho nevrátila)</span>' : '' ) . '</label>';
		}
		$html .= '<br><input class="regular-text" style="max-width:240px;margin-top:6px" type="text" name="zg_b2b_settings[' . esc_attr( $key ) . '_add]" value="" placeholder="' . esc_attr( $all ? 'jiný kód skladu (nepovinné)' : 'kód skladu, např. DS KLADNO' ) . '" autocomplete="off">';
		return $html;
	}

	public static function status_html() {
		if ( 'yes' !== zg_b2b_opt( 'stk_module' ) ) {
			return '<span style="color:#787c82">● Vypnuto.</span>';
		}
		if ( defined( 'ZG_B2B_STK_DISABLE' ) && ZG_B2B_STK_DISABLE ) {
			return '<span style="color:#b32d2e">● Nouzově vypnuto ve wp-config.php.</span>';
		}
		if ( ! ZG_B2B_EF_Client::configured() ) {
			return '<span style="color:#b32d2e">● Chybí údaje Eurofaktura API (záložka Eurofaktura a doklady).</span>';
		}
		$last = get_option( self::LAST );
		$h    = '<span style="color:#00a32a">● Zapnuto</span> (každých ' . (int) ( self::interval() / 60 ) . ' min).';
		if ( is_array( $last ) && ! empty( $last['time'] ) ) {
			$h .= ' Poslední běh ' . esc_html( wp_date( 'j. n. H:i', $last['time'] ) ) . ': '
				. ( ! empty( $last['error'] ) ? '<span style="color:#b32d2e">' . esc_html( $last['error'] ) . '</span>' : (int) $last['count'] . ' produktů, změněno ' . (int) $last['changed'] . ( ! empty( $last['skipped'] ) ? ', <span style="color:#b32d2e">přeskočeno ' . (int) $last['skipped'] . '</span>' : '' ) . '.' );
		}
		$next = function_exists( 'as_next_scheduled_action' ) ? as_next_scheduled_action( self::HOOK, array(), 'zg-b2b' ) : false;
		if ( is_int( $next ) ) {
			$h .= ' Další ' . esc_html( wp_date( 'H:i', $next ) ) . '.';
		}
		return $h;
	}

	/** Karta nastavení (uvnitř formuláře). */
	public static function render_settings( $s ) {
		$off   = defined( 'ZG_B2B_STK_DISABLE' ) && ZG_B2B_STK_DISABLE;
		$known = (array) get_option( 'zg_b2b_stk_warehouses', array() );
		$sv_wh = trim( (string) zg_b2b_opt( 'sv_ef_wh_value' ) );
		?>
		<h2 id="zg-stk">Modul: Sklad z Eurofaktury (dva sklady)</h2>
		<p>Stav skladu se načítá z Eurofaktury po skladech a každý produkt dostane množství <strong>jen ze svého skladu</strong>: lihoviny ze skladu lihovin (DS Kladno), ostatní zboží z hlavního skladu (Flash Services). Párování podle SKU = kód artiklu v Eurofaktuře; produkty, které Eurofaktura nezná, se nemění. Nouzové vypnutí: <code>define( 'ZG_B2B_STK_DISABLE', true );</code></p>
		<p><strong>Důležité:</strong> v pluginu <em>Eurofaktura.cz</em> vypněte jeho synchronizaci skladu – jinak by stav přepisoval součtem / jedním skladem.</p>
		<table class="form-table" role="presentation">
			<tr><th scope="row">Modul</th><td><label><input type="checkbox" name="zg_b2b_settings[stk_module]" value="1" <?php checked( 'yes', $s['stk_module'] ); ?> <?php disabled( $off ); ?>> Zapnout synchronizaci skladu</label>
				<p><?php echo wp_kses_post( self::status_html() ); ?></p></td></tr>
			<tr><th scope="row">Sklady lihovin</th><td><?php echo self::wh_checks( 'stk_wh_spirits', self::codes( $s['stk_wh_spirits'] ), $known ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
				<p class="description">Odtud se bere stav produktů z kategorií lihovin (DS Kladno). Nic nevybráno = „Eurofaktura – sklad S&amp;V“ ze záložky S&amp;V STOCK<?php echo $sv_wh ? ' (<code>' . esc_html( $sv_wh ) . '</code>)' : ''; ?>.</p></td></tr>
			<tr><th scope="row">Sklady ostatního zboží</th><td><?php echo self::wh_checks( 'stk_wh_main', self::codes( $s['stk_wh_main'] ), $known ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
				<p class="description">Odtud se bere stav všeho ostatního zboží (Flash Services). Více vybraných skladů se sčítá. <strong>Nezaškrtnuté sklady (např. VINISTO) se ignorují</strong> – jejich množství se na web nedostane. Seznam skladů se aktualizuje tlačítkem „Náhled“ níže<?php echo $known ? '' : ' (zatím nenačten)'; ?>.</p></td></tr>
			<tr><th scope="row">Kategorie ze skladu lihovin</th><td>
				<input type="hidden" name="zg_b2b_settings[stk_categories_present]" value="1">
				<div style="max-height:220px;overflow:auto;border:1px solid #dcdcde;padding:8px 12px;background:#fff;max-width:520px"><?php self::cat_tree( self::categories() ); ?></div>
				<p class="description">Produkty z těchto kategorií (i podkategorií) berou stav jen ze skladu lihovin, zásoba v hlavním skladu se ignoruje. U jednotlivého produktu lze změnit v Zásoby → „Sklad v Eurofaktuře“.</p></td></tr>
			<tr><th scope="row">Množství</th><td><select name="zg_b2b_settings[stk_qty_type]">
				<option value="available" <?php selected( 'available', $s['stk_qty_type'] ); ?>>Dostupné (skladem − rezervováno v objednávkách)</option>
				<option value="onstock" <?php selected( 'onstock', $s['stk_qty_type'] ); ?>>Skladem (fyzický stav)</option>
			</select>
				<p class="description">Fakturujete ručně až po kontrole objednávky, proto je bezpečnější „Dostupné“ – zboží z přijatých, ještě nevyfakturovaných objednávek se znovu nenabídne.</p></td></tr>
			<tr><th scope="row">Interval</th><td><select name="zg_b2b_settings[stk_interval]">
				<?php foreach ( array( 5, 10, 15, 30, 60 ) as $m ) : ?><option value="<?php echo (int) $m; ?>" <?php selected( (string) $m, (string) $s['stk_interval'] ); ?>><?php echo (int) $m; ?> min</option><?php endforeach; ?>
			</select></td></tr>
			<tr><th scope="row">Na webu jen zboží skladem</th><td>
				<label><input type="checkbox" name="zg_b2b_settings[stk_only_instock]" value="1" <?php checked( 'yes', $s['stk_only_instock'] ); ?>> Ve výpisech, vyhledávání a smyčkách zobrazovat jen produkty se stavem „Skladem“ (předobjednávky a vyprodané zboží se skryjí a nejdou koupit)</label>
				<p class="description">Platí pro celý sortiment, nejen pro zboží z Eurofaktury. Detail produktu přes přímý odkaz zůstane dostupný, ale bez možnosti nákupu.</p>
			</td></tr>
			<tr><th scope="row">Zobrazení množství</th><td>
				<label><input type="checkbox" name="zg_b2b_settings[stk_show_qty]" value="1" <?php checked( 'yes', $s['stk_show_qty'] ); ?>> Ostatní zboží (Flash Services): ukazovat skutečné množství skladem</label>
				<p><label>CZ <input type="text" name="zg_b2b_settings[stk_qty_text]" value="<?php echo esc_attr( $s['stk_qty_text'] ); ?>" style="width:180px"></label>
				&nbsp; <label>EN <input type="text" name="zg_b2b_settings[stk_qty_text_en]" value="<?php echo esc_attr( $s['stk_qty_text_en'] ); ?>" style="width:180px"></label></p>
				<p class="description"><code>%d</code> = počet kusů. Při 0 ks se ukáže text „Dostupnost při 0 ks“ níže. Zboží z Flash Services s povolenou objednávkou nad stav je vždy objednatelné, i když je skladem méně než celý karton.</p>
			</td></tr>
			<tr><th scope="row">Objednávka nad stav skladu</th><td>
				<label><input type="checkbox" name="zg_b2b_settings[stk_bo_main]" value="1" <?php checked( 'yes', $s['stk_bo_main'] ); ?>> Ostatní zboží (Flash Services): povolit objednat i víc, než je skladem – chybějící kusy jsou „na cestě“</label><br>
				<label><input type="checkbox" name="zg_b2b_settings[stk_bo_spirits]" value="1" <?php checked( 'yes', $s['stk_bo_spirits'] ); ?>> Lihoviny (DS Kladno): povolit objednat víc, než je skladem</label>
				<p class="description">Nastaví u produktů WooCommerce „Povolit objednávky do vyprodání“ = Povolit, ale upozornit zákazníka (při další synchronizaci). Zákazník uvidí upozornění na kartě produktu, po přidání do košíku, v košíku a pokladně; v objednávce a e-mailu je u položky „Na cestě (ks)“.</p>
				<p><label>Text upozornění (CZ)<br><input class="large-text" type="text" name="zg_b2b_settings[stk_bo_text]" value="<?php echo esc_attr( $s['stk_bo_text'] ); ?>"></label></p>
				<p><label>Text upozornění (EN)<br><input class="large-text" type="text" name="zg_b2b_settings[stk_bo_text_en]" value="<?php echo esc_attr( $s['stk_bo_text_en'] ); ?>"></label></p>
				<p><label>Dostupnost při 0 ks (CZ) <input type="text" name="zg_b2b_settings[stk_bo_label]" value="<?php echo esc_attr( $s['stk_bo_label'] ); ?>" style="width:180px"></label>
				&nbsp; <label>(EN) <input type="text" name="zg_b2b_settings[stk_bo_label_en]" value="<?php echo esc_attr( $s['stk_bo_label_en'] ); ?>" style="width:180px"></label></p>
			</td></tr>
			<tr><th scope="row">Správa skladu</th><td><label><input type="checkbox" name="zg_b2b_settings[stk_manage]" value="1" <?php checked( 'yes', $s['stk_manage'] ); ?>> Produktům nalezeným v Eurofaktuře zapnout správu skladu (např. brandy a čača s ručním „Skladem“)</label></td></tr>
		</table>
		<?php
	}

	/** Karta nástrojů (mimo formulář nastavení). */
	public static function render_tools() {
		$preview = get_transient( self::PREVIEW );
		$url     = function ( $do ) {
			return wp_nonce_url( admin_url( 'admin-post.php?action=zg_b2b_stk&do=' . $do ), 'zg_b2b_stk' );
		};
		?>
		<h2>Sklad – náhled a ruční synchronizace</h2>
		<p>
			<a class="button" href="<?php echo esc_url( $url( 'preview' ) ); ?>">Náhled (nic nezapíše)</a>
			<a class="button button-primary" href="<?php echo esc_url( $url( 'sync' ) ); ?>" onclick="return confirm('Zapsat stav skladu z Eurofaktury do e-shopu?')">Synchronizovat nyní</a>
			<a class="button" href="<?php echo esc_url( $url( 'clearbo' ) ); ?>" onclick="return confirm('Všem produktům vypnout předobjednávky (objednávky do vyprodání)?')">Zrušit všechny předobjednávky</a>
			<a class="button-link" href="<?php echo esc_url( admin_url( 'admin.php?page=wc-status&tab=logs&source=' . self::LOG ) ); ?>">Log</a>
		</p>
		<p class="description">Náhled načte stav z Eurofaktury a ukáže, co by se u každého produktu zapsalo – vč. kódů skladů, které Eurofaktura vrací. Funguje i s vypnutým modulem (po vyplnění kódů skladů a uložení).</p>
		<?php
		if ( false === $preview ) {
			return;
		}
		delete_transient( self::PREVIEW );
		if ( is_array( $preview ) && isset( $preview['info'] ) ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html( $preview['info'] ) . '</p></div>';
			return;
		}
		if ( is_wp_error( $preview ) || isset( $preview['error'] ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( is_wp_error( $preview ) ? $preview->get_error_message() : $preview['error'] ) . '</p></div>';
			$raw = get_option( 'zg_b2b_stk_raw' );
			if ( $raw ) {
				echo '<p>Odpověď API (zkráceno):</p><pre style="max-height:300px;overflow:auto;background:#1d2327;color:#f0f0f1;padding:12px;white-space:pre-wrap">' . esc_html( $raw ) . '</pre>';
			}
			return;
		}
		$w = $preview['whs'];
		echo '<div class="notice ' . ( $preview['dry'] ? 'notice-info' : 'notice-success' ) . ' inline"><p><strong>' . ( $preview['dry'] ? 'Náhled' : 'Synchronizováno' ) . '</strong> (' . esc_html( 'perWarehouse' === $preview['type'] ? 'skladem' : 'dostupné' ) . '): '
			. (int) $preview['count'] . ' produktů, ' . ( $preview['dry'] ? 'ke změně ' : 'změněno ' ) . (int) $preview['changed']
			. ( $preview['skipped'] ? ', <span style="color:#b32d2e">přeskočeno ' . (int) $preview['skipped'] . ' (neznámý kód skladu)</span>' : '' ) . '.<br>'
			. 'Sklady v Eurofaktuře (počet artiklů se zásobou): ';
		$parts = array();
		foreach ( $preview['warehouses'] as $code => $n ) {
			$code    = (string) $code;
			$use     = in_array( $code, (array) $w['spirits'], true ) ? 'lihoviny' : ( in_array( $code, (array) $w['main'], true ) ? 'ostatní' : 'ignoruje se' );
			$parts[] = '<code>' . esc_html( $code ) . '</code> ' . (int) $n . ' (' . $use . ')';
		}
		echo wp_kses_post( $parts ? implode( ', ', $parts ) : '—' ) . '</p></div>';
		?>
		<div style="max-height:520px;overflow:auto;margin-top:8px">
		<table class="widefat striped" style="font-size:12px">
			<thead><tr><th>SKU</th><th>Produkt</th><th>Zdroj</th><th>Lihoviny<br><?php echo esc_html( implode( ' + ', (array) $w['spirits'] ) ); ?></th><th>Ostatní<br><?php echo esc_html( implode( ' + ', (array) $w['main'] ) ); ?></th><th>E-shop nyní</th><th>Nově</th><th>Nad stav</th><th></th></tr></thead>
			<tbody>
			<?php foreach ( $preview['rows'] as $r ) : $hl = self::is_change( $r['note'] ); ?>
				<tr<?php echo $hl ? ' style="background:#fcf9e8"' : ''; ?>>
					<td><code><?php echo esc_html( $r['sku'] ); ?></code></td>
					<td><a href="<?php echo esc_url( get_edit_post_link( $r['id'] ) ); ?>"><?php echo esc_html( $r['name'] ); ?></a></td>
					<td><?php echo esc_html( array( 'spirits' => 'lihoviny', 'main' => 'hlavní', 'none' => '—' )[ $r['src'] ] ); ?></td>
					<td<?php echo 'spirits' === $r['src'] ? ' style="font-weight:600"' : ''; ?>><?php echo esc_html( wc_format_localized_decimal( $r['spirits'] ) ); ?></td>
					<td<?php echo 'main' === $r['src'] ? ' style="font-weight:600"' : ''; ?>><?php echo esc_html( wc_format_localized_decimal( $r['main'] ) ); ?></td>
					<td><?php echo null === $r['old'] ? '<em>bez správy</em>' : esc_html( wc_format_localized_decimal( $r['old'] ) ); ?></td>
					<td><?php echo null === $r['new'] ? '' : '<strong>' . (int) $r['new'] . '</strong>'; ?></td>
					<td><?php echo null === $r['bo'] ? '' : esc_html( 'no' === $r['bo'] ? 'ne' : 'ano' ); ?></td>
					<td><?php echo esc_html( $r['note'] ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		</div>
		<?php
	}

	public static function admin_action() {
		check_admin_referer( 'zg_b2b_stk' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'Nedostatečná oprávnění.' );
		}
		$do = isset( $_GET['do'] ) ? sanitize_key( $_GET['do'] ) : 'preview';
		if ( 'clearbo' === $do ) {
			$n = self::clear_backorders();
			set_transient( self::PREVIEW, array( 'info' => 'Hotovo: předobjednávky zrušeny u ' . (int) $n . ' produktů/variant.' ), 10 * MINUTE_IN_SECONDS );
			wp_safe_redirect( admin_url( 'admin.php?page=zg-b2b#sklad' ) );
			exit;
		}
		if ( ! ZG_B2B_EF_Client::configured() ) {
			$res = new WP_Error( 'zg_stk_cfg', 'Chybí údaje Eurofaktura API.' );
		} else {
			$res = self::run( 'sync' !== $do );
		}
		set_transient( self::PREVIEW, is_wp_error( $res ) ? array( 'error' => $res->get_error_message() ) : $res, 10 * MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'admin.php?page=zg-b2b#sklad' ) );
		exit;
	}
}
