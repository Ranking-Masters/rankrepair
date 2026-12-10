<?php
/**
 * Productgegevens voor Google (merchant listings): retourbeleid, verzending, merk, GTIN en SKU-controle.
 *
 * Alles staat standaard uit, en een leeg veld geeft niets: er wordt nooit een standaardwaarde of
 * verzonnen gegeven uitgegeven. De aanvullingen komen op het eigen Product van RankRepair
 * (RR_SD_Builder::build_product) én op het Product van WooCommerce (filter
 * woocommerce_structured_data_product). Wat al in de node staat (bijvoorbeeld een merk van
 * WooCommerce Brands, de GTIN van WooCommerce of shippingDetails van WooCommerce 11.4+), blijft staan:
 * RankRepair vult alleen aan wat ontbreekt.
 */

if (!defined('ABSPATH')) {
    exit;
}

class RR_SD_Merchant {

    // Retourbeleid
    const OPT_RETURN_ENABLED   = 'rr_sd_return_enabled';
    const OPT_RETURN_COUNTRIES = 'rr_sd_return_countries';
    const OPT_RETURN_CATEGORY  = 'rr_sd_return_category';
    const OPT_RETURN_DAYS      = 'rr_sd_return_days';
    const OPT_RETURN_FEES      = 'rr_sd_return_fees';
    const OPT_RETURN_METHOD    = 'rr_sd_return_method';
    const OPT_RETURN_REFUND    = 'rr_sd_return_refund_type';

    // Verzending
    const OPT_SHIP_ENABLED      = 'rr_sd_shipping_enabled';
    const OPT_SHIP_SOURCE       = 'rr_sd_shipping_source';
    const OPT_SHIP_COUNTRIES    = 'rr_sd_shipping_countries';
    const OPT_SHIP_COST         = 'rr_sd_shipping_cost';
    const OPT_SHIP_FREE_FROM    = 'rr_sd_shipping_free_from';
    const OPT_SHIP_HANDLING_MIN = 'rr_sd_shipping_handling_min';
    const OPT_SHIP_HANDLING_MAX = 'rr_sd_shipping_handling_max';
    const OPT_SHIP_TRANSIT_MIN  = 'rr_sd_shipping_transit_min';
    const OPT_SHIP_TRANSIT_MAX  = 'rr_sd_shipping_transit_max';

    // Merk, GTIN, SKU
    const OPT_BRAND_SOURCE    = 'rr_sd_brand_source';
    const OPT_BRAND_ATTRIBUTE = 'rr_sd_brand_attribute';
    const OPT_GTIN_ENABLED    = 'rr_sd_gtin_enabled';
    const OPT_SKU_DROP        = 'rr_sd_sku_drop_invalid';

    const RETURN_CATEGORIES = [
        'finite'        => 'https://schema.org/MerchantReturnFiniteReturnWindow',
        'unlimited'     => 'https://schema.org/MerchantReturnUnlimitedWindow',
        'not_permitted' => 'https://schema.org/MerchantReturnNotPermitted',
    ];
    const RETURN_FEES = [
        'free'     => 'https://schema.org/FreeReturn',
        'customer' => 'https://schema.org/ReturnFeesCustomerResponsibility',
    ];
    const REFUND_TYPES = [
        'full'     => 'https://schema.org/FullRefund',
        'exchange' => 'https://schema.org/ExchangeRefund',
        'credit'   => 'https://schema.org/StoreCreditRefund',
    ];
    const RETURN_METHODS = [
        'mail'  => ['https://schema.org/ReturnByMail'],
        'store' => ['https://schema.org/ReturnInStore'],
        'both'  => ['https://schema.org/ReturnByMail', 'https://schema.org/ReturnInStore'],
    ];

