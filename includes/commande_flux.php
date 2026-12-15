<?php
// ============================================================
//  includes/commande_flux.php
//  Préparation par l'entrepôt et livraison par un livreur
//  (sql/migration_commandes_preparation_livreur.sql).
//
//  Une commande validée (en_attente_livraison) est préparée ligne par ligne :
//   - le gestionnaire de stock répartit (dépôt de chaque ligne, sortie
//     diverse) et prépare les lignes du magasin (ou sans stock suivi) ;
//   - le magasinier de l'entrepôt prépare les lignes de son entrepôt et peut
//     choisir les bobines (à défaut de magasinier actif, le gestionnaire) ;
//   - le coordinateur du site fournisseur prépare une sortie diverse acceptée.
//  Préparer = arrêter la quantité qui partira (quantite_livree, motif si elle
//  diffère) ; rien ne bouge en stock. Toutes les lignes préparées → statut
//  prete_enlevement ; le gestionnaire désigne le livreur, qui récupère
//  (débit des dépôts, statut en_cours_livraison) puis livre au site avec une
//  photo du BL signé (statut livree_site) ; le chef de site réceptionne.
// ============================================================
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/commande_bobines.php';
require_once __DIR__ . '/reception_commande.php';
require_once __DIR__ . '/commande_inter_site.php';
require_once __DIR__ . '/pmma_cartons.php';
require_once __DIR__ . '/commande_equipements.php';
require_once __DIR__ . '/notifications.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/app_parametres.php';

const CFLUX_ROLE_ENTREPOT = 'magasinier_entrepot';
const CFLUX_ROLE_LIVREUR  = 'livreur';
const CFLUX_NOTE_SERVIE   = 'Entièrement servie par sorties diverses';

/**
 * Enlèvement refusé pour une raison que seul le gestionnaire (ou le site
 * fournisseur) peut régler : stock du dépôt insuffisant, bobine déplacée.
 * Le livreur ne peut rien y faire : cf. cflux_prevenir_blocage().
 */
class CfluxEnlevementBloque extends Exception {}

/**
 * Prévient le gestionnaire de stock (et, pour une sortie diverse, le site
 * fournisseur) qu'un livreur n'a pas pu récupérer une commande. Une seule
 * notification par personne et par commande toutes les 30 min : un livreur
 * qui réessaie ne les inonde pas. Hors transaction (appelée après rollback).
 */
function cflux_prevenir_blocage(array $cmd, array $livreur, string $raison): void {
    $nom = trim(($livreur['prenom'] ?? '') . ' ' . ($livreur['nom'] ?? '')) ?: 'Le livreur';
    $titre = "⚠️ Commande {$cmd['numero_commande']} : enlèvement bloqué";
    $dest = array_map('intval', users_fonction(FONCTION_MAGASIN));
    if (!empty($cmd['site_source_id'])) $dest = array_merge($dest, cis_coordinateurs((int)$cmd['site_source_id']));
    $depuis = date('Y-m-d H:i:s', time() - 1800);
    foreach (array_unique($dest) as $uid) {
        if (db_fetch_value("SELECT COUNT(*) FROM notifications WHERE user_id=? AND titre=? AND created_at >= ?", [$uid, $titre, $depuis])) continue;
        notif_create('info', $titre,
            "$nom n'a pas pu récupérer la commande : $raison Complétez le stock, refaites le choix des bobines ou rouvrez la préparation.",
            $uid, '/pages/commandes.php');
    }
}

function cflux_actif(): bool {
    static $a = null;
    return $a ??= db_colonne_existe('commande_lignes', 'prepare_at') && db_colonne_existe('commandes', 'livreur_id');
}

/**
 * Étape livreur en service ? Réglage « commandes_livreur » (Administration →
 * Réglages). En attente (0) : la commande prête est expédiée par le
 * gestionnaire de stock, après l'accord du N+1 de l'Administration, et le
 * site la réceptionne directement (comme une commande de l'ancien circuit,
 * livreur_id NULL). Les commandes déjà confiées à un livreur restent
 * traitables : le gestionnaire expédie celles pas encore récupérées, le site
 * réceptionne celles en route.
 */
function cflux_livreur_actif(): bool {
    return cflux_actif() && app_param('commandes_livreur') !== '0';
}

