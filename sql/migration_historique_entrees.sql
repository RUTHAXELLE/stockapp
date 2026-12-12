-- ============================================================
--  Historique des entrées de stock — 2026-12-12
-- ============================================================
--  1. Table mouvements_rivets : chaque approvisionnement (entree) et
--     chaque ajustement de stock de rivets y laisse une ligne (jusqu'ici
--     seul le Journal d'audit en gardait une trace, en texte).
--  2. Droit « Historique des entrées de stock » (module historique_entrees)
--     pour la page pages/historique_entrees.php, accordé au gestionnaire
--     de stock ; l'administrateur y a accès d'office, comme les titulaires
--     de la fonction « Magasin » des commandes.
--  Rejouable sans effet.
-- ============================================================
CREATE TABLE IF NOT EXISTS mouvements_rivets (
    id              SERIAL PRIMARY KEY,
    site_id         INTEGER NOT NULL REFERENCES sites(id),
    type_rivet      VARCHAR(20) NOT NULL,
    type_mouvement  VARCHAR(20) NOT NULL,      -- entree | ajustement
    quantite        INTEGER NOT NULL,          -- entree : ajoutée ; ajustement : écart (+/-)
    solde_apres     INTEGER,
    notes           TEXT,
    created_by      INTEGER REFERENCES users(id),
    created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_mouvements_rivets_date ON mouvements_rivets (created_at);

INSERT INTO permissions (role_id, module, can_read)
SELECT r.id, 'historique_entrees', 1
FROM roles r
WHERE r.slug = 'gestionnaire_stock'
ON CONFLICT (role_id, module) DO NOTHING;