    public static function register_hooks(): void {
        // Na WooCommerce Brands (prioriteit 20), zodat een merk van Brands voorgaat.
        add_filter('woocommerce_structured_data_product', [__CLASS__, 'filter_wc_product'], 30, 2);
        add_filter('wpseo_schema_organization', [__CLASS__, 'add_to_organization'], 20, 1);
    }

    private static function opt(string $name): string {
        $v = get_option($name, '');
        return is_scalar($v) ? trim((string) $v) : '';
    }

    // ── Hulpjes ──────────────────────────────────────────────────────────────────────────

    /** "nl, BE;de" → ['NL','BE','DE']. Alleen geldige landcodes van twee letters, geen dubbele. */
    public static function parse_countries(string $raw): array {
        $out = [];
        foreach (preg_split('/[\s,;]+/', strtoupper($raw)) ?: [] as $code) {
            if (preg_match('/^[A-Z]{2}$/', $code)) $out[$code] = $code;
        }
        return array_values($out);
    }

    /** Getal uit een veld ("4,95" mag ook). Leeg of ongeldig → null. */
    public static function parse_amount(string $raw): ?float {
        $raw = str_replace(',', '.', trim($raw));
        if ($raw === '' || !is_numeric($raw) || (float) $raw < 0) return null;
        return (float) $raw;
    }

    /** Geheel aantal dagen ≥ 0. Leeg of ongeldig → null. */
    public static function parse_days(string $raw): ?int {
        $raw = trim($raw);
        if ($raw === '' || !ctype_digit($raw)) return null;
        return (int) $raw;
    }

    private static function money(float $v): string {
        return number_format($v, 2, '.', '');
    }

    private static function currency(): string {
        return function_exists('get_woocommerce_currency') ? (string) get_woocommerce_currency() : 'EUR';
    }

    // ── 1. Retourbeleid ──────────────────────────────────────────────────────────────────

    /**
     * MerchantReturnPolicy uit de instellingen, of null als het uit staat of als een verplicht veld
     * (land, soort beleid, en bij een vaste termijn het aantal dagen) leeg is.
     */
    public static function return_policy(): ?array {
        if (self::opt(self::OPT_RETURN_ENABLED) !== '1') return null;

        $countries = self::parse_countries(self::opt(self::OPT_RETURN_COUNTRIES));
        $category  = self::opt(self::OPT_RETURN_CATEGORY);
        if (!$countries || !isset(self::RETURN_CATEGORIES[$category])) return null;

        $policy = [
            '@type'                => 'MerchantReturnPolicy',
            'applicableCountry'    => count($countries) === 1 ? $countries[0] : $countries,
            'returnPolicyCategory' => self::RETURN_CATEGORIES[$category],
        ];
        if ($category === 'not_permitted') return $policy;

        if ($category === 'finite') {
            $days = self::parse_days(self::opt(self::OPT_RETURN_DAYS));
            if (!$days) return null;
            $policy['merchantReturnDays'] = $days;
        }

        $fees = self::opt(self::OPT_RETURN_FEES);
        if (isset(self::RETURN_FEES[$fees])) $policy['returnFees'] = self::RETURN_FEES[$fees];

        $method = self::opt(self::OPT_RETURN_METHOD);
        if (isset(self::RETURN_METHODS[$method])) {
            $m = self::RETURN_METHODS[$method];
            $policy['returnMethod'] = count($m) === 1 ? $m[0] : $m;
        }

        $refund = self::opt(self::OPT_RETURN_REFUND);
        if (isset(self::REFUND_TYPES[$refund])) $policy['refundType'] = self::REFUND_TYPES[$refund];
        return $policy;
    }

    /** Yoast-filter (en eigen Organization): het retourbeleid één keer op de Organization. */
    public static function add_to_organization($data) {
        if (!is_array($data) || isset($data['hasMerchantReturnPolicy'])) return $data;
        $policy = self::return_policy();
        if ($policy) $data['hasMerchantReturnPolicy'] = $policy;
        return $data;
    }

