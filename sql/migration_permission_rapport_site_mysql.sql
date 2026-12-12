-- ============================================================
--  Rapport du site (PDF) — droit du coordinateur de site (MySQL)
--  Version MySQL de migration_permission_rapport_site.sql.
--  Rejouable sans effet.
-- ============================================================
INSERT IGNORE INTO permissions (role_id, module, can_read)
SELECT r.id, 'point_rapport_site', 1 FROM roles r WHERE r.slug = 'coordinateur_site';
