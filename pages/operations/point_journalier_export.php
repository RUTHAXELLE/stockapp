<?php
// ============================================================
//  pages/operations/point_journalier_export.php
//  Export Excel des points journaliers : un tableau par site
//  (VP, Camions, Semi-rem., Motos, Engins, Plaques, Duplicatas,
//  Observations) avec la ligne TOTAL, sur une date ou une période.
//  Période : jour, semaine (lundi → dimanche), mois, année ou dates
//  libres. Le détail suit la période : par jour (semaine), par semaine
//  et par jour (mois), par mois (année). Pour un seul site, chaque
//  détail tient en un tableau (une ligne par jour, semaine ou mois).
//  Ne compte que les points 18h (et les points reconstitués depuis
//  OptoPlate), comme le tableau de bord.
// ============================================================
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../includes/audit.php';
require_once __DIR__ . '/../../vendor/autoload.php';

require_auth();
require_export('operations');

$user     = current_user();
$is_coord = (($user['role_slug'] ?? '') === 'coordinateur_site');

// ── Paramètres
$re_date = '/^\d{4}-\d{2}-\d{2}$/';
$pje_mois = ['', 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août',
             'septembre', 'octobre', 'novembre', 'décembre'];
$periode = (string)($_GET['periode'] ?? 'perso');
if (!in_array($periode, ['jour', 'semaine', 'mois', 'annee', 'perso'], true)) $periode = 'perso';
$jour_ref = (string)($_GET['jour'] ?? date('Y-m-d'));
if (!preg_match($re_date, $jour_ref) || !strtotime($jour_ref)) $jour_ref = date('Y-m-d');
$annee = (int)($_GET['annee'] ?? date('Y'));
if ($annee < 2000 || $annee > 2100) $annee = (int)date('Y');
$mois  = max(1, min(12, (int)($_GET['mois'] ?? date('n'))));
$periode_titre = '';
switch ($periode) {
    case 'jour':
        $du = $au = $jour_ref;
        break;
    case 'semaine':   // semaine ISO contenant le jour choisi, lundi → dimanche
        $lundi = new DateTime($jour_ref);
        $lundi->modify('-' . ((int)$lundi->format('N') - 1) . ' days');
        $du = $lundi->format('Y-m-d');
        $au = (clone $lundi)->modify('+6 days')->format('Y-m-d');
        $periode_titre = 'Point hebdomadaire — semaine ' . (int)$lundi->format('W');
        break;
    case 'mois':
        $du = sprintf('%04d-%02d-01', $annee, $mois);
        $au = date('Y-m-t', strtotime($du));
        $periode_titre = 'Point mensuel — ' . $pje_mois[$mois] . ' ' . $annee;
        break;
    case 'annee':
        $du = "$annee-01-01";
        $au = "$annee-12-31";
        $periode_titre = 'Point annuel — ' . $annee;
        break;
    default:
        $du = (string)($_GET['du'] ?? date('Y-m-d'));
        $au = (string)($_GET['au'] ?? $du);
        if (!preg_match($re_date, $du) || !strtotime($du)) $du = date('Y-m-d');
        if (!preg_match($re_date, $au) || !strtotime($au)) $au = $du;
        if ($au < $du) [$du, $au] = [$au, $du];
}
// Garde-fou : un an au plus.
if ((strtotime($au) - strtotime($du)) / 86400 > 366) {
    http_response_code(400);
    exit('Période trop longue : un an au plus.');
}

$site_id = $is_coord ? (int)($user['site_id'] ?? 0) : (int)($_GET['site'] ?? 0);
if ($is_coord && !$site_id) { http_response_code(403); exit('Aucun site ne vous est affecté.'); }

$avec_soumis     = !empty($_GET['soumis']);
$avec_sans_point = !empty($_GET['sans_point']);
// Un point soumis au superviseur est « en_attente_validation » (le statut
// « soumis » n'existe pas : l'option ne ramenait rien).
$statuts = $avec_soumis ? ['valide', 'en_attente_validation'] : ['valide'];

// PDF hebdomadaire ou mensuel d'un site : même période, mêmes droits.
if (($_GET['format'] ?? '') === 'pdf' && in_array($periode, ['semaine', 'mois'], true)) {
    require __DIR__ . '/point_periode_pdf.php';
    exit;
}

