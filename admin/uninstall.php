<?php
/**
 * admin/uninstall.php — TDM : désinstallation du module.
 *
 * Réservé à l'administrateur (même règle que admin/update.php). Écran de
 * confirmation : ce qui sera supprimé, case « supprimer aussi les tables »
 * (décochée par défaut), sauvegarde SQL téléchargeable, nom du module à taper.
 * Voir lib/uninstall.php pour la suppression du dossier.
 */
define('HTDOCS', dirname(__DIR__, 4));
require_once HTDOCS . '/config.php';
require_once dirname(__DIR__) . '/lib/uninstall.php';

checkFullACL(AclRoot, '', AclReadWrite);
if (trim((string) ($_SESSION['AUTH_User'] ?? '')) !== '' && empty($_SESSION['AUTH_ROOT'])) {
    CD_redirect($CFG->ROOT_DIR . 'noAccess.php');
    die();
}

$dir    = dirname(__DIR__);
$name   = basename($dir);
$target = tdm_uns_target($dir);
$isDev  = is_dir($dir . '/.git');
$h = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
if (empty($_SESSION['TDM_UNS_TOKEN'])) $_SESSION['TDM_UNS_TOKEN'] = bin2hex(random_bytes(16));
$token = $_SESSION['TDM_UNS_TOKEN'];

// ── Sauvegarde SQL des tables ────────────────────────────────────────────────
if (isset($_GET['backup'])) {
    tdm_uns_send_backup('tdm_sauvegarde_' . gmdate('Ymd_His') . '.sql');
    exit;
}

// ── Désinstallation ──────────────────────────────────────────────────────────
$errors = [];
$dropped = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'uninstall') {
    if (!hash_equals($token, (string) ($_POST['tdm_admin_token'] ?? ''))) {
        $errors[] = 'Jeton de sécurité invalide : rechargez la page.';
    } elseif ($isDev) {
        $errors[] = 'Copie de développement (dossier .git) : désinstallation refusée.';
    } elseif (!$target) {
        $errors[] = 'Dossier du module non reconnu : désinstallation refusée par sécurité.';
    } elseif (trim((string) ($_POST['confirm'] ?? '')) !== $name) {
        $errors[] = 'Tapez exactement « ' . $name . ' » pour confirmer.';
    } else {
        if (!empty($_POST['drop_tables'])) $dropped = tdm_uns_drop_tables();
        unset($_SESSION['TDM_UNS_TOKEN']);

        // Windows : suppression confiée à un script jetable hors du module.
        $remover = tdm_uns_write_remover($target, $CFG->ROOT_DIR);
        if ($remover) {
            header('Location: ' . $CFG->ROOT_DIR . 'Modules/Custom/' . $remover['name'] . '?k=' . $remover['key']);
            exit;
        }
        // Modules/Custom/ non accessible en écriture : suppression directe (Linux).
        chdir(HTDOCS);
        $gone = tdm_uns_rrmdir($target);
        $PAGE_TITLE = 'TDM - Désinstallation';
        include $CFG->DOCUMENT_PATH . 'Common/Templates/head.php';
        echo '<div style="max-width:700px;font-size:13px;margin:10px auto">';
        echo $gone
            ? '<h2 style="color:var(--vert)">TDM est désinstallé.</h2><p>Le dossier du module a été supprimé.</p>'
            : '<h2 style="color:var(--rouge)">Suppression incomplète</h2><p>Supprimez à la main le dossier <code>' . $h($target) . '</code>.</p>';
        echo $dropped ? '<p>Données supprimées : ' . $h(implode(', ', $dropped)) . '.</p>' : '<p>Les données du module ont été conservées.</p>';
        echo '<p><a href="' . $h($CFG->ROOT_DIR) . '">Retour à ianseo</a></p></div>';
        include $CFG->DOCUMENT_PATH . 'Common/Templates/tail.php';
        exit;
    }
}

