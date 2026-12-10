<?php
/**
 * Productgegevens voor Google (RR_SD_Merchant): retourbeleid, verzending, merk, GTIN, SKU-controle.
 * Per functie: uit en aan, leeg en gevuld, op het Product van RankRepair (build_product) én op het
 * Product van WooCommerce (filter woocommerce_structured_data_product).
 * Run: php tests/structured-data/test-sd-merchant.php
 */
define('ABSPATH', true);

$GLOBALS['t'] = ['opts' => [], 'brands' => [], 'tax' => ['product_brand' => true]];
function get_option($n, $d = false) { return $GLOBALS['t']['opts'][$n] ?? $d; }
function apply_filters($tag, $value) { return $value; }
function add_action() {} function add_filter() {}
function __($s, $d = null) { return $s; }
function esc_html__($s, $d = null) { return $s; }
function _n($a, $b, $n, $d = null) { return $n === 1 ? $a : $b; }
function get_bloginfo($k = '') { return 'Slaapbanken'; }
function home_url($p = '') { return 'https://x.nl' . $p; }
function trailingslashit($s) { return rtrim($s, '/') . '/'; }
function wp_strip_all_tags($s) { return trim(strip_tags((string) $s)); }
function wp_get_attachment_url($id) { return false; }
function wp_get_attachment_image_url($id, $s = '') { return false; }
function get_woocommerce_currency() { return 'EUR'; }
function wc_get_product_terms($id, $tax, $a = []) { return []; }
function wc_get_product($id) { return $GLOBALS['t']['product']; }
function taxonomy_exists($t) { return !empty($GLOBALS['t']['tax'][$t]); }
function get_the_terms($id, $tax) { return $GLOBALS['t']['brands'][$id] ?? false; }
function wc_get_attribute_taxonomies() { return [(object) ['attribute_name' => 'merk', 'attribute_label' => 'Merk']]; }

class FakeProduct {
    public $d;
    public function __construct(array $d = []) { $this->d = $d + ['id' => 5, 'name' => 'Slaapbank Lisa', 'sku' => 'SB-5', 'price' => '799', 'gtin' => '', 'attrs' => []]; }
    public function get_id() { return $this->d['id']; }
    public function get_name() { return $this->d['name']; }
    public function get_sku() { return $this->d['sku']; }
    public function get_price() { return $this->d['price']; }
    public function is_in_stock() { return true; }
    public function get_image_id() { return 0; }
    public function get_gallery_image_ids() { return []; }
    public function get_short_description() { return 'Kort'; }
    public function get_description() { return ''; }
    public function get_review_count() { return 0; }
    public function get_average_rating() { return 0; }
    public function get_global_unique_id() { return $this->d['gtin']; }
    public function get_attribute($a) { return $this->d['attrs'][$a] ?? ''; }
}

require __DIR__ . '/../../addons/structured-data/class-sd-merchant.php';
require __DIR__ . '/../../addons/structured-data/class-sd-builder.php';

$fail = 0;
function ok($cond, $msg) {
    global $fail;
    if (!$cond) { fwrite(STDERR, "FAIL: $msg\n"); $fail++; return; }
    echo "ok: $msg\n";
}
set_error_handler(function ($no, $str, $file, $line) { throw new ErrorException($str, 0, $no, $file, $line); });

function opts(array $o) { $GLOBALS['t']['opts'] = $o; }
/** Product van RankRepair. */
function rr_product(?FakeProduct $p = null): ?array {
    $GLOBALS['t']['product'] = $p ?? new FakeProduct();
    return (new RR_SD_Builder())->build_product(['post_id' => 5, 'url' => 'https://x.nl/lisa/']);
}
/** Product zoals WooCommerce het opbouwt (offers als lijst, met priceSpecification). */
function wc_markup(array $extra = []): array {
    return $extra + ['@type' => 'Product', '@id' => 'https://x.nl/lisa/#product', 'name' => 'Slaapbank Lisa', 'sku' => 'SB-5',
        'offers' => [['@type' => 'Offer', 'price' => '799.00', 'priceSpecification' => [['@type' => 'UnitPriceSpecification', 'price' => '799.00', 'priceCurrency' => 'EUR']],
                      'priceCurrency' => 'EUR', 'availability' => 'https://schema.org/BackOrder']]];
}
function wc_product(array $markup = null, ?FakeProduct $p = null): array {
    return RR_SD_Merchant::filter_wc_product($markup ?? wc_markup(), $p ?? new FakeProduct());
}

