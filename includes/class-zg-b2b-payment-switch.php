<?php
/**
 * Změna způsobu platby v detailu objednávky (admin, všechny objednávky).
 *
 * Výběr ve sloupci „Obecné“ se synchronizuje do nativního pole WooCommerce
 * `_payment_method` (Fakturace → Způsob platby), takže ukládá sám WooCommerce
 * tlačítkem „Aktualizovat“. Mění se jen e-shop – Eurofaktura ani Messenger ne.
 * U objednávky lihovin s už objednaným Messengerem se při změně dobírky
 * zapíše upozornění, že je potřeba „Zadat přepravu znovu“.
 *
 * @package ZG_B2B
 */

defined( 'ABSPATH' ) || exit;

class ZG_B2B_Payment_Switch {

	public static function init() {
		add_action( 'woocommerce_admin_order_data_after_order_details', array( __CLASS__, 'render' ) );
		add_action( 'woocommerce_process_shop_order_meta', array( __CLASS__, 'after_save' ), 60 );
	}

	/** Zapnuté platební metody + aktuální metoda objednávky (i kdyby byla vypnutá). */
	private static function gateways( WC_Order $order ) {
		$out = array();
		foreach ( WC()->payment_gateways()->payment_gateways() as $id => $gw ) {
			if ( 'yes' === $gw->enabled || $id === $order->get_payment_method() ) {
				$out[ $id ] = wp_strip_all_tags( $gw->get_title() );
			}
		}
		if ( $order->get_payment_method() && ! isset( $out[ $order->get_payment_method() ] ) ) {
			$out[ $order->get_payment_method() ] = $order->get_payment_method_title() ? $order->get_payment_method_title() : $order->get_payment_method();
		}
		return $out;
	}

	private static function is_cod_id( $id, $title = '' ) {
		return 'cod' === $id || false !== mb_stripos( (string) $title, 'dobír' );
	}

	public static function render( $order ) {
		if ( ! $order instanceof WC_Order || ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}
		$current = $order->get_payment_method();
		$msg     = $order->get_meta( '_zg_sv_msg' );
		echo '<p class="form-field form-field-wide zg-pay-switch"><label for="zg_pay_switch">Způsob platby</label>';
		echo '<select id="zg_pay_switch" class="wc-enhanced-select" style="width:100%">';
		if ( ! $current ) {
			echo '<option value="">— neuvedeno —</option>';
		}
		foreach ( self::gateways( $order ) as $id => $title ) {
			echo '<option value="' . esc_attr( $id ) . '"' . selected( $current, $id, false ) . '>' . esc_html( $title ) . '</option>';
		}
		echo '</select>';
		echo '<input type="hidden" name="zg_pay_orig" value="' . esc_attr( $current ) . '">';
		echo '<span class="description">Uloží se tlačítkem „Aktualizovat“. Mění se jen v e-shopu – Eurofakturu upravte ručně.';
		if ( $msg ) {
			echo '<br><strong style="color:#b32d2e">Messenger je už objednaný (č. ' . esc_html( $msg['id'] ) . ')</strong> – při změně dobírky použijte v panelu lihovin „Zadat přepravu znovu“.';
		}
		echo '</span></p>';
		?>
		<script>
		jQuery( function ( $ ) {
			var $sw = $( '#zg_pay_switch' ), $native = $( 'select[name="_payment_method"]' );
			if ( ! $native.length ) { return; }
			$sw.on( 'change', function () {
				var v = $( this ).val();
				if ( ! $native.find( 'option[value="' + v + '"]' ).length ) {
					$native.append( $( '<option>' ).val( v ).text( $sw.find( ':selected' ).text() ) );
				}
				$native.val( v ).trigger( 'change' );
			} );
			$native.on( 'change', function () {
				if ( $sw.val() !== $native.val() && $sw.find( 'option[value="' + $native.val() + '"]' ).length ) {
					$sw.val( $native.val() ).trigger( 'change.select2' );
				}
			} );
		} );
		</script>
		<?php
	}

	/** Po uložení WooCommercem: poznámka o změně a upozornění na Messenger. */
	public static function after_save( $order_id ) {
		if ( ! isset( $_POST['zg_pay_orig'] ) || ! current_user_can( 'edit_shop_orders' ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- nonce ověřuje WooCommerce (woocommerce_meta_nonce)
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$old = sanitize_text_field( wp_unslash( $_POST['zg_pay_orig'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$new = $order->get_payment_method();
		if ( $old === $new ) {
			return;
		}
		$gws       = WC()->payment_gateways()->payment_gateways();
		$old_title = isset( $gws[ $old ] ) ? wp_strip_all_tags( $gws[ $old ]->get_title() ) : ( $old ? $old : '—' );
		$user      = wp_get_current_user();
		$order->add_order_note( 'Způsob platby změněn: ' . $old_title . ' → ' . $order->get_payment_method_title() . ' (' . $user->display_name . '). Eurofaktura se nemění.' );
		$msg = $order->get_meta( '_zg_sv_msg' );
		if ( $msg && self::is_cod_id( $old, $old_title ) !== self::is_cod_id( $new, $order->get_payment_method_title() ) ) {
			$order->add_order_note( 'Pozor: Messenger č. ' . $msg['id'] . ' byl objednán ' . ( self::is_cod_id( $old, $old_title ) ? 's dobírkou' : 'bez dobírky' ) . ' – po změně platby použijte „Zadat přepravu znovu“ a objednejte Messenger znovu (starou zásilku zrušte u Messengeru).' );
		}
	}
}
