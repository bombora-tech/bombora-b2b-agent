<?php
/**
 * Modul: Lihoviny přes S&V STOCK (daňový sklad).
 *
 * Lihoviny pro další prodej skladuje a fakturuje zákazníkovi S&V STOCK s.r.o.
 * Bombora je prodává S&V za stejnou cenu jako v e-shopu (1:1).
 *
 *  1. Rozdělení objednávky (tlačítko v adminu): lihoviny z kategorií S&V se
 *     přesunou do propojené podobjednávky „Lihoviny – S&V STOCK“.
 *  2. Podobjednávka se NEPOSÍLÁ pluginem Eurofaktura.cz (webhook blokován) –
 *     fakturu Bombora → S&V vytvoří tlačítko přes Eurofaktura API (odběratel
 *     S&V, sklad S&V) a PDF přijde e-mailem ke kontrole.
 *  3. Zákazník u podobjednávky vidí jen faktury S&V nahrané adminem (PDF),
 *     nikdy doklady z Eurofaktury (to je faktura Bombora → S&V).
 *  4. Messenger: tlačítko „Objednat Messenger“ (importParcel), štítky
 *     (printLabels) a e-mail pro S&V se štítky v příloze.
 *
 * Meta objednávky:
 *   _zg_sv_order        yes = objednávka lihovin pro S&V
 *   _zg_sv_parent       ID původní objednávky / _zg_sv_child ID podobjednávky
 *   _zg_sv_invoices     faktury S&V pro zákazníka [ file, number, date ]
 *   _zg_sv_ef_invoice   faktura Bombora → S&V [ number, date, id ]
 *   _zg_sv_msg          Messenger [ id, tracking, url, date ]
 *
 * Vypnutí: nastavení B2B Agenta, nebo define( 'ZG_B2B_SV_DISABLE', true ).
 */

defined( 'ABSPATH' ) || exit;

class ZG_B2B_SV_Stock {

	const MSG_PROD = 'https://api.messenger.cz/MessengerWeb/PublicREST/';
	const MSG_TEST = 'https://api-test.messenger.cz/MessengerWeb/PublicREST/';

	public static function enabled() {
		if ( defined( 'ZG_B2B_SV_DISABLE' ) && ZG_B2B_SV_DISABLE ) {
			return false;
		}
		return 'yes' === zg_b2b_opt( 'sv_module' );
	}