/** Utilisateurs actifs d'un rôle, éventuellement rattachés à un site. */
function cflux_users_role(string $slug, ?int $site_id = null): array {
    $sql = "SELECT u.id, CONCAT(u.prenom,' ',u.nom) AS nom FROM users u JOIN roles r ON r.id=u.role_id
            WHERE r.slug=? AND u.actif=1" . ($site_id !== null ? " AND u.site_id=?" : "") . " ORDER BY u.prenom, u.nom";
    return db_fetch_all($sql, $site_id !== null ? [$slug, $site_id] : [$slug]);
}

/** L'entrepôt a-t-il un magasinier actif ? Sinon le gestionnaire prépare ses lignes. */
function cflux_entrepot_a_magasinier(int $site_id): bool {
    static $c = [];
    return $c[$site_id] ??= (bool)cflux_users_role(CFLUX_ROLE_ENTREPOT, $site_id);
}

function cflux_type_site(int $site_id): ?string {
    static $c = [];
    if (!$site_id) return null;
    return $c[$site_id] ??= (db_fetch_value("SELECT type FROM sites WHERE id=?", [$site_id]) ?: null);
}

/** Lignes qui sortent d'un stock suivi (et donc d'un dépôt) : article du catalogue, PMMA, rivets, rouleaux. */
function cflux_ligne_a_depot(array $l): bool {
    $t = $l['type_article'] ?? '';
    return cmdbob_est_rouleau($t) || in_array($t, ['pmma', 'rivet'], true) || ($t === 'article' && !empty($l['article_id']));
}

/**
 * Dépôt d'où part la ligne : le site fournisseur d'une sortie diverse ;
 * sinon le dépôt choisi par le gestionnaire (commande_lignes.depot_source_id),
 * l'entrepôt à défaut pour les rouleaux (commande validée sans répartition).
 */
function cflux_depot_ligne(array $cmd, array $l): ?int {
    if (!empty($cmd['site_source_id'])) return (int)$cmd['site_source_id'];
    if (cmdbob_est_rouleau($l['type_article'] ?? '')) return cmdbob_depot_ligne($l) ?: null;
    return !empty($l['depot_source_id']) ? (int)$l['depot_source_id'] : null;
}

/**
 * Qui prépare la ligne : 'site' (sortie diverse), 'entrepot' (entrepôt avec
 * un magasinier actif), 'magasin' (le gestionnaire de stock).
 */
function cflux_preparateur(array $cmd, array $l): string {
    if (!empty($cmd['site_source_id'])) return 'site';
    $dep = cflux_depot_ligne($cmd, $l);
    if ($dep && cflux_type_site($dep) === 'entrepot' && cflux_entrepot_a_magasinier($dep)) return 'entrepot';
    return 'magasin';
}

/**
 * L'utilisateur peut-il préparer la ligne ?
 * $ctx : ['admin' => bool, 'gestionnaire' => bool, 'magasinier' => bool,
 *         'coord' => bool, 'site_id' => int].
 */
function cflux_peut_preparer(array $cmd, array $l, array $ctx): bool {
    if (($l['statut_ligne'] ?? '') !== 'valide') return false;
    if ($ctx['admin']) return true;
    switch (cflux_preparateur($cmd, $l)) {
        case 'site':
            return $ctx['coord'] && !empty($cmd['accepte_at']) && (int)$cmd['site_source_id'] === (int)$ctx['site_id'];
        case 'entrepot':
            // Le magasinier de l'entrepôt, ou le gestionnaire de stock (qui
            // peut préparer à sa place, en renfort ou en son absence).
            return ($ctx['magasinier'] && cflux_depot_ligne($cmd, $l) === (int)$ctx['site_id']) || $ctx['gestionnaire'];
        default:
            return $ctx['gestionnaire'];
    }
}

/** La ligne est-elle prête à partir ? (préparée, rejetée, ou vidée par sortie diverse) */
function cflux_ligne_prete(array $l): bool {
    return ($l['statut_ligne'] ?? '') === 'rejete' || (int)$l['quantite'] <= 0 || !empty($l['prepare_at']);
}

/**
 * Toutes les lignes prêtes → la commande passe « Prête à enlever » et le
 * gestionnaire est prévenu. Renvoie vrai si elle vient de passer prête.
 */
