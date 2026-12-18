<?php
/**
 * pdf-greffe.php — TDM : listes du greffe (PDF, en-tête et pied IANSEO).
 *
 *   pdf-greffe.php?list=greffe    feuille de greffe : une ligne par équipe (archers, licences, départ, cible)
 *                                 et une colonne par moyen de paiement à cocher ; archers sans équipe en fin
 *                                 de groupe. &by=cat : regroupée par catégorie (défaut : par club)
 *   pdf-greffe.php?list=clubs     participants par club, aérée, logo du club : équipes, archers, cible, blason.
 *                                 &page=1 : une page par club (à remettre à chaque club)
 *   pdf-greffe.php?list=archers   liste alphabétique des archers
 *   pdf-greffe.php?list=equipes   équipes inscrites, par catégorie
 *   &dep=N                        un seul départ ; &dep=each : une partie par départ, chacune sur sa page et
 *                                 numérotée à part ; par défaut, tous les départs ensemble
 *
 * Mise en page inspirée des éditions du module ENGAGEMENT (liste papier du greffe, liste par clubs), mais
 * par équipe : au TDM, on règle l'inscription d'une équipe. Les colonnes des moyens de paiement reprennent les
 * clés d'ENGAGEMENT (TDM_GREFFE_METHODS).
 */
require_once __DIR__ . '/lib/boot.php';
require_once __DIR__ . '/lib/greffe.php';
require_once HTDOCS . '/Common/pdf/ResultPDF.inc.php';
tdm_require(AclParticipants, AclReadOnly);

$list = (string) ($_GET['list'] ?? 'greffe');
if (!in_array($list, ['greffe', 'clubs', 'archers', 'equipes'], true)) $list = 'greffe';
$by = ($_GET['by'] ?? '') === 'cat' ? 'cat' : 'club';
$perPage = !empty($_GET['page']);
// Paiements du module ENGAGEMENT, s'il gère la manche par équipe (null sinon) ; &only=unpaid : équipes qui doivent encore.
$payments = $list === 'greffe' ? tdm_greffe_payments() : null;
$onlyUnpaid = ($_GET['only'] ?? '') === 'unpaid';

// Parties du document : tous les départs, un départ, ou un départ après l'autre.
$all = tdm_greffe_data();
$depArg = (string) ($_GET['dep'] ?? '');
$sections = [];
if ($depArg === 'each' && count($all['deps']) > 1) {
    foreach ($all['deps'] as $n => $lbl) $sections[] = [$lbl, tdm_greffe_data($n)];
} elseif (ctype_digit($depArg) && (int) $depArg > 0) {
    $sections[] = [$all['deps'][(int) $depArg] ?? '', tdm_greffe_data((int) $depArg)];
} else {
    $sections[] = [count($all['deps']) > 1 ? 'Tous les départs' : '', $all];
}
// Colonne « Départ » : seulement quand une partie mélange plusieurs départs.
$mixedDeps = count($all['deps']) > 1 && $depArg !== 'each' && !(ctype_digit($depArg) && (int) $depArg > 0);

$titles = ['greffe' => 'Feuille de greffe', 'clubs' => 'Participants par club', 'archers' => 'Liste des archers', 'equipes' => 'Équipes inscrites'];
$pdf = new ResultPDF($titles[$list], in_array($list, ['archers', 'clubs'], true));
$W = $pdf->GetPageWidth() - 2 * $pdf->getSideMargin();
$limit = $pdf->GetPageHeight() - 22; // au-dessus du pied de page IANSEO
$rowH = 6;
$printed = date('d/m/Y à H:i');

/** Bandeau bleu FFTA, texte blanc. */
function tdm_g_band($pdf, $w, $text, $size = 12)
{
    $pdf->SetFillColor(0, 43, 146);
    $pdf->SetTextColor(255, 255, 255);
    $pdf->SetFont($pdf->FontStd, 'B', $size);
    $pdf->Cell($w, 7, $text, 1, 1, 'L', 1);
    $pdf->SetDefaultColor();
}

