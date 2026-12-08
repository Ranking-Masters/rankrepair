<?php
/**
 * Schijfruimte & backups — add-on.
 *
 * Meet elke nacht de grootte van de site (WordPress-map + database), mailt bij
 * 50% van het pakket naar dev@rankingmasters.nl en ruimt — als dat per site is
 * aangezet — backupbestanden op die ouder zijn dan 14 dagen. Backups van de host
 * (Kinsta, Hostinger e.d.) worden nooit aangeraakt. Zie class-rr-disk-cleanup.php.
 *
 * Add-on uit (dashboard) = niets meten, niets mailen, niets opruimen.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-rr-disk-cleanup.php';

class RR_Addon_Disk_Cleanup extends RR_Addon_Base {

    protected function init(): void {
        $this->slug        = 'disk-cleanup';
        $this->name        = __( 'Schijfruimte & backups', 'rankrepair' );
        $this->description = __( 'Meet de grootte van de site, mailt bij 50% van het pakket en ruimt oude backups op.', 'rankrepair' );
        $this->icon        = 'dashicons-database';
        RR_Disk_Cleanup::boot();
    }

    public function get_stats(): array {
        // Dashboard: geen getal tonen ("pagina's" past hier niet) → "Actief".
        return [ 'total' => 0, 'issues' => 0 ];
    }

    public function render_page(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        $this->render_header(
            $this->name,
            __( 'Grootte van de site, oude backups opruimen en een mail bij 50% van het pakket.', 'rankrepair' )
        );
        echo '<div class="rr-card"><div class="rr-card-body">';
        RR_Disk_Cleanup::render_admin_section( false );
        echo '</div></div>';
        $this->render_footer();
    }
}

new RR_Addon_Disk_Cleanup();