$dup_ok  = db_colonne_existe('op_points_journaliers', 'total_engins_duplicata');
$post_ok = db_colonne_existe('op_points_journaliers', 'total_engins_postimmat');
$sp_ok   = db_colonne_existe('op_points_journaliers', 'sans_production');

$in_st   = implode(',', array_fill(0, count($statuts), '?'));

$points = db_fetch_all(
    "SELECT p.id, p.site_id, p.date_point, p.statut,
            p.nb_vp, p.nb_camion, p.nb_semi, p.nb_moto, p.total_engins, p.total_plaques,
            " . ($dup_ok  ? "p.total_engins_duplicata"  : "0") . " AS duplicatas,
            " . ($post_ok ? "p.total_engins_postimmat"  : "0") . " AS postimmat,
            " . ($sp_ok   ? "p.sans_production, p.motif_sans_production" : "0 AS sans_production, NULL AS motif_sans_production") . ",
            (SELECT COALESCE(SUM(fu.films_endommages),0) FROM op_films_utilises fu WHERE fu.point_id = p.id) AS films_end,
            (SELECT COALESCE(SUM(pu.endommages),0) FROM op_pmma_utilises pu WHERE pu.point_id = p.id) AS pmma_end,
            COALESCE(p.rivets_endommages,0) AS rivets_end,
            p.observations, s.nom AS site_nom
     FROM op_points_journaliers p
     JOIN sites s ON s.id = p.site_id
     WHERE p.date_point BETWEEN ? AND ?
       AND p.type_point IN ('point_18h','historique')
       AND p.statut IN ($in_st)
       AND (? = 0 OR p.site_id = ?)
     ORDER BY p.date_point, s.nom",
    array_merge([$du, $au], $statuts, [$site_id, $site_id])
);

// Sites de production sans point (option)
$sites_sans_point = [];
if ($avec_sans_point) {
    $sites_sans_point = db_fetch_all(
        "SELECT id, nom FROM sites
         WHERE actif = 1 AND type NOT IN ('entrepot','siege')
           AND (? = 0 OR id = ?)
         ORDER BY nom",
        [$site_id, $site_id]
    );
}

// ── Observations d'un point
function pje_observation(array $p): string {
    $parts = [];
    if (!empty($p['sans_production'])) {
        // Libellés de PJ_MOTIFS_SANS_PROD (pages/operations/point_journalier.php).
        $motifs = ['jour_ferie' => 'Jour férié', 'panne_systeme' => 'Panne du système',
                   'coupure_electricite' => "Coupure d'électricité", 'absence_personnel' => 'Absence de personnel',
                   'rupture_stock' => 'Rupture de stock', 'site_ferme' => 'Site fermé', 'autre' => 'Autre'];
        $m = (string)($p['motif_sans_production'] ?? '');
        $parts[] = 'Sans production' . ($m !== '' ? ' : ' . ($motifs[$m] ?? $m) : '');
    }
    // Observations saisies : liste JSON [{type, texte}] (comme point_pdf.php),
    // ou texte libre des anciens points.
    $o = trim((string)($p['observations'] ?? ''));
    if ($o !== '') {
        $liste = json_decode($o, true);
        if (is_array($liste)) {
            $types = ['alerte' => 'Alerte', 'relance' => 'Relance', 'incident' => 'Incident',
                      'urgence' => 'Urgence', 'autre' => 'Autre'];
            foreach ($liste as $obs) {
                $t = trim((string)($obs['texte'] ?? ''));
                if ($t === '') continue;
                $lib = $types[$obs['type'] ?? ''] ?? null;
                $parts[] = $lib ? mb_strtoupper($lib) . ' : ' . $t : $t;
            }
        } else {
            $parts[] = $o;
        }
    }
    if ($p['statut'] !== 'valide') $parts[] = 'Point non encore validé';
    return implode(' — ', $parts);
}

// ── Agrégation par site (et par jour)
$cles = ['nb_vp', 'nb_camion', 'nb_semi', 'nb_moto', 'total_engins', 'total_plaques', 'duplicatas', 'postimmat',
         'films_end', 'pmma_end', 'rivets_end'];
$vide = array_fill_keys($cles, 0);

function pje_cumuler(array &$ligne, array $p, array $cles): void {
    foreach ($cles as $c) $ligne[$c] += (int)$p[$c];
    $o = pje_observation($p);
    if ($o !== '') $ligne['obs'][] = $o;
}

