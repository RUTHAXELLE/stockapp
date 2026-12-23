<?php
// ============================================================
//  pages/operations/point_pdf.php — Génération PDF point journalier
// ============================================================
//  Note de direction (19/10/2026) : une phrase de synthèse (engins, plaques,
//  cadence, écart OptoPlate), puis la production par type, la comparaison à la
//  moyenne du site, le contrôle avec OptoPlate, les matières et incidents, et
//  le bloc de signatures. Une page A4.
//  Gabarit Dompdf : mise en page en tableaux, police DejaVu Sans, aucun
//  emoji (la police ne les a pas : ils sortaient en carrés vides).
// ============================================================
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../includes/point_validation.php';
require_once __DIR__ . '/../../vendor/autoload.php';

require_auth();
$user = current_user();

$point_id = (int)($_GET['id'] ?? 0);
if (!$point_id) { http_response_code(400); exit('Identifiant manquant.'); }

$sites_operation_ok = db_colonne_existe('sites', 'operation');
$point = db_fetch_one(
    "SELECT p.*, s.nom AS site_nom, " . ($sites_operation_ok ? "s.operation AS site_operation," : "'primo' AS site_operation,") . "
            CONCAT(u.prenom,' ',u.nom) AS agent,
            CONCAT(v.prenom,' ',v.nom) AS valideur
     FROM op_points_journaliers p
     JOIN sites s ON s.id=p.site_id
     LEFT JOIN users u ON u.id=p.created_by
     LEFT JOIN users v ON v.id=p.validated_by
     WHERE p.id=?",
    [$point_id]
);
if (!$point) { http_response_code(404); exit('Point introuvable.'); }

// Droit sur le module, et un coordinateur ne voit que les points de son site.
if (!can('operations', 'can_read')) { http_response_code(403); exit('Accès refusé.'); }
if (($user['role_slug'] ?? '') === 'coordinateur_site' && (int)$point['site_id'] !== (int)($user['site_id'] ?? 0)) {
    http_response_code(403); exit('Accès refusé.');
}

// Restriction brouillon : seul l'auteur peut consulter son brouillon
if ($point['statut'] === 'brouillon' && $point['created_by'] != $user['id']) {
    http_response_code(403); exit('Accès refusé.');
}

// n° 16 réunion ERP — l'observation est une liste de lignes typées (JSON),
// avec repli sur l'ancien format texte libre pour les points plus anciens.
$OBS_TYPES = [
    'info'     => ['label'=>'Info',     'bg'=>'#F1F5F9', 'bord'=>'#CBD5E1', 'texte'=>'#334155'],
    'alerte'   => ['label'=>'Alerte',   'bg'=>'#FEF9E7', 'bord'=>'#FCD34D', 'texte'=>'#8A5A00'],
    'relance'  => ['label'=>'Relance',  'bg'=>'#E3F2FD', 'bord'=>'#90CAF9', 'texte'=>'#1565C0'],
    'incident' => ['label'=>'Incident', 'bg'=>'#FDECEA', 'bord'=>'#F5B7B1', 'texte'=>'#B03A2E'],
    'urgence'  => ['label'=>'Urgence',  'bg'=>'#FEE2E2', 'bord'=>'#FCA5A5', 'texte'=>'#991B1B'],
    'autre'    => ['label'=>'Autre',    'bg'=>'#F5F3FF', 'bord'=>'#C4B5FD', 'texte'=>'#6D28D9'],
];
$observations_list = [];
if (!empty($point['observations'])) {
    $decoded = json_decode($point['observations'], true);
    if (is_array($decoded)) {
        foreach ($decoded as $o) {
            if (!empty($o['texte'])) $observations_list[] = ['type'=>$o['type'] ?? 'info', 'texte'=>$o['texte']];
        }
    } else {
        $observations_list[] = ['type'=>'autre', 'texte'=>$point['observations']];
    }
}

