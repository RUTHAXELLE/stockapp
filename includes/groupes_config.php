<?php
// ============================================================
//  includes/groupes_config.php — Configuration centralisée des groupes de menus
//  7 groupes — aucune page en double
// ============================================================

define('TOUS_LES_GROUPES', [
    'DASHBOARD','OPERATIONS','BOBINES','STOCK','INVENTAIRE',
    'INFORMATIQUE','RAPPORTS','DEMANDES','ACHATS','ADMINISTRATION'
]);

function _groupes_def(): array {
    return [

        // ── 1. DASHBOARD
        'DASHBOARD' => [
            'icon'        => 'ph-squares-four',
            'titre'       => 'Dashboard',
            'description' => 'Vue d\'ensemble et indicateurs clés de performance',
            'couleur'     => '#06033A',
            'gradient'    => 'linear-gradient(135deg, #06033A 0%, #1B75BC 100%)',
            'first_page'  => 'pages/dashboard.php',
            'nav' => [
                // Le lecteur n'a que la Vue exécutive : le tableau de bord
                // opérationnel ne lui sert pas.
                ['label'=>'Tableau de bord','icon'=>'ph-squares-four',
                 'url'=>'pages/dashboard.php','active_keys'=>['dashboard'],
                 'roles_exclude'=>['lecteur'], 'si_blocs_dashboard'=>true],
                // n° 07 réunion ERP : visible par tous les comptes, pas
                // réservée au lecteur — second bouton menu vers la même vue
                // que celle du PDG. Droit pdg_overview depuis le 14/10/2026,
                // ouvert à tous les rôles par défaut (sql/migration_
                // permission_vue_pdg_mysql.sql), retirable par rôle.
                ['label'=>'Vue exécutive','icon'=>'ph-chart-pie-slice',
                 'url'=>'pages/pdg_overview.php','active_keys'=>['pdg_overview'],
                 'perm'=>['pdg_overview','can_read']],
                // n° 2.2 CR PDG — lecture rapide des indicateurs. Sa place est
                // ici, aux côtés des deux autres vues d'ensemble : c'est un
                // tableau de bord, pas un rapport. Il était dans RAPPORTS, où
                // il obligeait à changer de groupe pour passer d'une lecture
                // globale à une autre.
                ['label'=>'Dashboard KPI','icon'=>'ph-gauge',
                 'url'=>'pages/kpi_dashboard.php','active_keys'=>['kpi_dashboard'],
                 'perm'=>['kpi_dashboard','can_read']],
            ],
        ],

        // ── 2. STOCK (équipements + articles + réceptions)
        'STOCK' => [
            'icon'        => 'ph-package',
            'titre'       => 'Stock',
            'description' => 'Équipements, articles, affectations et inventaire',
            'couleur'     => '#1B75BC',
            'gradient'    => 'linear-gradient(135deg, #1B75BC 0%, #00AEEF 100%)',
            'first_page'  => 'pages/equipements.php',
            'nav' => [
                ['label'=>'Équipements Informatique',   'icon'=>'ph-monitor',
                 'url'=>'pages/equipements.php?categorie=informatique',
                 'active_keys'=>['equipements','equipements_info'],
                 'perm'=>['equipements','can_read']],
                // Module distinct depuis la scission Informatique/Opérationnel
                // (2026-09) : ne dépend plus du seul droit 'equipements'.
                ['label'=>'Équipements Opérationnel',   'icon'=>'ph-hard-hat',
                 'url'=>'pages/equipements.php?categorie=operationnel',
                 'active_keys'=>['equipements_op'],
                 'perm'=>['equipements_operationnel','can_read']],
                ['label'=>'Articles',      'icon'=>'ph-cube',
                 'url'=>'pages/articles.php','active_keys'=>['consommables'],
                 'perm'=>['consommables','can_read']],
                ['label'=>'Historique des mouvements', 'icon'=>'ph-clipboard-text',
                 'url'=>'pages/mouvements_equipements.php','active_keys'=>['mouvements_equipements'],
                 'perm'=>['affectations','can_read'],
                 'roles_exclude'=>['coordinateur_site']],
                ['label'=>'PMMA',      'icon'=>'ph-printer',
                 'url'=>'pages/pmma.php','active_keys'=>['pmma'],
                 'perm'=>['pmma','can_read']],
                // perm plutôt que roles_include : pages/operations/bobines.php
                // appelle désormais require_permission('bobines','can_read')
                // (audit permissions du 2026-08-29 — l'ancienne liste en dur
                // ignorait totalement la table permissions). gestionnaire_stock
                // reste exclu via can_read=0 en base (cf. sql/migration_
                // bobines_permission_alignement.sql), pas via roles_exclude ici.
                ['label'=>'Bobines',   'icon'=>'ph-film-strip',
                 'url'=>'pages/operations/bobines.php','active_keys'=>['bobines'],
                 'perm'=>['bobines','can_read']],
                // Meme page que "Bobines" (?categorie=vignette) — Reservoir/
                // Pare-brise plutot que Auto/Carre/Moto/MotoII. Module distinct
                // depuis la scission Bobines/Vignette (2026-09) : ne dépend
                // plus du seul droit 'bobines'.
                ['label'=>'Vignette',  'icon'=>'ph-sticker',
                 'url'=>'pages/operations/bobines.php?categorie=vignette','active_keys'=>['bobines_vignette'],
                 'perm'=>['vignette','can_read']],
                ['label'=>'Rivets',    'icon'=>'ph-nut',
                 'url'=>'pages/operations/rivets.php','active_keys'=>['rivets'],
                 'perm'=>['rivets','can_read']],
                // n° 2.1 CR PDG — historique des films, rivets et PMMA
                // endommagés. La saisie reste dans le point journalier ; cet
                // écran ne fait que restituer, d'où le simple can_read.
                // Rangé dans Stock (il était sous Bobines) : il couvre les
                // trois consommables, à côté de leurs écrans de stock.
                ['label'=>'Traçabilité endommagements', 'icon'=>'ph-first-aid-kit',
                 'url'=>'pages/tracabilite_endommagements.php','active_keys'=>['tracabilite_endommagements'],
                 'perm'=>['tracabilite_endommagements','can_read']],
                ['label'=>'Commandes', 'icon'=>'ph-shopping-cart',
                 'url'=>'pages/commandes.php','active_keys'=>['commandes'],
                 'perm'=>['commandes','can_read'], 'ou_fonction'=>FONCTION_MAGASIN, 'ou_n1_administration'=>true],
                // Entrées de stock de toutes origines (articles, achats, PMMA,
                // rivets, bobines) : pages/historique_entrees.php.
                ['label'=>'Historique des entrées', 'icon'=>'ph-download-simple',
                 'url'=>'pages/historique_entrees.php','active_keys'=>['historique_entrees'],
                 'perm'=>['historique_entrees','can_read'], 'ou_fonction'=>FONCTION_MAGASIN],
                ['label'=>'Archives des BL', 'icon'=>'ph-archive',
                 'url'=>'pages/commandes_bl.php','active_keys'=>['commandes_bl'],
                 'perm'=>['commandes','can_read'], 'ou_fonction'=>FONCTION_MAGASIN,
                 'roles_exclude'=>['coordinateur_site']],
            ],
        ],

        // ── 3. BOBINES (module dédié — était dispersé dans STOCK + OPERATIONS)
        'BOBINES' => [
            'icon'        => 'ph-film-strip',
            'titre'       => 'Bobines',
            'description' => 'Stock bobines, validation matin, PMMA, rivets et imports',
            'couleur'     => '#0D5C8A',
            'gradient'    => 'linear-gradient(135deg, #0D5C8A 0%, #1B75BC 100%)',
            'first_page'  => 'pages/operations/bobines.php',
            'nav' => [
                ['label'=>'Commande bobines',     'icon'=>'ph-shopping-cart',
                 'url'=>'pages/commandes_bobines.php','active_keys'=>['commandes_bobines'],
                 'perm'=>['commandes_bobines','can_read']],
                // perm + bypass, réplique exactement le gate à 3 conditions de
                // pages/validation_stock_matin.php : can('validation_stock',
                // 'can_create') || is_support_it_with('gestionnaire_bobines')
                // || $is_coord (audit permissions du 2026-08-29 — l'ancien
                // roles_exclude ne reflétait pas la logique réelle de la page).
                ['label'=>'Validation stock jour','icon'=>'ph-seal-check',
                 'url'=>'pages/validation_stock_matin.php','active_keys'=>['validation_stock_matin'],
                 'perm'=>['validation_stock','can_create'],
                 'ou_role'=>['coordinateur_site'],
                 'ou_support_it_sous_role'=>'gestionnaire_bobines'],
                // perm plutôt que roles_include : pages/rapports_gsb.php
                // n'a qu'un require_permission('rapports_gsb','can_read'), la
                // liste en dur ici correspondait déjà exactement aux rôles
                // ayant can_read=1 en base (audit permissions du 2026-08-29).
                ['label'=>'Rapports & Exports',   'icon'=>'ph-file-arrow-down',
                 'url'=>'pages/rapports_gsb.php','active_keys'=>['rapports_gsb'],
                 'perm'=>['rapports_gsb','can_read']],
                // perm plutôt que roles_exclude : pages/stock_bobines_vue.php
                // n'a qu'un require_permission('stock_bobines','can_read') —
                // cf. sql/migration_stock_bobines_rapports_gsb_alignement.sql
                // pour l'alignement de coordinateur_site en base (audit
                // permissions du 2026-08-29).
                ['label'=>'Vue stock par site',   'icon'=>'ph-table',
                 'url'=>'pages/stock_bobines_vue.php','active_keys'=>['stock_bobines_vue'],
                 'perm'=>['stock_bobines','can_read']],
            ],
        ],

        // ── 3bis. INVENTAIRE (module dédié — sorti de BOBINES le 2026-08-28,
        //         demande utilisateur : sessions + inventaire + écarts pour
        //         les 4 commodités partageant le même mécanisme, cf.
        //         includes/inventaire.php)
        'INVENTAIRE' => [
            'icon'        => 'ph-clipboard-text',
            'titre'       => 'Inventaire',
            'description' => 'Sessions et suivi des inventaires physiques — bobines, rivets, PMMA, équipements',
            'couleur'     => '#7C3AED',
            'gradient'    => 'linear-gradient(135deg, #7C3AED 0%, #A78BFA 100%)',
            'first_page'  => 'pages/inventaire_sessions.php',
            'nav' => [
                // n° 19 réunion ERP : réservé au responsable des sessions
                // (admin/superadmin ou délégation, cf. can() et Délégations).
                // Placée avant les 4 paires Inventaire/Écarts : c'est l'écran
                // qui pilote (ouverture/clôture) les quatre à la fois.
                ['label'=>"Sessions d'inventaire", 'icon'=>'ph-calendar-check',
                 'url'=>'pages/inventaire_sessions.php','active_keys'=>['inventaire_sessions'],
                 'perm'=>['inventaire_sessions','can_read']],
                // Export global (tous sites, période, types au choix) : ouvert à
                // qui lit les inventaires bobines, sauf le coordinateur (la
                // page le refuse aussi, cf. pages/inventaire_export.php).
                ['label'=>'Export des inventaires', 'icon'=>'ph-export',
                 'url'=>'pages/inventaire_export.php','active_keys'=>['inventaire_export'],
                 'perm'=>['inventaire_bobines','can_read'],
                 'roles_exclude'=>['coordinateur_site']],
                // perm plutôt que roles_include : sinon le droit 'inventaire'
                // (visibilité du groupe) ne suffit jamais à faire apparaître
                // cet écran pour un rôle qui n'était pas dans la liste en dur,
                // même avec inventaire_bobines.can_read=1 en base (trouvé en
                // activant 'inventaire' pour superviseur_it, 2026-08-29).
                ['label'=>'Inventaire bobines',   'icon'=>'ph-clipboard-text',
                 'url'=>'pages/inventaire_bobines.php','active_keys'=>['inventaire_bobines'],
                 'perm'=>['inventaire_bobines','can_read']],
                ['label'=>'Écarts bobines',       'icon'=>'ph-warning-diamond',
                 'url'=>'pages/ecarts_bobines.php','active_keys'=>['ecarts_bobines'],
                 'perm'=>['ecarts_bobines','can_read']],
                ['label'=>'Inventaire rivets', 'icon'=>'ph-clipboard-text',
                 'url'=>'pages/inventaire_rivets.php','active_keys'=>['inventaire_rivets'],
                 'perm'=>['inventaire_rivets','can_read']],
                ['label'=>'Écarts rivets', 'icon'=>'ph-warning-diamond',
                 'url'=>'pages/ecarts_rivets.php','active_keys'=>['ecarts_rivets'],
                 'perm'=>['ecarts_rivets','can_read']],
                ['label'=>'Inventaire PMMA', 'icon'=>'ph-clipboard-text',
                 'url'=>'pages/inventaire_pmma.php','active_keys'=>['inventaire_pmma'],
                 'perm'=>['inventaire_pmma','can_read']],
                ['label'=>'Écarts PMMA', 'icon'=>'ph-warning-diamond',
                 'url'=>'pages/ecarts_pmma.php','active_keys'=>['ecarts_pmma'],
                 'perm'=>['ecarts_pmma','can_read']],
                ['label'=>'Inventaire équipements', 'icon'=>'ph-clipboard-text',
                 'url'=>'pages/inventaire_equipements.php','active_keys'=>['inventaire_equipements'],
                 'perm'=>['inventaire_equipements','can_read']],
                ['label'=>'Écarts équipements', 'icon'=>'ph-warning-diamond',
                 'url'=>'pages/ecarts_equipements.php','active_keys'=>['ecarts_equipements'],
                 'perm'=>['ecarts_equipements','can_read']],
            ],
        ],

        // ── 4. OPERATIONS (terrain quotidien — PRODUCTION fusionné ici)
        'OPERATIONS' => [
            'icon'        => 'ph-lightning',
            'titre'       => 'Opérations',
            'description' => 'Point journalier, commandes terrain, EMUCI et résumés',
            'couleur'     => '#00629B',
            'gradient'    => 'linear-gradient(135deg, #00629B 0%, #00AEEF 100%)',
            'first_page'  => 'pages/operations/point_journalier.php',
            'nav' => [
                ['label'=>'Point journalier',       'icon'=>'ph-clipboard-text',
                 'url'=>'pages/operations/point_journalier.php','active_keys'=>['operations'],
                 'perm'=>['operations','can_read']],
                ['label'=>'Demande d\'intervention','icon'=>'ph-warning-circle',
                 'url'=>'pages/interventions.php','active_keys'=>['interventions'],
                 'perm'=>['interventions','can_read'],
                 'roles_exclude'=>['coordinateur_site']],
                // Commandes dans OPERATIONS uniquement pour les profils sans STOCK
                ['label'=>'Commandes',              'icon'=>'ph-shopping-cart',
                 'url'=>'pages/commandes.php','active_keys'=>['commandes'],
                 'perm'=>['commandes','can_read'],
                 'roles_include'=>['superviseur_operation','gestionnaire_operation','magasinier_entrepot','livreur']],
                // EMUCI : réservé aux profils de supervision, pas au coordinateur
                // n° 2.8 CR PDG — suivi des observations saisies dans le point
                // journalier. Visible aussi du coordinateur : c'est lui qui
                // relance et confirme la clôture, la page filtre sur son site.
                ['label'=>'Suivi des observations', 'icon'=>'ph-chat-dots',
                 'url'=>'pages/observations.php','active_keys'=>['observations'],
                 'perm'=>['observations','can_read']],
                ['label'=>'Point EMUCI',            'icon'=>'ph-chart-scatter',
                 'url'=>'pages/point_emuci.php','active_keys'=>['point_emuci'],
                 'perm'=>['point_emuci','can_read'],
                 'roles_exclude'=>['coordinateur_site']],
                ['label'=>'Import EMUCI',           'icon'=>'ph-upload-simple',
                 'url'=>'pages/import_emuci.php','active_keys'=>['import_emuci'],
                 'perm'=>['import_emuci','can_read'],
                 'roles_exclude'=>['coordinateur_site']],
            ],
        ],

        // ── 5. INFORMATIQUE (maintenance IT)
        'INFORMATIQUE' => [
            'icon'        => 'ph-desktop-tower',
            'titre'       => 'Informatique',
            'description' => 'Interventions maintenance, rapports IT et affectations support',
            'couleur'     => '#06033A',
            'gradient'    => 'linear-gradient(135deg, #06033A 0%, #3B4FBE 100%)',
            'first_page'  => 'pages/interventions.php',
            'nav' => [
                ['label'=>'Interventions',    'icon'=>'ph-wrench',
                 'url'=>'pages/interventions.php','active_keys'=>['interventions'],
                 'perm'=>['interventions','can_read']],
                ['label'=>'Rapport journalier','icon'=>'ph-file-text',
                 'url'=>'pages/rapport_journalier.php','active_keys'=>['rapport_journalier'],
                 'perm'=>['rapport_journalier','can_read']],
                ['label'=>'Affectations IT',  'icon'=>'ph-arrows-left-right',
                 'url'=>'pages/affectations_it.php','active_keys'=>['affectations_it'],
                 'perm'=>['affectations_it','can_read']],
                // Deplace depuis STOCK et renomme (2026-08-28) — meme page/perm,
                // juste un nouvel emplacement dans le menu.
                ['label'=>'Transfert équipement',  'icon'=>'ph-arrows-left-right',
                 'url'=>'pages/affectations.php','active_keys'=>['affectations'],
                 'perm'=>['affectations','can_create'],
                 'roles_exclude'=>['coordinateur_site']],
            ],
        ],

        // ── 7. RAPPORTS (analyse et exports)
        'RAPPORTS' => [
            'icon'        => 'ph-chart-bar',
            'titre'       => 'Rapports',
            'description' => 'Résumés superviseur, analyses et exports de données',
            'couleur'     => '#047857',
            'gradient'    => 'linear-gradient(135deg, #047857 0%, #10B981 100%)',
            'first_page'  => 'pages/resume_superviseur.php',
            'nav' => [
                // perm sur un module dédié plutôt que roles_exclude — cf.
                // sql/migration_resume_superviseur_permission_dediee.sql
                // (audit permissions du 2026-08-29).
                ['label'=>'Résumé superviseur','icon'=>'ph-chart-line-up',
                 'url'=>'pages/resume_superviseur.php','active_keys'=>['resume_superviseur'],
                 'perm'=>['resume_superviseur','can_read']],
                // perm ajouté : pages/rapports.php appelle require_permission(
                // 'rapports','can_read') mais l'item n'avait aucun gate ici —
                // sans effet aujourd'hui (les 6 rôles voyant ce groupe ont tous
                // can_read=1 en base), mais protège contre un futur droit
                // désactivé qui laisserait un lien mort (audit permissions du
                // 2026-08-29).
                ['label'=>'Rapports généraux','icon'=>'ph-chart-bar',
                 'url'=>'pages/rapports.php','active_keys'=>['rapports'],
                 'perm'=>['rapports','can_read']],
                // n° 2.6 CR PDG — outil de projection. Le CR demandait un
                // groupe de navigation dédié ; il rejoint RAPPORTS, qui
                // existe déjà et accueille les écrans d'analyse. Créer un
                // groupe pour une seule page aurait alourdi le menu sans
                // rien clarifier.
                ['label'=>'Simulation & projection', 'icon'=>'ph-trend-up',
                 'url'=>'pages/simulation_stocks.php','active_keys'=>['simulation_stocks'],
                 'perm'=>['simulation_stocks','can_read']],
                // Visible seulement si au moins un export de la page est permis.
                ['label'=>'Exports',          'icon'=>'ph-export',
                 'url'=>'pages/export.php','active_keys'=>['export'],
                 'si_exports'=>true],
            ],
        ],

        // ── DEMANDES INTERNES (transversal — tous les employés)
        'DEMANDES' => [
            'icon'        => 'ph-file-text',
            'titre'       => 'Demandes internes',
            'description' => 'Demandes administratives dématérialisées et circuits de validation',
            'couleur'     => '#3B4FBE',
            'gradient'    => 'linear-gradient(135deg, #3B4FBE 0%, #7C92FF 100%)',
            'first_page'  => 'pages/demandes.php',
            'nav' => [
                // Le lecteur ne dépose pas de demande : ni la création, ni la
                // liste de ses propres demandes n'ont de sens pour lui. Il ne
                // garde que la file de validation.
                ['label'=>'Mes demandes',    'icon'=>'ph-list-checks',
                 'url'=>'pages/demandes.php','active_keys'=>['demandes'],
                 'perm'=>['demandes','can_read'],
                 'roles_exclude'=>['lecteur']],
                ['label'=>'Nouvelle demande','icon'=>'ph-plus-circle',
                 'url'=>'pages/demandes_new.php','active_keys'=>['demandes_new'],
                 'perm'=>['demandes_new','can_create'],
                 'roles_exclude'=>['lecteur']],
                ['label'=>'À valider',       'icon'=>'ph-seal-check',
                 'url'=>'pages/demandes_a_valider.php','active_keys'=>['demandes_valider'],
                 'perm'=>['demandes_valider','can_read'],
                 'roles_exclude'=>['coordinateur_site']],
                // roles_include correspond exactement aux rôles ERP dont
                // di_user_roles() inclut 'it' (includes/demandes.php) — accès
                // garanti quel que soit le département. ou_departement_it
                // couvre le cas restant : un rôle hors de cette liste mais
                // rattaché au département lié à di_roles(code='it') passe
                // aussi di_user_can_traiter_it() côté page (audit permissions
                // du 2026-08-29).
                ['label'=>'Traitements IT',  'icon'=>'ph-wrench',
                 'url'=>'pages/demandes_it.php','active_keys'=>['demandes_it'],
                 'perm'=>['demandes_it','can_read'],
                 'roles_include'=>['admin','superadmin','support_it','superviseur_it','maintenance_info'],
                 'ou_departement_it'=>true],
                ['label'=>'Types & circuits','icon'=>'ph-git-branch',
                 'url'=>'pages/demandes_types.php','active_keys'=>['demandes_types'],
                 'roles_include'=>['admin','superadmin']],
                ['label'=>'Circuits avancés','icon'=>'ph-buildings',
                 'url'=>'pages/demandes_roles.php','active_keys'=>['demandes_roles'],
                 'roles_include'=>['admin','superadmin']],
                ['label'=>'Annuaire agents', 'icon'=>'ph-address-book',
                 'url'=>'pages/agents.php','active_keys'=>['agents'],
                 'perm'=>['agents','can_read']],
            ],
        ],

        // ── ACHATS — transversal (cf. get_groupes_pour_role) : « Mes FEB » et
        //    « Nouvelle FEB » sont ouverts à tout titulaire du droit de
        //    lecture/création sur `achats` (tout le monde sauf le lecteur/PDG,
        //    cf. migration_achats_03_permissions.sql et ach_peut_creer()) ;
        //    les 5 écrans de paramétrage restent filtrés par `achats_param`,
        //    donc invisibles pour la plupart des rôles malgré le groupe visible.
        'ACHATS' => [
            'icon'        => 'ph-shopping-cart',
            'titre'       => 'Achats',
            'description' => 'Expression de besoin, fournisseurs et paramétrage budgétaire',
            'couleur'     => '#B45309',
            'gradient'    => 'linear-gradient(135deg, #B45309 0%, #F59E0B 100%)',
            'first_page'  => 'pages/achats/mes_feb.php',
            'nav' => [
                ['label'=>'Dashboard Achats',      'icon'=>'ph-gauge',
                 'url'=>'pages/achats/dashboard.php','active_keys'=>['achats_dashboard'],
                 'perm'=>['achats_dashboard','can_read']],
                // L'ex-Dashboard Direction est fusionné dans la Vue exécutive
                // (pages/pdg_overview.php) : un seul dashboard pour le PDG.
                ['label'=>'Mes FEB',               'icon'=>'ph-list-checks',
                 'url'=>'pages/achats/mes_feb.php','active_keys'=>['achats_mes_feb'],
                 'perm'=>['achats','can_read']],
                ['label'=>'Nouvelle FEB',          'icon'=>'ph-plus-circle',
                 'url'=>'pages/achats/feb_fiche.php','active_keys'=>['achats_feb_fiche'],
                 'perm'=>['achats','can_read'],
                 'roles_exclude'=>['lecteur']],
                ['label'=>'File d\'attente Achats', 'icon'=>'ph-queue',
                 'url'=>'pages/achats/file_attente.php','active_keys'=>['achats_file_attente'],
                 // Réservée à l'acheteur : option « Acheteur » de la matrice
                 // (achats_acheteur), et non can_update sur `achats`, porté
                 // aussi par les valideurs (visa, mes_visas.php).
                 'fonction'=>FONCTION_ACHETEUR],
                ['label'=>'Mes visas',             'icon'=>'ph-signature',
                 'url'=>'pages/achats/mes_visas.php','active_keys'=>['achats_mes_visas'],
                 'perm'=>['achats','can_update'], 'ou_n1'=>true],
                ['label'=>'Suivi Achats (DA/BC)',  'icon'=>'ph-truck',
                 'url'=>'pages/achats/suivi_achats.php','active_keys'=>['achats_suivi'],
                 'perm'=>['achats_suivi','can_read']],
                // can_read, pas can_create : la garde reelle de la page est
                // can('achats_suivi','can_read') || N+1 (cf. $peut_voir_etape3
                // dans pages/achats/receptions.php) - un profil can_read seul
                // (raf/daf/lecteur) voit l'ecran meme sans pouvoir confirmer.
                ['label'=>'Réceptions',            'icon'=>'ph-package',
                 'url'=>'pages/achats/receptions.php','active_keys'=>['achats_receptions'],
                 'perm'=>['achats_suivi','can_read'], 'ou_n1'=>true, 'ou_fonction'=>FONCTION_MAGASIN],
                ['label'=>'Stock par département', 'icon'=>'ph-buildings',
                 'url'=>'pages/achats/stock_departements.php','active_keys'=>['achats_stock_departements'],
                 'perm'=>['achats_suivi','can_read'], 'ou_n1'=>true],
                // Commandes internes issues d'un arbitrage « stock » (cf.
                // ach_basculer_vers_commande()) — pages/commandes.php porte
                // sa propre entrée dans STOCK/OPERATIONS, mais ces groupes
                // sont masqués sur recette-achats (get_groupes_pour_role()
                // n'y renvoie que ACHATS) : sans cet item, le superviseur
                // achat n'avait aucun moyen d'y suivre la commande créée par
                // sa propre bascule.
                ['label'=>'Commandes', 'icon'=>'ph-shopping-cart',
                 'url'=>'pages/commandes.php','active_keys'=>['commandes'],
                 'perm'=>['commandes','can_read'], 'recette_only'=>true, 'ou_magasin_hors_groupes'=>true,
                 'ou_fonction'=>FONCTION_MAGASIN, 'ou_n1_administration'=>true],
                ['label'=>"File d'attente équipements", 'icon'=>'ph-desktop-tower',
                 'url'=>'pages/achats/equipements_attente.php','active_keys'=>['achats_equipements_attente'],
                 'perm'=>['achats_suivi','can_read'], 'ou_n1'=>true],
                // RAF/DAF/PDG (lecteur) portent achats_param can_read/can_update
                // uniquement pour le budget (migration_achats_13) : exclus des
                // 4 autres écrans, qui restent à l'administration (même 403
                // côté page, cf. param_fournisseurs.php et consorts).
                ['label'=>'Fournisseurs',          'icon'=>'ph-storefront',
                 'url'=>'pages/achats/param_fournisseurs.php','active_keys'=>['achats_param_fournisseurs'],
                 'perm'=>['achats_param','can_read'],
                 'roles_exclude'=>['raf','daf','lecteur']],
                ['label'=>'Familles & types',      'icon'=>'ph-tag',
                 'url'=>'pages/achats/param_familles.php','active_keys'=>['achats_param_familles'],
                 'perm'=>['achats_param','can_read'],
                 'roles_exclude'=>['raf','daf','lecteur']],
                ['label'=>'Paliers de validation',  'icon'=>'ph-stairs',
                 'url'=>'pages/achats/param_paliers.php','active_keys'=>['achats_param_paliers'],
                 'perm'=>['achats_param','can_read'],
                 'roles_exclude'=>['raf','daf','lecteur']],
                ['label'=>'Lignes budgétaires',     'icon'=>'ph-calculator',
                 'url'=>'pages/achats/param_budget.php','active_keys'=>['achats_param_budget'],
                 'perm'=>['achats_param','can_read']],
                ['label'=>'Paramètres généraux',    'icon'=>'ph-gear',
                 'url'=>'pages/achats/param_general.php','active_keys'=>['achats_param_general'],
                 'perm'=>['achats_param','can_read'],
                 'roles_exclude'=>['raf','daf','lecteur']],
            ],
        ],

        // ── 8. ADMINISTRATION
        'ADMINISTRATION' => [
            'icon'        => 'ph-shield-check',
            'titre'       => 'Administration',
            'description' => 'Utilisateurs, rôles, permissions et configuration système',
            'couleur'     => '#374151',
            'gradient'    => 'linear-gradient(135deg, #374151 0%, #6B7280 100%)',
            'first_page'  => 'pages/admin/users.php',
            'nav' => [
                ['label'=>'Utilisateurs',  'icon'=>'ph-users',
                 'url'=>'pages/admin/users.php','active_keys'=>['users']],
                ['label'=>'Permissions',   'icon'=>'ph-lock-key',
                 'url'=>'pages/admin/permissions.php','active_keys'=>['permissions']],
                ['label'=>'Nomenclatures', 'icon'=>'ph-tag',
                 'url'=>'pages/admin/nomenclatures.php','active_keys'=>['nomenclatures']],
                ['label'=>'Référentiels',  'icon'=>'ph-sliders-horizontal',
                 'url'=>'pages/admin/referentiels_operations.php',
                 'active_keys'=>['referentiels_operations']],
                ['label'=>'Mails',         'icon'=>'ph-envelope-simple',
                 'url'=>'pages/admin/mails.php','active_keys'=>['mails_notifications'],
                 'perm'=>['users','can_update']],
                ['label'=>'Audit',         'icon'=>'ph-shield-check',
                 'url'=>'pages/admin/audit.php','active_keys'=>['audit']],
                ['label'=>'Délégations',   'icon'=>'ph-handshake',
                 'url'=>'pages/admin/delegations.php','active_keys'=>['delegations']],
                ['label'=>'Sites',         'icon'=>'ph-buildings',
                 'url'=>'pages/admin/sites.php','active_keys'=>['sites']],
                ['label'=>'Départements',  'icon'=>'ph-tree-structure',
                 'url'=>'pages/admin/departements.php','active_keys'=>['departements']],
                ['label'=>'Réglages',      'icon'=>'ph-gear-six',
                 'url'=>'pages/admin/reglages.php','active_keys'=>['reglages'],
                 'roles_only'=>['admin','superadmin']],
            ],
        ],
    ];
}

