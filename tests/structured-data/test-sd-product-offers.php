<?php
/**
 * RankRepair geeft nooit een Product zonder offers uit, en verzint geen sku.
 * Aanleiding: Search Console (Slaapbanken) meldde "'offers', 'review' of 'aggregateRating' moet zijn
 * gespecificeerd" en "'hasVariant.offers', …" voor producten zonder prijs.
 *
 * Per plek een product met prijs, zonder prijs en zonder SKU:
 *  - ItemList (Yoast-CollectionPage, rr_sd_yoast_itemlist)
 *  - ProductGroup (hasVariant), leaf en niet-leaf, en de template-placeholder {{product_variants}}
 *  - productpagina (build_product) + de instelling "Product van WooCommerce als basis"
 *  - template-placeholder {{product_sku}}
 *  - instellingenveld in het admin-scherm (rendert echt via RR_Settings op een WP-site: zie
 *    test-sd-product-offers-wp.php; hier alleen de velddefinitie)
 * Run: php tests/structured-data/test-sd-product-offers.php
 */
define('ABSPATH', true);

$GLOBALS['t'] = ['opts' => [], 'children' => [], 'thumb' => [], 'posts' => [], 'rows' => [], 'meta' => [], 'actions' => [], 'products' => []];
function get_option($n, $d = false) { return $GLOBALS['t']['opts'][$n] ?? $d; }
function apply_filters($tag, $value) { return $value; }
function add_action() {} function add_filter() {}
function __($s, $d = null) { return $s; }
function esc_html__($s, $d = null) { return $s; }
function esc_url($s) { return $s; }
function admin_url($p = '') { return 'https://x.nl/wp-admin/' . $p; }
function get_bloginfo($k = '') { return 'Slaapbanken'; }
function get_terms($args = []) { return $GLOBALS['t']['children'][$args['parent'] ?? 0] ?? []; }
function is_wp_error($x) { return false; }
function get_term_link($t) { return "https://x.nl/cat/{$t->slug}/"; }
function get_term_meta($id, $key, $single = false) { return $GLOBALS['t']['thumb'][$id] ?? ''; }
function wp_get_attachment_image_url($id, $size = 'thumbnail') { return $id ? "https://x.nl/uploads/att-$id-$size.jpg" : false; }
function wp_get_attachment_url($id) { return $id ? "https://x.nl/uploads/att-$id.jpg" : false; }
function get_posts($a = []) { return $GLOBALS['t']['posts']; }
function get_permalink($id) { return "https://x.nl/product-$id/"; }
function wp_strip_all_tags($s) { return trim(strip_tags((string) $s)); }
function get_woocommerce_currency() { return 'EUR'; }
function trailingslashit($s) { return rtrim($s, '/') . '/'; }
function home_url($p = '') { return 'https://x.nl' . $p; }
function wc_get_product_terms($id, $tax, $args = []) { return ['Slaapbanken']; }
function wc_get_product($id) { return $GLOBALS['t']['products'][$id] ?? false; }
function has_action($hook, $cb = false) {
    foreach ($GLOBALS['t']['actions'][$hook] ?? [] as $registered) { if ($registered === $cb) return 60; }
    return false;
}
class FakeStructuredData { public function generate_product_data() {} }
class FakeWC { public $structured_data; }
$GLOBALS['fake_wc'] = new FakeWC();
function WC() { return $GLOBALS['fake_wc']; }

class FakeWpdb {
    public $posts = 'wp_posts'; public $postmeta = 'wp_postmeta';
    public function get_results($sql) { return strpos($sql, $this->postmeta) !== false ? $GLOBALS['t']['meta'] : $GLOBALS['t']['rows']; }
}
$GLOBALS['wpdb'] = new FakeWpdb();

