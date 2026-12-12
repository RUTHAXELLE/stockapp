<?php
// ============================================================
//  pages/historique_entrees.php — Historique des entrées de stock
// ============================================================
//  Toutes les entrées déclarées, réunies en une liste datée :
//    - articles : « Nouvelle réception » de la page Articles
//      (mouvements_stock, reception_fourn / entree) ;
//    - achats : réceptions au magasin des FEB (feb_receptions) ;
//    - PMMA : « Entrée PMMA », cartons numérotés compris (stock_pmma, entree) ;
//    - rivets : « Approvisionner en rivets » (mouvements_rivets, depuis la
//      migration sql/migration_historique_entrees.sql ; avant, seul le
//      Journal d'audit en gardait la trace) ;
//    - bobines et vignettes créées (mouvements_bobines, entree), visibles
//      seulement avec le droit de lire les bobines ou les vignettes.
//
//  Accès : droit « Historique des entrées de stock » (module
//  historique_entrees, Administration → Permissions), ou fonction
//  « Magasin » des commandes ; administrateurs d'office.
// ============================================================
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/notifications.php';

require_auth();
$user = current_user();
if (!can('historique_entrees', 'can_read') && !droit_fonction(FONCTION_MAGASIN, $user)) {
    http_response_code(403);
    include __DIR__ . '/../templates/403.php';
    exit;
}
$page_title  = 'Historique des entrées de stock';
$active_page = 'historique_entrees';

// ── Sources
$table_existe = fn(string $t): bool => (bool)db_fetch_value(
    "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?", [$t]);
$voir_bobines = can('bobines', 'can_read') || can('vignette', 'can_read');
$SOURCES = [
    'article' => ['Articles',  'Réception fournisseur (page Articles)', 'ph-cube'],
    'achat'   => ['Achats',    'Réception au magasin d\'une FEB',       'ph-shopping-bag'],
    'pmma'    => ['PMMA',      'Entrée PMMA (cartons compris)',         'ph-printer'],
    'rivet'   => ['Rivets',    'Approvisionnement en rivets',           'ph-nut'],
    'bobine'  => ['Bobines',   'Bobine ou vignette créée',              'ph-film-strip'],
];
if (!$voir_bobines) unset($SOURCES['bobine']);

$magasin_id = (int)(db_fetch_value("SELECT id FROM sites WHERE type='magasin' AND actif=1 ORDER BY id LIMIT 1") ?? 0);
// Les articles (articles, mouvements_stock) sont en utf8mb4_general_ci, les
// autres tables en utf8mb4_unicode_ci : sans COLLATE, MySQL refuse l'UNION.
$branches = [];
if ($table_existe('mouvements_stock'))
    $branches['article'] =
        "SELECT m.created_at AS dt, 'article' AS source, COALESCE(m.site_id, $magasin_id) AS site_id,
                a.libelle COLLATE utf8mb4_unicode_ci AS produit, a.code COLLATE utf8mb4_unicode_ci AS detail, m.quantite, a.unite COLLATE utf8mb4_unicode_ci AS unite, CAST(NULL AS SIGNED) AS solde_apres,
                m.reference COLLATE utf8mb4_unicode_ci AS reference, m.notes COLLATE utf8mb4_unicode_ci AS notes, m.created_by
           FROM mouvements_stock m JOIN articles a ON a.id = m.article_id
          WHERE m.type_mouvement IN ('reception_fourn', 'entree')";
if ($table_existe('feb_receptions'))
    $branches['achat'] =
        "SELECT CAST(r.date_reception AS DATETIME) AS dt, 'achat' AS source, fs.site_id,
                COALESCE(a.libelle COLLATE utf8mb4_unicode_ci, fl.designation) AS produit, CONCAT('FEB ', f.numero) AS detail, r.quantite_recue AS quantite,
                COALESCE(a.unite COLLATE utf8mb4_unicode_ci, '') AS unite, CAST(NULL AS SIGNED) AS solde_apres,
                r.bon_livraison AS reference, r.observation AS notes, r.recu_par AS created_by
           FROM feb_receptions r
           JOIN feb_suivi fs ON fs.id = r.feb_suivi_id
           JOIN feb_lignes fl ON fl.id = fs.feb_ligne_id
           JOIN feb f ON f.id = fs.feb_id
           LEFT JOIN articles a ON a.id = fl.article_id";
