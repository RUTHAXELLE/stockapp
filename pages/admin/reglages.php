<?php
// ============================================================
//  pages/admin/reglages.php — Réglages de l'application
//  (sql/migration_app_parametres_mysql.sql). Premier réglage : l'étape
//  livreur des commandes, mise en attente ou remise en service sans
//  intervention sur le serveur.
// ============================================================
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/audit.php';
require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../includes/commande_flux.php';

require_auth();

$user        = current_user();
// Réservé aux administrateurs : un réglage change le circuit de tous
// (qui expédie, quand le stock est débité), pas seulement les comptes.
if (!in_array($user['role_slug'] ?? '', ['admin', 'superadmin'], true)) {
    http_response_code(403);
    include __DIR__ . '/../../templates/403.php';
    exit;
}
$page_title  = 'Réglages';
$active_page = 'reglages';
$pret        = app_parametres_pret();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && is_ajax()) {
    header('Content-Type: application/json');
    if (!$pret) json_response(false, "La migration des réglages (migration_app_parametres_mysql.sql) n'est pas jouée sur cette base.");
    if (($_POST['action'] ?? '') === 'livreur') {
        if (!cflux_actif()) json_response(false, "Le circuit préparation / livreur n'est pas installé sur cette base.");
        $actif = ($_POST['valeur'] ?? '') === '1';
        $avant = app_param('commandes_livreur') !== '0';
        app_param_set('commandes_livreur', $actif ? '1' : '0', (int)$user['id']);
        audit_log($user['id'], 'UPDATE', 'app_parametres', 0,
            $actif ? 'Livraison des commandes par livreur remise en service' : 'Livraison des commandes par livreur mise en attente');
        // Mise en attente : les commandes déjà prêtes sans livreur n'avaient
        // jamais fait l'objet d'une demande d'accord (elle partait à la
        // désignation du livreur) — on la fait maintenant.
        $demandes = 0;
        if (!$actif && $avant && cflux_autorisation_active()) {
            foreach (db_fetch_all("SELECT * FROM commandes WHERE statut='prete_enlevement' AND livreur_id IS NULL
                                      AND enlevement_autorise_at IS NULL AND enlevement_refuse_at IS NULL") as $_c) {
                cflux_demander_autorisation_expedition($_c);
                $demandes++;
            }
        }
        json_response(true, $actif
            ? 'Livraison par livreur remise en service : le gestionnaire de stock désigne de nouveau un livreur pour chaque commande prête.'
            : 'Livraison par livreur en attente : le gestionnaire de stock expédie lui-même les commandes prêtes, le site les réceptionne.'
              . ($demandes ? " Autorisation demandée pour $demandes commande(s) déjà prête(s)." : ''));
    }
    json_response(false, 'Action inconnue.');
}

$livreur = $pret ? app_param('commandes_livreur') !== '0' : true;
$maj = $pret ? db_fetch_one(
    "SELECT p.modifie_le, CONCAT(u.prenom,' ',u.nom) AS par
       FROM app_parametres p LEFT JOIN users u ON u.id = p.modifie_par
      WHERE p.cle = 'commandes_livreur' AND p.modifie_par IS NOT NULL") : null;
// Commandes déjà confiées à un livreur : ce que la bascule change pour elles.
$en_cours = cflux_actif() ? db_fetch_one(
    "SELECT SUM(CASE WHEN statut='prete_enlevement' AND livreur_id IS NOT NULL THEN 1 ELSE 0 END) AS a_recuperer,
            SUM(CASE WHEN statut='en_cours_livraison' AND livreur_id IS NOT NULL THEN 1 ELSE 0 END) AS en_route,
            SUM(CASE WHEN statut='prete_enlevement' AND livreur_id IS NULL THEN 1 ELSE 0 END) AS pretes_sans
       FROM commandes") : null;

include __DIR__ . '/../../templates/header.php';
?>
<style>
.rg-ligne{display:flex;gap:18px;align-items:flex-start;justify-content:space-between;flex-wrap:wrap;padding:18px}
.rg-texte{flex:1;min-width:280px;max-width:72ch;font-size:13.5px;line-height:1.55}
.rg-texte h4{font-size:15px;margin:0 0 4px;color:var(--navy)}
.rg-etat{font-size:12px;font-weight:700;padding:3px 10px;border-radius:12px;white-space:nowrap}
.rg-etat.on{background:#d5f5e3;color:#1e8449}
.rg-etat.off{background:#fef3c7;color:#92400e}
.rg-note{margin-top:10px;font-size:12.5px;color:#475569;background:#f8fafc;border:1px solid var(--border);border-radius:9px;padding:10px 12px}
.rg-note ul{margin:4px 0 0 18px;padding:0}
.rg-alerte{border-radius:10px;padding:12px 16px;margin-bottom:14px;font-size:13px;background:#fdedec;color:#922b21;border:1px solid #f5b7b1}
</style>

<?php if (!$pret): ?>
<div class="rg-alerte"><i class="ph ph-warning" aria-hidden="true"></i>
  La migration des réglages (<code>sql/migration_app_parametres_mysql.sql</code>) n'est pas jouée sur cette base : les réglages gardent leur valeur par défaut.</div>
<?php endif; ?>

<div class="card">
  <div class="card-header"><h3><i class="ph ph-truck" aria-hidden="true"></i> Commandes</h3></div>
  <div class="rg-ligne">
    <div class="rg-texte">
      <h4>Livraison par un livreur
        <span class="rg-etat <?= $livreur ? 'on' : 'off' ?>"><?= $livreur ? 'En service' : 'En attente' ?></span></h4>
      <?php if ($livreur): ?>
      Une commande prête est confiée à un livreur : le gestionnaire de stock le désigne, un N+1 de l'Administration autorise l'enlèvement, le livreur récupère puis livre au site, qui réceptionne.
      <?php else: ?>
      Le gestionnaire de stock expédie lui-même la commande prête, après l'autorisation d'un N+1 de l'Administration. Le stock des dépôts est débité à l'expédition et le site réceptionne directement, avec le bon de livraison signé.
      <?php endif; ?>
      <?php if ($maj): ?>
      <div style="font-size:12px;color:var(--muted);margin-top:6px">Modifié le <?= h(fmt_datetime($maj['modifie_le'])) ?> par <?= h($maj['par'] ?? '—') ?></div>
      <?php endif; ?>
      <?php if ($en_cours): ?>
      <div class="rg-note">
        <?php if ($livreur): ?>
        <strong>Si vous mettez le livreur en attente :</strong>
        <ul>
          <li><?= (int)$en_cours['pretes_sans'] ?> commande(s) prête(s) sans livreur : l'autorisation d'enlèvement est demandée tout de suite aux N+1 de l'Administration, puis le gestionnaire de stock les expédie ;</li>
          <li><?= (int)$en_cours['a_recuperer'] ?> commande(s) confiée(s) à un livreur, pas encore récupérée(s) : le gestionnaire de stock les expédie (le livreur est prévenu qu'il ne doit plus les récupérer) ;</li>
          <li><?= (int)$en_cours['en_route'] ?> commande(s) en route avec un livreur : le site peut les réceptionner sans attendre la confirmation du livreur ;</li>
          <li>les livreurs gardent leur compte, sans nouvelle commande.</li>
        </ul>
        <?php else: ?>
        <strong>Si vous remettez le livreur en service :</strong>
        <ul>
          <li><?= (int)$en_cours['pretes_sans'] ?> commande(s) prête(s), pas encore expédiée(s) : le gestionnaire de stock leur désigne un livreur ; l'autorisation déjà donnée est gardée pour ce premier livreur, elle n'est redemandée que si l'on change ensuite de livreur ;</li>
          <li>les commandes déjà expédiées sans livreur restent réceptionnables directement par le site.</li>
        </ul>
        <?php endif; ?>
      </div>
      <?php endif; ?>
    </div>
    <?php if ($pret && cflux_actif()): ?>
    <button class="btn <?= $livreur ? 'btn-secondary' : 'btn-primary' ?>" onclick="basculerLivreur(<?= $livreur ? 0 : 1 ?>)">
      <i class="ph <?= $livreur ? 'ph-pause' : 'ph-play' ?>" aria-hidden="true"></i>
      <?= $livreur ? 'Mettre le livreur en attente' : 'Remettre le livreur en service' ?></button>
    <?php endif; ?>
  </div>
</div>

<script>
function basculerLivreur(valeur) {
  if (!confirm(valeur
      ? 'Remettre la livraison par livreur en service ? Les commandes prêtes devront de nouveau être confiées à un livreur.'
      : 'Mettre la livraison par livreur en attente ? Le gestionnaire de stock expédiera lui-même les commandes prêtes.')) return;
  const fd = new FormData();
  fd.append('action', 'livreur');
  fd.append('valeur', valeur);
  fetch(window.location.pathname, {method: 'POST', headers: {'X-Requested-With': 'XMLHttpRequest'}, body: fd})
    .then(r => r.json())
    .then(d => { alert(d.message || (d.success ? 'Fait.' : 'Échec.')); if (d.success) location.reload(); })
    .catch(() => alert('Erreur réseau.'));
}
</script>

<?php include __DIR__ . '/../../templates/footer.php'; ?>
