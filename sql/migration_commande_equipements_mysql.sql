-- ============================================================
--  Équipements numérotés commandés par un site (MySQL)
--  Version MySQL de migration_commande_equipements.sql : le gestionnaire
--  de stock scanne à la préparation les équipements qui partent ; ils sont
--  réservés à la ligne (equipements.commande_ligne_id), en transit à
--  l'expédition, affectés au site à la réception.
--  Rejouable sans effet.
-- ============================================================
SET @sql := IF((SELECT COUNT(*) FROM information_schema.columns
                 WHERE table_schema = DATABASE() AND table_name = 'equipements' AND column_name = 'commande_ligne_id') = 0,
    'ALTER TABLE `equipements` ADD COLUMN `commande_ligne_id` int unsigned DEFAULT NULL',
    'SELECT ''commande_ligne_id déjà présente'' AS info');
PREPARE etape FROM @sql; EXECUTE etape; DEALLOCATE PREPARE etape;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.table_constraints
                 WHERE table_schema = DATABASE() AND table_name = 'equipements'
                   AND constraint_name = 'fk_equipements_commande_ligne') = 0,
    'ALTER TABLE `equipements` ADD CONSTRAINT `fk_equipements_commande_ligne` FOREIGN KEY (`commande_ligne_id`) REFERENCES `commande_lignes` (`id`) ON DELETE SET NULL',
    'SELECT ''fk_equipements_commande_ligne déjà présente'' AS info');
PREPARE etape FROM @sql; EXECUTE etape; DEALLOCATE PREPARE etape;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.statistics
                 WHERE table_schema = DATABASE() AND table_name = 'equipements'
                   AND index_name = 'idx_equipements_commande_ligne') = 0,
    'CREATE INDEX `idx_equipements_commande_ligne` ON `equipements` (`commande_ligne_id`)',
    'SELECT ''idx_equipements_commande_ligne déjà présent'' AS info');
PREPARE etape FROM @sql; EXECUTE etape; DEALLOCATE PREPARE etape;