if ($table_existe('stock_pmma'))
    $branches['pmma'] =
        "SELECT sp.created_at AS dt, 'pmma' AS source, sp.site_id, sp.type_pmma AS produit, NULL AS detail,
                sp.quantite, 'unités' AS unite, CAST(NULL AS SIGNED) AS solde_apres, NULL AS reference, sp.notes, sp.created_by
           FROM stock_pmma sp WHERE sp.type_mouvement = 'entree'";
if ($table_existe('mouvements_rivets'))
    $branches['rivet'] =
        "SELECT mr.created_at AS dt, 'rivet' AS source, mr.site_id,
                CASE mr.type_rivet WHEN 'gonflable' THEN 'Rivets gonflables' WHEN 'eclate' THEN 'Rivets éclatés' ELSE mr.type_rivet END AS produit,
                NULL AS detail, mr.quantite, 'unités' AS unite, mr.solde_apres, NULL AS reference, mr.notes, mr.created_by
           FROM mouvements_rivets mr WHERE mr.type_mouvement = 'entree'";
if ($voir_bobines && $table_existe('mouvements_bobines'))
    $branches['bobine'] =
        "SELECT mb.created_at AS dt, 'bobine' AS source, b.site_id, b.numero AS produit, b.type_code AS detail,
                mb.quantite, 'films' AS unite, mb.stock_apres AS solde_apres, NULL AS reference, mb.motif AS notes, mb.created_by
           FROM mouvements_bobines mb JOIN op_bobines b ON b.id = mb.bobine_id
          WHERE mb.type = 'entree'";

// ── Filtres
$valide_date = fn($d, $def) => (is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d)) ? $d : $def;
$f_du     = $valide_date($_GET['du'] ?? '', date('Y-m-d', strtotime('-30 days')));
$f_au     = $valide_date($_GET['au'] ?? '', date('Y-m-d'));
if ($f_du > $f_au) [$f_du, $f_au] = [$f_au, $f_du];
$f_source = isset($SOURCES[$_GET['source'] ?? '']) ? $_GET['source'] : '';
$f_site   = (int)($_GET['site'] ?? 0);
$f_q      = trim((string)($_GET['q'] ?? ''));

$union = $f_source !== '' ? ($branches[$f_source] ?? null) : ($branches ? implode("\nUNION ALL\n", $branches) : null);
$where  = ["e.dt >= ?", "e.dt < DATE_ADD(?, INTERVAL 1 DAY)"];
$params = [$f_du, $f_au];
if ($f_site) { $where[] = "e.site_id = ?"; $params[] = $f_site; }
if ($f_q !== '') {
    $where[] = "(LOWER(e.produit) LIKE ? OR LOWER(COALESCE(e.detail,'')) LIKE ? OR LOWER(COALESCE(e.reference,'')) LIKE ? OR LOWER(COALESCE(e.notes,'')) LIKE ?)";
    $like = '%' . mb_strtolower($f_q) . '%';
    array_push($params, $like, $like, $like, $like);
}
$wsql = implode(' AND ', $where);
$from = $union ? "FROM ($union) e LEFT JOIN sites s ON s.id = e.site_id LEFT JOIN users u ON u.id = e.created_by WHERE $wsql" : null;
$select = "SELECT e.*, s.nom AS site_nom, TRIM(CONCAT(u.prenom, ' ', u.nom)) AS auteur";
$ordre  = "ORDER BY e.dt DESC, e.produit";

