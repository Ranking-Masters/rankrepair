<?php
/**
 * Tests voor RR_Disk_Cleanup: regels, indeling en echt opruimen in een tijdelijke map.
 * Run: php tests/disk-cleanup/test-rr-disk-cleanup.php
 */
$tmp = sys_get_temp_dir() . '/rr-disk-test-' . getmypid();
@mkdir($tmp, 0777, true);
define('ABSPATH', $tmp . '/');
define('MINUTE_IN_SECONDS', 60);

// Minimale WordPress-stubs.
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
function ok($cond, $msg) {
    global $fail;
    if (!$cond) { fwrite(STDERR, "FAIL: $msg\n"); $fail++; return; }
    echo "ok: $msg\n";
}

// ---------------------------------------------------------------------------
// match_rule: wat wel en niet
// ---------------------------------------------------------------------------
$yes = [
    'wp-content/updraft/backup_2025-11-21-1355_Sab_169b-db.gz' => 'updraftplus',
    'wp-content/updraft/backup_2025-11-21-1355_Sab_169b-uploads.zip' => 'updraftplus',
    'wp-content/ai1wm-backups/site-20250101.wpress' => 'all-in-one',
    'wp-content/backups-dup-lite/x_archive.zip' => 'duplicator',
    'wp-content/wpvivid_backup/a.zip' => 'wpvivid',
    'wp-content/uploads/backwpup-abc123-backups/b.tar.gz' => 'backwpup',
    'wp-content/dump-2025-10-09-1760012102.sql.gz' => 'sql-dump',
    'database.sql' => 'sql-dump',
    'claude-backups/volledig/wp-config.php' => 'claude-backups',
];
foreach ($yes as $p => $r) ok(RR_Disk_Cleanup::match_rule($p) === $r, "regel $r: $p");

$no = [
    'wp-content/updraft/index.html',
    'wp-content/updraft/.htaccess',
    'wp-content/ai1wm-backups/index.php',
    'wp-content/ai1wm-backups/web.config',
    'wp-content/uploads/2024/05/foto.jpg',
    'wp-content/uploads/export.sql',              // dieper dan wp-content: niet
    'wp-content/plugins/x/install.sql',
    'wp-content/.dumps/2025-06-06--15-40-57.sql.gz', // onbekende herkomst: niet
    'wp-config.php',
    'wp-content/updraft/../wp-config.php',
    'wp-content/mysql.sql.bak',
    'backups/pre-sendcloud/db.sql',               // generieke map: niet
    'wp-content/kinsta-backup.zip',
];
foreach ($no as $p) ok(RR_Disk_Cleanup::match_rule($p) === null, "niet aankomen: $p");

// ---------------------------------------------------------------------------
// classify + summarize
// ---------------------------------------------------------------------------
$now = 1796000000;
$day = 86400;
$c = RR_Disk_Cleanup::classify([
    ['path' => 'wp-content/updraft/backup_a-db.gz', 'bytes' => 100, 'mtime' => $now - 20 * $day],
    ['path' => 'wp-content/updraft/backup_b-db.gz', 'bytes' => 300, 'mtime' => $now - 3 * $day],
    ['path' => 'wp-content/updraft/backup_c-db.gz', 'bytes' => 50,  'mtime' => $now - 14 * $day],     // precies 14 dagen: blijft
    ['path' => 'wp-content/updraft/backup_d-db.gz', 'bytes' => 999, 'mtime' => $now - 99 * $day, 'link' => true],
    ['path' => 'wp-content/uploads/foto.jpg',       'bytes' => 5000,'mtime' => $now - 99 * $day],
], $now);
ok(count($c) === 3, 'classify: 3 backups (symlink en foto niet)');
ok($c[0]['bytes'] === 300 && $c[0]['due'] === false, 'grootste eerst; 3 dagen oud = blijft');
ok($c[1]['bytes'] === 100 && $c[1]['due'] === true && $c[1]['age_days'] === 20, '20 dagen oud = mag weg');
ok($c[2]['due'] === false, 'precies 14 dagen = blijft');
$s = RR_Disk_Cleanup::summarize($c, 2);
ok($s['count'] === 3 && $s['bytes'] === 450, 'summarize: totaal');
ok($s['due_count'] === 1 && $s['due_bytes'] === 100, 'summarize: weg te halen');
ok(count($s['items']) === 2, 'summarize: lijst ingekort');

