<?php
// ============================================================
//  includes/pmma_cartons.php — Cartons de PMMA numérotés
//
//  Un carton porte un numéro FOURNISSEUR-SÉRIE+QUANTITÉ-MMAA-NNNN :
//  FA-D50-1226-0001 = Fable Auto, PMMA de série D, 50 unités, entré en
//  stock en décembre 2026, 1er carton du mois (la numérotation repart à
//  0001 chaque mois, chez chaque fournisseur).
//
//  Le stock reste compté en unités (stock_pmma_site). Le registre des
//  cartons s'y superpose pour suivre chaque carton jusqu'au site :
//    - entrée par plage au dépôt (pmc_entree) : cartons créés, stock crédité ;
//    - préparation d'une commande : cartons scannés et réservés à la ligne
//      (pmc_preparer_ligne) ; le reste de la quantité part « hors carton »,
//      dans la limite du stock sans numéro du dépôt ;
//    - enlèvement : cartons « en transit » (pmc_expedier) ;
//    - réception : cartons cochés passés au site, décochés « non reçus »
//      (pmc_receptionner), puis tranchés avec l'écart (pmc_ecart_traite) ;
//    - utilisation sur le site : le coordinateur met un carton en
//      utilisation (pmc_mettre_en_utilisation) ; le point journalier validé
//      décompte le reste des cartons ouverts, du plus ancien au plus récent,
//      et ouvre d'office le carton scellé suivant s'il le faut
//      (pmc_consommer_point) ; un carton vide passe « épuisé ». Un point
//      rouvert remet ce qu'il avait pris (pmc_annuler_point). Le stock sans
//      numéro du site n'est entamé qu'une fois ses cartons épuisés.
//    - autres sorties en unités (sortie manuelle, inventaire…) : quand le
//      stock d'un site passe sous ce que contiennent ses cartons, la
//      différence est prise de la même façon (pmc_reconcilier).
//
//  Réservation : un carton en stock est réservé tant que sa ligne
//  (commande_ligne_id) est préparée et que sa commande n'est pas partie.
//  Une préparation rouverte, une ligne modifiée par une sortie diverse ou
//  une commande annulée libèrent donc ses cartons sans écriture ici.
//
//  Tables : sql/migration_pmma_cartons.sql. Sans elles, tout est inactif
//  (pmc_pret() faux) et les écrans gardent leur comportement d'avant.
//  Utilisation : sql/migration_pmma_cartons_utilisation.sql (pmc_util_pret()) ;
//  sans elle, un carton est seulement réputé « entamé » (ancien décompte).
// ============================================================

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/referentiels.php';

const PMC_MAX_PLAGE = 1000;   // cartons par saisie de plage

const PMC_STATUTS = [
    'en_stock'   => 'En stock',
    'en_transit' => 'En transit',
    'non_recu'   => 'Non reçu',
    'en_utilisation' => 'En utilisation',
    'epuise'     => 'Épuisé',
    'entame'     => 'Entamé',
    'perdu'      => 'Perdu',
];

const PMC_MOUVEMENTS = [
    'entree'   => 'Entrée en stock',
    'reserve'  => 'Réservé pour une commande',
    'expedie'  => 'Parti du dépôt',
    'recu'     => 'Reçu sur le site',
    'non_recu' => 'Non reçu à la réception',
    'restitue' => 'Remis en stock au dépôt',
    'perdu'    => 'Déclaré perdu',
    'entame'   => 'Entamé (stock du site sous ses cartons scellés)',
    'utilisation'  => 'Mis en utilisation',
    'remis_scelle' => 'Remis en stock (pas encore entamé)',
    'consommation' => 'Consommé',
    'epuise'       => 'Épuisé',
    'annulation'   => 'Consommation remise (point rouvert)',
];

