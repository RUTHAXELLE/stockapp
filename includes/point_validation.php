<?php
// ============================================================
//  includes/point_validation.php
//  Validation d'un point journalier : contrôles, retrait du stock, et
//  validation automatique d'un point 18h sans écart avec OptoPlate.
//  Partagé par la page du point (soumission, validation du superviseur)
//  et par l'import OptoPlate (pages/import_emuci.php).
// ============================================================
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/session.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/inventaire.php';
require_once __DIR__ . '/pmma_cartons.php';
require_once __DIR__ . '/validation_stock.php';
require_once __DIR__ . '/optoplate_comparaison.php';

// Comparaison OptoPlate disponible seulement une fois les deux migrations
// jouées (colonnes de désactivation + justification/écart sur le point).
function _pj_optoplate_comparaison_ok(): bool {
    return db_colonne_existe('import_optoplate', 'type_desactivation')
        && db_colonne_existe('op_points_journaliers', 'justification_superviseur');
}

// Journée sans production (sql/migration_point_sans_production*.sql).
function _pj_sans_prod_ok(): bool {
    return db_colonne_existe('op_points_journaliers', 'sans_production');
}

// Règle métier : un point ne part pas en validation sans films utilisés,
// rivets posés ET PMMA utilisés. S'il manque du stock sur le site, le
// coordinateur garde son point en brouillon (visible de lui seul) jusqu'au
// réapprovisionnement, puis le complète.
function _pj_elements_manquants(array $point): array {
    // Journée sans production confirmée par le coordinateur (motif
    // obligatoire) : point à zéro, dispensé de la règle — c'est le
    // superviseur qui la confirme.
    if (!empty($point['sans_production'])) return [];
    $manque = [];
    if ((int)db_fetch_value("SELECT COALESCE(SUM(films_utilises),0) FROM op_films_utilises WHERE point_id=?", [(int)$point['id']]) === 0)
        $manque[] = 'films utilisés';
    if ((int)($point['rivets_utilises'] ?? 0) === 0)
        $manque[] = 'rivets posés';
    if ((int)db_fetch_value("SELECT COALESCE(SUM(utilises),0) FROM op_pmma_utilises WHERE point_id=?", [(int)$point['id']]) === 0)
        $manque[] = 'PMMA utilisés';
    return $manque;
}

// Remet dans le stock du site tout ce qu'un point avait retiré (films des
// bobines, rivets, PMMA utilisés/endommagés/non conformes). Le stock est
// déduit dès l'enregistrement, brouillon compris : on l'appelle avant de
// réécrire un point modifié et avant de supprimer un brouillon.
// $deja_remis : point rejeté, dont le rejet a déjà rendu films restants,
// rivets et PMMA — on ne fait plus que décompter les compteurs « consommés »
// des bobines, que le rejet ne touche pas, sans rien remettre une 2e fois.
// $films_recomptes : point daté d'avant un inventaire de bobines validé du
// site — ses films ne sont pas rendus aux bobines, le comptage en a déjà
// tenu compte (cf. inv_bobines_recompte_apres()) ; rivets et PMMA, eux, si.
function _pj_restaurer_stock(int $point_id, int $site_id, int $riv_gonfl, int $riv_eclate, bool $deja_remis = false, bool $films_recomptes = false): void {
    $old_films = db_fetch_all("SELECT * FROM op_films_utilises WHERE point_id=?", [$point_id]);
    foreach ($old_films as $of) {
        $total_restore = (int)$of['films_utilises'] + (int)$of['films_endommages'];   // non conformes : jamais retirés
        if ($total_restore > 0 && ($deja_remis || $films_recomptes)) {
            db_query(
                "UPDATE op_bobines SET
                 films_utilises   = GREATEST(0, films_utilises   - ?),
                 films_endommages = GREATEST(0, films_endommages - ?)
                 WHERE id=?",
                [(int)$of['films_utilises'], (int)$of['films_endommages'], (int)$of['bobine_id']]
            );
        } elseif ($total_restore > 0) {
            db_query(
                "UPDATE op_bobines SET
                 films_utilises   = GREATEST(0, films_utilises   - ?),
                 films_endommages = GREATEST(0, films_endommages - ?),
                 films_restants   = films_restants + ?,
                 statut = CASE WHEN statut='epuisee' AND films_restants + ? > 0 THEN 'en_cours' ELSE statut END
                 WHERE id=?",
                [(int)$of['films_utilises'], (int)$of['films_endommages'], $total_restore, $total_restore, (int)$of['bobine_id']]
            );
        }
    }
    if ($deja_remis) return;
    // Garde-fou inventaire (rivets, PMMA) : comme les films, un point daté
    // du jour d'un inventaire validé ou d'avant ne remet rien.
    $date_pt = (string)db_fetch_value("SELECT date_point FROM op_points_journaliers WHERE id=?", [$point_id]);
    if (inv_recompte_apres('inventaires_rivets', $site_id, $date_pt)) { $riv_gonfl = 0; $riv_eclate = 0; }
    $pmma_recompte = inv_recompte_apres('inventaires_pmma', $site_id, $date_pt) !== null;
    if ($riv_gonfl > 0)
        db_query("UPDATE op_stock_rivets SET quantite = quantite + ? WHERE site_id=? AND type_rivet='gonflable'",
            [$riv_gonfl, $site_id]);
    if ($riv_eclate > 0)
        db_query("UPDATE op_stock_rivets SET quantite = quantite + ? WHERE site_id=? AND type_rivet='eclate'",
            [$riv_eclate, $site_id]);
    $old_pmma = $pmma_recompte ? [] : db_fetch_all("SELECT * FROM op_pmma_utilises WHERE point_id=?", [$point_id]);
    foreach ($old_pmma as $op_) {
        $total_pm_restore = (int)$op_['utilises'] + (int)$op_['endommages'] + (int)($op_['non_conformes'] ?? 0);
        if ($total_pm_restore > 0)
            db_query("UPDATE stock_pmma_site SET quantite = quantite + ? WHERE site_id=? AND type_pmma=?",
                [$total_pm_restore, $site_id, $op_['type_pmma']]);
    }
    // Cartons PMMA numérotés : ce que le point avait pris y retourne.
    if (!$pmma_recompte) pmc_annuler_point($point_id, (int)(current_user()['id'] ?? 0) ?: null);
}