    // ── 2. Verzending ────────────────────────────────────────────────────────────────────

    /**
     * Verzendregels: [['countries' => [...], 'cost' => float, 'free_from' => ?float], …].
     * Bron "handmatig": één regel uit de velden. Bron "WooCommerce": uit de verzendzones (zie zone_rules).
     */
    public static function shipping_rules(): array {
        if (self::opt(self::OPT_SHIP_ENABLED) !== '1') return [];
        if (self::opt(self::OPT_SHIP_SOURCE) === 'wc_zones') {
            return self::zone_rules(self::read_wc_zones());
        }
        $countries = self::parse_countries(self::opt(self::OPT_SHIP_COUNTRIES));
        $cost      = self::parse_amount(self::opt(self::OPT_SHIP_COST));
        if (!$countries || $cost === null) return [];
        return [['countries' => $countries, 'cost' => $cost, 'free_from' => self::parse_amount(self::opt(self::OPT_SHIP_FREE_FROM))]];
    }

    /**
     * Regels uit WooCommerce-verzendzones, alleen waar het tarief eenduidig is:
     * - de zone bestaat alleen uit hele landen (geen provincies, postcodes of continenten);
     * - vast tarief (flat_rate) met een vast bedrag, zonder formule ([qty], [fee]) en zonder
     *   tarieven per verzendklasse; het laagste vaste tarief telt;
     * - gratis verzending zonder voorwaarde geeft tarief 0; met minimumbedrag de grens "gratis vanaf";
     * - afhalen en andere methodes tellen niet mee. Is er geen eenduidig tarief, dan geen regel.
     *
     * @param array $zones [['locations' => [['type' => 'country', 'code' => 'NL']], 'methods' => [
     *                     ['id' => 'flat_rate', 'enabled' => true, 'cost' => '4.95', 'class_costs' => false,
     *                      'requires' => '', 'min_amount' => '']]], …]
     */
    public static function zone_rules(array $zones): array {
        $rules = [];
        foreach ($zones as $zone) {
            $countries = [];
            $only_countries = !empty($zone['locations']);
            foreach ($zone['locations'] ?? [] as $loc) {
                if (($loc['type'] ?? '') !== 'country' || !preg_match('/^[A-Z]{2}$/', (string) ($loc['code'] ?? ''))) { $only_countries = false; break; }
                $countries[] = $loc['code'];
            }
            if (!$only_countries || !$countries) continue;

            $costs = [];
            $free_from = null;
            foreach ($zone['methods'] ?? [] as $m) {
                if (empty($m['enabled'])) continue;
                $id = (string) ($m['id'] ?? '');
                if ($id === 'flat_rate') {
                    if (!empty($m['class_costs'])) continue;
                    $cost = self::parse_amount((string) ($m['cost'] ?? ''));
                    if ($cost !== null) $costs[] = $cost;
                } elseif ($id === 'free_shipping') {
                    $requires = (string) ($m['requires'] ?? '');
                    if ($requires === '') {
                        $costs[] = 0.0;
                    } elseif ($requires === 'min_amount') {
                        $min = self::parse_amount((string) ($m['min_amount'] ?? ''));
                        if ($min !== null) $free_from = $free_from === null ? $min : min($free_from, $min);
                    }
                }
            }
            if (!$costs) continue;
            $cost = min($costs);
            $rules[] = ['countries' => array_values(array_unique($countries)), 'cost' => $cost, 'free_from' => $cost > 0 ? $free_from : null];
        }
        return $rules;
    }