$counts = tdm_uns_counts();
$hasData = (bool) array_filter($counts);
$PAGE_TITLE = 'TDM - Désinstallation';
include $CFG->DOCUMENT_PATH . 'Common/Templates/head.php';
?>
<style>
#tdm-uns {
    /* Couleurs : variables IANSEO (Common/Styles/colors.css), redéfinies par le module THEME pour chaque palette
       et pour le mode sombre. États : --text-success / --text-danger / --text-warning mêlées à --black (texte) ou à
       --row-background (fonds), lisibles dans les deux modes. Seul le rose TDM (identité du trophée) reste fixe. */
    --bleu:var(--header-td, var(--header-dark)); --bandeau:var(--header-background, var(--header-dark));
    --teinte:color-mix(in srgb, var(--thm-link, var(--header-dark)) 9%, var(--row-background)); --sur-bleu:var(--row-main-text); --bleu-fonce:var(--main-text); --bleu-clair:var(--table-background);
    --lien:var(--thm-link, var(--header-dark));
    --rose:#f90a72;
    --gris:var(--text-dark); --sous:color-mix(in srgb, var(--text-muted) 65%, var(--black)); --bord:var(--input-border); --fond:var(--header-light);
    --carte:var(--row-background); --champ:var(--row-background); --champ-texte:var(--black);
    --vert:color-mix(in srgb, var(--text-success) 60%, var(--black)); --ok-fond:color-mix(in srgb, var(--text-success) 14%, var(--row-background)); --ok-bord:color-mix(in srgb, var(--text-success) 45%, var(--row-background)); --ok-fort:color-mix(in srgb, var(--text-success) 28%, var(--row-background));
    --rouge:color-mix(in srgb, var(--text-danger) 70%, var(--black)); --err-fond:color-mix(in srgb, var(--text-danger) 14%, var(--row-background)); --err-bord:color-mix(in srgb, var(--text-danger) 45%, var(--row-background));
    --orange:color-mix(in srgb, var(--text-warning) 50%, var(--black)); --warn-fond:color-mix(in srgb, var(--text-warning) 16%, var(--row-background)); --warn-bord:color-mix(in srgb, var(--text-warning) 55%, var(--row-background));
}
#tdm-uns { max-width:760px; margin:0 auto; color:var(--gris); font-size:13px; }
#tdm-uns h2 { color:var(--sur-bleu); font-size:18px;   margin:6px 0 14px; padding:12px 18px; border-radius:12px; background:var(--bandeau); }
#tdm-uns .box { border:1px solid var(--err-bord); background:var(--err-fond); border-radius:8px; padding:16px 20px; margin-bottom:14px; }
#tdm-uns ul { margin:6px 0 12px; padding-left:20px; line-height:1.8; }
#tdm-uns code { background:var(--carte); border:1px solid var(--err-bord); border-radius:3px; padding:1px 5px; }
#tdm-uns .msg { border-radius:8px; padding:10px 14px; margin-bottom:12px; background:var(--err-fond); border:1px solid var(--err-bord); color:var(--rouge); }
#tdm-uns .warn { background:var(--warn-fond); border-left:3px solid var(--orange); padding:10px 14px; border-radius:0 6px 6px 0; margin:12px 0; }
#tdm-uns label.drop { display:flex; gap:8px; align-items:flex-start; margin:12px 0; }
#tdm-uns input[type=text] { padding:7px 10px; border:2px solid var(--bord); border-radius:8px; font-size:13px; width:220px; }
#tdm-uns button, #tdm-uns a.btn { border-radius:10px; cursor:pointer; padding:8px 18px; font-size:13px; font-weight:700; text-decoration:none; display:inline-block; }
#tdm-uns button.danger { background:var(--rouge); border:1px solid var(--rouge); color:var(--champ); }
#tdm-uns a.btn { background:var(--carte); border:1px solid var(--lien); color:var(--lien); }
#tdm-uns a.cancel { margin-left:10px; }
</style>

<div id="tdm-uns">
    <h2>Trophée des Mixtes — Désinstaller le module</h2>

    <?php foreach ($errors as $e): ?><div class="msg"><?= $h($e) ?></div><?php endforeach; ?>

    <?php if ($isDev): ?>
        <div class="msg">Cette installation est une copie de développement (dossier <code>.git</code>) : la désinstallation est désactivée.</div>
    <?php elseif (!$target): ?>
        <div class="msg">Le dossier du module n'est pas reconnu (<code><?= $h($dir) ?></code>) : désinstallation désactivée par sécurité.</div>
    <?php else: ?>
    <div class="box">
        <b>Seront supprimés :</b>
        <ul>
            <li>le dossier du module <code><?= $h($target) ?></code> (le menu Trophée des Mixtes et la barre TDM disparaissent) ;</li>
            <li><b>seulement si vous cochez la case ci-dessous</b>, les données du module :
                <?php foreach ($counts as $t => $n): ?>
                    <code><?= $h($t) ?></code> (<?= $t === 'ModulesParameters' ? 'lignes TDM : ' . $n : ($n === null ? 'absente' : $n . ' ligne' . ($n > 1 ? 's' : '')) ?>)
                <?php endforeach; ?>.</li>
        </ul>
        Dans les tables d'IANSEO, seules les lignes TDM de <code>ModulesParameters</code> sont concernées : les équipes, scores et poules
        restent dans la compétition. Le module peut être réinstallé plus tard depuis GitHub ; si les données sont conservées, elles seront retrouvées.

        <?php if ($hasData): ?>
            <div class="warn">Ces données contiennent les <b>Big Shoot Off et les réglages TDM (départs, configuration) de toutes les compétitions</b>.
                Avant de les supprimer, gardez une copie :
                <a class="btn" href="?backup=1" style="margin-left:6px">Télécharger une sauvegarde (.sql)</a></div>
        <?php endif; ?>

        <form method="post" id="uns-form">
            <input type="hidden" name="tdm_admin_token" value="<?= $h($token) ?>">
            <input type="hidden" name="action" value="uninstall">
            <label class="drop"><input type="checkbox" name="drop_tables" value="1" id="drop">
                <span><b>Supprimer aussi les données du module</b> (BSO et réglages TDM de toutes les compétitions) — irréversible.</span></label>
            <p>Pour confirmer, tapez le nom du module : <b><?= $h($name) ?></b><br>
                <input type="text" name="confirm" autocomplete="off" required></p>
            <button type="submit" class="danger">Désinstaller</button>
            <a class="cancel" href="update.php">Annuler</a>
        </form>
    </div>
    <?php endif; ?>
</div>
<script>
(function () {
    var f = document.getElementById('uns-form');
    if (!f) return;
    f.addEventListener('submit', function (e) {
        var drop = document.getElementById('drop').checked;
        var msg = drop ? 'Désinstaller le module TDM ET SUPPRIMER ses données (BSO et réglages) ? Cette action est irréversible.'
                       : 'Désinstaller le module TDM ? Ses données (BSO et réglages) seront conservées.';
        if (!confirm(msg)) e.preventDefault();
    });
})();
</script>
<?php include $CFG->DOCUMENT_PATH . 'Common/Templates/tail.php'; ?>
