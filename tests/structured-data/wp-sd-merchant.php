<?php
/**
 * Productgegevens voor Google op een echte WooCommerce-site (dev): alle producten, met de functies
 * uit en aan, op het Product van RankRepair én dat van WooCommerce (echte generate_product_data),
 * plus de admin-schermen renderen zonder PHP-meldingen.
 * Draait niet in tests/run.sh (heeft WordPress nodig). Run op een dev-site:
 *   wp eval-file wp-content/plugins/rankrepair/tests/structured-data/wp-sd-merchant.php
 * Zet zelf geen opties: de instellingen worden per stap met pre_option-filters gesimuleerd.
 */
if (!defined('ABSPATH')) exit(1);

$fail = 0;
$ok = function ($cond, string $msg) use (&$fail) {
    if (!$cond) { fwrite(STDERR, "FAIL: $msg\n"); $fail++; return; }
    echo "ok: $msg\n";
};
$notices = [];
set_error_handler(function ($no, $str, $file, $line) use (&$notices) {
    if (strpos($file, '/rankrepair/') !== false) $notices[] = "$str ($file:$line)";
    return false;
});

$set = function (array $opts) {
    foreach (array_merge(['rr_sd_return_enabled', 'rr_sd_return_countries', 'rr_sd_return_category', 'rr_sd_return_days', 'rr_sd_return_fees', 'rr_sd_return_method', 'rr_sd_return_refund_type',
        'rr_sd_shipping_enabled', 'rr_sd_shipping_source', 'rr_sd_shipping_countries', 'rr_sd_shipping_cost', 'rr_sd_shipping_free_from', 'rr_sd_shipping_handling_min',
        'rr_sd_shipping_handling_max', 'rr_sd_shipping_transit_min', 'rr_sd_shipping_transit_max', 'rr_sd_brand_source', 'rr_sd_brand_attribute', 'rr_sd_gtin_enabled',
        'rr_sd_sku_drop_invalid']) as $name) {
        remove_all_filters("pre_option_$name");
        if (array_key_exists($name, $opts)) { $v = $opts[$name]; add_filter("pre_option_$name", fn() => $v); }
    }
};

/** Het Product dat WooCommerce zelf voor dit product uitgeeft (echte generate_product_data + filters). */
$wc_node = function ($product) {
    global $post;
    $sd = WC()->structured_data;
    $prop = new ReflectionProperty($sd, '_data');
    if (PHP_VERSION_ID < 80100) $prop->setAccessible(true);
    $prop->setValue($sd, []);
    $post = get_post($product->get_id());
    $sd->generate_product_data($product);
    foreach ($sd->get_data() as $node) if (($node['@type'] ?? '') === 'Product') return $node;
    return null;
};
$offers_of = fn($node) => isset($node['offers']['@type']) ? [$node['offers']] : (array) ($node['offers'] ?? []);

$ids = get_posts(['post_type' => 'product', 'post_status' => 'publish', 'posts_per_page' => -1, 'fields' => 'ids']);
$b   = new RR_SD_Builder();

// ── 1. Alles uit (standaard): geen aanvullingen ──
$set([]);
$extra = 0;
foreach ($ids as $id) {
    $p = wc_get_product($id);
    foreach ([$b->build_product(['post_id' => $id, 'url' => get_permalink($id)]), $wc_node($p)] as $n) {
        if (!$n) continue;
        $j = wp_json_encode($n);
        if (strpos($j, 'hasMerchantReturnPolicy') !== false || strpos($j, 'OfferShippingDetails') !== false || isset($n['brand'])) $extra++;
    }
}
$ok($extra === 0, sprintf('alles uit: %d producten, geen retour/verzending/merk toegevoegd', count($ids)));

// ── 2. Alles aan ──
$set(['rr_sd_return_enabled' => '1', 'rr_sd_return_countries' => 'NL', 'rr_sd_return_category' => 'finite', 'rr_sd_return_days' => '14', 'rr_sd_return_fees' => 'customer', 'rr_sd_return_method' => 'mail', 'rr_sd_return_refund_type' => 'full',
      'rr_sd_shipping_enabled' => '1', 'rr_sd_shipping_source' => 'wc_zones', 'rr_sd_shipping_handling_min' => '1', 'rr_sd_shipping_handling_max' => '2', 'rr_sd_shipping_transit_min' => '1', 'rr_sd_shipping_transit_max' => '5',
      'rr_sd_brand_source' => 'organization', 'rr_sd_gtin_enabled' => '1', 'rr_sd_sku_drop_invalid' => '1']);
$rules = RR_SD_Merchant::shipping_rules();
$ok(count($rules) === 1 && $rules[0]['countries'] === ['NL'], 'verzendzones gelezen: ' . wp_json_encode($rules));

