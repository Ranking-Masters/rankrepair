<?php
/**
 * Aanvalstests: echt opruimen in een nep-WordPress-map vol lastige gevallen.
 * Alles wat geen backup op een bekende plek is, moet blijven staan; niets buiten de map mag weg.
 * Run: php tests/disk-cleanup/test-rr-disk-adversarial.php
 */
$base = sys_get_temp_dir() . '/rr-disk-adv-' . getmypid();
$tmp  = $base . '/site';
$out  = $base . '/buiten';
@mkdir($tmp, 0777, true);
@mkdir($out, 0777, true);
define('ABSPATH', $tmp . '/');
define('MINUTE_IN_SECONDS', 60);

$GLOBALS['__opts'] = [];
function get_option($k, $d = false) { return array_key_exists($k, $GLOBALS['__opts']) ? $GLOBALS['__opts'][$k] : $d; }
function update_option($k, $v, $a = null) { $GLOBALS['__opts'][$k] = $v; return true; }
function delete_option($k) { unset($GLOBALS['__opts'][$k]); return true; }
function get_transient($k) { return false; }
function set_transient($k, $v, $t) { return true; }
function delete_transient($k) { return true; }

require __DIR__ . '/../../addons/disk-cleanup/class-rr-disk-cleanup.php';
require __DIR__ . '/fake-content.inc.php';

$fail = 0;
function ok($cond, $msg) { global $fail; if (!$cond) { fwrite(STDERR, "FAIL: $msg\n"); $fail++; return; } echo "ok: $msg\n"; }
function mk(string $abs, int $age_days) { @mkdir(dirname($abs), 0777, true); file_put_contents($abs, rr_fake_content($abs, 1)); touch($abs, time() - $age_days * 86400); return $abs; }
$D = 86400;

// ── Wat WEG mag (oud, op een bekende plek) ──
$weg = [
    mk("$tmp/wp-content/updraft/backup_2026-01-01-db.gz", 60),
    mk("$tmp/wp-content/ai1wm-backups/site.wpress", 60),
    mk("$tmp/wp-content/backups-dup-lite/pkg.zip", 60),
    mk("$tmp/wp-content/wpvivid_backup/x.zip", 60),
    mk("$tmp/wp-content/uploads/backwpup-ab12-backups/b.tar.gz", 60),
    mk("$tmp/dump.sql", 60),
    mk("$tmp/wp-content/dump.sql.gz", 60),
    mk("$tmp/claude-backups/a/b/c.tgz", 60),
];

// ── Wat MOET blijven ──
$blijf = [
    'wp-config'            => mk("$tmp/wp-config.php", 900),
    'htaccess'             => mk("$tmp/.htaccess", 900),
    'updraft index'        => mk("$tmp/wp-content/updraft/index.html", 900),
    'updraft htaccess'     => mk("$tmp/wp-content/updraft/.htaccess", 900),
    'updraft log'          => mk("$tmp/wp-content/updraft/log.abc.txt", 900),
    'updraft submap'       => mk("$tmp/wp-content/updraft/sub/backup_x-db.gz", 900),
    'UPDRAFT hoofdletters' => mk("$tmp/wp-content/UPDRAFT/backup_x-db.gz", 900),
    'sql in plugin'        => mk("$tmp/wp-content/plugins/shop/install.sql", 900),
    'sql in uploads'       => mk("$tmp/wp-content/uploads/2020/01/data.sql", 900),
    'sql in thema'         => mk("$tmp/wp-content/themes/t/demo.sql", 900),
    'wpress in uploads'    => mk("$tmp/wp-content/uploads/site.wpress", 900),
    'zip in wp-content'    => mk("$tmp/wp-content/archief.zip", 900),
    'ai1wm htaccess'       => mk("$tmp/wp-content/ai1wm-backups/.htaccess", 900),
    'ai1wm index'          => mk("$tmp/wp-content/ai1wm-backups/index.php", 900),
    'dup installer'        => mk("$tmp/wp-content/backups-dup-lite/installer.php", 900),
    'backwpup verkeerd'    => mk("$tmp/wp-content/uploads/backwpup-ab12-logs/log.html", 900),
    'punt-punt'            => mk("$tmp/oud..sql", 900),
    'nieuwe dump'          => mk("$tmp/vers.sql", 3),
    'precies 14 dagen'     => mk("$tmp/veertien.sql", 14),
    'datum in toekomst'    => mk("$tmp/toekomst.sql", -30),
    'claude-backups-lijkend' => mk("$tmp/wp-content/uploads/claude-backups/x.sql", 900),
    'claudebackups zonder streep' => mk("$tmp/claudebackups/x.sql", 900),
    'claude-backups .htaccess' => mk("$tmp/claude-backups/.htaccess", 900),
    'claude-backups index.php' => mk("$tmp/wp-content/claude-backups/index.php", 900),
    'claude-backups sub index' => mk("$tmp/claude-backups/a/index.html", 900),
];
// mtime 0 (onbekend): nooit weg.
$nul = mk("$tmp/nuldatum.sql", 0); touch($nul, 0);
$blijf['mtime 0'] = $nul;

