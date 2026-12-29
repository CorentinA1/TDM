<?php
/**
 * feuilles-equipe.php — TDM : feuille de marque « équipe » (PDF), une page par équipe avec tous ses matchs de poule.
 *
 * Reprend la « Fiche de marque » du classeur : la feuille suit l'équipe de match en match (feuilles.php imprime, elle,
 * une page par rencontre avec les deux équipes). En haut : équipe, archers, poule, qualification. Au centre : un tableau
 * par match, avec l'adversaire, la cible et l'heure, puis le Big Shoot Off dans la case libre. En bas : bilan des matchs,
 * signé par l'adversaire à chaque match. Les deux feuilles coexistent : la feuille de match porte le QR code et fait foi.
 * Un bye n'a pas de tableau : match gagné 5-0 sans tirer.
 *
 *   feuilles-equipe.php?ev=CL&group=2   les équipes d'une poule
 *   feuilles-equipe.php?ev=CL           toutes les équipes de la catégorie, poule par poule
 *   …&filled=1                          feuilles complétées avec les scores enregistrés (à remettre aux équipes)
 */
require_once __DIR__ . '/lib/boot.php';
require_once __DIR__ . '/lib/qualif.php';
require_once __DIR__ . '/lib/ranking.php';
require_once __DIR__ . '/lib/bso.php';
require_once __DIR__ . '/lib/bsodb.php';
require_once HTDOCS . '/Common/pdf/ScorePDF.inc.php';
require_once HTDOCS . '/Common/Lib/ArrTargets.inc.php';
tdm_require(AclRobin, AclReadOnly);

$events = tdm_events();
$code = (string) ($_GET['ev'] ?? '');
if (!isset($events[$code])) exit('Catégorie inconnue.');
$ev = $events[$code];
$group = max(0, intval($_GET['group'] ?? 0));
$filled = !empty($_GET['filled']);