/** Ligne d'en-tête de tableau. $cols = [[libellé, largeur, alignement], …]. */
function tdm_g_head($pdf, array $cols)
{
    $pdf->SetFillColor(225, 228, 235);
    $pdf->SetFont($pdf->FontStd, 'B', 8);
    foreach ($cols as $i => [$label, $w]) $pdf->Cell($w, 6, $label, 1, $i === count($cols) - 1 ? 1 : 0, 'C', 1);
    $pdf->SetDefaultColor();
}

/** Ligne de tableau ; saut de page avec en-tête répété si besoin. */
function tdm_g_row($pdf, array $cols, array $values, $h, $limit, $bold = [])
{
    if ($pdf->GetY() + $h > $limit) {
        $pdf->AddPage();
        tdm_g_head($pdf, $cols);
    }
    foreach ($cols as $i => [, $w, $align]) {
        $pdf->SetFont($pdf->FontStd, in_array($i, $bold, true) ? 'B' : '', 9);
        $pdf->Cell($w, $h, (string) ($values[$i] ?? ''), 1, $i === count($cols) - 1 ? 1 : 0, $align);
    }
}

/** Titre d'une partie et ligne d'information grise (date d'édition, décompte, consigne). */
function tdm_g_title($pdf, $w, $title, $info)
{
    $pdf->SetFont($pdf->FontStd, 'B', 14);
    $pdf->Cell($w, 8, $title, 0, 1, 'L');
    $pdf->SetFont($pdf->FontStd, '', 8);
    $pdf->SetTextColor(90, 90, 90);
    $pdf->MultiCell($w, 4, $info, 0, 'L');
    $pdf->SetTextColor(0, 0, 0);
    $pdf->SetY($pdf->GetY() + 2);
}

/** « 3 équipes · 7 archers » pour des lignes de tdm_greffe_rows. */
function tdm_g_count(array $rows)
{
    $t = count(array_filter($rows, fn($r) => $r->Team !== ''));
    $a = array_sum(array_map(fn($r) => count($r->Members), $rows));
    $out = [];
    if ($t) $out[] = $t . ' équipe' . ($t > 1 ? 's' : '');
    $out[] = $a . ' archer' . ($a > 1 ? 's' : '');
    return implode(' · ', $out);
}

/** Lignes d'une partie, à plat. */
function tdm_g_flat(array $groups)
{
    return $groups ? array_merge(...array_column($groups, 'rows')) : [];
}

/**
 * Cellules « Reste » puis une par moyen de paiement, d'après ENGAGEMENT : reste à régler (« 30,00 € »), « Réglé »
 * ou « Exonéré » ; la date du paiement dans la colonne de son moyen une fois soldé. Archer sans équipe : rien.
 */
function tdm_g_payment_cells($r, array $payments)
{
    $cells = array_fill_keys(array_keys(TDM_GREFFE_METHODS), '');
    $p = $r->Team !== '' ? ($payments[$r->Key] ?? null) : null;
    if ($p === null) return array_merge([$r->Team !== '' ? '?' : '—'], array_values($cells));
    if ($p['left'] > 0) {
        $left = number_format($p['left'], 2, ',', ' ') . ' €';
    } else {
        $left = $p['status'] === 'waived' ? 'Exonéré' : ($p['due'] > 0 || $p['method'] !== '' ? 'Réglé' : '—');
        if (isset($cells[$p['method']])) $cells[$p['method']] = $p['date'];
    }
    return array_merge([$left], array_values($cells));
}