$keys_rr = fn($n) => array_keys($n['offers']);
$base_rr = rr_product();
$base_wc = wc_markup();

// ── Alles uit (standaard): niets verandert ──
opts([]);
ok(rr_product() === $base_rr && !isset($base_rr['brand'], $base_rr['gtin'], $base_rr['offers']['shippingDetails'], $base_rr['offers']['hasMerchantReturnPolicy']), 'alles uit: Product van RankRepair ongewijzigd');
ok(wc_product() === $base_wc, 'alles uit: Product van WooCommerce ongewijzigd');
ok(!isset((new RR_SD_Builder())->build_organization([])['hasMerchantReturnPolicy']), 'alles uit: geen retourbeleid op de Organization');

// ── 1. Retourbeleid ──
$ret = ['rr_sd_return_enabled' => '1', 'rr_sd_return_countries' => 'nl, BE', 'rr_sd_return_category' => 'finite', 'rr_sd_return_days' => '14', 'rr_sd_return_fees' => 'customer', 'rr_sd_return_method' => 'mail'];
opts($ret);
$pol = RR_SD_Merchant::return_policy();
ok($pol === ['@type' => 'MerchantReturnPolicy', 'applicableCountry' => ['NL', 'BE'], 'returnPolicyCategory' => 'https://schema.org/MerchantReturnFiniteReturnWindow', 'merchantReturnDays' => 14,
             'returnFees' => 'https://schema.org/ReturnFeesCustomerResponsibility', 'returnMethod' => 'https://schema.org/ReturnByMail'], 'retour: volledig beleid uit de velden');
ok(rr_product()['offers']['hasMerchantReturnPolicy'] === $pol, 'retour: in de offer van het Product van RankRepair');
ok(wc_product()['offers'][0]['hasMerchantReturnPolicy'] === $pol, 'retour: in de offer van het Product van WooCommerce');
ok((new RR_SD_Builder())->build_organization([])['hasMerchantReturnPolicy'] === $pol, 'retour: één keer op de Organization van RankRepair');
ok(RR_SD_Merchant::add_to_organization(['@type' => 'Organization'])['hasMerchantReturnPolicy'] === $pol, 'retour: op de Organization van Yoast (filter)');
$own = ['@type' => 'MerchantReturnPolicy', 'x' => 1];
ok(RR_SD_Merchant::add_to_organization(['hasMerchantReturnPolicy' => $own])['hasMerchantReturnPolicy'] === $own, 'retour: bestaand beleid op de Organization blijft staan');
ok(wc_product(wc_markup(['offers' => [['@type' => 'Offer', 'price' => '1', 'hasMerchantReturnPolicy' => $own]]]))['offers'][0]['hasMerchantReturnPolicy'] === $own, 'retour: bestaand beleid in een offer blijft staan');