// ---------------------------------------------------------------------------
// is_backup_table
// ---------------------------------------------------------------------------
ok(RR_Disk_Cleanup::is_backup_table('wp_postmeta_backup_mtw_orders'), 'tabel: postmeta_backup');
ok(RR_Disk_Cleanup::is_backup_table('wp_options_old'), 'tabel: _old');
ok(RR_Disk_Cleanup::is_backup_table('wp_posts_copy'), 'tabel: _copy');
ok(!RR_Disk_Cleanup::is_backup_table('wp_postmeta'), 'tabel: postmeta niet');
ok(!RR_Disk_Cleanup::is_backup_table('wp_wc_orders'), 'tabel: wc_orders niet');
ok(!RR_Disk_Cleanup::is_backup_table('wp_oldposts'), 'tabel: oldposts niet');

// ---------------------------------------------------------------------------
// Echt opruimen in een tijdelijke map
// ---------------------------------------------------------------------------
function mk($rel, $age_days, $bytes = 10) {
    $f = ABSPATH . $rel;
    @mkdir(dirname($f), 0777, true);
    file_put_contents($f, rr_fake_content($rel, $bytes));
    touch($f, time() - $age_days * 86400);
    return $f;
}
$old_up   = mk('wp-content/updraft/backup_old-db.gz', 30, 1000);
$new_up   = mk('wp-content/updraft/backup_new-db.gz', 2, 1000);
$up_index = mk('wp-content/updraft/index.html', 300);
$photo    = mk('wp-content/uploads/2020/01/foto.jpg', 900);
$dumps    = mk('wp-content/.dumps/x.sql.gz', 900);
$loose    = mk('wp-content/dump-2025.sql.gz', 60, 500);
$claude   = mk('claude-backups/volledig/sub/a.sql', 40);
$bwp      = mk('wp-content/uploads/backwpup-abc-backups/b.zip', 40);
$config   = mk('wp-config.php', 900);
// Symlink naar een bestand buiten de map: nooit volgen.
$outside = sys_get_temp_dir() . '/rr-disk-outside-' . getmypid() . '.sql';
file_put_contents($outside, 'geheim');
@symlink($outside, ABSPATH . 'link.sql');

// Uit = proefrun: niets weg.
$GLOBALS['__opts']['rr_disk_cleanup_enabled'] = '0';
$r = RR_Disk_Cleanup::cleanup();
ok($r['count'] === 0 && file_exists($old_up), 'uit: niets verwijderd');
$files = RR_Disk_Cleanup::scan_files();
$cls = RR_Disk_Cleanup::classify($files, time());
$due = array_column(array_filter($cls, fn($b) => $b['due']), 'path');
sort($due);
ok($due === ['claude-backups/volledig/sub/a.sql', 'wp-content/dump-2025.sql.gz', 'wp-content/updraft/backup_old-db.gz', 'wp-content/uploads/backwpup-abc-backups/b.zip'], 'proefrun toont precies de 4 oude backups');

// Net aangezet: de eerste 14 dagen gaat er niets weg, ook geen oude backups.
$GLOBALS['__opts']['rr_disk_cleanup_enabled'] = '1';
$r = RR_Disk_Cleanup::cleanup();
ok($r['count'] === 0 && file_exists($old_up) && file_exists($claude), 'net aangezet: niets verwijderd');
ok(abs((int) $GLOBALS['__opts']['rr_disk_cleanup_since'] - time()) < 5, 'aanzet-moment vastgelegd (ook zonder knop, bv. WP-CLI)');
ok(count($GLOBALS['__opts']['rr_disk_seen'] ?? []) === 5, 'de 5 backups zijn onthouden (geen gewone bestanden, geen symlink)');

// 15 dagen later (aanzetten en eerste keer gezien liggen 15 dagen terug): alleen de oude backups weg.
$GLOBALS['__opts']['rr_disk_cleanup_since'] = time() - 15 * 86400;
foreach ($GLOBALS['__opts']['rr_disk_seen'] as $k => $v) $GLOBALS['__opts']['rr_disk_seen'][$k] = time() - 15 * 86400;
unset($GLOBALS['__opts']['rr_disk_last_cleanup_run']); // de "15 dagen" zijn nagebootst, niet echt stil geweest
// Een teruggezette backup met een oude datum die we nu pas zien: blijft.
$restored = mk('wp-content/updraft/backup_restored-db.gz', 90, 1000);
$r = RR_Disk_Cleanup::cleanup();
ok($r['count'] === 4, 'na 15 dagen: 4 verwijderd');
ok(file_exists($restored), 'net opgedoken backup met oude datum blijft (eerste keer gezien = nu)');

