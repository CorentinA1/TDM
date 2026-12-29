<?php
/**
 * bso-saisie.php — TDM : ancienne page de saisie du BSO. La saisie se fait dans bso.php, sur la carte de chaque
 * catégorie ; cette adresse y renvoie, pour les QR codes et les favoris déjà en circulation.
 */
$ev = (string) ($_GET['ev'] ?? '');
header('Location: bso.php' . ($ev !== '' ? '?ev=' . rawurlencode($ev) : ''));
exit;
