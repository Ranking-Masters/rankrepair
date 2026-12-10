<?php
/**
 * RankRepair — schijfruimte meten en oude backups opruimen (motor van de add-on
 * "Schijfruimte & backups", zie class-addon-disk-cleanup.php).
 *
 * Werking:
 *  1. Eén keer per dag (WP-cron) meten we hoeveel ruimte de site gebruikt:
 *     de WordPress-map (ABSPATH) + de database. Is de grootte van het pakket
 *     ingevuld, dan mailt de site zelf bij 50% naar dev@rankingmasters.nl
 *     (één keer; pas onder 45% weer). Ontvanger aanpassen: RR_DISK_ALERT_TO.
 *  2. We zoeken backupbestanden op een VASTE LIJST bekende plekken binnen de
 *     WordPress-map (UpdraftPlus, All-in-One WP Migration, Duplicator, WPvivid,
 *     BackWPup, losse sql-dumps, claude-backups). Alles daarbuiten raken we niet aan.
 *  3. Opruimen staat standaard UIT. Dan tonen we alleen wat er weg zou gaan
 *     (proefrun). Staat het aan, dan verwijderen we een backup pas 14 dagen na het
 *     LAATSTE van: de datum van het bestand, de eerste keer dat wij hem zagen, en het
 *     moment dat opruimen aan ging. Zo gaat er nooit iets weg dat we net pas kennen
 *     (bv. een teruggezette backup met een oude datum), en heb je na het aanzetten
 *     altijd 14 dagen om iets veilig te stellen.
 *
 * Wat we nooit doen:
 *  - backups van de host aanraken (Kinsta, Hostinger e.d.): die staan op een plek
 *    die niet op deze lijst staat (meestal niet eens op de schijf van de site);
 *  - symlinks volgen of iets buiten de WordPress-map verwijderen;
 *  - databasetabellen verwijderen (backuptabellen melden we alleen).
 *
 * Grens: op Kinsta mag PHP via de website alleen in public/ kijken (open_basedir).
 * Mappen naast public/ (bv. claude-backups/, .vscode-server/) ziet deze module dus
 * niet en telt ze ook niet mee in de meting.
 *
 * Uitzetten (alles, ook meten en mailen): define('RR_DISK_DISABLE', true) in wp-config.php.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class RR_Disk_Cleanup {

    const OPT_CLEANUP_ENABLED = 'rr_disk_cleanup_enabled'; // '0' (standaard) of '1'
    const OPT_STATUS          = 'rr_disk_status';          // laatste meting
    const OPT_LAST_CLEANUP    = 'rr_disk_last_cleanup';    // laatste opruimronde
    const OPT_QUOTA_GB        = 'rr_disk_quota_gb';        // grootte van het pakket in GB ('' = onbekend, geen mail)
    const OPT_ALERTED_AT      = 'rr_disk_alerted_at';      // wanneer de 50%-mail ging (leeg = nog niet)
    const OPT_SEEN            = 'rr_disk_seen';            // [pad => eerste keer gezien (timestamp)]
    const OPT_CLEANUP_SINCE   = 'rr_disk_cleanup_since';   // wanneer opruimen aan ging (timestamp)
    const OPT_LAST_RUN        = 'rr_disk_last_cleanup_run'; // vorige opruimronde (timestamp), voor de klokcontrole
    const OPT_KEEP            = 'rr_disk_keep';            // [pad => moment van "Bewaren"]: nooit verwijderen
    const MAX_KEEP            = 500;

    const ALERT_PCT      = 50;     // bij dit percentage van het pakket een mail
    const REARM_PCT      = 45;     // pas hieronder mag er later weer een mail komen
    const ALERT_TO       = 'dev@rankingmasters.nl';
    const CRON_HOOK           = 'rr_disk_daily_event';

    const MAX_AGE_DAYS   = 14;
    const WALK_BUDGET    = 20;     // seconden voor het tellen van de WordPress-map
    const MAX_ITEMS      = 25;     // zoveel bestanden tonen/versturen
    const MAX_DELETES    = 500;    // veiligheidsgrens per ronde
    const MAX_SEEN       = 5000;   // zoveel backups onthouden we (= maximum dat we per ronde bekijken)
    const MAX_SCAN       = 5000;   // zoveel bestanden bekijken we per ronde
    const MAX_GAP_DAYS   = 3;      // langer tussen twee rondes (of klok terug)? Dan deze ronde niets verwijderen

    /**
     * Bekende backupplekken, relatief aan de WordPress-map, met '/' als scheiding.
     * Alleen bestanden die hier exact op passen komen in aanmerking.
     */
    const RULES = [
        'updraftplus'     => '#^wp-content/updraft/backup_[^/]+$#D',
        'all-in-one'      => '#^wp-content/ai1wm-backups/[^/]+\.wpress$#iD',
        'duplicator'      => '#^wp-content/backups-dup-(lite|pro)/[^/]+\.(zip|daf|sql)$#iD',
        'wpvivid'         => '#^wp-content/wpvivid_backup/[^/]+\.zip$#iD',
        'backwpup'        => '#^wp-content/uploads/backwpup-[^/]+-backups/[^/]+\.(zip|tar|tar\.gz|tgz|tar\.bz2)$#iD',
        'sql-dump'        => '#^(wp-content/)?[^/]+\.(sql|sql\.gz|sql\.zip)$#iD',
        'claude-backups'  => '#^(wp-content/)?claude-backups/.+$#D',
    ];

    /** Mappen (relatief) waar we zoeken; 'deep' = ook submappen. */
    const SEARCH_DIRS = [
        ''                          => false,
        'wp-content'                => false,
        'wp-content/updraft'        => false,
        'wp-content/ai1wm-backups'  => false,
        'wp-content/backups-dup-lite' => false,
        'wp-content/backups-dup-pro'  => false,
        'wp-content/wpvivid_backup' => false,
        'claude-backups'            => true,
        'wp-content/claude-backups' => true,
    ];

    // ── Opstarten ────────────────────────────────────────────────────────────

    public static function disabled(): bool {
        return defined( 'RR_DISK_DISABLE' ) && RR_DISK_DISABLE;
    }

    /**
     * Multisite: alle subsites delen dezelfde bestanden. Alleen de hoofdsite mag meten en
     * opruimen, anders kan een beheerder van een subsite backups van het hele netwerk wissen.
     */
    public static function site_allowed(): bool {
        if ( ! function_exists( 'is_multisite' ) || ! is_multisite() ) {
            return true;
        }
        $main_site    = function_exists( 'is_main_site' ) ? is_main_site() : false;
        $main_network = function_exists( 'is_main_network' ) ? is_main_network() : true;
        return $main_site && $main_network;
    }

    /** Recht om de instellingen te wijzigen (op multisite: netwerkbeheerder). */
    private static function can_manage(): bool {
        if ( function_exists( 'is_multisite' ) && is_multisite() ) {
            return current_user_can( 'manage_network_options' );
        }
        return current_user_can( 'manage_options' );
    }

    public static function cleanup_enabled(): bool {
        return ! self::disabled() && self::site_allowed() && get_option( self::OPT_CLEANUP_ENABLED, '0' ) === '1';
    }

    /** Wordt aangeroepen door de add-on zodra die geladen is (dus alleen als hij aan staat). */
    public static function boot(): void {
        add_action( self::CRON_HOOK, [ __CLASS__, 'run' ] );
        add_action( 'admin_post_rr_disk_toggle', [ __CLASS__, 'handle_toggle' ] );
        add_action( 'admin_post_rr_disk_run_now', [ __CLASS__, 'handle_run_now' ] );
        add_action( 'admin_post_rr_disk_quota', [ __CLASS__, 'handle_quota' ] );
        add_action( 'admin_post_rr_disk_keep', [ __CLASS__, 'handle_keep' ] );
        if ( self::disabled() || ! self::site_allowed() ) {
            return;
        }
        add_action( 'init', [ __CLASS__, 'schedule' ] );
    }

    public static function schedule(): void {
        if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
            // 's Nachts (03:00 UTC + willekeurig kwartier) zodat niet alle sites tegelijk draaien.
            $next = strtotime( 'tomorrow 03:00 UTC' ) + wp_rand( 0, 900 );
            wp_schedule_event( $next, 'daily', self::CRON_HOOK );
        }
    }

    public static function unschedule(): void {
        wp_clear_scheduled_hook( self::CRON_HOOK );
    }

    // ── Pure logica (getest zonder WordPress) ────────────────────────────────

    /** Welke regel past op dit relatieve pad? null = geen backupplek, niet aankomen. */
    public static function match_rule( string $rel ): ?string {
        $rel = ltrim( str_replace( '\\', '/', $rel ), '/' );
        if ( $rel === '' || strpos( $rel, '..' ) !== false ) {
            return null;
        }
        // Beveiligings- en indexbestanden nooit, ook niet in een backupmap: die houden de
        // backups ernaast onbereikbaar via de browser (.htaccess "deny from all", index.php).
        $base = basename( $rel );
        if ( $base[0] === '.' || preg_match( '#^(index\.(php|html?)|web\.config)$#iD', $base ) ) {
            return null;
        }
        foreach ( self::RULES as $name => $re ) {
            if ( preg_match( $re, $rel ) ) {
                return $name;
            }
        }
        return null;
    }

    /**
     * Tweede, onafhankelijke controle: is de inhoud echt wat de naam zegt?
     * Een .zip moet met een zip-handtekening beginnen, een .gz met gzip, een .sql met
     * SQL-tekst, enzovoort. Past het niet (of kennen we het formaat niet, zoals versleutelde
     * UpdraftPlus-bestanden), dan blijft het bestand staan. Alleen de eigen map
     * claude-backups/ is uitgezonderd: daar staan kopieën van sitebestanden, en die map
     * bestaat alleen voor onze eigen backups.
     * $head = de eerste bytes van het bestand (minstens 512).
     */
    public static function content_ok( string $rel, string $rule, string $head ): bool {
        if ( $rule === 'claude-backups' ) {
            return true;
        }
        $want = self::expected_kind( $rel );
        return $want !== null && self::content_kind( $head, $want );
    }

    /** Welk formaat verwachten we op grond van de bestandsnaam? null = onbekend, niet aankomen. */
    public static function expected_kind( string $rel ): ?string {
        $b = strtolower( basename( str_replace( '\\', '/', $rel ) ) );
        $map = [
            '.tar.gz' => 'gzip', '.tar.bz2' => 'bzip2', '.sql.gz' => 'gzip', '.sql.zip' => 'zip',
            '.tgz' => 'gzip', '.gz' => 'gzip', '.zip' => 'zip', '.tar' => 'tar', '.sql' => 'sql',
            '.wpress' => 'wpress', '.daf' => 'daf',
        ];
        foreach ( $map as $ext => $kind ) {
            if ( substr( $b, -strlen( $ext ) ) === $ext ) {
                return $kind;
            }
        }
        return null;
    }

    /** Klopt de handtekening aan het begin van het bestand met het verwachte formaat? */
    public static function content_kind( string $head, string $want ): bool {
        switch ( $want ) {
            case 'zip':
                return strncmp( $head, "PK\x03\x04", 4 ) === 0 || strncmp( $head, "PK\x05\x06", 4 ) === 0;
            case 'gzip':
                return strncmp( $head, "\x1f\x8b", 2 ) === 0;
            case 'bzip2':
                return strncmp( $head, 'BZh', 3 ) === 0;
            case 'tar':
                return substr( $head, 257, 5 ) === 'ustar';
            case 'daf':
                return strncmp( $head, '<A>', 3 ) === 0;
            case 'wpress':
                // Eerste blok: bestandsnaam (255 bytes, aangevuld met NUL), daarna grootte in cijfers.
                return strlen( $head ) >= 269
                    && (bool) preg_match( '#^[\x20-\x7e]{1,254}\x00+$#D', substr( $head, 0, 255 ) )
                    && (bool) preg_match( '#^[0-9]{1,14}\x00*$#D', substr( $head, 255, 14 ) );
            case 'sql':
                if ( $head === '' || strpos( $head, "\x00" ) !== false || stripos( $head, '<?php' ) !== false ) {
                    return false;
                }
                $t = ltrim( preg_replace( '#^\xEF\xBB\xBF#', '', $head ) );
                return (bool) preg_match( '#^(--|/\*|\#|(CREATE|INSERT|DROP|SET|LOCK|USE|START\s+TRANSACTION)\b)#i', $t );
        }
        return false;
    }

    /** De eerste 512 bytes van een bestand ('' als dat niet lukt). */
    public static function read_head( string $abs ): string {
        $h = @fopen( $abs, 'rb' );
        if ( ! $h ) {
            return '';
        }
        $head = (string) @fread( $h, 512 );
        fclose( $h );
        return $head;
    }

    /**
     * Uit een lijst gevonden bestanden de backups halen.
     * $files: [ ['path' => rel, 'bytes' => int, 'mtime' => int, 'link' => bool], ... ]
     * $seen:  [ pad => eerste keer gezien ] of null (dan telt alleen de bestandsdatum).
     *         Een backup die niet in $seen staat, zien we nu voor het eerst.
     * $not_before: de klok begint nooit vóór dit moment (bv. wanneer opruimen aan ging).
     * Geeft alle backups terug met 'rule', 'age_days' (volgens bestandsdatum), 'due' (mag weg)
     * en 'due_at' (vanaf wanneer hij weg mag).
     */
    public static function classify( array $files, int $now, int $max_age_days = self::MAX_AGE_DAYS, ?array $seen = null, int $not_before = 0, array $keep = [] ): array {
        $out = [];
        foreach ( $files as $f ) {
            if ( ! empty( $f['link'] ) || ! isset( $f['path'] ) ) {
                continue;
            }
            $rule = self::match_rule( (string) $f['path'] );
            if ( $rule === null ) {
                continue;
            }
            $mtime = (int) ( $f['mtime'] ?? 0 );
            $age   = $mtime > 0 ? (int) floor( ( $now - $mtime ) / 86400 ) : 0;
            $start = $mtime;
            if ( $seen !== null ) {
                $start = max( $start, (int) ( $seen[ self::seen_key( (string) $f['path'], $mtime ) ] ?? $now ) );
            }
            $start = max( $start, $not_before );
            $kept  = isset( $keep[ (string) $f['path'] ] );
            $out[] = [
                'path'     => (string) $f['path'],
                'bytes'    => (int) ( $f['bytes'] ?? 0 ),
                'rule'     => $rule,
                'age_days' => max( 0, $age ),
                'kept'     => $kept,
                'due'      => ! $kept && $mtime > 0 && $now - $start > $max_age_days * 86400,
                'due_at'   => $mtime > 0 ? $start + $max_age_days * 86400 + 1 : 0,
            ];
        }
        usort( $out, static function ( $a, $b ) {
            return $b['bytes'] <=> $a['bytes'];
        } );
        return $out;
    }

    /**
     * Sleutel voor "eerste keer gezien": pad + bestandsdatum. Wordt een backup vervangen door
     * een ander bestand met dezelfde naam (ook met een oude datum, bv. teruggezet), dan is het
     * voor ons een nieuwe backup en begint de klok opnieuw.
     */
    public static function seen_key( string $path, int $mtime ): string {
        return $path . '|' . $mtime;
    }

    /**
     * Bijwerken wanneer we elke backup voor het eerst zagen. Nieuwe sleutels krijgen $now,
     * bekende houden hun datum, wat er niet meer is valt weg. Bij meer dan $cap onthouden we
     * de oudste (die zijn het eerst aan de beurt; een vergeten sleutel begint later opnieuw,
     * dat stelt verwijderen alleen uit).
     */
    public static function update_seen( array $seen, array $keys, int $now, int $cap = self::MAX_SEEN ): array {
        $out = [];
        foreach ( $keys as $k ) {
            $k         = (string) $k;
            $out[ $k ] = isset( $seen[ $k ] ) ? (int) $seen[ $k ] : $now;
        }
        if ( count( $out ) > $cap ) {
            asort( $out );
            $out = array_slice( $out, 0, $cap, true );
        }
        return $out;
    }

    /** Is dit een tabel die op een losse backup lijkt? (alleen melden) */
    public static function is_backup_table( string $name ): bool {
        return (bool) preg_match( '/(backup|_bak$|_bak_|^bak_|_old$|_copy$|_copy_|_orig$|_tmp$)/i', $name );
    }

    /** Samenvatting voor de mail en het beheerscherm. */
    public static function summarize( array $backups, int $limit = self::MAX_ITEMS ): array {
        $total = 0;
        $due   = 0;
        $due_n = 0;
        foreach ( $backups as $b ) {
            $total += (int) $b['bytes'];
            if ( ! empty( $b['due'] ) ) {
                $due += (int) $b['bytes'];
                $due_n++;
            }
        }
        return [
            'count'     => count( $backups ),
            'bytes'     => $total,
            'due_count' => $due_n,
            'due_bytes' => $due,
            'items'     => self::visible_items( $backups, $limit ),
        ];
    }

    /** De grootste $limit backups, plus altijd alle bewaarde (zodat je ze kunt terugzetten). */
    private static function visible_items( array $backups, int $limit ): array {
        $items = array_slice( $backups, 0, $limit );
        foreach ( array_slice( $backups, $limit ) as $b ) {
            if ( ! empty( $b['kept'] ) ) {
                $items[] = $b;
            }
        }
        return $items;
    }

    /** De lijst "Bewaren" opschonen: alleen geldige backuppaden, hooguit MAX_KEEP. */
    public static function clean_keep( array $keep ): array {
        $out = [];
        foreach ( $keep as $path => $at ) {
            $path = ltrim( str_replace( '\\', '/', (string) $path ), '/' );
            if ( self::match_rule( $path ) !== null ) {
                $out[ $path ] = (int) $at;
            }
        }
        return array_slice( $out, -self::MAX_KEEP, null, true );
    }

    /** Percentage van het pakket; null als het pakket onbekend is. */
    public static function usage_pct( int $used_bytes, $quota_gb ): ?float {
        $q = is_numeric( $quota_gb ) ? (float) $quota_gb : 0.0;
        if ( $q <= 0 ) {
            return null;
        }
        return round( $used_bytes / ( $q * 1073741824 ) * 100, 1 );
    }

    /**
     * Wat moet er na een meting gebeuren?
     *  'send'  = ≥ 50% en nog niet gemaild
     *  'rearm' = < 45% terwijl er eerder gemaild is → weer scherp zetten
     *  'none'  = niets
     */
    public static function decide_alert( ?float $pct, $alerted_at ): string {
        if ( $pct === null ) {
            return 'none';
        }
        if ( $pct >= self::ALERT_PCT ) {
            return $alerted_at ? 'none' : 'send';
        }
        return ( $pct < self::REARM_PCT && $alerted_at ) ? 'rearm' : 'none';
    }

    public static function alert_recipients(): array {
        $raw = ( defined( 'RR_DISK_ALERT_TO' ) && is_string( RR_DISK_ALERT_TO ) && trim( RR_DISK_ALERT_TO ) !== '' ) ? RR_DISK_ALERT_TO : self::ALERT_TO;
        $out = [];
        foreach ( explode( ',', $raw ) as $a ) {
            $a = trim( $a );
            if ( filter_var( $a, FILTER_VALIDATE_EMAIL ) ) {
                $out[] = $a;
            }
        }
        return $out;
    }

    /** Leesbare grootte zonder WordPress (voor mail en tests). */
    public static function human_bytes( int $bytes ): string {
        if ( $bytes >= 1073741824 ) {
            return str_replace( '.', ',', (string) round( $bytes / 1073741824, 1 ) ) . ' GB';
        }
        return (string) round( $bytes / 1048576 ) . ' MB';
    }

    /** Onderwerp + tekst van de mail (puur). */
    public static function alert_message( string $site_url, float $quota_gb, float $pct, array $status ): array {
        $host = preg_replace( '#^https?://#', '', rtrim( $site_url, '/' ) );
        $pct_s = str_replace( '.', ',', (string) $pct );
        $q_s   = str_replace( '.', ',', (string) ( $quota_gb + 0 ) );
        $b     = (array) ( $status['backups'] ?? [] );
        $on    = ! empty( $status['cleanup']['enabled'] );
        $lines = [
            sprintf( '%s gebruikt %s van het pakket van %s GB (%s%%).', $host, self::human_bytes( (int) ( $status['total_bytes'] ?? 0 ) ), $q_s, $pct_s ),
            '',
            'WordPress-bestanden: ' . self::human_bytes( (int) ( $status['files_bytes'] ?? 0 ) ) . ( ! empty( $status['files_partial'] ) ? ' (minstens)' : '' ),
            'Database: ' . self::human_bytes( (int) ( $status['db_bytes'] ?? 0 ) ),
            'Backupbestanden: ' . ( ! empty( $b['count'] )
                ? sprintf( '%d bestanden, %s (waarvan %s mag weg)', (int) $b['count'], self::human_bytes( (int) $b['bytes'] ), self::human_bytes( (int) ( $b['due_bytes'] ?? 0 ) ) )
                : 'geen gevonden op de bekende plekken' ),
            'Automatisch opruimen: ' . ( $on ? 'staat aan' : 'staat uit (aan te zetten in WordPress → RankRepair → Schijfruimte & backups)' ),
        ];
        $tables = (array) ( $status['backup_tables'] ?? [] );
        if ( $tables ) {
            $lines[] = 'Backuptabellen in de database (niet automatisch verwijderd):';
            foreach ( array_slice( $tables, 0, 5 ) as $t ) {
                $lines[] = '  ' . $t['name'] . ' (' . self::human_bytes( (int) $t['bytes'] ) . ')';
            }
        }
        $lines[] = '';
        $lines[] = 'Gemeten door RankRepair: alleen de WordPress-map en de database. Mappen ernaast op de server ziet de plugin niet, dus het gebruik bij de host kan hoger zijn. Backups van de host tellen niet mee en worden nooit aangeraakt.';
        $lines[] = '';
        $lines[] = sprintf( 'Je krijgt deze mail één keer. Pas als de site onder %d%% is geweest en daarna weer boven %d%% komt, volgt een nieuwe.', self::REARM_PCT, self::ALERT_PCT );
        return [
            'subject' => sprintf( '%s: schijfruimte %s%% van %s GB', $host, $pct_s, $q_s ),
            'body'    => implode( "\n", $lines ),
        ];
    }

    // ── Bestanden zoeken en meten ────────────────────────────────────────────

    private static function root(): string {
        $real = realpath( ABSPATH );
        return rtrim( str_replace( '\\', '/', $real ?: ABSPATH ), '/' );
    }

    /** Zoek bestanden op de vaste plekken (+ backwpup-mappen in uploads). */
    public static function scan_files(): array {
        $root  = self::root();
        $dirs  = self::SEARCH_DIRS;
        foreach ( (array) @glob( $root . '/wp-content/uploads/backwpup-*-backups', GLOB_ONLYDIR ) as $d ) {
            $dirs[ substr( str_replace( '\\', '/', (string) $d ), strlen( $root ) + 1 ) ] = false;
        }
        $files = [];
        foreach ( $dirs as $rel_dir => $deep ) {
            $abs = $rel_dir === '' ? $root : $root . '/' . $rel_dir;
            if ( ! @is_dir( $abs ) || @is_link( $abs ) ) {
                continue;
            }
            try {
                $it = $deep
                    ? new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $abs, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD )
                    : new FilesystemIterator( $abs, FilesystemIterator::SKIP_DOTS );
                foreach ( $it as $info ) {
                    if ( count( $files ) >= self::MAX_SCAN ) {
                        break;
                    }
                    if ( ! $info->isFile() && ! $info->isLink() ) {
                        continue;
                    }
                    $path    = str_replace( '\\', '/', $info->getPathname() );
                    $files[] = [
                        'path'  => substr( $path, strlen( $root ) + 1 ),
                        'bytes' => $info->isLink() ? 0 : (int) $info->getSize(),
                        'mtime' => $info->isLink() ? 0 : (int) $info->getMTime(),
                        'link'  => $info->isLink(),
                    ];
                }
            } catch ( \Throwable $e ) {
                continue;
            }
        }
        return $files;
    }

    /** Grootte van de hele WordPress-map, met tijdslimiet. */
    public static function measure_files(): array {
        $root  = self::root();
        $bytes = 0;
        $count = 0;
        $start = microtime( true );
        $partial = false;
        try {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ),
                RecursiveIteratorIterator::LEAVES_ONLY,
                RecursiveIteratorIterator::CATCH_GET_CHILD
            );
            foreach ( $it as $info ) {
                if ( ( ++$count % 2000 ) === 0 && microtime( true ) - $start > self::WALK_BUDGET ) {
                    $partial = true;
                    break;
                }
                if ( $info->isFile() && ! $info->isLink() ) {
                    $bytes += (int) $info->getSize();
                }
            }
        } catch ( \Throwable $e ) {
            $partial = true;
        }
        return [ 'bytes' => $bytes, 'files' => $count, 'partial' => $partial ];
    }

    /** Databasegrootte + tabellen die op een backup lijken. */
    public static function measure_db(): array {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT TABLE_NAME AS n, COALESCE(DATA_LENGTH,0)+COALESCE(INDEX_LENGTH,0) AS b, COALESCE(DATA_FREE,0) AS f FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s',
            DB_NAME
        ), ARRAY_A );
        $bytes  = 0;
        $free   = 0;
        $tables = [];
        foreach ( (array) $rows as $r ) {
            $bytes += (int) $r['b'];
            $free  += (int) $r['f'];
            if ( self::is_backup_table( (string) $r['n'] ) ) {
                $tables[] = [ 'name' => (string) $r['n'], 'bytes' => (int) $r['b'] ];
            }
        }
        usort( $tables, static function ( $a, $b ) {
            return $b['bytes'] <=> $a['bytes'];
        } );
        return [ 'bytes' => $bytes, 'free_bytes' => $free, 'backup_tables' => array_slice( $tables, 0, 10 ) ];
    }

    // ── Dagelijkse ronde ─────────────────────────────────────────────────────

    public static function run(): array {
        if ( self::disabled() || ! self::site_allowed() ) {
            return [];
        }
        if ( get_transient( 'rr_disk_running' ) ) {
            return (array) get_option( self::OPT_STATUS, [] );
        }
        set_transient( 'rr_disk_running', 1, 10 * MINUTE_IN_SECONDS );
        try {
            if ( self::cleanup_enabled() ) {
                self::cleanup();
            }
            return self::measure();
        } finally {
            delete_transient( 'rr_disk_running' );
        }
    }

    /** Is de tijd sinds de vorige ronde normaal? Eerste ronde (geen vorige) is goed. */
    public static function clock_ok( int $prev, int $now ): bool {
        if ( $prev <= 0 ) {
            return true;
        }
        return $now >= $prev - 3600 && $now - $prev <= self::MAX_GAP_DAYS * 86400;
    }

    /** Wanneer opruimen aan ging. Ontbreekt dat (bv. aangezet via WP-CLI), dan is het nu. */
    public static function cleanup_since(): int {
        $since = (int) get_option( self::OPT_CLEANUP_SINCE, 0 );
        if ( $since <= 0 ) {
            $since = time();
            update_option( self::OPT_CLEANUP_SINCE, $since, false );
        }
        return $since;
    }

    /**
     * Backups zoeken, onthouden wanneer we ze voor het eerst zagen en indelen.
     * Opruimen aan: de klok start pas bij het aanzetten. Opruimen uit (proefrun): we tonen
     * wat weg zou gaan op basis van bestandsdatum en eerste keer gezien.
     */
    private static function find_backups( int $now ): array {
        $files = self::scan_files();
        $paths = [];
        foreach ( $files as $f ) {
            if ( empty( $f['link'] ) && self::match_rule( (string) $f['path'] ) !== null ) {
                $paths[] = self::seen_key( (string) $f['path'], (int) ( $f['mtime'] ?? 0 ) );
            }
        }
        $seen = self::update_seen( (array) get_option( self::OPT_SEEN, [] ), $paths, $now );
        update_option( self::OPT_SEEN, $seen, false );
        $keep = self::clean_keep( (array) get_option( self::OPT_KEEP, [] ) );
        $out  = self::classify( $files, $now, self::MAX_AGE_DAYS, $seen, self::cleanup_enabled() ? self::cleanup_since() : 0, $keep );
        $root = self::root();
        foreach ( $out as &$b ) {
            $b['content_ok'] = self::content_ok( $b['path'], $b['rule'], self::read_head( $root . '/' . $b['path'] ) );
            if ( ! $b['content_ok'] ) {
                $b['due'] = false;
            }
        }
        unset( $b );
        return $out;
    }

    public static function measure(): array {
        $now     = time();
        $backups = self::find_backups( $now );
        $files   = self::measure_files();
        $db      = self::measure_db();
        $last    = (array) get_option( self::OPT_LAST_CLEANUP, [] );
        $status  = [
            'measured_at'   => gmdate( 'c', $now ),
            'scope'         => 'wordpress+db',
            'files_bytes'   => $files['bytes'],
            'files_count'   => $files['files'],
            'files_partial' => $files['partial'],
            'db_bytes'      => $db['bytes'],
            'db_free_bytes' => $db['free_bytes'],
            'total_bytes'   => $files['bytes'] + $db['bytes'],
            'backups'       => self::summarize( $backups ),
            'backup_tables' => $db['backup_tables'],
            'cleanup'       => [
                'enabled'       => self::cleanup_enabled(),
                'max_age_days'  => self::MAX_AGE_DAYS,
                'last_run_at'   => $last['at'] ?? null,
                'deleted_count' => (int) ( $last['count'] ?? 0 ),
                'deleted_bytes' => (int) ( $last['bytes'] ?? 0 ),
            ],
        ];
        $pct            = self::usage_pct( (int) $status['total_bytes'], get_option( self::OPT_QUOTA_GB, '' ) );
        $status['pct']  = $pct;
        update_option( self::OPT_STATUS, $status, false );
        self::maybe_alert( $status );
        return $status;
    }

    /** Mail bij ≥ 50% van het pakket (één keer), weer scherp onder 45%. */
    public static function maybe_alert( array $status ): string {
        $quota  = get_option( self::OPT_QUOTA_GB, '' );
        $pct    = self::usage_pct( (int) ( $status['total_bytes'] ?? 0 ), $quota );
        $action = self::decide_alert( $pct, get_option( self::OPT_ALERTED_AT, '' ) );
        if ( $action === 'rearm' ) {
            delete_option( self::OPT_ALERTED_AT );
            return $action;
        }
        if ( $action !== 'send' ) {
            return $action;
        }
        $to = self::alert_recipients();
        if ( ! $to ) {
            return 'none';
        }
        $msg = self::alert_message( home_url(), (float) $quota, (float) $pct, $status );
        $ok  = wp_mail( $to, $msg['subject'], $msg['body'] );
        if ( $ok ) {
            update_option( self::OPT_ALERTED_AT, gmdate( 'c' ), false );
        }
        // Mislukt: niets bewaren, de volgende nachtmeting probeert het opnieuw.
        return $ok ? 'sent' : 'failed';
    }

    /** Verwijdert backups die oud genoeg zijn. Alleen aanroepen als opruimen aan staat. */
    public static function cleanup(): array {
        if ( ! self::cleanup_enabled() ) {
            return [ 'count' => 0, 'bytes' => 0, 'items' => [] ];
        }
        $root    = self::root();
        $now     = time();
        $deleted = [];
        $bytes   = 0;
        // Klokcontrole: lag de vorige ronde lang geleden of in de toekomst (klok verzet, site
        // lang stil), dan deze ronde niets verwijderen. De volgende ronde gaat weer gewoon.
        $prev = (int) get_option( self::OPT_LAST_RUN, 0 );
        update_option( self::OPT_LAST_RUN, $now, false );
        if ( ! self::clock_ok( $prev, $now ) ) {
            // De 14 dagen beginnen opnieuw: blijft de klok verzet, dan gaat er ook de ronde
            // daarna niet ineens alles weg.
            update_option( self::OPT_CLEANUP_SINCE, $now, false );
            self::find_backups( $now ); // wel bijhouden wat we zien
            $result = [ 'at' => gmdate( 'c', $now ), 'count' => 0, 'bytes' => 0, 'items' => [], 'skipped' => 'clock' ];
            update_option( self::OPT_LAST_CLEANUP, $result, false );
            return $result;
        }
        foreach ( self::find_backups( $now ) as $b ) {
            if ( empty( $b['due'] ) || ! empty( $b['kept'] ) || count( $deleted ) >= self::MAX_DELETES ) {
                continue;
            }
            $abs  = $root . '/' . $b['path'];
            $real = realpath( $abs );
            // Opnieuw controleren vlak voor het verwijderen.
            if ( ! $real || @is_link( $abs ) || ! @is_file( $real ) ) {
                continue;
            }
            $real = str_replace( '\\', '/', $real );
            if ( strpos( $real, $root . '/' ) !== 0 || self::match_rule( substr( $real, strlen( $root ) + 1 ) ) === null ) {
                continue;
            }
            if ( $now - (int) @filemtime( $real ) <= self::MAX_AGE_DAYS * 86400 ) {
                continue;
            }
            // Inhoud vlak voor het verwijderen nog eens nakijken: is het echt een backup?
            if ( ! self::content_ok( $b['path'], $b['rule'], self::read_head( $real ) ) ) {
                continue;
            }
            if ( @unlink( $real ) ) {
                $bytes    += $b['bytes'];
                $deleted[] = [ 'path' => $b['path'], 'bytes' => $b['bytes'], 'rule' => $b['rule'] ];
            }
        }
        // Lege claude-backups-mappen opruimen (alleen die).
        foreach ( [ 'claude-backups', 'wp-content/claude-backups' ] as $d ) {
            self::remove_empty_dirs( $root . '/' . $d );
        }
        $result = [ 'at' => gmdate( 'c', $now ), 'count' => count( $deleted ), 'bytes' => $bytes, 'items' => array_slice( $deleted, 0, 50 ) ];
        update_option( self::OPT_LAST_CLEANUP, $result, false );
        return $result;
    }

    private static function remove_empty_dirs( string $dir ): void {
        if ( ! @is_dir( $dir ) || @is_link( $dir ) ) {
            return;
        }
        foreach ( (array) @scandir( $dir ) as $e ) {
            if ( $e !== '.' && $e !== '..' && @is_dir( $dir . '/' . $e ) ) {
                self::remove_empty_dirs( $dir . '/' . $e );
            }
        }
        @rmdir( $dir ); // lukt alleen als hij leeg is
    }


    // ── Beheer (pagina van de add-on) ────────────────────────────────────────

    private static function fmt( int $bytes ): string {
        return size_format( $bytes, $bytes >= 1073741824 ? 2 : 1 ) ?: '0 B';
    }

    /**
     * Verdeling van de balk in procenten (puur, getest).
     * Met pakket: 100% = het pakket → site (zonder backups), backups, vrij.
     * Zonder pakket: 100% = de site → site, backups (vrij = null).
     */
    public static function usage_split( int $total_bytes, int $backup_bytes, $quota_gb ): array {
        $total   = max( 0, $total_bytes );
        $backups = min( max( 0, $backup_bytes ), $total );
        $site    = $total - $backups;
        $q       = is_numeric( $quota_gb ) && (float) $quota_gb > 0 ? (float) $quota_gb * 1073741824 : 0.0;
        $base    = $q > 0 ? max( $q, (float) $total ) : (float) $total; // boven het pakket: balk = 100% vol
        if ( $base <= 0 ) {
            return [ 'site' => 0.0, 'backups' => 0.0, 'free' => $q > 0 ? 100.0 : null, 'site_bytes' => 0, 'backup_bytes' => 0, 'free_bytes' => $q > 0 ? (int) $q : null ];
        }
        $site_p   = round( $site / $base * 100, 1 );
        $backup_p = round( $backups / $base * 100, 1 );
        return [
            'site'         => $site_p,
            'backups'      => $backup_p,
            'free'         => $q > 0 ? max( 0.0, round( 100 - $site_p - $backup_p, 1 ) ) : null,
            'site_bytes'   => $site,
            'backup_bytes' => $backups,
            'free_bytes'   => $q > 0 ? (int) max( 0, $q - $total ) : null,
        ];
    }

    private static function usage_bar_html( int $total_bytes, int $backup_bytes, $quota_gb ): string {
        $sp     = self::usage_split( $total_bytes, $backup_bytes, $quota_gb );
        $c_site = '#2271b1';
        $c_bak  = '#d63638';
        $c_free = '#dcdcde';
        $pct    = fn( $v ) => str_replace( '.', ',', (string) $v ) . '%';
        $label  = sprintf(
            __( 'Site %1$s, backups %2$s', 'rankrepair' ),
            $pct( $sp['site'] ), $pct( $sp['backups'] )
        ) . ( $sp['free'] !== null ? ', ' . sprintf( __( 'vrij %s', 'rankrepair' ), $pct( $sp['free'] ) ) : '' );

        $h  = '<div role="img" aria-label="' . esc_attr( $label ) . '" style="display:flex;max-width:520px;height:16px;background:' . $c_free . ';border-radius:4px;overflow:hidden;margin:8px 0 6px">';
        $h .= '<div style="width:' . esc_attr( (string) $sp['site'] ) . '%;background:' . $c_site . '"></div>';
        $h .= '<div style="width:' . esc_attr( (string) $sp['backups'] ) . '%;background:' . $c_bak . '"></div>';
        $h .= '</div>';

        $dot = fn( $c ) => '<span aria-hidden="true" style="display:inline-block;width:10px;height:10px;border-radius:2px;background:' . $c . ';margin-right:5px;vertical-align:-1px"></span>';
        $h  .= '<div style="display:flex;flex-wrap:wrap;gap:4px 18px;font-size:12px;color:#3c434a">';
        $h  .= '<span>' . $dot( $c_site ) . esc_html( sprintf( __( 'Site %1$s (%2$s)', 'rankrepair' ), self::fmt( $sp['site_bytes'] ), $pct( $sp['site'] ) ) ) . '</span>';
        $h  .= '<span>' . $dot( $c_bak ) . esc_html( sprintf( __( 'Backups %1$s (%2$s)', 'rankrepair' ), self::fmt( $sp['backup_bytes'] ), $pct( $sp['backups'] ) ) ) . '</span>';
        if ( $sp['free'] !== null ) {
            $h .= '<span>' . $dot( $c_free ) . esc_html( sprintf( __( 'Vrij %1$s (%2$s)', 'rankrepair' ), self::fmt( (int) $sp['free_bytes'] ), $pct( $sp['free'] ) ) ) . '</span>';
        } else {
            $h .= '<span style="color:#646970">' . esc_html__( 'Vul het pakket in om de vrije ruimte te zien.', 'rankrepair' ) . '</span>';
        }
        $h .= '</div>';
        return $h;
    }

    public static function render_admin_section( bool $with_title = true ): void {
        if ( $with_title ) {
            echo '<h2>' . esc_html__( 'Schijfruimte en backups', 'rankrepair' ) . '</h2>';
        }
        if ( self::disabled() ) {
            echo '<p>' . esc_html__( 'Uit via wp-config (RR_DISK_DISABLE).', 'rankrepair' ) . '</p>';
            return;
        }
        if ( ! self::site_allowed() ) {
            echo '<p>' . esc_html__( 'Op een multisite werkt dit alleen op de hoofdsite: alle sites delen dezelfde bestanden.', 'rankrepair' ) . '</p>';
            return;
        }
        $on   = self::cleanup_enabled();
        $s    = (array) get_option( self::OPT_STATUS, [] );
        $last = (array) get_option( self::OPT_LAST_CLEANUP, [] );

        echo '<p style="max-width:720px;color:#555">' . esc_html( sprintf(
            __( 'Meet elke nacht hoeveel ruimte de WordPress-map en de database gebruiken en mailt bij 50%% van het pakket. Opruimen verwijdert alleen backupbestanden ouder dan %d dagen op bekende plekken (UpdraftPlus, All-in-One WP Migration, Duplicator, WPvivid, BackWPup, losse sql-dumps). Backups van de host en databasetabellen worden nooit aangeraakt.', 'rankrepair' ),
            self::MAX_AGE_DAYS
        ) ) . '</p>';

        echo '<table class="form-table"><tbody>';
        echo '<tr><th>' . esc_html__( 'Automatisch opruimen', 'rankrepair' ) . '</th><td>' . ( $on
            ? '<span style="color:#1a7f37">●</span> ' . esc_html( sprintf(
                __( 'Aan sinds %1$s — backups gaan op z\'n vroegst %2$d dagen daarna weg', 'rankrepair' ),
                date_i18n( 'j F Y', self::cleanup_since() ), self::MAX_AGE_DAYS
            ) )
            : '<span style="color:#666">●</span> ' . esc_html__( 'Uit (proefrun: er wordt niets verwijderd)', 'rankrepair' ) ) . '</td></tr>';
        if ( ! empty( $s['measured_at'] ) ) {
            echo '<tr><th>' . esc_html__( 'Laatste meting', 'rankrepair' ) . '</th><td>' . esc_html( human_time_diff( strtotime( $s['measured_at'] ) ) . ' ' . __( 'geleden', 'rankrepair' ) ) . '</td></tr>';
            $quota_now = get_option( self::OPT_QUOTA_GB, '' );
            $pct_now   = self::usage_pct( (int) $s['total_bytes'], $quota_now );
            $backup_b  = (int) ( $s['backups']['bytes'] ?? 0 );
            echo '<tr><th>' . esc_html__( 'Grootte van de site', 'rankrepair' ) . '</th><td>';
            echo '<strong style="font-size:15px">' . esc_html( self::fmt( (int) $s['total_bytes'] ) ) . '</strong>';
            if ( $pct_now !== null ) {
                echo ' ' . esc_html( sprintf(
                    __( 'van %1$s GB (%2$s%%)', 'rankrepair' ),
                    str_replace( '.', ',', (string) ( (float) $quota_now + 0 ) ),
                    str_replace( '.', ',', (string) $pct_now )
                ) );
            }
            echo self::usage_bar_html( (int) $s['total_bytes'], $backup_b, $quota_now );
            if ( ! empty( $s['files_partial'] ) ) {
                echo '<div class="description">' . esc_html__( 'Telling van de bestanden afgebroken: de site is minstens zo groot.', 'rankrepair' ) . '</div>';
            }
            echo '</td></tr>';
            $b = (array) ( $s['backups'] ?? [] );
            echo '<tr><th>' . esc_html__( 'Backupbestanden', 'rankrepair' ) . '</th><td>' . esc_html( sprintf(
                __( '%1$d bestanden, %2$s — waarvan %3$d %4$s (%5$s)', 'rankrepair' ),
                (int) ( $b['count'] ?? 0 ), self::fmt( (int) ( $b['bytes'] ?? 0 ) ),
                (int) ( $b['due_count'] ?? 0 ), $on ? __( 'gaan weg bij de volgende ronde', 'rankrepair' ) : __( 'weg zouden gaan als opruimen aan stond', 'rankrepair' ), self::fmt( (int) ( $b['due_bytes'] ?? 0 ) )
            ) ) . '</td></tr>';
        } else {
            echo '<tr><th>' . esc_html__( 'Laatste meting', 'rankrepair' ) . '</th><td>' . esc_html__( 'nog niet', 'rankrepair' ) . '</td></tr>';
        }
        $quota   = get_option( self::OPT_QUOTA_GB, '' );
        $alerted = (string) get_option( self::OPT_ALERTED_AT, '' );
        echo '<tr><th>' . esc_html__( 'Pakket', 'rankrepair' ) . '</th><td>';
        echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">';
        wp_nonce_field( 'rr_disk_quota' );
        echo '<input type="hidden" name="action" value="rr_disk_quota">';
        echo '<label for="rr-disk-quota" class="screen-reader-text">' . esc_html__( 'Grootte van het pakket in GB', 'rankrepair' ) . '</label>';
        echo '<input id="rr-disk-quota" name="quota_gb" type="text" inputmode="decimal" style="width:90px" placeholder="' . esc_attr__( 'bv. 10', 'rankrepair' ) . '" value="' . esc_attr( $quota === '' ? '' : str_replace( '.', ',', (string) $quota ) ) . '"> GB ';
        echo '<button class="button">' . esc_html__( 'Opslaan', 'rankrepair' ) . '</button>';
        echo '</form>';
        echo '<p class="description">' . esc_html( sprintf(
            __( 'Bij Kinsta: MyKinsta → Plan usage. Bij %1$d%% gaat er één mail naar %2$s. Leeg = geen mail.', 'rankrepair' ),
            self::ALERT_PCT, implode( ', ', self::alert_recipients() )
        ) ) . '</p>';
        if ( $alerted !== '' ) {
            echo '<p>' . esc_html( sprintf( __( 'Mail verstuurd %s geleden (boven 50%%).', 'rankrepair' ), human_time_diff( strtotime( $alerted ) ) ) ) . '</p>';
        }
        echo '</td></tr>';
        if ( ! empty( $last['at'] ) ) {
            echo '<tr><th>' . esc_html__( 'Laatst opgeruimd', 'rankrepair' ) . '</th><td>' . esc_html( sprintf(
                __( '%1$s geleden — %2$d bestanden, %3$s', 'rankrepair' ),
                human_time_diff( strtotime( $last['at'] ) ), (int) $last['count'], self::fmt( (int) $last['bytes'] )
            ) ) . ( ( $last['skipped'] ?? '' ) === 'clock'
                ? '<div class="description">' . esc_html__( 'Overgeslagen: de vorige ronde was langer dan 3 dagen geleden (of de serverklok liep terug). Voor de zekerheid is er niets verwijderd en beginnen de 14 dagen opnieuw.', 'rankrepair' ) . '</div>'
                : '' ) . '</td></tr>';
        }
        echo '</tbody></table>';

        $items = (array) ( $s['backups']['items'] ?? [] );
        if ( $items ) {
            echo '<table class="widefat striped" style="max-width:900px"><thead><tr><th>' . esc_html__( 'Bestand', 'rankrepair' ) . '</th><th>' . esc_html__( 'Soort', 'rankrepair' ) . '</th><th>' . esc_html__( 'Grootte', 'rankrepair' ) . '</th><th>' . esc_html__( 'Leeftijd', 'rankrepair' ) . '</th><th>' . esc_html__( 'Status', 'rankrepair' ) . '</th><th></th></tr></thead><tbody>';
            foreach ( $items as $it ) {
                $due  = ! empty( $it['due'] );
                $kept = ! empty( $it['kept'] );
                echo '<tr><td><code>' . esc_html( (string) $it['path'] ) . '</code></td><td>' . esc_html( (string) $it['rule'] ) . '</td><td>' . esc_html( self::fmt( (int) $it['bytes'] ) ) . '</td><td>' . esc_html( sprintf( __( '%d dagen', 'rankrepair' ), (int) $it['age_days'] ) ) . '</td><td>'
                    . ( $kept
                        ? '<strong>' . esc_html__( 'bewaard — wordt nooit verwijderd', 'rankrepair' ) . '</strong>'
                        : ( isset( $it['content_ok'] ) && ! $it['content_ok']
                        ? esc_html__( 'blijft staan — inhoud lijkt geen backup', 'rankrepair' )
                        : ( $due
                            ? esc_html( $on ? __( 'gaat weg', 'rankrepair' ) : __( 'zou weg gaan', 'rankrepair' ) )
                            : ( ! empty( $it['due_at'] )
                                ? esc_html( sprintf( __( 'blijft tot %s', 'rankrepair' ), date_i18n( 'j F', (int) $it['due_at'] ) ) )
                                : esc_html__( 'blijft (te nieuw)', 'rankrepair' ) ) ) ) )
                    . '</td><td>' . self::keep_button( (string) $it['path'], $kept ) . '</td></tr>';
            }
            echo '</tbody></table>';
        }
        $tables = (array) ( $s['backup_tables'] ?? [] );
        if ( $tables ) {
            echo '<p><strong>' . esc_html__( 'Databasetabellen die op een backup lijken (niet automatisch verwijderd):', 'rankrepair' ) . '</strong></p><ul>';
            foreach ( $tables as $t ) {
                echo '<li><code>' . esc_html( (string) $t['name'] ) . '</code> — ' . esc_html( self::fmt( (int) $t['bytes'] ) ) . '</li>';
            }
            echo '</ul>';
        }

        echo '<p>';
        echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin-right:8px">';
        wp_nonce_field( 'rr_disk_toggle' );
        echo '<input type="hidden" name="action" value="rr_disk_toggle">';
        echo '<input type="hidden" name="enable" value="' . ( $on ? '0' : '1' ) . '">';
        echo '<button class="button">' . esc_html( $on ? __( 'Opruimen uitzetten', 'rankrepair' ) : __( 'Opruimen aanzetten', 'rankrepair' ) ) . '</button>';
        echo '</form>';
        echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block">';
        wp_nonce_field( 'rr_disk_run_now' );
        echo '<input type="hidden" name="action" value="rr_disk_run_now">';
        echo '<button class="button">' . esc_html( $on ? __( 'Nu opruimen en meten', 'rankrepair' ) : __( 'Nu meten', 'rankrepair' ) ) . '</button>';
        echo '</form>';
        echo '</p>';
    }

    public static function handle_toggle(): void {
        if ( ! self::can_manage() || ! self::site_allowed() ) {
            wp_die( 'forbidden' );
        }
        check_admin_referer( 'rr_disk_toggle' );
        $enable = isset( $_POST['enable'] ) && $_POST['enable'] === '1';
        update_option( self::OPT_CLEANUP_ENABLED, $enable ? '1' : '0', false );
        // De klok voor het verwijderen start bij het aanzetten: de eerste 14 dagen gaat er niets weg.
        if ( $enable ) {
            update_option( self::OPT_CLEANUP_SINCE, time(), false );
        } else {
            delete_option( self::OPT_CLEANUP_SINCE );
        }
        delete_option( self::OPT_LAST_RUN );
        // Aanzetten verwijdert nog niets: dat gebeurt bij de volgende nachtronde
        // of via "Nu opruimen en meten".
        wp_safe_redirect( admin_url( 'admin.php?page=rankrepair-disk-cleanup' ) );
        exit;
    }

    public static function handle_quota(): void {
        if ( ! self::can_manage() || ! self::site_allowed() ) {
            wp_die( 'forbidden' );
        }
        check_admin_referer( 'rr_disk_quota' );
        $raw = isset( $_POST['quota_gb'] ) ? trim( str_replace( ',', '.', sanitize_text_field( wp_unslash( $_POST['quota_gb'] ) ) ) ) : '';
        if ( $raw === '' ) {
            delete_option( self::OPT_QUOTA_GB );
        } elseif ( is_numeric( $raw ) && (float) $raw > 0 && (float) $raw <= 100000 ) {
            update_option( self::OPT_QUOTA_GB, (string) round( (float) $raw, 1 ), false );
            // Meteen controleren met de laatste meting, niet pas vannacht.
            $s = get_option( self::OPT_STATUS, null );
            if ( is_array( $s ) ) {
                $s['pct'] = self::usage_pct( (int) ( $s['total_bytes'] ?? 0 ), get_option( self::OPT_QUOTA_GB, '' ) );
                update_option( self::OPT_STATUS, $s, false );
                self::maybe_alert( $s );
            }
        }
        wp_safe_redirect( admin_url( 'admin.php?page=rankrepair-disk-cleanup' ) );
        exit;
    }

    private static function keep_button( string $path, bool $kept ): string {
        return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:0">'
            . wp_nonce_field( 'rr_disk_keep', '_wpnonce', true, false )
            . '<input type="hidden" name="action" value="rr_disk_keep">'
            . '<input type="hidden" name="path" value="' . esc_attr( $path ) . '">'
            . '<input type="hidden" name="keep" value="' . ( $kept ? '0' : '1' ) . '">'
            . '<button class="button button-small">' . esc_html( $kept ? __( 'Niet meer bewaren', 'rankrepair' ) : __( 'Bewaren', 'rankrepair' ) ) . '</button>'
            . '</form>';
    }

    /** "Bewaren" aan/uit voor één backup. Werkt de laatste meting meteen bij. */
    public static function handle_keep(): void {
        if ( ! self::can_manage() || ! self::site_allowed() ) {
            wp_die( 'forbidden' );
        }
        check_admin_referer( 'rr_disk_keep' );
        $path = isset( $_POST['path'] ) ? ltrim( str_replace( '\\', '/', (string) wp_unslash( $_POST['path'] ) ), '/' ) : '';
        $on   = isset( $_POST['keep'] ) && $_POST['keep'] === '1';
        if ( $path !== '' && self::match_rule( $path ) !== null ) {
            $keep = self::clean_keep( (array) get_option( self::OPT_KEEP, [] ) );
            if ( $on ) {
                $keep[ $path ] = time();
            } else {
                unset( $keep[ $path ] );
            }
            update_option( self::OPT_KEEP, self::clean_keep( $keep ), false );
            self::apply_keep_to_status( $path, $on );
        }
        wp_safe_redirect( admin_url( 'admin.php?page=rankrepair-disk-cleanup' ) );
        exit;
    }

    /** De opgeslagen meting bijwerken na "Bewaren", zonder opnieuw te meten. */
    public static function apply_keep_to_status( string $path, bool $on ): void {
        $s = get_option( self::OPT_STATUS, null );
        if ( ! is_array( $s ) || empty( $s['backups']['items'] ) ) {
            return;
        }
        foreach ( $s['backups']['items'] as &$it ) {
            if ( ( $it['path'] ?? '' ) !== $path ) {
                continue;
            }
            $was_due    = ! empty( $it['due'] );
            $it['kept'] = $on;
            // Na "niet meer bewaren" geldt de gewone datum weer (de nachtronde rekent het precies uit).
            $it['due']  = ! $on && ! empty( $it['due_at'] ) && time() >= (int) $it['due_at'];
            $delta      = (int) $it['due'] - (int) $was_due;
            $s['backups']['due_count'] = max( 0, (int) ( $s['backups']['due_count'] ?? 0 ) + $delta );
            $s['backups']['due_bytes'] = max( 0, (int) ( $s['backups']['due_bytes'] ?? 0 ) + $delta * (int) ( $it['bytes'] ?? 0 ) );
        }
        unset( $it );
        update_option( self::OPT_STATUS, $s, false );
    }

    public static function handle_run_now(): void {
        if ( ! self::can_manage() || ! self::site_allowed() ) {
            wp_die( 'forbidden' );
        }
        check_admin_referer( 'rr_disk_run_now' );
        self::run();
        wp_safe_redirect( admin_url( 'admin.php?page=rankrepair-disk-cleanup' ) );
        exit;
    }

    /** Bij verwijderen van de plugin. */
    public static function uninstall(): void {
        self::unschedule();
        foreach ( [ self::OPT_CLEANUP_ENABLED, self::OPT_STATUS, self::OPT_LAST_CLEANUP, self::OPT_QUOTA_GB, self::OPT_ALERTED_AT, self::OPT_SEEN, self::OPT_CLEANUP_SINCE, self::OPT_LAST_RUN, self::OPT_KEEP ] as $o ) {
            delete_option( $o );
        }
        delete_transient( 'rr_disk_running' );
    }
}