// ── Buiten de site (moet ALTIJD blijven) ──
$buiten_bestand = mk("$out/geheim.sql", 900);
$buiten_map     = mk("$out/map/backup_x-db.gz", 900);
mk("$out/leeg/.keep", 900); unlink("$out/leeg/.keep"); // lege map buiten
// Symlinks die naar buiten wijzen:
@symlink($buiten_bestand, "$tmp/link-naar-buiten.sql");                    // bestand-link met backupnaam
@symlink("$out/map", "$tmp/claude-backups/link-map");                      // map-link in de diepe claude-backups
@symlink("$out/leeg", "$tmp/claude-backups/link-leeg");                    // link naar lege map buiten
@symlink("$out/map", "$tmp/wp-content/wpvivid_backup_link");               // irrelevant, geen zoekmap
@mkdir("$tmp/wp-content/uploads", 0777, true);
@symlink("$out/map", "$tmp/wp-content/uploads/backwpup-zz-backups");        // backwpup-map is een link
@symlink($buiten_bestand, "$tmp/wp-content/updraft/backup_link-db.gz");     // link met updraft-naam

// Opruimen aan, 15 dagen geleden aangezet, alles al lang gezien: het ruimste geval.
$GLOBALS['__opts']['rr_disk_cleanup_enabled'] = '1';
$GLOBALS['__opts']['rr_disk_cleanup_since']   = time() - 15 * $D;
$seen = [];
foreach (RR_Disk_Cleanup::scan_files() as $f) $seen[RR_Disk_Cleanup::seen_key($f['path'], (int) $f['mtime'])] = time() - 900 * $D;
$GLOBALS['__opts']['rr_disk_seen'] = $seen;
// "Bewaren" op één oude backup: die mag nooit weg.
$bewaard = mk("$tmp/wp-content/updraft/backup_BELANGRIJK-db.gz", 400);
$GLOBALS['__opts']['rr_disk_seen'][RR_Disk_Cleanup::seen_key('wp-content/updraft/backup_BELANGRIJK-db.gz', filemtime($bewaard))] = time() - 900 * $D;
$GLOBALS['__opts']['rr_disk_keep'] = ['wp-content/updraft/backup_BELANGRIJK-db.gz' => time()];

$r = RR_Disk_Cleanup::cleanup();
ok(file_exists($bewaard), 'bewaarde backup (400 dagen oud) blijft staan');

$gemist = array_filter($weg, 'file_exists');
ok(!$gemist, 'alle 8 oude backups op bekende plekken weg' . ($gemist ? ': ' . implode(', ', $gemist) : ''));
ok($r['count'] === 8, 'precies 8 verwijderd (kreeg ' . $r['count'] . ')');
foreach ($blijf as $naam => $abs) ok(file_exists($abs), "blijft: $naam");
ok(file_exists($buiten_bestand), 'buiten: bestand achter symlink blijft');
ok(file_exists($buiten_map), 'buiten: bestand in gelinkte map blijft');
ok(is_dir("$out/leeg"), 'buiten: lege map achter symlink blijft');
ok(is_link("$tmp/claude-backups/link-map") && is_link("$tmp/link-naar-buiten.sql"), 'de symlinks zelf blijven ook staan');
ok(is_dir("$tmp/claude-backups") && is_dir("$tmp/claude-backups/a"), 'claude-backups-mappen met een beveiligingsbestand blijven');

