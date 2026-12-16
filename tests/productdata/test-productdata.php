<?php
/**
 * Productdata uit de winkel (RR_Productdata): varianten, lege velden, paginering.
 * Run: php tests/productdata/test-productdata.php
 */
define('ABSPATH', true);

$GLOBALS['t'] = ['opts' => [], 'producten' => [], 'per_id' => []];

function get_option($n, $d = false) { return $GLOBALS['t']['opts'][$n] ?? $d; }
function get_woocommerce_currency() { return 'EUR'; }
function wc_get_product($id) { return $GLOBALS['t']['per_id'][$id] ?? null; }
function wc_get_products($args) {
    $alles = $GLOBALS['t']['producten'];
    if (($args['return'] ?? '') === 'ids') {
        return array_map(static fn($p) => $p->get_id(), $alles);
    }
    $per = (int) ($args['limit'] ?? 10);
    $pag = (int) ($args['page'] ?? 1);
    return array_slice($alles, ($pag - 1) * $per, $per);
}

class FakeDatum {
    public function __construct(private string $d) {}
    public function date($f) { return $this->d; }
}

class FakeWcProduct {
    public function __construct(public array $d) {}
    public function get_id() { return $this->d['id']; }
    public function get_sku() { return $this->d['sku'] ?? ''; }
    public function get_global_unique_id() { return $this->d['gtin'] ?? ''; }
    public function get_name() { return $this->d['naam'] ?? ''; }
    public function get_permalink() { return 'https://x.nl/p/' . $this->d['id']; }
    public function get_regular_price() { return $this->d['prijs'] ?? ''; }
    public function get_sale_price() { return $this->d['actie'] ?? ''; }
    public function get_stock_status() { return $this->d['voorraad'] ?? 'instock'; }
    public function get_stock_quantity() { return $this->d['aantal'] ?? null; }
    public function get_type() { return $this->d['type'] ?? 'simple'; }
    public function is_type($t) { return ($this->d['type'] ?? 'simple') === $t; }
    public function get_children() { return $this->d['kinderen'] ?? []; }
    public function get_date_modified() { return new FakeDatum($this->d['gewijzigd'] ?? '2026-12-16T09:00:00+00:00'); }
}

class WooCommerce {}

require __DIR__ . '/../../includes/class-rr-productdata.php';

$fail = 0;
function ok($cond, $msg) {
    global $fail;
    if (!$cond) { fwrite(STDERR, "FAIL: $msg\n"); $fail++; return; }
    echo "ok: $msg\n";
}
set_error_handler(function ($no, $str, $file, $line) { throw new ErrorException($str, 0, $no, $file, $line); });

function zet(array $producten) {
    $GLOBALS['t']['producten'] = $producten;
    $GLOBALS['t']['per_id'] = [];
    foreach ($producten as $p) { $GLOBALS['t']['per_id'][$p->get_id()] = $p; }
}

// --- ondersteuning -----------------------------------------------------------
ok(RR_Productdata::ondersteund(), 'WooCommerce aanwezig telt als ondersteund');
ok(str_contains(RR_Productdata::platform(), 'woocommerce'), 'platform noemt de winkelsoftware');

// --- gewoon product ----------------------------------------------------------
zet([new FakeWcProduct(['id' => 1, 'sku' => 'SB-5', 'gtin' => '8712345678906', 'naam' => 'Slaapbank Lisa',
                        'prijs' => '799.00', 'actie' => '699.00', 'aantal' => 3])]);
$r = RR_Productdata::verzamel(1, 10);
ok(count($r) === 1, 'één product geeft één regel');
ok($r[0]['sku'] === 'SB-5' && $r[0]['gtin'] === '8712345678906', 'sku en gtin komen ongewijzigd mee');
ok($r[0]['prijs'] === '799.00' && $r[0]['actieprijs'] === '699.00', 'prijzen blijven tekst, geen float');
ok($r[0]['voorraad_aantal'] === 3 && $r[0]['valuta'] === 'EUR', 'voorraad en valuta komen mee');
ok($r[0]['variant_van'] === null, 'een gewoon product heeft geen ouder');

// --- lege velden blijven leeg ------------------------------------------------
zet([new FakeWcProduct(['id' => 2, 'sku' => '', 'gtin' => '', 'naam' => 'Zonder codes', 'prijs' => ''])]);
$r = RR_Productdata::verzamel(1, 10);
ok($r[0]['sku'] === null && $r[0]['gtin'] === null, 'een leeg veld wordt null en geen lege tekst');
ok($r[0]['prijs'] === null, 'een lege prijs wordt geen 0');
// Dit is het hele punt van deze laag: zou hij een ontbrekende GTIN zelf invullen, dan
// verdwijnt precies de afwijking die de audit moet vinden.
ok(!array_filter($r[0], static fn($v) => $v === '0' || $v === 0.0), 'niets wordt stilletjes aangevuld');

// --- varianten ---------------------------------------------------------------
$v1 = new FakeWcProduct(['id' => 11, 'sku' => 'SB-5-ROOD', 'prijs' => '829.00', 'type' => 'variation']);
$v2 = new FakeWcProduct(['id' => 12, 'sku' => 'SB-5-BLAUW', 'prijs' => '829.00', 'type' => 'variation']);
$ouder = new FakeWcProduct(['id' => 10, 'sku' => 'SB-5', 'naam' => 'Bank', 'type' => 'variable', 'kinderen' => [11, 12]]);
zet([$ouder]);
$GLOBALS['t']['per_id'][11] = $v1;
$GLOBALS['t']['per_id'][12] = $v2;
$r = RR_Productdata::verzamel(1, 10);
ok(count($r) === 3, 'een variabel product levert het hoofdproduct plus zijn varianten');
ok($r[1]['variant_van'] === 10 && $r[2]['variant_van'] === 10, 'varianten wijzen naar hun hoofdproduct');
// Zonder de varianten valt het matchen met de feed uit elkaar: die kent ze als losse regels.
ok($r[1]['sku'] === 'SB-5-ROOD', 'de variant draagt zijn eigen sku en prijs');

// --- paginering --------------------------------------------------------------
zet(array_map(static fn($i) => new FakeWcProduct(['id' => $i, 'sku' => "S$i"]), range(1, 25)));
ok(count(RR_Productdata::verzamel(1, 10)) === 10, 'pagina 1 geeft tien producten');
ok(RR_Productdata::verzamel(3, 10)[0]['sku'] === 'S21', 'pagina 3 begint bij het eenentwintigste product');
ok(count(RR_Productdata::verzamel(1, 9999)) === 25, 'een te hoge per_pagina wordt geklemd, niet geweigerd');
ok(RR_Productdata::tel() === 25, 'het totaal telt alle producten, niet alleen deze pagina');

// --- markup-herkomst ---------------------------------------------------------
$GLOBALS['t']['opts'] = ['rr_sd_enabled' => '1'];
ok(RR_Productdata::markup_door_rankrepair() === true, 'meldt dat RankRepair zelf de markup schrijft');
$GLOBALS['t']['opts'] = ['rr_sd_enabled' => '0'];
ok(RR_Productdata::markup_door_rankrepair() === false, 'en meldt het ook als hij dat niet doet');

echo $fail ? "$fail FAILED\n" : "ALL PASS\n";
exit($fail ? 1 : 0);
