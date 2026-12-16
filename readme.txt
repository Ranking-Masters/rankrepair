=== RankRepair ===
Contributors: danique
Tags: seo, meta titles, meta descriptions, pagespeed, optimization
Requires at least: 5.8
Tested up to: 6.7
Requires PHP: 7.4
Stable tag: 1.9.17
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Los veelvoorkomende SEO- en performance-problemen op met één klik. Dashboard met PageSpeed integratie en modulaire add-ons.

== Description ==

RankRepair is een modulaire WordPress plugin die veelvoorkomende SEO- en performance-problemen detecteert en je helpt ze met één klik op te lossen.

**Huidige functionaliteiten:**

= Dashboard =
* Google PageSpeed Insights integratie (Performance, Toegankelijkheid, Best Practices, SEO)
* Overzicht van alle problemen met directe koppeling naar de juiste add-on
* Analyse geschiedenis

= Meta Titels & Beschrijvingen =
* Importeer data uit SE Ranking (CSV/Excel)
* Automatische detectie van dubbele titels en beschrijvingen
* Inline bewerken van nieuwe titels en beschrijvingen
* Karakter-teller met kleurindicatie (te kort / goed / te lang)
* Direct toepassen op WordPress pagina's (compatibel met Yoast SEO en Rank Math)
* Filters: Alles, Duplicaten, Te Lang, Te Kort, Ontbrekend, Bewerkt, Toegepast
* Zoekfunctie

**Toekomstige add-ons (binnenkort beschikbaar):**
* Redirects Checker
* Afbeeldingen Optimizer
* Formulieren Tester

= Vereisten =

* WordPress 5.8 of hoger
* PHP 7.4 of hoger
* Google PageSpeed Insights API key (gratis)
* SE Ranking API key (optioneel, voor meta data import)

== Installation ==

1. Upload de `rankrepair` map naar `/wp-content/plugins/`
2. Activeer de plugin via het 'Plugins' menu in WordPress
3. Ga naar RankRepair > Instellingen om je API keys in te vullen
4. Begin met het analyseren en optimaliseren van je website!

== Frequently Asked Questions ==

= Hoe krijg ik een PageSpeed API key? =

Ga naar de Google Cloud Console, maak een project aan en activeer de PageSpeed Insights API. Genereer vervolgens een API key.

= Kan ik de plugin uitbreiden met eigen add-ons? =

Ja! RankRepair is modulair opgebouwd. Je kunt eenvoudig nieuwe add-ons toevoegen door de RR_Addon_Base class te extenden.

== Changelog ==

= 1.9.17 =
* Nieuwe route `GET rankrepair/v1/products` voor de productdata-audit in Level 4: sku, gtin, titel, url, prijs, actieprijs, voorraad en het moment waarop de winkel het product wijzigde. Varianten krijgen een eigen regel met `variant_van`. Gepagineerd (standaard 100, maximaal 500) en dezelfde Bearer-controle als de andere agent-routes.
* Alleen lezen en alleen productgegevens: geen bestellingen, geen klanten. Een leeg veld blijft leeg — er wordt niets afgeleid of aangevuld. Zonder WooCommerce geeft de route `ondersteund: false`, wat iets anders is dan een winkel zonder producten.

= 1.9.16 =
* Structured data: nooit meer een Product zonder offers (Search Console: "'offers', 'review' of 'aggregateRating' moet zijn gespecificeerd" en "'hasVariant.offers', …"). Een product zonder prijs wordt in de ItemList een gewoon lijstitem; varianten zonder prijs vallen weg uit de ProductGroup, en zonder varianten komt er geen ProductGroup; op een productpagina zonder prijs geeft RankRepair geen Product.
* Geen verzonnen SKU meer ('product-ID' of categorieslug): alleen een echte WooCommerce-SKU. {{children_variants}} en {{children_variants_rich}} zijn altijd leeg (geen €0 of verzonnen InStock meer); de sleutel valt weg.
* Nieuwe instelling "Product van WooCommerce als basis" (standaard uit): geen eigen Product als WooCommerce er al een uitgeeft, dus geen tegenstrijdige voorraad meer.
* Nieuwe sectie "Productgegevens (Google)" (alleen met WooCommerce, alles standaard uit): retourbeleid (ook op de Organization), verzending (handmatig of uit eenduidige WooCommerce-verzendzones), merk, GTIN en optioneel ongeldige SKU's weglaten. Aanvullingen op het Product van RankRepair én van WooCommerce; wat er al staat blijft staan. Een leeg veld geeft niets.
* Structured Data → Product: lijst met producten waarvan de SKU een spatie, niet-ASCII-teken, streepje aan het eind of meer dan 50 tekens heeft, met links. SKU's worden nooit automatisch aangepast.

