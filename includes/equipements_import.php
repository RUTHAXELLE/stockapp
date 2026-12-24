<?php
// ============================================================
//  includes/equipements_import.php
//  Import Excel/CSV des équipements (pages/equipements.php).
//  Deux usages, une seule analyse du fichier :
//   · création (défaut)   : un équipement déjà en base est ignoré ;
//   · mise à jour (option) : un équipement déjà en base, retrouvé par son
//     N° interne ou son N° de série externe, prend les valeurs du fichier.
//  L'analyse n'écrit rien : elle rend un plan, montré en aperçu pour la mise
//  à jour, puis appliqué par equip_import_appliquer().
// ============================================================
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/import_helpers.php';

const EQUIP_IMPORT_ETATS = ['neuf' => 'Neuf', 'bon' => 'Bon état', 'usage' => 'Usagé', 'endommage' => 'Endommagé', 'hs' => 'Hors service'];

// En-têtes reconnus : ceux du modèle et ceux de l'export Excel de la page,
// pour qu'un export corrigé puisse être réimporté tel quel.
const EQUIP_IMPORT_COLONNES = [
    'marque'      => ['marque'],
    'modele'      => ['modele'],
    'type'        => ['type'],
    'nse'         => ['n° serie externe', 'n° serie fabricant'],
    'nsi'         => ['n° serie interne', 'n° interne'],
    'site'        => ['site'],
    'etat'        => ['etat'],
    'date'        => ['date acquisition', "date d'acquisition", 'date acq.'],
    'prix'        => ['prix achat', "prix d'achat"],
    'emplacement' => ['emplacement'],
    'utilisateur' => ['utilisateur'],
    'matricule'   => ['matricule'],
];

// Minuscules, sans accents, espaces réduits : comparaison tolérante.
function _equip_import_cle(string $s): string {
    $s = mb_strtolower(trim(preg_replace('/[\s\x{00A0}\x{202F}]+/u', ' ', $s)));
    return strtr($s, ['é'=>'e','è'=>'e','ê'=>'e','ë'=>'e','à'=>'a','â'=>'a','ô'=>'o','î'=>'i','ï'=>'i','û'=>'u','ù'=>'u','ç'=>'c','’'=>"'"]);
}

/**
 * Lit le fichier et rend ses lignes, colonnes nommées comme ci-dessus :
 * [['ln' => n° de ligne, 'marque' => …], …]. Les dates et les prix sont pris
 * dans la valeur brute de la cellule : le texte affiché par Excel met le mois
 * avant le jour et des séparateurs de milliers.
 */
function equip_import_lire(string $chemin, bool $maj): array {
    $feuille = \PhpOffice\PhpSpreadsheet\IOFactory::load($chemin)->getActiveSheet();
    $textes  = $feuille->toArray(null, true, true, false);
    $bruts   = $feuille->toArray(null, true, false, false);
    if (empty($textes) || !array_filter($textes[0], fn($v) => trim((string)$v) !== '')) throw new Exception('Fichier vide.');

    $entetes = array_map(fn($v) => trim((string)$v), $textes[0]);
    $col = [];
    foreach ($entetes as $i => $e)
        foreach (EQUIP_IMPORT_COLONNES as $champ => $noms)
            if (!isset($col[$champ]) && in_array(_equip_import_cle($e), $noms, true)) $col[$champ] = $i;
    $detectees = ' Colonnes détectées : ' . implode(', ', array_filter($entetes));
    if ($maj) {
        if (!isset($col['nse']) && !isset($col['nsi']))
            throw new Exception('Pour mettre à jour, il faut la colonne "N° Série externe" ou "N° interne".' . $detectees);
    } else {
        if (!isset($col['type'])) throw new Exception('Colonne manquante : "Type".' . $detectees);
        if (!isset($col['marque']) && !isset($col['modele']))
            throw new Exception('Colonnes manquantes : au moins "Marque" ou "Modèle".' . $detectees);
    }

    $lignes = [];
    for ($i = 1; $i < count($textes); $i++) {
        if (!array_filter($textes[$i], fn($v) => trim((string)$v) !== '')) continue;
        $l = ['ln' => $i + 1];
        foreach ($col as $champ => $c) {
            $v = in_array($champ, ['date', 'prix'], true) ? ($bruts[$i][$c] ?? null) : ($textes[$i][$c] ?? null);
            if ($champ === 'date' && (is_int($v) || is_float($v)) && $v > 20000 && $v < 80000)
                $v = \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject($v)->format('Y-m-d');
            $l[$champ] = trim((string)$v);
        }
        $lignes[] = $l;
    }
    return $lignes;
}

