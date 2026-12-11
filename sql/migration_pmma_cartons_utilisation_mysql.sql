-- ============================================================
--  Migration MySQL : cartons de PMMA numérotés, utilisation sur le site
--  (après sql/migration_pmma_cartons_mysql.sql ; includes/pmma_cartons.php)
-- ============================================================
--  Traduction de sql/migration_pmma_cartons_utilisation.sql.
--
--  Un carton reçu sur un site passe :
--    en_stock        scellé ;
--    en_utilisation  ouvert : mis en utilisation par le coordinateur, ou
--                    ouvert d'office quand le point journalier consomme
--                    plus que les cartons déjà ouverts ;
--    epuise          vide (reste à 0).
--  Le reste du carton (restant, NULL = carton plein) est décompté au
--  point journalier validé ; pmma_cartons_conso garde le détail par point
--  pour le remettre si le point est rouvert.
--
--  Les cartons « entamés » de la version précédente (décompte implicite)
--  deviennent « en utilisation » ; leur reste est recalculé à l'ouverture
--  suivante de la page Suivi PMMA.
--
--  Rejouable sans effet (MySQL 8 n'a ni ADD COLUMN IF NOT EXISTS ni
--  DROP CONSTRAINT IF EXISTS : chaque étape vérifie information_schema).
-- ============================================================

-- ── pmma_cartons : reste, ouverture ─────────────────────────
SET @sql := IF((SELECT COUNT(*) FROM information_schema.columns
                 WHERE table_schema = DATABASE() AND table_name = 'pmma_cartons' AND column_name = 'restant') = 0,
    'ALTER TABLE `pmma_cartons` ADD COLUMN `restant` int DEFAULT NULL',
    'SELECT ''restant déjà présente'' AS info');
PREPARE etape FROM @sql; EXECUTE etape; DEALLOCATE PREPARE etape;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.columns
                 WHERE table_schema = DATABASE() AND table_name = 'pmma_cartons' AND column_name = 'ouvert_at') = 0,
    'ALTER TABLE `pmma_cartons` ADD COLUMN `ouvert_at` datetime DEFAULT NULL',
    'SELECT ''ouvert_at déjà présente'' AS info');
PREPARE etape FROM @sql; EXECUTE etape; DEALLOCATE PREPARE etape;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.columns
                 WHERE table_schema = DATABASE() AND table_name = 'pmma_cartons' AND column_name = 'ouvert_par') = 0,
    'ALTER TABLE `pmma_cartons` ADD COLUMN `ouvert_par` int UNSIGNED DEFAULT NULL',
    'SELECT ''ouvert_par déjà présente'' AS info');
PREPARE etape FROM @sql; EXECUTE etape; DEALLOCATE PREPARE etape;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.table_constraints
                 WHERE table_schema = DATABASE() AND table_name = 'pmma_cartons'
                   AND constraint_name = 'fk_pmma_cartons_ouvert_par') = 0,
    'ALTER TABLE `pmma_cartons` ADD CONSTRAINT `fk_pmma_cartons_ouvert_par` FOREIGN KEY (`ouvert_par`) REFERENCES `users` (`id`) ON DELETE SET NULL',
    'SELECT ''fk_pmma_cartons_ouvert_par déjà présente'' AS info');
PREPARE etape FROM @sql; EXECUTE etape; DEALLOCATE PREPARE etape;

-- ── pmma_cartons : statuts (entame → en_utilisation) ────────
SET @sql := IF((SELECT COUNT(*) FROM information_schema.table_constraints
                 WHERE table_schema = DATABASE() AND table_name = 'pmma_cartons'
                   AND constraint_name = 'pmma_cartons_statut_check') > 0,
    'ALTER TABLE `pmma_cartons` DROP CHECK `pmma_cartons_statut_check`',
    'SELECT ''pmma_cartons_statut_check absente'' AS info');
PREPARE etape FROM @sql; EXECUTE etape; DEALLOCATE PREPARE etape;

UPDATE `pmma_cartons` SET `statut` = 'en_utilisation', `ouvert_at` = COALESCE(`ouvert_at`, `maj_at`)
 WHERE `statut` = 'entame';

ALTER TABLE `pmma_cartons` ADD CONSTRAINT `pmma_cartons_statut_check`
  CHECK (`statut` IN ('en_stock','en_transit','non_recu','en_utilisation','epuise','perdu'));