= 1.9.15 =
* Nieuwe add-on "Schijfruimte & backups": meet hoeveel ruimte de site gebruikt (balk: site / backups / vrij) en mailt dev@rankingmasters.nl bij 50% van het pakket.
* Opruimen van backups op de server zelf (UpdraftPlus, All-in-One, Duplicator, WPvivid, BackWPup, losse SQL-dumps, claude-backups) na 14 dagen. Staat standaard UIT; host-backups (Kinsta, Hostinger) worden nooit aangeraakt.
* Veiligheid: alleen bekende backupplekken, inhoudscontrole (het bestand moet echt een zip/gzip/SQL/... zijn), 14 dagen pas vanaf het aanzetten, knop "Bewaren" per backup, klokcontrole, geen symlinks, nooit .htaccess/index-bestanden. Uit te zetten met RR_DISK_DISABLE.

= 1.9.14 =
* Structured data: FAQPage wordt nu ook gemaakt van Divi-toggles en -accordeons met een vraag als titel (eindigt op een vraagteken). Op Divi-sites kwam er eerder nooit een FAQPage.
* Inspector: FAQPage staat alleen nog bij "aan te vullen" als er echt een FAQ op de pagina staat; anders legt hij uit waar de FAQ moet staan, met een knop naar de pagina (in plaats van naar de instellingen, waar FAQPage al aan stond).
* ACF-repeater "faqs": de velden vraag/antwoord werken nu ook (naast question/answer).

= 1.9.13 =
* Nieuw: PHP-workers meten voor Level 4. Per verzoek wordt start/eindtijd in een afgeschermde map in uploads gelogd (meten kan een verzoek nooit breken); elke 5 minuten stuurt een cron de bezetting per minuut naar Level 4, waar overbelasting zichtbaar wordt en een melding kan volgen. Werkt alleen op sites die aan Level 4 gekoppeld zijn; uit te zetten in het Level 4-agentscherm of met RR_PHP_WORKERS_DISABLE.
* Malwarescan: WordPress-corebestanden in de webroot worden niet meer op patronen gescand (de checksums dekken ze, wp-config.php wordt wel gescand); uploads van WP-Optimize, Sucuri, Mailchimp for WP en WPForms staan op de allowlist.
* Interne links: de scanner neemt standaard alleen blogberichten mee (geen pagina's zoals bedankt- en formulierpagina's; aan te passen met de filter rr_internal_links_post_types) en slaat noindex-content (Yoast) over (uit te zetten met rr_internal_links_exclude_noindex).

= 1.9.12 =
* Nieuw: optionele instelling "WooCommerce BreadcrumbList uitzetten" (standaard uit, alleen zichtbaar met WooCommerce). Haalt de losse BreadcrumbList-JSON-LD van WooCommerce weg, bijvoorbeeld als Yoast er al een uitgeeft; de zichtbare broodkruimel blijft staan. De inspector toont een hint als er twee BreadcrumbLists staan, waarvan één van WooCommerce.

= 1.9.11 =
* Nieuw: Formulieren Tester ondersteunt JetFormBuilder. De formulieren worden gevonden met hun velden en de pagina waarop ze staan, en de test doet een live inzending met voorbeelddata plus een inzending met lege verplichte velden. Nonce, CSRF, honeypot en captcha van JetFormBuilder worden alleen voor het test-request uitgezet (met een eenmalige token); de veldvalidatie blijft actief. Let op: een test verstuurt de mails en acties die in het formulier staan, naar de ontvanger die daar is ingesteld.
* Nieuw: optionele instelling "Yoast als basis: dubbele schema's weglaten" (standaard uit). Staat die aan, dan laat RankRepair zijn eigen Organization, BreadcrumbList en WebSite weg als Yoast ze al uitgeeft, zodat er geen dubbele @id's of breadcrumbs meer zijn. Vereist Yoast SEO.

