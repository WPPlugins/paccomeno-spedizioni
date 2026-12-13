<?php
/**
 * Plugin Name:       PaccoMeno Spedizioni
 * Plugin URI:        https://paccomeno.it/account/#plugin
 * Description:       Il costo di spedizione vero nel carrello di WooCommerce: mette i prodotti nelle tue scatole e chiede a PaccoMeno il prezzo dal tuo CAP al CAP del cliente. Con il tuo ricarico, e il CAP anche nella pagina del prodotto.
 * Version:           2.3.1
 * Author:            PaccoMeno
 * Author URI:        https://paccomeno.it/
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * WC requires at least: 7.0
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       paccomeno-spedizioni
 */

// Come funziona (2.0, 01/12/2026), come i plugin dei corrieri:
// 1. al carrello mette i prodotti nelle scatole del negozio, guardando peso e misure di ogni prodotto: ne escono i colli;
// 2. chiede a paccomeno.it il prezzo vero di quei colli, dal CAP del negozio al CAP del cliente (un secondo circa;
//    la stessa domanda resta in memoria sei ore, qui e sul server);
// 3. se paccomeno.it non risponde in 6 secondi, o i colli sono piu' di 5, usa il listino del giorno (nove fasce di
//    peso, scaricato una volta al giorno) sul peso tassabile di ogni collo; se manca anche quello, il prezzo di riserva.
// Al server arrivano chiave, i due CAP e peso e misure dei colli: nessun nome, indirizzo o prodotto.
// 2.2.0 (12/12/2026): nella pagina dell'ordine il bottone «Spedisci con PaccoMeno». Solo quando il negoziante lo
// preme, partono anche nome, indirizzo, telefono ed email del destinatario di quell'ordine (vedi in fondo).

if (!defined('ABSPATH')) {
    exit;
}

define('PACCOMENO_VERSIONE', '2.3.1');
define('PACCOMENO_API', 'https://paccomeno.it/plugin-api.php');
define('PACCOMENO_API_PREZZO', 'https://paccomeno.it/plugin-prezzo.php');
define('PACCOMENO_API_SPEDISCI', 'https://paccomeno.it/plugin-spedisci.php');
define('PACCOMENO_FASCE', [1, 2, 3, 5, 10, 20, 30, 50, 70]);
define('PACCOMENO_OPZ', 'paccomeno_impostazioni');
define('PACCOMENO_LISTINO', 'paccomeno_listino');
define('PACCOMENO_COLLI_MAX', 5);      // oltre, il server non da' un prezzo unico: si somma il listino collo per collo
define('PACCOMENO_KG_COLLO', 30);      // una scatola non si riempie oltre: molti servizi economici si fermano a 30 kg
define('PACCOMENO_RIEMPIMENTO', 0.85); // lo spazio di una scatola che si usa davvero: il resto sono vuoti e imbottitura
define('PACCOMENO_CM3_KG', 4000);      // prodotto senza misure: lo spazio si stima dal peso, 4 litri per chilo
define('PACCOMENO_SCATOLE_DEF', "Busta 30×20×5\nPiccola 30×20×15\nMedia 40×30×20\nGrande 50×40×25\nMolto grande 60×40×40\nMaxi 60×50×50");

// 2.1.0: le impostazioni prima si chiamavano pms_*. Chi aveva lo zip di paccomeno.it le ritrova.
function paccomeno_migra(): void
{
    foreach (['pms_impostazioni' => PACCOMENO_OPZ, 'pms_listino' => PACCOMENO_LISTINO, 'pms_ripieghi' => 'paccomeno_ripieghi'] as $vecchia => $nuova) {
        $v = get_option($vecchia, null);
        if ($v !== null) {
            if (get_option($nuova, null) === null) {
                update_option($nuova, $v, false);
            }
            delete_option($vecchia);
        }
    }
    if (wp_next_scheduled('pms_aggiorna_giorno')) {
        wp_clear_scheduled_hook('pms_aggiorna_giorno');
        if (!wp_next_scheduled('paccomeno_aggiorna_giorno')) {
            wp_schedule_event(time() + 300, 'daily', 'paccomeno_aggiorna_giorno');
        }
    }
}
add_action('admin_init', 'paccomeno_migra');

// Gli ordini si leggono e si segnano solo con i metodi di WC_Order: compatibile con le tabelle ordini HPOS e con
// carrello e checkout a blocchi.
add_action('before_woocommerce_init', function () {
    if (class_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil')) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__, true);
    }
});

function paccomeno_opz(): array
{
    $o = wp_parse_args((array) get_option(PACCOMENO_OPZ, []), [
        'chiave'   => '',
        'cap'      => '',
        'ricarico' => '1',
        'tondo'    => '90',
        'peso_def' => '1',
        'scatole'  => PACCOMENO_SCATOLE_DEF,
        'punto'    => '0',
        'riserva'  => '',
        'scheda'   => '1',
        'dove'     => '',
    ]);
    // Dove il cliente vede il prezzo: «tutti» = anche nella pagina del prodotto, col riquadro del CAP;
    // «cassa» = solo al checkout, dove WooCommerce lo calcola da solo dal CAP dell'indirizzo.
    // Fino alla 2.2.0 c'era la spunta «scheda»: chi l'aveva tolta resta su «cassa».
    if (!in_array($o['dove'], ['tutti', 'cassa'], true)) {
        $o['dove'] = $o['scheda'] === '0' ? 'cassa' : 'tutti';
    }
    return $o;
}

function paccomeno_num($v): float
{
    return (float) str_replace(',', '.', (string) $v);
}

// CAP di Sicilia (90-98) e Sardegna (07-09).
function paccomeno_isole(string $cap): bool
{
    $p = (int) substr($cap, 0, 2);
    return strlen($cap) === 5 && (($p >= 90 && $p <= 98) || ($p >= 7 && $p <= 9));
}

// Il prezzo da chiedere: costo + ricarico, poi arrotondato a ,90 / ,50 / niente. Tutto in centesimi.
function paccomeno_prezzo(int $cent): int
{
    $o = paccomeno_opz();
    $t = $cent + (int) round(paccomeno_num($o['ricarico']) * 100);
    if ($o['tondo'] === '90') {
        $e = intdiv($t, 100) * 100 + 90;
        return $t <= $e ? $e : $e + 100;
    }
    if ($o['tondo'] === '50') {
        return (int) ceil($t / 50) * 50;
    }
    return $t;
}

// Il costo di listino per un collo di $kg tassabili: il piu' basso fra le fasce che lo reggono. Capita che una fascia
// piu' pesante costi meno (il 01/12/2026 da 40018: 1 kg 8,40 €, 2 kg 8,10 €).
function paccomeno_costo(array $fasce, float $kg, bool $isole): ?int
{
    $m = null;
    foreach ($fasce as $f => $p) {
        if ($kg <= (float) $f) {
            $c = ($isole && isset($p['isole'])) ? (int) $p['isole'] : (int) $p['casa'];
            $m = $m === null ? $c : min($m, $c);
        }
    }
    return $m;
}

// --- Le scatole del negozio: una per riga, «Nome L×W×H» in cm ---
function paccomeno_scatole(): array
{
    $out = [];
    foreach (preg_split('/\r?\n/', (string) paccomeno_opz()['scatole']) as $riga) {
        if (!preg_match_all('/\d+(?:[.,]\d+)?/', $riga, $m) || count($m[0]) < 3) {
            continue;
        }
        $d = array_map('paccomeno_num', array_slice($m[0], 0, 3));
        if (min($d) < 1 || max($d) > 200) {
            continue;
        }
        rsort($d);
        $nome = trim((string) preg_replace('/\d.*$/u', '', $riga), " \t-:");
        $out[] = ['nome' => $nome !== '' ? $nome : implode('×', $d), 'd' => $d, 'v' => $d[0] * $d[1] * $d[2]];
    }
    usort($out, function ($a, $b) {
        return $a['v'] <=> $b['v'];
    });
    return $out;
}