ok(!file_exists($old_up) && !file_exists($loose) && !file_exists($claude) && !file_exists($bwp), 'oude backups weg');
ok(file_exists($new_up), 'nieuwe backup blijft');
ok(file_exists($up_index) && file_exists($photo) && file_exists($dumps) && file_exists($config), 'gewone bestanden blijven');
ok(file_exists($outside), 'bestand achter symlink blijft');
ok(!is_dir(ABSPATH . 'claude-backups'), 'lege claude-backups-map opgeruimd');
ok(($GLOBALS['__opts']['rr_disk_last_cleanup']['count'] ?? 0) === 4, 'laatste ronde bewaard');

// Volgende ronde: verwijderde backups vallen uit het geheugen, de teruggezette houdt zijn datum.
$kr = RR_Disk_Cleanup::seen_key('wp-content/updraft/backup_restored-db.gz', filemtime($restored));
$seen_before = $GLOBALS['__opts']['rr_disk_seen'][$kr];
RR_Disk_Cleanup::cleanup();
ok(!preg_grep('#^wp-content/updraft/backup_old-db\.gz\|#', array_keys($GLOBALS['__opts']['rr_disk_seen'])), 'verwijderde backup niet meer onthouden');
ok($GLOBALS['__opts']['rr_disk_seen'][$kr] === $seen_before, 'bekende backup houdt zijn eerste-keer-gezien');
ok(file_exists($restored), 'teruggezette backup nog steeds niet weg');

// ---------------------------------------------------------------------------
// Eerste keer gezien en aanzet-moment (pure logica)
// ---------------------------------------------------------------------------
$now = 1765000000; $D = 86400;
$f = [['path' => 'wp-content/updraft/backup_a-db.gz', 'bytes' => 1, 'mtime' => $now - 60 * $D]];
$c = RR_Disk_Cleanup::classify($f, $now);
ok($c[0]['due'] === true, 'zonder bijhouden: 60 dagen oud = weg');
$c = RR_Disk_Cleanup::classify($f, $now, 14, []);
ok($c[0]['due'] === false && $c[0]['due_at'] === $now + 14 * $D + 1, 'nieuw gezien: blijft, mag weg over 14 dagen');
ok($c[0]['age_days'] === 60, 'leeftijd blijft de bestandsdatum');
$ka = RR_Disk_Cleanup::seen_key('wp-content/updraft/backup_a-db.gz', $now - 60 * $D);
$c = RR_Disk_Cleanup::classify($f, $now, 14, [$ka => $now - 20 * $D]);
ok($c[0]['due'] === true, '20 dagen geleden gezien: weg');
$c = RR_Disk_Cleanup::classify($f, $now, 14, ['wp-content/updraft/backup_a-db.gz|' . ($now - 61 * $D) => $now - 20 * $D]);
ok($c[0]['due'] === false, 'zelfde naam, andere bestandsdatum (vervangen): telt als nieuw');
$c = RR_Disk_Cleanup::classify($f, $now, 14, [$ka => $now - 20 * $D], $now - 3 * $D);
ok($c[0]['due'] === false && $c[0]['due_at'] === $now + 11 * $D + 1, '3 dagen geleden aangezet: nog 11 dagen');
$c = RR_Disk_Cleanup::classify([['path' => 'wp-content/updraft/backup_b-db.gz', 'bytes' => 1, 'mtime' => $now - 2 * $D]], $now, 14, [RR_Disk_Cleanup::seen_key('wp-content/updraft/backup_b-db.gz', $now - 2 * $D) => $now - 30 * $D]);
ok($c[0]['due'] === false, 'bestand zelf pas 2 dagen oud: blijft, ook al kennen we het pad langer');
$c = RR_Disk_Cleanup::classify($f, $now, 14, [$ka => $now - 14 * $D]);
ok($c[0]['due'] === false, 'precies 14 dagen: nog niet');

$s = RR_Disk_Cleanup::update_seen(['a' => 100, 'weg' => 50], ['a', 'b'], 999);
ok($s === ['a' => 100, 'b' => 999], 'update_seen: bekend houdt datum, nieuw krijgt nu, weg valt eruit');
$s = RR_Disk_Cleanup::update_seen(['a' => 1, 'b' => 2, 'c' => 3], ['a', 'b', 'c'], 999, 2);
ok(count($s) === 2 && isset($s['a'], $s['b']), 'update_seen: boven het maximum blijven de oudste (die zijn het eerst aan de beurt)');