= 1.9.10 =
* Nieuw: optionele instelling "Productlijst in het CollectionPage-blok van Yoast" (standaard uit). Een ProductGroup is bedoeld voor één product in varianten, niet voor een categorie met losse producten. Staat de instelling aan, dan krijgt het CollectionPage-blok dat Yoast al uitgeeft op een productcategorie een lijst (ItemList) met de subcategorieën, of bij een categorie zonder subcategorieën de producten met prijs en voorraad (maximaal 50). RankRepair bouwt dan geen eigen ProductGroup meer, en er komt geen tweede CollectionPage bij. Werkt alleen met Yoast SEO en WooCommerce. Een ProductGroup in je eigen template blijft staan, en een CollectionPage in je eigen template zorgt voor een dubbele.
* Nieuw: optionele instelling "Gedeelde categoriefoto negeren bij {{term_image}}" (standaard uit). Staat dezelfde categoriefoto op meerdere categorieën, dan valt {{term_image}} voor die categorieën terug op de grootste subcategorie of het eerste product, zodat niet alle categoriepagina's dezelfde afbeelding in het schema krijgen.
* Nieuw: optionele instelling "L1-template als terugval voor L2 en L3" (standaard uit). Heeft een categorie van niveau 2 of 3 geen eigen template, dan wordt de L1-template gebruikt in plaats van niets.
* Wijziging: de melding in de inspector over dezelfde categoriefoto op meerdere categorieën verschijnt alleen nog op sites die {{term_image}} of de Yoast-afbeeldingsinstellingen gebruiken, en toont geen hoofd- en subcategorie-paren meer (daar is dezelfde foto normaal).

= 1.9.9 =
* Nieuw: optionele instelling "Yoast schema-afbeelding gelijk aan de social image" (standaard uit). Yoast kiest in zijn schema zelf een afbeelding voor een categorie (meestal de eerste productfoto), los van de og:image. Staat de instelling aan, dan krijgt de hoofdafbeelding in het Yoast-schema van categorieën dezelfde afbeelding als de og:image: de social image uit Yoast als die is ingesteld, anders de categorieafbeelding (als "Yoast social image voor categorieën" aan staat). Een graaf zonder hoofdafbeelding blijft ongewijzigd en het logo wordt niet aangepast.
* Nieuw: de inspector van Structured Data meldt wanneer dezelfde WooCommerce-categorieafbeelding op meerdere categorieën staat, met links naar de categorieën. Het is alleen een melding, er wordt niets aangepast.

= 1.9.8 =
* Fix: Structured Data — automatisch opgebouwde schema's (Organization, WebSite, BreadcrumbList, Product, ProductGroup, FAQPage) laten lege waarden voortaan weg. Voorheen gaf de ProductGroup van een categorie zonder beschrijving `"description": ""`. Waarden als 0, "0" en false blijven staan. Een eigen JSON-LD wordt niet aangepast.

= 1.9.7 =
* Fix: Structured Data — het dashboardscherm van de inspector gaf in 1.9.6 een fatale fout ("Undefined variable $types", "array_keys(): Argument #1 must be of type array") door de nieuwe waarschuwing voor vaste afbeeldingen in templates. De website zelf werd er niet door geraakt, alleen het beheerscherm Structured Data. Opgelost, met een test die het scherm echt rendert.