// ── Export Excel (tout le filtre, 20 000 lignes au plus)
if (($_GET['export'] ?? '') === 'xlsx') {
    require_once __DIR__ . '/../vendor/autoload.php';
    $lignes = $from ? db_fetch_all("$select $from $ordre LIMIT 20000", $params) : [];
    $ss = new Spreadsheet();
    $ws = $ss->getActiveSheet();
    $ws->setTitle('Entrées de stock');
    $ws->fromArray([['Historique des entrées de stock — du ' . fmt_date($f_du) . ' au ' . fmt_date($f_au)]], null, 'A1');
    $ws->getStyle('A1')->getFont()->setBold(true)->setSize(13);
    $ent = ['Date', 'Origine', 'Dépôt / site', 'Produit', 'Précision', 'Quantité', 'Unité', 'Stock après', 'Référence', 'Notes', 'Saisi par'];
    $ws->fromArray([$ent], null, 'A3');
    $ws->getStyle('A3:K3')->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
    $ws->getStyle('A3:K3')->getFill()->setFillType('solid')->getStartColor()->setRGB('06033A');
    $r = 4;
    foreach ($lignes as $l) {
        $ws->fromArray([[
            $l['source'] === 'achat' ? date('d/m/Y', strtotime($l['dt'])) : date('d/m/Y H:i', strtotime($l['dt'])),
            $SOURCES[$l['source']][0] ?? $l['source'], $l['site_nom'] ?? '', $l['produit'], $l['detail'] ?? '',
            (int)$l['quantite'], $l['unite'], $l['solde_apres'] === null ? '' : (int)$l['solde_apres'],
            $l['reference'] ?? '', $l['notes'] ?? '', $l['auteur'] ?: 'Système',
        ]], null, 'A' . $r++);
    }
    foreach (range('A', 'K') as $c) $ws->getColumnDimension($c)->setAutoSize(true);
    $ws->freezePane('A4');
    if ($lignes) $ws->setAutoFilter('A3:K' . ($r - 1));
    audit_log($user['id'], 'EXPORT', 'historique_entrees', null, count($lignes) . " entrée(s) du $f_du au $f_au");
    $tmp = tempnam(sys_get_temp_dir(), 'xlsx_');
    (new XlsxWriter($ss))->save($tmp);
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="entrees_stock_' . $f_du . '_' . $f_au . '.xlsx"');
    header('Content-Length: ' . filesize($tmp));
    readfile($tmp);
    unlink($tmp);
    exit;
}

// ── Liste
$page     = max(1, (int)($_GET['page'] ?? 1));
$per_page = 50;
$total = 0; $entrees = []; $par_source = [];
if ($from) {
    $total = (int)db_fetch_value("SELECT COUNT(*) $from", $params);
    foreach (db_fetch_all("SELECT e.source, COUNT(*) AS n FROM ($union) e WHERE $wsql GROUP BY e.source", $params) as $c)
        $par_source[$c['source']] = (int)$c['n'];
    $entrees = db_fetch_all("$select $from $ordre LIMIT ? OFFSET ?", array_merge($params, [$per_page, ($page - 1) * $per_page]));
}
$sites_list = db_fetch_all("SELECT id, nom, type FROM sites WHERE actif=1 ORDER BY CASE WHEN type IN ('magasin','entrepot') THEN 0 ELSE 1 END, nom");
$filtres = ['du' => $f_du, 'au' => $f_au, 'source' => $f_source, 'site' => $f_site ?: '', 'q' => $f_q];

