<?php
/**
 * bso.php — TDM : configuration et contrôle du Big Shoot Off (ordinateur).
 *
 * Par catégorie :
 * - équipes proposées par le classement des poules (1ers de poule ; poule
 *   unique : les deux premiers), modifiables avant confirmation (forfait) ;
 * - première cible : les équipes s'enchaînent, une cible chacune, toute la durée du BSO ;
 * - une fois confirmé : saisie des volées dans la carte de la catégorie (score de
 *   0 à 20 enregistré en quittant la case, égalités à trancher), places acquises et
 *   lien vers l'écran public. Plusieurs personnes peuvent saisir : la page se met à
 *   jour toutes les 3 s (bso-action.php). Utilisable aussi au téléphone (QR code).
 */
require_once __DIR__ . '/lib/boot.php';
require_once __DIR__ . '/lib/bsodb.php';
tdm_require(AclRobin, AclReadOnly);

$canWrite = hasFullACL(AclRobin, '', AclReadWrite) && !IsBlocked(BIT_BLOCK_ROBIN);
$events = tdm_events();
tdm_schema();

// ── Actions ───────────────────────────────────────────────────────────────────
$action = $_POST['action'] ?? '';
if ($action !== '') {
    tdm_check_token();
    if (!$canWrite) {
        http_response_code(403);
        exit('Droits insuffisants ou poules verrouillées.');
    }
    $code = (string) ($_POST['ev'] ?? '');
    if (!isset($events[$code])) exit('Épreuve inconnue.');
    $ev = $events[$code];
    $flash = ['ev' => $code];

    if ($action === 'confirm') {
        $keys = array_values(array_filter(array_map('strval', (array) ($_POST['team'] ?? [])), fn($k) => $k !== ''));
        $valid = array_keys(tdm_bso_proposed($ev)['names']);
        if (count($keys) < 2) {
            $flash['err'] = 'Il faut au moins deux équipes pour un BSO.';
        } elseif (count(array_unique($keys)) !== count($keys)) {
            $flash['err'] = 'La même équipe est choisie deux fois.';
        } elseif (array_diff($keys, $valid)) {
            $flash['err'] = 'Équipe inconnue dans cette catégorie.';
        } else {
            tdm_bso_confirm($ev, $keys, intval($_POST['start'] ?? 1));
            $flash['ok'] = "{$ev->Name} : " . count($keys) . " équipes confirmées pour le BSO.";
        }
    } elseif ($action === 'clear') {
        tdm_bso_clear($ev);
        $flash['ok'] = "{$ev->Name} : volées du BSO effacées.";
    } elseif ($action === 'delete') {
        tdm_bso_delete($ev);
        $flash['ok'] = "{$ev->Name} : BSO supprimé.";
    } elseif ($action === 'nobso' && (int) $ev->Pools === 1) {
        // Poule unique : BSO au choix de l'organisateur. Sans BSO, le classement de la poule fait foi.
        $on = ($_POST['on'] ?? '') === '1';
        if (!$on && tdm_bso_teams($ev)) {
            $flash['err'] = "{$ev->Name} : supprimez d'abord le BSO déjà confirmé.";
        } else {
            tdm_set_bso_enabled($ev, $on);
            $flash['ok'] = "{$ev->Name} : " . ($on ? 'BSO entre les deux premiers de la poule.'
                : 'pas de BSO, classement final = classement de la poule (1er 10 points, 2e 9 points).');
        }
    }
    tdm_flash($flash);
    header('Location: ' . $TDM_ROOT . 'bso.php#ev-' . rawurlencode($code));
    exit;
}
$flash = tdm_flash();
$edit = (string) ($_GET['edit'] ?? '');

/**
 * Lien à ouvrir sur un autre appareil (téléphone, écran) : ouvre la compétition
 * dans la session de cet appareil (Common/TourOn.php) puis va sur la page.
 */
function tdm_device_url($page, $code)
{
    global $CFG, $TDM_TOUR, $TDM_ROOT;
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $back = $TDM_ROOT . $page . '?ev=' . rawurlencode($code);
    return $scheme . '://' . $_SERVER['HTTP_HOST'] . $CFG->ROOT_DIR . 'Common/TourOn.php?ToId=' . $TDM_TOUR
        . '&BackTo=' . rawurlencode($back);
}

