<?php
// ============================================================
//  includes/commande_equipements.php
//
//  Équipements numérotés (pages Équipements : informatique, opérationnel)
//  commandés par un site. Une ligne de commande « equipement_informatique »
//  ou « equipement_operationnel » désigne un TYPE d'équipement
//  (commande_lignes.article_id = nomenclatures.id) et une quantité.
//
//    Préparation : le gestionnaire de stock scanne les numéros qui partent,
//                  réservés à la ligne (equipements.commande_ligne_id).
//    Expédition  : les équipements réservés passent « en transit ».
//    Réception   : ils sont affectés au site ; ceux décochés (non arrivés)
//                  restent en transit jusqu'à la décision sur l'écart
//                  (remis en stock ou perdus).
//
//  Migration : sql/migration_commande_equipements.sql. Sans elle, ces
//  fonctions ne font rien et la commande se comporte comme avant.
// ============================================================
require_once __DIR__ . '/db.php';

const CEQ_TYPES = ['equipement_informatique' => 'informatique', 'equipement_operationnel' => 'operationnel'];

/** Migration jouée ? */
function ceq_pret(): bool {
    static $ok = null;
    return $ok ??= db_colonne_existe('equipements', 'commande_ligne_id');
}

/** Catégorie d'équipement de la ligne ('informatique', 'operationnel'), ou null. */
function ceq_categorie_ligne(array $l): ?string {
    return CEQ_TYPES[$l['type_article'] ?? ''] ?? null;
}

/**
 * Type d'équipement (nomenclatures.id) demandé par la ligne. Les lignes
 * créées avant cette évolution désignaient un équipement précis
 * (article_id = equipements.id, libellé « Type — numéro ») : on retrouve
 * alors son type.
 */
function ceq_nomenclature_ligne(array $l): ?int {
    $cat = ceq_categorie_ligne($l);
    $id  = (int)($l['article_id'] ?? 0);
    if (!$cat || !$id) return null;
    $e = db_fetch_one("SELECT e.nomenclature_id, e.numero_serie_interne FROM equipements e WHERE e.id = ?", [$id]);
    if ($e && $e['numero_serie_interne'] !== null && $e['numero_serie_interne'] !== ''
        && str_ends_with((string)$l['libelle'], ' — ' . $e['numero_serie_interne']))
        return $e['nomenclature_id'] !== null ? (int)$e['nomenclature_id'] : null;
    return db_fetch_value("SELECT id FROM nomenclatures WHERE id = ?", [$id]) !== null ? $id : null;
}

/**
 * Condition SQL « équipement libre » (alias $e) : en stock, actif, et pas
 * réservé par une ligne préparée d'une commande qui n'est pas encore partie.
 */
function ceq_sql_libre(string $e = 'e'): string {
    return "$e.statut_stock = 'en_stock' AND $e.actif = 1 AND NOT EXISTS (
              SELECT 1 FROM commande_lignes rl JOIN commandes rc ON rc.id = rl.commande_id
               WHERE rl.id = $e.commande_ligne_id AND rl.prepare_at IS NOT NULL
                 AND rc.statut IN ('en_attente_livraison','prete_enlevement'))";
}

/**
 * Condition SQL « au stock central » (alias $e) : sans site, ou dans un
 * dépôt (entrepôt, magasin). Un équipement « en stock » sur un site est le
 * stock de ce site : il ne part pas avec une commande.
 */
function ceq_sql_central(string $e = 'e'): string {
    return "($e.site_id IS NULL OR $e.site_id IN (SELECT id FROM sites WHERE type IN ('entrepot','magasin')))";
}

/** Normalise un numéro scanné (casse, espaces, tirets typographiques). */
function ceq_normaliser(string $n): string {
    return strtoupper(str_replace(["\u{2010}", "\u{2011}", "\u{2013}", "\u{2014}", '_'], '-', preg_replace('/\s+/', '', $n)));
}

/**
 * Types d'équipement de la catégorie qui ont du stock libre, pour le
 * formulaire de commande : [['id', 'libelle', 'stock_global'], ...].
 */
