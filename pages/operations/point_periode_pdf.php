<?php
// ============================================================
//  pages/operations/point_periode_pdf.php — Rapport hebdomadaire ou
//  mensuel du site en PDF, sur le modèle du PDF d'un point (point_pdf.php).
// ============================================================
//  Bouton « Rapport du site (PDF) » de la page Point journalier, réservé
//  au coordinateur de site, pour SON site uniquement (pj_peut_rapport_site(),
//  includes/session.php) : rôle coordinateur_site, site affecté et droit
//  « Rapport hebdo / mensuel du site » (module point_rapport_site) dans
//  Administration → Permissions — cf. sql/migration_permission_rapport_site.sql.
//  Le site vient toujours du compte, jamais de l'adresse.
//
//  Paramètres : periode=semaine&jour=AAAA-MM-JJ (semaine ISO du lundi au
//  dimanche contenant ce jour) ou periode=mois&mois=M&annee=AAAA ;
//  soumis=1 pour compter aussi les points pas encore validés.
//
//  Contenu : chiffres clés de la période (comparés à la période
//  précédente), production par type de véhicule, détail par jour
//  (semaine) ou par semaine (mois), films par bobine, PMMA par type,
//  puis rivets, incidents, journées sans production, non posés et
//  observations datés. Seuls les points 18h (et reconstitués depuis
//  OptoPlate) comptent, comme l'export Excel et le tableau de bord.
//
//  Stock : seul le point 18h validé retire du stock (stock_deduit >= 1).
//  Stock au départ = stock actuel + ce qu'ont retiré les points du site
//  depuis le premier jour de la période ; stock à la fin = départ moins
//  ce que déclarent les points de la période (avec les points soumis si
//  l'option est cochée : chiffres alors provisoires).
// ============================================================
use Dompdf\Dompdf;
use Dompdf\Options;

require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../includes/audit.php';
require_once __DIR__ . '/../../vendor/autoload.php';

require_auth();
$user = current_user();
if (!pj_peut_rapport_site($user)) { http_response_code(403); exit('Accès refusé : rapport réservé au coordinateur de site, pour son site.'); }
$site_id = (int)$user['site_id'];

// ── Période
$periode = ($_GET['periode'] ?? '') === 'mois' ? 'mois' : 'semaine';
if ($periode === 'mois') {
    $annee = (int)($_GET['annee'] ?? date('Y'));
    if ($annee < 2000 || $annee > 2100) $annee = (int)date('Y');
    $mois = max(1, min(12, (int)($_GET['mois'] ?? date('n'))));
    $du = sprintf('%04d-%02d-01', $annee, $mois);
    $au = date('Y-m-t', strtotime($du));
} else {
    $jour = (string)($_GET['jour'] ?? date('Y-m-d'));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $jour) || !strtotime($jour)) $jour = date('Y-m-d');
    $lundi = new DateTime($jour);
    $lundi->modify('-' . ((int)$lundi->format('N') - 1) . ' days');
    $du = $lundi->format('Y-m-d');
    $au = (clone $lundi)->modify('+6 days')->format('Y-m-d');
}
if ($du > date('Y-m-d')) { http_response_code(400); exit('Cette période n\'a pas commencé.'); }
$statuts = !empty($_GET['soumis']) ? ['valide', 'en_attente_validation'] : ['valide'];

$site = db_fetch_one("SELECT id, nom" . (db_colonne_existe('sites', 'operation') ? ", operation" : ", 'primo' AS operation")
                   . " FROM sites WHERE id = ?", [$site_id]);
if (!$site) { http_response_code(404); exit('Site introuvable.'); }

$auj      = date('Y-m-d');
$fin_vue  = min($au, $auj);           // jours à venir : pas de ligne
$regle_18h = db_colonne_existe('op_points_journaliers', 'stock_deduit');
$deduit_sql = $regle_18h ? "p2.stock_deduit >= 1" : "p2.statut <> 'rejete'";
$in_st = implode(',', array_fill(0, count($statuts), '?'));

$points = db_fetch_all(
    "SELECT p.*,
            (SELECT COALESCE(SUM(fu.films_utilises),0)   FROM op_films_utilises fu WHERE fu.point_id = p.id) AS films_util,
            (SELECT COALESCE(SUM(fu.films_endommages),0) FROM op_films_utilises fu WHERE fu.point_id = p.id) AS films_end,
            (SELECT COALESCE(SUM(pu.utilises),0)   FROM op_pmma_utilises pu WHERE pu.point_id = p.id) AS pmma_util,
            (SELECT COALESCE(SUM(pu.endommages),0) FROM op_pmma_utilises pu WHERE pu.point_id = p.id) AS pmma_end
       FROM op_points_journaliers p
      WHERE p.site_id = ? AND p.date_point BETWEEN ? AND ?
        AND p.type_point IN ('point_18h','historique') AND p.statut IN ($in_st)
      ORDER BY p.date_point, p.id",
    array_merge([$site_id, $du, $au], $statuts));
$ids = array_map(fn($p) => (int)$p['id'], $points);
$in_ids = $ids ? implode(',', $ids) : '0';

// ── Libellés et petites fonctions (préfixe pp_ : pas de collision avec point_pdf.php)
$pp_mois  = ['', 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août',
             'septembre', 'octobre', 'novembre', 'décembre'];