opts(['rr_sd_return_countries' => 'NL', 'rr_sd_return_category' => 'finite', 'rr_sd_return_days' => '14'] );
ok(RR_SD_Merchant::return_policy() === null, 'retour uit (wel ingevuld): niets');
opts(['rr_sd_return_enabled' => '1', 'rr_sd_return_category' => 'finite', 'rr_sd_return_days' => '14']);
ok(RR_SD_Merchant::return_policy() === null && !isset(rr_product()['offers']['hasMerchantReturnPolicy']), 'retour aan, land leeg: niets');
opts(['rr_sd_return_enabled' => '1', 'rr_sd_return_countries' => 'NL', 'rr_sd_return_category' => 'finite']);
ok(RR_SD_Merchant::return_policy() === null, 'retour aan, vaste termijn zonder dagen: niets (geen standaard 14)');
opts(['rr_sd_return_enabled' => '1', 'rr_sd_return_countries' => 'NL']);
ok(RR_SD_Merchant::return_policy() === null, 'retour aan, soort beleid leeg: niets');
opts(['rr_sd_return_enabled' => '1', 'rr_sd_return_countries' => 'NL', 'rr_sd_return_category' => 'finite', 'rr_sd_return_days' => '30']);
ok(RR_SD_Merchant::return_policy() === ['@type' => 'MerchantReturnPolicy', 'applicableCountry' => 'NL', 'returnPolicyCategory' => 'https://schema.org/MerchantReturnFiniteReturnWindow', 'merchantReturnDays' => 30], 'retour: kosten en methode leeg → weggelaten, geen standaard');
opts(['rr_sd_return_enabled' => '1', 'rr_sd_return_countries' => 'NL', 'rr_sd_return_category' => 'unlimited', 'rr_sd_return_days' => '30', 'rr_sd_return_fees' => 'free', 'rr_sd_return_method' => 'both']);
$p = RR_SD_Merchant::return_policy();
ok(!isset($p['merchantReturnDays']) && $p['returnFees'] === 'https://schema.org/FreeReturn' && $p['returnMethod'] === ['https://schema.org/ReturnByMail', 'https://schema.org/ReturnInStore'], 'retour: onbeperkt zonder dagen, gratis, per post en in de winkel');
opts(['rr_sd_return_enabled' => '1', 'rr_sd_return_countries' => 'NL', 'rr_sd_return_category' => 'not_permitted', 'rr_sd_return_fees' => 'free']);
ok(RR_SD_Merchant::return_policy() === ['@type' => 'MerchantReturnPolicy', 'applicableCountry' => 'NL', 'returnPolicyCategory' => 'https://schema.org/MerchantReturnNotPermitted'], 'retour: geen retour → alleen land en soort');

// refundType (optioneel)
$base_ret = ['rr_sd_return_enabled' => '1', 'rr_sd_return_countries' => 'NL', 'rr_sd_return_category' => 'finite', 'rr_sd_return_days' => '14'];
opts($base_ret);
ok(!array_key_exists('refundType', RR_SD_Merchant::return_policy()), 'refundType leeg → niet uitgegeven');
foreach (['full' => 'FullRefund', 'exchange' => 'ExchangeRefund', 'credit' => 'StoreCreditRefund'] as $k => $v) {
    opts($base_ret + ['rr_sd_return_refund_type' => $k]);
    ok(RR_SD_Merchant::return_policy()['refundType'] === "https://schema.org/$v", "refundType $k → $v");
}
opts($base_ret + ['rr_sd_return_refund_type' => 'full']);
ok(rr_product()['offers']['hasMerchantReturnPolicy']['refundType'] === 'https://schema.org/FullRefund' && wc_product()['offers'][0]['hasMerchantReturnPolicy']['refundType'] === 'https://schema.org/FullRefund', 'refundType op het Product van RankRepair en van WooCommerce');
opts($base_ret + ['rr_sd_return_refund_type' => 'onzin']);
ok(!array_key_exists('refundType', RR_SD_Merchant::return_policy()), 'refundType met onbekende waarde → niet uitgegeven');
opts(['rr_sd_return_enabled' => '1', 'rr_sd_return_countries' => 'NL', 'rr_sd_return_category' => 'not_permitted', 'rr_sd_return_refund_type' => 'full']);
ok(!array_key_exists('refundType', RR_SD_Merchant::return_policy()), 'refundType niet bij "geen retour"');
opts(['rr_sd_return_countries' => 'NL', 'rr_sd_return_category' => 'finite', 'rr_sd_return_days' => '14', 'rr_sd_return_refund_type' => 'full']);
ok(RR_SD_Merchant::return_policy() === null, 'refundType ingevuld maar retour uit → niets');