// Détail selon la période : grain => libellé de la feuille.
$grains = match ($periode) {
    'jour'    => [],
    'mois'    => ['semaine' => 'Par semaine', 'jour' => 'Par jour'],
    'annee'   => ['mois' => 'Par mois'],
    default   => $du === $au ? [] : ['jour' => 'Par jour'],
};
$jours_fr = ['Monday' => 'lundi', 'Tuesday' => 'mardi', 'Wednesday' => 'mercredi', 'Thursday' => 'jeudi',
             'Friday' => 'vendredi', 'Saturday' => 'samedi', 'Sunday' => 'dimanche'];
/** Clé de regroupement d'une date pour un grain (triable). */
function pje_cle(string $grain, string $date): string {
    return match ($grain) {
        'semaine' => date('o-\WW', strtotime($date)),
        'mois'    => substr($date, 0, 7),
        default   => $date,
    };
}
/** Libellé d'une clé de regroupement (la semaine est bornée à la période). */
function pje_libelle(string $grain, string $cle, string $du, string $au, array $mois_fr, array $jours_fr): string {
    $f = fn(string $d) => date('d/m', strtotime($d));
    if ($grain === 'semaine') {
        [$o, $w] = explode('-W', $cle);
        $l = new DateTime(); $l->setISODate((int)$o, (int)$w);
        $deb = max($du, $l->format('Y-m-d'));
        $fin = min($au, $l->modify('+6 days')->format('Y-m-d'));
        return 'Semaine ' . (int)$w . ' (' . $f($deb) . ' – ' . $f($fin) . ')';
    }
    if ($grain === 'mois') return ucfirst($mois_fr[(int)substr($cle, 5, 2)]) . ' ' . substr($cle, 0, 4);
    return ucfirst(strtr(date('l', strtotime($cle)), $jours_fr)) . ' ' . date('d/m/Y', strtotime($cle));
}

$par_site  = [];  // site_nom => ligne
$par_grain = [];  // grain => clé => site_nom => ligne
foreach ($points as $p) {
    $nom = $p['site_nom'];
    $par_site[$nom] ??= $vide + ['obs' => []];
    $obs_avant = count($par_site[$nom]['obs']);
    pje_cumuler($par_site[$nom], $p, $cles);
    // Sur une période, l'observation de la synthèse porte sa date.
    if ($du !== $au && count($par_site[$nom]['obs']) > $obs_avant) {
        $i = count($par_site[$nom]['obs']) - 1;
        $par_site[$nom]['obs'][$i] = date('d/m', strtotime($p['date_point'])) . ' : ' . $par_site[$nom]['obs'][$i];
    }
    foreach (array_keys($grains) as $g) {
        $k = pje_cle($g, $p['date_point']);
        $par_grain[$g][$k][$nom] ??= $vide + ['obs' => []];
        $ref = &$par_grain[$g][$k][$nom];
        $n_avant = count($ref['obs']);
        pje_cumuler($ref, $p, $cles);
        if ($g !== 'jour' && count($ref['obs']) > $n_avant) {
            $i = count($ref['obs']) - 1;
            $ref['obs'][$i] = date('d/m', strtotime($p['date_point'])) . ' : ' . $ref['obs'][$i];
        }
        unset($ref);
    }
}
foreach ($sites_sans_point as $s) {
    if (!isset($par_site[$s['nom']])) {
        $par_site[$s['nom']] = $vide + ['obs' => [$du === $au ? 'Aucun point 18h' : 'Aucun point 18h sur la période']];
    }
}
ksort($par_site, SORT_NATURAL | SORT_FLAG_CASE);

// ── Classeur
$navy   = '1F3864';
$vert   = 'C6EFCE';
$blanc  = 'FFFFFF';

$colonnes = ['Site' => null, 'VP' => 'nb_vp', 'Camions' => 'nb_camion', 'Semi-rem.' => 'nb_semi',
             'Motos' => 'nb_moto',
             'Duplicatas' => 'duplicatas', 'Post-Immat' => 'postimmat', 'Engins' => 'total_engins',
             'Plaques' => 'total_plaques',
             'Films endom.' => 'films_end', 'PMMA endom.' => 'pmma_end', 'Rivets endom.' => 'rivets_end',
             'Observations' => 'obs'];

$nb_col   = count($colonnes);
$col_fin  = chr(ord('A') + $nb_col - 1);
$col_obs  = $col_fin;