// ── Feuille de greffe : une ligne par équipe, colonnes des moyens de paiement à cocher ─────────────────────
function tdm_g_greffe($pdf, $W, $limit, $rowH, array $data, $depLabel, $by, $showDep, $printed, $payments, $onlyUnpaid)
{
    $groups = tdm_greffe_rows($data['teams'], $data['archers'], $by);
    if ($payments !== null && $onlyUnpaid) $groups = tdm_greffe_only_unpaid($groups, $payments);
    $flat = tdm_g_flat($groups);
    tdm_g_title($pdf, $W, 'Feuille de greffe' . ($depLabel !== '' ? ' — ' . $depLabel : ''),
        'Édité le ' . $printed . ' · ' . tdm_g_count($flat) . ($payments !== null && $onlyUnpaid ? ' ayant un reste à régler' : '')
        . ' · regroupée par ' . ($by === 'cat' ? 'catégorie' : 'club')
        . "\nAu règlement de l'inscription d'une équipe, cochez la colonne du moyen de paiement. Un club qui règle pour toutes ses équipes : cochez chacune."
        . ($payments !== null
            ? "\nPaiements du module ENGAGEMENT à la date d'édition : un règlement enregistré porte sa date dans la colonne de son moyen."
            : ' Archers sans équipe en fin de groupe.'));
    if (!$flat) {
        if ($payments !== null && $onlyUnpaid) {
            $pdf->SetFont($pdf->FontStd, 'I', 10);
            $pdf->Cell($W, 8, 'Toutes les équipes sont réglées.', 0, 1, 'L');
        }
        return;
    }

    // Catégorie, ou club quand la feuille est regroupée par catégorie. Départ (« D2 ») seulement si la feuille
    // mélange plusieurs départs ; sinon il est dans le titre. Avec ENGAGEMENT : le reste à régler. La 2e colonne
    // prend la place qui reste.
    $mid = $by === 'cat' ? 'Club' : 'Catégorie';
    $cols = [['Équipe', 34, 'L'], [$mid, 0, 'L'], ['Archer', 58, 'L'], ['Licence', 22, 'C']];
    if ($showDep) $cols[] = ['Départ', 14, 'C'];
    $cols[] = ['Cible', 13, 'C'];
    if ($payments !== null) $cols[] = ['Reste', 18, 'R'];
    foreach (TDM_GREFFE_METHODS as $label) $cols[] = [$label, 17, 'C'];
    $cols[1][1] = $W - array_sum(array_column($cols, 1));

    foreach ($groups as $title => $g) {
        if ($pdf->GetY() + 7 + 6 + 2 * $rowH > $limit) $pdf->AddPage();
        tdm_g_band($pdf, $W, $title . '  —  ' . tdm_g_count($g['rows']), 11);
        tdm_g_head($pdf, $cols);
        foreach ($g['rows'] as $r) {
            $n = max(1, count($r->Members));
            $h = $n * $rowH;
            if ($pdf->GetY() + $h > $limit) {
                $pdf->AddPage();
                tdm_g_head($pdf, $cols);
            }
            $x = $pdf->GetX();
            $y = $pdf->GetY();
            // Équipe et 2e colonne : cellules fusionnées sur les lignes des archers.
            $pdf->SetFont($pdf->FontStd, 'B', 9);
            // Le club est dans le bandeau ou dans sa colonne : « Équipe 2 » suffit.
            $team = $r->Team === '' ? 'sans équipe' : 'Équipe ' . $r->Sub;
            $pdf->MultiCell($cols[0][1], $h, $team, 1, 'L', false, 0, $x, $y, true, 0, false, true, $h, 'M', true);
            $pdf->SetFont($pdf->FontStd, '', 9);
            $pdf->MultiCell($cols[1][1], $h, $by === 'cat' ? ($r->Club ?: '—') : $r->CatName, 1, 'L', false, 0, $x + $cols[0][1], $y, true, 0, false, true, $h, 'M', true);
            $cx = $x + $cols[0][1] + $cols[1][1];
            foreach ($r->Members as $i => $m) {
                $pdf->SetXY($cx, $y + $i * $rowH);
                $pdf->Cell($cols[2][1], $rowH, $m->Name, 1, 0, 'L', false, '', 1);
                $pdf->Cell($cols[3][1], $rowH, $m->Code, 1, 0, 'C');
            }
            // Départ, cible et cases de paiement : une par équipe, fusionnées elles aussi.
            $cx += $cols[2][1] + $cols[3][1];
            $vals = array_merge($showDep ? [$r->Dep ? 'D' . $r->Dep : '—'] : [], [$r->Target ?: '—']);
            if ($payments !== null) $vals = array_merge($vals, tdm_g_payment_cells($r, $payments));
            foreach (array_slice($cols, 4) as $j => [, $w, $align]) {
                $pdf->MultiCell($w, $h, $vals[$j] ?? '', 1, $align, false, 0, $cx, $y, true, 0, false, true, $h, 'M', true);
                $cx += $w;
            }
            $pdf->SetXY($x, $y + $h);
        }
        $pdf->Ln(3);
    }
    $pdf->SetFont($pdf->FontStd, 'B', 10);
    if ($pdf->GetY() + 6 > $limit) $pdf->AddPage();
    $pdf->Cell($W, 6, 'Total : ' . tdm_g_count($flat), 0, 1, 'L');
}