foreach ($r['items'] as $it) {
    ok(RR_Disk_Cleanup::match_rule($it['path']) !== null && strpos($it['path'], '..') === false, 'verwijderd pad past op een regel: ' . $it['path']);
}

// Teruggezette backup met dezelfde naam én oude datum, na een verwijdering: niet meteen weg.
mk("$tmp/wp-content/updraft/backup_2026-01-01-db.gz", 70);
$r = RR_Disk_Cleanup::cleanup();
ok($r['count'] === 0 && file_exists("$tmp/wp-content/updraft/backup_2026-01-01-db.gz"), 'zelfde naam opnieuw neergezet (andere datum): begint opnieuw, niet weg');

// Klok: vorige ronde 10 dagen geleden (site stil / klok verzet): deze ronde niets weg.
$GLOBALS['__opts']['rr_disk_seen'] = [RR_Disk_Cleanup::seen_key('wp-content/updraft/backup_2026-01-01-db.gz', filemtime("$tmp/wp-content/updraft/backup_2026-01-01-db.gz")) => time() - 900 * $D];
$GLOBALS['__opts']['rr_disk_last_cleanup_run'] = time() - 10 * $D;
$r = RR_Disk_Cleanup::cleanup();
ok($r['count'] === 0 && ($r['skipped'] ?? '') === 'clock' && file_exists("$tmp/wp-content/updraft/backup_2026-01-01-db.gz"), 'klok: lang stil geweest = deze ronde niets weg');
ok(abs((int) $GLOBALS['__opts']['rr_disk_cleanup_since'] - time()) < 5, 'klok: de 14 dagen beginnen opnieuw');
$r = RR_Disk_Cleanup::cleanup();
ok($r['count'] === 0 && empty($r['skipped']) && file_exists("$tmp/wp-content/updraft/backup_2026-01-01-db.gz"), 'klok blijft verzet: ronde daarna ook niets weg (nieuwe 14 dagen)');
$GLOBALS['__opts']['rr_disk_cleanup_since'] = time() - 15 * $D;
$r = RR_Disk_Cleanup::cleanup();
ok($r['count'] === 1, 'klok: na de nieuwe 14 dagen gaat het weer gewoon');

// Multisite: een subsite doet niets.
function is_multisite() { return $GLOBALS['__ms'] ?? false; }
function is_main_site() { return $GLOBALS['__main'] ?? true; }
mk("$tmp/wp-content/updraft/backup_ms-db.gz", 60);
$GLOBALS['__ms'] = true; $GLOBALS['__main'] = false;
ok(!RR_Disk_Cleanup::cleanup_enabled() && RR_Disk_Cleanup::run() === [], 'multisite subsite: opruimen uit, run doet niets');
ok(file_exists("$tmp/wp-content/updraft/backup_ms-db.gz"), 'multisite subsite: niets verwijderd');
$GLOBALS['__ms'] = false;

