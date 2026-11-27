# Architecture et limites du lot

## Baseline conservee

AlmaLinux 9, 3 vCPU/~6 Gio, SELinux Enforcing, firewalld, SSH, Nginx, MariaDB
11.8 et Restic existants ne sont ni reinstallees ni retestees globalement.
adminmrhba/alimrhba, comptes OPS/API/deploiement, /srv/mrhba, release OPS active,
sessions/cles/auth/MFA/RBAC, 3A7 vendor et contrats restent inchanges.
Cette livraison ajoute uniquement infra/vps-extension-v2 et son CI cible.
Pas de changement aux trois arbres applicatifs du depot.

OPS/API : PROD_DEFAULT_STATE=FAIL_CLOSED, WORKER_DEFAULT_STATE=DISABLED,
REAL_PROVISIONING_ENABLED=NO, ORGANIZED_CREATE_ENABLED=NO,
CLASSIC_EXECUTOR=MISSING_LEGACY_RULES_DISABLED,
ORGANIZED_CREATE_IDENTITY_MODEL=UNRESOLVED_CONTRACT_MISMATCH.
Aucune installation de ces outils ne modifie ces valeurs ni leurs bindings.

## WordPress Live futur

- /srv/mrhba/apps/wordpress : future reference current, NON creee par le script.
- /srv/mrhba/releases/wordpress/RELEASE : import complet futur cPanel ; code
  root/deploy, lecture pour mrhba-wp, jamais inscriptible par PHP en routine.
- /srv/mrhba/shared/wordpress/uploads et cache : ecriture WP, aucun PHP execute
  via HTTP. Sessions et temporaires prives hors docroot.
- /etc/mrhba/wordpress : root:mrhba-wp 0750, futur config root:mrhba-wp 0640.
  Ne jamais placer secrets/dumps dans une release publique. Les includes du
  plugin Tours devront etre externalises dans le chantier de migration si leur
  configuration actuelle est inline ; aucun patch applicatif ici.
- /srv/mrhba/shared/logs/wordpress : logs Nginx root:nginx, sans query/cookie/
  Authorization/body. log-format.conf doit etre inclus dans le contexte http
  avant les candidats vhost. Le log PHP writable est dans un repertoire root
  non remplacable par le worker ; les secrets ne doivent pas apparaitre dans
  les exceptions applicatives. Retention via politique existante adaptee.
- FPM : processus autonome/socket et compte nologin dedies, pas un nouveau
  pool dans le service OPS valide. Version choisie et compatibilite exacte du
  core/Woo/Divi/plugins a confirmer sur copie isolee AVANT migration Live.
- DB mrhba_wp_live et mrhba_tours_live separees. Un meme processus WP peut
  legitiment acceder aux deux via deux credentials : separation des schemas
  n'est PAS une isolation absolue contre une compromission de ce processus.

## OPS / API / Tours

Conserver les comptes/DB existants. Aucun nouveau droit sur WordPress pour
OPS/API ; facts via API authentifiee, jamais wp-load.php/SQL WP generique.
Le nouveau compte mrhba_tours est runtime WP/booking DML sur sa seule DB.
Le futur compte lecteur source API doit rester SELECT-only sur Tours et ne
sera branche qu'avec le lot de binding prod lecture explicite ; le compte
runtime du provider API ne recoit aucun privilege croise dans ce lot.
Les DDL/migrations metier restent des operations distinctes, pas de migration
3A ou de regeneration de saisons par ces scripts.

## CRM multi-organisation reserve, non developpe

Compte mrhba-crm nologin, DB mrhba_crm, releases/crm, apps/crm et shared/crm
prives reserves. Aucun vhost public, processus CRM, worker ou identite ne sont
crees. Aucun code applicatif CRM, schema metier, migration ou dependance nouvelle.

Contrat futur obligatoire :

1. Organisations MRHBAZHNI, ZHNI EVENTS, LACOMPTA identifiees par identites
   immuables cote serveur. Un header/parametre client ne suffit pas a fixer le
   tenant. Authentifier puis verifier l'appartenance et le contexte actif.
2. RBAC par organisation et fonction, deny-by-default, MFA pour roles sensibles,
   aucune equivalence implicite d'un role OPS vers un role CRM. Protection CSRF
   pour sessions web, sessions/cookies distincts WP/OPS/CRM.
3. Base dediee CRM avec cle organisation sur toute donnee tenant, contraintes
   composites et filtres repository imposes. MariaDB n'apporte pas ici de RLS
   applicative automatique. Les tests d'isolation sur toutes lectures/ecritures,
   exports, recherches, caches et jobs sont un gate AVANT developpement public.
   Pour donnees LACOMPTA sensibles : revue d'une isolation DB/cle par organisation
   avant choix definitif ; ne pas promettre l'etancheite du simple champ tenant_id.
4. Fichiers prives sous organizations/ID, pas d'URL publique statique. Download
   autorise par contexte tenant, quotas, antivirus/type/taille selon besoin.
5. Journal securite immutable avec acteur/organisation/action/cible/operationId,
   acces auditeur restreint, aucun secret/code MFA dans logs. Retention a definir
   par politique metier, pas de duree inventee par infrastructure.
6. API/scopes propres a chaque integration. Webhooks signes, timestamps/nonce,
   anti-replay, dedupe et idempotence ; aucune route SQL generique. Limites de
   debit et provenance explicite. Sorties SMTP/API vers un relais externe,
   credentials par environnement/integration hors Git, pas de serveur mail local
   ni ouverture de ports entrants SMTP dans ce lot.
7. Backup chiffre, restauration globale ET test de restauration d'une organisation
   sans exposition des autres, revocation/rotation et export/suppression sous
   controle humain. Un snapshot commun ne prouve pas une restauration par tenant.

## Capacite / dependances

Pas d'Ansible, Kubernetes, Redis additionnel, agent de monitoring ni nouveau MTA.
Python3 stdlib est l'outil local de preparation (syntaxe compatible 3.9 AlmaLinux).
Les conteneurs servent uniquement a la recette locale, pas a un deploiement VPS.

Budget provisoire : WordPress 3x256 Mio + opcache/master sous plafond 1100 Mio ;
CRM zero worker tant que non developpe ; conserver limites OPS/API/MariaDB et
verifier le pic cumule mesure avec >=1.5 Gio reserves OS/fichiers/maintenance.
Une reserve MemAvailable>=1200 Mio est un seuil de preparation, PAS une
autorisation de demarrer toutes les futures charges ensemble. Mesurer RSS/PSS,
latence et pics apres activation manuelle autorisee ; reduire la concurrence
plutot que compter sur le swap. Aucun tuning MariaDB global dans ce lot.

Disque : minimum de garde 20 Gio libres, a augmenter selon les volumes reels.
Budget requis = fichiers source + import complet + ancienne release + dump
complet + restauration scratch + reserve + swap eventuel. Des fichiers de
dump prives conserves consomment de l'espace ; le health doit etre planifie.
Un besoin depassant RAM/disque reel est un blocage materiel, pas un PASS local.

## Staging

Aucun WordPress Staging ne sera installe sur le VPS. Le script inventory-staging.sh
ne liste que les noms de chemins/unit files candidats. Aucun nom reel de ressource
staging VPS n'est encore prouve par ce mandat. L'operateur complete l'inventaire,
prouve les references/sockets/timers/DB, sauvegarde et teste la restauration.
Puis retrait manuel sous liste exacte approuvee, sans wildcard ni suppression
recursive aveugle ; mise en quarantaine privee d'abord si appropriee. Aucun
script de suppression n'est livre. Le staging cPanel et le Live cPanel sont intacts.
