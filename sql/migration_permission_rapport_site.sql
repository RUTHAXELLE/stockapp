-- ============================================================
--  Rapport hebdomadaire / mensuel du site en PDF (Point journalier)
--  2026-12-12
-- ============================================================
--  Nouveau droit « Rapport hebdo / mensuel du site » (module
--  point_rapport_site), réglable dans Administration → Permissions.
--  Il commande le bouton « Rapport du site (PDF) » de la page Point
--  journalier (pages/operations/point_periode_pdf.php), réservé au
--  coordinateur de site et pour le site de son compte : cocher le droit
--  pour un autre rôle n'a pas d'effet (pj_peut_rapport_site(),
--  includes/session.php).
--
--  Accordé au départ au rôle coordinateur_site, en lecture. Sans cette
--  migration, le bouton reste caché à tout le monde.
--  Rejouable sans effet.
-- ============================================================
INSERT INTO permissions (role_id, module, can_read)
SELECT r.id, 'point_rapport_site', 1
FROM roles r
WHERE r.slug = 'coordinateur_site'
ON CONFLICT (role_id, module) DO NOTHING;