	public static function init() {
		if ( ! self::enabled() ) {
			return;
		}
		// Panel lihovin vodorovně nad objednávkou (HPOS i starší úložiště objednávek).
		add_action( 'order_edit_form_top', array( __CLASS__, 'render_top' ) );
		add_action( 'edit_form_top', array( __CLASS__, 'render_top' ) );
		add_action( 'admin_post_zg_b2b_sv', array( __CLASS__, 'admin_action' ) );
		add_action( 'admin_post_zg_b2b_sv_upload', array( __CLASS__, 'admin_upload' ) );
		add_action( 'admin_notices', array( __CLASS__, 'flash_show' ) );
		add_action( 'woocommerce_process_shop_order_meta', array( __CLASS__, 'save_payment' ), 60 );
		add_filter( 'woocommerce_webhook_should_deliver', array( __CLASS__, 'block_ef_webhook' ), 20, 3 );
		// Napojení e-shopu v Eurofaktuře stahuje objednávky přes REST API (klíč „Eurofaktura“) –
		// objednávky lihovin mu skrýt, jinak je založí jako objednávku zákazníka (odběratel zákazník, sklad FLASH).
		add_filter( 'woocommerce_rest_orders_prepare_object_query', array( __CLASS__, 'rest_hide_query' ), 50, 2 );
		add_filter( 'woocommerce_rest_shop_order_object_query', array( __CLASS__, 'rest_hide_query' ), 50, 2 );
		add_filter( 'woocommerce_rest_prepare_shop_order_object', array( __CLASS__, 'rest_hide_item' ), 50, 3 );
		add_action( 'admin_init', array( __CLASS__, 'migrate_shipping_titles' ) );
		add_action( 'admin_init', array( __CLASS__, 'migrate_child_dates' ) );
		add_action( 'admin_init', array( __CLASS__, 'migrate_totals' ) );
		add_action( 'admin_init', array( __CLASS__, 'migrate_child_numbers' ) );
		// Seznam objednávek ve WooCommerce: objednávka lihovin u původní objednávky.
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( __CLASS__, 'admin_list_column' ), 20, 2 );
		add_action( 'manage_shop_order_posts_custom_column', array( __CLASS__, 'admin_list_legacy_column' ), 20, 2 );
		add_filter( 'woocommerce_shop_order_list_table_order_css_classes', array( __CLASS__, 'admin_row_class' ), 10, 2 );
		add_action( 'admin_head', array( __CLASS__, 'admin_list_css' ) );
		// Můj účet: objednávka lihovin se zobrazuje u původní objednávky, ne jako samostatný řádek.
		add_filter( 'woocommerce_my_account_my_orders_query', array( __CLASS__, 'hide_children' ) );
		add_action( 'woocommerce_my_account_my_orders_column_order-number', array( __CLASS__, 'col_number' ) );
		add_action( 'woocommerce_order_details_before_order_table', array( __CLASS__, 'detail_link' ), 5 );
	}

	/** Objednávka lihovin oddělená z této objednávky (jen existující). */
	public static function child( WC_Order $order ) {
		if ( ! self::enabled() || ! $order->get_meta( '_zg_sv_child' ) ) {
			return null;
		}
		$c = wc_get_order( (int) $order->get_meta( '_zg_sv_child' ) );
		return $c && 'trash' !== $c->get_status() ? $c : null;
	}

	public static function parent( WC_Order $order ) {
		if ( ! self::is_sv_order( $order ) || ! $order->get_meta( '_zg_sv_parent' ) ) {
			return null;
		}
		$p = wc_get_order( (int) $order->get_meta( '_zg_sv_parent' ) );
		return $p && 'trash' !== $p->get_status() ? $p : null;
	}

	public static function hide_children( $args ) {
		$uid = get_current_user_id();
		if ( ! $uid ) {
			return $args;
		}
		$ids = wc_get_orders(
			array(
				'customer'   => $uid,
				'limit'      => -1,
				'return'     => 'ids',
				'meta_query' => array( array( 'key' => '_zg_sv_parent', 'compare' => 'EXISTS' ) ), // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		$hide = array();
		foreach ( $ids as $id ) {
			$o = wc_get_order( $id );
			if ( $o && self::parent( $o ) ) {
				$hide[] = (int) $id;
			}
		}
		if ( $hide ) {
			$args['exclude'] = array_merge( isset( $args['exclude'] ) ? (array) $args['exclude'] : array(), $hide );
		}
		return $args;
	}

	/** Sloupec Objednávka: číslo + pod ním připojená objednávka lihovin. */
	public static function col_number( $order ) {
		echo '<a href="' . esc_url( $order->get_view_order_url() ) . '">' . esc_html( _x( '#', 'hash before order number', 'woocommerce' ) . $order->get_order_number() ) . '</a>';
		$child = self::child( $order );
		if ( $child ) {
			echo '<a class="zg-b2b-sv-sub zg-b2b-sv-sub--link" href="' . esc_url( $child->get_view_order_url() ) . '">'
				. '+ ' . esc_html( _x( '#', 'hash before order number', 'woocommerce' ) . $child->get_order_number() ) . ' ' . esc_html__( 'lihoviny', 'zg-b2b' )
				. ' · ' . esc_html( wc_get_order_status_name( $child->get_status() ) ) . '</a>';
		}
	}

	/** Detail objednávky: vazba na druhou část. */
	public static function detail_link( $order ) {
		if ( ! $order instanceof WC_Order || is_admin() ) {
			return;
		}
		$child  = self::child( $order );
		$parent = self::parent( $order );
		if ( ! $child && ! $parent ) {
			return;
		}
		$other = $child ? $child : $parent;
		$text  = $child
			? sprintf( __( 'Lihoviny z této objednávky dodává a fakturuje S&V STOCK s.r.o. jako objednávku č. %1$s (%2$s, %3$s).', 'zg-b2b' ), $child->get_order_number(), wp_strip_all_tags( $child->get_formatted_order_total() ), wc_get_order_status_name( $child->get_status() ) )
			: sprintf( __( 'Tato objednávka je součástí objednávky č. %s – lihoviny dodává a fakturuje S&V STOCK s.r.o.', 'zg-b2b' ), $parent->get_order_number() );
		echo '<div class="zg-b2b-sv-related"><span class="zg-b2b-doc__icon">' . zg_b2b_icon( 'info' ) . '</span><span>' . esc_html( $text ) . '</span>'
			. zg_b2b_button( $other->get_view_order_url(), sprintf( __( 'Zobrazit č. %s', 'zg-b2b' ), $other->get_order_number() ), 'outline', 'arrow', 'sm' ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput
	}

	/* ---------------------------------------------------------------------
	 * Pomocné
	 * ------------------------------------------------------------------- */

	public static function is_sv_order( $order ) {
		return self::enabled() && $order instanceof WC_Order && 'yes' === $order->get_meta( '_zg_sv_order' );
	}

	/** Patří položka objednávky S&V (kategorie lihovin v nastavení)? */
	public static function is_sv_item( WC_Order_Item_Product $item ) {
		$cats = array_map( 'intval', (array) zg_b2b_opt( 'sv_categories' ) );
		if ( ! $cats ) {
			return false;
		}
		$pid = $item->get_product_id(); // u variant rodičovský produkt
		if ( ! $pid ) {
			return false;
		}
		$pid   = zg_b2b_original_id( $pid, 'product' );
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

	public static function sv_items( WC_Order $order ) {
		$out = array();
		foreach ( $order->get_items() as $id => $item ) {
			if ( $item instanceof WC_Order_Item_Product && self::is_sv_item( $item ) ) {
				$out[ $id ] = $item;
			}
		}
		return $out;
	}

	/** Platba na dobírku (WooCommerce „cod“ nebo jiná metoda s „dobír“ v názvu). */
	public static function is_cod( WC_Order $order ) {
		return 'cod' === $order->get_payment_method() || false !== mb_stripos( (string) $order->get_payment_method_title(), 'dobír' );
	}

	/** Částka dobírky = celková cena této objednávky (u lihovin jen lihoviny). */
	public static function cod_amount( WC_Order $order ) {
		return self::is_cod( $order ) && ! $order->get_date_paid() ? round( (float) $order->get_total(), 2 ) : 0.0;
	}

	private static function no_emails( $on ) {
		$ids = array( 'new_order', 'customer_processing_order', 'customer_on_hold_order', 'customer_completed_order', 'cancelled_order', 'customer_cancelled_order' );
		foreach ( $ids as $id ) {
			if ( $on ) {
				add_filter( 'woocommerce_email_enabled_' . $id, '__return_false', 999 );
			} else {
				remove_filter( 'woocommerce_email_enabled_' . $id, '__return_false', 999 );
			}
		}
	}

	/* ---------------------------------------------------------------------
	 * 1. Rozdělení objednávky
	 * ------------------------------------------------------------------- */

	/**
	 * @return WC_Order|WP_Error  Objednávka lihovin (podobjednávka, nebo celá objednávka).
	 */
	public static function split( WC_Order $order ) {
		if ( self::is_sv_order( $order ) || $order->get_meta( '_zg_sv_child' ) ) {
			return new WP_Error( 'zg_sv', 'Objednávka už je rozdělená.' );
		}
		$sv = self::sv_items( $order );
		if ( ! $sv ) {
			return new WP_Error( 'zg_sv', 'Objednávka neobsahuje lihoviny z kategorií S&V STOCK (nastavení modulu).' );
		}

		// Celá objednávka jsou lihoviny → nerozdělovat, jen označit.
		if ( count( $sv ) === count( $order->get_items() ) ) {
			$order->update_meta_data( '_zg_sv_order', 'yes' );
			$order->save();
			$order->add_order_note( 'S&V STOCK: celá objednávka jsou lihoviny – vyřizuje S&V STOCK. Doklady z Eurofaktury se zákazníkovi nezobrazují; zkontrolujte, zda v Eurofaktuře nevznikl doklad na zákazníka.' );
			return $order;
		}

		self::no_emails( true );
		$child = new WC_Order();
		$child->set_parent_id( $order->get_id() );
		$child->set_customer_id( $order->get_customer_id() );
		$child->set_currency( $order->get_currency() );
		$child->set_prices_include_tax( $order->get_prices_include_tax() );
		$child->set_address( $order->get_address( 'billing' ), 'billing' );
		$child->set_address( $order->get_address( 'shipping' ), 'shipping' );
		$child->set_payment_method( $order->get_payment_method() );
		$child->set_payment_method_title( $order->get_payment_method_title() );
		$child->set_customer_note( $order->get_customer_note() );
		$child->set_created_via( 'zg-b2b-sv' );
		foreach ( $order->get_meta_data() as $m ) {
			$k = $m->key;
			if ( 0 === strpos( $k, '_zg_ef' ) || 0 === strpos( $k, '_zg_sv' ) || 0 === strpos( $k, '_eurofaktura' ) || in_array( $k, array( '_order_number', '_bombora_order_number' ), true ) ) {
				continue;
			}
			$child->update_meta_data( $k, $m->value );
		}
		$child->update_meta_data( '_zg_sv_order', 'yes' ); // před prvním uložením → webhook Eurofaktury se nepošle
		$child->update_meta_data( '_zg_sv_parent', $order->get_id() );

		$names = array();
		foreach ( $sv as $id => $item ) {
			$new = new WC_Order_Item_Product();
			$new->set_props(
				array(
					'name'         => $item->get_name(),
					'product_id'   => $item->get_product_id(),
					'variation_id' => $item->get_variation_id(),
					'quantity'     => $item->get_quantity(),
					'tax_class'    => $item->get_tax_class(),
					'subtotal'     => $item->get_subtotal(),
					'subtotal_tax' => $item->get_subtotal_tax(),
					'total'        => $item->get_total(),
					'total_tax'    => $item->get_total_tax(),
					'taxes'        => $item->get_taxes(),
				)
			);
			foreach ( $item->get_meta_data() as $m ) {
				$new->add_meta_data( $m->key, $m->value );
			}
			$child->add_item( $new );
			$names[] = $item->get_quantity() . '× ' . $item->get_name();
			$order->remove_item( $id );
		}

		// Doprava: stejný způsob jako v pokladně. Výchozí – lihoviny zdarma (0 Kč, poplatek zůstává v původní objednávce);
		// při nastavení „přesunout“ se přesune i poplatek.
		if ( 'move' !== zg_b2b_opt( 'sv_shipping' ) ) {
			$s = self::first_shipping( $order );
			if ( $s ) {
				$child->add_item( self::free_shipping_copy( $s ) );
			}
		} else {
			foreach ( $order->get_items( 'shipping' ) as $sid => $s ) {
				$ship = new WC_Order_Item_Shipping();
				$ship->set_method_title( $s->get_method_title() );
				$ship->set_method_id( $s->get_method_id() );
				$ship->set_total( $s->get_total() );
				$ship->set_taxes( $s->get_taxes() );
				// Pro „Vrátit do původní objednávky“.
				$child->update_meta_data(
					'_zg_sv_moved_shipping',
					array(
						'title'       => $s->get_method_title(),
						'method_id'   => $s->get_method_id(),
						'instance_id' => $s->get_instance_id(),
						'total'       => $s->get_total(),
						'taxes'       => $s->get_taxes(),
					)
				);
				$order->remove_item( $sid );
				$child->add_item( $ship );
				break;
			}
		}

		// Datum jako původní objednávka (+1 s) → v seznamech objednávek je hned u ní.
		if ( $order->get_date_created() ) {
			$child->set_date_created( $order->get_date_created()->getTimestamp() + 1 );
		}
		self::recalc( $child ); // DPH + celkem (uloží jako „pending“)
		$child->save();
		// Sklad už odečetla původní objednávka – podobjednávka ho nesmí odečíst znovu.
		$child->get_data_store()->set_stock_reduced( $child->get_id(), true );
		self::assign_number( $child );
		$child = wc_get_order( $child->get_id() );
		$child->set_status( $order->get_status() );
		if ( $order->get_date_paid() ) {
			$child->set_date_paid( $order->get_date_paid() );
		}
		$child->save();
		$child->add_order_note( 'S&V STOCK: lihoviny oddělené z objednávky #' . $order->get_order_number() . ' (' . implode( ', ', $names ) . ').' . ( $order->get_date_paid() ? ' Uhrazeno v rámci původní objednávky.' : '' ) );

		self::recalc( $order );
		$order->update_meta_data( '_zg_sv_child', $child->get_id() );
		$order->save();
		$order->add_order_note( 'S&V STOCK: lihoviny přesunuty do objednávky #' . $child->get_order_number() . ' (' . implode( ', ', $names ) . ').' );
		$inv = self::issued_invoice( $order );
		if ( $inv ) {
			$order->add_order_note( 'S&V STOCK – RUČNĚ v Eurofaktuře: faktura č. ' . $inv . ' byla vystavena před rozdělením. 1) Vystavte opravný daňový doklad na lihoviny (' . implode( ', ', $names ) . '). 2) Vystavte příjemku – vrácení lihovin na sklad (výdejka je neodečetla zpět).' );
		}
		self::no_emails( false );

		self::resync_parent( $order );
		// Objednávky přijaté v Eurofaktuře: lihoviny (odběratel S&V) i původní objednávka (zákazník, bez lihovin).
		self::create_ef_order( $child );
		// Původní objednávku do Eurofaktury přenáší napojení e-shopu (se stejným číslem) – zde nic nezakládat.
		return $child;
	}

	/**
	 * Vrátí lihoviny zpět do původní objednávky (např. fakturuje-li vše Bombora).
	 * Podobjednávka se přesune do koše (kvůli dohledatelnosti), sklad se nemění.
	 *
	 * @return WC_Order|WP_Error  Původní objednávka.
	 */
	public static function merge( WC_Order $child ) {
		if ( ! self::is_sv_order( $child ) ) {
			return new WP_Error( 'zg_sv', 'Nejde o objednávku lihovin S&V.' );
		}
		$parent = $child->get_meta( '_zg_sv_parent' ) ? wc_get_order( $child->get_meta( '_zg_sv_parent' ) ) : null;

		// Objednávka jen označená (nebyla rozdělena) → jen zrušit označení.
		if ( ! $parent ) {
			$child->delete_meta_data( '_zg_sv_order' );
			$child->save();
			$child->add_order_note( 'S&V STOCK: označení zrušeno – objednávku vyřizuje a fakturuje Bombora group. Doklady z Eurofaktury se zákazníkovi opět zobrazují.' );
			self::resync_parent( $child );
			return $child;
		}

		self::no_emails( true );
		$names = array();
		foreach ( $child->get_items() as $item ) {
			$new = new WC_Order_Item_Product();
			$new->set_props(
				array(
					'name'         => $item->get_name(),
					'product_id'   => $item->get_product_id(),
					'variation_id' => $item->get_variation_id(),
					'quantity'     => $item->get_quantity(),
					'tax_class'    => $item->get_tax_class(),
					'subtotal'     => $item->get_subtotal(),
					'subtotal_tax' => $item->get_subtotal_tax(),
					'total'        => $item->get_total(),
					'total_tax'    => $item->get_total_tax(),
					'taxes'        => $item->get_taxes(),
				)
			);
			foreach ( $item->get_meta_data() as $m ) {
				$new->add_meta_data( $m->key, $m->value ); // vč. _reduced_stock → případné storno vrátí sklad správně
			}
			$parent->add_item( $new );
			$names[] = $item->get_quantity() . '× ' . $item->get_name();
		}
		$ship = $child->get_meta( '_zg_sv_moved_shipping' );
		if ( is_array( $ship ) ) {
			$s = new WC_Order_Item_Shipping();
			$s->set_method_title( $ship['title'] );
			$s->set_method_id( $ship['method_id'] );
			$s->set_instance_id( $ship['instance_id'] );
			$s->set_total( $ship['total'] );
			$s->set_taxes( $ship['taxes'] );
			$parent->add_item( $s );
		}
		self::recalc( $parent );
		$parent->delete_meta_data( '_zg_sv_child' );
		$parent->save();

		$warn = array();
		$efo  = $child->get_meta( '_zg_sv_ef_order' );
		if ( is_array( $efo ) && ! empty( $efo['number'] ) ) {
			$warn[] = 'v Eurofaktuře zůstala objednávka přijatá č. ' . $efo['number'] . ' (S&V) – stornujte ji';
		}
		$ef   = $child->get_meta( '_zg_sv_ef_invoice' );
		if ( $ef ) {
			$warn[] = 'v Eurofaktuře zůstala faktura pro S&V č. ' . $ef['number'] . ' – stornujte ji';
		}
		if ( self::invoices( $child ) ) {
			$warn[] = 'nahrané faktury S&V zůstaly u objednávky #' . $child->get_order_number() . ' v koši – zákazník je už nevidí';
		}
		if ( $child->get_meta( '_zg_sv_msg' ) ) {
			$warn[] = 'objednaný Messenger je potřeba zrušit u Messengeru';
		}
		$parent->add_order_note( 'S&V STOCK: lihoviny vráceny z objednávky #' . $child->get_order_number() . ' (' . implode( ', ', $names ) . ') – fakturuje Bombora group.' . ( $warn ? ' Pozor: ' . implode( '; ', $warn ) . '.' : '' ) );
		$child->add_order_note( 'S&V STOCK: položky vráceny do objednávky #' . $parent->get_order_number() . ', objednávka přesunuta do koše.' );
		$child->delete( false ); // koš; webhook Eurofaktury se nepošle (objednávka S&V)
		self::no_emails( false );

		self::resync_parent( $parent );
		$efc = $parent->get_meta( '_zg_ef_sales_order' );
		if ( is_array( $efc ) && ! empty( $efc['number'] ) ) {
			self::sync_ef_customer_order( $parent ); // vrátit lihoviny i do objednávky přijaté v Eurofaktuře
		}
		return $parent;
	}

	/**
	 * Přepočet částek objednávky po přesunu položek.
	 *
	 * calculate_totals( false ) sám nepřepočítá DPH objednávky (cart_tax, shipping_tax,
	 * řádky daně) – celkem by pak obsahovalo DPH ještě z doby před rozdělením.
	 * update_taxes() sečte DPH z položek a dopravy (sazby ani ceny položek nemění,
	 * nezávisí na adrese) a objednávku uloží; calculate_totals( false ) pak spočítá celkem.
	 */
	public static function recalc( WC_Order $order ) {
		if ( self::missing_tax( $order ) ) {
			// Položka zdanitelného produktu bez DPH → spočítat DPH podle sazby produktu a adresy
			// (respektuje osvobození od DPH objednávky, meta is_vat_exempt).
			$order->calculate_totals( true );
			return;
		}
		$order->update_taxes();
		$order->calculate_totals( false );
	}

	/** Má objednávka položku zdanitelného produktu s nulovou DPH (při zapnutých daních)? */
	private static function missing_tax( WC_Order $order ) {
		if ( ! wc_tax_enabled() || 'yes' === $order->get_meta( 'is_vat_exempt' ) ) {
			return false;
		}
		foreach ( $order->get_items() as $item ) {
			$p = $item instanceof WC_Order_Item_Product ? $item->get_product() : null;
			if ( $p && 'taxable' === $p->get_tax_status() && (float) $item->get_total() > 0 && abs( (float) $item->get_total_tax() ) < 0.001 ) {
				return true;
			}
		}
		return false;
	}

	/** Přepočítat obě části rozdělené objednávky; vrací [ ID => [ staré, nové ] ] u změněných. */
	public static function recalc_pair( WC_Order $order ) {
		$parent  = self::is_sv_order( $order ) ? self::parent( $order ) : $order;
		$child   = $parent ? self::child( $parent ) : null;
		$changed = array();
		foreach ( array_filter( array( $parent, $child ) ) as $o ) {
			$old = (float) $o->get_total();
			self::recalc( $o );
			$o->save();
			if ( abs( $old - (float) $o->get_total() ) > 0.004 ) {
				$changed[ $o->get_id() ] = array( $old, (float) $o->get_total() );
				$o->add_order_note( 'S&V STOCK: částky přepočítány po rozdělení – celkem ' . wc_format_decimal( $old, 2 ) . ' → ' . wc_format_decimal( $o->get_total(), 2 ) . ' ' . $o->get_currency() . '.' );
			}
		}
		if ( $parent && isset( $changed[ $parent->get_id() ] ) ) {
			self::resync_parent( $parent );
		}
		return $changed;
	}

	/** Jednorázově: opravit částky objednávek rozdělených před verzí 1.25.3 (DPH zůstávala v původní objednávce). */
	public static function migrate_totals() {
		if ( get_option( 'zg_b2b_sv_totals_fixed' ) || ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}
		update_option( 'zg_b2b_sv_totals_fixed', 1, false );
		$ids = wc_get_orders(
			array(
				'limit'      => -1,
				'return'     => 'ids',
				'status'     => 'any',
				'meta_query' => array( array( 'key' => '_zg_sv_child', 'compare' => 'EXISTS' ) ), // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		foreach ( $ids as $id ) {
			$o = wc_get_order( $id );
			if ( $o && self::child( $o ) ) {
				self::recalc_pair( $o );
			}
		}
	}

	private static function first_shipping( WC_Order $order ) {
		foreach ( $order->get_items( 'shipping' ) as $s ) {
			return $s;
		}
		return null;
	}

	/** Kopie dopravy z pokladny za 0 Kč (lihoviny se doručují zdarma). */
	private static function free_shipping_copy( WC_Order_Item_Shipping $s ) {
		$n = new WC_Order_Item_Shipping();
		$n->set_method_title( $s->get_method_title() );
		$n->set_method_id( $s->get_method_id() );
		$n->set_instance_id( $s->get_instance_id() );
		$n->set_total( 0 );
		$n->set_taxes( array( 'total' => array() ) );
		return $n;
	}

	/**
	 * Jednorázově: dřívější řádek „Messenger – S&V STOCK“ v objednávkách lihovin
	 * nahradit dopravou zvolenou v pokladně původní objednávky (0 Kč).
	 */
	public static function migrate_shipping_titles() {
		if ( get_option( 'zg_b2b_sv_ship_migrated' ) ) {
			return;
		}
		update_option( 'zg_b2b_sv_ship_migrated', 1, false );
		$ids = wc_get_orders(
			array(
				'limit'      => -1,
				'return'     => 'ids',
				'meta_query' => array( array( 'key' => '_zg_sv_parent', 'compare' => 'EXISTS' ) ), // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		foreach ( $ids as $id ) {
			$child  = wc_get_order( $id );
			$parent = $child ? wc_get_order( (int) $child->get_meta( '_zg_sv_parent' ) ) : null;
			if ( ! $child ) {
				continue;
			}
			foreach ( $child->get_items( 'shipping' ) as $sid => $s ) {
				if ( 'zg_sv_messenger' !== $s->get_method_id() ) {
					continue;
				}
				$child->remove_item( $sid );
				$src = $parent ? self::first_shipping( $parent ) : null;
				if ( $src ) {
					$child->add_item( self::free_shipping_copy( $src ) );
				}
				self::recalc( $child );
				$child->save();
				break;
			}
		}
	}

	/** Jednorázově: dřívější objednávky lihovin dostanou datum původní objednávky (+1 s). */
	public static function migrate_child_dates() {
		if ( get_option( 'zg_b2b_sv_dates_migrated' ) ) {
			return;
		}
		update_option( 'zg_b2b_sv_dates_migrated', 1, false );
		$ids = wc_get_orders(
			array(
				'limit'      => -1,
				'return'     => 'ids',
				'status'     => 'any',
				'meta_query' => array( array( 'key' => '_zg_sv_parent', 'compare' => 'EXISTS' ) ), // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		foreach ( $ids as $id ) {
			$child  = wc_get_order( $id );
			$parent = $child ? wc_get_order( (int) $child->get_meta( '_zg_sv_parent' ) ) : null;
			if ( $child && $parent && $parent->get_date_created() ) {
				$child->set_date_created( $parent->get_date_created()->getTimestamp() + 1 );
				$child->save();
			}
		}
	}

	/* ---------------------------------------------------------------------
	 * Administrace: seznam objednávek WooCommerce
	 * ------------------------------------------------------------------- */

	/** Pod číslem objednávky vazba na druhou část (HPOS i starší úložiště). */
	public static function admin_list_column( $column, $order ) {
		if ( 'order_number' !== $column ) {
			return;
		}
		$order = $order instanceof WC_Order ? $order : wc_get_order( $order );
		if ( ! $order ) {
			return;
		}
		$child  = self::child( $order );
		$parent = self::parent( $order );
		if ( $child ) {
			echo '<a class="zg-sv-adm-rel" href="' . esc_url( $child->get_edit_order_url() ) . '">↳ lihoviny #' . esc_html( $child->get_order_number() ) . ' · ' . esc_html( wc_get_order_status_name( $child->get_status() ) ) . '</a>';
		} elseif ( $parent ) {
			echo '<span class="zg-sv-adm-badge">Lihoviny S&amp;V</span> <a class="zg-sv-adm-rel" href="' . esc_url( $parent->get_edit_order_url() ) . '">k #' . esc_html( $parent->get_order_number() ) . '</a>';
		} elseif ( self::is_sv_order( $order ) ) {
			echo '<span class="zg-sv-adm-badge">Lihoviny S&amp;V</span>';
		}
	}

	public static function admin_list_legacy_column( $column, $post_id ) {
		self::admin_list_column( $column, $post_id );
	}

	/** Třída řádku pro objednávku lihovin (odsazení). */
	public static function admin_row_class( $classes, $order ) {
		if ( $order instanceof WC_Order && self::is_sv_order( $order ) ) {
			$classes[] = 'zg-sv-adm-child';
		}
		return $classes;
	}

	public static function admin_list_css() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->id, array( 'woocommerce_page_wc-orders', 'edit-shop_order' ), true ) ) {
			return;
		}
		echo '<style>
			.zg-sv-adm-rel{display:block;margin-top:3px;font-size:12px;color:#7a1f2b;text-decoration:none}
			.zg-sv-adm-rel:hover{text-decoration:underline}
			.zg-sv-adm-badge{display:inline-block;margin-top:3px;padding:1px 7px;border-radius:999px;background:#f6eced;color:#7a1f2b;font-size:11px;font-weight:600}
			.zg-sv-adm-badge + .zg-sv-adm-rel{display:inline;margin-left:4px}
			tr.zg-sv-adm-child td,tr.zg-sv-adm-child th{background:#fcf8f8}
			tr.zg-sv-adm-child th.check-column{box-shadow:inset 4px 0 0 #7a1f2b}
			tr.zg-sv-adm-child td.order_number{padding-left:28px}
		</style>';
		// Záloha, kdyby verze WooCommerce neměla filtr tříd řádku.
		echo '<script>document.addEventListener("DOMContentLoaded",function(){document.querySelectorAll(".zg-sv-adm-badge").forEach(function(b){var r=b.closest("tr");if(r){r.classList.add("zg-sv-adm-child");}});});</script>';
	}

	/** Číslo platné faktury, kterou k objednávce už vystavil plugin Eurofaktura.cz (jinak ''). */
	public static function issued_invoice( WC_Order $order ) {
		if ( ! class_exists( 'ZG_B2B_EF_Connector' ) || ! ZG_B2B_EF_Connector::available() ) {
			return '';
		}
		foreach ( ZG_B2B_EF_Connector::docs( $order, 10 * MINUTE_IN_SECONDS ) as $d ) {
			if ( 'invoice' === $d['kind'] && ! $d['cancelled'] ) {
				return $d['number'] ? $d['number'] : '?';
			}
		}
		return '';
	}

	/** Po rozdělení aktualizovat původní objednávku v Eurofaktuře (stejné jako tlačítko „Synchronizovat“). */
	private static function resync_parent( WC_Order $order ) {
		if ( ! class_exists( 'Eurofaktura_http_client' ) || ! function_exists( 'eurofaktura_map_order_for_request' ) || ! get_option( 'eurofaktura_connected' ) ) {
			return;
		}
		try {
			$r   = Eurofaktura_http_client::instance()->post_request( 'order.synchronize', eurofaktura_map_order_for_request( $order ), 10 );
			$msg = $r ? json_decode( (string) $r->getBody(), true ) : null;
			$txt = is_array( $msg ) && ! empty( $msg['message'] ) ? $msg['message'] : ( $r ? 'HTTP ' . $r->getStatusCode() : 'bez odpovědi' );
		} catch ( \Throwable $e ) {
			$txt = $e->getMessage();
		}
		$order->add_order_note( 'Eurofaktura.cz – synchronizace po rozdělení: ' . $txt . ' Zkontrolujte, že doklad na zákazníka už lihoviny neobsahuje.' );
	}

	/** Jde o požadavek REST API s klíčem Eurofaktury (popis klíče obsahuje „eurofaktura“, lze změnit filtrem)? */
	public static function is_ef_rest_request() {
		static $res = null;
		if ( null !== $res ) {
			return $res;
		}
		$res = false;
		if ( ! defined( 'REST_REQUEST' ) || ! REST_REQUEST ) {
			return $res;
		}
		$cands = array();
		// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput
		if ( ! empty( $_SERVER['PHP_AUTH_USER'] ) ) {
			$cands[] = wp_unslash( $_SERVER['PHP_AUTH_USER'] );
		}
		foreach ( array( 'consumer_key', 'oauth_consumer_key' ) as $k ) {
			if ( ! empty( $_GET[ $k ] ) ) {
				$cands[] = wp_unslash( $_GET[ $k ] );
			}
		}
		foreach ( array( 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION' ) as $h ) {
			if ( ! empty( $_SERVER[ $h ] ) && 0 === stripos( $_SERVER[ $h ], 'basic ' ) ) {
				$dec = base64_decode( substr( wp_unslash( $_SERVER[ $h ] ), 6 ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
				if ( $dec && false !== strpos( $dec, ':' ) ) {
					$cands[] = strstr( $dec, ':', true );
				}
			}
		}
		// phpcs:enable
		$cands = array_filter( array_map( 'sanitize_text_field', $cands ) );
		if ( ! $cands || ! function_exists( 'wc_api_hash' ) ) {
			return $res;
		}
		global $wpdb;
		$like   = '%' . $wpdb->esc_like( (string) apply_filters( 'zg_b2b_ef_rest_key_match', 'eurofaktura' ) ) . '%';
		$hashes = $wpdb->get_col( $wpdb->prepare( "SELECT consumer_key FROM {$wpdb->prefix}woocommerce_api_keys WHERE description LIKE %s", $like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( $cands as $ck ) {
			if ( in_array( wc_api_hash( $ck ), (array) $hashes, true ) ) {
				$res = true;
				break;
			}
		}
		return $res;
	}

	/** Seznam objednávek pro Eurofakturu bez objednávek lihovin. */
	public static function rest_hide_query( $args, $request ) {
		if ( ! self::is_ef_rest_request() ) {
			return $args;
		}
		$mq   = isset( $args['meta_query'] ) && is_array( $args['meta_query'] ) ? $args['meta_query'] : array();
		$mq[] = array(
			'relation' => 'OR',
			array( 'key' => '_zg_sv_order', 'compare' => 'NOT EXISTS' ),
			array( 'key' => '_zg_sv_order', 'value' => 'yes', 'compare' => '!=' ),
		);
		$args['meta_query'] = $mq; // phpcs:ignore WordPress.DB.SlowDBQuery
		return $args;
	}

	/** Jednotlivá objednávka lihovin pro Eurofakturu: „neexistuje“ (404). */
	public static function rest_hide_item( $response, $order, $request ) {
		if ( $order instanceof WC_Order && 'yes' === $order->get_meta( '_zg_sv_order' ) && self::is_ef_rest_request() ) {
			return new WP_Error( 'woocommerce_rest_shop_order_invalid_id', 'Invalid ID.', array( 'status' => 404 ) );
		}
		return $response;
	}

	/** Plugin Eurofaktura.cz nesmí dostat objednávku lihovin (fakturovalo by se zákazníkovi). */
	public static function block_ef_webhook( $should, $webhook, $arg ) {
		if ( ! $should || ! $webhook || ! self::is_ef_webhook( $webhook ) ) {
			return $should;
		}
		$id    = is_numeric( $arg ) ? (int) $arg : ( is_array( $arg ) && isset( $arg['id'] ) ? (int) $arg['id'] : 0 );
		$order = $id ? wc_get_order( $id ) : null;
		return $order && 'yes' === $order->get_meta( '_zg_sv_order' ) ? false : $should;
	}

	/** Webhook do Eurofaktury: vybraný v pluginu, nebo jakýkoli se stejným hostem / s doménou Eurofaktury. */
	private static function is_ef_webhook( $webhook ) {
		$url  = (string) $webhook->get_delivery_url();
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( preg_match( '/eurofaktura|e-racuni|eracuni/', $host ) ) {
			return true;
		}
		$main_id = (int) get_option( 'eurofaktura_webhook_id' );
		if ( ! $main_id ) {
			return false;
		}
		if ( $main_id === (int) $webhook->get_id() ) {
			return true;
		}
		$main = wc_get_webhook( $main_id );
		return $main && $host && strtolower( (string) wp_parse_url( $main->get_delivery_url(), PHP_URL_HOST ) ) === $host;
	}

	/* ---------------------------------------------------------------------
	 * 2. Faktura Bombora → S&V (Eurofaktura API)
	 * ------------------------------------------------------------------- */

	/** documentID partnera S&V v adresáři Eurofaktury (podle IČO, cache 30 dní). */
	public static function ef_partner_id() {
		$ico = preg_replace( '/\D/', '', (string) zg_b2b_opt( 'sv_ico' ) );
		if ( ! $ico ) {
			return '';
		}
		$cache = get_option( 'zg_b2b_sv_ef_partner' );
		if ( is_array( $cache ) && $cache['ico'] === $ico && time() - (int) $cache['t'] < 30 * DAY_IN_SECONDS ) {
			return (string) $cache['id'];
		}
		$res = ZG_B2B_EF_Client::call( 'PartnerList', array( 'taxNumber' => $ico ) );
		if ( is_wp_error( $res ) ) {
			return is_array( $cache ) ? (string) $cache['id'] : '';
		}
		$id = '';
		foreach ( ZG_B2B_EF_Client::find_list( $res ) ? ZG_B2B_EF_Client::find_list( $res ) : (array) $res as $p ) {
			if ( is_array( $p ) && ! empty( $p['documentID'] ) && isset( $p['taxID'] ) && preg_replace( '/\D/', '', (string) $p['taxID'] ) === $ico ) {
				$id = (string) $p['documentID'];
				break;
			}
		}
		update_option( 'zg_b2b_sv_ef_partner', array( 'ico' => $ico, 'id' => $id, 't' => time() ), false );
		if ( ! $id ) {
			ZG_B2B_EF_Client::log( 'S&V: partner s IČO ' . $ico . ' v adresáři Eurofaktury nenalezen – faktura se vystaví s údaji z nastavení.', 'warning' );
		}
		return $id;
	}

	/** Poznámka na fakturu Bombora → S&V: konečný zákazník, provozovna, doručení, kontakt. */
	public static function end_customer_note( WC_Order $order ) {
		$parent = self::parent( $order );
		$src    = $parent ? $parent : $order;
		$ico    = $src->get_meta( '_' . zg_b2b_opt( 'ico_meta' ) );
		$dic    = $src->get_meta( '_' . zg_b2b_opt( 'dic_meta' ) );
		$cid    = $src->get_customer_id();
		if ( $cid ) {
			$ico = $ico ? $ico : get_user_meta( $cid, zg_b2b_opt( 'ico_meta' ), true );
			$dic = $dic ? $dic : get_user_meta( $cid, zg_b2b_opt( 'dic_meta' ), true );
		}
		$ids   = trim( ( $ico ? 'IČO ' . $ico : '' ) . ( $ico && $dic ? ', ' : '' ) . ( $dic ? 'DIČ ' . $dic : '' ) );
		$seat  = implode( ', ', array_filter( array( trim( $src->get_billing_address_1() . ' ' . $src->get_billing_address_2() ), trim( $src->get_billing_postcode() . ' ' . $src->get_billing_city() ) ) ) );
		$lines = array( 'Konečný zákazník:', '' );
		$name  = $src->get_billing_company() ? $src->get_billing_company() : trim( $src->get_billing_first_name() . ' ' . $src->get_billing_last_name() );
		if ( $name ) {
			$lines[] = $name;
		}
		if ( $ids ) {
			$lines[] = $ids;
		}
		if ( $seat ) {
			$lines[] = 'Sídlo: ' . $seat;
		}
		if ( $order->has_shipping_address() ) {
			$lines[] = 'Doručení (provozovna): ' . implode(
				', ',
				array_filter(
					array(
						$order->get_shipping_company(),
						trim( $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name() ),
						trim( $order->get_shipping_address_1() . ' ' . $order->get_shipping_address_2() ),
						trim( $order->get_shipping_postcode() . ' ' . $order->get_shipping_city() ),
					)
				)
			);
		}
		$contact = array_filter( array( trim( $src->get_billing_first_name() . ' ' . $src->get_billing_last_name() ), $order->get_shipping_phone() ? $order->get_shipping_phone() : $src->get_billing_phone(), $src->get_billing_email() ) );
		if ( $contact ) {
			$lines[] = '';
			$lines[] = 'Kontakt:';
			foreach ( $contact as $c ) {
				$lines[] = $c;
			}
		}
		if ( $order->get_customer_note() ) {
			$lines[] = '';
			$lines[] = 'Poznámka zákazníka: ' . $order->get_customer_note();
		}
		$lines[] = '';
		$lines[] = '---';
		$lines[] = 'Objednávka e-shopu: #' . $order->get_order_number() . ( $parent ? ' (oddělena z #' . $parent->get_order_number() . ')' : '' ) . ', platba: ' . $order->get_payment_method_title();
		return implode( "\n", $lines );
	}

	/** Výchozí splatnost faktury S&V: dnes + nastavený počet dní (výchozí 10). */
	public static function default_due() {
		$days = (int) zg_b2b_opt( 'sv_due_days' );
		return wp_date( 'Y-m-d', time() + max( 1, $days ? $days : 14 ) * DAY_IN_SECONDS );
	}

	/** Stav platby zákazníka u objednávky lihovin – ručně (S&V fakturuje mimo Eurofakturu Bombory). */
	public static function save_payment( $order_id ) {
		if ( ! isset( $_POST['zg_sv_pay_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['zg_sv_pay_nonce'] ) ), 'zg_sv_pay' ) || ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order || ! self::is_sv_order( $order ) ) {
			return;
		}
		$state = isset( $_POST['zg_sv_pay_state'] ) ? sanitize_key( wp_unslash( $_POST['zg_sv_pay_state'] ) ) : '';
		$due   = isset( $_POST['zg_sv_pay_due'] ) ? sanitize_text_field( wp_unslash( $_POST['zg_sv_pay_due'] ) ) : '';
		self::set_payment( $order, $state, $due );
		$num = isset( $_POST['zg_sv_inv_number'] ) ? sanitize_text_field( wp_unslash( $_POST['zg_sv_inv_number'] ) ) : '';
		if ( '' !== $num && ! $order->get_meta( '_zg_sv_ef_invoice' ) ) {
			$order->update_meta_data( '_zg_sv_ef_invoice', array( 'number' => $num, 'date' => '', 'id' => '' ) );
			$order->save();
			$order->add_order_note( 'S&V STOCK: číslo faktury pro S&V zadáno ručně – ' . $num . '.' );
		}
	}

	/** Uloží ruční stav platby (stejná struktura jako stav z Eurofaktury, zobrazuje ZG_B2B_EF_Payments). */
	public static function set_payment( WC_Order $order, $state, $due = '' ) {
		$old = $order->get_meta( '_zg_ef_pay' );
		if ( ! in_array( $state, array( 'unpaid', 'paid' ), true ) ) {
			if ( $old ) {
				$order->delete_meta_data( '_zg_ef_pay' );
				$order->save_meta_data();
			}
			return;
		}
		$due   = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $due ) ? $due : ( 'unpaid' === $state ? ( is_array( $old ) && ! empty( $old['due'] ) ? $old['due'] : self::default_due() ) : '' );
		$total = (float) $order->get_total();
		$st    = array(
			'state'    => $state,
			'total'    => $total,
			'paid'     => 'paid' === $state ? $total : 0.0,
			'left'     => 'paid' === $state ? 0.0 : $total,
			'currency' => $order->get_currency(),
			'due'      => $due,
			'paid_on'  => 'paid' === $state ? ( is_array( $old ) && 'paid' === $old['state'] && ! empty( $old['paid_on'] ) ? $old['paid_on'] : current_time( 'Y-m-d' ) ) : '',
			'doc'      => '',
			'kind'     => 'sv',
			'manual'   => true,
			'checked'  => time(),
		);
		if ( ! is_array( $old ) || $old['state'] !== $st['state'] || $old['due'] !== $st['due'] ) {
			$order->add_order_note( 'S&V STOCK: stav platby zákazníka nastaven ručně na „' . ( 'paid' === $state ? 'Zaplaceno' : 'Nezaplaceno' ) . '“' . ( $due && 'unpaid' === $state ? ', splatnost ' . $due : '' ) . '.' );
		}
		$order->update_meta_data( '_zg_ef_pay', $st );
		$order->save_meta_data();
	}

	/** Doklad pro Eurofakturu: odběratel S&V, položky 1:1 z objednávky, sklad S&V, konečný zákazník v poznámce. */
	private static function ef_doc( WC_Order $order ) {
		// Položky 1:1 z objednávky (cena bez DPH po slevách), bez dopravy.
		$items = array();
		foreach ( $order->get_items() as $item ) {
			$qty = (float) $item->get_quantity();
			if ( $qty <= 0 ) {
				continue;
			}
			$net = (float) $item->get_total();
			$row = array(
				'description'   => $item->get_name(),
				'quantity'      => $qty,
				'unit'          => 'ks',
				'netPrice'      => round( $net / $qty, 4 ),
				'vatPercentage' => abs( $net ) > 0.0001 ? round( (float) $item->get_total_tax() / $net * 100 ) : 0,
				'currency'      => $order->get_currency(),
			);
			$p = $item->get_product();
			if ( 'yes' === zg_b2b_opt( 'ef_send_sku' ) && $p && $p->get_sku() ) {
				$row['productCode'] = $p->get_sku();
			}
			$items[] = $row;
		}
		$doc = array(
			'date'             => current_time( 'Y-m-d' ),
			'documentCurrency' => $order->get_currency(),
			'type'             => 'Gross', // B2B: ceny bez DPH
			'methodOfPayment'  => 'BankTransfer',
			'paymentDueDate'   => gmdate( 'Y-m-d', time() + 14 * DAY_IN_SECONDS ),
			'status'           => 'IssuedInvoice',
			'orderReference'   => self::ef_reference( $order ),
			'Items'            => $items,
		);
		// Odběratel = S&V STOCK. Pokud je v adresáři Eurofaktury (podle IČO), napojí se na partnera –
		// Eurofaktura doplní IČO, DIČ a sídlo z adresáře.
		$partner = self::ef_partner_id();
		if ( $partner ) {
			$doc['buyerDocumentID'] = $partner;
		}
		$doc['buyerName']       = (string) zg_b2b_opt( 'sv_name' );
		$doc['buyerStreet']     = trim( zg_b2b_opt( 'sv_street' ) . ' ' . zg_b2b_opt( 'sv_house' ) );
		$doc['buyerPostalCode'] = (string) zg_b2b_opt( 'sv_zip' );
		$doc['buyerCity']       = (string) zg_b2b_opt( 'sv_city' );
		$doc['buyerCountry']    = 'CZ';
		if ( zg_b2b_opt( 'sv_dic' ) ) {
			$doc['buyerTaxNumber']       = (string) zg_b2b_opt( 'sv_dic' );
			$doc['buyerVatRegistration'] = 'Registered';
		}
		// Konečný zákazník do poznámky (pro S&V a pro dohledání).
		$doc['remarks'] = self::end_customer_note( $order );

		$wf = zg_b2b_opt( 'sv_ef_wh_field' );
		$wv = zg_b2b_opt( 'sv_ef_wh_value' );
		if ( $wf && $wv ) {
			if ( 'item:' === substr( $wf, 0, 5 ) ) { // sklad na položce
				foreach ( $doc['Items'] as &$it ) {
					$it[ substr( $wf, 5 ) ] = $wv;
				}
				unset( $it );
			} else {
				$doc[ $wf ] = $wv;
			}
		}
		return $doc;
	}

	/**
	 * Vytvoří doklad v Eurofaktuře. Odmítne-li Eurofaktura dnešní datum, protože v číselné
	 * řadě už je doklad s pozdějším datem („Document cannot be issued retroactively…“),
	 * zopakuje se jednou s tímto datem (splatnost se posune o stejný počet dní).
	 */
	private static function ef_create( $method, $key, array $doc, WC_Order $order, array $extra = array() ) {
		$result = ZG_B2B_EF_Client::call( $method, $extra + array( $key => $doc ) );
		if ( ! is_wp_error( $result ) ) {
			return $result;
		}
		$min = self::ef_min_date( $result->get_error_message() );
		if ( ! $min || $min <= $doc['date'] ) {
			return $result;
		}
		$shift = strtotime( $min ) - strtotime( $doc['date'] );
		$old   = $doc['date'];
		$doc['date'] = $min;
		if ( ! empty( $doc['paymentDueDate'] ) ) {
			$doc['paymentDueDate'] = gmdate( 'Y-m-d', strtotime( $doc['paymentDueDate'] ) + $shift );
		}
		$retry = ZG_B2B_EF_Client::call( $method, $extra + array( $key => $doc ) );
		if ( ! is_wp_error( $retry ) ) {
			$order->add_order_note( 'S&V STOCK: Eurofaktura nedovolila datum ' . $old . ' (v číselné řadě už je doklad s pozdějším datem) – doklad vystaven s datem ' . $min . '.' );
		}
		return $retry;
	}

	/** Nejbližší povolené datum z chyby Eurofaktury („Documents from date: 12/01/2026“) → Y-m-d. */
	private static function ef_min_date( $msg ) {
		if ( preg_match( '#from date:\s*(\d{1,2})/(\d{1,2})/(\d{4})#i', $msg, $m ) ) {
			return sprintf( '%04d-%02d-%02d', $m[3], $m[1], $m[2] );
		}
		if ( preg_match( '#from date:\s*(\d{1,2})\.\s*(\d{1,2})\.\s*(\d{4})#i', $msg, $m ) ) {
			return sprintf( '%04d-%02d-%02d', $m[3], $m[2], $m[1] );
		}
		if ( preg_match( '#from date:\s*(\d{4}-\d{2}-\d{2})#i', $msg, $m ) ) {
			return $m[1];
		}
		return '';
	}

	/**
	 * Objednávka přijatá v Eurofaktuře (SalesOrder) pro objednávku lihovin – aby byla
	 * v Eurofaktuře vidět hned po rozdělení. Odběratel S&V, nefakturuje se zákazníkovi.
	 *
	 * @return string|WP_Error  Číslo objednávky v Eurofaktuře.
	 */
	/** Číslo objednávky lihovin v dokladech; starší (číslo = ID) „VO-<původní objednávka>-SV“. */
	private static function ef_reference( WC_Order $order ) {
		$ref = ZG_B2B_EF_Documents::order_reference( $order );
		if ( 0 !== strpos( $ref, 'VO-' ) ) {
			return $ref;
		}
		return 'VO-' . ( self::parent( $order ) ? self::parent( $order )->get_order_number() : $order->get_order_number() ) . '-SV';
	}

	/** Číslo z modulu Číslování objednávek (Bombora Manager), pokud objednávka ještě žádné nemá. */
	private static function assign_number( WC_Order $order ) {
		if ( class_exists( 'Bombora\\Manager\\Order_Numbers' ) && \Bombora\Manager\Order_Numbers::enabled() && '' === (string) $order->get_meta( '_bombora_order_number' ) ) {
			\Bombora\Manager\Order_Numbers::maybe_assign( $order->get_id() );
		}
	}

	/**
	 * Objednávka přijatá v Eurofaktuře se STEJNÝM číslem jako ve WooCommerce (SalesOrderImport).
	 * Nepřijme-li Eurofaktura číslo, založí se s číslem z řady Eurofaktury (SalesOrderCreate).
	 *
	 * @return string|WP_Error  Číslo v Eurofaktuře.
	 */
	private static function ef_order_put( WC_Order $order, array $doc, $meta_key, $note ) {
		$wc_number = (string) $order->get_order_number();
		// Existuje už v Eurofaktuře objednávka se stejným číslem (např. ji přeneslo napojení e-shopu)?
		$found = ZG_B2B_EF_Client::call( 'SalesOrderGet', array( 'number' => $wc_number ) );
		$found = is_wp_error( $found ) ? array() : (array) $found;
		if ( ZG_B2B_EF_Client::find( $found, array( 'number' ) ) ) {
			$buyer = (string) ZG_B2B_EF_Client::find( $found, array( 'buyerName' ) );
			$fdate = (string) ZG_B2B_EF_Client::find( $found, array( 'date' ) );
			$fid   = (string) ZG_B2B_EF_Client::find( $found, array( 'documentID' ) );
			if ( '_zg_sv_ef_order' === $meta_key && false === mb_stripos( $buyer, 'S & V' ) && false === mb_stripos( $buyer, 'S&V' ) ) {
				$order->add_order_note( 'Eurofaktura: objednávka č. ' . $wc_number . ' už v Eurofaktuře existuje s odběratelem „' . $buyer . '“ (přenesena napojením e-shopu). Smažte ji v Eurofaktuře a pak klikněte na „Založit v Eurofaktuře“.' );
				return new WP_Error( 'zg_sv', 'Objednávka už v Eurofaktuře existuje s jiným odběratelem.' );
			}
			$order->update_meta_data( $meta_key, array( 'number' => $wc_number, 'date' => substr( $fdate, 0, 10 ), 'id' => $fid ) );
			$order->save();
			$order->add_order_note( 'Eurofaktura: objednávka č. ' . $wc_number . ' už v Eurofaktuře je (odběratel ' . $buyer . ') – nic se nezakládá.' );
			return $wc_number;
		}
		$doc['number'] = $wc_number;
		$result        = ZG_B2B_EF_Client::call( 'SalesOrderImport', array( 'importType' => 'createOrUpdate', 'SalesOrder' => $doc ) );
		if ( is_wp_error( $result ) ) {
			$import_err = $result->get_error_message();
			unset( $doc['number'] );
			$result = self::ef_create( 'SalesOrderCreate', 'SalesOrder', $doc, $order, array( 'apiTransactionId' => 'vo-' . $order->get_id() . '-' . $meta_key ) );
			if ( is_wp_error( $result ) ) {
				$order->add_order_note( 'Eurofaktura: objednávku přijatou se nepodařilo založit – ' . $result->get_error_message() . ' (import s číslem ' . $wc_number . ': ' . $import_err . ')' );
				return $result;
			}
			$order->add_order_note( 'Eurofaktura nepřijala číslo e-shopu ' . $wc_number . ' (' . $import_err . ') – objednávka založena s číslem z řady Eurofaktury.' );
		}
		$number = (string) ZG_B2B_EF_Client::find( $result, array( 'number', 'documentNumber' ) );
		$number = '' !== $number ? $number : $wc_number;
		$date   = (string) ZG_B2B_EF_Client::find( $result, array( 'date', 'documentDate' ) );
		$id     = (string) ZG_B2B_EF_Client::find( $result, array( 'documentID', 'documentId' ) );
		$order->update_meta_data( $meta_key, array( 'number' => $number, 'date' => substr( $date ? $date : current_time( 'Y-m-d' ), 0, 10 ), 'id' => $id ) );
		$order->save();
		$order->add_order_note( sprintf( $note, $number ) );
		return $number;
	}

	/**
	 * Přečíslovat objednávku přijatou v Eurofaktuře na číslo z e-shopu: založí novou se stejným
	 * číslem jako ve WooCommerce a původní (číslo z řady Eurofaktury) smaže.
	 */
	public static function ef_renumber( WC_Order $order ) {
		$key = self::is_sv_order( $order ) ? '_zg_sv_ef_order' : '_zg_ef_sales_order';
		$old = $order->get_meta( $key );
		if ( ! is_array( $old ) || empty( $old['number'] ) || (string) $old['number'] === (string) $order->get_order_number() ) {
			return;
		}
		$order->delete_meta_data( $key );
		$order->save();
		$new = '_zg_sv_ef_order' === $key ? self::create_ef_order( $order ) : self::sync_ef_customer_order( $order );
		if ( is_wp_error( $new ) || (string) $new === (string) $old['number'] || (string) $new !== (string) $order->get_order_number() ) {
			if ( is_wp_error( $new ) ) {
				$order->update_meta_data( $key, $old ); // nic se nezměnilo
				$order->save();
			}
			$order->add_order_note( 'Eurofaktura: přečíslování se nepodařilo, původní objednávka přijatá č. ' . $old['number'] . ' zůstává' . ( is_wp_error( $new ) ? '.' : ' – v Eurofaktuře může být navíc nová objednávka č. ' . $new . ', jednu stornujte ručně.' ) );
			return;
		}
		$del = ZG_B2B_EF_Client::call( 'SalesOrderDelete', array_filter( array( 'number' => $old['number'], 'date' => $old['date'] ) ) );
		$order->add_order_note( is_wp_error( $del )
			? 'Eurofaktura: nová objednávka č. ' . $new . ' založena, starou č. ' . $old['number'] . ' se nepodařilo smazat (' . $del->get_error_message() . ') – smažte ji ručně.'
			: 'Eurofaktura: objednávka přečíslována ' . $old['number'] . ' → ' . $new . ' (stará smazána).' );
	}

	/** Jednorázově: objednávky lihovin, které převzaly číslo původní objednávky, dostanou vlastní číslo. */
	public static function migrate_child_numbers() {
		if ( get_option( 'zg_b2b_sv_numbers_fixed' ) || ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}
		update_option( 'zg_b2b_sv_numbers_fixed', 1, false );
		$ids = wc_get_orders(
			array(
				'limit'      => -1,
				'return'     => 'ids',
				'status'     => 'any',
				'meta_query' => array( array( 'key' => '_zg_sv_parent', 'compare' => 'EXISTS' ) ), // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		foreach ( $ids as $id ) {
			$child  = wc_get_order( $id );
			$parent = $child ? self::parent( $child ) : null;
			if ( ! $child || ! $parent ) {
				continue;
			}
			$cn = (string) $child->get_meta( '_bombora_order_number' );
			if ( '' !== $cn && $cn === (string) $parent->get_meta( '_bombora_order_number' ) ) {
				$child->delete_meta_data( '_bombora_order_number' );
				$child->save_meta_data();
				self::assign_number( $child );
				$child = wc_get_order( $id );
				$child->add_order_note( 'Číslo objednávky: dříve převzaté číslo ' . $cn . ' z původní objednávky nahrazeno vlastním číslem ' . $child->get_order_number() . '.' );
			}
		}
	}

	public static function create_ef_order( WC_Order $order ) {
		$ex = $order->get_meta( '_zg_sv_ef_order' );
		if ( is_array( $ex ) && ! empty( $ex['number'] ) ) {
			return $ex['number'];
		}
		if ( ! class_exists( 'ZG_B2B_EF_Client' ) || ! ZG_B2B_EF_Client::configured() ) {
			return new WP_Error( 'zg_sv', 'Eurofaktura API není nastavené.' );
		}
		$doc = self::ef_doc( $order );
		unset( $doc['status'] );
		$doc = apply_filters( 'zg_b2b_sv_ef_order', $doc, $order );
		return self::ef_order_put( $order, $doc, '_zg_sv_ef_order', 'S&V STOCK: v Eurofaktuře založena objednávka přijatá č. %s (odběratel S&V STOCK).' );
	}

	/**
	 * Původní objednávka (zboží Bombora) jako objednávka přijatá v Eurofaktuře – odběratel = zákazník,
	 * číslo objednávky stejné jako u proformy (faktura vystavená z ní se pak spáruje).
	 * Existuje-li už, aktualizují se položky (po rozdělení bez lihovin). Faktura se nevystavuje.
	 *
	 * @return string|WP_Error  Číslo objednávky v Eurofaktuře.
	 */
	public static function sync_ef_customer_order( WC_Order $order ) {
		if ( ! class_exists( 'ZG_B2B_EF_Client' ) || ! ZG_B2B_EF_Client::configured() || ! class_exists( 'ZG_B2B_EF_Documents' ) ) {
			return new WP_Error( 'zg_sv', 'Eurofaktura API není nastavené.' );
		}
		$params = ZG_B2B_EF_Documents::build_params( $order );
		$doc    = null;
		foreach ( $params as $k => $v ) {
			if ( is_array( $v ) && isset( $v['Items'] ) ) {
				$doc = $v;
				break;
			}
		}
		if ( ! $doc ) {
			return new WP_Error( 'zg_sv', 'Nepodařilo se sestavit doklad.' );
		}
		unset( $doc['status'], $doc['validUntil'] );
		$doc = apply_filters( 'zg_b2b_ef_customer_order', $doc, $order );
		$ex  = $order->get_meta( '_zg_ef_sales_order' );

		if ( is_array( $ex ) && ! empty( $ex['number'] ) ) {
			$upd = array(
				'number' => $ex['number'],
				'Items'  => $doc['Items'],
			);
			$r = ZG_B2B_EF_Client::call( 'SalesOrderUpdate', array( 'SalesOrder' => $upd ) );
			$order->add_order_note( is_wp_error( $r )
				? 'Eurofaktura: objednávku přijatou č. ' . $ex['number'] . ' se nepodařilo aktualizovat – ' . $r->get_error_message() . ' Upravte položky ručně v Eurofaktuře.'
				: 'Eurofaktura: objednávka přijatá č. ' . $ex['number'] . ' aktualizována (položky podle e-shopu).' );
			return is_wp_error( $r ) ? $r : $ex['number'];
		}

		return self::ef_order_put( $order, $doc, '_zg_ef_sales_order', 'Eurofaktura: založena objednávka přijatá č. %s (bez faktury – fakturuje se ručně).' );
	}

	/** Tlačítko pro vystavení faktury Bombora → S&V přes API (výchozí vypnuto – faktury ručně v Eurofaktuře). */
	public static function invoice_button() {
		return 'yes' === zg_b2b_opt( 'sv_ef_invoice' );
	}

	public static function create_ef_invoice( WC_Order $order ) {
		if ( $order->get_meta( '_zg_sv_ef_invoice' ) ) {
			return new WP_Error( 'zg_sv', 'Faktura pro S&V už existuje.' );
		}
		$doc    = self::ef_doc( $order );
		$doc    = apply_filters( 'zg_b2b_sv_ef_invoice', $doc, $order );
		$result = self::ef_create( 'SalesInvoiceCreate', 'SalesInvoice', $doc, $order );
		if ( is_wp_error( $result ) ) {
			$order->add_order_note( 'S&V STOCK: fakturu pro S&V se nepodařilo vytvořit – ' . $result->get_error_message() );
			return $result;
		}
		$number = (string) ZG_B2B_EF_Client::find( $result, array( 'number', 'documentNumber' ) );
		$date   = (string) ZG_B2B_EF_Client::find( $result, array( 'date', 'documentDate' ) );
		$id     = (string) ZG_B2B_EF_Client::find( $result, array( 'documentID', 'documentId' ) );
		$order->update_meta_data( '_zg_sv_ef_invoice', array( 'number' => $number, 'date' => substr( $date, 0, 10 ), 'id' => $id ) );
		$order->save();
		$order->add_order_note( 'S&V STOCK: v Eurofaktuře vystavena faktura pro S&V č. ' . $number . '.' );

		// PDF ke kontrole e-mailem.
		$pdf_res = ZG_B2B_EF_Client::call( 'SalesInvoiceGetPDF', $id ? array( 'documentID' => $id ) : array_filter( array( 'number' => $number, 'date' => substr( $date, 0, 10 ) ) ), 45 );
		$pdf     = is_wp_error( $pdf_res ) ? null : ZG_B2B_EF_Client::find_pdf( $pdf_res );
		$files   = array();
		if ( $pdf ) {
			$tmp = trailingslashit( get_temp_dir() ) . sanitize_file_name( 'Faktura-SV-' . $number . '.pdf' );
			file_put_contents( $tmp, $pdf ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			$files[] = $tmp;
		}
		$to   = zg_b2b_opt( 'sv_invoice_to' ) ? zg_b2b_opt( 'sv_invoice_to' ) : zg_b2b_contact_email();
		$html = '<p>Faktura č. <strong>' . esc_html( $number ) . '</strong> pro S&amp;V STOCK k objednávce lihovin <strong>#' . esc_html( $order->get_order_number() ) . '</strong> (zákazník: ' . esc_html( $order->get_billing_company() ) . ').</p>'
			. '<p>Po kontrole ji přepošlete S&amp;V STOCK. <a href="' . esc_url( $order->get_edit_order_url() ) . '">Otevřít objednávku</a></p>';
		WC()->mailer()->send( $to, 'Faktura pro S&V STOCK č. ' . $number . ' – objednávka #' . $order->get_order_number(), WC()->mailer()->wrap_message( 'Faktura pro S&V STOCK', $html ), array( 'Content-Type: text/html; charset=UTF-8' ), $files );
		foreach ( $files as $f ) {
			wp_delete_file( $f );
		}
		return $number;
	}

	/* ---------------------------------------------------------------------
	 * 3. Faktury S&V pro zákazníka (nahrané PDF)
	 * ------------------------------------------------------------------- */

	private static function storage_dir() {
		$up  = wp_upload_dir();
		$dir = trailingslashit( $up['basedir'] ) . 'zg-b2b-docs';
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
			// phpcs:disable WordPress.WP.AlternativeFunctions
			file_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" );
			file_put_contents( $dir . '/index.php', "<?php // Silence.\n" );
			// phpcs:enable
		}
		return $dir;
	}

	public static function invoices( WC_Order $order ) {
		$list = $order->get_meta( '_zg_sv_invoices' );
		return is_array( $list ) ? $list : array();
	}

	/** Odkazy pro zákazníka (sloupec Doklady / detail objednávky). */
	public static function doc_links( WC_Order $order ) {
		$links = array();
		foreach ( self::invoices( $order ) as $i => $inv ) {
			$links[] = array(
				'url'       => ZG_B2B_EF_Documents::download_url( $order, 'sv', (string) $i ),
				'label'     => trim( __( 'Faktura', 'zg-b2b' ) . ' ' . $inv['number'] ),
				'cancelled' => false,
				'hint'      => __( 'Faktura od S&V STOCK s.r.o. (lihoviny).', 'zg-b2b' ),
			);
		}
		return $links;
	}

	public static function stream_invoice( WC_Order $order, $index ) {
		$list = self::invoices( $order );
		$inv  = isset( $list[ (int) $index ] ) ? $list[ (int) $index ] : null;
		if ( ! $inv || empty( $inv['file'] ) || ! file_exists( $inv['file'] ) ) {
			wp_die( esc_html__( 'Doklad není k dispozici.', 'zg-b2b' ), '', array( 'response' => 404 ) );
		}
		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( 'Faktura-' . ( $inv['number'] ? $inv['number'] : $order->get_order_number() ) . '.pdf' ) . '"' );
		header( 'Content-Length: ' . filesize( $inv['file'] ) );
		readfile( $inv['file'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}

	public static function admin_upload() {
		$order_id = isset( $_POST['order'] ) ? absint( $_POST['order'] ) : 0;
		check_admin_referer( 'zg_b2b_sv_upload_' . $order_id );
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_die( 'Nedostatečná oprávnění.' );
		}
		$order = wc_get_order( $order_id );
		$back  = wp_get_referer() ? wp_get_referer() : admin_url();
		if ( ! $order || empty( $_FILES['zg_sv_pdf']['tmp_name'] ) ) {
			wp_safe_redirect( $back );
			exit;
		}
		self::flash_start( $order );
		$tmp  = $_FILES['zg_sv_pdf']['tmp_name']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$head = file_get_contents( $tmp, false, null, 0, 4 ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( '%PDF' !== $head ) {
			$order->add_order_note( 'S&V STOCK: nahraný soubor není PDF – neuloženo.' );
			wp_safe_redirect( $back );
			exit;
		}
		$number = isset( $_POST['zg_sv_number'] ) ? sanitize_text_field( wp_unslash( $_POST['zg_sv_number'] ) ) : '';
		$path   = self::storage_dir() . '/' . $order->get_id() . '-sv-' . wp_generate_password( 24, false ) . '.pdf';
		move_uploaded_file( $tmp, $path );
		$list   = self::invoices( $order );
		$list[] = array( 'file' => $path, 'number' => $number, 'date' => current_time( 'Y-m-d' ) );
		$order->update_meta_data( '_zg_sv_invoices', $list );
		$order->save();
		$order->add_order_note( 'S&V STOCK: nahrána faktura S&V' . ( $number ? ' č. ' . $number : '' ) . ' – zákazník ji vidí v Můj účet.' );
		$due = isset( $_POST['zg_sv_due'] ) ? sanitize_text_field( wp_unslash( $_POST['zg_sv_due'] ) ) : '';
		$due = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $due ) ? $due : self::default_due(); // prázdné = automaticky
		$cur = $order->get_meta( '_zg_ef_pay' );
		if ( ! empty( $_POST['zg_sv_paid'] ) ) {
			self::set_payment( $order, 'paid' );
		} elseif ( ! is_array( $cur ) || 'paid' !== $cur['state'] ) {
			self::set_payment( $order, 'unpaid', $due );
		}

		if ( ! empty( $_POST['zg_sv_mail'] ) ) {
			zg_b2b_in_language(
				(string) $order->get_meta( 'wpml_language' ),
				function () use ( $order, $number, $path ) {
					$html = '<p>' . sprintf( esc_html__( 'Dobrý den, v příloze posíláme fakturu %1$s k objednávce č. %2$s (lihoviny, fakturuje S&V STOCK s.r.o.).', 'zg-b2b' ), '<strong>' . esc_html( $number ) . '</strong>', esc_html( $order->get_order_number() ) ) . '</p>'
						. '<p>' . esc_html__( 'Fakturu najdete také v sekci Můj účet → Objednávky.', 'zg-b2b' ) . '</p>';
					$mailer = WC()->mailer();
					$mailer->send( $order->get_billing_email(), sprintf( __( 'Faktura k objednávce č. %s', 'zg-b2b' ), $order->get_order_number() ), $mailer->wrap_message( __( 'Faktura', 'zg-b2b' ), $html ), array( 'Content-Type: text/html; charset=UTF-8', 'Reply-To: ' . zg_b2b_contact_email() ), array( $path ) );
				}
			);
			$order->add_order_note( 'S&V STOCK: faktura odeslána zákazníkovi e-mailem.' );
		}
		wp_safe_redirect( $back );
		exit;
	}

	/* ---------------------------------------------------------------------
	 * 4. Messenger
	 * ------------------------------------------------------------------- */

	private static function msg_cred( $k ) {
		$const = array( 'customer' => 'ZG_MSG_CUSTOMER', 'password' => 'ZG_MSG_PASSWORD', 'import' => 'ZG_MSG_IMPORT_KEY' );
		return defined( $const[ $k ] ) ? constant( $const[ $k ] ) : (string) zg_b2b_opt( 'sv_msg_' . $k );
	}

	private static function msg_post( $path, array $body, $raw = false ) {
		$base                 = 'yes' === zg_b2b_opt( 'sv_msg_test' ) ? self::MSG_TEST : self::MSG_PROD;
		$body['customerNumber'] = (int) self::msg_cred( 'customer' );
		$body['password']     = self::msg_cred( 'password' );
		$r                    = wp_remote_post(
			$base . $path,
			array(
				'timeout' => 30,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode( $body ),
			)
		);
		if ( is_wp_error( $r ) ) {
			ZG_B2B_EF_Client::log( 'Messenger ' . $path . ' chyba spojení: ' . $r->get_error_message(), 'error' );
			return $r;
		}
		$b = (string) wp_remote_retrieve_body( $r );
		ZG_B2B_EF_Client::log( 'Messenger ' . $path . ' HTTP ' . wp_remote_retrieve_response_code( $r ) . ' ← ' . ( $raw ? strlen( $b ) . ' B' : substr( $b, 0, 2000 ) ) );
		if ( $raw ) {
			return $b;
		}
		$j = json_decode( $b, true );
		return is_array( $j ) ? $j : new WP_Error( 'zg_msg', 'Neplatná odpověď Messengeru (HTTP ' . wp_remote_retrieve_response_code( $r ) . ').' );
	}

	/** „Purkyňova 649/127“ → [ ulice, číslo ]. */
	public static function split_street( $line ) {
		$line = trim( (string) $line );
		if ( preg_match( '/^(.*\D)\s+(\d[\w\/\-]*)$/u', $line, $m ) ) {
			return array( trim( $m[1] ), $m[2] );
		}
		return array( $line, '' );
	}

	public static function order_weight( WC_Order $order ) {
		$kg = 0.0;
		foreach ( $order->get_items() as $item ) {
			$p = $item->get_product();
			if ( $p && $p->get_weight() ) {
				$kg += (float) wc_get_weight( (float) $p->get_weight(), 'kg' ) * $item->get_quantity();
			}
		}
		return max( 1, $kg );
	}

	/** Velikost kartonu = krok množství z pluginu Min Max Quantities (`_wcmmq_step`), u varianty i z rodiče. */
	public static function carton_size( $product ) {
		$step = 0;
		if ( $product ) {
			$step = (int) $product->get_meta( '_wcmmq_step' );
			if ( $step < 1 && $product->get_parent_id() ) {
				$parent = wc_get_product( $product->get_parent_id() );
				$step   = $parent ? (int) $parent->get_meta( '_wcmmq_step' ) : 0;
			}
		}
		return max( 0, (int) apply_filters( 'zg_b2b_sv_carton_size', $step, $product ) );
	}

	/**
	 * Balíky pro Messenger (1 balík = 1 štítek), vrací kg na balík.
	 * Podle kartonů: každý celý karton = 1 balík, neúplný karton položky = další balík.
	 * Položky bez velikosti kartonu (nebo při vypnutí) podle hmotnosti / „Max. kg na balík“.
	 */
	public static function parcels( WC_Order $order ) {
		$max   = max( 1, (float) zg_b2b_opt( 'sv_msg_parcel_kg' ) );
		$by_ct = 'no' !== zg_b2b_opt( 'sv_msg_by_carton' );
		$out   = array();
		$rest  = 0.0;
		foreach ( $order->get_items() as $item ) {
			$p   = $item->get_product();
			$qty = (int) $item->get_quantity();
			$w   = $p && $p->get_weight() ? (float) wc_get_weight( (float) $p->get_weight(), 'kg' ) : 0.0;
			$ct  = $by_ct ? self::carton_size( $p ) : 0;
			if ( $ct > 0 && $qty > 0 ) {
				$full = intdiv( $qty, $ct );
				for ( $i = 0; $i < $full; $i++ ) {
					$out[] = $w * $ct;
				}
				if ( $qty - $full * $ct > 0 ) {
					$out[] = $w * ( $qty - $full * $ct );
				}
			} else {
				$rest += $w * $qty;
			}
		}
		if ( $rest > 0 || ! $out ) {
			$n = max( 1, (int) ceil( $rest / $max ) );
			for ( $i = 0; $i < $n; $i++ ) {
				$out[] = $rest / $n;
			}
		}
		// Pevná hmotnost na balík (výchozí 10 kg) bez ohledu na skutečnou váhu.
		$fixed = (int) zg_b2b_opt( 'sv_msg_parcel_fixed' );
		if ( $fixed > 0 ) {
			return array_fill( 0, count( $out ), $fixed );
		}
		return array_map(
			function ( $kg ) {
				return max( 1, (int) ceil( $kg ) );
			},
			$out
		);
	}

	/**
	 * Ruční balíky z tlačítka „Objednat Messenger“ (?parcels=10,10,12.5) → pole kg, nebo null.
	 * Max. 99 balíků, 0,1–1000 kg na balík.
	 */
	public static function parse_parcels( $raw ) {
		$out = array();
		foreach ( explode( ',', str_replace( ';', ',', (string) $raw ) ) as $w ) {
			$w = round( (float) str_replace( ' ', '', $w ), 1 );
			if ( $w > 0 ) {
				$out[] = min( 1000, max( 0.1, $w ) );
			}
		}
		return $out ? array_slice( $out, 0, 99 ) : null;
	}

	/**
	 * Variabilní symbol dobírky (pod ním Messenger pošle vybranou dobírku): jen číslice, max. 10.
	 * Zdroj podle nastavení „Messenger – variabilní symbol“: číslo objednávky, faktura S&V pro
	 * zákazníka (poslední nahraná), nebo faktura Bombora → S&V; chybí-li faktura, číslo objednávky.
	 */
	public static function msg_vs( WC_Order $order ) {
		$src = '';
		$opt = (string) zg_b2b_opt( 'sv_msg_vs' );
		if ( 'sv_invoice' === $opt ) {
			$list = self::invoices( $order );
			$last = $list ? end( $list ) : null;
			$src  = $last && ! empty( $last['number'] ) ? $last['number'] : '';
		} elseif ( 'ef_invoice' === $opt ) {
			$inv = self::sv_invoice( $order, false );
			$src = $inv ? $inv['number'] : '';
		}
		$vs = substr( preg_replace( '/\D+/', '', (string) $src ), -10 );
		if ( '' === $vs ) {
			$vs = substr( preg_replace( '/\D+/', '', (string) $order->get_order_number() ), -10 );
		}
		return ltrim( $vs, '0' ) !== '' ? $vs : '';
	}

	public static function messenger_order( WC_Order $order, $override = null, $vs = null ) {
		if ( $order->get_meta( '_zg_sv_msg' ) ) {
			return new WP_Error( 'zg_msg', 'Messenger už je objednaný.' );
		}
		if ( ! self::msg_cred( 'customer' ) || ! self::msg_cred( 'password' ) || ! self::msg_cred( 'import' ) ) {
			return new WP_Error( 'zg_msg', 'Chybí přístupové údaje Messenger (nastavení modulu S&V STOCK).' );
		}
		$has_ship = $order->has_shipping_address();
		$addr1    = $has_ship ? $order->get_shipping_address_1() : $order->get_billing_address_1();
		list( $street, $no ) = self::split_street( $addr1 );
		$kg       = self::order_weight( $order );
		$parcels  = $override ? array_values( $override ) : self::parcels( $order ); // 1 balík = 1 štítek
		$count    = count( $parcels );
		$baliky   = implode( '', array_map( function ( $w ) { return $w . ',,,;'; }, $parcels ) );
		$phone    = $has_ship && $order->get_shipping_phone() ? $order->get_shipping_phone() : $order->get_billing_phone();
		$company  = $has_ship ? $order->get_shipping_company() : $order->get_billing_company();
		$person   = $has_ship ? trim( $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name() ) : trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );

		$body = array(
			'importKey'             => self::msg_cred( 'import' ),
			'firma_odkud'           => (string) zg_b2b_opt( 'sv_name' ),
			'ulice_odkud'           => (string) zg_b2b_opt( 'sv_street' ),
			'cislo_domu_odkud'      => (string) zg_b2b_opt( 'sv_house' ),
			'mesto_odkud'           => (string) zg_b2b_opt( 'sv_city' ),
			'psc_odkud'             => preg_replace( '/\s+/', '', (string) zg_b2b_opt( 'sv_zip' ) ),
			'kontaktni_osoba_odkud' => (string) zg_b2b_opt( 'sv_contact' ),
			'telefon_odkud'         => (string) zg_b2b_opt( 'sv_phone' ),
			'firma_kam'             => mb_substr( (string) $company, 0, 150 ),
			'kontaktni_osoba_kam'   => mb_substr( $person, 0, 150 ),
			'telefon_kam'           => mb_substr( (string) $phone, 0, 20 ),
			'ulice_kam'             => mb_substr( $street, 0, 150 ),
			'cislo_domu_kam'        => mb_substr( $no, 0, 10 ),
			'mesto_kam'             => $has_ship ? $order->get_shipping_city() : $order->get_billing_city(),
			'psc_kam'               => preg_replace( '/\s+/', '', $has_ship ? $order->get_shipping_postcode() : $order->get_billing_postcode() ),
			'email'                 => $order->get_billing_email(),
			'poznamka_kam'          => mb_substr( 'Objednávka ' . $order->get_order_number() . ( $order->get_customer_note() ? ' – ' . $order->get_customer_note() : '' ), 0, 250 ),
			'dobirka'               => self::cod_amount( $order ) > 0 ? 1 : 0, // Messenger: přepínač 0/1
			'dobirka_castka'        => self::cod_amount( $order ), // jen částka za lihoviny
			'variabilni_symbol'     => self::cod_amount( $order ) > 0 ? ( $vs ? $vs : self::msg_vs( $order ) ) : '',
			'typ_prepravy'          => (int) zg_b2b_opt( 'sv_msg_type' ),
			'hmotnost'              => round( array_sum( $parcels ), 1 ),
			'baliky'                => $baliky,
			'pocet_kusu'            => $count,
			'kontrola_veku'         => 'yes' === zg_b2b_opt( 'sv_msg_age' ) ? 1 : 0,
			'kod_zasilky'           => ZG_B2B_EF_Documents::order_reference( $order ),
		);
		if ( '' === $body['variabilni_symbol'] ) {
			unset( $body['variabilni_symbol'] );
		}
		$body = apply_filters( 'zg_b2b_sv_messenger_body', $body, $order );
		$res  = self::msg_post( 'JSON/importParcel', $body );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$r = isset( $res['importResult'] ) && is_array( $res['importResult'] ) ? $res['importResult'] : $res;
		if ( empty( $r['success'] ) || empty( $r['ids'][0] ) ) {
			$errs = array();
			foreach ( array( 'authentification', 'importKey', 'pairs' ) as $k ) {
				foreach ( array( 'message', 'zprava' ) as $f ) {
					if ( isset( $r[ $k ]['success'] ) && ! $r[ $k ]['success'] && ! empty( $r[ $k ][ $f ] ) ) {
						$errs[] = $k . ': ' . $r[ $k ][ $f ];
						break;
					}
				}
			}
			if ( ! empty( $r['dataErrors'] ) ) {
				$errs = array_merge( $errs, array_map( function ( $e ) { return is_scalar( $e ) ? (string) $e : wp_json_encode( $e, JSON_UNESCAPED_UNICODE ); }, (array) $r['dataErrors'] ) );
			}
			$msg = $errs ? implode( '; ', $errs ) : 'zásilka nebyla přijata';
			return new WP_Error( 'zg_msg', $msg );
		}
		$data = array(
			'id'       => (string) $r['ids'][0],
			'tracking' => isset( $r['trackingCodes'][0] ) ? (string) $r['trackingCodes'][0] : '',
			'url'      => isset( $r['trackingURL'] ) ? (string) $r['trackingURL'] : '',
			'date'     => current_time( 'mysql' ),
			'parcels'  => $parcels,
			'vs'       => isset( $body['variabilni_symbol'] ) ? $body['variabilni_symbol'] : '',
		);
		$order->update_meta_data( '_zg_sv_msg', $data );
		$order->save();
		$order->add_order_note( 'Messenger: objednáno, č. ' . $data['id'] . ( $data['tracking'] ? ', zásilka ' . $data['tracking'] : '' ) . ', ' . $count . ' bal., ' . round( array_sum( $parcels ), 1 ) . ' kg (' . implode( ' + ', $parcels ) . ')' . ( $override ? ', ručně upraveno' : '' ) . ( ! empty( $body['variabilni_symbol'] ) ? ', dobírka ' . $body['dobirka_castka'] . ' Kč, VS ' . $body['variabilni_symbol'] : '' ) . '.' );
		if ( $data['url'] ) {
			$order->add_order_note( sprintf( __( 'Vaše zásilka (lihoviny) byla předána přepravci Messenger. Sledování: %s', 'zg-b2b' ), $data['url'] ), true );
		}
		return $data; // e-mail skladu se odesílá tlačítkem „Odeslat skladu“ (faktura + štítky)
	}

	/**
	 * Zadat přepravu znovu: aktuální zásilku přesune do historie (`_zg_sv_msg_old`), aby šel
	 * Messenger objednat znovu. Zásilku u Messengeru to neruší – zrušte ji v jejich rozhraní.
	 */
	public static function messenger_reset( WC_Order $order ) {
		$msg = $order->get_meta( '_zg_sv_msg' );
		if ( ! $msg ) {
			return;
		}
		$old   = (array) $order->get_meta( '_zg_sv_msg_old' );
		$old[] = array_merge( (array) $msg, array( 'reset' => current_time( 'mysql' ) ) );
		$order->update_meta_data( '_zg_sv_msg_old', array_values( array_filter( $old ) ) );
		$order->delete_meta_data( '_zg_sv_msg' );
		$order->save();
		$order->add_order_note( 'Messenger: zásilka č. ' . $msg['id'] . ( ! empty( $msg['tracking'] ) ? ' / ' . $msg['tracking'] : '' ) . ' zrušena v e-shopu – lze objednat znovu. U Messengeru ji zrušte ručně (pokud už není).' );
	}

	/** Štítky PDF (může trvat pár minut po importu). */
	public static function labels_pdf( WC_Order $order ) {
		$msg = $order->get_meta( '_zg_sv_msg' );
		if ( empty( $msg['id'] ) ) {
			return new WP_Error( 'zg_msg', 'Messenger není objednaný.' );
		}
		$body = array( 'orderIds' => array( $msg['id'] ), 'printFromPosition' => '1' );
		if ( zg_b2b_opt( 'sv_msg_format' ) ) {
			$body['format'] = (int) zg_b2b_opt( 'sv_msg_format' );
		}
		$raw = self::msg_post( 'data/printLabels', $body, true );
		if ( is_wp_error( $raw ) ) {
			return $raw;
		}
		if ( 0 === strpos( $raw, '%PDF' ) ) {
			return $raw;
		}
		$bin = base64_decode( trim( $raw, "\" \n" ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		return $bin && 0 === strpos( $bin, '%PDF' ) ? $bin : new WP_Error( 'zg_msg', 'Štítky zatím nejsou k dispozici (zkuste za pár minut).' );
	}

	/** Příjemci kopie e-mailu skladu (nastavení „Kopie (Cc)“; prázdné = kontaktní e-mail obchodu). */
	public static function sv_cc() {
		$list = array_filter( array_map( 'trim', explode( ',', (string) zg_b2b_opt( 'sv_email_cc' ) ) ), 'is_email' );
		return $list ? array_values( $list ) : array( zg_b2b_contact_email() );
	}

	/**
	 * Faktura Bombora → S&V k objednávce lihovin: uložená (`_zg_sv_ef_invoice`), jinak dohledání
	 * v Eurofaktuře – faktury odběratele S&V od data objednávky, shoda čísla objednávky
	 * (reference / text dokladu), jinak jediná faktura se stejnou částkou.
	 */
	public static function sv_invoice( WC_Order $order, $search = true ) {
		$inv = $order->get_meta( '_zg_sv_ef_invoice' );
		if ( is_array( $inv ) && ! empty( $inv['number'] ) ) {
			return $inv;
		}
		if ( ! $search || ! class_exists( 'ZG_B2B_EF_Client' ) ) {
			return null;
		}
		$created = $order->get_date_created();
		$params  = array_filter(
			array(
				'buyer'            => (string) zg_b2b_opt( 'sv_name' ),
				'dateOfSupplyFrom' => $created ? $created->date( 'Y-m-d' ) : '',
			)
		);
		$result = ZG_B2B_EF_Client::call( 'SalesInvoiceList', apply_filters( 'zg_b2b_sv_invoice_list_params', $params, $order ), 45 );
		if ( is_wp_error( $result ) ) {
			return null;
		}
		$list = array_values(
			array_filter(
				ZG_B2B_EF_Client::find_list( $result ),
				function ( $row ) {
					// jen vystavené (s číslem), ne koncepty a stornované
					return isset( $row['number'] ) && '' !== (string) $row['number'] && ! ZG_B2B_EF_Client::find( $row, array( 'cancelledByDocumentsRef' ) );
				}
			)
		);
		$needles = array( (string) $order->get_order_number() ); // faktura z objednávky přijaté nese salesOrderRef
		$match   = null;
		$how     = 'čísla objednávky';
		foreach ( $list as $row ) {
			if ( ZG_B2B_EF_Client::contains_value( $row, $needles ) ) {
				$match = $row;
				break;
			}
		}
		if ( ! $match ) {
			foreach ( array_slice( $list, 0, 5 ) as $row ) {
				$n = ZG_B2B_EF_Client::find( $row, array( 'number', 'documentNumber' ) );
				$d = ZG_B2B_EF_Client::find( $row, array( 'date', 'documentDate' ) );
				if ( ! $n ) {
					continue;
				}
				$detail = ZG_B2B_EF_Client::call( 'SalesInvoiceGet', array_filter( array( 'number' => $n, 'date' => $d ) ) );
				if ( ! is_wp_error( $detail ) && ZG_B2B_EF_Client::contains_value( $detail, $needles ) ) {
					$match = $row;
					break;
				}
			}
		}
		if ( ! $match ) {
			$same = array();
			foreach ( $list as $row ) {
				$total = isset( $row['documentAmount'] ) ? $row['documentAmount'] : ( isset( $row['totalAmountInDomCurr'] ) ? $row['totalAmountInDomCurr'] : null );
				if ( null !== $total && abs( (float) $total - (float) $order->get_total() ) < 0.01 ) {
					$same[] = $row;
				}
			}
			if ( 1 === count( $same ) ) {
				$match = $same[0];
				$how   = 'částky';
			}
		}
		if ( ! $match ) {
			return null;
		}
		$inv = array(
			'number' => (string) ZG_B2B_EF_Client::find( $match, array( 'number', 'documentNumber' ) ),
			'date'   => substr( (string) ZG_B2B_EF_Client::find( $match, array( 'date', 'documentDate' ) ), 0, 10 ),
			'id'     => (string) ZG_B2B_EF_Client::find( $match, array( 'documentID', 'documentId' ) ),
		);
		if ( ! $inv['number'] ) {
			return null;
		}
		$order->update_meta_data( '_zg_sv_ef_invoice', $inv );
		$order->save();
		$order->add_order_note( 'S&V STOCK: v Eurofaktuře nalezena faktura pro S&V č. ' . $inv['number'] . ' (podle ' . $how . ').' );
		return $inv;
	}

	/** PDF faktury Bombora → S&V z Eurofaktury (binární obsah) nebo WP_Error. */
	public static function sv_invoice_pdf( WC_Order $order ) {
		$inv = self::sv_invoice( $order );
		if ( ! $inv ) {
			return new WP_Error( 'zg_sv', 'Faktura pro S&V v Eurofaktuře nenalezena – vystavte ji z objednávky ' . $order->get_order_number() . ', nebo zadejte její číslo.' );
		}
		$params = ! empty( $inv['id'] ) ? array( 'documentID' => $inv['id'] ) : array_filter( array( 'number' => $inv['number'], 'date' => $inv['date'] ) );
		$res    = ZG_B2B_EF_Client::call( 'SalesInvoiceGetPDF', $params, 45 );
		$pdf    = is_wp_error( $res ) ? null : ZG_B2B_EF_Client::find_pdf( $res );
		return $pdf ? $pdf : new WP_Error( 'zg_sv', 'PDF faktury ' . $inv['number'] . ' se nepodařilo stáhnout z Eurofaktury' . ( is_wp_error( $res ) ? ': ' . $res->get_error_message() : '.' ) );
	}

	/**
	 * E-mail skladu (tlačítko „Odeslat skladu“): co vyskladnit, kam, platba;
	 * v příloze faktura Bombora → S&V a štítky Messenger (obojí povinné). Vrací true nebo WP_Error.
	 */
	public static function mail_sv( WC_Order $order ) {
		$to = zg_b2b_opt( 'sv_email' );
		if ( ! is_email( $to ) ) {
			return new WP_Error( 'zg_sv', 'Chybí e-mail skladu (nastavení S&V STOCK → E-mail skladu).' );
		}
		$msg = $order->get_meta( '_zg_sv_msg' );
		if ( empty( $msg['id'] ) ) {
			return new WP_Error( 'zg_sv', 'Nejdřív objednejte Messenger (štítky).' );
		}
		$labels = self::labels_pdf( $order );
		if ( is_wp_error( $labels ) ) {
			return $labels;
		}
		$invoice = self::sv_invoice_pdf( $order );
		if ( is_wp_error( $invoice ) ) {
			return $invoice;
		}
		$inv  = self::sv_invoice( $order, false );
		$rows = '';
		foreach ( $order->get_items() as $item ) {
			$p     = $item->get_product();
			$ct    = self::carton_size( $p );
			$rows .= '<tr><td>' . esc_html( $p ? $p->get_sku() : '' ) . '</td><td>' . esc_html( $item->get_name() ) . '</td><td style="text-align:right"><strong>' . (int) $item->get_quantity() . '</strong>' . ( $ct > 0 ? ' (' . esc_html( round( $item->get_quantity() / $ct, 2 ) ) . ' kart.)' : '' ) . '</td></tr>';
		}
		$addr = $order->has_shipping_address() ? $order->get_formatted_shipping_address() : $order->get_formatted_billing_address();
		$html = '<p>Prosíme o vyskladnění a předání kurýrovi Messenger.</p>'
			. '<p><strong>Objednávka:</strong> ' . esc_html( $order->get_order_number() )
			. '<br><strong>Messenger:</strong> ' . esc_html( $msg['id'] ) . ( ! empty( $msg['tracking'] ) ? ' / ' . esc_html( $msg['tracking'] ) : '' ) . ' – ' . ( ! empty( $msg['parcels'] ) ? count( $msg['parcels'] ) : count( self::parcels( $order ) ) ) . ' bal.'
			. '<br><strong>Faktura Bombora → S&amp;V:</strong> ' . esc_html( $inv['number'] ) . '</p>'
			. '<table cellpadding="6" style="border-collapse:collapse;width:100%" border="1"><tr><th>Kód</th><th>Produkt</th><th>Ks</th></tr>' . $rows . '</table>'
			. '<p><strong>Platba:</strong> ' . esc_html( $order->get_payment_method_title() ) . ( self::cod_amount( $order ) ? ' – <strong>dobírka ' . wp_kses_post( wc_price( self::cod_amount( $order ), array( 'currency' => $order->get_currency() ) ) ) . '</strong> (vybírá kurýr; fakturujte se způsobem úhrady dobírka)' : '' ) . '</p>'
			. '<p><strong>Doručení:</strong><br>' . wp_kses_post( $addr ) . '<br>' . esc_html( $order->get_billing_phone() ) . '</p>'
			. '<p><strong>Fakturujte zákazníkovi:</strong><br>' . wp_kses_post( $order->get_formatted_billing_address() ) . '<br>' . esc_html( $order->get_billing_email() ) . '</p>'
			. '<p>V příloze: faktura ' . esc_html( $inv['number'] ) . ' a štítky Messenger. Fakturu pro zákazníka prosíme poslat na ' . esc_html( zg_b2b_contact_email() ) . '.</p>';

		$dir   = trailingslashit( get_temp_dir() ) . 'zg-sv-' . wp_generate_password( 12, false );
		wp_mkdir_p( $dir );
		$files = array(
			$dir . '/' . sanitize_file_name( 'Faktura-' . $inv['number'] . '.pdf' ),
			$dir . '/' . sanitize_file_name( 'Messenger-stitky-' . $order->get_order_number() . '.pdf' ),
		);
		// phpcs:disable WordPress.WP.AlternativeFunctions
		file_put_contents( $files[0], $invoice );
		file_put_contents( $files[1], $labels );
		// phpcs:enable
		$cc      = self::sv_cc();
		$headers = array( 'Content-Type: text/html; charset=UTF-8', 'Reply-To: ' . zg_b2b_contact_email() );
		foreach ( $cc as $c ) {
			$headers[] = 'Cc: ' . $c;
		}
		$sent = WC()->mailer()->send( $to, 'Objednávka lihovin #' . $order->get_order_number() . ' – Messenger ' . $msg['id'], WC()->mailer()->wrap_message( 'Objednávka lihovin k expedici', $html ), $headers, $files );
		foreach ( $files as $f ) {
			wp_delete_file( $f );
		}
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
		if ( ! $sent ) {
			return new WP_Error( 'zg_sv', 'E-mail se nepodařilo odeslat (wp_mail selhal).' );
		}
		$log   = (array) $order->get_meta( '_zg_sv_mailed' );
		$log[] = array( 'date' => current_time( 'mysql' ), 'to' => $to, 'cc' => implode( ', ', $cc ), 'invoice' => $inv['number'] );
		$order->update_meta_data( '_zg_sv_mailed', array_values( array_filter( $log ) ) );
		$order->save();
		$order->add_order_note( 'S&V STOCK: e-mail skladu odeslán na ' . $to . ' (Cc: ' . implode( ', ', $cc ) . ') – přílohy: faktura ' . $inv['number'] . ', štítky Messenger.' );
		return true;
	}

	/* ---------------------------------------------------------------------
	 * Administrace objednávky
	 * ------------------------------------------------------------------- */

	public static function add_meta_box() {
		$screens = array( 'shop_order' );
		if ( function_exists( 'wc_get_page_screen_id' ) ) {
			$screens[] = wc_get_page_screen_id( 'shop-order' );
		}
		foreach ( array_unique( $screens ) as $screen ) {
			add_meta_box( 'zg-b2b-sv', 'S&V STOCK – lihoviny', array( __CLASS__, 'render_meta_box' ), $screen, 'side', 'high' );
		}
	}

	private static function link( WC_Order $order, $do, $label, $primary = false ) {
		$url = wp_nonce_url( admin_url( 'admin-post.php?action=zg_b2b_sv&do=' . $do . '&order=' . $order->get_id() ), 'zg_b2b_sv_' . $order->get_id() );
		return '<a class="button' . ( $primary ? ' button-primary' : '' ) . '" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
	}

	/** Tlačítko „Přečíslovat“, má-li objednávka v Eurofaktuře jiné číslo než ve WooCommerce. */
	private static function renum_link( WC_Order $order, $ef ) {
		if ( ! is_array( $ef ) || empty( $ef['number'] ) || (string) $ef['number'] === (string) $order->get_order_number() ) {
			return '';
		}
		return '<br><span class="description">Číslo se liší od e-shopu (#' . esc_html( $order->get_order_number() ) . ').</span><br>'
			. str_replace( '<a ', '<a onclick="return confirm(\'Založit objednávku v Eurofaktuře s číslem ' . esc_js( $order->get_order_number() ) . ' a smazat č. ' . esc_js( $ef['number'] ) . '?\')" ', self::link( $order, 'efrenum', 'Přečíslovat na ' . $order->get_order_number() ) );
	}

	/**
	 * Panel lihovin vodorovně nad objednávkou: objednávka, Eurofaktura, Messenger (štítky),
	 * faktura S&V a platba zákazníka v jednom řádku karet.
	 */
	public static function render_top( $post_or_order ) {
		if ( $post_or_order instanceof WP_Post && 'shop_order' !== $post_or_order->post_type ) {
			return;
		}
		$order = $post_or_order instanceof WC_Order ? $post_or_order : ( $post_or_order instanceof WP_Post ? wc_get_order( $post_or_order->ID ) : null );
		if ( ! $order || ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}
		if ( ! self::is_sv_order( $order ) && ! $order->get_meta( '_zg_sv_child' ) && ! self::sv_items( $order ) ) {
			return;
		}
		ob_start();
		self::render_meta_box( $order );
		$parts = preg_split( '/<hr\s*\/?>/i', (string) ob_get_clean() );
		$title = self::is_sv_order( $order ) ? 'Lihoviny – S&amp;V STOCK' : 'Lihoviny S&amp;V STOCK v této objednávce';
		// phpcs:disable WordPress.Security.EscapeOutput
		echo '<div class="zg-sv-top"><h2>' . $title . '</h2><div class="zg-sv-grid">';
		foreach ( $parts as $i => $p ) {
			if ( '' === trim( wp_strip_all_tags( $p, true ) ) && false === stripos( $p, '<input' ) && false === stripos( $p, '<select' ) ) {
				continue;
			}
			echo '<div class="zg-sv-card' . ( 0 === $i ? ' zg-sv-card--main' : '' ) . '">' . ( 0 === $i ? '<p><strong>Objednávka</strong></p>' : '' ) . $p . '</div>';
		}
		echo '</div></div>';
		echo '<style>
.zg-sv-top{background:#fff;border:1px solid #c3c4c7;border-left:4px solid #8c1d40;margin:12px 0 0;padding:10px 14px 14px}
.zg-sv-top h2{margin:0 0 10px;padding:0;font-size:14px;font-weight:600}
.zg-sv-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:12px;align-items:start}
.zg-sv-card{background:#f6f7f7;border:1px solid #dcdcde;border-radius:4px;padding:10px 12px;min-width:0}
.zg-sv-card p{margin:0 0 8px}
.zg-sv-card p:last-child{margin-bottom:0}
.zg-sv-card .button{margin:0 4px 4px 0}
.zg-sv-card input[type=text],.zg-sv-card input[type=date],.zg-sv-card select{max-width:100%}
.zg-sv-card .description{font-size:12px}
</style>';
		// phpcs:enable
	}

	public static function render_meta_box( $post_or_order ) {
		$order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order( $post_or_order->ID );
		if ( ! $order ) {
			return;
		}
		// phpcs:disable WordPress.Security.EscapeOutput
		if ( ! self::is_sv_order( $order ) ) {
			$child = $order->get_meta( '_zg_sv_child' ) ? wc_get_order( $order->get_meta( '_zg_sv_child' ) ) : null;
			if ( $child ) {
				echo '<p>Lihoviny jsou v objednávce <a href="' . esc_url( $child->get_edit_order_url() ) . '"><strong>#' . esc_html( $child->get_order_number() ) . '</strong></a>.</p>';
				echo '<p>' . self::link( $order, 'recalc', 'Přepočítat částky obou objednávek' ) . '</p>';
				$efc = $order->get_meta( '_zg_ef_sales_order' );
				echo '<hr><p><strong>Objednávka v Eurofaktuře</strong><br>'
					. ( is_array( $efc ) && ! empty( $efc['number'] ) ? 'č. ' . esc_html( $efc['number'] ) . ' (' . esc_html( $efc['date'] ) . ') ' . self::link( $order, 'efcust', 'Aktualizovat položky' ) . self::renum_link( $order, $efc ) : self::link( $order, 'efcust', 'Založit v Eurofaktuře' ) )
					. '</p>';
				return;
			}
			$sv = self::sv_items( $order );
			if ( ! $sv ) {
				echo '<p class="description">Objednávka neobsahuje lihoviny S&amp;V STOCK.</p>';
				return;
			}
			echo '<p><strong>Lihoviny S&amp;V STOCK:</strong></p><ul style="margin:0 0 8px">';
			foreach ( $sv as $item ) {
				echo '<li>' . (int) $item->get_quantity() . '× ' . esc_html( $item->get_name() ) . '</li>';
			}
			echo '</ul>';
			$inv = self::issued_invoice( $order );
			if ( $inv ) {
				echo '<div style="background:#fff6e2;border-left:4px solid #dba617;padding:8px 10px;margin:0 0 10px"><strong>Pozor: Eurofaktura už vystavila fakturu č. ' . esc_html( $inv ) . ' (a výdejku).</strong><br>'
					. 'Odebrání lihovin se do faktury ani výdejky samo nepromítne. Po rozdělení ručně v Eurofaktuře:<br>'
					. '1) opravný daňový doklad (dobropis) na lihoviny k faktuře ' . esc_html( $inv ) . ',<br>2) příjemka – vrácení lihovin na sklad.<br>'
					. 'Lepší je rozdělit objednávku dřív, než Eurofaktura fakturu vystaví.</div>';
			}
			echo '<p>' . self::link( $order, 'split', count( $sv ) === count( $order->get_items() ) ? 'Označit jako objednávku S&V' : 'Rozdělit objednávku', true ) . '</p>';
			echo '<p class="description">Lihoviny se přesunou do nové objednávky stejného zákazníka (bez e-mailů zákazníkovi), původní objednávka se přepočítá a znovu synchronizuje s Eurofakturou.</p>';
			return;
		}

		$parent = $order->get_meta( '_zg_sv_parent' ) ? wc_get_order( $order->get_meta( '_zg_sv_parent' ) ) : null;
		if ( $parent ) {
			echo '<p>Odděleno z objednávky <a href="' . esc_url( $parent->get_edit_order_url() ) . '">#' . esc_html( $parent->get_order_number() ) . '</a>. Plugin Eurofaktura.cz tuto objednávku nedostává.</p>';
			echo '<p>' . self::link( $order, 'recalc', 'Přepočítat částky obou objednávek' ) . '</p>';
		}
		echo '<p>' . str_replace( '<a ', '<a onclick="return confirm(\'Opravdu vrátit lihoviny – fakturovat bude Bombora group?\')" ', self::link( $order, 'merge', $parent ? 'Vrátit do původní objednávky' : 'Zrušit označení S&V' ) ) . '</p>';
		echo '<p class="description">' . ( $parent ? 'Lihoviny se vrátí do #' . esc_html( $parent->get_order_number() ) . ' (fakturuje Bombora), tato objednávka půjde do koše. ' : 'Objednávku pak fakturuje Bombora přes Eurofakturu. ' ) . 'Vystavenou fakturu pro S&amp;V je pak potřeba stornovat ručně.</p>';

		echo '<p><strong>Platba:</strong> ' . esc_html( $order->get_payment_method_title() ? $order->get_payment_method_title() : '—' )
			. ( self::cod_amount( $order ) ? '<br><strong>Dobírka (jen lihoviny): ' . wp_kses_post( $order->get_formatted_order_total() ) . '</strong>' : '' ) . '</p>';

		// Objednávka přijatá v Eurofaktuře.
		$efo = $order->get_meta( '_zg_sv_ef_order' );
		echo '<hr><p><strong>Objednávka v Eurofaktuře</strong><br>';
		echo is_array( $efo ) && ! empty( $efo['number'] ) ? 'č. ' . esc_html( $efo['number'] ) . ' (' . esc_html( $efo['date'] ) . '), odběratel S&amp;V' . self::renum_link( $order, $efo ) : self::link( $order, 'eforder', 'Založit v Eurofaktuře' );
		echo '</p>';

		// Faktura Bombora → S&V (tlačítko jen při zapnutí v nastavení; jinak se fakturuje ručně v Eurofaktuře).
		$ef = $order->get_meta( '_zg_sv_ef_invoice' );
		if ( $ef || self::invoice_button() ) {
			echo '<hr><p><strong>1. Faktura Bombora → S&amp;V</strong><br>';
			echo $ef ? 'č. ' . esc_html( $ef['number'] ) . ' (' . esc_html( $ef['date'] ) . ')' : self::link( $order, 'efinv', 'Vystavit v Eurofaktuře' );
			echo '</p>';
		}

		// Messenger.
		$msg = $order->get_meta( '_zg_sv_msg' );
		echo '<hr><p><strong>2. Messenger</strong><br>';
		if ( $msg ) {
			echo 'č. ' . esc_html( $msg['id'] ) . ( $msg['tracking'] ? ' / ' . esc_html( $msg['tracking'] ) : '' ) . ( $msg['url'] ? ' – <a href="' . esc_url( $msg['url'] ) . '" target="_blank">sledovat</a>' : '' );
			if ( ! empty( $msg['parcels'] ) ) {
				echo '<br><span class="description">' . esc_html( count( $msg['parcels'] ) . ' bal.: ' . implode( ' + ', $msg['parcels'] ) . ' kg' ) . '</span>';
			}
			if ( ! empty( $msg['vs'] ) ) {
				echo '<br><span class="description">Dobírka – VS ' . esc_html( $msg['vs'] ) . '</span>';
			}
			echo '</p><p>';
			echo str_replace( '<a ', '<a target="_blank" ', self::link( $order, 'labels', 'Štítky PDF', true ) ) . ' ';
			echo str_replace( '<a ', '<a onclick="return confirm(\'Zadat přepravu znovu? Zásilka ' . esc_js( $msg['id'] ) . ' se v e-shopu zruší (u Messengeru ji zrušte ručně, pokud už není) a půjde objednat novou.\')" ', self::link( $order, 'msgreset', 'Zadat přepravu znovu' ) );
		} else {
			$auto = self::parcels( $order );
			$uid  = 'zg-msg-' . $order->get_id();
			echo '</p><div id="' . esc_attr( $uid ) . '" class="zg-msg-parcels">';
			echo '<p><label>Počet balíků (štítků) <input type="number" class="zg-msg-n" min="1" max="99" step="1" value="' . count( $auto ) . '" style="width:64px"></label></p>';
			echo '<p class="zg-msg-w">';
			foreach ( $auto as $i => $w ) {
				echo '<label style="display:inline-block;margin:0 6px 4px 0">' . ( $i + 1 ) . '. <input type="number" min="0.1" max="1000" step="0.1" value="' . esc_attr( $w ) . '" style="width:64px"> kg</label>';
			}
			echo '</p><p class="description">Předvyplněno: 1 karton = 1 balík, ' . esc_html( zg_b2b_opt( 'sv_msg_parcel_fixed' ) ? zg_b2b_opt( 'sv_msg_parcel_fixed' ) . ' kg' : 'skutečná hmotnost' ) . '. Můžete upravit počet i váhu každého balíku.</p><p>';
			if ( self::cod_amount( $order ) > 0 ) {
				echo '<label>Variabilní symbol dobírky <input type="text" class="zg-msg-vs" inputmode="numeric" maxlength="10" pattern="[0-9]{1,10}" value="' . esc_attr( self::msg_vs( $order ) ) . '" style="width:130px"></label><br><span class="description">Dobírka ' . esc_html( wc_format_localized_price( self::cod_amount( $order ) ) ) . ' Kč – pod tímto VS ji Messenger pošle na účet.</span></p><p>';
			}
			echo str_replace( '<a ', '<a data-zg-msg="' . esc_attr( $uid ) . '" ', self::link( $order, 'messenger', 'Objednat Messenger', true ) );
			echo ( 'yes' === zg_b2b_opt( 'sv_msg_test' ) ? '<br><span class="description">TESTOVACÍ prostředí</span>' : '' ) . '</p></div>';
			$def = (float) zg_b2b_opt( 'sv_msg_parcel_fixed' ) > 0 ? (float) zg_b2b_opt( 'sv_msg_parcel_fixed' ) : 10;
			?>
			<script>
			( function () {
				var box = document.getElementById( <?php echo wp_json_encode( $uid ); ?> );
				if ( ! box ) { return; }
				var n = box.querySelector( '.zg-msg-n' ), wrap = box.querySelector( '.zg-msg-w' ), btn = box.querySelector( 'a[data-zg-msg]' ), def = <?php echo wp_json_encode( $def ); ?>;
				function inputs() { return wrap.querySelectorAll( 'input' ); }
				n.addEventListener( 'input', function () {
					var want = Math.max( 1, Math.min( 99, parseInt( n.value, 10 ) || 1 ) ), have = inputs().length;
					for ( var i = have; i < want; i++ ) {
						var l = document.createElement( 'label' );
						l.style.cssText = 'display:inline-block;margin:0 6px 4px 0';
						l.innerHTML = ( i + 1 ) + '. <input type="number" min="0.1" max="1000" step="0.1" value="' + def + '" style="width:64px"> kg';
						wrap.appendChild( l );
					}
					while ( inputs().length > want ) { wrap.removeChild( wrap.lastElementChild ); }
				} );
				btn.addEventListener( 'click', function () {
					var w = [];
					inputs().forEach( function ( i ) { var v = parseFloat( String( i.value ).replace( ',', '.' ) ); if ( v > 0 ) { w.push( v ); } } );
					if ( ! w.length ) { alert( 'Zadejte váhu alespoň jednoho balíku.' ); return false; }
					var vs = box.querySelector( '.zg-msg-vs' ), vsv = vs ? String( vs.value ).replace( /\D+/g, '' ) : '';
					if ( vs && ! vsv ) { alert( 'Zadejte variabilní symbol dobírky (jen číslice).' ); return false; }
					btn.href = btn.href.replace( /&(parcels|vs)=[^&]*/g, '' ) + '&parcels=' + encodeURIComponent( w.join( ',' ) ) + ( vsv ? '&vs=' + vsv : '' );
				} );
			} )();
			</script>
			<?php
			echo '<p style="display:none">';
		}
		echo '</p>';

		// Odeslání skladu: faktura Bombora → S&V + štítky Messenger.
		$inv    = self::sv_invoice( $order, false );
		$mailed = array_values( array_filter( (array) $order->get_meta( '_zg_sv_mailed' ) ) );
		$last   = $mailed ? end( $mailed ) : null;
		echo '<hr><p><strong>Odeslat skladu</strong><br><span class="description">Komu: ' . esc_html( zg_b2b_opt( 'sv_email' ) ? zg_b2b_opt( 'sv_email' ) : '— (doplňte v nastavení)' ) . '<br>Cc: ' . esc_html( implode( ', ', self::sv_cc() ) ) . '</span></p>';
		echo '<p>' . ( $inv ? '✔ Faktura S&amp;V: <strong>' . esc_html( $inv['number'] ) . '</strong>' : '✖ Faktura S&amp;V: nenalezena ' . self::link( $order, 'svinvfind', 'Najít v Eurofaktuře' ) ) . '<br>'
			. ( $msg ? '✔ Štítky Messenger: ' . esc_html( $msg['id'] ) : '✖ Štítky: objednejte Messenger' ) . '</p>';
		if ( ! $inv ) {
			echo '<p><label>Nebo číslo faktury z Eurofaktury<br><input type="text" name="zg_sv_inv_number" placeholder="např. 2026-00123" style="width:100%"></label><span class="description">Uloží se tlačítkem „Aktualizovat“ objednávky.</span></p>';
		}
		echo '<p>' . str_replace( '<a ', '<a onclick="return confirm(\'Odeslat e-mail skladu s fakturou a štítky?\')" ', self::link( $order, 'mailsv', $last ? 'Odeslat skladu znovu' : 'Odeslat skladu (faktura + štítky)', ! $last ) ) . '</p>';
		if ( $last ) {
			echo '<p class="description">Odesláno ' . esc_html( mysql2date( 'j. n. Y H:i', $last['date'] ) ) . ( count( $mailed ) > 1 ? ' (' . count( $mailed ) . '×)' : '' ) . ' na ' . esc_html( $last['to'] ) . '.</p>';
		}

		// Faktury S&V pro zákazníka.
		echo '<hr><p><strong>3. Faktura S&amp;V pro zákazníka</strong></p>';
		foreach ( self::invoices( $order ) as $i => $inv ) {
			echo '<p>' . esc_html( $inv['number'] ? $inv['number'] : 'bez čísla' ) . ' (' . esc_html( $inv['date'] ) . ') – <a href="' . esc_url( ZG_B2B_EF_Documents::download_url( $order, 'sv', (string) $i ) ) . '">PDF</a> ' . self::link( $order, 'del' . (int) $i, 'Smazat' ) . '</p>';
		}
		// Formulář nesmí být vnořený do formuláře objednávky → odešle se přes form="…".
		$fid = 'zg-sv-upload';
		echo '<p><label>Číslo faktury S&amp;V<br><input form="' . $fid . '" type="text" name="zg_sv_number" style="width:100%"></label></p>';
		echo '<p><input form="' . $fid . '" type="file" name="zg_sv_pdf" accept="application/pdf"></p>';
		echo '<p><label>Splatnost faktury S&amp;V<br><input form="' . $fid . '" type="date" name="zg_sv_due" value="' . esc_attr( self::default_due() ) . '" style="width:100%"></label><span class="description">Automaticky +' . (int) ( zg_b2b_opt( 'sv_due_days' ) ? zg_b2b_opt( 'sv_due_days' ) : 14 ) . ' dní, jen interně – zákazník splatnost nevidí.</span></p>';
		echo '<p><label><input form="' . $fid . '" type="checkbox" name="zg_sv_paid" value="1"> Už zaplaceno</label></p>';
		echo '<p><label><input form="' . $fid . '" type="checkbox" name="zg_sv_mail" value="1" checked> Poslat zákazníkovi e-mailem</label></p>';
		echo '<p><button form="' . $fid . '" type="submit" class="button button-primary">Nahrát fakturu</button></p>';
		add_action(
			'admin_footer',
			function () use ( $order, $fid ) {
				echo '<form id="' . esc_attr( $fid ) . '" method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:none">'
					. '<input type="hidden" name="action" value="zg_b2b_sv_upload"><input type="hidden" name="order" value="' . (int) $order->get_id() . '">'
					. wp_nonce_field( 'zg_b2b_sv_upload_' . $order->get_id(), '_wpnonce', true, false ) . '</form>';
			}
		);

		// Stav platby zákazníka (ručně – faktura S&V není v Eurofaktuře Bombory).
		$pay = $order->get_meta( '_zg_ef_pay' );
		$cur = is_array( $pay ) ? $pay['state'] : '';
		echo '<hr><p><strong>4. Platba zákazníka (interně)</strong></p>';
		wp_nonce_field( 'zg_sv_pay', 'zg_sv_pay_nonce' );
		echo '<p><select name="zg_sv_pay_state" style="width:100%">'
			. '<option value=""' . selected( $cur, '', false ) . '>— nezobrazovat —</option>'
			. '<option value="unpaid"' . selected( in_array( $cur, array( 'unpaid', 'overdue', 'partial' ), true ), true, false ) . '>Nezaplaceno</option>'
			. '<option value="paid"' . selected( $cur, 'paid', false ) . '>Zaplaceno</option></select></p>';
		echo '<p><label>Splatnost<br><input type="date" name="zg_sv_pay_due" value="' . esc_attr( is_array( $pay ) ? $pay['due'] : '' ) . '" style="width:100%"></label></p>';
		echo '<p class="description">Uloží se tlačítkem „Aktualizovat“ objednávky. Zákazník vidí jen „Zaplaceno“; dokud neoznačíte, vidí „Dle faktury S&amp;V“ (bez splatnosti, nepočítá se do dluhu).</p>';
		// phpcs:enable
	}

	/* ---------------------------------------------------------------------
	 * Hlášení výsledku akce (Messenger, e-mail skladu, faktury…) nahoře v objednávce.
	 * Poznámky objednávky přidané během akce se po přesměrování ukážou jako admin notice
	 * – zelená = úspěch, červená = chyba / upozornění (s důvodem).
	 * ------------------------------------------------------------------- */

	private static $flash_order = null;
	private static $flash_from  = 0;

	private static function flash_start( WC_Order $order ) {
		self::$flash_order = $order;
		self::$flash_from  = time() - 1;
		add_filter( 'wp_redirect', array( __CLASS__, 'flash_on_redirect' ) );
	}

	public static function flash_on_redirect( $location ) {
		if ( self::$flash_order ) {
			$items = array();
			$notes = wc_get_order_notes( array( 'order_id' => self::$flash_order->get_id(), 'type' => 'internal', 'limit' => 10 ) );
			foreach ( array_reverse( $notes ) as $n ) {
				if ( $n->date_created && $n->date_created->getTimestamp() >= self::$flash_from ) {
					$text    = trim( wp_strip_all_tags( $n->content ) );
					$bad     = (bool) preg_match( '/nepodařil|neodeslán|nenalezen|chyb|chybí|selhal|nelze|pozor|nejdřív|neplatn|není PDF/iu', $text );
					$items[] = array( 'type' => $bad ? 'error' : 'success', 'text' => $text, 'order' => self::$flash_order->get_order_number() );
				}
			}
			if ( $items ) {
				set_transient( 'zg_sv_flash_' . get_current_user_id(), $items, 300 );
			}
			self::$flash_order = null;
		}
		return $location;
	}

	public static function flash_show() {
		$key   = 'zg_sv_flash_' . get_current_user_id();
		$items = get_transient( $key );
		if ( ! $items ) {
			return;
		}
		delete_transient( $key );
		foreach ( (array) $items as $it ) {
			$err = 'error' === $it['type'];
			echo '<div class="notice notice-' . ( $err ? 'error' : 'success' ) . ' is-dismissible zg-sv-flash" style="border-left-width:6px"><p style="font-size:14px"><strong>' . ( $err ? '✖ ' : '✔ ' ) . '#' . esc_html( $it['order'] ) . ':</strong> ' . esc_html( $it['text'] ) . '</p></div>';
		}
	}

	public static function admin_action() {
		$order_id = isset( $_GET['order'] ) ? absint( $_GET['order'] ) : 0;
		check_admin_referer( 'zg_b2b_sv_' . $order_id );
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_die( 'Nedostatečná oprávnění.' );
		}
		$order = wc_get_order( $order_id );
		$do    = isset( $_GET['do'] ) ? sanitize_key( wp_unslash( $_GET['do'] ) ) : '';
		$back  = wp_get_referer() ? wp_get_referer() : admin_url();
		if ( ! $order ) {
			wp_safe_redirect( $back );
			exit;
		}
		self::flash_start( $order );
		if ( 'split' === $do ) {
			$r = self::split( $order );
			if ( is_wp_error( $r ) ) {
				$order->add_order_note( 'S&V STOCK: ' . $r->get_error_message() );
			} elseif ( $r->get_id() !== $order->get_id() ) {
				$back = $r->get_edit_order_url();
			}
		} elseif ( 'merge' === $do ) {
			$r = self::merge( $order );
			if ( is_wp_error( $r ) ) {
				$order->add_order_note( 'S&V STOCK: ' . $r->get_error_message() );
			} else {
				$back = $r->get_edit_order_url();
			}
		} elseif ( 'recalc' === $do ) {
			if ( ! self::recalc_pair( $order ) ) {
				$order->add_order_note( 'S&V STOCK: přepočet částek – beze změny, částky už sedí.' );
			}
		} elseif ( 'efrenum' === $do ) {
			self::ef_renumber( $order );
		} elseif ( 'efcust' === $do ) {
			self::sync_ef_customer_order( $order );
		} elseif ( 'eforder' === $do ) {
			self::recalc( $order );
			$order->save();
			self::create_ef_order( $order );
		} elseif ( 'efinv' === $do && self::invoice_button() ) {
			self::recalc( $order ); // DPH položek musí sedět i na faktuře
			$order->save();
			self::create_ef_invoice( $order );
		} elseif ( 'msgreset' === $do ) {
			self::messenger_reset( $order );
		} elseif ( 'messenger' === $do ) {
			$manual = isset( $_GET['parcels'] ) ? self::parse_parcels( sanitize_text_field( wp_unslash( $_GET['parcels'] ) ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification -- nonce ověřen výše
			$vs     = isset( $_GET['vs'] ) ? substr( preg_replace( '/\D+/', '', sanitize_text_field( wp_unslash( $_GET['vs'] ) ) ), -10 ) : null; // phpcs:ignore WordPress.Security.NonceVerification
			$res    = self::messenger_order( $order, ( $manual && array_map( 'floatval', $manual ) !== array_map( 'floatval', self::parcels( $order ) ) ) ? $manual : null, $vs ? $vs : null );
			if ( is_wp_error( $res ) ) {
				$order->add_order_note( 'Messenger: objednávka se nepodařila – ' . $res->get_error_message() );
			}
		} elseif ( 'mailsv' === $do ) {
			$res = self::mail_sv( $order );
			if ( is_wp_error( $res ) ) {
				$order->add_order_note( 'S&V STOCK: e-mail skladu neodeslán – ' . $res->get_error_message() );
			}
		} elseif ( 'svinvfind' === $do ) {
			if ( ! self::sv_invoice( $order ) ) {
				$order->add_order_note( 'S&V STOCK: faktura pro S&V v Eurofaktuře nenalezena (odběratel ' . zg_b2b_opt( 'sv_name' ) . ', od data objednávky, číslo ' . $order->get_order_number() . ' nebo stejná částka).' );
			}
		} elseif ( 'labels' === $do ) {
			$pdf = self::labels_pdf( $order );
			if ( ! is_wp_error( $pdf ) ) {
				nocache_headers();
				header( 'Content-Type: application/pdf' );
				header( 'Content-Disposition: inline; filename="Messenger-' . $order->get_order_number() . '.pdf"' );
				echo $pdf; // phpcs:ignore WordPress.Security.EscapeOutput
				exit;
			}
			$order->add_order_note( 'Messenger štítky: ' . $pdf->get_error_message() );
		} elseif ( 0 === strpos( $do, 'del' ) ) {
			$i    = (int) substr( $do, 3 );
			$list = self::invoices( $order );
			if ( isset( $list[ $i ] ) ) {
				if ( ! empty( $list[ $i ]['file'] ) && file_exists( $list[ $i ]['file'] ) ) {
					wp_delete_file( $list[ $i ]['file'] );
				}
				$order->add_order_note( 'S&V STOCK: faktura ' . $list[ $i ]['number'] . ' smazána.' );
				unset( $list[ $i ] );
				$order->update_meta_data( '_zg_sv_invoices', array_values( $list ) );
				$order->save();
			}
		}
		wp_safe_redirect( $back );
		exit;
	}

	/* ---------------------------------------------------------------------
	 * Nastavení (sekce 5)
	 * ------------------------------------------------------------------- */

	public static function defaults() {
		return array(
			'sv_module'        => 'no',
			'sv_categories'    => array(),
			'sv_shipping'      => 'keep',
			'sv_ef_invoice'    => 'no',
			'sv_email'         => '',
			'sv_email_cc'      => '',
			'sv_invoice_to'    => '',
			'sv_due_days'      => '14',
			'sv_name'          => 'S & V STOCK s.r.o.',
			'sv_ico'           => '',
			'sv_dic'           => '',
			'sv_street'        => 'Milady Horákové',
			'sv_house'         => '2724',
			'sv_city'          => 'Kladno',
			'sv_zip'           => '27201',
			'sv_contact'       => '',
			'sv_phone'         => '',
			'sv_ef_wh_field'   => '',
			'sv_ef_wh_value'   => '',
			'sv_msg_customer'  => '',
			'sv_msg_password'  => '',
			'sv_msg_import'    => '',
			'sv_msg_type'      => '',
			'sv_msg_test'      => 'yes',
			'sv_msg_age'       => 'yes',
			'sv_msg_vs'        => 'order',
			'sv_msg_parcel_kg' => '8',
			'sv_msg_parcel_fixed' => '10',
			'sv_msg_by_carton' => 'yes',
			'sv_msg_format'    => '',
		);
	}

	public static function sanitize( $in, $old ) {
		$d   = self::defaults();
		$out = array();
		$out['sv_module'] = defined( 'ZG_B2B_SV_DISABLE' ) && ZG_B2B_SV_DISABLE ? ( isset( $old['sv_module'] ) ? $old['sv_module'] : 'no' ) : ( empty( $in['sv_module'] ) ? 'no' : 'yes' );
		if ( empty( $in['sv_categories_present'] ) ) {
			$out['sv_categories'] = array_map( 'intval', (array) ( isset( $old['sv_categories'] ) ? $old['sv_categories'] : array() ) );
		} else {
			$cats                 = array_filter( array_map( 'absint', isset( $in['sv_categories'] ) ? (array) $in['sv_categories'] : array() ) );
			$out['sv_categories'] = array_values( array_unique( array_map( function ( $c ) { return zg_b2b_original_id( $c, 'product_cat' ); }, $cats ) ) );
		}
		$out['sv_shipping']   = isset( $in['sv_shipping'] ) && 'move' === $in['sv_shipping'] ? 'move' : 'keep';
		$out['sv_ef_invoice'] = empty( $in['sv_ef_invoice'] ) ? 'no' : 'yes';
		$out['sv_email']      = isset( $in['sv_email'] ) && is_email( $in['sv_email'] ) ? sanitize_email( $in['sv_email'] ) : '';
		$out['sv_email_cc']   = isset( $in['sv_email_cc'] ) ? implode( ', ', array_filter( array_map( 'sanitize_email', array_map( 'trim', explode( ',', (string) $in['sv_email_cc'] ) ) ), 'is_email' ) ) : '';
		$out['sv_due_days']   = isset( $in['sv_due_days'] ) && (int) $in['sv_due_days'] > 0 ? (string) min( 365, (int) $in['sv_due_days'] ) : '14';
		$out['sv_invoice_to'] = isset( $in['sv_invoice_to'] ) && is_email( $in['sv_invoice_to'] ) ? sanitize_email( $in['sv_invoice_to'] ) : '';
		foreach ( array( 'sv_name', 'sv_ico', 'sv_dic', 'sv_street', 'sv_house', 'sv_city', 'sv_zip', 'sv_contact', 'sv_phone', 'sv_ef_wh_value', 'sv_msg_customer', 'sv_msg_import', 'sv_msg_type', 'sv_msg_parcel_kg', 'sv_msg_parcel_fixed', 'sv_msg_format' ) as $k ) {
			$out[ $k ] = isset( $in[ $k ] ) ? sanitize_text_field( $in[ $k ] ) : $d[ $k ];
		}
		$out['sv_ef_wh_field']  = isset( $in['sv_ef_wh_field'] ) ? preg_replace( '/[^A-Za-z:]/', '', $in['sv_ef_wh_field'] ) : '';
		$out['sv_msg_password'] = isset( $in['sv_msg_password'] ) && '' !== trim( $in['sv_msg_password'] ) ? sanitize_text_field( $in['sv_msg_password'] ) : ( isset( $old['sv_msg_password'] ) ? $old['sv_msg_password'] : '' );
		$out['sv_msg_test']     = empty( $in['sv_msg_test'] ) ? 'no' : 'yes';
		$out['sv_msg_age']      = empty( $in['sv_msg_age'] ) ? 'no' : 'yes';
		$out['sv_msg_vs']       = isset( $in['sv_msg_vs'] ) && in_array( $in['sv_msg_vs'], array( 'order', 'sv_invoice', 'ef_invoice' ), true ) ? $in['sv_msg_vs'] : 'order';
		$out['sv_msg_by_carton'] = empty( $in['sv_msg_by_carton'] ) ? 'no' : 'yes';
		return $out;
	}

	private static function cat_tree( $selected, $parent = 0, $depth = 0 ) {
		$terms = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false, 'parent' => $parent, 'orderby' => 'name' ) );
		if ( is_wp_error( $terms ) || ! $terms ) {
			return;
		}
		foreach ( $terms as $t ) {
			printf(
				'<label style="display:block;margin:3px 0 3px %dpx"><input type="checkbox" name="zg_b2b_settings[sv_categories][]" value="%d" %s> %s</label>',
				(int) ( $depth * 22 ),
				(int) $t->term_id,
				checked( in_array( (int) $t->term_id, $selected, true ), true, false ),
				esc_html( $t->name )
			);
			self::cat_tree( $selected, $t->term_id, $depth + 1 );
		}
	}

	public static function render_settings( $s ) {
		$f = function ( $key, $label, $desc = '', $type = 'text', $w = '' ) use ( $s ) {
			$val = 'password' === $type ? '' : ( isset( $s[ $key ] ) ? $s[ $key ] : '' );
			$ph  = 'password' === $type && ! empty( $s[ $key ] ) ? '•••••••• (uloženo – vyplňte jen pro změnu)' : '';
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td><input class="regular-text" ' . ( $w ? 'style="max-width:' . esc_attr( $w ) . '"' : '' ) . ' type="' . esc_attr( $type ) . '" name="zg_b2b_settings[' . esc_attr( $key ) . ']" value="' . esc_attr( $val ) . '" placeholder="' . esc_attr( $ph ) . '" autocomplete="off">' . ( $desc ? '<p class="description">' . wp_kses_post( $desc ) . '</p>' : '' ) . '</td></tr>';
		};
		$off = defined( 'ZG_B2B_SV_DISABLE' ) && ZG_B2B_SV_DISABLE;
		?>
		<h2 id="zg-sv">Modul: Lihoviny přes S&amp;V STOCK</h2>
		<p>Rozdělení objednávky s lihovinami (tlačítko v detailu objednávky), faktura Bombora → S&amp;V přes Eurofaktura API, nahrání faktury S&amp;V pro zákazníka a objednání Messengeru. Nouzové vypnutí: <code>define( 'ZG_B2B_SV_DISABLE', true );</code> ve <code>wp-config.php</code>.</p>
		<table class="form-table" role="presentation">
			<tr><th scope="row">Modul</th><td><label><input type="checkbox" name="zg_b2b_settings[sv_module]" value="1" <?php checked( 'yes', $s['sv_module'] ); ?> <?php disabled( $off ); ?>> Zapnout modul</label><?php echo $off ? ' <em style="color:#b32d2e">(nouzově vypnuto ve wp-config.php)</em>' : ''; ?></td></tr>
			<tr><th scope="row">Kategorie lihovin S&amp;V</th><td>
				<input type="hidden" name="zg_b2b_settings[sv_categories_present]" value="1">
				<div style="max-height:220px;overflow:auto;border:1px solid #dcdcde;padding:8px 12px;background:#fff;max-width:520px"><?php self::cat_tree( array_map( 'intval', (array) $s['sv_categories'] ) ); ?></div>
				<p class="description">Produkty z těchto kategorií (i podkategorií) se při rozdělení přesunou do objednávky pro S&amp;V. Produkty druhého skladu, které prodává Bombora (vlastní spotřeba / dárky), sem nezařazujte.</p></td></tr>
			<tr><th scope="row">Poplatek za dopravu</th><td><select name="zg_b2b_settings[sv_shipping]">
				<option value="keep" <?php selected( 'keep', $s['sv_shipping'] ); ?>>Ponechat v původní objednávce (lihoviny: stejná doprava za 0 Kč)</option>
				<option value="move" <?php selected( 'move', $s['sv_shipping'] ); ?>>Přesunout do objednávky lihovin</option>
			</select></td></tr>
			<tr><th scope="row">Eurofaktura</th><td><p>Po rozdělení se objednávka lihovin vždy založí v Eurofaktuře jako <strong>objednávka přijatá</strong> (odběratel S&amp;V). Fakturu z ní vystavujete ručně v Eurofaktuře.</p>
				<label><input type="checkbox" name="zg_b2b_settings[sv_ef_invoice]" value="1" <?php checked( 'yes', isset( $s['sv_ef_invoice'] ) ? $s['sv_ef_invoice'] : 'no' ); ?>> Zobrazit v objednávce tlačítko „Vystavit fakturu Bombora → S&amp;V“ (vystaví fakturu přes API)</label></td></tr>
			<?php
			$f( 'sv_email', 'E-mail skladu (expedice)', 'Komu odejde tlačítkem „Odeslat skladu“ objednávka lihovin s fakturou Bombora → S&amp;V a štítky Messenger v PDF.', 'email' );
			$f( 'sv_email_cc', 'E-mail skladu – kopie (Cc)', 'Jedna nebo více adres oddělených čárkou. Prázdné = ' . esc_html( zg_b2b_contact_email() ) . '.', 'text', '360px' );
			$f( 'sv_due_days', 'Interní splatnost faktur S&V (dny)', 'Jen pro vaši kontrolu (box objednávky ukáže „Po splatnosti“). Zákazník splatnost ani „Nezaplaceno“ nevidí – řídí se fakturou S&amp;V; v Můj účet vidí jen „Zaplaceno“, až ho označíte.', 'text', '80px' );
			$f( 'sv_invoice_to', 'Faktura pro S&V ke kontrole', 'Kam poslat PDF faktury Bombora → S&amp;V. Prázdné = ' . esc_html( zg_b2b_contact_email() ) . '.', 'email' );
			$f( 'sv_name', 'S&V – název' );
			$f( 'sv_ico', 'S&V – IČO', '', 'text', '180px' );
			$f( 'sv_dic', 'S&V – DIČ', '', 'text', '180px' );
			$f( 'sv_street', 'S&V – ulice (vyzvednutí)' );
			$f( 'sv_house', 'S&V – číslo domu', '', 'text', '120px' );
			$f( 'sv_city', 'S&V – město' );
			$f( 'sv_zip', 'S&V – PSČ', '', 'text', '120px' );
			$f( 'sv_contact', 'S&V – kontaktní osoba', 'Pro kurýra Messenger (povinné).' );
			$f( 'sv_phone', 'S&V – telefon', 'Pro kurýra Messenger (povinné).' );
			$f( 'sv_ef_wh_field', 'Eurofaktura – pole skladu', 'Název pole skladu v API (dokladu), např. <code>warehouse</code>; pro sklad na položce prefix <code>item:</code>, např. <code>item:warehouse</code>. Ověřte v testu API metodou <code>SalesInvoiceGet</code> na existující faktuře ze skladu S&amp;V.', 'text', '240px' );
			$f( 'sv_ef_wh_value', 'Eurofaktura – sklad S&V', 'Kód/název skladu S&amp;V STOCK v Eurofaktuře.', 'text', '240px' );
			$f( 'sv_msg_customer', 'Messenger – zákaznické číslo', 'Lze i v wp-config: <code>ZG_MSG_CUSTOMER</code>, <code>ZG_MSG_PASSWORD</code>, <code>ZG_MSG_IMPORT_KEY</code>.', 'text', '180px' );
			$f( 'sv_msg_password', 'Messenger – heslo', '', 'password', '240px' );
			$f( 'sv_msg_import', 'Messenger – importKey', 'Přidělí Messenger po zapnutí importéru.', 'text', '240px' );
			$f( 'sv_msg_type', 'Messenger – typ přepravy', 'Číslo dohodnuté s Messengerem (<code>typ_prepravy</code>).', 'text', '120px' );
			$f( 'sv_msg_parcel_fixed', 'Hmotnost 1 balíku (kg)', 'Posílá se Messengeru za každý balík bez ohledu na skutečnou váhu (1 karton = 1 balík). Prázdné = skutečná hmotnost z produktů.', 'text', '80px' );
			$f( 'sv_msg_parcel_kg', 'Max. kg na balík', 'Jen pro produkty bez velikosti kartonu (nebo když je počítání podle kartonů vypnuté): balíky = hmotnost / tato hodnota.', 'text', '80px' );
			$f( 'sv_msg_format', 'Formát štítků', '2 = A4, 3 = termo 105×66, 4 = termo 100×150; prázdné = výchozí z Messengeru.', 'text', '80px' );
			?>
			<tr><th scope="row">Messenger – variabilní symbol</th><td>
				<?php $vs_opt = isset( $s['sv_msg_vs'] ) ? $s['sv_msg_vs'] : 'order'; ?>
				<select name="zg_b2b_settings[sv_msg_vs]">
					<option value="order" <?php selected( 'order', $vs_opt ); ?>>Číslo objednávky (číslice, např. GG2690003 → 2690003)</option>
					<option value="sv_invoice" <?php selected( 'sv_invoice', $vs_opt ); ?>>Číslo faktury S&amp;V pro zákazníka (nahraná)</option>
					<option value="ef_invoice" <?php selected( 'ef_invoice', $vs_opt ); ?>>Číslo faktury Bombora → S&amp;V (Eurofaktura)</option>
				</select>
				<p class="description">Posílá se jen u dobírky. Jen číslice, max. 10 (např. 2026-06768 → 202606768). Když faktura ještě není, použije se číslo objednávky. Před objednáním jde VS v objednávce ručně upravit.</p></td></tr>
			<tr><th scope="row">Messenger – volby</th><td>
				<label><input type="checkbox" name="zg_b2b_settings[sv_msg_by_carton]" value="1" <?php checked( 'yes', isset( $s['sv_msg_by_carton'] ) ? $s['sv_msg_by_carton'] : 'yes' ); ?>> Počet balíků (štítků) podle kartonů – 1 karton = 1 balík; velikost kartonu = krok množství produktu (Min Max Quantities)</label><br>
				<label><input type="checkbox" name="zg_b2b_settings[sv_msg_age]" value="1" <?php checked( 'yes', $s['sv_msg_age'] ); ?>> Kontrola věku při doručení</label><br>
				<label><input type="checkbox" name="zg_b2b_settings[sv_msg_test]" value="1" <?php checked( 'yes', $s['sv_msg_test'] ); ?>> Testovací prostředí (api-test.messenger.cz – nevznikne skutečná zásilka)</label></td></tr>
		</table>
		<?php
	}
}
