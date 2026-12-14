BEGIN;

-- Proforma du fournisseur joint à une offre du comparatif (facultatif) :
-- les valideurs de la FEB voient sur quelle base le fournisseur a été
-- retenu (pages/achats/feb_traitement.php, pages/achats/mes_visas.php).
-- Le fichier lui-même est rangé comme les pièces jointes de la FEB
-- (type 'feb' de includes/upload.php).
ALTER TABLE feb_offres ADD COLUMN IF NOT EXISTS proforma     varchar(255) DEFAULT NULL;
ALTER TABLE feb_offres ADD COLUMN IF NOT EXISTS proforma_nom varchar(255) DEFAULT NULL;

COMMIT;
