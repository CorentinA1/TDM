<?php
/**
 * lib/greffe.php — données des listes du greffe (page greffe.php, PDF pdf-greffe.php).
 *
 * Tous les archers de la compétition, avec leur équipe TDM s'ils en ont une
 * (catégorie, nom d'équipe, départ, cible de qualification), et les équipes
 * inscrites. Les archers sans équipe restent dans les listes : le greffe doit
 * les voir.
 */
require_once __DIR__ . '/qualif.php';
require_once __DIR__ . '/targets.php';
require_once __DIR__ . '/departs.php';
require_once __DIR__ . '/setup.php';

/**
 * Moyens de paiement des colonnes à cocher de la feuille de greffe : mêmes clés que le module ENGAGEMENT
 * (eng_methods), pour que ses paiements puissent un jour remplir ces colonnes. Libellés courts du PDF.
 */
const TDM_GREFFE_METHODS = ['especes' => 'Espèces', 'cheque' => 'Chèque', 'cb' => 'CB', 'virement' => 'Virement', 'exonere' => 'Exonéré'];

/**
 * Données du greffe.
 *
 * @param int $dep Départ à garder (0 = tous).
 * @return array{archers: object[], teams: object[], deps: array<int, string>}
 *         archers : Id, Name (« NOM Prénom »), Code, Sex, Club, ClubCode, Cat (code TDM ou ''), CatName,
 *                   Team (nom d'équipe ou ''), Dep (n° de départ, 0 = aucun), DepLabel, Target (« 3A » ou ''), Status ;
 *         teams : Cat, CatName, Name, Club, ClubCode, Woman, WomanCode, Man, ManCode, Dep, DepLabel, Target, Issues ;
 *         deps : départs utilisés, n° => libellé.
 */
function tdm_greffe_data($dep = 0)
{
    $depMap = tdm_departs_map();
    $sessions = $depMap ? tdm_qualif_sessions() : [];
    $label = fn($n) => $n ? tdm_depart_label($n, $sessions[$n] ?? []) : '';
    $np = fn($m) => trim(mb_strtoupper((string) $m->EnFirstName) . ' ' . $m->EnName);

    // Équipe de chaque archer, et liste des équipes.
    $teamOf = [];
    $teams = [];
    $faces = tdm_greffe_faces();
    foreach (tdm_events() as $code => $ev) {
        $evTeams = tdm_event_teams($ev);
        $targets = tdm_team_targets($evTeams);
        $n = (int) ($depMap[$code] ?? 0);
        foreach ($evTeams as $key => $t) {
            [$tg, $pos] = $targets[$key] ?? [0, 'A'];
            $target = tdm_team_target_label($tg, $pos);
            $w = $m = null;
            $members = [];
            $teamFaces = [];
            foreach ($t->Members as $mem) {
                $members[] = (object) ['Name' => $np($mem), 'Code' => (string) $mem->EnCode, 'Sex' => (int) $mem->EnSex];
                $teamFaces[] = $faces[(int) $mem->EnId] ?? '';
                $teamOf[(int) $mem->EnId] = ['cat' => $code, 'catName' => $ev->Name, 'team' => $t->Name, 'dep' => $n, 'target' => $target];
                if ((int) $mem->EnSex === 1 && !$w) $w = $mem;
                elseif ((int) $mem->EnSex === 0 && !$m) $m = $mem;
            }
            $teams[] = (object) [
                'Key' => tdm_team_key($code, $t->ClubCode, $t->CoId, $t->SubTeam),
                'Cat' => $code, 'CatName' => $ev->Name, 'Name' => $t->Name, 'Sub' => $t->SubTeam,
                'Club' => (string) ($t->Members[0]->CoName ?? ''), 'ClubCode' => (string) $t->ClubCode,
                'Woman' => $w ? $np($w) : '', 'WomanCode' => $w->EnCode ?? '', 'Man' => $m ? $np($m) : '', 'ManCode' => $m->EnCode ?? '',
                'Dep' => $n, 'DepLabel' => $label($n), 'Target' => $target, 'TargetSort' => [$tg ?: PHP_INT_MAX, $pos],
                'Issues' => $t->Issues, 'Members' => $members, 'Face' => tdm_greffe_team_face($teamFaces, $code),
            ];
        }
    }

    $archers = [];
    foreach (tdm_setup_archers() as $id => $a) {
        $cat = tdm_category_of_div($a->EnDivision);
        $tm = $teamOf[$id] ?? null;
        $catCode = $tm['cat'] ?? ($cat ?? '');
        $n = $tm['dep'] ?? (int) ($catCode !== '' ? ($depMap[$catCode] ?? 0) : 0);
        $archers[] = (object) [
            'Id' => (int) $id, 'Name' => $np($a), 'Code' => (string) $a->EnCode, 'Sex' => (int) $a->EnSex,
            'Club' => (string) $a->CoName, 'ClubCode' => (string) $a->CoCode,
            'Cat' => $catCode, 'CatName' => $tm['catName'] ?? ($cat ? TDM_CATEGORIES[$cat]['name'] : 'Hors TDM (' . $a->EnDivision . ')'),
            'Team' => $tm['team'] ?? '', 'Dep' => $n, 'DepLabel' => $label($n), 'Target' => $tm['target'] ?? '',
            'Status' => (int) $a->EnStatus, 'Face' => $faces[(int) $id] ?? '',
        ];
    }

    if ($dep) {
        $archers = array_values(array_filter($archers, fn($a) => $a->Dep === (int) $dep));
        $teams = array_values(array_filter($teams, fn($t) => $t->Dep === (int) $dep));
    }
    $deps = [];
    foreach (array_unique(array_values($depMap)) as $n) $deps[(int) $n] = $label((int) $n);
    ksort($deps);
    return ['archers' => $archers, 'teams' => $teams, 'deps' => $deps];
}