/** Écrit un tableau (titre, en-tête, lignes, total) à partir de $ligne_debut. Retourne la ligne suivante. */
function pje_tableau(Worksheet $ws, int $r, string $titre, array $lignes, array $colonnes, array $cles,
                     string $col_fin, string $navy, string $vert, string $blanc, bool $marquer_vides): int {
    $ws->setCellValue("A$r", $titre);
    $ws->mergeCells("A$r:$col_fin$r");
    $ws->getStyle("A$r")->getFont()->setBold(true)->setSize(13)->getColor()->setRGB($navy);
    $r++;

    // En-tête
    $c = 'A';
    foreach (array_keys($colonnes) as $lib) { $ws->setCellValue("$c$r", $lib); $c++; }
    $ws->getStyle("A$r:$col_fin$r")->applyFromArray([
        'font'      => ['bold' => true, 'size' => 13, 'color' => ['rgb' => $blanc]],
        'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $navy]],
        'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
    ]);
    $ws->getRowDimension($r)->setRowHeight(36);
    $r_entete = $r;
    $r++;

    $r_debut = $r;
    $total = array_fill_keys($cles, 0);
    foreach ($lignes as $nom => $l) {
        $c = 'A';
        foreach ($colonnes as $cle) {
            if ($cle === null)       $ws->setCellValue("$c$r", $nom);
            elseif ($cle === 'obs')  $ws->setCellValue("$c$r", implode("\n", $l['obs']));
            else { $ws->setCellValue("$c$r", (int)$l[$cle]); $total[$cle] += (int)$l[$cle]; }
            $c++;
        }
        $ws->getStyle("A$r:$col_fin$r")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($vert);
        $r++;
    }
    if ($r === $r_debut) {
        $ws->setCellValue("A$r", 'Aucun point sur la période.');
        $ws->mergeCells("A$r:$col_fin$r");
        $ws->getStyle("A$r")->getFont()->setItalic(true);
        $r++;
    }
    $r_fin = $r - 1;

    // TOTAL
    $c = 'A';
    foreach ($colonnes as $cle) {
        if ($cle === null)      $ws->setCellValue("$c$r", 'TOTAL');
        elseif ($cle !== 'obs') $ws->setCellValue("$c$r", $total[$cle]);
        $c++;
    }
    $ws->getStyle("A$r:$col_fin$r")->getFont()->setBold(true)->setSize(12);
    $ws->getStyle("A$r:$col_fin$r")->getBorders()->getTop()->setBorderStyle(Border::BORDER_MEDIUM);

    // Grille, alignements
    $ws->getStyle("A$r_entete:$col_fin$r")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('000000');
    $ws->getStyle("A$r_debut:$col_fin$r")->getFont()->setSize(12);
    $ws->getStyle("A$r_debut:$col_fin$r")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER);
    $ws->getStyle("$col_fin$r_debut:$col_fin$r")->getAlignment()->setWrapText(true);
    if ($r_fin >= $r_debut) {
        $ws->getStyle("$col_fin$r_debut:$col_fin$r_fin")->getFont()->setBold(true)->getColor()->setRGB('FF0000');
    }
    if ($marquer_vides) {
        // Site sans point : ligne grisée plutôt que verte.
        for ($i = $r_debut; $i <= $r_fin; $i++) {
            if (str_starts_with((string)$ws->getCell("{$col_fin}$i")->getValue(), 'Aucun point')) {
                $ws->getStyle("A$i:$col_fin$i")->getFill()->getStartColor()->setRGB('EDEDED');
                $ws->getStyle("$col_fin$i")->getFont()->setBold(false)->setItalic(true)->getColor()->setRGB('7F7F7F');
            }
        }
    }
    return $r + 2;
}

function pje_mise_en_page(Worksheet $ws, string $col_fin): void {
    $ws->getColumnDimension('A')->setWidth(34);
    $ws->freezePane('B1');
    for ($c = 'B'; $c !== $col_fin; $c++) $ws->getColumnDimension($c)->setWidth(13);
    $ws->getColumnDimension($col_fin)->setWidth(40);
    $ws->getPageSetup()->setOrientation(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::ORIENTATION_LANDSCAPE)
                      ->setFitToWidth(1)->setFitToHeight(0);
}