// ── Groupes accessibles selon le rôle (9 → 7 groupes, plus de doublons)
function get_groupes_pour_role(string $role_slug): array {
    // Recette Achats : un seul groupe de menus, quel que soit le rôle. Les
    // filtres par item de get_groupe_nav_items() continuent de s'appliquer,
    // donc chacun ne voit que les écrans Achats de son périmètre.
    if (defined('RECETTE_ACHATS') && RECETTE_ACHATS) return ['ACHATS'];

    $all = TOUS_LES_GROUPES;
    $map = [
        // Terrain production
        'coordinateur_site'          => ['DASHBOARD','OPERATIONS','BOBINES','STOCK'],
        // Stock & approvisionnement (accès commandes via OPERATIONS)
        'gestionnaire_stock'         => ['DASHBOARD','OPERATIONS','BOBINES','STOCK'],
        // Supervision opérationnelle
        'superviseur_operation'      => ['DASHBOARD','OPERATIONS','BOBINES','STOCK','RAPPORTS'],
        // IT maintenance
        'maintenance_info'           => ['DASHBOARD','INFORMATIQUE','STOCK'],
        'superviseur_it'             => ['DASHBOARD','INFORMATIQUE','STOCK'],
        'support_it'                 => ['DASHBOARD','INFORMATIQUE'],
        // Achat & approvisionnement (accès commandes via OPERATIONS)
        'superviseur_achat'          => ['DASHBOARD','OPERATIONS','STOCK','ACHATS'],
        // Production (ex-PRODUCTION → OPERATIONS)
        'controleur_production'      => ['DASHBOARD','OPERATIONS','BOBINES'],
        // Opérations
        'gestionnaire_operation'     => ['DASHBOARD','OPERATIONS'],
        // GSB (gestionnaire stock bobines)
        'gestionnaire_stock_bobines' => ['DASHBOARD','OPERATIONS','BOBINES','STOCK'],
        // Magasinier d'entrepôt et livreur : les commandes à préparer / à
        // livrer (écran Commandes, groupe OPERATIONS).
        'magasinier_entrepot'        => ['DASHBOARD','OPERATIONS'],
        'livreur'                    => ['DASHBOARD','OPERATIONS'],
        // Lecture seule : uniquement la vue PDG et les demandes à valider.
        // Les droits fins page par page (ex. resume_superviseur.php, qui
        // autorise explicitement 'lecteur') ne changent pas — seule la
        // page d'accueil et la navigation par groupes se resserrent.
        'lecteur'                    => ['DASHBOARD'],
        // RAF / DAF — validation administrative et financière
        'raf'                        => ['DASHBOARD','RAPPORTS'],
        'daf'                        => ['DASHBOARD','RAPPORTS'],
        // Directeur général — porte rapports.can_read/can_export en base
        // (audit permissions du 2026-08-27) mais n'avait aucun groupe pour
        // s'y rendre ; ajouté ici plutôt que laissé en accès fantôme.
        'directeur_general'          => ['DASHBOARD','RAPPORTS'],
        // Admin
        'admin'                      => $all,
        'superadmin'                 => $all,
    ];
    // Rôle absent de la carte (rôle créé depuis Administration → Permissions) :
    // tous les groupes sauf Administration, réservée à l'admin, et
    // Inventaire, ajouté selon son propre droit par get_groupes_utilisateur().
    // Les groupes sans aucun écran autorisé par la matrice disparaissent
    // ensuite d'eux-mêmes. Auparavant il ne voyait que le Dashboard, quels
    // que soient les droits accordés.
    $groupes = $map[$role_slug] ?? array_values(array_diff($all, ['ADMINISTRATION', 'INVENTAIRE']));
    // « Demandes internes » et « Achats » sont transversaux : visibles par
    // tous les rôles. Pour Achats, seuls « Mes FEB »/« Nouvelle FEB »
    // s'affichent réellement pour la plupart (filtrage par item dans
    // get_groupe_nav_items — les écrans de paramétrage restent réservés à
    // achats_param).
    if (!in_array('DEMANDES', $groupes, true)) $groupes[] = 'DEMANDES';
    if (!in_array('ACHATS', $groupes, true)) $groupes[] = 'ACHATS';
    // Les groupes suivent aussi la matrice des droits : un rôle obtient un
    // groupe absent de la carte ci-dessus (ex. Stock pour le RAF) dès qu'un
    // de ses écrans lui est ouvert dans Administration → Permissions. Seul
    // le droit en base compte (pas l'option Magasin ni le N+1, qui ont déjà
    // leur entrée Commandes dans Achats). Hors Administration (réservée à
    // l'admin), Inventaire (son propre droit, cf. get_groupes_utilisateur)
    // et le Lecteur, limité à la vue PDG : ses droits de lecture servent aux
    // liens de cette vue, pas à sa navigation.
    $u = current_user();
    if ($role_slug !== 'lecteur' && $u && ($u['role_slug'] ?? '') === $role_slug) {
        $def = _groupes_def();
        foreach (array_diff($all, $groupes, ['ADMINISTRATION', 'INVENTAIRE']) as $g) {
            foreach ($def[$g]['nav'] ?? [] as $item) {
                if (!empty($item['perm']) && empty($item['recette_only']) && can($item['perm'][0], $item['perm'][1])) {
                    $groupes[] = $g;
                    break;
                }
            }
        }
        // Ordre d'origine des groupes (accueil, menu).
        $groupes = array_values(array_intersect($all, $groupes));
    }
    return $groupes;
}