// Un prodotto (o una variante) come lo vede il corriere: kg e le tre misure in cm dalla piu' lunga, o null se mancano.
function paccomeno_articolo($p): array
{
    $kg = (float) wc_get_weight((float) $p->get_weight(), 'kg');
    if ($kg <= 0) {
        $kg = max(0.05, paccomeno_num(paccomeno_opz()['peso_def']));
    }
    $d = [(float) $p->get_length(), (float) $p->get_width(), (float) $p->get_height()];
    if (min($d) > 0) {
        $d = array_map(function ($x) {
            return (float) wc_get_dimension($x, 'cm');
        }, $d);
        rsort($d);
        return ['kg' => $kg, 'd' => $d, 'v' => $d[0] * $d[1] * $d[2]];
    }
    return ['kg' => $kg, 'd' => null, 'v' => $kg * PACCOMENO_CM3_KG];
}

// Mette gli articoli nelle scatole (a volume, come lo «Speed Packer» dei plugin dei corrieri): i piu' grandi per
// primi, ognuno nella prima scatola aperta dove entra di misure, di spazio e di peso; se non entra, se ne apre una
// nuova, la piu' piccola che lo contiene. Un articolo che non entra in nessuna scatola parte da solo con le sue misure.
// Alla fine ogni scatola si rimpicciolisce alla piu' piccola che regge quello che c'e' dentro.
// Ritorna i colli [kg, l, w, h, nome] o null se un articolo da solo supera 70 kg o 200 cm.
function paccomeno_colli(array $art, array $scatole): ?array
{
    usort($art, function ($a, $b) {
        return $b['v'] <=> $a['v'];
    });
    $entra = function (array $s, array $max, float $v): bool {
        return $max[0] <= $s['d'][0] && $max[1] <= $s['d'][1] && $max[2] <= $s['d'][2] && $v <= $s['v'] * PACCOMENO_RIEMPIMENTO;
    };
    $aperte = [];
    $soli = [];
    foreach ($art as $a) {
        $da = $a['d'] ?: [0, 0, 0];
        $messo = false;
        foreach ($aperte as &$c) {
            $max = [max($c['max'][0], $da[0]), max($c['max'][1], $da[1]), max($c['max'][2], $da[2])];
            if ($c['kg'] + $a['kg'] <= PACCOMENO_KG_COLLO && $entra($scatole[$c['s']], $max, $c['v'] + $a['v'])) {
                $c['kg'] += $a['kg'];
                $c['v'] += $a['v'];
                $c['max'] = $max;
                $messo = true;
                break;
            }
        }
        unset($c);
        if ($messo) {
            continue;
        }
        // Prima di aprire una scatola nuova, si prova a passare una aperta a una più grande: un collo grande costa
        // quasi sempre meno di due piccoli, ed è come impacchetta una persona.
        $meglio = null;
        foreach ($aperte as $k => $c) {
            if ($c['kg'] + $a['kg'] > PACCOMENO_KG_COLLO) {
                continue;
            }
            $max = [max($c['max'][0], $da[0]), max($c['max'][1], $da[1]), max($c['max'][2], $da[2])];
            foreach ($scatole as $i => $s) {
                if ($entra($s, $max, $c['v'] + $a['v'])) {
                    if ($meglio === null || $s['v'] < $scatole[$meglio[1]]['v']) {
                        $meglio = [$k, $i, $max];
                    }
                    break;
                }
            }
        }
        if ($meglio !== null) {
            [$k, $i, $max] = $meglio;
            $aperte[$k] = ['s' => $i, 'kg' => $aperte[$k]['kg'] + $a['kg'], 'v' => $aperte[$k]['v'] + $a['v'], 'max' => $max];
            continue;
        }
        foreach ($scatole as $i => $s) {
            if ($a['kg'] <= PACCOMENO_KG_COLLO && $entra($s, $da, $a['v'])) {
                $aperte[] = ['s' => $i, 'kg' => $a['kg'], 'v' => $a['v'], 'max' => $da];
                $messo = true;
                break;
            }
        }
        if ($messo) {
            continue;
        }
        // Da solo: con le sue misure, o un cubo del suo volume stimato se non ne ha.
        $d = $a['d'] ?: array_fill(0, 3, ceil(pow($a['v'], 1 / 3)));
        if ($a['kg'] > 70 || max($d) > 200) {
            return null;
        }
        $soli[] = ['kg' => $a['kg'], 'l' => $d[0], 'w' => $d[1], 'h' => $d[2], 'nome' => 'Da solo'];
    }
    $colli = [];
    foreach ($aperte as $c) {
        $s = $scatole[$c['s']];
        foreach ($scatole as $t) {
            if ($entra($t, $c['max'], $c['v'])) {
                $s = $t;
                break;
            }
        }
        $colli[] = ['kg' => $c['kg'], 'l' => $s['d'][0], 'w' => $s['d'][1], 'h' => $s['d'][2], 'nome' => $s['nome']];
    }
    $colli = array_merge($colli, $soli);
    foreach ($colli as &$c) {
        $c['kg'] = max(0.1, ceil($c['kg'] * 10) / 10);
    }
    unset($c);
    return $colli;
}

// Gli articoli di un carrello WooCommerce (o di un prodotto per la stima nella pagina), uno per pezzo.
function paccomeno_articoli_da_righe(array $righe): array
{
    $art = [];
    foreach ($righe as $r) {
        $p = $r['data'] ?? null;
        if (!$p || !$p->needs_shipping()) {
            continue;
        }
        $a = paccomeno_articolo($p);
        for ($i = 0, $n = min(300, (int) $r['quantity']); $i < $n; $i++) {
            $art[] = $a;
        }
    }
    return $art;
}

// Il listino, collo per collo, sul peso tassabile (il maggiore fra peso e L×W×H/5000).
function paccomeno_costo_tabella(array $colli, string $cap): ?int
{
    $fasce = (array) (get_option(PACCOMENO_LISTINO, [])['fasce'] ?? []);
    if (!$fasce) {
        return null;
    }
    $tot = 0;
    foreach ($colli as $c) {
        $x = paccomeno_costo($fasce, max($c['kg'], $c['l'] * $c['w'] * $c['h'] / 5000), paccomeno_isole($cap));
        if ($x === null) {
            return null;
        }
        $tot += $x;
    }
    return $tot;
}