// ── 2. Verzending ──
$ship = ['rr_sd_shipping_enabled' => '1', 'rr_sd_shipping_countries' => 'NL', 'rr_sd_shipping_cost' => '4,95', 'rr_sd_shipping_handling_min' => '0', 'rr_sd_shipping_handling_max' => '1', 'rr_sd_shipping_transit_min' => '1', 'rr_sd_shipping_transit_max' => '3'];
opts($ship);
$sd = rr_product()['offers']['shippingDetails'];
ok($sd['@type'] === 'OfferShippingDetails' && $sd['shippingRate'] === ['@type' => 'MonetaryAmount', 'value' => '4.95', 'currency' => 'EUR'] && $sd['shippingDestination'] === ['@type' => 'DefinedRegion', 'addressCountry' => 'NL'], 'verzending: tarief en land op het Product van RankRepair');
ok($sd['deliveryTime']['handlingTime'] === ['@type' => 'QuantitativeValue', 'minValue' => 0, 'maxValue' => 1, 'unitCode' => 'DAY'] && $sd['deliveryTime']['transitTime']['maxValue'] === 3, 'verzending: verwerkings- en levertijd');
ok(wc_product()['offers'][0]['shippingDetails'] === $sd, 'verzending: zelfde shippingDetails op het Product van WooCommerce');
$wc_own = ['@type' => 'OfferShippingDetails', 'shippingDestination' => ['@type' => 'DefinedRegion', 'addressCountry' => 'NL']];
ok(wc_product(wc_markup(['offers' => [['@type' => 'Offer', 'price' => '1', 'shippingDetails' => $wc_own]]]))['offers'][0]['shippingDetails'] === $wc_own, 'verzending: shippingDetails van WooCommerce (11.4+) blijft staan, geen dubbele');

opts(['rr_sd_shipping_countries' => 'NL', 'rr_sd_shipping_cost' => '4.95']);
ok(!isset(rr_product()['offers']['shippingDetails']), 'verzending uit (wel ingevuld): niets');
opts(['rr_sd_shipping_enabled' => '1', 'rr_sd_shipping_countries' => 'NL']);
ok(!isset(rr_product()['offers']['shippingDetails']) && !isset(wc_product()['offers'][0]['shippingDetails']), 'verzending aan, kosten leeg: niets (geen standaardtarief)');
opts(['rr_sd_shipping_enabled' => '1', 'rr_sd_shipping_cost' => '0']);
ok(!isset(rr_product()['offers']['shippingDetails']), 'verzending aan, land leeg: niets');
opts(['rr_sd_shipping_enabled' => '1', 'rr_sd_shipping_countries' => 'NL, BE', 'rr_sd_shipping_cost' => '0', 'rr_sd_shipping_handling_min' => '1']);
$sd = rr_product()['offers']['shippingDetails'];
ok($sd['shippingRate']['value'] === '0.00' && count($sd['shippingDestination']) === 2 && !isset($sd['deliveryTime']), 'verzending: 0 = gratis; twee landen; alleen min ingevuld → geen deliveryTime');
opts(['rr_sd_shipping_enabled' => '1', 'rr_sd_shipping_countries' => 'NL', 'rr_sd_shipping_cost' => '5', 'rr_sd_shipping_transit_min' => '4', 'rr_sd_shipping_transit_max' => '2']);
ok(!isset(rr_product()['offers']['shippingDetails']['deliveryTime']), 'verzending: min groter dan max → geen levertijd');