// ── Retourne les groupes accessibles pour l'utilisateur connecté (clé => def)
//    N'inclut un groupe que s'il reste au moins un item de nav visible pour
//    ce rôle une fois les permissions appliquées (get_groupe_nav_items) :
//    sinon la carte "Mes espaces" mène à un groupe entièrement vide, qui
//    retombe sur 'first_page' et finit en 403 (trouvé avec DEMANDES pour un
//    rôle dont can_read a été désactivé sur ce module, 2026-08-28).
function get_groupes_utilisateur(): array {
    $user = current_user();
    if (!$user) return [];
    $slugs = get_groupes_pour_role($user['role_slug'] ?? '');
    // Le groupe INVENTAIRE (sorti de BOBINES le 2026-08-28) a son propre
    // droit en base ('inventaire', can_read) plutôt qu'un rôle en dur dans
    // $map ci-dessus : modifiable depuis Admin → Permissions sans toucher
    // au code. Les filtres par item de get_groupe_nav_items() continuent
    // de s'appliquer en plus (ex. Écarts X reste gardé par ecarts_X).
    if (!in_array('INVENTAIRE', $slugs, true) && can('inventaire', 'can_read')) {
        $slugs[] = 'INVENTAIRE';
    }
    $def   = _groupes_def();
    $result = [];
    foreach ($slugs as $slug) {
        if (!isset($def[$slug])) continue;
        if (empty(get_groupe_nav_items($slug))) continue;
        $result[$slug] = $def[$slug];
    }
    return $result;
}

