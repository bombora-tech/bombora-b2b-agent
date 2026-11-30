<?php
/**
 * Modul: Doprava zdarma – centrální hranice pro každou zónu dopravy v CZK i EUR.
 *
 * Jedna tabulka (Bombora → B2B Agent → Doprava zdarma):
 *  - hranice dopravy zdarma pro každou zónu WooCommerce, pevně v CZK i EUR (bez kurzu),
 *  - volitelně ceny dopravy podle hodnoty objednávky (pevně v CZK i EUR),
 *  - porovnává se vždy mezisoučet zboží BEZ DPH po slevách (celý košík, včetně lihovin a piva).
 *
 * Funguje nad libovolnou metodou (Flexible Shipping, paušál, nativní „Doprava zdarma“):
 *  - placené metody zóny dostanou po dosažení hranice cenu 0,
 *  - nativní „Doprava zdarma“ (min. částka) se zobrazí podle hranice z modulu,
 *  - osobní odběr se nemění.
 *
 * Hodnoty pro web: [zg_free_shipping zone="nl"], [zg_free_shipping_table],
 * v košíku a pokladně řádek „Do dopravy zdarma zbývá …“.
 */

defined( 'ABSPATH' ) || exit;

class ZG_B2B_Free_Shipping {

	/** Metody, kterých se modul nikdy nedotkne. */
	const SKIP_METHODS = array( 'local_pickup', 'pickup_location', 'legacy_local_pickup' );

	public static function defaults() {
		return array(
			'fs_module'    => 'no',
			'fs_rate'      => '25',
			'fs_remaining' => 'yes',
			'fs_zones'     => array(),
			'fs_rev'       => '0',
		);
	}

	public static function enabled() {
		if ( defined( 'ZG_B2B_FS_DISABLE' ) && ZG_B2B_FS_DISABLE ) {
			return false;
		}
		return 'yes' === zg_b2b_opt( 'fs_module' );
	}

	public static function init() {
		add_shortcode( 'zg_free_shipping', array( __CLASS__, 'sc_threshold' ) );
		add_shortcode( 'zg_free_shipping_table', array( __CLASS__, 'sc_table' ) );

		if ( ! self::enabled() ) {
			return;
		}
		add_filter( 'woocommerce_package_rates', array( __CLASS__, 'package_rates' ), 999, 2 );
		add_filter( 'woocommerce_shipping_free_shipping_is_available', array( __CLASS__, 'native_free_available' ), 20, 3 );
		add_filter( 'woocommerce_cart_shipping_method_full_label', array( __CLASS__, 'label' ), 20, 2 );
		add_action( 'woocommerce_cart_totals_after_shipping', array( __CLASS__, 'remaining_row' ) );
		add_action( 'woocommerce_review_order_after_shipping', array( __CLASS__, 'remaining_row' ) );
	}

	/* ---------------------------------------------------------------------
	 * Data
	 * ------------------------------------------------------------------- */

	/** Nastavení zón (klíč = ID zóny WooCommerce). */
	public static function zones() {
		$z = zg_b2b_opt( 'fs_zones' );
		return is_array( $z ) ? $z : array();
	}

	/** Je aktivní měna EUR? (WCML) */
	private static function is_eur() {
		return 'EUR' === get_woocommerce_currency();
	}

	private static function rate() {
		$r = (float) str_replace( ',', '.', (string) zg_b2b_opt( 'fs_rate' ) );
		return $r > 0 ? $r : 25.0;
	}

	/** Částka v aktivní měně: EUR pevně, prázdné EUR = CZK / kurz (zaokrouhleno na celé €). */
	private static function amount( $czk, $eur ) {
		if ( '' === $czk || null === $czk ) {
			return null;
		}
		if ( ! self::is_eur() ) {
			return (float) $czk;
		}
		if ( '' !== $eur && null !== $eur ) {
			return (float) $eur;
		}
		return round( (float) $czk / self::rate() );
	}

	/** Hranice dopravy zdarma zóny v aktivní měně (null = bez hranice). */
	public static function threshold( $zone_id ) {
		$zones = self::zones();
		if ( ! isset( $zones[ $zone_id ] ) ) {
			return null;
		}
		return self::amount( $zones[ $zone_id ]['czk'], $zones[ $zone_id ]['eur'] );
	}

