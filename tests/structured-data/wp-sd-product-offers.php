<?php
/**
 * Controle op een echte WooCommerce-site (dev): geen Product zonder offers, geen verzonnen sku,
 * en de admin-schermen renderen zonder PHP-meldingen.
 * Draait niet in tests/run.sh (heeft WordPress nodig). Run op een dev-site:
 *   wp eval-file wp-content/plugins/rankrepair/tests/structured-data/wp-sd-product-offers.php
 */
if (!defined('ABSPATH')) exit(1);

$fail = 0;
$ok = function ($cond, string $msg) use (&$fail) {
    if (!$cond) { fwrite(STDERR, "FAIL: $msg\n"); $fail++; return; }
    echo "ok: $msg\n";
};
$products_in = function ($node) use (&$products_in): array {
    $out = [];
    if (!is_array($node)) return $out;
    if (($node['@type'] ?? null) === 'Product') $out[] = $node;
    foreach ($node as $v) if (is_array($v)) $out = array_merge($out, $products_in($v));
    return $out;
};
$bad_products = fn($node) => array_values(array_filter($products_in($node), fn($p) => empty($p['offers'])));
$fake_sku     = fn($node) => (bool) preg_match('/"sku":"product-\d+"/', wp_json_encode($node));

// Meldingen tijdens het renderen tellen als fout.
$notices = [];
set_error_handler(function ($no, $str, $file, $line) use (&$notices) {
    if (strpos($file, '/rankrepair/') !== false) $notices[] = "$str ($file:$line)";
    return false;
});

// ── 1. Alle productcategorieën: ItemList en ProductGroup ──
$terms = get_terms(['taxonomy' => 'product_cat', 'hide_empty' => true]);
$lists = $groups = $listitems = $dropped = 0;
$b = new RR_SD_Builder();
foreach ($terms as $term) {
    $list = RR_SD_Builder::build_term_item_list($term, 50);
    if ($list) {
        $lists++;
        foreach ($list['itemListElement'] as $el) if (!isset($el['item'])) $listitems++;
        if ($bad_products($list)) $ok(false, "ItemList {$term->slug}: Product zonder offers");
        if ($fake_sku($list)) $ok(false, "ItemList {$term->slug}: verzonnen sku");
    }
    $link = get_term_link($term);
    $pg = $b->build_product_group(['term_id' => $term->term_id, 'term' => $term, 'url' => is_wp_error($link) ? '' : $link]);
    if ($pg) {
        $groups++;
        if ($bad_products($pg)) $ok(false, "ProductGroup {$term->slug}: variant zonder offers");
        if ($fake_sku($pg)) $ok(false, "ProductGroup {$term->slug}: verzonnen sku");
        if (empty($pg['hasVariant'])) $ok(false, "ProductGroup {$term->slug}: zonder varianten toch uitgegeven");
    }
}
$ok($lists > 0 && $groups > 0, sprintf('%d categorieën: %d ItemLists, %d ProductGroups (alle met varianten), %d lijstitems zonder Product-node (subcategorieën + producten zonder prijs)', count($terms), $lists, $groups, $listitems));

// ── 2. Productpagina's: met prijs Product, zonder prijs geen ──
$ids = get_posts(['post_type' => 'product', 'post_status' => 'publish', 'posts_per_page' => -1, 'fields' => 'ids']);
$with = $without = $nosku = 0;
foreach ($ids as $id) {
    $p = wc_get_product($id);
    if (!$p) continue;
    $node = $b->build_product(['post_id' => $id, 'url' => get_permalink($id)]);
    if (RR_SD_Builder::has_price($p->get_price())) {
        $with++;
        if (!$node || empty($node['offers'])) $ok(false, "product $id met prijs: geen Product met offers");
    } else {
        $without++;
        if ($node !== null) $ok(false, "product $id zonder prijs: toch een Product");
    }
    if ($node && !$p->get_sku()) { $nosku++; if (array_key_exists('sku', $node)) $ok(false, "product $id zonder sku: toch een sku-veld"); }
}
$ok($with > 0, sprintf('%d producten: %d met prijs (Product), %d zonder prijs (geen Product), %d zonder sku (geen sku-veld)', count($ids), $with, $without, $nosku));

