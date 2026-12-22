<?php
/**
 * greffe.php — TDM : impressions du greffe (accueil des archers).
 *
 * Listes du module, pensées « équipes mixtes » (pdf-greffe.php) : feuille de
 * greffe par équipe avec colonnes des moyens de paiement, participants par club
 * (logo), liste alphabétique des archers, équipes inscrites par catégorie ; plan
 * du pas de tir (pdf-pasdetir.php). Chaque édition : tous les départs, un seul,
 * ou chacun sur sa page. Puis les listes de base d'IANSEO (Partecipants/Prn*.php).
 */
require_once __DIR__ . '/lib/boot.php';
require_once __DIR__ . '/lib/greffe.php';
tdm_require(AclParticipants, AclReadOnly);

$data = tdm_greffe_data();
// Module ENGAGEMENT installé et gérant la manche par équipe : paiements (null sinon).
$payments = tdm_greffe_payments();
// Tarifs d'inscription, en lecture seule : ils se saisissent dans ENGAGEMENT.
$engInstalled = is_file(dirname(__DIR__) . '/ENGAGEMENT/version.json');
$prices = tdm_greffe_prices($payments);
$engRoot = $CFG->ROOT_DIR . 'Modules/Custom/ENGAGEMENT/';
$paid = $payments === null ? 0 : count(array_filter($payments, fn($p) => $p['left'] <= 0));
$archers = $data['archers'];
$byCat = [];
foreach (tdm_greffe_teams_by_cat($data['teams']) as $c => $l) $byCat[$c] = count($l);
$noTeam = array_filter($archers, fn($a) => $a->Team === '' && $a->Status <= 1);
$outTdm = array_filter($archers, fn($a) => $a->Cat === '');

$PAGE_TITLE = 'TDM - Greffe';
include($CFG->DOCUMENT_PATH . 'Common/Templates/head.php');
echo tdm_styles();
$prn = $CFG->ROOT_DIR . 'Partecipants/';
// Choix du départ d'une édition (seulement s'il y en a plusieurs) ; « un après l'autre » : une partie par départ.
$depSelect = function ($each) use ($data) {
    if (count($data['deps']) < 2) return '';
    $html = '<select name="dep"><option value="">Tous les départs</option>';
    if ($each) $html .= '<option value="each">Chaque départ sur sa page</option>';
    foreach ($data['deps'] as $n => $lbl) $html .= '<option value="' . (int) $n . '">' . tdm_h($lbl) . '</option>';
    return $html . '</select>';
};
?>
<style>
/* Éditions : une ligne par document (titre et aide à gauche, options et bouton à droite), au style des raccourcis. */
#tdm .edition-row { display:flex; gap:10px 16px; align-items:center; justify-content:space-between; flex-wrap:wrap;
                    padding:10px 0; border-bottom:1px solid var(--bleu-clair); }
#tdm .edition-row:first-child { padding-top:0; }
#tdm .edition-row:last-child { border-bottom:0; padding-bottom:0; }
#tdm .edition-row .what { flex:1 1 360px; }
#tdm .edition-row .what b { color:var(--bleu-fonce); }
#tdm .edition-row .what .help { margin:2px 0 0; }
#tdm form.edition { display:flex; gap:8px; align-items:center; flex-wrap:wrap; justify-content:flex-end; margin:0; }
#tdm form.edition label { font-size:12px; color:var(--gris); display:inline-flex; align-items:center; gap:4px; }
#tdm form.edition select { padding:4px 6px; border:2px solid var(--bord); border-radius:8px; font-size:12px;
                           background:var(--champ); color:var(--champ-texte); }
#tdm form.edition button { display:inline-flex; align-items:center; gap:5px; border:1px solid var(--lien); color:var(--lien);
                           background:var(--carte); font-family:inherit; font-weight:700; font-size:12px; padding:4px 12px; border-radius:10px; cursor:pointer; }