/** Tables du registre présentes ? */
function pmc_pret(): bool {
    static $ok = null;
    return $ok ??= (bool)db_fetch_value(
        "SELECT COUNT(*) FROM information_schema.tables
          WHERE table_schema = DATABASE() AND table_name = 'pmma_cartons_mouvements'");
}

/** Migration d'utilisation (reste par carton, décompte par point) jouée ? */
function pmc_util_pret(): bool {
    static $ok = null;
    return $ok ??= pmc_pret() && db_colonne_existe('pmma_cartons', 'restant') && db_colonne_existe('pmma_cartons_conso', 'point_id');
}

/** Fournisseurs : code => nom ($tous : y compris les inactifs). */
function pmc_fournisseurs(bool $tous = false): array {
    if (!pmc_pret()) return [];
    return array_column(db_fetch_all(
        "SELECT code, nom FROM pmma_fournisseurs" . ($tous ? '' : ' WHERE actif = 1') . " ORDER BY code"), 'nom', 'code');
}

/** Type de PMMA actif de la série (lettre du numéro) ; Exception si aucun ou plusieurs. */
function pmc_type_serie(string $serie): string {
    $types = array_keys(array_filter(types_pmma_actifs(), fn($t) => strtoupper((string)$t['serie']) === $serie));
    if (!$types)
        throw new InvalidArgumentException("Aucun type de PMMA actif de série $serie au catalogue (Administration → Référentiels opérations).");
    if (count($types) > 1)
        throw new InvalidArgumentException("Plusieurs types de PMMA actifs sont de série $serie (" . implode(', ', $types)
            . ") : n'en gardez qu'un actif, le numéro du carton ne permet pas de choisir.");
    return $types[0];
}

/** Numéro tel que scanné → forme canonique (majuscules, tirets, sans espaces). */
function pmc_normaliser(string $numero): string {
    return strtoupper(str_replace(["\u{2010}", "\u{2011}", "\u{2013}", "\u{2014}", '_'], '-',
        preg_replace('/\s+/u', '', $numero)));
}

/**
 * Analyse un numéro de carton. Renvoie [numero, fournisseur, serie,
 * quantite, mois (Y-m-01), sequence, type, prefixe (tout sauf NNNN)].
 * InvalidArgumentException avec un message lisible sinon.
 */
function pmc_analyser(string $numero): array {
    $n = pmc_normaliser($numero);
    if (!preg_match('/^([A-Z]{2,5})-([A-Z])(\d{1,4})-(\d{2})(\d{2})-(\d{4})$/', $n, $m))
        throw new InvalidArgumentException("« $numero » n'est pas un numéro de carton valide. Format attendu : FA-D50-1226-0001"
            . " (fournisseur, série et quantité, mois et année d'entrée, numéro du carton).");
    [, $f, $serie, $qte, $mm, $aa, $seq] = $m;
    if (!isset(pmc_fournisseurs()[$f]))
        throw new InvalidArgumentException("« $n » : le fournisseur « $f » n'est pas dans la liste des fournisseurs de PMMA (onglet Cartons).");
    if ((int)$mm < 1 || (int)$mm > 12)
        throw new InvalidArgumentException("« $n » : le mois « $mm » n'existe pas (01 à 12).");
    if ((int)$qte < 1)
        throw new InvalidArgumentException("« $n » : la quantité du carton ne peut pas être 0.");
    if ((int)$seq < 1)
        throw new InvalidArgumentException("« $n » : le numéro du carton commence à 0001.");
    return [
        'numero'      => $n,
        'fournisseur' => $f,
        'serie'       => $serie,
        'quantite'    => (int)$qte,
        'mois'        => sprintf('20%s-%s-01', $aa, $mm),
        'sequence'    => (int)$seq,
        'type'        => pmc_type_serie($serie),
        'prefixe'     => "$f-$serie$qte-$mm$aa-",
    ];
}

/** Plage du premier au dernier numéro (dernier vide : un seul carton). Renvoie [analyse du premier, numéros]. */
function pmc_plage(string $premier, string $dernier = ''): array {
    $a = pmc_analyser($premier);
    if (trim($dernier) === '') return [$a, [$a['numero']]];
    $b = pmc_analyser($dernier);
    if ($a['prefixe'] !== $b['prefixe'])
        throw new InvalidArgumentException("Le premier et le dernier numéro ne doivent différer que par les 4 derniers chiffres"
            . " ({$a['numero']} / {$b['numero']}) : saisissez une plage par fournisseur, série, quantité et mois.");
    if ($b['sequence'] < $a['sequence'])
        throw new InvalidArgumentException("Le dernier numéro ({$b['numero']}) précède le premier ({$a['numero']}).");
    $nb = $b['sequence'] - $a['sequence'] + 1;
    if ($nb > PMC_MAX_PLAGE)
        throw new InvalidArgumentException("$nb cartons d'un coup : au plus " . PMC_MAX_PLAGE . " par saisie, découpez la plage.");
    $nums = [];
    for ($s = $a['sequence']; $s <= $b['sequence']; $s++) $nums[] = $a['prefixe'] . sprintf('%04d', $s);
    return [$a, $nums];
}

/** Journal d'un carton. */
function pmc_mvt(int $carton_id, string $type, ?int $site_id, ?int $cmd_id, string $notes, ?int $user_id, ?int $ligne_id = null,
                 ?int $quantite = null, ?int $point_id = null): void {
    if (pmc_util_pret()) {
        db_query("INSERT INTO pmma_cartons_mouvements (carton_id, type, site_id, commande_id, commande_ligne_id, notes, created_by, quantite, point_id)
                  VALUES (?,?,?,?,?,?,?,?,?)",
            [$carton_id, $type, $site_id, $cmd_id, $ligne_id, mb_substr($notes, 0, 255), $user_id, $quantite, $point_id]);
        return;
    }
    db_query("INSERT INTO pmma_cartons_mouvements (carton_id, type, site_id, commande_id, commande_ligne_id, notes, created_by) VALUES (?,?,?,?,?,?,?)",
        [$carton_id, $type, $site_id, $cmd_id, $ligne_id, mb_substr($notes, 0, 255), $user_id]);
}

/** Ajoute des unités au stock d'un site (sans UPSERT propre à une base). */
function pmc_crediter_stock(int $site_id, string $type, int $unites): void {
    $existe = db_fetch_value("SELECT 1 FROM stock_pmma_site WHERE site_id=? AND type_pmma=? FOR UPDATE", [$site_id, $type]);
    if ($existe)
        db_query("UPDATE stock_pmma_site SET quantite = quantite + ?, updated_at = CURRENT_TIMESTAMP WHERE site_id=? AND type_pmma=?",
            [$unites, $site_id, $type]);
    else
        db_query("INSERT INTO stock_pmma_site (site_id, type_pmma, quantite, seuil_alerte) VALUES (?,?,?,?)",
            [$site_id, $type, $unites, types_pmma_actifs()[$type]['seuil_defaut'] ?? 10]);
}

/**
 * Entrée d'une plage de cartons sur un site (dépôt) : cartons créés, stock
 * crédité de leurs unités, mouvement d'entrée PMMA. $simuler : contrôle
 * seulement (aperçu avant confirmation). Transaction de l'appelant.
 */
function pmc_entree(int $site_id, string $premier, string $dernier, string $notes, int $user_id, bool $simuler = false): array {
    [$a, $nums] = pmc_plage($premier, $dernier);
    $site = db_fetch_value("SELECT nom FROM sites WHERE id=? AND actif=1", [$site_id]);
    if (!$site) throw new InvalidArgumentException('Site introuvable.');
    $place = implode(',', array_fill(0, count($nums), '?'));
    $deja  = array_column(db_fetch_all("SELECT numero FROM pmma_cartons WHERE numero IN ($place) ORDER BY numero", $nums), 'numero');
    if ($deja)
        throw new InvalidArgumentException(count($deja) . " carton(s) déjà enregistré(s) : " . implode(', ', array_slice($deja, 0, 5))
            . (count($deja) > 5 ? '…' : '') . '. Un numéro ne s\'enregistre qu\'une fois.');
    $res = [
        'nb'          => count($nums),
        'premier'     => $nums[0],
        'dernier'     => end($nums),
        'type'        => $a['type'],
        'quantite'    => $a['quantite'],
        'unites'      => count($nums) * $a['quantite'],
        'fournisseur' => pmc_fournisseurs()[$a['fournisseur']] ?? $a['fournisseur'],
        'mois'        => date('m/Y', strtotime($a['mois'])),
        'site'        => $site,
    ];
    if ($simuler) return $res;

    $note_mvt = trim("Cartons {$res['premier']}" . ($res['nb'] > 1 ? " à {$res['dernier']}" : '') . ($notes !== '' ? " — $notes" : ''));
    foreach ($nums as $i => $num) {
        db_query("INSERT INTO pmma_cartons (numero, fournisseur, type_pmma, quantite, mois_entree, sequence, site_id, statut, entree_par)
                  VALUES (?,?,?,?,?,?,?,'en_stock',?)",
            [$num, $a['fournisseur'], $a['type'], $a['quantite'], $a['mois'], $a['sequence'] + $i, $site_id, $user_id]);
        pmc_mvt((int)db_last_id(), 'entree', $site_id, null, $notes !== '' ? "Entrée à $site — $notes" : "Entrée à $site", $user_id);
    }
    db_query("INSERT INTO stock_pmma (site_id, type_pmma, quantite, type_mouvement, notes, created_by) VALUES (?,?,?,'entree',?,?)",
        [$site_id, $a['type'], $res['unites'], mb_substr($note_mvt, 0, 255), $user_id]);
    pmc_crediter_stock($site_id, $a['type'], $res['unites']);
    return $res;
}

/**
 * Condition SQL « carton libre » (alias $k) : en stock et pas réservé par
 * une ligne préparée d'une commande qui n'est pas encore partie.
 */
function pmc_sql_libre(string $k = 'k'): string {
    if (!db_colonne_existe('commande_lignes', 'prepare_at')) return "$k.statut = 'en_stock'";
    return "$k.statut = 'en_stock' AND NOT EXISTS (
              SELECT 1 FROM commande_lignes rl JOIN commandes rc ON rc.id = rl.commande_id
               WHERE rl.id = $k.commande_ligne_id AND rl.prepare_at IS NOT NULL
                 AND rc.statut IN ('en_attente_livraison','prete_enlevement'))";
}