// Il prezzo vero da paccomeno.it, in centesimi, o null. Le risposte restano sei ore; un errore resta cinque minuti,
// cosi' un paccomeno.it fermo non rallenta ogni carrello.
function paccomeno_costo_vero(array $colli, string $cap): ?int
{
    $o = paccomeno_opz();
    if ($o['chiave'] === '' || !preg_match('/^\d{5}$/', $o['cap']) || !preg_match('/^\d{5}$/', $cap) || count($colli) > PACCOMENO_COLLI_MAX) {
        return null;
    }
    $c = implode(';', array_map(function ($x) {
        return $x['kg'] . ',' . $x['l'] . ',' . $x['w'] . ',' . $x['h'];
    }, $colli));
    $k = 'paccomeno_q_' . md5($o['chiave'] . '|' . $o['cap'] . '|' . $cap . '|' . $c);
    $j = get_transient($k);
    if ($j === false) {
        $r = wp_remote_get(add_query_arg(['chiave' => $o['chiave'], 'da' => $o['cap'], 'a' => $cap, 'c' => $c, 'sito' => (string) wp_parse_url(home_url(), PHP_URL_HOST)], PACCOMENO_API_PREZZO), ['timeout' => 6]);
        $j = is_wp_error($r) ? null : json_decode((string) wp_remote_retrieve_body($r), true);
        if (!is_array($j)) {
            $j = ['errore' => 'rete'];
        }
        set_transient($k, $j, isset($j['casa']) ? 6 * HOUR_IN_SECONDS : 5 * MINUTE_IN_SECONDS);
    }
    if ($o['punto'] === '1' && !empty($j['punto'])) {
        return (int) $j['punto'];
    }
    return isset($j['casa']) ? (int) $j['casa'] : null;
}

// Il prezzo per il cliente di un gruppo di articoli verso un CAP: ['cent', 'fonte', 'colli'] o null.
// fonte: vero (paccomeno.it), tabella (listino del giorno), riserva (prezzo fisso scritto dal negozio).
function paccomeno_preventivo(array $art, string $cap): ?array
{
    if (!$art) {
        return null;
    }
    $cap = (string) preg_replace('/\D/', '', $cap);
    $colli = paccomeno_colli($art, paccomeno_scatole());
    $costo = null;
    $fonte = 'vero';
    if ($colli !== null) {
        $costo = paccomeno_costo_vero($colli, $cap);
        if ($costo === null) {
            $costo = paccomeno_costo_tabella($colli, $cap);
            $fonte = 'tabella';
        }
    }
    if ($costo !== null) {
        return ['cent' => paccomeno_prezzo($costo), 'costo' => $costo, 'fonte' => $fonte, 'colli' => $colli ?: []];
    }
    $ris = paccomeno_num(paccomeno_opz()['riserva']);
    return $ris > 0 ? ['cent' => (int) round($ris * 100), 'costo' => null, 'fonte' => 'riserva', 'colli' => $colli ?: []] : null;
}

// Quante volte il carrello e' andato sulla tabella o sul prezzo di riserva, giorno per giorno (ultimi 30): lo legge la pagina.
function paccomeno_segna(string $fonte): void
{
    if ($fonte === 'vero') {
        return;
    }
    $s = (array) get_option('paccomeno_ripieghi', []);
    $g = wp_date('Y-m-d');
    $s[$g][$fonte] = (int) ($s[$g][$fonte] ?? 0) + 1;
    ksort($s);
    update_option('paccomeno_ripieghi', array_slice($s, -30, null, true), false);
}

// Scarica il listino delle nove fasce: serve quando paccomeno.it non risponde. Una fascia che non risponde tiene il
// prezzo che aveva: un errore non svuota mai il carrello.
function paccomeno_aggiorna(): array
{
    $o = paccomeno_opz();
    $l = (array) get_option(PACCOMENO_LISTINO, []);
    if ($o['chiave'] === '' || !preg_match('/^\d{5}$/', (string) $o['cap'])) {
        return ['ok' => false, 'msg' => 'Mancano la chiave o il CAP di partenza.'];
    }
    if (($l['cap'] ?? '') !== $o['cap']) {
        $l = [];   // CAP cambiato: i prezzi vecchi non valgono più
    }
    $fasce = (array) ($l['fasce'] ?? []);
    $err = '';
    $sito = (string) wp_parse_url(home_url(), PHP_URL_HOST);
    foreach (PACCOMENO_FASCE as $kg) {
        $url = add_query_arg(['chiave' => $o['chiave'], 'cap' => $o['cap'], 'kg' => $kg, 'sito' => $sito], PACCOMENO_API);
        $r = wp_remote_get($url, ['timeout' => 30]);
        if (is_wp_error($r)) {
            $err = 'paccomeno.it non risponde: ' . $r->get_error_message();
            continue;
        }
        $j = json_decode((string) wp_remote_retrieve_body($r), true);
        if (!is_array($j)) {
            $err = 'Risposta non valida da paccomeno.it.';
            continue;
        }
        if (isset($j['errore'])) {
            $err = [
                'chiave' => 'La chiave non è valida. Copiala di nuovo dal tuo account PaccoMeno.',
                'cap'    => 'Il CAP di partenza non esiste. Controlla le cinque cifre.',
                'troppe' => 'Troppi aggiornamenti oggi: riprova domani.',
            ][$j['errore']] ?? 'Errore: ' . $j['errore'];
            if ($j['errore'] !== 'richiesta') {
                break;
            }
            continue;
        }
        if (isset($j['casa'])) {
            $fasce[$kg] = ['casa' => (int) $j['casa'], 'isole' => isset($j['isole']) ? (int) $j['isole'] : null];
        }
    }
    ksort($fasce);
    $l = ['cap' => $o['cap'], 'fasce' => $fasce, 'quando' => $fasce ? time() : (int) ($l['quando'] ?? 0), 'errore' => $err, 'provato' => time()];
    update_option(PACCOMENO_LISTINO, $l, false);
    return ['ok' => $err === '' && $fasce, 'msg' => $err];
}

add_action('paccomeno_aggiorna_giorno', 'paccomeno_aggiorna');
register_activation_hook(__FILE__, function () {
    if (!wp_next_scheduled('paccomeno_aggiorna_giorno')) {
        wp_schedule_event(time() + 300, 'daily', 'paccomeno_aggiorna_giorno');
    }
});
register_deactivation_hook(__FILE__, function () {
    wp_clear_scheduled_hook('paccomeno_aggiorna_giorno');
});

// --- Il metodo di spedizione, da aggiungere nelle zone di WooCommerce ---
add_action('woocommerce_shipping_init', function () {
    class Paccomeno_Metodo extends WC_Shipping_Method
    {
        public function __construct($instance_id = 0)
        {
            $this->id                 = 'paccomeno';
            $this->instance_id        = absint($instance_id);
            $this->method_title       = 'PaccoMeno';
            $this->method_description = 'Il prezzo vero della spedizione, dal tuo CAP al CAP del cliente, con i prodotti messi nelle tue scatole. Chiave, CAP, scatole e ricarico si impostano in WooCommerce → PaccoMeno.';
            $this->supports           = ['shipping-zones', 'instance-settings', 'instance-settings-modal'];
            $this->instance_form_fields = [
                'title' => ['title' => 'Nome che vede il cliente', 'type' => 'text', 'default' => 'Spedizione con corriere'],
            ];
            $this->init_settings();
            $this->title   = $this->get_option('title', 'Spedizione con corriere');
            $this->enabled = 'yes';
            add_action('woocommerce_update_options_shipping_' . $this->id, [$this, 'process_admin_options']);
        }

        public function calculate_shipping($package = [])
        {
            if (($package['destination']['country'] ?? 'IT') !== 'IT') {
                return;
            }
            $q = paccomeno_preventivo(paccomeno_articoli_da_righe((array) $package['contents']), (string) ($package['destination']['postcode'] ?? ''));
            if ($q === null) {
                return;   // nessun prezzo possibile e nessun prezzo di riserva: il cliente vede gli altri metodi della zona
            }
            paccomeno_segna($q['fonte']);
            $this->add_rate([
                'id'        => $this->get_rate_id(),
                'label'     => $this->title,
                'cost'      => $q['cent'] / 100,
                'package'   => $package,
                'meta_data' => ['Colli' => implode(' + ', array_map(function ($c) {
                    return $c['nome'] . ' ' . $c['l'] . '×' . $c['w'] . '×' . $c['h'] . ' ' . wc_format_localized_decimal($c['kg']) . ' kg';
                }, $q['colli']))],
            ]);
        }
    }
});
add_filter('woocommerce_shipping_methods', function ($m) {
    $m['paccomeno'] = 'Paccomeno_Metodo';
    return $m;
});

