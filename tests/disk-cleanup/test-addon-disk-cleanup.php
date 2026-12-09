<?php
/**
 * Laadt de add-on "Schijfruimte & backups" zoals RankRepair dat doet en rendert de pagina.
 * Run: php tests/disk-cleanup/test-addon-disk-cleanup.php
 */
define('ABSPATH', sys_get_temp_dir() . '/');
define('MINUTE_IN_SECONDS', 60);
$GLOBALS['__opts'] = [];
$GLOBALS['__actions'] = [];
function get_option($k, $d = false) { return array_key_exists($k, $GLOBALS['__opts']) ? $GLOBALS['__opts'][$k] : $d; }
function update_option($k, $v, $a = null) { $GLOBALS['__opts'][$k] = $v; return true; }
function add_action($h, $cb, $p = 10, $a = 1) { $GLOBALS['__actions'][] = $h; return true; }
function current_user_can($c) { return true; }
function __($s, $d = null) { return $s; }
function _e($s, $d = null) { echo $s; }
function esc_html($s) { return htmlspecialchars((string) $s, ENT_QUOTES); }
function esc_html__($s, $d = null) { return esc_html($s); }
function esc_attr($s) { return esc_html($s); }
function esc_attr__($s, $d = null) { return esc_html($s); }
function esc_url($s) { return (string) $s; }
function admin_url($p = '') { return 'https://x.test/wp-admin/' . $p; }
function wp_nonce_field($a) {}
function human_time_diff($t) { return '1 uur'; }
function size_format($b, $d = 0) { return round($b / 1048576, $d) . ' MB'; }
class RankRepair {
    public $addons = [];
    private static $i;
    public static function get_instance() { return self::$i ??= new self(); }
    public function register_addon($slug, $a) { $this->addons[$slug] = $a; }
}
require __DIR__ . '/../../includes/class-rr-addon-base.php';
require __DIR__ . '/../../addons/disk-cleanup/class-addon-disk-cleanup.php';

$fail = 0;
function ok($cond, $msg) { global $fail; if (!$cond) { fwrite(STDERR, "FAIL: $msg\n"); $fail++; return; } echo "ok: $msg\n"; }

$addon = RankRepair::get_instance()->addons['disk-cleanup'] ?? null;
ok($addon instanceof RR_Addon_Disk_Cleanup, 'add-on meldt zich aan als disk-cleanup');
ok($addon->get_name() === 'Schijfruimte & backups', 'naam');
ok($addon->get_stats() === ['total' => 0, 'issues' => 0], 'dashboard toont "Actief"');
ok(in_array('rr_disk_daily_event', $GLOBALS['__actions'], true), 'nachtronde gekoppeld bij laden');
ok(in_array('admin_post_rr_disk_quota', $GLOBALS['__actions'], true), 'pakket-formulier gekoppeld');
ok(get_option('rr_disk_cleanup_enabled', '0') === '0', 'opruimen staat standaard uit');

ob_start(); $addon->render_page(); $h = ob_get_clean();
ok(strpos($h, 'rr-wrap') !== false && strpos($h, 'Schijfruimte &amp; backups') !== false, 'pagina met RankRepair-kop');
ok(strpos($h, '<h2>Schijfruimte en backups</h2>') === false, 'geen dubbele titel');
ok(strpos($h, 'Opruimen aanzetten') !== false, 'knop opruimen aanzetten');
ok(strpos($h, 'page=rankrepair') !== false, 'terug-link naar dashboard');

if ($fail) { fwrite(STDERR, "$fail FAILED\n"); exit(1); }
echo "ALL PASS\n";