/**
 * Consommation : sur chaque site (ou celui donné) dont le stock en unités
 * est passé sous le total de ses cartons scellés, les cartons libres les
 * plus anciens sont réputés entamés jusqu'à retrouver l'équilibre. Le
 * stock sans numéro est supposé consommé d'abord. Renvoie le nombre de
 * cartons passés « entamé ».
 */
function pmc_reconcilier(?int $site_id = null, ?string $type = null, ?int $user_id = null): int {
    if (!pmc_pret()) return 0;
    if (pmc_util_pret()) {
        // Unités contenues dans les cartons du site (scellés et ouverts) au-delà
        // de son stock : prises comme une consommation (ouverts, puis scellés).
        $w = ["k.statut IN ('en_stock','en_utilisation')"]; $p = [];
        if ($site_id) { $w[] = 'k.site_id = ?'; $p[] = $site_id; }
        if ($type !== null) { $w[] = 'k.type_pmma = ?'; $p[] = $type; }
        $n = 0;
        foreach (db_fetch_all(
            "SELECT k.site_id, k.type_pmma, SUM(" . pmc_sql_contenu('k') . ") AS contenu,
                    COALESCE((SELECT sp.quantite FROM stock_pmma_site sp WHERE sp.site_id = k.site_id AND sp.type_pmma = k.type_pmma), 0) AS unites
               FROM pmma_cartons k WHERE " . implode(' AND ', $w) . "
              GROUP BY k.site_id, k.type_pmma", $p) as $g) {
            $exces = (int)$g['contenu'] - max(0, (int)$g['unites']);
            if ($exces <= 0) continue;
            $r = _pmc_prelever((int)$g['site_id'], $g['type_pmma'], $exces, $user_id, null,
                "Stock du site : {$g['unites']} unités pour {$g['contenu']} dans ses cartons");
            $n += $r['ouverts'];
        }
        return $n;
    }
    $w = ["k.statut = 'en_stock'"]; $p = [];
    if ($site_id) { $w[] = 'k.site_id = ?'; $p[] = $site_id; }
    if ($type !== null) { $w[] = 'k.type_pmma = ?'; $p[] = $type; }
    $n = 0;
    foreach (db_fetch_all(
        "SELECT k.site_id, k.type_pmma, SUM(k.quantite) AS scelle,
                COALESCE((SELECT sp.quantite FROM stock_pmma_site sp WHERE sp.site_id = k.site_id AND sp.type_pmma = k.type_pmma), 0) AS unites
           FROM pmma_cartons k WHERE " . implode(' AND ', $w) . "
          GROUP BY k.site_id, k.type_pmma", $p) as $g) {
        $exces = (int)$g['scelle'] - (int)$g['unites'];
        if ($exces <= 0) continue;
        foreach (db_fetch_all(
            "SELECT k.id, k.quantite FROM pmma_cartons k
              WHERE k.site_id = ? AND k.type_pmma = ? AND " . pmc_sql_libre('k') . "
              ORDER BY k.mois_entree, k.sequence, k.id", [(int)$g['site_id'], $g['type_pmma']]) as $c) {
            if ($exces <= 0) break;
            $maj = db_query("UPDATE pmma_cartons SET statut='entame', commande_ligne_id=NULL, maj_at=CURRENT_TIMESTAMP
                              WHERE id=? AND statut='en_stock'", [(int)$c['id']]);
            if ($maj->rowCount() !== 1) continue;
            pmc_mvt((int)$c['id'], 'entame', (int)$g['site_id'], null,
                "Stock du site : {$g['unites']} unités pour {$g['scelle']} en cartons scellés", $user_id);
            $exces -= (int)$c['quantite'];
            $n++;
        }
    }
    return $n;
}

/** Unités contenues dans un carton scellé ou ouvert (expression SQL). */
function pmc_sql_contenu(string $k = 'k'): string {
    return pmc_util_pret()
        ? "CASE WHEN $k.statut = 'en_utilisation' THEN COALESCE($k.restant, $k.quantite) WHEN $k.statut = 'en_stock' THEN $k.quantite ELSE 0 END"
        : "CASE WHEN $k.statut = 'en_stock' THEN $k.quantite ELSE 0 END";
}

/**
 * Unités du site qui ne sont dans aucun carton scellé : stock sans numéro
 * et reste des cartons ouverts, qui peuvent partir « hors carton » (le
 * carton ouvert est ensuite décompté par pmc_reconcilier).
 */
function pmc_hors_carton(int $site_id, string $type): int {
    $u = (int)(db_fetch_value("SELECT quantite FROM stock_pmma_site WHERE site_id=? AND type_pmma=?", [$site_id, $type]) ?? 0);
    $s = (int)(db_fetch_value("SELECT COALESCE(SUM(quantite),0) FROM pmma_cartons WHERE site_id=? AND type_pmma=? AND statut='en_stock'",
        [$site_id, $type]) ?? 0);
    return max(0, $u - $s);
}

// ── Utilisation sur le site ──────────────────────────────────

/**
 * Ouvre un carton (statut en_utilisation). $k : ligne de pmma_cartons
 * verrouillée. Transaction de l'appelant.
 */
function _pmc_ouvrir(array $k, ?int $user_id, string $notes, ?int $point_id = null): void {
    db_query("UPDATE pmma_cartons SET statut = 'en_utilisation', restant = COALESCE(restant, quantite), commande_ligne_id = NULL,
                     ouvert_at = CURRENT_TIMESTAMP, ouvert_par = ?, maj_at = CURRENT_TIMESTAMP WHERE id = ?",
        [$user_id, (int)$k['id']]);
    pmc_mvt((int)$k['id'], 'utilisation', (int)$k['site_id'], null, $notes, $user_id, null, null, $point_id);
}

/**
 * Prend $qte unités dans les cartons du site : d'abord ceux en utilisation
 * (le plus anciennement ouvert d'abord), puis en ouvrant d'office le carton
 * scellé libre le plus ancien. S'arrête quand il n'y a plus de carton (le
 * reste vient du stock sans numéro). Avec $point_id, chaque prise est notée
 * dans pmma_cartons_conso. Transaction de l'appelant.
 * Renvoie ['pris' => unités prises dans des cartons, 'ouverts' => cartons ouverts].
 */
function _pmc_prelever(int $site_id, string $type, int $qte, ?int $user_id, ?int $point_id, string $notes): array {
    $pris = 0; $ouverts = 0;
    while ($qte > 0) {
        $k = db_fetch_one(
            "SELECT k.* FROM pmma_cartons k WHERE k.site_id = ? AND k.type_pmma = ? AND k.statut = 'en_utilisation'
                AND COALESCE(k.restant, k.quantite) > 0
              ORDER BY k.ouvert_at, k.id LIMIT 1 FOR UPDATE", [$site_id, $type]);
        $ouvert = false;
        if (!$k) {
            $k = db_fetch_one(
                "SELECT k.* FROM pmma_cartons k WHERE k.site_id = ? AND k.type_pmma = ? AND " . pmc_sql_libre('k') . "
                  ORDER BY k.mois_entree, k.sequence, k.id LIMIT 1 FOR UPDATE", [$site_id, $type]);
            if (!$k) break;
            _pmc_ouvrir($k, $user_id, 'Ouvert d\'office : ' . $notes, $point_id);
            $k['restant'] = $k['restant'] ?? $k['quantite'];
            $ouvert = true; $ouverts++;
        }
        $reste = (int)($k['restant'] ?? $k['quantite']);
        $t = min($reste, $qte);
        $apres = $reste - $t;
        db_query("UPDATE pmma_cartons SET restant = ?, statut = ?, maj_at = CURRENT_TIMESTAMP WHERE id = ?",
            [$apres, $apres === 0 ? 'epuise' : 'en_utilisation', (int)$k['id']]);
        pmc_mvt((int)$k['id'], 'consommation', $site_id, null, "$notes : $t unité(s), reste $apres", $user_id, null, $t, $point_id);
        if ($apres === 0) pmc_mvt((int)$k['id'], 'epuise', $site_id, null, 'Carton vide', $user_id, null, null, $point_id);
        if ($point_id)
            db_query("INSERT INTO pmma_cartons_conso (point_id, carton_id, quantite, ouvert) VALUES (?,?,?,?)",
                [$point_id, (int)$k['id'], $t, $ouvert ? 1 : 0]);
        $qte -= $t; $pris += $t;
    }
    return ['pris' => $pris, 'ouverts' => $ouverts];
}

/**
 * Point journalier validé : $qte unités de $type consommées sur le site
 * (utilisés + endommagés + non conformes), décomptées des cartons. À
 * appeler avant le retrait du stock en unités. Transaction de l'appelant.
 */
function pmc_consommer_point(int $point_id, int $site_id, string $type, int $qte, ?int $user_id): int {
    if (!pmc_util_pret() || $qte <= 0) return 0;
    $date = db_fetch_value("SELECT date_point FROM op_points_journaliers WHERE id = ?", [$point_id]);
    $lib  = 'Point du ' . ($date ? date('d/m/Y', strtotime((string)$date)) : "n° $point_id");
    return _pmc_prelever($site_id, $type, $qte, $user_id, $point_id, $lib)['pris'];
}

/**
 * Point rouvert (stock remis) : ce qu'il avait pris retourne dans ses
 * cartons ; un carton qu'il avait ouvert d'office et qui redevient plein
 * repasse scellé. Transaction de l'appelant.
 */
function pmc_annuler_point(int $point_id, ?int $user_id): int {
    if (!pmc_util_pret()) return 0;
    $n = 0;
    foreach (db_fetch_all(
        "SELECT c.carton_id, SUM(c.quantite) AS quantite, MAX(c.ouvert) AS ouvert
           FROM pmma_cartons_conso c WHERE c.point_id = ? GROUP BY c.carton_id", [$point_id]) as $c) {
        $k = db_fetch_one("SELECT * FROM pmma_cartons WHERE id = ? FOR UPDATE", [(int)$c['carton_id']]);
        if (!$k || !in_array($k['statut'], ['en_utilisation', 'epuise'], true)) continue;
        $reste = min((int)$k['quantite'], (int)($k['restant'] ?? $k['quantite']) + (int)$c['quantite']);
        if ((int)$c['ouvert'] && $reste === (int)$k['quantite']) {
            db_query("UPDATE pmma_cartons SET statut = 'en_stock', restant = NULL, ouvert_at = NULL, ouvert_par = NULL, maj_at = CURRENT_TIMESTAMP WHERE id = ?",
                [(int)$k['id']]);
            pmc_mvt((int)$k['id'], 'remis_scelle', (int)$k['site_id'], null, 'Point rouvert : le carton redevient plein', $user_id, null, (int)$c['quantite'], $point_id);
        } else {
            db_query("UPDATE pmma_cartons SET statut = 'en_utilisation', restant = ?, maj_at = CURRENT_TIMESTAMP WHERE id = ?",
                [$reste, (int)$k['id']]);
            pmc_mvt((int)$k['id'], 'annulation', (int)$k['site_id'], null, "Point rouvert : {$c['quantite']} unité(s) remise(s), reste $reste",
                $user_id, null, (int)$c['quantite'], $point_id);
        }
        $n++;
    }
    db_query("DELETE FROM pmma_cartons_conso WHERE point_id = ?", [$point_id]);
    return $n;
}

/**
 * Le coordinateur (ou le gestionnaire) ouvre un carton scellé de son site.
 * $site_force : site imposé à l'utilisateur (coordinateur), 0 sinon.
 * Transaction de l'appelant. Renvoie le carton.
 */
function pmc_mettre_en_utilisation(string $numero_ou_id, int $site_force, ?int $user_id): array {
    if (!pmc_util_pret()) throw new InvalidArgumentException('Migration migration_pmma_cartons_utilisation.sql non jouée sur cette base.');
    $num = ctype_digit($numero_ou_id) ? null : pmc_normaliser($numero_ou_id);
    $k = $num === null ? db_fetch_one("SELECT * FROM pmma_cartons WHERE id = ? FOR UPDATE", [(int)$numero_ou_id])
                       : db_fetch_one("SELECT * FROM pmma_cartons WHERE numero = ? FOR UPDATE", [$num]);
    if (!$k || ($site_force && (int)$k['site_id'] !== $site_force))
        throw new InvalidArgumentException('Carton ' . ($num !== null ? "$num " : '') . 'introuvable sur votre site.');
    if ($k['statut'] === 'en_utilisation') throw new InvalidArgumentException("Le carton {$k['numero']} est déjà en utilisation.");
    if ($k['statut'] !== 'en_stock')
        throw new InvalidArgumentException("Carton {$k['numero']} : " . mb_strtolower(PMC_STATUTS[$k['statut']] ?? $k['statut']) . ', il ne peut pas être mis en utilisation.');
    if ($k['commande_ligne_id'] && !db_fetch_value("SELECT 1 FROM pmma_cartons k WHERE k.id = ? AND " . pmc_sql_libre('k'), [(int)$k['id']])) {
        $cmd = db_fetch_value("SELECT c.numero_commande FROM commande_lignes cl JOIN commandes c ON c.id = cl.commande_id WHERE cl.id = ?",
            [(int)$k['commande_ligne_id']]);
        throw new InvalidArgumentException("Le carton {$k['numero']} est réservé pour la commande $cmd : il ne peut pas être ouvert.");
    }
    $k['site_nom'] = (string)db_fetch_value("SELECT nom FROM sites WHERE id = ?", [(int)$k['site_id']]);
    _pmc_ouvrir($k, $user_id, "Mis en utilisation à {$k['site_nom']}");
    return $k;
}

/** Annule une mise en utilisation tant que rien n'a été pris dans le carton. Transaction de l'appelant. */
function pmc_remettre_scelle(int $carton_id, int $site_force, ?int $user_id): array {
    if (!pmc_util_pret()) throw new InvalidArgumentException('Migration migration_pmma_cartons_utilisation.sql non jouée sur cette base.');
    $k = db_fetch_one("SELECT * FROM pmma_cartons WHERE id = ? FOR UPDATE", [$carton_id]);
    if (!$k || ($site_force && (int)$k['site_id'] !== $site_force)) throw new InvalidArgumentException('Carton introuvable sur votre site.');
    if ($k['statut'] !== 'en_utilisation') throw new InvalidArgumentException("Le carton {$k['numero']} n'est pas en utilisation.");
    if ((int)($k['restant'] ?? $k['quantite']) !== (int)$k['quantite'])
        throw new InvalidArgumentException("Le carton {$k['numero']} est déjà entamé ({$k['restant']} sur {$k['quantite']}) : il ne peut plus redevenir scellé.");
    db_query("UPDATE pmma_cartons SET statut = 'en_stock', restant = NULL, ouvert_at = NULL, ouvert_par = NULL, maj_at = CURRENT_TIMESTAMP WHERE id = ?",
        [$carton_id]);
    pmc_mvt($carton_id, 'remis_scelle', (int)$k['site_id'], null, 'Mise en utilisation annulée', $user_id);
    return $k;
}

/** Cartons en utilisation d'un site, par type (point journalier). */
function pmc_en_utilisation(int $site_id): array {
    if (!pmc_util_pret()) return [];
    $out = [];
    foreach (db_fetch_all("SELECT numero, type_pmma, quantite, COALESCE(restant, quantite) AS restant FROM pmma_cartons
                            WHERE site_id = ? AND statut = 'en_utilisation' ORDER BY ouvert_at, id", [$site_id]) as $k)
        $out[$k['type_pmma']][] = $k;
    return $out;
}

/** Type de PMMA d'une ligne de commande (null si ce n'est pas du PMMA du catalogue). */
function pmc_type_ligne(array $l): ?string {
    if (($l['type_article'] ?? '') !== 'pmma') return null;
    return resoudre_type_pmma((string)$l['libelle']);
}

/** Cartons qu'une ligne peut prendre au site : libres, ou déjà réservés par elle. */
function pmc_disponibles(int $site_id, string $type, int $ligne_id = 0): array {
    if (!pmc_pret()) return [];
    return db_fetch_all(
        "SELECT k.id, k.numero, k.quantite FROM pmma_cartons k
          WHERE k.site_id = ? AND k.type_pmma = ? AND k.statut = 'en_stock'
            AND ((" . pmc_sql_libre('k') . ") OR k.commande_ligne_id = ?)
          ORDER BY k.mois_entree, k.sequence, k.id", [$site_id, $type, $ligne_id]);
}

/** Cartons réservés par une ligne préparée, pas encore partie. */
function pmc_reserves_ligne(int $ligne_id): array {
    return db_fetch_all("SELECT k.* FROM pmma_cartons k
                          WHERE k.commande_ligne_id = ? AND k.statut = 'en_stock'
                            AND NOT (" . pmc_sql_libre('k') . ") ORDER BY k.numero", [$ligne_id]);
}

/**
 * Cartons d'une commande, par ligne : [ligne_id => [[id, numero, quantite, etat]]].
 * Avant le départ, les cartons réservés ; ensuite, ceux partis avec elle
 * (journal) et leur sort pour cette commande : en transit, reçu, non reçu,
 * remis en stock, perdu.
 */
function pmc_par_commande(int $cmd_id): array {
    if (!pmc_pret()) return [];
    $out = [];
    foreach (db_fetch_all(
        "SELECT k.id, k.numero, k.quantite, 'reserve' AS etat, k.commande_ligne_id AS ligne_id
           FROM pmma_cartons k JOIN commande_lignes cl ON cl.id = k.commande_ligne_id
          WHERE cl.commande_id = ? AND k.statut = 'en_stock' AND NOT (" . pmc_sql_libre('k') . ")
          ORDER BY k.numero", [$cmd_id]) as $k)
        $out[(int)$k['ligne_id']][] = $k;
    foreach (db_fetch_all(
        "SELECT k.id, k.numero, k.quantite, m.commande_ligne_id AS ligne_id,
                (SELECT m2.type FROM pmma_cartons_mouvements m2
                  WHERE m2.carton_id = k.id AND m2.commande_id = m.commande_id ORDER BY m2.id DESC LIMIT 1) AS etat
           FROM pmma_cartons_mouvements m JOIN pmma_cartons k ON k.id = m.carton_id
          WHERE m.commande_id = ? AND m.type = 'expedie'
          ORDER BY k.numero", [$cmd_id]) as $k)
        $out[(int)$k['ligne_id']][] = $k;
    return $out;
}

/** Libellé de l'état d'un carton pour une commande (pmc_par_commande). */
function pmc_libelle_etat(string $etat): string {
    return ['reserve' => 'réservé', 'expedie' => 'en transit', 'recu' => 'reçu', 'non_recu' => 'non reçu',
            'restitue' => 'remis en stock', 'perdu' => 'perdu', 'entame' => 'reçu'][$etat] ?? $etat;
}

/**
 * Préparation d'une ligne PMMA : $numeros scannés (éventuellement aucun),
 * $q préparé dans l'unité de la ligne, depuis le site $dep. Les cartons
 * sont contrôlés puis réservés à la ligne ; la part hors carton doit tenir
 * dans le stock sans numéro du site. Transaction de l'appelant.
 * Renvoie le nombre de cartons réservés.
 */
function pmc_preparer_ligne(array $cmd, array $l, int $dep, array $numeros, int $q, int $user_id): int {
    if (!pmc_pret()) return 0;
    $type = pmc_type_ligne($l);
    $numeros = array_values(array_filter(array_map(fn($n) => pmc_normaliser((string)$n), $numeros), fn($n) => $n !== ''));
    if ($type === null) {
        if ($numeros) throw new Exception("« {$l['libelle']} » n'est pas un PMMA du catalogue : pas de carton à scanner.");
        return 0;
    }
    if (count(array_unique($numeros)) !== count($numeros))
        throw new Exception("« {$l['libelle']} » : un même carton est scanné deux fois.");
    $dep_nom = db_fetch_value("SELECT nom FROM sites WHERE id=?", [$dep]) ?? 'ce site';
    $lid = (int)$l['id'];
    // Les cartons de la ligne repartent de zéro (préparation refaite).
    db_query("UPDATE pmma_cartons SET commande_ligne_id = NULL WHERE commande_ligne_id = ? AND statut = 'en_stock'", [$lid]);

    $ids = []; $u_cartons = 0;
    foreach ($numeros as $num) {
        $k = db_fetch_one("SELECT k.*, s.nom AS site_nom FROM pmma_cartons k JOIN sites s ON s.id = k.site_id WHERE k.numero = ? FOR UPDATE", [$num]);
        if (!$k) throw new Exception("Carton $num inconnu : il n'a pas été enregistré à l'entrée en stock.");
        if ($k['type_pmma'] !== $type) throw new Exception("Carton $num : c'est du PMMA {$k['type_pmma']}, la ligne demande du $type.");
        if ($k['statut'] !== 'en_stock')
            throw new Exception("Carton $num : " . mb_strtolower(PMC_STATUTS[$k['statut']] ?? $k['statut']) . ", il ne peut pas partir.");
        if ((int)$k['site_id'] !== $dep) throw new Exception("Carton $num : il est à {$k['site_nom']}, la ligne part de $dep_nom.");
        $pris = db_fetch_one("SELECT rc.numero_commande FROM pmma_cartons k
                               JOIN commande_lignes rl ON rl.id = k.commande_ligne_id JOIN commandes rc ON rc.id = rl.commande_id
                              WHERE k.id = ? AND NOT (" . pmc_sql_libre('k') . ")", [(int)$k['id']]);
        if ($pris) throw new Exception("Carton $num : déjà réservé pour la commande {$pris['numero_commande']}.");
        $ids[] = (int)$k['id'];
        $u_cartons += (int)$k['quantite'];
    }
    $u_ligne = pmma_qte_en_unites($type, $l['unite'] ?? null, $q);
    if ($u_cartons > $u_ligne)
        throw new Exception("« {$l['libelle']} » : les cartons scannés font $u_cartons unités, plus que la quantité préparée ($u_ligne unités).");
    $vrac = $u_ligne - $u_cartons;
    $hors = pmc_hors_carton($dep, $type);
    if ($vrac > $hors) {
        $libres = (int)db_fetch_value("SELECT COUNT(*) FROM pmma_cartons k WHERE k.site_id = ? AND k.type_pmma = ? AND " . pmc_sql_libre('k'),
            [$dep, $type]);
        if ($libres > 0)
            throw new Exception("« {$l['libelle']} » : $vrac unités ne sont pas dans les cartons scannés, et $dep_nom n'a que $hors unités hors carton."
                . " Scannez les cartons qui partent ($libres disponible(s) à $dep_nom).");
    }
    foreach ($ids as $id) {
        db_query("UPDATE pmma_cartons SET commande_ligne_id = ?, maj_at = CURRENT_TIMESTAMP WHERE id = ?", [$lid, $id]);
        pmc_mvt($id, 'reserve', $dep, (int)$cmd['id'], "Réservé pour la commande {$cmd['numero_commande']}", $user_id, $lid);
    }
    return count($ids);
}

/**
 * Enlèvement d'une ligne : ses cartons réservés partent « en transit ».
 * Contrôle qu'ils sont toujours au dépôt. Transaction de l'appelant.
 */
function pmc_expedier(array $cmd, array $l, int $dep, int $user_id): int {
    if (!pmc_pret() || ($l['type_article'] ?? '') !== 'pmma') return 0;
    $dest = db_fetch_value("SELECT nom FROM sites WHERE id=?", [(int)$cmd['site_id']]) ?? 'le site';
    $n = 0;
    // La commande vient de passer « en livraison » (cflux_enlever) : ses
    // cartons se lisent par la ligne préparée, pas par pmc_sql_libre().
    foreach (db_fetch_all(
        "SELECT k.* FROM pmma_cartons k JOIN commande_lignes cl ON cl.id = k.commande_ligne_id
          WHERE k.commande_ligne_id = ? AND k.statut = 'en_stock' AND cl.prepare_at IS NOT NULL
          ORDER BY k.numero FOR UPDATE", [(int)$l['id']]) as $k) {
        if ((int)$k['site_id'] !== $dep) {
            $msg = "Carton {$k['numero']} : il n'est plus au dépôt d'où part « {$l['libelle']} ». Faites refaire la préparation.";
            throw class_exists('CfluxEnlevementBloque') ? new CfluxEnlevementBloque($msg) : new Exception($msg);
        }
        db_query("UPDATE pmma_cartons SET statut = 'en_transit', maj_at = CURRENT_TIMESTAMP WHERE id = ? AND statut = 'en_stock'", [(int)$k['id']]);
        pmc_mvt((int)$k['id'], 'expedie', $dep, (int)$cmd['id'], "Parti vers $dest — commande {$cmd['numero_commande']}", $user_id, (int)$l['id']);
        $n++;
    }
    return $n;
}

/** Cartons en transit d'une ligne (réception). */
function pmc_en_transit_ligne(int $ligne_id): array {
    if (!pmc_pret()) return [];
    return db_fetch_all("SELECT id, numero, quantite FROM pmma_cartons WHERE commande_ligne_id = ? AND statut = 'en_transit' ORDER BY numero",
        [$ligne_id]);
}

/**
 * Réception : les cartons en transit de la commande passent au site, sauf
 * ceux déclarés manquants ($plan[ligne]['cartons_manquants'] : ids), qui
 * restent rattachés à la ligne, « non reçus », jusqu'au traitement de
 * l'écart. Transaction de l'appelant. Renvoie le nombre de cartons reçus.
 */
function pmc_receptionner(array $cmd, array $plan, int $user_id): int {
    if (!pmc_pret()) return 0;
    $site = (int)$cmd['site_id'];
    $nom  = db_fetch_value("SELECT nom FROM sites WHERE id=?", [$site]) ?? '';
    $n = 0;
    foreach (db_fetch_all(
        "SELECT k.id, k.commande_ligne_id FROM pmma_cartons k JOIN commande_lignes cl ON cl.id = k.commande_ligne_id
          WHERE cl.commande_id = ? AND k.statut = 'en_transit'", [(int)$cmd['id']]) as $k) {
        $manq = in_array((int)$k['id'], array_map('intval', $plan[(int)$k['commande_ligne_id']]['cartons_manquants'] ?? []), true);
        if ($manq) {
            db_query("UPDATE pmma_cartons SET statut = 'non_recu', maj_at = CURRENT_TIMESTAMP WHERE id = ?", [(int)$k['id']]);
            pmc_mvt((int)$k['id'], 'non_recu', $site, (int)$cmd['id'], "Absent à la réception à $nom — commande {$cmd['numero_commande']}", $user_id, (int)$k['commande_ligne_id']);
            continue;
        }
        db_query("UPDATE pmma_cartons SET statut = 'en_stock', site_id = ?, commande_ligne_id = NULL, maj_at = CURRENT_TIMESTAMP WHERE id = ?",
            [$site, (int)$k['id']]);
        pmc_mvt((int)$k['id'], 'recu', $site, (int)$cmd['id'], "Reçu à $nom — commande {$cmd['numero_commande']}", $user_id, (int)$k['commande_ligne_id']);
        $n++;
    }
    return $n;
}

/**
 * Écart de réception tranché ($e : ligne de rcp_ecarts) : les cartons non
 * reçus de la ligne reviennent en stock au dépôt (remis en stock) ou sont
 * perdus (perte, renvoi). Transaction de l'appelant.
 */
function pmc_ecart_traite(array $e, string $decision, int $user_id, string $cmd_numero): void {
    if (!pmc_pret() || !empty($e['bobine_id'])) return;
    foreach (db_fetch_all("SELECT id, site_id FROM pmma_cartons WHERE commande_ligne_id = ? AND statut = 'non_recu'",
                          [(int)$e['commande_ligne_id']]) as $k) {
        if ($decision === 'restitue') {
            $dep = (int)($e['depot_source_id'] ?: $k['site_id']);
            db_query("UPDATE pmma_cartons SET statut = 'en_stock', site_id = ?, commande_ligne_id = NULL, maj_at = CURRENT_TIMESTAMP WHERE id = ?",
                [$dep, (int)$k['id']]);
            pmc_mvt((int)$k['id'], 'restitue', $dep, (int)$e['commande_id'], "Non reçu (commande $cmd_numero) : remis en stock", $user_id, (int)$e['commande_ligne_id']);
        } else {
            db_query("UPDATE pmma_cartons SET statut = 'perdu', maj_at = CURRENT_TIMESTAMP WHERE id = ?", [(int)$k['id']]);
            pmc_mvt((int)$k['id'], 'perdu', null, (int)$e['commande_id'],
                "Non reçu (commande $cmd_numero) : " . ($decision === 'renvoye' ? 'quantité renvoyée' : 'perte'), $user_id, (int)$e['commande_ligne_id']);
        }
    }
}

/** Journal d'un carton, du plus ancien au plus récent. */
function pmc_journal(int $carton_id): array {
    return db_fetch_all(
        "SELECT m.type, m.notes, m.created_at, s.nom AS site_nom, c.numero_commande,
                CONCAT(u.prenom, ' ', u.nom) AS par
           FROM pmma_cartons_mouvements m
           LEFT JOIN sites s ON s.id = m.site_id
           LEFT JOIN commandes c ON c.id = m.commande_id
           LEFT JOIN users u ON u.id = m.created_by
          WHERE m.carton_id = ? ORDER BY m.id", [$carton_id]);
}