// Stock de chaque bobine au départ et au soir de la journée. Même règle que
// vsm_calculer() : op_bobines.films_restants est le stock d'aujourd'hui ; on
// y rajoute les films retirés par les points postérieurs (stock du soir),
// puis les utilisés + endommagés du jour (stock de départ). Les non
// conformes ne sortent pas du stock (22/10).
$regle_18h = db_colonne_existe('op_points_journaliers', 'stock_deduit');
$films = db_fetch_all(
    "SELECT fu.*, b.numero AS bobine_num, b.type_code, b.films_restants AS restants_actuels,
            (SELECT COALESCE(SUM(f2.films_utilises + f2.films_endommages),0)
               FROM op_films_utilises f2 JOIN op_points_journaliers p2 ON p2.id = f2.point_id
              WHERE f2.bobine_id = fu.bobine_id AND p2.date_point > ? AND "
    . ($regle_18h ? "p2.stock_deduit >= 1" : "p2.statut <> 'rejete'") . ") AS retires_apres
     FROM op_films_utilises fu
     JOIN op_bobines b ON b.id=fu.bobine_id
     WHERE fu.point_id=? ORDER BY b.numero",
    [$point['date_point'], $point_id]
);
// Point dont le stock n'est pas encore retiré : le restant actuel est celui du matin.
$deja_retire = !$regle_18h || (int)($point['stock_deduit'] ?? 0) >= 1;
foreach ($films as &$f) {
    $sortis        = (int)$f['films_utilises'] + (int)$f['films_endommages'];
    $soir          = (int)$f['restants_actuels'] + (int)$f['retires_apres'] - ($deja_retire ? 0 : $sortis);
    $f['stock_restant'] = max(0, $soir);
    $f['stock_depart']  = $f['stock_restant'] + $sortis;
}
unset($f);
// Même calcul pour les PMMA, par type sur le stock du site
// (stock_pmma_site) ; ici les non conformes sortent du stock.
$nc_pmma_sql = db_colonne_existe('op_pmma_utilises', 'non_conformes') ? ' + COALESCE(u2.non_conformes,0)' : '';
$pmma = db_fetch_all(
    "SELECT pu.*, COALESCE(sp.quantite,0) AS restants_actuels,
            (SELECT COALESCE(SUM(u2.utilises + u2.endommages$nc_pmma_sql),0)
               FROM op_pmma_utilises u2 JOIN op_points_journaliers p2 ON p2.id = u2.point_id
              WHERE u2.type_pmma = pu.type_pmma AND p2.site_id = ? AND p2.date_point > ? AND "
    . ($regle_18h ? "p2.stock_deduit >= 1" : "p2.statut <> 'rejete'") . ") AS retires_apres
     FROM op_pmma_utilises pu
     LEFT JOIN stock_pmma_site sp ON sp.site_id = ? AND sp.type_pmma = pu.type_pmma
     WHERE pu.point_id=? ORDER BY pu.type_pmma",
    [(int)$point['site_id'], $point['date_point'], (int)$point['site_id'], $point_id]
);
foreach ($pmma as &$p) {
    $sortis        = (int)$p['utilises'] + (int)$p['endommages'] + (int)($p['non_conformes'] ?? 0);
    $soir          = (int)$p['restants_actuels'] + (int)$p['retires_apres'] - ($deja_retire ? 0 : $sortis);
    $p['stock_restant'] = max(0, $soir);
    $p['stock_depart']  = $p['stock_restant'] + $sortis;
}
unset($p);
// Déclarations d'endommagement (une ligne par unité) — colonnes objet et
// numéro de consommable ajoutées par migration : repli si absentes.
$endo_objet_ok = db_colonne_existe('op_endommagements', 'objet');
$endo_conso_ok = db_colonne_existe('op_endommagements', 'numero_consommable');
$endommagements = db_fetch_all(
    "SELECT e.film_no, e.personne, e.etape, e.cause, b.numero AS bobine_num"
    . ($endo_objet_ok ? ", e.objet, e.sous_type" : ", 'film' AS objet, NULL AS sous_type")
    . ($endo_conso_ok ? ", e.numero_consommable" : ", NULL AS numero_consommable")
    . " FROM op_endommagements e
        LEFT JOIN op_bobines b ON b.id = e.bobine_id
        WHERE e.point_id=? ORDER BY e.id",
    [$point_id]
);

$type_lbl = [
    'point_9h'       => 'Point 9h',
    'point_13h'      => 'Point 13h',
    'point_18h'      => 'Point 18h, fin de journée',
    'final'          => 'Point final',
    'intermediaire'  => 'Point intermédiaire',
];
$statut_lbl = [
    'brouillon'              => 'Brouillon',
    'en_attente_validation'  => 'En attente de validation',
    'valide'                 => 'Validé',
    'rejete'                 => 'Modification demandée',
    'suivi'                  => 'Suivi',
];
$statut_cls = [
    'valide' => 'st-valide', 'brouillon' => 'st-brouillon', 'en_attente_validation' => 'st-attente',
    'rejete' => 'st-rejete',
];
$ETAPES = [
    'verification' => 'Vérification', 'impression' => 'Impression', 'lamination' => 'Lamination',
    'percee' => 'Percée', 'fissuree' => 'Plaque fissurée', 'transport' => 'Transport',
    'stockage' => 'Stockage', 'autre' => 'Autre', 'pose' => 'Pose (ancien)',
];

function strftime_fr(DateTimeInterface $d): string {
    $jours = ['Dimanche','Lundi','Mardi','Mercredi','Jeudi','Vendredi','Samedi'];
    $mois  = ['','janvier','février','mars','avril','mai','juin','juillet','août','septembre','octobre','novembre','décembre'];
    return $jours[(int)$d->format('w')] . ' ' . $d->format('j') . ' ' . $mois[(int)$d->format('n')] . ' ' . $d->format('Y');
}
// Nombre décimal à la française, sans zéros inutiles : 10.60 → « 10,6 ».
function pdf_dec($v): string {
    $s = number_format((float)$v, 2, ',', ' ');
    return rtrim(rtrim($s, '0'), ',');
}
// Écart signé : +1, -2.
function pdf_signe(int $e): string { return ($e > 0 ? '+' : '') . $e; }
// Cellule numérique : zéro discret, valeur en alerte colorée si demandé.
function pdf_num(int $n, string $cls_si_positif = ''): string {
    if ($n === 0) return '<span class="zero">–</span>';
    return $cls_si_positif ? "<span class=\"$cls_si_positif\">$n</span>" : (string)$n;
}
$date_fr  = date_create($point['date_point']);
$date_str = $date_fr ? strftime_fr($date_fr) : $point['date_point'];

// ── Production : engins posés = section principale + Duplicatas + Post-Immat
$est_reimmat_site = ($point['site_operation'] ?? 'primo') === 'reimmat_post';
$sections = [
    'base' => ['libelle' => $est_reimmat_site ? 'Ré-immat' : 'Primo',
               'vp' => (int)$point['nb_vp'], 'cam' => (int)$point['nb_camion'],
               'semi' => (int)$point['nb_semi'], 'moto' => (int)$point['nb_moto'],
               'engins' => (int)$point['total_engins'], 'plaques' => (int)$point['total_plaques']],
    'dup'  => ['libelle' => 'Duplicata',
               'vp' => (int)($point['nb_vp_duplicata'] ?? 0), 'cam' => (int)($point['nb_camion_duplicata'] ?? 0),
               'semi' => (int)($point['nb_semi_duplicata'] ?? 0), 'moto' => (int)($point['nb_moto_duplicata'] ?? 0),
               'engins' => (int)($point['total_engins_duplicata'] ?? 0), 'plaques' => (int)($point['total_plaques_duplicata'] ?? 0)],
    'pi'   => ['libelle' => 'Post-immat',
               'vp' => (int)($point['nb_vp_postimmat'] ?? 0), 'cam' => (int)($point['nb_camion_postimmat'] ?? 0),
               'semi' => (int)($point['nb_semi_postimmat'] ?? 0), 'moto' => (int)($point['nb_moto_postimmat'] ?? 0),
               'engins' => (int)($point['total_engins_postimmat'] ?? 0), 'plaques' => (int)($point['total_plaques_postimmat'] ?? 0)],
];
$par_operation = $est_reimmat_site || $sections['dup']['engins'] + $sections['pi']['engins'] > 0;
$eng_total = $sections['base']['engins'] + $sections['dup']['engins'] + $sections['pi']['engins'];
$plq_total = $sections['base']['plaques'] + $sections['dup']['plaques'] + $sections['pi']['plaques'];
$TYPES_VEH = ['vp' => 'Véhicule particulier', 'cam' => 'Camion', 'semi' => 'Semi-remorque', 'moto' => 'Moto'];
$PLAQUES_PAR = ['vp' => 2, 'cam' => 2, 'semi' => 1, 'moto' => 1];

// ── Rivets
$gonfl  = (int)($point['rivets_gonflables'] ?? 0);
$eclate = (int)($point['rivets_eclates']    ?? 0);
$endomm = (int)($point['rivets_endommages'] ?? 0);
$g_end  = (int)($point['rivets_gonflables_end'] ?? 0);
$e_end  = (int)($point['rivets_eclates_end']    ?? 0);
$rivets_detail_connu = $g_end + $e_end === $endomm;   // anciens points : total seul

// ── Totaux films / PMMA
$films_util = array_sum(array_map(fn($f) => (int)$f['films_utilises'], $films));
$films_endo = array_sum(array_map(fn($f) => (int)$f['films_endommages'], $films));
$films_nc   = array_sum(array_map(fn($f) => (int)($f['non_conformes'] ?? 0), $films));
$pmma_util  = array_sum(array_map(fn($p) => (int)$p['utilises'], $pmma));
$pmma_endo  = array_sum(array_map(fn($p) => (int)$p['endommages'], $pmma));
$pmma_nc    = array_sum(array_map(fn($p) => (int)($p['non_conformes'] ?? 0), $pmma));

// ── « À signaler » : seulement ce qui n'est pas nul, du plus grave au moins grave.
//    Chaque ligne porte un mot (la couleur ne porte jamais seule le sens).
$alertes = [];
if ($point['statut'] === 'rejete') {
    $alertes[] = ['danger', 'Modification', 'Modification demandée par le superviseur',
                  !empty($point['motif_rejet']) ? 'Motif : ' . $point['motif_rejet'] : ''];
}
$comp = !empty($point['ecart_optoplate']) ? json_decode($point['ecart_optoplate'], true) : null;
$justif = trim((string)($point['justification_superviseur'] ?? ''));
if (is_array($comp) && !empty($comp['has_ecart'])) {
    $lignes = [];
    foreach ($comp['primo'] ?? [] as $l) {
        if ((int)$l['ecart'] !== 0)
            $lignes[] = "{$l['libelle']} : {$l['coordinateur']} déclaré(s), {$l['optoplate']} sur OptoPlate (" . pdf_signe((int)$l['ecart']) . ")";
    }
    foreach (['duplicata' => 'Duplicatas', 'post_immat' => 'Post-immat'] as $k => $lb) {
        $l = $comp[$k] ?? null;
        if ($l && (int)$l['ecart'] !== 0)
            $lignes[] = "$lb : {$l['coordinateur']} déclaré(s), {$l['optoplate']} sur OptoPlate (" . pdf_signe((int)$l['ecart']) . ")";
    }
    foreach ($comp['endommages'] ?? [] as $l) {
        if ((int)$l['ecart'] !== 0)
            $lignes[] = 'Endommagés à l\'étape « ' . ($ETAPES[$l['etape']] ?? $l['etape']) . " » : {$l['coordinateur']} déclaré(s), {$l['optoplate']} sur OptoPlate (" . pdf_signe((int)$l['ecart']) . ")";
    }
    foreach ($comp['par_bobine'] ?? [] as $l) {
        if ((int)$l['ecart'] !== 0)
            $lignes[] = "Bobine {$l['numero']} : {$l['coordinateur']} film(s) déclaré(s), {$l['optoplate']} plaque(s) sur OptoPlate (" . pdf_signe((int)$l['ecart']) . ")";
    }
    foreach ($comp['pmma'] ?? [] as $l) {
        if ((int)$l['ecart'] !== 0)
            $lignes[] = "{$l['libelle']} : {$l['coordinateur']} utilisé(s) déclaré(s), {$l['optoplate']} plaque(s) sur OptoPlate (" . pdf_signe((int)$l['ecart']) . ")";
    }
    $alertes[] = [$justif !== '' ? 'warning' : 'danger', 'Écart OptoPlate',
                  $justif !== '' ? 'Validé malgré un écart avec OptoPlate' : 'Écart avec OptoPlate',
                  implode("\n", array_merge($lignes, $justif !== '' ? ['Justification du superviseur : « ' . $justif . ' »'] : [])),];
} elseif ($justif !== '') {
    $alertes[] = ['warning', 'Écart OptoPlate', 'Validé malgré un écart avec OptoPlate',
                  'Justification du superviseur : « ' . $justif . ' »'];
}
// Endommagés et non conformes : une ligne par nature d'anomalie, tous
// consommables confondus, le détail par bobine / type dessous.
$pluriel = fn(int $n, string $mot) => "$n $mot" . ($n > 1 ? 's' : '');
$endo_parts = []; $endo_det = [];
if ($films_endo > 0) {
    $endo_parts[] = $pluriel($films_endo, 'film');
    $det = [];
    foreach ($films as $f) if ((int)$f['films_endommages'] > 0) $det[] = "bobine {$f['bobine_num']} : " . (int)$f['films_endommages'];
    $endo_det[] = 'Films : ' . implode(' · ', $det);
}
if ($pmma_endo > 0) {
    $endo_parts[] = "$pmma_endo PMMA";
    $det = [];
    foreach ($pmma as $p) if ((int)$p['endommages'] > 0) $det[] = "{$p['type_pmma']} : " . (int)$p['endommages'];
    $endo_det[] = 'PMMA : ' . implode(' · ', $det);
}
if ($endomm > 0) {
    $endo_parts[] = $pluriel($endomm, 'rivet');
    $endo_det[] = 'Rivets : ' . ($rivets_detail_connu
        ? implode(' · ', array_filter([$g_end ? $pluriel($g_end, 'gonflable') : '', $e_end ? $pluriel($e_end, 'éclaté') : '']))
        : 'type non précisé');
}
if ($endo_parts) {
    $alertes[] = ['warning', 'Endommagés', implode(', ', $endo_parts) . ' endommagé' . (count($endo_parts) > 1 || $films_endo + $pmma_endo + $endomm > 1 ? 's' : ''),
                  implode("
", $endo_det)];
}
$nc_parts = []; $nc_det = [];
if ($films_nc > 0) {
    $nc_parts[] = $pluriel($films_nc, 'film');
    $det = [];
    foreach ($films as $f) if ((int)($f['non_conformes'] ?? 0) > 0) $det[] = "bobine {$f['bobine_num']} : " . (int)$f['non_conformes'];
    $nc_det[] = 'Films : ' . implode(' · ', $det);
}
if ($pmma_nc > 0) {
    $nc_parts[] = "$pmma_nc PMMA";
    $det = [];
    foreach ($pmma as $p) if ((int)($p['non_conformes'] ?? 0) > 0) $det[] = "{$p['type_pmma']} : " . (int)$p['non_conformes'];
    $nc_det[] = 'PMMA : ' . implode(' · ', $det);
}
if ($nc_parts) {
    $alertes[] = ['warning', 'Non conformes', implode(', ', $nc_parts) . ' non conforme' . ($films_nc + $pmma_nc > 1 ? 's' : ''),
                  implode("
", $nc_det)];
}
$np_conc = (int)($point['non_poses_concessionnaires'] ?? 0);
$np_usag = (int)($point['non_poses_usagers'] ?? 0);
if ($np_conc + $np_usag > 0) {
    $np = $np_conc + $np_usag;
    $alertes[] = ['warning', 'Non posés', "$np véhicule" . ($np > 1 ? 's' : '') . ' non posé' . ($np > 1 ? 's' : ''),
                  implode(' · ', array_filter([$np_conc ? "$np_conc concessionnaire" . ($np_conc > 1 ? 's' : '') : '',
                                               $np_usag ? "$np_usag usager" . ($np_usag > 1 ? 's' : '') : '']))];
}

// ── Ligne d'état de l'en-tête
$valide_mot = pj_est_valide_auto($point) ? 'Validé automatiquement (aucun écart avec OptoPlate)' : 'Validé' . ($point['valideur'] ? ' par ' . $point['valideur'] : '');
$quand = !empty($point['validated_at']) ? date('d/m/Y à H:i', strtotime($point['validated_at'])) : '';
$etat_ligne = match ($point['statut']) {
    'valide'                => $valide_mot . ($quand ? " le $quand" : ''),
    'rejete'                => 'Modification demandée' . ($point['valideur'] ? ' par ' . $point['valideur'] : '') . ($quand ? " le $quand" : ''),
    'en_attente_validation' => 'En attente de la validation du superviseur',
    'brouillon'             => 'Brouillon, pas encore soumis',
    default                 => '',
};

// ── Comparaison à la moyenne du site : les 7 derniers points comptés (18h validés ou
//    reconstitués depuis OptoPlate) AVANT celui-ci. Moins de 3 points : pas de comparaison.
$dup_cols_ok = db_colonne_existe('op_points_journaliers', 'total_engins_duplicata');
$expr_eng = 'total_engins' . ($dup_cols_ok ? ' + COALESCE(total_engins_duplicata,0) + COALESCE(total_engins_postimmat,0)' : '');
$m7 = db_fetch_one(
    "SELECT COUNT(*) AS n, AVG(eng) AS eng, AVG(NULLIF(moyenne_prod,0)) AS vh, AVG(NULLIF(nb_heures_travail,0)) AS h
       FROM (SELECT $expr_eng AS eng, moyenne_prod, nb_heures_travail
               FROM op_points_journaliers
              WHERE site_id=? AND date_point < ? AND statut='valide' AND type_point IN ('point_18h','historique')
              ORDER BY date_point DESC LIMIT 7) t",
    [$point['site_id'], $point['date_point']]
);
$moy = ($m7 && (int)$m7['n'] >= 3)
    ? ['n' => (int)$m7['n'], 'eng' => (float)$m7['eng'], 'vh' => (float)$m7['vh'], 'h' => (float)$m7['h']] : null;

$heures = (float)($point['nb_heures_travail'] ?? 0);
$vh     = (float)($point['moyenne_prod'] ?? 0);
if ($vh <= 0 && $heures > 0) $vh = $eng_total / $heures;
$est_historique = ($point['type_point'] ?? '') === 'historique';
if ($est_historique) $observations_list = [];   // la seule observation est le texte automatique, déjà dit en tête
$pl = fn(int $n, string $mot) => "$n $mot" . ($n > 1 ? 's' : '');

// ── Contrôle avec OptoPlate : lignes à afficher (écart seulement pour endommagés et bobines)
$opto_lignes = [];
if (is_array($comp)) {
    foreach ($comp['primo'] ?? [] as $l) {
        if ((int)$l['coordinateur'] || (int)$l['optoplate'])
            $opto_lignes[] = [$est_reimmat_site ? $l['libelle'] . ' (ré-immat.)' : $l['libelle'], (int)$l['coordinateur'], (int)$l['optoplate'], (int)$l['ecart']];
    }
    foreach (['duplicata' => 'Duplicatas', 'post_immat' => 'Post-immat.'] as $k => $lb) {
        $l = $comp[$k] ?? null;
        if ($l && ((int)$l['coordinateur'] || (int)$l['optoplate'])) {
            $opto_lignes[] = [$lb, (int)$l['coordinateur'], (int)$l['optoplate'], (int)$l['ecart']];
            }
    }
    foreach ($comp['endommages'] ?? [] as $l) {
        if ((int)$l['ecart'] !== 0)
            $opto_lignes[] = ['Endommagés, étape « ' . ($ETAPES[$l['etape']] ?? $l['etape']) . ' »', (int)$l['coordinateur'], (int)$l['optoplate'], (int)$l['ecart']];
    }
    foreach ($comp['par_bobine'] ?? [] as $l) {
        if ((int)$l['ecart'] !== 0)
            $opto_lignes[] = ['Bobine ' . $l['numero'] . ' (films / plaques)', (int)$l['coordinateur'], (int)$l['optoplate'], (int)$l['ecart']];
    }
    foreach ($comp['pmma'] ?? [] as $l) {
        if ((int)$l['ecart'] !== 0)
            $opto_lignes[] = [$l['libelle'] . ' (utilisés / plaques)', (int)$l['coordinateur'], (int)$l['optoplate'], (int)$l['ecart']];
    }
}
$a_ecart_opto = is_array($comp) && !empty($comp['has_ecart']);

// ── Tuiles : les quatre chiffres que la direction cherche en premier
$tuile_ecart = ['val' => '-', 'sous' => 'non contrôlé', 'cls' => 'neutre'];
if ($est_historique)       $tuile_ecart = ['val' => '-', 'sous' => 'pas de déclaration', 'cls' => 'neutre'];
// Nombre de lignes du contrôle en écart, pas la somme des écarts : +1 et -1
// ne doivent pas s'annuler.
elseif ($a_ecart_opto)     { $nb_l = count(array_filter($opto_lignes, fn($l) => $l[3] !== 0));
                             $tuile_ecart = ['val' => $nb_l ? (string)$nb_l : '!', 'sous' => $nb_l > 1 ? 'lignes en écart' : 'ligne en écart', 'cls' => 'ko']; }
elseif (is_array($comp))   $tuile_ecart = ['val' => '0', 'sous' => 'écart vs OptoPlate', 'cls' => 'ok'];
$sous_engins = $par_operation ? $sections['base']['engins'] . ' ré-imm. · ' . $sections['dup']['engins'] . ' dup. · ' . $sections['pi']['engins'] . ' post-i.' : '';
$ec_eng = $moy ? round($eng_total - $moy['eng'], 1) : null;
$sous_moy_eng = $moy ? 'moyenne ' . pdf_dec(round($moy['eng'], 1)) . ' (' . (abs($ec_eng) < 0.05 ? '=' : ($ec_eng > 0 ? '+' : '') . pdf_dec($ec_eng)) . ')' : '';
$sous_vh = $moy && $moy['vh'] > 0 && $vh > 0 ? 'moyenne ' . pdf_dec(round($moy['vh'], 1)) : ($heures > 0 ? 'sur ' . pdf_dec($heures) . ' h' : 'non disponible');

// ── En-tête : statut seul ; qui a saisi et validé, avec les dates, n'est
//    indiqué qu'une fois, en pied de page.
$statut_mot = $est_historique ? 'Calculé' : ($statut_lbl[$point['statut']] ?? $point['statut']);
$cree_le = !empty($point['created_at']) ? date('d/m/Y', strtotime($point['created_at'])) : '';

// ─── HTML ────────────────────────────────────────────────────
$rub_n = 0;   // numéro des rubriques affichées : pas de trou quand une rubrique est vide
ob_start();
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<style>
  @page { margin: 0 0 44px 0; }
  body { font-family: DejaVu Sans, sans-serif; font-size: 11.5px; color: #14213d; line-height: 1.25; margin: 0; }
  table { width: 100%; border-collapse: collapse; page-break-inside: avoid; }
  h2 { page-break-after: avoid; }
  .page { padding: 0 44px; }
  .lisere { background: #0b2a5b; height: 9px; }
  .entete td { vertical-align: bottom; padding: 14px 0 9px 0; border-bottom: 3px solid #1b75bc; }
  .ref { font-size: 10.5px; color: #4a5d80; }
  h1 { font-family: "Times New Roman", Times, serif; font-size: 28px; font-weight: bold; margin: 2px 0 0 0; line-height: 1.1; color: #0b2a5b; }
  .sous { font-size: 12px; color: #35476b; margin-top: 3px; }
  .pill { display: inline-block; padding: 4px 12px; font-size: 12.5px; font-weight: bold; }
  .p-valide { background: #dff3e6; color: #12643a; } .p-en_attente_validation { background: #ffefc7; color: #7a4d00; }
  .p-rejete { background: #fbdcd8; color: #9b1c12; } .p-brouillon { background: #e6e9ef; color: #424b5e; }
  .p-calcule { background: #dbe9f8; color: #0b3a78; }
  .tuiles { border-collapse: separate; border-spacing: 0; margin: 11px 0 0 0; width: 100%; }
  .tuiles td.sp { width: 9px; padding: 0; border: 0; background: #fff; }
  .tuile { background: #eef3fb; border: 1px solid #c9d6ea; padding: 5px 10px 4px 10px; text-align: left; width: 24%; }
  .tuile .n { font-size: 28px; font-weight: bold; color: #0b2a5b; line-height: 1.1; }
  .tuile .l { font-size: 11.5px; color: #35517f; margin-top: 2px; }
  .tuile .s { font-size: 9.5px; color: #66748f; margin-top: 1px; }
  .tuile.ko { background: #fbe9e6; border-color: #e3a199; } .tuile.ko .n { color: #b42318; } .tuile.ko .l { color: #8f2a1f; }
  .tuile.ok { background: #e3f4ea; border-color: #9bd1b0; } .tuile.ok .n { color: #1a7a43; } .tuile.ok .l { color: #1a6a3d; }
  .tuile.neutre .n { color: #8691a6; }
  .chapeau { font-family: "Times New Roman", Times, serif; font-size: 15px; line-height: 1.35; margin: 7px 0 0 0; color: #14213d; }
  .chapeau b { color: #0b2a5b; border-bottom: 1.5px solid #1b75bc; }
  .chapeau b.rouge { color: #9b1c12; border-bottom-color: #c93a2c; }
  /* Rubrique : bandeau foncé numéroté, dans l'ordre de priorité de la direction */
  table.rub { margin: 11px 0 3px 0; page-break-after: avoid; }
  table.rub td { background: #0b2a5b; color: #fff; font-size: 13px; font-weight: bold; padding: 3px 10px; vertical-align: middle; }
  table.rub td.num { width: 14px; background: #1b75bc; text-align: center; }
  h3 { font-size: 11.5px; font-weight: bold; color: #0b2a5b; margin: 5px 0 1px 0; page-break-after: avoid; }
  td, th { padding: 0 6px; vertical-align: top; line-height: 1.2; }
  th { text-align: left; font-size: 9.5px; color: #35517f; font-weight: bold; border-bottom: 1px solid #9fb3d1; }
  .r { text-align: right; }
  .tot td { background: #eaf2fb; border-top: 1px solid #0b2a5b; font-weight: bold; color: #0b2a5b; }
  .ecart { color: #b42318; font-weight: bold; }
  .ok { color: #1a7a43; font-weight: bold; }
  .muet { color: #8691a6; }
  .note { background: #fbe9e6; border: 0.75px solid #e3a199; padding: 7px 10px; margin-top: 6px; color: #5b1a12; }
  .note b { color: #9b1c12; }
  .just { background: #fff3d6; border: 0.75px solid #e2c36a; padding: 4px 10px; margin-top: 4px; color: #4d3500; }
  .just b { color: #7a4d00; }
  .avis { background: #eef2f8; border: 0.75px solid #c2cde0; padding: 6px 10px; margin-top: 8px; color: #35476b; }
  .conc { color: #1a7a43; margin-top: 3px; }
  .sign td { padding-top: 10px; font-size: 10px; color: #35476b; border-top: 1px solid #1b75bc; }
  .lignes div { margin-top: 2px; }
  .l-inc { color: #b42318; font-weight: bold; } .l-np { color: #7a4d00; font-weight: bold; } .l-obs, .l-riv { color: #0b2a5b; font-weight: bold; }
</style>
</head>
<body>
<div class="lisere"></div>
<div class="page">

<table class="entete"><tr>
  <td>
    <?php $logo = pdf_logo_img('20px'); if ($logo): ?><div style="margin-bottom:5px"><?= $logo ?></div><?php endif; ?>
    <div class="ref">Point journalier &nbsp;·&nbsp; <?= h($type_lbl[$point['type_point']] ?? ($est_historique ? 'Reconstitué depuis OptoPlate' : $point['type_point'])) ?></div>
    <h1><?= h($point['site_nom']) ?></h1>
    <div class="sous"><?= h($date_str) ?></div>
  </td>
  <td class="r" style="width:170px">
    <span class="pill p-<?= $est_historique ? 'calcule' : h($point['statut']) ?>"><?= h($statut_mot) ?></span>
  </td>
</tr></table>

<table class="tuiles"><tr>
  <td class="tuile"><div class="n"><?= $eng_total ?></div><div class="l">Engins posés</div><div class="s"><?= h($sous_moy_eng ?: ' ') ?></div><?php if ($sous_engins): ?><div class="s"><?= h($sous_engins) ?></div><?php endif; ?></td><td class="sp"></td>
  <td class="tuile"><div class="n"><?= $plq_total ?></div><div class="l">Plaques</div><div class="s">&nbsp;</div></td><td class="sp"></td>
  <td class="tuile"><div class="n"><?= $vh > 0 ? pdf_dec(round($vh, 1)) : '-' ?></div><div class="l">Véhicules par heure</div><div class="s"><?= h($sous_vh) ?></div></td><td class="sp"></td>
  <td class="tuile <?= $tuile_ecart['cls'] ?>"><div class="n"><?= h($tuile_ecart['val']) ?></div><div class="l">Écart OptoPlate</div><div class="s"><?= h($tuile_ecart['sous']) ?></div></td>
</tr></table>

<?php if ($point['statut'] === 'rejete'): ?>
<div class="note"><b>Modification demandée par le superviseur.</b><?= !empty($point['motif_rejet']) ? ' Motif : ' . h($point['motif_rejet']) : '' ?></div>
<?php elseif ($point['statut'] !== 'valide'): ?>
<div class="avis">Ce point n'est pas encore validé par le superviseur : les chiffres peuvent changer.</div>
<?php endif; ?>

<table class="rub"><tr><td class="num"><?= ++$rub_n ?></td><td>Pose des plaques</td></tr></table>
<h3>Production</h3>
<?php
$lignes_types = [];
foreach ($TYPES_VEH as $k => $lbl) {
    $tot = $sections['base'][$k] + $sections['dup'][$k] + $sections['pi'][$k];
    if ($tot > 0) $lignes_types[$k] = [$lbl, $tot];
}
?>
<?php if (!$lignes_types): ?>
<div class="muet">Aucun engin posé sur ce point.</div>
<?php elseif ($par_operation): ?>
<table>
  <tr><th>Type de véhicule</th><th class="r"><?= h($sections['base']['libelle']) ?></th><th class="r">Duplicata</th><th class="r">Post-immat.</th><th class="r">Total</th></tr>
  <?php foreach ($lignes_types as $k => [$lbl, $tot]): ?>
  <tr><td><?= h($lbl) ?></td>
    <td class="r"><?= $sections['base'][$k] ?: '<span class="muet">0</span>' ?></td>
    <td class="r"><?= $sections['dup'][$k] ?: '<span class="muet">0</span>' ?></td>
    <td class="r"><?= $sections['pi'][$k] ?: '<span class="muet">0</span>' ?></td>
    <td class="r"><?= $tot ?></td></tr>
  <?php endforeach; ?>
  <tr class="tot"><td>Engins posés</td><td class="r"><?= $sections['base']['engins'] ?></td><td class="r"><?= $sections['dup']['engins'] ?></td><td class="r"><?= $sections['pi']['engins'] ?></td><td class="r"><?= $eng_total ?></td></tr>
  <tr><td style="font-weight:bold">Plaques</td><td class="r" style="font-weight:bold"><?= $sections['base']['plaques'] ?></td><td class="r" style="font-weight:bold"><?= $sections['dup']['plaques'] ?></td><td class="r" style="font-weight:bold"><?= $sections['pi']['plaques'] ?></td><td class="r" style="font-weight:bold"><?= $plq_total ?></td></tr>
</table>
<?php else: ?>
<table>
  <tr><th>Type de véhicule</th><th class="r">Engins</th><th class="r">Plaques</th></tr>
  <?php foreach ($lignes_types as $k => [$lbl, $tot]): ?>
  <tr><td><?= h($lbl) ?></td><td class="r"><?= $tot ?></td><td class="r"><?= $tot * $PLAQUES_PAR[$k] ?></td></tr>
  <?php endforeach; ?>
  <tr class="tot"><td>Total</td><td class="r"><?= $eng_total ?></td><td class="r"><?= $plq_total ?></td></tr>
</table>
<?php endif; ?>

<?php if (is_array($comp) && !$est_historique): ?>
<h3>Contrôle avec OptoPlate</h3>
<?php if ($a_ecart_opto):
    // Seules les lignes en écart : la direction cherche l'écart, pas la concordance.
    $opto_ecarts = array_values(array_filter($opto_lignes, fn($l) => $l[3] !== 0));
    $opto_ok = count($opto_lignes) - count($opto_ecarts); ?>
<table>
  <tr><th>Désignation</th><th class="r">Déclaré</th><th class="r">OptoPlate</th><th class="r">Écart</th></tr>
  <?php foreach ($opto_ecarts as [$lib, $decl, $opt, $ec]): ?>
  <tr><td><?= h($lib) ?></td><td class="r"><?= $decl ?></td><td class="r"><?= $opt ?></td>
      <td class="r ecart"><?= pdf_signe($ec) ?></td></tr>
  <?php endforeach; ?>
</table>
<?php if ($justif !== ''): ?>
<div class="just"><b>Justification du superviseur.</b> <?= h($justif) ?></div>
<?php else: ?>
<div class="note"><b>Aucune justification</b> n'a été saisie pour cet écart.</div>
<?php endif; ?>
<?php else: ?>
<div class="ok">Aucun écart entre la déclaration du site et OptoPlate.</div>
<?php endif; ?>
<?php elseif ($justif !== ''): ?>
<h3>Contrôle avec OptoPlate</h3>
<div class="just"><b>Justification du superviseur.</b> <?= h($justif) ?></div>
<?php endif; ?>

<?php
// Priorités de la direction : 2 films par bobine, 3 PMMA, 4 rivets (importance basse), 5 autres.
$incidents = array_slice($endommagements, 0, 6);
$reste_inc = count($endommagements) - count($incidents);
$riv_util  = ($gonfl + $eclate) ?: (int)($point['rivets_utilises'] ?? 0);
?>
<?php if ($films): ?>
<table class="rub"><tr><td class="num"><?= ++$rub_n ?></td><td>Consommation de films, par bobine</td></tr></table>
<table>
  <tr><th>Bobine</th><th>Code</th><th class="r">Stock départ</th><th class="r">Films utilisés</th><th class="r">Endommagés</th><th class="r">Non conformes</th><th class="r">Stock restant</th></tr>
  <?php foreach ($films as $f): $e = (int)$f['films_endommages']; $nc = (int)($f['non_conformes'] ?? 0); ?>
  <tr><td><?= h($f['bobine_num']) ?></td><td class="muet"><?= h($f['type_code']) ?></td><td class="r"><?= $f['stock_depart'] ?></td><td class="r"><?= (int)$f['films_utilises'] ?></td>
      <td class="r<?= $e ? ' ecart' : ' muet' ?>"><?= $e ?: '-' ?></td><td class="r<?= $nc ? ' ecart' : ' muet' ?>"><?= $nc ?: '-' ?></td><td class="r"><?= $f['stock_restant'] ?></td></tr>
  <?php endforeach; ?>
  <?php if (count($films) > 1): ?>
  <tr class="tot"><td colspan="2">Total films</td><td class="r"><?= array_sum(array_column($films, 'stock_depart')) ?></td><td class="r"><?= $films_util ?></td><td class="r"><?= $films_endo ?: '-' ?></td><td class="r"><?= $films_nc ?: '-' ?></td><td class="r"><?= array_sum(array_column($films, 'stock_restant')) ?></td></tr>
  <?php endif; ?>
</table>
<?php endif; ?>

<?php if ($pmma): ?>
<table class="rub"><tr><td class="num"><?= ++$rub_n ?></td><td>Consommation de PMMA</td></tr></table>
<table>
  <tr><th>Type</th><th class="r">Stock départ</th><th class="r">Utilisés</th><th class="r">Endommagés</th><th class="r">Non conformes</th><th class="r">Stock restant</th></tr>
  <?php foreach ($pmma as $p): $e = (int)$p['endommages']; $nc = (int)($p['non_conformes'] ?? 0); ?>
  <tr><td><?= h($p['type_pmma']) ?></td><td class="r"><?= $p['stock_depart'] ?></td><td class="r"><?= (int)$p['utilises'] ?></td>
      <td class="r<?= $e ? ' ecart' : ' muet' ?>"><?= $e ?: '-' ?></td><td class="r<?= $nc ? ' ecart' : ' muet' ?>"><?= $nc ?: '-' ?></td><td class="r"><?= $p['stock_restant'] ?></td></tr>
  <?php endforeach; ?>
  <?php if (count($pmma) > 1): ?>
  <tr class="tot"><td>Total PMMA</td><td class="r"><?= array_sum(array_column($pmma, 'stock_depart')) ?></td><td class="r"><?= $pmma_util ?></td><td class="r"><?= $pmma_endo ?: '-' ?></td><td class="r"><?= $pmma_nc ?: '-' ?></td><td class="r"><?= array_sum(array_column($pmma, 'stock_restant')) ?></td></tr>
  <?php endif; ?>
</table>
<?php endif; ?>

<?php
// Journée sans production (mêmes motifs que PJ_MOTIFS_SANS_PROD de point_journalier.php)
$sp_lib = !empty($point['sans_production'])
    ? (['jour_ferie'=>'Jour férié','panne_systeme'=>'Panne du système','coupure_electricite'=>"Coupure d'électricité",
        'absence_personnel'=>'Absence de personnel','rupture_stock'=>'Rupture de stock','site_ferme'=>'Site fermé','autre'=>'Autre']
       [$point['motif_sans_production'] ?? ''] ?? 'Motif non précisé')
    : '';
$sp_com = trim((string)($point['commentaire_sans_production'] ?? ''));
?>
<?php if ($sp_lib !== '' || $riv_util + $endomm > 0 || $endommagements || $np_conc + $np_usag > 0 || $observations_list): ?>
<table class="rub"><tr><td class="num"><?= ++$rub_n ?></td><td>Autres informations</td></tr></table>
<div class="lignes">
  <?php if ($sp_lib !== ''): ?>
  <div><b class="l-np">Journée sans production.</b> <?= h($sp_lib) ?><?= $sp_com !== '' ? ' : ' . h($sp_com) : '' ?>.</div>
  <?php endif; ?>
  <?php if ($riv_util + $endomm > 0): ?>
  <div><b class="l-riv">Rivets.</b> <?= $riv_util ?> utilisés<?= ($gonfl || $eclate) ? ' (' . implode(', ', array_filter([$gonfl ? $gonfl . ' gonflables' : '', $eclate ? $eclate . ' éclatés' : ''])) . ')' : '' ?><?php if ($endomm > 0): ?>, <span class="ecart"><?= $endomm ?> endommagé<?= $endomm > 1 ? 's' : '' ?></span><?= $rivets_detail_connu ? ' (' . implode(', ', array_filter([$g_end ? $g_end . ' gonflable' . ($g_end > 1 ? 's' : '') : '', $e_end ? $e_end . ' éclaté' . ($e_end > 1 ? 's' : '') : ''])) . ')' : '' ?><?php endif; ?>.</div>
  <?php endif; ?>
  <?php foreach ($incidents as $e):
      $objet = $e['objet'] ?? 'film';
      $qui = $objet === 'film'
          ? 'Film' . ($e['film_no'] ? ' ' . (int)$e['film_no'] : '') . ($e['bobine_num'] ? ' de la bobine ' . $e['bobine_num'] : '')
          : ucfirst((string)$objet) . ($e['sous_type'] ? ' ' . $e['sous_type'] : '') . ($e['numero_consommable'] ? ' n° ' . $e['numero_consommable'] : '');
  ?>
  <div><b class="l-inc">Incident déclaré.</b> <?= h($qui) ?>, étape « <?= h($ETAPES[$e['etape']] ?? $e['etape']) ?> »<?= $e['cause'] ? ', cause : ' . h($e['cause']) : '' ?><?= $e['personne'] ? ', ' . h($e['personne']) : '' ?>.</div>
  <?php endforeach; ?>
  <?php if ($reste_inc > 0): ?><div class="muet">… et <?= $reste_inc ?> autre<?= $reste_inc > 1 ? 's' : '' ?> incident<?= $reste_inc > 1 ? 's' : '' ?> déclaré<?= $reste_inc > 1 ? 's' : '' ?>.</div><?php endif; ?>
  <?php if ($np_conc + $np_usag > 0): ?>
  <div><b class="l-np">Non posés.</b> <?= $pl($np_conc + $np_usag, 'véhicule') ?> : <?= h(implode(', ', array_filter([$np_conc ? $pl($np_conc, 'concessionnaire') : '', $np_usag ? $pl($np_usag, 'usager') : '']))) ?>.</div>
  <?php endif; ?>
  <?php foreach ($observations_list as $o): ?>
  <div><b class="l-obs"><?= h($OBS_TYPES[$o['type']]['label'] ?? 'Observation') ?> du site.</b> <?= h($o['texte']) ?></div>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<?php if ($est_historique): ?>
<table class="sign" style="margin-top:16px"><tr><td>Document calculé à partir des plaques importées d'OptoPlate : aucune saisie de coordinateur, aucune validation de superviseur.</td></tr></table>
<?php else: ?>
<table class="sign" style="margin-top:16px"><tr>
  <td style="width:50%">Coordinateur du site<?= $point['agent'] ? ' : ' . h($point['agent']) : '' ?><?= $cree_le ? ', saisi le ' . $cree_le : '' ?></td>
  <td><?= $point['statut'] === 'valide' ? h($valide_mot) . ($quand ? ' le ' . h($quand) : '') : h($statut_mot) ?></td>
</tr></table>
<?php endif; ?>

</div>
</body>
</html>
<?php
$html = ob_get_clean();

use Dompdf\Dompdf;
use Dompdf\Options;

$options = new Options();
$options->set('isHtml5ParserEnabled', true);
$options->set('isRemoteEnabled', false);
$options->set('defaultFont', 'DejaVu Sans');

$dompdf = new Dompdf($options);
$dompdf->loadHtml($html, 'UTF-8');
$dompdf->setPaper('A4', 'portrait');
$dompdf->render();

// Pied de page sur chaque page : origine du document et pagination.
$canvas = $dompdf->getCanvas();
$police = $dompdf->getFontMetrics()->getFont('DejaVu Sans');
$gris   = [0.39, 0.45, 0.55];
$canvas->page_text(26, $canvas->get_height() - 28,
    'ERP EMUCI · généré le ' . date('d/m/Y à H:i'), $police, 7.5, $gris);
$canvas->page_text($canvas->get_width() - 80, $canvas->get_height() - 28,
    'Page {PAGE_NUM} / {PAGE_COUNT}', $police, 7.5, $gris);

$site  = preg_replace('/[^a-z0-9]/i', '_', $point['site_nom'] ?? 'site');
$date  = str_replace('-', '', $point['date_point'] ?? date('Ymd'));
$fname = "point_{$site}_{$date}.pdf";

$dompdf->stream($fname, ['Attachment' => true]);