/** QR code SVG d'une adresse (TCPDF, fourni avec ianseo). */
function tdm_qr_svg($url, $size = 180)
{
    require_once HTDOCS . '/Common/tcpdf/tcpdf_barcodes_2d.php';
    $qr = new TCPDF2DBarcode($url, 'QRCODE,M');
    $svg = $qr->getBarcodeSVGcode(3, 3, 'black');
    // TCPDF écrit une taille fixe sans viewBox : avec une marge CSS, le code était rogné.
    // On le rend redimensionnable (viewBox) et on retire le prologue XML, inutile dans la page.
    $svg = preg_replace('/^.*?(<svg)/s', '$1', $svg);
    return preg_replace('/<svg width="(\d+)" height="(\d+)"/',
        '<svg viewBox="0 0 $1 $2" width="' . (int) $size . '" height="' . (int) $size . '" shape-rendering="crispEdges"', $svg, 1);
}

$host = strtolower(preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? ''));
$localHost = in_array($host, ['localhost', '127.0.0.1', '::1', '[::1]'], true);

$PAGE_TITLE = 'TDM - Big Shoot Off';
// IANSEO ne déclare pas de format mobile : sans cette ligne, un téléphone affiche la page en tout petit.
$JS_SCRIPT = ['<meta name="viewport" content="width=device-width, initial-scale=1">'];
include($CFG->DOCUMENT_PATH . 'Common/Templates/head.php');
echo tdm_styles();
?>
<style>
#tdm .slots { display:flex; flex-direction:column; gap:6px; margin-bottom:10px; }
#tdm .slots label { display:flex; gap:8px; align-items:center; }
#tdm .slots .n { width:70px; color:var(--sous); font-size:12px; }
#tdm select { padding:4px 6px; border:2px solid var(--bord); border-radius:8px; font-size:13px; min-width:240px; }
#tdm .rounds { display:flex; gap:14px; flex-wrap:wrap; }
#tdm .round { flex:1 1 300px; max-width:560px; border:1px solid var(--bord); border-radius:6px; }
#tdm .round h4 { margin:0; padding:6px 10px; background:var(--bleu-clair); color:var(--bleu-fonce); font-size:13px; }
#tdm .round h4 small { font-weight:normal; color:var(--gris); }
#tdm .st { font-size:11px; font-weight:600; padding:1px 7px; border-radius:9px; white-space:nowrap; }
#tdm .st.q { background:var(--ok-fond); color:var(--vert); }
#tdm .st.e { background:var(--fond); color:var(--sous); }
#tdm .st.p { background:var(--warn-fond); color:var(--orange); }
#tdm .round.cur { border:2px solid var(--lien); }
#tdm .round td.sc { width:78px; text-align:right; }
#tdm .round input.score { width:66px; height:40px; font-size:20px; font-weight:700; text-align:center; border:2px solid var(--bord); border-radius:8px; }
#tdm .round input.score:focus { border-color:var(--lien); outline:none; }
#tdm .round input.saving { border-color:var(--orange); } #tdm .round input.saved { border-color:var(--vert); } #tdm .round input.err { border-color:var(--rouge); }
#tdm .round .st { display:inline-block; margin-top:2px; }
#tdm .round .err-msg { color:var(--rouge); font-weight:600; font-size:12px; padding:0 10px 8px; margin:0; }
#tdm .tie { background:var(--warn-fond); padding:9px 10px; border-top:1px solid var(--bord); font-size:13px; }
#tdm .tie .opts { display:flex; flex-wrap:wrap; gap:6px; margin-top:7px; align-items:center; }
#tdm .tie .opts label { display:flex; gap:6px; align-items:center; width:100%; }
#tdm .tie select { min-width:60px; }
#tdm .tie button { padding:8px 12px; border-radius:10px; cursor:pointer; background:var(--carte); border:1px solid var(--lien); color:var(--lien); font-weight:700; }
#tdm .places td.place { font-weight:bold; color:var(--lien); }
#tdm .links { display:flex; gap:10px; flex-wrap:wrap; align-items:center; margin-bottom:12px; }
#tdm .links form { margin:0; }
#tdm details.phone { margin:0 0 12px; }
#tdm details.phone summary { cursor:pointer; color:var(--lien); font-weight:600; }
#tdm .qr { display:flex; gap:16px; align-items:flex-start; margin-top:8px; }
#tdm .qr .qrbox { flex:0 0 auto; background:#FFFFFF; padding:10px; border:1px solid var(--bord); border-radius:6px; line-height:0; }
#tdm .qr .qrbox svg { display:block; }
#tdm .qr small { color:var(--sous); word-break:break-all; }
#tdm .qr small a { color:var(--lien); }
#tdm button.danger { background:var(--carte); border:1px solid var(--rouge); color:var(--rouge); font-weight:700;
                     padding:7px 14px; border-radius:10px; cursor:pointer; }
