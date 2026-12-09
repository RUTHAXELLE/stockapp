<?php
// ============================================================
//  includes/commande_bobines.php
//  Bobines commandées depuis les Commandes générales (pages/commandes.php),
//  ligne « bobine » — fusion de « Commande bobines » (24/10/2026, option B) :
//   1. le coordinateur commande N bobines d'un TYPE, avec ses autres articles ;
//   2. le superviseur valide la ligne ;
//   3. le GSB choisit les bobines précises (en stock au dépôt de la ligne,
//      entrepôt ou magasin, entamées ou non) — la somme de leurs quantités
//      système doit égaler la quantité demandée (cmdbob_controle) ; elles
//      restent au dépôt, réservées par
//      la ligne (commande_ligne_bobines) ;
//   4. le gestionnaire stock expédie la commande (impossible avant l'étape 3) ;
//   5. à la réception, les bobines passent au site, EN STOCK — elles passent
//      ensuite en utilisation par une demande d'utilisation.
//  Tant que sql/migration_commande_ligne_bobines.sql n'est pas passée, une
//  ligne bobine garde l'ancien fonctionnement (aucune affectation).
// ============================================================
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/referentiels.php';

/** Types de ligne servis par des rouleaux précis choisis au dépôt (entrepôt ou magasin) : bobines (A-D) et vignettes (TL, WSL). */
const CMDBOB_TYPES = ['bobine', 'vignette'];
const CMDBOB_TYPES_SQL = "('bobine','vignette')";

function cmdbob_est_rouleau(?string $type_article): bool {
    return in_array($type_article, CMDBOB_TYPES, true);
}

/** Mot pour le contenu d'un rouleau : films (bobine) ou vignettes. */
function cmdbob_mot(array $l): string {
    return ($l['type_article'] ?? '') === 'vignette' ? 'vignettes' : 'films';
}

/** Une bobine compte 500 films à l'origine — certaines démarrent à 497, 498 ou 499. */
const CMDBOB_FILMS_BOBINE = 500;
const CMDBOB_MANQUE_INITIAL_MAX = 3;

function cmdbob_actif(): bool {
    static $actif = null;
    return $actif ??= db_colonne_existe('commande_ligne_bobines', 'bobine_id');
}

function cmdbob_entrepot_id(): int {
    return (int)(db_fetch_value("SELECT id FROM sites WHERE type='entrepot' LIMIT 1") ?? 0);
}

/**
 * Dépôt d'où partent les rouleaux d'une ligne (hors sortie diverse) : celui
 * choisi par le gestionnaire (entrepôt ou magasin), l'entrepôt à défaut.
 */
function cmdbob_depot_ligne(array $l): int {
    return !empty($l['depot_source_id']) ? (int)$l['depot_source_id'] : cmdbob_entrepot_id();
}

/** Condition SQL : la bobine (alias $a) est au dépôt — une bobine sans site est à l'entrepôt. */
function cmdbob_sql_au_depot(string $a, int $depot_id): string {
    return $depot_id === cmdbob_entrepot_id() ? "($a.site_id IS NULL OR $a.site_id = $depot_id)" : "$a.site_id = $depot_id";
}

/**
 * Stock de rouleaux libres du type de la ligne au dépôt, dans l'unité de la
 * ligne : nombre de rouleaux (unité BOBINE) ou films / vignettes.
 */
