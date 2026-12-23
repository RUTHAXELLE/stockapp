<?php
// ============================================================
//  pages/mouvements_equipements.php  —  Historique des mouvements
// ============================================================
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/notifications.php';
require_once __DIR__ . '/../includes/upload.php';

require_auth();
require_permission('affectations', 'can_read');

$user        = current_user();
$page_title  = 'Historique des mouvements';
$active_page = 'mouvements_equipements';

// ── BON DE TRANSFERT DE MATÉRIEL (PDF) d'un mouvement : le document qui
//    accompagne l'équipement d'un site à l'autre et que l'expéditeur, le
//    transporteur et le réceptionnaire signent.
// Un même transfert (réception d'une commande, affectation en lot) crée un
// mouvement par équipement. Sont du même transfert : même type, même
// provenance, même destination, même personne attribuée, même auteur, même
// observation, enregistrés à moins de 2 minutes d'intervalle.
const MOUV_MEME_TRANSFERT = "m2.type = me.type
    AND m2.site_source_id <=> me.site_source_id
    AND m2.site_dest_id   <=> me.site_dest_id
    AND m2.user_dest_id   <=> me.user_dest_id
    AND m2.created_by     <=> me.created_by
    AND COALESCE(m2.notes,'') = COALESCE(me.notes,'')
    AND m2.created_at BETWEEN me.created_at - INTERVAL 2 MINUTE AND me.created_at + INTERVAL 2 MINUTE";