// Gratis vanaf
opts(['rr_sd_shipping_enabled' => '1', 'rr_sd_shipping_countries' => 'NL', 'rr_sd_shipping_cost' => '6.95', 'rr_sd_shipping_free_from' => '500']);
ok(rr_product()['offers']['shippingDetails']['shippingRate']['value'] === '0.00', 'gratis vanaf 500: product van 799 → 0');
ok(rr_product(new FakeProduct(['price' => '49']))['offers']['shippingDetails']['shippingRate']['value'] === '6.95', 'gratis vanaf 500: product van 49 → 6.95');
$agg = fn($lo, $hi) => wc_markup(['offers' => [['@type' => 'AggregateOffer', 'lowPrice' => $lo, 'highPrice' => $hi, 'priceCurrency' => 'EUR']]]);
ok(wc_product($agg('600', '900'))['offers'][0]['shippingDetails']['shippingRate']['value'] === '0.00', 'AggregateOffer helemaal boven de grens → 0');
ok(wc_product($agg('100', '200'))['offers'][0]['shippingDetails']['shippingRate']['value'] === '6.95', 'AggregateOffer helemaal onder de grens → tarief');
ok(!isset(wc_product($agg('100', '900'))['offers'][0]['shippingDetails']), 'AggregateOffer over de grens → geen shippingDetails (geen gok)');

// Bron: WooCommerce-verzendzones
$zone = fn(array $locs, array $methods) => ['locations' => array_map(fn($c) => is_array($c) ? $c : ['type' => 'country', 'code' => $c], $locs), 'methods' => $methods];
$flat = fn($cost, $classes = false) => ['id' => 'flat_rate', 'enabled' => true, 'cost' => $cost, 'class_costs' => $classes, 'requires' => '', 'min_amount' => ''];
$free = fn($req = '', $min = '') => ['id' => 'free_shipping', 'enabled' => true, 'cost' => '', 'class_costs' => false, 'requires' => $req, 'min_amount' => $min];
ok(RR_SD_Merchant::zone_rules([$zone(['NL'], [$flat('0.00')])]) === [['countries' => ['NL'], 'cost' => 0.0, 'free_from' => null]], 'zones: Slaapbanken-situatie (NL, vast tarief 0) → gratis');
ok(RR_SD_Merchant::zone_rules([$zone(['NL', 'BE'], [$flat('6.95'), $flat('9.95'), $free('min_amount', '250')])]) === [['countries' => ['NL', 'BE'], 'cost' => 6.95, 'free_from' => 250.0]], 'zones: laagste vaste tarief + gratis vanaf');
ok(RR_SD_Merchant::zone_rules([$zone(['NL'], [$flat('5 + [qty]')])]) === [], 'zones: formule → geen regel');
ok(RR_SD_Merchant::zone_rules([$zone(['NL'], [$flat('5', true)])]) === [], 'zones: tarieven per verzendklasse → geen regel');
ok(RR_SD_Merchant::zone_rules([$zone([['type' => 'postcode', 'code' => '1000*'], 'NL'], [$flat('5')])]) === [], 'zones: zone met postcodes → overgeslagen');
ok(RR_SD_Merchant::zone_rules([$zone(['NL'], [$free('min_amount', '100')])]) === [], 'zones: alleen gratis vanaf, geen tarief eronder → geen regel');
ok(RR_SD_Merchant::zone_rules([$zone(['NL'], [$free(), ['id' => 'local_pickup', 'enabled' => true]])]) === [['countries' => ['NL'], 'cost' => 0.0, 'free_from' => null]], 'zones: gratis zonder voorwaarde → 0, afhalen telt niet');
ok(RR_SD_Merchant::zone_rules([$zone(['NL'], [['enabled' => false] + $flat('5')])]) === [], 'zones: uitgeschakelde methode telt niet');