function ceq_types_en_stock(string $categorie): array {
    if (!ceq_pret()) return [];
    return db_fetch_all(
        "SELECT n.id, n.libelle, COUNT(*) AS stock_global
           FROM equipements e JOIN nomenclatures n ON n.id = e.nomenclature_id
          WHERE e.categorie = ? AND " . ceq_sql_libre('e') . " AND " . ceq_sql_central('e') . "
          GROUP BY n.id, n.libelle ORDER BY n.libelle", [$categorie]);
}

/** Équipements libres du type (et ceux déjà réservés par la ligne) : [id, numero, origine]. */
function ceq_disponibles(int $nomenclature_id, string $categorie, int $ligne_id = 0): array {
    if (!ceq_pret()) return [];
    return db_fetch_all(
        "SELECT e.id, e.numero_serie_interne AS numero, e.numero_serie_origine AS origine
           FROM equipements e
          WHERE e.nomenclature_id = ? AND e.categorie = ? AND e.statut_stock = 'en_stock' AND e.actif = 1
            AND " . ceq_sql_central('e') . " AND ((" . ceq_sql_libre('e') . ") OR e.commande_ligne_id = ?)
          ORDER BY e.numero_serie_interne", [$nomenclature_id, $categorie, $ligne_id]);
}

/** Numéros réservés par la ligne (préparée, pas encore partie). */
function ceq_reserves_ligne(int $ligne_id): array {
    if (!ceq_pret()) return [];
    return array_column(db_fetch_all(
        "SELECT e.numero_serie_interne FROM equipements e
          WHERE e.commande_ligne_id = ? AND e.statut_stock = 'en_stock' AND NOT (" . ceq_sql_libre('e') . ")
          ORDER BY e.numero_serie_interne", [$ligne_id]), 'numero_serie_interne');
}

/** Équipements d'une commande, par ligne, avec leur état (affichage, bon de livraison). */
function ceq_par_commande(int $cmd_id): array {
    if (!ceq_pret()) return [];
    $out = [];
    foreach (db_fetch_all(
        "SELECT e.commande_ligne_id, e.numero_serie_interne AS numero, e.statut_stock
           FROM equipements e JOIN commande_lignes cl ON cl.id = e.commande_ligne_id JOIN commandes c ON c.id = cl.commande_id
          WHERE cl.commande_id = ? AND (cl.prepare_at IS NOT NULL OR c.statut NOT IN ('en_attente_livraison','prete_enlevement'))
          ORDER BY e.numero_serie_interne", [$cmd_id]) as $r)
        $out[(int)$r['commande_ligne_id']][] = $r;
    return $out;
}

/**
 * Préparation (transaction de l'appelant) : les numéros scannés sont
 * réservés à la ligne ; il en faut autant que la quantité préparée.
 */
function ceq_preparer_ligne(array $l, array $numeros, int $q): void {
    if (!ceq_pret() || !($cat = ceq_categorie_ligne($l))) return;
    $nom = ceq_nomenclature_ligne($l);
    if (!$nom) throw new Exception("« {$l['libelle']} » : type d'équipement introuvable.");
    $numeros = array_values(array_filter(array_map(fn($n) => ceq_normaliser((string)$n), $numeros), fn($n) => $n !== ''));
    if (count(array_unique($numeros)) !== count($numeros))
        throw new Exception("« {$l['libelle']} » : un même équipement est scanné deux fois.");
    if (count($numeros) !== $q)
        throw new Exception("« {$l['libelle']} » : scannez les équipements qui partent (" . count($numeros) . " scanné(s) pour $q préparé(s)).");
    $lid = (int)$l['id'];
    // La préparation refaite repart de zéro.
    db_query("UPDATE equipements SET commande_ligne_id = NULL WHERE commande_ligne_id = ? AND statut_stock = 'en_stock'", [$lid]);
    foreach ($numeros as $num) {
        // MySQL : la colonne est en utf8mb4_unicode_ci (insensible à la casse) ;
        // sans UPPER() l'index unique sert, et FOR UPDATE ne verrouille que
        // cette ligne au lieu de toute la table.
        $e = db_fetch_one("SELECT e.*, n.libelle AS type_lib FROM equipements e LEFT JOIN nomenclatures n ON n.id = e.nomenclature_id
                            WHERE e.numero_serie_interne = ? FOR UPDATE OF e", [$num]);
        if (!$e) throw new Exception("Équipement $num inconnu.");
        if ((int)$e['nomenclature_id'] !== $nom || $e['categorie'] !== $cat)
            throw new Exception("Équipement $num : c'est un(e) « " . ($e['type_lib'] ?? '?') . " », la ligne demande « {$l['libelle']} ».");
        if ($e['statut_stock'] !== 'en_stock' || (int)$e['actif'] !== 1)
            throw new Exception("Équipement $num : il n'est pas en stock, il ne peut pas partir.");
        if (!db_fetch_value("SELECT 1 FROM equipements e WHERE e.id = ? AND " . ceq_sql_central('e'), [(int)$e['id']]))
            throw new Exception("Équipement $num : il est en stock sur un site, pas au stock central.");
        $pris = db_fetch_value("SELECT rc.numero_commande FROM equipements e
                                  JOIN commande_lignes rl ON rl.id = e.commande_ligne_id JOIN commandes rc ON rc.id = rl.commande_id
                                 WHERE e.id = ? AND NOT (" . ceq_sql_libre('e') . ")", [(int)$e['id']]);
        if ($pris) throw new Exception("Équipement $num : déjà réservé pour la commande $pris.");
        db_query("UPDATE equipements SET commande_ligne_id = ? WHERE id = ?", [$lid, (int)$e['id']]);
    }
}

/** Mouvement d'équipement (table mouvements_equipements). */
function ceq_mvt(int $equip_id, string $type, ?int $source, ?int $dest, string $notes, int $user_id): void {
    db_query("INSERT INTO mouvements_equipements (equipement_id, type, site_source_id, site_dest_id, notes, created_by)
              VALUES (?,?,?,?,?,?)", [$equip_id, $type, $source, $dest, mb_substr($notes, 0, 500), $user_id]);
}

/**
 * Expédition (transaction de l'appelant, commande qui vient de partir) :
 * les équipements réservés passent en transit vers le site.
 */
function ceq_expedier(array $cmd, array $l, int $q, int $user_id): void {
    if (!ceq_pret() || !ceq_categorie_ligne($l) || $q <= 0) return;
    $dest = db_fetch_value("SELECT nom FROM sites WHERE id=?", [(int)$cmd['site_id']]) ?? 'le site';
    $eqs = db_fetch_all("SELECT e.id, e.site_id FROM equipements e JOIN commande_lignes cl ON cl.id = e.commande_ligne_id
                          WHERE e.commande_ligne_id = ? AND e.statut_stock = 'en_stock' AND e.actif = 1 AND cl.prepare_at IS NOT NULL
                          ORDER BY e.numero_serie_interne FOR UPDATE OF e", [(int)$l['id']]);
    if (count($eqs) < $q) {
        $msg = "« {$l['libelle']} » : " . count($eqs) . " équipement(s) réservé(s) encore en stock pour $q préparé(s)"
             . " (un équipement a été affecté ailleurs entre-temps). Faites refaire la préparation.";
        throw class_exists('CfluxEnlevementBloque') ? new CfluxEnlevementBloque($msg) : new Exception($msg);
    }
    foreach ($eqs as $e) {
        db_query("UPDATE equipements SET statut_stock = 'en_transit' WHERE id = ?", [(int)$e['id']]);
        ceq_mvt((int)$e['id'], 'transfert', $e['site_id'] !== null ? (int)$e['site_id'] : null, (int)$cmd['site_id'],
            "Parti vers $dest — commande {$cmd['numero_commande']}", $user_id);
    }
}

/** Équipements en transit d'une ligne, pour la réception : [id, numero, quantite=1]. */
function ceq_en_transit_ligne(int $ligne_id): array {
    if (!ceq_pret()) return [];
    return db_fetch_all("SELECT id, numero_serie_interne AS numero, 1 AS quantite FROM equipements
                          WHERE commande_ligne_id = ? AND statut_stock = 'en_transit' ORDER BY numero_serie_interne", [$ligne_id]);
}

/**
 * Réception (transaction de l'appelant) : les équipements en transit de la
 * commande sont affectés au site, sauf ceux décochés
 * ($plan[ligne]['cartons_manquants'] : ids), qui restent en transit
 * jusqu'à la décision sur l'écart. Renvoie le nombre d'équipements affectés.
 */
function ceq_receptionner(array $cmd, array $plan): int {
    if (!ceq_pret()) return 0;
    $site = (int)$cmd['site_id'];
    $n = 0;
    foreach (db_fetch_all(
        "SELECT e.id, e.commande_ligne_id FROM equipements e JOIN commande_lignes cl ON cl.id = e.commande_ligne_id
          WHERE cl.commande_id = ? AND e.statut_stock = 'en_transit'", [(int)$cmd['id']]) as $e) {
        if (in_array((int)$e['id'], array_map('intval', $plan[(int)$e['commande_ligne_id']]['cartons_manquants'] ?? []), true)) continue;
        // Le transfert vers le site est déjà au journal (expédition).
        db_query("UPDATE equipements SET statut_stock = 'affecte', site_id = ?, utilisateur_id = NULL WHERE id = ?", [$site, (int)$e['id']]);
        $n++;
    }
    return $n;
}

/**
 * Écart de réception tranché : les équipements non reçus de la ligne
 * reviennent en stock (remis en stock) ou sont perdus (perte, renvoi).
 */
function ceq_ecart_traite(array $e, string $decision, int $user_id, string $cmd_numero): void {
    if (!ceq_pret() || !empty($e['bobine_id'])) return;
    foreach (db_fetch_all("SELECT id, site_id FROM equipements WHERE commande_ligne_id = ? AND statut_stock = 'en_transit'",
                          [(int)$e['commande_ligne_id']]) as $q) {
        if ($decision === 'restitue') {
            db_query("UPDATE equipements SET statut_stock = 'en_stock', commande_ligne_id = NULL WHERE id = ?", [(int)$q['id']]);
            ceq_mvt((int)$q['id'], 'entree', null, $q['site_id'] !== null ? (int)$q['site_id'] : null,
                "Non reçu (commande $cmd_numero) : remis en stock", $user_id);
        } else {
            db_query("UPDATE equipements SET statut_stock = 'perdu' WHERE id = ?", [(int)$q['id']]);
            ceq_mvt((int)$q['id'], 'sortie', null, null,
                "Non reçu (commande $cmd_numero) : " . ($decision === 'renvoye' ? 'quantité renvoyée' : 'perte'), $user_id);
        }
    }
}