= 1.9.6 =
* Nieuw: Structured Data — placeholder `{{term_image}}` voor de afbeelding van een categorie. Volgorde: WooCommerce-thumbnail van de categorie; ontbreekt die of is het een logo, dan de afbeelding van de grootste subcategorie, daarna het eerste product. Logo's worden herkend via het RankRepair-logo, het Yoast-bedrijfslogo, het thema-logo, de site-icon en een bestandsnaam met "logo". Het resultaat wordt per categorie bewaard en bij wijzigingen vernieuwd.
* Nieuw: Structured Data — placeholders die leeg uitkomen laten de hele key weg uit de JSON-LD (geen `"image": ""` meer). Ook een leeg ImageObject-omhulsel en lege lijsten verdwijnen. Templates zonder lege placeholder blijven ongewijzigd.
* Nieuw: Structured Data — placeholder `{{org_logo}}`. De voorbeeldtemplates hebben bij Organization alleen het logo; de ProductGroup (L2/L3) en de blogcategorie-CollectionPage gebruiken `{{term_image}}`.
* Wijziging: de automatisch opgebouwde Organization toont de vaste bedrijfsafbeelding (`rr_sd_org_image`) niet meer op categoriepagina's, alleen het logo. Terug te zetten met het filter `rr_sd_org_image_on_term_pages`.
* Nieuw: Structured Data — waarschuwing in de inspector als een template die voor meerdere pagina's geldt (categorie, product, pagina, bericht, "alle pagina's") een vaste afbeelding bevat.
* Nieuw: optionele instelling "Yoast social image voor categorieën" (standaard uit). Categorieën zonder eigen social image in Yoast krijgen de categorieafbeelding als og:image; een in Yoast ingestelde afbeelding wordt nooit overschreven.
* Fix: Structured Data — categoriepagina's met veel producten konden het PHP-geheugen overschrijden zodra een eigen JSON was opgeslagen. Placeholders worden nu alleen gebouwd als de template ze gebruikt, en hasVariant gebruikt een lichte productquery zonder volledige postmeta. Bij categorieën met meer dan 50 producten kan bij gelijke menu_order één product van plek wisselen in hasVariant.

= 1.9.5 =
* Fix: Malware-scan — WebP/AVIF-beeldconversieregels (ShortPixel e.d.) in .htaccess worden niet meer als `cloaked_redirect` gemeld. Een regel met een User-Agent/Accept-conditie die alleen foto.jpg naar foto.jpg.webp/.avif herschrijft is geen cloaking. Echte cloaking (redirect, extern doel, R/P-flag, ander doel dan een beeld) blijft kritiek. Alle UA/referer-gebonden regels worden nu beoordeeld, niet alleen de eerste.

= 1.9.4 =
* Nieuw: Structured Data — `rr_sd_graph`-filter waarmee een thema per pagina nodes aan de bestaande @graph kan toevoegen, in plaats van een los <script> in de head. Voorheen was alleen site-brede JSON per contexttype mogelijk. De filter krijgt de paginacontext mee (`type`, `post_id`, enz.) en voegt uit zichzelf niets toe — bestaande sites veranderen dus niet.

