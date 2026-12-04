<?php
// ============================================================
//  tools/controle_echappement.php — saisies réécrites sans échappement
//
//  Contrôle statique du code (aucune base) né de la revue de sécurité du
//  30/11/2026 : une saisie (nom, libellé, motif…) réécrite telle quelle
//  dans du HTML ou dans un onclick s'exécutait chez la personne qui
//  l'affichait. Règles :
//
//   1. h($x) en argument texte d'un onclick="…" (ou onchange…) : h() ne protège
//      pas, le navigateur redécode &#039; avant d'exécuter → js_str($x) ;
//   2. json_encode() dans un attribut on*='…' sans JSON_HEX_AMP (&quot;
//      redevient ") ; json_encode() brut dans un attribut on*="…" ;
//   3. message du serveur écrit par innerHTML (${d.message}, toast) →
//      afficherAlerte() ou textContent ;
//   4. champ texte saisi (${x.libelle}, ${x.nom}, ${x.motif}…) dans un
//      gabarit HTML sans echapper()/escB()/esc()… .
//
//  Lancé par tools/verifier.php (contrôle 5/5) ; seul :
//      php tools/controle_echappement.php        → sortie 1 si problème
//
//  Une ligne sûre signalée à tort s'ajoute à EXCEPTIONS (fichier + extrait).
// ============================================================

// Extraits reconnus sûrs : valeur fixe du code, ou texte inséré par
// textContent / title de graphique.
const ECHAPPEMENT_EXCEPTIONS = [
    'pages/operations/point_journalier.php' => ['${g.unite} ${i+1} sur ${nb}'],
    // Suite de l'affectation detail-site.textContent = … sur plusieurs lignes.
    'pages/commandes.php' => ['` ← fourni par ${cmd.site_source_nom} (sortie diverse', '` · Livreur : ${cmd.livreur_nom}`',
                              '` · Enlèvement autorisé par ${cmd.autorise_nom}', '` · Enlèvement refusé par ${cmd.refuse_nom}'],
];

// Champs qui contiennent une saisie.
const CHAMPS_SAISIS = 'libelle|nom|prenom|\w+_nom|nom_\w+|site|fournisseur|notes?|motif\w*|commentaire\w*'
    . '|description|designation|observation\w*|objet|auteur|titre|unite|email|adresse|ville|raison_sociale'
    . '|contact|demandeur\w*|justification\w*|remarque\w*|reference|cause\w*|numero\w*|code|agent|statut';

// Texte de la ligne $i jusqu'à la fin du bloc PHP (12 lignes au plus).
function json_jusqu_a_fermeture(array $lignes, int $i): string {
    $t = '';
    for ($k = $i; $k < min(count($lignes), $i + 12); $k++) {
        $t .= $lignes[$k];
        if (str_contains($lignes[$k], '?' . '>')) break;
    }
    return $t;
}

function controle_echappement(string $racine): array {
    $fichiers = [];
    foreach (['pages', 'templates', 'includes'] as $d) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$racine/$d", FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) if (substr($f->getFilename(), -4) === '.php') $fichiers[] = $f->getPathname();
    }
    sort($fichiers);
    $sortie_sure = '(?:textContent|innerText|confirm\(|alert\(|prompt\(|Error\(|toast\(|title\s*=|setAttribute\(\'title|\.value\s*=|console\.|\bmessage\s*:)';
    $champ       = '/\$\{\s*([A-Za-z_][\w.]*\.(?:' . CHAMPS_SAISIS . '))\s*(?:\|\|\s*\'[^\']*\'\s*)?\}/';
    $problemes = [];
    foreach ($fichiers as $chemin) {
        $rel = ltrim(str_replace('\\', '/', substr($chemin, strlen($racine))), '/');
        $exceptions = ECHAPPEMENT_EXCEPTIONS[$rel] ?? [];
        $lignes = file($chemin);
        foreach ($lignes as $i => $l) {
            $n = $i + 1;
            $signaler = function (string $regle) use (&$problemes, $rel, $n, $l, $exceptions) {
                foreach ($exceptions as $ex) if (str_contains($l, $ex)) return;
                $problemes[] = sprintf('%s:%d — %s : %s', $rel, $n, $regle, mb_substr(trim($l), 0, 140));
            };
            // 1. h() dans un argument de gestionnaire d'événement
            if (preg_match('/\bon[a-z]+\s*=\s*"[^"]*\'<\?=\s*(?:h|addslashes|htmlspecialchars)\(/', $l))
                $signaler("argument onclick en '<?= h() ?>' : utiliser js_str()");
            // 2. JSON dans un attribut
            //    (options de json_encode([…]) parfois quelques lignes plus bas)
            if (preg_match("/\\bon[a-z]+\\s*=\\s*'[^']*json_encode\\(/", $l)
                && !str_contains(json_jusqu_a_fermeture($lignes, $i), 'JSON_HEX_AMP'))
                $signaler("json_encode() dans on*='…' sans JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP");
            if (preg_match('/\bon[a-z]+\s*=\s*"[^"]*<\?=\s*json_encode\(/', $l))
                $signaler('json_encode() brut dans on*="…" : utiliser js_str() ou h(json_encode(…))');
            // 3. Message du serveur interprété comme du HTML
            if (preg_match('/\.innerHTML\s*=\s*msg\b/', $l))
                $signaler('message écrit par innerHTML : textContent');
            if (preg_match('/\$\{\s*\w+\.message\s*\}|[\'"`]\s*\+\s*\(?\s*\w+\.message\b/', $l)
                && !preg_match('/' . $sortie_sure . '/', $l))
                $signaler('message du serveur dans du HTML : afficherAlerte() ou echapper()');
            // 4. Champ saisi dans un gabarit HTML
            if (preg_match_all($champ, $l, $m) && !preg_match('/' . $sortie_sure . '/', $l))
                $signaler('saisie dans un gabarit HTML (' . implode(', ', array_unique($m[1])) . ') : echapper()');
        }
    }
    return $problemes;
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $p = controle_echappement(dirname(__DIR__));
    foreach ($p as $x) echo "  ✗ $x\n";
    echo $p ? "\nÉCHEC : " . count($p) . " saisie(s) réécrite(s) sans échappement.\n" : "OK : aucune saisie réécrite sans échappement.\n";
    exit($p ? 1 : 0);
}