// Bewaren
$c = RR_Disk_Cleanup::classify($f, $now, 14, null, 0, ['wp-content/updraft/backup_a-db.gz' => $now]);
ok($c[0]['kept'] === true && $c[0]['due'] === false, 'bewaard: 60 dagen oud maar niet weg');
$c = RR_Disk_Cleanup::classify($f, $now, 14, null, 0, ['wp-content/updraft/backup_ANDERS-db.gz' => $now]);
ok($c[0]['kept'] === false && $c[0]['due'] === true, 'bewaren van een ander bestand telt niet');
$k = RR_Disk_Cleanup::clean_keep(['wp-config.php' => 1, '/dump.sql' => 2, 'wp-content/uploads/x.jpg' => 3, 'claude-backups/.htaccess' => 4, 'wp-content/updraft/backup_a-db.gz' => 5]);
ok($k === ['dump.sql' => 2, 'wp-content/updraft/backup_a-db.gz' => 5], 'bewaarlijst houdt alleen echte backuppaden');
$big = []; for ($i = 0; $i < 600; $i++) $big["dump$i.sql"] = $i;
$k = RR_Disk_Cleanup::clean_keep($big);
ok(count($k) === 500 && isset($k['dump599.sql']) && !isset($k['dump0.sql']), 'bewaarlijst hooguit 500 (de laatste)');
$many = []; for ($i = 0; $i < 30; $i++) $many[] = ['path' => "x$i.sql", 'bytes' => 100 - $i, 'due' => false, 'kept' => $i === 29];
$sum = RR_Disk_Cleanup::summarize($many);
ok(count($sum['items']) === 26 && end($sum['items'])['path'] === 'x29.sql', 'bewaarde backup altijd zichtbaar, ook buiten de top 25');

// Status bijwerken na Bewaren
$GLOBALS['__opts']['rr_disk_status'] = ['backups' => ['due_count' => 2, 'due_bytes' => 300, 'items' => [
    ['path' => 'a.sql', 'bytes' => 100, 'due' => true, 'due_at' => 1],
    ['path' => 'b.sql', 'bytes' => 200, 'due' => true, 'due_at' => 1]]]];
RR_Disk_Cleanup::apply_keep_to_status('a.sql', true);
$st = $GLOBALS['__opts']['rr_disk_status']['backups'];
ok($st['items'][0]['kept'] === true && $st['items'][0]['due'] === false && $st['due_count'] === 1 && $st['due_bytes'] === 200, 'bewaren: telling meteen bijgewerkt');
RR_Disk_Cleanup::apply_keep_to_status('a.sql', false);
$st = $GLOBALS['__opts']['rr_disk_status']['backups'];
ok($st['items'][0]['kept'] === false && $st['items'][0]['due'] === true && $st['due_count'] === 2, 'niet meer bewaren: weer zoals het was');
unset($GLOBALS['__opts']['rr_disk_status']);

// Klokcontrole
ok(RR_Disk_Cleanup::clock_ok(0, $now), 'klok: eerste ronde is goed');
ok(RR_Disk_Cleanup::clock_ok($now - $D, $now), 'klok: gisteren is goed');
ok(RR_Disk_Cleanup::clock_ok($now - 3 * $D, $now), 'klok: 3 dagen is nog goed');
ok(!RR_Disk_Cleanup::clock_ok($now - 4 * $D, $now), 'klok: 4 dagen stil = overslaan');
ok(!RR_Disk_Cleanup::clock_ok($now + 2 * 3600, $now), 'klok terug = overslaan');

// Beveiligingsbestanden nooit
foreach (['claude-backups/.htaccess', 'wp-content/claude-backups/index.php', 'claude-backups/x/index.html', 'wp-content/updraft/.htaccess', 'claude-backups/web.config', 'wp-content/.dump.sql'] as $pp) {
    ok(RR_Disk_Cleanup::match_rule($pp) === null, "nooit: $pp");
}
ok(RR_Disk_Cleanup::match_rule("dump.sql\n") === null, 'regel: geen match met regeleinde achter de naam');

// ---------------------------------------------------------------------------
// Mail bij 50% van het pakket
// ---------------------------------------------------------------------------
$GB = 1073741824;
ok(RR_Disk_Cleanup::usage_pct(5 * $GB, '10') === 50.0, 'pct: 5 van 10 GB = 50');
ok(RR_Disk_Cleanup::usage_pct(5 * $GB, '') === null, 'pct: geen pakket = null');
ok(RR_Disk_Cleanup::usage_pct(5 * $GB, 'abc') === null, 'pct: onzin = null');
ok(RR_Disk_Cleanup::decide_alert(50.0, '') === 'send', 'precies 50% = mailen');
ok(RR_Disk_Cleanup::decide_alert(80.0, '2026-12-01T00:00:00Z') === 'none', 'al gemaild = niet nog eens');
ok(RR_Disk_Cleanup::decide_alert(47.0, '2026-12-01T00:00:00Z') === 'none', '45-50% na mail = niets (geen gestuiter)');
ok(RR_Disk_Cleanup::decide_alert(30.0, '2026-12-01T00:00:00Z') === 'rearm', 'onder 45% na mail = weer scherp');
ok(RR_Disk_Cleanup::decide_alert(null, '') === 'none', 'geen pakket = niets');
ok(RR_Disk_Cleanup::alert_recipients() === ['dev@rankingmasters.nl'], 'standaard naar dev@');