$fmt = fn(string $d) => date('d/m/Y', strtotime($d));
$periode_lib = $du === $au ? 'du ' . $fmt($du) : 'du ' . $fmt($du) . ' au ' . $fmt($au);
$titre_base  = $periode_titre !== '' ? $periode_titre . ' (' . $periode_lib . ')' : 'Point journalier ' . $periode_lib;
$site_lib = $site_id ? (string)db_fetch_value("SELECT nom FROM sites WHERE id=?", [$site_id]) : 'Tous les sites';
$statut_lib = $avec_soumis ? 'points 18h validés et soumis' : 'points 18h validés';

$book = new Spreadsheet();
$book->getProperties()->setCreator('ERP EMUCI')->setTitle('Points journaliers ' . $periode_lib);

$ws = $book->getActiveSheet();
$ws->setTitle($du === $au ? date('d-m-Y', strtotime($du)) : 'Synthèse');
$ws->setShowGridlines(false);
$titre = $titre_base . ' — ' . $site_lib;
$r = pje_tableau($ws, 1, $titre, $par_site, $colonnes, $cles, $col_fin, $navy, $vert, $blanc, $avec_sans_point);
$ws->setCellValue("A$r", 'Source : ' . $statut_lib . '. Édité le ' . date('d/m/Y à H:i') . ' par '
    . trim(($user['prenom'] ?? '') . ' ' . ($user['nom'] ?? '')) . '.');
$ws->getStyle("A$r")->getFont()->setItalic(true)->setSize(9)->getColor()->setRGB('7F7F7F');
pje_mise_en_page($ws, $col_fin);

// Détail de la période, une feuille par grain. Un seul site : un tableau,
// une ligne par jour / semaine / mois (jusqu'à aujourd'hui, les jours sans
// point en gris). Plusieurs sites : un tableau par jour / semaine / mois.
$fin_liste = min($au, date('Y-m-d'));
foreach ($grains as $g => $titre_feuille) {
    $wd = $book->createSheet();
    $wd->setTitle($titre_feuille);
    $wd->setShowGridlines(false);
    $groupes = $par_grain[$g] ?? [];
    ksort($groupes);
    if ($site_id) {
        $cles_liste = [];
        for ($d = $du; $d <= $fin_liste; $d = date('Y-m-d', strtotime($d . ' +1 day')))
            $cles_liste[pje_cle($g, $d)] = true;
        $lignes = [];
        foreach (array_keys($cles_liste + $groupes) as $k) {
            $lignes[$k] = !empty($groupes[$k]) ? current($groupes[$k]) : $vide + ['obs' => ['Aucun point 18h']];
        }
        ksort($lignes);
        $lib_lignes = [];
        foreach ($lignes as $k => $l) $lib_lignes[pje_libelle($g, (string)$k, $du, $au, $pje_mois, $jours_fr)] = $l;
        $col_g = ['jour' => 'Jour', 'semaine' => 'Semaine', 'mois' => 'Mois'][$g];
        $colonnes_g = [$col_g => null] + array_slice($colonnes, 1, null, true);
        pje_tableau($wd, 1, $titre_feuille . ' — ' . $site_lib . ' (' . $periode_lib . ')', $lib_lignes,
                    $colonnes_g, $cles, $col_fin, $navy, $vert, $blanc, true);
    } else {
        $r = 1;
        if (!$groupes) $wd->setCellValue('A1', 'Aucun point sur la période.');
        foreach ($groupes as $k => $lignes) {
            ksort($lignes, SORT_NATURAL | SORT_FLAG_CASE);
            $r = pje_tableau($wd, $r, pje_libelle($g, (string)$k, $du, $au, $pje_mois, $jours_fr), $lignes,
                             $colonnes, $cles, $col_fin, $navy, $vert, $blanc, false);
        }
    }
    pje_mise_en_page($wd, $col_fin);
}
$book->setActiveSheetIndex(0);

audit_log($user['id'], 'EXPORT', 'op_points_journaliers', null, "Export points journaliers $periode_lib ($site_lib)");

$nom_fichier = 'points_journaliers_' . match ($periode) {
    'semaine' => 'semaine_' . date('o-\WW', strtotime($du)),
    'mois'    => 'mois_' . substr($du, 0, 7),
    'annee'   => 'annee_' . substr($du, 0, 4),
    default   => $du === $au ? $du : "{$du}_au_{$au}",
} . '.xlsx';
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="' . $nom_fichier . '"');
header('Cache-Control: max-age=0');
(new XlsxWriter($book))->save('php://output');
exit;
