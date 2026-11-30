<?php
// ============================================================
//  tools/scan_saisies.php — recherche de saisies piégées en base
//
//  LECTURE SEULE : uniquement des SELECT. Parcourt toutes les colonnes texte
//  de la base et signale les valeurs qui ressemblent à du code HTML ou
//  JavaScript (balise, gestionnaire onerror=…, javascript:, entité &#…,
//  appel alert(…)…). Avant les corrections de sécurité de novembre 2026, une
//  telle saisie pouvait s'exécuter chez la personne qui l'affichait.
//
//      sudo -u www-data php tools/scan_saisies.php            (résumé + exemples)
//      sudo -u www-data php tools/scan_saisies.php --tout     (toutes les valeurs)
//
//  Code de sortie : 0 = rien trouvé, 1 = valeurs à examiner, 2 = erreur.
//  Ne corrige rien : chaque valeur signalée est à examiner (une valeur
//  légitime peut ressembler à du code, ex. « <A> ») puis à corriger à la main.
// ============================================================
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('CLI_MODE', true);
require_once __DIR__ . '/../includes/db.php';

$tout    = in_array('--tout', $argv, true);
$max_ex  = $tout ? PHP_INT_MAX : 5;      // exemples affichés par colonne
$pdo     = get_db();
$pilote  = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);   // mysql | pgsql

// Ce qui ressemble à du code dans un texte saisi.
const MOTIF_SUSPECT = '~<\s*/?\s*[a-z!?]'                 // balise : <img, </b, <!--, <?
    . '|javascript\s*:|vbscript\s*:|data\s*:\s*text/html'   // pseudo-protocoles
    . '|\bon[a-z]{3,}\s*='                                  // onerror=, onclick=…
    . '|&#x?[0-9a-f]+;?'                                     // entité numérique
    . '|\\\\u00(?:3c|22|27)'                                 // <, ", '
    . '|\b(?:alert|prompt|confirm|eval|fetch|atob)\s*\('     // appels JavaScript
    . '|document\s*\.\s*(?:cookie|location|write)|window\s*\.\s*location~i';

// Pré-filtre SQL (évite de rapatrier toute la base) : volontairement large,
// le tri fin est fait par MOTIF_SUSPECT.
$indices = ['<', 'javascript', 'vbscript', 'on%=', '&#', '\\u00', 'alert', 'prompt(', 'confirm(', 'eval(',
            'fetch(', 'atob(', 'document.', 'window.', 'data:'];

// Colonnes ignorées : empreintes et contenus binaires encodés.
$ignorees = ['users.password', 'users.mot_de_passe', 'users.signature', 'users.remember_token',
             'password_resets.token', 'sessions.data'];

if ($pilote === 'pgsql') {
    $cols = $pdo->query(
        "SELECT c.table_name, c.column_name FROM information_schema.columns c
           JOIN information_schema.tables t ON t.table_schema=c.table_schema AND t.table_name=c.table_name
          WHERE c.table_schema = current_schema() AND t.table_type = 'BASE TABLE'
            AND c.data_type IN ('character varying','text','character','json','jsonb')
          ORDER BY c.table_name, c.ordinal_position")->fetchAll(PDO::FETCH_NUM);
    $q = fn(string $n) => '"' . str_replace('"', '""', $n) . '"';
    $texte = fn(string $c) => "CAST($c AS TEXT)";
} else {
    $cols = $pdo->query(
        "SELECT c.TABLE_NAME, c.COLUMN_NAME FROM information_schema.COLUMNS c
           JOIN information_schema.TABLES t ON t.TABLE_SCHEMA=c.TABLE_SCHEMA AND t.TABLE_NAME=c.TABLE_NAME
          WHERE c.TABLE_SCHEMA = DATABASE() AND t.TABLE_TYPE = 'BASE TABLE'
            AND c.DATA_TYPE IN ('char','varchar','tinytext','text','mediumtext','longtext','json')
          ORDER BY c.TABLE_NAME, c.ORDINAL_POSITION")->fetchAll(PDO::FETCH_NUM);
    $q = fn(string $n) => '`' . str_replace('`', '``', $n) . '`';
    $texte = fn(string $c) => "CAST($c AS CHAR)";
}

// Colonne id de chaque table (pour retrouver la ligne).
$a_id = [];
foreach ($pdo->query($pilote === 'pgsql'
    ? "SELECT table_name FROM information_schema.columns WHERE table_schema=current_schema() AND column_name='id'"
    : "SELECT TABLE_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND COLUMN_NAME='id'")
    ->fetchAll(PDO::FETCH_COLUMN) as $t) $a_id[$t] = true;

function extrait(string $v, int $max = 140): string {
    $v = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $v) ?? $v;
    if (mb_strlen($v) > $max) {
        // Centrer l'extrait sur le premier passage suspect.
        preg_match(MOTIF_SUSPECT, $v, $m, PREG_OFFSET_CAPTURE);
        $deb = isset($m[0]) ? max(0, mb_strlen(substr($v, 0, $m[0][1])) - 40) : 0;
        $v = ($deb ? '…' : '') . mb_substr($v, $deb, $max) . '…';
    }
    return $v;
}

echo "Recherche de saisies piégées — base " . DB_NAME . " ($pilote), " . count($cols) . " colonnes texte\n";
echo "Lecture seule : aucune donnée n'est modifiée.\n\n";

$total = 0; $colonnes_touchees = 0; $erreurs = 0;
foreach ($cols as [$table, $col]) {
    if (in_array("$table.$col", $ignorees, true)) continue;
    $c = $q($col); $t = $q($table); $ct = $texte($c);
    $conds = [];
    foreach ($indices as $i) {
        $motif = str_contains($i, '%') ? '%' . $i . '%' : '%' . addcslashes($i, '%_\\') . '%';
        $conds[] = "LOWER($ct) LIKE " . $pdo->quote(strtolower($motif));
    }
    $sel = (isset($a_id[$table]) ? $q('id') : 'NULL') . " AS id, $ct AS v";
    try {
        $st = $pdo->query("SELECT $sel FROM $t WHERE $c IS NOT NULL AND (" . implode(' OR ', $conds) . ")");
    } catch (Throwable $e) {
        $erreurs++;
        echo "  ! $table.$col : lecture impossible (" . $e->getMessage() . ")\n";
        continue;
    }
    $n = 0; $ex = [];
    while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
        if (!preg_match(MOTIF_SUSPECT, (string)$r['v'])) continue;
        $n++;
        if (count($ex) < $max_ex) $ex[] = '    id ' . ($r['id'] ?? '?') . ' : ' . extrait((string)$r['v']);
    }
    if (!$n) continue;
    $total += $n; $colonnes_touchees++;
    echo "• $table.$col : $n valeur(s)\n" . implode("\n", $ex) . "\n";
    if ($n > count($ex)) echo "    … " . ($n - count($ex)) . " autre(s) (--tout pour tout afficher)\n";
}

echo "\n" . ($total
    ? "À EXAMINER : $total valeur(s) dans $colonnes_touchees colonne(s)."
    : "Rien de suspect trouvé.") . ($erreurs ? " ($erreurs colonne(s) illisible(s))" : '') . "\n";
exit($erreurs ? 2 : ($total ? 1 : 0));