SET @sql := IF((SELECT COUNT(*) FROM information_schema.table_constraints
                 WHERE table_schema = DATABASE() AND table_name = 'pmma_cartons'
                   AND constraint_name = 'pmma_cartons_restant_check') > 0,
    'ALTER TABLE `pmma_cartons` DROP CHECK `pmma_cartons_restant_check`',
    'SELECT ''pmma_cartons_restant_check absente'' AS info');
PREPARE etape FROM @sql; EXECUTE etape; DEALLOCATE PREPARE etape;

ALTER TABLE `pmma_cartons` ADD CONSTRAINT `pmma_cartons_restant_check`
  CHECK (`restant` IS NULL OR (`restant` >= 0 AND `restant` <= `quantite`));

-- ── pmma_cartons_mouvements : quantité, point, nouveaux types ─
SET @sql := IF((SELECT COUNT(*) FROM information_schema.columns
                 WHERE table_schema = DATABASE() AND table_name = 'pmma_cartons_mouvements' AND column_name = 'quantite') = 0,
    'ALTER TABLE `pmma_cartons_mouvements` ADD COLUMN `quantite` int DEFAULT NULL',
    'SELECT ''quantite déjà présente'' AS info');
PREPARE etape FROM @sql; EXECUTE etape; DEALLOCATE PREPARE etape;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.columns
                 WHERE table_schema = DATABASE() AND table_name = 'pmma_cartons_mouvements' AND column_name = 'point_id') = 0,
    'ALTER TABLE `pmma_cartons_mouvements` ADD COLUMN `point_id` int UNSIGNED DEFAULT NULL',
    'SELECT ''point_id déjà présente'' AS info');
PREPARE etape FROM @sql; EXECUTE etape; DEALLOCATE PREPARE etape;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.table_constraints
                 WHERE table_schema = DATABASE() AND table_name = 'pmma_cartons_mouvements'
                   AND constraint_name = 'fk_pmma_mvt_point') = 0,
    'ALTER TABLE `pmma_cartons_mouvements` ADD CONSTRAINT `fk_pmma_mvt_point` FOREIGN KEY (`point_id`) REFERENCES `op_points_journaliers` (`id`) ON DELETE SET NULL',
    'SELECT ''fk_pmma_mvt_point déjà présente'' AS info');
PREPARE etape FROM @sql; EXECUTE etape; DEALLOCATE PREPARE etape;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.table_constraints
                 WHERE table_schema = DATABASE() AND table_name = 'pmma_cartons_mouvements'
                   AND constraint_name = 'pmma_cartons_mouvements_type_check') > 0,
    'ALTER TABLE `pmma_cartons_mouvements` DROP CHECK `pmma_cartons_mouvements_type_check`',
    'SELECT ''pmma_cartons_mouvements_type_check absente'' AS info');
PREPARE etape FROM @sql; EXECUTE etape; DEALLOCATE PREPARE etape;

ALTER TABLE `pmma_cartons_mouvements` ADD CONSTRAINT `pmma_cartons_mouvements_type_check`
  CHECK (`type` IN ('entree','reserve','expedie','recu','non_recu','restitue','perdu','entame',
                    'utilisation','remis_scelle','consommation','epuise','annulation'));

-- ── pmma_cartons_conso : décompte par point journalier ──────
CREATE TABLE IF NOT EXISTS `pmma_cartons_conso` (
  `id`         int UNSIGNED NOT NULL AUTO_INCREMENT,
  `point_id`   int UNSIGNED NOT NULL,
  `carton_id`  int UNSIGNED NOT NULL,
  `quantite`   int          NOT NULL,
  `ouvert`     tinyint(1)   NOT NULL DEFAULT 0,   -- 1 : carton ouvert d'office par ce point
  `created_at` datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `pmma_cartons_conso_point_idx` (`point_id`),
  CONSTRAINT `pmma_cartons_conso_quantite_check` CHECK (`quantite` > 0),
  CONSTRAINT `fk_pmma_conso_point`  FOREIGN KEY (`point_id`) REFERENCES `op_points_journaliers` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pmma_conso_carton` FOREIGN KEY (`carton_id`) REFERENCES `pmma_cartons` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