// 'JJ/MM/AAAA' ou 'AAAA-MM-JJ' → 'AAAA-MM-JJ' ; null si la date n'existe pas.
function _equip_import_date(string $s): ?string {
    if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $s, $m))     [$j, $mo, $a] = [(int)$m[1], (int)$m[2], (int)$m[3]];
    elseif (preg_match('#^(\d{4})-(\d{1,2})-(\d{1,2})$#', $s, $m)) [$a, $mo, $j] = [(int)$m[1], (int)$m[2], (int)$m[3]];
    else return null;
    return checkdate($mo, $j, $a) ? sprintf('%04d-%02d-%02d', $a, $mo, $j) : null;
}

// « 150 000 », « 150.000 », « 150,000 FCFA », « 1500,50 » ; null si illisible.
function _equip_import_prix(string $s): ?float {
    $s = preg_replace('/[\s\x{00A0}\x{202F}]|fcfa|xof/iu', '', $s);
    if (preg_match('/^\d{1,3}([.,]\d{3})+$/', $s)) $s = str_replace(['.', ','], '', $s);   // milliers
    $s = str_replace(',', '.', $s);
    return is_numeric($s) && (float)$s >= 0 ? round((float)$s, 2) : null;
}

/**
 * Analyse des lignes, sans rien écrire. $ctx : categorie, nomenclatures,
 * sites, agents, avec_agent (bool), duree_mois, maj (bool), site_force (int).
 * Rend ['creations' => …, 'maj' => …, 'identiques' => n, 'erreurs' => …, 'infos' => …].
 */