add_action('wp_enqueue_scripts', function () {
    if (function_exists('is_product') && is_product() && paccomeno_opz()['dove'] === 'tutti') {
        wp_enqueue_style('paccomeno-stima', plugins_url('assets/stima.css', __FILE__), [], PACCOMENO_VERSIONE);
    }
});

// Il riquadro «Quanto costa la spedizione?» della pagina del prodotto.
function paccomeno_riquadro_stima(int $prodotto): string
{
    wp_enqueue_script('paccomeno-stima', plugins_url('assets/stima.js', __FILE__), [], PACCOMENO_VERSIONE, true);
    wp_localize_script('paccomeno-stima', 'paccomenoStima', ['ajax' => admin_url('admin-ajax.php')]);
    return '<div class="pms-stima" data-p="' . $prodotto . '">'
        . '<label class="pms-stima-t" for="pms-stima-cap"><span class="pms-stima-ic"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M1.5 6.5h12v10h-12zM13.5 10h4.5l3.5 3.5v3h-8z"/><circle cx="6" cy="17.5" r="2"/><circle cx="17.5" cy="17.5" r="2"/></svg></span><span class="pms-stima-tt"><b>Quanto costa la spedizione?</b></span></label>'
        . '<div class="pms-stima-r"><input id="pms-stima-cap" class="pms-stima-cap" type="text" inputmode="numeric" maxlength="5" placeholder="Il tuo CAP" autocomplete="postal-code">'
        . '<button type="button" class="pms-stima-vai">Calcola</button></div>'
        . '<div class="pms-stima-esito" aria-live="polite"></div></div>';
}

// --- Il CAP nella pagina del prodotto: «Spedizione a 90133  9,90 €» ---
add_action('woocommerce_after_add_to_cart_form', function () {
    global $product;
    if (paccomeno_opz()['dove'] !== 'tutti' || !$product || !$product->needs_shipping()) {
        return;
    }
    echo paccomeno_riquadro_stima((int) $product->get_id()); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup fisso, l'unico dato è un intero.
});