class FakeProduct {
    public $d;
    public function __construct(array $d) { $this->d = $d + ['id' => 1, 'name' => 'Slaapbank Lisa', 'sku' => '', 'price' => '', 'in_stock' => true, 'reviews' => 0, 'rating' => 0]; }
    public function get_id() { return $this->d['id']; }
    public function get_name() { return $this->d['name']; }
    public function get_sku() { return $this->d['sku']; }
    public function get_price() { return $this->d['price']; }
    public function is_in_stock() { return $this->d['in_stock']; }
    public function get_image_id() { return 0; }
    public function get_gallery_image_ids() { return []; }
    public function get_short_description() { return 'Kort'; }
    public function get_description() { return ''; }
    public function get_review_count() { return $this->d['reviews']; }
    public function get_average_rating() { return $this->d['rating']; }
    public function get_permalink() { return 'https://x.nl/product-' . $this->d['id'] . '/'; }
}

require __DIR__ . '/../../addons/structured-data/class-sd-builder.php';

$fail = 0;
function ok($cond, $msg) {
    global $fail;
    if (!$cond) { fwrite(STDERR, "FAIL: $msg\n"); $fail++; return; }
    echo "ok: $msg\n";
}
set_error_handler(function ($no, $str, $file, $line) { throw new ErrorException($str, 0, $no, $file, $line); });

/** Alle Product-nodes in een (geneste) structuur. */
function products_in($node): array {
    $out = [];
    if (!is_array($node)) return $out;
    if (($node['@type'] ?? null) === 'Product') $out[] = $node;
    foreach ($node as $v) { if (is_array($v)) $out = array_merge($out, products_in($v)); }
    return $out;
}
function no_product_without_offers($node): bool {
    foreach (products_in($node) as $p) { if (empty($p['offers'])) return false; }
    return true;
}

// Drie producten in een leaf-categorie: 11 met prijs en sku, 12 zonder prijs, 13 met prijs zonder sku.
function set_rows(): void {
    $GLOBALS['t']['children'] = [];
    $GLOBALS['t']['posts'] = [11, 12, 13];
    $GLOBALS['t']['rows']  = [
        (object) ['ID' => 11, 'post_title' => 'Met prijs', 'post_excerpt' => ''],
        (object) ['ID' => 12, 'post_title' => 'Zonder prijs', 'post_excerpt' => ''],
        (object) ['ID' => 13, 'post_title' => 'Zonder sku', 'post_excerpt' => ''],
    ];
    $GLOBALS['t']['meta'] = [
        (object) ['post_id' => 11, 'meta_key' => '_price', 'meta_value' => '999'],
        (object) ['post_id' => 11, 'meta_key' => '_sku',   'meta_value' => 'SB-11'],
        (object) ['post_id' => 12, 'meta_key' => '_sku',   'meta_value' => 'SB-12'],
        (object) ['post_id' => 13, 'meta_key' => '_price', 'meta_value' => '450'],
    ];
}
$term = (object) ['term_id' => 7, 'taxonomy' => 'product_cat', 'slug' => 'collectie', 'name' => 'Collectie', 'description' => ''];

// ── 1. ItemList ──
set_rows();
$list = RR_SD_Builder::build_term_item_list($term, 50);
$el   = $list['itemListElement'];
ok($list['numberOfItems'] === 3 && count($el) === 3, 'ItemList: alle drie producten staan in de lijst');
ok($el[0]['item']['@type'] === 'Product' && $el[0]['item']['offers']['price'] === '999.00' && $el[0]['item']['sku'] === 'SB-11', 'ItemList: met prijs → Product met offers en echte sku');
ok(!isset($el[1]['item']) && $el[1] === ['@type' => 'ListItem', 'position' => 2, 'url' => 'https://x.nl/product-12/', 'name' => 'Zonder prijs'], 'ItemList: zonder prijs → gewoon ListItem met position, url en naam');
ok($el[2]['item']['@type'] === 'Product' && !array_key_exists('sku', $el[2]['item']) && isset($el[2]['item']['offers']), 'ItemList: zonder sku → Product zonder sku-veld');
ok(no_product_without_offers($list), 'ItemList: geen enkel Product zonder offers');
ok(strpos(json_encode($list), '"sku":"product-') === false, 'ItemList: geen verzonnen sku');