function equip_import_analyser(array $lignes, array $ctx): array {
    $plan = ['creations' => [], 'maj' => [], 'identiques' => 0, 'erreurs' => [], 'infos' => []];
    $bas  = fn(?string $s): string => mb_strtolower(trim((string)$s));

    $types = []; $type_lib = [];
    foreach ($ctx['nomenclatures'] as $n) { $types[$bas($n['libelle'])] = $n; $type_lib[(int)$n['id']] = $n['libelle']; }
    $site_lib = array_column($ctx['sites'], 'nom', 'id');
    $etats = ['h.s.' => 'hs'];
    foreach (EQUIP_IMPORT_ETATS as $k => $lib) { $etats[$k] = $k; $etats[_equip_import_cle($lib)] = $k; }

    // Agent : matricule, « NOM Prénom », « Prénom NOM » ou le libellé du
    // formulaire « NOM Prénom (matricule) ».
    $cle_agent = fn(string $s): string => mb_strtolower(trim(preg_replace('/\s+/', ' ', $s)));
    $cles_de = function (array $a) use ($cle_agent): array {
        $c = [trim($a['nom'] . ' ' . $a['prenom']), trim($a['prenom'] . ' ' . $a['nom']), agent_libelle_equip($a)];
        if (!empty($a['matricule'])) $c[] = $a['matricule'];
        return array_values(array_unique(array_map($cle_agent, $c)));
    };
    $agents = []; $agent_lib = [];
    foreach ($ctx['agents'] as $a) {
        $agent_lib[(int)$a['id']] = agent_libelle_equip($a);
        foreach ($cles_de($a) as $c) $agents[$c][(int)$a['id']] = true;
    }

    // Tous les équipements, toutes catégories et supprimés compris : le N° de
    // série externe est le seul identifiant physique de l'équipement.
    $av = $ctx['avec_agent'];
    $par_nsi = []; $par_nse = [];
    foreach (db_fetch_all(
        "SELECT e.id, e.numero_serie_interne, e.numero_serie_origine, e.categorie, e.nomenclature_id, e.site_id, e.etat,
                e.statut_stock, e.actif, e.marque, e.modele, e.emplacement, e.date_acquisition, e.prix_achat, s.nom AS site_nom"
        . ($av ? ", e.agent_id, ag.nom AS ag_nom, ag.prenom AS ag_prenom, ag.matricule AS ag_matricule" : "") . "
           FROM equipements e LEFT JOIN sites s ON s.id = e.site_id" . ($av ? " LEFT JOIN agents ag ON ag.id = e.agent_id" : "") . " ORDER BY e.id") as $e) {
        $par_nsi[$bas($e['numero_serie_interne'])] = $e;
        if (($k = $bas($e['numero_serie_origine'])) !== '') $par_nse[$k][] = $e;
    }
    $nse_fichier = []; $vus = [];

    foreach ($lignes as $l) {
        $ln  = $l['ln'];
        $val = fn(string $c): string => $l[$c] ?? '';
        $err = function (string $m) use (&$plan, $ln): void { $plan['erreurs'][] = "Ligne $ln : $m"; };
        $nse = $val('nse'); $nsi = $val('nsi'); $k_nse = $bas($nse);

        // ── Équipement déjà en base ?
        $e = null;
        if ($ctx['maj']) {
            if ($nsi !== '') {
                if (!($e = $par_nsi[$bas($nsi)] ?? null)) { $err("N° interne \"$nsi\" introuvable."); continue; }
            } elseif ($nse !== '' && isset($par_nse[$k_nse])) {
                $actifs = array_values(array_filter($par_nse[$k_nse], fn($x) => (int)$x['actif'] === 1));
                if (count($actifs) > 1) {
                    $err("plusieurs équipements portent le N° série \"$nse\" (" . implode(', ', array_column($actifs, 'numero_serie_interne')) . ") — indiquez le N° interne."); continue;
                }
                $e = $actifs[0] ?? $par_nse[$k_nse][0];
            }
        } else {
            if ($nse !== '' && isset($par_nse[$k_nse])) { $err("doublon, le N° série \"$nse\" existe déjà ({$par_nse[$k_nse][0]['numero_serie_interne']})."); continue; }
            if ($nsi !== '' && isset($par_nsi[$bas($nsi)])) { $err("doublon, le N° interne \"$nsi\" existe déjà."); continue; }
        }
        if ($e) {
            $ref = $e['numero_serie_interne'];
            if ((int)$e['actif'] !== 1) { $err("$ref est supprimé, épuisé ou perdu : il n'est pas modifié."); continue; }
            if ($e['categorie'] !== $ctx['categorie']) { $err("$ref est dans l'autre catégorie d'équipements (Informatique / Opérationnel)."); continue; }
            if ($ctx['site_force'] && (int)$e['site_id'] !== $ctx['site_force']) { $err("$ref n'est pas sur votre site."); continue; }
            if (isset($vus[$e['id']])) { $err("$ref est déjà en ligne {$vus[$e['id']]} du fichier."); continue; }
            $vus[$e['id']] = $ln;
        }
        if ($nse !== '') {
            // Équipement désigné par son N° interne, N° de série inchangé : un
            // ancien doublon déjà en base ne bloque pas sa mise à jour.
            if (isset($nse_fichier[$k_nse]) && !($e && $k_nse === $bas($e['numero_serie_origine']))) { $err("doublon, le N° série \"$nse\" est déjà en ligne {$nse_fichier[$k_nse]} du fichier."); continue; }
            $nse_fichier[$k_nse] = $ln;
        }

        // ── Valeurs du fichier, contrôlées
        if (!$e && $val('marque') === '' && $val('modele') === '') { $err('Marque ou Modèle obligatoire.'); continue; }
        if (!$e && $val('type') === '') { $err('Type obligatoire.'); continue; }   // nomenclature_id est NOT NULL en base
        $type = null;
        if ($val('type') !== '' && !($type = $types[$bas($val('type'))] ?? null)) { $err("type \"{$val('type')}\" introuvable au catalogue."); continue; }
        $etat = null;
        if ($val('etat') !== '' && !($etat = $etats[_equip_import_cle($val('etat'))] ?? null)) { $err("état \"{$val('etat')}\" invalide (neuf/bon/usage/endommage/hs)."); continue; }
        $date = null;
        if ($val('date') !== '' && !($date = _equip_import_date($val('date')))) { $err("date \"{$val('date')}\" invalide (attendu JJ/MM/AAAA)."); continue; }
        $prix = null;
        if ($val('prix') !== '' && ($prix = _equip_import_prix($val('prix'))) === null) { $err("prix \"{$val('prix')}\" invalide."); continue; }
        foreach (['marque' => ['Marque', 100], 'modele' => ['Modèle', 100], 'nse' => ['N° série externe', 100], 'emplacement' => ['Emplacement', 150]] as $c => [$lib, $max])
            if (mb_strlen($val($c)) > $max) { $err("$lib trop long ($max caractères au plus)."); continue 2; }
        $site_id = $val('site') !== '' ? import_resoudre_site($val('site'), $ctx['sites']) : null;

        // Utilisateur et Matricule (l'export a les deux) : si un seul des deux
        // a été corrigé dans le fichier, c'est lui qui compte.
        $agent_id = null; $agent_change = false;
        if ($av) {
            $actuel = $e && $e['agent_id'] ? $cles_de(['id' => $e['agent_id'], 'nom' => $e['ag_nom'], 'prenom' => $e['ag_prenom'], 'matricule' => $e['ag_matricule']]) : [];
            $trouves = null;
            foreach (['matricule', 'utilisateur'] as $c) {
                if ($val($c) === '' || in_array($cle_agent($val($c)), $actuel, true)) continue;
                $ids = array_keys($agents[$cle_agent($val($c))] ?? []);
                if (!$ids) { $err("utilisateur \"{$val($c)}\" introuvable dans l'annuaire des agents."); continue 2; }
                $trouves = $trouves === null ? $ids : array_values(array_intersect($trouves, $ids));
                if (!$trouves) { $err('Utilisateur et Matricule désignent deux agents différents.'); continue 2; }
            }
            if ($trouves !== null) {
                if (count($trouves) > 1) { $err("plusieurs agents s'appellent \"{$val('utilisateur')}\" — indiquez le matricule."); continue; }
                $agent_id = $trouves[0]; $agent_change = true;
            }
        }

        // ── Nouvel équipement
        if (!$e) {
            if ($val('site') !== '' && !$site_id) { $err("site \"{$val('site')}\" introuvable."); continue; }
            $etat ??= 'neuf';
            $plan['creations'][] = [
                'ln' => $ln, 'marque' => $val('marque'), 'modele' => $val('modele'),
                'nomenclature_id' => (int)$type['id'], 'code' => $type['code'] ?: 'EQP', 'type' => $type['libelle'],
                'nse' => $nse, 'site_id' => $site_id, 'site' => $site_id ? $site_lib[$site_id] : '',
                'emplacement' => $val('emplacement'), 'etat' => $etat,
                'statut_stock' => $etat === 'hs' ? 'hs' : (!$site_id ? 'en_stock' : 'affecte'),
                'date' => $date, 'prix' => $prix ?? 0.0, 'agent_id' => $agent_id,
            ];
            continue;
        }

        // ── Mise à jour : seulement ce qui diffère. Une case vide ne change rien.
        $set = []; $chg = [];
        $note = function (string $lib, ?string $avant, string $apres) use (&$chg): void {
            $chg[] = [$lib, ($avant ?? '') !== '' ? $avant : '—', $apres];
        };
        foreach (['marque' => ['marque', 'Marque'], 'modele' => ['modele', 'Modèle'], 'emplacement' => ['emplacement', 'Emplacement'], 'nse' => ['numero_serie_origine', 'N° série externe']] as $c => [$colonne, $lib]) {
            if ($val($c) === '' || $val($c) === trim((string)$e[$colonne])) continue;
            if ($c === 'nse' && $k_nse !== $bas($e['numero_serie_origine']) && isset($par_nse[$k_nse])) {
                $err("le N° série \"$nse\" est déjà celui de {$par_nse[$k_nse][0]['numero_serie_interne']}."); continue 2;
            }
            $set[$colonne] = $val($c); $note($lib, trim((string)$e[$colonne]), $val($c));
        }
        if ($type && (int)$type['id'] !== (int)$e['nomenclature_id']) {
            $set['nomenclature_id'] = (int)$type['id'];
            $note('Type', $type_lib[(int)$e['nomenclature_id']] ?? '', $type['libelle']);
        }
        if ($etat && $etat !== $e['etat']) {
            // Comme sur la fiche : HS se lit aussi dans le statut de stock. Un
            // équipement en réparation ou en transfert garde son circuit.
            if ($etat === 'hs' || $e['statut_stock'] === 'hs') {
                if (in_array($e['statut_stock'], ['en_maintenance', 'en_transit', 'affectation_en_cours', 'en_attente_affectation'], true)) {
                    $err("$ref est en maintenance ou en cours de transfert : son passage hors service ne se fait pas par import."); continue;
                }
                $set['statut_stock'] = $etat === 'hs' ? 'hs' : ($e['site_id'] ? 'affecte' : 'en_stock');
            }
            $set['etat'] = $etat; $note('État', EQUIP_IMPORT_ETATS[$e['etat']] ?? $e['etat'], EQUIP_IMPORT_ETATS[$etat]);
        }
        if ($date && $date !== $e['date_acquisition']) {
            $set += ['date_acquisition' => $date, 'date_fin_cycle' => _equip_import_fin_cycle($date, $ctx['duree_mois']), 'duree_amortissement_mois' => $ctx['duree_mois']];
            $note("Date d'acquisition", $e['date_acquisition'] ? fmt_date($e['date_acquisition']) : '', fmt_date($date));
        }
        if ($prix !== null && abs($prix - (float)$e['prix_achat']) >= 0.005) {
            $set['prix_achat'] = $prix;
            $note("Prix d'achat", (float)$e['prix_achat'] ? _equip_import_montant((float)$e['prix_achat']) : '', _equip_import_montant($prix));
        }
        if ($agent_change && $agent_id !== (int)$e['agent_id']) {
            $set['agent_id'] = $agent_id;
            $note('Utilisateur', trim($e['ag_nom'] . ' ' . $e['ag_prenom']), $agent_lib[$agent_id]);
        }
        // Le site ne change que par un transfert, qui garde l'historique et le bon.
        if ($val('site') !== '' && $site_id !== ($e['site_id'] ? (int)$e['site_id'] : null)
            && $bas($val('site')) !== $bas($e['site_nom']))
            $plan['infos'][] = "Ligne $ln : $ref reste " . ($e['site_nom'] ? "sur « {$e['site_nom']} »" : 'sans site') . " (fichier : « {$val('site')} »).";

        if (!$set) { $plan['identiques']++; continue; }
        $plan['maj'][] = ['ln' => $ln, 'id' => (int)$e['id'], 'ref' => $ref,
                          'libelle' => trim($e['marque'] . ' ' . $e['modele']), 'set' => $set, 'changements' => $chg];
    }
    return $plan;
}

function _equip_import_fin_cycle(string $date, int $mois): string { return date('Y-m-d', strtotime("$date +$mois months")); }
function _equip_import_montant(float $m): string { return number_format($m, fmod($m, 1.0) ? 2 : 0, ',', ' '); }

// Empreinte du plan : si la base a bougé entre l'aperçu et la confirmation,
// elle change, et l'aperçu est remontré au lieu d'appliquer autre chose que
// ce que l'utilisateur a vu.
function equip_import_empreinte(array $plan): string {
    return sha1(json_encode([$plan['creations'], $plan['maj']]));
}

/** Applique le plan. À appeler dans une transaction. Rend le nombre créé et mis à jour. */
function equip_import_appliquer(array $plan, array $ctx, int $user_id): array {
    // Compteurs lus une fois puis incrémentés en mémoire — pas une requête par
    // ligne, indispensable pour un fichier de plusieurs milliers de lignes.
    $chrono = (int)db_fetch_value("SELECT COALESCE(MAX(numero_chrono),0) FROM equipements");
    $seq = [];
    foreach ($plan['creations'] as $c) {
        $seq[$c['code']] ??= (int)db_fetch_value(
            "SELECT COALESCE(MAX(CAST(REGEXP_REPLACE(numero_serie_interne,'.*-','') AS UNSIGNED)),0)
             FROM equipements
             WHERE numero_serie_interne REGEXP CONCAT('^', ?, '-[A-Z]+-[0-9]+$')", [$c['code']]);
        $nsi  = $c['code'] . '-EMUCI-' . str_pad((string)++$seq[$c['code']], 4, '0', STR_PAD_LEFT);
        $cols = ['marque' => $c['marque'], 'modele' => $c['modele'], 'categorie' => $ctx['categorie'],
                 'nomenclature_id' => $c['nomenclature_id'], 'numero_serie_interne' => $nsi, 'numero_chrono' => ++$chrono,
                 'numero_serie_origine' => $c['nse'] ?: null, 'site_id' => $c['site_id'], 'emplacement' => $c['emplacement'] ?: null,
                 'etat' => $c['etat'], 'statut_stock' => $c['statut_stock'], 'date_acquisition' => $c['date'], 'prix_achat' => $c['prix'],
                 'date_fin_cycle' => $c['date'] ? _equip_import_fin_cycle($c['date'], $ctx['duree_mois']) : null,
                 'duree_amortissement_mois' => $ctx['duree_mois'], 'actif' => 1];
        if ($ctx['avec_agent']) $cols['agent_id'] = $c['agent_id'];
        db_query("INSERT INTO equipements (" . implode(',', array_keys($cols)) . ")
                  VALUES (" . implode(',', array_fill(0, count($cols), '?')) . ")", array_values($cols));
    }
    foreach ($plan['maj'] as $m) {
        db_query("UPDATE equipements SET " . implode(', ', array_map(fn($c) => "$c=?", array_keys($m['set']))) . " WHERE id=?",
            [...array_values($m['set']), $m['id']]);
        audit_log($user_id, 'UPDATE', 'equipements', $m['id'], "Modification par import : {$m['ref']} — "
            . implode(' ; ', array_map(fn($c) => "$c[0] : $c[1] → $c[2]", $m['changements'])));
    }
    $r = ['nb_ok' => count($plan['creations']), 'nb_maj' => count($plan['maj'])];
    audit_log($user_id, 'CREATE', 'equipements', null, "Import en masse ({$ctx['categorie']}) : {$r['nb_ok']} créés, "
        . ($ctx['maj'] ? "{$r['nb_maj']} mis à jour, " : '') . count($plan['erreurs']) . ' erreurs');
    return $r;
}
