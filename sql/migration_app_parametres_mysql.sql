-- ============================================================
--  Réglages de l'application (Administration → Réglages).
--  2026-12-08
-- ============================================================
--  Une ligne par réglage (clé → valeur), modifiable par l'administrateur
--  sans intervention sur le serveur. Premier réglage :
--    commandes_livreur = 1 : une commande prête est confiée à un livreur
--                            (désignation, enlèvement, livraison) ;
--                        0 : étape livreur en attente — le gestionnaire de
--                            stock expédie lui-même (après l'accord du N+1
--                            de l'Administration), le site réceptionne.
--  Sans cette table, ou sans la ligne, le livreur reste en place (comme
--  avant). Rejouable sans effet.
-- ============================================================

CREATE TABLE IF NOT EXISTS `app_parametres` (
  `cle`         varchar(60)  NOT NULL,
  `valeur`      varchar(250) NOT NULL,
  `modifie_par` int unsigned DEFAULT NULL,
  `modifie_le`  datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`cle`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `app_parametres` (`cle`, `valeur`) VALUES ('commandes_livreur', '1');