#tdm form.edition button:hover { background:var(--bleu-clair); }
#tdm .counts { display:flex; gap:10px; flex-wrap:wrap; margin:0 0 6px; }
#tdm .counts span { background:var(--bleu-clair); border-radius:6px; padding:4px 10px; font-size:12px; }
#tdm .counts b { color:var(--bleu-fonce); font-size:14px; }
</style>
<div id="tdm">
    <?= tdm_header('greffe', 'Imprime les listes utiles à l\'accueil des archers et pendant le concours.', [
        '<b>Feuille de greffe</b> : une ligne par équipe ; au règlement de l\'inscription, cochez la colonne du moyen de paiement.',
        '<b>Participants par club</b> (avec logo, à remettre aux clubs), <b>liste des archers</b> (alphabétique) et <b>équipes inscrites</b> (par catégorie).',
        '<b>Plan du pas de tir</b> : les blasons à poser sur chaque cible et l\'affectation des cibles.',
        'Si besoin, les <b>listes de base d\'IANSEO</b>, par archer : par départ et cible, par club, par catégorie.',
    ], 'Toutes les listes existent pour l\'ensemble de la compétition ou pour un seul départ.') ?>

    <div class="card">
        <h3>Tarif d'inscription par équipe <?php if ($engInstalled): ?><span class="tag">Lecture seule</span><?php endif; ?></h3>
        <div>
            <?php if (!$engInstalled): ?>
                <p class="help">La gestion des tarifs et des paiements se fait avec le module <b>ENGAGEMENT</b> (Greffe), qui n'est pas
                    installé. Il est facultatif : sans lui, la feuille de greffe se coche à la main.</p>
                <div class="shortcuts"><a href="<?= tdm_h(TDM_ENGAGEMENT_URL) ?>" target="_blank" rel="noopener">Installer le module ENGAGEMENT (GitHub)</a></div>
            <?php else: ?>
                <?php if ($prices !== null): ?>
                <div class="counts">
                    <?php foreach ($prices as $c => $price): ?>
                    <span><?= tdm_h(TDM_CATEGORIES[$c]['name'] ?? $c) ?> : <b><?= $price === null ? '—' : number_format($price, 2, ',', ' ') . ' €' ?></b></span>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
                <p class="help">La gestion des tarifs et des paiements se fait avec le module <b>ENGAGEMENT</b> (Greffe).
                    <?php if ($prices === null): ?>
                        Aucun tarif par équipe pour l'instant : saisissez-le dans sa page Tarifs, cadre « Manche du Trophée des Mixtes »
                        (visible une fois les épreuves TDM créées ; la case « inscription par équipe » doit être cochée).
                    <?php elseif (in_array(null, $prices, true)): ?>
                        « — » : tarif non saisi<?= tdm_greffe_eng_api() < 2 ? ', ou aucune équipe dans la catégorie' : '' ?>.
                    <?php endif; ?>
                    <?php if ($payments !== null): ?>
                        La feuille de greffe indique le reste à régler et la date de chaque règlement.
                    <?php endif; ?></p>
                <div class="shortcuts">
                    <a href="<?= tdm_h($engRoot . 'tarifs.php') ?>">Modifier les tarifs</a>
                    <a href="<?= tdm_h($engRoot . 'paiements.php') ?>">Encaisser (Paiements)</a>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="card">
        <h3>Inscrits</h3>
        <div>
            <div class="counts">
                <span><b><?= count($archers) ?></b> archer(s)</span>
                <span><b><?= count($data['teams']) ?></b> équipe(s)</span>
                <?php foreach ($byCat as $c => $n): ?><span><?= tdm_h(TDM_CATEGORIES[$c]['name']) ?> : <b><?= $n ?></b></span><?php endforeach; ?>
                <?php if ($payments !== null): ?><span>Réglées : <b><?= $paid ?></b> / <?= count($data['teams']) ?></span><?php endif; ?>
            </div>
            <?php if ($noTeam): ?>
                <div class="msg warn"><?= count($noTeam) ?> archer(s) sans équipe : ils figurent en fin de club sur la feuille de greffe.
                    <a href="<?= tdm_h($TDM_ROOT . 'equipes.php') ?>">Composer les équipes</a></div>
            <?php endif; ?>
            <?php if ($outTdm): ?>
                <div class="msg warn"><?= count($outTdm) ?> archer(s) inscrit(s) dans une division hors TDM.</div>
            <?php endif; ?>
        </div>
    </div>

    <div class="card">
        <h3>Listes du module (équipes mixtes)</h3>
        <div>
                <?php foreach ([
                    'greffe' => ['Feuille de greffe', 'Une ligne par équipe : archers, licences, départ, cible, et une colonne par moyen de paiement à cocher au règlement.'],
                    'clubs' => ['Participants par club', 'Logo du club, ses équipes et leurs archers, cible et blason. Une page par club pour la remettre au club.'],
                    'archers' => ['Liste des archers', 'Ordre alphabétique : licence, club, catégorie, équipe, cible.'],
                    'equipes' => ['Équipes inscrites', 'Par catégorie : équipe, n° d\'agrément, archers et licences, départ, cible.'],
                ] as $list => [$label, $help]): ?>
                <div class="edition-row">
                    <div class="what"><b><?= tdm_h($label) ?></b><div class="help"><?= tdm_h($help) ?></div></div>
                    <form class="edition" action="<?= tdm_h($TDM_ROOT . 'pdf-greffe.php') ?>" method="get" target="_blank">
                        <input type="hidden" name="list" value="<?= $list ?>">
                        <?= $depSelect(true) ?>
                        <?php if ($list === 'greffe'): ?>
                            <select name="by"><option value="club">Par club</option><option value="cat">Par catégorie</option></select>
                            <?php if ($payments !== null): ?>
                            <select name="only"><option value="">Toutes les équipes</option><option value="unpaid">Seulement celles qui doivent encore</option></select>
                            <?php endif; ?>
                        <?php elseif ($list === 'clubs'): ?>
                            <label><input type="checkbox" name="page" value="1"> Une page par club</label>
                        <?php endif; ?>
                        <button type="submit">🖨 Éditer</button>
                    </form>
                </div>
                <?php endforeach; ?>
        </div>
    </div>

    <div class="card">
        <h3>Plan de cible</h3>
        <div>
            <div class="edition-row">
                <div class="what"><b>Plan du pas de tir</b><div class="help">Chaque cible avec ses blasons à poser (équipe A à gauche, B à droite), puis l'affectation des cibles : équipes, archers et blason de chaque cible.</div></div>
                <form class="edition" action="<?= tdm_h($TDM_ROOT . 'pdf-pasdetir.php') ?>" method="get" target="_blank">
                    <?= $depSelect(false) ?>
                    <button type="submit">🖨 Éditer</button>
                </form>
            </div>
        </div>
    </div>

    <div class="card">
        <h3>Listes de base d'IANSEO (par archer)</h3>
        <div>
            <p class="help">Les impressions natives d'IANSEO (menu Impressions › Listes des participants), une ligne par archer.</p>
            <div class="shortcuts">
                <a href="<?= tdm_h($prn . 'PrnSession.php') ?>" target="_blank">🖨 Par départ et cible</a>
                <a href="<?= tdm_h($prn . 'PrnCountry.php') ?>" target="_blank">🖨 Par club</a>
                <a href="<?= tdm_h($prn . 'PrnCountry.php?SinglePage=1') ?>" target="_blank">🖨 Par club, une page par club</a>
                <a href="<?= tdm_h($prn . 'PrnAlphabetical.php') ?>" target="_blank">🖨 Alphabétique</a>
                <a href="<?= tdm_h($prn . 'PrnCategory.php') ?>" target="_blank">🖨 Par catégorie</a>
                <a href="<?= tdm_h($prn . 'PrnErrors.php') ?>" target="_blank">🖨 Contrôle des inscriptions</a>
                <a href="<?= tdm_h($prn . 'PrintOut.php') ?>">Toutes les listes IANSEO…</a>
            </div>
        </div>
    </div>
    <?= tdm_footer() ?>
</div>
<?php
include($CFG->DOCUMENT_PATH . 'Common/Templates/tail.php');