// ── Participants par club : aérée, logo du club, une ligne par équipe ──────────────────────────────────────
function tdm_g_clubs($pdf, $W, $limit, array $data, $depLabel, $perPage, $showDep, $printed)
{
    $groups = tdm_greffe_rows($data['teams'], $data['archers'], 'club');
    $flat = tdm_g_flat($groups);
    $title = 'Participants par club' . ($depLabel !== '' ? ' — ' . $depLabel : '');
    $nClubs = count($groups);
    tdm_g_title($pdf, $W, $title, $nClubs . ' club' . ($nClubs > 1 ? 's' : '') . ' · ' . tdm_g_count($flat) . ' · édité le ' . $printed);
    if (!$flat) {
        $pdf->SetFont($pdf->FontStd, 'I', 10);
        $pdf->Cell($W, 8, 'Aucun archer.', 0, 1, 'L');
        return;
    }
    $logos = tdm_greffe_logos(array_column($groups, 'code'));
    $cols = [['Équipe', 20, 'L'], ['Catégorie', 36, 'L'], ['Archers', 56, 'L'], ['Départ', 18, 'L'], ['Cible', 10, 'L'], ['Blason', 16, 'L']];
    if (!$showDep) $cols = array_values(array_filter($cols, fn($c) => $c[0] !== 'Départ'));
    $sum = array_sum(array_column($cols, 1));
    foreach ($cols as &$c) $c[1] = $W * $c[1] / $sum;
    unset($c);
    $bandH = 11;
    $lineH = 5;

    // Bandeau économe en encre (comme ENGAGEMENT) : bleu très pâle, filet bleu à gauche, logo, nom, décompte.
    $band = function ($title, $g, $suite) use ($pdf, $W, $cols, $bandH, $logos) {
        $x = $pdf->GetX();
        $y = $pdf->GetY();
        $pdf->SetFillColor(234, 240, 250);
        $pdf->Rect($x, $y, $W, $bandH, 'F');
        $pdf->SetFillColor(2, 84, 168);
        $pdf->Rect($x, $y, 1.2, $bandH, 'F');
        $pdf->SetTextColor(1, 54, 124);
        $logoW = 0;
        if (!empty($logos[$g['code']])) {
            [$iw, $ih] = getimagesizefromstring($logos[$g['code']]);
            $h = $bandH - 2.4;
            $w = min($h * 1.5, $h * $iw / max(1, $ih));
            $pdf->Image('@' . $logos[$g['code']], $x + 3, $y + 1.2, $w, $h, '', '', '', true, 300, '', false, false, 0, true);
            $logoW = $w + 3;
        }
        $pdf->SetXY($x + $logoW, $y);
        $pdf->SetFont($pdf->FontStd, 'B', 12);
        $pdf->Cell($W - 45 - $logoW, $bandH, '  ' . $title . ($suite ? ' — suite' : ''), 0, 0, 'L', false, '', 1);
        $pdf->SetFont($pdf->FontStd, 'B', 9);
        $pdf->Cell(45, $bandH, tdm_g_count($g['rows']) . '  ', 0, 1, 'R');
        $pdf->SetTextColor(70, 70, 70);
        $pdf->SetFont($pdf->FontStd, 'B', 8);
        foreach ($cols as $c) $pdf->Cell($c[1], 6, '  ' . $c[0], 'B', 0, 'L');
        $pdf->Ln();
        $pdf->SetTextColor(0, 0, 0);
    };

    $first = true;
    foreach ($groups as $title => $g) {
        if (!$first && $perPage) {
            // Page remise seule au club : le titre de l'édition est rappelé.
            $pdf->AddPage();
            $pdf->SetFont($pdf->FontStd, 'B', 12);
            $pdf->Cell($W, 8, 'Participants par club' . ($depLabel !== '' ? ' — ' . $depLabel : ''), 0, 1, 'L');
            $pdf->SetY($pdf->GetY() + 2);
        } elseif ($pdf->GetY() + $bandH + 6 + 2 * $lineH * 2 > $limit) {
            $pdf->AddPage();
        }
        $first = false;
        $band($title, $g, false);
        foreach ($g['rows'] as $k => $r) {
            $h = max(1, count($r->Members)) * $lineH + 1.5;
            if ($pdf->GetY() + $h > $limit) {
                $pdf->AddPage();
                $band($title, $g, true);
            }
            $x = $pdf->GetX();
            $y = $pdf->GetY();
            if ($k % 2) {
                $pdf->SetFillColor(240, 244, 255);
                $pdf->Rect($x, $y, $W, $h, 'F');
            }
            $cx = $x;
            foreach ($cols as $c) {
                $pdf->SetXY($cx, $y + 0.75);
                switch ($c[0]) {
                    case 'Équipe':
                        $pdf->SetFont($pdf->FontStd, 'B', 10);
                        $pdf->Cell($c[1], $lineH, '  ' . ($r->Team !== '' ? 'Équipe ' . $r->Sub : 'sans équipe'), 0, 0, 'L', false, '', 1);
                        break;
                    case 'Archers':
                        foreach ($r->Members as $i => $m) {
                            $pdf->SetXY($cx, $y + 0.75 + $i * $lineH);
                            $pdf->SetFont($pdf->FontStd, '', 9.5);
                            $pdf->Cell($c[1], $lineH, '  ' . $m->Name . ($m->Code !== '' ? '  (' . $m->Code . ')' : ''), 0, 0, 'L', false, '', 1);
                        }
                        break;
                    default:
                        $text = ['Catégorie' => $r->CatName, 'Départ' => $r->Dep ? 'D' . $r->Dep : '—', 'Cible' => $r->Target ?: '—', 'Blason' => $r->Face ?: '—'][$c[0]];
                        $pdf->SetFont($pdf->FontStd, '', 9.5);
                        $pdf->Cell($c[1], $lineH, '  ' . $text, 0, 0, 'L', false, '', 1);
                }
                $cx += $c[1];
            }
            $pdf->SetXY($x, $y + $h);
        }
        $pdf->SetDrawColor(2, 84, 168);
        $pdf->Line($pdf->GetX(), $pdf->GetY(), $pdf->GetX() + $W, $pdf->GetY());
        $pdf->SetDrawColor(0, 0, 0);
        $pdf->SetY($pdf->GetY() + 6);
    }

    // Fin : équipes et archers par catégorie, puis le total.
    $byCat = [];
    foreach ($flat as $r) {
        $byCat[$r->CatName][] = $r;
    }
    if ($perPage || $pdf->GetY() + 7 + (count($byCat) + 1) * 6 > $limit) $pdf->AddPage();
    tdm_g_band($pdf, $W, 'Total' . ($depLabel !== '' ? ' — ' . $depLabel : ''), 11);
    $pdf->SetFont($pdf->FontStd, '', 10);
    foreach ($byCat as $cat => $rows) {
        $pdf->Cell($W / 2, 6, '  ' . $cat, 'B', 0, 'L');
        $pdf->Cell($W / 2, 6, tdm_g_count($rows) . '  ', 'B', 1, 'R');
    }
    $pdf->SetFont($pdf->FontStd, 'B', 10);
    $pdf->Cell($W / 2, 6, '  ' . $nClubs . ' club' . ($nClubs > 1 ? 's' : ''), 0, 0, 'L');
    $pdf->Cell($W / 2, 6, tdm_g_count($flat) . '  ', 0, 1, 'R');
}

