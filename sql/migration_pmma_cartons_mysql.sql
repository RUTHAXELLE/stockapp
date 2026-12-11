-- ============================================================
--  Migration MySQL : cartons de PMMA numérotés
--  (pages/pmma.php, onglet Cartons ; includes/pmma_cartons.php)
-- ============================================================
--  Traduction de sql/migration_pmma_cartons.sql.
--
--  Un carton porte un numéro FOURNISSEUR-SÉRIE+QUANTITÉ-MMAA-NNNN, par
--  exemple FA-D50-1226-0001 : Fable Auto, PMMA de série D, 50 unités,
--  entré en stock en décembre 2026, 1er carton du mois.
--
--  Le stock reste compté en unités (stock_pmma_site) : le registre des
--  cartons s'y ajoute pour suivre chaque carton du dépôt jusqu'au site.
--  Le stock sans numéro (cartons de 25 sans code) continue d'exister à
--  côté.
--
--  1. pmma_fournisseurs : préfixes autorisés dans les numéros (FA...).
--  2. pmma_cartons : un carton, où il est et dans quel état (en_stock,
--     en_transit, non_recu, entame, perdu ; la migration
--     migration_pmma_cartons_utilisation_mysql.sql remplace « entame »
--     par en_utilisation / epuise).
--  3. pmma_cartons_mouvements : journal de chaque carton (avec la commande
--     et la ligne de commande avec lesquelles il a voyagé).
--
--  Rejouable sans effet (IF NOT EXISTS, INSERT IGNORE).
-- ============================================================

CREATE TABLE IF NOT EXISTS `pmma_fournisseurs` (
  `code`       varchar(5)   NOT NULL,
  `nom`        varchar(150) NOT NULL,
  `actif`      tinyint(1)   NOT NULL DEFAULT 1,
  `created_at` datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `pmma_fournisseurs` (`code`, `nom`) VALUES ('FA', 'Fable Auto');

CREATE TABLE IF NOT EXISTS `pmma_cartons` (
  `id`                int UNSIGNED NOT NULL AUTO_INCREMENT,
  `numero`            varchar(40)  NOT NULL,
  `fournisseur`       varchar(5)   NOT NULL,
  `type_pmma`         varchar(50)  NOT NULL,
  `quantite`          int          NOT NULL,
  `mois_entree`       date         NOT NULL,
  `sequence`          int          NOT NULL,
  `site_id`           int UNSIGNED NOT NULL,
  `statut`            varchar(20)  NOT NULL DEFAULT 'en_stock',
  `commande_ligne_id` int UNSIGNED DEFAULT NULL,
  `entree_par`        int UNSIGNED DEFAULT NULL,
  `entree_at`         datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `maj_at`            datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `pmma_cartons_numero_uq` (`numero`),
  KEY `pmma_cartons_site_idx` (`site_id`, `type_pmma`, `statut`),
  KEY `pmma_cartons_ligne_idx` (`commande_ligne_id`),
  CONSTRAINT `pmma_cartons_quantite_check` CHECK (`quantite` > 0),
  CONSTRAINT `pmma_cartons_statut_check`
    CHECK (`statut` IN ('en_stock','en_transit','non_recu','entame','perdu')),
  CONSTRAINT `fk_pmma_cartons_fournisseur` FOREIGN KEY (`fournisseur`) REFERENCES `pmma_fournisseurs` (`code`),
  CONSTRAINT `fk_pmma_cartons_site`        FOREIGN KEY (`site_id`) REFERENCES `sites` (`id`),
  CONSTRAINT `fk_pmma_cartons_ligne`       FOREIGN KEY (`commande_ligne_id`) REFERENCES `commande_lignes` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_pmma_cartons_entree_par`  FOREIGN KEY (`entree_par`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `pmma_cartons_mouvements` (
  `id`                int UNSIGNED NOT NULL AUTO_INCREMENT,
  `carton_id`         int UNSIGNED NOT NULL,
  `type`              varchar(20)  NOT NULL,
  `site_id`           int UNSIGNED DEFAULT NULL,
  `commande_id`       int UNSIGNED DEFAULT NULL,
  `commande_ligne_id` int UNSIGNED DEFAULT NULL,
  `notes`             varchar(255) DEFAULT NULL,
  `created_by`        int UNSIGNED DEFAULT NULL,
  `created_at`        datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `pmma_cartons_mvt_idx` (`carton_id`, `id`),
  KEY `pmma_cartons_mvt_cmd_idx` (`commande_id`),
  CONSTRAINT `pmma_cartons_mouvements_type_check`
    CHECK (`type` IN ('entree','reserve','expedie','recu','non_recu','restitue','perdu','entame')),
  CONSTRAINT `fk_pmma_mvt_carton`  FOREIGN KEY (`carton_id`) REFERENCES `pmma_cartons` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pmma_mvt_site`    FOREIGN KEY (`site_id`) REFERENCES `sites` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_pmma_mvt_commande` FOREIGN KEY (`commande_id`) REFERENCES `commandes` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_pmma_mvt_ligne`   FOREIGN KEY (`commande_ligne_id`) REFERENCES `commande_lignes` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_pmma_mvt_user`    FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
