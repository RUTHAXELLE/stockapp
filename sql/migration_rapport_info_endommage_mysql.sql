-- ============================================================
--  Rapport journalier informatique : nombre d'équipements endommagés.
--  2026-12-02
-- ============================================================
--  Les cases du rapport (opérationnels, endommagés, en maintenance, hors
--  service) se répartissent désormais tous les équipements du site : leur
--  somme redonne le total. Les équipements « Endommagé » n'étaient comptés
--  nulle part. Tant que cette migration n'est pas passée, la page
--  fonctionne sans la case « Endommagés ». Cf. pages/rapport_journalier.php.
--
--  Rejouable sans effet (MySQL 8 n'a pas ADD COLUMN IF NOT EXISTS).
-- ============================================================

SET @sql := IF((SELECT COUNT(*) FROM information_schema.columns
                 WHERE table_schema = DATABASE() AND table_name = 'rapports_journaliers_info'
                   AND column_name = 'nb_equip_endommage') = 0,
    'ALTER TABLE `rapports_journaliers_info` ADD COLUMN `nb_equip_endommage` int unsigned DEFAULT 0 AFTER `nb_equip_hs`',
    'SELECT ''nb_equip_endommage déjà présente'' AS info');
PREPARE etape FROM @sql; EXECUTE etape; DEALLOCATE PREPARE etape;