    /** Verzendzones van WooCommerce in de vorm die zone_rules() verwacht. */
    public static function read_wc_zones(): array {
        if (!class_exists('WC_Shipping_Zones')) return [];
        $out = [];
        foreach (WC_Shipping_Zones::get_zones() as $z) {
            $locations = [];
            foreach ($z['zone_locations'] ?? [] as $l) {
                $locations[] = ['type' => (string) ($l->type ?? ''), 'code' => (string) ($l->code ?? '')];
            }
            $methods = [];
            foreach ($z['shipping_methods'] ?? [] as $m) {
                $class_costs = false;
                foreach ((array) ($m->instance_settings ?? []) as $k => $v) {
                    if ((strpos($k, 'class_cost_') === 0 || $k === 'no_class_cost') && trim((string) $v) !== '') { $class_costs = true; break; }
                }
                $methods[] = [
                    'id'          => (string) $m->id,
                    'enabled'     => $m->is_enabled(),
                    'cost'        => (string) $m->get_option('cost', ''),
                    'class_costs' => $class_costs,
                    'requires'    => (string) $m->get_option('requires', ''),
                    'min_amount'  => (string) $m->get_option('min_amount', ''),
                ];
            }
            $out[] = ['locations' => $locations, 'methods' => $methods];
        }
        return $out;
    }

    /** Prijs van een offer: price, anders de eerste priceSpecification. Onbekend → null. */
    public static function offer_price(array $offer): ?float {
        if (isset($offer['price']) && is_numeric($offer['price'])) return (float) $offer['price'];
        $spec = $offer['priceSpecification'] ?? null;
        if (is_array($spec)) {
            $first = isset($spec['price']) ? $spec : ($spec[0] ?? null);
            if (is_array($first) && isset($first['price']) && is_numeric($first['price'])) return (float) $first['price'];
        }
        return null;
    }

    /**
     * Verzendtarief voor een offer bij één regel. Met "gratis vanaf" hangt het af van de prijs; is die
     * niet eenduidig (bijvoorbeeld een AggregateOffer die over de grens loopt), dan null: liever geen
     * shippingDetails dan een fout tarief.
     */
    public static function rate_for_offer(array $offer, array $rule): ?float {
        if ($rule['free_from'] === null) return $rule['cost'];
        $price = self::offer_price($offer);
        if ($price !== null) return $price >= $rule['free_from'] ? 0.0 : $rule['cost'];
        if (isset($offer['lowPrice'], $offer['highPrice']) && is_numeric($offer['lowPrice']) && is_numeric($offer['highPrice'])) {
            if ((float) $offer['lowPrice'] >= $rule['free_from']) return 0.0;
            if ((float) $offer['highPrice'] < $rule['free_from']) return $rule['cost'];
        }
        return null;
    }

    /** ShippingDeliveryTime uit de velden; alleen delen met zowel min als max (min ≤ max). */
    public static function delivery_time(): ?array {
        $time = ['@type' => 'ShippingDeliveryTime'];
        foreach (['handlingTime' => [self::OPT_SHIP_HANDLING_MIN, self::OPT_SHIP_HANDLING_MAX],
                  'transitTime'  => [self::OPT_SHIP_TRANSIT_MIN, self::OPT_SHIP_TRANSIT_MAX]] as $key => [$min_opt, $max_opt]) {
            $min = self::parse_days(self::opt($min_opt));
            $max = self::parse_days(self::opt($max_opt));
            if ($min === null || $max === null || $min > $max) continue;
            $time[$key] = ['@type' => 'QuantitativeValue', 'minValue' => $min, 'maxValue' => $max, 'unitCode' => 'DAY'];
        }
        return count($time) > 1 ? $time : null;
    }

    /** OfferShippingDetails voor een offer (lijst, één per regel). Leeg als er niets eenduidig is. */
    public static function shipping_details_for_offer(array $offer, ?array $rules = null): array {
        $rules = $rules ?? self::shipping_rules();
        if (!$rules) return [];
        $currency = self::currency();
        $time     = self::delivery_time();
        $out = [];
        foreach ($rules as $rule) {
            $rate = self::rate_for_offer($offer, $rule);
            if ($rate === null) continue;
            $details = [
                '@type'               => 'OfferShippingDetails',
                'shippingRate'        => ['@type' => 'MonetaryAmount', 'value' => self::money($rate), 'currency' => $offer['priceCurrency'] ?? $currency],
                'shippingDestination' => array_map(fn($c) => ['@type' => 'DefinedRegion', 'addressCountry' => $c], $rule['countries']),
            ];
            if (count($details['shippingDestination']) === 1) $details['shippingDestination'] = $details['shippingDestination'][0];
            if ($time) $details['deliveryTime'] = $time;
            $out[] = $details;
        }
        return $out;
    }