#tdm form.nobso { display:flex; gap:10px; align-items:center; flex-wrap:wrap; background:var(--bleu-clair); border-radius:6px; padding:8px 12px; margin:0 0 12px; }
#tdm form.nobso button { padding:4px 12px; font-size:12px; border-radius:10px; cursor:pointer; background:var(--carte); border:1px solid var(--lien); color:var(--lien); font-weight:700; }
</style>
<div id="tdm">
    <?= tdm_header('bso', 'Départage les 1ers de poule (poule unique : les deux premiers) par le Big Shoot Off.', [
        'Poules terminées : <b>confirmez les équipes</b> du BSO.',
        'Saisissez le <b>score de chaque équipe</b> dans la carte de sa catégorie : il s\'enregistre en quittant la case (ou Entrée).',
        'Affichez l\'<b>écran public</b> : il suit en direct.',
    ], 'Volées de 2 flèches (une par archer) en 40 s : toutes les équipes → 4 → 2 → finale.') ?>

    <?php if ($flash): ?>
        <?php if (!empty($flash['ok'])): ?><div class="msg ok"><?= tdm_h($flash['ok']) ?></div><?php endif; ?>
        <?php if (!empty($flash['err'])): ?><div class="msg err"><?= tdm_h($flash['err']) ?></div><?php endif; ?>
    <?php endif; ?>
    <?php if (!$events): ?>
        <div class="msg warn">Aucune épreuve par équipe en Round Robin dans cette compétition.</div>
    <?php endif; ?>

    <?php foreach ($events as $code => $ev):
        $teams = tdm_bso_teams($ev);
        $prop = $ev->Pools ? tdm_bso_proposed($ev) : ['keys' => [], 'names' => [], 'ready' => false, 'why' => 'poules non configurées'];
        $state = $teams ? tdm_bso_state($ev) : null;
        $showForm = $canWrite && $ev->Pools && (!$teams || $edit === $code);
        $nSlots = tdm_bso_size($ev->Pools);
        $differs = $teams && $prop['ready'] && array_keys($teams) !== $prop['keys'];
    ?>
    <div class="card" id="ev-<?= tdm_h($code) ?>">
        <h3>
            <?= tdm_h($ev->Name) ?>
            <?php if (!tdm_bso_enabled($ev)): ?>
                <span class="tag">Sans BSO (poule unique)</span>
            <?php elseif ($state && $state['finished']): ?>
                <span class="tag ok" data-tag="<?= tdm_h($code) ?>">BSO terminé</span>
            <?php elseif ($state): ?>
                <span class="tag" data-tag="<?= tdm_h($code) ?>">Volée <?= $state['current'] ?> en cours</span>
            <?php elseif ($prop['ready']): ?>
                <span class="tag warn">Équipes à confirmer</span>
            <?php else: ?>
                <span class="tag warn">Poules en cours</span>
            <?php endif; ?>
        </h3>
        <div>
            <?php $bsoOn = tdm_bso_enabled($ev);
            if ((int) $ev->Pools === 1): ?>
            <form method="post" action="<?= tdm_h($TDM_ROOT . 'bso.php') ?>" class="nobso">
                <?= tdm_token_field() ?><input type="hidden" name="action" value="nobso">
                <input type="hidden" name="ev" value="<?= tdm_h($code) ?>"><input type="hidden" name="on" value="<?= $bsoOn ? 0 : 1 ?>">
                <span>Poule unique : le BSO est au choix de l'organisateur.
                    <b><?= $bsoOn ? 'BSO entre les deux premiers.' : 'Pas de BSO : le classement de la poule fait le classement final.' ?></b></span>
                <?php if ($canWrite): ?>
                    <button type="submit" class="ghost"><?= $bsoOn ? 'Ne pas faire de BSO' : 'Faire un BSO' ?></button>
                <?php endif; ?>
            </form>
            <?php endif; ?>
            <?php if (!$bsoOn): ?>
                <p class="help">Places : 1er de poule 1er (10 points), 2e 2e (9 points), 3e 3e (4 points), 4e 4e (3 points).
                    Voir les <a href="<?= tdm_h($TDM_ROOT . 'resultats.php#ev-' . rawurlencode($code)) ?>">résultats</a>.</p>
            <?php else: ?>
        <?php if ($showForm): ?>
            <?php if (!$prop['ready']): ?>
                <div class="msg warn">Poules pas terminées : <?= tdm_h($prop['why'] ?: 'aucune équipe classée') ?>.
                    Vous pouvez quand même choisir les équipes à la main.</div>
            <?php endif; ?>
            <?php if ($teams): ?>
                <div class="msg warn">Confirmer à nouveau remplace les équipes et <b>efface les volées déjà saisies</b>.</div>
            <?php endif; ?>
            <form method="post" action="<?= tdm_h($TDM_ROOT . 'bso.php') ?>"
                  onsubmit="return <?= $teams ? "confirm('Remplacer les équipes et effacer les volées saisies ?')" : 'true' ?>">
                <?= tdm_token_field() ?>
                <input type="hidden" name="action" value="confirm">
                <input type="hidden" name="ev" value="<?= tdm_h($code) ?>">
                <p class="help"><?= $nSlots ?> équipe(s) au BSO, une cible chacune, dans cet ordre.</p>
                <div class="slots">
                <?php for ($i = 0; $i < $nSlots; $i++):
                    $sel = $teams ? (array_keys($teams)[$i] ?? '') : ($prop['keys'][$i] ?? ''); ?>
                    <label><span class="n">Cible +<?= $i ?></span>
                        <select name="team[]">
                            <option value="">—</option>
                            <?php foreach ($prop['names'] as $k => $name): ?>
                                <option value="<?= tdm_h($k) ?>"<?= $k === $sel ? ' selected' : '' ?>><?= tdm_h($name) ?></option>
                            <?php endforeach; ?>
                        </select></label>
                <?php endfor; ?>
                </div>
                <label>Première cible : <input type="number" name="start" min="1" max="999" style="width:70px"
                    value="<?= tdm_h($teams ? (reset($teams)->Target ?? 1) : 1) ?>"></label>
                <div class="savebar">
                    <button type="submit" class="primary">Confirmer les équipes du BSO</button>
                    <?php if ($teams): ?><a class="secondary" href="<?= tdm_h($TDM_ROOT . 'bso.php#ev-' . $code) ?>">Annuler</a><?php endif; ?>
                </div>
            </form>
        <?php elseif (!$teams): ?>
            <p class="help"><?= $prop['ready'] ? 'Équipes prêtes à confirmer.' : 'Poules pas terminées : ' . tdm_h($prop['why']) . '.' ?></p>
        <?php else: ?>
            <?php if ($differs): ?>
                <div class="msg warn">Le classement des poules a changé depuis la confirmation : les équipes proposées ne sont
                    plus les mêmes. Vérifiez et, si besoin, changez les équipes.</div>
            <?php endif; ?>
            <div class="links">
                <a class="secondary" href="<?= tdm_h($TDM_ROOT . 'bso-ecran.php?ev=' . rawurlencode($code)) ?>" target="_blank">Écran public</a>
                <?php if ($canWrite): ?>
                    <a class="secondary" href="<?= tdm_h($TDM_ROOT . 'bso.php?edit=' . rawurlencode($code) . '#ev-' . $code) ?>">Changer les équipes</a>
                    <form method="post" action="<?= tdm_h($TDM_ROOT . 'bso.php') ?>" onsubmit="return confirm('Effacer toutes les volées saisies pour cette catégorie ?')">
                        <?= tdm_token_field() ?><input type="hidden" name="action" value="clear">
                        <input type="hidden" name="ev" value="<?= tdm_h($code) ?>">
                        <button type="submit" class="danger">Effacer les volées</button>
                    </form>
                    <form method="post" action="<?= tdm_h($TDM_ROOT . 'bso.php') ?>" onsubmit="return confirm('Supprimer le BSO de cette catégorie (équipes et volées) ?')">
                        <?= tdm_token_field() ?><input type="hidden" name="action" value="delete">
                        <input type="hidden" name="ev" value="<?= tdm_h($code) ?>">
                        <button type="submit" class="danger">Supprimer le BSO</button>
                    </form>
                <?php endif; ?>
            </div>

            <details class="phone">
                <summary>Saisir depuis un téléphone (QR code)</summary>
                <?php if ($localHost): ?>
                    <div class="msg warn">Vous êtes sur « <?= tdm_h($host) ?> » : un téléphone ne peut pas joindre cette adresse.
                        Ouvrez IANSEO avec l'adresse réseau de l'ordinateur (par exemple http://192.168.x.x/) pour obtenir un QR code utilisable.</div>
                <?php else: $u = tdm_device_url('bso.php', $code); ?>
                    <div class="qr"><div class="qrbox"><?= tdm_qr_svg($u) ?></div>
                        <div><b>Scannez avec le téléphone</b> (même réseau Wi-Fi) : il ouvre la compétition puis cette page, sur
                            <?= tdm_h($ev->Name) ?>.<br><small><a href="<?= tdm_h($u) ?>" target="_blank"><?= tdm_h($u) ?></a></small><br><br>
                            Écran public sur un autre appareil :<br><small><a href="<?= tdm_h(tdm_device_url('bso-ecran.php', $code)) ?>" target="_blank"><?= tdm_h(tdm_device_url('bso-ecran.php', $code)) ?></a></small></div>
                    </div>
                <?php endif; ?>
            </details>

            <div class="rounds" data-bso="<?= tdm_h($code) ?>" data-state="<?= tdm_h(json_encode($state, JSON_UNESCAPED_UNICODE)) ?>"></div>
        <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
    <?php endforeach; ?>
    <?= tdm_footer() ?>
</div>
<script>
(function () {
    var URL = <?= json_encode($TDM_ROOT . 'bso-action.php') ?>, TOKEN = <?= json_encode(tdm_token()) ?>;
    var CAN_WRITE = <?= $canWrite ? 'true' : 'false' ?>;
    var POINTS = <?= json_encode(array_map(fn($p) => tdm_points(true, $p, 1), array_combine(range(1, 32), range(1, 32)))) ?>;
    var boxes = {}, busy = 0, drawing = false;

    function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return '&#' + c.charCodeAt(0) + ';'; }); }
    function post(data) {
        var body = new URLSearchParams();
        body.append('tdm_token', TOKEN);
        Object.keys(data).forEach(function (k) {
            if (typeof data[k] === 'object') Object.keys(data[k]).forEach(function (kk) { body.append(k + '[' + kk + ']', data[k][kk]); });
            else body.append(k, data[k]);
        });
        busy++;
        return fetch(URL, {method: 'POST', body: body, credentials: 'same-origin'}).then(function (r) { return r.json(); })
            .finally(function () { busy--; });
    }

    function roundHtml(rd, state) {
        var pend = {};
        rd.pending.forEach(function (g) { g.forEach(function (k) { pend[k] = true; }); });
        var h = '<div class="round' + (!state.finished && rd.round === state.current ? ' cur' : '') + '"><h4>Volée ' + rd.round + ' <small>— ' + esc(rd.label) + '</small></h4>'
            + '<table class="list"><tr><th class="num">Cible</th><th>Équipe</th><th class="num">Score</th></tr>';
        rd.byTarget.forEach(function (r) {
            var st = pend[r.key] ? '<span class="st p">égalité à trancher</span>'
                : r.status === 'q' ? '<span class="st q">' + (rd.qualifiers === 1 ? 'vainqueur' : 'qualifiée') + '</span>'
                : r.status === 'e' ? '<span class="st e">' + r.rank + 'e</span>' : '';
            var v = r.score == null ? '' : r.score;
            h += '<tr><td class="num">' + esc(r.target) + '</td><td class="team">' + esc(r.name) + (st ? '<br>' + st : '') + '</td><td class="num sc">'
                + (CAN_WRITE ? '<input class="score" type="number" inputmode="numeric" min="0" max="20" data-r="' + rd.round + '" data-key="' + esc(r.key)
                    + '" value="' + v + '" aria-label="Score de ' + esc(r.name) + ', volée ' + rd.round + '">' : (v === '' ? '—' : v)) + '</td></tr>';
        });
        h += '</table><p class="err-msg" role="alert" data-msg="' + rd.round + '" hidden></p>';
        rd.pending.forEach(function (g) {
            var names = {}, score = null;
            rd.rows.forEach(function (r) { if (g.indexOf(r.key) >= 0) { names[r.key] = r.name; score = r.score; } });
            h += '<div class="tie" data-r="' + rd.round + '" data-keys="' + esc(g.join(',')) + '"><b>Égalité à ' + score + '</b> : qui est devant ? Flèche la plus près du centre, sinon barrage.';
            if (CAN_WRITE) {
                h += '<div class="opts">';
                if (g.length === 2) g.forEach(function (k) { h += '<button type="button" data-first="' + esc(k) + '">' + esc(names[k]) + '</button>'; });
                else {
                    g.forEach(function (k) {
                        h += '<label><select data-key="' + esc(k) + '"><option value=""></option>';
                        for (var i = 1; i <= g.length; i++) h += '<option value="' + i + '">' + i + '</option>';
                        h += '</select> ' + esc(names[k]) + '</label>';
                    });
                    h += '<button type="button" data-order="1">Valider l\'ordre</button>';
                }
                h += '</div>';
            }
            h += '</div>';
        });
        return h + '</div>';
    }

    // Dessine une catégorie sans perdre une saisie en cours : les cases pas encore enregistrées gardent leur valeur,
    // la case active garde le curseur. Un ordre de départage à moitié choisi retarde le dessin.
    function draw(ev, force) {
        var b = boxes[ev], s = b.state, a = document.activeElement, focus = null, keep = [];
        if (busy) return;
        if (!force && [].some.call(b.el.querySelectorAll('.tie select'), function (x) { return x === a || x.value; })) return;
        b.el.querySelectorAll('input.score').forEach(function (i) {
            var id = i.dataset.r + '|' + i.dataset.key;
            if (i.value !== i.defaultValue) keep.push([id, i.value, i.classList.contains('err')]);
            if (i === a) focus = id;
        });
        var h = s.rounds.map(function (r) { return roundHtml(r, s); }).join('');
        if (s.places.length) {
            h += '<div class="round places"><h4>Places acquises</h4><table class="list">' + s.places.map(function (p) {
                return '<tr><td class="num place">' + p.place + '</td><td class="team">' + esc(p.name) + '</td><td class="num">' + (POINTS[p.place] || 0) + ' pts</td></tr>';
            }).join('') + '</table></div>';
        }
        drawing = true;
        b.el.innerHTML = h || '<p class="help">Ce BSO a été supprimé : rechargez la page.</p>';
        b.el.querySelectorAll('input.score').forEach(function (i) {
            var id = i.dataset.r + '|' + i.dataset.key;
            keep.forEach(function (k) { if (k[0] === id) { i.value = k[1]; if (k[2]) i.classList.add('err'); } });
            if (id === focus) i.focus({preventScroll: true});
        });
        drawing = false;
        b.drawn = s.stamp;
        var tag = document.querySelector('[data-tag="' + CSS.escape(ev) + '"]');
        if (tag) { tag.textContent = s.finished ? 'BSO terminé' : 'Volée ' + s.current + ' en cours'; tag.className = 'tag' + (s.finished ? ' ok' : ''); }
    }

    function say(ev, r, text) {
        var p = boxes[ev].el.querySelector('[data-msg="' + r + '"]');
        if (p) { p.textContent = text; p.hidden = !text; }
    }
    function save(inp) {
        var ev = inp.closest('[data-bso]').dataset.bso, v = inp.value.trim(), r = inp.dataset.r;
        if (drawing || (v === inp.defaultValue && !inp.validity.badInput) || inp.dataset.sent === v) return;
        inp.classList.remove('err', 'saved');
        if (inp.validity.badInput || (v !== '' && (!/^\d+$/.test(v) || +v > 20))) { inp.classList.add('err'); say(ev, r, 'Score de 0 à 20.'); return; }
        inp.dataset.sent = v; inp.classList.add('saving');
        function fail(text) { delete inp.dataset.sent; inp.classList.remove('saving'); inp.classList.add('err'); say(ev, r, text); }
        post({act: 'score', ev: ev, round: r, key: inp.dataset.key, score: v}).then(function (d) {
            if (d.error) { fail(d.msg); return; }
            delete inp.dataset.sent;
            inp.defaultValue = v; inp.classList.remove('saving'); inp.classList.add('saved'); say(ev, r, '');
            boxes[ev].state = d.state; draw(ev);
        }).catch(function () { fail('Réseau indisponible : score pas enregistré. Revenez dans la case et validez de nouveau.'); });
    }

    document.querySelectorAll('[data-bso]').forEach(function (el) {
        var ev = el.dataset.bso;
        boxes[ev] = {el: el, state: JSON.parse(el.dataset.state)};
        draw(ev);
        ['change', 'focusout'].forEach(function (n) {
            el.addEventListener(n, function (e) { if (e.target.classList.contains('score')) save(e.target); });
        });
        // Entrée : enregistre et passe à la case suivante.
        el.addEventListener('keydown', function (e) {
            if (e.key !== 'Enter' || !e.target.classList.contains('score')) return;
            e.preventDefault();
            var all = [].slice.call(el.querySelectorAll('.score')), next = all[all.indexOf(e.target) + 1];
            if (next) { next.focus(); next.select(); } else e.target.blur();
        });
        el.addEventListener('click', function (e) {
            var b = e.target.closest('.tie button'); if (!b) return;
            var tie = b.closest('.tie'), order = {};
            if (b.dataset.first) tie.dataset.keys.split(',').forEach(function (k) { order[k] = k === b.dataset.first ? 1 : 2; });
            else tie.querySelectorAll('select').forEach(function (x) { order[x.dataset.key] = x.value; });
            post({act: 'order', ev: ev, round: tie.dataset.r, order: order}).then(function (d) {
                if (d.error) { say(ev, tie.dataset.r, d.msg); return; }
                boxes[ev].state = d.state; draw(ev, true);
            }).catch(function () { say(ev, tie.dataset.r, 'Réseau indisponible : départage pas enregistré.'); });
        });
    });

    var codes = Object.keys(boxes);
    if (codes.length) {
        setInterval(function () {
            if (busy || document.hidden) return;
            fetch(URL + '?act=states', {credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (d) {
                if (busy || d.error) return; // une saisie est partie entre-temps : sa réponse est plus récente
                codes.forEach(function (ev) {
                    if (!d.states[ev]) return;
                    boxes[ev].state = d.states[ev];
                    if (boxes[ev].drawn !== d.states[ev].stamp) draw(ev);
                });
            }).catch(function () {});
        }, 3000);
    }
    // Adresse avec une catégorie (QR code du téléphone) : aller à sa carte.
    var want = new URLSearchParams(location.search).get('ev'), card = want && document.getElementById('ev-' + want);
    if (card && !location.hash) card.scrollIntoView();
})();
</script>
<?php
include($CFG->DOCUMENT_PATH . 'Common/Templates/tail.php');