if (isset($_GET['bon_transfert'])) {
    $m = db_fetch_one(
        "SELECT me.*, e.numero_serie_interne, e.numero_serie_origine, e.marque, e.modele, e.etat,
                COALESCE(n.libelle,'—') AS type_equip,
                s1.nom AS site_source, s2.nom AS site_dest,
                CONCAT(u.prenom,' ',u.nom) AS agent, CONCAT(ud.prenom,' ',ud.nom) AS user_dest
         FROM mouvements_equipements me
         JOIN equipements e ON e.id=me.equipement_id
         LEFT JOIN nomenclatures n ON n.id=e.nomenclature_id
         LEFT JOIN sites s1 ON s1.id=me.site_source_id
         LEFT JOIN sites s2 ON s2.id=me.site_dest_id
         LEFT JOIN users u  ON u.id=me.created_by
         LEFT JOIN users ud ON ud.id=me.user_dest_id
         WHERE me.id=?", [(int)$_GET['bon_transfert']]);
    if (!$m) { http_response_code(404); exit('Mouvement introuvable.'); }
    $items = [$m];
    if (!empty($_GET['groupe'])) {
        $items = db_fetch_all(
            "SELECT e.numero_serie_interne, e.numero_serie_origine, e.marque, e.modele, e.etat,
                    COALESCE(n.libelle,'—') AS type_equip, m2.id
             FROM mouvements_equipements me
             JOIN mouvements_equipements m2 ON " . MOUV_MEME_TRANSFERT . "
             JOIN equipements e ON e.id = m2.equipement_id
             LEFT JOIN nomenclatures n ON n.id = e.nomenclature_id
             WHERE me.id = ?
             ORDER BY n.libelle, e.numero_serie_interne", [(int)$m['id']]) ?: [$m];
    }
    _bon_transfert_pdf($m, $items);
}

function _bon_transfert_pdf(array $m, array $items): void {
    $autoload = __DIR__ . '/../vendor/autoload.php';
    if (!file_exists($autoload)) { header('Content-Type: text/plain'); echo 'Dompdf non installé.'; exit; }
    require_once $autoload;
    $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $groupe = count($items) > 1;
    $ref_id = $groupe ? min(array_map('intval', array_column($items, 'id'))) : (int)$m['id'];
    $num   = ($groupe ? 'BTG-' : 'BT-') . date('Ymd', strtotime($m['created_at'])) . '-' . str_pad((string)$ref_id, 5, '0', STR_PAD_LEFT);
    $date  = date('d/m/Y à H:i', strtotime($m['created_at']));
    $types = ['entree' => 'Entrée', 'sortie' => 'Sortie', 'transfert' => 'Transfert', 'reforme' => 'Réforme', 'maintenance' => 'Maintenance',
              'hs' => 'Hors service', 'utilisation' => 'Mise en utilisation', 'epuise' => 'Épuisé'];
    $type  = $types[$m['type']] ?? ucfirst((string)$m['type']);
    $etats = ['neuf' => 'Neuf', 'bon' => 'Bon', 'usage' => 'Usagé', 'endommage' => 'Endommagé', 'hs' => 'Hors service'];
    $source = $m['site_source'] ?: ($m['type'] === 'entree' ? 'Stock central' : '-');
    $dest   = $m['site_dest'] ?: ($m['type'] === 'sortie' || $m['type'] === 'reforme' ? 'Sortie du parc' : 'Stock central');

    $th = "background:#06033A;color:white;padding:8px 9px;font-size:9px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;border:1px solid #1a1060";
    $td = "padding:8px 9px;border:1px solid #d1d5db;vertical-align:middle";
    $info = fn(string $k, string $v, string $w = '33%') => "<td width='$w' style='background:#f8f9fa;border:1px solid #e2e8f0;padding:8px 12px'>
        <div style='font-size:9px;text-transform:uppercase;color:#888;font-weight:bold;letter-spacing:.5px'>$k</div>
        <div style='font-size:12px;font-weight:bold;color:#06033A;margin-top:3px'>$v</div></td>";
    $case = fn(string $titre, string $nom) => "<td width='33%' style='border:1.5px solid #1B75BC;padding:12px 14px;vertical-align:top'>
        <div style='font-size:11px;font-weight:bold;color:#06033A;border-bottom:1px solid #e2e8f0;padding-bottom:6px;margin-bottom:10px'>$titre</div>
        <div style='font-size:9px;color:#888'>Nom :</div>" . ($nom !== ''
            ? "<div style='font-size:12px;font-weight:700;color:#06033A;margin-bottom:8px'>" . $e($nom) . "</div>"
            : "<div style='border-bottom:1px solid #ccc;height:18px;margin-bottom:8px'></div>") . "
        <div style='font-size:9px;color:#888'>Date et heure :</div><div style='border-bottom:1px solid #ccc;height:18px;margin-bottom:8px'></div>
        <div style='font-size:9px;color:#888'>Signature :</div><div style='height:44px'></div></td>";
    $lignes = ''; $i = 0;
    foreach ($items as $it) {
        $bg = ++$i % 2 ? '#ffffff' : '#f0f4ff';
        $materiel = trim(($it['marque'] ?? '') . ' ' . ($it['modele'] ?? ''));
        $lignes .= "<tr>
        <td style='background:$bg;$td;text-align:center;color:#555'>$i</td>
        <td style='background:$bg;$td;font-family:Courier;font-weight:bold'>" . $e($it['numero_serie_interne']) . "</td>
        <td style='background:$bg;$td'><strong>" . $e($it['type_equip']) . "</strong></td>
        <td style='background:$bg;$td'>" . $e($materiel ?: '-') . "</td>
        <td style='background:$bg;$td;font-family:Courier'>" . $e($it['numero_serie_origine'] ?: '-') . "</td>
        <td style='background:$bg;$td;text-align:center'>" . $e($etats[$it['etat']] ?? ($it['etat'] ?: '-')) . "</td>
        <td style='background:$bg;$td;width:55px'></td>
      </tr>";
    }
    $notes = trim((string)($m['notes'] ?? ''));

    $html = "<!DOCTYPE html><html><head><meta charset='UTF-8'><title>" . $e($num) . "</title>
    <style>@page { margin: 1.5cm 1.5cm 2cm 1.5cm; } * { box-sizing: border-box; margin: 0; padding: 0; }
    body { font-family: Helvetica, Arial, sans-serif; font-size: 11px; color: #1a1a2e; }</style></head><body>
    <table width='100%' style='border-collapse:collapse;background-color:#06033A'><tr>
      <td style='padding:14px 18px;vertical-align:middle;width:110px'><div style='background:white;border-radius:6px;padding:5px 8px;display:inline-block'>" . pdf_logo_img('38px') . "</div></td>
      <td style='padding:14px 18px;vertical-align:middle'>
        <div style='color:white;font-size:17px;font-weight:bold'>BON DE TRANSFERT DE MATÉRIEL</div>
        <div style='color:rgba(255,255,255,0.65);font-size:10px;margin-top:3px'>Express Multiservices CI &mdash; EMUCI &nbsp;|&nbsp; Mouvement : " . $e($type) . "</div></td>
      <td align='right' style='padding:14px 18px;vertical-align:middle'><div style='color:#00AEEF;font-size:16px;font-weight:bold;letter-spacing:1px'>" . $e($num) . "</div></td>
    </tr></table>
    <div style='height:5px;background-color:#1B75BC;margin-bottom:16px'></div>
    <table width='100%' style='border-collapse:collapse;margin-bottom:14px'>
      <tr>" . $info('Provenance', $e($source)) . $info('Destination', $e($dest)) . $info('Date du mouvement', $date) . "</tr>
      <tr>" . $info('Enregistré par', $e(trim((string)$m['agent']) ?: 'Système')) . $info('Attribué à', $e(trim((string)$m['user_dest']) ?: '-')) . $info('Type de mouvement', $e($type)) . "</tr>
    </table>"
    . ($notes !== '' ? "<div style='background:#f0f7ff;border:1px solid #bfdbfe;padding:9px 13px;margin-bottom:14px'>
        <div style='font-size:9px;text-transform:uppercase;color:#1D4ED8;font-weight:700;letter-spacing:.5px;margin-bottom:4px'>Observations</div>
        <div style='font-size:11px'>" . nl2br($e($notes)) . "</div></div>" : '') . "
    <table width='100%' style='border-collapse:collapse;margin-bottom:12px'>
      <thead><tr>
        <th style='$th;text-align:center;width:24px'>#</th>
        <th style='$th;text-align:left'>N° interne</th><th style='$th;text-align:left'>Désignation</th>
        <th style='$th;text-align:left'>Marque / modèle</th><th style='$th;text-align:left'>N° série fabricant</th>
        <th style='$th;text-align:center'>État</th><th style='$th;text-align:center'>Reçu</th>
      </tr></thead>
      <tbody>$lignes</tbody>
    </table>
    <div style='font-size:11px;font-weight:bold;color:#06033A;text-align:right;margin-bottom:8px'>Total : " . count($items) . " équipement(s)</div>
    <div style='font-size:9px;color:#666;margin-bottom:6px'>À l'arrivée, le réceptionnaire contrôle le matériel (numéros et état), coche la colonne « Reçu » et signe ce bon.</div>
    <table width='100%' style='border-collapse:separate;border-spacing:10px 0;margin-top:22px'><tr>"
      . $case('Remis par (' . $e($source) . ')', '')
      . $case('Transporteur', '')
      . $case('Reçu par (' . $e($dest) . ')', trim((string)$m['user_dest'])) . "
    </tr></table>
    </body></html>";

    $options = new \Dompdf\Options();
    $options->set('defaultFont', 'Helvetica');
    $options->set('isRemoteEnabled', false);
    $dompdf = new \Dompdf\Dompdf($options);
    $dompdf->loadHtml($html);
    $dompdf->setPaper('A4', 'portrait');
    $dompdf->render();
    $dompdf->stream($num . '.pdf', ['Attachment' => false]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && is_ajax()) {
    header('Content-Type: application/json');
    $action = $_POST['action'] ?? '';

    // ── RETOUR EN STOCK (désaffecter)
    if ($action === 'retour') {
        require_permission('affectations', 'can_update');
        $equip_id = (int)($_POST['equipement_id'] ?? 0);
        $notes    = trim($_POST['notes'] ?? '');
        if (!$notes) json_response(false, 'Motif du retour obligatoire.');
        $equip    = db_fetch_one("SELECT * FROM equipements WHERE id=? AND actif=1", [$equip_id]);
        if (!$equip) json_response(false, 'Équipement introuvable.');

        db_begin();
        try {
            // Relu sous verrou : rejouer le retour d'un équipement déjà en
            // stock créait un mouvement « sortie » sans site à chaque appel.
            $equip = db_fetch_one("SELECT * FROM equipements WHERE id=? AND actif=1 FOR UPDATE", [$equip_id]);
            if (!$equip || (empty($equip['site_id']) && empty($equip['utilisateur_id']))) {
                db_rollback();
                json_response(false, 'Cet équipement est déjà en stock.');
            }
            db_query(
                "INSERT INTO mouvements_equipements (equipement_id,type,site_source_id,notes,created_by)
                 VALUES (?,?,?,?,?)",
                [$equip_id, 'sortie', $equip['site_id'], $notes, $user['id']]
            );
            // Retour complet : sans site, l'équipement est « en stock » (ou HS)
            // et n'a plus d'utilisateur. Laisser « Affecté » ou « En
            // utilisation » le faisait compter sur un site qu'il a quitté.
            db_query("UPDATE equipements SET site_id=NULL, utilisateur_id=NULL,
                             statut_stock = CASE WHEN etat='hs' THEN 'hs' ELSE 'en_stock' END
                      WHERE id=?", [$equip_id]);
            if (db_colonne_existe('equipements', 'agent_id'))
                db_query("UPDATE equipements SET agent_id=NULL WHERE id=?", [$equip_id]);
            audit_log($user['id'], 'UPDATE', 'affectations', $equip_id,
                "Retour stock {$equip['numero_serie_interne']}");
            db_commit();
            json_response(true, 'Équipement remis en stock.');
        } catch (Exception $e) {
            db_rollback();
            json_response(false, 'Erreur : ' . $e->getMessage());
        }
    }

    json_response(false, 'Action inconnue.');
}

// ============================================================
//  LISTE DES MOUVEMENTS
// ============================================================
$page     = max(1, (int)($_GET['page'] ?? 1));
$per_page = 30;
$f_site   = (int)($_GET['site']   ?? 0);
$f_type   = trim($_GET['type_mouv'] ?? '');

$where  = ['1=1'];
$params = [];
if ($f_site)  { $where[] = '(me.site_source_id=? OR me.site_dest_id=?)'; $params[] = $f_site; $params[] = $f_site; }
if ($f_type)  { $where[] = 'me.type=?'; $params[] = $f_type; }

$wsql   = implode(' AND ', $where);
$total  = (int)db_fetch_value("SELECT COUNT(*) FROM mouvements_equipements me WHERE $wsql", $params);
$offset = ($page - 1) * $per_page;

$mouvements = db_fetch_all(
    "SELECT me.*, e.numero_serie_interne, COALESCE(n.libelle,'—') AS type_equip,
            s1.nom AS site_source, s2.nom AS site_dest,
            CONCAT(u.prenom,' ',u.nom) AS agent,
            CONCAT(ud.prenom,' ',ud.nom) AS user_dest,
            (SELECT COUNT(*) FROM mouvements_equipements m2 WHERE " . MOUV_MEME_TRANSFERT . ") AS nb_transfert
     FROM mouvements_equipements me
     JOIN equipements e ON e.id=me.equipement_id
     LEFT JOIN nomenclatures n ON n.id=e.nomenclature_id
     LEFT JOIN sites s1 ON s1.id=me.site_source_id
     LEFT JOIN sites s2 ON s2.id=me.site_dest_id
     LEFT JOIN users u  ON u.id=me.created_by
     LEFT JOIN users ud ON ud.id=me.user_dest_id
     WHERE $wsql
     ORDER BY me.created_at DESC
     LIMIT ? OFFSET ?",
    array_merge($params, [$per_page, $offset])
);

$sites_list = db_fetch_all("SELECT id,nom,type FROM sites WHERE actif=1 ORDER BY nom");

include __DIR__ . '/../templates/header.php';
?>
<style>
.mouv-type{font-size:12px;font-weight:700;padding:3px 8px;border-radius:5px;text-transform:uppercase;letter-spacing:.5px}
.mouv-type.entree    {background:#d5f5e3;color:#1e8449}
.mouv-type.sortie    {background:#fef9e7;color:#9a7d0a}
.mouv-type.transfert {background:#d6eaf8;color:#1a5276}
.mouv-type.reforme   {background:#fdedec;color:#922b21}
.mouv-type.maintenance{background:#faf5ff;color:#6b21a8}
.mouv-row{display:flex;align-items:flex-start;gap:12px;padding:12px 0;border-bottom:1px solid var(--border)}
.mouv-row:last-child{border-bottom:none}
.mouv-info{flex:1}
.mouv-equip{font-family:monospace;font-weight:700;font-size:13px;color:var(--navy)}
.mouv-detail{font-size:12px;color:var(--muted);margin-top:2px}
.mouv-date{font-size:12px;color:var(--muted);white-space:nowrap}
.mouv-scroll{max-height:600px;overflow-y:auto}
/* Téléphone : la date et les boutons passent sous le détail du mouvement. */
@media (max-width:768px){.mouv-row{flex-wrap:wrap;gap:8px 10px}.mouv-info{flex:1 1 calc(100% - 130px);min-width:0}.mouv-date{flex:1 1 100%}}

.modal-overlay{display:none;position:fixed;inset:0;z-index:500;background:rgba(13,31,53,.5);backdrop-filter:blur(4px);align-items:center;justify-content:center}
.modal-overlay.open{display:flex}
.modal{background:white;border-radius:16px;width:560px;max-width:95vw;max-height:92vh;overflow-y:auto;animation:mIn .25s cubic-bezier(.22,1,.36,1)}
@keyframes mIn{from{opacity:0;transform:scale(.95)}to{opacity:1;transform:scale(1)}}
.mhdr{padding:18px 24px;border-bottom:1px solid var(--border);display:flex;align-items:center;justify-content:space-between;position:sticky;top:0;background:white;z-index:10}
.mhdr h3{font-family:'Montserrat',sans-serif;font-size:17px;font-weight:700}
.mclose{width:32px;height:32px;border-radius:8px;border:1px solid var(--border);background:none;cursor:pointer;font-size:16px;display:flex;align-items:center;justify-content:center}
.mbody{padding:24px}
.mfoot{padding:14px 24px;border-top:1px solid var(--border);display:flex;justify-content:flex-end;gap:10px;position:sticky;bottom:0;background:white}
</style>

<!-- FILTRES MOUVEMENTS -->
<div style="display:flex;gap:8px;margin-bottom:16px;flex-wrap:wrap">
  <form method="GET" style="display:flex;gap:8px;flex-wrap:wrap;flex:1;min-width:0">
    <select name="site" class="fsel" aria-label="Filtrer par site" onchange="this.form.submit()" style="padding:9px 12px;border:1.5px solid var(--border);border-radius:9px;font-size:13px;background:white;cursor:pointer;outline:none;font-family:'DM Sans',sans-serif;max-width:100%">
      <option value="">Tous les sites</option>
      <?php foreach($sites_list as $s): ?>
      <option value="<?= $s['id'] ?>" <?= $f_site===$s['id']?'selected':'' ?>><?= h($s['nom']) ?></option>
      <?php endforeach; ?>
    </select>
    <select name="type_mouv" class="fsel" aria-label="Filtrer par type de mouvement" onchange="this.form.submit()" style="padding:9px 12px;border:1.5px solid var(--border);border-radius:9px;font-size:13px;background:white;cursor:pointer;outline:none;font-family:'DM Sans',sans-serif">
      <option value="">Tous types</option>
      <option value="entree"    <?= $f_type==='entree'?'selected':'' ?>>Entrée</option>
      <option value="sortie"    <?= $f_type==='sortie'?'selected':'' ?>>Sortie</option>
      <option value="transfert" <?= $f_type==='transfert'?'selected':'' ?>>Transfert</option>
      <option value="reforme"   <?= $f_type==='reforme'?'selected':'' ?>>Réforme</option>
      <option value="maintenance" <?= $f_type==='maintenance'?'selected':'' ?>>Maintenance</option>
    </select>
    <?php if($f_site||$f_type): ?>
    <a href="mouvements_equipements.php" style="padding:9px 14px;border:1.5px solid var(--border);border-radius:9px;font-size:13px;background:white;text-decoration:none;color:var(--text)"><i class="ph ph-x" aria-hidden="true"></i> Reset</a>
    <?php endif; ?>
  </form>
  <?php if(can('affectations','can_export')): ?>
  <a href="<?= APP_URL ?>/api/export.php?type=mouvements<?= $f_site ? '&site='.$f_site : '' ?><?= $f_type ? '&type_mouv='.urlencode($f_type) : '' ?>" class="btn btn-secondary btn-sm"><i class="ph ph-download-simple" aria-hidden="true"></i> Excel</a>
  <?php endif; ?>
</div>

<!-- HISTORIQUE DES MOUVEMENTS -->
<div class="card" style="margin-bottom:20px">
  <div class="card-header">
    <h3><i class="ph ph-clipboard-text" aria-hidden="true"></i> Historique des mouvements <span style="font-size:13px;font-weight:400;color:var(--muted)">(<?= fmt_number($total) ?>)</span></h3>
  </div>
  <div class="<?= count($mouvements) > 5 ? 'mouv-scroll' : '' ?>" style="padding:4px 20px">
    <?php if(empty($mouvements)): ?>
    <div style="text-align:center;padding:40px;color:var(--muted)">Aucun mouvement enregistré.</div>
    <?php else: foreach($mouvements as $m): ?>
    <div class="mouv-row">
      <span class="mouv-type <?= h($m['type']) ?>"><?= h($m['type']) ?></span>
      <div class="mouv-info">
        <div class="mouv-equip"><?= h($m['numero_serie_interne']) ?> <span style="font-family:'DM Sans';font-size:12px;font-weight:400;color:var(--muted)">· <?= h($m['type_equip']) ?></span></div>
        <div class="mouv-detail">
          <?php if($m['site_source']): ?>De : <strong><?= h($m['site_source']) ?></strong><?php endif; ?>
          <?php if($m['site_dest']): ?> → <strong><?= h($m['site_dest']) ?></strong><?php endif; ?>
          <?php if($m['user_dest']): ?> · <i class="ph ph-user" aria-hidden="true"></i> <?= h($m['user_dest']) ?><?php endif; ?>
          <?php if($m['notes']): ?><br><em><?= h($m['notes']) ?></em><?php endif; ?>
          <?php if(!empty($m['fichier_bl'])): ?>
          <br><?= upload_link($m['fichier_bl'],'bl','<i class="ph ph-paperclip" aria-hidden="true"></i> Bon de livraison') ?>
          <?php endif; ?>
        </div>
        <div class="mouv-detail">par <?= h($m['agent'] ?? 'Système') ?></div>
      </div>
      <div class="mouv-date"><?= fmt_datetime($m['created_at']) ?></div>
      <a class="btn btn-secondary btn-sm" href="mouvements_equipements.php?bon_transfert=<?= (int)$m['id'] ?>" target="_blank" rel="noopener" title="Bon de transfert de matériel (PDF)" aria-label="Bon de transfert de matériel (PDF)"><i class="ph ph-file-pdf" aria-hidden="true"></i> Bon</a>
      <?php if((int)$m['nb_transfert'] > 1): ?>
      <a class="btn btn-secondary btn-sm" href="mouvements_equipements.php?bon_transfert=<?= (int)$m['id'] ?>&amp;groupe=1" target="_blank" rel="noopener" title="Bon groupé : les <?= (int)$m['nb_transfert'] ?> équipements de ce transfert sur une seule feuille" aria-label="Bon groupé de <?= (int)$m['nb_transfert'] ?> équipements (PDF)"><i class="ph ph-files" aria-hidden="true"></i> Groupé (<?= (int)$m['nb_transfert'] ?>)</a>
      <?php endif; ?>
      <?php if(can('affectations','can_update') && in_array($m['type'],['entree','transfert'])): ?>
      <button class="btn btn-secondary btn-sm" onclick="openRetour(<?= (int)$m['equipement_id'] ?>,<?= htmlspecialchars(json_encode((string)$m['numero_serie_interne']), ENT_QUOTES) ?>)" title="Retour stock">↩</button>
      <?php endif; ?>
    </div>
    <?php endforeach; endif; ?>
  </div>
  <?= pagination($total,$per_page,$page,'mouvements_equipements.php?'.http_build_query(['site'=>$f_site,'type_mouv'=>$f_type])) ?>
</div>

<!-- MODAL RETOUR STOCK -->
<div class="modal-overlay" id="mRetour">
  <div class="modal">
    <div class="mhdr"><h3>↩ Retour en stock</h3><button class="mclose" onclick="document.getElementById('mRetour').classList.remove('open')"><i class="ph ph-x" aria-hidden="true"></i></button></div>
    <div class="mbody">
      <input type="hidden" id="rEquipId">
      <div class="alert alert-warning">L'équipement <strong id="rEquipNum"></strong> sera retiré de son site et remis en stock central.</div>
      <div class="form-group" style="margin-top:16px"><label>Motif du retour</label>
        <textarea class="form-control" id="rNotes" rows="3" placeholder="Raison du retour…"></textarea>
      </div>
    </div>
    <div class="mfoot">
      <button class="btn btn-secondary" onclick="document.getElementById('mRetour').classList.remove('open')">Annuler</button>
      <button class="btn btn-primary" onclick="saveRetour()">↩ Confirmer le retour</button>
    </div>
  </div>
</div>

<script>
function openRetour(id,num){
  document.getElementById('rEquipId').value=id;
  document.getElementById('rEquipNum').textContent=num;
  document.getElementById('rNotes').value='';
  document.getElementById('mRetour').classList.add('open');
}
function saveRetour(){
  ap({action:'retour',equipement_id:document.getElementById('rEquipId').value,notes:document.getElementById('rNotes').value})
    .then(d=>{toast(d.message,d.success?'success':'danger');if(d.success){document.getElementById('mRetour').classList.remove('open');setTimeout(()=>location.reload(),900);}});
}

function ap(data){
  const fd=new FormData();
  for(const[k,v]of Object.entries(data))if(v!==undefined)fd.append(k,v);
  return fetch(window.location.href,{method:'POST',headers:{'X-Requested-With':'XMLHttpRequest'},body:fd}).then(r=>r.json());
}
document.getElementById('mRetour').addEventListener('click',e=>{if(e.target===e.currentTarget)e.currentTarget.classList.remove('open');});
</script>

<?php include __DIR__ . '/../templates/footer.php'; ?>