include __DIR__ . '/../templates/header.php';
?>
<style>
.he-filtres{display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end;margin-bottom:16px}
.he-filtres label{font-size:12px;font-weight:600;color:#475569;display:flex;flex-direction:column;gap:4px}
.he-filtres input,.he-filtres select{padding:8px 10px;border:1.5px solid var(--border);border-radius:9px;font-size:13px;background:white;font-family:inherit}
.he-src{display:inline-flex;align-items:center;gap:5px;font-size:12px;font-weight:700;padding:3px 8px;border-radius:6px;white-space:nowrap}
.he-src.article{background:#e0f2fe;color:#075985}
.he-src.achat{background:#ede9fe;color:#5b21b6}
.he-src.pmma{background:#fef3c7;color:#92400e}
.he-src.rivet{background:#dcfce7;color:#166534}
.he-src.bobine{background:#fce7f3;color:#9d174d}
.he-table td{vertical-align:top}
.he-table td.num{text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap}
.he-muet{color:#64748b;font-size:12px}
.he-compteurs{display:flex;gap:8px;flex-wrap:wrap;margin:0 0 12px}
.he-compteurs a{font-size:12.5px;padding:5px 10px;border:1.5px solid var(--border);border-radius:8px;text-decoration:none;color:#334155;background:white}
.he-compteurs a.actif{background:var(--navy);border-color:var(--navy);color:white}
</style>

<form method="GET" class="he-filtres">
  <label>Du <input type="date" name="du" value="<?= h($f_du) ?>"></label>
  <label>Au <input type="date" name="au" value="<?= h($f_au) ?>"></label>
  <label>Dépôt / site
    <select name="site">
      <option value="">Tous</option>
      <?php foreach ($sites_list as $s): ?>
      <option value="<?= (int)$s['id'] ?>" <?= $f_site === (int)$s['id'] ? 'selected' : '' ?>><?= h($s['nom']) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <label>Recherche <input type="search" name="q" value="<?= h($f_q) ?>" placeholder="Produit, n° de bobine, BL, note…"></label>
  <input type="hidden" name="source" value="<?= h($f_source) ?>">
  <button class="btn btn-primary" type="submit"><i class="ph ph-funnel" aria-hidden="true"></i> Filtrer</button>
  <a class="btn btn-secondary" href="historique_entrees.php"><i class="ph ph-x" aria-hidden="true"></i> Réinitialiser</a>
  <a class="btn btn-secondary" style="margin-left:auto" href="historique_entrees.php?<?= h(http_build_query($filtres + ['export' => 'xlsx'])) ?>"><i class="ph ph-microsoft-excel-logo" aria-hidden="true"></i> Excel</a>
</form>

<div class="he-compteurs" role="navigation" aria-label="Origine des entrées">
  <a href="historique_entrees.php?<?= h(http_build_query(['source' => ''] + $filtres)) ?>" class="<?= $f_source === '' ? 'actif' : '' ?>">Toutes</a>
  <?php foreach ($SOURCES as $k => [$lib, $desc, $ico]): ?>
  <a href="historique_entrees.php?<?= h(http_build_query(['source' => $k] + $filtres)) ?>" class="<?= $f_source === $k ? 'actif' : '' ?>" title="<?= h($desc) ?>"><i class="ph <?= $ico ?>" aria-hidden="true"></i> <?= h($lib) ?><?= $f_source === '' && isset($par_source[$k]) ? ' · ' . $par_source[$k] : '' ?></a>
  <?php endforeach; ?>
</div>

<div class="card">
  <div class="card-header">
    <h3><i class="ph ph-download-simple" aria-hidden="true"></i> Entrées de stock
      <span style="font-size:13px;font-weight:400;color:var(--muted)">du <?= h(fmt_date($f_du)) ?> au <?= h(fmt_date($f_au)) ?> · <?= fmt_number($total) ?> entrée<?= $total > 1 ? 's' : '' ?></span></h3>
  </div>
  <?php if (!$entrees): ?>
  <div style="text-align:center;padding:40px;color:var(--muted)">Aucune entrée de stock sur cette période.</div>
  <?php else: ?>
  <div class="table-wrap">
    <table class="he-table">
      <thead><tr><th>Date</th><th>Origine</th><th>Dépôt / site</th><th>Produit</th><th style="text-align:right">Quantité</th><th style="text-align:right">Stock après</th><th>Référence / notes</th><th>Saisi par</th></tr></thead>
      <tbody>
      <?php foreach ($entrees as $e): $src = $SOURCES[$e['source']] ?? [$e['source'], '', 'ph-circle']; ?>
        <tr>
          <td style="white-space:nowrap"><?= $e['source'] === 'achat' ? h(fmt_date($e['dt'])) : h(fmt_datetime($e['dt'])) ?></td>
          <td><span class="he-src <?= h($e['source']) ?>" title="<?= h($src[1]) ?>"><i class="ph <?= $src[2] ?>" aria-hidden="true"></i> <?= h($src[0]) ?></span></td>
          <td><?= h($e['site_nom'] ?? '—') ?></td>
          <td><b><?= h($e['produit']) ?></b><?php if (!empty($e['detail'])): ?> <span class="he-muet"><?= h($e['detail']) ?></span><?php endif; ?></td>
          <td class="num"><b>+<?= fmt_number((int)$e['quantite']) ?></b> <span class="he-muet"><?= h($e['unite']) ?></span></td>
          <td class="num"><?= $e['solde_apres'] === null ? '<span class="he-muet">—</span>' : fmt_number((int)$e['solde_apres']) ?></td>
          <td><?php if (!empty($e['reference'])): ?><div><?= h($e['reference']) ?></div><?php endif; ?><?php if (!empty($e['notes'])): ?><div class="he-muet"><?= h($e['notes']) ?></div><?php endif; ?></td>
          <td class="he-muet"><?= h($e['auteur'] ?: 'Système') ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?= pagination($total, $per_page, $page, 'historique_entrees.php?' . http_build_query($filtres)) ?>
  <?php endif; ?>
</div>
<p class="he-muet" style="margin-top:10px">
  Les approvisionnements en rivets sont enregistrés ici depuis la mise en place de cet historique ; les plus anciens restent dans Administration → Journal d'audit.
  Pour une réception d'achat, seule la date est connue.
</p>

<?php include __DIR__ . '/../templates/footer.php'; ?>
