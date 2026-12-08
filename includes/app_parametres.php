<?php
// ============================================================
//  includes/app_parametres.php — réglages de l'application
//  (sql/migration_app_parametres_mysql.sql, Administration → Réglages).
//  Sans la table ou sans la ligne, la valeur par défaut s'applique : le
//  comportement d'avant la migration.
// ============================================================
require_once __DIR__ . '/db.php';

/** Réglages connus : clé → [libellé, valeur par défaut]. */
const APP_PARAMETRES = [
    'commandes_livreur' => ['Livraison des commandes par un livreur', '1'],
];

function app_parametres_pret(): bool {
    static $ok = null;
    return $ok ??= (bool)db_fetch_value(
        "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'app_parametres'");
}

function app_param(string $cle): string {
    static $cache = [];
    if (array_key_exists($cle, $cache)) return $cache[$cle];
    $defaut = APP_PARAMETRES[$cle][1] ?? '';
    $v = app_parametres_pret() ? db_fetch_value("SELECT valeur FROM app_parametres WHERE cle=?", [$cle]) : null;
    return $cache[$cle] = ($v === null || $v === false) ? $defaut : (string)$v;
}

function app_param_set(string $cle, string $valeur, int $user_id): void {
    if (!isset(APP_PARAMETRES[$cle])) throw new InvalidArgumentException("Réglage inconnu : $cle");
    db_query("INSERT INTO app_parametres (cle, valeur, modifie_par) VALUES (?, ?, ?)
              ON DUPLICATE KEY UPDATE valeur = VALUES(valeur), modifie_par = VALUES(modifie_par)",
        [$cle, $valeur, $user_id]);
}
