<?php
// ============================================================
//  pages/articles.php  —  Gestion des Articles (ex-Consommables)
//  Papeterie, encre, matériel, pièces, fournitures
//  Prix unitaire et seuil d'alerte = entiers uniquement
// ============================================================
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/notifications.php';
require_once __DIR__ . '/../includes/upload.php';
require_once __DIR__ . '/../includes/achats.php';
require_once __DIR__ . '/../includes/articles_equipements.php';

require_auth();
require_permission('consommables', 'can_read');

$user        = current_user();
$role_slug   = $user['role_slug'] ?? '';
$page_title  = 'Articles';
$active_page = 'consommables';

// Stock central (articles.stock_global) = stock des dépôts : sites de type
// « magasin » et « entrepôt ». Les commandes internes expédient déjà depuis ces
// deux types de sites ; les sites terrain ne comptent pas.
// Une seule fiche par article : son stock est suivi par dépôt (stock_site),
// une fiche « entrepôt » à côté d'une fiche « magasin » coupe le stock,
// l'historique et la consommation en deux, et le site commande au hasard
// l'une ou l'autre. Libellé comparé sans casse ni espaces en trop.
function _art_cle_libelle(string $lib): string {
    return mb_strtolower(preg_replace('/\s+/u', ' ', trim($lib)));
}
function _art_meme_libelle(string $lib, int $sauf_id = 0): ?array {
    return db_fetch_one(
        "SELECT id, code, libelle FROM articles
          WHERE CAST(LOWER(REGEXP_REPLACE(TRIM(libelle), '[[:space:]]+', ' ')) AS BINARY) = CAST(? AS BINARY) AND id <> ?
          ORDER BY id LIMIT 1",
        [_art_cle_libelle($lib), $sauf_id]);
}
function _art_msg_doublon(array $a): string {
    return "L'article « {$a['libelle']} » existe déjà (code {$a['code']}). Une seule fiche par article : "
         . "son stock est suivi par dépôt. Réceptionnez ou ajustez le stock de cette fiche au dépôt voulu.";
}