// ── Liste alphabétique ───────────────────────────────────────────────────────────────────────────────────
function tdm_g_archers($pdf, $W, $limit, $rowH, array $data, $depLabel)
{
    $archers = $data['archers'];
    $cols = [['Archer', 50, 'L'], ['Licence', 20, 'C'], ['Club', 44, 'L'], ['Catégorie', 0, 'L'], ['Équipe', 28, 'L'], ['Cible', 14, 'C']];
    $cols[3][1] = $W - 50 - 20 - 44 - 28 - 14;
    tdm_g_band($pdf, $W, count($archers) . ' archer(s)' . ($depLabel !== '' ? " — $depLabel" : ''), 11);
    tdm_g_head($pdf, $cols);
    foreach (tdm_greffe_sort_alpha($archers) as $a) {
        tdm_g_row($pdf, $cols, [$a->Name, $a->Code, $a->Club, $a->CatName, $a->Team ?: '—', $a->Target], $rowH, $limit, [0]);
    }
}

// ── Équipes inscrites par catégorie ──────────────────────────────────────────────────────────────────────
function tdm_g_equipes($pdf, $W, $limit, $rowH, array $data, $depLabel)
{
    $cols = [['Équipe', 40, 'L'], ['Agrément', 20, 'C'], ['Archer femme', 52, 'L'], ['Licence', 22, 'C'],
             ['Archer homme', 52, 'L'], ['Licence', 22, 'C'], ['Départ', 0, 'C'], ['Cible', 16, 'C']];
    $cols[6][1] = $W - 40 - 20 - 52 - 22 - 52 - 22 - 16;
    if ($depLabel !== '') {
        $pdf->SetFont($pdf->FontStd, 'B', 14);
        $pdf->Cell($W, 8, 'Équipes inscrites — ' . $depLabel, 0, 1, 'L');
    }
    foreach (tdm_greffe_teams_by_cat($data['teams']) as $teams) {
        if ($pdf->GetY() + 7 + 6 + 3 * $rowH > $limit) $pdf->AddPage();
        tdm_g_band($pdf, $W, $teams[0]->CatName . '  —  ' . count($teams) . ' équipe(s)', 11);
        tdm_g_head($pdf, $cols);
        foreach ($teams as $t) {
            tdm_g_row($pdf, $cols, [$t->Name, $t->ClubCode, $t->Woman, $t->WomanCode, $t->Man, $t->ManCode, $t->DepLabel, $t->Target],
                $rowH, $limit, [0]);
        }
        $pdf->Ln(4);
    }
}

