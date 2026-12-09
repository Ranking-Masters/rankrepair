<?php
/**
 * Rendert het beheerblok "Schijfruimte en backups" met stubs (fatals vangen vóór release).
 * Run: php tests/disk-cleanup/test-rr-disk-render.php
 */
define('ABSPATH', sys_get_temp_dir() . '/');
define('MINUTE_IN_SECONDS', 60);
$GLOBALS['__opts'] = [];
function get_option($k, $d = false) { return array_key_exists($k, $GLOBALS['__opts']) ? $GLOBALS['__opts'][$k] : $d; }
function update_option($k, $v, $a = null) { $GLOBALS['__opts'][$k] = $v; return true; }
function __($s, $d = null) { return $s; }
function esc_html($s) { return htmlspecialchars((string) $s, ENT_QUOTES); }
function esc_html__($s, $d = null) { return esc_html($s); }
function esc_attr($s) { return esc_html($s); }
function esc_url($s) { return (string) $s; }
function admin_url($p = '') { return 'https://x.test/wp-admin/' . $p; }
function wp_nonce_field($a, $n = '_wpnonce', $r = true, $echo = true) { $h = '<input type="hidden" name="_wpnonce" value="n">'; if ($echo) echo $h; return $h; }
function human_time_diff($t) { return '1 uur'; }
function size_format($b, $d = 0) { return round($b / 1048576, $d) . ' MB'; }
function esc_attr__($s, $d = null) { return esc_html($s); }
function date_i18n($f, $t) { return gmdate('j-n-Y', $t); }

require __DIR__ . '/../../addons/disk-cleanup/class-rr-disk-cleanup.php';

$fail = 0;
function ok($cond, $msg) { global $fail; if (!$cond) { fwrite(STDERR, "FAIL: $msg\n"); $fail++; return; } echo "ok: $msg\n"; }

// 1. Nog nooit gemeten
ob_start(); RR_Disk_Cleanup::render_admin_section(); $h = ob_get_clean();
ok(strpos($h, 'nog niet') !== false, 'zonder meting: "nog niet"');
ok(strpos($h, 'Opruimen aanzetten') !== false, 'standaard uit: knop "aanzetten"');
ok(strpos($h, 'proefrun') !== false, 'standaard uit: proefrun-tekst');

// 2. Met meting, opruimen aan
$GLOBALS['__opts']['rr_disk_cleanup_enabled'] = '1';
$GLOBALS['__opts']['rr_disk_status'] = [
    'measured_at' => gmdate('c'), 'files_bytes' => 2e9, 'files_partial' => true, 'db_bytes' => 5e8, 'total_bytes' => 2.5e9,
    'backups' => ['count' => 2, 'bytes' => 3e8, 'due_count' => 1, 'due_bytes' => 2e8, 'items' => [
        ['path' => 'wp-content/updraft/backup_<x>-db.gz', 'rule' => 'updraftplus', 'bytes' => 2e8, 'age_days' => 30, 'due' => true],
        ['path' => 'wp-content/updraft/backup_y-db.gz', 'rule' => 'updraftplus', 'bytes' => 1e8, 'age_days' => 2, 'due' => false, 'due_at' => gmmktime(0, 0, 1, 12, 22, 2026)],
        ['path' => 'wp-content/updraft/backup_z-db.gz', 'rule' => 'updraftplus', 'bytes' => 1e8, 'age_days' => 1, 'due' => false],
        ['path' => 'wp-content/updraft/backup_k-db.gz', 'rule' => 'updraftplus', 'bytes' => 1e8, 'age_days' => 400, 'due' => false, 'kept' => true, 'due_at' => 1],
    ]],
    'backup_tables' => [['name' => 'wp_postmeta_backup', 'bytes' => 4e8]],
];
$GLOBALS['__opts']['rr_disk_last_cleanup'] = ['at' => gmdate('c'), 'count' => 3, 'bytes' => 1e9];
$GLOBALS['__opts']['rr_disk_cleanup_since'] = gmmktime(12, 0, 0, 12, 8, 2026);
ob_start(); RR_Disk_Cleanup::render_admin_section(); $h = ob_get_clean();
ok(strpos($h, 'Opruimen uitzetten') !== false, 'aan: knop "uitzetten"');
ok(strpos($h, 'gaat weg') !== false && strpos($h, 'blijft (te nieuw)') !== false, 'aan: status per bestand');
ok(strpos($h, 'blijft tot 22-12-2026') !== false, 'aan: datum waarop een backup weg mag');
ok(strpos($h, 'Aan sinds 8-12-2026') !== false && strpos($h, '14 dagen daarna') !== false, 'aan: sinds wanneer + 14 dagen-uitleg');
ok(strpos($h, 'gaan weg bij de volgende ronde') !== false, 'aan: samenvatting backups');
ok(substr_count($h, '>Bewaren</button>') === 3, 'knop "Bewaren" bij elke niet-bewaarde backup');
ok(substr_count($h, '>Niet meer bewaren</button>') === 1 && strpos($h, 'bewaard — wordt nooit verwijderd') !== false, 'bewaarde backup: status + knop terugzetten');
ok(strpos($h, 'name="action" value="rr_disk_keep"') !== false && strpos($h, 'value="wp-content/updraft/backup_&lt;x&gt;-db.gz"') !== false, 'bewaar-formulier met ge-escaped pad');
ok(strpos($h, 'minstens') !== false, 'afgebroken telling gemeld');
ok(strpos($h, 'wp_postmeta_backup') !== false, 'backuptabel getoond');
ok(strpos($h, '<x>') === false && strpos($h, '&lt;x&gt;') !== false, 'paden ge-escaped');
ok(strpos($h, 'Laatst opgeruimd') !== false, 'laatste ronde getoond');

// 3. Pakket-veld en percentage
$GLOBALS['__opts']['rr_disk_quota_gb'] = '10';
$GLOBALS['__opts']['rr_disk_status']['pct'] = 25.0;
$GLOBALS['__opts']['rr_disk_alerted_at'] = gmdate('c');
ob_start(); RR_Disk_Cleanup::render_admin_section(); $h = ob_get_clean();
ok(strpos($h, 'name="quota_gb"') !== false && strpos($h, 'value="10"') !== false, 'pakketveld met waarde');
ok(strpos($h, 'Grootte van de site') !== false && strpos($h, '(23,3%)') !== false, 'grootte van de site + percentage (berekend uit de meting)');
ok(strpos($h, 'mailgrens') === false, 'geen mailgrens in de balk');
ok(strpos($h, 'Backups ') !== false && strpos($h, 'Vrij ') !== false, 'legenda site/backups/vrij');
ok(strpos($h, 'Mail verstuurd') !== false, 'verstuurde mail getoond');
ok(strpos($h, 'dev@rankingmasters.nl') !== false, 'ontvanger getoond');

if ($fail) { fwrite(STDERR, "$fail FAILED\n"); exit(1); }
echo "ALL PASS\n";