$counts = ['rr' => 0, 'wc' => 0, 'offers' => 0, 'nop' => 0];
$bad_sku = 0;
foreach ($ids as $id) {
    $p = wc_get_product($id);
    $nodes = ['rr' => $b->build_product(['post_id' => $id, 'url' => get_permalink($id)]), 'wc' => $wc_node($p)];
    if (!RR_SD_Builder::has_price($p->get_price())) { $counts['nop']++; }
    foreach ($nodes as $who => $n) {
        if (!$n) continue;
        $counts[$who]++;
        if (($n['brand']['name'] ?? '') === '') $ok(false, "$who $id: geen merk");
        if (isset($n['sku']) && RR_SD_Merchant::sku_problems((string) $n['sku'])) $bad_sku++;
        if (!$p->get_review_count() && (isset($n['aggregateRating']) || isset($n['review']))) $ok(false, "$who $id: beoordeling zonder echte reviews");
        foreach ($offers_of($n) as $o) {
            $counts['offers']++;
            if (empty($o['hasMerchantReturnPolicy'])) $ok(false, "$who $id: offer zonder retourbeleid");
            $needs_ship = $who === 'rr' || $p->needs_shipping();
            if ($needs_ship && empty($o['shippingDetails'])) $ok(false, "$who $id: offer zonder shippingDetails");
        }
    }
}
$ok($counts['rr'] > 0 && $counts['wc'] > 0, sprintf('alles aan: %d Products van RankRepair, %d van WooCommerce, %d offers met retourbeleid + verzending, merk overal; %d zonder prijs zonder Product', $counts['rr'], $counts['wc'], $counts['offers'], $counts['nop']));
$ok($bad_sku === 0, 'ongeldige SKU weglaten aan: geen enkele ongeldige SKU in de schema');
$org = $b->build_organization([]);
$ok(($org['hasMerchantReturnPolicy']['merchantReturnDays'] ?? 0) === 14 && ($org['hasMerchantReturnPolicy']['refundType'] ?? '') === 'https://schema.org/FullRefund', 'retourbeleid (met refundType) op de Organization van RankRepair');

// ── 3. SKU-lijst ──
$bad = RR_SD_Merchant::invalid_skus();
$ok(count($bad) > 0 && !array_filter($bad, fn($r) => get_post_type($r['id']) !== 'product'), sprintf('SKU-controle: %d SKU\'s gevonden, elk gekoppeld aan een product: %s', count($bad), implode(' | ', array_map(fn($r) => $r['sku'], $bad))));
$set([]);

// ── 4. Admin-schermen renderen ──
$admins = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
wp_set_current_user((int) ($admins[0] ?? 0));
try {
    ob_start(); (new RR_Settings())->render(); $html = ob_get_clean();
    $all = ['rr_sd_return_enabled', 'rr_sd_return_countries', 'rr_sd_return_category', 'rr_sd_return_days', 'rr_sd_return_fees', 'rr_sd_return_method', 'rr_sd_return_refund_type', 'rr_sd_shipping_enabled', 'rr_sd_shipping_source',
            'rr_sd_shipping_countries', 'rr_sd_shipping_cost', 'rr_sd_shipping_free_from', 'rr_sd_shipping_handling_min', 'rr_sd_shipping_transit_max', 'rr_sd_brand_source', 'rr_sd_brand_attribute', 'rr_sd_gtin_enabled', 'rr_sd_sku_drop_invalid'];
    $missing = array_filter($all, fn($n) => strpos($html, 'name="' . $n . '"') === false);
    $ok(!$missing && strpos($html, 'Productgegevens (Google)') !== false, 'instellingenscherm rendert met alle nieuwe velden' . ($missing ? ': mist ' . implode(', ', $missing) : ''));
} catch (Throwable $e) { ob_end_clean(); $ok(false, 'instellingenscherm: ' . $e->getMessage()); }

$_GET['sd_type'] = 'product';
try {
    ob_start(); (new RR_SD_Scanner())->render(); $html = ob_get_clean();
    $ok(strpos($html, 'rr-sd-sku-check') !== false && strpos($html, 'post.php?post=') !== false, 'Structured Data → Product toont de SKU-controle met links');
} catch (Throwable $e) { ob_end_clean(); $ok(false, 'Structured Data-scherm: ' . $e->getMessage()); }
unset($_GET['sd_type']);

restore_error_handler();
$ok(!$notices, 'geen PHP-meldingen uit RankRepair' . ($notices ? ': ' . implode(' | ', array_slice(array_unique($notices), 0, 5)) : ''));
echo $fail ? "$fail FAILED\n" : "ALL PASS\n";