function cmdbob_stock_depot(array $l, int $depot_id): int {
    $code = cmdbob_type_code((int)($l['article_id'] ?? 0));
    if ($code === null || !$depot_id) return 0;
    return (int)db_fetch_value(
        "SELECT " . (cmdbob_en_bobines($l) ? "COUNT(*)" : "COALESCE(SUM(b.stock_systeme),0)") . " FROM op_bobines b
         WHERE b.type_code=? AND b.statut='en_stock' AND " . cmdbob_sql_au_depot('b', $depot_id) . " AND " . cmdbob_sql_libre('b'), [$code]);
}

/** Bobines déjà choisies pour une ligne ? (son dépôt ne change plus sans refaire le choix) */
function cmdbob_ligne_a_bobines(int $ligne_id): bool {
    return cmdbob_actif() && (bool)db_fetch_value(
        "SELECT 1 FROM commande_ligne_bobines WHERE commande_ligne_id=? AND statut='assigne' LIMIT 1", [$ligne_id]);
}

/** Code du type de bobine d'une ligne (commande_lignes.article_id = op_types_bobines.id). */
function cmdbob_type_code(int $article_id): ?string {
    $c = db_fetch_value("SELECT code FROM op_types_bobines WHERE id=?", [$article_id]);
    return $c !== null && $c !== false ? (string)$c : null;
}

/**
 * Condition SQL : la bobine (alias $a) n'est réservée par aucune commande en
 * cours — ni une ligne bobine des Commandes, ni une ancienne « Commande
 * bobines » expédiée et pas encore réceptionnée. Un rouleau déclaré non reçu
 * ('non_recu') reste bloqué tant que son écart de réception est ouvert.
 */
function cmdbob_sql_libre(string $a = 'b'): string {
    $sql = "NOT EXISTS (SELECT 1 FROM commandes_bobines_lignes cbl
                        JOIN commandes_bobines cb ON cb.id = cbl.commande_id
                        WHERE cbl.bobine_id = $a.id AND cbl.statut = 'assigne' AND cb.statut = 'expedie')";
    if (cmdbob_actif())
        $sql .= " AND NOT EXISTS (SELECT 1 FROM commande_ligne_bobines clb
                                  WHERE clb.bobine_id = $a.id AND clb.statut IN ('assigne','non_recu'))";
    return $sql;
}

/**
 * Commande qui réserve la bobine (n° de commande), ou null : choisie pour une
 * commande et pas encore reçue. Une bobine réservée ne s'utilise plus (point
 * journalier, demande d'utilisation) et ne change plus de site à la main.
 */