foreach ($sections as $k => [$depLabel, $data]) {
    if ($k > 0) {
        $pdf->startPageGroup();   // pagination propre à chaque départ
        $pdf->AddPage();
    }
    if (!$data['archers'] && !$data['teams'] && $list !== 'greffe' && $list !== 'clubs') {
        $pdf->SetFont($pdf->FontStd, '', 11);
        $pdf->Cell($W, 10, 'Aucun archer' . ($depLabel !== '' ? " — $depLabel" : '') . '.', 0, 1, 'C');
        continue;
    }
    switch ($list) {
        case 'greffe':  tdm_g_greffe($pdf, $W, $limit, $rowH, $data, $depLabel, $by, $mixedDeps, $printed, $payments, $onlyUnpaid); break;
        case 'clubs':   tdm_g_clubs($pdf, $W, $limit, $data, $depLabel, $perPage, $mixedDeps, $printed); break;
        case 'archers': tdm_g_archers($pdf, $W, $limit, $rowH, $data, $depLabel); break;
        default:        tdm_g_equipes($pdf, $W, $limit, $rowH, $data, $depLabel);
    }
}
$suffix = $depArg === 'each' ? ' par départ' : (ctype_digit($depArg) && (int) $depArg > 0 ? ' départ ' . (int) $depArg : '');
$pdf->Output($titles[$list] . $suffix . '.pdf', 'I');