// ── 3. Merk ──
opts(['rr_sd_brand_source' => 'product_brand']);
$GLOBALS['t']['brands'][5] = [(object) ['name' => 'Easy Living']];
ok(rr_product()['brand'] === ['@type' => 'Brand', 'name' => 'Easy Living'], 'merk uit product_brand op het Product van RankRepair');
ok(wc_product()['brand'] === ['@type' => 'Brand', 'name' => 'Easy Living'], 'merk uit product_brand op het Product van WooCommerce');
$brands_wc = ['@type' => 'Brand', 'name' => 'Van Brands', 'logo' => 'https://x.nl/l.png'];
ok(wc_product(wc_markup(['brand' => $brands_wc]))['brand'] === $brands_wc, 'merk van WooCommerce Brands blijft staan, geen dubbel merk');
$GLOBALS['t']['brands'] = [];
ok(!isset(rr_product()['brand']) && !isset(wc_product()['brand']), 'geen merk gekoppeld → geen brand');
$GLOBALS['t']['tax'] = [];
$GLOBALS['t']['brands'][5] = [(object) ['name' => 'X']];
ok(!isset(rr_product()['brand']), 'taxonomie product_brand bestaat niet → geen brand');
$GLOBALS['t']['tax'] = ['product_brand' => true]; $GLOBALS['t']['brands'] = [];

opts(['rr_sd_brand_source' => 'attribute', 'rr_sd_brand_attribute' => 'pa_merk']);
ok(rr_product(new FakeProduct(['attrs' => ['pa_merk' => 'Sapphire, Ruby']]))['brand']['name'] === 'Sapphire', 'merk uit attribuut (eerste waarde)');
ok(!isset(rr_product()['brand']), 'attribuut leeg → geen brand');
opts(['rr_sd_brand_source' => 'attribute']);
ok(!isset(rr_product(new FakeProduct(['attrs' => ['pa_merk' => 'Sapphire']]))['brand']), 'geen attribuut gekozen → geen brand');
opts(['rr_sd_brand_source' => 'organization', 'rr_sd_org_name' => 'Slaapbanken.nl']);
ok(rr_product()['brand']['name'] === 'Slaapbanken.nl' && wc_product()['brand']['name'] === 'Slaapbanken.nl', 'merk = naam organisatie, op beide');
opts([]);
$GLOBALS['t']['brands'][5] = [(object) ['name' => 'Easy Living']];
ok(!isset(rr_product()['brand']) && !isset(wc_product()['brand']), 'merk uit (wel gekoppeld) → geen brand');
$GLOBALS['t']['brands'] = [];

// ── 4. GTIN ──
opts(['rr_sd_gtin_enabled' => '1']);
ok(rr_product(new FakeProduct(['gtin' => '8712345678906']))['gtin'] === '8712345678906', 'GTIN-13 op het Product van RankRepair');
ok(rr_product(new FakeProduct(['gtin' => '8712-3456-7890-6']))['gtin'] === '8712345678906', 'GTIN met streepjes → alleen cijfers (zoals WooCommerce)');
ok(rr_product(new FakeProduct(['gtin' => '12345678']))['gtin'] === '12345678' && rr_product(new FakeProduct(['gtin' => '123456789012']))['gtin'] === '123456789012' && rr_product(new FakeProduct(['gtin' => '12345678901234']))['gtin'] === '12345678901234', 'GTIN-8, -12 en -14');
ok(!isset(rr_product(new FakeProduct(['gtin' => '1234567890']))['gtin']), 'GTIN met 10 cijfers → niet uitgegeven');
ok(!isset(rr_product(new FakeProduct(['gtin' => '']))['gtin']), 'GTIN leeg → niet uitgegeven');
ok(wc_product(null, new FakeProduct(['gtin' => '8712345678906']))['gtin'] === '8712345678906', 'GTIN op het Product van WooCommerce als die hem mist');
ok(wc_product(wc_markup(['gtin' => '11111111']), new FakeProduct(['gtin' => '8712345678906']))['gtin'] === '11111111', 'GTIN die WooCommerce al geeft blijft staan');
opts([]);
ok(!isset(rr_product(new FakeProduct(['gtin' => '8712345678906']))['gtin']), 'GTIN uit → niet uitgegeven');

