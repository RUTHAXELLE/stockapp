-- ============================================================
--  Équipements numérotés commandés par un site (PostgreSQL)
--
--  Le gestionnaire de stock scanne, à la préparation, les équipements
--  (informatique, opérationnel) qui partent avec la ligne de commande :
--  ils lui sont réservés (equipements.commande_ligne_id), passent en
--  transit à l'expédition, puis sont affectés au site à la réception.
--
--  Rejouable.
-- ============================================================

ALTER TABLE equipements ADD COLUMN IF NOT EXISTS commande_ligne_id INTEGER
    REFERENCES commande_lignes(id) ON DELETE SET NULL;

CREATE INDEX IF NOT EXISTS idx_equipements_commande_ligne ON equipements (commande_ligne_id);