function cflux_verifier_prete(int $cmd_id): bool {
    $cmd = db_fetch_one("SELECT * FROM commandes WHERE id=?", [$cmd_id]);
    if (!$cmd || $cmd['statut'] !== 'en_attente_livraison') return false;
    $lignes = db_fetch_all("SELECT * FROM commande_lignes WHERE commande_id=?", [$cmd_id]);
    if (!$lignes) return false;
    foreach ($lignes as $l) if (!cflux_ligne_prete($l)) return false;
    $maj = db_query("UPDATE commandes SET statut='prete_enlevement' WHERE id=? AND statut='en_attente_livraison'", [$cmd_id]);
    if ($maj->rowCount() !== 1) return false;
    $src = (int)($cmd['site_source_id'] ?? 0);
    $ou  = $src ? ' chez ' . (db_fetch_value("SELECT nom FROM sites WHERE id=?", [$src]) ?? 'le site fournisseur') : '';
    $livreur = cflux_livreur_actif();
    $autor   = !$livreur && cflux_autorisation_active();
    foreach (users_fonction(FONCTION_MAGASIN) as $uid)
        notif_create('info', "🚚 Commande {$cmd['numero_commande']} " . ($livreur ? 'prête à enlever' : 'prête à expédier') . $ou,
            $livreur ? "Toutes les lignes sont préparées : désignez le livreur."
                     : ($autor ? "Toutes les lignes sont préparées : expédiez-la dès que l'Administration aura autorisé l'enlèvement (vous serez prévenu)."
                               : "Toutes les lignes sont préparées : vous pouvez l'expédier."),
            (int)$uid, '/pages/commandes.php');
    // Sans livreur, l'accord est demandé dès que la commande est prête.
    if ($autor) cflux_demander_autorisation_expedition($cmd);
    return true;
}

/**
 * Répartition proposée d'une commande qui devient à préparer : rouleaux,
 * PMMA et rivets à l'entrepôt, articles au magasin (à défaut l'entrepôt).
 * Le gestionnaire la change ligne par ligne avant la préparation. Le
 * magasinier de l'entrepôt voit ainsi ses lignes tout de suite, et il est
 * prévenu.
 */
function cflux_repartition_defaut(int $cmd_id): void {
    if (!cflux_actif()) return;
    $cmd = db_fetch_one("SELECT * FROM commandes WHERE id=?", [$cmd_id]);
    if (!$cmd || !empty($cmd['site_source_id'])) return;
    $entrepot = cmdbob_entrepot_id();
    $magasin  = (int)(db_fetch_value("SELECT id FROM sites WHERE type='magasin' AND actif=1 ORDER BY id LIMIT 1") ?? 0);
    $a_prevenir = [];
    foreach (db_fetch_all("SELECT * FROM commande_lignes WHERE commande_id=? AND statut_ligne='valide' AND depot_source_id IS NULL", [$cmd_id]) as $l) {
        if (!cflux_ligne_a_depot($l)) continue;
        $dep = $l['type_article'] === 'article' ? ($magasin ?: $entrepot) : $entrepot;
        if (!$dep) continue;
        db_query("UPDATE commande_lignes SET depot_source_id=? WHERE id=?", [$dep, (int)$l['id']]);
        $l['depot_source_id'] = $dep;
        if (cflux_preparateur($cmd, $l) === 'entrepot') $a_prevenir[$dep][] = $l['libelle'];
    }
    foreach ($a_prevenir as $dep => $libs)
        foreach (cflux_users_role(CFLUX_ROLE_ENTREPOT, (int)$dep) as $u)
            notif_create('info', "📦 Commande {$cmd['numero_commande']} à préparer",
                count($libs) . " ligne(s) à préparer à l'entrepôt : " . implode(', ', $libs) . '.', (int)$u['id'], '/pages/commandes.php');
}

/**
 * Condition SQL « une ligne de la commande (alias $c) est servie par ce
 * dépôt ». Des rouleaux sans depot_source_id (commande validée avant la
 * migration, sans répartition) partent de l'entrepôt : sinon le magasinier
 * ne la voyait pas et personne d'autre ne pouvait la préparer.
 * Renvoie [sql, paramètres].
 */