// ── Retourne la définition d'un groupe par sa clé
function get_groupe_def(string $slug): ?array {
    $def = _groupes_def();
    return $def[$slug] ?? null;
}

// ── N+1 du département Administration (user_departements.is_n1) : il
//    autorise l'enlèvement des commandes (cf. includes/commande_flux.php).
function nav_n1_administration(array $user): bool {
    static $memo = [];
    return $memo[(int)$user['id']] ??= db_colonne_existe('commandes', 'enlevement_autorise_at') && (bool) db_fetch_value(
        "SELECT COUNT(*) FROM user_departements ud JOIN departements d ON d.id = ud.departement_id
          WHERE ud.user_id = ? AND ud.is_n1 = 1 AND UPPER(d.code) = 'ADMINISTRATION' AND d.actif = 1",
        [(int)$user['id']]
    );
}

// ── Retourne les nav items d'un groupe, filtrés par permissions ET rôle
function get_groupe_nav_items(string $slug): array {
    $def  = get_groupe_def($slug);
    if (!$def) return [];
    $user = current_user();
    $role = $user['role_slug'] ?? '';
    $items = [];
    foreach ($def['nav'] as $item) {
        // Filtre permission DB — sauf pour un item marqué 'ou_n1' : un
        // supérieur hiérarchique (user_departements.is_n1) ouvre la page
        // même sans le droit du module (cf. ach_peut_ouvrir_visas(),
        // includes/achats.php — même règle, dupliquée ici pour ne pas
        // dépendre du chargement de ce fichier sur les pages non-Achats).
        if (!empty($item['perm'])) {
            [$module, $droit] = $item['perm'];
            $autorise = can($module, $droit);
            if (!$autorise && !empty($item['ou_n1']) && $user) {
                $autorise = (bool) db_fetch_value(
                    "SELECT COUNT(*) FROM user_departements WHERE user_id=? AND is_n1=1",
                    [(int)$user['id']]
                );
            }
            // Bypass rôle(s) — réplique une condition OR par rôle du gate réel
            // de la page (ex. pages/validation_stock_matin.php : $is_coord),
            // sans dépendre du droit DB du module.
            if (!$autorise && !empty($item['ou_role']) && in_array($role, (array)$item['ou_role'], true)) {
                $autorise = true;
            }
            // Bypass fonction (option Acheteur / Magasin de la matrice) —
            // réplique droit_fonction() du gate réel de la page.
            // Bypass N+1 de l'Administration — réplique cflux_peut_autoriser()
            // (includes/commande_flux.php) : il autorise l'enlèvement des
            // commandes sans porter le droit du module.
            if (!$autorise && !empty($item['ou_n1_administration']) && $user) {
                $autorise = nav_n1_administration($user);
            }
            if (!$autorise && !empty($item['ou_fonction']) && $user) {
                $autorise = droit_fonction($item['ou_fonction'], $user);
            }
            // Bypass sous-rôle support_it — réplique is_support_it_with() du
            // gate réel de la page (ex. validation_stock_matin.php : support_it
            // avec le sous-rôle 'gestionnaire_bobines').
            if (!$autorise && !empty($item['ou_support_it_sous_role']) && $role === 'support_it' && $user) {
                $autorise = is_support_it_with($item['ou_support_it_sous_role']);
            }
            if (!$autorise) continue;
        }
        if (!empty($item['si_exports'])) {
            $un_export = false;
            foreach (['equipements','affectations','consommables','interventions','audit','rapports'] as $m) {
                if (can($m, 'can_export')) { $un_export = true; break; }
            }
            if (!$un_export) continue;
        }
        // Item réservé à une fonction (option Acheteur / Magasin de la matrice).
        if (!empty($item['fonction']) && !($user && droit_fonction($item['fonction'], $user))) continue;
        // Item réservé à certains rôles (liste blanche), ex. Réglages.
        if (!empty($item['roles_only']) && !in_array($role, (array)$item['roles_only'], true)) continue;
        // Filtre rôles exclus (blacklist)
        if (!empty($item['roles_exclude']) && in_array($role, $item['roles_exclude'])) continue;
        // Tableau de bord sans aucun bloc pour ce rôle (ex. un rôle limité aux
        // demandes internes) : la page n'affichait que « Rien à afficher ».
        // L'item disparaît, et avec lui la carte Dashboard si le groupe se vide.
        if (!empty($item['si_blocs_dashboard']) && $user) {
            require_once __DIR__ . '/dashboard.php';
            if (!dash_page_a_des_blocs($user)) continue;
        }
        // Filtre rôles autorisés (whitelist) — si défini, seuls ces rôles voient l'item
        if (!empty($item['roles_include']) && !in_array($role, $item['roles_include'])) {
            // Bypass département IT — réplique di_user_can_traiter_it()
            // (includes/demandes.php) sans dépendre de son chargement sur les
            // pages hors Demandes, même principe que 'ou_n1' ci-dessus.
            $ou_dept_it = false;
            if (!empty($item['ou_departement_it']) && $user) {
                $dept_it = db_fetch_value("SELECT departement_id FROM di_roles WHERE code='it'");
                $ou_dept_it = $dept_it && (bool) db_fetch_value(
                    "SELECT COUNT(*) FROM user_departements WHERE user_id=? AND departement_id=?",
                    [(int)$user['id'], (int)$dept_it]
                );
            }
            if (!$ou_dept_it) continue;
        }
        // Item ajouté uniquement pour compenser un groupe masqué en mode
        // recette (cf. 'Commandes' dans ACHATS) — inutile et redondant en
        // production, où ce groupe reste accessible normalement.
        // Exception : l'option Magasin donne accès aux commandes internes ; si
        // le rôle n'a pas le groupe STOCK (dont l'entrée « Commandes » s'ouvre
        // au magasin), l'entrée apparaît dans Achats.
        if (!empty($item['recette_only']) && !(defined('RECETTE_ACHATS') && RECETTE_ACHATS)) {
            $hors_groupes = !in_array('STOCK', get_groupes_pour_role($role), true);
            if (!(!empty($item['ou_magasin_hors_groupes']) && $hors_groupes && $user
                  && (droit_fonction(FONCTION_MAGASIN, $user) || (!empty($item['ou_n1_administration']) && nav_n1_administration($user))))) continue;
        }
        $items[] = $item;
    }
    return $items;
}