$pp_jours = ['dimanche', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi'];
$ETAPES = [
    'verification' => 'Vérification', 'impression' => 'Impression', 'lamination' => 'Lamination',
    'percee' => 'Percée', 'fissuree' => 'Plaque fissurée', 'transport' => 'Transport',
    'stockage' => 'Stockage', 'autre' => 'Autre', 'pose' => 'Pose (ancien)',
];
$MOTIFS_SP = ['jour_ferie' => 'Jour férié', 'panne_systeme' => 'Panne du système',
              'coupure_electricite' => "Coupure d'électricité", 'absence_personnel' => 'Absence de personnel',
              'rupture_stock' => 'Rupture de stock', 'site_ferme' => 'Site fermé', 'autre' => 'Autre'];
$OBS_LIB = ['info' => 'Info', 'alerte' => 'Alerte', 'relance' => 'Relance', 'incident' => 'Incident',
            'urgence' => 'Urgence', 'autre' => 'Observation'];
function pp_dec($v): string { $s = number_format((float)$v, 2, ',', ' '); return rtrim(rtrim($s, '0'), ','); }
function pp_pl(int $n, string $mot): string { return "$n $mot" . ($n > 1 ? 's' : ''); }
$jj = fn(string $d) => date('d/m', strtotime($d));

// ── Production : section principale + duplicatas + post-immat, par type
$est_reimmat = ($site['operation'] ?? 'primo') === 'reimmat_post';
$TYPES_VEH = ['vp' => 'Véhicule particulier', 'camion' => 'Camion', 'semi' => 'Semi-remorque', 'moto' => 'Moto'];
$PLAQUES_PAR = ['vp' => 2, 'camion' => 2, 'semi' => 1, 'moto' => 1];
$prod = [];   // type => [base, dup, pi]
$tot = ['base' => ['engins' => 0, 'plaques' => 0], 'dup' => ['engins' => 0, 'plaques' => 0], 'pi' => ['engins' => 0, 'plaques' => 0]];
foreach ($TYPES_VEH as $k => $l) $prod[$k] = ['base' => 0, 'dup' => 0, 'pi' => 0];
$heures = 0.0; $eng_avec_heures = 0; $vh_saisies = [];
$riv = ['util' => 0, 'g' => 0, 'e' => 0, 'end' => 0, 'g_end' => 0, 'e_end' => 0];
$np = ['conc' => 0, 'usag' => 0];
$nb_valides = 0; $nb_attente = 0; $nb_ecart = 0; $nb_controles = 0;
$par_jour = [];   // date => ligne
$sans_prod = []; $observations = [];
foreach ($points as $p) {
    foreach ($TYPES_VEH as $k => $l) {
        $prod[$k]['base'] += (int)($p["nb_$k"] ?? 0);
        $prod[$k]['dup']  += (int)($p["nb_{$k}_duplicata"] ?? 0);
        $prod[$k]['pi']   += (int)($p["nb_{$k}_postimmat"] ?? 0);
    }
    $e_b = (int)$p['total_engins'];               $pl_b = (int)$p['total_plaques'];
    $e_d = (int)($p['total_engins_duplicata'] ?? 0); $pl_d = (int)($p['total_plaques_duplicata'] ?? 0);
    $e_p = (int)($p['total_engins_postimmat'] ?? 0); $pl_p = (int)($p['total_plaques_postimmat'] ?? 0);
    $tot['base']['engins'] += $e_b; $tot['base']['plaques'] += $pl_b;
    $tot['dup']['engins']  += $e_d; $tot['dup']['plaques']  += $pl_d;
    $tot['pi']['engins']   += $e_p; $tot['pi']['plaques']   += $pl_p;
    $eng = $e_b + $e_d + $e_p;
    // Journée sans production : ses heures ne comptent pas dans la cadence.
    $h = !empty($p['sans_production']) ? 0.0 : (float)($p['nb_heures_travail'] ?? 0);
    if ($h > 0) { $heures += $h; $eng_avec_heures += $eng; }
    elseif ((float)($p['moyenne_prod'] ?? 0) > 0) $vh_saisies[] = (float)$p['moyenne_prod'];

    $g = (int)($p['rivets_gonflables'] ?? 0); $e = (int)($p['rivets_eclates'] ?? 0);
    $riv['g'] += $g; $riv['e'] += $e; $riv['util'] += ($g + $e) ?: (int)($p['rivets_utilises'] ?? 0);
    $riv['end'] += (int)($p['rivets_endommages'] ?? 0);
    $riv['g_end'] += (int)($p['rivets_gonflables_end'] ?? 0); $riv['e_end'] += (int)($p['rivets_eclates_end'] ?? 0);
    $np['conc'] += (int)($p['non_poses_concessionnaires'] ?? 0); $np['usag'] += (int)($p['non_poses_usagers'] ?? 0);

    $p['statut'] === 'valide' ? $nb_valides++ : $nb_attente++;
    $comp = !empty($p['ecart_optoplate']) ? json_decode((string)$p['ecart_optoplate'], true) : null;
    if (is_array($comp)) { $nb_controles++; if (!empty($comp['has_ecart'])) $nb_ecart++; }

    $d = $p['date_point'];
    $par_jour[$d] ??= ['engins' => 0, 'plaques' => 0, 'heures' => 0.0, 'vh' => 0.0, 'films' => 0, 'pmma' => 0,
                       'endo' => 0, 'etat' => [], 'attente' => false];
    $j = &$par_jour[$d];
    $j['engins'] += $eng; $j['plaques'] += $pl_b + $pl_d + $pl_p;
    $j['heures'] += $h; if ($h <= 0 && (float)($p['moyenne_prod'] ?? 0) > 0) $j['vh'] = (float)$p['moyenne_prod'];
    $j['films'] += (int)$p['films_util']; $j['pmma'] += (int)$p['pmma_util'];
    $j['endo']  += (int)$p['films_end'] + (int)$p['pmma_end'] + (int)($p['rivets_endommages'] ?? 0);
    if (!empty($p['sans_production'])) {
        $m = $MOTIFS_SP[$p['motif_sans_production'] ?? ''] ?? 'motif non précisé';
        $j['etat'][] = "Sans production : $m";
        $c = trim((string)($p['commentaire_sans_production'] ?? ''));
        $sans_prod[] = $jj($d) . " : $m" . ($c !== '' ? " ($c)" : '');
    } elseif (($p['type_point'] ?? '') === 'historique') {
        $j['etat'][] = 'Reconstitué (OptoPlate)';
    }
    if ($p['statut'] !== 'valide') $j['attente'] = true;
    unset($j);

    // Observations saisies : liste JSON [{type, texte}] ou texte libre (anciens points)
    $o = trim((string)($p['observations'] ?? ''));
    if ($o !== '' && ($p['type_point'] ?? '') !== 'historique') {
        $liste = json_decode($o, true);
        foreach (is_array($liste) ? $liste : [['type' => 'autre', 'texte' => $o]] as $ob) {
            $t = trim((string)($ob['texte'] ?? ''));
            if ($t !== '') $observations[] = [$jj($d), $OBS_LIB[$ob['type'] ?? ''] ?? 'Observation', $t];
        }
    }
}
$eng_total = $tot['base']['engins'] + $tot['dup']['engins'] + $tot['pi']['engins'];
$plq_total = $tot['base']['plaques'] + $tot['dup']['plaques'] + $tot['pi']['plaques'];
$par_operation = $est_reimmat || $tot['dup']['engins'] + $tot['pi']['engins'] > 0;
$vh = $heures > 0 ? $eng_avec_heures / $heures : ($vh_saisies ? array_sum($vh_saisies) / count($vh_saisies) : 0);

// Jours de la période jusqu'à aujourd'hui : avec point, produits, sans point
$jours_periode = [];
for ($t = strtotime($du); $t <= strtotime($fin_vue); $t = strtotime('+1 day', $t)) $jours_periode[] = date('Y-m-d', $t);
$jours_produits = count(array_filter($par_jour, fn($j) => $j['engins'] > 0));
// Points 18h de la période non comptés (pas encore validés, option non
// cochée ; brouillon ; modification demandée) : ces jours ont un point.
$non_comptes = [];
foreach (db_fetch_all(
    "SELECT date_point, statut FROM op_points_journaliers
      WHERE site_id = ? AND date_point BETWEEN ? AND ? AND type_point = 'point_18h' AND statut NOT IN ($in_st)",
    array_merge([$site_id, $du, $fin_vue], $statuts)) as $nc)
    if (!isset($par_jour[$nc['date_point']])) $non_comptes[$nc['date_point']] = $nc['statut'];
$NC_LIB = ['brouillon' => 'brouillon', 'rejete' => 'modification demandée', 'en_attente_validation' => 'en attente de validation'];
$jours_sans_point = array_values(array_filter($jours_periode, fn($d) => !isset($par_jour[$d]) && !isset($non_comptes[$d])));

// ── Période précédente (même longueur), points validés : pour situer les engins
if ($periode === 'mois') {
    $prec_du = date('Y-m-01', strtotime("$du -1 month"));
    $prec_au = date('Y-m-t', strtotime($prec_du));
    $prec_lib = 'mois précédent';
} else {
    $prec_du = date('Y-m-d', strtotime("$du -7 days"));
    $prec_au = date('Y-m-d', strtotime("$au -7 days"));
    $prec_lib = 'semaine précédente';
}
$dup_ok = db_colonne_existe('op_points_journaliers', 'total_engins_duplicata');
$prec = db_fetch_one(
    "SELECT COUNT(*) AS n, COALESCE(SUM(total_engins" . ($dup_ok ? " + COALESCE(total_engins_duplicata,0) + COALESCE(total_engins_postimmat,0)" : "") . "),0) AS eng
       FROM op_points_journaliers
      WHERE site_id = ? AND date_point BETWEEN ? AND ? AND statut = 'valide' AND type_point IN ('point_18h','historique')",
    [$site_id, $prec_du, $prec_au]);
$sous_eng = ((int)($prec['n'] ?? 0) > 0)
    ? $prec_lib . ' : ' . (int)$prec['eng'] . ' (' . ($eng_total - (int)$prec['eng'] > 0 ? '+' : '') . ($eng_total - (int)$prec['eng']) . ')'
    : $prec_lib . ' : aucun point';

// ── Colonnes d'utilisation : un jour (semaine) ou une semaine ISO (mois)
$cols = [];       // clé => libellé court
$col_debut = [];  // clé => premier jour de la colonne dans la période
if ($periode === 'mois') {
    for ($t = strtotime($du); $t <= strtotime($au); $t = strtotime('+1 day', $t)) {
        $k = date('o-\WW', $t);
        $cols[$k] ??= 'S' . (int)date('W', $t);
        $col_debut[$k] ??= date('Y-m-d', $t);
    }
} else {
    $abr = ['Di', 'Lu', 'Ma', 'Me', 'Je', 'Ve', 'Sa'];
    for ($t = strtotime($du); $t <= strtotime($au); $t = strtotime('+1 day', $t))
        $cols[date('Y-m-d', $t)] = $abr[(int)date('w', $t)] . ' ' . date('d', $t);
    $col_debut = array_combine(array_keys($cols), array_keys($cols));
}
$col_de = fn(string $date) => $periode === 'mois' ? date('o-\WW', strtotime($date)) : $date;
// Colonne pas encore commencée (jour ou semaine à venir) : laissée vide.
$col_future = fn(string $k) => $col_debut[$k] > $auj;

// ── Films : tout le stock de bobines du site au départ de la période
//    (bobines actives entrées avant la fin de la période, bobines épuisées
//    ou retirées depuis le premier jour, bobines utilisées par les points),
//    l'utilisation de chaque jour (ou semaine) et le reste.
$nc_films = db_colonne_existe('op_films_utilises', 'non_conformes');
$films = db_fetch_all(
    "SELECT b.id, b.numero, b.type_code, b.films_restants AS actuels,
            (SELECT COALESCE(SUM(f2.films_utilises + f2.films_endommages),0)
               FROM op_films_utilises f2 JOIN op_points_journaliers p2 ON p2.id = f2.point_id
              WHERE f2.bobine_id = b.id AND p2.date_point >= ? AND $deduit_sql) AS retires_depuis
       FROM op_bobines b
      WHERE b.id IN (SELECT fu.bobine_id FROM op_films_utilises fu WHERE fu.point_id IN ($in_ids))
         OR (b.site_id = ? AND b.statut IN ('en_cours','en_stock')
             AND COALESCE(b.date_creation, CAST(b.created_at AS DATE)) <= ?)
         OR (b.site_id = ? AND b.id IN (SELECT f3.bobine_id FROM op_films_utilises f3
                                          JOIN op_points_journaliers p3 ON p3.id = f3.point_id
                                         WHERE p3.site_id = ? AND p3.date_point >= ? AND " . str_replace('p2.', 'p3.', $deduit_sql) . "))
      ORDER BY b.numero",
    [$du, $site_id, $au, $site_id, $site_id, $du]);
$util_films = [];   // bobine_id => [col => utilisés], 'endo', 'nc'
foreach (db_fetch_all(
    "SELECT fu.bobine_id, p.date_point, SUM(fu.films_utilises) AS util, SUM(fu.films_endommages) AS endo,
            " . ($nc_films ? "SUM(COALESCE(fu.non_conformes,0))" : "0") . " AS nc
       FROM op_films_utilises fu JOIN op_points_journaliers p ON p.id = fu.point_id
      WHERE fu.point_id IN ($in_ids)
      GROUP BY fu.bobine_id, p.date_point") as $u) {
    $r = &$util_films[(int)$u['bobine_id']];
    $c = $col_de($u['date_point']);
    $r['cols'][$c] = ($r['cols'][$c] ?? 0) + (int)$u['util'];
    $r['endo'] = ($r['endo'] ?? 0) + (int)$u['endo'];
    $r['nc']   = ($r['nc'] ?? 0) + (int)$u['nc'];
    unset($r);
}
foreach ($films as $i => &$f) {
    $u = $util_films[(int)$f['id']] ?? [];
    $f['cols']   = $u['cols'] ?? [];
    $f['util']   = array_sum($f['cols']);
    $f['endo']   = (int)($u['endo'] ?? 0);
    $f['nc']     = (int)($u['nc'] ?? 0);
    $f['depart'] = (int)$f['actuels'] + (int)$f['retires_depuis'];
    $f['fin']    = max(0, $f['depart'] - $f['util'] - $f['endo']);
    if ($f['depart'] <= 0 && !$u) unset($films[$i]);   // déjà vide au départ
}
unset($f);
$films = array_values($films);

// ── PMMA : tous les types du site (stock_pmma_site) et ceux utilisés ;
//    les non conformes sortent du stock.
$nc_pmma = db_colonne_existe('op_pmma_utilises', 'non_conformes');
$pmma_util = [];
foreach (db_fetch_all(
    "SELECT pu.type_pmma, p.date_point, SUM(pu.utilises) AS util, SUM(pu.endommages) AS endo,
            " . ($nc_pmma ? "SUM(COALESCE(pu.non_conformes,0))" : "0") . " AS nc
       FROM op_pmma_utilises pu JOIN op_points_journaliers p ON p.id = pu.point_id
      WHERE pu.point_id IN ($in_ids)
      GROUP BY pu.type_pmma, p.date_point") as $u) {
    $r = &$pmma_util[$u['type_pmma']];
    $c = $col_de($u['date_point']);
    $r['cols'][$c] = ($r['cols'][$c] ?? 0) + (int)$u['util'];
    $r['endo'] = ($r['endo'] ?? 0) + (int)$u['endo'];
    $r['nc']   = ($r['nc'] ?? 0) + (int)$u['nc'];
    unset($r);
}
$types_pmma = array_column(db_fetch_all("SELECT type_pmma, quantite FROM stock_pmma_site WHERE site_id = ?", [$site_id]), 'quantite', 'type_pmma');
foreach (array_keys($pmma_util) as $t) $types_pmma[$t] ??= 0;
$pmma = [];
foreach ($types_pmma as $t => $qte) {
    $ret = (int)db_fetch_value(
        "SELECT COALESCE(SUM(u2.utilises + u2.endommages" . ($nc_pmma ? " + COALESCE(u2.non_conformes,0)" : "") . "),0)
           FROM op_pmma_utilises u2 JOIN op_points_journaliers p2 ON p2.id = u2.point_id
          WHERE u2.type_pmma = ? AND p2.site_id = ? AND p2.date_point >= ? AND $deduit_sql", [$t, $site_id, $du]);
    $u = $pmma_util[$t] ?? [];
    $m = ['type_pmma' => $t, 'cols' => $u['cols'] ?? [], 'endo' => (int)($u['endo'] ?? 0), 'nc' => (int)($u['nc'] ?? 0),
          'depart' => (int)$qte + $ret];
    $m['util'] = array_sum($m['cols']);
    $m['fin']  = max(0, $m['depart'] - $m['util'] - $m['endo'] - $m['nc']);
    if ($m['depart'] > 0 || $u) $pmma[] = $m;
}
usort($pmma, fn($x, $y) => strnatcasecmp($x['type_pmma'], $y['type_pmma']));

// ── Incidents déclarés (endommagements), datés
$endo_objet_ok = db_colonne_existe('op_endommagements', 'objet');
$endo_conso_ok = db_colonne_existe('op_endommagements', 'numero_consommable');
$incidents = db_fetch_all(
    "SELECT p.date_point, e.film_no, e.personne, e.etape, e.cause, b.numero AS bobine_num"
    . ($endo_objet_ok ? ", e.objet, e.sous_type" : ", 'film' AS objet, NULL AS sous_type")
    . ($endo_conso_ok ? ", e.numero_consommable" : ", NULL AS numero_consommable")
    . " FROM op_endommagements e
        JOIN op_points_journaliers p ON p.id = e.point_id
        LEFT JOIN op_bobines b ON b.id = e.bobine_id
       WHERE e.point_id IN ($in_ids) ORDER BY p.date_point, e.id");
$MAX_LIGNES = 12;

// ── Détail : par jour (semaine), par semaine (mois)
$detail = [];
if ($periode === 'mois') {
    foreach ($jours_periode as $d) {
        $k = date('o-\WW', strtotime($d));
        $detail[$k] ??= ['lib' => '', 'deb' => $d, 'fin' => $d, 'jours' => 0, 'pts' => 0, 'engins' => 0, 'plaques' => 0,
                         'heures' => 0.0, 'eng_h' => 0, 'films' => 0, 'pmma' => 0, 'endo' => 0, 'sp' => 0, 'attente' => false];
        $s = &$detail[$k];
        $s['fin'] = $d; $s['jours']++;
        if (isset($par_jour[$d])) {
            $j = $par_jour[$d];
            $s['pts']++; $s['engins'] += $j['engins']; $s['plaques'] += $j['plaques'];
            if ($j['heures'] > 0) { $s['heures'] += $j['heures']; $s['eng_h'] += $j['engins']; }
            $s['films'] += $j['films']; $s['pmma'] += $j['pmma']; $s['endo'] += $j['endo'];
            if (array_filter($j['etat'], fn($x) => str_starts_with($x, 'Sans production'))) $s['sp']++;
            if ($j['attente']) $s['attente'] = true;
        }
        unset($s);
    }
    foreach ($detail as $k => &$s) $s['lib'] = 'Semaine ' . (int)substr($k, 6) . ' (' . $jj($s['deb']) . ' – ' . $jj($s['fin']) . ')';
    unset($s);
}

// ── En-tête
$titre = $periode === 'mois'
    ? 'Point mensuel'
    : 'Point hebdomadaire';
$sous_titre = $periode === 'mois'
    ? ucfirst($pp_mois[(int)date('n', strtotime($du))]) . ' ' . date('Y', strtotime($du))
    : 'Semaine ' . (int)date('W', strtotime($du)) . ', du ' . $pp_jours[(int)date('w', strtotime($du))] . ' ' . date('d/m', strtotime($du))
      . ' au ' . $pp_jours[(int)date('w', strtotime($au))] . ' ' . date('d/m/Y', strtotime($au));
if (!$points)                 [$pill_cls, $pill_mot] = ['vide', 'Aucun point'];
elseif ($nb_attente > 0)      [$pill_cls, $pill_mot] = ['attente', 'Provisoire'];
elseif ($au > $auj)           [$pill_cls, $pill_mot] = ['attente', 'Période en cours'];
else                          [$pill_cls, $pill_mot] = ['valide', 'Points validés'];

$tuile_ecart = $nb_controles === 0 ? ['val' => '-', 'sous' => 'non contrôlé', 'cls' => 'neutre']
    : ($nb_ecart > 0 ? ['val' => (string)$nb_ecart, 'sous' => ($nb_ecart > 1 ? 'jours' : 'jour') . " en écart sur $nb_controles contrôlé" . ($nb_controles > 1 ? 's' : ''), 'cls' => 'ko']
                     : ['val' => '0', 'sous' => "sur $nb_controles " . ($nb_controles > 1 ? 'jours contrôlés' : 'jour contrôlé'), 'cls' => 'ok']);

$rub_n = 0;
ob_start();
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<style>
  @page { margin: 0 0 44px 0; }
  body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #14213d; line-height: 1.25; margin: 0; }
  table { width: 100%; border-collapse: collapse; }
  tr { page-break-inside: avoid; }
  .page { padding: 0 44px; }
  .lisere { background: #0b2a5b; height: 9px; }
  .entete td { vertical-align: bottom; padding: 14px 0 9px 0; border-bottom: 3px solid #1b75bc; }
  .ref { font-size: 10.5px; color: #4a5d80; }
  h1 { font-family: "Times New Roman", Times, serif; font-size: 28px; font-weight: bold; margin: 2px 0 0 0; line-height: 1.1; color: #0b2a5b; }
  .sous { font-size: 12px; color: #35476b; margin-top: 3px; }
  .pill { display: inline-block; padding: 4px 12px; font-size: 12.5px; font-weight: bold; }
  .p-valide { background: #dff3e6; color: #12643a; } .p-attente { background: #ffefc7; color: #7a4d00; }
  .p-vide { background: #e6e9ef; color: #424b5e; }
  .tuiles { border-collapse: separate; border-spacing: 0; margin: 11px 0 0 0; width: 100%; }
  .tuiles td.sp { width: 9px; padding: 0; border: 0; background: #fff; }
  .tuile { background: #eef3fb; border: 1px solid #c9d6ea; padding: 5px 10px 4px 10px; text-align: left; width: 24%; vertical-align: top; }
  .tuile .n { font-size: 26px; font-weight: bold; color: #0b2a5b; line-height: 1.1; }
  .tuile .l { font-size: 11.5px; color: #35517f; margin-top: 2px; }
  .tuile .s { font-size: 9.5px; color: #66748f; margin-top: 1px; }
  .tuile.ko { background: #fbe9e6; border-color: #e3a199; } .tuile.ko .n { color: #b42318; } .tuile.ko .l { color: #8f2a1f; }
  .tuile.ok { background: #e3f4ea; border-color: #9bd1b0; } .tuile.ok .n { color: #1a7a43; } .tuile.ok .l { color: #1a6a3d; }
  .tuile.neutre .n { color: #8691a6; }
  table.rub { margin: 11px 0 3px 0; page-break-after: avoid; }
  table.rub td { background: #0b2a5b; color: #fff; font-size: 13px; font-weight: bold; padding: 3px 10px; vertical-align: middle; }
  table.rub td.num { width: 14px; background: #1b75bc; text-align: center; }
  h3 { font-size: 11.5px; font-weight: bold; color: #0b2a5b; margin: 6px 0 1px 0; page-break-after: avoid; }
  td, th { padding: 1px 6px; vertical-align: top; line-height: 1.2; }
  th { text-align: left; font-size: 9.5px; color: #35517f; font-weight: bold; border-bottom: 1px solid #9fb3d1; }
  .r { text-align: right; }
  .tot td { background: #eaf2fb; border-top: 1px solid #0b2a5b; font-weight: bold; color: #0b2a5b; }
  .ecart { color: #b42318; font-weight: bold; }
  .muet { color: #8691a6; }
  .attente { color: #7a4d00; }
  .avis { background: #eef2f8; border: 0.75px solid #c2cde0; padding: 6px 10px; margin-top: 8px; color: #35476b; }
  .sign td { padding-top: 10px; font-size: 10px; color: #35476b; border-top: 1px solid #1b75bc; }
  .lignes div { margin-top: 2px; }
  .l-inc { color: #b42318; font-weight: bold; } .l-np { color: #7a4d00; font-weight: bold; } .l-obs, .l-riv { color: #0b2a5b; font-weight: bold; }
  .date { color: #4a5d80; }
  table.stk td, table.stk th { padding: 1px 4px; font-size: 9.5px; }
  table.stk th.c, table.stk td.c { width: 30px; }
  table.stk td.b { font-weight: bold; }
  table.stk tr.inactif td { color: #66748f; }
  .aide { font-size: 9.5px; color: #66748f; margin: 0 0 2px 0; }
</style>
</head>
<body>
<div class="lisere"></div>
<div class="page">

<table class="entete"><tr>
  <td>
    <?php $logo = pdf_logo_img('20px'); if ($logo): ?><div style="margin-bottom:5px"><?= $logo ?></div><?php endif; ?>
    <div class="ref"><?= h($titre) ?> &nbsp;·&nbsp; points 18h</div>
    <h1><?= h($site['nom']) ?></h1>
    <div class="sous"><?= h($sous_titre) ?></div>
  </td>
  <td class="r" style="width:170px"><span class="pill p-<?= $pill_cls ?>"><?= h($pill_mot) ?></span></td>
</tr></table>

<table class="tuiles"><tr>
  <td class="tuile"><div class="n"><?= $eng_total ?></div><div class="l">Engins posés</div><div class="s"><?= $jours_produits ? pp_dec(round($eng_total / $jours_produits, 1)) . ' par jour produit' : '&nbsp;' ?></div><div class="s"><?= h($sous_eng) ?></div></td><td class="sp"></td>
  <td class="tuile"><div class="n"><?= $plq_total ?></div><div class="l">Plaques</div><div class="s"><?= $vh > 0 ? pp_dec(round($vh, 1)) . ' véhicules par heure' : '&nbsp;' ?></div></td><td class="sp"></td>
  <td class="tuile"><div class="n"><?= $jours_produits ?><span style="font-size:15px;color:#66748f"> / <?= count($jours_periode) ?></span></div><div class="l">Jours produits</div><div class="s"><?= h(implode(' · ', array_filter([
      count($sans_prod) ? count($sans_prod) . ' sans production' : '',
      count($jours_sans_point) + count($non_comptes) ? (count($jours_sans_point) + count($non_comptes)) . ' sans point' : '']))) ?: '&nbsp;' ?></div></td><td class="sp"></td>
  <td class="tuile <?= $tuile_ecart['cls'] ?>"><div class="n"><?= h($tuile_ecart['val']) ?></div><div class="l">Écart OptoPlate</div><div class="s"><?= h($tuile_ecart['sous']) ?></div></td>
</tr></table>

<?php if ($nb_attente > 0): ?>
<div class="avis"><?= pp_pl($nb_attente, 'point') ?> de la période <?= $nb_attente > 1 ? 'ne sont' : "n'est" ?> pas encore <?= $nb_attente > 1 ? 'validés' : 'validé' ?> par le superviseur : les chiffres peuvent changer.</div>
<?php elseif ($au > $auj): ?>
<div class="avis">La période n'est pas terminée : chiffres arrêtés au <?= date('d/m/Y', strtotime($fin_vue)) ?>.</div>
<?php endif; ?>

<table class="rub"><tr><td class="num"><?= ++$rub_n ?></td><td>Pose des plaques</td></tr></table>
<h3>Production de la période</h3>
<?php $lignes_types = array_filter($prod, fn($v) => $v['base'] + $v['dup'] + $v['pi'] > 0); ?>
<?php if (!$lignes_types): ?>
<div class="muet">Aucun engin posé sur la période.</div>
<?php elseif ($par_operation): ?>
<table>
  <tr><th>Type de véhicule</th><th class="r"><?= $est_reimmat ? 'Ré-immat' : 'Primo' ?></th><th class="r">Duplicata</th><th class="r">Post-immat.</th><th class="r">Total</th></tr>
  <?php foreach ($lignes_types as $k => $v): ?>
  <tr><td><?= h($TYPES_VEH[$k]) ?></td><td class="r"><?= $v['base'] ?></td><td class="r"><?= $v['dup'] ?></td><td class="r"><?= $v['pi'] ?></td><td class="r"><?= $v['base'] + $v['dup'] + $v['pi'] ?></td></tr>
  <?php endforeach; ?>
  <tr class="tot"><td>Engins posés</td><td class="r"><?= $tot['base']['engins'] ?></td><td class="r"><?= $tot['dup']['engins'] ?></td><td class="r"><?= $tot['pi']['engins'] ?></td><td class="r"><?= $eng_total ?></td></tr>
  <tr><td style="font-weight:bold">Plaques</td><td class="r"><?= $tot['base']['plaques'] ?></td><td class="r"><?= $tot['dup']['plaques'] ?></td><td class="r"><?= $tot['pi']['plaques'] ?></td><td class="r" style="font-weight:bold"><?= $plq_total ?></td></tr>
</table>
<?php else: ?>
<table>
  <tr><th>Type de véhicule</th><th class="r">Engins</th><th class="r">Plaques</th></tr>
  <?php foreach ($lignes_types as $k => $v): ?>
  <tr><td><?= h($TYPES_VEH[$k]) ?></td><td class="r"><?= $v['base'] ?></td><td class="r"><?= $v['base'] * $PLAQUES_PAR[$k] ?></td></tr>
  <?php endforeach; ?>
  <tr class="tot"><td>Total</td><td class="r"><?= $eng_total ?></td><td class="r"><?= $plq_total ?></td></tr>
</table>
<?php endif; ?>

<?php if ($periode === 'mois'): ?>
<h3>Semaine par semaine</h3>
<table>
  <tr><th>Semaine</th><th class="r">Points</th><th class="r">Engins</th><th class="r">Plaques</th><th class="r">Véh./h</th><th class="r">Films</th><th class="r">PMMA</th><th class="r">Endommagés</th></tr>
  <?php foreach ($detail as $s): $svh = $s['heures'] > 0 ? $s['eng_h'] / $s['heures'] : 0; ?>
  <tr><td><?= h($s['lib']) ?><?= $s['attente'] ? ' <span class="attente">(provisoire)</span>' : '' ?></td>
      <td class="r<?= $s['pts'] < $s['jours'] ? ' attente' : '' ?>"><?= $s['pts'] ?> / <?= $s['jours'] ?></td>
      <td class="r"><?= $s['engins'] ?></td><td class="r"><?= $s['plaques'] ?></td>
      <td class="r"><?= $svh > 0 ? pp_dec(round($svh, 1)) : '<span class="muet">-</span>' ?></td>
      <td class="r"><?= $s['films'] ?></td><td class="r"><?= $s['pmma'] ?></td>
      <td class="r<?= $s['endo'] ? ' ecart' : ' muet' ?>"><?= $s['endo'] ?: '-' ?></td></tr>
  <?php endforeach; ?>
  <tr class="tot"><td>Total</td><td class="r"><?= count($par_jour) ?> / <?= count($jours_periode) ?></td><td class="r"><?= $eng_total ?></td><td class="r"><?= $plq_total ?></td>
      <td class="r"><?= $vh > 0 ? pp_dec(round($vh, 1)) : '-' ?></td><td class="r"><?= array_sum(array_column($par_jour, 'films')) ?></td>
      <td class="r"><?= array_sum(array_column($par_jour, 'pmma')) ?></td><td class="r"><?= array_sum(array_column($par_jour, 'endo')) ?: '-' ?></td></tr>
</table>
<?php else: ?>
<h3>Jour par jour</h3>
<table>
  <tr><th>Jour</th><th class="r">Engins</th><th class="r">Plaques</th><th class="r">Véh./h</th><th class="r">Films</th><th class="r">PMMA</th><th class="r">Endommagés</th><th>État</th></tr>
  <?php foreach ($jours_periode as $d): $j = $par_jour[$d] ?? null;
        $lib = ucfirst($pp_jours[(int)date('w', strtotime($d))]) . ' ' . date('d/m', strtotime($d)); ?>
  <?php if (!$j): ?>
  <tr class="muet"><td><?= h($lib) ?></td><td class="r">-</td><td class="r">-</td><td class="r">-</td><td class="r">-</td><td class="r">-</td><td class="r">-</td><td><?= isset($non_comptes[$d]) ? 'Point ' . h($NC_LIB[$non_comptes[$d]] ?? $non_comptes[$d]) . ', non compté' : 'Aucun point 18h' ?></td></tr>
  <?php else: $jvh = $j['heures'] > 0 ? $j['engins'] / $j['heures'] : $j['vh']; ?>
  <tr><td><?= h($lib) ?></td><td class="r"><?= $j['engins'] ?></td><td class="r"><?= $j['plaques'] ?></td>
      <td class="r"><?= $jvh > 0 ? pp_dec(round($jvh, 1)) : '<span class="muet">-</span>' ?></td>
      <td class="r"><?= $j['films'] ?></td><td class="r"><?= $j['pmma'] ?></td>
      <td class="r<?= $j['endo'] ? ' ecart' : ' muet' ?>"><?= $j['endo'] ?: '-' ?></td>
      <td<?= $j['attente'] ? ' class="attente"' : '' ?>><?= h(implode(' · ', array_merge($j['etat'], $j['attente'] ? ['En attente de validation'] : ($j['etat'] ? [] : ['Validé'])))) ?></td></tr>
  <?php endif; ?>
  <?php endforeach; ?>
  <tr class="tot"><td>Total</td><td class="r"><?= $eng_total ?></td><td class="r"><?= $plq_total ?></td><td class="r"><?= $vh > 0 ? pp_dec(round($vh, 1)) : '-' ?></td>
      <td class="r"><?= array_sum(array_column($par_jour, 'films')) ?></td><td class="r"><?= array_sum(array_column($par_jour, 'pmma')) ?></td>
      <td class="r"><?= array_sum(array_column($par_jour, 'endo')) ?: '-' ?></td><td></td></tr>
</table>
<?php if ($au > $auj): ?><div class="muet" style="margin-top:2px">Jours à venir non affichés.</div><?php endif; ?>
<?php endif; ?>

<?php
// Tableau de stock : départ, utilisation par colonne (jour ou semaine), endommagés,
// non conformes, reste. $lignes : [libellé, sous-libellé, ligne].
$pp_tableau_stock = function (string $titre_col, array $lignes, string $lib_total) use ($cols, $col_future, $periode): string {
    $o = '<table class="stk"><tr><th>' . h($titre_col) . '</th><th class="r">Départ</th>';
    foreach ($cols as $lib) $o .= '<th class="r c">' . str_replace(' ', '<br>', h($lib)) . '</th>';
    $o .= '<th class="r">Utilisés</th><th class="r">Endom.</th><th class="r">Non conf.</th><th class="r">Reste</th></tr>';
    $tot = ['depart' => 0, 'util' => 0, 'endo' => 0, 'nc' => 0, 'fin' => 0, 'cols' => []];
    foreach ($lignes as [$lib, $sous, $l]) {
        $o .= '<tr' . ($l['util'] + $l['endo'] + $l['nc'] === 0 ? ' class="inactif"' : '') . '><td>' . h($lib)
            . ($sous !== '' ? ' <span class="muet">' . h($sous) . '</span>' : '') . '</td><td class="r">' . $l['depart'] . '</td>';
        foreach ($cols as $k => $_) {
            $v = (int)($l['cols'][$k] ?? 0);
            $tot['cols'][$k] = ($tot['cols'][$k] ?? 0) + $v;
            $o .= '<td class="r c">' . ($col_future($k) ? '' : ($v ? $v : '<span class="muet">-</span>')) . '</td>';
        }
        $o .= '<td class="r b">' . ($l['util'] ?: '<span class="muet">0</span>') . '</td>'
            . '<td class="r' . ($l['endo'] ? ' ecart' : ' muet') . '">' . ($l['endo'] ?: '-') . '</td>'
            . '<td class="r' . ($l['nc'] ? ' ecart' : ' muet') . '">' . ($l['nc'] ?: '-') . '</td>'
            . '<td class="r b">' . $l['fin'] . '</td></tr>';
        foreach (['depart', 'util', 'endo', 'nc', 'fin'] as $c) $tot[$c] += $l[$c];
    }
    if (count($lignes) > 1) {
        $o .= '<tr class="tot"><td>' . h($lib_total) . '</td><td class="r">' . $tot['depart'] . '</td>';
        foreach ($cols as $k => $_) $o .= '<td class="r c">' . ($col_future($k) ? '' : ($tot['cols'][$k] ?? 0 ?: '-')) . '</td>';
        $o .= '<td class="r">' . $tot['util'] . '</td><td class="r">' . ($tot['endo'] ?: '-') . '</td><td class="r">' . ($tot['nc'] ?: '-')
            . '</td><td class="r">' . $tot['fin'] . '</td></tr>';
    }
    return $o . '</table>';
};
$lib_cols = $periode === 'mois' ? 'par semaine' : 'par jour';
?>
<?php if ($films): ?>
<table class="rub"><tr><td class="num"><?= ++$rub_n ?></td><td>Stock de films, par bobine</td></tr></table>
<div class="aide">Stock du site au départ de la période, films utilisés <?= $lib_cols ?>, reste en fin de période.</div>
<?= $pp_tableau_stock('Bobine', array_map(fn($f) => [$f['numero'], (string)$f['type_code'], $f], $films), 'Total films') ?>
<?php endif; ?>

<?php if ($pmma): ?>
<table class="rub"><tr><td class="num"><?= ++$rub_n ?></td><td>Stock de PMMA, par type</td></tr></table>
<div class="aide">Les non conformes sortent du stock.</div>
<?= $pp_tableau_stock('Type', array_map(fn($m) => [$m['type_pmma'], '', $m], $pmma), 'Total PMMA') ?>
<?php endif; ?>

<?php
$inc_aff = array_slice($incidents, 0, $MAX_LIGNES);
$obs_aff = array_slice($observations, 0, $MAX_LIGNES);
$jsp_aff = $periode === 'semaine' ? [] : $jours_sans_point;   // la semaine les montre déjà jour par jour
?>
<?php $nc_aff = $periode === 'semaine' ? [] : $non_comptes; ?>
<?php if ($riv['util'] + $riv['end'] > 0 || $incidents || $sans_prod || $jsp_aff || $nc_aff || $np['conc'] + $np['usag'] > 0 || $observations): ?>
<table class="rub"><tr><td class="num"><?= ++$rub_n ?></td><td>Autres informations</td></tr></table>
<div class="lignes">
  <?php if ($riv['util'] + $riv['end'] > 0): ?>
  <div><b class="l-riv">Rivets.</b> <?= $riv['util'] ?> utilisés<?= ($riv['g'] || $riv['e']) ? ' (' . implode(', ', array_filter([$riv['g'] ? $riv['g'] . ' gonflables' : '', $riv['e'] ? $riv['e'] . ' éclatés' : ''])) . ')' : '' ?><?php if ($riv['end'] > 0): ?>, <span class="ecart"><?= $riv['end'] ?> endommagé<?= $riv['end'] > 1 ? 's' : '' ?></span><?= $riv['g_end'] + $riv['e_end'] === $riv['end'] ? ' (' . implode(', ', array_filter([$riv['g_end'] ? pp_pl($riv['g_end'], 'gonflable') : '', $riv['e_end'] ? pp_pl($riv['e_end'], 'éclaté') : ''])) . ')' : '' ?><?php endif; ?>.</div>
  <?php endif; ?>
  <?php foreach ($sans_prod as $l): ?>
  <div><b class="l-np">Journée sans production.</b> <?= h($l) ?>.</div>
  <?php endforeach; ?>
  <?php if ($jsp_aff): ?>
  <div><b class="l-np">Sans point 18h.</b> <?= h(implode(', ', array_map($jj, $jsp_aff))) ?>.</div>
  <?php endif; ?>
  <?php if ($nc_aff): ?>
  <div><b class="l-np">Point 18h pas encore validé, non compté.</b> <?= h(implode(', ', array_map(fn($d) => $jj($d) . ' (' . ($NC_LIB[$nc_aff[$d]] ?? $nc_aff[$d]) . ')', array_keys($nc_aff)))) ?>.</div>
  <?php endif; ?>
  <?php if ($np['conc'] + $np['usag'] > 0): ?>
  <div><b class="l-np">Non posés.</b> <?= pp_pl($np['conc'] + $np['usag'], 'véhicule') ?> : <?= h(implode(', ', array_filter([$np['conc'] ? pp_pl($np['conc'], 'concessionnaire') : '', $np['usag'] ? pp_pl($np['usag'], 'usager') : '']))) ?>.</div>
  <?php endif; ?>
  <?php foreach ($inc_aff as $e):
      $objet = $e['objet'] ?? 'film';
      $qui = $objet === 'film'
          ? 'Film' . ($e['film_no'] ? ' ' . (int)$e['film_no'] : '') . ($e['bobine_num'] ? ' de la bobine ' . $e['bobine_num'] : '')
          : ucfirst((string)$objet) . ($e['sous_type'] ? ' ' . $e['sous_type'] : '') . ($e['numero_consommable'] ? ' n° ' . $e['numero_consommable'] : ''); ?>
  <div><b class="l-inc">Incident déclaré</b> <span class="date">(<?= $jj($e['date_point']) ?>)</span>. <?= h($qui) ?>, étape « <?= h($ETAPES[$e['etape']] ?? $e['etape']) ?> »<?= $e['cause'] ? ', cause : ' . h($e['cause']) : '' ?><?= $e['personne'] ? ', ' . h($e['personne']) : '' ?>.</div>
  <?php endforeach; ?>
  <?php if (count($incidents) > count($inc_aff)): $r = count($incidents) - count($inc_aff); ?><div class="muet">… et <?= pp_pl($r, 'autre incident') ?> déclaré<?= $r > 1 ? 's' : '' ?>.</div><?php endif; ?>
  <?php foreach ($obs_aff as [$d, $lib, $t]): ?>
  <div><b class="l-obs"><?= h($lib) ?> du site</b> <span class="date">(<?= h($d) ?>)</span>. <?= h($t) ?></div>
  <?php endforeach; ?>
  <?php if (count($observations) > count($obs_aff)): $r = count($observations) - count($obs_aff); ?><div class="muet">… et <?= pp_pl($r, 'autre observation') ?>.</div><?php endif; ?>
</div>
<?php endif; ?>

<table class="sign" style="margin-top:16px"><tr>
  <td>Synthèse de <?= pp_pl(count($points), 'point') ?> 18h du site<?= $points ? ' : ' . implode(', ', array_filter([$nb_valides ? pp_pl($nb_valides, 'validé') : '', $nb_attente ? $nb_attente . ' en attente de validation' : ''])) : '' ?>.
      Stock au départ : stock du site au matin du <?= date('d/m/Y', strtotime($du)) ?>.</td>
</tr></table>

</div>
</body>
</html>
<?php
$html = ob_get_clean();

$options = new Options();
$options->set('isHtml5ParserEnabled', true);
$options->set('isRemoteEnabled', false);
$options->set('defaultFont', 'DejaVu Sans');
$dompdf = new Dompdf($options);
$dompdf->loadHtml($html, 'UTF-8');
$dompdf->setPaper('A4', 'portrait');
$dompdf->render();

$canvas = $dompdf->getCanvas();
$police = $dompdf->getFontMetrics()->getFont('DejaVu Sans');
$gris   = [0.39, 0.45, 0.55];
$canvas->page_text(26, $canvas->get_height() - 28, 'ERP EMUCI · généré le ' . date('d/m/Y à H:i'), $police, 7.5, $gris);
$canvas->page_text($canvas->get_width() - 80, $canvas->get_height() - 28, 'Page {PAGE_NUM} / {PAGE_COUNT}', $police, 7.5, $gris);

audit_log($user['id'], 'EXPORT', 'op_points_journaliers', null,
    "Export PDF " . ($periode === 'mois' ? 'mensuel' : 'hebdomadaire') . " du point journalier : {$site['nom']}, du $du au $au");

$nom = preg_replace('/[^a-z0-9]/i', '_', $site['nom']);
$suffixe = $periode === 'mois' ? 'mois_' . substr($du, 0, 7) : 'semaine_' . date('o-\WW', strtotime($du));
$dompdf->stream("point_{$nom}_{$suffixe}.pdf", ['Attachment' => true]);
exit;
