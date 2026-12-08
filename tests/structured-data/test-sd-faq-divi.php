<?php
/**
 * FAQ uit Divi-toggles en -accordeons halen (RR_SD_Builder::extract_faq_from_divi).
 * Run: php tests/structured-data/test-sd-faq-divi.php
 */
define('ABSPATH', true);
require __DIR__ . '/../../addons/structured-data/class-sd-builder.php';

$fail = 0;
function ok($cond, $msg) {
    global $fail;
    if (!$cond) { fwrite(STDERR, "FAIL: $msg\n"); $fail++; return; }
    echo "ok: $msg\n";
}
function faq(string $c): array { return RR_SD_Builder::extract_faq_from_divi($c); }

// Zoals op Spoedservice: toggles met een vraag als titel, veel attributen, HTML in het antwoord.
$attrs = 'open_toggle_text_color="#000000" icon_color="#C0202E" toggle_icon="&#xe044;||divi||400" _builder_version="4.21.0" global_colors_info="{}"';
$c = '[et_pb_section][et_pb_row][et_pb_column type="4_4"]'
   . '[et_pb_toggle title="IS CHEMISCHE ONTSTOPPER VEILIG?" ' . $attrs . ']<p>Nee, het tast je leidingen aan.</p>[/et_pb_toggle]'
   . '[et_pb_toggle title="KAN IK ZELF MIJN WC ONTSTOPPEN?" ' . $attrs . ']<p>Ja, met een <strong>plopper</strong>.</p>' . "\n" . '<p>Lukt het niet, bel ons.</p>[/et_pb_toggle]'
   . '[/et_pb_column][/et_pb_row][/et_pb_section]';
$out = faq($c);
ok(count($out) === 2, 'twee toggles met een vraag geven twee FAQ-items');
ok($out[0]['q'] === 'IS CHEMISCHE ONTSTOPPER VEILIG?', 'vraag komt uit het title-attribuut');
ok($out[0]['a'] === 'Nee, het tast je leidingen aan.', 'antwoord zonder HTML');
ok($out[1]['a'] === 'Ja, met een plopper. Lukt het niet, bel ons.', 'HTML en regeleinden in het antwoord worden platte tekst');

// Accordeon-items tellen ook mee.
$c = '[et_pb_accordion][et_pb_accordion_item title="Wat kost een monteur?" open="on"]Vanaf &euro;108 per uur.[/et_pb_accordion_item]'
   . '[et_pb_accordion_item title="Komen jullie ook &#8217;s nachts?"]Ja, 24/7.[/et_pb_accordion_item][/et_pb_accordion]';
$out = faq($c);
ok(count($out) === 2, 'accordeon-items worden ook gelezen');
ok($out[0]['a'] === 'Vanaf €108 per uur.', 'HTML-entiteiten in het antwoord worden omgezet');
ok($out[1]['q'] === 'Komen jullie ook ’s nachts?', 'HTML-entiteiten in de vraag worden omgezet');

// Wat niet meetelt.
ok(faq('[et_pb_toggle title="Openingstijden"]Ma–vr 8–17[/et_pb_toggle]') === [], 'toggle zonder vraagteken is geen FAQ');
ok(faq('[et_pb_toggle title="Waarom?"][/et_pb_toggle]') === [], 'toggle zonder antwoord telt niet');
ok(faq('[et_pb_toggle title="Waarom?"]   <p> </p> [/et_pb_toggle]') === [], 'antwoord met alleen witruimte telt niet');
ok(faq('[et_pb_toggle open="on"]Tekst[/et_pb_toggle]') === [], 'toggle zonder titel telt niet');
ok(faq('<p>Gewone tekst met een vraag?</p>') === [], 'inhoud zonder Divi-modules geeft niets');
ok(faq('') === [], 'lege inhoud geeft niets');

// Geneste shortcodes in het antwoord verdwijnen, de tekst blijft.
$out = faq('[et_pb_toggle title="Waar zitten jullie?"]In heel Nederland. [google_reviews_badge][/et_pb_toggle]');
ok(count($out) === 1 && $out[0]['a'] === 'In heel Nederland.', 'shortcode in het antwoord wordt weggehaald');

// Een gemengde pagina: alleen de vragen.
$out = faq('[et_pb_toggle title="Over ons"]Familiebedrijf.[/et_pb_toggle][et_pb_toggle title="Geven jullie garantie?"]3 maanden.[/et_pb_toggle]');
ok(count($out) === 1 && $out[0]['q'] === 'Geven jullie garantie?', 'van een gemengde pagina komen alleen de vragen mee');

echo $fail ? "$fail FAILED\n" : "ALL PASS\n";
exit($fail ? 1 : 0);