function cflux_sql_concerne_entrepot(string $c, int $site_id): array {
    $sql = "EXISTS (SELECT 1 FROM commande_lignes x WHERE x.commande_id=$c.id AND (x.depot_source_id=?";
    // Rouleaux : seulement les lignes validées d'une commande validée (pas
    // celles en attente, rejetées ou annulées).
    if ($site_id && $site_id === cmdbob_entrepot_id())
        $sql .= " OR (x.depot_source_id IS NULL AND x.type_article IN " . CMDBOB_TYPES_SQL . " AND x.statut_ligne='valide' AND x.quantite > 0"
              . " AND $c.statut IN ('en_attente_livraison','prete_enlevement','en_cours_livraison','livree_site','recu','livre')"
              . (cis_actif() ? " AND $c.site_source_id IS NULL" : "") . ")";
    return [$sql . "))", [$site_id]];
}

/** La commande concerne-t-elle l'entrepôt (une ligne y est servie) ? */
function cflux_concerne_entrepot(int $cmd_id, int $site_id): bool {
    if (!$site_id) return false;
    [$w, $p] = cflux_sql_concerne_entrepot('c', $site_id);
    return (bool)db_fetch_value("SELECT COUNT(*) FROM commandes c WHERE c.id=? AND $w", array_merge([$cmd_id], $p));
}

// ── Réapprovisionnement d'un dépôt
//    Le gestionnaire de stock demande à un site de production de céder du
//    stock à l'entrepôt ou au magasin : c'est une sortie diverse sans
//    commande d'origine, destinée à un dépôt. Elle suit le circuit de la
//    sortie diverse (le site accepte et prépare, un N+1 de l'Administration
//    autorise l'enlèvement) ; un dépôt n'ayant pas de coordinateur, c'est le
//    gestionnaire de stock qui la réceptionne.

/** La commande est-elle destinée à un dépôt (entrepôt, magasin) ? */
function cflux_vers_depot(array $cmd): bool {
    return !empty($cmd['site_id']) && cis_est_depot((int)$cmd['site_id']);
}

/** Réapprovisionnement : sortie diverse vers un dépôt, sans commande d'origine. */
function cflux_est_reappro(array $cmd): bool {
    return !empty($cmd['site_source_id']) && empty($cmd['commande_origine_id']) && cflux_vers_depot($cmd);
}

/**
 * Transfert entre dépôts : commande vers un dépôt dont les lignes partent de
 * l'autre dépôt (entrepôt → magasin ou magasin → entrepôt). Elle suit le
 * circuit d'une commande servie par un dépôt : préparation au dépôt de
 * départ (magasinier de l'entrepôt, gestionnaire de stock au magasin),
 * livreur, accord du N+1 de l'Administration, réception au dépôt d'arrivée.
 * Seul le réapprovisionnement d'un dépôt crée une commande vers un dépôt
 * sans site fournisseur.
 */
function cflux_est_transfert_depots(array $cmd): bool {
    return empty($cmd['site_source_id']) && cflux_vers_depot($cmd);
}

/** Magasinier qui réceptionne au dépôt d'arrivée : celui de l'entrepôt destinataire. */
function cflux_magasinier_receptionne(array $cmd, array $user): bool {
    return ($user['role_slug'] ?? '') === CFLUX_ROLE_ENTREPOT && cflux_vers_depot($cmd)
        && (int)($user['site_id'] ?? 0) === (int)$cmd['site_id'];
}

/** Qui réceptionne (et apprend que la commande arrive) : les coordinateurs du site ; pour un dépôt, les gestionnaires de stock et le magasinier de l'entrepôt. */
function cflux_receptionnaires(array $cmd): array {
    if (!cflux_vers_depot($cmd)) return cis_coordinateurs((int)$cmd['site_id']);
    $ids = array_map('intval', users_fonction(FONCTION_MAGASIN));
    if (cflux_type_site((int)$cmd['site_id']) === 'entrepot')
        $ids = array_merge($ids, array_map('intval', array_column(cflux_users_role(CFLUX_ROLE_ENTREPOT, (int)$cmd['site_id']), 'id')));
    return array_values(array_unique($ids));
}

/** Prévient le livreur qu'une commande ne lui est plus confiée. */
function cflux_prevenir_livreur_retire(array $cmd, string $raison): void {
    if (empty($cmd['livreur_id'])) return;
    notif_create('info', "🚫 Commande {$cmd['numero_commande']} : ne la récupérez pas",
        "Elle ne vous est plus confiée ($raison). Le gestionnaire de stock vous préviendra quand elle sera de nouveau prête.",
        (int)$cmd['livreur_id'], '/pages/commandes.php');
}