/** Archers triés par nom (liste alphabétique). Fonction pure. */
function tdm_greffe_sort_alpha(array $archers)
{
    usort($archers, fn($a, $b) => strnatcasecmp($a->Name, $b->Name) ?: strcmp($a->Code, $b->Code));
    return $archers;
}

/** Archers groupés par club, triés par équipe puis femme d'abord (feuille de greffe). Fonction pure. */
function tdm_greffe_by_club(array $archers)
{
    $order = array_flip(array_keys(TDM_CATEGORIES));
    usort($archers, fn($a, $b) => strnatcasecmp($a->Club, $b->Club)
        ?: ($a->Team === '') <=> ($b->Team === '')
        ?: ($order[$a->Cat] ?? 99) <=> ($order[$b->Cat] ?? 99)
        ?: strnatcasecmp($a->Team, $b->Team) ?: $b->Sex <=> $a->Sex ?: strnatcasecmp($a->Name, $b->Name));
    $out = [];
    foreach ($archers as $a) $out[$a->Club ?: '(sans club)'][] = $a;
    return $out;
}

/** Équipes groupées par catégorie (ordre du règlement), triées par club puis numéro. Fonction pure. */
function tdm_greffe_teams_by_cat(array $teams)
{
    $out = [];
    foreach (array_keys(TDM_CATEGORIES) as $c) $out[$c] = [];
    foreach ($teams as $t) $out[$t->Cat][] = $t;
    foreach ($out as &$list) usort($list, fn($a, $b) => strnatcasecmp($a->Club, $b->Club) ?: $a->Sub <=> $b->Sub);
    unset($list);
    return array_filter($out);
}

/**
 * Blason de chaque archer de la compétition, en code court (tdm_greffe_face_code).
 *
 * @return array<int, string> EnId => « 60 », « 40 », « T40 (CO) »… ('' sans blason).
 */