$tour = StrSafe_DB($TDM_TOUR);
$evSql = StrSafe_DB($code);
$level = safe_fetch(safe_r_sql("SELECT RrLevEnds, RrLevArrows, RrLevSO FROM RoundRobinLevel
    WHERE RrLevTournament = $tour AND RrLevTeam = 1 AND RrLevEvent = $evSql AND RrLevLevel = 1"));
if (!$level) exit('Poules non configurées.');
$teams = tdm_event_teams($ev);
// Volées du Big Shoot Off de cette catégorie (0 = pas de BSO).
$bsoEnds = tdm_bso_enabled($ev) ? count(tdm_bso_sizes(tdm_bso_size($ev->Pools))) : 0;
// Feuille complétée : équipes et scores du BSO, une fois celui-ci confirmé (IANSEO n'a pas les flèches, seulement le total).
$bsoTeams = $filled && $bsoEnds ? tdm_bso_teams($ev) : [];
$bsoScores = $bsoTeams ? tdm_bso_ends($ev)['ends'] : [];
if ($bsoTeams) $bsoEnds = max(1, count(tdm_bso_sizes(count($bsoTeams))));
/** Matchs par page : au-delà, les cases seraient trop petites pour écrire (poules de plus de 6 équipes). */
const TDM_TEAM_SHEET_MATCHES = 6;

// Rencontres : deux lignes (numéros pair / impair) ; chaque équipe reçoit les siennes, dans l'ordre des tours.
$rs = safe_r_sql("SELECT RrMatchGroup, RrMatchRound, RrMatchMatchNo, RrMatchTarget, RrMatchAthlete, RrMatchSubTeam,
        RrMatchScheduledTime, RrMatchArrowstring, RrMatchSetPoints, RrMatchSetScore, RrMatchTiebreak, RrMatchTbClosest,
        RrMatchWinLose, CoName
    FROM RoundRobinMatches
    LEFT JOIN Countries ON CoId = RrMatchAthlete AND CoTournament = RrMatchTournament
    WHERE RrMatchTournament = $tour AND RrMatchTeam = 1 AND RrMatchEvent = $evSql AND RrMatchLevel = 1"
    . ($group ? " AND RrMatchGroup = $group" : '') . "
    ORDER BY RrMatchGroup, RrMatchRound, RrMatchMatchNo");
$pairs = [];
while ($r = safe_fetch($rs)) {
    $pairs[$r->RrMatchGroup . '-' . $r->RrMatchRound . '-' . intdiv((int) $r->RrMatchMatchNo, 2)][(int) $r->RrMatchMatchNo % 2] = $r;
}
$name = fn($m) => $m && (int) $m->RrMatchAthlete ? tdm_team_name((string) $m->CoName, max(1, (int) $m->RrMatchSubTeam)) : '';

/**
 * Scores enregistrés d'un match, du côté de $me : ends (volée => [flèches, total, points de set]), so (barrage),
 * closest, sets, won (null = pas terminé). Les points de set se déduisent des totaux des deux équipes.
 */
function tdm_team_match_score($me, $opp, $level)
{
    $n = (int) $level->RrLevArrows;
    $tot = [array_map('intval', explode('|', (string) $me->RrMatchSetPoints)), array_map('intval', explode('|', (string) $opp->RrMatchSetPoints))];
    $ends = [];
    for ($i = 0; $i < (int) $level->RrLevEnds; $i++) {
        $a = (string) substr((string) $me->RrMatchArrowstring, $i * $n, $n);
        [$mine, $other] = [$tot[0][$i] ?? 0, $tot[1][$i] ?? 0];
        if (trim($a) === '' && !$mine && !$other) continue; // volée pas tirée : match gagné avant
        $ends[$i + 1] = ['arrows' => $a, 'total' => $mine, 'set' => $mine <=> $other];
        $ends[$i + 1]['set']++; // -1, 0, 1 => 0, 1, 2
    }
    $done = (int) $me->RrMatchWinLose || (int) $opp->RrMatchWinLose;
    return ['ends' => $ends, 'so' => (string) $me->RrMatchTiebreak, 'closest' => (int) $me->RrMatchTbClosest > 0,
        'sets' => (int) $me->RrMatchSetScore, 'oppSets' => (int) $opp->RrMatchSetScore, 'won' => $done ? (bool) (int) $me->RrMatchWinLose : null];
}

$sheets = [];
foreach ($pairs as $p) {
    foreach ([0, 1] as $i) {
        $me = $p[$i] ?? null;
        $opp = $p[1 - $i] ?? null;
        if (!$me || !(int) $me->RrMatchAthlete) continue;
        $key = (int) $me->RrMatchAthlete . '-' . max(1, (int) $me->RrMatchSubTeam);
        $sheets[$me->RrMatchGroup . '|' . $key] ??= ['name' => $name($me), 'group' => (int) $me->RrMatchGroup, 'key' => $key, 'team' => $teams[$key] ?? null, 'matches' => []];
        $time = substr((string) $me->RrMatchScheduledTime, 0, 5);
        $sheets[$me->RrMatchGroup . '|' . $key]['matches'][] = ['round' => (int) $me->RrMatchRound, 'opp' => $name($opp),
            'target' => ltrim((string) $me->RrMatchTarget, '0'), 'time' => $time === '00:00' ? '' : str_replace(':', ' h ', $time),
            'score' => $filled && $name($opp) !== '' ? tdm_team_match_score($me, $opp, $level) : null];
    }
}
// Par poule, puis par rang de qualification.
uasort($sheets, fn($a, $b) => [$a['group'], $a['team']->Rank ?? 999, $a['name']] <=> [$b['group'], $b['team']->Rank ?? 999, $b['name']]);

$pdf = new ScorePDF(true);
$pdf->setPrintHeader(true);
$pdf->setPrintFooter(true);
$pdf->SetAutoPageBreak(false);
$pdf->SetTitle('Feuilles équipe ' . ($filled ? 'complétées ' : '') . $code . ($group ? " poule $group" : ''));
$margin = $pdf->getSideMargin();
$W = $pdf->GetPageWidth() - 2 * $margin;

/** Texte sur une ligne, police réduite si besoin (noms de clubs longs). */
function tdm_fit($pdf, $w, $h, $txt, $style, $size, $border = 0, $align = 'L', $fill = 0)
{
    $pdf->SetFont($pdf->FontStd, $style, $size);
    while ($size > 6 && $pdf->GetStringWidth($txt) > $w - 2.5) $pdf->SetFont($pdf->FontStd, $style, $size -= 0.5);
    $pdf->Cell($w, $h, $txt, $border, 0, $align, $fill);
}

/** Tableau d'un match, dans un cadre de largeur $w ; $rowH = hauteur d'une volée. */
function tdm_draw_team_match($pdf, $x, $y, $w, $rowH, $n, $m, $level)
{
    $ends = (int) $level->RrLevEnds;
    $arrows = (int) $level->RrLevArrows;
    $so = max(1, (int) $level->RrLevSO);
    $f = $pdf->FontStd;
    $numW = 8;
    $totW = 14;
    $setW = 16.5;
    $arrowW = ($w - $numW - 2 * $totW - $setW) / $arrows;

    $where = implode('  ·  ', array_filter([$m['target'] !== '' ? 'Cible ' . $m['target'] : '', $m['time']]));
    $pdf->SetXY($x, $y);
    tdm_fit($pdf, $w * 0.55, 6, "Match $n", 'B', 11, 'LT', 'L', 1);
    tdm_fit($pdf, $w * 0.45, 6, $where, 'B', 10, 'TR', 'R', 1);
    $pdf->SetXY($x, $y + 6);
    tdm_fit($pdf, $w, 6, $m['opp'] !== '' ? 'contre ' . $m['opp'] : 'Pas d\'adversaire (bye)', 'B', 10, 1);
    $y += 12;
    if ($m['opp'] === '') {
        $pdf->SetXY($x, $y);
        $pdf->SetFont($f, '', 10);
        $pdf->Cell($w, 12, 'Match gagné 5-0, sans tirer.', 1, 0, 'C');
        return;
    }
    $pdf->SetXY($x, $y);
    $pdf->SetFont($f, 'B', 7);
    $pdf->Cell($numW, 5, 'Volée', 1, 0, 'C', 1);
    for ($j = 1; $j <= $arrows; $j++) $pdf->Cell($arrowW, 5, $j, 1, 0, 'C', 1);
    $pdf->Cell($totW, 5, 'Total', 1, 0, 'C', 1);
    $pdf->Cell($setW, 5, 'Points set', 1, 0, 'C', 1);
    $pdf->Cell($totW, 5, 'Cumul', 1, 0, 'C', 1);
    $y += 5;
    $sc = $m['score'];
    $letter = fn($c) => trim((string) $c) === '' ? '' : DecodeFromLetter($c);
    $cumul = 0;
    for ($i = 1; $i <= $ends; $i++, $y += $rowH) {
        $e = $sc['ends'][$i] ?? null;
        $cumul += $e['set'] ?? 0;
        $pdf->SetXY($x, $y);
        $pdf->SetFont($f, 'B', 10);
        $pdf->Cell($numW, $rowH, $i, 1, 0, 'C', 1);
        $pdf->SetFont($f, '', 11);
        for ($j = 0; $j < $arrows; $j++) $pdf->Cell($arrowW, $rowH, $e ? $letter(substr($e['arrows'], $j, 1)) : '', 1, 0, 'C');
        $pdf->SetFont($f, 'B', 11);
        $pdf->Cell($totW, $rowH, $e ? $e['total'] : '', 1, 0, 'C');
        $pdf->SetFont($f, 'B', 10);
        if ($sc) $pdf->Cell($setW, $rowH, $e ? $e['set'] : '', 1, 0, 'C');
        else foreach (['2', '1', '0'] as $p) $pdf->Cell($setW / 3, $rowH, $p, 1, 0, 'C');
        $pdf->Cell($totW, $rowH, $e ? $cumul : '', 1, 0, 'C');
    }
    // Barrage et résultat.
    $pdf->SetXY($x, $y);
    $pdf->SetFont($f, 'B', 7);
    $soLbl = $numW + $arrowW * 0.75;
    $pdf->Cell($soLbl, $rowH, 'Barrage', 1, 0, 'C', 1);
    $pdf->SetFont($f, '', 11);
    for ($j = 0; $j < $so; $j++) $pdf->Cell($arrowW, $rowH, $sc ? $letter(substr($sc['so'], $j, 1)) : '', 1, 0, 'C');
    $pdf->Rect($pdf->GetX() + 2, $y + ($rowH - 3.5) / 2, 3.5, 3.5, $sc && $sc['closest'] ? 'DF' : 'D', [], [0, 0, 0]);
    $pdf->SetX($pdf->GetX() + 6);
    $pdf->SetFont($f, '', 7);
    $pdf->Cell(15, $rowH, 'Plus près', 0, 0, 'L');
    $pdf->SetXY($x + $w - $totW - $setW - 5, $y);
    $pdf->SetFont($f, 'B', 9);
    $pdf->Cell($setW + 5, $rowH, 'Total sets', 0, 0, 'R');
    $pdf->SetFont($f, 'B', 12);
    $pdf->Cell($totW, $rowH, $sc && $sc['ends'] ? $sc['sets'] : '', 1, 0, 'C');
}

/** Big Shoot Off : volées de 2 flèches, une par archer. $scores : volée => [score, order] ; $in : équipe au BSO (null = pas encore connu). */
function tdm_draw_team_bso($pdf, $x, $y, $w, $rowH, $ends, $scores, $in)
{
    $f = $pdf->FontStd;
    $pdf->SetXY($x, $y);
    tdm_fit($pdf, $w, 6, 'Big Shoot Off', 'B', 11, 1, 'L', 1);
    $pdf->SetXY($x, $y + 6);
    tdm_fit($pdf, $w, 6, $in === null ? 'Si l\'équipe est qualifiée' : ($in ? 'Équipe qualifiée' : 'Équipe non qualifiée'), $in === null ? '' : 'B', 9, 1);
    if ($in === false) return;
    $y += 12;
    $cw = ($w - 17) / 4;
    $pdf->SetXY($x, $y);
    $pdf->SetFont($f, 'B', 7);
    $pdf->Cell(17, 5, 'Volée', 1, 0, 'C', 1);
    foreach (['Flèche 1', 'Flèche 2', 'Total', 'Barrage'] as $lbl) $pdf->Cell($cw, 5, $lbl, 1, 0, 'C', 1);
    for ($i = 1, $y += 5; $i <= $ends; $i++, $y += $rowH) {
        $e = $scores[$i] ?? null;
        $pdf->SetXY($x, $y);
        $pdf->SetFont($f, 'B', 10);
        $pdf->Cell(17, $rowH, $i, 1, 0, 'C', 1);
        $pdf->Cell($cw, $rowH, '', 1, 0);
        $pdf->Cell($cw, $rowH, '', 1, 0);
        $pdf->Cell($cw, $rowH, $e['score'] ?? '', 1, 0, 'C');
        $pdf->Cell($cw, $rowH, !empty($e['order']) ? $e['order'] . ($e['order'] == 1 ? 'er' : 'e') : '', 1, 0, 'C');
    }
}

if (!$sheets) {
    $pdf->AddPage();
    $pdf->SetFont($pdf->FontStd, '', 11);
    $pdf->SetXY($margin, 40);
    $pdf->MultiCell($W, 6, 'Aucune équipe à imprimer : les poules ne sont pas encore remplies (validation qualif → poules).', 0, 'L');
}
$pages = [];
foreach ($sheets as $s) {
    $parts = array_chunk($s['matches'], TDM_TEAM_SHEET_MATCHES, true);
    // Le Big Shoot Off occupe une case : avec lui, 6 matchs ne laissent plus assez de hauteur pour le bilan.
    $single = count($s['matches']) + ($bsoEnds ? 1 : 0) <= TDM_TEAM_SHEET_MATCHES;
    foreach ($parts as $part) $pages[] = ['part' => $part, 'last' => $single] + $s;
    if (!$single) $pages[] = ['part' => [], 'last' => true] + $s; // bilan sur sa propre page
}
foreach ($pages as $s) {
    $pdf->AddPage();
    $f = $pdf->FontStd;
    $t = $s['team'];
    $y = 32;

    // ── Équipe, archers, poule, qualification.
    $boxW = 24;
    $infoW = $W - 3 * $boxW;
    $pdf->SetXY($margin, $y);
    tdm_fit($pdf, $infoW, 11, $s['name'], 'B', 20, 'LT');
    $pdf->SetFont($f, 'B', 8);
    foreach (['Poule', 'Rang qualif', 'Score qualif'] as $lbl) $pdf->Cell($boxW, 5, $lbl, 1, 0, 'C', 1);
    $pdf->SetXY($margin + $infoW, $y + 5);
    $pdf->SetFont($f, 'B', 20);
    foreach ([$s['group'], $t && $t->Rank ? $t->Rank : '', $t && $t->Score !== null ? $t->Score : ''] as $v) $pdf->Cell($boxW, 16, $v, 1, 0, 'C');
    $pdf->SetXY($margin, $y + 11);
    tdm_fit($pdf, $infoW, 5, $t ? implode('  –  ', array_map(fn($a) => trim($a->EnFirstName . ' ' . $a->EnName), $t->Members)) : '', '', 10, 'L');
    $pdf->SetXY($margin, $y + 16);
    tdm_fit($pdf, $infoW, 5, $ev->Name, '', 10, 'LB');
    $y += 25;

    // ── Matchs, sur deux colonnes, puis le Big Shoot Off dans la case suivante ; volées aussi hautes que possible.
    $ends = (int) $level->RrLevEnds;
    $n = count($s['matches']);
    $slots = count($s['part']) + ($s['last'] && $bsoEnds ? 1 : 0);
    $lines = (int) ceil($slots / 2);
    $gap = 5;
    $resH = 7.5;
    $bottomH = $s['last'] ? 6 + $resH * $n + 12 : 0; // bilan et signature de l'arbitre
    $free = $pdf->GetPageHeight() - 18 - $bottomH - $y;
    $rowH = min(10, ($free / max(1, $lines) - $gap - 17) / ($ends + 1));
    $slotH = 17 + $rowH * ($ends + 1) + $gap;
    $colW = ($W - $gap) / 2;
    $at = fn($k) => [$margin + ($k % 2) * ($colW + $gap), $y + intdiv($k, 2) * $slotH];
    foreach ($s['part'] as $i => $m) {
        [$mx, $my] = $at($i % TDM_TEAM_SHEET_MATCHES);
        tdm_draw_team_match($pdf, $mx, $my, $colW, $rowH, $i + 1, $m, $level);
    }
    if (!$s['last']) continue;
    if ($bsoEnds) {
        [$bx, $by] = $at($slots - 1);
        tdm_draw_team_bso($pdf, $bx, $by, $colW, $rowH, $bsoEnds, array_map(fn($e) => $e[$s['key']] ?? null, $bsoScores),
            $bsoTeams ? isset($bsoTeams[$s['key']]) : null);
    }
    $y += $lines * $slotH;

    // ── Bilan des matchs. Vierge : résultat à entourer, signé par l'adversaire. Complété : résultat enregistré.
    $cols = $filled ? ['Match' => 18, 'Adversaire' => $W - 18 - 40 - 30, 'Résultat' => 40, 'Sets' => 30]
        : ['Match' => 18, 'Adversaire' => 56, 'Résultat' => 36, 'Sets' => 20, 'Signature de l\'adversaire' => $W - 18 - 56 - 36 - 20];
    $pdf->SetXY($margin, $y);
    $pdf->SetFont($f, 'B', 8);
    foreach ($cols as $lbl => $w) $pdf->Cell($w, 6, $lbl, 1, 0, 'C', 1);
    foreach ($s['matches'] as $i => $m) {
        $bye = $m['opp'] === '';
        $sc = $m['score'];
        $won = $bye ? true : ($sc['won'] ?? null);
        $pdf->SetXY($margin, $y + 6 + $resH * $i);
        $pdf->SetFont($f, 'B', 9);
        $pdf->Cell($cols['Match'], $resH, 'Match ' . ($i + 1), 1, 0, 'L');
        tdm_fit($pdf, $cols['Adversaire'], $resH, $bye ? 'Pas d\'adversaire (bye)' : $m['opp'], '', 9, 1);
        if ($filled || $bye) {
            $pdf->SetFont($f, 'B', 10);
            $pdf->Cell($cols['Résultat'], $resH, $won === null ? '' : ($won ? 'Gagné' : 'Perdu'), 1, 0, 'C');
            $pdf->Cell($cols['Sets'], $resH, $bye ? '5 – 0' : ($won === null ? '' : $sc['sets'] . ' – ' . $sc['oppSets']), 1, 0, 'C');
        } else {
            $pdf->SetFont($f, '', 9);
            $pdf->Cell($cols['Résultat'] / 2, $resH, 'Gagné', 1, 0, 'C');
            $pdf->Cell($cols['Résultat'] / 2, $resH, 'Perdu', 1, 0, 'C');
            $pdf->Cell($cols['Sets'], $resH, '–', 1, 0, 'C');
        }
        // Sans adversaire, personne ne signe : case grisée.
        if (!$filled) $pdf->Cell($cols['Signature de l\'adversaire'], $resH, '', 1, 0, 'C', $bye ? 1 : 0);
    }

    $pdf->SetXY($margin, $pdf->GetPageHeight() - 18 - 9);
    $pdf->SetFont($f, 'I', 7);
    if ($filled) $pdf->Cell($W, 7, 'Feuille complétée avec les scores enregistrés dans IANSEO.', 0, 0, 'L');
    else $pdf->Cell($W, 7, 'Signature de l\'arbitre', 'B', 0, 'L');
}
$pdf->Output('Feuilles équipe ' . ($filled ? 'complétées ' : '') . $code . ($group ? " poule $group" : '') . '.pdf', 'I');