// ── Autorisation d'enlèvement (sql/migration_commandes_autorisation_enlevement.sql)
//    Une commande prête, livreur désigné, n'est récupérée qu'après l'accord
//    d'un N+1 du département Administration (user_departements.is_n1,
//    Admin → Départements). Sans N+1 désigné, l'administrateur autorise :
//    sinon les commandes resteraient bloquées sans personne pour les lever.
const CFLUX_DEPT_AUTORISATION = 'ADMINISTRATION';

function cflux_autorisation_active(): bool {
    static $a = null;
    return $a ??= db_colonne_existe('commandes', 'enlevement_autorise_at');
}

/** N+1 actifs du département Administration (code comparé sans la casse :
 *  l'écran Départements enregistre les codes en minuscules). */
function cflux_n1_administration(): array {
    static $ids = null;
    return $ids ??= array_map('intval', array_column(db_fetch_all(
        "SELECT DISTINCT ud.user_id
           FROM user_departements ud
           JOIN departements d ON d.id = ud.departement_id AND d.actif = 1
           JOIN users u ON u.id = ud.user_id AND u.actif = 1
          WHERE UPPER(d.code) = ? AND ud.is_n1 = 1", [CFLUX_DEPT_AUTORISATION]), 'user_id'));
}

/** Qui autorise : les N+1 de l'Administration, à défaut les administrateurs. */
function cflux_autorisateurs(): array {
    return cflux_n1_administration() ?: array_map('intval', array_column(db_fetch_all(
        "SELECT u.id FROM users u JOIN roles r ON r.id = u.role_id
          WHERE r.slug IN ('admin','superadmin') AND u.actif = 1"), 'id'));
}

function cflux_peut_autoriser(array $user): bool {
    return cflux_autorisation_active() && in_array((int)($user['id'] ?? 0), cflux_autorisateurs(), true);
}

/** Commande prête, livreur désigné (ou étape livreur en attente), en attente de l'accord. */
function cflux_attend_autorisation(array $cmd): bool {
    return cflux_autorisation_active() && ($cmd['statut'] ?? '') === 'prete_enlevement'
        && (!empty($cmd['livreur_id']) || !cflux_livreur_actif()) && empty($cmd['enlevement_autorise_at']);
}

/** SQL : commande prête soumise à l'accord (livreur désigné, ou étape livreur en attente). */
function cflux_sql_a_autoriser(string $c = 'c'): string {
    return "$c.statut='prete_enlevement'" . (cflux_livreur_actif() ? " AND $c.livreur_id IS NOT NULL" : '');
}

/**
 * Commandes que le gestionnaire de stock peut expédier lui-même (étape
 * livreur en attente) : prêtes, et autorisées si l'étape d'accord existe.
 */
function cflux_sql_a_expedier(string $c = 'c'): string {
    return "$c.statut='prete_enlevement'" . (cflux_autorisation_active() ? " AND $c.enlevement_autorise_at IS NOT NULL" : '');
}

/** L'enlèvement peut-il avoir lieu ? (accord donné, ou étape absente de la base) */
function cflux_enlevement_autorise(array $cmd): bool {
    return !cflux_autorisation_active() || !empty($cmd['enlevement_autorise_at']);
}

/** Fragment de SET qui efface l'accord (livreur changé, préparation rouverte). */
function cflux_sql_sans_autorisation(): string {
    return cflux_autorisation_active()
        ? ', enlevement_autorise_par=NULL, enlevement_autorise_at=NULL, enlevement_refus_motif=NULL, enlevement_refuse_par=NULL, enlevement_refuse_at=NULL'
        : '';
}

/**
 * Pourquoi cet utilisateur ne peut pas autoriser l'enlèvement de cette
 * commande (null s'il le peut) : ni le livreur, ni celui qui l'a désigné —
 * l'accord est le regard d'une seconde personne.
 */
function cflux_refus_autorisateur(array $cmd, array $user): ?string {
    $uid = (int)($user['id'] ?? 0);
    if ((int)($cmd['livreur_id'] ?? 0) === $uid)
        return "Vous êtes le livreur de cette commande : un autre N+1 de l'Administration doit autoriser l'enlèvement.";
    if ((int)($cmd['enlevement_demande_par'] ?? 0) === $uid)
        return (!empty($cmd['livreur_id']) ? "Vous avez désigné le livreur de cette commande" : "Vous avez demandé l'autorisation de cette commande")
             . " : un autre N+1 de l'Administration doit autoriser l'enlèvement.";
    if ((int)($cmd['created_by'] ?? 0) === $uid && cflux_est_reappro($cmd))
        return "Vous avez demandé ce réapprovisionnement : un autre N+1 de l'Administration doit autoriser l'enlèvement.";
    return null;
}

/**
 * Étape livreur en attente : demande l'accord aux autorisateurs pour une
 * commande prête que le gestionnaire de stock expédiera (sauf à $sauf :
 * celui qui redemande l'accord). Appelée au passage à « prête », à la mise
 * en attente du livreur (commandes déjà prêtes) et après un refus corrigé.
 */
function cflux_demander_autorisation_expedition(array $cmd, array $sauf = []): void {
    $dest = db_fetch_value("SELECT nom FROM sites WHERE id=?", [$cmd['site_id']]) ?? '';
    $src  = (int)($cmd['site_source_id'] ?? 0);
    $ou   = $src ? ' (sortie diverse fournie par ' . (db_fetch_value("SELECT nom FROM sites WHERE id=?", [$src]) ?? 'un autre site') . ')' : '';
    foreach (array_diff(cflux_autorisateurs(), array_map('intval', $sauf)) as $uid)
        notif_create('info', "🔐 Commande {$cmd['numero_commande']} : enlèvement à autoriser",
            "La commande est prête à partir pour $dest$ou. Autorisez l'enlèvement (ou refusez-le) depuis la page Commandes : le gestionnaire de stock l'expédiera ensuite.",
            $uid, '/pages/commandes.php?statut=a_autoriser');
}

/** Demande l'accord aux autorisateurs (livreur tout juste désigné), sauf au
 *  livreur et à celui qui l'a désigné. */
function cflux_demander_autorisation(array $cmd, string $livreur_nom, string $dest, array $sauf = []): void {
    foreach (array_diff(cflux_autorisateurs(), array_map('intval', $sauf)) as $uid)
        notif_create('info', "🔐 Commande {$cmd['numero_commande']} : enlèvement à autoriser",
            "$livreur_nom doit récupérer la commande pour $dest. Autorisez l'enlèvement (ou refusez-le) depuis la page Commandes.",
            $uid, '/pages/commandes.php?statut=a_autoriser');
}

/**
 * Enlèvement par le livreur : la commande quitte ses dépôts. Débite chaque
 * dépôt de la quantité préparée (bloquant si insuffisant), trace les bobines,
 * ouvre le bon de distribution, passe la commande « En livraison ».
 * Transaction de l'appelant. Renvoie le message à afficher.
 */
function cflux_enlever(array $cmd, array $user, ?string $transporteur = null): string {
    $cmd_id = (int)$cmd['id'];
    $src    = (int)($cmd['site_source_id'] ?? 0);
    $src_nom = $src ? (db_fetch_value("SELECT nom FROM sites WHERE id=?", [$src]) ?? '') : '';
    $livreur = trim(($user['prenom'] ?? '') . ' ' . ($user['nom'] ?? ''));
    // Étape livreur en attente : le gestionnaire de stock expédie lui-même
    // ($transporteur : chauffeur ou transporteur indiqué, '' si aucun).
    $expedition = $transporteur !== null;
    $verbe      = $expedition ? 'Expédiée' : 'Récupérée';

    // Rien ne sort sans l'accord d'un N+1 de l'Administration — contrôlé ici,
    // au débit, et pas seulement par le bouton grisé de l'écran.
    if (!cflux_enlevement_autorise($cmd))
        throw new Exception("L'enlèvement n'est pas encore autorisé par un N+1 de l'Administration : attendez son accord.");
    // Sous condition du statut : de deux clics, un seul débite.
    $maj = db_query("UPDATE commandes SET statut='en_cours_livraison', livraison_par=?, livraison_at=NOW() WHERE id=? AND statut='prete_enlevement'"
        . (cflux_autorisation_active() ? ' AND enlevement_autorise_at IS NOT NULL' : ''),
        [$user['id'], $cmd_id]);
    if ($maj->rowCount() !== 1) throw new Exception('Cette commande vient déjà d\'être récupérée, ou n\'est plus prête.');

    $num_dist = 'DS-' . $cmd['numero_commande'];
    db_query("INSERT INTO distributions_site (numero_distribution,commande_id,site_id,date_distribution,statut,notes,created_by,expedie_at)
              VALUES (?,?,?,?,'en_cours_livraison',?,?,NOW())",
        [$num_dist, $cmd_id, $cmd['site_id'], date('Y-m-d'), "$verbe par $livreur" . ($expedition && $transporteur !== '' ? " — transporteur : $transporteur" : ''), $user['id']]);
    $dist_id = (int)db_last_id();

    $depots = [];
    $dep_rouleaux = [];   // ligne rouleau => dépôt où ses bobines doivent être
    $feb = [];   // feb_ligne_id => [parti, commandé] : une ligne partagée entre dépôts compte pour sa somme
    foreach (db_fetch_all("SELECT * FROM commande_lignes WHERE commande_id=? ORDER BY id", [$cmd_id]) as $l) {
        $q = $l['statut_ligne'] === 'rejete' ? 0 : (int)($l['quantite_livree'] ?? 0);
        if ($l['statut_ligne'] === 'rejete')
            db_query("UPDATE commande_lignes SET quantite_livree=0, motif_ecart=COALESCE(motif_ecart, ?) WHERE id=?",
                ['Ligne rejetée' . ($l['motif_rejet'] ? ' : ' . $l['motif_rejet'] : ''), (int)$l['id']]);
        if (!empty($l['feb_ligne_id']) && $l['statut_ligne'] !== 'rejete') {
            $feb[(int)$l['feb_ligne_id']][0] = ($feb[(int)$l['feb_ligne_id']][0] ?? 0) + $q;
            $feb[(int)$l['feb_ligne_id']][1] = ($feb[(int)$l['feb_ligne_id']][1] ?? 0) + (int)$l['quantite'];
        }
        if ($q <= 0) continue;
        db_query("INSERT INTO distribution_lignes (distribution_id,article_id,commande_ligne_id,libelle,quantite_envoyee,unite,statut)
                  VALUES (?,?,?,?,?,?,'en_cours_livraison')",
            [$dist_id, $l['type_article'] === 'article' ? $l['article_id'] : null, (int)$l['id'], $l['libelle'], $q, $l['unite']]);
        if (cmdbob_est_rouleau($l['type_article'])) {           // les rouleaux sont tracés plus bas
            if (!$src && ($dep = cflux_depot_ligne($cmd, $l))) { $dep_rouleaux[(int)$l['id']] = $dep; $depots[$dep] = true; }
            continue;
        }
        // Équipements numérotés scannés à la préparation : en transit.
        if (ceq_categorie_ligne($l)) { ceq_expedier($cmd, $l, $q, (int)$user['id']); continue; }
        $dep = cflux_depot_ligne($cmd, $l);
        if (!$dep || rcp_cle_stock($l) === null) continue;     // pas de stock suivi
        db_query("UPDATE commande_lignes SET depot_source_id=? WHERE id=?", [$dep, (int)$l['id']]);
        $dispo  = rcp_stock($l, $dep, true);
        $besoin = rcp_unites($l, $q);
        $dep_nom = db_fetch_value("SELECT nom FROM sites WHERE id=?", [$dep]) ?? '';
        if ($dispo !== null && $dispo < $besoin)
            throw new CfluxEnlevementBloque("Stock insuffisant pour « {$l['libelle']} » à $dep_nom : $dispo disponible(s), $besoin requis.");
        // Stock central (articles) : seulement pour un dépôt, pas pour un site.
        rcp_mouvement($l, $dep, -$q, cis_est_depot($dep));
        // Cartons de PMMA numérotés réservés à la préparation : en transit.
        pmc_expedier($cmd, $l, $dep, (int)$user['id']);
        $depots[$dep] = true;
    }

    // Une ligne issue d'une FEB suit ce qui part réellement.
    foreach ($feb as $fid => [$parti, $cmde])
        if ($parti > 0 && $parti !== $cmde) db_query("UPDATE feb_lignes SET quantite=? WHERE id=?", [$parti, $fid]);

    foreach (cmdbob_par_ligne($cmd_id) as $_lid => $_bobs) {
        $_dep = $dep_rouleaux[(int)$_lid] ?? cmdbob_entrepot_id();
        foreach ($_bobs as $_b) {
            // Choisie il y a peut-être plusieurs jours : encore là où on l'a prise ?
            if ($src && !db_fetch_value(
                    "SELECT 1 FROM op_bobines b WHERE b.id=? AND b.site_id=? AND b.statut IN ('en_stock','en_cours')
                       AND NOT EXISTS (SELECT 1 FROM op_films_utilises fu JOIN op_points_journaliers p ON p.id = fu.point_id
                                       WHERE fu.bobine_id = b.id AND p.statut <> 'valide')", [$_b['id'], $src]))
                throw new CfluxEnlevementBloque("Bobine {$_b['numero']} : plus disponible chez $src_nom (déplacée, ou saisie dans un point pas encore validé). Faites refaire le choix.");
            if (!$src && !db_fetch_value(
                    "SELECT 1 FROM op_bobines b WHERE b.id=? AND b.statut='en_stock' AND " . cmdbob_sql_au_depot('b', $_dep), [$_b['id']]))
                throw new CfluxEnlevementBloque("Bobine {$_b['numero']} : plus en stock à " . (db_fetch_value("SELECT nom FROM sites WHERE id=?", [$_dep]) ?? 'son dépôt')
                    . " (déplacée ou sortie depuis le choix). Faites refaire le choix.");
            $st = (int)db_fetch_value("SELECT stock_systeme FROM op_bobines WHERE id=?", [$_b['id']]);
            db_query("INSERT INTO mouvements_bobines (bobine_id,type,quantite,stock_avant,stock_apres,motif,created_by) VALUES (?,?,?,?,?,?,?)",
                [$_b['id'], 'transfert', 0, $st, $st,
                 "$verbe par $livreur " . ($src ? "chez $src_nom " : '') . "— commande {$cmd['numero_commande']} (en attente de réception)", $user['id']]);
            if (db_colonne_existe('commande_ligne_bobines', 'films_expedies'))
                db_query("UPDATE commande_ligne_bobines SET films_expedies=? WHERE commande_id=? AND bobine_id=? AND statut='assigne'",
                    [$src ? (int)db_fetch_value("SELECT films_restants FROM op_bobines WHERE id=?", [$_b['id']]) : $st, $cmd_id, $_b['id']]);
        }
    }
    db_query("UPDATE commandes SET depot_source_id=?, chauffeur=? WHERE id=?",
        [$src ?: (count($depots) === 1 ? array_key_first($depots) : null), $expedition ? ($transporteur !== '' ? $transporteur : null) : $livreur, $cmd_id]);

    // Sans livreur, le site fournisseur d'une sortie diverse apprend ici qui
    // vient chercher la marchandise (avec livreur, il l'apprenait à la
    // désignation et à l'accord).
    if ($expedition && $src)
        foreach (cis_coordinateurs($src) as $uid)
            notif_create('info', "🚚 Sortie diverse {$cmd['numero_commande']} : enlèvement",
                "Le chauffeur $transporteur vient récupérer la marchandise (expédition enregistrée par $livreur). Remettez-la-lui et signez le bon de livraison.",
                $uid, '/pages/commandes.php');
    // Réapprovisionnement d'un dépôt : les gestionnaires de stock le réceptionnent.
    foreach (array_diff(cflux_receptionnaires($cmd), [(int)$user['id']]) as $uid)
        notif_create('info', "🚚 Commande {$cmd['numero_commande']} en route",
            $expedition
                ? "$livreur a expédié votre commande" . ($transporteur !== '' ? " (transporteur : $transporteur)" : '') . ". Réceptionnez-la à son arrivée, avec le bon de livraison signé."
                : "$livreur a récupéré votre commande et l'achemine. Vous la réceptionnerez à son arrivée.", $uid, '/pages/commandes.php');
    audit_log($user['id'], 'UPDATE', 'commandes', $cmd_id, ($expedition ? "Commande expédiée par $livreur (étape livreur en attente)" : "Commande récupérée par le livreur $livreur")
        . " — bon $num_dist" . ($src ? " — chez $src_nom" : ''));
    if (cflux_vers_depot($cmd))
        return $expedition ? 'Commande expédiée vers le dépôt : réceptionnez-la à son arrivée, avec le bon de livraison signé.'
                           : 'Commande récupérée : vous pouvez l\'acheminer au dépôt. Le gestionnaire de stock la réceptionnera.';
    return $expedition ? 'Commande expédiée : le site est prévenu et la réceptionnera à son arrivée.'
                       : 'Commande récupérée : vous pouvez l\'acheminer. Le site est prévenu.';
}