// ── Inhoudscontrole: naam klopt, inhoud niet → blijft staan ──
function mkraw(string $abs, string $inhoud, int $age_days) { @mkdir(dirname($abs), 0777, true); file_put_contents($abs, $inhoud); touch($abs, time() - $age_days * 86400); return $abs; }
$nep = [
    'zip met tekst'             => mkraw("$tmp/wp-content/wpvivid_backup/nep.zip", 'gewoon tekst', 60),
    'gz is eigenlijk php'       => mkraw("$tmp/wp-content/updraft/backup_nep-db.gz", "<?php echo 1;", 60),
    'sql met php erin'          => mkraw("$tmp/nep.sql", "-- dump\n<?php system('x');", 60),
    'sql is binair'             => mkraw("$tmp/wp-content/binair.sql", "\x00\x01\x02CREATE", 60),
    'sql is html'               => mkraw("$tmp/pagina.sql", "<html><body>hoi</body></html>", 60),
    'lege sql'                  => mkraw("$tmp/leeg.sql", '', 60),
    'wpress is zip'             => mkraw("$tmp/wp-content/ai1wm-backups/nep.wpress", "PK\x03\x04xxxxxxxx", 60),
    'tar.gz is zip'             => mkraw("$tmp/wp-content/uploads/backwpup-ab12-backups/nep.tar.gz", "PK\x03\x04xxx", 60),
    'updraft versleuteld'       => mkraw("$tmp/wp-content/updraft/backup_x-db.gz.crypt", random_bytes(64), 60),
    'updraft zonder extensie'   => mkraw("$tmp/wp-content/updraft/backup_x-db", "\x1f\x8bxxxx", 60),
    'nul-bytes (sparse)'        => mkraw("$tmp/wp-content/backups-dup-lite/nul.zip", str_repeat("\0", 600), 60),
];
$echt = [
    'echte gzip'                => mkraw("$tmp/wp-content/updraft/backup_echt-db.gz", gzencode('CREATE TABLE x (id int);'), 60),
    'sql met BOM'               => mkraw("$tmp/bom.sql", "\xEF\xBB\xBF/*!40101 SET NAMES utf8 */;", 60),
    'sql CREATE'                => mkraw("$tmp/wp-content/create.sql", "\n\n  create table wp_x (id int);", 60),
    'claude-backups php-kopie'  => mkraw("$tmp/claude-backups/kopie/functions.php", "<?php // kopie", 60),
];
$seen = (array) $GLOBALS['__opts']['rr_disk_seen'];
foreach (array_merge($nep, $echt) as $abs) $seen[RR_Disk_Cleanup::seen_key(substr($abs, strlen($tmp) + 1), filemtime($abs))] = time() - 900 * $D;
$GLOBALS['__opts']['rr_disk_seen'] = $seen;
$GLOBALS['__opts']['rr_disk_last_cleanup_run'] = time() - 3600;
$r = RR_Disk_Cleanup::cleanup();
foreach ($nep as $naam => $abs) ok(file_exists($abs), "inhoud: blijft staan: $naam");
foreach ($echt as $naam => $abs) ok(!file_exists($abs), "inhoud: echte backup wel weg: $naam");
$fb = new ReflectionMethod('RR_Disk_Cleanup', 'find_backups'); $fb->setAccessible(true);
$rij = null;
foreach ($fb->invoke(null, time()) as $it) if ($it['path'] === 'wp-content/wpvivid_backup/nep.zip') $rij = $it;
ok($rij !== null && $rij['content_ok'] === false && $rij['due'] === false, 'inhoud: in het overzicht staat hij als "geen backup", niet als "gaat weg"');

// Inhoud wordt vlak vóór het verwijderen nog eens gelezen (niet alleen bij het scannen).
ok(RR_Disk_Cleanup::content_ok('wp-content/x.sql', 'sql-dump', "-- dump") && !RR_Disk_Cleanup::content_ok('wp-content/x.sql', 'sql-dump', "<?php"), 'content_ok: sql');
ok(!RR_Disk_Cleanup::content_ok('wp-content/updraft/backup_x.crypt', 'updraftplus', random_bytes(32)), 'content_ok: onbekend formaat = blijft');
ok(RR_Disk_Cleanup::content_ok('claude-backups/a.txt', 'claude-backups', ''), 'content_ok: eigen claude-backups-map uitgezonderd');

// Uit-schakelaar in wp-config: niets.
mk("$tmp/wp-content/updraft/backup_2-db.gz", 60);
define('RR_DISK_DISABLE', true);
$r = RR_Disk_Cleanup::cleanup();
ok($r['count'] === 0 && file_exists("$tmp/wp-content/updraft/backup_2-db.gz"), 'RR_DISK_DISABLE: niets verwijderd');
ok(RR_Disk_Cleanup::run() === [], 'RR_DISK_DISABLE: run doet niets');

exec('rm -rf ' . escapeshellarg($base));
if ($fail) { fwrite(STDERR, "$fail FAILED\n"); exit(1); }
echo "ALL PASS\n";
