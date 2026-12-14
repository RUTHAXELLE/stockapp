-- ============================================================
--  Proforma du fournisseur joint à une offre du comparatif (facultatif) :
--  les valideurs de la FEB voient sur quelle base le fournisseur a été
--  retenu (pages/achats/feb_traitement.php, pages/achats/mes_visas.php).
--  Le fichier est rangé comme les pièces jointes de la FEB (type 'feb'
--  de includes/upload.php).
--  Rejouable sans effet (MySQL 8 n'a pas ADD COLUMN IF NOT EXISTS).
-- ============================================================

SET @sql := IF((SELECT COUNT(*) FROM information_schema.columns
                 WHERE table_schema = DATABASE() AND table_name = 'feb_offres'
                   AND column_name = 'proforma') = 0,
    'ALTER TABLE `feb_offres` ADD COLUMN `proforma` varchar(255) DEFAULT NULL COMMENT ''Fichier du proforma (uploads/feb)''',
    'SELECT ''proforma déjà présente'' AS info');
PREPARE etape FROM @sql; EXECUTE etape; DEALLOCATE PREPARE etape;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.columns
                 WHERE table_schema = DATABASE() AND table_name = 'feb_offres'
                   AND column_name = 'proforma_nom') = 0,
    'ALTER TABLE `feb_offres` ADD COLUMN `proforma_nom` varchar(255) DEFAULT NULL COMMENT ''Nom d''''origine du proforma''',
    'SELECT ''proforma_nom déjà présente'' AS info');
PREPARE etape FROM @sql; EXECUTE etape; DEALLOCATE PREPARE etape;