    // ── 3. Merk ──────────────────────────────────────────────────────────────────────────

    /** Merknaam voor een product volgens de gekozen bron, of '' (dan geen merk). */
    public static function brand_name($product): string {
        $source = self::opt(self::OPT_BRAND_SOURCE);
        if ($source === '' || !is_object($product)) return '';

        if ($source === 'product_brand') {
            if (!function_exists('taxonomy_exists') || !taxonomy_exists('product_brand')) return '';
            $terms = get_the_terms($product->get_id(), 'product_brand');
            return (is_array($terms) && !empty($terms[0]->name)) ? trim((string) $terms[0]->name) : '';
        }
        if ($source === 'attribute') {
            $attr = self::opt(self::OPT_BRAND_ATTRIBUTE);
            if ($attr === '' || !method_exists($product, 'get_attribute')) return '';
            $value = (string) $product->get_attribute($attr);
            $first = trim((string) (explode(',', $value)[0] ?? ''));
            return $first;
        }
        if ($source === 'organization') {
            // Zelfde naam als de Organization van RankRepair.
            return trim((string) (get_option('rr_sd_org_name', '') ?: (function_exists('get_bloginfo') ? get_bloginfo('name') : '')));
        }
        return '';
    }

    // ── 4. GTIN ──────────────────────────────────────────────────────────────────────────

    /** Geldige GTIN (8, 12, 13 of 14 cijfers) uit het GTIN/EAN-veld van WooCommerce, anders ''. */
    public static function gtin($product): string {
        if (self::opt(self::OPT_GTIN_ENABLED) !== '1' || !is_object($product) || !method_exists($product, 'get_global_unique_id')) return '';
        return self::valid_gtin((string) $product->get_global_unique_id());
    }

    /** Zelfde regel als WooCommerce: alleen cijfers overhouden, dan 8, 12, 13 of 14 cijfers. */
    public static function valid_gtin(string $raw): string {
        $digits = preg_replace('/[^0-9]/', '', $raw);
        return preg_match('/^(\d{8}|\d{12,14})$/', (string) $digits) ? (string) $digits : '';
    }

    // ── 5. SKU-controle ──────────────────────────────────────────────────────────────────

    /** Wat er mis is met een SKU (leeg = in orde). */
    public static function sku_problems(string $sku): array {
        $p = [];
        if ($sku === '') return $p;
        if (preg_match('/\s/u', $sku))          $p[] = __('spatie', 'rankrepair');
        if (preg_match('/[^\x00-\x7F]/', $sku)) $p[] = __('niet-ASCII-teken (zoals é)', 'rankrepair');
        if (substr($sku, -1) === '-')           $p[] = __('streepje aan het eind', 'rankrepair');
        if (strlen($sku) > 50)                  $p[] = __('meer dan 50 tekens', 'rankrepair');
        return $p;
    }

    /** Mag deze SKU in de schema? Alleen met de instelling "ongeldige SKU weglaten" telt de controle. */
    public static function keep_sku(string $sku): bool {
        if (self::opt(self::OPT_SKU_DROP) !== '1') return true;
        return !self::sku_problems($sku);
    }