// Alleen producten zonder prijs: lijst blijft, zonder Product-nodes.
$GLOBALS['t']['meta'] = [];
$list = RR_SD_Builder::build_term_item_list($term, 50);
ok($list['numberOfItems'] === 3 && products_in($list) === [], 'ItemList: zonder prijzen alleen gewone ListItems');

// ── 2. ProductGroup (hasVariant) ──
set_rows();
$b  = new RR_SD_Builder();
$pg = $b->build_product_group(['term_id' => 7, 'term' => $term, 'url' => 'https://x.nl/collectie/']);
ok(count($pg['hasVariant']) === 2, 'ProductGroup: variant zonder prijs weggelaten (2 van 3 over)');
ok($pg['hasVariant'][0]['name'] === 'Met prijs' && $pg['hasVariant'][0]['sku'] === 'SB-11', 'ProductGroup: variant met prijs en echte sku');
ok($pg['hasVariant'][1]['name'] === 'Zonder sku' && !array_key_exists('sku', $pg['hasVariant'][1]), 'ProductGroup: variant zonder sku krijgt geen sku-veld');
ok(no_product_without_offers($pg), 'ProductGroup: geen variant zonder offers');

$GLOBALS['t']['meta'] = [];
$pg = $b->build_product_group(['term_id' => 7, 'term' => $term, 'url' => 'https://x.nl/collectie/']);
ok($pg === null, 'ProductGroup: niets met prijs over → helemaal geen ProductGroup');

$GLOBALS['t']['posts'] = []; $GLOBALS['t']['rows'] = [];
ok($b->build_product_group(['term_id' => 7, 'term' => $term, 'url' => 'https://x.nl/collectie/']) === null, 'ProductGroup: categorie zonder producten → geen ProductGroup');

// Niet-leaf: subcategorieën hebben geen prijs → geen hasVariant en geen slug als sku.
$GLOBALS['t']['children'][7] = [(object) ['term_id' => 70, 'name' => 'Sub', 'slug' => 'sub', 'description' => '']];
$pg = $b->build_product_group(['term_id' => 7, 'term' => $term, 'url' => 'https://x.nl/collectie/']);
ok($pg === null, 'ProductGroup met subcategorieën (geen prijzen): helemaal geen ProductGroup');

// Template-placeholder {{product_variants}} gebruikt dezelfde regel.
set_rows();
$v = RR_SD_Builder::variants_from_rows(RR_SD_Builder::light_products('collectie', 100), 'g', $term);
ok(count($v) === 2 && no_product_without_offers($v), 'variants_from_rows: alleen rijen met prijs');

// has_price: '0' telt mee, leeg/null niet; geen €0 verzinnen.
ok(RR_SD_Builder::has_price('0') && RR_SD_Builder::has_price('12.5') && !RR_SD_Builder::has_price('') && !RR_SD_Builder::has_price(null), 'has_price: 0 is een prijs, leeg en null niet');

// ── 3. Productpagina ──
$ctx = ['post_id' => 1, 'url' => 'https://x.nl/product-1/'];
$GLOBALS['t']['products'][1] = new FakeProduct(['price' => '799', 'sku' => 'SB-1']);
$p = $b->build_product($ctx);
ok($p['@type'] === 'Product' && $p['offers']['price'] === '799' && $p['sku'] === 'SB-1', 'productpagina: met prijs → Product met offers en sku');

$GLOBALS['t']['products'][1] = new FakeProduct(['price' => '']);
ok($b->build_product($ctx) === null, 'productpagina: zonder prijs → geen Product');
$GLOBALS['t']['products'][1] = new FakeProduct(['price' => '', 'reviews' => 3, 'rating' => 4.5]);
ok($b->build_product($ctx) === null, 'productpagina: zonder prijs ook geen Product met alleen reviews (geen verzonnen offer)');