= 1.9.3 =
* Nieuw: Image Optimizer — afbeeldingen uitsluiten van optimalisatie (bv. teamfoto's/handtekeningen die nooit gecomprimeerd/geconverteerd mogen worden). Uitsluiten per rij of in bulk vanuit de hoofdtabel, een overzicht met terugzet-mogelijkheid (los of in bulk), en handmatig toevoegen via de media-bibliotheek.
* Fix: Image Optimizer — de instellingenbalk en de tabel waren op smalle schermen niet horizontaal scrollbaar, waardoor rechterkolommen (Status, Optimaliseer, Uitsluiten) onbereikbaar konden zijn.
* Fix: Image Optimizer — "Optimaliseer alles (N)" en de statkaart "Nog te optimaliseren" konden een ander aantal tonen dan de daadwerkelijke lijst; beide zijn nu altijd consistent met wat er verwerkt wordt.

= 1.9.2 =
* Fix: malware-scan meldde ten onrechte "verdacht PHP-bestand" voor macOS zip-metadata (__MACOSX/._*) die na een migratie via een op een Mac gemaakte/uitgepakte back-up in uploads terecht was gekomen. Deze AppleDouble-bestanden bevatten geen uitvoerbare code en worden nu genegeerd.

= 1.9.1 =
* Fix: malware-scan meldde ten onrechte "cloaking" bij elke user-agent/referer-conditionele RewriteRule in .htaccess, ook zonder daadwerkelijke substitutie — LiteSpeed Cache's eigen mobile/webp-vary-blokken triggerden dit. Vereist nu een echte substitutie/redirect voordat het als cloaking gemeld wordt.
* Fix: malware-scan meldde ten onrechte "verdacht PHP-bestand" voor bekende databestanden van Sucuri Security (uploads/sucuri/) en MC4WP: Mailchimp for WP (uploads/mailchimp-for-wp/debug-log.php). Toegevoegd aan de allowlist.

= 1.9.0 =
* Interne Links fase 2: goedgekeurde suggesties worden nu echt in de content geplaatst.
* Werkt in Gutenberg, de klassieke editor en Elementor via één gedeelde content-laag; uitbreidbaar met de filter `rr_il_content_adapters`.
* 17 deterministische controles voor plaatsing (zelf-links, ankervorm, intro-alinea, eerste zin, topic-match, linkdichtheid, anker-overoptimalisatie, anker-ambiguïteit, verzonnen claims, tekstintegriteit).
* Eén ankertekst wijst naar één bestemming, en ankers die grammaticaal een zinsbegin zijn worden geweigerd — getoetst op de echte content van rankingmasters.nl.
* Fix: het standaard OpenRouter-model stond op google/gemini-2.0-flash-001, dat niet meer bestaat; wie het modelveld leeg liet kreeg een foutmelding. Nu google/gemini-3.8-flash.
* AI-aanroepen sturen `reasoning: low` mee en hebben een ruimer tokenbudget. Redeneermodellen besteden een deel van hun budget aan denkwerk; met de oude 300 tokens kwam er bij zo'n model niets uit, en de rekening was 39x hoger.
* Fix: add-ons worden op 'init' geladen in plaats van bij 'plugins_loaded', zodat WordPress geen "textdomain te vroeg geladen"-notice meer geeft.
* Drie plaatsingsmodi: bestaande woorden linken, zin minimaal herschrijven, korte bijzin toevoegen. Zonder AI-key werkt de eerste modus volledig.
* Elke geplaatste link is per stuk terug te draaien, ook nadat de pagina daarna is bewerkt. WordPress bewaart een revisie van elke wijziging.
* Nieuw Data-scherm met een 3D-linkgraaf en profielmetingen (spreiding, ankerdiversiteit, dichtheid, wederkerigheid).
* Suggesties staan nu in een tabel in plaats van een transient, en zijn te beoordelen, te bewerken en te exporteren.
* Prestaties: de scan bouwt een tekstindex per post, zodat relevantie bepalen niet meer elke pagina opnieuw inleest.

= 1.8.1 =
* Fix: malware-scan meldde ten onrechte "gewijzigd core-bestand" voor wp-includes/version.php op niet-Engelstalige sites — dit bestand verschilt legitiem per taal-build (locale-checksum vs. de daadwerkelijk geïnstalleerde en_US-kernbestanden). Wordt nu ook tegen de en_US-checksum gecontroleerd voordat het als wijziging gerapporteerd wordt.
* Fix: malware-scan meldde ten onrechte "verdacht PHP-bestand" voor de WP-Optimize ServerSignature-zelftest (uploads/wpo/server-signature/on|off/test.php). Toegevoegd aan de allowlist voor bekende-legitieme uploads-paden.

= 1.8.0 =
* Interne Links fase 1: detectie van pagina's met 0 of 1 inkomende interne link, plus linksuggesties met ankertekst.

= 1.6.1 =
* Image Optimizer fix: na WebP-conversie worden hardcoded afbeeldings-URL's in post-content automatisch omgeschreven naar de nieuwe .webp-URL. Voorheen bleef het originele (verwijderde) .png/.jpg in content staan → 404 op afbeeldingen.

= 1.2.0 =
* Security: escaping verbeterd in admin pagina's (esc_url, esc_attr)
* Security: model-naam URL-geëncodeerd bij Google AI Studio API aanroepen
* Security: sslverify loopback request via WordPress filter (https_local_ssl_verify)
* Betrouwbaarheid: scan en import gebruiken nu een database-transactie (DELETE + COMMIT/ROLLBACK)
* Bug: inline database-migratie verwijderd uit save_meta AJAX handler
* Bug: post_id validatie toegevoegd aan delete_meta
* Bug: H1 extractie in WordPress scan gebruikt nu dezelfde logica als loopback fetch (inclusief Elementor/ACF)
* Performance: post_content niet meer dubbel opgeladen in meta-manager query
* Post types nu uitbreidbaar via rr_scan_post_types filter
* Inline JavaScript verplaatst van settings pagina naar admin-script.js
* Versienummer gesynchroniseerd in plugin header en readme

= 1.0.0 =
* Eerste release
* Dashboard met PageSpeed Insights integratie
* Meta Titels & Beschrijvingen add-on met SE Ranking import