    /**
     * Gepubliceerde producten met een problematische SKU, voor de inspector.
     * @return array<int,array{id:int,name:string,sku:string,problems:string[]}> id = product (bij een variatie het hoofdproduct)
     */
    public static function invalid_skus(int $limit = 200): array {
        global $wpdb;
        if (!isset($wpdb)) return [];
        $rows = $wpdb->get_results(
            "SELECT p.ID, p.post_parent, p.post_type, p.post_title, pm.meta_value AS sku FROM {$wpdb->posts} p
             JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_sku'
             WHERE p.post_type IN ('product','product_variation') AND p.post_status = 'publish' AND pm.meta_value <> ''"
        );
        $out = [];
        foreach ((array) $rows as $r) {
            $problems = self::sku_problems((string) $r->sku);
            if (!$problems) continue;
            // Een variatie bewerk je via het hoofdproduct.
            $id = ($r->post_type === 'product_variation' && (int) $r->post_parent) ? (int) $r->post_parent : (int) $r->ID;
            $out[] = ['id' => $id, 'name' => (string) $r->post_title, 'sku' => (string) $r->sku, 'problems' => $problems];
            if (count($out) >= $limit) break;
        }
        return $out;
    }

    // ── Toepassen op een Product-node ────────────────────────────────────────────────────

    /**
     * Vult een Product-node aan (eigen Product van RankRepair of dat van WooCommerce). Wat er al
     * staat blijft staan; alles wat uit staat of leeg is, voegt niets toe.
     */
    public static function enrich_product(array $node, $product): array {
        if (empty($node['brand'])) {
            $brand = self::brand_name($product);
            if ($brand !== '') $node['brand'] = ['@type' => 'Brand', 'name' => $brand];
        }
        if (empty($node['gtin'])) {
            $gtin = self::gtin($product);
            if ($gtin !== '') $node['gtin'] = $gtin;
        }
        if (isset($node['sku']) && !self::keep_sku((string) $node['sku'])) unset($node['sku']);

        if (!empty($node['offers']) && is_array($node['offers'])) {
            $policy = self::return_policy();
            $rules  = self::shipping_rules();
            if ($policy || $rules) {
                $is_list = array_keys($node['offers']) === range(0, count($node['offers']) - 1);
                $offers  = $is_list ? $node['offers'] : [$node['offers']];
                foreach ($offers as $i => $offer) {
                    if (!is_array($offer)) continue;
                    if ($policy && empty($offer['hasMerchantReturnPolicy'])) $offer['hasMerchantReturnPolicy'] = $policy;
                    if ($rules && empty($offer['shippingDetails'])) {
                        $details = self::shipping_details_for_offer($offer, $rules);
                        if ($details) $offer['shippingDetails'] = count($details) === 1 ? $details[0] : $details;
                    }
                    $offers[$i] = $offer;
                }
                $node['offers'] = $is_list ? $offers : $offers[0];
            }
        }
        return $node;
    }

    /** Filter-callback voor woocommerce_structured_data_product. */
    public static function filter_wc_product($markup, $product = null) {
        if (!is_array($markup) || ($markup['@type'] ?? '') !== 'Product') return $markup;
        return self::enrich_product($markup, $product);
    }

    // ── Instellingen ─────────────────────────────────────────────────────────────────────

