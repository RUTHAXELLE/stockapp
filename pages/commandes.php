<?php
// ============================================================
//  pages/commandes.php — Module Commandes unifié v3
//  Workflow 5 étapes :
//  1. Coordinateur crée           → en_attente
//  2. Superviseur Op valide/rejette → en_attente_livraison | rejete
//  3. Gestionnaire prépare, expédie → en_cours_livraison
//  4. Coordinateur réceptionne    → recu
//  ⚠️ Coordinateur ne voit PAS les prix
// ============================================================
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/notifications.php';
// Débit du stock article : dépôt (entrepôt/magasin) choisi ligne par ligne à l'expédition.
require_once __DIR__ . '/../includes/achats.php';
require_once __DIR__ . '/../includes/referentiels.php';
// Lignes « bobine » : choix des bobines par le GSB, affectation à la réception.
require_once __DIR__ . '/../includes/commande_bobines.php';
require_once __DIR__ . '/../includes/reception_commande.php';
require_once __DIR__ . '/../includes/articles_equipements.php';
require_once __DIR__ . '/../includes/commande_equipements.php';
// Bon de livraison joint par le coordinateur à la réception, archivé en base.
require_once __DIR__ . '/../includes/upload.php';
require_once __DIR__ . '/../includes/commande_bl.php';
// Commandes inter-sites : un site commande à un autre site de production.
require_once __DIR__ . '/../includes/commande_inter_site.php';
// Préparation par l'entrepôt, livraison par un livreur.
require_once __DIR__ . '/../includes/commande_flux.php';

require_auth();

$user      = current_user();
$role_slug = $user['role_slug'] ?? '';
$page_title  = 'Commandes';
$active_page = 'commandes';

$is_coord      = $role_slug === 'coordinateur_site';
$is_superviseur = in_array($role_slug, ['superviseur_operation','admin','superadmin']);
// Magasin : option « Magasin » de la matrice (onglet Achats), cf. droit_fonction().
$is_gestionnaire = droit_fonction(FONCTION_MAGASIN, $user);
// GSB : choisit les bobines des lignes « bobine » avant l'expédition.
$is_gsb        = in_array($role_slug, ['gestionnaire_stock_bobines','admin','superadmin']);
// Le choix des bobines (affectation à la commande) est ouvert au GSB et au
// gestionnaire de stock (option Magasin) : l'un ou l'autre peut le faire.
$peut_choisir_bob = $is_gsb || $is_gestionnaire;
// Commandes inter-sites disponibles (sql/migration_commandes_inter_site.sql).
$cis_ok = cis_actif();
// Préparation / livreur (sql/migration_commandes_preparation_livreur.sql).
$flux_ok       = cflux_actif();
$is_magasinier = $role_slug === CFLUX_ROLE_ENTREPOT;   // prépare les lignes de son entrepôt (users.site_id)
$is_livreur    = $role_slug === CFLUX_ROLE_LIVREUR;    // récupère et livre les commandes qu'on lui confie
// Étape livreur en service (Administration → Réglages) ; en attente, le
// gestionnaire de stock expédie la commande prête et le site la réceptionne.
$livreur_ok    = $flux_ok && cflux_livreur_actif();
$est_admin     = in_array($role_slug, ['admin', 'superadmin'], true);
// N+1 de l'Administration : autorise l'enlèvement d'une commande prête
// (sql/migration_commandes_autorisation_enlevement.sql).
$autor_actif   = $flux_ok && cflux_autorisation_active();
$autor_ok      = $autor_actif && cflux_peut_autoriser($user);
$ctx_prep      = ['admin' => $est_admin, 'gestionnaire' => $is_gestionnaire, 'magasinier' => $is_magasinier,
                  'coord' => $is_coord, 'site_id' => (int)($user['site_id'] ?? 0)];
// Prix : ni le coordinateur, ni le magasinier d'entrepôt, ni le livreur
// (ils préparent ou transportent, la valeur ne leur sert pas).
$voir_prix     = !$is_coord && !$is_magasinier && !$is_livreur;

$site_force    = ($is_coord && $user['site_id']) ? (int)$user['site_id'] : 0;
// Le magasin (option de la matrice) ouvre la page même sans commandes.can_read.
// Le N+1 de l'Administration l'ouvre aussi, pour autoriser les enlèvements.
if (!$is_gestionnaire && !$autor_ok) require_permission('commandes', 'can_read');
// N+1 sans le droit du module : seulement les commandes à autoriser, et
// celles dont il a autorisé ou refusé l'enlèvement.
$autor_seul    = $autor_ok && !$is_gestionnaire && !can('commandes', 'can_read');
$can_create    = can('commandes', 'can_create');
$sites_list    = db_fetch_all("SELECT id,nom FROM sites WHERE actif=1 ORDER BY nom");
// Dépôts depuis lesquels le gestionnaire expédie (entrepôt, magasin) —
// choisis LIGNE PAR LIGNE à l'émission de la livraison, cf. action
// 'emettre_livraison' : chaque quantité est débitée du dépôt d'où elle sort.
$depots_list   = db_fetch_all("SELECT id,nom,type FROM sites WHERE type IN ('entrepot','magasin') AND actif=1 ORDER BY type, nom");
// Réapprovisionnement d'un dépôt par un site (sortie diverse sans commande d'origine).
$peut_reappro  = $cis_ok && ($is_gestionnaire || $est_admin) && $depots_list;
// Types de ligne débités d'un dépôt choisi à l'expédition.
const CMD_TYPES_DEPOT = ['article', 'pmma', 'rivet'];
// Types de ligne acceptés à la création (ceux du formulaire, « autre » =
// saisie libre). Un type inconnu échappait
// à toutes les règles de stock (rcp_cle_stock() renvoie null) sans erreur.
const CMD_TYPES_LIGNE = ['article', 'autre', 'bobine', 'vignette', 'pmma', 'rivet',
                         'equipement_informatique', 'equipement_operationnel'];
// Décisions du superviseur sur une ligne.
const CMD_DECISIONS_LIGNE = ['valide', 'rejete', 'modification_demandee'];

// Commande lisible par l'utilisateur : le coordinateur, son site seulement —
// celui qui reçoit, ou celui qui fournit une commande inter-site.
function cmd_visible(?array $cmd, int $site_force): bool {
    global $is_magasinier, $is_livreur, $autor_seul, $user;
    if (!$cmd) return false;
    if ($autor_seul)
        return (($cmd['statut'] ?? '') === 'prete_enlevement' && (!empty($cmd['livreur_id']) || !cflux_livreur_actif()))
            || in_array((int)$user['id'], [(int)($cmd['enlevement_autorise_par'] ?? 0), (int)($cmd['enlevement_refuse_par'] ?? 0)], true);
    // Livreur : les commandes qu'on lui confie ; magasinier : celles dont une
    // ligne est servie par son entrepôt.
    if ($is_livreur)    return (int)($cmd['livreur_id'] ?? 0) === (int)$user['id'];
    // Il voit aussi ce qui arrive à son entrepôt (transfert depuis le magasin) : il le réceptionne.
    if ($is_magasinier) return isset($cmd['id']) && (cflux_concerne_entrepot((int)$cmd['id'], (int)($user['site_id'] ?? 0))
                                                     || cflux_magasinier_receptionne($cmd, $user));
    return !$site_force || (int)$cmd['site_id'] === $site_force
                        || (int)($cmd['site_source_id'] ?? 0) === $site_force;
}

// Magasinier de l'entrepôt face à une ligne rouleau qui part d'un autre dépôt
// (le magasin) : ce n'est pas à lui d'en choisir les bobines.
function cmd_magasinier_hors_depot(array $cmd, array $l): bool {
    global $is_magasinier, $user;
    return $is_magasinier && empty($cmd['site_source_id']) && cmdbob_depot_ligne($l) !== (int)($user['site_id'] ?? 0);
}

// Qui choisit les bobines d'une commande : pour une commande inter-site, le
// coordinateur du site fournisseur ou le GSB ; sinon le GSB ou le magasin.
function cmd_peut_choisir_bob(array $cmd): bool {
    global $is_gsb, $is_coord, $site_force, $peut_choisir_bob, $is_magasinier, $user;
    // Le magasinier de l'entrepôt choisit aussi les bobines des lignes qui
    // en partent (contrôlé ligne par ligne : cmd_magasinier_hors_depot).
    if ($is_magasinier && empty($cmd['site_source_id']))
        return (int)($user['site_id'] ?? 0) === cmdbob_entrepot_id();
    if (!empty($cmd['site_source_id']))
        // Sortie diverse : rien ne se prépare avant l'acceptation du site.
        return !empty($cmd['accepte_at'])
            && ($is_gsb || ($is_coord && $site_force === (int)$cmd['site_source_id']));
    return $peut_choisir_bob;
}

// ============================================================
//  AJAX
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && is_ajax()) {
    header('Content-Type: application/json');
    $action = $_POST['action'] ?? '';
    // N+1 sans le droit du module : il consulte et autorise, rien d'autre.
    if ($autor_seul && !in_array($action, ['autoriser_enlevement', 'refuser_enlevement', 'get_detail', 'get_lignes'], true))
        json_response(false, 'Accès refusé.');

    // ── 1. Créer commande (coordinateur ou autre profil autorisé)
    if ($action === 'creer_commande') {
        if (!$can_create) json_response(false,'Accès refusé.');
        $site_id    = $site_force ?: (int)($_POST['site_id'] ?? 0);
        $notes      = trim($_POST['notes'] ?? '');
        $lignes_raw = $_POST['lignes'] ?? '[]';
        $lignes     = json_decode($lignes_raw, true);
        if (!$site_id)     json_response(false,'Site obligatoire.');
        if (empty($lignes) || !is_array($lignes)) json_response(false,'Ajoutez au moins un article.');
        if (mb_strlen($notes) > 2000) json_response(false, 'Notes trop longues (2000 caractères max).');
        // Unité : celles du formulaire (UNITE, CARTON, BOBINE, BOITE) ; « unité »
        // des anciennes fiches article vaut UNITE. Libellé borné à la colonne.
        // Sans ce contrôle, n'importe quel texte envoyé était enregistré puis
        // réaffiché (revue de sécurité du 30/11/2026).
        foreach ($lignes as &$_lc) {
            if (!is_array($_lc)) json_response(false, 'Ligne de commande invalide.');
            $_un = strtoupper(strtr(trim((string)($_lc['unite'] ?? '')), ['é'=>'e','É'=>'E','î'=>'i','Î'=>'I']));
            if ($_un === '') $_un = 'UNITE';
            if (!in_array($_un, ['UNITE','CARTON','BOBINE','BOITE'], true))
                json_response(false, 'Unité invalide : UNITE, CARTON, BOBINE ou BOITE.');
            $_lc['unite']   = $_un;
            $_lc['libelle'] = trim((string)($_lc['libelle'] ?? ''));
            if ($_lc['libelle'] === '') json_response(false, 'Désignation manquante sur une ligne.');
            if (mb_strlen($_lc['libelle']) > 200) json_response(false, 'Désignation trop longue (200 caractères max).');
        }
        unset($_lc);
        foreach ($lignes as $l) {
            $lib = trim((string)($l['libelle'] ?? '')) ?: 'une ligne';
            if (!in_array($l['type'] ?? 'article', CMD_TYPES_LIGNE, true))
                json_response(false, "Type d'article inconnu pour « $lib ».");
            if (!is_numeric($l['quantite'] ?? null) || (int)$l['quantite'] < 1)
                json_response(false, "Quantité invalide pour « $lib » : au moins 1.");
            if ($voir_prix && (int)($l['prix_unitaire'] ?? 0) < 0)
                json_response(false, "Prix invalide pour « $lib ».");
        }

        // Une seule commande en attente de validation à la fois, par site : sans
        // ce garde-fou un chef de site pouvait empiler les commandes non validées
        // et le superviseur recevait plusieurs demandes concurrentes pour le même
        // besoin. Les admins gardent la main en cas d'urgence.
        // AND feb_id IS NULL : la règle vise la saisie manuelle, pas le flux
        // automatique de bascule FEB → commande (ach_basculer_vers_commande) —
        // sans cette exemption, une commande issue d'une FEB reste en attente
        // et bloque tout tiers qui veut ensuite créer sa propre commande
        // manuelle sur le même site.
        db_begin();
        try {
            // Contrôlé sous verrou du site : hors transaction, un double clic
            // créait deux commandes en attente pour le même site.
            db_query("SELECT id FROM sites WHERE id=? FOR UPDATE", [$site_id]);
            if (!in_array($user['role_slug'] ?? '', ['admin','superadmin'], true)) {
                $en_cours = db_fetch_one(
                    "SELECT numero_commande FROM commandes
                      WHERE site_id=? AND statut='en_attente' AND feb_id IS NULL ORDER BY id DESC LIMIT 1",
                    [$site_id]
                );
                if ($en_cours) {
                    throw new Exception(
                        "La commande {$en_cours['numero_commande']} de ce site attend encore sa validation. "
                      . "Elle doit être validée ou rejetée avant d'en créer une nouvelle.");
                }
            }
            $num = ach_numero_commande();
            db_query(
                "INSERT INTO commandes (numero_commande,site_id,statut,notes,created_by) VALUES (?,?,'en_attente',?,?)",
                [$num,$site_id,$notes,$user['id']]
            );
            $cmd_id = (int)db_last_id();
            foreach ($lignes as $l) {
                $raw_id = $l['article_id'] ?? null;
                $art_id = ($raw_id !== null && is_numeric($raw_id)) ? (int)$raw_id : null;
                db_query(
                    "INSERT INTO commande_lignes
                     (commande_id,type_article,article_id,libelle,quantite,unite,prix_unitaire,statut_ligne)
                     VALUES (?,?,?,?,?,?,?,'en_attente')",
                    [$cmd_id, $l['type']??'article', $art_id,
                     $l['libelle']??'', (int)$l['quantite'], $l['unite']??'unité',
                     $voir_prix ? (int)($l['prix_unitaire']??0) : 0]
                );
            }
            // Notifier superviseurs opération
            $targets = db_fetch_all(
                "SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id
                 WHERE r.slug IN ('superviseur_operation','admin','superadmin') AND u.actif=1"
            );
            $site_nom = db_fetch_value("SELECT nom FROM sites WHERE id=?",[$site_id]);
            foreach ($targets as $t) {
                db_query("INSERT INTO notifications (user_id,type,titre,message,lien) VALUES (?,?,?,?,?)",
                    [$t['id'],'info',"📦 Commande $num à valider",
                     "{$user['prenom']} {$user['nom']} (Site: $site_nom) — ".count($lignes)." article(s) — En attente de votre validation.",
                     '/pages/commandes.php']);
            }
            audit_log($user['id'],'CREATE','commandes',$cmd_id,"Commande $num créée — ".count($lignes)." ligne(s)");
            db_commit();
            json_response(true,'Commande envoyée. En attente de validation superviseur.',['id'=>$cmd_id,'numero'=>$num]);
        } catch(Exception $e){ db_rollback(); json_response(false,$e->getMessage()); }
    }

    // ── 2. Valider commande (superviseur opération)
    if ($action === 'valider_commande') {
        if (!$is_superviseur) json_response(false,'Accès refusé — Superviseur Opération requis.');
        $cmd_id      = (int)($_POST['cmd_id'] ?? 0);
        $lignes_raw  = $_POST['lignes'] ?? '[]';
        $lignes_val  = json_decode($lignes_raw, true);

        $cmd = db_fetch_one("SELECT * FROM commandes WHERE id=? AND statut='en_attente'", [$cmd_id]);
        if (!$cmd) json_response(false,'Commande introuvable ou déjà traitée.');
        if (!is_array($lignes_val)) json_response(false, 'Données invalides.');

        // Une décision connue pour CHAQUE ligne de la commande : une valeur
        // libre était enregistrée telle quelle, et une ligne oubliée restait
        // « en attente » puis partait à l'expédition comme validée.
        $decisions = [];
        foreach ($lignes_val as $l) {
            if (!in_array($l['statut_ligne'] ?? '', CMD_DECISIONS_LIGNE, true))
                json_response(false, "Décision inconnue pour « " . ($l['libelle'] ?? 'une ligne') . " ».");
            $decisions[(int)($l['ligne_id'] ?? 0)] = true;
        }
        foreach (db_fetch_all("SELECT id, libelle FROM commande_lignes WHERE commande_id=?", [$cmd_id]) as $_ld)
            if (!isset($decisions[(int)$_ld['id']]))
                json_response(false, "Aucune décision pour « {$_ld['libelle']} » : rechargez la page et recommencez.");

        // Vérifier qu'au moins une ligne reçoit une vraie décision (validée
        // ou renvoyée pour correction — un rejet seul reste possible mais ne
        // suffit pas à faire avancer la commande).
        $nb_valides = count(array_filter($lignes_val, fn($l) => ($l['statut_ligne']??'') === 'valide'));
        $nb_modif   = count(array_filter($lignes_val, fn($l) => ($l['statut_ligne']??'') === 'modification_demandee'));
        if ($nb_valides + $nb_modif === 0) json_response(false,'Validez au moins une ligne, ou demandez une modification.');

        db_begin();
        try {
            // Le statut est repris dans le verrou : la commande a pu être
            // annulée ou validée par un autre entre la lecture et ici.
            if (!db_fetch_value("SELECT id FROM commandes WHERE id=? AND statut='en_attente' FOR UPDATE", [$cmd_id]))
                throw new Exception('Commande introuvable ou déjà traitée.');
            foreach ($lignes_val as $l) {
                $sl     = $l['statut_ligne'];
                $motif  = trim($l['motif_rejet'] ?? '');
                if ($sl === 'rejete' && !$motif) throw new Exception("Motif de rejet obligatoire pour la ligne \"{$l['libelle']}\".");
                if ($sl === 'modification_demandee' && !$motif) throw new Exception("Précisez ce qui doit être corrigé pour la ligne \"{$l['libelle']}\".");
                db_query(
                    "UPDATE commande_lignes SET statut_ligne=?, motif_rejet=?, motif_modification=? WHERE id=? AND commande_id=?",
                    [$sl, $sl === 'rejete' ? ($motif ?: null) : null, $sl === 'modification_demandee' ? ($motif ?: null) : null,
                     (int)$l['ligne_id'], $cmd_id]
                );
            }

            // Une seule ligne à corriger suffit à bloquer toute la commande
            // — elle reste un seul et même bon, pas question de le scinder en
            // « ce qui avance » / « ce qui attend » : plus simple à suivre
            // pour le coordinateur comme pour le superviseur.
            if ($nb_modif > 0) {
                db_query("UPDATE commandes SET statut='modification_demandee' WHERE id=?", [$cmd_id]);
                $coords = db_fetch_all(
                    "SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id
                     WHERE r.slug='coordinateur_site' AND u.site_id=? AND u.actif=1",
                    [$cmd['site_id']]
                );
                foreach ($coords as $c) {
                    db_query("INSERT INTO notifications (user_id,type,titre,message,lien) VALUES (?,?,?,?,?)",
                        [$c['id'],'info',"✏️ Commande {$cmd['numero_commande']} à corriger",
                         "Le superviseur demande une correction sur $nb_modif ligne(s) — vérifiez et renvoyez la commande.",
                         '/pages/commandes.php']);
                }
                audit_log($user['id'],'UPDATE','commandes',$cmd_id,"Modification demandée par superviseur — $nb_modif ligne(s) à corriger");
                db_commit();
                json_response(true, "Modification demandée sur $nb_modif ligne(s) — le coordinateur va être notifié.");
            }

            db_query(
                "UPDATE commandes SET statut='en_attente_livraison',valide_par=?,valide_at=NOW() WHERE id=?",
                [$user['id'],$cmd_id]
            );
            // Notifier coordinateur + gestionnaire stock
            $coords = db_fetch_all(
                "SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id
                 WHERE r.slug='coordinateur_site' AND u.site_id=? AND u.actif=1",
                [$cmd['site_id']]
            );
            foreach ($coords as $c) {
                db_query("INSERT INTO notifications (user_id,type,titre,message,lien) VALUES (?,?,?,?,?)",
                    [$c['id'],'info',"✅ Commande {$cmd['numero_commande']} validée",
                     "Votre commande a été validée par le superviseur et est en cours de préparation.",
                     '/pages/commandes.php']);
            }
            if ($flux_ok) cflux_repartition_defaut($cmd_id);
            // (Une sortie diverse naît validée : elle ne passe jamais ici.)
            $gests = array_map(fn($id) => ['id' => $id], users_fonction(FONCTION_MAGASIN));
            $_bob_a_choisir = cmdbob_actif() && cmdbob_lignes_a_choisir($cmd_id) > 0;
            foreach ($gests as $g) {
                db_query("INSERT INTO notifications (user_id,type,titre,message,lien) VALUES (?,?,?,?,?)",
                    [$g['id'],'info',"📦 Commande {$cmd['numero_commande']} à préparer",
                     ($flux_ok ? "Commande validée : répartissez et préparez les lignes." : "Commande validée — prête pour préparation et expédition.")
                       . ($_bob_a_choisir ? " Bobines à choisir (par vous ou le GSB)." : ""),
                     '/pages/commandes.php']);
            }
            if (cmdbob_lignes_a_choisir($cmd_id) > 0) {
                foreach (db_fetch_all(
                    "SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id
                     WHERE r.slug='gestionnaire_stock_bobines' AND u.actif=1") as $g) {
                    db_query("INSERT INTO notifications (user_id,type,titre,message,lien) VALUES (?,?,?,?,?)",
                        [$g['id'],'info',"🎞️ Commande {$cmd['numero_commande']} : bobines à choisir",
                         "Commande validée avec des bobines : choisissez les bobines à expédier.",
                         '/pages/commandes.php']);
                }
            }
            audit_log($user['id'],'UPDATE','commandes',$cmd_id,"Commande validée par superviseur — $nb_valides ligne(s)");
            db_commit();
            json_response(true,'Commande validée. Gestionnaire stock notifié.');
        } catch(Exception $e){ db_rollback(); json_response(false,$e->getMessage()); }
    }

    // ── 2c. Coordinateur corrige les lignes signalées et renvoie la commande
    if ($action === 'resoumettre_commande') {
        $cmd_id     = (int)($_POST['cmd_id'] ?? 0);
        $lignes_raw = $_POST['lignes'] ?? '[]';
        $lignes_maj = json_decode($lignes_raw, true);

        $cmd = db_fetch_one("SELECT * FROM commandes WHERE id=? AND statut='modification_demandee'", [$cmd_id]);
        if (!$cmd) json_response(false,'Commande introuvable ou déjà traitée.');
        // Seul le coordinateur du site corrige : le superviseur demande la
        // modification, il ne la fait pas lui-même.
        if (!$is_coord) json_response(false,'Seul le coordinateur du site peut corriger la commande.');
        if ($cmd['site_id'] != $site_force) json_response(false,'Accès refusé.');

        db_begin();
        try {
            $nb_corrigees = 0;
            foreach ($lignes_maj as $l) {
                $ligne_id = (int)($l['ligne_id'] ?? 0);
                $ligne = db_fetch_one(
                    "SELECT * FROM commande_lignes WHERE id=? AND commande_id=? AND statut_ligne='modification_demandee'",
                    [$ligne_id, $cmd_id]
                );
                if (!$ligne) continue;
                $nouvelle_qte = (int)($l['quantite'] ?? 0);
                if ($nouvelle_qte < 1) json_response(false,"Quantité invalide pour \"{$ligne['libelle']}\".");
                // Unité : celles du formulaire de commande ; une ligne bobine se
                // commande en BOBINE ou en UNITE (films).
                $unites_ok    = cmdbob_est_rouleau($ligne['type_article']) ? ['BOBINE','UNITE'] : ['UNITE','CARTON','BOBINE','BOITE'];
                $nouvelle_un  = strtoupper(trim((string)($l['unite'] ?? '')));
                if ($nouvelle_un === '') $nouvelle_un = $ligne['unite'];
                elseif (!in_array($nouvelle_un, $unites_ok, true))
                    json_response(false,"Unité invalide pour \"{$ligne['libelle']}\" : " . implode(', ', $unites_ok) . ".");
                // Inter-site : une ligne de rouleaux reste comptée en films.
                if (!empty($cmd['site_source_id'])) {
                    $_conv = cis_ligne_en_films(['type_article' => $ligne['type_article'], 'article_id' => $ligne['article_id'],
                                                 'quantite' => $nouvelle_qte, 'unite' => $nouvelle_un]);
                    $nouvelle_qte = (int)$_conv['quantite'];
                    $nouvelle_un  = $_conv['unite'];
                }
                db_query(
                    "UPDATE commande_lignes SET quantite=?, unite=?, statut_ligne='en_attente' WHERE id=?",
                    [$nouvelle_qte, $nouvelle_un, $ligne_id]
                );
                $nb_corrigees++;
            }
            $reste = (int) db_fetch_value(
                "SELECT COUNT(*) FROM commande_lignes WHERE commande_id=? AND statut_ligne='modification_demandee'",
                [$cmd_id]
            );
            if ($reste > 0) json_response(false, "$reste ligne(s) restent à corriger avant de pouvoir renvoyer la commande.");
            if ($nb_corrigees === 0) json_response(false, 'Aucune ligne corrigée.');

            db_query("UPDATE commandes SET statut='en_attente' WHERE id=?", [$cmd_id]);
            $superviseurs = db_fetch_all(
                "SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id
                 WHERE r.slug IN ('superviseur_operation','admin','superadmin') AND u.actif=1"
            );
            foreach ($superviseurs as $s) {
                db_query("INSERT INTO notifications (user_id,type,titre,message,lien) VALUES (?,?,?,?,?)",
                    [$s['id'],'info',"🔁 Commande {$cmd['numero_commande']} corrigée",
                     "Le coordinateur a corrigé $nb_corrigees ligne(s) — à revalider.",
                     '/pages/commandes.php']);
            }
            audit_log($user['id'],'UPDATE','commandes',$cmd_id,"Commande corrigée ($nb_corrigees ligne(s)) et renvoyée pour validation");
            db_commit();
            json_response(true,'Commande corrigée et renvoyée pour validation.');
        } catch(Exception $e){ db_rollback(); json_response(false,$e->getMessage()); }
    }

    // ── 2b. Rejeter commande entière (superviseur)
    if ($action === 'rejeter_commande') {
        if (!$is_superviseur) json_response(false,'Accès refusé.');
        $cmd_id = (int)($_POST['cmd_id'] ?? 0);
        $motif  = trim($_POST['motif']   ?? '');
        if (!$motif) json_response(false,'Motif de rejet obligatoire.');
        $cmd = db_fetch_one("SELECT * FROM commandes WHERE id=? AND statut='en_attente'",[$cmd_id]);
        if (!$cmd) json_response(false,'Commande introuvable ou déjà traitée.');
        db_begin();
        try {
            db_query("UPDATE commandes SET statut='rejete',motif_rejet_global=?,valide_par=?,valide_at=NOW() WHERE id=?",
                [$motif,$user['id'],$cmd_id]);
            db_query("UPDATE commande_lignes SET statut_ligne='rejete',motif_rejet=? WHERE commande_id=?",[$motif,$cmd_id]);
            $coords = db_fetch_all(
                "SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id
                 WHERE r.slug='coordinateur_site' AND u.site_id=? AND u.actif=1", [$cmd['site_id']]
            );
            foreach ($coords as $c) {
                db_query("INSERT INTO notifications (user_id,type,titre,message,lien) VALUES (?,?,?,?,?)",
                    [$c['id'],'info',"❌ Commande {$cmd['numero_commande']} rejetée","Motif : $motif",
                     '/pages/commandes.php']);
            }
            audit_log($user['id'],'UPDATE','commandes',$cmd_id,"Commande rejetée : $motif");
            db_commit();
            json_response(true,'Commande rejetée. Coordinateur notifié.');
        } catch(Exception $e){ db_rollback(); json_response(false,$e->getMessage()); }
    }

    // ── 2d. GSB : choisir les bobines précises d'une ligne « bobine »
    //      (includes/commande_bobines.php). Elles restent au dépôt de la
    //      ligne (entrepôt ou magasin), réservées, jusqu'à la réception.
    if ($action === 'get_bobines_ligne') {
        if (!$peut_choisir_bob && !$is_coord && !$is_magasinier) json_response(false, 'Accès refusé.');
        if (!cmdbob_actif()) json_response(false, "Migration commande_ligne_bobines non jouée sur cette base.");
        $ligne_id = (int)($_POST['ligne_id'] ?? 0);
        $l = db_fetch_one("SELECT * FROM commande_lignes WHERE id=? AND type_article IN " . CMDBOB_TYPES_SQL, [$ligne_id]);
        if (!$l) json_response(false, 'Ligne bobine introuvable.');
        $_cmd_l = db_fetch_one("SELECT * FROM commandes WHERE id=?", [(int)$l['commande_id']]);
        // Lecture : qui choisit, et le magasin qui expédie.
        if (!$_cmd_l || !(cmd_peut_choisir_bob($_cmd_l) || $is_gestionnaire)) json_response(false, 'Accès refusé.');
        $_src = (int)($_cmd_l['site_source_id'] ?? 0);
        $_dep = $_src ?: cmdbob_depot_ligne($l);
        $code = cmdbob_type_code((int)$l['article_id']);
        $dispo = $_src ? cis_bobines_cessibles($l, $_src) : db_fetch_all(
            "SELECT b.id, b.numero, b.stock_systeme, b.qte_initiale FROM op_bobines b
             WHERE b.type_code=? AND b.statut='en_stock' AND " . cmdbob_sql_au_depot('b', $_dep) . "
               AND " . cmdbob_sql_libre('b') . "
             ORDER BY b.stock_systeme DESC, b.numero", [$code]);
        // Ligne qui part d'un autre dépôt que le sien : le magasinier la voit sans la choisir.
        if (cmd_magasinier_hors_depot($_cmd_l, $l)) $dispo = [];
        $choisies = db_fetch_all(
            "SELECT b.id, b.numero, " . ($_src ? "b.films_restants AS stock_systeme" : "b.stock_systeme") . ", b.qte_initiale FROM commande_ligne_bobines clb
             JOIN op_bobines b ON b.id = clb.bobine_id
             WHERE clb.commande_ligne_id=? AND clb.statut='assigne' ORDER BY b.numero", [$ligne_id]);
        // Ligne à refaire : dernier motif laissé par le gestionnaire (refaire_bobines).
        $motif_refaire = null;
        if (!$choisies) {
            $a = db_fetch_one(
                "SELECT description FROM audit_log WHERE module='commandes' AND entite_id=? AND description LIKE ?
                 ORDER BY id DESC LIMIT 1", [(int)$l['commande_id'], "Bobines à refaire [ligne {$ligne_id}]%"]);
            if ($a) $motif_refaire = preg_replace('/^.*? » : /u', '', $a['description'], 1);
        }
        json_response(true, '', ['ligne' => ['id' => (int)$l['id'], 'libelle' => $l['libelle'],
                                             'motif_refaire' => $motif_refaire,
                                             'quantite' => (int)$l['quantite'], 'type' => $code,
                                             'en_bobines' => cmdbob_en_bobines($l),
                                             'films' => cmdbob_films_demandes($l),
                                             'films_bobine' => cmdbob_films_bobine($l),
                                             'mot' => cmdbob_mot($l),
                                             'inter_site' => $_src > 0,
                                             'source_nom' => $_src ? db_fetch_value("SELECT nom FROM sites WHERE id=?", [$_src]) : null,
                                             'depot_id'   => $_dep,
                                             'depot_nom'  => db_fetch_value("SELECT nom FROM sites WHERE id=?", [$_dep]) ?? "l'entrepôt",
                                             'hors_depot' => cmd_magasinier_hors_depot($_cmd_l, $l),
                                             'manque_max' => CMDBOB_MANQUE_INITIAL_MAX],
                                 'dispo' => $dispo, 'choisies' => $choisies]);
    }

    // ── Scan d'une bobine (QR code) : où elle est et pourquoi elle n'est pas
    // proposée. Lecture seule ; le choix reste contrôlé par assigner_bobines.
    if ($action === 'scan_bobine') {
        if (!$peut_choisir_bob && !$is_coord && !$is_magasinier) json_response(false, 'Accès refusé.');
        $num = trim((string)($_POST['numero'] ?? ''));
        if ($num === '') json_response(false, 'Numéro de bobine illisible.');
        $b = db_fetch_one("SELECT b.id, b.numero, b.type_code, b.statut, b.site_id, b.stock_systeme, b.films_restants, s.nom AS site_nom, s.type AS site_type
                           FROM op_bobines b LEFT JOIN sites s ON s.id = b.site_id WHERE UPPER(b.numero) = UPPER(?)", [$num]);
        if (!$b) json_response(false, "Bobine $num inconnue dans l'ERP.");
        // Coordinateur (sortie diverse) : rien au-delà des bobines de son site.
        if ($is_coord && !$peut_choisir_bob && (int)$b['site_id'] !== $site_force)
            json_response(false, "Bobine {$b['numero']} : elle n'est pas sur votre site.");
        $res = cmdbob_actif() ? db_fetch_one(
            "SELECT c.numero_commande FROM commande_ligne_bobines clb JOIN commandes c ON c.id = clb.commande_id
             WHERE clb.bobine_id = ? AND clb.statut = 'assigne' ORDER BY clb.id DESC LIMIT 1", [(int)$b['id']]) : null;
        json_response(true, '', [
            'numero'       => $b['numero'],
            'type_code'    => $b['type_code'],
            'statut'       => $b['statut'],
            'lieu'         => $b['site_nom'] ?? 'Entrepôt (sans site)',
            'a_entrepot'   => !$b['site_id'] || (int)$b['site_id'] === cmdbob_entrepot_id(),
            // Dépôt où elle est (sans site : l'entrepôt), comparé au dépôt de chaque ligne.
            'depot_id'     => $b['site_id'] ? (int)$b['site_id'] : cmdbob_entrepot_id(),
            'films'        => (int)$b['stock_systeme'],
            'reservee_pour'=> $res['numero_commande'] ?? null,
        ]);
    }

    if ($action === 'assigner_bobines') {
        if (!$peut_choisir_bob && !$is_coord && !$is_magasinier) json_response(false, 'Accès refusé — GSB ou gestionnaire de stock requis.');
        if (!cmdbob_actif()) json_response(false, "Migration commande_ligne_bobines non jouée sur cette base.");
        $ligne_id = (int)($_POST['ligne_id'] ?? 0);
        $ids = array_values(array_unique(array_filter(array_map('intval', json_decode($_POST['bobine_ids'] ?? '[]', true) ?: []))));
        $l = db_fetch_one(
            "SELECT cl.*, c.statut AS cmd_statut, c.numero_commande, "
            . ($cis_ok ? "c.site_source_id, c.accepte_at" : "NULL AS site_source_id, NULL AS accepte_at") . " FROM commande_lignes cl
             JOIN commandes c ON c.id = cl.commande_id
             WHERE cl.id=? AND cl.type_article IN " . CMDBOB_TYPES_SQL . " AND cl.statut_ligne='valide'", [$ligne_id]);
        if (!$l || $l['cmd_statut'] !== 'en_attente_livraison')
            json_response(false, 'Ligne introuvable, non validée, ou commande qui n\'est plus à préparer.');
        if (!cmd_peut_choisir_bob(['site_source_id' => $l['site_source_id'], 'accepte_at' => $l['accepte_at']]))
            json_response(false, !empty($l['site_source_id'])
                ? (empty($l['accepte_at']) ? 'Le site fournisseur doit d\'abord accepter la sortie diverse.'
                                           : 'Accès refusé : les bobines sont choisies par le site fournisseur ou le GSB.')
                : 'Accès refusé — GSB ou gestionnaire de stock requis.');
        $_src = (int)($l['site_source_id'] ?? 0);
        $_dep = cmdbob_depot_ligne($l);
        if (cmd_magasinier_hors_depot(['site_source_id' => $l['site_source_id']], $l))
            json_response(false, 'Cette ligne part de ' . (db_fetch_value("SELECT nom FROM sites WHERE id=?", [$_dep]) ?? 'un autre dépôt') . " : ses bobines sont choisies là-bas (GSB ou gestionnaire de stock).");
        if (!$ids) json_response(false, 'Choisissez au moins une bobine.');
        $cmd_id = (int)$l['commande_id'];
        // Sélection validée = figée : plus de nouveau choix une fois toutes les
        // lignes bobine servies.
        if (cmdbob_lignes_a_choisir($cmd_id) === 0)
            json_response(false, 'Les bobines de cette commande sont déjà validées : la sélection ne peut plus être modifiée.');
        $code = cmdbob_type_code((int)$l['article_id']);
        db_begin();
        try {
            // Un nouveau choix remplace le précédent pour cette ligne ; une
            // ligne déjà préparée est à repréparer.
            db_query("DELETE FROM commande_ligne_bobines WHERE commande_ligne_id=? AND statut='assigne'", [$ligne_id]);
            if ($flux_ok) db_query("UPDATE commande_lignes SET prepare_at=NULL, prepare_par=NULL WHERE id=?", [$ligne_id]);
            $numeros = [];
            $choix = [];
            foreach ($ids as $bid) {
                $b = $_src
                    ? db_fetch_one(
                        "SELECT b.* FROM op_bobines b
                         WHERE b.id=? AND b.type_code=? AND b.site_id=? AND " . cis_sql_bobine_cessible('b'), [$bid, $code, $_src])
                    : db_fetch_one(
                    "SELECT b.* FROM op_bobines b
                     WHERE b.id=? AND b.type_code=? AND b.statut='en_stock' AND " . cmdbob_sql_au_depot('b', $_dep) . "
                       AND " . cmdbob_sql_libre('b'), [$bid, $code]);
                if (!$b) throw new Exception($_src
                    ? "Bobine #$bid indisponible : réservée, d'un autre type que $code, plus sur le site, ou saisie dans un point pas encore validé."
                    : "Bobine #$bid indisponible : déjà réservée, pas en stock à " . (db_fetch_value("SELECT nom FROM sites WHERE id=?", [$_dep]) ?? "l'entrepôt") . ", ou d'un autre type que $code.");
                // Inter-site : le choix compte les films restants ERP.
                if ($_src) $b['stock_systeme'] = (int)$b['films_restants'];
                $choix[] = $b;
                db_query("INSERT INTO commande_ligne_bobines (commande_id,commande_ligne_id,bobine_id,numero_bobine,statut,assigne_par)
                          VALUES (?,?,?,?,'assigne',?)", [$cmd_id, $ligne_id, $bid, $b['numero'], $user['id']]);
                $numeros[] = $b['numero'];
            }
            // Somme des quantités système = quantité demandée.
            if (($err = cmdbob_controle($l, $choix, $_src > 0)) !== null) throw new Exception($err);
            $reste = cmdbob_lignes_a_choisir($cmd_id);
            if ($reste === 0) {
                foreach (array_map(fn($id) => ['id' => $id], users_fonction(FONCTION_MAGASIN, false)) as $g) {
                    db_query("INSERT INTO notifications (user_id,type,titre,message,lien) VALUES (?,?,?,?,?)",
                        [$g['id'], 'info', "🎞️ Commande {$l['numero_commande']} : bobines choisies",
                         "Bobines choisies par " . trim(($user['prenom'] ?? '') . ' ' . ($user['nom'] ?? '')) . " — la commande peut être "
                         . ($_src ? "enlevée chez " . (db_fetch_value("SELECT nom FROM sites WHERE id=?", [$_src]) ?? 'le site fournisseur') . "." : "expédiée."),
                         '/pages/commandes.php']);
                }
            }
            audit_log($user['id'], 'UPDATE', 'commandes', $cmd_id,
                "Bobines réservées pour « {$l['libelle']} » : " . implode(', ', $numeros));
            db_commit();
        } catch (Exception $e) { db_rollback(); json_response(false, $e->getMessage()); }
        $somme = array_sum(array_map(fn($b) => (int)$b['stock_systeme'], $choix));
        json_response(true, count($ids) . " bobine(s) réservée(s) pour cette ligne ($somme films)."
            . ($reste > 0 ? " Reste $reste ligne(s) bobine à traiter."
               : ($flux_ok ? " Préparez maintenant la ligne (bouton « Préparer »)."
               : ($_src ? " La commande peut maintenant être enlevée par le chauffeur." : " La commande peut maintenant être expédiée."))));
    }

    // ── Gestionnaire : renvoyer au GSB des bobines mal choisies, avec motif.
    // Les réservations des lignes visées sont libérées ; le GSB rechoisit.
    if ($action === 'refaire_bobines') {
        if (!$is_gestionnaire) json_response(false, 'Accès refusé — Gestionnaire Stock requis.');
        if (!cmdbob_actif()) json_response(false, "Migration commande_ligne_bobines non jouée sur cette base.");
        $cmd_id = (int)($_POST['cmd_id'] ?? 0);
        $motif  = trim($_POST['motif'] ?? '');
        $lids   = array_values(array_unique(array_filter(array_map('intval', json_decode($_POST['ligne_ids'] ?? '[]', true) ?: []))));
        $cmd = db_fetch_one("SELECT * FROM commandes WHERE id=? AND statut='en_attente_livraison'", [$cmd_id]);
        if (!$cmd) json_response(false, 'Commande introuvable ou déjà expédiée.');
        if (!$lids) json_response(false, 'Cochez au moins une ligne à refaire.');
        if ($motif === '') json_response(false, 'Le motif est obligatoire.');
        db_begin();
        try {
            $libelles = [];
            $choisi_par = [];   // qui avait choisi : prévenu, même s'il n'est pas GSB
            foreach ($lids as $lid) {
                $l = db_fetch_one("SELECT * FROM commande_lignes WHERE id=? AND commande_id=? AND type_article IN " . CMDBOB_TYPES_SQL . " AND statut_ligne='valide'", [$lid, $cmd_id]);
                if (!$l) throw new Exception("Ligne #$lid introuvable dans cette commande.");
                foreach (db_fetch_all("SELECT DISTINCT assigne_par FROM commande_ligne_bobines WHERE commande_ligne_id=? AND statut='assigne' AND assigne_par IS NOT NULL", [$lid]) as $_a)
                    $choisi_par[(int)$_a['assigne_par']] = true;
                db_query("DELETE FROM commande_ligne_bobines WHERE commande_ligne_id=? AND statut='assigne'", [$lid]);
                if ($flux_ok) db_query("UPDATE commande_lignes SET prepare_at=NULL, prepare_par=NULL WHERE id=?", [$lid]);
                audit_log($user['id'], 'UPDATE', 'commandes', $cmd_id, "Bobines à refaire [ligne {$lid}] « {$l['libelle']} » : {$motif}");
                $libelles[] = $l['libelle'];
            }
            $_gsb = array_map('intval', array_column(db_fetch_all(
                "SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id
                 WHERE r.slug='gestionnaire_stock_bobines' AND u.actif=1"), 'id'));
            $_dest = array_unique(array_merge($_gsb, array_keys($choisi_par)));
            foreach ($_dest as $_uid) {
                if ($_uid === (int)$user['id']) continue;
                db_query("INSERT INTO notifications (user_id,type,titre,message,lien) VALUES (?,?,?,?,?)",
                    [$_uid, 'info', "🎞️ Commande {$cmd['numero_commande']} : bobines à refaire",
                     implode(', ', $libelles) . " — motif : $motif", '/pages/commandes.php']);
            }
            if (!empty($cmd['site_source_id']))
                foreach (array_diff(cis_coordinateurs((int)$cmd['site_source_id']), $_dest, [(int)$user['id']]) as $_uid)
                    notif_create('info', "🎞️ Commande {$cmd['numero_commande']} : bobines à refaire",
                        implode(', ', $libelles) . " — motif : $motif", $_uid, '/pages/commandes.php');
            db_commit();
        } catch (Exception $e) { db_rollback(); json_response(false, $e->getMessage()); }
        json_response(true, count($lids) . ' ligne(s) renvoyée(s) pour un nouveau choix de bobines.');
    }

    // ── Sortie diverse (gestionnaire de stock) : tout ou partie d'une ligne
    //    d'une commande validée est servie par un autre site de production.
    //    Crée (ou complète) la commande liée de ce site ; la ligne d'origine
    //    est diminuée d'autant, le reste part du dépôt.
    if ($action === 'sd_sites') {
        if (!$is_gestionnaire) json_response(false, 'Accès refusé.');
        if (!$cis_ok) json_response(false, 'Migration commandes_inter_site non jouée sur cette base.');
        $l = db_fetch_one("SELECT cl.*, c.site_id AS cmd_site FROM commande_lignes cl JOIN commandes c ON c.id=cl.commande_id WHERE cl.id=?",
            [(int)($_POST['ligne_id'] ?? 0)]);
        if (!$l) json_response(false, 'Ligne introuvable.');
        $out = [];
        foreach (cis_sites_sources((int)$l['cmd_site']) as $s) {
            // Rouleaux : films cessibles ; sinon disponible dans l'unité de la
            // ligne, déduction faite des autres sorties diverses en cours.
            // Rouleaux : films cessibles moins ceux déjà demandés (bobines pas encore choisies).
            $st = cmdbob_est_rouleau($l['type_article'])
                ? max(0, cis_stock_site($l, (int)$s['id']) - cis_films_promis_site($l, (int)$s['id']))
                : cis_dispo_sortie($l, (int)$s['id']);
            if ($st > 0) $out[] = ['id' => (int)$s['id'], 'nom' => $s['nom'], 'stock' => $st,
                                   'unite' => cmdbob_est_rouleau($l['type_article']) ? cmdbob_mot($l) : $l['unite']];
        }
        usort($out, fn($a, $b) => $b['stock'] <=> $a['stock']);
        json_response(true, '', $out);
    }

    if ($action === 'sortie_diverse') {
        if (!$is_gestionnaire) json_response(false, 'Accès refusé — Gestionnaire Stock requis.');
        if (!$cis_ok) json_response(false, 'Migration commandes_inter_site non jouée sur cette base.');
        $ligne_id = (int)($_POST['ligne_id'] ?? 0);
        $note     = trim((string)($_POST['note'] ?? ''));
        // Répartition entre un ou plusieurs sites, en une fois :
        // [{site_source_id, quantite}, …] (à défaut, un seul site).
        $rep = json_decode((string)($_POST['repartition'] ?? ''), true);
        if (!is_array($rep) || !$rep)
            $rep = [['site_source_id' => $_POST['site_source_id'] ?? 0, 'quantite' => $_POST['quantite'] ?? 0]];
        $parts = [];
        foreach ($rep as $r) {
            $sid = (int)($r['site_source_id'] ?? 0);
            $q   = (int)($r['quantite'] ?? 0);
            if (!$sid && !$q) continue;
            if ($q < 1) json_response(false, 'Chaque site doit recevoir une quantité d\'au moins 1.');
            if (isset($parts[$sid])) json_response(false, 'Un même site est choisi deux fois : regroupez sa quantité.');
            $parts[$sid] = $q;
        }
        if (!$parts) json_response(false, 'Indiquez au moins un site et une quantité.');
        $total = array_sum($parts);
        $creees = []; $reste = null; $prete_sd = false;
        db_begin();
        try {
            $l = db_fetch_one("SELECT * FROM commande_lignes WHERE id=? FOR UPDATE", [$ligne_id]);
            if (!$l) throw new Exception('Ligne introuvable.');
            $cmd = db_fetch_one("SELECT * FROM commandes WHERE id=? FOR UPDATE", [(int)$l['commande_id']]);
            if (!$cmd || $cmd['statut'] !== 'en_attente_livraison')
                throw new Exception("La commande n'est plus à préparer : la sortie diverse se décide avant l'expédition.");
            if (!empty($cmd['site_source_id'])) throw new Exception('Cette commande est déjà une sortie diverse.');
            if ($l['statut_ligne'] !== 'valide') throw new Exception('Seule une ligne validée peut partir en sortie diverse.');
            if (($err = cis_controle_ligne($l)) !== null) throw new Exception($err);
            if ($total > (int)$l['quantite'])
                throw new Exception("Les sites totalisent $total {$l['unite']} : la ligne n'en a que {$l['quantite']}.");
            if (cmdbob_est_rouleau($l['type_article']) && cmdbob_actif()
                && db_fetch_value("SELECT COUNT(*) FROM commande_ligne_bobines WHERE commande_ligne_id=? AND statut='assigne'", [$ligne_id]))
                throw new Exception("Des bobines sont déjà choisies pour « {$l['libelle']} » : faites d'abord refaire le choix.");
            $dest_nom = db_fetch_value("SELECT nom FROM sites WHERE id=?", [$cmd['site_id']]) ?? '';

            foreach ($parts as $src => $qte) {
                if (!cis_est_source_valide($src, (int)$cmd['site_id'])) throw new Exception('Site fournisseur invalide.');
                $src_nom = db_fetch_value("SELECT nom FROM sites WHERE id=?", [$src]) ?? '';
                // Hors rouleaux (cession partielle admise, motif à la préparation),
                // pas plus que le disponible du site — stock moins les autres
                // sorties diverses en cours, dans l'unité de la ligne : sinon
                // l'enlèvement échouerait.
                // Verrou sur le stock du site : deux demandes simultanées vers ce
                // stock passent l'une après l'autre (la seconde voit la première).
                if (!cmdbob_est_rouleau($l['type_article'])) rcp_stock($l, $src, true);
                if (!cmdbob_est_rouleau($l['type_article']) && ($st = cis_dispo_sortie($l, $src)) < $qte)
                    throw new Exception("$src_nom n'a que $st {$l['unite']} de « {$l['libelle']} » de disponible(s)"
                        . " (stock moins les sorties diverses en cours) : $qte demandé(s).");
                // Une commande liée par site fournisseur, tant qu'elle n'est pas acceptée.
                $enf = db_fetch_one("SELECT * FROM commandes WHERE commande_origine_id=? AND site_source_id=?
                                     AND statut='en_attente_livraison' AND accepte_at IS NULL ORDER BY id DESC LIMIT 1",
                                    [(int)$cmd['id'], $src]);
                if ($enf) {
                    $enf_id = (int)$enf['id']; $enf_num = $enf['numero_commande'];
                } else {
                    $enf_num = ach_numero_commande();
                    db_query("INSERT INTO commandes (numero_commande,site_id,statut,notes,created_by,valide_par,valide_at,
                                                     site_source_id,motif_inter_site,commande_origine_id)
                              VALUES (?,?,'en_attente_livraison',?,?,?,NOW(),?,?,?)",
                        [$enf_num, (int)$cmd['site_id'], "Sortie diverse de la commande {$cmd['numero_commande']}", $user['id'],
                         $cmd['valide_par'] ?: $user['id'], $src,
                         "Sortie diverse de {$cmd['numero_commande']}" . ($note !== '' ? " : $note" : ''), (int)$cmd['id']]);
                    $enf_id = (int)db_last_id();
                }
                // Rouleaux comptés en films chez le fournisseur (cis_ligne_en_films).
                $en = cis_ligne_en_films(['type_article' => $l['type_article'], 'article_id' => $l['article_id'],
                                          'quantite' => $qte, 'unite' => $l['unite']]);
                db_query("INSERT INTO commande_lignes (commande_id,type_article,article_id,libelle,quantite,unite,prix_unitaire,statut_ligne,ligne_origine_id)
                          VALUES (?,?,?,?,?,?,?,'valide',?)",
                    [$enf_id, $l['type_article'], $l['article_id'], $l['libelle'], (int)$en['quantite'], $en['unite'],
                     $l['prix_unitaire'] ?? 0, $ligne_id]);

                foreach (cis_coordinateurs($src) as $_uid)
                    notif_create('info', "📦 Sortie diverse $enf_num à accepter",
                        "Le gestionnaire de stock demande à votre site de fournir $qte {$l['unite']} de « {$l['libelle']} » pour $dest_nom. Acceptez ou refusez la demande.",
                        $_uid, '/pages/commandes.php');
                foreach (cis_coordinateurs((int)$cmd['site_id']) as $_uid)
                    notif_create('info', "📦 Commande {$cmd['numero_commande']} : sortie diverse",
                        "$qte {$l['unite']} de « {$l['libelle']} » vous seront fournis par $src_nom (commande $enf_num).",
                        $_uid, '/pages/commandes.php');
                audit_log($user['id'], 'UPDATE', 'commandes', (int)$cmd['id'],
                    "Sortie diverse : $qte {$l['unite']} de « {$l['libelle']} » chez $src_nom → commande $enf_num");
                audit_log($user['id'], 'CREATE', 'commandes', $enf_id,
                    "Commande $enf_num : sortie diverse de {$cmd['numero_commande']} chez $src_nom");
                $creees[] = "$qte chez $src_nom ($enf_num)";
            }
            db_query("UPDATE commande_lignes SET quantite = quantite - ?" . ($flux_ok ? ", prepare_at=NULL, prepare_par=NULL" : "") . " WHERE id=?", [$total, $ligne_id]);

            // Tout est parti en sorties diverses : la commande d'origine n'a plus rien à expédier.
            $reste = (int)db_fetch_value("SELECT COALESCE(SUM(quantite),0) FROM commande_lignes WHERE commande_id=? AND statut_ligne <> 'rejete'", [(int)$cmd['id']]);
            if ($reste === 0)
                db_query("UPDATE commandes SET statut='livre', notes_livraison=? WHERE id=?",
                    ["Entièrement servie par sorties diverses", (int)$cmd['id']]);
            // Ligne vidée, les autres déjà préparées : la commande est prête.
            elseif ($flux_ok) $prete_sd = cflux_verifier_prete((int)$cmd['id']);
            db_commit();
        } catch (Exception $e) { db_rollback(); json_response(false, $e->getMessage()); }
        json_response(true, (count($creees) > 1 ? 'Sorties diverses créées : ' : 'Sortie diverse créée : ') . implode(', ', $creees)
            . '. Chaque site doit accepter.' . ($reste === 0 ? " La commande d'origine n'a plus rien à expédier." : '')
            . ($prete_sd ? ($livreur_ok ? ' La commande d\'origine est prête à enlever : désignez le livreur.' : ' La commande d\'origine est prête à expédier.') : ''),
            ['prete' => $prete_sd]);
    }

    // ── Réapprovisionnement d'un dépôt (gestionnaire de stock). Deux fournisseurs possibles :
    //    · un site de production cède du stock à l'entrepôt ou au magasin.
    //      C'est une sortie diverse sans commande d'origine (cflux_est_reappro) :
    //      le site accepte et prépare, un N+1 de l'Administration autorise
    //      l'enlèvement, puis le gestionnaire de stock réceptionne au dépôt ;
    //    · l'autre dépôt (entrepôt → magasin, magasin → entrepôt) : une commande
    //      vers le dépôt dont les lignes partent de l'autre dépôt
    //      (cflux_est_transfert_depots). Préparée au départ (magasinier de
    //      l'entrepôt, gestionnaire au magasin), confiée au livreur, autorisée
    //      par le N+1 de l'Administration, réceptionnée à l'arrivée
    //      (gestionnaire de stock, ou magasinier de l'entrepôt destinataire).
    //    'reappro_dispo' : contrôle des lignes et disponible chez le fournisseur.
    if ($action === 'reappro_dispo' || $action === 'reappro_depot') {
        if (!$is_gestionnaire && !$est_admin) json_response(false, 'Accès refusé — Gestionnaire Stock requis.');
        if (!$cis_ok) json_response(false, 'Migration commandes_inter_site non jouée sur cette base.');
        $depot = (int)($_POST['depot_id'] ?? 0);
        $src   = (int)($_POST['site_source_id'] ?? 0);
        $note  = trim((string)($_POST['note'] ?? ''));
        $brut  = json_decode((string)($_POST['lignes'] ?? '[]'), true);
        $depots_ids = array_map('intval', array_column($depots_list, 'id'));
        if (!in_array($depot, $depots_ids, true))
            json_response(false, 'Choisissez le dépôt à réapprovisionner.');
        // L'autre dépôt fournit : il faut le circuit préparation / livreur.
        $src_depot = in_array($src, $depots_ids, true);
        if ($src_depot && $src === $depot) json_response(false, 'Le dépôt qui fournit doit être différent du dépôt réapprovisionné.');
        if ($src_depot && !$flux_ok) json_response(false, 'Migration commandes_preparation_livreur non jouée sur cette base : un dépôt ne peut pas en fournir un autre.');
        if (!$src || (!$src_depot && !cis_est_source_valide($src, $depot))) json_response(false, 'Choisissez qui fournit : un site ou l\'autre dépôt.');
        if (!is_array($brut) || !$brut) json_response(false, 'Ajoutez au moins un article.');
        if (mb_strlen($note) > 500) json_response(false, 'Motif trop long (500 caractères max).');
        $lignes = []; $vus = [];
        foreach ($brut as $b) {
            if (!is_array($b)) json_response(false, 'Ligne invalide.');
            $t   = (string)($b['type'] ?? '');
            $aid = isset($b['article_id']) && is_numeric($b['article_id']) ? (int)$b['article_id'] : null;
            $lib = trim((string)($b['libelle'] ?? ''));
            $un  = strtoupper(strtr(trim((string)($b['unite'] ?? '')), ['é'=>'e','É'=>'E','î'=>'i','Î'=>'I'])) ?: 'UNITE';
            $q   = $b['quantite'] ?? null;
            if (($err = cis_controle_ligne(['type' => $t, 'article_id' => $aid, 'libelle' => $lib])) !== null) json_response(false, $err);
            // Article, rouleaux : la désignation du catalogue, pas celle envoyée.
            if ($t === 'article' && !($lib = (string)(db_fetch_value("SELECT libelle FROM articles WHERE id=?", [$aid]) ?? '')))
                json_response(false, 'Article introuvable dans le catalogue.');
            if (cmdbob_est_rouleau($t) && !($lib = (string)(db_fetch_value("SELECT CONCAT(code,' — ',libelle) FROM op_types_bobines WHERE id=?", [$aid]) ?? '')))
                json_response(false, 'Type de bobine introuvable.');
            if ($lib === '' || mb_strlen($lib) > 200) json_response(false, 'Désignation manquante ou trop longue sur une ligne.');
            if (!in_array($un, ['UNITE','CARTON','BOBINE','BOITE'], true)) json_response(false, "Unité invalide pour « $lib ».");
            if (!is_numeric($q) || (int)$q < 1 || (int)$q > 1000000) json_response(false, "Quantité invalide pour « $lib » : au moins 1.");
            // Rouleaux comptés en films chez un site fournisseur, comme une sortie
            // diverse ; d'un dépôt, en bobines entières ou en films, comme saisi.
            $l = ['type_article' => $t, 'article_id' => $aid, 'libelle' => $lib, 'quantite' => (int)$q, 'unite' => $un];
            if (!$src_depot) $l = cis_ligne_en_films($l);
            if (!cmdbob_est_rouleau($t) && rcp_cle_stock($l) === null)
                json_response(false, "« $lib » : ce stock n'est pas suivi par site, il ne peut pas passer d'un site à un dépôt.");
            $cle = $t . '|' . (rcp_cle_stock($l)[1] ?? $aid ?? $lib);
            if (isset($vus[$cle])) json_response(false, "« $lib » figure deux fois : regroupez la quantité sur une seule ligne.");
            $vus[$cle] = true;
            $lignes[] = $l;
        }
        // Disponible chez le fournisseur, dans l'unité de la ligne. Site : films
        // pour les rouleaux, déduction faite des sorties diverses déjà
        // demandées. Dépôt : rouleaux libres ou stock suivi, comme pour une
        // commande servie par ce dépôt (contrôlé de nouveau à l'enlèvement).
        $dispo = fn(array $l): int => $src_depot
            ? (cmdbob_est_rouleau($l['type_article']) ? cmdbob_stock_depot($l, $src)
                                                      : intdiv((int)(rcp_stock($l, $src) ?? 0), max(1, rcp_unites($l, 1))))
            : (cmdbob_est_rouleau($l['type_article'])
                ? max(0, cis_stock_site($l, $src) - cis_films_promis_site($l, $src))
                : cis_dispo_sortie($l, $src));
        $mot = fn(array $l): string => cmdbob_est_rouleau($l['type_article']) && $l['unite'] !== 'BOBINE'
            ? ($l['type_article'] === 'vignette' ? 'vignettes' : 'films') : (string)$l['unite'];
        if ($action === 'reappro_dispo')
            json_response(true, '', array_map(fn($l) => ['dispo' => $dispo($l), 'quantite' => (int)$l['quantite'], 'unite' => $mot($l)], $lignes));

        $depot_nom = db_fetch_value("SELECT nom FROM sites WHERE id=?", [$depot]) ?? '';
        $src_nom   = db_fetch_value("SELECT nom FROM sites WHERE id=?", [$src]) ?? '';
        if ($src_depot) {
            db_begin();
            try {
                foreach ($lignes as $l)
                    if (($d = $dispo($l)) < (int)$l['quantite'])
                        throw new Exception("$src_nom n'a que $d " . $mot($l) . " de « {$l['libelle']} » en stock : {$l['quantite']} demandé(s).");
                $num = ach_numero_commande();
                db_query("INSERT INTO commandes (numero_commande,site_id,statut,notes,created_by,valide_par,valide_at)
                          VALUES (?,?,'en_attente_livraison',?,?,?,NOW())",
                    [$num, $depot, "Transfert de $src_nom vers $depot_nom" . ($note !== '' ? " — $note" : ''), $user['id'], $user['id']]);
                $cmd_id = (int)db_last_id();
                $cmd_t  = ['id' => $cmd_id, 'site_id' => $depot, 'site_source_id' => null];
                $a_prep = [];
                foreach ($lignes as $l) {
                    $pu = $l['type_article'] === 'article' ? (float)(db_fetch_value("SELECT prix_unitaire FROM articles WHERE id=?", [$l['article_id']]) ?? 0) : 0;
                    db_query("INSERT INTO commande_lignes (commande_id,type_article,article_id,libelle,quantite,unite,prix_unitaire,statut_ligne,depot_source_id)
                              VALUES (?,?,?,?,?,?,?,'valide',?)",
                        [$cmd_id, $l['type_article'], $l['article_id'], $l['libelle'], (int)$l['quantite'], $l['unite'], $pu, $src]);
                    if (cflux_preparateur($cmd_t, $l + ['depot_source_id' => $src]) === 'entrepot') $a_prep[] = $l['libelle'];
                }
                $liste = implode(', ', array_map(fn($l) => "{$l['quantite']} " . $mot($l) . " de « {$l['libelle']} »", $lignes));
                foreach ($a_prep ? cflux_users_role(CFLUX_ROLE_ENTREPOT, $src) : [] as $u)
                    notif_create('info', "📦 Commande $num à préparer",
                        "Transfert de $src_nom vers $depot_nom : " . count($a_prep) . " ligne(s) à préparer à l'entrepôt : " . implode(', ', $a_prep) . '.',
                        (int)$u['id'], '/pages/commandes.php');
                audit_log($user['id'], 'CREATE', 'commandes', $cmd_id, "Transfert $num de $src_nom vers $depot_nom : $liste"
                    . ($note !== '' ? " — $note" : ''));
                db_commit();
            } catch (Exception $e) { db_rollback(); json_response(false, $e->getMessage()); }
            json_response(true, "Transfert $num créé : "
                . ($a_prep ? "le magasinier de $src_nom le prépare" : "préparez-le au départ de $src_nom")
                . ($livreur_ok ? ', puis désignez le livreur.' : ', puis expédiez-le.'), ['id' => $cmd_id]);
        }
        $coords    = cis_coordinateurs($src);
        db_begin();
        try {
            foreach ($lignes as $l) {
                // Verrou sur le stock du site, comme une sortie diverse : deux
                // demandes simultanées passent l'une après l'autre.
                if (!cmdbob_est_rouleau($l['type_article'])) rcp_stock($l, $src, true);
                if (($d = $dispo($l)) < (int)$l['quantite'])
                    throw new Exception("$src_nom n'a que $d " . $mot($l) . " de « {$l['libelle']} » de disponible(s)"
                        . " (stock moins les sorties diverses en cours) : {$l['quantite']} demandé(s).");
            }
            $num = ach_numero_commande();
            db_query("INSERT INTO commandes (numero_commande,site_id,statut,notes,created_by,valide_par,valide_at,site_source_id,motif_inter_site)
                      VALUES (?,?,'en_attente_livraison',?,?,?,NOW(),?,?)",
                [$num, $depot, "Réapprovisionnement de $depot_nom par $src_nom" . ($note !== '' ? " — $note" : ''),
                 $user['id'], $user['id'], $src, "Réapprovisionnement de $depot_nom" . ($note !== '' ? " : $note" : '')]);
            $cmd_id = (int)db_last_id();
            foreach ($lignes as $l) {
                $pu = $l['type_article'] === 'article' ? (float)(db_fetch_value("SELECT prix_unitaire FROM articles WHERE id=?", [$l['article_id']]) ?? 0) : 0;
                db_query("INSERT INTO commande_lignes (commande_id,type_article,article_id,libelle,quantite,unite,prix_unitaire,statut_ligne)
                          VALUES (?,?,?,?,?,?,?,'valide')",
                    [$cmd_id, $l['type_article'], $l['article_id'], $l['libelle'], (int)$l['quantite'], $l['unite'], $pu]);
            }
            $liste = implode(', ', array_map(fn($l) => "{$l['quantite']} " . $mot($l) . " de « {$l['libelle']} »", $lignes));
            foreach ($coords as $_uid)
                notif_create('info', "📦 Sortie diverse $num à accepter",
                    "Le gestionnaire de stock demande à votre site de céder $liste pour réapprovisionner $depot_nom. Acceptez ou refusez la demande.",
                    $_uid, '/pages/commandes.php');
            audit_log($user['id'], 'CREATE', 'commandes', $cmd_id, "Réapprovisionnement $num de $depot_nom par $src_nom : $liste"
                . ($note !== '' ? " — $note" : ''));
            db_commit();
        } catch (Exception $e) { db_rollback(); json_response(false, $e->getMessage()); }
        json_response(true, "Réapprovisionnement $num créé : $src_nom doit d'abord accepter"
            . ($coords ? '.' : ' (aucun coordinateur actif sur ce site : un administrateur devra accepter).'), ['id' => $cmd_id]);
    }

    // ── Le site fournisseur accepte ou refuse une sortie diverse.
    if ($action === 'accepter_sortie' || $action === 'refuser_sortie') {
        if (!$cis_ok) json_response(false, 'Migration commandes_inter_site non jouée sur cette base.');
        $cmd_id = (int)($_POST['cmd_id'] ?? 0);
        $motif  = trim((string)($_POST['motif'] ?? ''));
        db_begin();
        try {
            $cmd = db_fetch_one("SELECT * FROM commandes WHERE id=? FOR UPDATE", [$cmd_id]);
            if (!$cmd || empty($cmd['site_source_id']) || $cmd['statut'] !== 'en_attente_livraison' || !empty($cmd['accepte_at']))
                throw new Exception('Sortie diverse introuvable, ou déjà acceptée.');
            $est_admin = in_array($role_slug, ['admin', 'superadmin'], true);
            if (!$est_admin && !($is_coord && $site_force === (int)$cmd['site_source_id']))
                throw new Exception('Seul le coordinateur du site fournisseur répond à cette demande.');
            $src_nom = db_fetch_value("SELECT nom FROM sites WHERE id=?", [$cmd['site_source_id']]) ?? '';
            $gests   = users_fonction(FONCTION_MAGASIN);
            if ($action === 'accepter_sortie') {
                db_query("UPDATE commandes SET accepte_par=?, accepte_at=NOW() WHERE id=?", [$user['id'], $cmd_id]);
                $bob = cmdbob_lignes_a_choisir($cmd_id) > 0;
                foreach ($gests as $_uid)
                    notif_create('info', "✅ Sortie diverse {$cmd['numero_commande']} acceptée",
                        "$src_nom accepte" . ($flux_ok ? " et prépare la commande ; " . ($livreur_ok ? "vous désignerez le livreur quand elle sera prête." : "vous l'expédierez quand elle sera prête.")
                            : ($bob ? " ; ses bobines restent à choisir avant l'enlèvement." : " : vous pouvez envoyer le chauffeur.")),
                        (int)$_uid, '/pages/commandes.php');
                audit_log($user['id'], 'UPDATE', 'commandes', $cmd_id, "Sortie diverse acceptée par $src_nom");
                db_commit();
                json_response(true, 'Sortie diverse acceptée.' . ($bob ? ' Choisissez maintenant les bobines à céder' . ($flux_ok ? ', puis préparez la commande.' : '.')
                    : ($flux_ok ? ' Préparez maintenant la commande (bouton « Préparer »).' : ' Le gestionnaire de stock va envoyer un chauffeur.')));
            }
            if ($motif === '') throw new Exception('Le motif du refus est obligatoire.');
            db_query("UPDATE commandes SET statut='rejete', motif_rejet_global=? WHERE id=?", [$motif, $cmd_id]);
            db_query("UPDATE commande_lignes SET statut_ligne='rejete', motif_rejet=? WHERE commande_id=?", [$motif, $cmd_id]);
            // La quantité revient à la commande d'origine si elle n'est pas
            // encore expédiée ; sinon une commande de reprise part du dépôt.
            $orig = db_fetch_one("SELECT * FROM commandes WHERE id=? FOR UPDATE", [(int)$cmd['commande_origine_id']]);
            // Commande d'origine annulée ou rejetée : rien ne revient, pas de reprise.
            $orig_close = $orig && in_array($orig['statut'], ['annule', 'rejete'], true);
            if ($orig_close) $orig = null;
            $reprise_num = null; $reprise_id = null;
            foreach (db_fetch_all("SELECT * FROM commande_lignes WHERE commande_id=?", [$cmd_id]) as $le) {
                $lo = $le['ligne_origine_id'] ? db_fetch_one("SELECT * FROM commande_lignes WHERE id=?", [(int)$le['ligne_origine_id']]) : null;
                if (!$lo || !$orig) continue;
                $q = cis_qte_vers_origine($lo, (int)$le['quantite']);
                if ($q <= 0) continue;
                // Commande d'origine fermée parce que tout était parti en
                // sorties diverses (rien n'a quitté le dépôt) : elle rouvre.
                if ($orig['statut'] === 'livre' && $orig['notes_livraison'] === 'Entièrement servie par sorties diverses') {
                    db_query("UPDATE commandes SET statut='en_attente_livraison', notes_livraison=NULL WHERE id=?", [(int)$orig['id']]);
                    $orig['statut'] = 'en_attente_livraison';
                }
                // Prête mais pas encore récupérée : elle redevient à préparer.
                if ($orig['statut'] === 'prete_enlevement') {
                    db_query("UPDATE commandes SET statut='en_attente_livraison', livreur_id=NULL, livreur_affecte_at=NULL" . cflux_sql_sans_autorisation() . " WHERE id=?", [(int)$orig['id']]);
                    cflux_prevenir_livreur_retire($orig, "une sortie diverse a été refusée, la commande est à repréparer");
                    $orig['statut'] = 'en_attente_livraison';
                    $orig['livreur_id'] = null;
                }
                if ($orig['statut'] === 'en_attente_livraison') {
                    db_query("UPDATE commande_lignes SET quantite = quantite + ?" . ($flux_ok ? ", prepare_at=NULL, prepare_par=NULL" : "") . " WHERE id=?", [$q, (int)$lo['id']]);
                    continue;
                }
                if (!$reprise_id) {
                    $reprise_num = ach_numero_commande();
                    db_query("INSERT INTO commandes (numero_commande,site_id,statut,notes,created_by,valide_par,valide_at,commande_origine_id)
                              VALUES (?,?,'en_attente_livraison',?,?,?,NOW(),?)",
                        [$reprise_num, (int)$orig['site_id'],
                         "Reprise de la sortie diverse {$cmd['numero_commande']} refusée par $src_nom (commande {$orig['numero_commande']})",
                         $orig['created_by'], $orig['valide_par'] ?: $user['id'], (int)$orig['id']]);
                    $reprise_id = (int)db_last_id();
                }
                db_query("INSERT INTO commande_lignes (commande_id,type_article,article_id,libelle,quantite,unite,prix_unitaire,statut_ligne,ligne_origine_id)
                          VALUES (?,?,?,?,?,?,?,'valide',?)",
                    [$reprise_id, $lo['type_article'], $lo['article_id'], $lo['libelle'], $q, $lo['unite'], $lo['prix_unitaire'] ?? 0, (int)$lo['id']]);
            }
            if ($reprise_id && $flux_ok) cflux_repartition_defaut($reprise_id);
            foreach ($gests as $_uid)
                notif_create('info', "❌ Sortie diverse {$cmd['numero_commande']} refusée",
                    "$src_nom refuse : $motif. " . ($reprise_num ? "La quantité est reprise par la commande $reprise_num, à expédier du dépôt."
                                                   : ($orig ? "La quantité revient à la commande {$orig['numero_commande']}."
                                                            : (empty($cmd['commande_origine_id']) ? "Le réapprovisionnement est abandonné : demandez-le à un autre site si besoin."
                                                                                                 : "La commande d'origine est annulée : rien n'est repris."))),
                    (int)$_uid, '/pages/commandes.php');
            audit_log($user['id'], 'UPDATE', 'commandes', $cmd_id, "Sortie diverse refusée par $src_nom : $motif"
                . ($reprise_num ? " — reprise $reprise_num" : ''));
            db_commit();
        } catch (Exception $e) { db_rollback(); json_response(false, $e->getMessage()); }
        json_response(true, 'Sortie diverse refusée. Le gestionnaire de stock est prévenu.');
    }

    // ── 3. Émettre livraison (gestionnaire stock prépare + expédie)
    if ($action === 'emettre_livraison') {
        if (!$is_gestionnaire) json_response(false,'Accès refusé — Gestionnaire Stock requis.');
        // Nouveau circuit en place : la commande part par la préparation puis
        // le livreur, jamais d'un bloc (ancienne page restée ouverte, appel direct).
        if ($flux_ok) json_response(false, 'L\'expédition passe désormais par la préparation' . ($livreur_ok ? ' puis le livreur' : '') . ' : rechargez la page.');
        $cmd_id          = (int)($_POST['cmd_id']            ?? 0);
        $notes_liv       = trim($_POST['notes_livraison']    ?? '');
        $lignes_raw      = $_POST['lignes']                  ?? '[]';
        $lignes_liv      = json_decode($lignes_raw, true);
        $depot_source_id = (int)($_POST['depot_source_id']   ?? 0);

        $cmd = db_fetch_one("SELECT * FROM commandes WHERE id=? AND statut='en_attente_livraison'",[$cmd_id]);
        if (!$cmd) json_response(false,'Commande introuvable ou statut incorrect.');
        // Inter-site : tout part du site fournisseur, enlevé par un chauffeur.
        $src       = (int)($cmd['site_source_id'] ?? 0);
        $chauffeur = trim((string)($_POST['chauffeur'] ?? ''));
        if ($src && empty($cmd['accepte_at'])) json_response(false, 'Le site fournisseur n\'a pas encore accepté cette sortie diverse.');
        if ($src && $chauffeur === '') json_response(false, 'Indiquez le chauffeur envoyé chez le site fournisseur.');
        $src_nom   = $src ? (db_fetch_value("SELECT nom FROM sites WHERE id=?", [$src]) ?? '') : '';

        // Lignes « bobine » : le GSB doit d'abord avoir choisi les bobines ; la
        // quantité livrée vient des bobines choisies (cmdbob_qte_livree), quoi
        // qu'envoie l'écran.
        $bob_par_ligne = cmdbob_par_ligne($cmd_id);
        if (($n_a_choisir = cmdbob_lignes_a_choisir($cmd_id)) > 0)
            json_response(false, $src
                ? "Le site $src_nom (ou le GSB) doit d'abord choisir les bobines de $n_a_choisir ligne(s) bobine avant l'enlèvement."
                : "Le GSB doit d'abord choisir les bobines de $n_a_choisir ligne(s) bobine avant l'expédition.");
        if (cmdbob_actif()) {
            $lignes_bobine = array_column(db_fetch_all(
                "SELECT id, article_id, type_article, quantite, unite FROM commande_lignes WHERE commande_id=? AND type_article IN " . CMDBOB_TYPES_SQL, [$cmd_id]), null, 'id');
            foreach ($lignes_liv as &$_l) {
                $_lb = $lignes_bobine[(int)($_l['ligne_id'] ?? 0)] ?? null;
                if ($_lb) $_l['quantite_livree'] = cmdbob_qte_livree($_lb, $bob_par_ligne[(int)$_l['ligne_id']] ?? [], $src > 0);
            }
            unset($_l);
        }

        // Ligne rejetée à la validation : rien n'est livré (quantité forcée
        // à 0, motif repris du rejet), quoi qu'envoie l'écran.
        $statut_lignes = array_column(
            db_fetch_all("SELECT id, statut_ligne, motif_rejet FROM commande_lignes WHERE commande_id=?", [$cmd_id]), null, 'id');
        foreach ($lignes_liv as &$_l) {
            $_sl = $statut_lignes[(int)($_l['ligne_id'] ?? 0)] ?? null;
            if ($_sl && $_sl['statut_ligne'] === 'rejete') {
                $_l['quantite_livree'] = 0;
                $_l['motif_ecart']     = 'Ligne rejetée' . ($_sl['motif_rejet'] ? ' : ' . $_sl['motif_rejet'] : '');
            }
        }
        unset($_l);

        // La base fait foi : quantité commandée, article et type de chaque
        // ligne. L'écran ne fournit que ce qui part (quantité, motif, dépôt).
        $lignes_db = array_column(
            db_fetch_all("SELECT * FROM commande_lignes WHERE commande_id=?", [$cmd_id]), null, 'id');
        $vus = [];
        foreach ($lignes_liv as &$_l) {
            $ldb = $lignes_db[(int)($_l['ligne_id'] ?? 0)] ?? null;
            if (!$ldb) json_response(false, 'Ligne inconnue dans cette commande : rechargez la page et recommencez.');
            $vus[(int)$ldb['id']] = true;
            $_l['quantite']   = (int)$ldb['quantite'];
            $_l['article_id'] = $ldb['article_id'];
            $_l['libelle']    = $ldb['libelle'];
            $_l['unite']      = $ldb['unite'];
            if (!is_numeric($_l['quantite_livree'] ?? null)) json_response(false, "Quantité livrée manquante pour « {$ldb['libelle']} ».");
            $_l['quantite_livree'] = (int)$_l['quantite_livree'];
            if ($_l['quantite_livree'] < 0) json_response(false, "Quantité livrée négative pour « {$ldb['libelle']} ».");
            // Plafond : la quantité commandée. Les lignes bobine en sont
            // exemptées : leur livré vient des rouleaux choisis par le GSB,
            // qui peuvent être entamés et dépasser un peu la commande.
            if (!cmdbob_est_rouleau($ldb['type_article']) && $_l['quantite_livree'] > (int)$ldb['quantite'])
                json_response(false, "« {$ldb['libelle']} » : livré {$_l['quantite_livree']}, plus que commandé ({$ldb['quantite']}).");
        }
        unset($_l);
        // Chaque ligne non rejetée doit être renseignée : une ligne omise
        // partait sans être ni débitée ni signalée.
        foreach ($lignes_db as $ldb)
            if (!isset($vus[(int)$ldb['id']]) && $ldb['statut_ligne'] !== 'rejete')
                json_response(false, "« {$ldb['libelle']} » n'est pas renseignée : rechargez la page et recommencez.");

        foreach ($lignes_liv as $l) {
            $q_cmd = (int)$l['quantite'];
            $q_liv = (int)$l['quantite_livree'];
            if ($q_liv != $q_cmd && empty($l['motif_ecart'])) {
                json_response(false,"Justification obligatoire pour \"{$l['libelle']}\" (commandé: $q_cmd, livré: $q_liv).");
            }
        }

        $type_article_map = array_column($lignes_db, 'type_article', 'id');
        // PMMA et rivets viennent d'un dépôt réel (Entrepôt ou Stock-Siège,
        // au choix du gestionnaire qui sait physiquement d'où il expédie) :
        // pas de débit silencieux d'un site au hasard, et pas de stock qui
        // apparaît sans contrepartie si le dépôt choisi n'a pas la quantité.
        // Le dépôt est choisi pour chaque ligne (entrepôt ou magasin) ; le
        // dépôt global de l'ancien écran ne sert plus que de repli.
        $depots_ok  = array_map('intval', array_column($depots_list, 'id'));
        $depot_map  = [];   // ligne_id => site_id débité
        foreach ($lignes_liv as $l) {
            $lid = (int)($l['ligne_id'] ?? 0);
            $ta  = $type_article_map[$lid] ?? '';
            if (!in_array($ta, CMD_TYPES_DEPOT, true) || (int)($l['quantite_livree'] ?? 0) <= 0) continue;
            if ($ta === 'article' && empty($l['article_id'])) continue;   // saisie libre : rien à débiter
            if ($src) { $depot_map[$lid] = $src; continue; }   // inter-site : le site fournisseur, quoi qu'envoie l'écran
            $dep = (int)($l['depot_id'] ?? 0) ?: $depot_source_id;
            if (!$dep) json_response(false, "Choisissez d'où sort « " . ($l['libelle'] ?? 'la ligne') . " » (entrepôt ou magasin).");
            if (!in_array($dep, $depots_ok, true)) json_response(false, 'Dépôt source invalide pour « ' . ($l['libelle'] ?? '') . ' ».');
            $depot_map[$lid] = $dep;
        }

        db_begin();
        try {
            // La commande passe « En livraison » en premier, sous condition de
            // son statut : de deux envois simultanés (double clic, renvoi
            // après une erreur réseau), le second attend le verrou de la ligne
            // puis échoue ici, avant d'avoir débité le dépôt.
            $maj = db_query("UPDATE commandes SET statut='en_cours_livraison' WHERE id=? AND statut='en_attente_livraison'", [$cmd_id]);
            if ($maj->rowCount() !== 1) throw new Exception('Cette commande vient déjà d\'être expédiée.');
            // Bon de distribution : un par expédition de commande, numéroté
            // d'après elle — le tirage au hasard (rand 1-999 par jour) heurtait
            // l'index unique dès quelques dizaines d'expéditions.
            $num_dist = 'DS-' . $cmd['numero_commande'];
            db_query(
                "INSERT INTO distributions_site (numero_distribution,commande_id,site_id,date_distribution,statut,notes,created_by,expedie_at)
                 VALUES (?,?,?,?,'en_cours_livraison',?,?,NOW())",
                [$num_dist,$cmd_id,$cmd['site_id'],date('Y-m-d'),$notes_liv,$user['id']]
            );
            $dist_id = (int)db_last_id();

            // Lignes issues d'un arbitrage « stock » (ach_basculer_vers_commande()) :
            // un écart justifié ici doit remonter vers la FEB d'origine, sinon
            // elle garde silencieusement l'ancienne quantité demandée alors que
            // c'est cette ligne-ci qui fait foi sur ce qui a réellement été servi.
            $feb_ligne_map = array_column(
                db_fetch_all("SELECT id, feb_ligne_id FROM commande_lignes WHERE commande_id=? AND feb_ligne_id IS NOT NULL", [$cmd_id]),
                'feb_ligne_id', 'id'
            );

            foreach ($lignes_liv as $l) {
                $q_liv = (int)$l['quantite_livree'];
                db_query(
                    "UPDATE commande_lignes SET quantite_livree=?,motif_ecart=? WHERE id=? AND commande_id=?",
                    [$q_liv, $l['motif_ecart']??null, (int)$l['ligne_id'], $cmd_id]
                );
                $feb_ligne_id = $feb_ligne_map[(int)$l['ligne_id']] ?? null;
                if ($feb_ligne_id && $q_liv !== (int)$l['quantite']) {
                    db_query("UPDATE feb_lignes SET quantite=? WHERE id=?", [$q_liv, $feb_ligne_id]);
                    audit_log($user['id'], 'UPDATE', 'achats', $feb_ligne_id,
                        "Quantité ajustée à $q_liv (écart de livraison de la commande {$cmd['numero_commande']})");
                }
                // Ligne de distribution
                if ($q_liv > 0) {
                    // type_article vient de la base (voir commentaire plus haut),
                    // jamais du article_id envoyé par le client : pour une ligne
                    // bobine, cet id désigne un TYPE de bobine
                    // (op_types_bobines), pas un articles.id — le traiter comme
                    // un article déciderait le stock d'un article sans rapport.
                    $ta = $type_article_map[(int)($l['ligne_id'] ?? 0)] ?? '';
                    db_query(
                        "INSERT INTO distribution_lignes (distribution_id,article_id,commande_ligne_id,libelle,quantite_envoyee,unite,statut)
                         VALUES (?,?,?,?,?,?,'en_cours_livraison')",
                        [$dist_id, $ta === 'article' ? ($l['article_id']??null) : null, (int)$l['ligne_id'],
                         $l['libelle']??'', $q_liv, $l['unite']??'unité']
                    );
                    // Débit du dépôt choisi pour la ligne (entrepôt ou magasin),
                    // contrepartie du crédit fait au site à la réception.
                    // Bloquant : mieux vaut arrêter l'expédition que sortir du
                    // stock d'un dépôt qui ne l'a pas. La règle par type
                    // (article + stock_global, rivet, PMMA compté en unités)
                    // est celle de rcp_mouvement() (includes/reception_commande.php),
                    // la même que pour la réception et la remise en stock d'un
                    // écart. La ligne vient de la base, jamais du client : un
                    // article_id ou un libellé forgé ne choisit pas le stock débité.
                    $depot_ligne = $depot_map[(int)($l['ligne_id'] ?? 0)] ?? 0;
                    if ($depot_ligne) {
                        db_query("UPDATE commande_lignes SET depot_source_id=? WHERE id=?", [$depot_ligne, (int)$l['ligne_id']]);
                        $ldb   = $lignes_db[(int)$l['ligne_id']];
                        $dispo = rcp_stock($ldb, $depot_ligne, true);
                        if ($dispo !== null) {
                            $besoin = rcp_unites($ldb, $q_liv);
                            if ($dispo < $besoin)
                                throw new Exception("Stock insuffisant pour « {$ldb['libelle']} » "
                                    . ($src ? "chez $src_nom" : "au dépôt choisi") . " : $dispo disponible(s), $besoin requis.");
                            // Stock central (articles) : seulement pour un dépôt, pas pour un site.
                            rcp_mouvement($ldb, $depot_ligne, -$q_liv, !$src);
                        }
                    }
                }
            }

            // Bobines choisies par le GSB : elles quittent l'entrepôt (mouvement
            // tracé) mais ne passent au site qu'à la réception.
            foreach ($bob_par_ligne as $_bobs) {
                foreach ($_bobs as $_b) {
                    // Inter-site : la bobine doit être encore chez le fournisseur,
                    // hors de tout point pas encore validé (garde-fou du choix,
                    // revérifié au moment où elle part).
                    if ($src && !db_fetch_value(
                            "SELECT 1 FROM op_bobines b WHERE b.id=? AND b.site_id=? AND b.statut IN ('en_stock','en_cours')
                               AND NOT EXISTS (SELECT 1 FROM op_films_utilises fu JOIN op_points_journaliers p ON p.id = fu.point_id
                                               WHERE fu.bobine_id = b.id AND p.statut <> 'valide')", [$_b['id'], $src]))
                        throw new Exception("Bobine {$_b['numero']} : plus disponible chez $src_nom (déplacée, ou saisie dans un point pas encore validé). Faites refaire le choix.");
                    $_st = (int)db_fetch_value("SELECT stock_systeme FROM op_bobines WHERE id=?", [$_b['id']]);
                    db_query("INSERT INTO mouvements_bobines (bobine_id,type,quantite,stock_avant,stock_apres,motif,created_by)
                              VALUES (?,?,?,?,?,?,?)",
                        [$_b['id'], 'transfert', 0, $_st, $_st,
                         $src ? "Enlevée chez $src_nom par $chauffeur — commande inter-site {$cmd['numero_commande']} (en attente de réception)"
                              : "Expédiée via commande {$cmd['numero_commande']} (en attente de réception)", $user['id']]);
                    // Films du rouleau à l'expédition : base du livré, relue à
                    // la réception pour chiffrer un rouleau manquant.
                    if (db_colonne_existe('commande_ligne_bobines', 'films_expedies'))
                        db_query("UPDATE commande_ligne_bobines SET films_expedies=?
                                  WHERE commande_id=? AND bobine_id=? AND statut='assigne'",
                            [$src ? (int)db_fetch_value("SELECT films_restants FROM op_bobines WHERE id=?", [$_b['id']]) : $_st,
                             $cmd_id, $_b['id']]);
                }
            }
            db_query(
                "UPDATE commandes SET statut='en_cours_livraison',livraison_par=?,livraison_at=NOW(),notes_livraison=?,depot_source_id=? WHERE id=?",
                // Un seul dépôt pour toute la commande : on le garde aussi ici ;
                // plusieurs : le détail est sur chaque ligne.
                [$user['id'],$notes_liv,$src ?: (count(array_unique($depot_map)) === 1 ? reset($depot_map) : null),$cmd_id]
            );
            if ($src) {
                db_query("UPDATE commandes SET chauffeur=? WHERE id=?", [$chauffeur, $cmd_id]);
                foreach (cis_coordinateurs($src) as $_uid)
                    notif_create('info', "🚚 Commande {$cmd['numero_commande']} : enlèvement",
                        "Le chauffeur $chauffeur vient enlever la commande inter-site. Remettez-lui la marchandise et signez le bon de livraison.",
                        $_uid, '/pages/commandes.php');
            }

            // Notifier coordinateur
            $coords = db_fetch_all(
                "SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id
                 WHERE r.slug='coordinateur_site' AND u.site_id=? AND u.actif=1",[$cmd['site_id']]
            );
            foreach ($coords as $c) {
                db_query("INSERT INTO notifications (user_id,type,titre,message,lien) VALUES (?,?,?,?,?)",
                    [$c['id'],'info',"🚚 Commande {$cmd['numero_commande']} expédiée",
                     "Votre commande est en route. Confirmez la réception à l'arrivée.",
                     '/pages/commandes.php']);
            }
            audit_log($user['id'],'UPDATE','commandes',$cmd_id,"Livraison émise — bon $num_dist" . ($src ? " — enlèvement chez $src_nom, chauffeur $chauffeur" : ''));
            db_commit();
            json_response(true, 'Livraison émise. Coordinateur notifié.');
        } catch(Exception $e){ db_rollback(); json_response(false,$e->getMessage()); }
    }

    // ══ Préparation, livreur, livraison (includes/commande_flux.php) ══

    // ── Préparer : répartition (gestionnaire) et quantités préparées, ligne par ligne
    if ($action === 'preparer') {
        if (!$flux_ok) json_response(false, 'Migration commandes_preparation_livreur non jouée sur cette base.');
        $cmd_id = (int)($_POST['cmd_id'] ?? 0);
        $saisie = [];
        foreach ((array)json_decode($_POST['lignes'] ?? '[]', true) as $s)
            if (isset($s['ligne_id'])) $saisie[(int)$s['ligne_id']] = $s;
        $depots_ok = array_map('intval', array_column($depots_list, 'id'));
        $faites = 0; $prete = false; $a_prevenir = [];
        db_begin();
        try {
            $cmd = db_fetch_one("SELECT * FROM commandes WHERE id=? FOR UPDATE", [$cmd_id]);
            if (!$cmd || $cmd['statut'] !== 'en_attente_livraison') throw new Exception('Commande introuvable ou plus à préparer.');
            if (!empty($cmd['site_source_id']) && empty($cmd['accepte_at'])) throw new Exception('Le site fournisseur doit d\'abord accepter la sortie diverse.');
            $bobs = cmdbob_par_ligne($cmd_id);
            foreach (db_fetch_all("SELECT * FROM commande_lignes WHERE commande_id=? ORDER BY id FOR UPDATE", [$cmd_id]) as $l) {
                $s = $saisie[(int)$l['id']] ?? null;
                if (!$s || $l['statut_ligne'] !== 'valide') continue;
                // 1. Répartition : le gestionnaire choisit le dépôt d'une ligne pas encore préparée.
                if (array_key_exists('depot_id', $s) && ($is_gestionnaire || $est_admin) && empty($cmd['site_source_id'])
                    && cflux_ligne_a_depot($l) && empty($l['prepare_at'])) {
                    $dep = (int)$s['depot_id'];
                    if (!in_array($dep, $depots_ok, true)) throw new Exception("Choisissez d'où sort « {$l['libelle']} » (entrepôt ou magasin).");
                    if ($dep === (int)$cmd['site_id']) throw new Exception("« {$l['libelle']} » ne peut pas sortir du dépôt qui la reçoit.");
                    if ($dep !== (int)cflux_depot_ligne($cmd, $l) && !empty($bobs[(int)$l['id']]))
                        throw new Exception("Les bobines de « {$l['libelle']} » sont déjà choisies à " . (db_fetch_value("SELECT nom FROM sites WHERE id=?", [cflux_depot_ligne($cmd, $l)]) ?? 'son dépôt')
                            . " : faites refaire le choix avant de changer de dépôt.");
                    if ($dep !== (int)$l['depot_source_id']) {
                        db_query("UPDATE commande_lignes SET depot_source_id=? WHERE id=?", [$dep, (int)$l['id']]);
                        $l['depot_source_id'] = $dep;
                        if (cflux_preparateur($cmd, $l) === 'entrepot') $a_prevenir[$dep][] = $l['libelle'];
                    }
                }
                // 2. Préparation : la quantité qui partira.
                if (empty($s['preparer']) || (int)$l['quantite'] <= 0) continue;
                if (!cflux_peut_preparer($cmd, $l, $ctx_prep))
                    throw new Exception("« {$l['libelle']} » est préparée par " . ['site' => 'le site fournisseur', 'entrepot' => "l'entrepôt ou le gestionnaire de stock", 'magasin' => 'le gestionnaire de stock'][cflux_preparateur($cmd, $l)] . '.');
                if (cflux_ligne_a_depot($l) && !cflux_depot_ligne($cmd, $l)) throw new Exception("Choisissez d'où sort « {$l['libelle']} ».");
                if (cmdbob_est_rouleau($l['type_article'])) {
                    $b = $bobs[(int)$l['id']] ?? [];
                    if (!$b) throw new Exception("Choisissez d'abord les bobines de « {$l['libelle']} ».");
                    $q = cmdbob_qte_livree($l, $b, !empty($cmd['site_source_id']));
                } else {
                    if (!is_numeric($s['quantite'] ?? null)) throw new Exception("Quantité préparée manquante pour « {$l['libelle']} ».");
                    $q = (int)$s['quantite'];
                    if ($q < 0 || $q > (int)$l['quantite']) throw new Exception("« {$l['libelle']} » : préparé $q, entre 0 et {$l['quantite']}.");
                }
                $motif = trim((string)($s['motif'] ?? ''));
                if ($q !== (int)$l['quantite'] && $motif === '')
                    throw new Exception("Justification obligatoire pour « {$l['libelle']} » (commandé {$l['quantite']}, préparé $q).");
                // PMMA : cartons numérotés scannés, réservés à la ligne.
                if ($l['type_article'] === 'pmma') {
                    $_dep_l = cflux_depot_ligne($cmd, $l);
                    $_nums  = array_map('strval', (array)($s['cartons'] ?? []));
                    if ($_dep_l) pmc_preparer_ligne($cmd, $l, (int)$_dep_l, $_nums, $q, (int)$user['id']);
                    elseif ($_nums) throw new Exception("« {$l['libelle']} » : choisissez d'abord d'où elle sort.");
                }
                // Équipements numérotés : ceux qui partent sont scannés et réservés.
                if (ceq_pret() && ceq_categorie_ligne($l))
                    ceq_preparer_ligne($l, (array)($s['equipements'] ?? []), $q);
                db_query("UPDATE commande_lignes SET quantite_livree=?, motif_ecart=?, prepare_par=?, prepare_at=NOW() WHERE id=?",
                    [$q, $q !== (int)$l['quantite'] ? $motif : null, $user['id'], (int)$l['id']]);
                $faites++;
            }
            foreach ($a_prevenir as $dep => $libs)
                foreach (cflux_users_role(CFLUX_ROLE_ENTREPOT, (int)$dep) as $u)
                    notif_create('info', "📦 Commande {$cmd['numero_commande']} à préparer",
                        count($libs) . " ligne(s) à préparer à l'entrepôt : " . implode(', ', $libs) . '.', (int)$u['id'], '/pages/commandes.php');
            if ($faites) audit_log($user['id'], 'UPDATE', 'commandes', $cmd_id, "$faites ligne(s) préparée(s)");
            $prete = cflux_verifier_prete($cmd_id);
            db_commit();
        } catch (Exception $e) { db_rollback(); json_response(false, $e->getMessage()); }
        json_response(true, ($faites ? "$faites ligne(s) préparée(s)." : 'Répartition enregistrée.')
            . ($prete ? ($livreur_ok ? ' La commande est prête à enlever : le gestionnaire de stock va désigner le livreur.'
                                     : ' La commande est prête : le gestionnaire de stock l\'expédiera' . ($autor_actif ? ' après l\'accord de l\'Administration.' : '.')) : ''), ['prete' => $prete]);
    }

    // ── Partager une ligne entre dépôts (gestionnaire de stock) : une partie
    //    sort du magasin, une autre de l'entrepôt. La ligne est découpée en
    //    lignes sœurs, une par dépôt ; la préparation, le débit de chaque dépôt
    //    à l'enlèvement, le bon de livraison et la réception suivent ensuite
    //    chaque ligne comme avant. Les lignes sœurs (même article, pas encore
    //    préparées) sont reprises ensemble : refaire le partage les regroupe
    //    ou les redécoupe. Une sortie diverse se décide à part (bouton dédié).
    if ($action === 'partager_depots') {
        if (!$flux_ok) json_response(false, 'Migration commandes_preparation_livreur non jouée sur cette base.');
        if (!$is_gestionnaire && !$est_admin) json_response(false, 'Accès refusé — Gestionnaire Stock requis.');
        $ligne_id  = (int)($_POST['ligne_id'] ?? 0);
        $rep       = json_decode((string)($_POST['repartition'] ?? ''), true);
        $depots_ok = array_map('intval', array_column($depots_list, 'id'));
        if (!is_array($rep)) json_response(false, 'Répartition invalide.');
        $parts = [];
        foreach ($rep as $r) {
            $d = (int)($r['depot_id'] ?? 0);
            $q = $r['quantite'] ?? 0;
            if (!is_numeric($q) || (int)$q != $q || (int)$q < 0) json_response(false, 'Quantité invalide : un nombre entier, 0 ou plus.');
            if ((int)$q === 0) continue;
            if (!in_array($d, $depots_ok, true)) json_response(false, 'Dépôt invalide.');
            if (isset($parts[$d])) json_response(false, 'Un même dépôt est indiqué deux fois.');
            $parts[$d] = (int)$q;
        }
        if (!$parts) json_response(false, "Indiquez ce qui sort d'au moins un dépôt.");
        $a_prevenir = []; $resume = [];
        db_begin();
        try {
            $l   = db_fetch_one("SELECT * FROM commande_lignes WHERE id=? FOR UPDATE", [$ligne_id]);
            $cmd = $l ? db_fetch_one("SELECT * FROM commandes WHERE id=? FOR UPDATE", [(int)$l['commande_id']]) : null;
            if (!$cmd || $cmd['statut'] !== 'en_attente_livraison') throw new Exception('Commande introuvable ou plus à préparer.');
            if (!empty($cmd['site_source_id'])) throw new Exception("Une sortie diverse part du site fournisseur, pas d'un dépôt.");
            if (isset($parts[(int)$cmd['site_id']])) throw new Exception("La ligne ne peut pas sortir du dépôt qui la reçoit.");
            if ($l['statut_ligne'] !== 'valide' || (int)$l['quantite'] <= 0 || !cflux_ligne_a_depot($l))
                throw new Exception("Cette ligne ne se partage pas entre dépôts (elle ne sort d'aucun stock suivi).");
            if (!empty($l['prepare_at'])) throw new Exception("« {$l['libelle']} » est déjà préparée : rouvrez la préparation avant de la partager.");
            $soeurs = db_fetch_all(
                "SELECT * FROM commande_lignes
                  WHERE commande_id=? AND statut_ligne='valide' AND prepare_at IS NULL AND quantite > 0
                    AND type_article=? AND article_id <=> ? AND libelle=? AND unite=? AND prix_unitaire=?
                    AND feb_ligne_id <=> ? AND ligne_origine_id <=> ?
                  ORDER BY id FOR UPDATE",
                [(int)$cmd['id'], $l['type_article'], $l['article_id'], $l['libelle'], $l['unite'], $l['prix_unitaire'],
                 $l['feb_ligne_id'], $l['ligne_origine_id']]);
            foreach ($soeurs as $s)
                if (cmdbob_est_rouleau($l['type_article']) && cmdbob_ligne_a_bobines((int)$s['id']))
                    throw new Exception("Des bobines sont déjà choisies pour « {$l['libelle']} » : faites refaire le choix avant de la partager.");
            $total = array_sum(array_map(fn($s) => (int)$s['quantite'], $soeurs));
            if (array_sum($parts) !== $total)
                throw new Exception('Les dépôts totalisent ' . array_sum($parts) . " {$l['unite']} : il en faut $total, ni plus ni moins."
                    . ' Un manque se justifie ensuite à la préparation.');
            $i = 0;
            foreach ($parts as $d => $q) {
                $s = $soeurs[$i++] ?? null;
                if ($s) {
                    db_query("UPDATE commande_lignes SET quantite=?, depot_source_id=? WHERE id=?", [$q, $d, (int)$s['id']]);
                    $avant = (int)$s['depot_source_id'];
                } else {
                    db_query("INSERT INTO commande_lignes (commande_id,type_article,article_id,libelle,quantite,unite,prix_unitaire,statut_ligne,
                                                          motif_modification,feb_ligne_id,depot_source_id,ligne_origine_id)
                              VALUES (?,?,?,?,?,?,?,'valide',?,?,?,?)",
                        [(int)$cmd['id'], $l['type_article'], $l['article_id'], $l['libelle'], $q, $l['unite'], $l['prix_unitaire'],
                         $l['motif_modification'], $l['feb_ligne_id'], $d, $l['ligne_origine_id']]);
                    $avant = 0;
                }
                if ($avant !== $d && cflux_preparateur($cmd, ['type_article' => $l['type_article'], 'depot_source_id' => $d]) === 'entrepot')
                    $a_prevenir[$d][] = "$q {$l['unite']} de « {$l['libelle']} »";
                $resume[] = "$q à " . (db_fetch_value("SELECT nom FROM sites WHERE id=?", [$d]) ?? "#$d");
            }
            // Lignes sœurs en trop : supprimées, sauf si une sortie diverse ou
            // une reprise y renvoie (gardées à zéro, comme une ligne entièrement
            // servie par sortie diverse).
            foreach (array_slice($soeurs, $i) as $s) {
                if (db_fetch_value("SELECT 1 FROM commande_lignes WHERE ligne_origine_id=? LIMIT 1", [(int)$s['id']]))
                    db_query("UPDATE commande_lignes SET quantite=0 WHERE id=?", [(int)$s['id']]);
                else
                    db_query("DELETE FROM commande_lignes WHERE id=?", [(int)$s['id']]);
            }
            foreach ($a_prevenir as $dep => $libs)
                foreach (cflux_users_role(CFLUX_ROLE_ENTREPOT, (int)$dep) as $u)
                    notif_create('info', "📦 Commande {$cmd['numero_commande']} à préparer",
                        "À préparer à l'entrepôt : " . implode(', ', $libs) . '.', (int)$u['id'], '/pages/commandes.php');
            audit_log($user['id'], 'UPDATE', 'commandes', (int)$cmd['id'], "« {$l['libelle']} » répartie entre dépôts : " . implode(', ', $resume));
            db_commit();
        } catch (Exception $e) { db_rollback(); json_response(false, $e->getMessage()); }
        json_response(true, (count($parts) > 1 ? 'Ligne partagée : ' : 'Ligne regroupée : ') . implode(', ', $resume) . '.');
    }

    // ── Désigner (ou changer) le livreur d'une commande prête
    if ($action === 'affecter_livreur') {
        if (!$flux_ok) json_response(false, 'Migration commandes_preparation_livreur non jouée sur cette base.');
        if (!$livreur_ok) json_response(false, "L'étape livreur est en attente (Administration → Réglages) : expédiez la commande vous-même.");
        if (!$is_gestionnaire && !$est_admin) json_response(false, 'Accès refusé — Gestionnaire Stock requis.');
        $cmd_id = (int)($_POST['cmd_id'] ?? 0);
        $lid    = (int)($_POST['livreur_id'] ?? 0);
        $liv = null;
        foreach (cflux_users_role(CFLUX_ROLE_LIVREUR) as $u) if ((int)$u['id'] === $lid) $liv = $u;
        if (!$liv) json_response(false, 'Livreur introuvable ou inactif.');
        // Sous verrou : un accord donné entre la lecture et l'écriture n'est
        // pas effacé à tort.
        db_begin();
        try {
            $cmd = db_fetch_one("SELECT * FROM commandes WHERE id=? AND statut='prete_enlevement' FOR UPDATE", [$cmd_id]);
            if (!$cmd) throw new Exception('Commande introuvable ou pas prête à enlever.');
            // L'accord du N+1 vaut pour un livreur : un autre livreur le fait
            // retomber. Le même, redésigné, le garde s'il était déjà donné.
            // Commande autorisée pendant la mise en attente du livreur (aucun
            // livreur encore désigné) : l'accord porte sur la commande, il est gardé.
            $garde = !empty($cmd['enlevement_autorise_at'])
                  && ((int)$cmd['livreur_id'] === $lid || empty($cmd['livreur_id']));
            $a_autoriser = $autor_actif && !$garde;
            // Celui qui désigne le livreur ne peut pas autoriser l'enlèvement.
            db_query("UPDATE commandes SET livreur_id=?, livreur_affecte_at=NOW()" . ($garde ? '' : cflux_sql_sans_autorisation())
                   . ($a_autoriser ? ', enlevement_demande_par=?' : '') . " WHERE id=?",
                $a_autoriser ? [$lid, $user['id'], $cmd_id] : [$lid, $cmd_id]);
            db_commit();
        } catch (Exception $e) { db_rollback(); json_response(false, $e->getMessage()); }
        $src = (int)($cmd['site_source_id'] ?? 0);
        $ou  = $src ? 'chez ' . (db_fetch_value("SELECT nom FROM sites WHERE id=?", [$src]) ?? 'le site fournisseur') : 'au dépôt';
        $dest = db_fetch_value("SELECT nom FROM sites WHERE id=?", [$cmd['site_id']]) ?? '';
        notif_create('info', "🚚 Commande {$cmd['numero_commande']} à récupérer",
            "Récupérez la commande $ou et livrez-la à $dest."
            . ($a_autoriser ? " Attendez l'autorisation d'un N+1 de l'Administration avant de la récupérer : vous serez prévenu." : ''),
            $lid, '/pages/commandes.php');
        if ($a_autoriser) cflux_demander_autorisation($cmd, $liv['nom'], $dest, [$lid, (int)$user['id']]);
        // Site fournisseur : rien ne se remet au livreur avant l'accord.
        if ($src) foreach (cis_coordinateurs($src) as $_uid)
            notif_create('info', "🚚 Sortie diverse {$cmd['numero_commande']} : enlèvement",
                $a_autoriser
                    ? "{$liv['nom']} viendra la récupérer une fois l'enlèvement autorisé par l'Administration. Ne lui remettez rien avant : vous serez prévenu."
                    : "{$liv['nom']} viendra la récupérer. Remettez-lui la marchandise et signez le bon de livraison.",
                $_uid, '/pages/commandes.php');
        audit_log($user['id'], 'UPDATE', 'commandes', $cmd_id, "Livreur désigné : {$liv['nom']}");
        json_response(true, "{$liv['nom']} est désigné : il est prévenu."
            . ($a_autoriser ? (cflux_n1_administration()
                ? " Un N+1 de l'Administration doit maintenant autoriser l'enlèvement."
                : " Aucun N+1 n'est désigné pour l'Administration (Admin → Départements) : l'administrateur autorise l'enlèvement en attendant.") : ''));
    }

    // ── Autoriser (ou refuser) l'enlèvement : N+1 de l'Administration
    if ($action === 'autoriser_enlevement' || $action === 'refuser_enlevement') {
        if (!$autor_actif) json_response(false, 'Migration commandes_autorisation_enlevement non jouée sur cette base.');
        if (!$autor_ok) json_response(false, "Accès refusé — réservé aux N+1 du département Administration.");
        $cmd_id = (int)($_POST['cmd_id'] ?? 0);
        $liv_vu = (int)($_POST['livreur_id'] ?? 0);   // livreur affiché au N+1 quand il a cliqué
        $refus  = $action === 'refuser_enlevement';
        $motif  = trim((string)($_POST['motif'] ?? ''));
        if ($refus && $motif === '') json_response(false, 'Le motif du refus est obligatoire.');
        if (mb_strlen($motif) > 1000) json_response(false, 'Motif trop long (1 000 caractères au plus).');
        db_begin();
        try {
            $cmd = db_fetch_one("SELECT * FROM commandes WHERE id=? FOR UPDATE", [$cmd_id]);
            if (!$cmd || !cflux_attend_autorisation($cmd))
                throw new Exception("Cette commande n'attend plus d'autorisation (déjà autorisée, livreur retiré ou préparation rouverte) : rechargez la page.");
            if ((int)$cmd['livreur_id'] !== $liv_vu)
                throw new Exception("Le livreur de cette commande a changé : rechargez la page pour voir qui doit la récupérer.");
            if ($_raison = cflux_refus_autorisateur($cmd, $user)) throw new Exception($_raison);
            if ($refus)
                db_query("UPDATE commandes SET enlevement_refus_motif=?, enlevement_refuse_par=?, enlevement_refuse_at=NOW() WHERE id=?",
                    [$motif, $user['id'], $cmd_id]);
            else
                db_query("UPDATE commandes SET enlevement_autorise_par=?, enlevement_autorise_at=NOW(),
                                 enlevement_refus_motif=NULL, enlevement_refuse_par=NULL, enlevement_refuse_at=NULL WHERE id=?",
                    [$user['id'], $cmd_id]);
            audit_log($user['id'], 'UPDATE', 'commandes', $cmd_id, $refus ? "Enlèvement refusé : $motif" : 'Enlèvement autorisé');
            db_commit();
        } catch (Exception $e) { db_rollback(); json_response(false, $e->getMessage()); }
        $nom = trim(($user['prenom'] ?? '') . ' ' . ($user['nom'] ?? ''));
        if ($refus) {
            foreach (array_unique(array_map('intval', users_fonction(FONCTION_MAGASIN))) as $_uid)
                notif_create('info', "⛔ Commande {$cmd['numero_commande']} : enlèvement refusé",
                    "$nom a refusé l'enlèvement (motif : $motif). " . (!empty($cmd['livreur_id'])
                        ? "Corrigez (rouvrez la préparation ou changez de livreur) : l'autorisation sera redemandée."
                        : "Corrigez, puis redemandez l'autorisation depuis la page Commandes (ou rouvrez la préparation)."),
                    $_uid, '/pages/commandes.php');
            json_response(true, "Refus enregistré : le gestionnaire de stock est prévenu.");
        }
        if (!empty($cmd['livreur_id']))
            notif_create('info', "✅ Commande {$cmd['numero_commande']} : enlèvement autorisé",
                "$nom a autorisé l'enlèvement : vous pouvez récupérer la commande.", (int)$cmd['livreur_id'], '/pages/commandes.php');
        if (!empty($cmd['site_source_id']) && !empty($cmd['livreur_id'])) {
            $_liv_nom = db_fetch_value("SELECT CONCAT(prenom,' ',nom) FROM users WHERE id=?", [(int)$cmd['livreur_id']]) ?? 'Le livreur';
            foreach (cis_coordinateurs((int)$cmd['site_source_id']) as $_uid)
                notif_create('info', "✅ Sortie diverse {$cmd['numero_commande']} : enlèvement autorisé",
                    "$_liv_nom peut la récupérer. Remettez-lui la marchandise et signez le bon de livraison.", $_uid, '/pages/commandes.php');
        }
        if (!empty($cmd['site_source_id']) && empty($cmd['livreur_id']))
            foreach (cis_coordinateurs((int)$cmd['site_source_id']) as $_uid)
                notif_create('info', "✅ Sortie diverse {$cmd['numero_commande']} : enlèvement autorisé",
                    "Le gestionnaire de stock va envoyer un chauffeur la récupérer : vous serez prévenu de son nom. Ne remettez rien avant.", $_uid, '/pages/commandes.php');
        foreach (array_unique(array_map('intval', users_fonction(FONCTION_MAGASIN))) as $_uid)
            notif_create('info', "✅ Commande {$cmd['numero_commande']} : enlèvement autorisé",
                "$nom a autorisé l'enlèvement : " . (!empty($cmd['livreur_id']) ? 'le livreur peut la récupérer.' : 'vous pouvez l\'expédier.'), $_uid, '/pages/commandes.php');
        json_response(true, !empty($cmd['livreur_id']) ? "Enlèvement autorisé : le livreur et le gestionnaire de stock sont prévenus."
                                                      : "Enlèvement autorisé : le gestionnaire de stock est prévenu et peut l'expédier.");
    }

    // ── Étape livreur en attente : après un refus corrigé, le gestionnaire
    //    redemande l'accord sans rouvrir la préparation (avec livreur, le
    //    redésigner suffisait). Celui qui redemande ne peut pas autoriser.
    if ($action === 'redemander_autorisation') {
        if (!$autor_actif) json_response(false, 'Migration commandes_autorisation_enlevement non jouée sur cette base.');
        if ($livreur_ok) json_response(false, 'Changez ou redésignez le livreur : l\'autorisation sera redemandée.');
        if (!$is_gestionnaire && !$est_admin) json_response(false, 'Accès refusé — Gestionnaire Stock requis.');
        $cmd_id = (int)($_POST['cmd_id'] ?? 0);
        db_begin();
        try {
            $cmd = db_fetch_one("SELECT * FROM commandes WHERE id=? FOR UPDATE", [$cmd_id]);
            if (!$cmd || $cmd['statut'] !== 'prete_enlevement' || empty($cmd['enlevement_refuse_at']) || !empty($cmd['enlevement_autorise_at']))
                throw new Exception("Cette commande n'a pas d'enlèvement refusé à redemander : rechargez la page.");
            db_query("UPDATE commandes SET enlevement_refus_motif=NULL, enlevement_refuse_par=NULL, enlevement_refuse_at=NULL,
                             enlevement_demande_par=? WHERE id=?", [$user['id'], $cmd_id]);
            audit_log($user['id'], 'UPDATE', 'commandes', $cmd_id, "Autorisation d'enlèvement redemandée après refus");
            cflux_demander_autorisation_expedition($cmd, [(int)$user['id']]);
            db_commit();
        } catch (Exception $e) { db_rollback(); json_response(false, $e->getMessage()); }
        json_response(true, cflux_n1_administration()
            ? "Autorisation redemandée : les N+1 de l'Administration sont prévenus."
            : "Autorisation redemandée : aucun N+1 n'est désigné pour l'Administration, l'administrateur est prévenu.");
    }

    // ── Rouvrir la préparation d'une commande prête (pas encore récupérée)
    if ($action === 'rouvrir_preparation') {
        if (!$flux_ok) json_response(false, 'Migration commandes_preparation_livreur non jouée sur cette base.');
        if (!$is_gestionnaire && !$est_admin) json_response(false, 'Accès refusé — Gestionnaire Stock requis.');
        $cmd_id = (int)($_POST['cmd_id'] ?? 0);
        db_begin();
        try {
            $_avant = db_fetch_one("SELECT * FROM commandes WHERE id=? FOR UPDATE", [$cmd_id]);
            $maj = db_query("UPDATE commandes SET statut='en_attente_livraison', livreur_id=NULL, livreur_affecte_at=NULL" . cflux_sql_sans_autorisation() . " WHERE id=? AND statut='prete_enlevement'", [$cmd_id]);
            if ($maj->rowCount() !== 1) throw new Exception('Commande introuvable, ou déjà récupérée par le livreur.');
            cflux_prevenir_livreur_retire($_avant, 'sa préparation a été rouverte');
            db_query("UPDATE commande_lignes SET prepare_at=NULL, prepare_par=NULL WHERE commande_id=?", [$cmd_id]);
            audit_log($user['id'], 'UPDATE', 'commandes', $cmd_id, 'Préparation rouverte');
            db_commit();
        } catch (Exception $e) { db_rollback(); json_response(false, $e->getMessage()); }
        json_response(true, 'Préparation rouverte : les lignes sont à préparer de nouveau.');
    }

    // ── Étape livreur en attente : le gestionnaire de stock expédie la
    //    commande prête (après l'accord du N+1), les dépôts sont débités et le
    //    site la réceptionne directement. Une commande déjà confiée à un
    //    livreur, pas encore récupérée, lui est retirée.
    if ($action === 'expedier') {
        if (!$flux_ok) json_response(false, 'Migration commandes_preparation_livreur non jouée sur cette base.');
        if ($livreur_ok) json_response(false, 'La commande passe par le livreur : désignez-le.');
        if (!$is_gestionnaire && !$est_admin) json_response(false, 'Accès refusé — Gestionnaire Stock requis.');
        $cmd_id = (int)($_POST['cmd_id'] ?? 0);
        $transporteur = mb_substr(trim(preg_replace('/\s+/u', ' ', (string)($_POST['transporteur'] ?? ''))), 0, 100);
        db_begin();
        try {
            $cmd = db_fetch_one("SELECT * FROM commandes WHERE id=? FOR UPDATE", [$cmd_id]);
            if (!$cmd || $cmd['statut'] !== 'prete_enlevement') throw new Exception('Commande introuvable ou pas prête à expédier.');
            if (!empty($cmd['site_source_id']) && $transporteur === '')
                throw new Exception('Indiquez le chauffeur envoyé chez le site fournisseur.');
            // L'accord est le regard d'une seconde personne : qui l'a donné n'expédie pas.
            if ($autor_actif && (int)($cmd['enlevement_autorise_par'] ?? 0) === (int)$user['id'])
                throw new Exception("Vous avez autorisé l'enlèvement de cette commande : un autre gestionnaire de stock l'expédie.");
            if (!empty($cmd['livreur_id'])) {
                cflux_prevenir_livreur_retire($cmd, 'le gestionnaire de stock l\'expédie directement');
                db_query("UPDATE commandes SET livreur_id=NULL WHERE id=?", [$cmd_id]);
                $cmd['livreur_id'] = null;
            }
            $msg = cflux_enlever($cmd, $user, $transporteur);
            db_commit();
        } catch (Exception $e) { db_rollback(); json_response(false, $e->getMessage()); }
        json_response(true, $msg);
    }

    // ── Le livreur récupère la commande : les dépôts sont débités
    if ($action === 'recuperer') {
        if (!$flux_ok) json_response(false, 'Migration commandes_preparation_livreur non jouée sur cette base.');
        if (!$livreur_ok) json_response(false, "L'étape livreur est en attente : le gestionnaire de stock expédie la commande.");
        $cmd_id = (int)($_POST['cmd_id'] ?? 0);
        db_begin();
        try {
            $cmd = db_fetch_one("SELECT * FROM commandes WHERE id=? FOR UPDATE", [$cmd_id]);
            if (!$cmd || $cmd['statut'] !== 'prete_enlevement') throw new Exception('Commande introuvable ou pas prête à enlever.');
            if (!$est_admin && !($is_livreur && (int)$cmd['livreur_id'] === (int)$user['id']))
                throw new Exception('Seul le livreur désigné récupère cette commande.');
            $msg = cflux_enlever($cmd, $user);
            db_commit();
        } catch (CfluxEnlevementBloque $e) {
            // Le livreur ne peut rien y faire : le gestionnaire est prévenu.
            db_rollback();
            cflux_prevenir_blocage($cmd, $user, $e->getMessage());
            json_response(false, $e->getMessage() . ' Le gestionnaire de stock est prévenu : attendez son retour avant de repartir.');
        } catch (Exception $e) { db_rollback(); json_response(false, $e->getMessage()); }
        json_response(true, $msg);
    }

    // ── Le livreur livre au site, avec la photo du BL signé par le site
    if ($action === 'livrer') {
        if (!$flux_ok) json_response(false, 'Migration commandes_preparation_livreur non jouée sur cette base.');
        $cmd_id = (int)($_POST['cmd_id'] ?? 0);
        $cmd = db_fetch_one("SELECT * FROM commandes WHERE id=? AND statut='en_cours_livraison'", [$cmd_id]);
        if (!$cmd) json_response(false, 'Commande introuvable ou pas en livraison.');
        if (!$est_admin && !($is_livreur && (int)$cmd['livreur_id'] === (int)$user['id']))
            json_response(false, 'Seul le livreur désigné livre cette commande.');
        $up = upload_document('photo_livraison', 'bl', 'photo_livraison_cmd_' . $cmd_id, true);
        if (!$up['success']) json_response(false, $up['message'] === 'Le document bon de livraison est obligatoire.'
            ? 'La photo du bon de livraison signé par le site est obligatoire.' : $up['message']);
        $maj = db_query("UPDATE commandes SET statut='livree_site', livree_at=NOW(), photo_livraison=? WHERE id=? AND statut='en_cours_livraison'",
            [$up['filename'], $cmd_id]);
        if ($maj->rowCount() !== 1) json_response(false, 'Cette commande vient déjà d\'être livrée.');
        foreach (cflux_receptionnaires($cmd) as $uid)
            notif_create('info', "📦 Commande {$cmd['numero_commande']} livrée",
                "Le livreur a livré votre commande : contrôlez-la et réceptionnez-la ligne par ligne.", $uid, '/pages/commandes.php');
        audit_log($user['id'], 'UPDATE', 'commandes', $cmd_id, 'Commande livrée au site (photo du BL signé jointe)');
        json_response(true, cflux_vers_depot($cmd) ? 'Livraison enregistrée. Le gestionnaire de stock va réceptionner la commande au dépôt.'
                                                   : 'Livraison enregistrée. Le chef de site va réceptionner la commande.');
    }

    // ── 4. Réceptionner (coordinateur confirme réception)
    if ($action === 'receptionner') {
        $cmd_id = (int)($_POST['cmd_id'] ?? 0);
        $cmd    = db_fetch_one("SELECT * FROM commandes WHERE id=? AND statut IN ('en_cours_livraison','livree_site')",[$cmd_id]);
        if (!$cmd) json_response(false,'Commande introuvable ou statut incorrect.');
        // Confiée à un livreur : elle se réceptionne une fois livrée.
        // Étape livreur en attente : le site réceptionne sans attendre le livreur.
        if ($cmd['statut'] === 'en_cours_livraison' && !empty($cmd['livreur_id']) && $livreur_ok)
            json_response(false, 'Le livreur n\'a pas encore confirmé la livraison de cette commande.');
        // La réception se fait sur le site qui reçoit : pas par le gestionnaire
        // qui vient d'expédier. Un dépôt (réapprovisionnement) n'a pas de
        // coordinateur : le gestionnaire de stock le réceptionne.
        if (cflux_vers_depot($cmd)) {
            if (!$is_gestionnaire && !$est_admin && !cflux_magasinier_receptionne($cmd, $user))
                json_response(false, 'Seul le gestionnaire de stock (ou le magasinier de l\'entrepôt destinataire) réceptionne une commande destinée à un dépôt.');
        } else {
            if (!$is_coord) json_response(false,'Seul le coordinateur du site destinataire peut réceptionner la commande.');
            if ($cmd['site_id'] != $site_force) json_response(false,'Accès refusé.');
        }
        if (!db_colonne_existe('commandes', 'bl_reception'))
            json_response(false, "Migration commandes_bl_reception non jouée sur cette base.");
        // Déclaration ligne par ligne (includes/reception_commande.php) :
        // contrôlée avant l'envoi du fichier, pour ne pas garder un bon de
        // livraison d'une réception refusée. Sans la migration, tout le livré
        // est réputé reçu, comme avant.
        $plan_rec = [];
        if (rcp_disponible()) {
            $saisie = [];
            foreach ((array)json_decode($_POST['reception'] ?? '[]', true) as $s)
                if (isset($s['ligne_id'])) $saisie[(int)$s['ligne_id']] = $s;
            try { $plan_rec = rcp_preparer($cmd_id, $saisie); }
            catch (Exception $e) { json_response(false, $e->getMessage()); }
        }
        // Bon de livraison signé, en PDF, obligatoire pour réceptionner — sauf
        // si le livreur a déjà joint la photo du BL signé.
        $up = upload_document('bl_reception', 'bl', 'bl_reception_cmd_' . $cmd_id, empty($cmd['photo_livraison']));
        if (!$up['success']) json_response(false, $up['message']);
        if ($up['filename'] && !str_ends_with($up['filename'], '.pdf')) {
            upload_delete($up['filename'], 'bl');
            json_response(false, 'Le bon de livraison doit être un fichier PDF.');
        }
        db_begin();
        try {
            // Sous condition du statut : de deux envois simultanés (double
            // clic, renvoi après une erreur réseau), un seul crédite le site.
            $maj = db_query("UPDATE commandes SET statut='recu',recu_par=?,recu_at=NOW(),bl_reception=?
                             WHERE id=? AND statut IN ('en_cours_livraison','livree_site')",[$user['id'],$up['filename'],$cmd_id]);
            if ($maj->rowCount() !== 1) throw new Exception('Cette commande vient déjà d\'être réceptionnée.');
            // BL signé archivé dans la base (le disque de Render est effacé à
            // chaque déploiement) ; le fichier temporaire est supprimé après.
            $bl_en_base = blc_disponible() && $up['filename'];
            if ($bl_en_base) blc_enregistrer($cmd_id, UPLOAD_BL_DIR . $up['filename'], $up['filename'], (int)$user['id']);
            // Quantités reçues et écarts d'abord : les rouleaux non reçus
            // sortent de la liste 'assigne' et ne passent donc pas au site.
            $nb_ecarts_rec = $plan_rec ? rcp_appliquer($cmd_id, $plan_rec, (int)$user['id']) : 0;
            // Cartons de PMMA numérotés : reçus sur le site, sauf ceux décochés.
            $nb_cart_rec = pmc_receptionner($cmd, $plan_rec, (int)$user['id']);
            // Équipements numérotés : affectés au site, sauf ceux décochés.
            $nb_eq_rec = ceq_receptionner($cmd, $plan_rec);
            // Le site est crédité du reçu déclaré (à défaut, du livré).
            $q_rec = rcp_disponible() ? 'COALESCE(cl.quantite_recue, cl.quantite_livree)' : 'cl.quantite_livree';
            // Bobines des lignes « bobine » : elles passent au site maintenant,
            // EN STOCK (passage en utilisation par une demande d'utilisation).
            $site_nom_rec = db_fetch_value("SELECT nom FROM sites WHERE id=?", [$cmd['site_id']]) ?? "site #{$cmd['site_id']}";
            $nb_bob_rec = 0;
            foreach (cmdbob_par_ligne($cmd_id) as $_bobs) {
                foreach ($_bobs as $_b) {
                    $nb_bob_rec++;
                    $_st = (int)db_fetch_value("SELECT stock_systeme FROM op_bobines WHERE id=?", [$_b['id']]);
                    db_query("UPDATE op_bobines SET site_id=?, statut='en_stock' WHERE id=?", [$cmd['site_id'], $_b['id']]);
                    db_query("INSERT INTO mouvements_bobines (bobine_id,type,quantite,stock_avant,stock_apres,motif,created_by)
                              VALUES (?,?,?,?,?,?,?)",
                        [$_b['id'], 'transfert', 0, $_st, $_st,
                         "Réception $site_nom_rec — commande {$cmd['numero_commande']}", $user['id']]);
                }
            }
            if (cmdbob_actif())
                db_query("UPDATE commande_ligne_bobines SET statut='recu' WHERE commande_id=? AND statut='assigne'", [$cmd_id]);
            db_query("UPDATE distribution_lignes dl
                      JOIN distributions_site ds ON ds.id=dl.distribution_id
                      SET dl.statut='livre'
                      WHERE ds.commande_id=?",[$cmd_id]);
            db_query("UPDATE distributions_site SET statut='livre',recu_at=NOW(),recu_par=?
                      WHERE commande_id=?",[$user['id'],$cmd_id]);
            // Crédit du site, du reçu déclaré (à défaut, du livré). Le débit
            // du dépôt a eu lieu à l'expédition ; ici, on ne crédite que le
            // site destinataire, par la même règle (rcp_mouvement() : rivet
            // d'après le libellé, PMMA ramené au catalogue et compté en
            // unités). Liste blanche des types : pour une bobine ou un
            // équipement, article_id désigne une autre table et ne doit pas
            // créditer un article sans rapport.
            $nb_art = $nb_riv = $nb_pmma = $nb_equip_op = 0;
            foreach (db_fetch_all(
                "SELECT cl.*, {$q_rec} AS qte FROM commande_lignes cl
                 WHERE cl.commande_id=? AND cl.type_article IN ('article','rivet','pmma') AND {$q_rec} > 0",
                [$cmd_id]) as $lr) {
                if ($lr['type_article'] === 'article') {
                    if (!$lr['article_id']) continue;
                    $nb_art++;
                    // Matériel et outillage industriel, consommables
                    // informatiques : une fiche d'équipement (opérationnel /
                    // informatique) par unité sur le site, pas du stock d'articles.
                    // Un dépôt (réapprovisionnement, transfert) le garde en stock d'articles.
                    if (art_categorie_equipement((int)$lr['article_id']) && !cis_est_depot((int)$cmd['site_id'])) {
                        $nb_equip_op += count(art_creer_equipements((int)$lr['article_id'], (int)$cmd['site_id'],
                            (int)$lr['qte'], (int)$user['id'], "Reçu via la commande {$cmd['numero_commande']}"));
                        continue;
                    }
                } elseif ($lr['type_article'] === 'rivet') {
                    $nb_riv++;
                } else {
                    $nb_pmma++;
                }
                // Dépôt réapprovisionné : le stock central des articles suit (le
                // site fournisseur, lui, n'en faisait pas partie).
                rcp_mouvement($lr, (int)$cmd['site_id'], (int)$lr['qte'], cis_est_depot((int)$cmd['site_id']));
            }
            audit_log($user['id'],'UPDATE','commandes',$cmd_id,"Réception confirmée par " . (cflux_vers_depot($cmd) ? 'le gestionnaire de stock (dépôt)' : 'coordinateur')
                . ($nb_ecarts_rec ? " — $nb_ecarts_rec manque(s) déclaré(s)" : ''));
            if ($nb_ecarts_rec)
                rcp_notifier_ecarts($cmd, $nb_ecarts_rec,
                    (bool)array_filter($plan_rec, fn($p) => !empty($p['bobines_manquantes'])));
            db_commit();
            // Archivé en base : la copie sur le disque (publique par son adresse) part.
            if ($bl_en_base) upload_delete($up['filename'], 'bl');
            $msg = sprintf(
                'Réception confirmée ✅ | Articles: %d | Rivets: %d | PMMA: %d',
                $nb_art, $nb_riv, $nb_pmma
            );
            if ($nb_bob_rec > 0)
                $msg .= " | Bobines : $nb_bob_rec, " . (cflux_vers_depot($cmd) ? "en stock à $site_nom_rec" : "en stock sur le site (demande d'utilisation pour les utiliser)");
            if ($nb_equip_op > 0)
                $msg .= " | Équipements créés : $nb_equip_op";
            if ($nb_cart_rec > 0)
                $msg .= " | Cartons de PMMA : $nb_cart_rec, en stock sur le site";
            if ($nb_eq_rec > 0)
                $msg .= " | Équipements : $nb_eq_rec, affectés au site";
            if ($nb_ecarts_rec > 0)
                $msg .= " | ⚠️ $nb_ecarts_rec manque(s) signalé(s) au gestionnaire de stock";
            json_response(true, $msg);
        } catch(Exception $e){
            db_rollback();
            // Réception refusée : le bon de livraison envoyé ne sert à rien.
            if ($up['filename']) upload_delete($up['filename'], 'bl');
            json_response(false,$e->getMessage());
        }
    }

    // ── Lignes à déclarer dans la fenêtre de réception (coordinateur)
    if ($action === 'get_reception') {
        $cmd_id = (int)($_POST['cmd_id'] ?? 0);
        $cmd    = db_fetch_one("SELECT * FROM commandes WHERE id=? AND statut IN ('en_cours_livraison','livree_site')", [$cmd_id]);
        if (!$cmd) json_response(false, 'Commande introuvable ou statut incorrect.');
        if (cflux_vers_depot($cmd) ? (!$is_gestionnaire && !$est_admin && !cflux_magasinier_receptionne($cmd, $user)) : (!$is_coord || $cmd['site_id'] != $site_force))
            json_response(false, 'Accès refusé.');
        json_response(true, '', ['par_ligne' => rcp_disponible(), 'lignes' => rcp_lignes_a_recevoir($cmd_id)]);
    }

    // ── Trancher les écarts de réception (gestionnaire de stock ; GSB pour les rouleaux)
    if ($action === 'traiter_ecarts') {
        $peut_art = $is_gestionnaire;
        $peut_rlx = $is_gsb;
        if (!$peut_art && !$peut_rlx) json_response(false, 'Accès refusé.');
        $decisions = json_decode($_POST['decisions'] ?? '{}', true);
        try {
            $r = rcp_traiter((int)($_POST['cmd_id'] ?? 0), is_array($decisions) ? $decisions : [],
                trim($_POST['notes'] ?? ''), $user, $peut_art, $peut_rlx);
        } catch (Exception $e) { json_response(false, $e->getMessage()); }
        json_response(true, 'Écarts traités : ' . $r['resume'] . '.', $r);
    }

    // ── Annuler commande en_attente
    if ($action === 'annuler') {
        $cmd_id = (int)($_POST['cmd_id'] ?? 0);
        // Réapprovisionnement d'un dépôt : le gestionnaire de stock l'annule
        // tant qu'il n'a pas quitté le site fournisseur (motif obligatoire,
        // bobines réservées libérées, site et livreur prévenus).
        $cmd_re = db_fetch_one("SELECT * FROM commandes WHERE id=? AND statut IN ('en_attente_livraison','prete_enlevement')", [$cmd_id]);
        $_transfert = $cmd_re && $flux_ok && cflux_est_transfert_depots($cmd_re);
        if ($cmd_re && (cflux_est_reappro($cmd_re) || $_transfert)) {
            if (!$is_gestionnaire && !$est_admin) json_response(false, 'Accès refusé — Gestionnaire Stock requis.');
            $motif = trim($_POST['motif'] ?? '');
            if ($motif === '') json_response(false, "Le motif de l'annulation est obligatoire.");
            db_begin();
            try {
                // Sous condition du statut : un enlèvement fait entre-temps l'emporte.
                $maj = db_query("UPDATE commandes SET statut='annule', motif_rejet_global=? WHERE id=? AND statut IN ('en_attente_livraison','prete_enlevement')",
                    ["Réapprovisionnement annulé : $motif", $cmd_id]);
                if ($maj->rowCount() !== 1) throw new Exception("Ce réapprovisionnement vient de quitter " . ($_transfert ? 'le dépôt' : 'le site') . " : il ne peut plus être annulé.");
                if (cmdbob_actif()) db_query("DELETE FROM commande_ligne_bobines WHERE commande_id=? AND statut='assigne'", [$cmd_id]);
                // Transfert : le magasinier de l'entrepôt de départ remet en place ce qu'il a préparé.
                $_prev = $_transfert ? [] : cis_coordinateurs((int)$cmd_re['site_source_id']);
                if ($_transfert)
                    foreach (db_fetch_all("SELECT DISTINCT depot_source_id FROM commande_lignes WHERE commande_id=? AND depot_source_id IS NOT NULL", [$cmd_id]) as $_d)
                        $_prev = array_merge($_prev, array_map('intval', array_column(cflux_users_role(CFLUX_ROLE_ENTREPOT, (int)$_d['depot_source_id']), 'id')));
                foreach (array_unique($_prev) as $_uid)
                    notif_create('info', "Sortie diverse {$cmd_re['numero_commande']} annulée",
                        "Le gestionnaire de stock annule le réapprovisionnement : rien ne part, remettez en place ce qui était préparé. Motif : $motif",
                        $_uid, '/pages/commandes.php');
                if ($flux_ok) cflux_prevenir_livreur_retire($cmd_re, 'le réapprovisionnement est annulé');
                audit_log($user['id'], 'UPDATE', 'commandes', $cmd_id, "Réapprovisionnement annulé — motif : $motif");
                db_commit();
            } catch (Exception $e) { db_rollback(); json_response(false, $e->getMessage()); }
            json_response(true, 'Réapprovisionnement annulé.' . ($_transfert ? ' Rien ne quitte le dépôt.' : ' Le site fournisseur est prévenu.'));
        }
        // Le GSB peut aussi annuler une commande validée dont les bobines
        // restent à choisir (rien n'a encore quitté le dépôt) : motif
        // obligatoire, réservations libérées, demandeur prévenu.
        $cmd_prepa = db_fetch_one("SELECT * FROM commandes WHERE id=? AND statut='en_attente_livraison'", [$cmd_id]);
        if ($cmd_prepa && $is_gsb && empty($cmd_prepa['site_source_id'])) {
            if (!cmdbob_actif() || cmdbob_lignes_a_choisir($cmd_id) === 0)
                json_response(false, "Les bobines de cette commande sont déjà choisies : elle ne peut plus être annulée ici.");
            $motif = trim($_POST['motif'] ?? '');
            if ($motif === '') json_response(false, "Le motif de l'annulation est obligatoire.");
            db_begin();
            try {
                // Sorties diverses liées (et reprises) : annulées avec elle tant
                // qu'elles n'ont pas quitté le site ; déjà en route, on n'annule pas.
                $_liees = $cis_ok ? db_fetch_all(
                    "SELECT * FROM commandes WHERE commande_origine_id=? AND statut NOT IN ('annule','rejete','recu','livre') FOR UPDATE", [$cmd_id]) : [];
                foreach ($_liees as $_e)
                    if (!in_array($_e['statut'], ['en_attente', 'en_attente_livraison', 'prete_enlevement'], true))
                        throw new Exception("La commande liée {$_e['numero_commande']} est déjà en route : cette commande ne peut plus être annulée.");
                foreach ($_liees as $_e) {
                    db_query("DELETE FROM commande_ligne_bobines WHERE commande_id=? AND statut='assigne'", [(int)$_e['id']]);
                    db_query("UPDATE commandes SET statut='annule', motif_rejet_global=? WHERE id=?",
                        ["Commande d'origine {$cmd_prepa['numero_commande']} annulée : $motif", (int)$_e['id']]);
                    if (!empty($_e['site_source_id']))
                        foreach (cis_coordinateurs((int)$_e['site_source_id']) as $_uid)
                            notif_create('info', "Sortie diverse {$_e['numero_commande']} annulée",
                                "La commande d'origine {$cmd_prepa['numero_commande']} est annulée : ne préparez rien. Motif : $motif", $_uid, '/pages/commandes.php');
                    if ($flux_ok) cflux_prevenir_livreur_retire($_e, "la commande d'origine est annulée");
                    audit_log($user['id'], 'UPDATE', 'commandes', (int)$_e['id'], "Annulée avec la commande d'origine {$cmd_prepa['numero_commande']}");
                }
                db_query("DELETE FROM commande_ligne_bobines WHERE commande_id=? AND statut='assigne'", [$cmd_id]);
                db_query("UPDATE commandes SET statut='annule' WHERE id=? AND statut='en_attente_livraison'", [$cmd_id]);
                if ($cmd_prepa['created_by'])
                    db_query("INSERT INTO notifications (user_id,type,titre,message,lien) VALUES (?,?,?,?,?)",
                        [$cmd_prepa['created_by'], 'info', "Commande {$cmd_prepa['numero_commande']} annulée",
                         "Annulée par le gestionnaire de stock bobines : $motif", '/pages/commandes.php']);
                audit_log($user['id'],'UPDATE','commandes',$cmd_id,"Commande annulée en préparation (bobines non choisies) — motif : $motif"
                    . ($_liees ? ' — ' . count($_liees) . ' commande(s) liée(s) annulée(s)' : ''));
                db_commit();
            } catch (Exception $e) { db_rollback(); json_response(false, 'Erreur : ' . $e->getMessage()); }
            json_response(true, 'Commande annulée. Le demandeur est prévenu.');
        }
        $cmd    = db_fetch_one("SELECT * FROM commandes WHERE id=? AND statut='en_attente'",[$cmd_id]);
        if (!$cmd) json_response(false,'Seules les commandes en attente peuvent être annulées.');
        // Qui annule : le coordinateur du site, l'auteur de la commande, un
        // superviseur ou un administrateur — plus tout profil qui lit la page.
        $peut_annuler = $is_coord ? (int)$cmd['site_id'] === $site_force   // le site demandeur, pas le fournisseur
                                  : ($is_superviseur || (int)$cmd['created_by'] === (int)$user['id']);
        if (!$peut_annuler) json_response(false,'Accès refusé.');
        // Sous condition du statut : une validation faite entre-temps l'emporte.
        $maj = db_query("UPDATE commandes SET statut='annule' WHERE id=? AND statut='en_attente'",[$cmd_id]);
        if ($maj->rowCount() !== 1) json_response(false,"Cette commande vient d'être traitée : elle ne peut plus être annulée.");
        audit_log($user['id'],'UPDATE','commandes',$cmd_id,"Commande annulée");
        json_response(true,'Commande annulée.');
    }

    // ── Détail complet commande (modal)
    if ($action === 'get_detail') {
        $cmd_id = (int)($_POST['cmd_id'] ?? 0);
        $det = db_fetch_one(
            "SELECT c.*, s.nom AS site_nom,
                    CONCAT(u.prenom,' ',u.nom) AS agent,
                    CASE WHEN uv.id IS NOT NULL THEN CONCAT(uv.prenom,' ',uv.nom) ELSE '' END AS validateur_nom,
                    f.numero AS feb_numero, " . ($cis_ok ? "src.nom" : "NULL") . " AS site_source_nom,
                    " . ($cis_ok ? "co.numero_commande" : "NULL") . " AS origine_numero,
                    " . ($autor_actif ? "(SELECT CONCAT(ua.prenom,' ',ua.nom) FROM users ua WHERE ua.id = c.enlevement_autorise_par)" : "NULL") . " AS autorise_nom,
                    " . ($autor_actif ? "(SELECT CONCAT(ux.prenom,' ',ux.nom) FROM users ux WHERE ux.id = c.enlevement_refuse_par)" : "NULL") . " AS refuse_nom,
                    " . ($flux_ok ? "(SELECT CONCAT(lv.prenom,' ',lv.nom) FROM users lv WHERE lv.id = c.livreur_id)" : "NULL") . " AS livreur_nom
             FROM commandes c
             LEFT JOIN sites s  ON s.id  = c.site_id
             LEFT JOIN users u  ON u.id  = c.created_by
             LEFT JOIN users uv ON uv.id = c.valide_par
             LEFT JOIN feb f    ON f.id  = c.feb_id
             " . ($cis_ok ? "LEFT JOIN sites src ON src.id = c.site_source_id LEFT JOIN commandes co ON co.id = c.commande_origine_id" : "") . "
             WHERE c.id=?", [$cmd_id]
        );
        if (!cmd_visible($det, $site_force)) json_response(false,'Commande introuvable.');
        // BL signé : lu par pages/commandes_bl.php (contrôle d'accès), plus par
        // son adresse dans uploads/. « perdu » : déposé avant l'archivage en
        // base et effacé depuis (redéploiement Render).
        $_bl_base = blc_disponible() && db_fetch_value("SELECT 1 FROM commande_bl WHERE commande_id=?", [$cmd_id]);
        $det['bl_etat'] = blc_etat($det, (bool)$_bl_base);
        $det['bl_reception_url'] = in_array($det['bl_etat'], ['base', 'disque'], true) ? 'commandes_bl.php?id=' . $cmd_id : null;
        $det['photo_livraison_url'] = !empty($det['photo_livraison']) ? 'fichier.php?d=bl&f=' . rawurlencode($det['photo_livraison']) : null;
        $lgns = db_fetch_all("SELECT * FROM commande_lignes WHERE commande_id=? ORDER BY id", [$cmd_id]);
        // Le coordinateur ne voit pas les prix (cf. $voir_prix).
        if (!$voir_prix) foreach ($lgns as &$_l) unset($_l['prix_unitaire']);
        unset($_l);
        $bob = cmdbob_par_ligne($cmd_id);
        $bob_recu = cmdbob_par_ligne($cmd_id, 'recu');
        $_cartons = pmc_par_commande($cmd_id);
        $_equips  = ceq_par_commande($cmd_id);
        $_etat_e  = ['en_stock' => 'réservé', 'en_transit' => 'en transit', 'affecte' => 'reçu', 'perdu' => 'perdu'];
        foreach ($lgns as &$_l) {
            $_l['equipements'] = array_map(fn($e) => ['numero' => $e['numero'], 'etat' => $_etat_e[$e['statut_stock']] ?? $e['statut_stock']],
                                           $_equips[(int)$_l['id']] ?? []);
            $_l['cartons'] = array_map(fn($k) => ['numero' => $k['numero'], 'etat' => pmc_libelle_etat((string)$k['etat'])],
                                       $_cartons[(int)$_l['id']] ?? []);
            $_l['bobines'] = cmdbob_est_rouleau($_l['type_article'])
                ? ($bob[(int)$_l['id']] ?? $bob_recu[(int)$_l['id']] ?? []) : [];
            // Traçabilité : ce qui est parti en sortie diverse depuis cette ligne.
            if ($cis_ok && ($_sd = cis_sorties_ligne((int)$_l['id'])))
                $_l['libelle'] .= ' — sortie diverse : ' . cis_libelle_sorties($_sd);
            // Libellé de statut calculé côté serveur, le même que sur le bon PDF.
            [$_l['statut_libelle'], $_l['statut_couleur']] = rcp_statut_ligne($det['statut'], $_l);
        }
        unset($_l);
        $ecarts = rcp_ecarts($cmd_id);
        foreach ($ecarts as &$_e) {
            $_e['peut_traiter'] = $_e['statut'] === 'ouvert' && ($_e['bobine_id'] ? $is_gsb : $is_gestionnaire);
            $_e['decision_label'] = isset(RCP_DECISIONS[$_e['statut']]) ? rcp_libelle_decision($_e['statut'], $det) : null;
            $_e['restituable']    = rcp_restituable($_e);
        }
        unset($_e);
        json_response(true, '', ['cmd' => $det, 'lignes' => $lgns, 'ecarts' => $ecarts]);
    }

    // ── Charger lignes commande (pour modals)
    if ($action === 'get_lignes') {
        $cmd_id = (int)($_POST['cmd_id'] ?? 0);
        $_cmd_v = db_fetch_one("SELECT * FROM commandes WHERE id=?", [$cmd_id]);
        if (!cmd_visible($_cmd_v, $site_force)) json_response(false, 'Commande introuvable.');
        // article_id d'une ligne d'équipement désigne un type d'équipement, pas un article.
        $lignes = db_fetch_all("SELECT cl.*, a.stock_global AS stock_central FROM commande_lignes cl
            LEFT JOIN articles a ON a.id=cl.article_id AND cl.type_article NOT IN ('equipement_informatique','equipement_operationnel')
            WHERE cl.commande_id=? ORDER BY cl.id", [$cmd_id]);
        $bob = cmdbob_par_ligne($cmd_id);
        // Lignes sœurs (même article, pas encore préparées) : le partage entre
        // dépôts en cours, repris par l'action 'partager_depots'.
        $_cle_soeur = fn(array $x) => $x['statut_ligne'] === 'valide' && empty($x['prepare_at']) && (int)$x['quantite'] > 0
            ? json_encode([$x['type_article'], $x['article_id'], $x['libelle'], $x['unite'], $x['prix_unitaire'], $x['feb_ligne_id'], $x['ligne_origine_id']])
            : null;
        $_soeurs = [];
        foreach ($lignes as $_x) if (($_k = $_cle_soeur($_x)) !== null) {
            $_soeurs[$_k]['total'] = ($_soeurs[$_k]['total'] ?? 0) + (int)$_x['quantite'];
            $_d = (int)($_x['depot_source_id'] ?? 0);
            $_soeurs[$_k]['parts'][$_d] = ($_soeurs[$_k]['parts'][$_d] ?? 0) + (int)$_x['quantite'];
            $_soeurs[$_k]['n'] = ($_soeurs[$_k]['n'] ?? 0) + 1;
            // Une ligne sœur a déjà ses bobines : le partage est figé (refaire le choix d'abord).
            if (!empty($bob[(int)$_x['id']])) $_soeurs[$_k]['fige'] = true;
        }
        foreach ($lignes as &$_l) {
            $_l['bobines'] = cmdbob_est_rouleau($_l['type_article']) ? ($bob[(int)$_l['id']] ?? []) : [];
            if ($_l['bobines']) $_l['qte_bobines'] = cmdbob_qte_livree($_l, $_l['bobines'], !empty($_cmd_v['site_source_id']));
            // Sorties diverses déjà décidées sur la ligne, et si elle peut encore en avoir.
            $_l['sorties'] = $cis_ok ? cis_sorties_ligne((int)$_l['id']) : [];
            if ($flux_ok) {
                $_dep = cflux_depot_ligne($_cmd_v, $_l);
                $_l['a_depot']       = cflux_ligne_a_depot($_l);
                $_l['depot_effectif'] = $_dep;
                $_l['depot_nom']     = $_dep ? db_fetch_value("SELECT nom FROM sites WHERE id=?", [$_dep]) : null;
                $_l['preparateur']   = cflux_preparateur($_cmd_v, $_l);
                $_l['peut_preparer'] = $_cmd_v['statut'] === 'en_attente_livraison' && cflux_peut_preparer($_cmd_v, $_l, $ctx_prep);
                $_l['peut_repartir'] = $_cmd_v['statut'] === 'en_attente_livraison' && ($is_gestionnaire || $est_admin)
                    && empty($_cmd_v['site_source_id']) && $_l['a_depot'] && !$_l['bobines']
                    && empty($_l['prepare_at']) && $_l['statut_ligne'] === 'valide';
                if ($_l['peut_repartir'] && ($_k = $_cle_soeur($_l)) !== null && empty($_soeurs[$_k]['fige']))
                    $_l['partage'] = ['total' => $_soeurs[$_k]['total'], 'n' => $_soeurs[$_k]['n'], 'parts' => (object)$_soeurs[$_k]['parts']];
                $_l['prepare_par_nom'] = $_l['prepare_par'] ? db_fetch_value("SELECT CONCAT(prenom,' ',nom) FROM users WHERE id=?", [(int)$_l['prepare_par']]) : null;
                // Stock du dépôt, dans l'unité de la ligne, pour qui prépare (son
                // dépôt) ou répartit (chaque dépôt possible) : un manque se voit à
                // la préparation, pas seulement au refus de l'enlèvement.
                $_deps = $_l['peut_repartir'] ? array_map('intval', array_column($depots_list, 'id')) : ($_dep ? [$_dep] : []);
                if (($_l['peut_preparer'] || $_l['peut_repartir']) && cmdbob_est_rouleau($_l['type_article']) && empty($_cmd_v['site_source_id'])) {
                    // Rouleaux libres du type au dépôt (en rouleaux ou en films, comme la ligne).
                    $_l['stocks'] = (object)[];
                    foreach ($_deps as $_d) $_l['stocks']->{$_d} = cmdbob_stock_depot($_l, $_d);
                } elseif (($_l['peut_preparer'] || $_l['peut_repartir']) && !cmdbob_est_rouleau($_l['type_article']) && rcp_cle_stock($_l)) {
                    $_u = max(1, rcp_unites($_l, 1));
                    $_l['stocks'] = (object)[];
                    foreach ($_deps as $_d) $_l['stocks']->{$_d} = intdiv((int)rcp_stock($_l, $_d), $_u);
                }
                // PMMA en cartons numérotés : cartons du dépôt à scanner, stock
                // hors carton, cartons déjà réservés par la ligne.
                if ($_l['type_article'] === 'pmma' && pmc_pret() && ($_t = pmc_type_ligne($_l))
                    && ($_l['peut_preparer'] || $_l['peut_repartir'] || $_l['prepare_at'])) {
                    $_deps_c = $_l['peut_repartir'] ? array_map('intval', array_column($depots_list, 'id')) : ($_dep ? [$_dep] : []);
                    $_pmc = ['unites_par' => max(1, rcp_unites($_l, 1)), 'depots' => (object)[],
                             'choisis' => array_column(pmc_reserves_ligne((int)$_l['id']), 'numero')];
                    $_a_cartons = (bool)$_pmc['choisis'];
                    foreach ($_deps_c as $_d) {
                        pmc_reconcilier($_d, $_t, (int)$user['id']);
                        $_disp = pmc_disponibles($_d, $_t, (int)$_l['id']);
                        if ($_disp) $_a_cartons = true;
                        $_pmc['depots']->{$_d} = ['cartons' => array_map(fn($k) => [$k['numero'], (int)$k['quantite']], $_disp),
                                                  'hors' => pmc_hors_carton($_d, $_t)];
                    }
                    if ($_a_cartons) $_l['pmc'] = $_pmc;
                }
            }
            // Équipements numérotés : numéros disponibles à scanner, et ceux déjà réservés.
            if (ceq_pret() && ($_cat_e = ceq_categorie_ligne($_l)) && $flux_ok
                && (!empty($_l['peut_preparer']) || !empty($_l['prepare_at']))) {
                $_nom_e = ceq_nomenclature_ligne($_l);
                $_l['ceq'] = ['choisis' => ceq_reserves_ligne((int)$_l['id']),
                              'dispo'   => $_nom_e ? array_map(fn($e) => [$e['numero'], (string)($e['origine'] ?? '')],
                                                               ceq_disponibles($_nom_e, $_cat_e, (int)$_l['id'])) : []];
            }
            $_l['peut_sd'] = $cis_ok && $is_gestionnaire && empty($_cmd_v['site_source_id'])
                && $_cmd_v['statut'] === 'en_attente_livraison' && $_l['statut_ligne'] === 'valide'
                && (int)$_l['quantite'] > 0 && cis_controle_ligne($_l) === null && !$_l['bobines'];
            // Dépôt qui reçoit la commande (réappro, transfert) : il ne peut pas la fournir.
            $_l['depot_interdit'] = cflux_vers_depot($_cmd_v) ? (int)$_cmd_v['site_id'] : 0;
            // Le coordinateur ne voit ni les prix ni le stock central.
            if (!$voir_prix) unset($_l['prix_unitaire'], $_l['stock_central']);
        }
        unset($_l);
        json_response(true,'', $lignes);
    }

    // ── Stock PMMA/rivets du dépôt choisi, pour affichage en direct dans le
    // modal de livraison avant de confirmer — même résolution de type que
    // l'action 'emettre_livraison' plus haut, pour que ce qui est affiché
    // corresponde exactement à ce qui sera vérifié à la confirmation.
    if ($action === 'get_stock_depot') {
        // Fenêtre d'expédition du magasin seulement : un coordinateur ne lit
        // ni le stock des dépôts ni celui d'un site fournisseur.
        if (!$is_gestionnaire) json_response(false, 'Accès refusé.');
        $cmd_id = (int)($_POST['cmd_id'] ?? 0);
        $out = [];
        // Inter-site : seul le site fournisseur compte.
        $_src = $cis_ok ? (int)(db_fetch_value("SELECT site_source_id FROM commandes WHERE id=?", [$cmd_id]) ?? 0) : 0;
        $_deps = $_src ? [['id' => $_src]] : $depots_list;
        $lignes = db_fetch_all(
            "SELECT id, article_id, type_article, libelle, unite FROM commande_lignes
             WHERE commande_id=? AND type_article IN ('article','pmma','rivet')",
            [$cmd_id]
        );
        foreach ($lignes as $l) {
            $stocks = [];
            // Même lecture que le contrôle de l'expédition (rcp_stock()), pour
            // que le stock affiché soit exactement celui qui sera vérifié.
            // Ligne en cartons : le dépôt s'affiche en cartons pleins pour se
            // comparer à la quantité saisie.
            $par_carton = rcp_unites($l, 1);
            foreach ($_deps as $d) {
                $dep   = (int)$d['id'];
                $stock = rcp_stock($l, $dep) ?? 0;
                $stocks[$dep] = $par_carton > 1 ? intdiv($stock, $par_carton) : $stock;
            }
            $out[] = ['ligne_id' => (int)$l['id'], 'stocks' => $stocks];
        }
        json_response(true, '', $out);
    }

    // ── Historique commandes par article/site pour coordinateur
    if ($action === 'get_historique_article') {
        $article_id = (int)($_POST['article_id'] ?? 0);
        $s_id       = $site_force ?: (int)($_POST['site_id'] ?? 0);
        $derniere   = db_fetch_one(
            "SELECT cl.quantite, c.created_at FROM commande_lignes cl JOIN commandes c ON c.id=cl.commande_id
             WHERE cl.article_id=? AND c.site_id=? AND c.statut NOT IN ('annule','rejete')
             ORDER BY c.created_at DESC LIMIT 1",
            [$article_id, $s_id]
        );
        json_response(true,'', ['derniere_qte' => $derniere ? (int)$derniere['quantite'] : 0]);
    }

    json_response(false,'Action inconnue.');
}

// ── Bon de commande et formulaire : commande précédente, conso hebdo ──

// Type de rivet d'une ligne d'après son libellé (null : ancienne ligne « Rivets »).
function bdc_type_rivet(string $lib): ?string {
    $l = mb_strtolower($lib);
    return str_contains($l, 'gonfl') ? 'gonflable' : (str_contains($l, 'clat') ? 'eclate' : null);
}

// Quantité demandée à la dernière commande du site pour la même ligne,
// antérieure à la commande $avant_id (0 : la plus récente). Le type fait
// partie de la clé : article_id désigne un article OU un type de bobine.
function bdc_derniere(int $sid, string $type, string $lib, int $aid, int $avant_id = 0): int {
    $types = in_array($type, ['article', 'consommable'], true) ? ['article', 'consommable'] : [$type];
    if (in_array($type, ['bobine', 'vignette'], true) && $aid) {
        $cle = '(cl.article_id=? OR cl.libelle LIKE ?)';
        $p   = [$aid, (cmdbob_type_code($aid) ?? '#') . ' %'];
    } elseif ($aid) {
        $cle = 'cl.article_id=?';
        $p   = [$aid];
    } else {
        $cle = 'cl.libelle=?';
        $p   = [$lib];
    }
    $ph = implode(',', array_fill(0, count($types), '?'));
    return (int)(db_fetch_value(
        "SELECT cl.quantite FROM commande_lignes cl JOIN commandes c ON c.id=cl.commande_id
         WHERE cl.type_article IN ($ph) AND $cle AND c.site_id=?
           AND c.statut NOT IN ('annule','rejete') AND (? = 0 OR c.id < ?)
         ORDER BY c.created_at DESC, c.id DESC LIMIT 1",
        array_merge($types, $p, [$sid, $avant_id, $avant_id])) ?? 0);
}

// Consommation hebdomadaire moyenne du site sur les 4 semaines qui
// précèdent $date_ref. Rivets et bobines : ce que les points journaliers
// ont réellement sorti du stock. Autres articles (pas de suivi de
// consommation) : quantités reçues sur la période.
function bdc_conso_hebdo(int $sid, string $type, string $lib, int $aid, string $date_ref): int {
    $deduit = db_colonne_existe('op_points_journaliers', 'stock_deduit')
        ? 'p.stock_deduit >= 1' : "p.statut <> 'rejete'";
    if ($type === 'rivet') {
        $col = match (bdc_type_rivet($lib)) {
            'gonflable' => 'p.rivets_gonflables',
            'eclate'    => 'p.rivets_eclates',
            default     => 'p.rivets_utilises + p.rivets_endommages',
        };
        return (int)(db_fetch_value(
            "SELECT COALESCE(ROUND(SUM($col) / 4), 0) FROM op_points_journaliers p
             WHERE p.site_id=? AND $deduit AND p.date_point > DATE_SUB(?, INTERVAL 28 DAY) AND p.date_point <= ?",
            [$sid, $date_ref, $date_ref]) ?? 0);
    }
    if (in_array($type, ['bobine', 'vignette'], true)) {
        $code = $aid ? cmdbob_type_code($aid) : null;
        if ($code === null) return 0;
        return (int)(db_fetch_value(
            "SELECT COALESCE(ROUND(SUM(fu.films_utilises + fu.films_endommages) / 4), 0)
             FROM op_films_utilises fu
             JOIN op_points_journaliers p ON p.id = fu.point_id
             JOIN op_bobines b ON b.id = fu.bobine_id
             WHERE b.type_code=? AND p.site_id=? AND $deduit AND p.date_point > DATE_SUB(?, INTERVAL 28 DAY) AND p.date_point <= ?",
            [$code, $sid, $date_ref, $date_ref]) ?? 0);
    }
    [$cle, $p] = $aid ? ['cl.article_id=?', [$aid]] : ['cl.type_article=? AND cl.libelle=?', [$type, $lib]];
    return (int)(db_fetch_value(
        "SELECT COALESCE(ROUND(SUM(" . rcp_sql_qte_site('cl') . ") / 4), 0)
         FROM commande_lignes cl JOIN commandes c ON c.id=cl.commande_id
         WHERE $cle AND c.site_id=? AND c.statut IN ('recu','livre') AND DATE(c.recu_at) > DATE_SUB(?, INTERVAL 28 DAY) AND DATE(c.recu_at) <= ?",
        array_merge($p, [$sid, $date_ref, $date_ref])) ?? 0);
}

// ── Bon de livraison (à partir de l'expédition) ─────────────────
//    Imprimé par le magasin pour accompagner la marchandise ; le site le
//    signe à l'arrivée et le joint, scanné, à sa réception. Document du
//    magasin : le coordinateur ne l'imprime pas.
if (isset($_GET['bl'], $_GET['id'])) {
    if ($is_coord) { http_response_code(403); include __DIR__ . '/../templates/403.php'; exit; }
    $cmd = db_fetch_one(
        "SELECT c.*, s.nom AS site_nom, d.nom AS depot_nom, d.type AS depot_type,
                " . ($flux_ok ? "(SELECT CONCAT(lv.prenom,' ',lv.nom) FROM users lv WHERE lv.id = c.livreur_id)" : "NULL") . " AS livreur_nom,
                " . ($autor_actif ? "(SELECT CONCAT(ua.prenom,' ',ua.nom) FROM users ua WHERE ua.id = c.enlevement_autorise_par)" : "NULL") . " AS autorise_nom,
                " . ($autor_actif ? "(SELECT rf.nom FROM users uf JOIN roles rf ON rf.id = uf.role_id WHERE uf.id = c.enlevement_autorise_par)" : "NULL") . " AS autorise_fonction,
                " . ($cis_ok ? "(SELECT co.numero_commande FROM commandes co WHERE co.id = c.commande_origine_id)" : "NULL") . " AS origine_numero,
                CONCAT(u.prenom,' ',u.nom) AS agent,
                CONCAT(ul.prenom,' ',ul.nom) AS expediteur_nom, ul.signature AS expediteur_signature,
                CONCAT(ur.prenom,' ',ur.nom) AS recepteur_nom
         FROM commandes c
         LEFT JOIN sites s  ON s.id  = c.site_id
         LEFT JOIN sites d  ON d.id  = c.depot_source_id
         LEFT JOIN users u  ON u.id  = c.created_by
         LEFT JOIN users ul ON ul.id = c.livraison_par
         LEFT JOIN users ur ON ur.id = c.recu_par
         WHERE c.id=?", [(int)$_GET['id']]);
    if (!$cmd || !cmd_visible($cmd, $site_force)) { http_response_code(404); echo 'Commande introuvable'; exit; }
    if (!in_array($cmd['statut'], ['prete_enlevement', 'en_cours_livraison', 'livree_site', 'recu', 'livre'], true)) {
        http_response_code(409); echo "Le bon de livraison n'existe qu'une fois la commande expédiée."; exit;
    }
    _bl_pdf($cmd);
    exit;
}

// ── Export bon de commande
if (isset($_GET['export'], $_GET['id'])) {
    $cmd_id = (int)$_GET['id'];
    $format = trim($_GET['format'] ?? 'pdf');
    $cmd    = db_fetch_one(
        "SELECT c.*, s.nom AS site_nom,
                CONCAT(u.prenom,' ',u.nom) AS agent,
                u.signature AS agent_signature,
                CASE WHEN uv.id IS NOT NULL THEN CONCAT(uv.prenom,' ',uv.nom) ELSE '' END AS validateur_nom,
                uv.signature AS validateur_signature
         FROM commandes c
         LEFT JOIN sites s  ON s.id  = c.site_id
         LEFT JOIN users u  ON u.id  = c.created_by
         LEFT JOIN users uv ON uv.id = c.valide_par
         WHERE c.id=?", [$cmd_id]
    );
    $lignes = db_fetch_all("SELECT * FROM commande_lignes WHERE commande_id=? ORDER BY id", [$cmd_id]);
    if (!cmd_visible($cmd, $site_force)) { http_response_code(404); echo "Commande introuvable"; exit; }

    // Charger données contextuelles selon le type_article de chaque ligne
    $ctx = [];
    $sid = (int)$cmd['site_id'];
    // Conso : les 4 semaines avant la commande, pas avant aujourd'hui.
    $date_ref = substr((string)($cmd['created_at'] ?? date('Y-m-d')), 0, 10);

    foreach ($lignes as $l) {
        $type = $l['type_article'] ?? 'article';
        $lib  = $l['libelle']      ?? '';
        $aid  = (int)($l['article_id'] ?? 0);

        // Commande précédente (antérieure à celle-ci) et conso hebdo
        $fn_derniere = function () use ($sid, $cmd_id, $type, $lib, &$aid): int {
            return bdc_derniere($sid, $type, $lib, $aid, $cmd_id);
        };
        $fn_conso = function () use ($sid, $type, $lib, &$aid, $date_ref): int {
            return bdc_conso_hebdo($sid, $type, $lib, $aid, $date_ref);
        };

        switch ($type) {

            case 'article':
            case 'consommable':
                // Si article_id absent, essayer par libelle dans articles
                if (!$aid && $lib) {
                    $aid = (int)(db_fetch_value("SELECT id FROM articles WHERE libelle=? LIMIT 1", [$lib]) ?? 0);
                }
                $ctx[$l['id']] = [
                    'stock_site' => (int)(db_fetch_value(
                        "SELECT COALESCE(ss.quantite, 0)
                         FROM articles a
                         LEFT JOIN stock_site ss ON ss.article_id=a.id AND ss.site_id=?
                         WHERE a.id=?", [$sid,$aid]) ?? 0),
                    'derniere'   => $fn_derniere(),
                    'conso'      => $fn_conso(),
                ];
                break;

            case 'pmma':
                // Extraire le type_pmma depuis le libellé : "PMMA Type A" → "Type A"
                $type_pmma = preg_replace('/^PMMA\s*/i', '', $lib);
                $ctx[$l['id']] = [
                    'stock_site' => (int)(db_fetch_value(
                        "SELECT COALESCE(quantite,0) FROM stock_pmma_site WHERE site_id=? AND type_pmma=?",
                        [$sid, $type_pmma]) ?? 0),
                    'derniere'   => $fn_derniere(),
                    'conso'      => $fn_conso(),
                ];
                break;

            case 'rivet':
                // Stock du type de la ligne (gonflable / éclaté) : la somme
                // des deux types s'affichait sur chaque ligne.
                $lib_min = mb_strtolower($lib);
                $type_rivet = str_contains($lib_min, 'gonfl') ? 'gonflable'
                            : (str_contains($lib_min, 'clat') ? 'eclate' : null);
                $ctx[$l['id']] = [
                    'stock_site' => (int)($type_rivet
                        ? db_fetch_value(
                            "SELECT COALESCE(SUM(quantite),0) FROM op_stock_rivets WHERE site_id=? AND type_rivet=?",
                            [$sid, $type_rivet])
                        : db_fetch_value(
                            "SELECT COALESCE(SUM(quantite),0) FROM op_stock_rivets WHERE site_id=?",
                            [$sid])) ?? 0,
                    'derniere'   => $fn_derniere(),
                    'conso'      => $fn_conso(),
                ];
                break;

            case 'bobine':
            case 'vignette':
                // Stock = films (ou vignettes) restants des rouleaux de CE
                // type sur ce site, pleins (en_stock) ou entamés (en_cours) —
                // sans filtre de type, bobines et vignettes s'additionnaient.
                $ctx[$l['id']] = [
                    'stock_site' => (int)(db_fetch_value(
                        "SELECT COALESCE(SUM(films_restants),0) FROM op_bobines
                         WHERE statut IN ('en_stock','en_cours') AND site_id=? AND type_code=?",
                        [$sid, (string)cmdbob_type_code((int)$aid)]) ?? 0),
                    'derniere'   => $fn_derniere(),
                    'conso'      => $fn_conso(),
                ];
                break;

            case 'equipement_informatique':
            case 'equipement_operationnel':
                $ctx[$l['id']] = [
                    'stock_site' => (int)(db_fetch_value(
                        "SELECT COUNT(*) FROM equipements WHERE statut_stock='en_stock' AND actif=1 AND categorie=? AND site_id=?",
                        [$type === 'equipement_informatique' ? 'informatique' : 'operationnel', $sid]) ?? 0),
                    'derniere'   => $fn_derniere(),
                    'conso'      => 0,
                ];
                break;

            default:
                $ctx[$l['id']] = ['stock_site'=>0,'derniere'=>$fn_derniere(),'conso'=>0];
        }
    }

    // Le coordinateur du site fournisseur (inter-site) ne voit pas le stock ni
    // la consommation du site demandeur.
    if ($site_force && (int)$cmd['site_id'] !== $site_force) $ctx = [];
    if ($format === 'excel') _bdc_excel($cmd, $lignes, $ctx);
    // Bon de commande sans prix : P.U., total et total HT n'y servent pas
    // (dotations internes, bobines et rivets non valorisés).
    else _bdc_pdf($cmd, $lignes, false, $ctx);
    exit;
}

// ============================================================
//  DONNÉES
// ============================================================
$f_site   = $site_force ?: (int)($_GET['site']   ?? 0);
$f_statut = trim($_GET['statut'] ?? '');
// N+1 de l'Administration : la page s'ouvre sur les commandes dont il doit
// autoriser l'enlèvement (« Tous statuts » envoie statut= vide et l'annule).
// Pas pour qui a son propre circuit (gestionnaire de stock, magasinier,
// livreur, coordinateur).
if (!isset($_GET['statut']) && $autor_ok && in_array((int)$user['id'], cflux_n1_administration(), true)
    && !$is_gestionnaire && !$is_magasinier && !$is_livreur && !$is_coord)
    $f_statut = 'a_autoriser';
$where = ['1=1']; $params = [];
if ($flux_ok && $is_livreur) { $where[] = 'c.livreur_id=?'; $params[] = (int)$user['id']; }
elseif ($autor_seul) {
    $where[] = "((" . cflux_sql_a_autoriser('c') . ") OR c.enlevement_autorise_par=? OR c.enlevement_refuse_par=?)";
    array_push($params, (int)$user['id'], (int)$user['id']);
    if ($f_site) { $where[] = 'c.site_id=?'; $params[] = $f_site; }
}
elseif ($flux_ok && $is_magasinier) {
    [$_w, $_p] = cflux_sql_concerne_entrepot('c', (int)($user['site_id'] ?? 0));
    // … et les commandes destinées à son entrepôt (transfert depuis le magasin).
    $where[] = "($_w OR c.site_id=?)"; array_push($params, ...$_p); $params[] = (int)($user['site_id'] ?? 0);
    // Filtre « site demandeur » : il s'ajoute au périmètre de l'entrepôt.
    if ($f_site) { $where[] = 'c.site_id=?'; $params[] = $f_site; }
}
elseif ($site_force && $cis_ok) { $where[] = '(c.site_id=? OR c.site_source_id=?)'; $params[] = $site_force; $params[] = $site_force; }
elseif ($site_force) { $where[] = 'c.site_id=?'; $params[] = $site_force; }
elseif ($f_site)  { $where[] = 'c.site_id=?'; $params[] = $f_site; }
// « À autoriser » : prête, livreur désigné, sans l'accord du N+1.
if ($f_statut === 'a_autoriser') {
    $where[] = $autor_actif ? cflux_sql_a_autoriser('c') . " AND c.enlevement_autorise_at IS NULL AND c.enlevement_refuse_at IS NULL" : '1=0';
}
// « À expédier » : sans livreur, prête et autorisée (ou sans étape
// d'accord) : le clic du gestionnaire de stock la fait partir.
elseif ($f_statut === 'a_expedier') {
    $where[] = $flux_ok && !$livreur_ok ? cflux_sql_a_expedier('c') : '1=0';
}
// « En livraison » (tuile) : en route et livrées, à réceptionner.
elseif ($f_statut === 'livraison') { $where[] = "c.statut IN ('en_cours_livraison','livree_site')"; }
elseif ($f_statut) { $where[] = 'c.statut=?';  $params[] = $f_statut; }

// Ordre de la liste selon le rôle : d'abord ce que la personne doit traiter,
// la plus récente en premier dans chaque statut.
//  - coordinateur : à réceptionner (en livraison), à corriger ;
//  - gestionnaire de stock (et GSB, superviseur achat) : à préparer, en livraison ;
//  - superviseur et autres : à valider (les nouvelles commandes), à corriger.
$ordre_statuts = match (true) {
    $role_slug === 'coordinateur_site'
        => ['livree_site', 'en_cours_livraison', 'modification_demandee', 'en_attente', 'en_attente_livraison', 'prete_enlevement'],
    $role_slug === CFLUX_ROLE_LIVREUR
        => ['prete_enlevement', 'en_cours_livraison', 'livree_site'],
    $role_slug === CFLUX_ROLE_ENTREPOT
        => ['en_attente_livraison', 'prete_enlevement', 'en_cours_livraison', 'livree_site'],
    $role_slug === 'gestionnaire_stock_bobines' || ($is_gestionnaire && !in_array($role_slug, ['admin', 'superadmin'], true))
        => ['en_attente_livraison', 'prete_enlevement', 'en_cours_livraison', 'livree_site', 'en_attente', 'modification_demandee'],
    default
        => ['en_attente', 'modification_demandee', 'en_attente_livraison', 'prete_enlevement', 'en_cours_livraison', 'livree_site'],
};
$ordre_statuts = array_merge($ordre_statuts, ['recu', 'livre', 'rejete', 'annule']);
$ordre_sql = 'CASE c.statut';
foreach ($ordre_statuts as $_i => $_st) $ordre_sql .= " WHEN '$_st' THEN $_i";
$ordre_sql .= ' ELSE 99 END';
// Gestionnaire de stock : une commande prête sur laquelle il a la main passe
// avant les commandes à préparer — c'est son clic qui la fait partir. Avec
// livreur : pas encore de livreur, ou enlèvement refusé (changer de livreur).
// Livreur en attente : enlèvement autorisé (expédier) ou refusé (redemander).
// Les prêtes qui attendent l'accord du N+1 restent après les « à préparer ».
if ($flux_ok && ($role_slug === 'gestionnaire_stock_bobines' || ($is_gestionnaire && !in_array($role_slug, ['admin', 'superadmin'], true)))) {
    $_a_la_main = $livreur_ok
        ? 'c.livreur_id IS NULL' . ($autor_actif ? ' OR c.enlevement_refuse_at IS NOT NULL' : '')
        : ($autor_actif ? 'c.enlevement_autorise_at IS NOT NULL OR c.enlevement_refuse_at IS NOT NULL' : '1=1');
    // Réapprovisionnement en route vers un dépôt : c'est lui qui le réceptionne.
    $_a_recevoir = "s.type IN ('entrepot','magasin') AND (c.statut='livree_site' OR (c.statut='en_cours_livraison'"
                 . ($livreur_ok ? " AND c.livreur_id IS NULL" : '') . "))";
    $ordre_sql = "CASE WHEN (c.statut='prete_enlevement' AND ($_a_la_main)) OR ($_a_recevoir) THEN -1 ELSE $ordre_sql END";
}

$commandes = db_fetch_all(
    "SELECT c.*, s.nom AS site_nom, CONCAT(u.prenom,' ',u.nom) AS agent,
            " . ($cis_ok ? "src.nom" : "NULL") . " AS site_source_nom,
            " . ($cis_ok ? "co.numero_commande" : "NULL") . " AS origine_numero,
            " . ($cis_ok ? "(SELECT COUNT(*) FROM commandes ch WHERE ch.commande_origine_id = c.id AND ch.site_source_id IS NOT NULL)" : "0") . " AS nb_sorties,
            " . ($flux_ok ? "(SELECT CONCAT(lv.prenom,' ',lv.nom) FROM users lv WHERE lv.id = c.livreur_id)" : "NULL") . " AS livreur_nom,
            " . ($autor_actif ? "(SELECT CONCAT(ua.prenom,' ',ua.nom) FROM users ua WHERE ua.id = c.enlevement_autorise_par)" : "NULL") . " AS autorise_nom,
            " . ($autor_actif ? "(SELECT CONCAT(ux.prenom,' ',ux.nom) FROM users ux WHERE ux.id = c.enlevement_refuse_par)" : "NULL") . " AS refuse_nom,
            " . ($flux_ok ? "SUM(CASE WHEN l.statut_ligne='valide' AND l.quantite > 0 THEN 1 ELSE 0 END)" : "0") . " AS nb_a_preparer,
            " . ($flux_ok ? "SUM(CASE WHEN l.statut_ligne='valide' AND l.quantite > 0 AND l.prepare_at IS NOT NULL THEN 1 ELSE 0 END)" : "0") . " AS nb_prepares,
            COUNT(l.id) AS nb_lignes,
            COALESCE(SUM(l.quantite*l.prix_unitaire),0) AS total_ht,
            SUM(CASE WHEN l.statut_ligne='rejete' THEN 1 ELSE 0 END) AS nb_rejets,
            SUM(CASE WHEN l.type_article IN ('bobine','vignette') AND l.statut_ligne='valide' AND l.quantite > 0 THEN 1 ELSE 0 END) AS nb_lignes_bobine,
            SUM(CASE WHEN l.quantite_livree IS NOT NULL AND l.quantite_livree != l.quantite THEN 1 ELSE 0 END) AS nb_ecarts
     FROM commandes c
     LEFT JOIN sites s ON s.id=c.site_id
     " . ($cis_ok ? "LEFT JOIN sites src ON src.id=c.site_source_id LEFT JOIN commandes co ON co.id=c.commande_origine_id" : "") . "
     LEFT JOIN users u ON u.id=c.created_by
     LEFT JOIN commande_lignes l ON l.commande_id=c.id
     WHERE ".implode(' AND ',$where)."
     GROUP BY c.id, s.nom, u.prenom, u.nom" . ($cis_ok ? ", src.nom, co.numero_commande" : "") . " ORDER BY $ordre_sql, c.created_at DESC, c.id DESC LIMIT 100",
    $params
);
// Écarts de réception encore ouverts, par commande (badge + action du gestionnaire).
$ecarts_ouverts = rcp_nb_ouverts(array_column($commandes, 'id'));

// ── Écran du livreur : ses courses en cartes (téléphone d'abord) ─────────
// Une carte par commande confiée : où récupérer, où livrer, quoi
// transporter, qui appeler, et l'action du moment. Plus les livraisons des
// 7 derniers jours. Aucun droit nouveau : mêmes actions, mêmes contrôles.
$liv_vue = $flux_ok && $is_livreur;
$liv_cours = $liv_hist = [];
if ($liv_vue) {
    $liv_depuis = date('Y-m-d H:i:s', strtotime('-7 days'));
    $liv_rows = db_fetch_all(
        "SELECT c.*, s.nom AS site_nom, " . ($cis_ok ? "src.nom" : "NULL") . " AS site_source_nom
         FROM commandes c
         LEFT JOIN sites s ON s.id = c.site_id
         " . ($cis_ok ? "LEFT JOIN sites src ON src.id = c.site_source_id" : "") . "
         WHERE c.livreur_id = ?
           AND (c.statut IN ('prete_enlevement','en_cours_livraison')
                OR (c.statut IN ('livree_site','recu') AND c.livree_at >= ?))
         ORDER BY CASE c.statut WHEN 'en_cours_livraison' THEN 0 WHEN 'prete_enlevement' THEN 1 ELSE 2 END,
                  COALESCE(c.livree_at, c.livreur_affecte_at, c.created_at) DESC",
        [(int)$user['id'], $liv_depuis]);
    // Contact d'un site : le coordinateur actif (celui qui a un téléphone d'abord).
    $liv_contacts = [];
    $liv_contact = function (int $site_id) use (&$liv_contacts): ?array {
        if (!$site_id) return null;
        return $liv_contacts[$site_id] ??= (db_fetch_one(
            "SELECT CONCAT(u.prenom,' ',u.nom) AS nom, u.telephone FROM users u JOIN roles r ON r.id = u.role_id
             WHERE r.slug = 'coordinateur_site' AND u.site_id = ? AND u.actif = 1
             ORDER BY CASE WHEN COALESCE(u.telephone,'') = '' THEN 1 ELSE 0 END, u.id LIMIT 1", [$site_id]) ?: null);
    };
    $liv_noms_sites = [];
    foreach ($liv_rows as $c) {
        $bobs  = cmdbob_actif() ? cmdbob_par_ligne((int)$c['id']) : [];
        $items = []; $depots = [];
        foreach (db_fetch_all("SELECT * FROM commande_lignes WHERE commande_id=? AND statut_ligne='valide' ORDER BY id", [(int)$c['id']]) as $l) {
            $q = $l['quantite_livree'] !== null ? (int)$l['quantite_livree'] : (int)$l['quantite'];
            if ($q <= 0) continue;
            if (cmdbob_est_rouleau($l['type_article'])) {
                $nb = count($bobs[(int)$l['id']] ?? []);
                $qte = $nb ? $nb . ' bobine' . ($nb > 1 ? 's' : '') : $q . ' ' . mb_strtolower((string)$l['unite']);
            } else {
                $qte = $q . ' ' . mb_strtolower((string)$l['unite']);
            }
            $items[] = ['libelle' => $l['libelle'], 'qte' => trim($qte)];
            if (empty($c['site_source_id']) && ($d = cflux_depot_ligne($c, $l))) $depots[$d] = true;
        }
        if (!empty($c['site_source_id'])) {
            $depart = [$c['site_source_nom'] ?? 'Site fournisseur'];
        } else {
            $depart = [];
            foreach (array_keys($depots) as $d)
                $depart[] = $liv_noms_sites[$d] ??= (db_fetch_value("SELECT nom FROM sites WHERE id=?", [$d]) ?? 'Dépôt');
        }
        $carte = $c + [
            'items'          => $items,
            'depart'         => $depart,
            'contact_depart' => !empty($c['site_source_id']) ? $liv_contact((int)$c['site_source_id']) : null,
            'contact_arrivee'=> $liv_contact((int)$c['site_id']),
        ];
        if (in_array($c['statut'], ['prete_enlevement', 'en_cours_livraison'], true)) $liv_cours[] = $carte;
        else $liv_hist[] = $carte;
    }
}
/** Lien d'appel : numéro réduit aux chiffres (et + en tête). */
function liv_tel(?string $t): string {
    $t = trim((string)$t);
    return $t === '' ? '' : (str_starts_with($t, '+') ? '+' : '') . preg_replace('/\D+/', '', $t);
}

// ── Articles avec données contextuelles intégrées (stock site, historique)
// Pour coordinateur : site_force > 0 → données filtrées sur leur site
// Pour autres profils : site_force = 0 → données non filtrées (stock central)
$_sid = $site_force ?: 0;

$articles_dispo = db_fetch_all(
    "SELECT a.id, a.code, a.libelle, a.unite, a.prix_unitaire, a.stock_global, a.type_article,
            -- Stock sur le site du coordinateur (ou 0 si pas de site)
            COALESCE(ss.quantite, 0) AS stock_site,
            -- Dernière quantité commandée pour cet article sur ce site
            COALESCE((
                SELECT cl2.quantite FROM commande_lignes cl2
                JOIN commandes c2 ON c2.id = cl2.commande_id
                WHERE cl2.article_id = a.id
                  AND (? = 0 OR c2.site_id = ?)
                  AND c2.statut NOT IN ('annule','rejete')
                ORDER BY c2.created_at DESC LIMIT 1
            ), 0) AS derniere,
            -- Consommation hebdo moyenne (4 dernières semaines, commandes reçues)
            COALESCE((
                SELECT ROUND(SUM(" . rcp_sql_qte_site('cl3') . ") / 4)
                FROM commande_lignes cl3
                JOIN commandes c3 ON c3.id = cl3.commande_id
                WHERE cl3.article_id = a.id
                  AND (? = 0 OR c3.site_id = ?)
                  AND c3.statut IN ('recu','livre')
                  AND c3.recu_at >= (CURRENT_DATE - INTERVAL 4 WEEK)
            ), 0) AS conso
     FROM articles a
     LEFT JOIN stock_site ss ON ss.article_id = a.id AND ss.site_id = ?
     ORDER BY a.libelle",
    [$_sid, $_sid, $_sid, $_sid, $_sid]
);

// ── PMMA : stock + historique par type
$pmma_list = [];
foreach (db_fetch_all("SELECT DISTINCT type_pmma FROM stock_pmma_site WHERE quantite>0 ORDER BY type_pmma") as $p) {
    $tp  = $p['type_pmma'];
    $lib = 'PMMA ' . $tp;
    $pmma_list[] = [
        'id'           => $tp,
        'libelle'      => $lib,
        'unite'        => 'unité',
        'prix_unitaire'=> 0,
        'stock_global' => (int)(db_fetch_value("SELECT COALESCE(SUM(quantite),0) FROM stock_pmma_site WHERE type_pmma=?", [$tp]) ?? 0),
        'stock_site'   => $_sid ? (int)(db_fetch_value("SELECT COALESCE(quantite,0) FROM stock_pmma_site WHERE site_id=? AND type_pmma=?", [$_sid,$tp]) ?? 0) : 0,
        'derniere'     => $_sid ? (int)(db_fetch_value(
            "SELECT cl.quantite FROM commande_lignes cl JOIN commandes c ON c.id=cl.commande_id
             WHERE cl.type_article='pmma' AND cl.libelle=? AND c.site_id=? AND c.statut NOT IN ('annule','rejete')
             ORDER BY c.created_at DESC LIMIT 1", [$lib,$_sid]) ?? 0) : 0,
        'conso'        => $_sid ? (int)(db_fetch_value(
            "SELECT COALESCE(ROUND(SUM(" . rcp_sql_qte_site('cl') . ")/4),0)
             FROM commande_lignes cl JOIN commandes c ON c.id=cl.commande_id
             WHERE cl.type_article='pmma' AND cl.libelle=? AND c.site_id=? AND c.statut IN ('recu','livre')
               AND c.recu_at >= (CURRENT_DATE - INTERVAL 4 WEEK)", [$lib,$_sid]) ?? 0) : 0,
    ];
}

// ── Bobines (séries A-D) et vignettes (TL, WSL) : liste des TYPES commandables
//    (par type, pas par numéro). Les deux suivent le même circuit : le GSB
//    choisit les rouleaux précis, qui passent au site à la réception.
$fn_types_rouleaux = function (string $categorie) use ($_sid): array {
    $series = $categorie === 'vignette' ? "('TL','WSL')" : "('A','B','C','D')";
    return db_fetch_all(
        "SELECT tb.id,
                CONCAT(tb.code,' — ',tb.libelle) AS libelle,
                'bobine' AS unite,
                0 AS prix_unitaire,
                COALESCE((SELECT COUNT(*) FROM op_bobines b
                          WHERE b.type_code=tb.code AND b.statut='en_stock'),0) AS stock_global,
                0 AS stock_site,
                COALESCE((SELECT cl.quantite FROM commande_lignes cl
                          JOIN commandes c ON c.id=cl.commande_id
                          WHERE cl.type_article=? AND cl.libelle LIKE CONCAT(tb.code,' %')
                            AND (? = 0 OR c.site_id=?) AND c.statut NOT IN ('annule','rejete')
                          ORDER BY c.created_at DESC LIMIT 1), 0) AS derniere,
                0 AS conso
         FROM op_types_bobines tb
         WHERE tb.actif=1 AND UPPER(TRIM(tb.serie)) IN $series
         ORDER BY tb.serie, tb.code",
        [$categorie, $_sid ?: 0, $_sid ?: 0]);
};
$bobines_list   = $fn_types_rouleaux('bobine');
$vignettes_list = $fn_types_rouleaux('vignette');
if ($_sid) {
    foreach ($bobines_list as &$_r)   $_r['conso'] = bdc_conso_hebdo($_sid, 'bobine', '', (int)$_r['id'], date('Y-m-d'));
    unset($_r);
    foreach ($vignettes_list as &$_r) $_r['conso'] = bdc_conso_hebdo($_sid, 'vignette', '', (int)$_r['id'], date('Y-m-d'));
    unset($_r);
}

// ── Rivets : deux types (gonflable / eclate) avec stock et historique par type
$rivet_types = [
    ['key' => 'gonflable', 'libelle' => 'Rivets gonflables'],
    ['key' => 'eclate',    'libelle' => 'Rivets éclatés'],
];
$rivet_data = [];
foreach ($rivet_types as $rt) {
    $rivet_data[] = [
        'id'           => 'rivets_' . $rt['key'],
        'libelle'      => $rt['libelle'],
        'unite'        => 'unité',
        'prix_unitaire'=> 0,
        'stock_global' => (int)(db_fetch_value(
            "SELECT COALESCE(SUM(quantite),0) FROM op_stock_rivets WHERE type_rivet=?", [$rt['key']]) ?? 0),
        'stock_site'   => $_sid ? (int)(db_fetch_value(
            "SELECT COALESCE(quantite,0) FROM op_stock_rivets WHERE site_id=? AND type_rivet=?",
            [$_sid, $rt['key']]) ?? 0) : 0,
        'derniere'     => $_sid ? bdc_derniere($_sid, 'rivet', $rt['libelle'], 0) : 0,
        'conso'        => $_sid ? bdc_conso_hebdo($_sid, 'rivet', $rt['libelle'], 0, date('Y-m-d')) : 0,
    ];
}

// ── Équipements disponibles (en_stock) avec indicateur site
// Équipement Informatique / Équipement Opérationnel : le gestionnaire de
// stock gère ce matériel en articles. Les articles des familles d'équipement
// (cf. ART_FAMILLES_EQUIPEMENT : « Consommables informatiques »,
// « Matériel et outillage industriel ») sont proposés dans ces catégories et
// non plus dans « Article ». La ligne reste une ligne d'article (même stock,
// même préparation) ; à la réception elle devient des équipements du site.
$_cat_art = [];
foreach (db_fetch_all("SELECT a.id, f.libelle FROM articles a JOIN familles_achat f ON f.id = a.famille_id") as $_r)
    $_cat_art[(int)$_r['id']] = ART_FAMILLES_EQUIPEMENT[mb_strtolower(trim((string)$_r['libelle']))][0] ?? null;
$articles_cmd = $equip_informatique_list = $equip_operationnel_list = [];
// Équipements déjà enregistrés (pages Équipements), proposés par type avec
// le nombre en stock : les numéros qui partent sont scannés à la préparation.
foreach (['informatique' => 'equip_informatique_list', 'operationnel' => 'equip_operationnel_list'] as $_cat_e => $_var)
    foreach (ceq_types_en_stock($_cat_e) as $_t)
        ${$_var}[] = ['id' => (int)$_t['id'], 'libelle' => $_t['libelle'], 'unite' => 'UNITE', 'prix_unitaire' => 0,
                      'stock_global' => (int)$_t['stock_global'], 'stock_site' => 0, 'derniere' => 0, 'conso' => 0,
                      'ligne_type' => 'equipement_' . $_cat_e, 'numerote' => 1];
foreach ($articles_dispo as $_a) {
    $_c = $_cat_art[(int)$_a['id']] ?? null;
    if ($_c === 'informatique')     $equip_informatique_list[] = $_a + ['ligne_type' => 'article'];
    elseif ($_c === 'operationnel') $equip_operationnel_list[] = $_a + ['ligne_type' => 'article'];
    else                            $articles_cmd[] = $_a;
}
$familles_equip = [];
foreach (ART_FAMILLES_EQUIPEMENT as $_f => $_r) $familles_equip[$_r[0]] = mb_strtoupper(mb_substr($_f, 0, 1)) . mb_substr($_f, 1);
unset($_cat_art, $_a, $_c, $_r, $_f, $_cat_e, $_var, $_t);

// Compteurs des etapes KPI : perimetre site uniquement, independant du
// statut filtre, pour rester exacts et cliquables meme quand un statut
// est deja actif (cf. equipements.php pour le meme correctif).
$where_kpi = ['1=1']; $params_kpi = [];
// Magasinier : les commandes de son entrepôt seulement (comme sa liste).
$kpi_magasinier = $flux_ok && $is_magasinier;
if ($kpi_magasinier) {
    [$_w, $_p] = cflux_sql_concerne_entrepot('c', (int)($user['site_id'] ?? 0));
    $where_kpi[] = $_w; array_push($params_kpi, ...$_p);
    if ($f_site) { $where_kpi[] = 'c.site_id=?'; $params_kpi[] = $f_site; }
}
elseif ($site_force)  { $where_kpi[] = 'c.site_id=?'; $params_kpi[] = $site_force; }
elseif ($f_site)  { $where_kpi[] = 'c.site_id=?'; $params_kpi[] = $f_site; }
$kpi_row = db_fetch_one(
    "SELECT SUM(CASE WHEN c.statut='en_attente' THEN 1 ELSE 0 END) AS attente,
            SUM(CASE WHEN c.statut IN ('en_cours_livraison','livree_site') THEN 1 ELSE 0 END) AS en_cours,
            SUM(CASE WHEN c.statut='recu' THEN 1 ELSE 0 END) AS recu,
            SUM(CASE WHEN c.statut='livre' THEN 1 ELSE 0 END) AS servie,
            SUM(CASE WHEN c.statut='modification_demandee' THEN 1 ELSE 0 END) AS a_corriger,
            SUM(CASE WHEN c.statut='en_attente_livraison' THEN 1 ELSE 0 END) AS a_preparer,
            SUM(CASE WHEN c.statut='prete_enlevement' THEN 1 ELSE 0 END) AS pretes,
            " . ($autor_actif ? "SUM(CASE WHEN " . cflux_sql_a_autoriser('c') . " AND c.enlevement_autorise_at IS NULL AND c.enlevement_refuse_at IS NULL THEN 1 ELSE 0 END)" : "0") . " AS a_autoriser,
            " . ($flux_ok && !$livreur_ok ? "SUM(CASE WHEN " . cflux_sql_a_expedier('c') . " THEN 1 ELSE 0 END)" : "0") . " AS a_expedier
     FROM commandes c
     WHERE ".implode(' AND ',$where_kpi),
    $params_kpi
);
$kpi = [
    'attente'        => (int)($kpi_row['attente'] ?? 0),
    'en_cours'       => (int)($kpi_row['en_cours'] ?? 0),
    'recu'           => (int)($kpi_row['recu'] ?? 0),
    'servie'         => (int)($kpi_row['servie'] ?? 0),
    'a_corriger'     => (int)($kpi_row['a_corriger'] ?? 0),
    'a_preparer'     => (int)($kpi_row['a_preparer'] ?? 0),
    'pretes'         => (int)($kpi_row['pretes'] ?? 0),
    'a_autoriser'    => (int)($kpi_row['a_autoriser'] ?? 0),
    'a_expedier'     => (int)($kpi_row['a_expedier'] ?? 0),
];

// ── Export PDF (Dompdf — pas de URL navigateur, couleurs marque, signatures)
function _bdc_pdf($cmd, $lignes, $voir_prix, array $ctx = []) {
    $autoload = __DIR__ . '/../vendor/autoload.php';
    if (!file_exists($autoload)) {
        header('Content-Type: text/plain'); echo 'Dompdf non installé.'; exit;
    }
    require_once $autoload;

    // Libellés alignés sur ceux de l'application : le bon de commande imprimé
    // annonçait « Pret livraison » alors que l'écran affiche « À préparer »,
    // ce qui laissait croire que la commande était prête à partir.
    $sl = ['en_attente'=>'A valider','modification_demandee'=>'A corriger','en_attente_livraison'=>'En preparation',
           'en_cours_livraison'=>'En livraison','recu'=>'Recu','livre'=>'Livre',
           'rejete'=>'Rejete','annule'=>'Annule'];

    $has_livraison = in_array($cmd['statut'], ['en_attente_livraison','en_cours_livraison','recu','livre']);
    $statut_label  = $sl[$cmd['statut']] ?? $cmd['statut'];
    // Colonne « Qté reçue » dès qu'une ligne a été déclarée à la réception.
    $has_recu = $has_livraison && (bool)array_filter($lignes, fn($l) => ($l['quantite_recue'] ?? null) !== null);

    // Totaux
    $total = array_sum(array_map(fn($l) => (int)$l['quantite'] * (float)($l['prix_unitaire'] ?? 0), $lignes));

    // ── Lignes du tableau
    $rows = '';
    $odd  = true;
    foreach ($lignes as $l) {
        $c          = $ctx[$l['id']] ?? ['derniere'=>0,'stock_site'=>0,'conso'=>0];
        $derniere   = $c['derniere']   > 0 ? $c['derniere']   : '-';
        $stock_site = $c['stock_site'] > 0 ? $c['stock_site'] : '0';
        $conso      = $c['conso']      > 0 ? $c['conso'].'/sem' : '-';
        $qte_dem    = (int)$l['quantite'];
        $qte_liv    = $l['quantite_livree'] !== null ? (int)$l['quantite_livree'] : '-';
        $has_ecart  = ($l['quantite_livree'] !== null && $l['quantite_livree'] != $l['quantite']);
        $motif      = htmlspecialchars($l['motif_rejet'] ?? $l['motif_ecart'] ?? '');
        $bg         = $odd ? '#ffffff' : '#f0f4ff';
        $odd        = !$odd;

        // Même libellé que la fenêtre de détail (rcp_statut_ligne()) : une
        // ligne non livrée ou livrée en partie n'est ni « OK » ni « Livré ».
        [$st_txt, $st_col] = rcp_statut_ligne($cmd['statut'], $l);

        $rows .= "<tr>
            <td style='background:$bg;padding:7px 9px;border:1px solid #d1d5db;vertical-align:middle'>
                <strong>".htmlspecialchars($l['libelle'])."</strong>
                <div style='font-size:9px;color:#888;font-weight:400'>".ucfirst($l['type_article']?:'article')." · ".htmlspecialchars($l['unite'])."</div>
            </td>
            <td style='background:$bg;padding:7px 9px;border:1px solid #d1d5db;text-align:center;color:#555'>$derniere</td>
            <td style='background:$bg;padding:7px 9px;border:1px solid #d1d5db;text-align:center;color:#555'>$stock_site</td>
            <td style='background:$bg;padding:7px 9px;border:1px solid #d1d5db;text-align:center;color:#555'>$conso</td>
            <td style='background:$bg;padding:7px 9px;border:1px solid #d1d5db;text-align:center;font-weight:800;font-size:13px;color:#06033A'>$qte_dem</td>";

        if ($has_livraison) {
            $ecart_s = $has_ecart ? 'color:#dc2626;font-weight:700' : 'color:#555';
            $rows .= "<td style='background:$bg;padding:7px 9px;border:1px solid #d1d5db;text-align:center;$ecart_s'>$qte_liv</td>";
            if ($has_recu) {
                $q_rec   = ($l['quantite_recue'] ?? null) !== null ? (int)$l['quantite_recue'] : '-';
                $manque  = is_int($q_rec) && $l['quantite_livree'] !== null && $q_rec < (int)$l['quantite_livree'];
                $rows .= "<td style='background:$bg;padding:7px 9px;border:1px solid #d1d5db;text-align:center;"
                       . ($manque ? 'color:#b45309;font-weight:700' : 'color:#555') . "'>$q_rec"
                       . ($manque && !empty($l['motif_reception']) ? "<div style='font-size:8px;color:#666;font-weight:400;margin-top:2px'>" . htmlspecialchars($l['motif_reception']) . "</div>" : '')
                       . "</td>";
            }
            $rows .= "<td style='background:$bg;padding:7px 9px;border:1px solid #d1d5db;color:$st_col;font-size:9px;font-weight:700'>$st_txt"
                      .($motif ? "<div style='color:#666;font-weight:400;margin-top:2px'>$motif</div>" : '')."</td>";
        }
        if ($voir_prix) {
            $pu  = number_format((float)($l['prix_unitaire'] ?? 0), 0, ',', ' ');
            $tot = number_format($qte_dem * (float)($l['prix_unitaire'] ?? 0), 0, ',', ' ');
            $rows .= "<td style='background:$bg;padding:7px 9px;border:1px solid #d1d5db;text-align:right'>$pu F</td>
                      <td style='background:$bg;padding:7px 9px;border:1px solid #d1d5db;text-align:right;font-weight:700'>$tot F</td>";
        }
        $rows .= "</tr>";
    }

    // Ligne total
    $total_row = '';
    if ($voir_prix) {
        $nb_extra  = ($has_livraison ? 2 : 0) + 2; // prix cols
        $nb_fixed  = 5; // article + cmd + stock + conso + qte
        $nb_cols   = $nb_fixed + ($has_livraison ? 2 : 0) + 2;
        $span      = $nb_cols - 2;
        $total_fmt = number_format($total, 0, ',', ' ');
        $total_row = "<tr>
            <td colspan='$span' style='background:#1B75BC;color:white;font-weight:700;text-align:right;padding:8px 10px;border:1px solid #1B75BC;text-transform:uppercase;font-size:10px;letter-spacing:.5px'>TOTAL HT</td>
            <td colspan='2' style='background:#1B75BC;color:white;font-weight:800;text-align:right;padding:8px 10px;border:1px solid #1B75BC;font-size:13px'>$total_fmt FCFA</td>
        </tr>";
    }

    // En-têtes colonnes dynamiques
    $th_extra = '';
    if ($has_livraison) $th_extra .= "<th style='background:#06033A;color:white;padding:8px 9px;font-size:9px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;border:1px solid #1a1060;text-align:center'>Qte livree</th>"
                                      . ($has_recu ? "<th style='background:#06033A;color:white;padding:8px 9px;font-size:9px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;border:1px solid #1a1060;text-align:center'>Qte recue</th>" : '')
                                      . "<th style='background:#06033A;color:white;padding:8px 9px;font-size:9px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;border:1px solid #1a1060'>Statut</th>";
    if ($voir_prix)     $th_extra .= "<th style='background:#06033A;color:white;padding:8px 9px;font-size:9px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;border:1px solid #1a1060;text-align:right'>P.U. (F)</th>
                                      <th style='background:#06033A;color:white;padding:8px 9px;font-size:9px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;border:1px solid #1a1060;text-align:right'>Total (F)</th>";

    // Données signature
    $agent_nom   = htmlspecialchars($cmd['agent'] ?? '-');
    $valid_nom   = trim($cmd['validateur_nom'] ?? '');
    $valid_date  = !empty($cmd['valide_at']) ? date('d/m/Y', strtotime($cmd['valide_at'])) : '';
    $create_date = date('d/m/Y', strtotime($cmd['created_at']));

    // Notes
    $notes_html = '';
    if (!empty(trim($cmd['notes'] ?? ''))) {
        $notes_html = "<div style='background:#f0f7ff;border:1px solid #bfdbfe;padding:9px 13px;margin-bottom:14px'>
            <div style='font-size:9px;text-transform:uppercase;color:#1D4ED8;font-weight:700;letter-spacing:.5px;margin-bottom:4px'>Observations</div>
            <div style='font-size:11px;color:#1a1a2e'>".htmlspecialchars($cmd['notes'])."</div>
        </div>";
    }

    // Images de signature (data: URI — Dompdf les supporte nativement)
    $agent_sig_img = '';
    if (!empty($cmd['agent_signature'])) {
        $enc = htmlspecialchars($cmd['agent_signature'], ENT_QUOTES, 'UTF-8');
        $agent_sig_img = "<img src=\"$enc\" style=\"max-height:100px;max-width:280px;display:block;margin:0 auto 8px auto\">";
    }
    $valid_sig_img = '';
    if (!empty($cmd['validateur_signature'])) {
        $enc = htmlspecialchars($cmd['validateur_signature'], ENT_QUOTES, 'UTF-8');
        $valid_sig_img = "<img src=\"$enc\" style=\"max-height:100px;max-width:280px;display:block;margin:0 auto 8px auto\">";
    }

    // Bloc demandeur
    $sig_left = "<div style='text-align:center'>"
        . ($agent_sig_img ?: "<div style='border-bottom:1px solid #ccc;height:50px;margin-bottom:8px'></div>")
        . "<div style='font-size:11px;font-weight:700;color:#06033A;margin-top:6px'>$agent_nom</div>"
        . "<div style='font-size:10px;color:#888;margin-top:3px'>$create_date</div>"
        . "</div>";

    // Bloc validateur
    if ($valid_nom) {
        $sig_right = "<div style='text-align:center'>"
            . ($valid_sig_img ?: "<div style='border-bottom:1px solid #ccc;height:50px;margin-bottom:8px'></div>")
            . "<div style='font-size:11px;font-weight:700;color:#06033A;margin-top:6px'>".htmlspecialchars($valid_nom)."</div>"
            . ($valid_date ? "<div style='font-size:10px;color:#888;margin-top:3px'>$valid_date</div>" : '')
            . "</div>";
    } else {
        $sig_right = "<div style='border-bottom:1px solid #ccc;height:50px;margin-bottom:8px'></div>"
                   . "<div style='height:18px'></div>";
    }

    $html = "<!DOCTYPE html><html><head><meta charset='UTF-8'><title>BDC {$cmd['numero_commande']}</title>
    <style>
    @page { margin: 1.5cm 1.5cm 2cm 1.5cm; }
    * { box-sizing: border-box; margin: 0; padding: 0; }
    body { font-family: Helvetica, Arial, sans-serif; font-size: 11px; color: #1a1a2e; }
    </style>
    </head><body>

    <!-- En-tete principal -->
    <table width='100%' style='border-collapse:collapse;margin-bottom:0;background-color:#06033A'>
      <tr>
        <td style='padding:14px 18px;vertical-align:middle;width:110px'>
          <div style='background:white;border-radius:6px;padding:5px 8px;display:inline-block'>
            ".pdf_logo_img('38px')."
          </div>
        </td>
        <td style='padding:14px 18px;vertical-align:middle'>
          <div style='color:white;font-size:17px;font-weight:bold'>BON DE COMMANDE</div>
          <div style='color:rgba(255,255,255,0.65);font-size:10px;margin-top:3px'>Express Multiservices CI &mdash; EMUCI &nbsp;|&nbsp; Gestion des stocks</div>
        </td>
        <td align='right' style='padding:14px 18px;vertical-align:middle'>
          <div style='color:#00AEEF;font-size:20px;font-weight:bold;letter-spacing:1px'>{$cmd['numero_commande']}</div>
        </td>
      </tr>
    </table>
    <div style='height:5px;background-color:#1B75BC;margin-bottom:16px'></div>

    <!-- Grille infos -->
    <table width='100%' style='border-collapse:collapse;margin-bottom:14px'>
      <tr>
        <td width='33%' style='background:#f8f9fa;border:1px solid #e2e8f0;padding:8px 12px'>
          <div style='font-size:9px;text-transform:uppercase;color:#888;font-weight:bold;letter-spacing:.5px'>Site</div>
          <div style='font-size:12px;font-weight:bold;color:#06033A;margin-top:3px'>".htmlspecialchars($cmd['site_nom'])."</div>
        </td>
        <td width='67%' colspan='2' style='background:#f8f9fa;border:1px solid #e2e8f0;padding:8px 12px'>
          <div style='font-size:9px;text-transform:uppercase;color:#888;font-weight:bold;letter-spacing:.5px'>Date commande</div>
          <div style='font-size:12px;font-weight:bold;color:#06033A;margin-top:3px'>$create_date</div>
        </td>
      </tr>
      <tr>
        <td style='background:#f8f9fa;border:1px solid #e2e8f0;padding:8px 12px'>
          <div style='font-size:9px;text-transform:uppercase;color:#888;font-weight:bold;letter-spacing:.5px'>Demandeur</div>
          <div style='font-size:12px;font-weight:bold;color:#06033A;margin-top:3px'>$agent_nom</div>
        </td>
        <td style='background:#f8f9fa;border:1px solid #e2e8f0;padding:8px 12px'>
          <div style='font-size:9px;text-transform:uppercase;color:#888;font-weight:bold;letter-spacing:.5px'>Nb articles</div>
          <div style='font-size:12px;font-weight:bold;color:#06033A;margin-top:3px'>".count($lignes)."</div>
        </td>
        <td style='background:#f8f9fa;border:1px solid #e2e8f0;padding:8px 12px'>
          <div style='font-size:9px;text-transform:uppercase;color:#888;font-weight:bold;letter-spacing:.5px'>"
          .($valid_nom ? 'Valide par' : '&nbsp;')."</div>
          <div style='font-size:12px;font-weight:bold;color:#06033A;margin-top:3px'>"
          .($valid_nom ? htmlspecialchars($valid_nom) : '&nbsp;')."</div>
        </td>
      </tr>
    </table>

    $notes_html

    <!-- Tableau articles -->
    <table width='100%' style='border-collapse:collapse;margin-bottom:12px'>
      <thead>
        <tr>
          <th style='background:#06033A;color:white;padding:8px 9px;font-size:9px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;text-align:left;border:1px solid #1a1060'>Article</th>
          <th style='background:#06033A;color:white;padding:8px 9px;font-size:9px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;text-align:center;border:1px solid #1a1060'>Cmd preced.</th>
          <th style='background:#06033A;color:white;padding:8px 9px;font-size:9px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;text-align:center;border:1px solid #1a1060'>Stock site</th>
          <th style='background:#06033A;color:white;padding:8px 9px;font-size:9px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;text-align:center;border:1px solid #1a1060'>Conso/sem.</th>
          <th style='background:#06033A;color:white;padding:8px 9px;font-size:9px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;text-align:center;border:1px solid #1a1060'>Qte dem.</th>
          $th_extra
        </tr>
      </thead>
      <tbody>
        $rows
        $total_row
      </tbody>
    </table>

    <!-- Bloc signatures -->
    <table width='100%' style='border-collapse:separate;border-spacing:16px 0;margin-top:28px'>
      <tr>
        <td width='50%' style='border:1.5px solid #1B75BC;padding:14px 16px;vertical-align:top'>
          <div style='font-size:11px;font-weight:bold;color:#06033A;border-bottom:1px solid #e2e8f0;padding-bottom:8px;margin-bottom:12px'>Demandeur</div>
          $sig_left
        </td>
        <td width='50%' style='border:1.5px solid #1B75BC;padding:14px 16px;vertical-align:top'>
          <div style='font-size:11px;font-weight:bold;color:#06033A;border-bottom:1px solid #e2e8f0;padding-bottom:8px;margin-bottom:12px'>Valide par (Superviseur / GSB)</div>
          $sig_right
        </td>
      </tr>
    </table>

    </body></html>";

    $options = new \Dompdf\Options();
    $options->set('defaultFont', 'Helvetica');
    $options->set('isRemoteEnabled', false);
    $dompdf = new \Dompdf\Dompdf($options);
    $dompdf->loadHtml($html);
    $dompdf->setPaper('A4', 'portrait');
    $dompdf->render();
    $filename = 'BDC-'.preg_replace('/[^a-zA-Z0-9_-]/', '', $cmd['numero_commande']).'.pdf';
    $dompdf->stream($filename, ['Attachment' => false]);
    exit;
}

/** Bon de livraison PDF : ce qui a été expédié, ligne par ligne, avec les rouleaux. */
function _bl_pdf(array $cmd): void {
    $autoload = __DIR__ . '/../vendor/autoload.php';
    if (!file_exists($autoload)) { header('Content-Type: text/plain'); echo 'Dompdf non installé.'; exit; }
    require_once $autoload;
    $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

    $lignes = db_fetch_all(
        "SELECT cl.*, d.nom AS depot_nom FROM commande_lignes cl
         LEFT JOIN sites d ON d.id = cl.depot_source_id
         WHERE cl.commande_id=? AND COALESCE(cl.statut_ligne, '') <> 'rejete' ORDER BY cl.id", [(int)$cmd['id']]);
    // Rouleaux expédiés, quel que soit leur sort à la réception.
    $rouleaux = [];
    if (cmdbob_actif()) {
        foreach (db_fetch_all("SELECT commande_ligne_id, numero_bobine FROM commande_ligne_bobines
                               WHERE commande_id=? ORDER BY numero_bobine", [(int)$cmd['id']]) as $r)
            $rouleaux[(int)$r['commande_ligne_id']][] = $r['numero_bobine'];
    }

    // Cartons de PMMA numérotés de chaque ligne.
    $cartons_bl = pmc_par_commande((int)$cmd['id']);
    $equip_bl   = ceq_par_commande((int)$cmd['id']);

    $depots = array_values(array_unique(array_filter(array_column($lignes, 'depot_nom'))));
    $depot  = $cmd['depot_nom'] ?: ($depots ? implode(', ', $depots) : '-');
    $plusieurs_depots = count($depots) > 1;

    $th = "background:#06033A;color:white;padding:8px 9px;font-size:9px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;border:1px solid #1a1060";
    $td = "padding:7px 9px;border:1px solid #d1d5db;vertical-align:middle";
    $rows = ''; $odd = true; $tot_cmd = 0; $tot_liv = 0; $n = 0;
    foreach ($lignes as $l) {
        $bg  = $odd ? '#ffffff' : '#f0f4ff'; $odd = !$odd; $n++;
        $dem = (int)$l['quantite'];
        $liv = $l['quantite_livree'] !== null ? (int)$l['quantite_livree'] : $dem;
        $tot_cmd += $dem; $tot_liv += $liv;
        $detail = [];
        if (!empty($rouleaux[(int)$l['id']])) $detail[] = 'Rouleaux : ' . $e(implode(', ', $rouleaux[(int)$l['id']]));
        if (!empty($cartons_bl[(int)$l['id']]))
            $detail[] = count($cartons_bl[(int)$l['id']]) . ' carton(s) : ' . $e(implode(', ', array_column($cartons_bl[(int)$l['id']], 'numero')));
        if (!empty($equip_bl[(int)$l['id']]))
            $detail[] = 'N° : ' . $e(implode(', ', array_column($equip_bl[(int)$l['id']], 'numero')));
        if ($plusieurs_depots && $l['depot_nom']) $detail[] = 'Dépôt : ' . $e($l['depot_nom']);
        if (cis_actif() && ($_sd = cis_sorties_ligne((int)$l['id']))) $detail[] = 'Sortie diverse : ' . $e(cis_libelle_sorties($_sd));
        $obs = $liv < $dem ? ($liv === 0 ? 'Non livré' : 'Livré partiellement') . ($l['motif_ecart'] ? ' : ' . $e($l['motif_ecart']) : '') : '';
        $rows .= "<tr>
            <td style='background:$bg;$td;text-align:center;color:#555'>$n</td>
            <td style='background:$bg;$td'><strong>" . $e($l['libelle']) . "</strong>"
              . ($detail ? "<div style='font-size:9px;color:#555;margin-top:2px'>" . implode('<br>', $detail) . "</div>" : '') . "</td>
            <td style='background:$bg;$td;text-align:center;color:#555'>" . $e($l['unite']) . "</td>
            <td style='background:$bg;$td;text-align:center;color:#555'>$dem</td>
            <td style='background:$bg;$td;text-align:center;font-weight:800;font-size:13px;color:" . ($liv < $dem ? '#b45309' : '#06033A') . "'>$liv</td>
            <td style='background:$bg;$td;font-size:9px;color:#b45309'>$obs</td>
            <td style='background:$bg;$td;width:70px'></td>
        </tr>";
    }

    $date_exp = !empty($cmd['livraison_at']) ? date('d/m/Y H:i', strtotime($cmd['livraison_at'])) : '-';
    $sig_exp  = !empty($cmd['expediteur_signature'])
        ? "<img src=\"" . $e($cmd['expediteur_signature']) . "\" style=\"max-height:70px;max-width:220px;display:block;margin:0 auto 6px auto\">"
        : "<div style='border-bottom:1px solid #ccc;height:50px;margin-bottom:8px'></div>";
    $case = fn(string $titre, string $corps) => "<td width='33%' style='border:1.5px solid #1B75BC;padding:12px 14px;vertical-align:top'>
        <div style='font-size:11px;font-weight:bold;color:#06033A;border-bottom:1px solid #e2e8f0;padding-bottom:6px;margin-bottom:10px'>$titre</div>$corps</td>";
    $vide = "<div style='font-size:9px;color:#888'>Nom :</div><div style='border-bottom:1px solid #ccc;height:18px;margin-bottom:8px'></div>
             <div style='font-size:9px;color:#888'>Date et heure :</div><div style='border-bottom:1px solid #ccc;height:18px;margin-bottom:8px'></div>
             <div style='font-size:9px;color:#888'>Signature :</div><div style='height:44px'></div>";
    $info = fn(string $k, string $v, string $w = '33%') => "<td width='$w' style='background:#f8f9fa;border:1px solid #e2e8f0;padding:8px 12px'>
        <div style='font-size:9px;text-transform:uppercase;color:#888;font-weight:bold;letter-spacing:.5px'>$k</div>
        <div style='font-size:12px;font-weight:bold;color:#06033A;margin-top:3px'>$v</div></td>";
    $num_bl = 'BL-' . $cmd['numero_commande'];
    $notes = trim((string)($cmd['notes_livraison'] ?? ''));
    // Commande inter-site : le chauffeur enlève chez le site fournisseur.
    $inter     = !empty($cmd['site_source_id']);
    $chauffeur = trim((string)($cmd['livreur_nom'] ?? '')) ?: trim((string)($cmd['chauffeur'] ?? ''));
    $case_transport = $chauffeur !== ''
        ? "<div style='font-size:9px;color:#888'>Chauffeur :</div><div style='font-size:12px;font-weight:700;color:#06033A;margin-bottom:8px'>" . $e($chauffeur) . "</div>
           <div style='font-size:9px;color:#888'>Date et heure :</div><div style='border-bottom:1px solid #ccc;height:18px;margin-bottom:8px'></div>
           <div style='font-size:9px;color:#888'>Signature :</div><div style='height:44px'></div>"
        : $vide;

    $html = "<!DOCTYPE html><html><head><meta charset='UTF-8'><title>" . $e($num_bl) . "</title>
    <style>@page { margin: 1.5cm 1.5cm 2cm 1.5cm; } * { box-sizing: border-box; margin: 0; padding: 0; }
    body { font-family: Helvetica, Arial, sans-serif; font-size: 11px; color: #1a1a2e; }</style></head><body>
    <table width='100%' style='border-collapse:collapse;background-color:#06033A'><tr>
      <td style='padding:14px 18px;vertical-align:middle;width:110px'><div style='background:white;border-radius:6px;padding:5px 8px;display:inline-block'>" . pdf_logo_img('38px') . "</div></td>
      <td style='padding:14px 18px;vertical-align:middle'>
        <div style='color:white;font-size:17px;font-weight:bold'>BON DE LIVRAISON</div>
        <div style='color:rgba(255,255,255,0.65);font-size:10px;margin-top:3px'>Express Multiservices CI &mdash; EMUCI &nbsp;|&nbsp; " . ($inter ? "Sortie diverse" . (!empty($cmd['origine_numero']) ? " de " . $e($cmd['origine_numero']) : '') . " &nbsp;|&nbsp; " : '') . "Commande interne " . $e($cmd['numero_commande']) . "</div></td>
      <td align='right' style='padding:14px 18px;vertical-align:middle'><div style='color:#00AEEF;font-size:18px;font-weight:bold;letter-spacing:1px'>" . $e($num_bl) . "</div></td>
    </tr></table>
    <div style='height:5px;background-color:#1B75BC;margin-bottom:16px'></div>
    <table width='100%' style='border-collapse:collapse;margin-bottom:14px'>
      <tr>" . $info($inter ? 'Site fournisseur' : 'Expéditeur (dépôt)', $e($depot)) . $info('Destinataire (site)', $e($cmd['site_nom'])) . $info($inter ? "Date d'enlèvement" : "Date d'expédition", $date_exp) . "</tr>
      <tr>" . $info($inter ? 'Enlèvement organisé par' : 'Expédié par', $e($cmd['expediteur_nom'] ?: '-')) . $info('Demandeur', $e($cmd['agent'] ?: '-'))
            . $info('Quantité livrée / commandée', "$tot_liv / $tot_cmd") . "</tr>
    </table>"
    . (!empty($cmd['autorise_nom']) ? "<div style='background:#f0fdf4;border:1px solid #bbf7d0;padding:7px 13px;margin-bottom:14px;font-size:10.5px'>
        <b style='color:#15803d'>Enlèvement autorisé</b> par " . $e($cmd['autorise_nom']) . (!empty($cmd['autorise_fonction']) ? ' (' . $e($cmd['autorise_fonction']) . ')' : '')
        . (!empty($cmd['enlevement_autorise_at']) ? " le " . date('d/m/Y à H:i', strtotime($cmd['enlevement_autorise_at'])) : '') . "</div>" : '')
    . ($notes !== '' ? "<div style='background:#f0f7ff;border:1px solid #bfdbfe;padding:9px 13px;margin-bottom:14px'>
        <div style='font-size:9px;text-transform:uppercase;color:#1D4ED8;font-weight:700;letter-spacing:.5px;margin-bottom:4px'>Notes de livraison</div>
        <div style='font-size:11px'>" . nl2br($e($notes)) . "</div></div>" : '') . "
    <table width='100%' style='border-collapse:collapse;margin-bottom:12px'>
      <thead><tr>
        <th style='$th;text-align:center;width:24px'>#</th><th style='$th;text-align:left'>Article</th>
        <th style='$th;text-align:center'>Unité</th><th style='$th;text-align:center'>Qté cmd.</th>
        <th style='$th;text-align:center'>Qté livrée</th><th style='$th;text-align:left'>Observation</th>
        <th style='$th;text-align:center'>Reçu (site)</th>
      </tr></thead>
      <tbody>$rows</tbody>
    </table>
    <div style='font-size:9px;color:#666;margin-bottom:6px'>À l'arrivée, le site contrôle chaque ligne, note la quantité reçue dans la dernière colonne,
      signe ce bon et le joint (PDF) à la réception de la commande dans l'ERP.</div>
    <table width='100%' style='border-collapse:separate;border-spacing:10px 0;margin-top:22px'><tr>"
      . ($inter
          ? $case('Site fournisseur (remise au chauffeur)', $vide)
          : $case('Magasin (expéditeur)', "<div style='text-align:center'>$sig_exp<div style='font-size:11px;font-weight:700;color:#06033A'>"
                . $e($cmd['expediteur_nom'] ?: '-') . "</div><div style='font-size:10px;color:#888;margin-top:3px'>$date_exp</div></div>"))
      . $case(!empty($cmd['livreur_nom']) ? 'Livreur' : ($inter ? 'Chauffeur' : 'Transporteur'), $case_transport)
      . $case('Site (réceptionnaire)', $vide) . "
    </tr></table>
    </body></html>";

    $options = new \Dompdf\Options();
    $options->set('defaultFont', 'Helvetica');
    $options->set('isRemoteEnabled', false);
    $dompdf = new \Dompdf\Dompdf($options);
    $dompdf->loadHtml($html);
    $dompdf->setPaper('A4', 'portrait');
    $dompdf->render();
    $dompdf->stream(preg_replace('/[^a-zA-Z0-9_-]/', '', $num_bl) . '.pdf', ['Attachment' => false]);
    exit;
}

function _bdc_excel($cmd, $lignes, array $ctx = []) {
    $autoload = __DIR__.'/../vendor/autoload.php';
    if (!file_exists($autoload)) { header('Content-Type: text/plain'); echo 'PhpSpreadsheet non installé.'; exit; }
    require_once $autoload;
    $coord = fn(int $col, int $row): string =>
        \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($col) . $row;

    $sp = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
    $sh = $sp->getActiveSheet();
    $sh->setTitle('Bon de Commande');
    $sh->mergeCells('A1:H1');
    $sh->setCellValue('A1', 'BON DE COMMANDE — '.$cmd['numero_commande'].' — '.$cmd['site_nom']);
    $sh->getStyle('A1')->getFont()->setBold(true)->setSize(13);
    $sh->setCellValue('A2', 'Date:');   $sh->setCellValue('B2', date('d/m/Y', strtotime($cmd['created_at'])));
    $sh->setCellValue('A3', 'Agent:');  $sh->setCellValue('B3', $cmd['agent']);
    $sh->setCellValue('C2', 'Site:');   $sh->setCellValue('D2', $cmd['site_nom']);
    $sh->setCellValue('C3', 'Statut:'); $sh->setCellValue('D3', $cmd['statut']);

    $row = 5;
    $headers = ['Article','Unité','Cmd précédente','Stock site','Conso / sem.','Qté demandée','Qté livrée','Statut ligne'];
    foreach ($headers as $i => $h) {
        $cell = $coord($i + 1, $row);
        $sh->setCellValue($cell, $h);
        $sh->getStyle($cell)->getFont()->setBold(true);
        $sh->getStyle($cell)->getFill()
            ->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
            ->getStartColor()->setARGB('FF06033A');
        $sh->getStyle($cell)->getFont()->getColor()->setARGB('FFFFFFFF');
    }

    foreach ($lignes as $i => $l) {
        $r = $row + 1 + $i;
        $c = $ctx[$l['id']] ?? ['derniere'=>0,'stock_site'=>0,'conso'=>0];
        $sh->setCellValue($coord(1,$r), $l['libelle'].' ('.ucfirst($l['type_article']?:'article').')');
        $sh->setCellValue($coord(2,$r), $l['unite']);
        $sh->setCellValue($coord(3,$r), $c['derniere'] > 0 ? (int)$c['derniere'] : '—');
        $sh->setCellValue($coord(4,$r), (int)$c['stock_site']);
        $sh->setCellValue($coord(5,$r), $c['conso'] > 0 ? (int)$c['conso'] : '—');
        $sh->setCellValue($coord(6,$r), (int)$l['quantite']);
        $sh->setCellValue($coord(7,$r), $l['quantite_livree'] !== null ? (int)$l['quantite_livree'] : '—');
        $sh->setCellValue($coord(8,$r), $l['statut_ligne'] ?? '');
        // Mettre en rouge les lignes rejetées
        if (($l['statut_ligne'] ?? '') === 'rejete') {
            $sh->getStyle($coord(1,$r).':'.$coord(8,$r))
               ->getFont()->getColor()->setARGB('FFe74c3c');
        }
    }

    foreach (range('A','H') as $col) $sh->getColumnDimension($col)->setAutoSize(true);
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment;filename="BDC_'.$cmd['numero_commande'].'.xlsx"');
    (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($sp))->save('php://output');
}

include __DIR__ . '/../templates/header.php';
?>
<style>
.cmd-steps{display:flex;gap:0;margin-bottom:22px;overflow:hidden;border-radius:12px;border:1.5px solid var(--border)}
.step{flex:1;padding:14px 16px;text-align:center;cursor:pointer;transition:background .15s;border-right:1px solid var(--border)}
.step:last-child{border-right:none}
/* Téléphone : les étapes passent sur deux lignes au lieu d'être coupées. */
@media(max-width:768px){.cmd-steps{flex-wrap:wrap}.step{flex:1 1 25%;min-width:0;padding:10px 6px;border-bottom:1px solid var(--border)}}
.step .s-num{font-size:22px;font-weight:900;font-family:'Plus Jakarta Sans',sans-serif;line-height:1}
.step .s-lbl{font-size:10.5px;font-weight:600;color:var(--muted);text-transform:uppercase;margin-top:2px}
.step .s-sous{font-size:11px;font-weight:700;color:#92400E;margin-top:3px}
.step.s-attente .s-num{color:#92400E}.step.s-attente{background:#FEF3C7}
.step.s-valide .s-num{color:#1d4ed8}.step.s-valide{background:#DBEAFE}
.step.s-livraison .s-num{color:#f39c12}.step.s-livraison{background:#FFF7ED}
.step.s-recu .s-num{color:#065f46}.step.s-recu{background:#D1FAE5}
.step.s-servie .s-num{color:#0f766e}.step.s-servie{background:#CCFBF1}
.step:hover{filter:brightness(.96)}
.st-en_attente{background:#fef3c7;color:#92400e}
.st-en_attente_livraison{background:#dbeafe;color:#1d4ed8}
.st-modification_demandee{background:#ede9fe;color:#5b21b6}
.st-en_cours_livraison{background:#fff7ed;color:#c2410c}
.st-recu{background:#d1fae5;color:#065f46}
.st-rejete{background:#fee2e2;color:#991b1b}
.st-annule{background:#f1f5f9;color:#64748b}
.st-badge{padding:3px 10px;border-radius:20px;font-size:12px;font-weight:700;white-space:nowrap}
/* Tableau coordinateur */
.coord-table th{background:#06033A;color:white}
.coord-table td{vertical-align:middle}
.qte-input{width:80px;padding:6px 8px;border:1.5px solid var(--border);border-radius:8px;font-size:13px;text-align:center;font-weight:700}
.qte-input:focus{border-color:#1B75BC;outline:none;box-shadow:0 0 0 2px rgba(27,117,188,.15)}
.hist-chip{display:inline-block;padding:2px 7px;border-radius:6px;font-size:10.5px;font-weight:700;background:var(--tertiary);color:var(--muted)}
/* ── Écran du livreur ─────────────────────────────────────────────── */
.liv{max-width:1100px}
.liv-cpts{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px;margin-bottom:22px}
.liv-cpt{display:flex;align-items:center;gap:14px;padding:14px 16px;background:var(--white);border:1.5px solid var(--border);border-radius:var(--radius)}
.liv-cpt-ic{flex:none;width:40px;height:40px;border-radius:12px;display:grid;place-items:center;font-size:20px}
.liv-cpt-ic.recup{background:var(--primary-l);color:var(--primary-d)}
.liv-cpt-ic.livrer{background:#FFEDD5;color:#9A3412}
.liv-cpt-n{display:block;font-family:'Plus Jakarta Sans',sans-serif;font-size:26px;font-weight:800;line-height:1;color:var(--text);font-variant-numeric:tabular-nums}
.liv-cpt-l{display:block;margin-top:3px;font-size:13px;font-weight:600;color:var(--muted)}
.liv-h{font-family:'Plus Jakarta Sans',sans-serif;font-size:15px;font-weight:700;color:var(--text);margin:0 0 12px}
.liv-liste{list-style:none;display:grid;grid-template-columns:repeat(auto-fill,minmax(min(100%,340px),1fr));gap:14px;margin:0 0 26px;padding:0}
@keyframes livNouveau{from{box-shadow:0 0 0 3px var(--primary-d)}to{box-shadow:var(--shadow)}}
.liv-carte.live-nouveau{animation:livNouveau 3s cubic-bezier(.25,1,.5,1)}
.liv-attente{margin:-6px 0 0;font-size:12.5px;line-height:1.45;color:#92400e}
.liv-action:disabled{background:#F1F5F9;color:#64748b;border:1.5px dashed #CBD5E1;cursor:not-allowed}
.liv-carte{min-width:0;display:flex;flex-direction:column;gap:14px;padding:16px;background:var(--white);border:1.5px solid var(--border);border-radius:var(--radius);box-shadow:var(--shadow)}
.liv-tete{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:6px 10px;min-width:0}
.liv-num{font-family:'Plus Jakarta Sans',sans-serif;font-size:14.5px;font-weight:800;color:var(--text);font-variant-numeric:tabular-nums;white-space:nowrap}
.liv-etat{flex:none;display:inline-flex;align-items:center;gap:5px;padding:4px 10px;border-radius:999px;font-size:12px;font-weight:700;white-space:nowrap}
.liv-etat.recup{background:var(--primary-l);color:var(--primary-d)}
.liv-etat.livrer{background:#FFEDD5;color:#9A3412}
.liv-etat.attente{background:#FEF3C7;color:#8A5A00}
.liv-etat.recue{background:#D1FAE5;color:#065F46}
/* Itinéraire : deux étapes reliées, la première cochée une fois la commande récupérée. */
.liv-trajet{list-style:none;margin:0;padding:0;display:grid;gap:0}
.liv-etape{position:relative;display:grid;grid-template-columns:22px minmax(0,1fr);column-gap:10px;padding-bottom:12px}
.liv-etape:last-child{padding-bottom:0}
.liv-etape::before{content:"";position:absolute;left:10px;top:22px;bottom:0;border-left:1.5px dashed var(--border)}
.liv-etape:last-child::before{display:none}
.liv-point{width:22px;height:22px;border-radius:50%;display:grid;place-items:center;font-size:12px;background:var(--white);border:1.5px solid var(--primary-d);color:var(--primary-d)}
.liv-etape.fait .liv-point{background:var(--success-d);border-color:var(--success-d);color:#fff}
.liv-etape.arrivee .liv-point{border-color:#C2410C;color:#C2410C}
.liv-etape-t{font-size:12px;font-weight:700;color:var(--muted);line-height:22px}
.liv-etape-d{grid-column:2;min-width:0}
.liv-lieu{display:block;font-size:15px;font-weight:700;color:var(--text);overflow-wrap:anywhere}
.liv-etape.fait .liv-lieu{color:var(--muted);font-weight:600}
.liv-tel{display:inline-flex;align-items:center;gap:6px;min-height:44px;font-size:13.5px;font-weight:600;color:var(--primary-d);text-decoration:none}
.liv-tel:hover{text-decoration:underline}
.liv-contact{display:block;font-size:13px;color:var(--muted);margin-top:2px}
.liv-quoi{border-top:1px solid var(--border);padding-top:12px}
.liv-quoi-t{font-size:12px;font-weight:700;color:var(--muted);margin-bottom:6px}
.liv-quoi ul{list-style:none;margin:0;padding:0;display:grid;gap:4px}
.liv-quoi li{display:flex;justify-content:space-between;gap:12px;font-size:13.5px;color:var(--text)}
.liv-quoi li span:first-child{min-width:0;overflow-wrap:anywhere}
.liv-quoi li span:last-child{flex:none;font-weight:700;font-variant-numeric:tabular-nums}
.liv-quoi .liv-plus{color:var(--muted);font-size:13px}
.liv-action{width:100%;min-height:52px;font-size:14.5px;border-radius:12px;transition:background-color .18s cubic-bezier(.25,1,.5,1),transform .12s cubic-bezier(.25,1,.5,1)}
.liv-action:active{transform:scale(.98)}
.liv-action.livrer{background:var(--success-d);color:#fff;box-shadow:none}
.liv-action.livrer:hover{background:#086445}
.liv-confirmer{background:var(--success-d);color:#fff}
.liv-confirmer:hover{background:#086445}
.liv-confirmer:disabled{opacity:.55;cursor:not-allowed}
.liv-choix{display:grid;gap:8px}
.liv-photo{width:100%;min-height:48px}
.liv-apercu{display:flex;align-items:center;gap:12px;padding:10px;margin-bottom:10px;border:1.5px solid var(--border);border-radius:12px;background:var(--tertiary)}
.liv-apercu[hidden]{display:none}
.liv-apercu img{width:64px;height:64px;object-fit:cover;border-radius:8px;flex:none}
.liv-apercu-doc{width:64px;height:64px;display:grid;place-items:center;border-radius:8px;background:var(--white);font-size:30px;color:var(--danger-d);flex:none}
.liv-apercu-doc[hidden]{display:none}
.liv-apercu-t{display:flex;flex-direction:column;gap:2px;min-width:0;font-size:13px;color:var(--muted);overflow-wrap:anywhere}
.liv-apercu-t strong{font-size:14px;color:var(--success-d)}
[data-theme="dark"] .liv-apercu-t strong{color:#6EE7B7}
.liv-sec{display:flex;gap:8px}
.liv-sec .btn{flex:1;min-height:44px}
.liv-vide{display:flex;flex-direction:column;align-items:center;text-align:center;gap:6px;padding:34px 18px;margin-bottom:26px;background:var(--white);border:1.5px dashed var(--border);border-radius:var(--radius)}
.liv-vide i{font-size:30px;color:var(--primary-d)}
.liv-vide strong{font-size:15px;color:var(--text)}
.liv-vide span{font-size:13.5px;color:var(--muted);max-width:42ch}
.liv-hist{background:var(--white);border:1.5px solid var(--border);border-radius:var(--radius)}
.liv-hist summary{display:flex;align-items:center;justify-content:space-between;gap:10px;min-height:52px;padding:0 16px;cursor:pointer;font-weight:700;font-size:14px;color:var(--text);list-style:none}
.liv-hist summary::-webkit-details-marker{display:none}
.liv-hist summary i{transition:transform .2s cubic-bezier(.25,1,.5,1)}
.liv-hist[open] summary i{transform:rotate(180deg)}
.liv-hist-l{list-style:none;margin:0;padding:0 16px 8px}
.liv-hist-l li{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:4px 10px;padding:10px 0;border-top:1px solid var(--border)}
.liv-hist-l .liv-num{font-size:14px}
.liv-hist-l small{flex-basis:100%;font-size:13px;color:var(--muted)}
.liv-hist-vide{padding:0 16px 14px;font-size:13.5px;color:var(--muted)}
/* Téléphone : l'icône des compteurs cède sa place au libellé. */
@media (max-width:480px){.liv-cpt{padding:12px 14px}.liv-cpt-ic{display:none}.liv-cpt-l{white-space:nowrap}}
@media (prefers-reduced-motion:reduce){.liv-action,.liv-hist summary i{transition:none}.liv-action:active{transform:none}.liv-carte.live-nouveau{animation:none;box-shadow:0 0 0 3px var(--primary-d)}}
[data-theme="dark"] .liv-cpt-ic.livrer,[data-theme="dark"] .liv-etat.livrer{background:rgba(251,146,60,.16);color:#FDBA74}
[data-theme="dark"] .liv-cpt-ic.recup,[data-theme="dark"] .liv-etat.recup{background:rgba(124,146,255,.18);color:#C7D2FE}
[data-theme="dark"] .liv-etat.attente{background:rgba(251,191,36,.16);color:#FCD34D}
[data-theme="dark"] .liv-etat.recue{background:rgba(52,211,153,.16);color:#6EE7B7}
[data-theme="dark"] .liv-point{border-color:#A5B4FC;color:#A5B4FC}
[data-theme="dark"] .liv-etape.arrivee .liv-point{border-color:#FDBA74;color:#FDBA74}
[data-theme="dark"] .liv-tel{color:#A5B4FC}
/* ── Scan des bobines (douchette ou appareil photo) ───────────────── */
.scan-bar{margin-bottom:14px}
.scan-bar[hidden]{display:none}
.scan-ligne{display:flex;gap:8px;align-items:stretch}
.scan-champ{position:relative;flex:1;min-width:0}
.scan-champ i{position:absolute;left:12px;top:50%;transform:translateY(-50%);font-size:19px;color:var(--primary-d);pointer-events:none}
.scan-champ input{padding-left:40px;min-height:46px;border-radius:10px;font-size:14px}
.scan-cam-btn{flex:none;min-height:46px}
.scan-cam{position:relative;margin-top:10px;border-radius:12px;overflow:hidden;background:#0B1020;aspect-ratio:4/3;max-height:300px;display:grid;place-items:center}
.scan-cam[hidden]{display:none}
.scan-cam video{width:100%;height:100%;object-fit:cover}
.scan-viseur{position:absolute;inset:18% 22%;border:2.5px solid rgba(255,255,255,.9);border-radius:14px;box-shadow:0 0 0 999px rgba(11,16,32,.35);pointer-events:none}
.scan-cam-msg{position:absolute;left:10px;right:10px;bottom:10px;text-align:center;font-size:12.5px;font-weight:600;color:#fff;text-shadow:0 1px 2px rgba(0,0,0,.6)}
.scan-cam-stop{position:absolute;top:8px;right:8px;min-height:40px;padding:6px 12px;font-size:12.5px;background:rgba(255,255,255,.92);color:#1E2B4A}
.scan-retour{display:grid;gap:6px;margin-top:8px}
.scan-msg{display:flex;gap:10px;align-items:flex-start;padding:9px 11px;border-radius:10px;font-size:13px;line-height:1.35;border:1.5px solid transparent}
.scan-msg i{flex:none;font-size:18px;margin-top:-1px}
.scan-msg strong{font-family:monospace;font-size:13px}
.scan-msg.ok{background:#ECFDF5;border-color:#A7F3D0;color:#065F46}
.scan-msg.info{background:var(--primary-l);border-color:#C7D2FE;color:var(--primary-d)}
.scan-msg.alerte{background:#FFFBEB;border-color:#FDE68A;color:#8A5A00}
.scan-msg.erreur{background:#FEF2F2;border-color:#FECACA;color:#991B1B}
.scan-msg.ancien{opacity:.6}
@keyframes scanFlash{from{background:#BBF7D0}to{background:#fff}}
.bob-item.scan-ok{animation:scanFlash 1.6s cubic-bezier(.25,1,.5,1)}
@media (prefers-reduced-motion:reduce){.bob-item.scan-ok{animation:none;background:#DCFCE7}}
@media (max-width:520px){.scan-cam-btn span{display:none}}
[data-theme="dark"] .scan-msg.ok{background:rgba(52,211,153,.12);border-color:rgba(52,211,153,.35);color:#6EE7B7}
[data-theme="dark"] .scan-msg.info{background:rgba(124,146,255,.14);border-color:rgba(124,146,255,.35);color:#C7D2FE}
[data-theme="dark"] .scan-msg.alerte{background:rgba(251,191,36,.12);border-color:rgba(251,191,36,.35);color:#FCD34D}
[data-theme="dark"] .scan-msg.erreur{background:rgba(248,113,113,.12);border-color:rgba(248,113,113,.35);color:#FCA5A5}
</style>

<?php
// Libellés vus par le coordinateur : il ne valide ni ne prépare lui-même,
// « À valider » / « À préparer » lui laissaient croire qu'il devait agir.
$lbl_attente = $is_coord ? 'En attente de validation' : 'À valider';
$lbl_prepa   = $is_coord ? 'En préparation' : 'À préparer';
// Commande prête : un seul nom pour le badge, la tuile et le filtre. Sans
// livreur, c'est le gestionnaire de stock qui l'expédie : le badge disait
// « Prête à enlever », un statut introuvable dans le filtre.
$lbl_prete   = $is_coord ? 'Prête à partir' : ($livreur_ok ? 'Prête à enlever' : 'Prête à expédier');
$lbl_pretes  = $is_coord ? 'Prêtes à partir' : ($livreur_ok ? 'Prêtes à enlever' : 'Prêtes à expédier');
// Filtre « À expédier » : pour qui expédie lui-même (étape livreur en attente).
$filtre_a_expedier = $flux_ok && !$livreur_ok && !$is_coord && !$kpi_magasinier;
?>
<?php if ($liv_vue):
    // À récupérer : seulement ce que l'Administration a autorisé.
    // Étape livreur en attente : il n'a plus rien à récupérer.
    $liv_a_recup  = $livreur_ok ? count(array_filter($liv_cours, fn($c) => $c['statut'] === 'prete_enlevement' && cflux_enlevement_autorise($c))) : 0;
    $liv_a_livrer = count(array_filter($liv_cours, fn($c) => $c['statut'] === 'en_cours_livraison'));
    $liv_fmt = fn(?string $d) => $d ? date('d/m à H:i', strtotime($d)) : '';
?>
<!-- ═══ ÉCRAN DU LIVREUR ═══ -->
<section class="liv" id="livVue" data-live aria-label="Mes livraisons">
  <div class="liv-cpts">
    <div class="liv-cpt">
      <span class="liv-cpt-ic recup" aria-hidden="true"><i class="ph ph-package"></i></span>
      <span><span class="liv-cpt-n"><?= $liv_a_recup ?></span><span class="liv-cpt-l">À récupérer</span></span>
    </div>
    <div class="liv-cpt">
      <span class="liv-cpt-ic livrer" aria-hidden="true"><i class="ph ph-truck"></i></span>
      <span><span class="liv-cpt-n"><?= $liv_a_livrer ?></span><span class="liv-cpt-l">À livrer</span></span>
    </div>
  </div>

  <h2 class="liv-h">En cours</h2>
  <?php if (!$liv_cours): ?>
  <div class="liv-vide">
    <i class="ph ph-truck" aria-hidden="true"></i>
    <strong>Aucune commande à récupérer ni à livrer.</strong>
    <span>Le gestionnaire de stock vous préviendra par notification dès qu'une commande vous sera confiée.</span>
  </div>
  <?php else: ?>
  <ol class="liv-liste">
    <?php foreach ($liv_cours as $c):
        $a_livrer = $c['statut'] === 'en_cours_livraison';
        $num = h($c['numero_commande']);
        $depart = $c['depart'] ? implode(' · ', array_map('h', $c['depart'])) : 'Dépôt (voir le bon de livraison)';
        $items = $c['items']; $plus = max(0, count($items) - 4); ?>
    <li class="liv-carte" data-cle="<?= (int)$c['id'] ?>-<?= h($c['statut']) ?><?= cflux_enlevement_autorise($c) ? '' : '-attente' ?>">
      <div class="liv-tete">
        <span class="liv-num"><?= $num ?></span>
        <?php if ($a_livrer): ?>
        <span class="liv-etat livrer"><i class="ph ph-truck" aria-hidden="true"></i> À livrer</span>
        <?php elseif (!$livreur_ok): ?>
        <span class="liv-etat attente"><i class="ph ph-pause" aria-hidden="true"></i> Ne pas récupérer</span>
        <?php elseif (!cflux_enlevement_autorise($c)): ?>
        <span class="liv-etat attente"><i class="ph ph-hourglass" aria-hidden="true"></i> Autorisation attendue</span>
        <?php else: ?>
        <span class="liv-etat recup"><i class="ph ph-package" aria-hidden="true"></i> À récupérer</span>
        <?php endif; ?>
      </div>

      <ol class="liv-trajet" aria-label="Itinéraire">
        <li class="liv-etape <?= $a_livrer ? 'fait' : '' ?>">
          <span class="liv-point" aria-hidden="true"><?php if ($a_livrer): ?><i class="ph-bold ph-check"></i><?php endif; ?></span>
          <span class="liv-etape-t"><?= $a_livrer ? 'Récupérée à' : 'Récupérer à' ?></span>
          <div class="liv-etape-d">
            <span class="liv-lieu"><?= $depart ?></span>
            <?php if ($a_livrer && !empty($c['livraison_at'])): ?><span class="liv-contact">le <?= $liv_fmt($c['livraison_at']) ?></span><?php endif; ?>
            <?php if (!$a_livrer && ($k = $c['contact_depart'])): ?>
              <?php if (liv_tel($k['telephone'])): ?>
              <a class="liv-tel" href="tel:<?= h(liv_tel($k['telephone'])) ?>"><i class="ph ph-phone" aria-hidden="true"></i> <?= h($k['nom']) ?> · <?= h($k['telephone']) ?></a>
              <?php else: ?><span class="liv-contact">Contact : <?= h($k['nom']) ?></span><?php endif; ?>
            <?php endif; ?>
          </div>
        </li>
        <li class="liv-etape arrivee">
          <span class="liv-point" aria-hidden="true"><i class="ph-fill ph-map-pin"></i></span>
          <span class="liv-etape-t">Livrer à</span>
          <div class="liv-etape-d">
            <span class="liv-lieu"><?= h($c['site_nom'] ?? '') ?></span>
            <?php if ($k = $c['contact_arrivee']): ?>
              <?php if (liv_tel($k['telephone'])): ?>
              <a class="liv-tel" href="tel:<?= h(liv_tel($k['telephone'])) ?>"><i class="ph ph-phone" aria-hidden="true"></i> <?= h($k['nom']) ?> · <?= h($k['telephone']) ?></a>
              <?php else: ?><span class="liv-contact">Contact : <?= h($k['nom']) ?> (pas de téléphone enregistré)</span><?php endif; ?>
            <?php endif; ?>
          </div>
        </li>
      </ol>

      <?php if ($items): ?>
      <div class="liv-quoi">
        <div class="liv-quoi-t"><?= count($items) ?> article<?= count($items) > 1 ? 's' : '' ?> à transporter</div>
        <ul>
          <?php foreach (array_slice($items, 0, 4) as $it): ?>
          <li><span><?= h($it['libelle']) ?></span><span><?= h($it['qte']) ?></span></li>
          <?php endforeach; ?>
          <?php if ($plus): ?><li class="liv-plus">et <?= $plus ?> autre<?= $plus > 1 ? 's' : '' ?> (voir le détail)</li><?php endif; ?>
        </ul>
      </div>
      <?php endif; ?>

      <?php if ($a_livrer): ?>
      <button type="button" class="btn liv-action livrer" onclick="ouvrirLivrer(<?= (int)$c['id'] ?>,'<?= $num ?>')"><i class="ph ph-camera" aria-hidden="true"></i> Livrer (photo du BL)</button>
      <?php elseif (!$livreur_ok): ?>
      <button type="button" class="btn liv-action" disabled aria-describedby="livAut<?= (int)$c['id'] ?>"><i class="ph ph-pause" aria-hidden="true"></i> Récupérer</button>
      <p class="liv-attente" id="livAut<?= (int)$c['id'] ?>">Livraison par livreur en attente : ne la récupérez pas, le gestionnaire de stock l'expédie.</p>
      <?php elseif (!cflux_enlevement_autorise($c)): ?>
      <button type="button" class="btn liv-action" disabled aria-describedby="livAut<?= (int)$c['id'] ?>"><i class="ph ph-hourglass" aria-hidden="true"></i> Récupérer</button>
      <p class="liv-attente" id="livAut<?= (int)$c['id'] ?>"><?= !empty($c['enlevement_refuse_at'])
          ? "Enlèvement refusé par l'Administration : ne la récupérez pas. Le gestionnaire de stock vous recontactera."
          : "Attendez l'autorisation d'un N+1 de l'Administration : vous serez prévenu par notification." ?></p>
      <?php else: ?>
      <button type="button" class="btn btn-primary liv-action" onclick="recupererCommande(<?= (int)$c['id'] ?>,'<?= $num ?>',this)"><i class="ph ph-package" aria-hidden="true"></i> Récupérer</button>
      <?php endif; ?>
      <div class="liv-sec">
        <button type="button" class="btn btn-secondary" onclick="voirDetail(<?= (int)$c['id'] ?>,'<?= $num ?>')"><i class="ph ph-eye" aria-hidden="true"></i> Détail</button>
        <a class="btn btn-secondary" href="?id=<?= (int)$c['id'] ?>&amp;bl=1" target="_blank" rel="noopener" aria-label="Bon de livraison (PDF)"><i class="ph ph-file-text" aria-hidden="true"></i> BL</a>
      </div>
    </li>
    <?php endforeach; ?>
  </ol>
  <?php endif; ?>

  <details class="liv-hist" id="livHist">
    <summary><span>Livrées sur 7 jours <span style="color:var(--muted);font-weight:600">(<?= count($liv_hist) ?>)</span></span> <i class="ph ph-caret-down" aria-hidden="true"></i></summary>
    <?php if (!$liv_hist): ?>
    <p class="liv-hist-vide">Aucune livraison ces 7 derniers jours.</p>
    <?php else: ?>
    <ul class="liv-hist-l">
      <?php foreach ($liv_hist as $c): ?>
      <li>
        <span class="liv-num"><?= h($c['numero_commande']) ?></span>
        <?php if ($c['statut'] === 'recu'): ?>
        <span class="liv-etat recue"><i class="ph ph-check-circle" aria-hidden="true"></i> Reçue</span>
        <?php else: ?>
        <span class="liv-etat attente"><i class="ph ph-hourglass" aria-hidden="true"></i> À réceptionner</span>
        <?php endif; ?>
        <small><?= h($c['site_nom'] ?? '') ?> · livrée le <?= $liv_fmt($c['livree_at']) ?></small>
      </li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>
  </details>
</section>
<?php else: ?>
<!-- ÉTAPES WORKFLOW (KPIs cliquables) -->
<div class="cmd-steps" id="cmdSteps" data-live>
  <?php if ($autor_ok): /* N+1 de l'Administration : les enlèvements à autoriser d'abord */ ?>
  <div class="step s-attente" onclick="filtrer('a_autoriser')">
    <div class="s-num"><?= $kpi['a_autoriser'] ?></div>
    <div class="s-lbl"><i class="ph ph-shield-check" aria-hidden="true"></i> Enlèvements à autoriser</div>
  </div>
  <?php endif; ?>
  <?php if ($autor_seul): /* rien d'autre à suivre sans le droit du module */ ?>
  <?php elseif ($kpi_magasinier): /* magasinier : les étapes de son entrepôt */ ?>
  <div class="step s-valide" onclick="filtrer('en_attente_livraison')">
    <div class="s-num"><?= $kpi['a_preparer'] ?></div>
    <div class="s-lbl"><i class="ph ph-clipboard-text" aria-hidden="true"></i> À préparer</div>
  </div>
  <div class="step s-attente" onclick="filtrer('prete_enlevement')">
    <div class="s-num"><?= $kpi['pretes'] ?></div>
    <div class="s-lbl"><i class="ph ph-package" aria-hidden="true"></i> <?= $lbl_pretes ?></div>
  </div>
  <div class="step s-livraison" onclick="filtrer('livraison')">
    <div class="s-num"><?= $kpi['en_cours'] ?></div>
    <div class="s-lbl"><i class="ph ph-truck" aria-hidden="true"></i> En livraison</div>
  </div>
  <div class="step s-recu" onclick="filtrer('recu')">
    <div class="s-num"><?= $kpi['recu'] ?></div>
    <div class="s-lbl"><i class="ph ph-check-circle" aria-hidden="true"></i> Reçu</div>
  </div>
  <?php else: ?>
  <div class="step s-attente" onclick="filtrer('en_attente')">
    <div class="s-num"><?= $kpi['attente'] ?></div>
    <div class="s-lbl">⏳ <?= $lbl_attente ?></div>
  </div>
  <div class="step s-attente" onclick="filtrer('modification_demandee')">
    <div class="s-num"><?= $kpi['a_corriger'] ?></div>
    <div class="s-lbl">✏️ À corriger</div>
  </div>
  <div class="step s-valide" onclick="filtrer('en_attente_livraison')">
    <div class="s-num"><?= $kpi['a_preparer'] ?></div>
    <div class="s-lbl"><i class="ph ph-clipboard-text" aria-hidden="true"></i> <?= $lbl_prepa ?></div>
  </div>
  <?php if ($flux_ok): /* étape où le gestionnaire agit : expédier ou désigner le livreur */ ?>
  <div class="step s-valide" onclick="filtrer('prete_enlevement')">
    <div class="s-num"><?= $kpi['pretes'] ?></div>
    <div class="s-lbl"><i class="ph ph-package" aria-hidden="true"></i> <?= $lbl_pretes ?></div>
    <?php if ($filtre_a_expedier && $kpi['a_expedier'] > 0): ?>
    <div class="s-sous" style="color:#15803d" onclick="event.stopPropagation();filtrer('a_expedier')">dont <?= $kpi['a_expedier'] ?> à expédier</div>
    <?php endif; ?>
    <?php if ($autor_actif && !$is_coord && $kpi['a_autoriser'] > 0): ?>
    <div class="s-sous">dont <?= $kpi['a_autoriser'] ?> à autoriser</div>
    <?php endif; ?>
  </div>
  <?php endif; ?>
  <div class="step s-livraison" onclick="filtrer('livraison')">
    <div class="s-num"><?= $kpi['en_cours'] ?></div>
    <div class="s-lbl"><i class="ph ph-truck" aria-hidden="true"></i> En livraison</div>
  </div>
  <div class="step s-recu" onclick="filtrer('recu')">
    <div class="s-num"><?= $kpi['recu'] ?></div>
    <div class="s-lbl"><i class="ph ph-check-circle" aria-hidden="true"></i> Reçu</div>
  </div>
  <?php /* commandes entièrement servies par sorties diverses : terminées,
           sans passer par l'entrepôt ni la réception */ ?>
  <div class="step s-servie" onclick="filtrer('livre')" title="Commandes entièrement servies par sorties diverses">
    <div class="s-num"><?= $kpi['servie'] ?></div>
    <div class="s-lbl"><i class="ph ph-check-circle" aria-hidden="true"></i> Servie</div>
  </div>
  <?php endif; ?>
</div>

<!-- TOOLBAR -->
<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:18px;flex-wrap:wrap;gap:10px">
  <form method="GET" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center" id="frmFiltres">
    <?php if(!$site_force): ?>
    <select name="site" onchange="cmdFiltrer(this.form)" aria-label="<?= $kpi_magasinier ? 'Filtrer par site demandeur' : 'Filtrer par site' ?>" style="padding:9px 12px;border:1.5px solid var(--border);border-radius:9px;font-size:13px;background:white;outline:none">
      <option value=""><?= $kpi_magasinier ? 'Tous les sites demandeurs' : 'Tous les sites' ?></option>
      <?php foreach($sites_list as $s): ?>
      <option value="<?= $s['id'] ?>" <?= $f_site==$s['id']?'selected':'' ?>><?= h($s['nom']) ?></option>
      <?php endforeach; ?>
    </select>
    <?php endif; ?>
    <select name="statut" id="selStatut" onchange="cmdFiltrer(this.form)" aria-label="Filtrer par statut" style="padding:9px 12px;border:1.5px solid var(--border);border-radius:9px;font-size:13px;background:white;outline:none">
      <option value="">Tous statuts</option>
      <?php if (!$kpi_magasinier): ?>
      <option value="en_attente" <?= $f_statut==='en_attente'?'selected':'' ?>>⏳ En attente validation</option>
      <option value="modification_demandee" <?= $f_statut==='modification_demandee'?'selected':'' ?>>✏️ À corriger</option>
      <?php endif; ?>
      <option value="en_attente_livraison" <?= $f_statut==='en_attente_livraison'?'selected':'' ?>>📋 <?= $lbl_prepa ?></option>
      <?php if($flux_ok): ?>
      <option value="prete_enlevement" <?= $f_statut==='prete_enlevement'?'selected':'' ?>>📦 <?= $lbl_prete ?></option>
      <?php if($filtre_a_expedier): ?><option value="a_expedier" <?= $f_statut==='a_expedier'?'selected':'' ?>>🚀 À expédier (prête<?= $autor_actif ? ' et autorisée' : '' ?>)</option><?php endif; ?>
      <?php if($autor_actif): ?><option value="a_autoriser" <?= $f_statut==='a_autoriser'?'selected':'' ?>>🔐 Enlèvement à autoriser</option><?php endif; ?>
      <?php endif; ?>
      <option value="livraison" <?= $f_statut==='livraison'?'selected':'' ?>>🚚 En livraison (en route et livrées)</option>
      <option value="en_cours_livraison" <?= $f_statut==='en_cours_livraison'?'selected':'' ?>>🚚 En route</option>
      <?php if($flux_ok): ?>
      <option value="livree_site" <?= $f_statut==='livree_site'?'selected':'' ?>>📥 À réceptionner (livrée)</option>
      <?php endif; ?>
      <option value="recu" <?= $f_statut==='recu'?'selected':'' ?>>✅ Reçu</option>
      <option value="livre" <?= $f_statut==='livre'?'selected':'' ?>>✅ Servie (sorties diverses)</option>
      <?php if (!$kpi_magasinier): ?>
      <option value="rejete" <?= $f_statut==='rejete'?'selected':'' ?>>❌ Rejeté</option>
      <option value="annule" <?= $f_statut==='annule'?'selected':'' ?>>🚫 Annulé</option>
      <?php endif; ?>
    </select>
  </form>
  <?php if($peut_reappro): ?>
  <button class="btn btn-secondary" onclick="ouvrirReappro()" title="Demander à un site de céder du stock à l'entrepôt ou au magasin">
    <i class="ph ph-arrows-left-right" aria-hidden="true"></i> Réapprovisionner un dépôt
  </button>
  <?php endif; ?>
  <?php if($can_create): ?>
  <button class="btn btn-primary" onclick="ouvrirNouvelle()">
    <i class="ph-duotone ph-plus"></i> Nouvelle commande
  </button>
  <?php endif; ?>
</div>

<!-- LISTE COMMANDES -->
<div class="card" id="cmdResultCard" data-live>
  <div class="card-header">
    <h3><i class="ph-duotone ph-shopping-cart"></i> Commandes <span style="font-size:12px;font-weight:400;color:var(--muted)">(<?= count($commandes) ?>)</span></h3>
  </div>
  <div class="table-wrap">
    <table class="cartes-tel" data-lignes-visibles="4" data-remplir-ecran="24">
      <thead><tr>
        <th data-carte="titre">N° Commande</th><th>Site</th><th>Date</th>
        <th style="text-align:center">Articles</th>
        <?php if($voir_prix): ?><th style="text-align:right">Total HT</th><?php endif; ?>
        <th data-carte="badge">Statut</th><th>Agent</th>
        <th style="text-align:center" data-carte="actions">Actions</th>
      </tr></thead>
      <tbody>
      <?php if(empty($commandes)): ?>
        <tr><td colspan="8" style="text-align:center;padding:40px;color:var(--muted)">Aucune commande.</td></tr>
      <?php else: foreach($commandes as $cmd): ?>
        <tr data-cle="<?= (int)$cmd['id'] ?>">
          <td style="font-family:monospace;font-weight:700;color:var(--primary-d);white-space:nowrap"><?= h($cmd['numero_commande']) ?>
            <?php if(!empty($cmd['origine_numero'])): ?>
            <div style="font-family:inherit;font-size:11px;font-weight:600;color:#6D28D9;margin-top:2px" title="Commande née de la commande <?= h($cmd['origine_numero']) ?>">↳ <?= !empty($cmd['site_source_id']) ? 'sortie diverse' : 'reprise' ?> de <?= h($cmd['origine_numero']) ?></div>
            <?php elseif($cis_ok && cflux_est_reappro($cmd)): ?>
            <div style="font-family:inherit;font-size:11px;font-weight:600;color:#6D28D9;margin-top:2px" title="Sortie diverse demandée par le gestionnaire de stock pour réapprovisionner le dépôt">↳ réapprovisionnement</div>
            <?php elseif($flux_ok && cflux_est_transfert_depots($cmd)): ?>
            <div style="font-family:inherit;font-size:11px;font-weight:600;color:#6D28D9;margin-top:2px" title="Réapprovisionnement d'un dépôt par l'autre dépôt">↳ transfert entre dépôts</div>
            <?php endif; ?>
            <?php if((int)($cmd['nb_sorties'] ?? 0) > 0): ?>
            <div style="font-family:inherit;font-size:11px;font-weight:600;color:#6D28D9;margin-top:2px"><?= (int)$cmd['nb_sorties'] ?> sortie<?= (int)$cmd['nb_sorties'] > 1 ? 's' : '' ?> diverse<?= (int)$cmd['nb_sorties'] > 1 ? 's' : '' ?></div>
            <?php endif; ?>
          </td>
          <td style="font-size:13px"><?= h($cmd['site_nom']??'—') ?>
            <?php if(!empty($cmd['site_source_id'])): ?>
            <div style="margin-top:3px"><span style="background:#EDE9FE;color:#5B21B6;padding:1px 7px;border-radius:8px;font-size:11px;font-weight:700;white-space:nowrap" title="Sortie diverse : fournie par <?= h($cmd['site_source_nom'] ?? '') ?>"><i class="ph ph-arrows-left-right" aria-hidden="true"></i> depuis <?= h($cmd['site_source_nom'] ?? '?') ?></span></div>
            <?php endif; ?>
          </td>
          <td style="font-size:12px;white-space:nowrap"><?= fmt_date($cmd['created_at'],'d/m/Y') ?></td>
          <td style="text-align:center;font-weight:700">
            <?= $cmd['nb_lignes'] ?>
            <?php if($cmd['nb_rejets']>0): ?>
              <span style="background:#FEE2E2;color:#991B1B;padding:1px 6px;border-radius:8px;font-size:12px;font-weight:700"><i class="ph ph-x-circle" aria-hidden="true"></i><?= $cmd['nb_rejets'] ?></span>
            <?php endif; ?>
          </td>
          <?php if($voir_prix): ?>
          <td style="text-align:right;font-size:13px;font-weight:700"><?= $cmd['total_ht']>0?fmt_number($cmd['total_ht']).' FCFA':'—' ?></td>
          <?php endif; ?>
          <td>
            <?php $bob_a_choisir = ($cmd['statut']==='en_attente_livraison' && (int)$cmd['nb_lignes_bobine'] > 0) ? cmdbob_lignes_a_choisir((int)$cmd['id']) : 0;
                  // Inter-site : qui choisit les bobines (site fournisseur ou GSB),
                  // et le coordinateur fournisseur n'agit qu'en tant que tel.
                  $_inter    = !empty($cmd['site_source_id']);
                  $_cmd_bob  = cmd_peut_choisir_bob($cmd);
                  $_fourn    = $_inter && $is_coord && (int)$cmd['site_source_id'] === $site_force;
                  // Sortie diverse pas encore acceptée par le site fournisseur.
                  $_a_accepter = $_inter && $cmd['statut'] === 'en_attente_livraison' && empty($cmd['accepte_at']); ?>
            <span class="st-badge st-<?= $cmd['statut'] ?>">
              <?= ['en_attente'=>'⏳ '.$lbl_attente,'modification_demandee'=>'✏️ À corriger','en_attente_livraison'=>'<i class="ph ph-clipboard-text" aria-hidden="true"></i> '.$lbl_prepa,'en_cours_livraison'=>'<i class="ph ph-truck" aria-hidden="true"></i> En livraison','prete_enlevement'=>'<i class="ph ph-package" aria-hidden="true"></i> '.$lbl_prete,'livree_site'=>'<i class="ph ph-hand-arrow-down" aria-hidden="true"></i> Livrée','recu'=>'<i class="ph ph-check-circle" aria-hidden="true"></i> Reçu','livre'=>'<i class="ph ph-check-circle" aria-hidden="true"></i> Servie','rejete'=>'<i class="ph ph-x-circle" aria-hidden="true"></i> Rejeté','annule'=>'Annulé'][$cmd['statut']] ?? $cmd['statut'] ?>
            </span>
            <?php if($flux_ok && $cmd['statut']==='en_attente_livraison' && !$_a_accepter && (int)$cmd['nb_a_preparer'] > 0): ?>
            <div style="font-size:11.5px;margin-top:4px;color:<?= (int)$cmd['nb_prepares'] === (int)$cmd['nb_a_preparer'] ? '#15803d' : '#b45309' ?>">Préparation : <?= (int)$cmd['nb_prepares'] ?> / <?= (int)$cmd['nb_a_preparer'] ?> ligne<?= (int)$cmd['nb_a_preparer'] > 1 ? 's' : '' ?></div>
            <?php endif; ?>
            <?php if($flux_ok && $cmd['statut']==='en_cours_livraison' && empty($cmd['livreur_id'])): ?>
            <?php /* Expédiée par l'ancien circuit (avant le livreur, 06/12/2026) :
                     pas de livreur à désigner, le site la réceptionne directement
                     (action receptionner). « Livreur à désigner » faisait croire
                     qu'il en fallait un. */ ?>
            <div style="font-size:11.5px;margin-top:4px;color:#334155;font-weight:600" title="Expédiée sans livreur : le site la réceptionne directement."><?= $livreur_ok ? 'Expédiée sans livreur (ancien circuit)' : 'Expédiée sans livreur' ?> · réception directe par le site</div>
            <?php elseif($flux_ok && !$livreur_ok && $cmd['statut']==='en_cours_livraison'): ?>
            <div style="font-size:11.5px;margin-top:4px;color:#334155;font-weight:600" title="Étape livreur en attente : le site réceptionne sans attendre la confirmation du livreur.">Livreur : <?= h($cmd['livreur_nom'] ?: '—') ?> · réception directe par le site</div>
            <?php elseif($flux_ok && !$livreur_ok && $cmd['statut']==='prete_enlevement'): ?>
            <div style="font-size:11.5px;margin-top:4px;color:#334155;font-weight:600"><?= cflux_enlevement_autorise($cmd) ? 'À expédier par le gestionnaire de stock' : 'Expédiée par le gestionnaire de stock après l\'accord' ?><?=$cmd['livreur_nom'] ? ' (livreur ' . h($cmd['livreur_nom']) . ' retiré à l\'expédition)' : '' ?></div>
            <?php elseif($flux_ok && in_array($cmd['statut'], ['prete_enlevement','en_cours_livraison','livree_site'], true)): ?>
            <div style="font-size:11.5px;margin-top:4px;color:<?= $cmd['livreur_nom'] ? '#334155' : '#b45309' ?>;font-weight:600"><?= $cmd['livreur_nom'] ? 'Livreur : ' . h($cmd['livreur_nom']) : 'Livreur à désigner' ?></div>
            <?php endif; ?>
            <?php if($autor_actif && $cmd['statut']==='prete_enlevement' && ($cmd['livreur_id'] || !$livreur_ok)): ?>
              <?php if(!empty($cmd['enlevement_autorise_at'])): ?>
              <div style="font-size:11.5px;margin-top:4px;color:#15803d;font-weight:700"><i class="ph ph-shield-check" aria-hidden="true"></i> Enlèvement autorisé par <?= h($cmd['autorise_nom'] ?? '') ?></div>
              <?php elseif(!empty($cmd['enlevement_refuse_at'])): ?>
              <div style="font-size:11.5px;margin-top:4px;color:#b91c1c;font-weight:700"><i class="ph ph-prohibit" aria-hidden="true"></i> Enlèvement refusé par <?= h($cmd['refuse_nom'] ?? '') ?> : <?= h($cmd['enlevement_refus_motif']) ?></div>
              <?php else: ?>
              <div style="font-size:11.5px;margin-top:4px;color:#b45309;font-weight:700"><i class="ph ph-hourglass" aria-hidden="true"></i> En attente d'autorisation (N+1 Administration)</div>
              <?php endif; ?>
            <?php endif; ?>
            <?php if($cmd['statut']==='livree_site'): ?>
            <div style="font-size:11.5px;margin-top:4px;color:#b45309;font-weight:700">À réceptionner<?= !empty($cmd['livree_at']) ? ' · livrée le ' . date('d/m/Y à H:i', strtotime($cmd['livree_at'])) : '' ?></div>
            <?php endif; ?>
            <?php if($_a_accepter): ?>
            <div style="font-size:11.5px;margin-top:4px;color:#b45309;font-weight:700">À accepter par <?= h($cmd['site_source_nom'] ?? 'le site fournisseur') ?></div>
            <?php elseif($cmd['statut']==='en_attente_livraison' && (int)$cmd['nb_lignes_bobine'] > 0 && cmdbob_actif()): ?>
            <!-- Le statut reste « À préparer » jusqu'à l'expédition : on montre où en sont les bobines. -->
            <div style="font-size:11.5px;margin-top:4px;color:<?= $bob_a_choisir ? '#b45309' : '#15803d' ?>">
              <?= $bob_a_choisir ? "Bobines à choisir" . ($_inter ? " par le site fournisseur" : "") . " : $bob_a_choisir ligne" . ($bob_a_choisir > 1 ? 's' : '') : ($_inter && $livreur_ok ? 'Bobines choisies, prête à enlever' : 'Bobines choisies, prête à expédier') ?>
            </div>
            <?php endif; ?>
            <?php if($n_ec = (int)($ecarts_ouverts[$cmd['id']] ?? 0)): ?>
            <div style="font-size:11.5px;margin-top:4px;color:#b45309;font-weight:700">
              <i class="ph ph-warning" aria-hidden="true"></i> <?= $n_ec ?> manque<?= $n_ec > 1 ? 's' : '' ?> à la réception
            </div>
            <?php endif; ?>
          </td>
          <td style="font-size:12px"><?= h($cmd['agent']??'—') ?></td>
          <td style="min-width:120px">
            <!-- Les actions passent à la ligne plutôt que de déborder du tableau :
                 icônes d'abord, puis l'action principale du profil. -->
            <div style="display:flex;gap:6px;justify-content:flex-end;flex-wrap:wrap;align-items:center">
            <button class="btn btn-secondary btn-sm" title="Voir détails" aria-label="Voir le détail de la commande"
                    onclick="voirDetail(<?= $cmd['id'] ?>,<?= js_str($cmd['numero_commande']) ?>)">
              <i class="ph-duotone ph-eye"></i>
            </button>
            <a href="?id=<?= $cmd['id'] ?>&export=1&format=pdf" target="_blank" class="btn btn-secondary btn-sm" title="Imprimer PDF" aria-label="Imprimer le bon de commande en PDF"><i class="ph ph-printer" aria-hidden="true"></i></a>
            <?php if (!$is_coord && in_array($cmd['statut'], ['prete_enlevement', 'en_cours_livraison', 'livree_site', 'recu', 'livre'], true)): ?>
            <a href="?id=<?= $cmd['id'] ?>&bl=1" target="_blank" class="btn btn-secondary btn-sm" style="white-space:nowrap" title="Imprimer le bon de livraison" aria-label="Imprimer le bon de livraison en PDF"><i class="ph ph-truck" aria-hidden="true"></i> BL</a>
            <?php endif; ?>
            <?php if(($_cmd_bob || ($_inter && $is_gestionnaire && !$bob_a_choisir)) && $cmd['statut']==='en_attente_livraison' && (int)$cmd['nb_lignes_bobine'] > 0 && cmdbob_actif()): ?>
              <button class="btn btn-sm" style="background:#E0F2FE;color:#075985;border:1.5px solid #7DD3FC;white-space:nowrap" onclick="ouvrirBobines(<?= $cmd['id'] ?>,<?= js_str($cmd['numero_commande']) ?>,<?= ($bob_a_choisir && $_cmd_bob) ? 'false' : 'true' ?>)"><i class="ph ph-film-strip" aria-hidden="true"></i> <?= $bob_a_choisir ? 'Choisir les bobines' : 'Bobines choisies' ?></button>
            <?php endif; ?>
            <?php if($_a_accepter && ($_fourn || in_array($role_slug, ['admin','superadmin'], true))): ?>
              <button class="btn btn-success btn-sm" style="white-space:nowrap" onclick="repondreSortie(<?= $cmd['id'] ?>,<?= js_str($cmd['numero_commande']) ?>,true)"><i class="ph ph-check" aria-hidden="true"></i> Accepter</button>
              <button class="btn btn-sm" style="background:#FEE2E2;color:#991B1B;border:1.5px solid #FCA5A5;white-space:nowrap" onclick="repondreSortie(<?= $cmd['id'] ?>,<?= js_str($cmd['numero_commande']) ?>,false)"><i class="ph ph-x" aria-hidden="true"></i> Refuser</button>
            <?php endif; ?>
            <?php if($flux_ok):
                  // Nouveau circuit : préparer, désigner le livreur, récupérer, livrer.
                  // Qui prépare : gestionnaire et entrepôt pour une commande au
                  // dépôt, le site fournisseur pour une sortie diverse acceptée.
                  $_prep_moi = $cmd['statut']==='en_attente_livraison' && !$_a_accepter
                      && ((!$_inter && ($is_gestionnaire || $is_magasinier || $est_admin))
                          || ($_inter && ($_fourn || $est_admin)));
                  $_mon_livreur = (int)($cmd['livreur_id'] ?? 0) === (int)$user['id']; ?>
              <?php if($_prep_moi): ?>
              <button class="btn btn-primary btn-sm" style="white-space:nowrap" onclick="ouvrirPreparation(<?= $cmd['id'] ?>,<?= js_str($cmd['numero_commande']) ?>)"><i class="ph ph-clipboard-text" aria-hidden="true"></i> <?= ($is_gestionnaire && !$_inter) ? 'Répartir / préparer' : 'Préparer' ?></button>
              <?php elseif($is_gestionnaire && $cmd['statut']==='en_attente_livraison' && $_a_accepter): ?>
              <span class="btn btn-sm" style="background:#F1F5F9;color:#475569;border:1.5px dashed #CBD5E1;cursor:default;white-space:nowrap"><i class="ph ph-hourglass" aria-hidden="true"></i> En attente de <?= h($cmd['site_source_nom'] ?? 'du site') ?></span>
              <?php endif; ?>
              <?php if($cmd['statut']==='prete_enlevement' && ($is_gestionnaire || $est_admin) && !$livreur_ok): ?>
                <?php if(cflux_enlevement_autorise($cmd)): ?>
              <button class="btn btn-success btn-sm" style="white-space:nowrap" onclick="expedierCommande(<?= $cmd['id'] ?>,<?= js_str($cmd['numero_commande']) ?>,<?= js_str($_inter ? ($cmd['site_source_nom'] ?? 'le site fournisseur') : '') ?>,this)"><i class="ph ph-truck" aria-hidden="true"></i> Expédier</button>
                <?php elseif(!empty($cmd['enlevement_refuse_at'])): ?>
              <button class="btn btn-sm" style="background:#FFF7ED;color:#9A3412;border:1.5px solid #FDBA74;white-space:nowrap" onclick="redemanderAutorisation(<?= $cmd['id'] ?>,<?= js_str($cmd['numero_commande']) ?>,this)"><i class="ph ph-arrow-clockwise" aria-hidden="true"></i> Redemander l'autorisation</button>
                <?php else: ?>
              <span class="btn btn-sm" style="background:#F1F5F9;color:#475569;border:1.5px dashed #CBD5E1;cursor:default;white-space:nowrap" title="Un N+1 de l'Administration doit autoriser l'enlèvement"><i class="ph ph-hourglass" aria-hidden="true"></i> Autorisation attendue</span>
                <?php endif; ?>
              <button class="btn btn-secondary btn-sm" title="Rouvrir la préparation" aria-label="Rouvrir la préparation" onclick="rouvrirPreparation(<?= $cmd['id'] ?>,<?= js_str($cmd['numero_commande']) ?>)"><i class="ph ph-arrow-counter-clockwise" aria-hidden="true"></i></button>
              <?php elseif($cmd['statut']==='prete_enlevement' && ($is_gestionnaire || $est_admin)): ?>
              <button class="btn btn-primary btn-sm" style="white-space:nowrap" onclick="ouvrirAffectation(<?= $cmd['id'] ?>,<?= js_str($cmd['numero_commande']) ?>,<?= (int)($cmd['livreur_id'] ?? 0) ?>)"><i class="ph ph-user-gear" aria-hidden="true"></i> <?= $cmd['livreur_id'] ? 'Changer de livreur' : 'Désigner le livreur' ?></button>
              <button class="btn btn-secondary btn-sm" title="Rouvrir la préparation" aria-label="Rouvrir la préparation" onclick="rouvrirPreparation(<?= $cmd['id'] ?>,<?= js_str($cmd['numero_commande']) ?>)"><i class="ph ph-arrow-counter-clockwise" aria-hidden="true"></i></button>
              <?php endif; ?>
              <?php if($autor_ok && cflux_attend_autorisation($cmd)): ?>
                <?php if($_raison = cflux_refus_autorisateur($cmd, $user)): ?>
              <span class="btn btn-sm" style="background:#F1F5F9;color:#475569;border:1.5px dashed #CBD5E1;cursor:default;white-space:nowrap" title="<?= h($_raison) ?>"><i class="ph ph-user-switch" aria-hidden="true"></i> Autorisation par un autre N+1</span>
                <?php else: ?>
              <button class="btn btn-success btn-sm" style="white-space:nowrap" onclick="autoriserEnlevement(<?= $cmd['id'] ?>,<?= js_str($cmd['numero_commande']) ?>,<?= js_str($cmd['livreur_nom'] ?? '') ?>,<?= (int)$cmd['livreur_id'] ?>)"><i class="ph ph-shield-check" aria-hidden="true"></i> Autoriser l'enlèvement</button>
              <button class="btn btn-sm" style="background:#FEE2E2;color:#991B1B;border:1.5px solid #FCA5A5;white-space:nowrap" onclick="refuserEnlevement(<?= $cmd['id'] ?>,<?= js_str($cmd['numero_commande']) ?>,<?= (int)$cmd['livreur_id'] ?>)"><i class="ph ph-x" aria-hidden="true"></i> Refuser</button>
                <?php endif; ?>
              <?php endif; ?>
              <?php if($livreur_ok && $cmd['statut']==='prete_enlevement' && $cmd['livreur_id'] && ($_mon_livreur || $est_admin)): ?>
                <?php if(cflux_enlevement_autorise($cmd)): ?>
              <button class="btn btn-success btn-sm" style="white-space:nowrap" onclick="recupererCommande(<?= $cmd['id'] ?>,<?= js_str($cmd['numero_commande']) ?>)"><i class="ph ph-package" aria-hidden="true"></i> Récupérer</button>
                <?php else: ?>
              <span class="btn btn-sm" style="background:#F1F5F9;color:#475569;border:1.5px dashed #CBD5E1;cursor:default;white-space:nowrap" title="Un N+1 de l'Administration doit autoriser l'enlèvement"><i class="ph ph-hourglass" aria-hidden="true"></i> Autorisation attendue</span>
                <?php endif; ?>
              <?php endif; ?>
              <?php if($cmd['statut']==='en_cours_livraison' && $cmd['livreur_id'] && ($_mon_livreur || $est_admin)): ?>
              <button class="btn btn-success btn-sm" style="white-space:nowrap" onclick="ouvrirLivrer(<?= $cmd['id'] ?>,<?= js_str($cmd['numero_commande']) ?>)"><i class="ph ph-hand-arrow-down" aria-hidden="true"></i> Livrer</button>
              <?php endif; ?>
            <?php elseif($is_gestionnaire && $cmd['statut']==='en_attente_livraison'): ?>
              <?php if($_a_accepter): ?>
              <span class="btn btn-sm" style="background:#F1F5F9;color:#475569;border:1.5px dashed #CBD5E1;cursor:default;white-space:nowrap" title="Le site fournisseur doit accepter la sortie diverse"><i class="ph ph-hourglass" aria-hidden="true"></i> En attente de <?= h($cmd['site_source_nom'] ?? 'du site') ?></span>
              <?php elseif($bob_a_choisir && $_cmd_bob): /* il choisit lui-même : bouton ci-dessus */ ?>
              <?php elseif($bob_a_choisir): ?>
              <span class="btn btn-sm" style="background:#F1F5F9;color:#475569;border:1.5px dashed #CBD5E1;cursor:default;white-space:nowrap" title="Les bobines de cette commande doivent d'abord être choisies"><i class="ph ph-hourglass" aria-hidden="true"></i> <?= $_inter ? 'En attente du site fournisseur' : 'En attente du GSB' ?></span>
              <?php elseif($_inter): ?>
              <button class="btn btn-primary btn-sm" style="white-space:nowrap" onclick="ouvrirLivraison(<?= $cmd['id'] ?>,<?= js_str($cmd['numero_commande']) ?>,<?= (int)$cmd['site_source_id'] ?>,<?= js_str($cmd['site_source_nom'] ?? '') ?>)"><i class="ph ph-truck" aria-hidden="true"></i> Enlever chez <?= h($cmd['site_source_nom'] ?? 'le site') ?></button>
              <?php else: ?>
              <button class="btn btn-primary btn-sm" style="white-space:nowrap" onclick="ouvrirLivraison(<?= $cmd['id'] ?>,<?= js_str($cmd['numero_commande']) ?>)"><i class="ph ph-truck" aria-hidden="true"></i> Expédier</button>
              <?php endif; ?>
            <?php endif; ?>
            <?php // Un dépôt (réapprovisionnement) n'a pas de coordinateur : le gestionnaire de stock réceptionne.
                  $_vers_depot = cflux_vers_depot($cmd);
                  if((($is_coord && !$_fourn && !$_vers_depot) || ($_vers_depot && ($is_gestionnaire || $est_admin || cflux_magasinier_receptionne($cmd, $user))))
                     && ($cmd['statut']==='livree_site' || ($cmd['statut']==='en_cours_livraison' && (empty($cmd['livreur_id']) || !$livreur_ok)))): ?>
              <button class="btn btn-success btn-sm" onclick="receptionner(<?= $cmd['id'] ?>,<?= js_str($cmd['numero_commande']) ?>)"><i class="ph ph-check-circle" aria-hidden="true"></i> Réceptionner</button>
            <?php endif; ?>
            <?php if(($ecarts_ouverts[$cmd['id']] ?? 0) && ($is_gestionnaire || $is_gsb)): ?>
              <button class="btn btn-sm" style="background:#FFF7ED;color:#9A3412;border:1.5px solid #FDBA74;white-space:nowrap" onclick="voirDetail(<?= $cmd['id'] ?>,<?= js_str($cmd['numero_commande']) ?>,true)"><i class="ph ph-warning" aria-hidden="true"></i> Traiter l'écart</button>
            <?php endif; ?>
            <?php if($cmd['statut']==='modification_demandee' && $is_coord && !$_fourn): ?>
              <button class="btn btn-sm" style="background:#ede9fe;color:#5b21b6;border:1.5px solid #ddd6fe" onclick="ouvrirCorrection(<?= $cmd['id'] ?>,<?= js_str($cmd['numero_commande']) ?>)"><i class="ph ph-pencil-simple" aria-hidden="true"></i> Corriger</button>
            <?php endif; ?>
            <?php if(($is_gestionnaire || $est_admin) && in_array($cmd['statut'], ['en_attente_livraison','prete_enlevement'], true)
                     && (($cis_ok && cflux_est_reappro($cmd)) || ($flux_ok && cflux_est_transfert_depots($cmd)))): ?>
              <button class="btn btn-sm" style="background:#FEE2E2;color:#991B1B;border:1.5px solid #FCA5A5" title="Annuler le réapprovisionnement" aria-label="Annuler le réapprovisionnement" onclick="annulerReappro(<?= $cmd['id'] ?>,<?= js_str($cmd['numero_commande']) ?>)"><i class="ph ph-x" aria-hidden="true"></i></button>
            <?php endif; ?>
            <?php if($is_gsb && $bob_a_choisir && !$_inter): ?>
              <button class="btn btn-sm" style="background:#FEE2E2;color:#991B1B;border:1.5px solid #FCA5A5" title="Annuler la commande (bobines non choisies)" aria-label="Annuler la commande" onclick="annulerPrepa(<?= $cmd['id'] ?>,<?= js_str($cmd['numero_commande']) ?>)"><i class="ph ph-x" aria-hidden="true"></i></button>
            <?php endif; ?>
            <?php if($cmd['statut']==='en_attente' && (($is_coord && !$_fourn) || $is_superviseur || $is_gestionnaire)): ?>
              <button class="btn btn-sm" style="background:#FEE2E2;color:#991B1B;border:1.5px solid #FCA5A5" title="Annuler la commande" aria-label="Annuler la commande" onclick="annuler(<?= $cmd['id'] ?>)"><i class="ph ph-x" aria-hidden="true"></i></button>
            <?php endif; ?>
            </div>
          </td>
        </tr>
      <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
</div>
<?php endif; /* écran du livreur ou liste */ ?>

<!-- ═══ MODAL NOUVELLE COMMANDE ═══ -->
<?php if($can_create): ?>
<div id="modalNouvelle" style="display:none;position:fixed;inset:0;background:rgba(6,3,58,.55);z-index:1000;align-items:flex-start;justify-content:center;padding:20px;overflow-y:auto">
  <div style="background:white;border-radius:18px;padding:26px;width:820px;max-width:96vw;box-shadow:0 20px 60px rgba(0,0,0,.25);margin:auto">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:18px">
      <h3 style="font-family:'Plus Jakarta Sans',sans-serif;font-size:17px;font-weight:800;color:var(--navy)">
        <i class="ph-duotone ph-shopping-cart"></i> Nouvelle commande
        <?php if($site_force): ?>
          <span style="font-size:12px;font-weight:400;color:var(--muted);margin-left:8px"><?= h(db_fetch_value("SELECT nom FROM sites WHERE id=?",[$site_force])??'') ?></span>
        <?php endif; ?>
      </h3>
      <button onclick="fermer('Nouvelle')" style="background:none;border:none;font-size:22px;cursor:pointer"><i class="ph ph-x" aria-hidden="true"></i></button>
    </div>
    <div id="alertNouvelle"></div>


    <!-- Sélecteur type article -->
    <div style="background:var(--tertiary);border-radius:12px;padding:16px;margin-bottom:16px">
      <div style="font-size:13px;font-weight:700;color:var(--navy);margin-bottom:12px">Ajouter un article à commander</div>
      <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:10px">
        <div>
          <label style="font-size:12px;font-weight:600;color:var(--navy)">Catégorie</label>
          <select class="form-control" id="aType" onchange="onTypeChange()" style="margin-top:4px">
            <option value="article">📦 Article</option>
            <option value="bobine">🎞️ Bobine</option>
            <option value="vignette">🏷️ Vignette</option>
            <option value="pmma">🖨️ PMMA</option>
            <option value="rivet">🔩 Rivets</option>
            <option value="equipement_informatique">🖥️ Équipement Informatique</option>
            <option value="equipement_operationnel">🦺 Équipement Opérationnel</option>
          </select>
        </div>
        <div id="grpArticle">
          <label style="font-size:12px;font-weight:600;color:var(--navy)">Article</label>
          <select class="form-control" id="aArticle" style="margin-top:4px" onchange="onArticleChange()">
            <option value="">— Sélectionner —</option>
            <?php foreach($articles_dispo as $a): ?>
            <option value="<?= $a['id'] ?>"
              data-type="article"
              data-libelle="<?= h($a['libelle']) ?>"
              data-unite="<?= h($a['unite']??'unité') ?>"
              data-prix="<?= $a['prix_unitaire']??0 ?>"
              data-stock="<?= $a['stock_global']??0 ?>"
              data-derniere="<?= (int)($a['derniere']??0) ?>"
              data-conso="<?= (int)($a['conso']??0) ?>"
              data-stock-site="<?= (int)($a['stock_site']??0) ?>">
              <?= h('['.($a['code']??'').'] '.$a['libelle']) ?>
            </option>
            <?php endforeach; ?>
          </select>
        </div>
        <div id="grpLibre" style="display:none">
          <label style="font-size:12px;font-weight:600;color:var(--navy)">Désignation</label>
          <input type="text" class="form-control" id="aLibre" style="margin-top:4px" placeholder="Décrivez l'article…">
        </div>
      </div>
      <div style="display:grid;grid-template-columns:1fr 1fr auto;gap:12px;align-items:end">
        <div>
          <label style="font-size:12px;font-weight:600;color:var(--navy)">Quantité à commander</label>
          <input type="number" class="form-control" id="aQte" value="1" min="1" step="1" style="margin-top:4px">
        </div>
        <div>
          <label style="font-size:12px;font-weight:600;color:var(--navy)">Unité</label>
          <select class="form-control" id="aUnite" style="margin-top:4px">
            <option value="UNITE" selected>UNITE</option>
            <option value="CARTON">CARTON</option>
            <option value="BOBINE">BOBINE</option>
            <option value="BOITE">BOITE</option>
          </select>
        </div>
        <button type="button" class="btn btn-primary" onclick="ajouterLigne()">+ Ajouter</button>
      </div>
    </div>

    <!-- Info contexte coordinateur -->
    <div id="infoContexte" style="display:none;background:#EFF6FF;border:1px solid #BFDBFE;border-radius:10px;padding:12px 14px;margin-bottom:14px;font-size:12.5px;color:#1D4ED8">
    </div>

    <!-- Tableau récapitulatif commande -->
    <div style="border:1.5px solid var(--border);border-radius:10px;overflow:hidden;margin-bottom:16px">
      <table class="coord-table" style="width:100%;border-collapse:collapse" id="tblLignes">
        <thead><tr>
          <th style="padding:10px 13px;font-size:12px;text-align:left">Article</th>
          <th style="padding:10px 13px;font-size:12px;text-align:center">Cmd précédente</th>
          <th style="padding:10px 13px;font-size:12px;text-align:center">Stock site</th>
          <th style="padding:10px 13px;font-size:12px;text-align:center">Conso / semaine</th>
          <th style="padding:10px 13px;font-size:12px;text-align:center">Qté demandée</th>
          <?= $voir_prix ? '<th style="padding:10px 13px;font-size:12px;text-align:right">P.U.</th><th style="padding:10px 13px;font-size:12px;text-align:right">Total</th>' : '' ?>
          <th style="padding:10px 13px;width:32px"></th>
        </tr></thead>
        <tbody id="lignesBody">
          <tr><td colspan="<?= $voir_prix?8:6 ?>" style="text-align:center;padding:20px;color:var(--muted);font-size:13px">Aucun article ajouté</td></tr>
        </tbody>
      </table>
      <?= $voir_prix ? '<div id="totalHT" style="padding:10px 14px;background:var(--navy);color:white;font-weight:700;text-align:right;font-size:13px">TOTAL HT : 0 FCFA</div>' : '' ?>
    </div>

    <?php if(!$site_force): ?>
    <div class="form-group" style="margin-bottom:14px">
      <label>Site *</label>
      <select class="form-control" id="cmdSite">
        <option value="">— Sélectionner —</option>
        <?php foreach($sites_list as $s): ?><option value="<?= $s['id'] ?>"><?= h($s['nom']) ?></option><?php endforeach; ?>
      </select>
    </div>
    <?php endif; ?>
    <div class="form-group" style="margin-bottom:18px">
      <label>Notes / Observations</label>
      <textarea class="form-control" id="cmdNotes" rows="2" placeholder="Motif, urgence, précisions…"></textarea>
    </div>
    <div style="display:flex;justify-content:flex-end;gap:10px">
      <button class="btn btn-secondary" onclick="fermer('Nouvelle')">Annuler</button>
      <button class="btn btn-primary" onclick="envoyerCommande()">
        <i class="ph-duotone ph-paper-plane-tilt"></i> Envoyer la commande
      </button>
    </div>
  </div>
</div>
<?php endif; ?>

<!-- ═══ MODAL RÉAPPROVISIONNEMENT D'UN DÉPÔT (gestionnaire de stock) ═══ -->
<?php if($peut_reappro): ?>
<div id="modalReappro" style="display:none;position:fixed;inset:0;background:rgba(6,3,58,.55);z-index:1000;align-items:flex-start;justify-content:center;padding:20px;overflow-y:auto">
  <div style="background:white;border-radius:18px;padding:26px;width:780px;max-width:96vw;box-shadow:0 20px 60px rgba(0,0,0,.25);margin:auto">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px">
      <h3 style="font-family:'Plus Jakarta Sans',sans-serif;font-size:17px;font-weight:800;color:var(--navy)">
        <i class="ph ph-arrows-left-right" aria-hidden="true"></i> Réapprovisionner un dépôt
      </h3>
      <button onclick="fermer('Reappro')" aria-label="Fermer" style="background:none;border:none;font-size:22px;cursor:pointer"><i class="ph ph-x" aria-hidden="true"></i></button>
    </div>
    <p style="font-size:12.5px;color:#475569;margin:0 0 16px;max-width:70ch">Un site cède une partie de son stock au dépôt : il accepte et prépare, un N+1 de l'Administration autorise l'enlèvement, puis vous réceptionnez au dépôt. L'autre dépôt peut aussi fournir : le magasinier (entrepôt) ou vous (magasin) préparez, le livreur transporte après l'accord de l'Administration, puis le dépôt d'arrivée réceptionne.</p>
    <div id="alertReappro"></div>
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:14px">
      <div>
        <label for="rDepot" style="font-size:12px;font-weight:600;color:var(--navy)">Dépôt à réapprovisionner *</label>
        <select class="form-control" id="rDepot" style="margin-top:4px" onchange="reapproDepotChange()">
          <?php foreach($depots_list as $d): ?><option value="<?= (int)$d['id'] ?>" data-type="<?= h($d['type']) ?>"><?= h($d['nom']) ?> (<?= $d['type'] === 'entrepot' ? 'entrepôt' : 'magasin' ?>)</option><?php endforeach; ?>
        </select>
      </div>
      <div>
        <label for="rSite" style="font-size:12px;font-weight:600;color:var(--navy)">Qui fournit *</label>
        <select class="form-control" id="rSite" style="margin-top:4px" onchange="verifierReappro()">
          <option value="">— Sélectionner —</option>
          <?php if($flux_ok && count($depots_list) > 1): ?>
          <optgroup label="Dépôts">
            <?php foreach($depots_list as $d): ?><option value="<?= (int)$d['id'] ?>" data-depot="1"><?= h($d['nom']) ?> (<?= $d['type'] === 'entrepot' ? 'entrepôt' : 'magasin' ?>)</option><?php endforeach; ?>
          </optgroup>
          <?php endif; ?>
          <optgroup label="Sites">
            <?php foreach(cis_sites_sources(0) as $s): ?><option value="<?= (int)$s['id'] ?>"><?= h($s['nom']) ?></option><?php endforeach; ?>
          </optgroup>
        </select>
      </div>
    </div>
    <div style="background:var(--tertiary);border-radius:12px;padding:14px;margin-bottom:14px">
      <div style="display:grid;grid-template-columns:150px 1fr;gap:12px;margin-bottom:10px">
        <div>
          <label for="rType" style="font-size:12px;font-weight:600;color:var(--navy)">Catégorie</label>
          <select class="form-control" id="rType" onchange="onReapproType()" style="margin-top:4px">
            <option value="article">📦 Article</option>
            <option value="bobine">🎞️ Bobine</option>
            <option value="vignette">🏷️ Vignette</option>
            <option value="pmma">🖨️ PMMA</option>
            <option value="rivet">🔩 Rivets</option>
          </select>
        </div>
        <div>
          <label for="rArticle" style="font-size:12px;font-weight:600;color:var(--navy)">Article</label>
          <select class="form-control" id="rArticle" style="margin-top:4px" onchange="onReapproArticle()"></select>
        </div>
      </div>
      <div style="display:grid;grid-template-columns:1fr 1fr auto;gap:12px;align-items:end">
        <div>
          <label for="rQte" style="font-size:12px;font-weight:600;color:var(--navy)">Quantité</label>
          <input type="number" class="form-control" id="rQte" value="1" min="1" step="1" style="margin-top:4px">
        </div>
        <div>
          <label for="rUnite" style="font-size:12px;font-weight:600;color:var(--navy)">Unité</label>
          <select class="form-control" id="rUnite" style="margin-top:4px"></select>
        </div>
        <button type="button" class="btn btn-primary" onclick="ajouterLigneReappro()">+ Ajouter</button>
      </div>
    </div>
    <div style="border:1.5px solid var(--border);border-radius:10px;overflow:hidden;margin-bottom:14px">
      <table class="coord-table" style="width:100%;border-collapse:collapse">
        <thead><tr>
          <th style="padding:10px 13px;font-size:12px;text-align:left">Article</th>
          <th style="padding:10px 13px;font-size:12px;text-align:center">Demandé</th>
          <th style="padding:10px 13px;font-size:12px;text-align:center">Disponible chez le fournisseur</th>
          <th style="padding:10px 13px;width:32px"></th>
        </tr></thead>
        <tbody id="reapproBody"></tbody>
      </table>
    </div>
    <div class="form-group" style="margin-bottom:18px">
      <label for="rNote">Motif</label>
      <textarea class="form-control" id="rNote" rows="2" maxlength="500" placeholder="Ex. : stock du magasin bas avant les commandes de la semaine"></textarea>
    </div>
    <div style="display:flex;justify-content:flex-end;gap:10px">
      <button class="btn btn-secondary" onclick="fermer('Reappro')">Annuler</button>
      <button class="btn btn-primary" id="btnReappro" onclick="envoyerReappro(this)"><i class="ph-duotone ph-paper-plane-tilt"></i> Envoyer la demande</button>
    </div>
  </div>
</div>
<?php endif; ?>

<!-- ═══ MODAL VALIDATION SUPERVISEUR ═══ -->
<?php if($is_superviseur): ?>
<div id="modalValidation" style="display:none;position:fixed;inset:0;background:rgba(6,3,58,.55);z-index:1000;align-items:flex-start;justify-content:center;padding:20px;overflow-y:auto">
  <div style="background:white;border-radius:18px;padding:26px;width:740px;max-width:96vw;box-shadow:0 20px 60px rgba(0,0,0,.25);margin:auto">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px">
      <h3 style="font-family:'Plus Jakarta Sans',sans-serif;font-size:17px;font-weight:800;color:var(--navy)" id="titleValidation">Traiter les lignes</h3>
      <button onclick="fermer('Validation')" style="background:none;border:none;font-size:22px;cursor:pointer"><i class="ph ph-x" aria-hidden="true"></i></button>
    </div>
    <div id="alertValidation"></div>
    <div style="background:#EFF6FF;border-left:4px solid #3B82F6;padding:12px 14px;border-radius:8px;margin-bottom:14px;font-size:13px;color:#1D4ED8">
      Validez ou rejetez chaque ligne de commande. Une ligne rejetée nécessite un motif obligatoire.
    </div>
    <div id="lignesValidation"></div>
    <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:14px">
      <button class="btn btn-secondary" onclick="fermer('Validation')">Annuler</button>
      <button class="btn btn-primary" onclick="confirmerValidation()"><i class="ph ph-check-circle" aria-hidden="true"></i> Enregistrer les décisions</button>
    </div>
  </div>
</div>

<!-- Modal rejet global -->
<div id="modalRejet" style="display:none;position:fixed;inset:0;background:rgba(6,3,58,.55);z-index:1000;align-items:center;justify-content:center">
  <div style="background:white;border-radius:18px;padding:26px;width:480px;max-width:96vw;box-shadow:0 20px 60px rgba(0,0,0,.25)">
    <h3 style="font-family:'Plus Jakarta Sans',sans-serif;font-size:16px;font-weight:800;color:var(--danger-d);margin-bottom:16px" id="titleRejet">Rejeter la commande</h3>
    <div id="alertRejet"></div>
    <div class="form-group">
      <label>Motif de rejet <span style="color:var(--danger-d)">*</span></label>
      <textarea class="form-control" id="motifRejet" rows="3" placeholder="Expliquez pourquoi cette commande est rejetée…"></textarea>
    </div>
    <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:12px">
      <button class="btn btn-secondary" onclick="fermer('Rejet')">Annuler</button>
      <button class="btn btn-danger" onclick="confirmerRejet()"><i class="ph ph-x-circle" aria-hidden="true"></i> Rejeter</button>
    </div>
  </div>
</div>
<?php endif; ?>

<!-- ═══ MODAL RÉCEPTION (coordinateur ; gestionnaire de stock ou magasinier pour un dépôt) : bon de livraison PDF obligatoire ═══ -->
<?php if($is_coord || $is_gestionnaire || $est_admin || $is_magasinier): ?>
<div id="modalReception" style="display:none;position:fixed;inset:0;background:rgba(6,3,58,.55);z-index:1000;align-items:center;justify-content:center">
  <div style="background:white;border-radius:18px;padding:26px;width:720px;max-width:96vw;max-height:92vh;overflow-y:auto;box-shadow:0 20px 60px rgba(0,0,0,.25)">
    <h3 style="font-family:'Plus Jakarta Sans',sans-serif;font-size:16px;font-weight:800;color:var(--navy);margin-bottom:12px" id="titleReception">Réceptionner la commande</h3>
    <div id="alertReception"></div>
    <div id="receptionLignesBox" style="display:none;margin-bottom:14px">
      <p style="font-size:13px;color:var(--muted);margin:0 0 8px">Pour chaque article, indiquez ce que vous avez <strong>réellement reçu</strong>. Le stock n'est crédité que du reçu ; un manque est signalé au gestionnaire de stock.</p>
      <div id="receptionLignes"></div>
    </div>
    <p style="font-size:13px;color:var(--muted);margin-bottom:12px">Joignez le bon de livraison signé (PDF, 10 Mo maximum).</p>
    <div class="form-group">
      <label for="fichierBlReception">Bon de livraison (PDF) <span style="color:var(--danger-d)">*</span></label>
      <input type="file" class="form-control" id="fichierBlReception" accept="application/pdf,.pdf">
    </div>
    <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:12px">
      <button class="btn btn-secondary" onclick="fermer('Reception')">Annuler</button>
      <button class="btn btn-success" id="btnConfirmerReception" onclick="confirmerReception(this)"><i class="ph ph-check-circle" aria-hidden="true"></i> Confirmer la réception</button>
    </div>
  </div>
</div>
<?php endif; ?>

<!-- ═══ MODAL CORRECTION (coordinateur, sur demande du superviseur) ═══ -->
<?php if($is_coord || $is_superviseur || $is_gestionnaire): ?>
<div id="modalCorrection" style="display:none;position:fixed;inset:0;background:rgba(6,3,58,.55);z-index:1000;align-items:flex-start;justify-content:center;padding:20px;overflow-y:auto">
  <div style="background:white;border-radius:18px;padding:26px;width:640px;max-width:96vw;box-shadow:0 20px 60px rgba(0,0,0,.25);margin:auto">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px">
      <h3 style="font-family:'Plus Jakarta Sans',sans-serif;font-size:17px;font-weight:800;color:#5b21b6" id="titleCorrection">Corriger la commande</h3>
      <button onclick="fermer('Correction')" style="background:none;border:none;font-size:22px;cursor:pointer"><i class="ph ph-x" aria-hidden="true"></i></button>
    </div>
    <div id="alertCorrection"></div>
    <div style="background:#EFF6FF;color:#1D4ED8;border-radius:10px;padding:10px 14px;margin-bottom:14px;font-size:12.5px">
      Corrigez la quantité ou l’unité des lignes signalées par le superviseur (les autres lignes ne sont pas modifiables), puis renvoyez la commande pour une nouvelle validation.
    </div>
    <div id="lignesCorrection"></div>
    <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:14px">
      <button class="btn btn-secondary" onclick="fermer('Correction')">Annuler</button>
      <button class="btn btn-primary" style="background:#5b21b6" onclick="confirmerCorrection()"><i class="ph ph-paper-plane-tilt" aria-hidden="true"></i> Renvoyer pour validation</button>
    </div>
  </div>
</div>
<?php endif; ?>

<!-- ═══ MODAL BOBINES (GSB) — choix des bobines d'une ligne « bobine » ═══ -->
<?php if($peut_choisir_bob || ($is_coord && $cis_ok) || $is_magasinier): ?>
<div id="modalBobines" style="display:none;position:fixed;inset:0;background:rgba(6,3,58,.55);z-index:1000;align-items:flex-start;justify-content:center;padding:20px;overflow-y:auto">
  <div style="background:white;border-radius:18px;padding:26px;width:680px;max-width:96vw;box-shadow:0 20px 60px rgba(0,0,0,.25);margin:auto">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px">
      <h3 style="font-family:'Plus Jakarta Sans',sans-serif;font-size:17px;font-weight:800;color:var(--navy)" id="titleBobines">Choisir les bobines</h3>
      <button onclick="fermerBobines(false)" style="background:none;border:none;font-size:22px;cursor:pointer" aria-label="Fermer"><i class="ph ph-x" aria-hidden="true"></i></button>
    </div>
    <div id="introBobines" style="background:#EFF6FF;border:1px solid #BFDBFE;padding:10px 12px;border-radius:8px;margin-bottom:14px;font-size:13px;color:#1E3A8A">
      Choisissez les bobines à expédier parmi celles en stock au dépôt de chaque ligne (entrepôt ou magasin) : la somme de leurs quantités système doit égaler la quantité demandée. Une bobine qui démarre à 497, 498 ou 499 films compte pour une bobine de 500. Elles restent au dépôt, réservées pour cette commande, et passent au site, en stock, à sa réception.
    </div>
    <!-- Scan du QR des bobines : douchette (le code arrive comme une frappe
         clavier suivie d'Entrée) ou appareil photo du téléphone / de la tablette. -->
    <div class="scan-bar" id="scanBobines" hidden>
      <div class="scan-ligne">
        <div class="scan-champ">
          <i class="ph ph-qr-code" aria-hidden="true"></i>
          <input type="text" class="form-control" id="scanSaisie" autocomplete="off" autocapitalize="off" spellcheck="false" enterkeyhint="done"
                 placeholder="Scanner le QR d'une bobine, ou saisir son numéro" aria-label="Scanner le QR d'une bobine ou saisir son numéro"
                 onkeydown="if(event.key==='Enter'){event.preventDefault();const v=this.value;this.value='';scanTraiter(v);}">
        </div>
        <button type="button" class="btn btn-secondary scan-cam-btn" id="scanCamBtn" onclick="scanCamera()"><i class="ph ph-camera" aria-hidden="true"></i> <span>Appareil photo</span></button>
      </div>
      <div class="scan-cam" id="scanCam" hidden>
        <video id="scanVideo" playsinline muted aria-label="Image de l'appareil photo"></video>
        <div class="scan-viseur" aria-hidden="true"></div>
        <div class="scan-cam-msg" id="scanCamMsg">Placez le QR code de la bobine dans le cadre.</div>
        <button type="button" class="btn scan-cam-stop" onclick="scanStop()"><i class="ph ph-x" aria-hidden="true"></i> Arrêter</button>
      </div>
      <div class="scan-retour" id="scanRetour" role="status" aria-live="polite"></div>
    </div>
    <div id="lignesBobines"></div>
    <div id="refaireBobines" style="display:none;background:#FFF7ED;border:1px solid #FED7AA;border-radius:10px;padding:12px;margin-top:4px">
      <div style="font-size:13px;font-weight:700;color:#9A3412;margin-bottom:6px">Erreur dans le choix ? Cochez les lignes à refaire et indiquez le motif.</div>
      <textarea id="motifRefaire" class="form-control" rows="2" placeholder="Ex. : mauvaise bobine, bobine abîmée…" style="font-size:13px;border-radius:8px"></textarea>
      <div style="display:flex;justify-content:flex-end;margin-top:8px">
        <button class="btn btn-sm" style="background:#EA580C;color:white" onclick="refaireBobines(this)"><i class="ph ph-arrow-u-up-left" aria-hidden="true"></i> Faire refaire le choix</button>
      </div>
    </div>
    <div id="alertBobines" style="font-size:13px;margin-top:8px"></div>
    <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:12px">
      <button class="btn btn-secondary" onclick="fermerBobines(true)">Fermer</button>
      <button class="btn btn-primary" id="btnValiderBobines" onclick="validerBobines(this)"><i class="ph ph-check-circle" aria-hidden="true"></i> Valider la sélection</button>
    </div>
  </div>
</div>
<?php endif; ?>

<!-- ═══ MODAL PRÉPARATION (gestionnaire, entrepôt, site fournisseur) ═══ -->
<?php if($flux_ok): ?>
<div id="modalPreparation" style="display:none;position:fixed;inset:0;background:rgba(6,3,58,.55);z-index:1000;align-items:flex-start;justify-content:center;padding:20px;overflow-y:auto">
  <div style="background:white;border-radius:18px;padding:26px;width:780px;max-width:96vw;box-shadow:0 20px 60px rgba(0,0,0,.25);margin:auto">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px">
      <h3 style="font-family:'Plus Jakarta Sans',sans-serif;font-size:17px;font-weight:800;color:var(--navy)" id="titlePreparation">Préparer</h3>
      <button onclick="fermer('Preparation')" style="background:none;border:none;font-size:22px;cursor:pointer" aria-label="Fermer"><i class="ph ph-x" aria-hidden="true"></i></button>
    </div>
    <div style="background:#EFF6FF;border:1px solid #BFDBFE;padding:10px 12px;border-radius:8px;margin-bottom:12px;font-size:12.5px;color:#1E3A8A">
      Indiquez la quantité préparée de chaque ligne qui vous revient (motif si elle diffère de la commande). Rien ne sort du stock ici : le dépôt est débité quand la commande part (<?= $livreur_ok ? 'récupérée par le livreur' : 'expédiée par le gestionnaire de stock' ?>).
    </div>
    <div id="alertPreparation"></div>
    <div id="lignesPreparation"></div>
    <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:12px">
      <button class="btn btn-secondary" onclick="fermer('Preparation')">Fermer</button>
      <button class="btn btn-primary" id="btnPreparer" onclick="enregistrerPreparation(this)"><i class="ph ph-check-circle" aria-hidden="true"></i> Enregistrer</button>
    </div>
  </div>
</div>
<div id="modalAffectation" style="display:none;position:fixed;inset:0;background:rgba(6,3,58,.55);z-index:1000;align-items:center;justify-content:center;padding:20px">
  <div style="background:white;border-radius:18px;padding:24px;width:440px;max-width:96vw;box-shadow:0 20px 60px rgba(0,0,0,.25)">
    <h3 style="font-family:'Plus Jakarta Sans',sans-serif;font-size:16px;font-weight:800;color:var(--navy);margin-bottom:12px" id="titleAffectation">Désigner le livreur</h3>
    <label for="selLivreur" style="font-size:12px;font-weight:700;color:var(--navy)">Livreur</label>
    <select class="form-control" id="selLivreur" style="margin-top:4px"></select>
    <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:14px">
      <button class="btn btn-secondary" onclick="fermer('Affectation')">Annuler</button>
      <button class="btn btn-primary" onclick="confirmerAffectation(this)">Désigner</button>
    </div>
  </div>
</div>
<div id="modalLivrer" style="display:none;position:fixed;inset:0;background:rgba(6,3,58,.55);z-index:1000;align-items:flex-start;justify-content:center;padding:16px;overflow-y:auto;overscroll-behavior:contain">
  <div style="background:white;border-radius:18px;padding:22px;width:460px;max-width:100%;margin:auto 0;box-shadow:0 20px 60px rgba(0,0,0,.25)">
    <h3 style="font-family:'Plus Jakarta Sans',sans-serif;font-size:16px;font-weight:800;color:var(--navy);margin-bottom:8px" id="titleLivrer">Livrer</h3>
    <div style="font-size:13px;color:var(--muted);margin-bottom:12px">Faites signer le bon de livraison par le site, puis prenez-le en photo.</div>
    <!-- Deux entrées : l'appareil photo (capture, images seulement : un accept
         qui mélange le PDF fait ignorer capture par Android, qui ouvre alors
         le sélecteur de fichiers), ou un fichier déjà enregistré. -->
    <input type="file" id="photoLivraisonCam" accept="image/*" capture="environment" hidden onchange="livChoisir(this)">
    <input type="file" id="photoLivraison" accept="image/jpeg,image/png,image/webp,application/pdf" hidden onchange="livChoisir(this)">
    <div class="liv-apercu" id="livApercu" hidden>
      <img id="livApercuImg" alt="Photo du bon de livraison signé" hidden>
      <span class="liv-apercu-doc" id="livApercuDoc" hidden><i class="ph ph-file-pdf" aria-hidden="true"></i></span>
      <span class="liv-apercu-t"><strong>BL signé joint</strong><span id="livApercuNom"></span></span>
    </div>
    <div class="liv-choix">
      <button type="button" class="btn btn-primary liv-photo" id="btnPhotoCam" onclick="document.getElementById('photoLivraisonCam').click()"><i class="ph ph-camera" aria-hidden="true"></i> <span id="livPhotoLbl">Prendre la photo du BL</span></button>
      <button type="button" class="btn btn-secondary liv-photo" onclick="document.getElementById('photoLivraison').click()"><i class="ph ph-image" aria-hidden="true"></i> Choisir une image ou un PDF</button>
    </div>
    <div id="alertLivrer" role="status" aria-live="polite" style="margin-top:8px"></div>
    <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:14px;flex-wrap:wrap">
      <button class="btn btn-secondary" onclick="fermer('Livrer')">Annuler</button>
      <button class="btn liv-confirmer" id="btnConfirmerLivrer" onclick="confirmerLivrer(this)" disabled><i class="ph ph-check-circle" aria-hidden="true"></i> Confirmer la livraison</button>
    </div>
  </div>
</div>
<?php endif; ?>

<!-- ═══ MODAL LIVRAISON GESTIONNAIRE ═══ -->
<?php if($is_gestionnaire): ?>
<div id="modalLivraison" style="display:none;position:fixed;inset:0;background:rgba(6,3,58,.55);z-index:1000;align-items:flex-start;justify-content:center;padding:20px;overflow-y:auto">
  <div style="background:white;border-radius:18px;padding:26px;width:740px;max-width:96vw;box-shadow:0 20px 60px rgba(0,0,0,.25);margin:auto">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px">
      <h3 style="font-family:'Plus Jakarta Sans',sans-serif;font-size:17px;font-weight:800;color:var(--navy)" id="titleLivraison">Préparer livraison</h3>
      <button onclick="fermer('Livraison')" style="background:none;border:none;font-size:22px;cursor:pointer"><i class="ph ph-x" aria-hidden="true"></i></button>
    </div>
    <div id="alertLivraison"></div>
    <div style="background:#FEF3C7;border-left:4px solid #F59E0B;padding:12px 14px;border-radius:8px;margin-bottom:14px;font-size:13px;color:#92400E">
      Si la quantité livrée diffère de la quantité commandée, une <strong>justification est obligatoire</strong>.
    </div>
    <div id="interLivraison" style="display:none;background:#F5F3FF;border:1px solid #DDD6FE;border-radius:10px;padding:12px 14px;margin-bottom:12px">
      <div style="font-size:13px;color:#5B21B6;margin-bottom:8px">Transfert inter-site : tout est enlevé chez <strong id="interSourceNom"></strong>, dont le stock est débité. Le BL part avec le chauffeur et se signe à l'enlèvement.</div>
      <label for="chauffeurLivraison" style="font-size:12px;font-weight:700;color:var(--navy)">Chauffeur envoyé *</label>
      <input type="text" class="form-control" id="chauffeurLivraison" maxlength="150" placeholder="Nom du chauffeur" style="margin-top:4px">
    </div>
    <div id="lignesLivraison"></div>
    <div class="form-group" style="margin:14px 0">
      <label>Notes de livraison</label>
      <textarea class="form-control" id="notesLivraison" rows="2" placeholder="Informations expédition, transporteur…"></textarea>
    </div>
    <div style="display:flex;justify-content:flex-end;gap:10px">
      <button class="btn btn-secondary" onclick="fermer('Livraison')">Annuler</button>
      <button class="btn btn-primary" onclick="confirmerLivraison()"><i class="ph ph-truck" aria-hidden="true"></i> <span id="btnLivraisonTxt">Expédier</span></button>
    </div>
  </div>
</div>
<?php endif; ?>

<!-- ═══ MODAL DÉTAIL COMMANDE ═══ -->
<div id="modalDetail" style="display:none;position:fixed;inset:0;background:rgba(6,3,58,.55);z-index:1000;align-items:flex-start;justify-content:center;padding:20px;overflow-y:auto">
  <div style="background:white;border-radius:18px;width:860px;max-width:96vw;box-shadow:0 20px 60px rgba(0,0,0,.25);margin:auto;overflow:hidden">

    <!-- En-tête -->
    <div id="detail-header" style="background:#06033A;padding:18px 24px;display:flex;justify-content:space-between;align-items:center">
      <div>
        <div style="color:rgba(255,255,255,.6);font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.8px;margin-bottom:2px">Bon de Commande</div>
        <div id="detail-numero" style="color:#00AEEF;font-size:20px;font-weight:900;font-family:'Plus Jakarta Sans',sans-serif;letter-spacing:.5px"></div>
      </div>
      <div style="display:flex;align-items:center;gap:12px">
        <span id="detail-statut-badge" class="st-badge"></span>
        <button onclick="fermer('Detail')" style="background:rgba(255,255,255,.12);border:none;color:white;width:32px;height:32px;border-radius:8px;cursor:pointer;font-size:16px;display:flex;align-items:center;justify-content:center"><i class="ph ph-x" aria-hidden="true"></i></button>
      </div>
    </div>

    <!-- Contenu -->
    <div style="padding:22px 24px">

      <!-- Loading -->
      <div id="detail-loading" style="text-align:center;padding:40px;color:var(--muted)">
        <i class="ph-duotone ph-spinner" style="font-size:28px"></i><br>Chargement...
      </div>

      <div id="detail-content" style="display:none">

        <!-- Grille infos (2 colonnes sur téléphone) -->
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(150px,100%),1fr));gap:10px;margin-bottom:18px">
          <div style="background:var(--tertiary);border-radius:10px;padding:10px 13px;border:1px solid var(--border)">
            <div style="font-size:12px;text-transform:uppercase;color:var(--muted);font-weight:700;letter-spacing:.5px;margin-bottom:3px">Site</div>
            <div id="detail-site" style="font-size:13px;font-weight:700;color:var(--navy)"></div>
          </div>
          <div style="background:var(--tertiary);border-radius:10px;padding:10px 13px;border:1px solid var(--border)">
            <div style="font-size:12px;text-transform:uppercase;color:var(--muted);font-weight:700;letter-spacing:.5px;margin-bottom:3px">Date commande</div>
            <div id="detail-date" style="font-size:13px;font-weight:700;color:var(--navy)"></div>
          </div>
          <div style="background:var(--tertiary);border-radius:10px;padding:10px 13px;border:1px solid var(--border)">
            <div style="font-size:12px;text-transform:uppercase;color:var(--muted);font-weight:700;letter-spacing:.5px;margin-bottom:3px">Demandeur</div>
            <div id="detail-agent" style="font-size:13px;font-weight:700;color:var(--navy)"></div>
          </div>
          <div id="detail-validateur-box" style="background:var(--tertiary);border-radius:10px;padding:10px 13px;border:1px solid var(--border);display:none">
            <div style="font-size:12px;text-transform:uppercase;color:var(--muted);font-weight:700;letter-spacing:.5px;margin-bottom:3px">Validé par</div>
            <div id="detail-validateur" style="font-size:13px;font-weight:700;color:var(--navy)"></div>
          </div>
          <div id="detail-feb-box" style="background:#fff7ed;border-radius:10px;padding:10px 13px;border:1px solid #fed7aa;display:none">
            <div style="font-size:12px;text-transform:uppercase;color:#B45309;font-weight:700;letter-spacing:.5px;margin-bottom:3px">Issue de la FEB</div>
            <a id="detail-feb-link" href="#" style="font-size:13px;font-weight:700;color:#B45309;text-decoration:underline"></a>
          </div>
          <div id="detail-bl-box" style="background:#f0fdf4;border-radius:10px;padding:10px 13px;border:1px solid #bbf7d0;display:none">
            <div style="font-size:12px;text-transform:uppercase;color:#15803d;font-weight:700;letter-spacing:.5px;margin-bottom:3px">Bon de livraison reçu</div>
            <a id="detail-bl-link" href="#" target="_blank" rel="noopener" style="font-size:13px;font-weight:700;color:#15803d;text-decoration:underline"><i class="ph ph-file-pdf" aria-hidden="true"></i> Ouvrir le PDF</a>
            <div id="detail-bl-perdu" style="font-size:12.5px;color:#b91c1c;display:none">Fichier perdu : déposé avant l'archivage en base.</div>
          </div>
          <div id="detail-notes-box" style="background:#f0f7ff;border-radius:10px;padding:10px 13px;border:1px solid #bfdbfe;grid-column:span 2;display:none">
            <div style="font-size:12px;text-transform:uppercase;color:#1D4ED8;font-weight:700;letter-spacing:.5px;margin-bottom:3px">Notes / Observations</div>
            <div id="detail-notes" style="font-size:12.5px;color:var(--navy)"></div>
          </div>
        </div>

        <!-- Tableau des articles -->
        <div class="table-wrap">
          <table id="detail-table" style="width:100%;border-collapse:collapse">
            <thead id="detail-thead"></thead>
            <tbody id="detail-tbody"></tbody>
          </table>
        </div>

        <!-- Écarts de réception : manques déclarés par le site, tranchés par le gestionnaire -->
        <div id="detail-ecarts" style="display:none;margin-top:16px;border:1.5px solid #FDBA74;border-radius:12px;padding:14px 16px;background:#FFFBF5">
          <div style="font-size:13px;font-weight:800;color:#9A3412;margin-bottom:8px"><i class="ph ph-warning" aria-hidden="true"></i> Manques à la réception</div>
          <div id="detail-ecarts-liste"></div>
          <div id="detail-ecarts-action" style="display:none;margin-top:12px">
            <p style="font-size:12.5px;color:#7C2D12;margin:0 0 8px">
              <strong>Remettre en stock</strong> : la quantité revient au dépôt d'où elle est partie.
              <strong>Renvoyer</strong> : idem, puis une nouvelle commande « À préparer » reprend les manquants.
              <strong>Perte</strong> : rien ne revient (une bobine passe « Perdue »).
              Pour un rouleau, « Remettre en stock » signifie qu'il a été retrouvé au dépôt ; « Renvoyer » le passe « Perdue » et en fait expédier un autre.
            </p>
            <label for="detail-ecarts-notes" style="font-size:12.5px;font-weight:700">Commentaire <span style="font-weight:400;color:var(--muted)">(obligatoire pour une perte)</span></label>
            <textarea id="detail-ecarts-notes" class="form-control" rows="2" style="margin-top:4px"></textarea>
            <div id="detail-ecarts-alert" style="margin-top:8px"></div>
            <div style="display:flex;justify-content:flex-end;margin-top:8px">
              <button class="btn btn-primary" id="btnTraiterEcarts" onclick="traiterEcarts()"><i class="ph ph-check" aria-hidden="true"></i> Enregistrer les décisions</button>
            </div>
          </div>
        </div>

        <!-- Total HT -->
        <div id="detail-total-wrap" style="display:none;margin-top:10px;text-align:right">
          <span style="font-size:13px;font-weight:700;color:var(--muted);margin-right:8px">TOTAL HT</span>
          <span id="detail-total" style="font-size:16px;font-weight:900;color:var(--navy);font-family:'Plus Jakarta Sans',sans-serif"></span>
        </div>

      </div><!-- /#detail-content -->
    </div>

    <!-- Pied -->
    <div style="padding:14px 24px;border-top:1px solid var(--border);display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:10px">
      <a id="detail-pdf-link" href="#" target="_blank" class="btn btn-secondary" style="font-size:12px">
        <i class="ph-duotone ph-printer"></i> PDF
      </a>
      <div style="display:flex;flex-wrap:wrap;gap:10px">
        <button id="detail-btn-valider" style="display:none" class="btn btn-primary" onclick="validerDepuisDetail()">
          <i class="ph-duotone ph-check-circle"></i> Traiter les lignes
        </button>
        <button id="detail-btn-rejeter" style="display:none" class="btn btn-danger" onclick="rejeterDepuisDetail()">
          <i class="ph-duotone ph-x-circle"></i> Rejeter
        </button>
        <button id="detail-btn-corriger" style="display:none;background:#ede9fe;color:#5b21b6;border:1.5px solid #ddd6fe" class="btn" onclick="corrigerDepuisDetail()">
          <i class="ph-duotone ph-pencil-simple"></i> Corriger et renvoyer
        </button>
        <button class="btn btn-secondary" onclick="fermer('Detail')">Fermer</button>
      </div>
    </div>

  </div>
</div>

<script>
// ── Data
const articlesData = <?= json_encode(array_values($articles_dispo)) ?>;
const bobinesData  = <?= json_encode(array_values($bobines_list)) ?>;
const vignettesData = <?= json_encode(array_values($vignettes_list)) ?>;
const estRouleau = t => t==='bobine' || t==='vignette';
const pmmaData     = <?= json_encode(array_values($pmma_list)) ?>;
const rivetData    = <?= json_encode($rivet_data) ?>;
const equipDataInfo = <?= json_encode(array_values($equip_informatique_list)) ?>;
const equipDataOp   = <?= json_encode(array_values($equip_operationnel_list)) ?>;
// « Article » de la nouvelle commande : sans les familles d'équipement.
const articlesCmdData = <?= json_encode(array_values($articles_cmd)) ?>;
const famillesEquip   = <?= json_encode($familles_equip) ?>;
const voirPrix       = <?= $voir_prix?'true':'false' ?>;
const siteForce      = <?= $site_force ?>;
const isSuperviseur  = <?= $is_superviseur?'true':'false' ?>;
const isCoord        = <?= $is_coord?'true':'false' ?>;
const isGestionnaire = <?= $is_gestionnaire?'true':'false' ?>;
// ── Préparation (gestionnaire, entrepôt, site fournisseur)
const LIVREUR_OK = <?= $livreur_ok ? 'true' : 'false' ?>;
const livreursData = <?= json_encode($flux_ok ? array_map(fn($u) => ['id' => (int)$u['id'], 'nom' => $u['nom']], cflux_users_role(CFLUX_ROLE_LIVREUR)) : []) ?>;
const depotsPrepData = <?= json_encode($flux_ok ? array_map(fn($d) => ['id' => (int)$d['id'], 'nom' => $d['nom'], 'type' => $d['type'],
    'magasinier' => $d['type'] === 'entrepot' && cflux_entrepot_a_magasinier((int)$d['id'])], $depots_list) : []) ?>;
let lignesPrep = [], prepCmdId = null, prepCmdNum = '';
// Cartons de PMMA numérotés scannés, par ligne (index dans lignesPrep).
let prepCartons = {};
let prepEquip = {};   // ligne => numéros d'équipements scannés
// Dépôts pouvant fournir une ligne : tous, sauf celui qui reçoit la commande.
const depotsLigne = l => depotsPrepData.filter(d => String(d.id) !== String(l.depot_interdit || 0));
async function ouvrirPreparation(cmdId, num){
  prepCmdId = cmdId; prepCmdNum = num; prepCartons = {};
  document.getElementById('titlePreparation').textContent = `📦 Préparer — ${num}`;
  document.getElementById('alertPreparation').innerHTML = '';
  const d = await ap({action:'get_lignes', cmd_id:cmdId});
  lignesPrep = (d.data||[]); lignesCmd = lignesPrep; currentCmdId = cmdId; sourceInter = null;
  prepEquip = {};
  lignesPrep.forEach((l,i) => { if (l.pmc) prepCartons[i] = [...(l.pmc.choisis || [])]; if (l.ceq) prepEquip[i] = [...(l.ceq.choisis || [])]; });
  document.getElementById('lignesPreparation').innerHTML = lignesPrep.map((l,i) => blocPrep(l,i)).join('');
  lignesPrep.forEach((l,i) => majPrepLigne(i));
  document.getElementById('modalPreparation').style.display = 'flex';
}
// ── Partage d'une ligne entre dépôts (une partie du magasin, une partie de l'entrepôt)
// Partage en cours sur une ligne : la préparation de la ligne entière (colonne
// de droite, « Sort de », sortie diverse) est mise de côté, pour ne pas laisser
// croire que tout sort encore du dépôt affiché.
function modePartage(i, actif){
  const cell = document.getElementById(`prepCell${i}`);
  const sel = document.querySelector(`.prep-depot[data-idx="${i}"]`);
  if (sel) sel.disabled = actif;
  document.querySelectorAll(`[data-sd-btn="${i}"]`).forEach(b => b.disabled = actif);
  if (!cell) return;
  if (actif) {
    cell.innerHTML = `<div style="font-size:12.5px;color:#0369A1;background:#F0F9FF;border:1px solid #BAE6FD;border-radius:8px;padding:9px 10px;line-height:1.45">
        <strong>Partage en cours.</strong><br>Indiquez ci-dessous ce qui sort de chaque dépôt, puis « Enregistrer le partage » :
        la ligne sera découpée en une ligne par dépôt, chacune préparée à part (quantité, cartons).</div>`;
  } else majPrepLigne(i);
}
function fermerPartage(i){
  const box = document.getElementById(`partBox${i}`);
  if (box) box.style.display = 'none';
  modePartage(i, false);
}
function partageOuvert(){
  return [...document.querySelectorAll('[id^="partBox"]')].some(b => b.style.display !== 'none');
}
function ouvrirPartage(i){
  const l = lignesPrep[i], box = document.getElementById(`partBox${i}`);
  if (!box) return;
  if (box.style.display !== 'none') { fermerPartage(i); return; }
  const parts = Object.assign({}, l.partage.parts || {});
  // Partie sans dépôt choisi : elle va au dépôt affiché dans « Sort de ».
  if (parts['0'] !== undefined) { const d = String(l.depot_effectif || (depotsPrepData[0]||{}).id); parts[d] = (parts[d]||0) + parts['0']; delete parts['0']; }
  box.innerHTML = `<div style="font-size:12.5px;font-weight:700;color:#0369A1;margin-bottom:8px">D'où sortent les ${l.partage.total} ${escB(l.unite||'')} ?</div>`
    + depotsLigne(l).map(d => {
        const st = l.stocks && (String(d.id) in l.stocks) ? `stock : ${l.stocks[d.id]} ${escB(l.unite||'')}` : '';
        return `<div style="display:flex;align-items:center;gap:10px;margin-bottom:6px">
          <label for="part${i}_${d.id}" style="flex:1;font-size:12.5px">${escB(d.nom)} <span style="color:var(--muted)">(${d.type==='magasin'?'magasin':'entrepôt'}${st ? ' · ' + st : ''})</span></label>
          <input type="number" id="part${i}_${d.id}" class="form-control part-qte" data-idx="${i}" data-depot="${d.id}" data-stock="${l.stocks && (String(d.id) in l.stocks) ? l.stocks[d.id] : ''}"
            value="${parts[String(d.id)] || 0}" min="0" step="1" oninput="majPartage(${i})" style="width:110px;border-radius:8px;text-align:center;font-weight:700">
        </div>`; }).join('')
    + `<div id="partInfo${i}" role="status" aria-live="polite" style="font-size:12px;margin:6px 0 8px"></div>
       <div style="display:flex;justify-content:flex-end;gap:8px">
         <button type="button" class="btn btn-secondary btn-sm" onclick="fermerPartage(${i})">Annuler le partage</button>
         <button type="button" class="btn btn-primary btn-sm" onclick="enregistrerPartage(${i},this)">Enregistrer le partage</button>
       </div>`;
  box.style.display = '';
  modePartage(i, true);
  majPartage(i);
}
function majPartage(i){
  const l = lignesPrep[i], info = document.getElementById(`partInfo${i}`);
  let somme = 0, trop = [];
  document.querySelectorAll(`.part-qte[data-idx="${i}"]`).forEach(inp => {
    const q = parseInt(inp.value) || 0; somme += q;
    const st = inp.dataset.stock === '' ? null : parseInt(inp.dataset.stock);
    inp.style.borderColor = st !== null && q > st ? 'var(--danger-d)' : '';
    if (st !== null && q > st) trop.push(inp.dataset.depot);
  });
  const ecart = l.partage.total - somme;
  info.innerHTML = ecart === 0
    ? `<span style="color:var(--success-d);font-weight:700">Total : ${somme} ${escB(l.unite||'')}</span>`
    : `<span style="color:var(--danger-d);font-weight:700">Total : ${somme} sur ${l.partage.total} ${escB(l.unite||'')} (${ecart > 0 ? 'il manque ' + ecart : (-ecart) + ' de trop'})</span>`;
  if (trop.length) info.innerHTML += `<div style="color:var(--danger-d)">Au-delà du stock d'un dépôt, l'enlèvement sera refusé.</div>`;
}
async function enregistrerPartage(i, btn){
  const l = lignesPrep[i];
  const rep = [...document.querySelectorAll(`.part-qte[data-idx="${i}"]`)].map(inp => ({depot_id: parseInt(inp.dataset.depot), quantite: parseInt(inp.value) || 0}));
  btn.disabled = true;
  const d = await ap({action:'partager_depots', ligne_id: l.id, repartition: JSON.stringify(rep)});
  btn.disabled = false;
  if (!d.success) { afficherAlerte('alertPreparation', d.message, 'danger'); return; }
  toast(d.message, 'success');
  await ouvrirPreparation(prepCmdId, prepCmdNum);   // les lignes ont changé : on recharge la préparation
}
// Le gestionnaire prépare toute ligne qu'il répartit, y compris celles d'un
// entrepôt qui a son magasinier (celui-ci peut aussi la préparer).
function prepParMoi(l, i){
  if (!l.peut_repartir) return !!l.peut_preparer;
  return true;
}
// Dépôt choisi : un entrepôt qui a son magasinier ?
function prepDepotMagasinier(l, i){
  const sel = document.querySelector(`.prep-depot[data-idx="${i}"]`);
  const dep = depotsPrepData.find(x => String(x.id) === (sel ? sel.value : String(l.depot_effectif||'')));
  return !!(dep && dep.magasinier);
}
function blocPrep(l, i){
  const rej = l.statut_ligne === 'rejete';
  const sorties = (l.sorties||[]).map(s => `<div style="font-size:12px;margin-top:3px;color:#6D28D9">↳ Sortie diverse : <strong>${s.quantite} ${escB(s.unite)}</strong> ${s.reprise?'repris par':'chez'} ${escB(s.site||'')} (${escB(s.numero)}, ${escB(s.etat)})</div>`).join('');
  const depSel = l.peut_repartir ? `<div style="display:flex;align-items:center;gap:8px;margin-top:6px">
      <label style="font-size:12px;font-weight:700;color:var(--navy);white-space:nowrap">Sort de *</label>
      <select class="form-control prep-depot" data-idx="${i}" onchange="majPrepLigne(${i})" style="border-radius:8px;font-size:12.5px;padding:4px 8px;height:auto">
        ${depotsLigne(l).map(d => `<option value="${d.id}" ${String(d.id)===String(l.depot_effectif||'')?'selected':''}>${escB(d.nom)} (${d.type==='magasin'?'magasin':'entrepôt'}${d.magasinier?' — magasinier sur place':''})</option>`).join('')}
      </select></div>` : (l.depot_nom ? `<div style="font-size:12px;color:var(--muted);margin-top:3px">Sort de : <strong>${escB(l.depot_nom)}</strong></div>` : '');
  const sd = (l.peut_sd) ? `<button type="button" data-sd-btn="${i}" class="btn btn-sm" style="margin-top:6px;background:#F5F3FF;color:#5B21B6;border:1.5px solid #DDD6FE" onclick="ouvrirSortie(${i})"><i class="ph ph-arrows-left-right" aria-hidden="true"></i> Sortie diverse</button>` : '';
  // Partage entre dépôts (magasin + entrepôt) : la ligne est découpée, une ligne par dépôt.
  const part = (l.peut_repartir && l.partage && depotsLigne(l).length > 1)
    ? `${l.partage.n > 1 ? `<div style="font-size:12px;margin-top:4px;color:#0369A1;font-weight:600"><i class="ph ph-split-horizontal" aria-hidden="true"></i> Partagée entre ${l.partage.n} dépôts (${l.partage.total} ${escB(l.unite||'')} au total)</div>` : ''}
       <button type="button" class="btn btn-sm" style="margin-top:6px;margin-right:6px;background:#F0F9FF;color:#0369A1;border:1.5px solid #BAE6FD" onclick="ouvrirPartage(${i})"><i class="ph ph-split-horizontal" aria-hidden="true"></i> ${l.partage.n > 1 ? 'Modifier le partage' : 'Partager entre dépôts'}</button>` : '';
  return `<div style="background:#f8f9fa;border-radius:10px;padding:13px;margin-bottom:8px">
    <div style="display:grid;grid-template-columns:1fr 240px;gap:12px;align-items:start">
      <div>
        <div style="font-size:13.5px;font-weight:700;color:var(--navy)">${escB(l.libelle)}</div>
        <div style="font-size:12px;color:var(--muted)">${(l.sorties||[]).length?'Reste à servir':'Commandé'} : <strong>${l.quantite}</strong> ${escB(l.unite||'')} · ${escB(({equipement_informatique:'équipement informatique',equipement_operationnel:'équipement opérationnel'})[l.type_article]||l.type_article||'article')}</div>
        ${depSel}
        ${(estRouleau(l.type_article)&&(l.bobines||[]).length)?`<div style="font-size:12px;margin-top:3px;color:#075985">Bobines choisies : <strong style="font-family:monospace">${l.bobines.map(b=>escB(b.numero)).join(', ')}</strong></div>`:''}
        ${sorties}${part}${sd}
        ${rej?'<span style="background:#FEE2E2;color:#991B1B;padding:2px 7px;border-radius:8px;font-size:10.5px;font-weight:700">❌ Ligne rejetée</span>':''}
      </div>
      <div id="prepCell${i}"></div>
    </div>
    ${part?`<div id="partBox${i}" style="display:none;margin-top:10px;background:#F0F9FF;border:1px solid #BAE6FD;border-radius:8px;padding:10px"></div>`:''}
    ${l.peut_sd?`<div id="sdBox${i}" style="display:none;margin-top:10px;background:#F5F3FF;border:1px solid #DDD6FE;border-radius:8px;padding:10px"></div>`:''}
  </div>`;
}
function majPrepLigne(i){
  const l = lignesPrep[i], cell = document.getElementById(`prepCell${i}`);
  if (!cell) return;
  if (l.statut_ligne === 'rejete' || l.quantite <= 0) { cell.innerHTML = `<div style="font-size:12.5px;color:var(--muted)">${l.quantite<=0?'Entièrement en sortie diverse':'Non servie'}</div>`; return; }
  const fait = l.prepare_at ? `<div style="font-size:12px;color:var(--success-d);font-weight:700;margin-bottom:4px">✅ Préparée : ${l.quantite_livree} ${escB(l.unite||'')}${l.prepare_par_nom?' · '+escB(l.prepare_par_nom):''}</div>` : '';
  if (!prepParMoi(l, i)) {
    // Préparée par un autre (entrepôt, site fournisseur) : le stock du dépôt
    // choisi reste affiché, pour décider d'où faire sortir la ligne.
    const s = stockPrep(i);
    const stk = s ? `<div style="font-size:12px;margin-top:4px;${s.n < l.quantite ? 'color:var(--danger-d);font-weight:700' : 'color:var(--muted)'}">${s.n < l.quantite ? '<i class="ph ph-warning" aria-hidden="true"></i> ' : ''}Stock à ${escB(s.nom || 'ce dépôt')} : <strong style="color:${s.n < l.quantite ? 'inherit' : 'var(--text)'}">${s.n} ${escB(l.unite || '')}</strong>${s.n < l.quantite ? ' (insuffisant)' : ''}</div>` : '';
    cell.innerHTML = (fait || `<div style="font-size:12.5px;color:#b45309;font-weight:600">À préparer par ${l.preparateur==='site'?'le site fournisseur':(l.preparateur==='entrepot'?"l'entrepôt":'le gestionnaire de stock')}</div>`) + stk;
    return;
  }
  if (estRouleau(l.type_article) && !(l.bobines||[]).length) {
    cell.innerHTML = fait + `<div style="font-size:12.5px;color:#b45309">Choisissez d'abord les bobines (bouton « Choisir les bobines » de la commande).</div>`;
    return;
  }
  const q = l.prepare_at ? l.quantite_livree : (l.qte_bobines ?? l.quantite);
  const cartBox = l.pmc ? `<div style="margin-top:8px;border-top:1px dashed var(--border);padding-top:8px">
      <label for="prepScan${i}" style="font-size:12px;font-weight:700;color:var(--navy)"><i class="ph ph-barcode" aria-hidden="true"></i> Cartons numérotés</label>
      <input id="prepScan${i}" class="form-control" list="prepListe${i}" autocomplete="off" placeholder="Scanner un carton"
        onkeydown="if(event.key==='Enter'){event.preventDefault();ajouterCartonPrep(${i});}" onchange="ajouterCartonPrep(${i})"
        style="margin-top:3px;font-family:monospace;font-size:12.5px;border-radius:8px">
      <datalist id="prepListe${i}"></datalist>
      <div id="prepCartons${i}" style="display:flex;flex-wrap:wrap;gap:4px;margin-top:6px"></div>
      <div id="prepCartInfo${i}" role="status" aria-live="polite" style="font-size:11.5px;color:var(--muted);margin-top:4px"></div>
    </div>` : '';
  const equipBox = l.ceq ? `<div style="margin-top:8px;border-top:1px dashed var(--border);padding-top:8px">
      <label for="prepEqScan${i}" style="font-size:12px;font-weight:700;color:var(--navy)"><i class="ph ph-barcode" aria-hidden="true"></i> Équipements qui partent *</label>
      <input id="prepEqScan${i}" class="form-control" list="prepEqListe${i}" autocomplete="off" placeholder="Scanner ou saisir un numéro"
        onkeydown="if(event.key==='Enter'){event.preventDefault();ajouterEquipPrep(${i});}" onchange="ajouterEquipPrep(${i})"
        style="margin-top:3px;font-family:monospace;font-size:12.5px;border-radius:8px">
      <datalist id="prepEqListe${i}"></datalist>
      <div id="prepEquip${i}" style="display:flex;flex-wrap:wrap;gap:4px;margin-top:6px"></div>
      <div id="prepEqInfo${i}" role="status" aria-live="polite" style="font-size:11.5px;color:var(--muted);margin-top:4px"></div>
    </div>` : '';
  const aussi = (l.peut_repartir && prepDepotMagasinier(l, i) && !l.prepare_at)
    ? `<div style="font-size:11.5px;color:var(--muted);margin-bottom:4px">Le magasinier de l'entrepôt peut aussi la préparer.</div>` : '';
  cell.innerHTML = fait + aussi + `<label style="font-size:12px;font-weight:700;color:var(--navy)">Quantité préparée *</label>
    <input type="number" class="form-control prep-qte" data-idx="${i}" value="${q}" min="0" max="${l.quantite}" step="1" oninput="majMotifPrep(${i})"
      style="border-radius:8px;text-align:center;font-weight:800;margin-top:3px" ${l.qte_bobines!==undefined?'readonly title="Quantité issue des bobines choisies"':(l.ceq?'readonly title="Nombre d\'équipements scannés"':'')}>
    <input type="text" class="form-control prep-motif" data-idx="${i}" placeholder="Motif de l'écart *" value="${escB(l.motif_ecart||'')}" style="display:none;margin-top:6px;font-size:12px;border-radius:8px;border-color:var(--warning)">
    <div id="prepStock${i}" role="status" aria-live="polite" style="font-size:12px;margin-top:6px"></div>${cartBox}${equipBox}`;
  majMotifPrep(i);
  if (l.pmc) majCartonsPrep(i, false);
  if (l.ceq) majEquipPrep(i);
}
// ── Équipements numérotés : le gestionnaire scanne ceux qui partent.
function ajouterEquipPrep(i){
  const inp = document.getElementById('prepEqScan' + i);
  const num = (inp.value || '').toUpperCase().replace(/\s+/g, '').replace(/[\u2010\u2011\u2013\u2014_]/g, '-');
  if (!num) return;
  inp.value = '';
  const info = document.getElementById('prepEqInfo' + i), l = lignesPrep[i];
  const e = l.ceq.dispo.find(x => x[0].toUpperCase() === num || (x[1] && x[1].toUpperCase() === num));
  if (!e) { info.innerHTML = `<span style="color:var(--danger-d);font-weight:700">${escB(num)} : pas disponible (inconnu, autre type, déjà réservé ou pas en stock).</span>`; return; }
  if ((prepEquip[i] || []).includes(e[0])) { info.innerHTML = `<span style="color:var(--danger-d);font-weight:700">${escB(e[0])} est déjà scanné.</span>`; return; }
  if ((prepEquip[i] || []).length >= l.quantite) { info.innerHTML = `<span style="color:var(--danger-d);font-weight:700">Déjà ${l.quantite} équipement(s) scanné(s) : la quantité commandée est atteinte.</span>`; return; }
  (prepEquip[i] = prepEquip[i] || []).push(e[0]);
  majEquipPrep(i);
  inp.focus();
}
function retirerEquipPrep(i, num){
  prepEquip[i] = (prepEquip[i] || []).filter(n => n !== num);
  majEquipPrep(i);
}
function majEquipPrep(i){
  const l = lignesPrep[i], pris = prepEquip[i] = prepEquip[i] || [];
  const liste = document.getElementById('prepEqListe' + i);
  if (liste) liste.innerHTML = l.ceq.dispo.filter(e => !pris.includes(e[0])).map(e => `<option value="${escB(e[0])}">${e[1] ? escB(e[1]) : ''}</option>`).join('');
  const box = document.getElementById('prepEquip' + i);
  if (box) box.innerHTML = pris.map(n => `<span style="background:#EEF2FF;color:#3730A3;border-radius:6px;padding:2px 6px;font-family:monospace;font-size:11.5px;display:inline-flex;align-items:center;gap:4px">${escB(n)}
      <button type="button" data-num="${escB(n)}" onclick="retirerEquipPrep(${i},this.dataset.num)" aria-label="Retirer l'équipement ${escB(n)}" style="border:none;background:none;cursor:pointer;color:#3730A3;padding:0;line-height:1">×</button></span>`).join('');
  const q = document.querySelector(`.prep-qte[data-idx="${i}"]`);
  if (q) { q.value = pris.length; majMotifPrep(i); }
  const info = document.getElementById('prepEqInfo' + i);
  if (info) info.innerHTML = `${pris.length} scanné(s) sur ${l.quantite} · ${l.ceq.dispo.length - pris.length} autre(s) en stock`
    + (l.ceq.dispo.length < l.quantite ? ` <span style="color:var(--danger-d);font-weight:700">(stock insuffisant : ${l.ceq.dispo.length} en stock)</span>` : '');
}
// Dépôt d'où sort la ligne (celui choisi dans « Sort de », sinon le sien).
function depotPrep(i){
  const sel = document.querySelector(`.prep-depot[data-idx="${i}"]`);
  return sel ? sel.value : String(lignesPrep[i].depot_effectif || '');
}
function cartonsDepotPrep(i){
  const l = lignesPrep[i], d = (l.pmc && l.pmc.depots) ? l.pmc.depots[depotPrep(i)] : null;
  return d || {cartons: [], hors: 0};
}
function ajouterCartonPrep(i){
  const inp = document.getElementById('prepScan' + i);
  const num = (inp.value || '').toUpperCase().replace(/\s+/g, '').replace(/[\u2010\u2011\u2013\u2014_]/g, '-');
  if (!num) return;
  inp.value = '';
  const info = document.getElementById('prepCartInfo' + i);
  const k = cartonsDepotPrep(i).cartons.find(c => c[0] === num);
  if ((prepCartons[i] || []).includes(num)) { info.innerHTML = `<span style="color:var(--danger-d);font-weight:700">${escB(num)} est déjà scanné.</span>`; return; }
  if (!k) { info.innerHTML = `<span style="color:var(--danger-d);font-weight:700">${escB(num)} : pas disponible à ce dépôt (inconnu, déjà réservé ou ailleurs).</span>`; return; }
  (prepCartons[i] = prepCartons[i] || []).push(num);
  majCartonsPrep(i, true);
  inp.focus();
}
function retirerCartonPrep(i, num){
  prepCartons[i] = (prepCartons[i] || []).filter(n => n !== num);
  majCartonsPrep(i, true);
}
// Liste, quantité préparée et récapitulatif de la ligne d'après les cartons scannés.
function majCartonsPrep(i, ajusterQte){
  const l = lignesPrep[i], dep = cartonsDepotPrep(i), parNum = Object.fromEntries(dep.cartons);
  // Changement de dépôt : les cartons d'un autre dépôt ne partent pas d'ici.
  prepCartons[i] = (prepCartons[i] || []).filter(n => n in parNum);
  const liste = document.getElementById('prepListe' + i);
  if (liste) liste.innerHTML = dep.cartons.filter(c => !prepCartons[i].includes(c[0])).map(c => `<option value="${escB(c[0])}">`).join('');
  const box = document.getElementById('prepCartons' + i);
  if (box) box.innerHTML = prepCartons[i].map(n => `<span style="background:#EEF2FF;color:#3730A3;border-radius:6px;padding:2px 6px;font-family:monospace;font-size:11.5px;display:inline-flex;align-items:center;gap:4px">${escB(n)}
      <button type="button" onclick="retirerCartonPrep(${i},'${escB(n)}')" aria-label="Retirer le carton ${escB(n)}" style="border:none;background:none;cursor:pointer;color:#3730A3;padding:0;line-height:1">×</button></span>`).join('');
  const unites = prepCartons[i].reduce((t, n) => t + (parNum[n] || 0), 0);
  const q = document.querySelector(`.prep-qte[data-idx="${i}"]`);
  // La quantité ne baisse jamais d'elle-même (le reste part hors carton) ;
  // elle monte seulement pour couvrir les cartons scannés, sans dépasser la commande.
  if (ajusterQte && q) {
    const couvre = Math.min(l.quantite, Math.ceil(unites / l.pmc.unites_par));
    if (couvre > (parseInt(q.value) || 0)) { q.value = couvre; majMotifPrep(i); }
  }
  const besoin = q ? (parseInt(q.value) || 0) * l.pmc.unites_par : 0;
  const info = document.getElementById('prepCartInfo' + i);
  if (!info) return;
  const vrac = Math.max(0, besoin - unites);
  info.innerHTML = `${prepCartons[i].length} carton(s) : <strong style="color:var(--text)">${unites} unités</strong>`
    + (vrac > 0 ? ` · ${vrac} hors carton${vrac > dep.hors ? ` <span style="color:var(--danger-d);font-weight:700">(seulement ${dep.hors} hors carton au dépôt : scannez les cartons)</span>` : ''}` : '')
    + (unites > besoin && besoin > 0 ? ` <span style="color:var(--danger-d);font-weight:700">(plus que la quantité préparée)</span>` : '')
    + ` · ${dep.cartons.length - prepCartons[i].length} autre(s) disponible(s)`;
}
// Stock du dépôt d'où sort la ligne (celui choisi dans « Sort de », sinon le sien).
function stockPrep(i){
  const l = lignesPrep[i];
  if (!l.stocks) return null;
  const sel = document.querySelector(`.prep-depot[data-idx="${i}"]`);
  const dep = sel ? sel.value : String(l.depot_effectif || '');
  if (!(dep in l.stocks)) return null;
  const nom = sel ? ((depotsPrepData.find(d => String(d.id) === dep) || {}).nom) : l.depot_nom;
  return {n: l.stocks[dep], nom};
}
function majMotifPrep(i){
  const l = lignesPrep[i], q = document.querySelector(`.prep-qte[data-idx="${i}"]`), m = document.querySelector(`.prep-motif[data-idx="${i}"]`);
  if (l.pmc && q && document.activeElement === q) majCartonsPrep(i, false);
  if (q && m) m.style.display = (parseInt(q.value)||0) !== l.quantite ? '' : 'none';
  const box = document.getElementById(`prepStock${i}`), s = stockPrep(i);
  if (!box) return;
  if (!s || !q) { box.innerHTML = ''; return; }
  const trop = (parseInt(q.value) || 0) > s.n;
  box.innerHTML = trop
    ? `<span style="color:var(--danger-d);font-weight:700"><i class="ph ph-warning" aria-hidden="true"></i> Stock à ${escB(s.nom || 'ce dépôt')} : ${s.n} ${escB(l.unite || '')}. Au-delà, l'enlèvement par le livreur sera refusé.</span>`
    : `<span style="color:var(--muted)">Stock à ${escB(s.nom || 'ce dépôt')} : <strong style="color:var(--text)">${s.n} ${escB(l.unite || '')}</strong></span>`;
}
async function enregistrerPreparation(btn){
  if (partageOuvert()) { afficherAlerte('alertPreparation', "Un partage entre dépôts est en cours : enregistrez-le ou annulez-le d'abord.", 'warning'); return; }
  const out = [];
  let manque = 0;
  lignesPrep.forEach((l,i) => {
    const o = {ligne_id: l.id};
    const sel = document.querySelector(`.prep-depot[data-idx="${i}"]`);
    if (sel) o.depot_id = parseInt(sel.value);
    const q = document.querySelector(`.prep-qte[data-idx="${i}"]`);
    if (q) {
      o.preparer = true; o.quantite = parseInt(q.value)||0;
      if (l.pmc) o.cartons = prepCartons[i] || [];
      if (l.ceq) o.equipements = prepEquip[i] || [];
      const m = document.querySelector(`.prep-motif[data-idx="${i}"]`);
      o.motif = m ? m.value.trim() : '';
      if (o.quantite !== l.quantite && !o.motif) { manque++; if (m) m.style.borderColor = 'var(--danger-d)'; }
    }
    if (sel || q) out.push(o);
  });
  const al = document.getElementById('alertPreparation');
  if (manque) { al.innerHTML = `<div class="alert alert-danger">Motif obligatoire pour ${manque} ligne(s) dont la quantité préparée diffère de la commande.</div>`; return; }
  if (!out.length) { al.innerHTML = '<div class="alert alert-danger">Aucune ligne à préparer pour vous dans cette commande.</div>'; return; }
  btn.disabled = true;
  const d = await ap({action:'preparer', cmd_id:prepCmdId, lignes:JSON.stringify(out)});
  btn.disabled = false;
  if (!d.success) { al.innerHTML = `<div class="alert alert-danger">${escB(d.message)}</div>`; return; }
  toast(d.message, 'success');
  fermer('Preparation');
  setTimeout(() => location.reload(), 800);
}
// ── Livreur
let affCmdId = null;
function ouvrirAffectation(cmdId, num, actuel){
  affCmdId = cmdId;
  document.getElementById('titleAffectation').textContent = `🚚 Livreur — ${num}`;
  const sel = document.getElementById('selLivreur');
  sel.innerHTML = livreursData.length ? livreursData.map(u => `<option value="${u.id}" ${u.id===actuel?'selected':''}>${escB(u.nom)}</option>`).join('')
                                      : '<option value="">Aucun livreur actif : créez un utilisateur au profil Livreur</option>';
  document.getElementById('modalAffectation').style.display = 'flex';
}
async function confirmerAffectation(btn){
  const v = document.getElementById('selLivreur').value;
  if (!v) return;
  btn.disabled = true;
  const d = await ap({action:'affecter_livreur', cmd_id:affCmdId, livreur_id:v});
  btn.disabled = false;
  if (d.success) { toast(d.message,'success'); fermer('Affectation'); setTimeout(()=>location.reload(),800); } else toast(d.message,'danger');
}
async function rouvrirPreparation(id, num){
  if (!confirm(`Rouvrir la préparation de ${num} ? Toutes ses lignes seront à préparer de nouveau${LIVREUR_OK ? ' et le livreur désigné est retiré' : ''}.`)) return;
  const d = await ap({action:'rouvrir_preparation', cmd_id:id});
  if (d.success) { toast(d.message,'success'); setTimeout(()=>location.reload(),800); } else toast(d.message,'danger');
}
async function autoriserEnlevement(id, num, livreur, livreurId){
  if (!confirm(`Autoriser l'enlèvement de la commande ${num}${livreur ? ' par ' + livreur : ''} ? ${livreur ? 'Le livreur pourra la récupérer.' : 'Le gestionnaire de stock pourra l’expédier.'}`)) return;
  const d = await ap({action:'autoriser_enlevement', cmd_id:id, livreur_id:livreurId});
  if (d.success) { toast(d.message,'success'); setTimeout(()=>location.reload(),800); } else toast(d.message,'danger');
}
async function refuserEnlevement(id, num, livreurId){
  const motif = (prompt(`Refuser l'enlèvement de la commande ${num} ?\n\nLe gestionnaire de stock sera prévenu.\nMotif (obligatoire) :`) || '').trim();
  if (!motif) return;
  const d = await ap({action:'refuser_enlevement', cmd_id:id, motif, livreur_id:livreurId});
  if (d.success) { toast(d.message,'success'); setTimeout(()=>location.reload(),800); } else toast(d.message,'danger');
}
async function redemanderAutorisation(id, num, btn){
  if (!confirm(`Redemander l'autorisation d'enlèvement de ${num} ? Les N+1 de l'Administration seront prévenus.`)) return;
  if (btn) { btn.disabled = true; btn.setAttribute('aria-busy', 'true'); }
  const d = await ap({action:'redemander_autorisation', cmd_id:id});
  if (d.success) { toast(d.message,'success'); setTimeout(()=>location.reload(),800); }
  else { toast(d.message,'danger'); if (btn) { btn.disabled = false; btn.removeAttribute('aria-busy'); } }
}
// Étape livreur en attente : le gestionnaire expédie (dépôts débités).
async function expedierCommande(id, num, fournisseur, btn){
  let transporteur = '';
  if (fournisseur) {
    transporteur = (prompt(`Expédier ${num} depuis ${fournisseur} ?\n\nChauffeur envoyé chez le site fournisseur (obligatoire) :`) || '').trim();
    if (!transporteur) return;
  } else {
    const t = prompt(`Expédier la commande ${num} ? Le stock des dépôts sera débité et le site prévenu.\n\nChauffeur ou transporteur (facultatif) :`, '');
    if (t === null) return;
    transporteur = t.trim();
  }
  if (btn) { btn.disabled = true; btn.setAttribute('aria-busy', 'true'); }
  const d = await ap({action:'expedier', cmd_id:id, transporteur});
  if (d.success) { toast(d.message,'success'); setTimeout(()=>location.reload(),800); }
  else { toast(d.message,'danger'); if (btn) { btn.disabled = false; btn.removeAttribute('aria-busy'); } }
}
async function recupererCommande(id, num, btn){
  if (!confirm(`Confirmer que vous avez récupéré la commande ${num} ? Le stock des dépôts sera débité.`)) return;
  if (btn) { btn.disabled = true; btn.setAttribute('aria-busy', 'true'); }   // aria-busy : pas d'actualisation pendant l'envoi
  const d = await ap({action:'recuperer', cmd_id:id}).catch(() => ({success:false, message:'Envoi impossible : vérifiez la connexion, puis réessayez.'}));
  if (d.success) { toast(d.message,'success'); setTimeout(()=>location.reload(),800); }
  else { if (btn) { btn.disabled = false; btn.removeAttribute('aria-busy'); } toast(d.message,'danger'); }
}
let livrerCmdId = null, livFichier = null, livApercuUrl = null;
function ouvrirLivrer(id, num){
  livrerCmdId = id; livFichier = null;
  document.getElementById('titleLivrer').textContent = `📦 Livrer — ${num}`;
  ['photoLivraison', 'photoLivraisonCam'].forEach(i => document.getElementById(i).value = '');
  livAfficher(null);
  document.getElementById('alertLivrer').innerHTML = '';
  document.getElementById('modalLivrer').style.display = 'flex';
}
// Photo réduite dans le téléphone avant l'envoi (1 800 px, JPEG) : un BL
// reste lisible, l'envoi passe sur une connexion mobile et sous la limite
// de 10 Mo du serveur. Une image illisible par le navigateur part telle quelle.
function livReduire(f){
  return new Promise(res => {
    const url = URL.createObjectURL(f), img = new Image();
    img.onload = () => {
      const r = Math.min(1, 1800 / Math.max(img.naturalWidth, img.naturalHeight));
      if (r === 1 && f.size < 1.5e6) { URL.revokeObjectURL(url); return res(f); }
      const c = document.createElement('canvas');
      c.width = Math.round(img.naturalWidth * r); c.height = Math.round(img.naturalHeight * r);
      c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
      URL.revokeObjectURL(url);
      c.toBlob(b => res(b ? new File([b], 'bl_signe.jpg', {type: 'image/jpeg'}) : f), 'image/jpeg', .82);
    };
    img.onerror = () => { URL.revokeObjectURL(url); res(f); };
    img.src = url;
  });
}
function livAfficher(f){
  const ap = document.getElementById('livApercu'), im = document.getElementById('livApercuImg'), doc = document.getElementById('livApercuDoc');
  if (livApercuUrl) { URL.revokeObjectURL(livApercuUrl); livApercuUrl = null; }
  ap.hidden = !f;
  document.getElementById('btnConfirmerLivrer').disabled = !f;
  document.getElementById('livPhotoLbl').textContent = f ? 'Reprendre la photo' : 'Prendre la photo du BL';
  // Photo jointe : l'action suivante est de confirmer, la reprise passe au second plan.
  const cam = document.getElementById('btnPhotoCam');
  cam.classList.toggle('btn-primary', !f); cam.classList.toggle('btn-secondary', !!f);
  if (!f) return;
  const estImage = f.type.startsWith('image/');
  im.hidden = !estImage; doc.hidden = estImage;
  if (estImage) { livApercuUrl = URL.createObjectURL(f); im.src = livApercuUrl; }
  document.getElementById('livApercuNom').textContent = estImage ? `Photo, ${Math.max(1, Math.round(f.size / 1024))} Ko` : f.name;
}
async function livChoisir(inp){
  const f = inp.files[0]; inp.value = '';
  if (!f) return;
  document.getElementById('alertLivrer').innerHTML = '';
  livFichier = f.type.startsWith('image/') ? await livReduire(f) : f;
  livAfficher(livFichier);
}
async function confirmerLivrer(btn){
  const f = livFichier;
  const al = document.getElementById('alertLivrer');
  if (!f) { al.innerHTML = '<div class="alert alert-danger">Prenez la photo du bon de livraison signé par le site.</div>'; return; }
  const fd = new FormData();
  fd.append('action','livrer'); fd.append('cmd_id', livrerCmdId); fd.append('photo_livraison', f, f.name || 'bl_signe.jpg');
  btn.disabled = true;
  const d = await fetch(window.location.href, {method:'POST', headers:{'X-Requested-With':'XMLHttpRequest'}, body:fd}).then(r=>r.json()).catch(()=>({success:false,message:'Envoi impossible : vérifiez la connexion.'}));
  btn.disabled = false;
  if (!d.success) { al.innerHTML = `<div class="alert alert-danger">${escB(d.message)}</div>`; return; }
  toast(d.message,'success'); fermer('Livrer'); setTimeout(()=>location.reload(),800);
}

let lignes = [];
let currentCmdId = null, lignesCmd = [];
let currentRejetId = null;
let currentDetailId = null, currentDetailNumero = '';

function ap(d){
  const fd=new FormData();
  for(const[k,v]of Object.entries(d))if(v!==undefined)fd.append(k,String(v));
  return fetch(window.location.href,{method:'POST',headers:{'X-Requested-With':'XMLHttpRequest'},body:fd}).then(r=>r.json());
}
function fermer(m){document.getElementById('modal'+m).style.display='none'; if(m==='Bobines'&&typeof scanStop==='function')scanStop();}

// ── Voir détail commande ───────────────────────────────────────
const _SL = {'en_attente':'⏳ <?= $lbl_attente ?>','modification_demandee':'✏️ À corriger','en_attente_livraison':'📋 <?= $lbl_prepa ?>','en_cours_livraison':'🚚 En livraison','recu':'✅ Reçu','livre':'✅ Livré','rejete':'❌ Rejeté','annule':'Annulé'};
const _SC = {'en_attente':'st-en_attente','modification_demandee':'st-modification_demandee','en_attente_livraison':'st-en_attente_livraison','en_cours_livraison':'st-en_cours_livraison','recu':'st-recu','rejete':'st-rejete'};
const _LS = {'valide':'Validé','rejete':'❌ Rejeté','modifie':'⚠️ Modifié','modification_demandee':'✏️ À corriger'};
const _LC = {'valide':'#15803d','rejete':'#dc2626','modifie':'#d97706','modification_demandee':'#5b21b6'};

async function voirDetail(id, numero, versEcarts) {
  const modal = document.getElementById('modalDetail');
  modal.style.display = 'flex';
  document.getElementById('detail-loading').style.display = '';
  document.getElementById('detail-content').style.display = 'none';
  document.getElementById('detail-numero').textContent = numero;
  document.getElementById('detail-statut-badge').textContent = '';
  document.getElementById('detail-statut-badge').className = 'st-badge';
  currentDetailId     = id;
  currentDetailNumero = numero;
  document.getElementById('detail-pdf-link').href = window.location.pathname + '?id=' + id + '&export=1&format=pdf';
  document.getElementById('detail-btn-valider').style.display = 'none';
  document.getElementById('detail-btn-rejeter').style.display = 'none';
  document.getElementById('detail-btn-corriger').style.display = 'none';

  const d = await ap({action:'get_detail', cmd_id: id});
  if (!d.success) { toast(d.message || 'Erreur', 'danger'); fermer('Detail'); return; }

  const cmd    = d.data.cmd;
  const lignes = d.data.lignes;
  const hasLiv = ['en_attente_livraison','en_cours_livraison','recu','livre','modification_demandee'].includes(cmd.statut);

  // Statut badge
  const sb = document.getElementById('detail-statut-badge');
  sb.textContent  = _SL[cmd.statut] || cmd.statut;
  sb.className    = 'st-badge ' + (_SC[cmd.statut] || '');

  // Boutons action selon rôle + statut
  if (isSuperviseur && cmd.statut === 'en_attente') {
    document.getElementById('detail-btn-valider').style.display = '';
    document.getElementById('detail-btn-rejeter').style.display = '';
  }
  if (isCoord && cmd.statut === 'modification_demandee') {
    document.getElementById('detail-btn-corriger').style.display = '';
  }

  // Infos
  document.getElementById('detail-site').textContent  = (cmd.site_nom || '—')
    + (cmd.site_source_nom ? ` ← fourni par ${cmd.site_source_nom} (sortie diverse${cmd.origine_numero ? ' de ' + cmd.origine_numero : ''}${cmd.accepte_at ? '' : ', à accepter'}${cmd.chauffeur ? ' · chauffeur ' + cmd.chauffeur : ''})` : '')
    + (!cmd.site_source_nom && cmd.origine_numero ? ` (reprise de ${cmd.origine_numero})` : '')
    + (cmd.livreur_nom ? ` · Livreur : ${cmd.livreur_nom}` : '')
    + (cmd.autorise_nom ? ` · Enlèvement autorisé par ${cmd.autorise_nom}${cmd.enlevement_autorise_at ? ' le ' + cmd.enlevement_autorise_at.substring(0,16).replace(/^(\d{4})-(\d\d)-(\d\d)[ T]/, '$3/$2/$1 à ') : ''}`
       : (cmd.refuse_nom ? ` · Enlèvement refusé par ${cmd.refuse_nom} : ${cmd.enlevement_refus_motif || ''}`
       : (cmd.statut === 'prete_enlevement' && (cmd.livreur_id || !LIVREUR_OK) && 'enlevement_autorise_at' in cmd ? ' · Enlèvement en attente d’autorisation (N+1 Administration)' : '')));
  {
    const ds = document.getElementById('detail-site');
    const old = document.getElementById('detail-photo-livraison'); if (old) old.remove();
    if (cmd.photo_livraison_url) ds.insertAdjacentHTML('afterend', `<a id="detail-photo-livraison" href="${cmd.photo_livraison_url}" target="_blank" rel="noopener" style="font-size:12px;font-weight:700">📷 Photo du BL signé (livreur)</a>`);
  }
  document.getElementById('detail-date').textContent  = cmd.created_at ? cmd.created_at.substring(0,10).split('-').reverse().join('/') : '—';
  document.getElementById('detail-agent').textContent = cmd.agent || '—';

  const vBox = document.getElementById('detail-validateur-box');
  if (cmd.validateur_nom) {
    document.getElementById('detail-validateur').textContent = cmd.validateur_nom
      + (cmd.valide_at ? ' — ' + cmd.valide_at.substring(0,10).split('-').reverse().join('/') : '');
    vBox.style.display = '';
  } else { vBox.style.display = 'none'; }

  const fBox = document.getElementById('detail-feb-box');
  if (cmd.feb_id && cmd.feb_numero) {
    const fLink = document.getElementById('detail-feb-link');
    fLink.textContent = cmd.feb_numero;
    fLink.href = '/pages/achats/feb_traitement.php?id=' + cmd.feb_id;
    fBox.style.display = '';
  } else { fBox.style.display = 'none'; }

  const blBox = document.getElementById('detail-bl-box');
  if (cmd.bl_reception_url || cmd.bl_etat === 'perdu') {
    const blLien = document.getElementById('detail-bl-link');
    blLien.style.display = cmd.bl_reception_url ? '' : 'none';
    if (cmd.bl_reception_url) blLien.href = cmd.bl_reception_url;
    document.getElementById('detail-bl-perdu').style.display = cmd.bl_reception_url ? 'none' : '';
    blBox.style.display = '';
  } else { blBox.style.display = 'none'; }

  const nBox = document.getElementById('detail-notes-box');
  if (cmd.notes && cmd.notes.trim()) {
    document.getElementById('detail-notes').textContent = cmd.notes;
    nBox.style.display = '';
  } else { nBox.style.display = 'none'; }

  // En-têtes tableau
  const esc = s => String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
  let thHtml = `<tr style="background:#06033A">
    <th style="color:white;padding:8px 10px;font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;text-align:left">Article</th>
    <th style="color:white;padding:8px 10px;font-size:12px;font-weight:700;text-transform:uppercase;text-align:center">Qté dem.</th>`;
  const hasRecu = lignes.some(l => l.quantite_recue !== null && l.quantite_recue !== undefined);
  if (hasLiv) thHtml += `<th style="color:white;padding:8px 10px;font-size:12px;font-weight:700;text-transform:uppercase;text-align:center">Qté livrée</th>`
    + (hasRecu ? `<th style="color:white;padding:8px 10px;font-size:12px;font-weight:700;text-transform:uppercase;text-align:center">Qté reçue</th>` : '') + `
    <th style="color:white;padding:8px 10px;font-size:12px;font-weight:700;text-transform:uppercase">Statut</th>`;
  if (voirPrix) thHtml += `<th style="color:white;padding:8px 10px;font-size:12px;font-weight:700;text-transform:uppercase;text-align:right">P.U.</th>
    <th style="color:white;padding:8px 10px;font-size:12px;font-weight:700;text-transform:uppercase;text-align:right">Total</th>`;
  thHtml += '</tr>';
  document.getElementById('detail-thead').innerHTML = thHtml;

  // Lignes
  let total = 0;
  const fmtN = n => Number(n).toLocaleString('fr-FR');
  const tbHtml = lignes.map((l, i) => {
    const bg       = i % 2 === 0 ? '#ffffff' : '#f8f9ff';
    const qte      = parseInt(l.quantite) || 0;
    const pu       = parseFloat(l.prix_unitaire) || 0;
    const qLiv     = l.quantite_livree !== null ? parseInt(l.quantite_livree) : null;
    const hasEcart = qLiv !== null && qLiv !== qte;
    const stLigne  = l.statut_ligne || '';
    const motif    = l.motif_rejet || l.motif_modification || l.motif_ecart || '';
    if (voirPrix) total += qte * pu;

    let row = `<tr>
      <td style="background:${bg};padding:8px 10px;border-bottom:1px solid var(--border);font-weight:700">
        ${esc(l.libelle)}
        <div style="font-size:12px;color:var(--muted);font-weight:400">${esc(l.type_article||'article')} · ${esc(l.unite)}</div>
        ${(l.bobines||[]).length?`<div style="font-size:12px;color:#075985;font-weight:600;margin-top:2px">Bobines : <span style="font-family:monospace">${l.bobines.map(b=>esc(b.numero)).join(', ')}</span></div>`:''}
        ${(l.cartons||[]).length?`<div style="font-size:12px;color:#3730A3;font-weight:600;margin-top:2px">Cartons : ${l.cartons.map(k=>`<span style="font-family:monospace">${esc(k.numero)}</span> <span style="font-weight:400;color:var(--muted)">(${esc(k.etat)})</span>`).join(', ')}</div>`:''}
        ${(l.equipements||[]).length?`<div style="font-size:12px;color:#3730A3;font-weight:600;margin-top:2px">Équipements : ${l.equipements.map(k=>`<span style="font-family:monospace">${esc(k.numero)}</span> <span style="font-weight:400;color:var(--muted)">(${esc(k.etat)})</span>`).join(', ')}</div>`:''}
      </td>
      <td style="background:${bg};padding:8px 10px;border-bottom:1px solid var(--border);text-align:center;font-weight:800;font-size:14px;color:var(--navy)">${qte}</td>`;

    if (hasLiv) {
      const ecartStyle = hasEcart ? 'color:#dc2626;font-weight:700' : '';
      row += `<td style="background:${bg};padding:8px 10px;border-bottom:1px solid var(--border);text-align:center;${ecartStyle}">${qLiv !== null ? qLiv : '—'}</td>`;
      if (hasRecu) {
        const qRec = l.quantite_recue !== null ? parseInt(l.quantite_recue) : null;
        const manque = qRec !== null && qLiv !== null && qRec < qLiv;
        row += `<td style="background:${bg};padding:8px 10px;border-bottom:1px solid var(--border);text-align:center;${manque ? 'color:#b45309;font-weight:700' : ''}">${qRec !== null ? qRec : '—'}
          ${manque && l.motif_reception ? `<div style="font-size:11.5px;font-weight:400;color:var(--muted)">${esc(l.motif_reception)}</div>` : ''}</td>`;
      }
      row += `
        <td style="background:${bg};padding:8px 10px;border-bottom:1px solid var(--border);font-size:12px">
          <span style="font-weight:700;color:${l.statut_couleur||_LC[stLigne]||'var(--muted)'}">${esc(l.statut_libelle||_LS[stLigne]||'—')}</span>
          ${motif ? `<div style="font-size:12px;color:var(--muted)">${esc(motif)}</div>` : ''}
        </td>`;
    }
    if (voirPrix) {
      row += `<td style="background:${bg};padding:8px 10px;border-bottom:1px solid var(--border);text-align:right;color:var(--muted)">${fmtN(pu)} F</td>
        <td style="background:${bg};padding:8px 10px;border-bottom:1px solid var(--border);text-align:right;font-weight:700">${fmtN(qte*pu)} F</td>`;
    }
    return row + '</tr>';
  }).join('');
  document.getElementById('detail-tbody').innerHTML = tbHtml || '<tr><td colspan="10" style="text-align:center;padding:20px;color:var(--muted)">Aucun article.</td></tr>';

  // Total
  const tw = document.getElementById('detail-total-wrap');
  if (voirPrix && total > 0) {
    document.getElementById('detail-total').textContent = fmtN(total) + ' FCFA';
    tw.style.display = '';
  } else { tw.style.display = 'none'; }

  afficherEcarts(d.data.ecarts || []);

  document.getElementById('detail-loading').style.display = 'none';
  document.getElementById('detail-content').style.display = '';
  if (versEcarts) document.getElementById('detail-ecarts').scrollIntoView({block:'center'});
}

// ── Écarts de réception (détail) ───────────────────────────────
const _EC_DEC = {restitue:'Remettre en stock', renvoye:'Renvoyer', perte:'Perte'};
function afficherEcarts(ecarts) {
  const box = document.getElementById('detail-ecarts');
  if (!ecarts.length) { box.style.display = 'none'; return; }
  const esc = s => String(s ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
  let aTraiter = 0;
  document.getElementById('detail-ecarts-liste').innerHTML = ecarts.map(e => {
    const quoi = e.bobine_numero
      ? `Rouleau <span style="font-family:monospace">${esc(e.bobine_numero)}</span>`
      : `${esc(e.quantite)} ${esc(e.unite || '')}`;
    let etat;
    if (e.statut !== 'ouvert') {
      etat = `<span style="color:#15803d;font-weight:700">${esc(e.decision_label || e.statut)}</span>`
        + (e.renvoi_numero ? ` — <strong>${esc(e.renvoi_numero)}</strong>` : '')
        + (e.traite_par_nom ? `<div style="font-size:11.5px;color:var(--muted)">par ${esc(e.traite_par_nom)}${e.notes_traitement ? ' : ' + esc(e.notes_traitement) : ''}</div>` : '');
    } else if (e.peut_traiter) {
      aTraiter++;
      etat = `<select class="form-control ecart-decision" data-id="${e.id}" aria-label="Décision pour ${esc(e.libelle)}" style="min-width:170px">
          <option value="">— Décision —</option>
          ${Object.entries(_EC_DEC).filter(([v]) => v !== 'restitue' || e.restituable).map(([v,t]) => `<option value="${v}">${t}</option>`).join('')}
        </select>`;
    } else {
      etat = `<span style="color:#b45309;font-weight:700">En attente du ${e.bobine_id ? 'GSB' : 'gestionnaire de stock'}</span>`;
    }
    return `<div style="display:flex;justify-content:space-between;gap:12px;align-items:center;flex-wrap:wrap;padding:8px 0;border-top:1px solid #FED7AA">
        <div style="min-width:0">
          <div style="font-weight:700;color:var(--navy)">${esc(e.libelle)} — ${quoi}</div>
          <div style="font-size:12px;color:var(--muted)">Motif du site : ${esc(e.motif || '—')}${e.depot_nom ? ' · parti de ' + esc(e.depot_nom) : ''}</div>
        </div>
        <div>${etat}</div>
      </div>`;
  }).join('');
  document.getElementById('detail-ecarts-action').style.display = aTraiter ? '' : 'none';
  document.getElementById('detail-ecarts-notes').value = '';
  document.getElementById('detail-ecarts-alert').innerHTML = '';
  box.style.display = '';
}
async function traiterEcarts() {
  const decisions = {};
  document.querySelectorAll('.ecart-decision').forEach(s => { if (s.value) decisions[s.dataset.id] = s.value; });
  const alerte = document.getElementById('detail-ecarts-alert');
  if (!Object.keys(decisions).length) { alerte.innerHTML = '<div class="alert alert-danger">Choisissez une décision pour au moins un manque.</div>'; return; }
  const btn = document.getElementById('btnTraiterEcarts');
  btn.disabled = true;
  const d = await ap({action:'traiter_ecarts', cmd_id: currentDetailId, decisions: JSON.stringify(decisions),
                      notes: document.getElementById('detail-ecarts-notes').value});
  btn.disabled = false;
  if (!d.success) { alerte.innerHTML = '<div class="alert alert-danger"></div>'; alerte.firstChild.textContent = d.message; return; }
  toast(d.message, 'success');
  setTimeout(() => location.reload(), 900);
}

// Fermer modal détail en cliquant fond
document.getElementById('modalDetail').addEventListener('click', function(e) {
  if (e.target === this) fermer('Detail');
});
function validerDepuisDetail() {
  fermer('Detail');
  ouvrirValidation(currentDetailId, currentDetailNumero);
}
function rejeterDepuisDetail() {
  fermer('Detail');
  ouvrirRejet(currentDetailId, currentDetailNumero);
}
function corrigerDepuisDetail() {
  fermer('Detail');
  ouvrirCorrection(currentDetailId, currentDetailNumero);
}
// ── Filtres sans rechargement de page (memes id que la page normale, cf.
// pages/operations/bobines.php et pages/equipements.php pour le meme pattern).
let cmdEnVol = null;
function cmdCharger(url){
  if(!window.fetch || !window.DOMParser){ location.href = url; return; }
  if(cmdEnVol) try{ cmdEnVol.abort(); }catch(e){}
  const ctrl = window.AbortController ? new AbortController() : null;
  cmdEnVol = ctrl;
  fetch(url, {credentials:'same-origin', signal: ctrl?ctrl.signal:undefined, headers:{'X-Requested-With':'fetch'}})
    .then(r => { if(!r.ok) throw new Error(r.status); return r.text(); })
    .then(html => {
      if(cmdEnVol !== ctrl) return;
      const doc = new DOMParser().parseFromString(html, 'text/html');
      ['cmdSteps','cmdResultCard'].forEach(id => {
        const neuf = doc.getElementById(id);
        const ancien = document.getElementById(id);
        if(!neuf || !ancien) throw new Error('structure');
        ancien.replaceWith(neuf);
      });
      history.pushState({cmd:1}, '', url);
      cmdEnVol = null;
    })
    .catch(e => {
      if(e && e.name==='AbortError') return;
      cmdEnVol = null;
      location.href = url;
    });
}
function cmdFiltrer(form){
  cmdCharger(location.pathname + '?' + new URLSearchParams(new FormData(form)).toString());
}
window.addEventListener('popstate', function(ev){ if(ev.state && ev.state.cmd) location.reload(); });
function filtrer(s){document.getElementById('selStatut').value=s;cmdFiltrer(document.getElementById('frmFiltres'));}

// ── Correction (coordinateur) des lignes signalées par le superviseur
let currentCorrectionId = null, lignesCorrection = [];
async function ouvrirCorrection(cmdId, numCmd) {
  currentCorrectionId = cmdId;
  document.getElementById('titleCorrection').textContent = `✏️ Corriger — ${numCmd}`;
  document.getElementById('alertCorrection').innerHTML = '';
  const d = await ap({action:'get_lignes', cmd_id: cmdId});
  const toutes = d.data || [];
  lignesCorrection = toutes.filter(l => l.statut_ligne === 'modification_demandee');
  const container = document.getElementById('lignesCorrection');
  if (!lignesCorrection.length) {
    container.innerHTML = '<div style="color:var(--muted);font-size:13px">Aucune ligne à corriger.</div>';
  } else {
    container.innerHTML = lignesCorrection.map((l, i) => `
      <div style="background:#f5f3ff;border:1px solid #ddd6fe;border-radius:10px;padding:13px;margin-bottom:8px">
        <div style="font-size:13.5px;font-weight:700;color:var(--navy)">${escB(l.libelle)}</div>
        <div style="background:#fff;border:1px solid #c4b5fd;border-radius:8px;padding:8px 10px;margin:8px 0">
          <div style="font-size:11px;font-weight:700;color:#5b21b6;text-transform:uppercase;letter-spacing:.03em">Motif du superviseur</div>
          <div style="font-size:13px;color:#3b0764;margin-top:2px;white-space:pre-wrap">${escB(l.motif_modification || 'Aucun motif saisi')}</div>
        </div>
        <div style="font-size:12px;color:var(--muted);margin:8px 0 4px">Actuellement : <strong>${l.quantite} ${escB(l.unite||'')}</strong></div>
        <div style="display:flex;gap:10px;flex-wrap:wrap">
          <div>
            <label style="font-size:12px;font-weight:700;color:var(--navy);display:block;margin-bottom:4px">Nouvelle quantité *</label>
            <input type="number" class="form-control qte-correction" data-idx="${i}" value="${l.quantite}" min="1" step="1"
              style="padding:7px;border-radius:8px;font-size:13px;width:140px">
          </div>
          <div>
            <label style="font-size:12px;font-weight:700;color:var(--navy);display:block;margin-bottom:4px">Unité</label>
            <select class="form-control unite-correction" data-idx="${i}" style="padding:7px;border-radius:8px;font-size:13px;width:150px">
              ${(estRouleau(l.type_article) ? ['BOBINE','UNITE'] : ['UNITE','CARTON','BOBINE','BOITE']).map(u =>
                `<option value="${u}" ${normaliserUnite(l.unite)===u?'selected':''}>${u}${estRouleau(l.type_article)&&u==='UNITE'?(l.type_article==='vignette'?' (vignettes)':' (films)'):''}</option>`).join('')}
            </select>
          </div>
        </div>
      </div>`).join('');
  }
  document.getElementById('modalCorrection').style.display = 'flex';
}
async function confirmerCorrection() {
  if (!lignesCorrection.length) { fermer('Correction'); return; }
  const lignesData = lignesCorrection.map((l, i) => ({
    ligne_id: l.id,
    quantite: parseInt(document.querySelector(`.qte-correction[data-idx="${i}"]`)?.value) || 0,
    unite: document.querySelector(`.unite-correction[data-idx="${i}"]`)?.value || ''
  }));
  const d = await ap({action:'resoumettre_commande', cmd_id: currentCorrectionId, lignes: JSON.stringify(lignesData)});
  if (d.success) { toast(d.message,'success'); fermer('Correction'); setTimeout(()=>location.reload(),800); }
  else afficherAlerte('alertCorrection', d.message, 'danger');
}

// ── Réapprovisionnement d'un dépôt (gestionnaire de stock)
let lignesReappro = [];
// Le dépôt réapprovisionné ne peut pas se fournir lui-même.
function reapproDepotChange(){
  const dep = document.getElementById('rDepot').value, sel = document.getElementById('rSite');
  [...sel.querySelectorAll('option[data-depot]')].forEach(o => { o.disabled = o.value === dep; });
  if (sel.selectedOptions[0]?.disabled) sel.value = '';
  verifierReappro();
}
function ouvrirReappro(){
  lignesReappro = [];
  document.getElementById('rSite').value = '';
  reapproDepotChange();
  document.getElementById('rNote').value = '';
  document.getElementById('rQte').value = 1;
  document.getElementById('alertReappro').innerHTML = '';
  document.getElementById('rType').value = 'article';
  selectRecherche('rArticle', 'Tapez le code ou le nom…');
  onReapproType(); renderReappro();
  document.getElementById('modalReappro').style.display = 'flex';
}
function onReapproType(){
  const type = document.getElementById('rType').value;
  const map  = {article:articlesData, bobine:bobinesData, vignette:vignettesData, pmma:pmmaData, rivet:rivetData};
  document.getElementById('rArticle').innerHTML = '<option value="">— Sélectionner —</option>'
    + (map[type]||[]).map(a => `<option value="${escB(String(a.id||''))}" data-libelle="${escB(a.libelle||a.numero||'—')}" data-unite="${escB(a.unite||'')}">${escB(a.libelle||a.numero||'—')}</option>`).join('');
  document.getElementById('rArticle')._sync?.();   // liste rechargée : la saisie repart à vide
  // Rouleaux : en bobines entières ou en films (vignettes) ; le reste dans l'unité du stock.
  document.getElementById('rUnite').innerHTML = (estRouleau(type) ? ['BOBINE','UNITE'] : ['UNITE','CARTON','BOBINE','BOITE'])
    .map(u => `<option value="${u}">${u}${estRouleau(type) && u==='UNITE' ? (type==='vignette' ? ' (vignettes)' : ' (films)') : ''}</option>`).join('');
}
function onReapproArticle(){
  const opt = document.getElementById('rArticle').selectedOptions[0];
  if (opt && opt.value && !estRouleau(document.getElementById('rType').value))
    document.getElementById('rUnite').value = normaliserUnite(opt.dataset.unite);
}
async function ajouterLigneReappro(){
  const al = document.getElementById('alertReappro'); al.innerHTML = '';
  if (!document.getElementById('rSite').value) { afficherAlerte('alertReappro', 'Choisissez d\'abord qui fournit.', 'danger'); return; }
  const type = document.getElementById('rType').value;
  const opt  = document.getElementById('rArticle').selectedOptions[0];
  if (!opt || !opt.value) { afficherAlerte('alertReappro', 'Sélectionnez un article.', 'danger'); return; }
  const qte = parseInt(document.getElementById('rQte').value) || 0;
  if (qte < 1) { afficherAlerte('alertReappro', 'Quantité : au moins 1.', 'danger'); return; }
  lignesReappro.push({type, article_id: opt.value, libelle: opt.dataset.libelle || opt.text, quantite: qte, unite: document.getElementById('rUnite').value});
  if (!await verifierReappro()) lignesReappro.pop();
  renderReappro();
}
// Contrôle serveur des lignes et disponible chez le site (rappelé au changement de dépôt ou de site).
async function verifierReappro(){
  const site = document.getElementById('rSite').value;
  if (!lignesReappro.length || !site) { lignesReappro.forEach(l => { delete l.dispo; }); renderReappro(); return true; }
  const d = await ap({action:'reappro_dispo', depot_id: document.getElementById('rDepot').value, site_source_id: site,
                      lignes: JSON.stringify(lignesReappro)});
  if (!d.success) { afficherAlerte('alertReappro', d.message, 'danger'); return false; }
  document.getElementById('alertReappro').innerHTML = '';
  (d.data||[]).forEach((x, i) => Object.assign(lignesReappro[i], {dispo: x.dispo, qteSite: x.quantite, uniteSite: x.unite}));
  renderReappro();
  return true;
}
function renderReappro(){
  const tb = document.getElementById('reapproBody');
  if (!lignesReappro.length) { tb.innerHTML = '<tr><td colspan="4" style="text-align:center;padding:18px;color:var(--muted);font-size:13px">Aucun article ajouté</td></tr>'; return; }
  tb.innerHTML = lignesReappro.map((l, i) => {
    const manque = l.dispo !== undefined && l.dispo < l.qteSite;
    const dispo  = l.dispo === undefined ? '—'
      : `<span style="font-weight:700;color:${manque ? '#b91c1c' : '#15803d'}">${l.dispo} ${escB(l.uniteSite)}</span>`
        + (manque ? `<div style="font-size:11.5px;color:#b91c1c">${l.qteSite} ${escB(l.uniteSite)} demandé(s)</div>` : '');
    return `<tr style="background:${i%2?'#f8f9fa':'white'}">
      <td style="padding:9px 13px;font-size:13px;font-weight:600">${escB(l.libelle)}</td>
      <td style="padding:9px 13px;text-align:center;font-weight:800">${l.quantite} <span style="font-size:12px;color:var(--muted)">${escB(l.unite)}</span></td>
      <td style="padding:9px 13px;text-align:center;font-size:13px">${dispo}</td>
      <td style="padding:4px;text-align:center"><button onclick="lignesReappro.splice(${i},1);renderReappro()" aria-label="Retirer la ligne" style="background:#FEE2E2;color:#991B1B;border:none;border-radius:6px;padding:3px 8px;cursor:pointer;font-size:12px">✕</button></td>
    </tr>`;
  }).join('');
}
async function envoyerReappro(btn){
  if (!lignesReappro.length) { afficherAlerte('alertReappro', 'Ajoutez au moins un article.', 'danger'); return; }
  if (!document.getElementById('rSite').value) { afficherAlerte('alertReappro', 'Choisissez qui fournit.', 'danger'); return; }
  btn.disabled = true;
  const d = await ap({action:'reappro_depot', depot_id: document.getElementById('rDepot').value,
                      site_source_id: document.getElementById('rSite').value,
                      note: document.getElementById('rNote').value, lignes: JSON.stringify(lignesReappro)});
  btn.disabled = false;
  if (d.success) { toast(d.message, 'success'); fermer('Reappro'); setTimeout(() => location.reload(), 900); }
  else afficherAlerte('alertReappro', d.message, 'danger');
}
async function annulerReappro(id, num){
  const motif = prompt(`Annuler le réapprovisionnement ${num} ? Rien ne quittera le fournisseur.\n\nMotif (obligatoire) :`);
  if (motif === null) return;
  if (!motif.trim()) { toast('Le motif est obligatoire.', 'danger'); return; }
  const d = await ap({action:'annuler', cmd_id: id, motif: motif.trim()});
  toast(d.message, d.success ? 'success' : 'danger');
  if (d.success) setTimeout(() => location.reload(), 900);
}

// ── Nouvelle commande
function onTypeChange(){
  const type=document.getElementById('aType').value;
  const sel=document.getElementById('aArticle');
  const grpA=document.getElementById('grpArticle'), grpL=document.getElementById('grpLibre');
  if(type==='autre'){grpA.style.display='none';grpL.style.display='block';return;}
  grpA.style.display='block'; grpL.style.display='none';
  sel.innerHTML='<option value="">— Sélectionner —</option>';
  const map = {article:articlesCmdData,bobine:bobinesData,vignette:vignettesData,pmma:pmmaData,rivet:rivetData,equipement_informatique:equipDataInfo,equipement_operationnel:equipDataOp};
  const liste = map[type]||[];
  if (!liste.length && type.startsWith('equipement_')) {
    const fam = famillesEquip[type === 'equipement_informatique' ? 'informatique' : 'operationnel'] || '';
    sel.innerHTML = `<option value="">Aucun article de la famille « ${escB(fam)} »</option>`;
    sel._sync?.();
    return;
  }
  liste.forEach(a=>{
    const lib=a.libelle||a.numero||'—';
    const aff = a.numerote ? `${lib} — équipement numéroté, ${a.stock_global} en stock` : lib;
    sel.innerHTML+=`<option value="${a.id||''}"
      data-type="${a.ligne_type||type}"
      data-libelle="${lib.replace(/"/g,'&quot;')}"
      data-unite="${escB(a.unite||'unité')}"
      data-prix="${a.prix_unitaire||0}"
      data-stock="${a.stock_global||0}"
      data-derniere="${a.derniere||0}"
      data-conso="${a.conso||0}"
      data-stock-site="${a.stock_site||0}">${escB(aff)}</option>`;
  });
  sel._sync?.();   // liste rechargée : la saisie repart à vide
}
// Normalise une unité libre (base de données, souvent minuscule/accentuée)
// vers l'une des 4 valeurs du menu déroulant — UNITE par défaut sinon.
function normaliserUnite(u){
  const n = String(u||'').trim().toUpperCase()
    .replace(/Î/g,'I').replace(/É|È|Ê/g,'E');
  return ['UNITE','CARTON','BOBINE','BOITE'].includes(n) ? n : 'UNITE';
}
function onArticleChange(){
  const opt=document.getElementById('aArticle').options[document.getElementById('aArticle').selectedIndex];
  if(!opt||!opt.value){document.getElementById('infoContexte').style.display='none';return;}
  document.getElementById('aUnite').value=normaliserUnite(opt.dataset.unite);
  if(!voirPrix) {
    const derniere=parseInt(opt.dataset.derniere)||0;
    const stockSite=parseInt(opt.dataset.stockSite)||0;
    const conso=parseInt(opt.dataset.conso)||0;
    const ctx=document.getElementById('infoContexte');
    ctx.style.display='block';
    ctx.innerHTML=`<strong>${escB(opt.dataset.libelle||'')}</strong> &nbsp;|&nbsp;
      Cmd précédente : <strong>${derniere ?? 0}</strong> &nbsp;|&nbsp;
      Stock site actuel : <strong>${stockSite}</strong> &nbsp;|&nbsp;
      Conso hebdo moy. : <strong>${conso}</strong>`;
    if(derniere>0) document.getElementById('aQte').value=derniere;
  }
}
function ajouterLigne(){
  const type=document.getElementById('aType').value;
  const qte=parseInt(document.getElementById('aQte').value)||1;
  const unite=document.getElementById('aUnite').value||'unité';
  let libelle='',articleId=null,prix=0,derniere=0,conso=0,stockSite=0,typeLigne=type;
  if(type==='autre'){
    libelle=document.getElementById('aLibre').value.trim();
    if(!libelle){alert('Désignation obligatoire');return;}
  } else {
    const sel=document.getElementById('aArticle');
    const opt=sel.options[sel.selectedIndex];
    if(!opt||!opt.value){alert('Sélectionner un article');return;}
    articleId=opt.value; libelle=opt.dataset.libelle||opt.text;
    typeLigne=opt.dataset.type||type;   // équipement géré en article : ligne d'article
    prix=parseInt(opt.dataset.prix)||0;
    derniere=parseInt(opt.dataset.derniere)||0;
    conso=parseInt(opt.dataset.conso)||0;
    stockSite=parseInt(opt.dataset.stockSite)||0;
  }
  // Vérifier doublon
  if(lignes.some(l=>l.article_id==articleId&&articleId)){
    if(!confirm(`"${libelle}" est déjà dans la commande. Ajouter quand même ?`))return;
  }
  lignes.push({type:typeLigne,article_id:articleId,libelle,quantite:qte,unite,prix_unitaire:prix,derniere,conso,stockSite});
  renderLignes();
}
function renderLignes(){
  const tbody=document.getElementById('lignesBody');
  const cols=voirPrix?8:6;
  if(!lignes.length){
    tbody.innerHTML=`<tr><td colspan="${cols}" style="text-align:center;padding:20px;color:var(--muted);font-size:13px">Aucun article ajouté</td></tr>`;
    if(voirPrix) document.getElementById('totalHT').textContent='TOTAL HT : 0 FCFA';
    return;
  }
  let total=0;
  tbody.innerHTML=lignes.map((l,i)=>{
    const lt=l.quantite*(l.prix_unitaire||0); total+=lt;
    return `<tr style="background:${i%2?'#f8f9fa':'white'}">
      <td style="padding:9px 13px;font-size:13px;font-weight:600">${escB(l.libelle)}</td>
      <td style="padding:9px 13px;text-align:center"><span class="hist-chip">${l.derniere ?? 0}</span></td>
      <td style="padding:9px 13px;text-align:center"><span class="hist-chip">${l.stockSite ?? 0}</span></td>
      <td style="padding:9px 13px;text-align:center"><span class="hist-chip">${l.conso ?? 0}/sem</span></td>
      <td style="padding:9px 13px;text-align:center;font-weight:800;font-size:15px;color:var(--primary-d)">${l.quantite} <span style="font-size:12px;color:var(--muted)">${escB(l.unite)}</span></td>
      ${voirPrix?`<td style="padding:9px 13px;text-align:right;font-size:12px">${(l.prix_unitaire||0).toLocaleString()} FCFA</td>
        <td style="padding:9px 13px;text-align:right;font-weight:700;font-size:12px">${lt.toLocaleString()} FCFA</td>`:''}
      <td style="padding:4px;text-align:center"><button onclick="suppLigne(${i})" style="background:#FEE2E2;color:#991B1B;border:none;border-radius:6px;padding:3px 8px;cursor:pointer;font-size:12px">✕</button></td>
    </tr>`;
  }).join('');
  if(voirPrix) document.getElementById('totalHT').textContent=`TOTAL HT : ${total.toLocaleString()} FCFA`;
}
function suppLigne(i){lignes.splice(i,1);renderLignes();}
function ouvrirNouvelle(){
  selectRecherche('aArticle', 'Tapez le code ou le nom…');
  lignes=[];renderLignes();
  document.getElementById('cmdNotes').value='';
  document.getElementById('alertNouvelle').innerHTML='';
  document.getElementById('infoContexte').style.display='none';
  document.getElementById('modalNouvelle').style.display='flex';
}
async function envoyerCommande(){
  if(!lignes.length){document.getElementById('alertNouvelle').innerHTML='<div class="alert alert-danger">Ajoutez au moins un article.</div>';return;}
  const siteId=document.getElementById('cmdSite')?.value||String(siteForce);
  if(!siteId||siteId==='0'){document.getElementById('alertNouvelle').innerHTML='<div class="alert alert-danger">Sélectionnez un site.</div>';return;}
  const d=await ap({action:'creer_commande',lignes:JSON.stringify(lignes),notes:document.getElementById('cmdNotes').value,site_id:siteId});
  if(d.success){toast(d.message,'success');fermer('Nouvelle');setTimeout(()=>location.reload(),800);}
  else afficherAlerte('alertNouvelle', d.message, 'danger');
}

// ── Validation superviseur
async function ouvrirValidation(cmdId,numCmd){
  currentCmdId=cmdId;
  document.getElementById('titleValidation').textContent=`✅ Traiter les lignes — ${numCmd}`;
  document.getElementById('alertValidation').innerHTML='';
  const d=await ap({action:'get_lignes',cmd_id:cmdId});
  lignesCmd=d.data||[];
  const container=document.getElementById('lignesValidation');
  container.innerHTML=lignesCmd.map((l,i)=>`
    <div style="background:#f8f9fa;border-radius:10px;padding:13px;margin-bottom:8px">
      <div style="display:grid;grid-template-columns:1fr 130px 1fr;gap:12px;align-items:start">
        <div>
          <div style="font-size:13.5px;font-weight:700;color:var(--navy)">${escB(l.libelle)}</div>
          <div style="font-size:12px;color:var(--muted)">${escB(l.type_article||'article')} · Qté : <strong>${l.quantite} ${escB(l.unite||'')}</strong></div>
        </div>
        <div>
          <label style="font-size:12px;font-weight:700;color:var(--navy);display:block;margin-bottom:4px">Décision</label>
          <select class="form-control statut-ligne" data-idx="${i}" onchange="checkMotifRejet(${i})"
            style="padding:7px;border-radius:8px;font-size:13px">
            <option value="valide">✅ Valider</option>
            <option value="rejete">❌ Rejeter</option>
            <option value="modification_demandee">✏️ Demander une modification</option>
          </select>
        </div>
        <div id="motifLigne${i}" style="display:none">
          <label id="motifLbl${i}" style="font-size:12px;font-weight:700;color:var(--danger-d);display:block;margin-bottom:4px">Motif rejet *</label>
          <input type="text" class="form-control motif-ligne" data-idx="${i}"
            placeholder="Raison du rejet…" style="padding:7px;border-radius:8px;font-size:12px;border-color:var(--danger)">
        </div>
      </div>
    </div>`).join('');
  document.getElementById('modalValidation').style.display='flex';
}
function checkMotifRejet(i){
  const sel=document.querySelector(`.statut-ligne[data-idx="${i}"]`);
  const box=document.getElementById(`motifLigne${i}`);
  const lbl=document.getElementById(`motifLbl${i}`);
  const input=document.querySelector(`.motif-ligne[data-idx="${i}"]`);
  if(sel.value==='rejete'){
    box.style.display='block'; lbl.textContent='Motif rejet *'; lbl.style.color='var(--danger-d)';
    input.placeholder='Raison du rejet…'; input.style.borderColor='var(--danger)';
  } else if(sel.value==='modification_demandee'){
    box.style.display='block'; lbl.textContent='Précisez la correction souhaitée *'; lbl.style.color='#5b21b6';
    input.placeholder='Ex : quantité trop élevée, ramener à 3 unités…'; input.style.borderColor='#ddd6fe';
  } else {
    box.style.display='none';
  }
}
async function confirmerValidation(){
  const lignesData=lignesCmd.map((l,i)=>{
    const sl=document.querySelector(`.statut-ligne[data-idx="${i}"]`)?.value||'valide';
    const motif=document.querySelector(`.motif-ligne[data-idx="${i}"]`)?.value.trim()||'';
    return{ligne_id:l.id,libelle:l.libelle,statut_ligne:sl,motif_rejet:motif};
  });
  const d=await ap({action:'valider_commande',cmd_id:currentCmdId,lignes:JSON.stringify(lignesData)});
  if(d.success){toast(d.message,'success');fermer('Validation');setTimeout(()=>location.reload(),800);}
  else afficherAlerte('alertValidation', d.message, 'danger');
}

// ── Rejet global
function ouvrirRejet(cmdId,numCmd){
  currentRejetId=cmdId;
  document.getElementById('titleRejet').textContent=`❌ Rejeter — ${numCmd}`;
  document.getElementById('motifRejet').value='';
  document.getElementById('alertRejet').innerHTML='';
  document.getElementById('modalRejet').style.display='flex';
}
async function confirmerRejet(){
  const motif=document.getElementById('motifRejet').value.trim();
  if(!motif){document.getElementById('alertRejet').innerHTML='<div class="alert alert-danger">Motif obligatoire.</div>';return;}
  const d=await ap({action:'rejeter_commande',cmd_id:currentRejetId,motif});
  if(d.success){toast(d.message,'success');fermer('Rejet');setTimeout(()=>location.reload(),800);}
  else afficherAlerte('alertRejet', d.message, 'danger');
}

// ── Livraison gestionnaire
// ── GSB : choix des bobines des lignes « bobine » (includes/commande_bobines.php)
function escB(t){return String(t??'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');}
async function ouvrirBobines(cmdId, numCmd, lecture){
  document.getElementById('titleBobines').textContent = `🎞️ Bobines — ${numCmd}`;
  document.getElementById('btnValiderBobines').style.display = lecture ? 'none' : '';
  document.getElementById('introBobines').style.display = lecture ? 'none' : '';
  const peutRefaire = lecture && isGestionnaire;
  document.getElementById('refaireBobines').style.display = peutRefaire ? '' : 'none';
  document.getElementById('motifRefaire').value = '';
  scanStop();
  document.getElementById('scanBobines').hidden = !!lecture;
  document.getElementById('scanRetour').innerHTML = '';
  currentBobinesCmd = cmdId;
  const box = document.getElementById('lignesBobines');
  box.innerHTML = '<div style="color:var(--muted);font-size:13px">Chargement…</div>';
  document.getElementById('modalBobines').style.display = 'flex';
  document.getElementById('alertBobines').innerHTML = '';
  const d = await ap({action:'get_lignes', cmd_id:cmdId});
  const lignes = (d.data||[]).filter(l => estRouleau(l.type_article) && l.statut_ligne==='valide');
  let html = '';
  for (const l of lignes) {
    const r = await ap({action:'get_bobines_ligne', ligne_id:l.id});
    if (!r.success) { html += `<div class="alert alert-danger">${escB(r.message)}</div>`; continue; }
    const choisies = r.data.choisies||[], dispo = r.data.dispo||[];
    const items = [...choisies.map(b => ({...b, ch:true})), ...dispo.map(b => ({...b, ch:false}))];
    const lg = r.data.ligne;
    const mot = lg.mot||'films', rouleaux = mot==='vignettes' ? 'rouleau(x)' : 'bobine(s)';
    const demande = lg.en_bobines ? `${lg.quantite} ${rouleaux}, soit ${lg.films} ${mot}` : `${lg.films} ${mot}`;
    if (lecture) {
      const somme = choisies.reduce((t, b) => t + (parseInt(b.stock_systeme)||0), 0);
      html += `<div style="background:#f8f9fa;border-radius:10px;padding:13px;margin-bottom:10px">
        <div style="display:flex;justify-content:space-between;gap:10px;align-items:flex-start">
          <div style="font-size:13.5px;font-weight:700;color:var(--navy)">${escB(l.libelle)}</div>
          ${peutRefaire ? `<label style="font-size:12px;color:#9A3412;white-space:nowrap;cursor:pointer"><input type="checkbox" class="chk-refaire" value="${l.id}"> À refaire</label>` : ''}
        </div>
        <div style="font-size:12px;color:var(--muted);margin-bottom:8px">Demandé : <strong>${demande}</strong> · type ${escB(lg.type||'?')}</div>
        <div style="display:grid;gap:4px">${choisies.map(b => `
          <div style="display:flex;gap:8px;align-items:center;font-size:13px;padding:5px 8px;background:white;border-radius:6px">
            <span style="font-family:monospace;font-weight:700">${escB(b.numero)}</span>
            <span style="color:#334155">${b.stock_systeme} ${mot}</span>
          </div>`).join('')}</div>
        <div style="font-size:12.5px;margin-top:8px;color:var(--success-d)">✅ ${choisies.length} ${rouleaux} · <strong>${somme}</strong> / ${lg.films} ${mot} — sélection validée</div>
      </div>`;
      continue;
    }
    html += `<div style="background:#f8f9fa;border-radius:10px;padding:13px;margin-bottom:10px" data-ligne="${l.id}" data-type="${escB(lg.type||'')}" data-libelle="${escB(l.libelle||'')}" data-cible="${lg.films}" data-fb="${lg.films_bobine}" data-mm="${lg.manque_max}" data-mot="${mot}" data-inter="${lg.inter_site?1:0}" data-depot="${lg.depot_id||''}" data-depot-nom="${escB(lg.depot_nom||'')}">
      ${lg.inter_site ? `<div style="font-size:12px;color:#5B21B6;margin-bottom:6px">Bobines de <strong>${escB(lg.source_nom||'')}</strong> (en stock ou entamées, hors points pas encore validés). Vous pouvez céder moins que demandé, ou tout ce qu'il faut pour couvrir la demande, sans rouleau inutile. Les quantités sont les films restants.</div>`
        : `<div style="font-size:12px;color:#075985;margin-bottom:6px">Bobines en stock à <strong>${escB(lg.depot_nom||'')}</strong></div>`}
      <div style="font-size:13.5px;font-weight:700;color:var(--navy)">${escB(l.libelle)}</div>
      <div style="font-size:12px;color:var(--muted);margin-bottom:8px">Demandé : <strong>${demande}</strong> · type ${escB(lg.type||'?')}</div>
      ${lg.motif_refaire ? `<div style="background:#FFF7ED;border:1px solid #FED7AA;border-radius:8px;padding:8px 10px;margin-bottom:8px">
        <div style="font-size:11px;font-weight:700;color:#9A3412;text-transform:uppercase;letter-spacing:.03em">À refaire, motif du gestionnaire</div>
        <div style="font-size:13px;color:#7C2D12;margin-top:2px;white-space:pre-wrap">${escB(lg.motif_refaire)}</div>
      </div>` : ''}
      ${items.length ? `<input type="search" class="form-control" placeholder="Rechercher un numéro de bobine…" aria-label="Rechercher une bobine"
          oninput="filtrerBobines(this)" style="padding:7px 10px;border-radius:8px;font-size:13px;margin-bottom:6px">
        <div style="max-height:220px;overflow-y:auto;display:grid;gap:4px">${items.map(b => `
        <label class="bob-item" data-num="${escB(String(b.numero).toLowerCase())}" style="display:flex;gap:8px;align-items:center;font-size:13px;padding:5px 8px;background:white;border-radius:6px;cursor:pointer">
          <input type="checkbox" value="${b.id}" data-qs="${b.stock_systeme}" data-qi="${b.qte_initiale}" ${b.ch?'checked':''} onchange="compterBobines(this)">
          <span style="font-family:monospace;font-weight:700">${escB(b.numero)}</span>
          <span style="color:#334155">${b.stock_systeme} ${mot}</span>
          ${b.qte_initiale < lg.films_bobine ? `<span style="color:var(--muted);font-size:12px">(initiale ${b.qte_initiale})</span>` : ''}
        </label>`).join('')}</div>
        <div class="bob-vide" style="display:none;font-size:12.5px;color:var(--muted);padding:6px 2px">Aucune bobine ne correspond.</div>`
        : `<div style="font-size:13px;color:var(--danger-d)">${lg.inter_site ? 'Aucune bobine de ce type disponible sur ce site.'
            : (lg.hors_depot ? `Cette ligne part de ${escB(lg.depot_nom||'')} : ses bobines y sont choisies par le GSB ou le gestionnaire de stock.`
            : `Aucune bobine de ce type en stock à ${escB(lg.depot_nom||'')}.`)}</div>`}
      <div class="somme-bob" style="font-size:12.5px;margin-top:8px"></div>
      <div class="msg-bob" style="font-size:12.5px;margin-top:6px"></div>
    </div>`;
  }
  box.innerHTML = html || '<div style="color:var(--muted);font-size:13px">Aucune ligne bobine validée dans cette commande.</div>';
  // Inter-site : l'encadré sur l'entrepôt ne s'applique pas (règle rappelée sous chaque ligne).
  if (box.querySelector('[data-inter="1"]')) document.getElementById('introBobines').style.display = 'none';
  if (lecture) return;
  box.querySelectorAll('[data-ligne]').forEach(bloc => compterBobines(bloc.querySelector('input[type=checkbox]') || bloc));
  if (!box.querySelector('.bob-item')) document.getElementById('scanBobines').hidden = true;
  else if (matchMedia('(pointer:fine)').matches) document.getElementById('scanSaisie').focus();
}
// Filtre par numéro ; une bobine cochée reste visible pour garder la somme lisible.
function filtrerBobines(input){
  const bloc = input.closest('[data-ligne]');
  const q = input.value.trim().toLowerCase();
  let vus = 0;
  bloc.querySelectorAll('.bob-item').forEach(it => {
    const v = !q || it.dataset.num.includes(q) || it.querySelector('input').checked;
    it.style.display = v ? '' : 'none';
    if (v) vus++;
  });
  bloc.querySelector('.bob-vide').style.display = vus ? 'none' : '';
}
// Somme des quantités système cochées, comparée aux films demandés (même règle
// que cmdbob_controle côté serveur : manque d'origine 497-499 toléré).
function compterBobines(el){
  const bloc = el.closest('[data-ligne]');
  const cible = parseInt(bloc.dataset.cible)||0, fb = parseInt(bloc.dataset.fb)||500, mm = parseInt(bloc.dataset.mm)||0;
  let somme = 0, tolere = 0, n = 0;
  bloc.querySelectorAll('input[type=checkbox]:checked').forEach(c => {
    n++; somme += parseInt(c.dataset.qs)||0;
    tolere += Math.min(mm, Math.max(0, fb - (parseInt(c.dataset.qi)||fb)));
  });
  const inter = bloc.dataset.inter === '1';
  // Inter-site : moins que demandé, ou tout ce qu'il faut pour couvrir la
  // demande, mais pas un rouleau inutile (même règle que cmdbob_controle).
  const qs = [...bloc.querySelectorAll('input[type=checkbox]:checked')].map(c => parseInt(c.dataset.qs)||0);
  const inutile = inter && n > 1 && somme - Math.min(...qs) >= cible;
  const ok = inter ? (n > 0 && !inutile) : (n > 0 && somme <= cible && somme >= cible - tolere);
  const ecart = inutile ? ' · un rouleau de trop' : (somme > cible ? ` · ${somme-cible} de plus que demandé` : (n && somme < cible ? ` · il manque ${cible-somme}` : ''));
  const box = bloc.querySelector('.somme-bob');
  box.style.color = ok ? 'var(--success-d)' : (n ? 'var(--danger-d)' : 'var(--muted)');
  const mot = bloc.dataset.mot||'films';
  box.innerHTML = `${n} ${mot==='vignettes'?'rouleau(x)':'bobine(s)'} · <strong>${somme}</strong> / ${cible} ${mot}${ecart}${ok?' ✓':''}`;
  return ok;
}
// ══ Scan des bobines (QR code) ════════════════════════════════════════
// Le QR porte « PIMM_CP;Format;NUMÉRO;Réf.;Série;Date;Films ». Le numéro
// (3e champ) coche la bobine dans la liste de la bonne ligne ; un numéro
// saisi à la main marche aussi. Rien n'est enregistré avant « Valider la
// sélection » : le serveur refait tous les contrôles.
let scanFlux = null, scanBoucle = null, scanDernier = {v: '', t: 0}, scanBuf = '', scanBufT = 0;

// « Ã© » au lieu de « é » : texte UTF-8 relu en Latin-1 par le lecteur.
function scanReparer(s){ try { if (/Ã.|Â./.test(s)) return decodeURIComponent(escape(s)); } catch(e){} return s; }
// Douchette réglée en clavier QWERTY sur un poste AZERTY : « H001761-39 »
// arrive en « Hàà&è&)"ç ». On retraduit la frappe.
const SCAN_AZERTY = {'&':'1','é':'2','"':'3',"'":'4','(':'5','-':'6','è':'7','_':'8','ç':'9','à':'0',')':'-',
  'a':'q','q':'a','z':'w','w':'z','A':'Q','Q':'A','Z':'W','W':'Z','m':';','M':':',',':'m','?':'M',';':',','.':'<',':':'.','/':'>','!':'/','§':'?','°':'_',
  '1':'!','2':'@','3':'#','4':'$','5':'%','6':'^','7':'&','8':'*','9':'(','0':')'};
function scanAzerty(s){ return [...s].map(c => SCAN_AZERTY[c] ?? c).join(''); }
// Texte d'un QR lu par jsQR : jsQR ne décode que l'UTF-8 et rend un texte
// vide pour une étiquette en Latin-1 (« é » sur un octet). On repart des
// octets bruts : UTF-8 s'il est valide, sinon Windows-1252 / Latin-1.
function scanTexteQR(r){
  const o = r.binaryData && r.binaryData.length ? Uint8Array.from(r.binaryData) : null;
  if (!o) return r.data || null;
  try { return new TextDecoder('utf-8', {fatal: true}).decode(o); }
  catch(e) { try { return new TextDecoder('windows-1252').decode(o); } catch(e2) { return r.data || null; } }
}
function scanLire(s){
  const f = s.split(';').map(x => x.trim());
  if (f.length >= 3) return {numero: f[2], format: f[1] || '', serie: f[4] || '', films: parseInt(f[6]) || null, qr: true};
  return {numero: s.trim(), qr: false};
}
function scanTrouver(numero){
  const n = numero.toLowerCase();
  return [...document.querySelectorAll('#lignesBobines .bob-item')].filter(it => it.dataset.num === n);
}
function scanSon(ok){
  try {
    const ctx = scanSon.ctx || (scanSon.ctx = new (window.AudioContext || window.webkitAudioContext)());
    const o = ctx.createOscillator(), g = ctx.createGain();
    o.frequency.value = ok ? 1320 : 330; o.type = 'sine';
    g.gain.setValueAtTime(.12, ctx.currentTime); g.gain.exponentialRampToValueAtTime(.001, ctx.currentTime + (ok ? .12 : .3));
    o.connect(g).connect(ctx.destination); o.start(); o.stop(ctx.currentTime + (ok ? .12 : .3));
  } catch(e){}
  if (navigator.vibrate) navigator.vibrate(ok ? 60 : [80, 60, 80]);
}
function scanMessage(type, html){
  const box = document.getElementById('scanRetour');
  box.querySelectorAll('.scan-msg').forEach(m => m.classList.add('ancien'));
  const ic = {ok:'ph-check-circle', info:'ph-info', alerte:'ph-warning', erreur:'ph-x-circle'}[type];
  box.insertAdjacentHTML('afterbegin', `<div class="scan-msg ${type}"><i class="ph ${ic}" aria-hidden="true"></i><div>${html}</div></div>`);
  [...box.children].slice(3).forEach(m => m.remove());
  scanSon(type === 'ok' || type === 'info');
}
async function scanTraiter(brut){
  let s = scanReparer(String(brut || '').replace(/[\r\n\t]+/g, '').trim());
  if (!s) return;
  let lu = scanLire(s), items = scanTrouver(lu.numero);
  if (!items.length) {                       // douchette QWERTY sur poste AZERTY ?
    const alt = scanLire(scanAzerty(s));
    const altItems = scanTrouver(alt.numero);
    if (altItems.length || (!lu.qr && alt.qr)) { lu = alt; items = altItems; }
  }
  const num = escB(lu.numero);
  if (!lu.numero) { scanMessage('erreur', 'Code illisible : rescannez l\'étiquette.'); return; }
  // Déjà cochée ? Sinon, la première ligne où elle est proposée et pas encore complète.
  const cochee = items.find(it => it.querySelector('input').checked);
  if (cochee) { scanMessage('info', `<strong>${num}</strong> est déjà dans la sélection.`); cochee.scrollIntoView({block:'nearest'}); return; }
  const cible = items.find(it => !compterBobines(it)) || items[0];
  if (cible) {
    const c = cible.querySelector('input');
    c.checked = true; compterBobines(c);
    const recherche = cible.closest('[data-ligne]').querySelector('input[type=search]');
    if (recherche) filtrerBobines(recherche);
    cible.classList.remove('scan-ok'); void cible.offsetWidth; cible.classList.add('scan-ok');
    cible.scrollIntoView({block:'nearest', behavior:'smooth'});
    const ecart = lu.films && parseInt(c.dataset.qs) !== lu.films
      ? ` L'étiquette indique ${lu.films} films, l'ERP ${c.dataset.qs} (bobine entamée ou inventaire à vérifier).` : '';
    scanMessage(ecart ? 'alerte' : 'ok', `<strong>${num}</strong> ajoutée à la sélection (${escB(cible.closest('[data-ligne]').dataset.libelle || '')}).${ecart}`);
    return;
  }
  // Pas proposée : le serveur dit pourquoi.
  const r = await ap({action:'scan_bobine', numero: lu.numero}).catch(() => ({success:false, message:'Vérification impossible : connexion perdue.'}));
  if (!r.success) { scanMessage('erreur', escB(r.message)); return; }
  const b = r.data, blocs = [...document.querySelectorAll('#lignesBobines [data-ligne]')], types = blocs.map(x => x.dataset.type);
  const inter = !!document.querySelector('#lignesBobines [data-inter="1"]');
  let pourquoi;
  if (b.reservee_pour)                         pourquoi = `déjà réservée pour la commande ${escB(b.reservee_pour)}`;
  else if (!types.includes(b.type_code))       pourquoi = `format ${escB(b.type_code)}, alors que cette commande demande ${escB([...new Set(types)].join(', ') || '?')}`;
  else if (!inter && !blocs.some(x => x.dataset.type === b.type_code && x.dataset.depot === String(b.depot_id)))
    pourquoi = `elle est à ${escB(b.lieu)}, alors que cette commande la prend à ${escB([...new Set(blocs.filter(x => x.dataset.type === b.type_code).map(x => x.dataset.depotNom))].join(', ') || '?')}`;
  else if (b.statut !== 'en_stock' && !inter)  pourquoi = `statut « ${escB(b.statut)} » : seules les bobines en stock sont proposées`;
  else                                          pourquoi = `elle n'est pas disponible pour cette commande (${escB(b.lieu)}, ${escB(b.statut)})`;
  scanMessage('erreur', `<strong>${escB(b.numero)}</strong> n'est pas proposée : ${pourquoi}.`);
}
// Douchette sans le curseur dans le champ : une rafale de touches très
// rapprochées terminée par Entrée est un scan, pas une frappe.
document.addEventListener('keydown', e => {
  const m = document.getElementById('modalBobines');
  const bar = document.getElementById('scanBobines');
  if (!m || m.style.display !== 'flex' || !bar || bar.hidden) return;
  const t = e.target;
  if (t && (t.id === 'scanSaisie' || ['TEXTAREA','SELECT'].includes(t.tagName) || (t.tagName === 'INPUT' && !['checkbox','radio','button'].includes(t.type)))) {
    // Code tapé dans la recherche d'une ligne : traité comme un scan.
    if (e.key === 'Enter' && t.type === 'search' && t.value.trim()) { e.preventDefault(); const v = t.value; t.value = ''; filtrerBobines(t); scanTraiter(v); }
    return;
  }
  const now = performance.now();
  const enRafale = scanBuf.length > 0 && now - scanBufT <= 60;
  if (e.key === 'Enter') { if (scanBuf.length >= 6) { e.preventDefault(); scanTraiter(scanBuf); } scanBuf = ''; return; }
  if (e.key.length !== 1) return;
  if (!enRafale) scanBuf = '';
  scanBuf += e.key; scanBufT = now;
  // En pleine rafale, la frappe vient de la douchette : elle ne doit pas
  // agir sur la case ou le bouton qui a le focus (l'espace d'« Format Auto »
  // cochait la case, ou allumait la caméra).
  if (enRafale) e.preventDefault();
});
document.addEventListener('keyup', e => {
  if (e.key === ' ' && scanBuf.length > 1 && performance.now() - scanBufT <= 120) e.preventDefault();
});
// Poste à souris : après un clic dans la fenêtre des bobines (case, bouton),
// le curseur revient dans le champ de scan. La douchette n'écrit ainsi jamais
// sur une case, même le premier caractère d'un code (préfixe « espace »).
document.addEventListener('click', e => {
  const m = document.getElementById('modalBobines'), champ = document.getElementById('scanSaisie'), bar = document.getElementById('scanBobines');
  if (!m || !champ || !bar || bar.hidden || m.style.display !== 'flex' || !m.contains(e.target)) return;
  if (!matchMedia('(pointer:fine)').matches || e.target.closest('input[type=search], input[type=text], textarea, select')) return;
  setTimeout(() => champ.focus({preventScroll: true}), 0);
});
// Appareil photo : lecteur intégré du navigateur (Android, Chrome) ou, à
// défaut (iPhone), bibliothèque jsQR chargée à la première utilisation.
function scanJsQR(){
  if (window.jsQR) return Promise.resolve(window.jsQR);
  return new Promise((ok, ko) => {
    const s = document.createElement('script');
    s.src = 'https://cdn.jsdelivr.net/npm/jsqr@1.4.0/dist/jsQR.js';
    // Empreinte du fichier publié (version figée) : un fichier modifié est refusé.
    s.integrity = 'sha384-b5Ya4Bq3qCyz39m2ISh+4DxjAIljdeFwK/BsXLuj9gugaNwAcj/ia15fxNZL9Nlx'; s.crossOrigin = 'anonymous';
    s.onload = () => ok(window.jsQR); s.onerror = () => ko(new Error('jsQR'));
    document.head.appendChild(s);
  });
}
async function scanCamera(){
  if (scanFlux) { scanStop(); return; }
  const cam = document.getElementById('scanCam'), msg = document.getElementById('scanCamMsg'), video = document.getElementById('scanVideo');
  if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) { scanMessage('erreur', "Cet appareil ou ce navigateur ne donne pas accès à l'appareil photo. Utilisez la douchette ou saisissez le numéro."); return; }
  cam.hidden = false; msg.textContent = "Ouverture de l'appareil photo…";
  try {
    scanFlux = await navigator.mediaDevices.getUserMedia({video: {facingMode: {ideal: 'environment'}, width: {ideal: 1920}, height: {ideal: 1080}}, audio: false});
  } catch(e) {
    cam.hidden = true; scanFlux = null;
    scanMessage('erreur', e && e.name === 'NotAllowedError'
      ? "Accès à l'appareil photo refusé : autorisez-le dans les réglages du navigateur pour ce site, puis réessayez."
      : "Appareil photo indisponible sur cet appareil.");
    return;
  }
  document.getElementById('scanCamBtn').innerHTML = '<i class="ph ph-camera-slash" aria-hidden="true"></i> <span>Arrêter</span>';
  video.srcObject = scanFlux; await video.play().catch(() => {});
  msg.textContent = 'Placez le QR code de la bobine dans le cadre.';
  let lire;
  if ('BarcodeDetector' in window && (await BarcodeDetector.getSupportedFormats().catch(() => [])).includes('qr_code')) {
    const det = new BarcodeDetector({formats: ['qr_code']});
    lire = async () => { const r = await det.detect(video); return r[0] ? r[0].rawValue : null; };
  } else {
    let jsqr;
    try { jsqr = await scanJsQR(); } catch(e) { scanStop(); scanMessage('erreur', 'Lecteur de QR code indisponible (pas de connexion ?). Utilisez la douchette ou saisissez le numéro.'); return; }
    const cv = document.createElement('canvas'), cx = cv.getContext('2d', {willReadFrequently: true});
    let tour = 0;
    // Une lecture sur deux : la zone du cadre de visée en pleine résolution
    // (plus de pixels par module : étiquette petite, webcam modeste) ;
    // l'autre : l'image entière, réduite.
    lire = async () => {
      const w = video.videoWidth, h = video.videoHeight; if (!w) return null;
      const zone = (tour++ % 2) === 0;
      const sx = zone ? Math.round(w * .15) : 0, sy = zone ? Math.round(h * .08) : 0;
      const sw = zone ? Math.round(w * .7) : w, sh = zone ? Math.round(h * .84) : h;
      const k = Math.min(1, (zone ? 1100 : 800) / Math.max(sw, sh));
      cv.width = Math.round(sw * k); cv.height = Math.round(sh * k);
      cx.drawImage(video, sx, sy, sw, sh, 0, 0, cv.width, cv.height);
      const r = jsqr(cx.getImageData(0, 0, cv.width, cv.height).data, cv.width, cv.height, {inversionAttempts: 'attemptBoth'});
      return r ? scanTexteQR(r) : null;
    };
  }
  let occupe = false, depuis = performance.now();
  scanBoucle = setInterval(async () => {
    if (occupe || !scanFlux) return; occupe = true;
    try {
      const v = await lire();
      // Rien de lu depuis un moment : conseil de cadrage.
      if (v) depuis = performance.now();
      else if (performance.now() - depuis > 5000) msg.textContent = "Rapprochez l'étiquette : le QR doit remplir le cadre, sans reflet.";
      // Le même code reste devant l'objectif : une seule lecture toutes les 2,5 s.
      if (v && (v !== scanDernier.v || performance.now() - scanDernier.t > 2500)) {
        scanDernier = {v, t: performance.now()};
        msg.textContent = 'QR lu. Placez le suivant dans le cadre.';
        await scanTraiter(v);
      }
    } catch(e){}
    occupe = false;
  }, 220);
}
function scanStop(){
  if (scanBoucle) { clearInterval(scanBoucle); scanBoucle = null; }
  if (scanFlux) { scanFlux.getTracks().forEach(t => t.stop()); scanFlux = null; }
  const cam = document.getElementById('scanCam'); if (cam) cam.hidden = true;
  const v = document.getElementById('scanVideo'); if (v) v.srcObject = null;
  const b = document.getElementById('scanCamBtn'); if (b) b.innerHTML = '<i class="ph ph-camera" aria-hidden="true"></i> <span>Appareil photo</span>';
}
function fermerBobines(recharger){ scanStop(); fermer('Bobines'); if (recharger) location.reload(); }
document.addEventListener('visibilitychange', () => { if (document.hidden) scanStop(); });

let currentBobinesCmd = null;
async function refaireBobines(btn){
  const ids = [...document.querySelectorAll('#lignesBobines .chk-refaire:checked')].map(c => parseInt(c.value));
  const motif = document.getElementById('motifRefaire').value.trim();
  const alerte = document.getElementById('alertBobines');
  if (!ids.length) { alerte.innerHTML = '<div class="alert alert-danger">Cochez au moins une ligne à refaire.</div>'; return; }
  if (!motif)      { alerte.innerHTML = '<div class="alert alert-danger">Le motif est obligatoire.</div>'; return; }
  btn.disabled = true;
  const d = await ap({action:'refaire_bobines', cmd_id:currentBobinesCmd, ligne_ids:JSON.stringify(ids), motif});
  btn.disabled = false;
  if (!d.success) { alerte.innerHTML = `<div class="alert alert-danger">${escB(d.message)}</div>`; return; }
  toast(d.message, 'success');
  fermer('Bobines');
  setTimeout(() => location.reload(), 800);
}
// Un seul bouton pour toute la commande : chaque ligne doit tomber juste avant
// d'enregistrer ; le serveur revérifie ligne par ligne (cmdbob_controle).
async function validerBobines(btn){
  const blocs = [...document.querySelectorAll('#lignesBobines [data-ligne]')];
  const alerte = document.getElementById('alertBobines');
  alerte.innerHTML = '';
  if (!blocs.length) return;
  let erreurs = 0;
  blocs.forEach(bloc => {
    const msg = bloc.querySelector('.msg-bob');
    const ok = bloc.querySelector('input[type=checkbox]') && compterBobines(bloc.querySelector('input[type=checkbox]'));
    msg.style.color = 'var(--danger-d)';
    msg.textContent = ok ? '' : (bloc.dataset.inter === '1' ? '❌ Cochez au moins une bobine, sans rouleau inutile : sans le plus petit, la demande ne doit pas être déjà couverte.' : '❌ La somme des bobines cochées doit égaler la quantité demandée.');
    if (!ok) erreurs++;
  });
  if (erreurs) {
    alerte.innerHTML = `<div class="alert alert-danger">${erreurs} ligne(s) à compléter avant de valider.</div>`;
    return;
  }
  btn.disabled = true;
  let dernier = null;
  for (const bloc of blocs) {
    const ids = [...bloc.querySelectorAll('input[type=checkbox]:checked')].map(c => parseInt(c.value));
    const msg = bloc.querySelector('.msg-bob');
    const d = await ap({action:'assigner_bobines', ligne_id:bloc.dataset.ligne, bobine_ids:JSON.stringify(ids)});
    msg.style.color = d.success ? 'var(--success-d)' : 'var(--danger-d)';
    msg.textContent = (d.success ? '✅ ' : '❌ ') + d.message;
    if (!d.success) erreurs++;
    dernier = d;
  }
  btn.disabled = false;
  if (erreurs) {
    alerte.innerHTML = `<div class="alert alert-danger">${erreurs} ligne(s) refusée(s) : voir le détail sous chaque ligne.</div>`;
    return;
  }
  toast('Bobines réservées. ' + (dernier.message.includes('peut maintenant') ? 'La commande peut être expédiée.' : ''), 'success');
  fermer('Bobines');
  setTimeout(() => location.reload(), 800);
}
let sourceInter = null;   // {id, nom} : commande inter-site en cours d'enlèvement
async function ouvrirLivraison(cmdId,numCmd,srcId,srcNom){
  currentCmdId=cmdId;
  sourceInter = srcId ? {id:parseInt(srcId), nom:srcNom||''} : null;
  document.getElementById('titleLivraison').textContent=sourceInter ? `🚚 Enlever chez ${sourceInter.nom} — ${numCmd}` : `🚚 Expédier — ${numCmd}`;
  document.getElementById('alertLivraison').innerHTML='';
  document.getElementById('notesLivraison').value='';
  document.getElementById('interLivraison').style.display=sourceInter?'':'none';
  document.getElementById('interSourceNom').textContent=sourceInter?sourceInter.nom:'';
  document.getElementById('chauffeurLivraison').value='';
  document.getElementById('btnLivraisonTxt').textContent=sourceInter?"Valider l'enlèvement":'Expédier';
  const d=await ap({action:'get_lignes',cmd_id:cmdId});
  lignesCmd=d.data||[];
  depotStockCache={};
  document.getElementById('lignesLivraison').innerHTML=lignesCmd.map((l,i)=>`
    <div style="background:#f8f9fa;border-radius:10px;padding:13px;margin-bottom:8px">
      <div style="display:grid;grid-template-columns:1fr 110px 1fr;gap:12px;align-items:end">
        <div>
          <div style="font-size:13.5px;font-weight:700;color:var(--navy)">${escB(l.libelle)}</div>
          <div style="font-size:12px;color:var(--muted)">${(l.sorties||[]).length?'Reste à expédier du dépôt':'Commandé'} : <strong>${l.quantite}</strong> ${escB(l.unite||'')} · ${escB(l.type_article||'article')}</div>
          ${ligneAvecDepot(l)?`<div style="display:flex;align-items:center;gap:8px;margin-top:6px">
            <label style="font-size:12px;font-weight:700;color:var(--navy);white-space:nowrap">Sortie depuis *</label>
            ${sourceInter
              ? `<select class="form-control depot-liv" data-idx="${i}" disabled style="border-radius:8px;font-size:12.5px;padding:4px 8px;height:auto"><option value="${sourceInter.id}" selected>${escB(sourceInter.nom)} (site fournisseur)</option></select>`
              : `<select class="form-control depot-liv" data-idx="${i}" onchange="this.style.borderColor='';rafraichirStockDepotAffichage()" style="border-radius:8px;font-size:12.5px;padding:4px 8px;height:auto">
              <option value="">— Choisir —</option>
              ${depotsData.map(d=>`<option value="${d.id}" ${d.id===depotParDefaut(l)?'selected':''}>${escB(d.nom)} (${d.type==='magasin'?'magasin':'entrepôt'})</option>`).join('')}
            </select>`}</div>
            <div id="stockDepot${i}" style="font-size:12px;font-weight:700;margin-top:3px"></div>`:''}
          ${(estRouleau(l.type_article)&&(l.bobines||[]).length)?`<div style="font-size:12px;margin-top:3px;color:#075985">Bobines choisies : <strong style="font-family:monospace">${l.bobines.map(b=>escB(b.numero)).join(', ')}</strong></div>`:''}
          ${(l.sorties||[]).map(s=>`<div style="font-size:12px;margin-top:3px;color:#6D28D9">↳ Sortie diverse : <strong>${s.quantite} ${escB(s.unite)}</strong> chez ${escB(s.site||'')} (${escB(s.numero)}, ${escB(s.etat)})</div>`).join('')}
          ${(!sourceInter&&l.peut_sd)?`<button type="button" class="btn btn-sm" style="margin-top:6px;background:#F5F3FF;color:#5B21B6;border:1.5px solid #DDD6FE" onclick="ouvrirSortie(${i})"><i class="ph ph-arrows-left-right" aria-hidden="true"></i> Sortie diverse</button>`:''}
          ${l.statut_ligne==='rejete'?'<span style="background:#FEE2E2;color:#991B1B;padding:2px 7px;border-radius:8px;font-size:10.5px;font-weight:700">❌ Ligne rejetée — '+escB(l.motif_rejet)+'</span>':''}
        </div>
        <div>
          ${l.statut_ligne==='rejete'?`
          <label style="font-size:12px;font-weight:700;color:var(--navy);display:block;margin-bottom:4px">Qté livrée</label>
          <input type="hidden" class="qte-liv" data-rejete="1" data-idx="${i}" data-qte="${l.quantite}" data-libelle="${escB(l.libelle)}" value="0">
          <div style="font-size:13px;font-weight:700;color:#991B1B;padding:8px 0">0 · non livrée</div>`:`
          <label style="font-size:12px;font-weight:700;color:var(--navy);display:block;margin-bottom:4px">Qté livrée *</label>
          <input type="number" class="form-control qte-liv"
            data-idx="${i}" data-qte="${l.quantite}" data-libelle="${escB(l.libelle)}"
            value="${l.qte_bobines ?? l.quantite}" min="0" step="1" onchange="checkEcart(${i})"
            style="border-radius:8px;text-align:center;font-weight:800"
            ${l.qte_bobines!==undefined?'readonly title="Quantité issue des bobines choisies"':''}>`}
        </div>
        <div id="motifGrp${i}" style="display:none">
          <label style="font-size:12px;font-weight:700;color:var(--warning-d);display:block;margin-bottom:4px">Motif écart *</label>
          <input type="text" class="form-control motif-ecart" data-idx="${i}"
            placeholder="Justification…" style="border-radius:8px;font-size:12px;border-color:var(--warning)">
        </div>
        <div id="okLabel${i}" style="display:none;font-size:13px;color:var(--success-d);font-weight:600;padding-top:20px">✅ OK</div>
      </div>
      ${(!sourceInter&&l.peut_sd)?`<div id="sdBox${i}" style="display:none;margin-top:10px;background:#F5F3FF;border:1px solid #DDD6FE;border-radius:8px;padding:10px"></div>`:''}
    </div>`).join('');
  document.getElementById('modalLivraison').style.display='flex';
  // Quantité imposée (bobines choisies) différente de la commande : le motif
  // doit être visible tout de suite, le champ ne déclenche jamais onchange.
  lignesCmd.forEach((l,i)=>{ if(l.statut_ligne!=='rejete') checkEcart(i); });
  majStockDepot();
}
// ── Sortie diverse : servir tout ou partie de la ligne par un autre site
async function ouvrirSortie(i){
  const l=lignesCmd[i], box=document.getElementById(`sdBox${i}`);
  if(box.style.display!=='none'){ box.style.display='none'; return; }
  box.style.display=''; box.innerHTML='<div style="font-size:12px;color:var(--muted)">Chargement des sites…</div>';
  const d=await ap({action:'sd_sites',ligne_id:l.id});
  if(!d.success){ box.innerHTML=`<div class="alert alert-danger">${escB(d.message)}</div>`; return; }
  const sites=d.data||[];
  if(!sites.length){ box.innerHTML='<div style="font-size:12.5px;color:var(--danger-d)">Aucun autre site n\'a cette matière en stock.</div>'; return; }
  box._sites=sites;
  box.innerHTML=`<div style="display:grid;grid-template-columns:1fr 140px 32px;gap:8px;font-size:12px;font-weight:700;color:#5B21B6">
      <div>Site fournisseur</div><div>Quantité (${escB(l.unite||'')})</div><div></div></div>
    <div class="sd-rows"></div>
    <div style="display:flex;justify-content:space-between;align-items:center;margin-top:6px">
      <button type="button" class="btn btn-sm" style="background:white;color:#5B21B6;border:1.5px dashed #C4B5FD" onclick="ajouterSiteSortie(${i})">+ Ajouter un site</button>
      <span class="sd-total" style="font-size:12.5px;font-weight:700"></span>
    </div>
    <input type="text" class="form-control sd-note" maxlength="200" placeholder="Note pour les sites (facultatif)" style="font-size:12.5px;padding:5px 8px;margin-top:8px">
    <div style="font-size:11.5px;color:#6D28D9;margin-top:6px">Chaque site doit accepter avant de préparer. Ce qui ne part pas en sortie diverse est expédié du dépôt.</div>
    <div style="display:flex;justify-content:flex-end;margin-top:6px"><button type="button" class="btn btn-sm sd-creer" style="background:#6D28D9;color:white" onclick="creerSortie(${i},this)">Créer les sorties diverses</button></div>`;
  ajouterSiteSortie(i);
}
// Une ligne « site + quantité » ; un site déjà choisi n'est pas reproposé.
function ajouterSiteSortie(i){
  const l=lignesCmd[i], box=document.getElementById(`sdBox${i}`), rows=box.querySelector('.sd-rows');
  const pris=[...rows.querySelectorAll('.sd-site')].map(s=>s.value);
  const libres=box._sites.filter(s=>!pris.includes(String(s.id)));
  if(!libres.length){ toast('Tous les sites qui ont du stock sont déjà choisis.','danger'); return; }
  const restant=Math.max(0, l.quantite-totalSortie(i));
  const row=document.createElement('div');
  row.style.cssText='display:grid;grid-template-columns:1fr 140px 32px;gap:8px;margin-top:6px';
  row.innerHTML=`<select class="form-control sd-site" style="font-size:12.5px;padding:5px 8px" onchange="majTotalSortie(${i})">${libres.map(s=>`<option value="${s.id}">${escB(s.nom)} — stock ${s.stock} ${escB(s.unite||'')}</option>`).join('')}</select>
    <input type="number" class="form-control sd-qte" min="1" step="1" value="${restant||1}" style="font-size:12.5px;padding:5px 8px" oninput="majTotalSortie(${i})">
    <button type="button" title="Retirer ce site" aria-label="Retirer ce site" style="background:#FEE2E2;color:#991B1B;border:none;border-radius:6px;cursor:pointer" onclick="this.parentElement.remove();majTotalSortie(${i})">✕</button>`;
  rows.appendChild(row);
  majTotalSortie(i);
}
function totalSortie(i){
  return [...document.querySelectorAll(`#sdBox${i} .sd-qte`)].reduce((t,e)=>t+(parseInt(e.value)||0),0);
}
function majTotalSortie(i){
  const l=lignesCmd[i], box=document.getElementById(`sdBox${i}`), tot=totalSortie(i);
  const el=box.querySelector('.sd-total'), ok=tot>=1&&tot<=l.quantite;
  el.style.color=ok?'#5B21B6':'var(--danger-d)';
  el.textContent=`Total : ${tot} / ${l.quantite} ${l.unite||''}`+(tot>l.quantite?' — trop':'')+(ok?` · reste au dépôt : ${l.quantite-tot}`:'');
  const b=box.querySelector('.sd-creer'); b.disabled=!ok; b.style.opacity=ok?'1':'.5'; b.style.cursor=ok?'pointer':'not-allowed';
}
async function creerSortie(i,btn){
  const l=lignesCmd[i], box=document.getElementById(`sdBox${i}`);
  const rep=[...box.querySelectorAll('.sd-rows > div')].map(r=>({site_source_id:parseInt(r.querySelector('.sd-site').value),quantite:parseInt(r.querySelector('.sd-qte').value)||0}));
  if(!rep.length){ toast('Ajoutez au moins un site.','danger'); return; }
  if(rep.some(r=>r.quantite<1)){ toast('Chaque site doit recevoir au moins 1.','danger'); return; }
  const tot=rep.reduce((t,r)=>t+r.quantite,0);
  if(tot>l.quantite){ toast(`Total ${tot} : la ligne n'en a que ${l.quantite}.`,'danger'); return; }
  btn.disabled=true;
  const d=await ap({action:'sortie_diverse',ligne_id:l.id,repartition:JSON.stringify(rep),note:box.querySelector('.sd-note').value});
  btn.disabled=false;
  if(!d.success){ toast(d.message,'danger'); return; }
  toast(d.message,'success');
  // Plus rien à expédier, ou commande devenue prête : la liste change (statut, boutons).
  if(d.message.includes("plus rien à expédier") || (d.data && d.data.prete)){ fermer('Livraison'); if(document.getElementById('modalPreparation')) fermer('Preparation'); setTimeout(()=>location.reload(),900); return; }
  if (document.getElementById('modalPreparation') && document.getElementById('modalPreparation').style.display === 'flex') ouvrirPreparation(prepCmdId, prepCmdNum);
  else ouvrirLivraison(currentCmdId, document.getElementById('titleLivraison').textContent.replace(/^.*— /,''));
}
// ── Le site fournisseur accepte ou refuse une sortie diverse
async function repondreSortie(id,num,accepte){
  let motif='';
  if(!accepte){ motif=(prompt(`Refuser la sortie diverse ${num} ?\n\nLa quantité reviendra à la commande d'origine.\nMotif (obligatoire) :`)||'').trim(); if(!motif) return; }
  else if(!confirm(`Accepter la sortie diverse ${num} ? Votre site préparera la marchandise pour l'enlèvement.`)) return;
  const d=await ap({action:accepte?'accepter_sortie':'refuser_sortie',cmd_id:id,motif});
  if(d.success){ toast(d.message,'success'); setTimeout(()=>location.reload(),800); } else toast(d.message,'danger');
}
function checkEcart(i){
  const qteInput=document.querySelector(`.qte-liv[data-idx="${i}"]`);
  const qteLiv=parseInt(qteInput.value)||0;
  const qteCmd=parseInt(qteInput.dataset.qte)||0;
  const motifGrp=document.getElementById(`motifGrp${i}`);
  const okLabel=document.getElementById(`okLabel${i}`);
  if(qteLiv!==qteCmd){motifGrp.style.display='block';okLabel.style.display='none';}
  else{motifGrp.style.display='none';okLabel.style.display='block';}
  rafraichirStockDepotAffichage();
}
// Dépôt de sortie choisi LIGNE PAR LIGNE (entrepôt ou magasin) : chaque
// quantité est débitée du dépôt d'où elle part réellement. Le stock de la
// ligne dans le dépôt choisi s'affiche en direct, pour ne pas découvrir
// "stock insuffisant" seulement après avoir cliqué Expédier.
const depotsData = <?= json_encode(array_map(fn($d) => ['id'=>(int)$d['id'],'nom'=>$d['nom'],'type'=>$d['type']], $depots_list)) ?>;
const ligneAvecDepot = l => l.statut_ligne!=='rejete' && (l.type_article==='pmma'||l.type_article==='rivet'||((l.type_article||'article')==='article'&&l.article_id));
// Proposition : magasin pour les articles, entrepôt pour PMMA/rivets ; le
// gestionnaire corrige si la marchandise part d'ailleurs.
function depotParDefaut(l){
  const voulu=(l.type_article||'article')==='article'?'magasin':'entrepot';
  const d=depotsData.find(x=>x.type===voulu)||(depotsData.length===1?depotsData[0]:null);
  return d?d.id:null;
}
let depotStockCache={};
async function majStockDepot(){
  depotStockCache={};
  const d=await ap({action:'get_stock_depot',cmd_id:currentCmdId});
  (d.data||[]).forEach(s=>{ depotStockCache[s.ligne_id]=s.stocks||{}; });
  rafraichirStockDepotAffichage();
}
function rafraichirStockDepotAffichage(){
  lignesCmd.forEach((l,i)=>{
    const el=document.getElementById(`stockDepot${i}`);
    const sel=document.querySelector(`.depot-liv[data-idx="${i}"]`);
    if(!el||!sel) return;
    const stocks=depotStockCache[l.id];
    if(!sel.value||!stocks||!(sel.value in stocks)){ el.textContent=''; return; }
    const stock=stocks[sel.value];
    const qteInput=document.querySelector(`.qte-liv[data-idx="${i}"]`);
    const qteLiv=qteInput?parseInt(qteInput.value)||0:0;
    const insuffisant=stock<qteLiv;
    el.style.color=insuffisant?'var(--danger-d)':'var(--success-d)';
    el.textContent=`Disponible : ${stock} ${l.unite||""}`+(insuffisant?' ⚠️ insuffisant':'');
  });
}
async function confirmerLivraison(){
  const qteInputs=document.querySelectorAll('.qte-liv');
  const lignesData=[]; let valid=true; let sansDepot=0;
  qteInputs.forEach(inp=>{
    const i=parseInt(inp.dataset.idx);
    const qteLiv=parseInt(inp.value)||0;
    const qteCmd=parseInt(inp.dataset.qte)||0;
    const motifEl=document.querySelector(`.motif-ecart[data-idx="${i}"]`);
    const motif=inp.dataset.rejete?'Ligne rejetée':(motifEl?motifEl.value.trim():'');
    if(qteLiv!==qteCmd&&!motif){inp.style.borderColor='var(--danger-d)';valid=false;}
    const depEl=document.querySelector(`.depot-liv[data-idx="${i}"]`);
    if(depEl&&qteLiv>0&&!depEl.value){depEl.style.borderColor='var(--danger-d)';sansDepot++;}
    lignesData.push({
      ligne_id:lignesCmd[i]?.id,
      article_id:lignesCmd[i]?.article_id||null,
      libelle:inp.dataset.libelle,
      quantite:qteCmd,
      unite:lignesCmd[i]?.unite||'unité',
      quantite_livree:qteLiv,
      motif_ecart:motif||null,
      depot_id:depEl&&depEl.value?parseInt(depEl.value):null
    });
  });
  if(!valid){document.getElementById('alertLivraison').innerHTML='<div class="alert alert-danger">Justification obligatoire pour les écarts.</div>';return;}
  const chauffeur=document.getElementById('chauffeurLivraison').value.trim();
  if(sourceInter&&!chauffeur){document.getElementById('alertLivraison').innerHTML='<div class="alert alert-danger">Indiquez le chauffeur envoyé chez le site fournisseur.</div>';return;}
  if(sansDepot){
    document.getElementById('alertLivraison').innerHTML=`<div class="alert alert-danger">Choisissez d'où sort chaque ligne (entrepôt ou magasin) : ${sansDepot} ligne(s) sans dépôt.</div>`;
    return;
  }
  const d=await ap({action:'emettre_livraison',cmd_id:currentCmdId,notes_livraison:document.getElementById('notesLivraison').value,chauffeur:sourceInter?chauffeur:'',lignes:JSON.stringify(lignesData)});
  if(d.success){toast(d.message,'success');fermer('Livraison');setTimeout(()=>location.reload(),800);}
  else afficherAlerte('alertLivraison', d.message, 'danger');
}
let currentReceptionId = null, receptionLignes = [];
async function receptionner(id, numero){
  currentReceptionId = id;
  receptionLignes = [];
  document.getElementById('titleReception').textContent = '✅ Réceptionner — ' + (numero || '');
  document.getElementById('alertReception').innerHTML = '';
  document.getElementById('fichierBlReception').value = '';
  document.getElementById('receptionLignesBox').style.display = 'none';
  document.getElementById('receptionLignes').innerHTML = '';
  document.getElementById('modalReception').style.display = 'flex';
  // Confirmation bloquée tant que les lignes ne sont pas chargées : sinon une
  // réception envoyée trop tôt ne déclarerait aucun manque.
  const btnOk = document.getElementById('btnConfirmerReception');
  btnOk.disabled = true;
  let d;
  try { d = await ap({action:'get_reception', cmd_id:id}); }
  catch (e) { d = {success:false, message:'Lignes de la commande non chargées (réseau) : fermez et rouvrez la réception.'}; }
  if (currentReceptionId !== id) return;   // réponse d'une commande refermée entre-temps : ignorée
  if (!d.success) { document.getElementById('alertReception').innerHTML = '<div class="alert alert-danger"></div>'; document.getElementById('alertReception').firstChild.textContent = d.message; return; }
  btnOk.disabled = false;
  if (!d.data.par_ligne || !d.data.lignes.length) return;   // base sans la migration : réception globale, comme avant
  receptionLignes = d.data.lignes;
  const esc = s => String(s ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
  document.getElementById('receptionLignes').innerHTML = receptionLignes.map(l => {
    const tete = `<div style="display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;align-items:baseline">
        <div style="font-weight:700;color:var(--navy)">${esc(l.libelle)}</div>
        <div style="font-size:12.5px;color:var(--muted)">Expédié : <strong style="color:var(--navy)">${l.livre} ${esc(l.unite || '')}</strong></div>
      </div>`;
    let corps;
    const cartons = (l.cartons || []).length ? `<div style="font-size:12.5px;color:var(--muted);margin:6px 0 4px">${l.equipements ? 'Équipements' : 'Cartons numérotés'} : décochez ceux qui ne sont pas arrivés.</div>
        <div style="display:flex;flex-wrap:wrap;gap:6px 14px;margin-bottom:4px">${l.cartons.map(k =>
          `<label style="display:flex;align-items:center;gap:6px;font-family:monospace;font-size:13px;cursor:pointer">
             <input type="checkbox" class="rec-cart" data-ligne="${l.id}" data-qte="${k.quantite}" value="${k.id}" checked onchange="majReceptionCartons(${l.id})" aria-label="Carton ${esc(k.numero)} reçu"> ${esc(k.numero)}</label>`).join('')}</div>` : '';
    if (l.bobines.length) {
      corps = `<div style="font-size:12.5px;color:var(--muted);margin:6px 0 4px">Décochez les rouleaux qui ne sont pas arrivés :</div>
        <div style="display:flex;flex-wrap:wrap;gap:6px 14px">${l.bobines.map(b =>
          `<label style="display:flex;align-items:center;gap:6px;font-family:monospace;font-size:13px;cursor:pointer">
             <input type="checkbox" class="rec-bob" data-ligne="${l.id}" value="${b.id}" checked onchange="majReceptionLigne(${l.id})"> ${esc(b.numero)}</label>`).join('')}</div>`;
    } else {
      corps = `<div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin-top:6px">
          <select class="form-control" id="rec-etat-${l.id}" style="max-width:220px" onchange="majReceptionLigne(${l.id})" aria-label="Réception de ${esc(l.libelle)}">
            <option value="tout">Reçu en totalité</option>
            <option value="partiel">Reçu partiellement</option>
            <option value="rien">Non reçu</option>
          </select>
          <span id="rec-qte-wrap-${l.id}" style="display:none;align-items:center;gap:6px;font-size:13px">
            Quantité reçue <input type="number" class="form-control" id="rec-qte-${l.id}" min="0" max="${l.livre - 1}" style="width:110px">
          </span>
        </div>`;
    }
    return `<div style="border:1px solid var(--border);border-radius:10px;padding:10px 12px;margin-bottom:8px">${tete}${cartons}${corps}
        <div id="rec-motif-wrap-${l.id}" style="display:none;margin-top:8px">
          <input type="text" class="form-control" id="rec-motif-${l.id}" placeholder="Motif du manque (obligatoire)" maxlength="250" aria-label="Motif du manque pour ${esc(l.libelle)}">
        </div></div>`;
  }).join('');
  document.getElementById('receptionLignesBox').style.display = '';
}
// Cartons décochés : la quantité reçue en tient compte (le reste peut encore être corrigé).
function majReceptionCartons(id){
  const l = receptionLignes.find(x => x.id === id);
  if (!l) return;
  const manq = [...document.querySelectorAll(`.rec-cart[data-ligne="${id}"]`)].filter(c => !c.checked)
                 .reduce((t, c) => t + (parseInt(c.dataset.qte) || 0), 0);
  const recu = Math.max(0, l.livre - Math.ceil(manq / (l.unites_par || 1)));
  const sel = document.getElementById('rec-etat-' + id);
  sel.value = recu >= l.livre ? 'tout' : (recu === 0 ? 'rien' : 'partiel');
  majReceptionLigne(id);
  if (sel.value === 'partiel') document.getElementById('rec-qte-' + id).value = recu;
}
function majReceptionLigne(id){
  const l = receptionLignes.find(x => x.id === id);
  if (!l) return;
  let manque;
  if (l.bobines.length) {
    manque = [...document.querySelectorAll(`.rec-bob[data-ligne="${id}"]`)].some(c => !c.checked);
  } else {
    const etat = document.getElementById('rec-etat-' + id).value;
    document.getElementById('rec-qte-wrap-' + id).style.display = etat === 'partiel' ? 'inline-flex' : 'none';
    manque = etat !== 'tout';
  }
  document.getElementById('rec-motif-wrap-' + id).style.display = manque ? '' : 'none';
}
function lireReception(){
  const out = [];
  for (const l of receptionLignes) {
    const motif = (document.getElementById('rec-motif-' + l.id).value || '').trim();
    if (l.bobines.length) {
      const recus = [...document.querySelectorAll(`.rec-bob[data-ligne="${l.id}"]:checked`)].map(c => parseInt(c.value));
      if (recus.length < l.bobines.length && !motif) throw new Error(`Indiquez le motif du manque pour « ${l.libelle} ».`);
      out.push({ligne_id:l.id, bobines:recus, motif: recus.length < l.bobines.length ? motif : ''});
      continue;
    }
    const etat = document.getElementById('rec-etat-' + l.id).value;
    let q = l.livre;
    if (etat === 'rien') q = 0;
    if (etat === 'partiel') {
      q = parseInt(document.getElementById('rec-qte-' + l.id).value, 10);
      if (isNaN(q) || q < 0 || q >= l.livre) throw new Error(`Quantité reçue de « ${l.libelle} » : entre 0 et ${l.livre - 1} pour une réception partielle.`);
    }
    if (q < l.livre && !motif) throw new Error(`Indiquez le motif du manque pour « ${l.libelle} ».`);
    const o = {ligne_id:l.id, quantite_recue:q, motif: q < l.livre ? motif : ''};
    if ((l.cartons || []).length) o.cartons = [...document.querySelectorAll(`.rec-cart[data-ligne="${l.id}"]:checked`)].map(c => parseInt(c.value));
    out.push(o);
  }
  return out;
}
async function confirmerReception(btn){
  const alerte = document.getElementById('alertReception');
  let saisie;
  try { saisie = lireReception(); }
  catch (e) { alerte.innerHTML = '<div class="alert alert-danger"></div>'; alerte.firstChild.textContent = e.message; return; }
  const f = document.getElementById('fichierBlReception').files[0];
  if (!f) { alerte.innerHTML = '<div class="alert alert-danger">Joignez le bon de livraison en PDF.</div>'; return; }
  if (!/\.pdf$/i.test(f.name)) { alerte.innerHTML = '<div class="alert alert-danger">Le bon de livraison doit être un fichier PDF.</div>'; return; }
  if (f.size > 10 * 1024 * 1024) { alerte.innerHTML = '<div class="alert alert-danger">Fichier trop volumineux (max 10 Mo).</div>'; return; }
  const nbManques = saisie.filter(s => s.motif).length;
  if (nbManques && !confirm(`${nbManques} article(s) avec un manque : il(s) sera(ont) signalé(s) au gestionnaire de stock. Confirmer la réception ?`)) return;
  const fd = new FormData();
  fd.append('action', 'receptionner');
  fd.append('cmd_id', String(currentReceptionId));
  fd.append('reception', JSON.stringify(saisie));
  fd.append('bl_reception', f);
  btn.disabled = true;
  let d;
  try { d = await fetch(window.location.href, {method:'POST', headers:{'X-Requested-With':'XMLHttpRequest'}, body:fd}).then(r => r.json()); }
  catch (e) { d = {success:false, message:'Réponse non reçue (réseau). Rechargez la page pour voir si la réception est passée avant de recommencer.'}; }
  btn.disabled = false;
  if (!d.success) { alerte.innerHTML = `<div class="alert alert-danger">${escB(d.message)}</div>`; return; }
  toast(d.message, 'success');
  fermer('Reception');
  setTimeout(() => location.reload(), 800);
}
async function annulerPrepa(id,num){const motif=(prompt('Annuler la commande '+num+' ?\n\nLes bobines déjà réservées seront libérées et le demandeur prévenu.\nMotif (obligatoire) :')||'').trim();if(!motif)return;const d=await ap({action:'annuler',cmd_id:id,motif});if(d.success){toast(d.message,'success');setTimeout(()=>location.reload(),800);}else toast(d.message,'danger');}
async function annuler(id){if(!confirm('Annuler cette commande ?'))return;const d=await ap({action:'annuler',cmd_id:id});if(d.success){toast(d.message,'success');setTimeout(()=>location.reload(),800);}else toast(d.message,'danger');}
</script>

<?php include __DIR__ . '/../templates/footer.php'; ?>
