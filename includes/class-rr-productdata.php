<?php
/**
 * Productdata uit de shop, zoals de winkel hem zelf kent.
 *
 * De productdata-audit in Level 4 vergelijkt nu vier lagen: de feed, Merchant Center, de
 * structured data en de zichtbare pagina. De feed is daarvan de bovenste, maar die is zelf
 * al een afgeleide — Channable trekt uit de shop, past feedregels toe, en wat er dan
 * uitkomt vergelijken wij. Drie dingen zijn daardoor principieel onzichtbaar:
 *
 *  - producten die de feed niet haalt; die staan wel in de winkel maar nergens anders;
 *  - wat de feedregels doen met een titel of een prijs;
 *  - de prijs en voorraad van dit moment, in plaats van die van de laatste feedbouw.
 *
 * Deze klasse levert die bovenste laag: wat de winkel zélf zegt. Geen oordeel, geen
 * bewerking — alleen uitlezen. Het vergelijken gebeurt in Level 4, want daar liggen de
 * andere lagen al.
 *
 * **Alleen uitlezen, nooit schrijven.** En alleen productgegevens: geen bestellingen, geen
 * klanten, geen e-mailadressen. Wat hier niet in staat, kan ook niet lekken.
 *
 * Vandaag kent deze verzamelaar WooCommerce. Een andere shop geeft `ondersteund() === false`
 * en een lege lijst; dat is iets anders dan een winkel zonder producten, en de route zegt
 * dat verschil ook.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class RR_Productdata {

    /** Hoeveel producten één aanroep maximaal teruggeeft. Een shop met 45.000 producten
     *  (Windy Fight Gear) moet in stukken kunnen, anders loopt de site of de ontvanger vast. */
    const MAX_PER_PAGINA      = 500;
    const STANDAARD_PER_PAGINA = 100;

    /** Draait hier een winkel die we kunnen uitlezen? */
    public static function ondersteund(): bool {
        return class_exists( 'WooCommerce' ) && function_exists( 'wc_get_products' );
    }

    /** Welke winkelsoftware dit is. Level 4 wil per klant weten waar de laag vandaan komt. */
    public static function platform(): string {
        if ( ! self::ondersteund() ) {
            return 'onbekend';
        }
        return defined( 'WC_VERSION' ) ? 'woocommerce ' . WC_VERSION : 'woocommerce';
    }

    /** Het totaal, zodat de ontvanger weet hoeveel pagina's er komen. */
    public static function tel(): int {
        if ( ! self::ondersteund() ) {
            return 0;
        }
        $ids = wc_get_products( [
            'status'   => 'publish',
            'limit'    => -1,
            'return'   => 'ids',
            'orderby'  => 'ID',
            'order'    => 'ASC',
        ] );
        return is_array( $ids ) ? count( $ids ) : 0;
    }

    /**
     * Eén pagina producten, inclusief de varianten van een variabel product.
     *
     * Varianten krijgen een eigen regel met hun eigen sku, prijs en voorraad, en verwijzen
     * via `variant_van` naar het hoofdproduct. Dat is nodig om te kunnen matchen: de feed
     * kent varianten als losse regels, vaak met een queryparameter in de URL, terwijl de
     * winkel ze als kinderen van één product bewaart.
     */
    public static function verzamel( int $pagina = 1, int $per_pagina = self::STANDAARD_PER_PAGINA ): array {
        if ( ! self::ondersteund() ) {
            return [];
        }
        $pagina     = max( 1, $pagina );
        $per_pagina = max( 1, min( self::MAX_PER_PAGINA, $per_pagina ) );

        $producten = wc_get_products( [
            'status'  => 'publish',
            'limit'   => $per_pagina,
            'page'    => $pagina,
            'orderby' => 'ID',
            'order'   => 'ASC',
        ] );
        if ( ! is_array( $producten ) ) {
            return [];
        }

        $uit = [];
        foreach ( $producten as $product ) {
            if ( ! is_object( $product ) || ! method_exists( $product, 'get_id' ) ) {
                continue;
            }
            $uit[] = self::rij( $product );
            // Varianten horen erbij: zij dragen de prijs en voorraad die de feed uitstuurt.
            if ( method_exists( $product, 'get_children' ) && $product->is_type( 'variable' ) ) {
                foreach ( (array) $product->get_children() as $kind_id ) {
                    $kind = wc_get_product( $kind_id );
                    if ( $kind && method_exists( $kind, 'get_id' ) ) {
                        $uit[] = self::rij( $kind, (int) $product->get_id() );
                    }
                }
            }
        }
        return $uit;
    }

    /**
     * Eén product als platte regel.
     *
     * Een leeg veld blijft leeg. Er wordt hier niets afgeleid of aangevuld: zou deze laag
     * een ontbrekende GTIN zelf invullen, dan verdwijnt precies de afwijking die we zoeken.
     */
    private static function rij( $p, int $variant_van = 0 ): array {
        $prijs      = self::bedrag( method_exists( $p, 'get_regular_price' ) ? $p->get_regular_price() : '' );
        $actieprijs = self::bedrag( method_exists( $p, 'get_sale_price' ) ? $p->get_sale_price() : '' );

        return [
            'id'            => (int) $p->get_id(),
            'variant_van'   => $variant_van ?: null,
            'sku'           => self::tekst( method_exists( $p, 'get_sku' ) ? $p->get_sku() : '' ),
            'gtin'          => self::tekst( method_exists( $p, 'get_global_unique_id' ) ? $p->get_global_unique_id() : '' ),
            'titel'         => self::tekst( method_exists( $p, 'get_name' ) ? $p->get_name() : '' ),
            'url'           => method_exists( $p, 'get_permalink' ) ? (string) $p->get_permalink() : '',
            'prijs'         => $prijs,
            'actieprijs'    => $actieprijs,
            'valuta'        => function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : '',
            'voorraad'      => self::tekst( method_exists( $p, 'get_stock_status' ) ? $p->get_stock_status() : '' ),
            'voorraad_aantal' => method_exists( $p, 'get_stock_quantity' ) && $p->get_stock_quantity() !== null
                ? (int) $p->get_stock_quantity()
                : null,
            'type'          => method_exists( $p, 'get_type' ) ? (string) $p->get_type() : '',
            'bijgewerkt'    => self::moment( $p ),
        ];
    }

    /** Bedragen als tekst, want een float maakt van 19,99 soms 19,989999. Leeg blijft null. */
    private static function bedrag( $waarde ): ?string {
        $waarde = trim( (string) $waarde );
        return $waarde === '' ? null : $waarde;
    }

    private static function tekst( $waarde ): ?string {
        $waarde = trim( (string) $waarde );
        return $waarde === '' ? null : $waarde;
    }

    /** Wanneer de winkel dit product voor het laatst wijzigde. Daarmee is te zien of een
     *  feed achterloopt: een prijs van vanmorgen tegenover een feed van gisteravond. */
    private static function moment( $p ): ?string {
        if ( ! method_exists( $p, 'get_date_modified' ) ) {
            return null;
        }
        $datum = $p->get_date_modified();
        if ( ! $datum || ! is_object( $datum ) || ! method_exists( $datum, 'date' ) ) {
            return null;
        }
        return (string) $datum->date( 'c' );
    }

    /** Schrijft RankRepair zelf de Product-markup op deze site?
     *
     *  Level 4 moet dat weten voordat iemand een conclusie trekt: staat de markup er dankzij
     *  deze plugin, dan zegt "markup aanwezig" niets over wat de shop zelf levert. */
    public static function markup_door_rankrepair(): bool {
        return get_option( 'rr_sd_enabled', '1' ) === '1';
    }
}
