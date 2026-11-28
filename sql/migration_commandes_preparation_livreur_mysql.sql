-- ============================================================
--  Commandes : préparation par l'entrepôt, livraison par un livreur (MySQL).
--  2026-11-28. Rejouable sans effet (MySQL 8 n'a pas ADD COLUMN IF NOT EXISTS).
-- ============================================================
--  Circuit d'une commande validée :
--   1. le gestionnaire de stock répartit les lignes (entrepôt, magasin,
--      sortie diverse) et prépare celles du magasin ;
--   2. le magasinier de l'entrepôt (profil magasinier_entrepot, rattaché à
--      son entrepôt par users.site_id) prépare les lignes de l'entrepôt et
--      peut choisir les bobines ; le site fournisseur prépare une sortie
--      diverse ;
--   3. commande prête (statut prete_enlevement) : le gestionnaire désigne
--      le livreur (profil livreur) ;
--   4. le livreur récupère la commande — le stock des dépôts est débité à ce
--      moment (statut en_cours_livraison) —, puis la livre au site avec une
--      photo du BL signé (statut livree_site) ;
--   5. le chef de site réceptionne.
--  Tant que cette migration n'est pas passée, l'ancien circuit (expédition
--  en une fois par le gestionnaire) reste en place.
-- ============================================================
INSERT INTO roles (nom, slug, description)
SELECT 'Magasinier Entrepôt', 'magasinier_entrepot', 'Prépare les lignes de commande servies par son entrepôt (rattaché à l''entrepôt par son site).'
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM roles WHERE slug = 'magasinier_entrepot');
INSERT INTO roles (nom, slug, description)
SELECT 'Livreur', 'livreur', 'Récupère les commandes préparées, les achemine et les livre au site avec le BL signé.'
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM roles WHERE slug = 'livreur');

INSERT INTO permissions (role_id, module, can_create, can_read, can_update, can_delete, can_export)
SELECT r.id, 'commandes', 0, 1, 0, 0, 0 FROM roles r
WHERE r.slug IN ('magasinier_entrepot', 'livreur')
  AND NOT EXISTS (SELECT 1 FROM permissions p WHERE p.role_id = r.id AND p.module = 'commandes');

-- Chaque rôle a une ligne pour la vue exécutive (PDG), ici sans accès
-- (contrôle « droit Vue exécutive (PDG) pour chaque rôle » de l'installateur).
INSERT INTO permissions (role_id, module, can_create, can_read, can_update, can_delete, can_export)
SELECT r.id, 'pdg_overview', 0, 0, 0, 0, 0 FROM roles r
WHERE r.slug IN ('magasinier_entrepot', 'livreur')
  AND NOT EXISTS (SELECT 1 FROM permissions p WHERE p.role_id = r.id AND p.module = 'pdg_overview');

SET @sql := IF((SELECT COUNT(*) FROM information_schema.columns
                 WHERE table_schema = DATABASE() AND table_name = 'commande_lignes' AND column_name = 'prepare_par') = 0,
    'ALTER TABLE `commande_lignes` ADD COLUMN `prepare_par` int unsigned DEFAULT NULL',
    'SELECT ''commande_lignes.prepare_par déjà présente'' AS info');
PREPARE etape FROM @sql; EXECUTE etape; DEALLOCATE PREPARE etape;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.columns
                 WHERE table_schema = DATABASE() AND table_name = 'commande_lignes' AND column_name = 'prepare_at') = 0,
    'ALTER TABLE `commande_lignes` ADD COLUMN `prepare_at` datetime DEFAULT NULL COMMENT ''Ligne préparée ; le stock est débité à l''''enlèvement par le livreur''',
    'SELECT ''commande_lignes.prepare_at déjà présente'' AS info');
PREPARE etape FROM @sql; EXECUTE etape; DEALLOCATE PREPARE etape;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.columns
                 WHERE table_schema = DATABASE() AND table_name = 'commandes' AND column_name = 'livreur_id') = 0,
    'ALTER TABLE `commandes` ADD COLUMN `livreur_id` int unsigned DEFAULT NULL',
    'SELECT ''commandes.livreur_id déjà présente'' AS info');
PREPARE etape FROM @sql; EXECUTE etape; DEALLOCATE PREPARE etape;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.columns
                 WHERE table_schema = DATABASE() AND table_name = 'commandes' AND column_name = 'livreur_affecte_at') = 0,
    'ALTER TABLE `commandes` ADD COLUMN `livreur_affecte_at` datetime DEFAULT NULL',
    'SELECT ''commandes.livreur_affecte_at déjà présente'' AS info');
PREPARE etape FROM @sql; EXECUTE etape; DEALLOCATE PREPARE etape;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.columns
                 WHERE table_schema = DATABASE() AND table_name = 'commandes' AND column_name = 'livree_at') = 0,
    'ALTER TABLE `commandes` ADD COLUMN `livree_at` datetime DEFAULT NULL',
    'SELECT ''commandes.livree_at déjà présente'' AS info');
PREPARE etape FROM @sql; EXECUTE etape; DEALLOCATE PREPARE etape;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.columns
                 WHERE table_schema = DATABASE() AND table_name = 'commandes' AND column_name = 'photo_livraison') = 0,
    'ALTER TABLE `commandes` ADD COLUMN `photo_livraison` varchar(255) DEFAULT NULL COMMENT ''Photo du BL signé par le site, jointe par le livreur''',
    'SELECT ''commandes.photo_livraison déjà présente'' AS info');
PREPARE etape FROM @sql; EXECUTE etape; DEALLOCATE PREPARE etape;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.statistics
                 WHERE table_schema = DATABASE() AND table_name = 'commandes' AND index_name = 'idx_commandes_livreur') = 0,
    'CREATE INDEX `idx_commandes_livreur` ON `commandes` (`livreur_id`, `statut`)',
    'SELECT ''idx_commandes_livreur déjà présent'' AS info');
PREPARE etape FROM @sql; EXECUTE etape; DEALLOCATE PREPARE etape;