function tdm_greffe_faces()
{
    global $TDM_TOUR;
    $out = [];
    $rs = safe_r_sql("SELECT EnId, TfName, TfT1, TfW1 FROM Entries
        LEFT JOIN TargetFaces ON TfTournament = EnTournament AND TfId = EnTargetFace
        WHERE EnTournament = " . StrSafe_DB($TDM_TOUR) . " AND EnAthlete = 1");
    while ($r = safe_fetch($rs)) {
        $name = $r->TfName !== null ? get_text($r->TfName, 'Tournament', '', true) : '';
        $out[(int) $r->EnId] = tdm_greffe_face_code($r->TfT1, $r->TfW1, $name);
    }
    return $out;
}

/**
 * Code court d'un blason, comme le module ENGAGEMENT : blason unique → diamètre (« 60 ») ; trispot classique →
 * « T40 (CL) » ; trispot poulies → « T40 (CO) » ; autre type ou diamètre inconnu : le libellé. Fonction pure.
 */
function tdm_greffe_face_code($type, $diam, $name)
{
    $diam = (int) $diam;
    if ($diam <= 0) return (string) $name;
    switch ((int) $type) {
        case 1: case 3: case 5: case 7: return (string) $diam;
        case 2: return 'T' . $diam . ' (CL)';
        case 4: return 'T' . $diam . ' (CO)';
        case 9: return $diam . ' (CO)';
    }
    return (string) $name;
}

/**
 * Blason d'une équipe : celui de ses archers (« 40 / 60 » s'ils diffèrent), sinon celui du règlement pour sa
 * catégorie (TDM_CATEGORIES). Fonction pure.
 */
function tdm_greffe_team_face(array $memberFaces, $cat)
{
    $f = array_values(array_unique(array_filter($memberFaces, 'strlen')));
    if ($f) return implode(' / ', $f);
    $c = TDM_CATEGORIES[$cat] ?? null;
    return $c ? tdm_greffe_face_code($c['target'], $c['size'], '') : '';
}

/**
 * Lignes des éditions par équipe (feuille de greffe, liste par club) : une par équipe, puis une par archer sans
 * équipe, regroupées par club (défaut) ou par catégorie. Dans un club : catégories dans l'ordre du règlement,
 * puis numéro d'équipe ; dans une catégorie : clubs puis numéro. Les archers sans équipe ferment leur groupe.
 * Fonction pure.
 *
 * @param object[] $teams   Équipes de tdm_greffe_data().
 * @param object[] $archers Archers de tdm_greffe_data() (seuls ceux sans équipe sont repris).
 * @param string   $by      'club' ou 'cat'.
 * @return array<string, array{code: string, rows: object[]}> Titre du groupe => code du club ('' par catégorie)
 *         et lignes (Team, Sub, Cat, CatName, Club, ClubCode, Members [Name, Code, Sex], Dep, DepLabel, Target,
 *         Face ; Team = '' pour un archer seul).
 */
function tdm_greffe_rows(array $teams, array $archers, $by = 'club')
{
    $order = array_flip(array_keys(TDM_CATEGORIES));
    $rows = [];
    foreach ($teams as $t) {
        $rows[] = (object) ['Key' => $t->Key ?? '', 'Team' => $t->Name, 'Sub' => $t->Sub, 'Cat' => $t->Cat, 'CatName' => $t->CatName, 'Club' => $t->Club,
            'ClubCode' => $t->ClubCode, 'Members' => $t->Members, 'Dep' => $t->Dep, 'DepLabel' => $t->DepLabel,
            'Target' => $t->Target, 'Face' => $t->Face];
    }
    foreach ($archers as $a) {
        if ($a->Team !== '') continue;
        $rows[] = (object) ['Team' => '', 'Sub' => 0, 'Cat' => $a->Cat, 'CatName' => $a->CatName, 'Club' => $a->Club,
            'ClubCode' => $a->ClubCode, 'Dep' => $a->Dep, 'DepLabel' => $a->DepLabel, 'Target' => '', 'Face' => $a->Face,
            'Members' => [(object) ['Name' => $a->Name . ($a->Status > 1 ? ' (ne tire pas)' : ''), 'Code' => $a->Code, 'Sex' => $a->Sex]]];
    }
    $catRank = fn($r) => $order[$r->Cat] ?? 99;
    $clubCmp = fn($a, $b) => ($a->Club === '') <=> ($b->Club === '') ?: strnatcasecmp($a->Club, $b->Club) ?: strcmp($a->ClubCode, $b->ClubCode);
    usort($rows, function ($a, $b) use ($by, $catRank, $clubCmp) {
        $head = $by === 'cat' ? ($catRank($a) <=> $catRank($b) ?: $clubCmp($a, $b)) : $clubCmp($a, $b);
        return $head ?: ($a->Team === '') <=> ($b->Team === '')
            ?: $catRank($a) <=> $catRank($b) ?: $a->Sub <=> $b->Sub
            ?: strnatcasecmp($a->Members[0]->Name ?? '', $b->Members[0]->Name ?? '');
    });
    $out = [];
    foreach ($rows as $r) {
        if ($by === 'cat') {
            $title = $r->CatName;
            $code = '';
        } else {
            $title = ($r->Club !== '' ? $r->Club : 'Sans club') . ($r->ClubCode !== '' ? '  (' . $r->ClubCode . ')' : '');
            $code = $r->ClubCode;
        }
        $out[$title]['code'] = $code;
        $out[$title]['rows'][] = $r;
    }
    return $out;
}

/**
 * Logos des clubs, comme les feuilles de marque d'IANSEO et le module ENGAGEMENT : table Flags, celui de la
 * compétition l'emporte sur le commun.
 *
 * @return array<string, string> Code du club => image (binaire).
 */
function tdm_greffe_logos(array $codes)
{
    global $TDM_TOUR;
    $codes = array_values(array_filter(array_unique($codes), 'strlen'));
    if (!$codes) return [];
    $logos = [];
    $rs = safe_r_sql("SELECT FlCode, FlJPG FROM Flags WHERE FlTournament IN (-1, " . StrSafe_DB($TDM_TOUR) . ")
        AND FlCode IN (" . implode(',', array_map('StrSafe_DB', $codes)) . ") AND FlJPG > '' ORDER BY FlTournament");
    while ($r = safe_fetch($rs)) {
        $img = base64_decode($r->FlJPG, true);
        if ($img !== false && @getimagesizefromstring($img)) $logos[$r->FlCode] = $img;
    }
    return $logos;
}

/**
 * Clé d'une équipe, partagée avec les autres modules (lib/api.php, tdm_api_team_key) : « T-<catégorie>-<code du
 * club>-<numéro> », « #<CoId> » pour un club sans code ; 25 caractères au plus. Fonction pure.
 */
function tdm_team_key($cat, $clubCode, $coId, $sub)
{
    $club = strtoupper(trim((string) $clubCode));
    if ($club === '') $club = '#' . (int) $coId;
    return mb_substr('T-' . $cat . '-' . $club . '-' . max(1, (int) $sub), 0, 25);
}

/** Dépôt public du module ENGAGEMENT (Greffe), pour l'installer. */
const TDM_ENGAGEMENT_URL = 'https://github.com/CorentinA1/GreffeModuleIanseo';

/** Version de l'interface du module ENGAGEMENT, chargée au passage ; 0 s'il n'est pas installé (ou trop ancien). */
function tdm_greffe_eng_api()
{
    global $CFG;
    $f = dirname(__DIR__, 2) . '/ENGAGEMENT/lib/api.php';
    if (!is_file($f)) return 0;
    require_once $f;
    return function_exists('eng_api_version') ? (int) eng_api_version() : 0;
}

/**
 * Prix d'inscription d'une équipe, par catégorie, lus dans le module ENGAGEMENT (jamais modifiés ici).
 * Interface 1 (ENGAGEMENT 1.10.0) : pas de lecture des prix, on les déduit du dû des équipes déjà composées.
 *
 * @param array|null $payments tdm_greffe_payments().
 * @return array|null null si l'inscription par équipe n'y est pas active ; sinon catégorie => prix ou null (inconnu).
 */
function tdm_greffe_prices($payments)
{
    global $TDM_TOUR;
    $api = tdm_greffe_eng_api();
    if ($api >= 2) return eng_api_team_prices($TDM_TOUR);
    return $api === 1 && $payments !== null ? tdm_greffe_prices_from_due($payments) : null;
}

/** Prix par catégorie d'après le dû des équipes (clé « T-<catégorie>-… ») ; null sans équipe ou sans dû. Fonction pure. */
function tdm_greffe_prices_from_due(array $payments)
{
    $out = array_fill_keys(array_keys(TDM_CATEGORIES), null);
    foreach ($payments as $key => $p) {
        $cat = explode('-', (string) $key)[1] ?? '';
        if (array_key_exists($cat, $out) && $p['due'] > 0) $out[$cat] = (float) $p['due'];
    }
    return $out;
}

/**
 * Paiements des équipes tenus par le module ENGAGEMENT (gestion des inscriptions), s'il est installé, en version
 * compatible, et s'il gère cette manche par équipe. Le module n'est pas obligatoire.
 *
 * @return array|null null sans ENGAGEMENT (ou s'il ne gère pas la manche par équipe) ; sinon clé d'équipe =>
 *                    status, method, date, due, left (eng_api_team_payments).
 */
function tdm_greffe_payments()
{
    global $TDM_TOUR;
    if (tdm_greffe_eng_api() < 1) return null;
    return eng_api_team_payments($TDM_TOUR);
}

/**
 * Lignes encore à régler (feuille de greffe « seulement les équipes qui doivent »). Fonction pure.
 *
 * @param array<string, array{code: string, rows: object[]}> $groups tdm_greffe_rows().
 * @param array $payments tdm_greffe_payments() (non null).
 * @return array Mêmes groupes, sans les équipes soldées ni les archers sans équipe ; groupes vides retirés.
 */
function tdm_greffe_only_unpaid(array $groups, array $payments)
{
    $out = [];
    foreach ($groups as $title => $g) {
        $rows = array_values(array_filter($g['rows'], function ($r) use ($payments) {
            if ($r->Team === '') return false;
            $p = $payments[$r->Key] ?? null;
            return $p === null || $p['left'] > 0;
        }));
        if ($rows) $out[$title] = ['code' => $g['code'], 'rows' => $rows];
    }
    return $out;
}