	/** Mezisoučet zboží bez DPH po slevách (celý košík) v aktivní měně. */
	public static function cart_value() {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return 0.0;
		}
		return max( 0.0, (float) WC()->cart->get_subtotal() - (float) WC()->cart->get_discount_total() );
	}

	private static function zone_id_for_package( $package ) {
		if ( empty( $package['destination']['country'] ) ) {
			return null;
		}
		$zone = WC_Shipping_Zones::get_zone_matching_package( $package );
		return $zone ? (int) $zone->get_id() : null;
	}

	/** Zóna podle aktuální doručovací adresy v košíku. */
	private static function current_zone_id() {
		if ( ! WC()->cart ) {
			return null;
		}
		$packages = WC()->cart->get_shipping_packages();
		return $packages ? self::zone_id_for_package( reset( $packages ) ) : null;
	}

	/** Hranice pro adresu (země + PSČ), např. ('CZ', '11000') = Praha. null = bez hranice / modul vypnutý. */
	public static function threshold_for( $country, $postcode = '' ) {
		if ( ! self::enabled() || ! class_exists( 'WC_Shipping_Zones' ) ) {
			return null;
		}
		$zone_id = self::zone_id_for_package( array( 'destination' => array( 'country' => strtoupper( (string) $country ), 'state' => '', 'postcode' => (string) $postcode, 'city' => '', 'address' => '', 'address_2' => '' ) ) );
		return null === $zone_id ? null : self::threshold( $zone_id );
	}

	/**
	 * Stav dopravy zdarma pro aktuální košík (pro ukazatele v šablonách webu).
	 * null = modul vypnutý / bez košíku; threshold null = zóna bez dopravy zdarma.
	 */
	public static function info() {
		if ( ! self::enabled() || ! function_exists( 'WC' ) || ! WC()->cart ) {
			return null;
		}
		$zone_id = self::current_zone_id();
		$limit   = null === $zone_id ? null : self::threshold( $zone_id );
		$value   = self::cart_value();
		$zones   = self::zones();
		return array(
			'zone'      => $zone_id,
			'label'     => null !== $zone_id && isset( $zones[ $zone_id ] ) ? self::zone_label( $zone_id, $zones[ $zone_id ] ) : '',
			'threshold' => $limit,
			'value'     => $value,
			'remaining' => null === $limit ? null : max( 0.0, $limit - $value ),
			'free'      => null !== $limit && $value >= $limit,
			'pct'       => null === $limit || $limit <= 0 ? 100 : (int) min( 100, max( 0, round( $value / $limit * 100 ) ) ),
		);
	}

	/** Hmotnost košíku v kg. */
	private static function cart_weight() {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return 0.0;
		}
		$w = (float) WC()->cart->get_cart_contents_weight();
		return 'kg' === get_option( 'woocommerce_weight_unit', 'kg' ) ? $w : (float) wc_get_weight( $w, 'kg' );
	}

	/**
	 * Pevná cena dopravy ze zóny (pásma podle hodnoty objednávky nebo hmotnosti), null = ponechat cenu metody.
	 * Hmotnost: pásmo „nad X kg“ platí pro hmotnost větší než X (do 100 kg = první pásmo, 100,01+ = další).
	 */
	private static function tier_cost( $zone_id, $value ) {
		$zones = self::zones();
		if ( empty( $zones[ $zone_id ]['tiers'] ) ) {
			return null;
		}
		$weight = isset( $zones[ $zone_id ]['basis'] ) && 'weight' === $zones[ $zone_id ]['basis'];
		$kg     = $weight ? self::cart_weight() : 0.0;
		$cost   = null;
		$best   = -1;
		foreach ( $zones[ $zone_id ]['tiers'] as $t ) {
			if ( $weight ) {
				$from = isset( $t['from_kg'] ) && '' !== $t['from_kg'] ? (float) $t['from_kg'] : null;
				$hit  = null !== $from && ( 0.0 === $from || $kg > $from );
			} else {
				$from = self::amount( $t['from_czk'], $t['from_eur'] );
				$hit  = null !== $from && $value >= $from;
			}
			if ( $hit && $from > $best ) {
				$best = $from;
				$cost = self::amount( $t['cost_czk'], $t['cost_eur'] );
			}
		}
		return $cost;
	}

	/* ---------------------------------------------------------------------
	 * Doprava
	 * ------------------------------------------------------------------- */

	public static function package_rates( $rates, $package ) {
		$zone_id = self::zone_id_for_package( $package );
		if ( null === $zone_id ) {
			return $rates;
		}
		$limit = self::threshold( $zone_id );
		$value = self::cart_value();
		$free  = null !== $limit && $value >= $limit;
		$tier  = $free ? null : self::tier_cost( $zone_id, $value );
		if ( ! $free && null === $tier ) {
			return $rates;
		}
		foreach ( $rates as $rate ) {
			if ( in_array( $rate->get_method_id(), self::SKIP_METHODS, true ) || 'free_shipping' === $rate->get_method_id() ) {
				continue;
			}
			self::set_cost( $rate, $free ? 0.0 : (float) $tier );
		}
		return $rates;
	}

	private static function set_cost( $rate, $cost ) {
		$taxable = false;
		$method  = WC_Shipping_Zones::get_shipping_method( $rate->get_instance_id() );
		if ( $method && isset( $method->tax_status ) ) {
			$taxable = 'taxable' === $method->tax_status;
		} else {
			$taxable = array_sum( (array) $rate->get_taxes() ) > 0;
		}
		$rate->set_cost( wc_format_decimal( $cost, wc_get_price_decimals() ) );
		$rate->set_taxes( $taxable && $cost > 0 && wc_tax_enabled() ? WC_Tax::calc_shipping_tax( $cost, WC_Tax::get_shipping_tax_rates() ) : array() );
	}

	/** Nativní metoda „Doprava zdarma“: dostupnost podle hranice z modulu. */
	public static function native_free_available( $available, $package, $method = null ) {
		if ( $method && isset( $method->requires ) && ! in_array( $method->requires, array( '', 'min_amount' ), true ) ) {
			return $available; // Metoda vázaná na kupón – ponechat.
		}
		$zone_id = self::zone_id_for_package( $package );
		$limit   = null === $zone_id ? null : self::threshold( $zone_id );
		return null === $limit ? $available : self::cart_value() >= $limit;
	}

	public static function label( $label, $rate ) {
		if ( (float) $rate->get_cost() > 0 || in_array( $rate->get_method_id(), self::SKIP_METHODS, true ) ) {
			return $label;
		}
		if ( preg_match( '/zdarma|free|kostenlos|gratis/iu', wp_strip_all_tags( $label ) ) ) {
			return $label;
		}
		return $label . ': <strong class="zg-fs-free">' . esc_html__( 'zdarma', 'zg-b2b' ) . '</strong>';
	}

	/** Řádek „Do dopravy zdarma zbývá …“ v košíku a pokladně. */
	public static function remaining_row() {
		// Šablona webu (snippet „ZG B2B design“) má vlastní ukazatel napojený na modul → nezdvojovat.
		if ( 'yes' !== zg_b2b_opt( 'fs_remaining' ) || ! zg_b2b_can_see_prices() || function_exists( 'zgb_fs_info' ) ) {
			return;
		}
		$zone_id = self::current_zone_id();
		$limit   = null === $zone_id ? null : self::threshold( $zone_id );
		if ( null === $limit ) {
			return;
		}
		$left = $limit - self::cart_value();
		if ( $left <= 0 ) {
			return;
		}
		$pct = $limit > 0 ? min( 100, max( 0, round( self::cart_value() / $limit * 100 ) ) ) : 0;
		printf(
			'<tr class="zg-fs-remaining"><td colspan="2"><div class="zg-fs-remaining__text">%s</div><div class="zg-fs-remaining__bar"><span style="width:%d%%"></span></div></td></tr>',
			wp_kses_post( sprintf( /* translators: %s: částka */ __( 'Do dopravy zdarma zbývá %s bez DPH', 'zg-b2b' ), '<strong>' . wc_price( $left ) . '</strong>' ) ),
			(int) $pct
		);
	}

	/* ---------------------------------------------------------------------
	 * Shortcody
	 * ------------------------------------------------------------------- */

	private static function find_zone( $key ) {
		$key = strtolower( trim( (string) $key ) );
		foreach ( self::zones() as $id => $z ) {
			if ( $key === (string) $id || ( '' !== $z['code'] && $key === strtolower( $z['code'] ) ) ) {
				return (int) $id;
			}
		}
		return null;
	}

	private static function zone_label( $id, $z ) {
		$l = zg_b2b_is_en() ? $z['label_en'] : $z['label_cs'];
		if ( '' === $l ) {
			$l = $z['label_cs'];
		}
		if ( '' === $l ) {
			$zone = WC_Shipping_Zones::get_zone( $id );
			$l    = $zone ? $zone->get_zone_name() : '';
		}
		return $l;
	}

	/** [zg_free_shipping zone="nl" vat="1"] → „1 000,00 €“ (podle aktivní měny). */
	public static function sc_threshold( $atts ) {
		$a  = shortcode_atts( array( 'zone' => '', 'vat' => '0' ), $atts, 'zg_free_shipping' );
		$id = self::find_zone( $a['zone'] );
		$v  = null === $id ? null : self::threshold( $id );
		if ( null === $v ) {
			return '';
		}
		$out = wc_price( $v, array( 'decimals' => 0 ) );
		if ( '1' === (string) $a['vat'] ) {
			$out .= ' ' . esc_html__( 'bez DPH', 'zg-b2b' );
		}
		return $out;
	}

	/** [zg_free_shipping_table] → tabulka zón s hranicí dopravy zdarma. */
	public static function sc_table() {
		$rows = '';
		foreach ( self::zones() as $id => $z ) {
			$v = self::threshold( $id );
			if ( null === $v || 'yes' !== $z['show'] ) {
				continue;
			}
			$rows .= '<tr><td>' . esc_html( self::zone_label( $id, $z ) ) . '</td><td>' . wc_price( $v, array( 'decimals' => 0 ) ) . '</td></tr>';
		}
		if ( '' === $rows ) {
			return '';
		}
		return '<table class="zg-fs-table"><thead><tr><th>' . esc_html__( 'Doručení', 'zg-b2b' ) . '</th><th>' . esc_html__( 'Doprava zdarma od (bez DPH)', 'zg-b2b' ) . '</th></tr></thead><tbody>' . $rows . '</tbody></table>';
	}

	/* ---------------------------------------------------------------------
	 * Nastavení
	 * ------------------------------------------------------------------- */

	/** Všechny zóny WooCommerce (vč. „Ostatní lokality“). */
	private static function wc_zones() {
		$out = array();
		foreach ( WC_Shipping_Zones::get_zones() as $z ) {
			$out[ (int) $z['id'] ] = array( 'name' => $z['zone_name'], 'where' => wp_strip_all_tags( $z['formatted_zone_location'] ) );
		}
		$out[0] = array( 'name' => 'Ostatní lokality', 'where' => 'zóna pro adresy mimo ostatní zóny' );
		return $out;
	}

	private static function num( $v ) {
		$v = str_replace( array( ' ', "\xc2\xa0", ',' ), array( '', '', '.' ), trim( (string) $v ) );
		return is_numeric( $v ) && (float) $v >= 0 ? (string) ( 0 + $v ) : '';
	}

	/** Řádky „od CZK | od EUR | cena CZK | cena EUR“. */
	private static function parse_tiers( $text ) {
		$tiers = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $text ) as $line ) {
			$p = array_map( 'trim', explode( '|', $line ) );
			if ( count( $p ) < 3 || '' === self::num( $p[0] ) || '' === self::num( $p[2] ) ) {
				continue;
			}
			$tiers[] = array(
				'from_czk' => self::num( $p[0] ),
				'from_eur' => self::num( $p[1] ),
				'cost_czk' => self::num( $p[2] ),
				'cost_eur' => isset( $p[3] ) ? self::num( $p[3] ) : '',
			);
		}
		usort( $tiers, function ( $a, $b ) { return (float) $a['from_czk'] <=> (float) $b['from_czk']; } );
		return $tiers;
	}

	/** Pásma z formuláře (řádky polí). První pásmo vždy od 0. */
	private static function parse_tier_rows( $rows, $basis = 'value' ) {
		$tiers = array();
		$first = true;
		$key   = 'weight' === $basis ? 'from_kg' : 'from_czk';
		foreach ( (array) $rows as $r ) {
			$cost_czk = self::num( isset( $r['cost_czk'] ) ? $r['cost_czk'] : '' );
			$from     = $first ? '0' : self::num( isset( $r[ $key ] ) ? $r[ $key ] : '' );
			$first    = false;
			if ( '' === $cost_czk || '' === $from ) {
				continue;
			}
			$t = array(
				'from_czk' => 'weight' === $basis ? '' : $from,
				'from_eur' => 'weight' === $basis ? '' : ( '0' === $from ? '0' : self::num( isset( $r['from_eur'] ) ? $r['from_eur'] : '' ) ),
				'cost_czk' => $cost_czk,
				'cost_eur' => self::num( isset( $r['cost_eur'] ) ? $r['cost_eur'] : '' ),
			);
			if ( 'weight' === $basis ) {
				$t['from_kg'] = $from;
			}
			$tiers[] = $t;
		}
		usort( $tiers, function ( $a, $b ) use ( $key ) { return (float) $a[ $key ] <=> (float) $b[ $key ]; } );
		return $tiers;
	}

	private static function tiers_text( $tiers ) {
		$l = array();
		foreach ( (array) $tiers as $t ) {
			$l[] = $t['from_czk'] . ' | ' . $t['from_eur'] . ' | ' . $t['cost_czk'] . ' | ' . $t['cost_eur'];
		}
		return implode( "\n", $l );
	}

	/** Výsledek prvního volání v tomto požadavku (WordPress může sanitize zavolat 2×). */
	private static $sanitized = null;

	public static function sanitize( $in, $old ) {
		if ( null !== self::$sanitized ) {
			return self::$sanitized;
		}
		self::$sanitized = self::do_sanitize( $in, $old );
		return self::$sanitized;
	}

	private static function do_sanitize( $in, $old ) {
		$out     = array();
		$old_rev = isset( $old['fs_rev'] ) ? (string) $old['fs_rev'] : '0';
		// Uložení bez této záložky, nebo ze starého (dříve otevřeného) formuláře → hodnoty neměnit.
		// Chrání před přepsáním nastavení z jiné, dávno otevřené záložky prohlížeče.
		$stale = ! empty( $in['fs_present'] ) && ( ! isset( $in['fs_rev'] ) || (string) $in['fs_rev'] !== $old_rev );
		if ( empty( $in['fs_present'] ) || $stale ) {
			foreach ( self::defaults() as $k => $v ) {
				$out[ $k ] = isset( $old[ $k ] ) ? $old[ $k ] : $v;
			}
			if ( $stale ) {
				set_transient( 'zg_b2b_fs_stale', 1, 300 );
			}
			return $out;
		}
		$out['fs_module'] = defined( 'ZG_B2B_FS_DISABLE' ) && ZG_B2B_FS_DISABLE ? ( isset( $old['fs_module'] ) ? $old['fs_module'] : 'no' ) : ( empty( $in['fs_module'] ) ? 'no' : 'yes' );
		$rate                = self::num( isset( $in['fs_rate'] ) ? $in['fs_rate'] : '' );
		$out['fs_rate']      = '' !== $rate && (float) $rate > 0 ? $rate : '25';
		$out['fs_remaining'] = empty( $in['fs_remaining'] ) ? 'no' : 'yes';
		$out['fs_zones']     = array();
		foreach ( ( isset( $in['fs_zones'] ) ? (array) $in['fs_zones'] : array() ) as $id => $z ) {
			$row = array(
				'czk'      => self::num( isset( $z['czk'] ) ? $z['czk'] : '' ),
				'eur'      => self::num( isset( $z['eur'] ) ? $z['eur'] : '' ),
				'code'     => sanitize_key( isset( $z['code'] ) ? $z['code'] : '' ),
				'label_cs' => sanitize_text_field( isset( $z['label_cs'] ) ? $z['label_cs'] : '' ),
				'label_en' => sanitize_text_field( isset( $z['label_en'] ) ? $z['label_en'] : '' ),
				'show'     => empty( $z['show'] ) ? 'no' : 'yes',
				'tiers'    => array(),
			);
			$mode         = isset( $z['mode'] ) ? $z['mode'] : 'tiers';
			$row['basis'] = 'weight' === $mode ? 'weight' : 'value';
			if ( in_array( $mode, array( 'tiers', 'weight' ), true ) && isset( $z['tiers'] ) ) {
				$row['tiers'] = is_array( $z['tiers'] ) ? self::parse_tier_rows( $z['tiers'], $row['basis'] ) : self::parse_tiers( $z['tiers'] );
			}
			if ( '' === $row['czk'] && ! $row['tiers'] && '' === $row['code'] && '' === $row['label_cs'] && '' === $row['label_en'] ) {
				continue;
			}
			$out['fs_zones'][ absint( $id ) ] = $row;
		}
		$changed = false;
		foreach ( array( 'fs_module', 'fs_rate', 'fs_remaining', 'fs_zones' ) as $k ) {
			if ( ! isset( $old[ $k ] ) || maybe_serialize( $old[ $k ] ) !== maybe_serialize( $out[ $k ] ) ) {
				$changed = true;
			}
		}
		$out['fs_rev'] = $changed ? (string) ( (int) $old_rev + 1 ) : $old_rev;
		// Uložené ceny dopravy v košících zneplatnit.
		if ( $changed && class_exists( 'WC_Cache_Helper' ) ) {
			WC_Cache_Helper::get_transient_version( 'shipping', true );
		}
		return $out;
	}

	public static function render_settings( $s ) {
		$saved = is_array( $s['fs_zones'] ) ? $s['fs_zones'] : array();
		$off   = defined( 'ZG_B2B_FS_DISABLE' ) && ZG_B2B_FS_DISABLE;
		?>
		<h2>Modul: Doprava zdarma (CZK / EUR)</h2>
		<p>Jedno místo pro hranice dopravy zdarma všech zón. Porovnává se <strong>hodnota zboží bez DPH po slevách</strong> (celý košík vč. lihovin a piva) v měně, kterou zákazník právě používá – EUR se nepřepočítává kurzem, platí částka zadaná zde.
		Po dosažení hranice dostanou všechny placené metody zóny (Flexible Shipping, paušál…) cenu 0; nativní metoda „Doprava zdarma“ se zobrazí podle hranice zde. Osobní odběr se nemění.</p>
		<input type="hidden" name="zg_b2b_settings[fs_present]" value="1">
		<input type="hidden" name="zg_b2b_settings[fs_rev]" value="<?php echo esc_attr( isset( $s['fs_rev'] ) ? $s['fs_rev'] : '0' ); ?>">
		<?php if ( get_transient( 'zg_b2b_fs_stale' ) ) : delete_transient( 'zg_b2b_fs_stale' ); ?>
			<div class="notice notice-warning inline"><p><strong>Doprava zdarma se neuložila:</strong> formulář byl otevřený ze staršího stavu (nastavení mezitím změnil někdo jiný nebo jiná záložka prohlížeče). Zobrazené hodnoty jsou aktuální – případné změny proveďte znovu a uložte.</p></div>
		<?php endif; ?>
		<table class="form-table" role="presentation">
			<tr><th scope="row">Modul</th><td>
				<label><input type="checkbox" name="zg_b2b_settings[fs_module]" value="1" <?php checked( 'yes', $s['fs_module'] ); ?> <?php disabled( $off ); ?>> Zapnout modul</label>
				<p class="description">Vypnuto = doprava se počítá jen podle nastavení metod ve WooCommerce. Nouzové vypnutí: <code>define( 'ZG_B2B_FS_DISABLE', true );</code> ve <code>wp-config.php</code>.</p>
			</td></tr>
			<tr><th scope="row">Kurz pro prázdné EUR</th><td>
				<input type="text" style="width:90px" name="zg_b2b_settings[fs_rate]" value="<?php echo esc_attr( $s['fs_rate'] ); ?>"> Kč / €
				<p class="description">Použije se jen tam, kde EUR necháte prázdné (CZK / kurz, zaokrouhleno na celá €).</p>
			</td></tr>
			<tr><th scope="row">Košík a pokladna</th><td>
				<label><input type="checkbox" name="zg_b2b_settings[fs_remaining]" value="1" <?php checked( 'yes', $s['fs_remaining'] ); ?>> Zobrazit „Do dopravy zdarma zbývá …“ s ukazatelem (podle zóny doručovací adresy)</label>
			</td></tr>
		</table>

		<div class="zg-fs-zones">
		<?php
		foreach ( self::wc_zones() as $id => $wz ) :
			$z     = isset( $saved[ $id ] ) ? $saved[ $id ] : array();
			$z     = wp_parse_args( $z, array( 'czk' => '', 'eur' => '', 'code' => '', 'label_cs' => '', 'label_en' => '', 'show' => 'yes', 'tiers' => array(), 'basis' => 'value' ) );
			$n     = 'zg_b2b_settings[fs_zones][' . (int) $id . ']';
			$tiers = $z['tiers'] ? $z['tiers'] : array( array( 'from_czk' => '0', 'from_eur' => '0', 'from_kg' => '0', 'cost_czk' => '', 'cost_eur' => '' ) );
			$fixed = ! empty( $z['tiers'] );
			$basis = $fixed && 'weight' === $z['basis'] ? 'weight' : 'value';
			$mode  = $fixed ? ( 'weight' === $basis ? 'weight' : 'tiers' ) : 'method';
			?>
			<div class="zg-fs-zone" data-zone="<?php echo (int) $id; ?>">
				<div class="zg-fs-zone__head">
					<strong><?php echo esc_html( $wz['name'] ); ?></strong>
					<span><?php echo esc_html( $wz['where'] ); ?></span>
				</div>

				<div class="zg-fs-zone__grid">
					<div class="zg-fs-field">
						<label>Doprava zdarma od <small>(bez DPH)</small></label>
						<div class="zg-fs-money">
							<input type="text" inputmode="decimal" class="zg-fs-czk" name="<?php echo esc_attr( $n ); ?>[czk]" value="<?php echo esc_attr( $z['czk'] ); ?>" placeholder="—"><span>Kč</span>
							<input type="text" inputmode="decimal" class="zg-fs-eur" name="<?php echo esc_attr( $n ); ?>[eur]" value="<?php echo esc_attr( $z['eur'] ); ?>" placeholder="—"><span>€</span>
						</div>
						<p class="description">Prázdné = v této zóně doprava zdarma není.</p>
					</div>
					<div class="zg-fs-field">
						<label>Název na webu</label>
						<div class="zg-fs-names">
							<input type="text" name="<?php echo esc_attr( $n ); ?>[label_cs]" value="<?php echo esc_attr( $z['label_cs'] ); ?>" placeholder="česky, např. Nizozemsko">
							<input type="text" name="<?php echo esc_attr( $n ); ?>[label_en]" value="<?php echo esc_attr( $z['label_en'] ); ?>" placeholder="anglicky, např. Netherlands">
						</div>
					</div>
				</div>

				<div class="zg-fs-field">
					<label>Cena dopravy, dokud objednávka nedosáhne dopravy zdarma</label>
					<label class="zg-fs-radio"><input type="radio" name="<?php echo esc_attr( $n ); ?>[mode]" value="method" <?php checked( 'method', $mode ); ?>> Podle nastavení dopravy ve WooCommerce <small>(Flexible Shipping / WPify – v € přepočet kurzem)</small></label>
					<label class="zg-fs-radio"><input type="radio" name="<?php echo esc_attr( $n ); ?>[mode]" value="weight" <?php checked( 'weight', $mode ); ?>> Pevná cena podle hmotnosti <small>(v Kč i €)</small></label>
					<label class="zg-fs-radio"><input type="radio" name="<?php echo esc_attr( $n ); ?>[mode]" value="tiers" <?php checked( 'tiers', $mode ); ?>> Pevná cena podle hodnoty objednávky <small>(v Kč i €)</small></label>

					<div class="zg-fs-tiers" data-basis="<?php echo esc_attr( $basis ); ?>"<?php echo $fixed ? '' : ' hidden'; ?>>
						<table>
							<thead><tr><th><span class="zg-fs-b-value">Objednávka od <small>(bez DPH)</small></span><span class="zg-fs-b-weight">Hmotnost zboží</span></th><th>Cena dopravy <small>(bez DPH)</small></th><th></th></tr></thead>
							<tbody>
							<?php foreach ( array_values( $tiers ) as $i => $t ) : $tn = $n . '[tiers][' . $i . ']'; ?>
								<tr class="zg-fs-tier">
									<td>
										<?php if ( 0 === $i ) : ?>
											<span class="zg-fs-zero"><span class="zg-fs-b-value">0 Kč / 0 €</span><span class="zg-fs-b-weight">od 0 kg</span></span>
										<?php else : ?>
											<div class="zg-fs-money zg-fs-b-value"><input type="text" inputmode="decimal" data-k="from_czk" name="<?php echo esc_attr( $tn ); ?>[from_czk]" value="<?php echo esc_attr( isset( $t['from_czk'] ) ? $t['from_czk'] : '' ); ?>"><span>Kč</span><input type="text" inputmode="decimal" data-k="from_eur" name="<?php echo esc_attr( $tn ); ?>[from_eur]" value="<?php echo esc_attr( isset( $t['from_eur'] ) ? $t['from_eur'] : '' ); ?>"><span>€</span></div>
											<div class="zg-fs-money zg-fs-b-weight"><span>nad</span><input type="text" inputmode="decimal" data-k="from_kg" name="<?php echo esc_attr( $tn ); ?>[from_kg]" value="<?php echo esc_attr( isset( $t['from_kg'] ) ? $t['from_kg'] : '' ); ?>"><span>kg</span></div>
										<?php endif; ?>
									</td>
									<td><div class="zg-fs-money"><input type="text" inputmode="decimal" data-k="cost_czk" name="<?php echo esc_attr( $tn ); ?>[cost_czk]" value="<?php echo esc_attr( $t['cost_czk'] ); ?>"><span>Kč</span><input type="text" inputmode="decimal" data-k="cost_eur" name="<?php echo esc_attr( $tn ); ?>[cost_eur]" value="<?php echo esc_attr( $t['cost_eur'] ); ?>"><span>€</span></div></td>
									<td><?php if ( $i > 0 ) : ?><button type="button" class="button-link zg-fs-del" aria-label="Odebrat">✕</button><?php endif; ?></td>
								</tr>
							<?php endforeach; ?>
							</tbody>
						</table>
						<button type="button" class="button zg-fs-add">+ Přidat další cenu</button>
					</div>
				</div>

				<div class="zg-fs-preview" aria-live="polite"></div>

				<details class="zg-fs-more">
					<summary>Pro shortcode a tabulku na webu</summary>
					<label>Kód zóny <input type="text" style="width:110px" name="<?php echo esc_attr( $n ); ?>[code]" value="<?php echo esc_attr( $z['code'] ); ?>" placeholder="např. nl"></label>
					<label style="margin-left:16px"><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[show]" value="1" <?php checked( 'yes', $z['show'] ); ?>> Zobrazit v tabulce <code>[zg_free_shipping_table]</code></label>
					<?php if ( '' !== $z['code'] ) : ?><p class="description">Hranice na webu: <code>[zg_free_shipping zone="<?php echo esc_attr( $z['code'] ); ?>"]</code></p><?php endif; ?>
				</details>
			</div>
		<?php endforeach; ?>
		</div>
		<p class="description">Všechny částky jsou bez DPH. EUR se nepřepočítává kurzem – platí, co zadáte (prázdné € = Kč / kurz výše).</p>
		<?php
	}
}