// ── 5. SKU-controle ──
ok(RR_SD_Merchant::sku_problems('SB-5') === [], 'SKU in orde');
ok(RR_SD_Merchant::sku_problems('stofstaal-dess-529-bouclé-charcoal') === ['niet-ASCII-teken (zoals é)'], 'SKU met é (Slaapbanken-stofstalen)');
ok(RR_SD_Merchant::sku_problems('SB 5') === ['spatie'] && RR_SD_Merchant::sku_problems('SB-5-') === ['streepje aan het eind'] && RR_SD_Merchant::sku_problems(str_repeat('a', 51)) === ['meer dan 50 tekens'], 'spatie, streepje aan het eind, te lang');
ok(RR_SD_Merchant::sku_problems(str_repeat('a', 50)) === [], '50 tekens mag');
$bad = new FakeProduct(['sku' => 'stof-bouclé']);
opts([]);
ok(rr_product($bad)['sku'] === 'stof-bouclé' && wc_product(wc_markup(['sku' => 'stof-bouclé']))['sku'] === 'stof-bouclé', 'weglaten uit: ongeldige SKU blijft zoals hij is');
opts(['rr_sd_sku_drop_invalid' => '1']);
ok(!isset(rr_product($bad)['sku']), 'weglaten aan: ongeldige SKU weg op het Product van RankRepair');
ok(!isset(wc_product(wc_markup(['sku' => 'stof-bouclé']))['sku']), 'weglaten aan: ongeldige SKU weg op het Product van WooCommerce');
ok(rr_product()['sku'] === 'SB-5' && wc_product()['sku'] === 'SB-5', 'weglaten aan: geldige SKU blijft');
$v = RR_SD_Builder::light_row_to_variant(['id' => 9, 'name' => 'n', 'excerpt' => '', 'sku' => 'stof-bouclé', 'price' => '10', 'stock' => 'instock', 'thumb' => 0, 'url' => 'u'], 'g', (object) ['name' => 'g', 'slug' => 'g']);
ok(!isset($v['sku']), 'weglaten aan: ook in ItemList/ProductGroup-varianten');
opts([]);

// ── Geen verzonnen reviews ──
opts($ret + $ship + ['rr_sd_brand_source' => 'organization', 'rr_sd_gtin_enabled' => '1']);
$all = rr_product();
ok(!isset($all['aggregateRating']) && !isset($all['review']), 'alles aan: geen aggregateRating of review zonder echte reviews');
ok(!isset(wc_product()['aggregateRating']), 'alles aan: WooCommerce-Product krijgt geen beoordeling erbij');
ok(rr_product(new FakeProduct(['price' => ''])) === null, 'alles aan: product zonder prijs blijft zonder Product');

// ── Filter: rommel geeft geen fout ──
ok(RR_SD_Merchant::filter_wc_product('rommel') === 'rommel' && RR_SD_Merchant::filter_wc_product(['@type' => 'Offer']) === ['@type' => 'Offer'], 'filter: geen Product → ongewijzigd');
opts([]);

// ── Instellingenvelden ──
$fields = RR_SD_Merchant::settings_fields();
$names  = array_column($fields, 'name');
foreach (['rr_sd_return_enabled', 'rr_sd_return_refund_type', 'rr_sd_shipping_enabled', 'rr_sd_brand_source', 'rr_sd_gtin_enabled', 'rr_sd_sku_drop_invalid'] as $n) {
    $f = $fields[array_search($n, $names, true)];
    ok(in_array($f['default'], ['0', ''], true), "instelling $n staat standaard uit");
}
ok(isset($fields[array_search('rr_sd_brand_attribute', $names, true)]['options']['pa_merk']), 'attribuutkeuze toont de productattributen');

echo $fail ? "$fail FAILED\n" : "ALL PASS\n";
exit($fail ? 1 : 0);