$GLOBALS['t']['products'][1] = new FakeProduct(['price' => '799', 'sku' => '']);
$p = $b->build_product($ctx);
ok(isset($p['offers']) && !array_key_exists('sku', $p), 'productpagina: zonder sku → geen sku-veld');

// Instelling "Product van WooCommerce als basis"
$GLOBALS['fake_wc']->structured_data = new FakeStructuredData();
$GLOBALS['t']['actions'] = ['woocommerce_single_product_summary' => [[$GLOBALS['fake_wc']->structured_data, 'generate_product_data']]];
$GLOBALS['t']['opts'] = [];
ok(RR_SD_Builder::skip_product_for_wc() === false, 'instelling standaard uit: RankRepair geeft zijn Product zoals nu');
$GLOBALS['t']['opts'] = ['rr_sd_skip_product_when_wc' => '1'];
ok(RR_SD_Builder::wc_outputs_product() === true && RR_SD_Builder::skip_product_for_wc() === true, 'instelling aan + WooCommerce geeft Product → RankRepair slaat over');
$GLOBALS['t']['actions'] = [];
ok(RR_SD_Builder::skip_product_for_wc() === false, 'instelling aan, maar WooCommerce-hook weggehaald → RankRepair geeft wél zijn Product');
$GLOBALS['fake_wc']->structured_data = null;
ok(RR_SD_Builder::wc_outputs_product() === false, 'geen WC_Structured_Data → WooCommerce geeft geen Product');
$GLOBALS['t']['opts'] = [];

// ── 4. Template-placeholders {{children_variants}} en {{children_variants_rich}} ──
function wp_json_encode($d, $f = 0) { return json_encode($d, $f); }
require __DIR__ . '/../../addons/structured-data/class-sd-template.php';
$tpl = (new ReflectionClass('RR_SD_Template'))->newInstanceWithoutConstructor();
$GLOBALS['t']['children'][7] = [(object) ['term_id' => 70, 'name' => 'Sub', 'slug' => 'sub', 'description' => '']];
foreach (['build_children_variants', 'build_children_variants_rich'] as $m) {
    $rm = new ReflectionMethod('RR_SD_Template', $m);
    if (PHP_VERSION_ID < 80100) $rm->setAccessible(true);
    ok($rm->invoke($tpl, ['term' => $term, 'url' => 'https://x.nl/collectie/']) === [], "$m: categorie met subcategorieën → leeg (geen variant zonder prijs, geen €0, geen InStock)");
}
foreach (['children_variants', 'children_variants_rich'] as $ph) {
    $json = '{"@type":"ProductGroup","name":"Collectie","hasVariant":"{{' . $ph . '}}"}';
    $out  = RR_SD_Template::drop_empty_placeholders($json, [], [$ph => []]);
    ok(json_decode($out, true) === ['@type' => 'ProductGroup', 'name' => 'Collectie'], "{{{$ph}}} leeg → sleutel valt weg, geen letterlijke placeholder");
}

// ── 5. Instellingenveld (alleen met WooCommerce) ──
if (!class_exists('RR_Addon_Base')) { abstract class RR_Addon_Base { protected $slug; protected $name; protected $description; protected $icon; public function __construct() { $this->init(); } abstract protected function init(): void; } }
class WooCommerce {}
require __DIR__ . '/../../addons/structured-data/class-addon-structured-data.php';
$addon    = (new ReflectionClass('RR_Addon_Structured_Data'))->newInstanceWithoutConstructor();
$sections = $addon->register_settings_section([]);
$field    = null;
foreach ($sections as $s) foreach ($s['fields'] ?? [] as $f) if (($f['name'] ?? '') === 'rr_sd_skip_product_when_wc') $field = $f;
ok($field && $field['default'] === '0' && $field['type'] === 'select' && isset($field['options']['0'], $field['options']['1']), 'instellingenveld bestaat, standaard uit');

echo $fail ? "$fail FAILED\n" : "ALL PASS\n";
exit($fail ? 1 : 0);
