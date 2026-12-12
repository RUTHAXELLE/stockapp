-- ============================================================
--  Historique des entrées de stock (MySQL)
--  Version MySQL de migration_historique_entrees.sql :
--   1. table mouvements_rivets (approvisionnements et ajustements de rivets) ;
--   2. droit « Historique des entrées » (historique_entrees) au gestionnaire de stock.
--  Rejouable sans effet.
-- ============================================================
CREATE TABLE IF NOT EXISTS `mouvements_rivets` (
  `id`             int unsigned NOT NULL AUTO_INCREMENT,
  `site_id`        int unsigned NOT NULL,
  `type_rivet`     varchar(20) NOT NULL,
  `type_mouvement` varchar(20) NOT NULL,      -- entree | ajustement
  `quantite`       int NOT NULL,              -- entree : ajoutée ; ajustement : écart (+/-)
  `solde_apres`    int DEFAULT NULL,
  `notes`          text,
  `created_by`     int unsigned DEFAULT NULL,
  `created_at`     datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_mouvements_rivets_date` (`created_at`),
  CONSTRAINT `fk_mouvements_rivets_site` FOREIGN KEY (`site_id`) REFERENCES `sites` (`id`),
  CONSTRAINT `fk_mouvements_rivets_user` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO permissions (role_id, module, can_read)
SELECT r.id, 'historique_entrees', 1 FROM roles r WHERE r.slug = 'gestionnaire_stock';