$status = ['total_bytes' => (int) (5.5 * $GB), 'files_bytes' => 4 * $GB, 'db_bytes' => (int) (1.5 * $GB),
    'backups' => ['count' => 2, 'bytes' => (int) (1.1 * $GB), 'due_bytes' => $GB],
    'backup_tables' => [['name' => 'wp_postmeta_backup_mtw_orders', 'bytes' => 444 * 1048576]],
    'cleanup' => ['enabled' => false]];
$m = RR_Disk_Cleanup::alert_message('https://sabe-verpakkingen.nl/', 10.0, 55.0, $status);
ok($m['subject'] === 'sabe-verpakkingen.nl: schijfruimte 55% van 10 GB', 'mail-onderwerp');
ok(strpos($m['body'], '5,5 GB van het pakket van 10 GB') !== false, 'mail: gebruik');
ok(strpos($m['body'], 'wp_postmeta_backup_mtw_orders (444 MB)') !== false, 'mail: backuptabel');
ok(strpos($m['body'], 'staat uit') !== false, 'mail: opruimstatus');

// Verdeling van de balk
$sp = RR_Disk_Cleanup::usage_split(2 * $GB, (int) (0.5 * $GB), '10');
ok($sp['site'] === 15.0 && $sp['backups'] === 5.0 && $sp['free'] === 80.0, 'balk: 15% site, 5% backups, 80% vrij');
ok($sp['free_bytes'] === 8 * $GB, 'balk: 8 GB vrij');
$sp = RR_Disk_Cleanup::usage_split(2 * $GB, (int) (0.5 * $GB), '');
ok($sp['site'] === 75.0 && $sp['backups'] === 25.0 && $sp['free'] === null, 'zonder pakket: 100% = site');
$sp = RR_Disk_Cleanup::usage_split(12 * $GB, 2 * $GB, '10');
ok($sp['free'] === 0.0 && abs($sp['site'] + $sp['backups'] - 100) < 0.2, 'boven het pakket: balk vol, niet breder');
$sp = RR_Disk_Cleanup::usage_split(1 * $GB, 5 * $GB, '10');
ok($sp['backup_bytes'] === $GB && $sp['site_bytes'] === 0, 'backups nooit groter dan het totaal');

$GLOBALS['__mails'] = [];
function wp_mail($to, $sub, $body) { $GLOBALS['__mails'][] = [$to, $sub]; return $GLOBALS['__mail_ok'] ?? true; }
function home_url() { return 'https://sabe-verpakkingen.nl'; }
$GLOBALS['__opts']['rr_disk_quota_gb'] = '10';
$GLOBALS['__mail_ok'] = false;
ok(RR_Disk_Cleanup::maybe_alert($status) === 'failed' && !isset($GLOBALS['__opts']['rr_disk_alerted_at']), 'mail mislukt: niets bewaard, volgende keer opnieuw');
$GLOBALS['__mail_ok'] = true;
ok(RR_Disk_Cleanup::maybe_alert($status) === 'sent', 'mail verstuurd');
ok(RR_Disk_Cleanup::maybe_alert($status) === 'none' && count($GLOBALS['__mails']) === 2, 'tweede meting: geen nieuwe mail');
ok(RR_Disk_Cleanup::maybe_alert(['total_bytes' => 2 * $GB]) === 'rearm' && !isset($GLOBALS['__opts']['rr_disk_alerted_at']), 'opgeruimd naar 20%: weer scherp');
unset($GLOBALS['__opts']['rr_disk_quota_gb']);
ok(RR_Disk_Cleanup::maybe_alert($status) === 'none', 'geen pakket ingevuld: geen mail');

// measure_files telt de map
$m = RR_Disk_Cleanup::measure_files();
ok($m['bytes'] > 0 && $m['partial'] === false, 'measure_files telt bestanden');

// Opruimen
exec('rm -rf ' . escapeshellarg($tmp));
@unlink($outside);

if ($fail) { fwrite(STDERR, "$fail FAILED\n"); exit(1); }
echo "ALL PASS\n";
