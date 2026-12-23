-- ============================================================
--  Demandes internes : trois plateformes de plus (Nextcloud, ERP, Sage X3)
--  dans la liste des accès (création / basculement d'accès, basculement de
--  compte) — MySQL (ligne VPS). Rejouable sans effet de bord.
--
--  Bus POST, présent sur main (add_bus_post_platform.sql) mais jamais
--  porté en MySQL, est ajouté ici : la liste est la même partout.
--
--  La pièce d'identité jointe à une création d'accès ne demande pas de
--  changement de schéma : elle est archivée dans fichiers_archives (type
--  'demande', cf. sql/migration_fichiers_archives_mysql.sql) et son nom est
--  gardé dans di_demandes.champs.
-- ============================================================
INSERT IGNORE INTO di_plateformes (code, label, ordre) VALUES
    ('bus_post',  'Bus POST',  6),
    ('nextcloud', 'Nextcloud', 7),
    ('erp',       'ERP',       8),
    ('sage_x3',   'Sage X3',   9);
