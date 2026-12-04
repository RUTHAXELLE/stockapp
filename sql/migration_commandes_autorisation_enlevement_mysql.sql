-- ============================================================
--  Commandes : autorisation d'enlèvement par un N+1 de l'Administration.
--  2026-12-04
-- ============================================================
--  Une commande prête (prete_enlevement) dont le livreur est désigné ne
--  peut être récupérée qu'après l'autorisation d'un N+1 du département
--  ADMINISTRATION (user_departements.is_n1, Admin → Départements). Sans
--  N+1 désigné, l'administrateur autorise. Ni le livreur, ni celui qui l'a
--  désigné (enlevement_demande_par) ne peuvent autoriser.
--  L'autorisation tombe quand le livreur change ou que la préparation est
--  rouverte. Un refus (motif obligatoire) laisse la commande prête : le
--  gestionnaire de stock corrige, puis l'autorisation est redemandée.
--  Tant que cette migration n'est pas passée, l'enlèvement reste libre.
--
--  Rejouable sans effet (MySQL 8 n'a pas ADD COLUMN IF NOT EXISTS).
-- ============================================================

SET @sql := IF((SELECT COUNT(*) FROM information_schema.columns
                 WHERE table_schema = DATABASE() AND table_name = 'commandes'
                   AND column_name = 'enlevement_autorise_par') = 0,
    'ALTER TABLE `commandes` ADD COLUMN `enlevement_autorise_par` int unsigned DEFAULT NULL AFTER `livreur_affecte_at`',
    'SELECT ''enlevement_autorise_par déjà présente'' AS info');
PREPARE etape FROM @sql; EXECUTE etape; DEALLOCATE PREPARE etape;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.columns
                 WHERE table_schema = DATABASE() AND table_name = 'commandes'
                   AND column_name = 'enlevement_autorise_at') = 0,
    'ALTER TABLE `commandes` ADD COLUMN `enlevement_autorise_at` datetime DEFAULT NULL AFTER `enlevement_autorise_par`',
    'SELECT ''enlevement_autorise_at déjà présente'' AS info');
PREPARE etape FROM @sql; EXECUTE etape; DEALLOCATE PREPARE etape;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.columns
                 WHERE table_schema = DATABASE() AND table_name = 'commandes'
                   AND column_name = 'enlevement_refus_motif') = 0,
    'ALTER TABLE `commandes` ADD COLUMN `enlevement_refus_motif` text DEFAULT NULL AFTER `enlevement_autorise_at`',
    'SELECT ''enlevement_refus_motif déjà présente'' AS info');
PREPARE etape FROM @sql; EXECUTE etape; DEALLOCATE PREPARE etape;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.columns
                 WHERE table_schema = DATABASE() AND table_name = 'commandes'
                   AND column_name = 'enlevement_refuse_par') = 0,
    'ALTER TABLE `commandes` ADD COLUMN `enlevement_refuse_par` int unsigned DEFAULT NULL AFTER `enlevement_refus_motif`',
    'SELECT ''enlevement_refuse_par déjà présente'' AS info');
PREPARE etape FROM @sql; EXECUTE etape; DEALLOCATE PREPARE etape;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.columns
                 WHERE table_schema = DATABASE() AND table_name = 'commandes'
                   AND column_name = 'enlevement_refuse_at') = 0,
    'ALTER TABLE `commandes` ADD COLUMN `enlevement_refuse_at` datetime DEFAULT NULL AFTER `enlevement_refuse_par`',
    'SELECT ''enlevement_refuse_at déjà présente'' AS info');
PREPARE etape FROM @sql; EXECUTE etape; DEALLOCATE PREPARE etape;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.columns
                 WHERE table_schema = DATABASE() AND table_name = 'commandes'
                   AND column_name = 'enlevement_demande_par') = 0,
    'ALTER TABLE `commandes` ADD COLUMN `enlevement_demande_par` int unsigned DEFAULT NULL AFTER `enlevement_refuse_at`',
    'SELECT ''enlevement_demande_par déjà présente'' AS info');
PREPARE etape FROM @sql; EXECUTE etape; DEALLOCATE PREPARE etape;
