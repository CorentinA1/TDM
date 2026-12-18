<?php
/**
 * lib/api.php — interface du module TDM pour les autres modules (ENGAGEMENT, gestion des inscriptions).
 *
 * Contrat stable, numéroté par TDM_API_VERSION : un autre module n'utilise que les fonctions tdm_api_*,
 * jamais le reste du code de TDM, et vérifie la version avant de s'en servir. Lecture seule.
 *
 * À inclure par une page qui a déjà chargé la configuration d'IANSEO et ouvert une compétition :
 *
 *     $f = $CFG->DOCUMENT_PATH . 'Modules/Custom/TDM/lib/api.php';
 *     if (is_file($f)) { require_once $f; if (tdm_api_version() >= 1) { … } }
 *
 * Clé d'une équipe (tdm_api_team_key) : « T-<catégorie>-<code du club>-<numéro> », par exemple « T-CL-9900001-2 »
 * (« #<CoId> » à la place d'un code de club vide). Elle ne dépend ni des archers ni des identifiants internes :
 * elle reste la même si les archers sont réimportés ou changent dans l'équipe. 25 caractères au plus.
 */
if (!defined('HTDOCS')) define('HTDOCS', dirname(__DIR__, 4));
// Inclus depuis une fonction d'un autre module : boot.php lit $CFG, qu'il faut alors aller chercher.
global $CFG;
require_once __DIR__ . '/boot.php';
require_once __DIR__ . '/greffe.php';

const TDM_API_VERSION = 1;

/** Version de l'interface. */
function tdm_api_version()
{
    return TDM_API_VERSION;
}

/** Fixe la compétition lue par TDM (ses fonctions lisent $TDM_TOUR). */
function tdm_api_tour($tourId)
{
    $GLOBALS['TDM_TOUR'] = (int) $tourId;
}

/** La compétition est-elle une manche TDM (au moins une épreuve TDM) ? */
function tdm_api_active($tourId)
{
    tdm_api_tour($tourId);
    return (bool) tdm_events();
}

/** Catégories d'équipe du règlement, dans l'ordre : code => libellé (« CL » => « Arc classique »). */
function tdm_api_categories()
{
    return array_map(fn($c) => $c['name'], TDM_CATEGORIES);
}

/** Clé d'une équipe (voir l'en-tête ; calcul dans lib/greffe.php, tdm_team_key). Fonction pure. */
function tdm_api_team_key($cat, $clubCode, $coId, $sub)
{
    return tdm_team_key($cat, $clubCode, $coId, $sub);
}

/**
 * Équipes de la compétition.
 *
 * @return array[] Dans l'ordre des catégories du règlement, puis des clubs et des numéros :
 *   key, cat (« CL »), cat_name, club_id, club_code, club_name, sub (numéro dans le club), name (« Club 2 »),
 *   dep (n° de départ, 0 sans départs), dep_label, target (« 3A » ou ''),
 *   members : [id (EnId), code (licence), name (NOM), first (prénom), sex (1 = femme)].
 *   Ainsi que 'unteamed' : archers d'une division TDM sans équipe (mêmes champs que members, plus cat).
 */
function tdm_api_teams($tourId)
{
    tdm_api_tour($tourId);
    $depMap = tdm_departs_map();
    $sessions = $depMap ? tdm_qualif_sessions() : [];
    $out = ['teams' => [], 'unteamed' => []];
    $inTeam = [];
    foreach (tdm_events() as $code => $ev) {
        $evTeams = tdm_event_teams($ev);
        $targets = tdm_team_targets($evTeams);
        $n = (int) ($depMap[$code] ?? 0);
        foreach ($evTeams as $k => $t) {
            [$tg, $pos] = $targets[$k] ?? [0, 'A'];
            $members = [];
            foreach ($t->Members as $m) {
                $inTeam[(int) $m->EnId] = true;
                // Piège IANSEO : EnFirstName est le NOM de famille, EnName le prénom.
                $members[] = ['id' => (int) $m->EnId, 'code' => (string) $m->EnCode, 'name' => (string) $m->EnFirstName,
                    'first' => (string) $m->EnName, 'sex' => (int) $m->EnSex];
            }
            $out['teams'][] = [
                'key' => tdm_api_team_key($code, $t->ClubCode, $t->CoId, $t->SubTeam),
                'cat' => (string) $code, 'cat_name' => (string) $ev->Name,
                'club_id' => (int) $t->CoId, 'club_code' => (string) $t->ClubCode, 'club_name' => (string) ($t->Members[0]->CoName ?? ''),
                'sub' => (int) $t->SubTeam, 'name' => (string) $t->Name,
                'dep' => $n, 'dep_label' => $n ? tdm_depart_label($n, $sessions[$n] ?? []) : '',
                'target' => tdm_team_target_label($tg, $pos), 'members' => $members,
            ];
        }
    }
    foreach (tdm_setup_archers() as $id => $a) {
        $cat = tdm_category_of_div($a->EnDivision);
        if ($cat === null || isset($inTeam[(int) $id]) || (int) $a->EnStatus > 1) continue;
        $out['unteamed'][] = ['id' => (int) $id, 'code' => (string) $a->EnCode, 'name' => (string) $a->EnFirstName,
            'first' => (string) $a->EnName, 'sex' => (int) $a->EnSex, 'cat' => $cat, 'club_code' => (string) $a->CoCode,
            'club_name' => (string) $a->CoName];
    }
    return $out;
}