function cmdbob_reservee(int $bobine_id): ?string {
    if (!cmdbob_actif()) return null;
    $n = db_fetch_value(
        "SELECT c.numero_commande FROM commande_ligne_bobines clb
         JOIN commandes c ON c.id = clb.commande_id
         WHERE clb.bobine_id=? AND clb.statut IN ('assigne','non_recu') LIMIT 1", [$bobine_id]);
    return $n !== null && $n !== false ? (string)$n : null;
}

/** Bobines réservées par ligne d'une commande : [ligne_id => [['id'=>, 'numero'=>, 'stock_systeme'=>, 'qte_initiale'=>], ...]]. */
function cmdbob_par_ligne(int $cmd_id, string $statut = 'assigne'): array {
    if (!cmdbob_actif()) return [];
    $r = [];
    foreach (db_fetch_all(
        "SELECT clb.commande_ligne_id, clb.bobine_id, clb.numero_bobine, b.stock_systeme, b.qte_initiale, b.films_restants
         FROM commande_ligne_bobines clb
         LEFT JOIN op_bobines b ON b.id = clb.bobine_id
         WHERE clb.commande_id=? AND clb.statut=? ORDER BY clb.numero_bobine", [$cmd_id, $statut]) as $x) {
        $r[(int)$x['commande_ligne_id']][] = ['id' => (int)$x['bobine_id'], 'numero' => $x['numero_bobine'],
                                              'stock_systeme' => (int)$x['stock_systeme'],
                                              'films_restants' => (int)$x['films_restants'],
                                              'qte_initiale'  => (int)$x['qte_initiale']];
    }
    return $r;
}

/** La ligne est commandée en bobines (unité BOBINE) ; sinon en films (unité UNITE). */
function cmdbob_en_bobines(array $l): bool {
    return strtoupper(trim((string)($l['unite'] ?? ''))) === 'BOBINE';
}

/**
 * Contenu d'un rouleau neuf du type de la ligne (op_types_bobines.films_par_bobine) :
 * 500 films pour une bobine A-D, 2000 vignettes pour un rouleau TL/WSL.
 */
function cmdbob_films_bobine(array $l): int {
    $code = cmdbob_type_code((int)($l['article_id'] ?? 0));
    return $code !== null ? capacite_bobine($code, CMDBOB_FILMS_BOBINE) : CMDBOB_FILMS_BOBINE;
}

/** Films (ou vignettes) demandés par la ligne : N rouleaux = N × contenu du type. */
function cmdbob_films_demandes(array $l): int {
    return (int)$l['quantite'] * (cmdbob_en_bobines($l) ? cmdbob_films_bobine($l) : 1);
}

/**
 * Contrôle du choix du GSB : la somme des quantités système des bobines
 * choisies doit égaler les films demandés. Une bobine qui démarre à 497, 498
 * ou 499 compte pour une bobine de 500 : son manque d'origine est toléré.
 * $bobines : lignes avec stock_systeme et qte_initiale.
 * $inter_site : commande servie par un autre site (includes/commande_inter_site.php) —
 * il cède ce qu'il a, entamé compris (stock_systeme porte alors les films
 * restants ERP) : moins que demandé, ou tout ce qu'il faut pour couvrir la
 * demande, mais pas un rouleau inutile — sans le plus petit rouleau choisi,
 * la demande ne doit pas être déjà couverte. L'écart se justifie à l'enlèvement.
 * Renvoie null si le choix est bon, sinon le message à afficher.
 */
function cmdbob_controle(array $l, array $bobines, bool $inter_site = false): ?string {
    $cible  = cmdbob_films_demandes($l);
    $fb     = cmdbob_films_bobine($l);
    $mot    = cmdbob_mot($l);
    $somme  = 0;
    $tolere = 0;
    foreach ($bobines as $b) {
        $somme  += (int)$b['stock_systeme'];
        $tolere += min(CMDBOB_MANQUE_INITIAL_MAX, max(0, $fb - (int)$b['qte_initiale']));
    }
    if ($inter_site) {
        if ($somme <= 0) return "Choisissez au moins un rouleau.";
        $plus_petit = min(array_map(fn($b) => (int)$b['stock_systeme'], $bobines));
        if (count($bobines) > 1 && $somme - $plus_petit >= $cible)
            return "Un rouleau de trop : sans le plus petit ($plus_petit $mot), les rouleaux choisis couvrent déjà les $cible $mot demandés.";
        return null;
    }
    if ($somme > $cible)
        return "Les rouleaux choisis totalisent $somme $mot : c'est " . ($somme - $cible)
             . " de plus que les $cible $mot demandés.";
    if ($somme < $cible - $tolere)
        return "Les rouleaux choisis totalisent $somme $mot : il manque " . ($cible - $somme)
             . " $mot pour atteindre les $cible demandés.";
    return null;
}

/**
 * Quantité livrée d'une ligne bobine, dans son unité : la commande en bobines,
 * ou les films des bobines choisies. Inter-site : en bobines, le nombre de
 * rouleaux cédés ; en films, leurs films restants ERP (pas OptoTrace).
 */
function cmdbob_qte_livree(array $l, array $bobines, bool $inter_site = false): int {
    if (cmdbob_en_bobines($l)) return $inter_site ? count($bobines) : (int)$l['quantite'];
    return array_sum(array_map(fn($b) => (int)($inter_site ? ($b['films_restants'] ?? $b['stock_systeme']) : $b['stock_systeme']), $bobines));
}

/** Nombre de lignes bobine validées d'une commande pour lesquelles le GSB n'a encore rien choisi. */
function cmdbob_lignes_a_choisir(int $cmd_id): int {
    if (!cmdbob_actif()) return 0;
    return (int)db_fetch_value(
        "SELECT COUNT(*) FROM commande_lignes cl
         WHERE cl.commande_id=? AND cl.type_article IN " . CMDBOB_TYPES_SQL . " AND cl.statut_ligne='valide'
           AND cl.quantite > 0   -- ligne entièrement servie par sortie diverse : rien à choisir
           AND NOT EXISTS (SELECT 1 FROM commande_ligne_bobines clb
                           WHERE clb.commande_ligne_id = cl.id AND clb.statut = 'assigne')", [$cmd_id]);
}