// ── RÈGLE DE STOCK (21/10/2026) : seul le point 18h VALIDÉ par le
// superviseur retire du stock (films des bobines, rivets, PMMA). Brouillon,
// point soumis, modification demandée, points 9h / 13h : aucun mouvement.
// op_points_journaliers.stock_deduit :
//   0 = rien n'est retiré ;
//   1 = stock retiré par la validation 18h (règle actuelle) ;
//   2 = retiré sous l'ancienne règle (dès l'enregistrement), posé par
//       sql/migration_point_stock_validation.sql : ACQUIS DÉFINITIVEMENT.
//       Le stock a depuis été recalé (validations GSB, imports EMUCI,
//       inventaires) : le remettre gonflerait un stock juste. Ces points ne
//       sont donc jamais remis en stock ni retirés une 2e fois.
// Tant que la migration n'est pas passée, l'ancien fonctionnement reste actif.
function _pj_regle_18h(): bool {
    return db_colonne_existe('op_points_journaliers', 'stock_deduit');
}

// Retire du stock ce que contient un point (au moment de la validation
// superviseur du point 18h). Vérifie d'abord que tout est disponible : rien
// n'est retiré si un seul élément manque (Exception, à appeler dans une
// transaction).
function _pj_deduire_stock(array $point): void {
    $point_id = (int)$point['id'];
    $site_id  = (int)$point['site_id'];
    $manques  = [];
    // Garde-fou inventaire (vps) : un inventaire validé après la date du point
    // a déjà recompté les bobines — seuls leurs compteurs de consommation
    // bougent, films_restants n'est ni contrôlé ni retiré.
    $films_recomptes = inv_bobines_recompte_apres($site_id, (string)$point['date_point']) !== null;

    $films = db_fetch_all(
        "SELECT fu.*, b.numero, b.films_restants, b.site_id AS bobine_site FROM op_films_utilises fu
         JOIN op_bobines b ON b.id = fu.bobine_id WHERE fu.point_id=? FOR UPDATE", [$point_id]);
    $besoin_bob = [];
    foreach ($films as $f) {
        $t = (int)$f['films_utilises'] + (int)$f['films_endommages'];   // non conformes : jamais retirés
        $besoin_bob[(int)$f['bobine_id']] = ($besoin_bob[(int)$f['bobine_id']] ?? 0) + $t;
    }
    foreach ($films as $f) {
        $b = (int)$f['bobine_id'];
        if ((int)$f['bobine_site'] !== $site_id)
            $manques[$b] = "bobine {$f['numero']} : elle n'appartient pas au site du point";
        elseif (!$films_recomptes && isset($besoin_bob[$b]) && $besoin_bob[$b] > (int)$f['films_restants'])
            $manques[$b] = "bobine {$f['numero']} : {$f['films_restants']} films restants, {$besoin_bob[$b]} demandés";
    }
    // Garde-fou inventaire (rivets, PMMA) : un inventaire validé daté du
    // jour du point ou d'après a déjà compté cette consommation.
    $riv_recomptes  = inv_recompte_apres('inventaires_rivets', $site_id, (string)$point['date_point']) !== null;
    $pmma_recomptes = inv_recompte_apres('inventaires_pmma',   $site_id, (string)$point['date_point']) !== null;
    $g = $riv_recomptes ? 0 : (int)($point['rivets_gonflables'] ?? 0);
    $e = $riv_recomptes ? 0 : (int)($point['rivets_eclates'] ?? 0);
    $stock_g = (int)(db_fetch_value("SELECT COALESCE(quantite,0) FROM op_stock_rivets WHERE site_id=? AND type_rivet='gonflable'", [$site_id]) ?? 0);
    $stock_e = (int)(db_fetch_value("SELECT COALESCE(quantite,0) FROM op_stock_rivets WHERE site_id=? AND type_rivet='eclate'", [$site_id]) ?? 0);
    if ($g > $stock_g) $manques[] = "rivets gonflables : $stock_g disponibles, $g demandés";
    if ($e > $stock_e) $manques[] = "rivets éclatés : $stock_e disponibles, $e demandés";
    $pmma = $pmma_recomptes ? [] : db_fetch_all("SELECT * FROM op_pmma_utilises WHERE point_id=?", [$point_id]);
    foreach ($pmma as $pm) {
        $t = (int)$pm['utilises'] + (int)$pm['endommages'] + (int)($pm['non_conformes'] ?? 0);
        $dispo = (int)(db_fetch_value("SELECT COALESCE(quantite,0) FROM stock_pmma_site WHERE site_id=? AND type_pmma=?",
                       [$site_id, $pm['type_pmma']]) ?? 0);
        if ($t > $dispo) $manques[] = "PMMA {$pm['type_pmma']} : $dispo disponibles, $t demandés";
    }
    if ($manques)
        throw new Exception("Stock insuffisant pour valider ce point : " . implode(' ; ', $manques)
            . ". Le stock n'a pas été modifié — demandez une modification au coordinateur ou réapprovisionnez le site.");

    foreach ($films as $f) {
        $t = (int)$f['films_utilises'] + (int)$f['films_endommages'];   // non conformes : jamais retirés
        if ($t <= 0) continue;
        if ($films_recomptes) {
            db_query("UPDATE op_bobines SET films_utilises = films_utilises + ?, films_endommages = films_endommages + ?,
                      date_ouverture = COALESCE(date_ouverture, ?) WHERE id=?",
                [(int)$f['films_utilises'], (int)$f['films_endommages'], $point['date_point'], (int)$f['bobine_id']]);
            continue;
        }
        // statut AVANT films_restants : MySQL évalue les SET dans l'ordre
        // avec les valeurs déjà modifiées (PostgreSQL avec les anciennes).
        // Après le retrait, « films_restants - ? » passait sous zéro sur une
        // colonne UNSIGNED (erreur 1690) dès qu'il restait moins de 2 × ? films.
        db_query("UPDATE op_bobines SET
                  statut = CASE WHEN films_restants - ? <= 0 THEN 'epuisee'
                                WHEN statut = 'epuisee' THEN statut ELSE 'en_cours' END,
                  films_utilises   = films_utilises + ?,
                  films_endommages = films_endommages + ?,
                  films_restants   = films_restants - ?,
                  date_ouverture = COALESCE(date_ouverture, ?)
                  WHERE id=?",
            [$t, (int)$f['films_utilises'], (int)$f['films_endommages'], $t, $point['date_point'], (int)$f['bobine_id']]);
    }
    if ($g > 0) db_query("UPDATE op_stock_rivets SET quantite = quantite - ? WHERE site_id=? AND type_rivet='gonflable'", [$g, $site_id]);
    if ($e > 0) db_query("UPDATE op_stock_rivets SET quantite = quantite - ? WHERE site_id=? AND type_rivet='eclate'", [$e, $site_id]);
    foreach ($pmma as $pm) {
        $t = (int)$pm['utilises'] + (int)$pm['endommages'] + (int)($pm['non_conformes'] ?? 0);
        if ($t <= 0) continue;
        // Cartons PMMA numérotés : reste des cartons ouverts, puis carton suivant.
        pmc_consommer_point($point_id, $site_id, $pm['type_pmma'], $t, (int)(current_user()['id'] ?? 0) ?: null);
        db_query("UPDATE stock_pmma_site SET quantite = quantite - ? WHERE site_id=? AND type_pmma=?",
                 [$t, $site_id, $pm['type_pmma']]);
    }
    db_query("UPDATE op_points_journaliers SET stock_deduit=1 WHERE id=?", [$point_id]);
}

// Remet le stock d'un point dont le stock est retiré (stock_deduit = 1), puis
// le marque non retiré. Sans effet sinon.
function _pj_restaurer_si_deduit(array $point, bool $films_recomptes = false): bool {
    if ((int)($point['stock_deduit'] ?? 0) !== 1) return false;   // 0 : rien à remettre ; 2 : acquis
    _pj_restaurer_stock((int)$point['id'], (int)$point['site_id'],
        (int)($point['rivets_gonflables'] ?? 0), (int)($point['rivets_eclates'] ?? 0), false, $films_recomptes);
    db_query("UPDATE op_points_journaliers SET stock_deduit=0 WHERE id=?", [(int)$point['id']]);
    return true;
}

// ── Passe un point à « validé » et retire son stock (point 18h). Commun à la
//    validation du superviseur et à la validation automatique : une seule
//    règle de retrait. Lève une exception (rien n'est modifié) si le point
//    vient d'être traité ou si le stock manque.
//    $valideur_id null = validation automatique.
function pj_enregistrer_validation(array $point, ?int $valideur_id, ?string $justification, ?string $ecart_json): void {
    $point_id = (int)$point['id'];
    db_begin();
    try {
        // Verrou sur le point puis relecture : deux validations simultanées
        // (double clic, deux superviseurs, import en même temps) ne retirent
        // le stock qu'une fois.
        $verrou = db_fetch_one("SELECT statut" . (_pj_regle_18h() ? ", stock_deduit" : "") . " FROM op_points_journaliers WHERE id=? FOR UPDATE", [$point_id]);
        if (!$verrou || !in_array($verrou['statut'], ['en_attente_validation', 'suivi'], true))
            throw new Exception("Ce point vient d'être traité par quelqu'un d'autre.");
        if (isset($verrou['stock_deduit'])) $point['stock_deduit'] = $verrou['stock_deduit'];
        // Règle 18h : la validation du point 18h retire le stock (une seule
        // fois — un point enregistré avant la règle l'a déjà retiré). Les
        // autres types ne retirent rien ; s'ils avaient retiré, on remet.
        if (_pj_regle_18h()) {
            if (($point['type_point'] ?? '') === 'point_18h') {
                if ((int)($point['stock_deduit'] ?? 0) === 0) _pj_deduire_stock($point);   // 1 ou 2 : déjà retiré
            } else {
                _pj_restaurer_si_deduit($point);
            }
        }
        db_query(
            "UPDATE op_points_journaliers SET statut='valide',validated_by=?,validated_at=NOW()"
            . (_pj_optoplate_comparaison_ok() ? ",justification_superviseur=?,ecart_optoplate=?" : "")
            . " WHERE id=?",
            _pj_optoplate_comparaison_ok()
                ? [$valideur_id, $justification ?: null, $ecart_json, $point_id]
                : [$valideur_id, $point_id]
        );
        db_commit();
    } catch (Throwable $e) {
        db_rollback();
        throw $e;
    }
}

// Point validé automatiquement (la comparaison enregistrée porte la marque) ?
function pj_est_valide_auto(array $point): bool {
    if (($point['statut'] ?? '') !== 'valide' || empty($point['ecart_optoplate'])) return false;
    $c = json_decode((string)$point['ecart_optoplate'], true);
    return is_array($c) && !empty($c['validation_auto']);
}

// ── Un point 18h soumis peut-il être validé sans le superviseur ?
//    Retourne ['ok' => bool, 'comparaison' => ?array]. Restent au superviseur :
//     · une journée sans production (l'absence d'écart n'y prouve rien) ;
//     · un site sans aucune donnée OptoPlate ce jour-là (import pas encore fait) ;
//     · le moindre écart, y compris ce que le tableau de comparaison
//       n'affiche pas (catégorie de véhicule ou motif d'incident non reconnus) ;
//     · un point corrigé à sa demande sur un élément qu'OptoPlate ne connaît
//       pas (rivets, informations générales…) : lui seul peut dire si c'est bon.
function pj_eligible_validation_auto(array $point): array {
    $non = ['ok' => false, 'comparaison' => null];
    if (($point['type_point'] ?? '') !== 'point_18h' || ($point['statut'] ?? '') !== 'en_attente_validation') return $non;
    if (!_pj_optoplate_comparaison_ok() || !_pj_regle_18h()) return $non;
    if (!empty($point['sans_production']) || _pj_elements_manquants($point)) return $non;
    if (trim((string)($point['motif_rejet'] ?? '')) !== '') {
        $demandes = array_filter(array_map('trim', explode(',', (string)($point['elements_modif'] ?? ''))));
        if (!$demandes || array_diff($demandes, ['vehicules', 'duplicata', 'postimmat', 'films', 'pmma'])) return $non;
    }
    $opto = op_calc_jour_site((int)$point['site_id'], (string)$point['date_point']);
    if ($opto['total_jour'] === 0 && !$opto['par_bobine']) return $non;
    if ((int)($opto['primo']['AUTRE']['vehicules'] ?? 0) > 0) return $non;
    foreach ($opto['endommages'] as $motif => $n)
        if ($n > 0 && op_motif_vers_etape((string)$motif) === 'autre') return $non;
    $comparaison = op_comparer_point($point);
    return ['ok' => !$comparaison['has_ecart'], 'comparaison' => $comparaison];
}

// ── Valide automatiquement un point 18h soumis s'il ne présente aucun écart
//    avec OptoPlate. $declencheur_id : qui a soumis le point ou lancé
//    l'import (journal d'audit) ; $origine : 'soumission' | 'import'.
//    Ne lève jamais d'exception : au moindre problème le point reste au
//    superviseur. Retourne ['valide' => bool, 'erreur' => ?string] — erreur :
//    point sans écart que l'on n'a pas pu valider (stock insuffisant…).
function pj_valider_auto(int $point_id, int $declencheur_id, string $origine): array {
    try {
        $point = db_fetch_one("SELECT * FROM op_points_journaliers WHERE id=?", [$point_id]);
        if (!$point) return ['valide' => false, 'erreur' => null];
        $e = pj_eligible_validation_auto($point);
        if (!$e['ok']) return ['valide' => false, 'erreur' => null];
        pj_enregistrer_validation($point, null, null, json_encode($e['comparaison'] + ['validation_auto' => true]));
    } catch (Throwable $ex) {
        error_log("validation automatique, point #$point_id : " . $ex->getMessage());
        return ['valide' => false, 'erreur' => $ex->getMessage()];
    }
    // Le point est validé : un incident dans les suites ne doit pas faire
    // croire le contraire.
    try {
        audit_log($declencheur_id, 'UPDATE', 'operations', $point_id,
            "Validation automatique du point journalier #$point_id ($origine) — aucun écart avec OptoPlate");
        if (!empty($point['created_by'])) {
            db_query("INSERT INTO notifications (user_id,type,titre,message,lien) VALUES (?,?,?,?,?)",
                [$point['created_by'], 'info', '✅ Point journalier validé',
                 "Votre point journalier du " . fmt_date($point['date_point'], 'd/m/Y') . " est validé automatiquement : aucun écart avec OptoPlate.",
                 '/pages/operations/point_journalier.php']);
        }
        // Comme après la validation du superviseur : comparaison du stock si
        // l'import EMUCI du jour est déjà là.
        vsm_evaluer_site((int)$point['site_id'], (string)$point['date_point'], null, 'validation_automatique_point');
    } catch (Throwable $ex) {
        error_log("suites de la validation automatique, point #$point_id : " . $ex->getMessage());
    }
    return ['valide' => true, 'erreur' => null];
}

// ── Après un import OptoPlate : points 18h en attente des jours couverts par
//    le fichier, du plus ancien au plus récent. Retourne
//    ['valides' => ['SITE (23/12/2026)', …], 'erreurs' => ['SITE (…) : …', …]].
function pj_valider_auto_import(string $du, string $au, int $user_id): array {
    $res = ['valides' => [], 'erreurs' => []];
    foreach (db_fetch_all(
        "SELECT p.id, p.date_point, s.nom AS site_nom
           FROM op_points_journaliers p JOIN sites s ON s.id = p.site_id
          WHERE p.type_point='point_18h' AND p.statut='en_attente_validation' AND p.date_point BETWEEN ? AND ?
          ORDER BY p.date_point, p.id", [$du, $au]) as $p) {
        $r = pj_valider_auto((int)$p['id'], $user_id, 'import');
        $nom = $p['site_nom'] . ' (' . fmt_date($p['date_point'], 'd/m/Y') . ')';
        if ($r['valide']) $res['valides'][] = $nom;
        elseif ($r['erreur']) $res['erreurs'][] = "$nom : {$r['erreur']}";
    }
    return $res;
}