function paccomeno_stima_ajax()
{
    // Pubblica e di sola lettura (un preventivo, niente si salva): niente nonce, che con le pagine in cache scadrebbe.
    // phpcs:disable WordPress.Security.NonceVerification.Recommended
    $cap = preg_replace('/\D/', '', sanitize_text_field(wp_unslash($_GET['cap'] ?? '')));
    $p = wc_get_product(absint($_GET['p'] ?? 0));
    $q = max(1, min(99, absint($_GET['q'] ?? 1)));
    // phpcs:enable WordPress.Security.NonceVerification.Recommended
    if (strlen($cap) !== 5 || !$p || $p->is_type('variable')) {
        wp_send_json(['html' => $p && $p->is_type('variable') ? 'Scegli prima taglia o variante.' : 'Scrivi le cinque cifre del CAP.']);
    }
    // Freno per visitatore: 30 stime l'ora, perché ogni CAP nuovo è una domanda a paccomeno.it.
    $ip = 'paccomeno_ip_' . md5(sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'] ?? '')));
    $n = (int) get_transient($ip);
    if ($n >= 30) {
        wp_send_json(['html' => 'Troppe richieste: riprova fra un po\'.']);
    }
    set_transient($ip, $n + 1, HOUR_IN_SECONDS);
    $r = paccomeno_preventivo(paccomeno_articoli_da_righe([['data' => $p, 'quantity' => $q]]), $cap);
    if ($r === null) {
        wp_send_json(['html' => 'Per questo CAP la calcoliamo al checkout.']);
    }
    wp_send_json(['html' => '<svg class="pms-stima-ok" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M7.5 12.5l3 3 6-6.5"/></svg><span class="pms-stima-dove">Spedizione a ' . esc_html($cap) . ($q > 1 ? ', ' . $q . ' pezzi' : '') . '</span><strong>' . wc_price($r['cent'] / 100) . '</strong>']);
}
add_action('wp_ajax_paccomeno_stima', 'paccomeno_stima_ajax');
add_action('wp_ajax_nopriv_paccomeno_stima', 'paccomeno_stima_ajax');

// --- La pagina delle impostazioni: WooCommerce → PaccoMeno ---
add_action('admin_menu', function () {
    add_submenu_page('woocommerce', 'PaccoMeno Spedizioni', 'PaccoMeno', 'manage_woocommerce', 'paccomeno', 'paccomeno_pagina');
}, 99);

add_action('admin_enqueue_scripts', function ($hook) {
    if ($hook === 'woocommerce_page_paccomeno') {
        wp_enqueue_style('paccomeno-admin', plugins_url('assets/admin.css', __FILE__), [], PACCOMENO_VERSIONE);
    }
});

add_action('admin_post_paccomeno_salva', function () {
    if (!current_user_can('manage_woocommerce') || !check_admin_referer('paccomeno_salva')) {
        wp_die('Non permesso.');
    }
    $in = map_deep(wp_unslash($_POST), 'sanitize_textarea_field');
    $dec = function ($k, $def, $min) use ($in) {
        $v = trim((string) ($in[$k] ?? ''));
        return $v === '' ? $def : str_replace(',', '.', (string) max($min, paccomeno_num($v)));
    };
    update_option(PACCOMENO_OPZ, [
        'chiave'   => preg_replace('/[^a-z0-9_]/', '', strtolower(trim((string) ($in['chiave'] ?? '')))),
        'cap'      => preg_replace('/\D/', '', (string) ($in['cap'] ?? '')),
        'ricarico' => $dec('ricarico', '0', 0),
        'tondo'    => in_array($in['tondo'] ?? '', ['90', '50', '0'], true) ? $in['tondo'] : '90',
        'peso_def' => $dec('peso_def', '1', 0.05),
        'scatole'  => trim(sanitize_textarea_field((string) ($in['scatole'] ?? ''))) ?: PACCOMENO_SCATOLE_DEF,
        'punto'    => empty($in['punto']) ? '0' : '1',
        'riserva'  => trim((string) ($in['riserva'] ?? '')) === '' ? '' : $dec('riserva', '', 0),
        'dove'     => ($in['dove'] ?? '') === 'cassa' ? 'cassa' : 'tutti',
        'scheda'   => ($in['dove'] ?? '') === 'tutti' ? '1' : '0',
    ]);
    paccomeno_aggiorna();
    if (!wp_next_scheduled('paccomeno_aggiorna_giorno')) {
        wp_schedule_event(time() + DAY_IN_SECONDS, 'daily', 'paccomeno_aggiorna_giorno');
    }
    wp_safe_redirect(admin_url('admin.php?page=paccomeno&fatto=1'));
    exit;
});

// Il logo di paccomeno.it (assets/icona.svg), con l'id del gradiente rinominato per non scontrarsi con altri SVG.
function paccomeno_logo(int $px = 44): string
{
    return '<svg width="' . $px . '" height="' . $px . '" viewBox="0 0 48 48" fill="none" aria-hidden="true"><defs><linearGradient id="pmsg" x1="0" y1="0" x2="48" y2="48" gradientUnits="userSpaceOnUse"><stop stop-color="#6366f1"/><stop offset="1" stop-color="#7c3aed"/></linearGradient></defs><rect width="48" height="48" rx="13" fill="url(#pmsg)"/><path d="M22 9l10 5.5V26l-10 5.5L12 26V14.5L22 9Z" stroke="#fff" stroke-width="2.6" stroke-linejoin="round"/><path d="M12 14.5 22 20l10-5.5M22 20v11.5" stroke="#fff" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"/><path d="M17 11.75 27 17.25v4.5" stroke="#fff" stroke-opacity=".55" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/><circle cx="36" cy="35" r="7.5" fill="#fbbf24"/><path d="M36 31v8m-3-3 3 3 3-3" stroke="#1e1b4b" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>';
}

// Quanti prodotti spedibili non hanno peso o misure: senza, il calcolo dei colli tira a indovinare.
function paccomeno_dati_mancanti(): array
{
    $c = wp_cache_get('dati_mancanti', 'paccomeno');
    if (is_array($c)) {
        return $c;
    }
    // Prodotti pubblicati e non virtuali; per peso e misure, quelli col campo assente, vuoto o a zero.
    $conta = function (array $extra = []): int {
        $meta = [
            'relation' => 'OR',
            ['key' => '_virtual', 'compare' => 'NOT EXISTS'],
            ['key' => '_virtual', 'value' => 'yes', 'compare' => '!='],
        ];
        if ($extra) {
            $meta = ['relation' => 'AND', $meta, $extra];
        }
        $q = new WP_Query([
            'post_type' => 'product',
            'post_status' => 'publish',
            'fields' => 'ids',
            'posts_per_page' => 1,
            'no_found_rows' => false,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_query_meta_query -- conteggio in admin, tenuto in cache 5 minuti.
            'meta_query' => $meta,
        ]);
        return (int) $q->found_posts;
    };
    $senza = function (string $k) use ($conta): int {
        return $conta([
            'relation' => 'OR',
            ['key' => $k, 'compare' => 'NOT EXISTS'],
            ['key' => $k, 'value' => ['', '0'], 'compare' => 'IN'],
        ]);
    };
    $c = ['tot' => $conta(), 'peso' => $senza('_weight'), 'misure' => $senza('_length')];
    wp_cache_set('dati_mancanti', $c, 'paccomeno', 5 * MINUTE_IN_SECONDS);
    return $c;
}

// La prova dalla pagina: fino a tre prodotti con le quantità, un CAP. Ritorna il preventivo o null.
function paccomeno_prova(): ?array
{
    if (empty($_GET['prova_cap']) || !current_user_can('manage_woocommerce')
        || !wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_pmsn'] ?? '')), 'paccomeno_prova')) {
        return null;
    }
    $righe = [];
    $qta = array_map('absint', (array) wp_unslash($_GET['prova_q'] ?? []));
    foreach (array_map('absint', (array) wp_unslash($_GET['prova_p'] ?? [])) as $i => $id) {
        $p = wc_get_product($id);
        $n = $qta[$i] ?? 1;
        if ($p && $n > 0) {
            $righe[] = ['data' => $p, 'quantity' => min(99, $n)];
        }
    }
    $cap = (string) preg_replace('/\D/', '', sanitize_text_field(wp_unslash($_GET['prova_cap'])));
    $r = paccomeno_preventivo(paccomeno_articoli_da_righe($righe), $cap);
    return ['cap' => $cap, 'r' => $r, 'righe' => $righe];
}

function paccomeno_pagina()
{
    $o = paccomeno_opz();
    $l = (array) get_option(PACCOMENO_LISTINO, []);
    $euro = function ($c) {
        return $c === null ? '—' : number_format($c / 100, 2, ',', '.') . ' €';
    };
    $pronto = !empty($l['fasce']);
    $metodo = false;
    if (class_exists('WC_Shipping_Zones')) {
        foreach (WC_Shipping_Zones::get_zones() as $z) {
            foreach ($z['shipping_methods'] as $m) {
                $metodo = $metodo || ($m->id === 'paccomeno' && $m->is_enabled());
            }
        }
    }
    $dati = paccomeno_dati_mancanti();
    $prova = paccomeno_prova();
    $scatole = paccomeno_scatole();
    $prodotti = wc_get_products(['limit' => 200, 'status' => 'publish', 'type' => ['simple', 'variation'], 'orderby' => 'title', 'order' => 'ASC']);
    $rip = ['tabella' => 0, 'riserva' => 0];
    foreach ((array) get_option('paccomeno_ripieghi', []) as $g => $x) {
        if ($g >= wp_date('Y-m-d', time() - 7 * DAY_IN_SECONDS)) {
            $rip['tabella'] += (int) ($x['tabella'] ?? 0);
            $rip['riserva'] += (int) ($x['riserva'] ?? 0);
        }
    }
    ?>
    <div class="wrap pms">
      <h1 class="screen-reader-text">PaccoMeno Spedizioni</h1>
      <div class="pms-eroe">
        <?php echo paccomeno_logo(56); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SVG fisso ?>
        <div>
          <div class="pms-marchio">paccomeno<b>.it</b> <span style="font-weight:500;opacity:.8">Spedizioni</span></div>
          <p>Il prezzo vero della spedizione nel carrello: i prodotti vanno nelle tue scatole, e PaccoMeno calcola il costo dal tuo CAP al CAP del cliente. Più il tuo ricarico.</p>
        </div>
        <a class="pms-acc" href="https://paccomeno.it/account/#plugin" target="_blank" rel="noopener">Il tuo account ↗</a>
      </div>

      <div class="pms-stato">
        <div class="pms-tile"><span class="pms-pallino <?php echo esc_attr($o['chiave'] ? 'si' : 'no'); ?>"><?php echo esc_attr($o['chiave'] ? '✓' : '!'); ?></span>
          <div><small>Chiave</small><strong><?php echo esc_attr($o['chiave'] ? 'Collegata' : 'Da incollare'); ?></strong></div></div>
        <div class="pms-tile"><span class="pms-pallino <?php echo esc_attr($pronto ? 'si' : 'no'); ?>"><?php echo esc_attr($pronto ? '✓' : '!'); ?></span>
          <div><small>Prezzi</small><strong><?php echo esc_attr($pronto ? esc_html('Attivi, listino del ' . wp_date('d/m H:i', (int) $l['quando'])) : 'Non ancora'); ?></strong></div></div>
        <div class="pms-tile"><span class="pms-pallino <?php echo esc_attr($metodo ? 'si' : 'no'); ?>"><?php echo esc_attr($metodo ? '✓' : '!'); ?></span>
          <div><small>Nel carrello</small><strong><?php echo esc_attr($metodo ? 'Attivo in una zona' : 'Metodo da aggiungere'); ?></strong></div></div>
      </div>

      <?php if ($rip['tabella'] + $rip['riserva'] > 0) : ?>
        <div class="pms-avviso <?php echo esc_attr($rip['riserva'] ? 'ko' : 'ok'); ?>" style="<?php echo $rip['riserva'] ? '' : 'background:#fffbeb;color:#92400e;border-color:#fde68a'; ?>">
          Negli ultimi 7 giorni: <?php echo (int) $rip['tabella']; ?> carrelli calcolati col listino di riserva invece del prezzo vero<?php if ($rip['riserva']) : ?>, <?php echo (int) $rip['riserva']; ?> col prezzo di riserva (prodotti oltre 70 kg o 200 cm, o listino vuoto)<?php endif; ?>.
        </div>
      <?php endif; ?>

      <div class="pms-griglia">
        <div class="pms-card">
          <h2>Impostazioni</h2>
          <p class="pms-sotto">La chiave è gratuita: la crei nel tuo account PaccoMeno.</p>
          <?php if (!empty($l['errore'])) : ?><div class="pms-avviso ko"><?php echo esc_html($l['errore']); ?></div><?php endif; ?>
          <?php if (isset($_GET['fatto']) && empty($l['errore'])) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- solo il messaggio dopo il salvataggio ?><div class="pms-avviso ok">✓ Salvato. Prezzi aggiornati.</div><?php endif; ?>
          <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="paccomeno_salva">
            <?php wp_nonce_field('paccomeno_salva'); ?>
            <div class="pms-campo"><label for="pms-chiave">Chiave PaccoMeno</label>
              <input id="pms-chiave" name="chiave" class="pms-mono" value="<?php echo esc_attr($o['chiave']); ?>" placeholder="pm_…" autocomplete="off" spellcheck="false"></div>
            <div class="pms-due">
              <div class="pms-campo"><label for="pms-cap">CAP di partenza</label>
                <input id="pms-cap" name="cap" maxlength="5" inputmode="numeric" value="<?php echo esc_attr($o['cap']); ?>" placeholder="40018"></div>
              <div class="pms-campo"><label for="pms-ric">Ricarico (€)</label>
                <input id="pms-ric" name="ricarico" inputmode="decimal" value="<?php echo esc_attr(str_replace('.', ',', $o['ricarico'])); ?>"></div>
            </div>
            <div class="pms-campo" style="margin-top:-6px"><p>Il ricarico copre imballaggio e tempo: si aggiunge a ogni ordine.</p></div>
            <div class="pms-due">
              <div class="pms-campo"><label for="pms-tondo">Arrotondamento</label>
                <select id="pms-tondo" name="tondo">
                  <option value="90"<?php selected($o['tondo'], '90'); ?>>a ,90 (8,90 €)</option>
                  <option value="50"<?php selected($o['tondo'], '50'); ?>>ai 50 centesimi</option>
                  <option value="0"<?php selected($o['tondo'], '0'); ?>>nessuno</option>
                </select></div>
              <div class="pms-campo"><label for="pms-peso">Peso di riserva (kg)</label>
                <input id="pms-peso" name="peso_def" inputmode="decimal" value="<?php echo esc_attr(str_replace('.', ',', $o['peso_def'])); ?>"></div>
            </div>
            <div class="pms-campo"><label for="pms-scatole">Le tue scatole</label>
              <textarea id="pms-scatole" name="scatole" spellcheck="false"><?php echo esc_textarea($o['scatole']); ?></textarea>
              <p>Una per riga: nome e misure esterne in cm, per esempio <code>Media 40×30×20</code>. I prodotti vanno nella più piccola dove entrano; quelli più grandi di tutte partono da soli.</p></div>
            <label class="pms-spunta"><input type="checkbox" name="punto" value="1"<?php checked($o['punto'], '1'); ?>><span>Porto io i pacchi a un punto di ritiro<small>Costa meno del ritiro a casa: il prezzo per il cliente si calcola su quello.</small></span></label>
            <div class="pms-campo"><label for="pms-dove">Dove il cliente vede il prezzo della spedizione</label>
              <select id="pms-dove" name="dove">
                <option value="tutti"<?php selected($o['dove'], 'tutti'); ?>>Nella pagina del prodotto e al checkout</option>
                <option value="cassa"<?php selected($o['dove'], 'cassa'); ?>>Solo al checkout</option>
              </select>
              <p>Al checkout il prezzo esce da solo, dal CAP dell'indirizzo. Nella pagina del prodotto compare il riquadro «Quanto costa la spedizione?», che prende colori e forma dal tuo tema.</p></div>
            <div class="pms-campo"><label for="pms-ris">Prezzo di riserva (€)</label>
              <input id="pms-ris" name="riserva" inputmode="decimal" value="<?php echo esc_attr(str_replace('.', ',', $o['riserva'])); ?>" placeholder="vuoto = nessuno">
              <p>Se un ordine non si può calcolare (un prodotto oltre 70 kg o 200 cm), il cliente vede questo prezzo invece di niente.</p></div>
            <button type="submit" class="pms-btn">Salva e aggiorna i prezzi</button>
          </form>
        </div>

        <div class="pms-col">
          <div class="pms-card">
            <h2>Prova un carrello</h2>
            <p class="pms-sotto">Scegli dei prodotti e un CAP: vedi i colli e il prezzo che vedrà il cliente.</p>
            <form method="get">
              <input type="hidden" name="page" value="paccomeno">
              <?php wp_nonce_field('paccomeno_prova', '_pmsn', false); ?>
              <?php for ($i = 0; $i < 3; $i++) : $sel = (int) (($prova['righe'][$i]['data'] ?? null) ? $prova['righe'][$i]['data']->get_id() : 0); ?>
                <div class="pms-riga">
                  <select name="prova_p[]"><option value="0">—</option>
                    <?php foreach ($prodotti as $pr) : ?><option value="<?php echo (int) $pr->get_id(); ?>"<?php selected($sel, $pr->get_id()); ?>><?php echo esc_html(wp_strip_all_tags($pr->get_name())); ?></option><?php endforeach; ?>
                  </select>
                  <input name="prova_q[]" type="number" min="0" max="99" value="<?php echo (int) ($prova['righe'][$i]['quantity'] ?? 1); ?>" aria-label="Quantità">
                </div>
              <?php endfor; ?>
              <div class="pms-due">
                <div class="pms-campo" style="margin:0"><input name="prova_cap" maxlength="5" inputmode="numeric" placeholder="CAP del cliente" value="<?php echo esc_attr($prova['cap'] ?? ''); ?>"></div>
                <button type="submit" class="pms-btn" style="height:40px">Calcola</button>
              </div>
            </form>
            <?php if ($prova !== null) : $r = $prova['r']; ?>
              <div class="pms-esito">
                <?php if ($r === null) : ?>
                  Nessun prezzo: scegli almeno un prodotto con spedizione, o scrivi un prezzo di riserva.
                <?php else : ?>
                  <div style="display:flex;justify-content:space-between;align-items:center;gap:10px">
                    <span class="pms-big"><?php echo esc_html($euro($r['cent'])); ?></span>
                    <span class="pms-fonte <?php echo esc_attr($r['fonte']); ?>"><?php echo esc_html(['vero' => 'prezzo vero', 'tabella' => 'listino di riserva', 'riserva' => 'prezzo di riserva'][$r['fonte']]); ?></span>
                  </div>
                  <p style="margin:2px 0 10px;color:var(--mu)">Verso <?php echo esc_html($prova['cap']); ?><?php if ($r['costo'] !== null) : ?> · costa a te <?php echo esc_html($euro($r['costo'])); ?><?php endif; ?></p>
                  <?php foreach ($r['colli'] as $c) : ?>
                    <div class="pms-collo"><span><b><?php echo esc_html($c['nome']); ?></b> <?php echo esc_html($c['l'] . '×' . $c['w'] . '×' . $c['h'] . ' cm'); ?></span><span><?php echo esc_html(str_replace('.', ',', (string) $c['kg']) . ' kg'); ?></span></div>
                  <?php endforeach; ?>
                <?php endif; ?>
              </div>
            <?php endif; ?>
          </div>

          <div class="pms-card">
            <h2>I dati dei tuoi prodotti</h2>
            <p class="pms-sotto">Più prodotti hanno peso e misure, più il prezzo è giusto.</p>
            <?php foreach (['peso' => 'Con il peso', 'misure' => 'Con le misure'] as $k => $t) : $ok = $dati['tot'] - $dati[$k]; $pc = $dati['tot'] ? (int) round($ok * 100 / $dati['tot']) : 0; ?>
              <div style="display:flex;justify-content:space-between"><strong style="color:var(--ink)"><?php echo esc_html($t); ?></strong><span><?php echo (int) $ok; ?> su <?php echo (int) $dati['tot']; ?></span></div>
              <div class="pms-barra"><i style="width:<?php echo (int) $pc; ?>%"></i></div>
            <?php endforeach; ?>
            <p style="margin:0;color:var(--mu);font-size:12.5px">Senza peso vale il peso di riserva; senza misure lo spazio si stima dal peso. Si scrivono nel prodotto, scheda <a href="<?php echo esc_url(admin_url('edit.php?post_type=product')); ?>">Spedizione</a>.</p>
            <div class="pms-scat"><?php foreach ($scatole as $s) : ?><span class="pms-chip"><?php echo esc_html($s['nome'] . ' ' . implode('×', array_map(function ($x) { return str_replace('.', ',', (string) $x); }, $s['d']))); ?></span><?php endforeach; ?></div>
          </div>

          <div class="pms-card">
            <h2>Il listino di riserva <?php if ($pronto) : ?><span class="pms-chip">da <?php echo esc_html($l['cap']); ?></span><?php endif; ?></h2>
            <?php if (!$pronto) : ?>
              <div class="pms-vuoto"><?php echo paccomeno_logo(48); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SVG fisso ?><br>Ancora vuoto: incolla chiave e CAP e salva.</div>
            <?php else : ?>
              <p class="pms-sotto">Si usa solo se paccomeno.it non risponde in 6 secondi o l'ordine supera i 5 colli: peso tassabile di ogni collo, ritiro e consegna a domicilio. Si aggiorna da solo una volta al giorno.</p>
              <table class="pms-tab">
                <thead><tr><th>Peso del collo</th><th class="pms-num">Costa a te</th><th class="pms-num">Paga il cliente</th><th class="pms-num">Isole, a te</th><th class="pms-num">Isole, cliente</th></tr></thead>
                <tbody>
                <?php $da = 0; foreach (array_keys($l['fasce']) as $kg) : ?>
                  <tr><td class="pms-kg"><?php echo esc_html(($da ? $da . '–' : 'fino a ') . $kg . ' kg'); ?></td>
                      <td class="pms-num"><?php echo esc_html($euro(paccomeno_costo($l['fasce'], (float) $kg, false))); ?></td><td class="pms-num"><b><?php echo esc_html($euro(paccomeno_prezzo((int) paccomeno_costo($l['fasce'], (float) $kg, false)))); ?></b></td>
                      <td class="pms-num"><?php echo esc_html($euro(paccomeno_costo($l['fasce'], (float) $kg, true))); ?></td><td class="pms-num"><b><?php echo esc_html($euro(paccomeno_prezzo((int) paccomeno_costo($l['fasce'], (float) $kg, true)))); ?></b></td></tr>
                <?php $da = $kg; endforeach; ?>
                </tbody>
              </table>
            <?php endif; ?>
          </div>
        </div>
      </div>

      <div class="pms-passi">
        <div class="pms-passo<?php echo esc_attr($o['chiave'] ? ' fatto' : ''); ?>"><strong>Collega la chiave</strong><p>La copi da <a href="https://paccomeno.it/account/#plugin" target="_blank" rel="noopener">paccomeno.it/account</a> e la incolli qui.</p></div>
        <div class="pms-passo<?php echo esc_attr($metodo ? ' fatto' : ''); ?>"><strong>Aggiungi il metodo</strong><p>In <a href="<?php echo esc_url(admin_url('admin.php?page=wc-settings&tab=shipping')); ?>">Impostazioni → Spedizione</a> apri la zona Italia e aggiungi <b>PaccoMeno</b>.</p></div>
        <div class="pms-passo<?php echo esc_attr(($dati['tot'] && !$dati['peso'] && !$dati['misure']) ? ' fatto' : ''); ?>"><strong>Peso e misure</strong><p>In ogni prodotto, scheda Spedizione. E scrivi qui sopra le scatole che usi davvero.</p></div>
        <div class="pms-passo" style="grid-column:1/-1"><strong>Spedisci dall'ordine: 5% di sconto</strong><p>Nell'ordine premi <b>Spedisci con PaccoMeno</b>: destinatario e colli sono già scritti e ogni spedizione costa il 5% in meno (fino a 1 €), senza codici.</p></div>
      </div>
    </div>
    <?php
}

// --- «Spedisci con PaccoMeno» dentro l'ordine (2.2.0) ---
// Un riquadro nella pagina dell'ordine: mette i prodotti dell'ordine nelle scatole del negozio e, quando il negoziante
// preme il bottone, manda a paccomeno.it il destinatario e i colli di QUELL'ordine. Risposta: l'indirizzo della
// pagina di paccomeno.it con la spedizione gia' compilata, dove si sceglie il corriere e si paga. Senza il bottone
// non parte niente: il carrello continua a mandare solo CAP e misure.
function paccomeno_ordine_da($x)
{
    if ($x instanceof WC_Order) {
        return $x;
    }
    $o = ($x instanceof WP_Post) ? wc_get_order($x->ID) : null;
    return ($o instanceof WC_Order) ? $o : null;
}

// Gli articoli di un ordine, uno per pezzo ancora da spedire (i rimborsati non contano).
function paccomeno_articoli_da_ordine($ordine): array
{
    $art = [];
    foreach ($ordine->get_items() as $riga) {
        $p = $riga->get_product();
        if (!$p || !$p->needs_shipping()) {
            continue;
        }
        $a = paccomeno_articolo($p);
        $n = (int) $riga->get_quantity() + (int) $ordine->get_qty_refunded_for_item($riga->get_id());
        for ($i = 0, $n = min(300, $n); $i < $n; $i++) {
            $art[] = $a;
        }
    }
    return $art;
}

// Dove va l'ordine: l'indirizzo di spedizione, o quello di fatturazione se la spedizione non ne ha uno.
function paccomeno_destinatario($ordine): array
{
    $t = $ordine->has_shipping_address() ? 'shipping' : 'billing';
    $g = function ($campo) use ($ordine, $t) {
        $m = 'get_' . $t . '_' . $campo;
        return is_callable([$ordine, $m]) ? trim((string) $ordine->$m()) : '';
    };
    $nome = trim($g('first_name') . ' ' . $g('last_name'));
    if ($g('company') !== '') {
        $nome = $nome === '' ? $g('company') : $g('company') . ' - ' . $nome;
    }
    $tel = $g('phone');
    return [
        'paese'      => $g('country') !== '' ? $g('country') : (string) WC()->countries->get_base_country(),
        'nome'       => $nome,
        'indirizzo'  => $g('address_1'),
        'indirizzo2' => $g('address_2'),
        'cap'        => (string) preg_replace('/\D/', '', $g('postcode')),
        'citta'      => $g('city'),
        'prov'       => $g('state'),
        'tel'        => $tel !== '' ? $tel : trim((string) $ordine->get_billing_phone()),
        'email'      => trim((string) $ordine->get_billing_email()),
    ];
}

// Quello che serve per spedire un ordine: ['des', 'colli'] oppure ['errore' => frase per il negoziante].
function paccomeno_ordine_pronto($ordine): array
{
    $o = paccomeno_opz();
    if ($o['chiave'] === '' || !preg_match('/^\d{5}$/', $o['cap'])) {
        return ['errore' => 'Manca la chiave o il CAP del negozio nelle impostazioni di PaccoMeno.'];
    }
    $des = paccomeno_destinatario($ordine);
    if ($des['paese'] !== 'IT') {
        return ['errore' => 'PaccoMeno spedisce in Italia: questo ordine va all\'estero.'];
    }
    if (strlen($des['cap']) !== 5 || $des['nome'] === '' || $des['indirizzo'] === '') {
        return ['errore' => 'All\'indirizzo dell\'ordine manca il nome, la via o il CAP.'];
    }
    $art = paccomeno_articoli_da_ordine($ordine);
    if (!$art) {
        return ['errore' => 'In questo ordine non ci sono prodotti da spedire.'];
    }
    $colli = paccomeno_colli($art, paccomeno_scatole());
    if ($colli === null) {
        return ['errore' => 'Un prodotto supera 70 kg o 200 cm: va spedito a parte, scrivendo il collo su paccomeno.it.'];
    }
    if (count($colli) > PACCOMENO_COLLI_MAX) {
        return ['errore' => 'Questo ordine fa ' . count($colli) . ' colli e una spedizione ne porta al massimo ' . PACCOMENO_COLLI_MAX . ': dividilo in due spedizioni su paccomeno.it.'];
    }
    return ['des' => $des, 'colli' => $colli];
}

add_action('add_meta_boxes', function () {
    if (!current_user_can('edit_shop_orders')) {
        return;
    }
    $schermi = ['shop_order'];
    if (function_exists('wc_get_page_screen_id')) {
        $schermi[] = wc_get_page_screen_id('shop-order');
    }
    foreach (array_unique($schermi) as $schermo) {
        add_meta_box('paccomeno_spedisci', 'PaccoMeno', 'paccomeno_riquadro_ordine', $schermo, 'side', 'high');
    }
});

function paccomeno_riquadro_ordine($x)
{
    $ordine = paccomeno_ordine_da($x);
    if (!$ordine) {
        return;
    }
    $p = paccomeno_ordine_pronto($ordine);
    if (isset($p['errore'])) {
        echo '<p>' . esc_html($p['errore']) . '</p>';
        if (paccomeno_opz()['chiave'] === '') {
            echo '<p><a href="' . esc_url(admin_url('admin.php?page=paccomeno')) . '">Apri le impostazioni</a></p>';
        }
        return;
    }
    $righe = [];
    foreach ($p['colli'] as $c) {
        $righe[] = str_replace('.', ',', (string) $c['kg']) . ' kg, ' . $c['l'] . '×' . $c['w'] . '×' . $c['h'] . ' cm';
    }
    echo '<p><strong>' . esc_html($p['des']['nome']) . '</strong><br>' . esc_html($p['des']['cap'] . ' ' . $p['des']['citta']) . '</p>';
    echo '<p>' . esc_html(count($righe) === 1 ? '1 collo: ' : count($righe) . ' colli: ') . esc_html(implode(' · ', $righe)) . '</p>';
    $url = wp_nonce_url(admin_url('admin-post.php?action=paccomeno_spedisci&ordine=' . $ordine->get_id()), 'paccomeno_spedisci_' . $ordine->get_id());
    echo '<p><a class="button button-primary" target="_blank" rel="noopener" href="' . esc_url($url) . '">Spedisci con PaccoMeno</a></p>';
    // 2.3.1: lo sconto per chi spedisce dal bottone, deciso il 13/12/2026 (5%, fino a 1 euro, lo applica paccomeno.it).
    echo '<p class="description"><strong>Sconto del 5%</strong> su ogni spedizione che parte da qui (fino a 1 € l\'una): è già nel prezzo che vedi su paccomeno.it.</p>';
    $quando = (int) $ordine->get_meta('_paccomeno_aperto');
    if ($quando > 0) {
        echo '<p class="description">Già aperto su PaccoMeno il ' . esc_html(wp_date('j F Y, H:i', $quando)) . '. Se non hai pagato, puoi riaprirlo.</p>';
    } else {
        echo '<p class="description">Si apre paccomeno.it con il destinatario e i colli già scritti: scegli il corriere e paghi lì. Al server vanno nome, indirizzo, telefono ed email del destinatario di questo ordine.</p>';
    }
}

add_action('admin_post_paccomeno_spedisci', function () {
    $id = isset($_GET['ordine']) ? absint(wp_unslash($_GET['ordine'])) : 0;
    if (!current_user_can('edit_shop_orders') || !$id || !check_admin_referer('paccomeno_spedisci_' . $id)) {
        wp_die('Non permesso.');
    }
    $ordine = wc_get_order($id);
    if (!($ordine instanceof WC_Order)) {
        wp_die('Ordine non trovato.');
    }
    $p = paccomeno_ordine_pronto($ordine);
    if (isset($p['errore'])) {
        wp_die(esc_html($p['errore']), 'PaccoMeno', ['back_link' => true]);
    }
    $o = paccomeno_opz();
    unset($p['des']['paese']);
    $r = wp_remote_post(PACCOMENO_API_SPEDISCI, [
        'timeout' => 10,
        'headers' => ['Content-Type' => 'application/json'],
        'body'    => wp_json_encode([
            'chiave' => $o['chiave'],
            'sito'   => (string) wp_parse_url(home_url(), PHP_URL_HOST),
            'ordine' => (string) $ordine->get_order_number(),
            'da'     => $o['cap'],
            'des'    => $p['des'],
            'colli'  => array_map(function ($c) {
                return [$c['kg'], $c['l'], $c['w'], $c['h']];
            }, $p['colli']),
        ]),
    ]);
    $j = is_wp_error($r) ? null : json_decode((string) wp_remote_retrieve_body($r), true);
    $url = is_array($j) && isset($j['url']) ? (string) $j['url'] : '';
    if (strpos($url, 'https://paccomeno.it/') !== 0) {
        $frasi = [
            'chiave'       => 'La chiave di PaccoMeno non è più valida: copiala di nuovo dal tuo account su paccomeno.it.',
            'cap'          => 'Il CAP del negozio o quello del cliente non è un CAP italiano valido.',
            'collo'        => 'Un collo ha peso o misure fuori dai limiti (70 kg, 200 cm).',
            'colli'        => 'Troppi colli per una spedizione sola.',
            'destinatario' => 'All\'indirizzo dell\'ordine manca il nome o la via.',
            'troppe'       => 'Troppe richieste oggi da questo negozio: riprova domani o scrivi la spedizione su paccomeno.it.',
        ];
        $err = is_array($j) && isset($j['errore']) ? (string) $j['errore'] : '';
        wp_die(esc_html($frasi[$err] ?? 'paccomeno.it non ha risposto. Riprova fra un minuto.'), 'PaccoMeno', ['back_link' => true]);
    }
    $ordine->update_meta_data('_paccomeno_aperto', (string) time());
    $ordine->save();
    $ordine->add_order_note('Aperto su PaccoMeno per la spedizione.');
    add_filter('allowed_redirect_hosts', function ($h) {
        $h[] = 'paccomeno.it';
        return $h;
    });
    wp_safe_redirect($url);
    exit;
});

add_filter('plugin_action_links_' . plugin_basename(__FILE__), function ($a) {
    array_unshift($a, '<a href="' . esc_url(admin_url('admin.php?page=paccomeno')) . '">Impostazioni</a>');
    return $a;
});