// ── 3. Template {{product_sku}} zonder echte sku ──
$tpl = new RR_SD_Template();
foreach ($ids as $id) {
    $p = wc_get_product($id);
    if ($p && !$p->get_sku()) {
        $json = $tpl->apply('{"@type":"Product","name":"{{product_name}}","sku":"{{product_sku}}"}', ['type' => 'product', 'post_id' => $id, 'url' => get_permalink($id)]);
        $ok(strpos($json, '"sku"') === false && strpos($json, 'product-' . $id) === false, "template: product $id zonder sku → geen sku-veld");
        break;
    }
}

// ── 3b. Template {{children_variants}} / {{children_variants_rich}} op een categorie met subcategorieën ──
foreach ($terms as $term) {
    if (!get_terms(['taxonomy' => 'product_cat', 'parent' => $term->term_id, 'hide_empty' => false])) continue;
    $link = get_term_link($term);
    foreach (['children_variants', 'children_variants_rich'] as $ph) {
        $json = $tpl->apply('{"@type":"ProductGroup","name":"Categorie","hasVariant":"{{' . $ph . '}}"}', ['type' => 'product_cat_l1', 'term_id' => $term->term_id, 'term' => $term, 'url' => $link]);
        $d = json_decode($json, true);
        $ok(is_array($d) && !array_key_exists('hasVariant', $d) && strpos($json, '{{') === false && strpos($json, '0.00') === false && strpos($json, 'InStock') === false,
            "template {{{$ph}}} op {$term->slug}: sleutel weg, geen placeholder, geen €0/InStock");
    }
    break;
}

// ── 4. Instelling "Product van WooCommerce als basis" ──
$ok(RR_SD_Builder::wc_outputs_product() === true, 'WooCommerce geeft hier zelf een Product uit (hook woocommerce_single_product_summary)');
$ok(get_option('rr_sd_skip_product_when_wc', '0') === '0' && RR_SD_Builder::skip_product_for_wc() === false, 'instelling staat standaard uit');
add_filter('pre_option_rr_sd_skip_product_when_wc', fn() => '1');
$ok(RR_SD_Builder::skip_product_for_wc() === true, 'instelling aan → RankRepair laat zijn Product weg');
remove_all_filters('pre_option_rr_sd_skip_product_when_wc');

// ── 5. Admin-schermen echt renderen ──
$admins = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
wp_set_current_user((int) ($admins[0] ?? 0));
try {
    ob_start(); (new RR_Settings())->render(); $html = ob_get_clean();
    $ok(strpos($html, 'rr_sd_skip_product_when_wc') !== false && strpos($html, 'Product van WooCommerce als basis') !== false, 'instellingenscherm rendert met het nieuwe veld');
} catch (Throwable $e) { ob_end_clean(); $ok(false, 'instellingenscherm: ' . $e->getMessage()); }

$_GET['sd_type'] = 'product';
try {
    ob_start(); (new RR_SD_Scanner())->render(); $html = ob_get_clean();
    $ok(strpos($html, 'rr-wrap') !== false, 'Structured Data-scherm (productpagina) rendert');
} catch (Throwable $e) { ob_end_clean(); $ok(false, 'Structured Data-scherm: ' . $e->getMessage()); }
unset($_GET['sd_type']);

restore_error_handler();
$ok(!$notices, 'geen PHP-meldingen uit RankRepair' . ($notices ? ': ' . implode(' | ', array_slice($notices, 0, 5)) : ''));

echo $fail ? "$fail FAILED\n" : "ALL PASS\n";