/** Dépôts où une réception fournisseur peut entrer : magasin d'abord, puis entrepôt. */
function _art_depots_reception(): array {
    return db_fetch_all("SELECT id, nom, type FROM sites WHERE type IN ('magasin','entrepot') AND actif=1
                         ORDER BY CASE type WHEN 'magasin' THEN 0 ELSE 1 END, nom");
}

function _art_est_depot(int $site_id): bool {
    return (bool)db_fetch_value("SELECT COUNT(*) FROM sites WHERE id=? AND type IN ('magasin','entrepot')", [$site_id]);
}

// Débite l'entrepôt de la part que le magasin n'a pas pu fournir. Retourne la
// quantité restée sans stock (non bloquant, comme ach_debiter_stock_magasin).
function _art_debiter_entrepot(int $article_id, int $qte): int {
    if ($qte <= 0) return 0;
    $sites = db_fetch_all(
        "SELECT ss.site_id, ss.quantite FROM stock_site ss JOIN sites s ON s.id = ss.site_id
          WHERE ss.article_id = ? AND s.type = 'entrepot' AND s.actif = 1 AND ss.quantite > 0
          ORDER BY ss.quantite DESC, ss.site_id FOR UPDATE", [$article_id]);
    $reste = $qte;
    foreach ($sites as $st) {
        if ($reste <= 0) break;
        $q = min($reste, (int)$st['quantite']);
        db_query("UPDATE stock_site SET quantite = quantite - ? WHERE article_id = ? AND site_id = ?",
            [$q, $article_id, (int)$st['site_id']]);
        $reste -= $q;
    }
    return $reste;
}

$TYPES_ARTICLE = [
    'papeterie'   => 'Papeterie',
    'encre'       => 'Encre / Cartouche',
    'materiel'    => 'Matériel',
    'pieces'      => 'Pièces détachées',
    'fournitures' => 'Fournitures',
    'autre'       => 'Autre',
];
$UNITES = ['unite'=>'Unité','kg'=>'Kilogramme','litre'=>'Litre','boite'=>'Boîte','rame'=>'Rame','paquet'=>'Paquet','rouleau'=>'Rouleau'];

// ============================================================
//  IMPORT EN MASSE (Excel/CSV) — catalogue + stock initial par site.
//  Upsert sur le code (contrairement à la création manuelle qui refuse un
//  code déjà pris : l'import doit pouvoir corriger un fichier déjà
//  partiellement chargé). Le stock par site REMPLACE stock_site (photo
//  exacte), pas un ajout — même principe que l'import PMMA/Rivets.
//  Form classique (pas AJAX), même pattern que pages/equipements.php.
// ============================================================
require_once __DIR__ . '/../includes/import_helpers.php';

if (($_GET['modele'] ?? '') === '1') {
    require_once __DIR__ . '/../vendor/autoload.php';
    import_generer_modele(
        ['Code', 'Libellé', 'Type article', 'Unité', 'Description', 'Seuil alerte', 'Prix unitaire', 'Famille', 'Site', 'Quantité site'],
        ['PAP-001', 'Ramette papier A4', 'Papeterie', 'Rame', 'Papier blanc 80g', 20, 2500, '', '', ''],
        'modele_articles.xlsx'
    );
}

$import_result = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !is_ajax() && isset($_FILES['fichier_import'])) {
    if (!can('consommables', 'can_create')) {
        $import_result = ['ok' => false, 'erreur' => 'Accès refusé.'];
    } else {
        $ext = strtolower(pathinfo($_FILES['fichier_import']['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, ['xlsx','xls','csv'], true)) {
            $import_result = ['ok' => false, 'erreur' => 'Format invalide. Utilisez .xlsx, .xls ou .csv.'];
        } else {
            require_once __DIR__ . '/../vendor/autoload.php';
            try {
                $rows = import_lire_fichier($_FILES['fichier_import']['tmp_name']);
                if (empty($rows)) throw new Exception('Fichier vide.');

                $headers = array_map('trim', $rows[0]);
                $col = array_flip($headers);
                $required = ['Code', 'Libellé'];
                $missing  = array_filter($required, fn($r) => !isset($col[$r]));
                if ($missing) throw new Exception('Colonnes manquantes : ' . implode(', ', $missing) . '. Colonnes détectées : ' . implode(', ', array_filter($headers)));

                $get = fn(array $row, string $k): string => isset($col[$k]) ? trim((string)($row[$col[$k]] ?? '')) : '';

                $sites_import    = db_fetch_all("SELECT id,nom FROM sites WHERE actif=1 ORDER BY nom");
                $familles_import = db_fetch_all("SELECT id, libelle FROM familles_achat WHERE actif=1");
                $famille_lookup  = [];
                foreach ($familles_import as $f) $famille_lookup[mb_strtolower(trim($f['libelle']))] = (int)$f['id'];

                $type_lookup = [];
                foreach ($TYPES_ARTICLE as $k => $lbl) { $type_lookup[$k] = $k; $type_lookup[mb_strtolower($lbl)] = $k; }
                $unite_lookup = [];
                foreach ($UNITES as $k => $lbl) { $unite_lookup[$k] = $k; $unite_lookup[mb_strtolower($lbl)] = $k; }

                $nb_ok = 0; $erreurs = [];
                db_begin();
                try {
                    for ($i = 1; $i < count($rows); $i++) {
                        $row = $rows[$i];
                        if (!array_filter($row, fn($v) => trim((string)$v) !== '')) continue;
                        $ln = $i + 1;

                        $code = strtoupper($get($row, 'Code'));
                        $lib  = $get($row, 'Libellé');
                        if (!$code || !$lib) { $erreurs[] = "Ligne $ln : Code et Libellé obligatoires."; continue; }

                        $type_raw = $get($row, 'Type article');
                        $type = $type_raw !== '' ? ($type_lookup[mb_strtolower($type_raw)] ?? null) : 'autre';
                        if ($type === null) { $erreurs[] = "Ligne $ln : type article \"$type_raw\" invalide."; continue; }

                        $unite_raw = $get($row, 'Unité');
                        $unite = $unite_raw !== '' ? ($unite_lookup[mb_strtolower($unite_raw)] ?? null) : 'unite';
                        if ($unite === null) { $erreurs[] = "Ligne $ln : unité \"$unite_raw\" invalide."; continue; }

                        $desc  = $get($row, 'Description');
                        $seuil_raw = $get($row, 'Seuil alerte');
                        $seuil = $seuil_raw !== '' ? (int)$seuil_raw : 10;
                        $prix_raw = $get($row, 'Prix unitaire');
                        $prix  = $prix_raw !== '' ? (int)$prix_raw : 0;
                        if ($seuil < 0 || $prix < 0) { $erreurs[] = "Ligne $ln : seuil d'alerte et prix ne peuvent pas être négatifs."; continue; }

                        $famille_raw = $get($row, 'Famille');
                        $famille_id  = $famille_raw !== '' ? ($famille_lookup[mb_strtolower($famille_raw)] ?? null) : null;

                        $site_raw = $get($row, 'Site');
                        $qte_raw  = $get($row, 'Quantité site');
                        if (($site_raw !== '') !== ($qte_raw !== '')) {
                            $erreurs[] = "Ligne $ln : Site et Quantité site doivent être renseignés ensemble."; continue;
                        }
                        $site_id = null; $qte_site = null;
                        if ($site_raw !== '') {
                            $site_id = import_resoudre_site($site_raw, $sites_import);
                            if (!$site_id) { $erreurs[] = "Ligne $ln : site \"$site_raw\" introuvable."; continue; }
                            if (!is_numeric($qte_raw) || (int)$qte_raw < 0) { $erreurs[] = "Ligne $ln : quantité \"$qte_raw\" invalide."; continue; }
                            $qte_site = (int)$qte_raw;
                        }

                        $id_code = (int)(db_fetch_value("SELECT id FROM articles WHERE code=?", [$code]) ?? 0);
                        if ($autre = _art_meme_libelle($lib, $id_code)) {
                            $erreurs[] = "Ligne $ln : " . _art_msg_doublon($autre)
                                       . " Reprenez son code ({$autre['code']}) dans le fichier."; continue;
                        }
                        $existe = $id_code > 0;
                        if ($existe) {
                            db_query(
                                "UPDATE articles SET libelle=?,type_article=?,unite=?,description=?,seuil_alerte=?,prix_unitaire=?,famille_id=? WHERE code=?",
                                [$lib, $type, $unite, $desc, $seuil, $prix, $famille_id, $code]
                            );
                            $article_id = (int)db_fetch_value("SELECT id FROM articles WHERE code=?", [$code]);
                        } else {
                            db_query(
                                "INSERT INTO articles (code,libelle,type_article,unite,description,seuil_alerte,prix_unitaire,famille_id)
                                 VALUES (?,?,?,?,?,?,?,?)",
                                [$code, $lib, $type, $unite, $desc, $seuil, $prix, $famille_id]
                            );
                            $article_id = (int)db_last_id();
                        }

                        if ($site_id !== null) {
                            $ancienne = (int)(db_fetch_value(
                                "SELECT quantite FROM stock_site WHERE article_id=? AND site_id=?",
                                [$article_id, $site_id]) ?? 0);
                            db_query(
                                "INSERT INTO stock_site (article_id,site_id,quantite) VALUES (?,?,?)
                                 ON DUPLICATE KEY UPDATE quantite=VALUES(quantite)",
                                [$article_id, $site_id, $qte_site]
                            );
                            // Un stock posé au magasin ou à l'entrepôt est du stock
                            // central distribuable : sans ce report, l'article
                            // restait à 0 (ou en dessous) dans la liste et la
                            // Distribution le refusait.
                            if (_art_est_depot($site_id) && $qte_site !== $ancienne) {
                                db_query("UPDATE articles SET stock_global = GREATEST(0, stock_global + ?) WHERE id=?",
                                    [$qte_site - $ancienne, $article_id]);
                            }
                        }
                        $nb_ok++;
                    }
                    audit_log($user['id'], 'CREATE', 'articles', null,
                        "Import en masse articles : $nb_ok ligne(s), " . count($erreurs) . ' erreur(s)');
                    db_commit();
                    $import_result = ['ok' => true, 'nb_ok' => $nb_ok, 'erreurs' => array_slice($erreurs, 0, 50), 'nb_err' => count($erreurs)];
                } catch (Exception $e) {
                    db_rollback();
                    throw $e;
                }
            } catch (Exception $e) {
                $import_result = ['ok' => false, 'erreur' => $e->getMessage()];
            }
        }
    }
}
$import_result = import_apres_envoi($import_result, 'articles');   // Post/Redirect/Get : un rechargement ne rejoue pas l'import

// ============================================================
//  AJAX
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && is_ajax()) {
    header('Content-Type: application/json');
    $action = $_POST['action'] ?? '';

    // ── CRÉER ARTICLE
    if ($action === 'create_article') {
        require_permission('consommables', 'can_create');
        $code  = strtoupper(trim($_POST['code']        ?? ''));
        $lib   = trim($_POST['libelle']                ?? '');
        $type  = trim($_POST['type_article']           ?? 'autre');
        $unite = trim($_POST['unite']                  ?? 'unite');
        $desc  = trim($_POST['description']            ?? '');
        $seuil = (int)($_POST['seuil_alerte']          ?? 10);
        $prix  = (int)($_POST['prix_unitaire']         ?? 0);
        $famille_id = (int)($_POST['famille_id']       ?? 0) ?: null;
        if (!$code || !$lib) json_response(false, 'Code et libellé obligatoires.');
        if (!isset($TYPES_ARTICLE[$type])) json_response(false, "Type d'article invalide.");
        if (!isset($UNITES[$unite])) json_response(false, 'Unité invalide.');
        if ($seuil < 0 || $prix < 0) json_response(false, "Le seuil d'alerte et le prix ne peuvent pas être négatifs.");
        if ($famille_id && !db_fetch_value("SELECT id FROM familles_achat WHERE id=?", [$famille_id])) json_response(false, 'Famille introuvable.');
        if (db_fetch_value("SELECT COUNT(*) FROM articles WHERE code=?", [$code]) > 0)
            json_response(false, "Le code $code existe déjà.");
        if ($autre = _art_meme_libelle($lib)) json_response(false, _art_msg_doublon($autre));
        db_query(
            "INSERT INTO articles (code,libelle,type_article,unite,description,seuil_alerte,prix_unitaire,famille_id)
             VALUES (?,?,?,?,?,?,?,?)",
            [$code, $lib, $type, $unite, $desc, $seuil, $prix, $famille_id]
        );
        $id = (int)db_last_id();
        audit_log($user['id'], 'CREATE', 'articles', $id, "Création article $code — $lib");
        json_response(true, 'Article créé.', ['id' => $id]);
    }

    // ── MODIFIER ARTICLE
    if ($action === 'update_article') {
        require_permission('consommables', 'can_update');
        $id    = (int)($_POST['id']            ?? 0);
        $lib   = trim($_POST['libelle']        ?? '');
        $type  = trim($_POST['type_article']   ?? 'autre');
        $unite = trim($_POST['unite']          ?? 'unite');
        $desc  = trim($_POST['description']    ?? '');
        $seuil = (int)($_POST['seuil_alerte']  ?? 10);
        $prix  = (int)($_POST['prix_unitaire'] ?? 0);
        $famille_id = (int)($_POST['famille_id'] ?? 0) ?: null;
        if (!$lib) json_response(false, 'Libellé obligatoire.');
        if (!isset($TYPES_ARTICLE[$type])) json_response(false, "Type d'article invalide.");
        if (!isset($UNITES[$unite])) json_response(false, 'Unité invalide.');
        if ($seuil < 0 || $prix < 0) json_response(false, "Le seuil d'alerte et le prix ne peuvent pas être négatifs.");
        if ($famille_id && !db_fetch_value("SELECT id FROM familles_achat WHERE id=?", [$famille_id])) json_response(false, 'Famille introuvable.');
        $old = db_fetch_one("SELECT * FROM articles WHERE id=?", [$id]);
        if (!$old) json_response(false, 'Article introuvable.');
        if ($autre = _art_meme_libelle($lib, $id)) json_response(false, _art_msg_doublon($autre));
        db_query(
            "UPDATE articles SET libelle=?,type_article=?,unite=?,description=?,seuil_alerte=?,prix_unitaire=?,famille_id=? WHERE id=?",
            [$lib, $type, $unite, $desc, $seuil, $prix, $famille_id, $id]
        );
        // Reclassement possible à tout moment (Bloc 1, point 9) : sans effet
        // rétroactif, les lignes de FEB déjà émises portent déjà leur propre
        // famille_id, copié au moment de la composition (ach_creer_feb).
        if ((int)($old['famille_id'] ?? 0) !== (int)($famille_id ?? 0)) {
            $ancienne = $old['famille_id'] ? db_fetch_value("SELECT libelle FROM familles_achat WHERE id=?", [$old['famille_id']]) : '—';
            $nouvelle = $famille_id ? db_fetch_value("SELECT libelle FROM familles_achat WHERE id=?", [$famille_id]) : '—';
            audit_log($user['id'], 'UPDATE', 'articles', $id, "Reclassement article {$old['code']} : famille « $ancienne » → « $nouvelle »");
        }
        audit_log($user['id'], 'UPDATE', 'articles', $id, "Modification article {$old['code']}", $old);
        json_response(true, 'Article mis à jour.');
    }

    // ── RÉCEPTION FOURNISSEUR (entrée en stock central)
    if ($action === 'reception') {
        require_permission('consommables', 'can_create');
        $article_id = (int)($_POST['article_id']     ?? 0);
        $qte        = (int)($_POST['quantite']        ?? 0);
        $prix_unit  = (int)($_POST['prix_unitaire']   ?? 0);
        $date_rec   = trim($_POST['date_reception']   ?? date('Y-m-d'));
        $fourn      = trim($_POST['fournisseur']      ?? '');
        $bon        = trim($_POST['numero_bon']       ?? '');
        $notes      = trim($_POST['notes']            ?? '');

        if (!$article_id || $qte <= 0)
            json_response(false, 'Article et quantité (> 0) obligatoires.');
        $d_ok = DateTime::createFromFormat('!Y-m-d', $date_rec);
        if (!$d_ok || $d_ok->format('Y-m-d') !== $date_rec) json_response(false, 'Date invalide.');
        if ($date_rec > date('Y-m-d')) json_response(false, 'La date ne peut pas être dans le futur.');
        if ($prix_unit < 0) json_response(false, 'Le prix ne peut pas être négatif.');

        $article = db_fetch_one("SELECT * FROM articles WHERE id=?", [$article_id]);
        if (!$article) json_response(false, 'Article introuvable.');
        // Dépôt où la marchandise entre physiquement : le magasin par défaut,
        // ou l'entrepôt quand le fournisseur y livre.
        $depots_rec = array_column(_art_depots_reception(), null, 'id');
        $depot_id   = (int)($_POST['depot_id'] ?? 0) ?: (int)(array_key_first($depots_rec) ?? 0);
        if ($depot_id && !isset($depots_rec[$depot_id])) json_response(false, 'Dépôt de réception invalide.');
        $depot_nom  = $depot_id ? $depots_rec[$depot_id]['nom'] : '';

        db_begin();
        try {
            $num_rec = 'RF-'.date('Ymd').'-'.str_pad(rand(1,999),3,'0',STR_PAD_LEFT);
            $rec_id  = null;

            // Enregistrer la réception globale si table receptions_fournisseur existe
            $has_rf = (bool)db_fetch_value("SELECT (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='receptions_fournisseur') > 0");
            if ($has_rf) {
                db_query(
                    "INSERT INTO receptions_fournisseur (numero_reception,fournisseur,date_reception,statut,notes,created_by)
                     VALUES (?,?,?,'recu_complet',?,?)",
                    [$num_rec, $fourn, $date_rec, $notes, $user['id']]
                );
                $rec_id = (int)db_last_id();
                db_query(
                    "INSERT INTO reception_lignes (reception_id,article_id,libelle,quantite_attendue,quantite_recue,unite,prix_unitaire)
                     VALUES (?,?,?,?,?,?,?)",
                    [$rec_id, $article_id, $article['libelle'], $qte, $qte, $article['unite'], $prix_unit]
                );
            }

            // Compat legacy : enregistrer aussi dans receptions_consommables si elle existe
            $has_old = (bool)db_fetch_value("SELECT (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='receptions_consommables') > 0")
                // Table historique liée par clé étrangère à `consommables` :
                // un article du catalogue actuel n'y existe pas, l'insertion
                // faisait échouer toute la réception.
                && (bool)db_fetch_value("SELECT COUNT(*) FROM consommables WHERE id=?", [$article_id]);
            if ($has_old) {
                db_query(
                    "INSERT INTO receptions_consommables (consommable_id,quantite,prix_unitaire,prix_total,date_reception,fournisseur,numero_bon,notes,created_by)
                     VALUES (?,?,?,?,?,?,?,?,?)",
                    [$article_id, $qte, $prix_unit, $qte*$prix_unit, $date_rec, $fourn, $bon, $notes, $user['id']]
                );
            }

            // Mettre à jour stock global
            db_query("UPDATE articles SET stock_global = stock_global + ?, prix_unitaire = CASE WHEN ? > 0 THEN ? ELSE prix_unitaire END WHERE id=?",
                [$qte, $prix_unit, $prix_unit, $article_id]);
            // La marchandise reçue entre physiquement au dépôt choisi : sans ce
            // crédit, le stock central montait mais le dépôt restait inchangé,
            // et la Distribution suivante ne trouvait rien à sortir.
            if ($depot_id) {
                db_query("INSERT INTO stock_site (article_id,site_id,quantite) VALUES (?,?,?)
                          ON DUPLICATE KEY UPDATE quantite = quantite + VALUES(quantite)",
                    [$article_id, $depot_id, $qte]);
            }

            // Enregistrer mouvement
            $new_stock = (int)db_fetch_value("SELECT stock_global FROM articles WHERE id=?", [$article_id]);
            if ((bool)db_fetch_value("SELECT (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='mouvements_stock') > 0")) {
                db_query(
                    "INSERT INTO mouvements_stock (article_id,site_id,type_mouvement,quantite,solde_apres,reference,notes,created_by)
                     VALUES (?,?,?,?,?,?,?,?)",
                    [$article_id, $depot_id ?: null, 'reception_fourn', $qte, $new_stock, $fourn.' '.$bon, $notes, $user['id']]
                );
            }

            audit_log($user['id'], 'CREATE', 'articles', $article_id,
                "Réception $qte {$article['unite']}(s) de {$article['libelle']} au dépôt $depot_nom (fournisseur: $fourn)");
            db_commit();
            json_response(true, "Réception de $qte {$article['unite']}(s) enregistrée" . ($depot_nom !== '' ? " au dépôt $depot_nom" : '') . ". Stock central : $new_stock.");
        } catch (Exception $e) {
            db_rollback();
            json_response(false, 'Erreur : ' . $e->getMessage());
        }
    }

    // ── DISTRIBUTION (sortie stock vers site)
    if ($action === 'distribution') {
        require_permission('consommables', 'can_create');
        $article_id = (int)($_POST['article_id'] ?? 0);
        $site_id    = (int)($_POST['site_id']     ?? 0);
        $qte        = (int)($_POST['quantite']    ?? 0);
        $prix_unit  = (int)($_POST['prix_unitaire'] ?? 0);
        $date_liv   = trim($_POST['date_livraison'] ?? date('Y-m-d'));
        $bl         = trim($_POST['bon_livraison']  ?? '');
        $notes      = trim($_POST['notes']          ?? '');

        if (!$article_id || !$site_id || $qte <= 0)
            json_response(false, 'Article, site et quantité (> 0) obligatoires.');
        $d_ok = DateTime::createFromFormat('!Y-m-d', $date_liv);
        if (!$d_ok || $d_ok->format('Y-m-d') !== $date_liv) json_response(false, 'Date invalide.');
        if ($date_liv > date('Y-m-d')) json_response(false, 'La date ne peut pas être dans le futur.');
        if ($prix_unit < 0) json_response(false, 'Le prix ne peut pas être négatif.');

        $article = db_fetch_one("SELECT * FROM articles WHERE id=?", [$article_id]);
        if (!$article) json_response(false, 'Article introuvable.');
        // Destinataire : un site actif, jamais un dépôt (magasin / entrepôt) —
        // le stock central est la somme de leurs stocks, une « distribution »
        // vers l'un d'eux le ferait baisser sans que rien ne sorte.
        $site_dest = db_fetch_one("SELECT type, actif FROM sites WHERE id=?", [$site_id]);
        if (!$site_dest || !(int)$site_dest['actif']) json_response(false, 'Site introuvable ou inactif.');
        if (in_array($site_dest['type'], ['magasin', 'entrepot'], true))
            json_response(false, "Un magasin ou un entrepôt ne peut pas être destinataire d'une distribution (utilisez un ajustement ou une commande interne).");
        if ($article['stock_global'] < $qte)
            json_response(false, "Stock insuffisant. Disponible : {$article['stock_global']} {$article['unite']}(s).");

        $upload_bl = upload_document('fichier_bl', 'bl', 'bl_art_'.$article_id.'_site_'.$site_id, true);
        if (!$upload_bl['success']) json_response(false, $upload_bl['message']);

        db_begin();
        try {
            // Stock relu sous verrou : le contrôle d'avant la transaction ne
            // protège pas de deux distributions simultanées.
            $sg = (int)db_fetch_value("SELECT stock_global FROM articles WHERE id=? FOR UPDATE", [$article_id]);
            if ($sg < $qte) {
                db_rollback();
                json_response(false, "Stock insuffisant. Disponible : $sg {$article['unite']}(s).");
            }
            $num_dist = 'DS-'.date('Ymd').'-'.str_pad(rand(1,999),3,'0',STR_PAD_LEFT);

            // compat legacy livraisons_consommables
            $has_lc = (bool)db_fetch_value("SELECT (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='livraisons_consommables') > 0")
                // Même garde que pour la réception : clé étrangère vers `consommables`.
                && (bool)db_fetch_value("SELECT COUNT(*) FROM consommables WHERE id=?", [$article_id]);
            if ($has_lc) {
                db_query(
                    "INSERT INTO livraisons_consommables (consommable_id,site_id,type_mouvement,quantite,prix_unitaire,prix_total,date_livraison,bon_livraison,fichier_bl,notes,created_by)
                     VALUES (?,?,'distribution',?,?,?,?,?,?,?,?)",
                    [$article_id,$site_id,$qte,$prix_unit,$qte*$prix_unit,$date_liv,$bl,$upload_bl['filename'],$notes,$user['id']]
                );
                $liv_id = (int)db_last_id();
            }

            // Nouvelle table distributions_site
            $has_ds = (bool)db_fetch_value("SELECT (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='distributions_site') > 0");
            $dist_id = null;
            if ($has_ds) {
                db_query(
                    "INSERT INTO distributions_site (numero_distribution,site_id,date_distribution,statut,notes,fichier_bl,created_by,expedie_at)
                     VALUES (?,?,?,'en_cours_livraison',?,?,?,NOW())",
                    [$num_dist,$site_id,$date_liv,$notes,$upload_bl['filename'],$user['id']]
                );
                $dist_id = (int)db_last_id();
                db_query(
                    "INSERT INTO distribution_lignes (distribution_id,article_id,libelle,quantite_envoyee,unite,statut)
                     VALUES (?,?,?,?,?,'en_cours_livraison')",
                    [$dist_id,$article_id,$article['libelle'],$qte,$article['unite']]
                );
            }

            // Stock global -
            db_query("UPDATE articles SET stock_global = stock_global - ? WHERE id=?", [$qte, $article_id]);
            // …et la même quantité sort physiquement du magasin (même règle
            // que l'expédition d'une commande, pages/commandes.php). Un
            // manque n'est pas bloquant : il est signalé dans l'audit.
            $deb = ach_debiter_stock_magasin($article_id, $qte);
            // Ce que le magasin ne couvre pas sort de l'entrepôt (le stock central
            // comptant les deux) ; sans cela le stock central baissait sans que
            // l'entrepôt bouge.
            $deb['manquant'] = _art_debiter_entrepot($article_id, (int)$deb['manquant']);
            // Stock site + — sauf le matériel et outillage industriel et les
            // consommables informatiques, qui deviennent des équipements
            // (opérationnels / informatiques) du site, une fiche par unité.
            $equip_op = art_categorie_equipement($article_id) !== null;
            if ($equip_op) {
                $nums_op = art_creer_equipements($article_id, $site_id, $qte, (int)$user['id'], "Distribution depuis la page Articles");
            } else {
                db_query("INSERT INTO stock_site (article_id,site_id,quantite) VALUES (?,?,?) ON DUPLICATE KEY UPDATE quantite = quantite + VALUES(quantite)",
                    [$article_id,$site_id,$qte]);
            }

            // Réception site en_attente
            db_query(
                "INSERT INTO receptions_site (site_id,type_reception,consommable_id,quantite,date_reception,statut,created_by)
                 VALUES (?,?,?,?,?,?,?)",
                [$site_id,'consommable',$article_id,$qte,$date_liv,'en_attente',$user['id']]
            );

            // Mouvement stock
            $new_stock = (int)db_fetch_value("SELECT stock_global FROM articles WHERE id=?", [$article_id]);
            if ((bool)db_fetch_value("SELECT (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='mouvements_stock') > 0")) {
                db_query(
                    "INSERT INTO mouvements_stock (article_id,site_id,type_mouvement,quantite,solde_apres,reference,notes,created_by)
                     VALUES (?,?,?,?,?,?,?,?)",
                    [$article_id,$site_id,'distribution',$qte,$new_stock,$bl,$notes,$user['id']]
                );
            }

            // Alerte stock bas
            if ($new_stock <= $article['seuil_alerte']) {
                notif_create('stock_bas', "⚠️ Stock bas — {$article['libelle']}",
                    "Stock restant : $new_stock {$article['unite']}(s) (seuil : {$article['seuil_alerte']}).",
                    null, '/pages/articles.php', false);
            }
            audit_log($user['id'], 'CREATE', 'articles', $article_id,
                "Distribution $qte {$article['unite']}(s) → site:$site_id (BL:{$upload_bl['filename']})"
                . ($deb['manquant'] > 0 ? " — {$deb['manquant']} non couvert(s) par les stocks magasin et entrepôt" : ''));
            db_commit();
            json_response(true, "Distribution de $qte {$article['unite']}(s) enregistrée. Stock restant : $new_stock."
                . ($equip_op ? " Équipements créés sur le site : " . count($nums_op) . '.' : ''));
        } catch (Exception $e) {
            db_rollback();
            json_response(false, 'Erreur : ' . $e->getMessage());
        }
    }

    // ── GET ONE
    if ($action === 'get_article') {
        $id  = (int)($_POST['id'] ?? 0);
        $row = db_fetch_one("SELECT * FROM articles WHERE id=?", [$id]);
        if (!$row) json_response(false, 'Introuvable.');
        $row['stock_par_site'] = db_fetch_all(
            "SELECT ss.quantite, s.nom AS site_nom, s.id AS site_id
             FROM stock_site ss JOIN sites s ON s.id=ss.site_id
             WHERE ss.article_id=? ORDER BY s.nom", [$id]
        );
        $row['receptions'] = db_fetch_all(
            "SELECT r.date_reception, r.quantite, r.prix_unitaire,
                    r.fournisseur, r.numero_bon, CONCAT(u.prenom,' ',u.nom) AS agent
             FROM receptions_consommables r
             LEFT JOIN users u ON u.id=r.created_by
             WHERE r.consommable_id=? ORDER BY r.date_reception DESC LIMIT 8", [$id]
        );
        $row['distributions'] = db_fetch_all(
            "SELECT lc.date_livraison, lc.quantite, s.nom AS site,
                    lc.bon_livraison, CONCAT(u.prenom,' ',u.nom) AS agent
             FROM livraisons_consommables lc
             JOIN sites s ON s.id=lc.site_id
             LEFT JOIN users u ON u.id=lc.created_by
             WHERE lc.consommable_id=? AND lc.type_mouvement='distribution'
             ORDER BY lc.date_livraison DESC LIMIT 8", [$id]
        );
        json_response(true, '', $row);
    }

    // ── AJUSTEMENT STOCK
    // ── SORTIE SITE — consommation, perte ou casse sur un site, saisie par
    //    son coordinateur (qui n'a pas le droit d'ajuster). Sans cet écran,
    //    le stock d'un site ne faisait que monter à chaque réception.
    if ($action === 'sortie_site') {
        $coord_sortie = $role_slug === 'coordinateur_site';
        if (!$coord_sortie) require_permission('consommables', 'can_update');
        $article_id = (int)($_POST['article_id'] ?? 0);
        // Le coordinateur ne sort que du stock de SON site.
        $site_id    = $coord_sortie ? (int)($user['site_id'] ?? 0) : (int)($_POST['site_id'] ?? 0);
        $qte        = (int)($_POST['quantite'] ?? 0);
        $motif      = trim($_POST['motif'] ?? '');
        $note       = trim($_POST['note'] ?? '');
        $motifs_ok  = ['consommation' => 'Consommation', 'perte' => 'Perte', 'casse' => 'Casse / détérioration', 'autre' => 'Autre'];
        if (!$article_id || !$site_id) json_response(false, 'Article et site obligatoires.');
        if ($qte <= 0) json_response(false, 'Quantité (> 0) obligatoire.');
        if (!isset($motifs_ok[$motif])) json_response(false, 'Motif obligatoire.');
        if ($motif === 'autre' && $note === '') json_response(false, 'Précisez le motif.');
        $article = db_fetch_one("SELECT id, libelle, unite FROM articles WHERE id=?", [$article_id]);
        if (!$article) json_response(false, 'Article introuvable.');

        db_begin();
        try {
            $dispo = (int)(db_fetch_value(
                "SELECT quantite FROM stock_site WHERE article_id=? AND site_id=? FOR UPDATE",
                [$article_id, $site_id]) ?? 0);
            if ($dispo < $qte) {
                db_rollback();
                json_response(false, "Stock insuffisant sur le site : $dispo {$article['unite']}(s) disponible(s).");
            }
            db_query("UPDATE stock_site SET quantite = quantite - ? WHERE article_id=? AND site_id=?",
                [$qte, $article_id, $site_id]);
            // Le stock central n'agrège que les dépôts (magasin et entrepôt) :
            // il ne bouge que si la sortie se fait dans l'un d'eux.
            if (_art_est_depot($site_id)) {
                db_query("UPDATE articles SET stock_global = GREATEST(0, stock_global - ?) WHERE id=?", [$qte, $article_id]);
            }
            $libelle_motif = $motifs_ok[$motif] . ($note !== '' ? " — $note" : '');
            db_query(
                "INSERT INTO mouvements_stock (article_id,site_id,type_mouvement,quantite,solde_apres,reference,notes,created_by)
                 VALUES (?,?,'sortie',?,?,?,?,?)",
                [$article_id, $site_id, $qte, $dispo - $qte, $motifs_ok[$motif], $libelle_motif, $user['id']]
            );
            audit_log($user['id'], 'UPDATE', 'articles', $article_id,
                "Sortie site:$site_id de $qte {$article['unite']}(s) de {$article['libelle']} ($libelle_motif)");
            db_commit();
            json_response(true, "Sortie de $qte {$article['unite']}(s) enregistrée. Reste sur le site : " . ($dispo - $qte) . '.');
        } catch (Exception $e) {
            db_rollback();
            json_response(false, 'Erreur : ' . $e->getMessage());
        }
    }

    // ── FUSIONNER deux fiches du même article (doublon créé avant le contrôle
    //    des libellés) : tout ce qui vise la fiche en double passe sur celle
    //    qu'on garde (stock par dépôt et par site additionné, commandes,
    //    mouvements, réceptions, distributions, achats), puis la fiche en
    //    double est supprimée. Administration seulement.
    if ($action === 'fusionner_article') {
        if (!in_array($role_slug, ['admin', 'superadmin'], true)) json_response(false, 'Accès refusé.');
        $src_id   = (int)($_POST['source_id'] ?? 0);
        $cible_id = (int)($_POST['cible_id']  ?? 0);
        if (!$src_id || !$cible_id || $src_id === $cible_id) json_response(false, 'Choisissez la fiche à garder, différente de celle-ci.');
        $src   = db_fetch_one("SELECT * FROM articles WHERE id=?", [$src_id]);
        $cible = db_fetch_one("SELECT * FROM articles WHERE id=?", [$cible_id]);
        if (!$src || !$cible) json_response(false, 'Article introuvable.');
        if ($src['unite'] !== $cible['unite'])
            json_response(false, "Unités différentes ({$src['unite']} / {$cible['unite']}) : les quantités ne s'additionnent pas. Alignez d'abord l'unité des deux fiches.");
        db_begin();
        try {
            $bilan = [];
            // Tables à une ligne par article et par site / département : quantités additionnées.
            foreach (['stock_site' => 'site_id', 'stock_departement' => 'departement_id'] as $t => $k) {
                if (!db_fetch_value("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?", [$t])) continue;
                $n = 0;
                foreach (db_fetch_all("SELECT $k AS k, quantite FROM $t WHERE article_id=? FOR UPDATE", [$src_id]) as $r) {
                    db_query("INSERT INTO $t (article_id,$k,quantite) VALUES (?,?,?)
                              ON DUPLICATE KEY UPDATE quantite = quantite + VALUES(quantite)",
                        [$cible_id, (int)$r['k'], (int)$r['quantite']]);
                    $n++;
                }
                db_query("DELETE FROM $t WHERE article_id=?", [$src_id]);
                if ($n) $bilan[] = "$t:$n";
            }
            // Toute autre colonne article_id de la base, plus les anciennes
            // colonnes consommable_id qui reçoivent un id d'article.
            $cols = array_map(fn($t) => [$t, 'article_id'], array_column(db_fetch_all(
                // MySQL renvoie les colonnes d'information_schema en majuscules : alias obligatoire.
                "SELECT c.table_name AS table_name FROM information_schema.columns c
                   JOIN information_schema.tables t ON t.table_schema = c.table_schema AND t.table_name = c.table_name
                  WHERE c.table_schema = DATABASE() AND c.column_name='article_id' AND t.table_type='BASE TABLE'
                    AND c.table_name NOT IN ('stock_site','stock_departement')"), 'table_name'));
            foreach (['livraisons_consommables', 'receptions_site'] as $t)
                if (db_colonne_existe($t, 'consommable_id')) $cols[] = [$t, 'consommable_id'];
            foreach ($cols as [$t, $c]) {
                $n = db_query("UPDATE $t SET $c=? WHERE $c=?", [$cible_id, $src_id])->rowCount();
                if ($n) $bilan[] = "$t:$n";
            }
            db_query("UPDATE articles SET stock_global = stock_global + ? WHERE id=?", [(int)$src['stock_global'], $cible_id]);
            db_query("DELETE FROM articles WHERE id=?", [$src_id]);
            audit_log($user['id'], 'UPDATE', 'articles', $cible_id,
                "Fusion de l'article {$src['code']} — {$src['libelle']} (id $src_id) dans {$cible['code']} — {$cible['libelle']}"
                . ($bilan ? ' : ' . implode(', ', $bilan) : ''), $src);
            db_commit();
        } catch (Throwable $e) {
            db_rollback();
            json_response(false, 'Fusion annulée, rien n\'a changé : ' . $e->getMessage());
        }
        json_response(true, "« {$src['code']} » est fusionné dans « {$cible['code']} » : stock, commandes et historique sont maintenant sur cette fiche.");
    }

    if ($action === 'ajustement') {
        require_permission('consommables', 'can_update');
        $article_id = (int)($_POST['article_id'] ?? 0);
        $site_id    = (int)($_POST['site_id']     ?? 0);
        $new_qte    = (int)($_POST['new_qte']     ?? 0);
        $motif      = trim($_POST['motif']        ?? '');
        if (!$article_id || !$site_id) json_response(false, 'Article et site obligatoires.');
        if ($new_qte < 0) json_response(false, 'La quantité ne peut pas être négative.');
        if (!db_fetch_value("SELECT COUNT(*) FROM articles WHERE id=?", [$article_id])) json_response(false, 'Article introuvable.');
        if (!db_fetch_value("SELECT COUNT(*) FROM sites WHERE id=?", [$site_id])) json_response(false, 'Site introuvable.');
        db_begin();
        try {
            // Ancienne quantité lue sous verrou : l'écart reporté sur le stock
            // central doit venir de la valeur réellement remplacée.
            $old_qte = (int)(db_fetch_value(
                "SELECT quantite FROM stock_site WHERE article_id=? AND site_id=? FOR UPDATE",
                [$article_id, $site_id]) ?? 0);
            $diff = $new_qte - $old_qte;
            db_query("INSERT INTO stock_site (article_id,site_id,quantite) VALUES (?,?,?) ON DUPLICATE KEY UPDATE quantite=VALUES(quantite)",
                [$article_id,$site_id,$new_qte]);
            // Un site terrain n'entre pas dans le stock central.
            if (_art_est_depot($site_id))
                db_query("UPDATE articles SET stock_global = GREATEST(0, stock_global + ?) WHERE id=?", [$diff, $article_id]);
            db_query(
                "INSERT INTO mouvements_stock (article_id,site_id,type_mouvement,quantite,solde_apres,reference,notes,created_by)
                 VALUES (?,?,'ajustement',?,?,?,?,?)",
                [$article_id, $site_id, $diff, $new_qte, 'Ajustement', "$old_qte → $new_qte" . ($motif !== '' ? " ($motif)" : ''), $user['id']]);
            audit_log($user['id'],'UPDATE','articles',$article_id,
                "Ajustement site:$site_id : $old_qte → $new_qte ($motif)");
            db_commit();
            json_response(true, 'Stock ajusté.');
        } catch (Exception $e) { db_rollback(); json_response(false, 'Erreur : '.$e->getMessage()); }
    }

    json_response(false, 'Action inconnue.');
}

// ============================================================
//  DONNÉES
// ============================================================
$is_coord   = $role_slug === 'coordinateur_site';
$site_force = ($is_coord && $user['site_id']) ? (int)$user['site_id'] : 0;
$depots_reception = _art_depots_reception();
// Fusion des doublons (administration) : toutes les fiches, pour choisir celle à garder.
$peut_fusionner = in_array($role_slug, ['admin', 'superadmin'], true);
$art_fusion = $peut_fusionner
    ? array_map(fn($a) => ['id' => (int)$a['id'], 'code' => $a['code'], 'libelle' => $a['libelle'], 'unite' => $a['unite'],
                           'cle' => _art_cle_libelle($a['libelle'])],
                db_fetch_all("SELECT id, code, libelle, unite FROM articles ORDER BY libelle, code"))
    : [];

$search   = trim($_GET['q']       ?? '');
$f_alerte = (int)($_GET['alerte'] ?? 0);
$f_type   = trim($_GET['type']    ?? '');
// Filtre site manuel (superviseur achat, etc.) — remplace l'ancien écran
// « Stock magasin » d'Achats, jamais consulté en pratique : au lieu d'un
// écran séparé, un site (magasin ou non) se choisit ici, et le nombre
// affiché sur chaque carte devient alors sa quantité sur CE site plutôt
// que le stock central agrégé.
$f_site      = $site_force ?: (int)($_GET['site'] ?? 0);
// Sortie de stock (consommation, perte, casse) sur le site affiché : le
// coordinateur sur son site, ou un gestionnaire qui a filtré un site.
$peut_sortir = $f_site && ($site_force || can('consommables', 'can_update'));
$where = ['1=1']; $params = [];
if ($search)   { $where[] = '(a.code LIKE ? OR a.libelle LIKE ?)'; $s="%$search%"; $params=[$s,$s]; }
if ($f_alerte) { $where[] = 'a.stock_global <= a.seuil_alerte'; }
if ($f_type)   { $where[] = 'a.type_article=?'; $params[] = $f_type; }
if ($f_site) {
    $where[] = 'EXISTS (SELECT 1 FROM stock_site ss WHERE ss.article_id=a.id AND ss.site_id=?)';
    $params[] = $f_site;
}
$wsql = implode(' AND ', $where);

$articles_list = db_fetch_all(
    "SELECT a.*,
            COUNT(DISTINCT ss.site_id) AS nb_sites,
            COALESCE(ss_f.quantite, 0) AS stock_site_filtre,
            COALESCE((SELECT SUM(quantite) FROM receptions_consommables r
                      WHERE r.consommable_id=a.id
                        AND r.date_reception >= (CURRENT_DATE - INTERVAL 30 DAY)),0) AS receptions_30j,
            COALESCE((SELECT SUM(quantite) FROM livraisons_consommables l
                      WHERE l.consommable_id=a.id AND l.type_mouvement='distribution'
                        AND l.date_livraison >= (CURRENT_DATE - INTERVAL 30 DAY)),0) AS distributions_30j
     FROM articles a
     LEFT JOIN stock_site ss ON ss.article_id=a.id
     LEFT JOIN stock_site ss_f ON ss_f.article_id=a.id AND ss_f.site_id=?
     WHERE $wsql GROUP BY a.id, ss_f.quantite ORDER BY a.type_article, a.libelle",
    array_merge([$f_site ?: 0], $params)
);

$sites_list  = db_fetch_all("SELECT id,nom,type FROM sites WHERE actif=1 ORDER BY nom");
$familles_achat = db_fetch_all("SELECT id, code, libelle FROM familles_achat WHERE actif=1 ORDER BY libelle");

// Saisie libre (hors référentiel) au magasin : lignes FEB sans article_id,
// jamais présentes dans stock_site — reprise de l'ancien écran Achats
// « Stock magasin », visible seulement pour qui suit les achats.
$lignes_libres = [];
if (can('achats_suivi', 'can_read')) {
    $where_libre  = ["fl.article_id IS NULL", "NOT (fl.type_achat <=> 'DAI')", "(fs.quantite_recue - fs.quantite_expediee) > 0", "s.type = 'magasin'"];
    $params_libre = [];
    if ($f_site)  { $where_libre[] = 'fs.site_id = ?'; $params_libre[] = $f_site; }
    if ($search)  { $where_libre[] = 'fl.designation LIKE ?'; $params_libre[] = '%' . $search . '%'; }
    $lignes_libres = db_fetch_all(
        "SELECT f.numero AS feb_numero, fl.designation, fl.unite, s.nom AS site_nom,
                (fs.quantite_recue - fs.quantite_expediee) AS quantite_magasin
         FROM feb_suivi fs
         JOIN feb_lignes fl ON fl.id = fs.feb_ligne_id
         JOIN feb f         ON f.id  = fs.feb_id
         JOIN sites s       ON s.id = fs.site_id
         WHERE " . implode(' AND ', $where_libre) . "
         ORDER BY f.numero",
        $params_libre
    );
}

$kpi_total   = count($articles_list);
$kpi_alertes = count(array_filter($articles_list, fn($a) => $a['stock_global'] <= $a['seuil_alerte']));

// Valorisation (quantité × prix_unitaire) — reprise de l'ancien écran Achats
// « Stock magasin » (fusionné ici le 2026-08-26, cf. commit 345f164), qui
// avait ajouté cette colonne un jour avant la fusion sans qu'elle soit
// reportée. Même calcul que Stock par département : $stock_affiche suit le
// même filtre site que l'affichage des cartes ci-dessous.
$total_valorisation = 0;
foreach ($articles_list as $a) {
    $qte = $f_site ? (int)$a['stock_site_filtre'] : (int)$a['stock_global'];
    $total_valorisation += $qte * (int)($a['prix_unitaire'] ?? 0);
}
$kpi_receptions_mois = (int)db_fetch_value("SELECT COALESCE(SUM(quantite),0) FROM receptions_consommables WHERE date_reception >= DATE_FORMAT(CURRENT_DATE,'%Y-%m-01')");
$kpi_distrib_mois    = (int)db_fetch_value("SELECT COALESCE(SUM(quantite),0) FROM livraisons_consommables WHERE type_mouvement='distribution' AND date_livraison >= DATE_FORMAT(CURRENT_DATE,'%Y-%m-01')");

include __DIR__ . '/../templates/header.php';
?>
<style>
.art-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:14px;margin-bottom:24px}
.art-card{background:white;border:1.5px solid var(--border);border-radius:14px;overflow:hidden;transition:box-shadow .2s,transform .2s;cursor:pointer}
.art-card:hover{box-shadow:0 6px 24px rgba(0,0,0,.09);transform:translateY(-2px)}
.art-card.alerte{border-left:4px solid var(--danger)}
.art-card.warning{border-left:4px solid var(--warning)}
.ac-header{padding:13px 15px;border-bottom:1px solid var(--border);display:flex;align-items:center;gap:10px}
.ac-type-badge{padding:2px 8px;border-radius:20px;font-size:12px;font-weight:700;background:var(--primary-l);color:var(--primary-d)}
.ac-code{width:42px;height:42px;border-radius:10px;background:linear-gradient(135deg,#06033A,#1B75BC);display:flex;align-items:center;justify-content:center;font-size:12px;font-weight:800;color:white;letter-spacing:.5px;text-align:center;padding:4px;flex-shrink:0}
.ac-info h4{font-size:13px;font-weight:700;color:var(--navy);margin-bottom:2px}
.ac-info span{font-size:12px;color:var(--muted)}
.ac-stock{padding:12px 15px;display:flex;align-items:center;gap:12px}
.ac-stock-num{font-size:26px;font-weight:800;color:var(--navy);line-height:1;font-family:'Plus Jakarta Sans',sans-serif}
.stock-bar{height:5px;background:var(--border);border-radius:3px;overflow:hidden;margin-top:4px}
.stock-fill{height:100%;border-radius:3px}
.ac-footer{padding:8px 15px;background:var(--tertiary);display:flex;align-items:center;justify-content:space-between;border-top:1px solid var(--border);font-size:11.5px}
.tabs{display:flex;border-bottom:1px solid var(--border);margin-bottom:20px;overflow-x:auto;gap:0}
/* Téléphone : chiffres clés sur deux colonnes au lieu de sortir de l'écran. */
@media(max-width:768px){.art-kpis{grid-template-columns:repeat(2,minmax(0,1fr))!important;gap:10px!important}.art-kpis>div{padding:12px!important;min-width:0}}
.tab-btn{padding:11px 18px;font-size:13px;font-weight:500;color:var(--muted);cursor:pointer;border-bottom:2px solid transparent;background:none;border-top:none;border-left:none;border-right:none;transition: background-color .15s, border-color .15s, color .15s, box-shadow .15s, transform .15s, opacity .15s;white-space:nowrap;font-family:'Manrope',sans-serif}
.tab-btn.active{color:var(--primary-d);border-bottom-color:var(--primary-d)}
.tab-pane{display:none}.tab-pane.active{display:block}
.modal-overlay{display:none;position:fixed;inset:0;z-index:500;background:rgba(10,22,40,.5);backdrop-filter:blur(4px);align-items:center;justify-content:center}
.modal-overlay.open{display:flex}
.modal{background:white;border-radius:16px;max-width:95vw;max-height:92vh;overflow-y:auto;animation:mIn .25s cubic-bezier(.22,1,.36,1)}
@keyframes mIn{from{opacity:0;transform:scale(.95)}to{opacity:1;transform:scale(1)}}
.mhdr{padding:18px 24px;border-bottom:1px solid var(--border);display:flex;align-items:center;justify-content:space-between;position:sticky;top:0;background:white;z-index:10}
.mhdr h3{font-size:16px;font-weight:700;font-family:'Plus Jakarta Sans',sans-serif}
.mclose{width:32px;height:32px;border-radius:8px;border:1px solid var(--border);background:none;cursor:pointer;font-size:16px;display:flex;align-items:center;justify-content:center}
.mbody{padding:22px}
.mfoot{padding:13px 22px;border-top:1px solid var(--border);display:flex;justify-content:flex-end;gap:10px;position:sticky;bottom:0;background:white}
.flux-badge{display:inline-flex;align-items:center;gap:4px;padding:3px 9px;border-radius:20px;font-size:12px;font-weight:700}
.flux-badge.reception{background:#e8f5e9;color:#2e7d32}
.flux-badge.distribution{background:#e3f2fd;color:#1565c0}
.flux-badge.sortie{background:#fff3e0;color:#b45309}
</style>

<!-- KPIs -->
<div class="art-kpis" style="display:grid;grid-template-columns:repeat(4,1fr);gap:14px;margin-bottom:22px">
  <?php foreach([
    ['ph-cube',       'Articles',       $kpi_total,                   '',             '#1B75BC', false],
    ['ph-warning',    'Alertes stock',  $kpi_alertes,                 'à réappro',    '#F87171', true],
    ['ph-arrow-down', 'Reçu ce mois',   fmt_number($kpi_receptions_mois), 'en stock', '#34D399', false],
    ['ph-arrow-up',   'Distribué',      fmt_number($kpi_distrib_mois),    'vs sites',  '#7C92FF', false],
  ] as [$ico,$lbl,$val,$sub,$col,$cliquable]): ?>
  <div<?= $cliquable ? ' onclick="filtrerAlertes()" role="button" tabindex="0" onkeydown="if(event.key===\'Enter\')filtrerAlertes()"' : '' ?>
       style="background:white;border:1.5px solid var(--border);border-radius:14px;padding:16px 20px;display:flex;align-items:center;gap:14px;border-top:3px solid <?= $col ?><?= $cliquable ? ';cursor:pointer' : '' ?>">
    <div style="width:44px;height:44px;border-radius:12px;background:var(--tertiary);display:flex;align-items:center;justify-content:center;flex-shrink:0">
      <i class="ph-duotone <?= $ico ?>" style="font-size:22px;color:<?= $col ?>"></i>
    </div>
    <div>
      <div style="font-size:24px;font-weight:800;color:var(--navy);line-height:1;font-family:'Plus Jakarta Sans',sans-serif"><?= $val ?></div>
      <div style="font-size:11.5px;color:var(--muted);margin-top:3px"><?= $lbl ?><?= $sub?" · $sub":'' ?></div>
    </div>
  </div>
  <?php endforeach; ?>
</div>

<!-- TABS -->
<div class="tabs" id="mainTabs">
  <button class="tab-btn active" onclick="showTab('stock',this)"><i class="ph-duotone ph-cube"></i> Stock articles</button>
  <?php if(can('consommables','can_create')): ?>
  <button class="tab-btn" onclick="showTab('reception',this)"><i class="ph-duotone ph-arrow-down"></i> Réception fournisseur</button>
  <button class="tab-btn" onclick="showTab('distribution',this)"><i class="ph-duotone ph-arrow-up"></i> Distribution site</button>
  <?php endif; ?>
  <button class="tab-btn" onclick="showTab('historique',this)"><i class="ph-duotone ph-list"></i> Historique</button>
</div>

<!-- ═══ TAB STOCK ═══ -->
<div class="tab-pane active" id="tab-stock">
  <div style="display:flex;gap:8px;margin-bottom:16px;flex-wrap:wrap;align-items:center">
    <div style="position:relative;flex:1;min-width:200px">
      <i class="ph-duotone ph-magnifying-glass" style="position:absolute;left:12px;top:50%;transform:translateY(-50%);color:var(--muted)"></i>
      <input type="text" id="searchQ" value="<?= h($search) ?>" placeholder="Rechercher un article…" aria-label="Rechercher un article"
        style="width:100%;padding:10px 14px 10px 38px;border:1.5px solid var(--border);border-radius:9px;font-size:13.5px;outline:none;font-family:'Manrope',sans-serif"
        oninput="filterArticles(this.value)">
    </div>
    <select id="filterType" onchange="filterArticles()" aria-label="Filtrer par type d'article"
      style="padding:10px 12px;border:1.5px solid var(--border);border-radius:9px;font-size:13px;background:white;outline:none;font-family:'Manrope',sans-serif">
      <option value="">Tous les types</option>
      <?php foreach($TYPES_ARTICLE as $k=>$l): ?>
      <option value="<?= $k ?>" <?= $f_type===$k?'selected':'' ?>><?= $l ?></option>
      <?php endforeach; ?>
    </select>
    <?php if (!$is_coord): ?>
    <select id="filterSite" onchange="filterBySite(this.value)" aria-label="Filtrer par site"
      style="padding:10px 12px;border:1.5px solid var(--border);border-radius:9px;font-size:13px;background:white;outline:none;font-family:'Manrope',sans-serif">
      <option value="">Tous les sites (stock central)</option>
      <?php foreach($sites_list as $s): ?>
      <option value="<?= $s['id'] ?>" <?= $f_site===(int)$s['id']?'selected':'' ?>><?= h($s['nom']) ?><?= $s['type']==='magasin'?' (magasin)':'' ?></option>
      <?php endforeach; ?>
    </select>
    <?php endif; ?>
    <label style="display:flex;align-items:center;gap:6px;font-size:13px;cursor:pointer;padding:9px 13px;border:1.5px solid var(--border);border-radius:9px;background:white">
      <input type="checkbox" id="alerteOnly" <?= $f_alerte?'checked':'' ?> onchange="filterArticles()">
      <i class="ph-duotone ph-warning" style="color:var(--warning-d)"></i> Alertes
    </label>
    <?php if(can('consommables','can_create')): ?>
    <button class="btn btn-primary" onclick="openMA()">
      <i class="ph-duotone ph-plus"></i> Nouvel article
    </button>
    <button class="btn btn-secondary" onclick="document.getElementById('modalImportArticles').style.display='flex'">
      <i class="ph-duotone ph-upload-simple"></i> Importer
    </button>
    <a href="?modele=1" class="btn btn-secondary" style="display:flex;align-items:center;gap:6px">
      <i class="ph-duotone ph-download-simple"></i> Modèle
    </a>
    <?php endif; ?>
  </div>

  <?php if($import_result): ?>
  <div class="alert alert-<?= $import_result['ok'] ? ($import_result['nb_err'] ? 'warning' : 'success') : 'danger' ?>" style="margin-bottom:14px">
    <?php if(!$import_result['ok']): ?>
      <i class="ph ph-x-circle" aria-hidden="true"></i> Import échoué : <?= h($import_result['erreur']) ?>
    <?php else: ?>
      <i class="ph ph-check-circle" aria-hidden="true"></i> Import terminé : <strong><?= $import_result['nb_ok'] ?></strong> article(s) traité(s).
      <?php if($import_result['nb_err']): ?>
        <strong><?= $import_result['nb_err'] ?></strong> ligne(s) ignorée(s) :
        <ul style="margin:8px 0 0;padding-left:20px">
          <?php foreach($import_result['erreurs'] as $err): ?><li><?= h($err) ?></li><?php endforeach; ?>
        </ul>
        <?php if($import_result['nb_err'] > count($import_result['erreurs'])): ?>
          <div style="margin-top:4px">… et <?= $import_result['nb_err'] - count($import_result['erreurs']) ?> autre(s).</div>
        <?php endif; ?>
      <?php endif; ?>
    <?php endif; ?>
  </div>
  <?php endif; ?>

  <?php if(can('consommables','can_create')): ?>
  <!-- MODAL IMPORT ARTICLES -->
  <div id="modalImportArticles" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.45);z-index:1000;align-items:center;justify-content:center;overflow-y:auto;padding:20px">
    <div style="background:white;border-radius:20px;padding:28px;width:500px;max-width:95vw;box-shadow:0 20px 60px rgba(0,0,0,.25)">
      <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px">
        <h3 style="font-family:'Plus Jakarta Sans',sans-serif;font-size:16px;font-weight:800;color:var(--navy)">Importer des articles</h3>
        <button onclick="document.getElementById('modalImportArticles').style.display='none'" style="background:none;border:none;font-size:22px;cursor:pointer"><i class="ph ph-x" aria-hidden="true"></i></button>
      </div>
      <p style="font-size:13px;color:var(--muted);margin-bottom:14px">
        Fichier Excel (.xlsx/.xls) ou CSV. Colonnes : Code, Libellé, Type article, Unité, Description, Seuil alerte, Prix unitaire, Famille, Site, Quantité site — téléchargez le modèle pour les exemples.
        Un code déjà existant est mis à jour (pas dupliqué). Site + Quantité <strong>remplacent</strong> le stock de ce site (ce n'est pas un ajout) — laissez les deux vides pour n'importer que le catalogue.
      </p>
      <form method="POST" enctype="multipart/form-data">
        <input type="file" name="fichier_import" accept=".xlsx,.xls,.csv" required class="form-control" style="margin-bottom:16px">
        <div style="display:flex;justify-content:flex-end;gap:10px">
          <button type="button" class="btn btn-secondary" onclick="document.getElementById('modalImportArticles').style.display='none'">Annuler</button>
          <button type="submit" class="btn btn-primary"><i class="ph ph-upload-simple" aria-hidden="true"></i> Importer</button>
        </div>
      </form>
    </div>
  </div>
  <?php endif; ?>

  <?php if (can('achats_suivi', 'can_read')): ?>
  <div class="ach-summary" style="margin-bottom:14px;font-size:13px;color:var(--muted)">
    <?= $kpi_total ?> article(s) — <strong style="color:var(--navy)"><?= fmt_number((float)$total_valorisation) ?> FCFA</strong> valorisés<?= $f_site ? '' : ' (stock central)' ?>
  </div>
  <?php endif; ?>

  <?php if ($is_coord && !$site_force): ?>
  <div class="alert alert-warning" style="margin-bottom:14px">Votre compte n'est rattaché à aucun site : les sorties de stock ne sont pas possibles.</div>
  <?php endif; ?>
  <div data-paginer="25" class="art-grid" id="artGrid">
  <?php foreach($articles_list as $a):
    // Un site est filtré : la carte montre sa quantité sur CE site plutôt
    // que le stock central agrégé (remplace l'ancien écran « Stock magasin »).
    $stock_affiche = $f_site ? (int)$a['stock_site_filtre'] : (int)$a['stock_global'];
    $ratio = $a['seuil_alerte']>0 ? $stock_affiche/$a['seuil_alerte'] : 2;
    $pct   = min(100, $ratio * 100);
    $cls   = $ratio<=0?'alerte':($ratio<=1?'warning':'');
    $fill  = $ratio<=0.5?'var(--danger)':($ratio<=1?'var(--warning)':'var(--success)');
  ?>
  <div class="art-card <?= $cls ?>" onclick="viewArticle(<?= $a['id'] ?>)"
       data-lib="<?= strtolower(h($a['libelle'])) ?>"
       data-type="<?= h($a['type_article']) ?>"
       data-alerte="<?= $cls?'1':'0' ?>">
    <div class="ac-header">
      <div class="ac-code"><?= h($a['code']) ?></div>
      <div class="ac-info" style="flex:1;min-width:0">
        <h4><?= h($a['libelle']) ?></h4>
        <div style="display:flex;gap:5px;align-items:center">
          <span class="ac-type-badge"><?= $TYPES_ARTICLE[$a['type_article']]??$a['type_article'] ?></span>
          <span style="font-size:12px;color:var(--muted)"><?= $UNITES[$a['unite']]??$a['unite'] ?></span>
        </div>
      </div>
      <?php if($ratio<=0): ?><span style="font-size:18px"><i class="ph ph-circle" aria-hidden="true"></i></span>
      <?php elseif($cls): ?><span style="font-size:18px"><i class="ph ph-circle" aria-hidden="true"></i></span>
      <?php endif; ?>
    </div>
    <div class="ac-stock">
      <div>
        <div class="ac-stock-num" style="color:<?= $ratio<=0?'var(--danger-d)':($ratio<=1?'var(--warning-d)':'var(--navy)') ?>">
          <?= fmt_number($stock_affiche) ?>
        </div>
        <div style="font-size:10.5px;color:var(--muted)"><?= $UNITES[$a['unite']]??$a['unite'] ?></div>
      </div>
      <div style="flex:1">
        <div style="display:flex;justify-content:space-between;font-size:12px;margin-bottom:3px">
          <span style="color:var(--muted)">Seuil : <?= $a['seuil_alerte'] ?></span>
          <span style="color:<?= $cls?'var(--danger-d)':'var(--success-d)' ?>;font-weight:700"><?= round($pct) ?>%</span>
        </div>
        <div class="stock-bar"><div class="stock-fill" style="width:<?= $pct ?>%;background:<?= $fill ?>"></div></div>
        <div style="font-size:12px;color:var(--muted);margin-top:3px;display:flex;gap:8px">
          <?php if($a['receptions_30j']>0): ?><span>+<?= fmt_number($a['receptions_30j']) ?> reçus</span><?php endif; ?>
          <?php if($a['distributions_30j']>0): ?><span>-<?= fmt_number($a['distributions_30j']) ?> distrib.</span><?php endif; ?>
        </div>
      </div>
    </div>
    <div class="ac-footer">
      <span style="color:var(--muted)">Seuil : <?= $a['seuil_alerte'] ?></span>
      <?php if(!empty($a['prix_unitaire'])&&$a['prix_unitaire']>0): ?>
      <span style="font-weight:700;color:var(--primary-d)"><?= fmt_number($a['prix_unitaire']) ?> FCFA/<?= $a['unite'] ?></span>
      <?php endif; ?>
    </div>
    <?php if ($peut_sortir && $stock_affiche > 0): ?>
    <div style="margin-top:8px;text-align:right">
      <button type="button" class="btn btn-secondary btn-sm"
        onclick="event.stopPropagation();ouvrirSortie(<?= (int)$a['id'] ?>, <?= h(json_encode($a['libelle'])) ?>, <?= $stock_affiche ?>, <?= h(json_encode($UNITES[$a['unite']]??$a['unite'])) ?>)">
        <i class="ph ph-arrow-up-right" aria-hidden="true"></i> Sortie
      </button>
    </div>
    <?php endif; ?>
    <?php if (can('achats_suivi', 'can_read') && !empty($a['prix_unitaire']) && $a['prix_unitaire']>0): ?>
    <div class="ac-footer" style="border-top:1px dashed var(--border);padding-top:6px;margin-top:2px">
      <span style="color:var(--muted)">Valorisation</span>
      <span style="font-weight:700;color:var(--navy)"><?= fmt_number($stock_affiche * (int)$a['prix_unitaire']) ?> FCFA</span>
    </div>
    <?php endif; ?>
  </div>
  <?php endforeach; ?>
  <?php if(empty($articles_list)): ?>
  <div style="grid-column:1/-1;text-align:center;padding:60px;color:var(--muted)">
    <i class="ph-duotone ph-cube" style="font-size:48px;color:var(--border)"></i>
    <p style="margin-top:12px">Aucun article trouvé.</p>
  </div>
  <?php endif; ?>
  </div>

  <?php if (can('achats_suivi', 'can_read') && !empty($lignes_libres)): ?>
  <div class="card" style="margin-top:20px">
    <div class="card-header"><h3><i class="ph-duotone ph-note"></i> Saisie libre (hors référentiel)</h3></div>
    <div class="card-body" style="padding:0">
      <div style="overflow-x:auto">
      <table class="ach-table cartes-tel" style="width:100%;border-collapse:collapse;font-size:13px">
        <thead><tr>
          <th data-carte="titre" style="background:#f8fafc;color:var(--muted);font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;padding:10px 14px;text-align:left;border-bottom:1px solid var(--border)">FEB</th>
          <th style="background:#f8fafc;color:var(--muted);font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;padding:10px 14px;text-align:left;border-bottom:1px solid var(--border)">Désignation</th>
          <th style="background:#f8fafc;color:var(--muted);font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;padding:10px 14px;text-align:left;border-bottom:1px solid var(--border)">Site</th>
          <th style="background:#f8fafc;color:var(--muted);font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;padding:10px 14px;text-align:left;border-bottom:1px solid var(--border)">Quantité</th>
        </tr></thead>
        <tbody>
          <?php foreach($lignes_libres as $ll): ?>
          <tr>
            <td style="padding:10px 14px;border-bottom:1px solid var(--border);font-family:monospace;color:var(--muted)"><?= h($ll['feb_numero']) ?></td>
            <td style="padding:10px 14px;border-bottom:1px solid var(--border)"><?= h($ll['designation']) ?></td>
            <td style="padding:10px 14px;border-bottom:1px solid var(--border)"><?= h($ll['site_nom']) ?></td>
            <td style="padding:10px 14px;border-bottom:1px solid var(--border);font-weight:700"><?= fmt_number($ll['quantite_magasin']) ?> <?= h($ll['unite'] ?: '') ?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      </div>
    </div>
  </div>
  <?php endif; ?>
</div>

<!-- ═══ TAB RÉCEPTION ═══ -->
<div class="tab-pane" id="tab-reception">
  <div style="max-width:580px">
    <div class="alert alert-info" style="margin-bottom:20px">
      <i class="ph-duotone ph-arrow-down"></i>
      <strong>Réception fournisseur</strong> — Enregistrez les livraisons reçues du fournisseur, au magasin ou à l'entrepôt. Le stock central augmente.
    </div>
    <div class="card">
      <div class="card-header"><h3><i class="ph-duotone ph-arrow-down"></i> Nouvelle réception</h3></div>
      <div class="card-body">
        <div id="recAlert"></div>
        <div class="form-group"><label>Article *</label>
          <select class="form-control" id="recArt" onchange="updStockActuel('rec')">
            <option value="">— Sélectionner —</option>
            <?php foreach($articles_list as $a): ?>
            <option value="<?= $a['id'] ?>"
                    data-unite="<?= $a['unite'] ?>"
                    data-stock="<?= $a['stock_global'] ?>"
                    data-prix="<?= $a['prix_unitaire']??0 ?>">
              [<?= h($a['code']) ?>] <?= h($a['libelle']) ?> (stock: <?= $a['stock_global'] ?> <?= $a['unite'] ?>)
            </option>
            <?php endforeach; ?>
          </select>
        </div>
        <?php if(count($depots_reception) > 1): ?>
        <div class="form-group"><label>Dépôt de réception *</label>
          <select class="form-control" id="recDepot">
            <?php foreach($depots_reception as $d): ?>
            <option value="<?= (int)$d['id'] ?>"><?= h($d['nom']) ?> (<?= $d['type'] === 'magasin' ? 'magasin' : 'entrepôt' ?>)</option>
            <?php endforeach; ?>
          </select>
          <div style="font-size:12px;color:var(--muted);margin-top:4px">Le dépôt où le fournisseur livre : la quantité entre dans son stock.</div>
        </div>
        <?php endif; ?>
        <div id="recStockInfo" style="display:none;margin-bottom:14px">
          <div style="padding:12px;border-radius:9px;background:var(--tertiary);border:1px solid var(--border);display:flex;align-items:center;gap:12px" id="recStockIndicator">
            <div style="font-size:22px;font-weight:800;color:var(--navy);font-family:'Plus Jakarta Sans',sans-serif" id="recStockVal">0</div>
            <div>
              <div style="font-size:12px;color:var(--muted);font-weight:600">Stock actuel</div>
              <div style="font-size:12px" id="recStockMsg"></div>
            </div>
          </div>
        </div>
        <div class="form-row cols-2">
          <div class="form-group"><label>Quantité reçue *</label>
            <input type="number" class="form-control" id="recQte" min="1" step="1" placeholder="0">
          </div>
          <div class="form-group"><label>Prix unitaire (FCFA)</label>
            <input type="number" class="form-control" id="recPrix" min="0" step="1" placeholder="0">
          </div>
        </div>
        <div class="form-row cols-2">
          <div class="form-group"><label>Date de réception</label>
            <input type="date" class="form-control" id="recDate" value="<?= date('Y-m-d') ?>">
          </div>
          <div class="form-group"><label>Fournisseur</label>
            <input type="text" class="form-control" id="recFourn" placeholder="Nom du fournisseur">
          </div>
        </div>
        <div class="form-group"><label>N° bon de livraison fournisseur</label>
          <input type="text" class="form-control" id="recBon" placeholder="BLF-2025-001">
        </div>
        <div class="form-group"><label>Notes</label>
          <textarea class="form-control" id="recNotes" rows="2" placeholder="Remarques…"></textarea>
        </div>
        <div style="display:flex;gap:8px;justify-content:flex-end">
          <button class="btn btn-secondary" onclick="resetRec()">Réinitialiser</button>
          <button class="btn btn-primary" onclick="saveRec()"><i class="ph-duotone ph-arrow-down"></i> Valider la réception</button>
        </div>
      </div>
    </div>
  </div>
</div>

<!-- ═══ TAB DISTRIBUTION ═══ -->
<div class="tab-pane" id="tab-distribution">
  <div style="max-width:580px">
    <div class="alert alert-info" style="margin-bottom:20px">
      <i class="ph-duotone ph-arrow-up"></i>
      <strong>Distribution vers site</strong> — Envoyez des articles depuis le stock central vers un site.
    </div>
    <div class="card">
      <div class="card-header"><h3><i class="ph-duotone ph-arrow-up"></i> Nouvelle distribution</h3></div>
      <div class="card-body">
        <div id="distAlert"></div>
        <div class="form-group"><label>Article *</label>
          <select class="form-control" id="distArt" onchange="updStockActuel('dist')">
            <option value="">— Sélectionner —</option>
            <?php foreach($articles_list as $a): ?>
            <option value="<?= $a['id'] ?>"
                    data-unite="<?= $a['unite'] ?>"
                    data-stock="<?= $a['stock_global'] ?>"
                    data-prix="<?= $a['prix_unitaire']??0 ?>"
                    data-seuil="<?= $a['seuil_alerte'] ?>">
              [<?= h($a['code']) ?>] <?= h($a['libelle']) ?> (dispo: <?= $a['stock_global'] ?> <?= $a['unite'] ?>)
            </option>
            <?php endforeach; ?>
          </select>
        </div>
        <div id="distStockInfo" style="display:none;margin-bottom:14px">
          <div style="padding:12px;border-radius:9px;display:flex;align-items:center;gap:12px" id="distStockIndicator">
            <div style="font-size:22px;font-weight:800;font-family:'Plus Jakarta Sans',sans-serif" id="distStockVal">0</div>
            <div>
              <div style="font-size:12px;color:var(--muted);font-weight:600">Disponible en stock central</div>
              <div style="font-size:12px" id="distStockMsg"></div>
            </div>
          </div>
        </div>
        <div class="form-group"><label>Site destinataire *</label>
          <select class="form-control" id="distSite">
            <option value="">— Sélectionner —</option>
            <?php foreach($sites_list as $s): ?>
            <option value="<?= $s['id'] ?>"><?= h($s['nom']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-row cols-2">
          <div class="form-group"><label>Quantité *</label>
            <input type="number" class="form-control" id="distQte" min="1" step="1" placeholder="0" oninput="checkDistQte()">
          </div>
          <div class="form-group"><label>Prix unitaire (FCFA)</label>
            <input type="number" class="form-control" id="distPrix" min="0" step="1" placeholder="0">
          </div>
        </div>
        <div id="distQteWarn" style="display:none" class="alert alert-danger">
          <i class="ph-duotone ph-warning"></i> Quantité supérieure au stock disponible !
        </div>
        <div class="form-row cols-2">
          <div class="form-group"><label>Date</label>
            <input type="date" class="form-control" id="distDate" value="<?= date('Y-m-d') ?>">
          </div>
          <div class="form-group"><label>Bon de sortie</label>
            <input type="text" class="form-control" id="distBL" placeholder="BS-2025-001">
          </div>
        </div>
        <div class="form-group" style="background:#fff8e7;border:2px dashed #f59e0b;border-radius:10px;padding:13px;margin-bottom:13px">
          <label style="font-size:13px;font-weight:700;color:#b7791f;display:block;margin-bottom:6px">
            <i class="ph-duotone ph-paperclip"></i> Bon de livraison <span style="color:var(--danger-d)">*</span>
            <span style="font-size:12px;font-weight:400;color:var(--muted)"> — PDF ou image obligatoire</span>
          </label>
          <input type="file" id="distFichierBL" accept=".pdf,.jpg,.jpeg,.png,.webp"
            style="width:100%;padding:8px;border:1.5px solid #f59e0b;border-radius:8px;font-size:13px;background:white">
          <div id="distBLPreview" style="display:none;margin-top:6px;font-size:12px;color:var(--success-d);font-weight:600"></div>
        </div>
        <div class="form-group"><label>Notes</label>
          <textarea class="form-control" id="distNotes" rows="2" placeholder="Destination, motif…"></textarea>
        </div>
        <div style="display:flex;gap:8px;justify-content:flex-end">
          <button class="btn btn-secondary" onclick="resetDist()">Réinitialiser</button>
          <button class="btn btn-primary" id="btnDist" onclick="saveDist()"><i class="ph-duotone ph-arrow-up"></i> Valider la distribution</button>
        </div>
      </div>
    </div>
  </div>
</div>

<!-- ═══ TAB HISTORIQUE ═══ -->
<div class="tab-pane" id="tab-historique">
  <div class="card">
    <div class="card-header">
      <h3><i class="ph-duotone ph-list"></i> Historique mouvements (80 derniers)</h3>
    </div>
    <div class="table-wrap">
      <table data-paginer="25" class="cartes-tel">
        <thead><tr>
          <th data-carte="titre">Date</th><th data-carte="badge">Type</th><th>Article</th>
          <th style="text-align:right">Quantité</th>
          <th>Référence / Site</th><th>Agent</th>
        </tr></thead>
        <tbody>
        <?php
        // Journal des mouvements (réceptions, distributions, sorties) ; un
        // coordinateur ne voit que son site.
        $historique = db_fetch_all(
            "SELECT CASE m.type_mouvement WHEN 'reception_fourn' THEN 'reception'
                                          WHEN 'distribution'    THEN 'distribution'
                                          ELSE 'sortie' END AS type_op,
                    m.created_at AS date_op, a.code AS art_code, a.libelle AS art_lib, a.unite,
                    m.quantite, s.nom AS site_nom, m.reference AS ref1, m.notes,
                    CONCAT(u.prenom,' ',u.nom) AS agent
             FROM mouvements_stock m
             JOIN articles a ON a.id=m.article_id
             LEFT JOIN sites s ON s.id=m.site_id
             LEFT JOIN users u ON u.id=m.created_by
             WHERE m.type_mouvement IN ('reception_fourn','distribution','sortie')
               AND (? = 0 OR m.site_id = ?)
             ORDER BY m.created_at DESC, m.id DESC LIMIT 80",
            [$site_force, $site_force]
        );
        if(empty($historique)): ?>
          <tr><td colspan="6" style="text-align:center;padding:40px;color:var(--muted)">Aucun mouvement.</td></tr>
        <?php else: foreach($historique as $h): ?>
          <tr>
            <td style="font-size:12px;white-space:nowrap"><?= fmt_date($h['date_op']) ?></td>
            <td><span class="flux-badge <?= $h['type_op'] ?>"><?= ['reception'=>'Réception','distribution'=>'Distribution','sortie'=>'Sortie'][$h['type_op']] ?? $h['type_op'] ?></span></td>
            <td><strong style="font-size:11.5px;color:var(--navy)"><?= h($h['art_code']) ?></strong> <?= h($h['art_lib']) ?></td>
            <td style="text-align:right;font-weight:800;font-size:15px;color:<?= $h['type_op']==='reception'?'var(--success-d)':'var(--primary-d)' ?>">
              <?= $h['type_op']==='reception'?'+':'-' ?><?= fmt_number($h['quantite']) ?>
              <span style="font-size:12px;font-weight:400;color:var(--muted)"><?= $h['unite'] ?></span>
            </td>
            <td style="font-size:12px"><?= $h['type_op']==='reception' ? h($h['ref1']??'—') : h($h['site_nom']??'—') ?><?= $h['type_op']==='sortie' && $h['notes'] ? '<div style="color:var(--muted)">' . h($h['notes']) . '</div>' : '' ?></td>
            <td style="font-size:12px"><?= h($h['agent']??'—') ?></td>
          </tr>
        <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<!-- MODAL CRÉER/MODIFIER ARTICLE -->
<div class="modal-overlay" id="mA">
  <div class="modal" style="width:540px">
    <div class="mhdr"><h3 id="mAT">Nouvel article</h3><button class="mclose" onclick="closeMA()"><i class="ph ph-x" aria-hidden="true"></i></button></div>
    <div class="mbody">
      <div id="mAAlert"></div>
      <input type="hidden" id="aId">
      <div class="form-row cols-2">
        <div class="form-group"><label>Code *</label>
          <input type="text" class="form-control" id="aCode" oninput="this.value=this.value.toUpperCase()" maxlength="30">
        </div>
        <div class="form-group"><label>Unité *</label>
          <select class="form-control" id="aUnite">
            <?php foreach($UNITES as $k=>$l): ?><option value="<?= $k ?>"><?= $l ?></option><?php endforeach; ?>
          </select>
        </div>
      </div>
      <div class="form-group"><label>Libellé *</label>
        <input type="text" class="form-control" id="aLib" placeholder="Nom de l'article…">
      </div>
      <div class="form-group"><label>Type d'article</label>
        <select class="form-control" id="aType">
          <?php foreach($TYPES_ARTICLE as $k=>$l): ?><option value="<?= $k ?>"><?= $l ?></option><?php endforeach; ?>
        </select>
      </div>
      <div class="form-group"><label>Famille d'achat</label>
        <select class="form-control" id="aFamille">
          <option value="">— Aucune —</option>
          <?php foreach($familles_achat as $fa): ?>
            <option value="<?= $fa['id'] ?>"><?= h($fa['libelle']) ?> (<?= h($fa['code']) ?>)</option>
          <?php endforeach; ?>
        </select>
        <div style="font-size:11.5px;color:var(--muted);margin-top:4px">Rattachement au référentiel achat (budget, comptabilité). Reclassable à tout moment, sans effet sur les FEB déjà émises.</div>
      </div>
      <div class="form-row cols-2">
        <div class="form-group"><label>Seuil d'alerte</label>
          <input type="number" class="form-control" id="aSeuil" value="10" min="0" step="1">
        </div>
        <div class="form-group"><label>Prix unitaire (FCFA)</label>
          <input type="number" class="form-control" id="aPrix" value="0" min="0" step="1">
        </div>
      </div>
      <div class="form-group"><label>Description</label>
        <textarea class="form-control" id="aDesc" rows="3" placeholder="Description…"></textarea>
      </div>
    </div>
    <div class="mfoot">
      <button class="btn btn-secondary" onclick="closeMA()">Annuler</button>
      <button class="btn btn-primary" id="bSA" onclick="saveArticle()"><i class="ph-duotone ph-floppy-disk"></i> Enregistrer</button>
    </div>
  </div>
</div>

<!-- MODAL DÉTAIL ARTICLE -->
<div class="modal-overlay" id="mAD">
  <div class="modal" style="width:620px">
    <div class="mhdr"><h3 id="adT">Détail article</h3><button class="mclose" onclick="document.getElementById('mAD').classList.remove('open')"><i class="ph ph-x" aria-hidden="true"></i></button></div>
    <div class="mbody" id="adB">Chargement…</div>
  </div>
</div>

<script>
function showTab(id,btn){
  document.querySelectorAll('.tab-pane').forEach(p=>p.classList.remove('active'));
  document.querySelectorAll('#mainTabs .tab-btn').forEach(b=>b.classList.remove('active'));
  document.getElementById('tab-'+id).classList.add('active'); btn.classList.add('active');
}
function filtrerAlertes(){
  document.getElementById('alerteOnly').checked = true;
  filterArticles();
  const stockTabBtn = document.querySelector('#mainTabs .tab-btn');
  if(stockTabBtn) showTab('stock', stockTabBtn);
  document.getElementById('artGrid')?.scrollIntoView({behavior:'smooth', block:'start'});
}
function filterArticles(){
  const q=document.getElementById('searchQ').value.toLowerCase();
  const a=document.getElementById('alerteOnly').checked;
  const t=document.getElementById('filterType').value;
  document.querySelectorAll('#artGrid .art-card').forEach(c=>{
    const mQ=!q||c.dataset.lib.includes(q);
    const mA=!a||c.dataset.alerte==='1';
    const mT=!t||c.dataset.type===t;
    c.style.display=(mQ&&mA&&mT)?'':'none';
  });
}
function filterBySite(siteId){
  const url=new URL(window.location.href);
  if(siteId) url.searchParams.set('site',siteId); else url.searchParams.delete('site');
  const q=document.getElementById('searchQ').value;
  if(q) url.searchParams.set('q',q); else url.searchParams.delete('q');
  const t=document.getElementById('filterType').value;
  if(t) url.searchParams.set('type',t); else url.searchParams.delete('type');
  window.location.href=url.toString();
}
document.addEventListener('DOMContentLoaded', () => {
  selectRecherche('recArt', 'Tapez le code ou le nom de l\'article…');
  selectRecherche('distArt', 'Tapez le code ou le nom de l\'article…');
});
function updStockActuel(pfx){
  const sel=document.getElementById(pfx+(pfx==='rec'?'Art':'Art'));
  const o=sel.options[sel.selectedIndex];
  if(!o||!o.value){document.getElementById(pfx+'StockInfo').style.display='none';return;}
  const stock=parseInt(o.dataset.stock||0),seuil=parseInt(o.dataset.seuil||0);
  const info=document.getElementById(pfx+'StockInfo');
  const ind=document.getElementById(pfx+'StockIndicator');
  const val=document.getElementById(pfx+'StockVal');
  const msg=document.getElementById(pfx+'StockMsg');
  info.style.display='block';
  val.textContent=stock.toLocaleString('fr-FR');
  ind.style.background=stock<=0?'#FEE2E2':stock<=seuil?'#FEF3C7':'#D1FAE5';
  val.style.color=stock<=0?'var(--danger-d)':stock<=seuil?'var(--warning-d)':'var(--success-d)';
  msg.innerHTML=stock<=0?'<span style="color:var(--danger-d);font-weight:600">Stock épuisé</span>':
                stock<=seuil?'<span style="color:var(--warning-d);font-weight:600">Stock bas</span>':
                '<span style="color:var(--success-d)">Stock suffisant</span>';
  if(o.dataset.prix>0){
    const pEl=document.getElementById(pfx==='rec'?'recPrix':'distPrix');
    if(pEl&&pEl.value==0) pEl.value=o.dataset.prix;
  }
}
function checkDistQte(){
  const sel=document.getElementById('distArt');
  const o=sel.options[sel.selectedIndex];
  const stock=o?parseInt(o.dataset.stock||0):0;
  const qte=parseInt(document.getElementById('distQte').value)||0;
  const warn=document.getElementById('distQteWarn');
  const btn=document.getElementById('btnDist');
  if(qte>stock&&stock>0){warn.style.display='block';btn.disabled=true;}
  else{warn.style.display='none';btn.disabled=false;}
}
function resetRec(){
  ['recArt','recFourn','recBon','recNotes'].forEach(i=>document.getElementById(i).value='');
  document.getElementById('recArt')._sync?.();
  document.getElementById('recQte').value=''; document.getElementById('recPrix').value='';
  document.getElementById('recDate').value='<?= date('Y-m-d') ?>';
  const dep=document.getElementById('recDepot'); if(dep) dep.selectedIndex=0;
  document.getElementById('recAlert').innerHTML=''; document.getElementById('recStockInfo').style.display='none';
}
function saveRec(){
  const aid=document.getElementById('recArt').value;
  const qte=document.getElementById('recQte').value;
  if(!aid||!qte||parseInt(qte)<=0){
    document.getElementById('recAlert').innerHTML='<div class="alert alert-danger">Article et quantité obligatoires.</div>'; return;
  }
  ap({action:'reception',article_id:aid,quantite:qte,
    depot_id:document.getElementById('recDepot')?.value,
    prix_unitaire:document.getElementById('recPrix').value||0,
    date_reception:document.getElementById('recDate').value,
    fournisseur:document.getElementById('recFourn').value,
    numero_bon:document.getElementById('recBon').value,
    notes:document.getElementById('recNotes').value,
  }).then(d=>{
    if(d.success){toast(d.message,'success');resetRec();setTimeout(()=>location.reload(),800);}
    else afficherAlerte('recAlert', d.message, 'danger');
  });
}
function resetDist(){
  ['distArt','distSite','distBL','distNotes'].forEach(i=>document.getElementById(i).value='');
  document.getElementById('distArt')._sync?.();
  ['distQte','distPrix'].forEach(i=>document.getElementById(i).value='');
  document.getElementById('distDate').value='<?= date('Y-m-d') ?>';
  document.getElementById('distAlert').innerHTML=''; document.getElementById('distStockInfo').style.display='none';
  document.getElementById('distQteWarn').style.display='none'; document.getElementById('btnDist').disabled=false;
  document.getElementById('distFichierBL').value=''; document.getElementById('distBLPreview').style.display='none';
}
function saveDist(){
  const aid=document.getElementById('distArt').value;
  const sid=document.getElementById('distSite').value;
  const qte=document.getElementById('distQte').value;
  const fichierBL=document.getElementById('distFichierBL').files[0];
  if(!aid||!sid||!qte||parseInt(qte)<=0){
    document.getElementById('distAlert').innerHTML='<div class="alert alert-danger">Article, site et quantité obligatoires.</div>'; return;
  }
  if(!fichierBL){
    document.getElementById('distAlert').innerHTML='<div class="alert alert-danger">Le bon de livraison est obligatoire.</div>';
    document.getElementById('distFichierBL').focus(); return;
  }
  const btn=document.getElementById('btnDist');
  btn.disabled=true; btn.textContent='Envoi…';
  const fd=new FormData();
  fd.append('action','distribution'); fd.append('article_id',aid); fd.append('site_id',sid);
  fd.append('quantite',qte); fd.append('prix_unitaire',document.getElementById('distPrix').value||0);
  fd.append('date_livraison',document.getElementById('distDate').value);
  fd.append('bon_livraison',document.getElementById('distBL').value);
  fd.append('notes',document.getElementById('distNotes').value);
  fd.append('fichier_bl',fichierBL);
  fetch(window.location.href,{method:'POST',headers:{'X-Requested-With':'XMLHttpRequest'},body:fd})
    .then(r=>r.json()).then(d=>{
      btn.disabled=false; btn.innerHTML='<i class="ph-duotone ph-arrow-up"></i> Valider la distribution';
      if(d.success){toast(d.message,'success');resetDist();setTimeout(()=>location.reload(),800);}
      else afficherAlerte('distAlert', d.message, 'danger');
    }).catch(()=>{btn.disabled=false;btn.innerHTML='<i class="ph-duotone ph-arrow-up"></i> Valider';document.getElementById('distAlert').innerHTML='<div class="alert alert-danger">Erreur réseau.</div>';});
}
document.getElementById('distFichierBL').addEventListener('change',function(){
  const prev=document.getElementById('distBLPreview');
  if(this.files.length){prev.style.display='block';prev.textContent='✔ '+this.files[0].name;}
  else prev.style.display='none';
});
function openMA(){resetAF();document.getElementById('mA').classList.add('open');}
function closeMA(){document.getElementById('mA').classList.remove('open');}
function resetAF(){
  ['aId','aCode','aLib','aDesc'].forEach(i=>document.getElementById(i).value='');
  document.getElementById('aSeuil').value='10'; document.getElementById('aPrix').value='0';
  document.getElementById('aUnite').value='unite'; document.getElementById('aType').value='autre';
  document.getElementById('aFamille').value='';
  document.getElementById('mAAlert').innerHTML=''; document.getElementById('mAT').textContent='Nouvel article';
  document.getElementById('aCode').disabled=false;
}
function saveArticle(){
  const id=document.getElementById('aId').value;
  const btn=document.getElementById('bSA'); btn.disabled=true;
  ap({action:id?'update_article':'create_article',id,
    code:document.getElementById('aCode').value,libelle:document.getElementById('aLib').value,
    type_article:document.getElementById('aType').value,unite:document.getElementById('aUnite').value,
    seuil_alerte:document.getElementById('aSeuil').value,prix_unitaire:document.getElementById('aPrix').value||0,
    description:document.getElementById('aDesc').value,famille_id:document.getElementById('aFamille').value,
  }).then(d=>{
    btn.disabled=false;
    if(d.success){toast(d.message,'success');closeMA();setTimeout(()=>location.reload(),800);}
    else afficherAlerte('mAAlert', d.message, 'danger');
  });
}
function viewArticle(id){
  document.getElementById('mAD').classList.add('open');
  document.getElementById('adB').innerHTML='<div style="text-align:center;padding:40px;color:var(--muted)">Chargement…</div>';
  ap({action:'get_article',id}).then(d=>{
    if(!d.success)return;
    const r=d.data;
    document.getElementById('adT').textContent=r.code+' — '+r.libelle;
    const sites=r.stock_par_site.map(s=>`
      <div style="display:flex;justify-content:space-between;padding:6px 0;border-bottom:1px solid var(--border);font-size:13px">
        <span>${echapper(s.site_nom)}</span><strong>${s.quantite} ${echapper(r.unite)}</strong>
      </div>`).join('')||'<p style="color:var(--muted);font-size:13px">Aucun stock par site.</p>';
    const recs=r.receptions.map(rc=>`
      <div style="padding:7px 0;border-bottom:1px solid var(--border);font-size:12.5px;display:flex;gap:10px">
        <span class="flux-badge reception">+${rc.quantite}</span>
        <div>${echapper(rc.date_reception)} · ${echapper(rc.fournisseur||'—')}</div>
      </div>`).join('')||'<p style="color:var(--muted);font-size:13px">Aucune réception.</p>';
    const dists=r.distributions.map(dl=>`
      <div style="padding:7px 0;border-bottom:1px solid var(--border);font-size:12.5px;display:flex;gap:10px">
        <span class="flux-badge distribution">-${dl.quantite}</span>
        <div>${echapper(dl.date_livraison)} → ${echapper(dl.site)}</div>
      </div>`).join('')||'<p style="color:var(--muted);font-size:13px">Aucune distribution.</p>';
    document.getElementById('adB').innerHTML=`
      <div style="display:grid;grid-template-columns:1fr 1fr;gap:5px 18px;margin-bottom:20px">
        ${[['Code',echapper(r.code)],['Unité',echapper(r.unite)],['Type',echapper(r.type_article||'—')],
           ['Stock central (magasin + entrepôt)','<strong style="font-size:20px;font-family:\'Plus Jakarta Sans\',sans-serif;color:var(--navy)">'+r.stock_global+' '+echapper(r.unite)+'</strong>'],
           ['Prix unitaire',r.prix_unitaire>0?r.prix_unitaire.toLocaleString('fr-FR')+' FCFA':'—'],
           ['Seuil alerte',echapper(r.seuil_alerte)]
          ].map(([l,v])=>`<div style="padding:6px 0;border-bottom:1px solid var(--border)">
            <div style="font-size:12px;font-weight:700;color:var(--muted);text-transform:uppercase;letter-spacing:.5px;margin-bottom:2px">${l}</div>
            <div style="font-size:13.5px">${v}</div></div>`).join('')}
      </div>
      <div style="display:grid;grid-template-columns:1fr 1fr;gap:18px">
        <div><h4 style="font-size:13px;margin-bottom:10px;color:var(--navy)">Stock par site</h4>${sites}<h4 style="font-size:13px;margin:14px 0 10px;color:var(--navy)">Dernières réceptions</h4>${recs}</div>
        <div><h4 style="font-size:13px;margin-bottom:10px;color:var(--navy)">Dernières distributions</h4>${dists}</div>
      </div>
      ${<?= can('consommables','can_update')?'true':'false' ?>?`<div style="text-align:right;margin-top:16px"><button class="btn btn-secondary btn-sm" onclick="editArticle(${r.id})"><i class="ph ph-pencil-simple" aria-hidden="true"></i> Modifier</button></div>`:''}
      ${blocFusion(r)}`;
  });
}
// Fusion d'un doublon (administration) : la fiche ouverte disparaît, tout
// passe sur la fiche choisie. Une fiche au même libellé est proposée d'office.
const ART_FUSION = <?= json_encode($art_fusion, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>;
function blocFusion(r){
  if(!ART_FUSION.length) return '';
  const moi = ART_FUSION.find(a => a.id === Number(r.id)); if(!moi) return '';
  const autres = ART_FUSION.filter(a => a.id !== moi.id && a.unite === moi.unite);
  if(!autres.length) return '';
  const meme = autres.filter(a => a.cle === moi.cle);
  const opt = a => `<option value="${a.id}">[${echapper(a.code)}] ${echapper(a.libelle)}</option>`;
  const lien = meme.length ? '' : `<div style="text-align:right;margin-top:10px"><button type="button" class="btn btn-sm" style="background:none;border:none;color:var(--muted);font-size:12px;text-decoration:underline;cursor:pointer" onclick="this.parentNode.nextElementSibling.style.display='block';this.parentNode.remove()">Fusionner avec une autre fiche…</button></div>`;
  return lien + `<div style="margin-top:18px;padding:14px;border:1px solid #FDBA74;background:#FFF7ED;border-radius:10px;${meme.length ? '' : 'display:none'}">
    <div style="font-weight:800;color:#9A3412;font-size:13.5px;margin-bottom:4px">${meme.length ? 'Doublon : cet article existe aussi sous un autre code' : 'Fusionner avec une autre fiche'}</div>
    <div style="font-size:12.5px;color:#7C2D12;margin-bottom:10px">La fiche ${echapper(moi.code)} sera supprimée : son stock (par dépôt et par site), ses commandes, mouvements, réceptions et distributions passent sur la fiche gardée.</div>
    <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
      <label for="fusCible" style="font-size:12.5px;font-weight:700">Garder la fiche</label>
      <select id="fusCible" class="form-control" style="flex:1;min-width:220px">
        ${meme.length ? '' : '<option value="">— Choisir —</option>'}${meme.map(opt).join('')}${meme.length ? '<option disabled>──────────</option>' : ''}${autres.filter(a => a.cle !== moi.cle).map(opt).join('')}
      </select>
      <button class="btn btn-sm" style="background:#C2410C;color:#fff" onclick="fusionnerArticle(${moi.id})"><i class="ph ph-git-merge" aria-hidden="true"></i> Fusionner</button>
    </div>
    <div id="fusAlert" style="margin-top:8px"></div>
  </div>`;
}
function fusionnerArticle(srcId){
  const sel = document.getElementById('fusCible'); const cible = sel && sel.value;
  if(!cible){ afficherAlerte('fusAlert', 'Choisissez la fiche à garder.', 'danger'); return; }
  const src = ART_FUSION.find(a => a.id === srcId), dst = ART_FUSION.find(a => a.id === Number(cible));
  if(!confirm(`Fusionner [${src.code}] dans [${dst.code}] ?\n\nLa fiche ${src.code} sera supprimée et tout son contenu passera sur ${dst.code}. Cette opération ne peut pas être annulée.`)) return;
  ap({action:'fusionner_article', source_id:srcId, cible_id:cible}).then(d=>{
    if(d.success){ toast(d.message,'success'); setTimeout(()=>location.reload(),900); }
    else afficherAlerte('fusAlert', d.message, 'danger');
  });
}
function editArticle(id){
  ap({action:'get_article',id}).then(d=>{
    if(!d.success)return; const r=d.data;
    document.getElementById('mAT').textContent='Modifier : '+r.libelle;
    document.getElementById('aId').value=r.id; document.getElementById('aCode').value=r.code;
    document.getElementById('aCode').disabled=true; document.getElementById('aLib').value=r.libelle;
    document.getElementById('aUnite').value=r.unite; document.getElementById('aSeuil').value=r.seuil_alerte;
    document.getElementById('aPrix').value=r.prix_unitaire||0; document.getElementById('aDesc').value=r.description||'';
    document.getElementById('aType').value=r.type_article||'autre';
    document.getElementById('aFamille').value=r.famille_id||'';
    document.getElementById('mAD').classList.remove('open'); document.getElementById('mA').classList.add('open');
  });
}
function ap(data){
  const fd=new FormData();
  for(const[k,v]of Object.entries(data))if(v!==undefined)fd.append(k,v);
  return fetch(window.location.href,{method:'POST',headers:{'X-Requested-With':'XMLHttpRequest'},body:fd}).then(r=>r.json());
}
['mA','mAD'].forEach(id=>document.getElementById(id).addEventListener('click',e=>{if(e.target===e.currentTarget)e.currentTarget.classList.remove('open');}));
</script>

<?php if ($peut_sortir): ?>
<div id="modalSortie" style="display:none;position:fixed;inset:0;background:rgba(6,3,58,.55);z-index:1000;align-items:flex-start;justify-content:center;padding:20px;overflow-y:auto">
  <div style="background:white;border-radius:18px;padding:24px;width:460px;max-width:96vw;box-shadow:0 20px 60px rgba(0,0,0,.25);margin:auto">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px">
      <h3 style="font-family:'Plus Jakarta Sans',sans-serif;font-size:17px;font-weight:800;color:var(--navy)">Sortie de stock</h3>
      <button type="button" aria-label="Fermer" onclick="fermerSortie()" style="background:none;border:none;font-size:22px;cursor:pointer"><i class="ph ph-x" aria-hidden="true"></i></button>
    </div>
    <div id="sortieArticle" style="font-size:13.5px;font-weight:700;color:var(--navy)"></div>
    <div id="sortieDispo" style="font-size:12.5px;color:var(--muted);margin-bottom:14px"></div>
    <div id="alertSortie"></div>
    <div class="form-group">
      <label for="sortieQte">Quantité sortie *</label>
      <input type="number" class="form-control" id="sortieQte" min="1" step="1">
    </div>
    <div class="form-group">
      <label for="sortieMotif">Motif *</label>
      <select class="form-control" id="sortieMotif">
        <option value="consommation">Consommation</option>
        <option value="perte">Perte</option>
        <option value="casse">Casse / détérioration</option>
        <option value="autre">Autre</option>
      </select>
    </div>
    <div class="form-group">
      <label for="sortieNote">Précision <span style="font-weight:400;color:var(--muted)">(obligatoire pour « Autre »)</span></label>
      <input type="text" class="form-control" id="sortieNote" maxlength="200" placeholder="Ex. : utilisé pour l'accueil">
    </div>
    <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:6px">
      <button type="button" class="btn btn-secondary" onclick="fermerSortie()">Annuler</button>
      <button type="button" class="btn btn-primary" id="btnSortie" onclick="confirmerSortie(this)"><i class="ph ph-arrow-up-right" aria-hidden="true"></i> Enregistrer la sortie</button>
    </div>
  </div>
</div>
<script>
let sortieArt = null;
function ouvrirSortie(id, libelle, dispo, unite){
  sortieArt = {id, dispo};
  document.getElementById('sortieArticle').textContent = libelle;
  document.getElementById('sortieDispo').textContent = 'Disponible sur le site : ' + dispo + ' ' + unite;
  document.getElementById('alertSortie').innerHTML = '';
  const q = document.getElementById('sortieQte'); q.value = ''; q.max = dispo;
  document.getElementById('sortieMotif').value = 'consommation';
  document.getElementById('sortieNote').value = '';
  document.getElementById('modalSortie').style.display = 'flex';
  q.focus();
}
function fermerSortie(){ document.getElementById('modalSortie').style.display = 'none'; }
async function confirmerSortie(btn){
  const alerte = document.getElementById('alertSortie');
  const qte = parseInt(document.getElementById('sortieQte').value) || 0;
  const motif = document.getElementById('sortieMotif').value;
  const note = document.getElementById('sortieNote').value.trim();
  const err = m => { alerte.innerHTML = '<div class="alert alert-danger">' + m + '</div>'; };
  if (qte <= 0) return err('Saisissez une quantité supérieure à 0.');
  if (qte > sortieArt.dispo) return err('Quantité supérieure au stock du site (' + sortieArt.dispo + ').');
  if (motif === 'autre' && !note) return err('Précisez le motif.');
  btn.disabled = true;
  const d = await ap({action:'sortie_site', article_id:sortieArt.id, site_id:<?= (int)$f_site ?>, quantite:qte, motif, note});
  btn.disabled = false;
  if (!d.success) return err(d.message);
  fermerSortie();
  if (typeof toast === 'function') toast(d.message, 'success');
  setTimeout(() => location.reload(), 700);
}
</script>
<?php endif; ?>

<?php include __DIR__ . '/../templates/footer.php'; ?>