    /** Velden voor het instellingenscherm (alleen met WooCommerce). */
    public static function settings_fields(): array {
        $onoff = fn(string $off, string $on) => ['0' => $off, '1' => $on];
        $attrs = ['' => __('— kies een attribuut —', 'rankrepair')];
        if (function_exists('wc_get_attribute_taxonomies')) {
            foreach ((array) wc_get_attribute_taxonomies() as $a) {
                $attrs['pa_' . $a->attribute_name] = $a->attribute_label . ' (pa_' . $a->attribute_name . ')';
            }
        }
        $days_desc = __('Aantal werkdagen. Vul min én max in; leeg = niet uitgeven.', 'rankrepair');
        return [
            ['name' => 'rr_sd_merchant_intro', 'label' => __('Productgegevens voor Google', 'rankrepair'), 'type' => 'html',
             'html' => '<p class="description">' . esc_html__('Aanvullingen op het Product van RankRepair én op dat van WooCommerce (retourbeleid, verzending, merk, GTIN). Alles staat standaard uit. Een leeg veld geeft niets: RankRepair vult nooit een standaardwaarde in.', 'rankrepair') . '</p>'],

            ['name' => self::OPT_RETURN_ENABLED, 'label' => __('Retourbeleid', 'rankrepair'), 'type' => 'select', 'default' => '0',
             'options' => $onoff(__('Uit', 'rankrepair'), __('Aan — hasMerchantReturnPolicy in elke offer en op de Organization', 'rankrepair'))],
            ['name' => self::OPT_RETURN_COUNTRIES, 'label' => __('Retour: land(en)', 'rankrepair'), 'type' => 'text', 'default' => '', 'placeholder' => 'NL, BE',
             'description' => __('Landcodes van twee letters, gescheiden door komma\'s. Verplicht.', 'rankrepair')],
            ['name' => self::OPT_RETURN_CATEGORY, 'label' => __('Retour: soort beleid', 'rankrepair'), 'type' => 'select', 'default' => '',
             'options' => ['' => __('— kies —', 'rankrepair'), 'finite' => __('Vaste termijn', 'rankrepair'), 'unlimited' => __('Onbeperkt', 'rankrepair'), 'not_permitted' => __('Geen retour', 'rankrepair')]],
            ['name' => self::OPT_RETURN_DAYS, 'label' => __('Retour: aantal dagen', 'rankrepair'), 'type' => 'text', 'default' => '', 'placeholder' => '14',
             'description' => __('Verplicht bij een vaste termijn.', 'rankrepair')],
            ['name' => self::OPT_RETURN_FEES, 'label' => __('Retour: kosten', 'rankrepair'), 'type' => 'select', 'default' => '',
             'options' => ['' => __('— niet opgeven —', 'rankrepair'), 'free' => __('Gratis retour', 'rankrepair'), 'customer' => __('Klant betaalt de retourkosten', 'rankrepair')]],
            ['name' => self::OPT_RETURN_METHOD, 'label' => __('Retour: methode', 'rankrepair'), 'type' => 'select', 'default' => '',
             'options' => ['' => __('— niet opgeven —', 'rankrepair'), 'mail' => __('Per post', 'rankrepair'), 'store' => __('In de winkel', 'rankrepair'), 'both' => __('Per post en in de winkel', 'rankrepair')]],

            ['name' => self::OPT_RETURN_REFUND, 'label' => __('Retour: soort terugbetaling', 'rankrepair'), 'type' => 'select', 'default' => '',
             'options' => ['' => __('— niet opgeven —', 'rankrepair'), 'full' => __('Volledige terugbetaling', 'rankrepair'), 'exchange' => __('Omruilen', 'rankrepair'), 'credit' => __('Tegoed in de winkel', 'rankrepair')],
             'description' => __('Optioneel (refundType). Niet gebruikt bij "Geen retour".', 'rankrepair')],
            ['name' => self::OPT_SHIP_ENABLED, 'label' => __('Verzending', 'rankrepair'), 'type' => 'select', 'default' => '0',
             'options' => $onoff(__('Uit', 'rankrepair'), __('Aan — shippingDetails in elke offer', 'rankrepair'))],
            ['name' => self::OPT_SHIP_SOURCE, 'label' => __('Verzending: bron tarief', 'rankrepair'), 'type' => 'select', 'default' => 'manual',
             'options' => ['manual' => __('Handmatig (velden hieronder)', 'rankrepair'), 'wc_zones' => __('WooCommerce-verzendzones (alleen eenduidige vaste tarieven)', 'rankrepair')],
             'description' => __('WooCommerce-verzendzones: per zone met alleen hele landen het laagste vaste tarief (geen formules of tarieven per verzendklasse) en "gratis vanaf" uit Gratis verzending met minimumbedrag. Zones die daar niet aan voldoen worden overgeslagen. De levertijden hieronder gelden voor beide bronnen.', 'rankrepair')],
            ['name' => self::OPT_SHIP_COUNTRIES, 'label' => __('Verzending: land(en)', 'rankrepair'), 'type' => 'text', 'default' => '', 'placeholder' => 'NL, BE',
             'description' => __('Alleen bij handmatig. Verplicht.', 'rankrepair')],
            ['name' => self::OPT_SHIP_COST, 'label' => __('Verzending: kosten', 'rankrepair'), 'type' => 'text', 'default' => '', 'placeholder' => '4.95',
             'description' => __('Alleen bij handmatig. Vast bedrag; 0 = gratis. Verplicht.', 'rankrepair')],
            ['name' => self::OPT_SHIP_FREE_FROM, 'label' => __('Verzending: gratis vanaf', 'rankrepair'), 'type' => 'text', 'default' => '',
             'description' => __('Alleen bij handmatig, optioneel. Producten met deze prijs of hoger krijgen verzendkosten 0.', 'rankrepair')],
            ['name' => self::OPT_SHIP_HANDLING_MIN, 'label' => __('Verwerkingstijd: min', 'rankrepair'), 'type' => 'text', 'default' => '', 'description' => $days_desc],
            ['name' => self::OPT_SHIP_HANDLING_MAX, 'label' => __('Verwerkingstijd: max', 'rankrepair'), 'type' => 'text', 'default' => ''],
            ['name' => self::OPT_SHIP_TRANSIT_MIN, 'label' => __('Levertijd: min', 'rankrepair'), 'type' => 'text', 'default' => '', 'description' => $days_desc],
            ['name' => self::OPT_SHIP_TRANSIT_MAX, 'label' => __('Levertijd: max', 'rankrepair'), 'type' => 'text', 'default' => ''],

            ['name' => self::OPT_BRAND_SOURCE, 'label' => __('Merk: bron', 'rankrepair'), 'type' => 'select', 'default' => '',
             'options' => ['' => __('Uit', 'rankrepair'), 'product_brand' => __('WooCommerce-merken (product_brand)', 'rankrepair'), 'attribute' => __('Productattribuut (kies hieronder)', 'rankrepair'), 'organization' => __('Naam van de organisatie als vast merk', 'rankrepair')],
             'description' => __('Geen merk gevonden voor een product, dan geen brand. Geeft WooCommerce Brands al een merk, dan blijft dat staan.', 'rankrepair')],
            ['name' => self::OPT_BRAND_ATTRIBUTE, 'label' => __('Merk: attribuut', 'rankrepair'), 'type' => 'select', 'default' => '', 'options' => $attrs],

            ['name' => self::OPT_GTIN_ENABLED, 'label' => __('GTIN', 'rankrepair'), 'type' => 'select', 'default' => '0',
             'options' => $onoff(__('Uit', 'rankrepair'), __('Aan — GTIN/EAN-veld van WooCommerce als gtin (8, 12, 13 of 14 cijfers)', 'rankrepair')),
             'description' => __('WooCommerce zet een geldige GTIN zelf al in zijn eigen Product; dit vult hem aan op het Product van RankRepair.', 'rankrepair')],

            ['name' => self::OPT_SKU_DROP, 'label' => __('Ongeldige SKU weglaten', 'rankrepair'), 'type' => 'select', 'default' => '0',
             'options' => $onoff(__('Uit — SKU zoals hij is', 'rankrepair'), __('Aan — SKU met spatie, niet-ASCII-teken, streepje aan het eind of meer dan 50 tekens niet in de schema', 'rankrepair')),
             'description' => __('De SKU zelf wordt nooit aangepast (kassa, voorraad, feeds). Welke producten het betreft staat in Structured Data → Product.', 'rankrepair')],
        ];
    }
}
