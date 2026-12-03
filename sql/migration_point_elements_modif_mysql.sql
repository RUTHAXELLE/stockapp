-- ============================================================
--  Point journalier : éléments désignés dans une demande de modification.
--  2026-12-03
-- ============================================================
--  Le superviseur coche les éléments du point à corriger (véhicules,
--  films, rivets, PMMA…) ; le chef de site les voit en tête du point et
--  dans le formulaire. Clés séparées par des virgules (cf.
--  PJ_ELEMENTS_MODIF dans pages/operations/point_journalier.php).
--  Tant que cette migration n'est pas passée, les éléments sont écrits en
--  tête du motif.
--
--  Rejouable sans effet (MySQL 8 n'a pas ADD COLUMN IF NOT EXISTS).
-- ============================================================

SET @sql := IF((SELECT COUNT(*) FROM information_schema.columns
                 WHERE table_schema = DATABASE() AND table_name = 'op_points_journaliers'
                   AND column_name = 'elements_modif') = 0,
    'ALTER TABLE `op_points_journaliers` ADD COLUMN `elements_modif` varchar(255) DEFAULT NULL AFTER `motif_rejet`',
    'SELECT ''elements_modif déjà présente'' AS info');
PREPARE etape FROM @sql; EXECUTE etape; DEALLOCATE PREPARE etape;
