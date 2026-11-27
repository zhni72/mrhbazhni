# Procedure unique - application manuelle VPS-INFRA-EXTENSION-V2

STATUT : PREPARATION LOCALE. Ce document n'est ni une preuve de deploiement,
ni une autorisation de migration Live. Aucune commande distante n'a ete executee.
Lot unique : les actions ci-dessous composent une seule intervention approuvee,
pas une serie de micro-lots a soumettre individuellement.

## A. Preparation de la fenetre

Conserver la reference GitHub de cette livraison et verifier son SHA256SUMS.
Lire les valeurs declarees du mandat, ne pas reauditer infra/auth/MFA/RBAC.
Relever seulement les parametres manquants necessaires aux nouvelles ressources :
chemin/version du binaire FPM WP, socket API si un vhost manque, noms des deux
DB OPS/API, fichier credentials Restic existant, helper d'alertes et horaire deja
utilise. Ne jamais afficher le contenu des secrets. Aucun dnf update/reinstall
global. Si python3/outil de policy/binaire PHP choisi manque, l'operateur valide
le paquet cible dans les repos deja approuves ; ne pas changer les streams PHP
OPS ni ajouter un repo tiers implicitement.

Gates sensibles : sauvegarde prealable effectivement disponible et restaurable,
budget disque pour import complet + dumps + restauration + rollback, reserve RAM.
Si l'incident Restic existant empeche cette sauvegarde, STOP : il devient un
bloquant de securite reel, sans rouvrir l'audit general de la sauvegarde.

## B. Installer les outils inactifs

Dans la copie locale VPS verifiee, l'operateur execute :

```bash
sudo bash infra/vps-extension-v2/bin/install-tooling.sh --apply --authorize-install-tooling
```

Cette action ne cree ni service actif, ni DB, ni vhost actif. Les fichiers differents
existants font refuser l'installation ; pas d'ecrasement automatique.
Tout appel sans --apply/autorisation est une simulation sans lecture de secrets.

Creer hors Git `/etc/mrhba/infra-extension-v2/config.json` root:root 0600 a partir
de config.example.json, en resolvant TOUS les placeholders. Ne pas mettre de
valeur secrete dans ce JSON (uniquement chemins/noms). Les secrets sont dans
des fichiers root 0600 sous un repertoire prive root, hors du depot :

- /etc/mrhba/secrets/infra-db-admin.cnf : [client], user, host explicite local,
  protocol=tcp + host=127.0.0.1 + port=3306 OU protocol=socket + host=localhost
  + chemin socket local ; password externe si necessaire. Aucun init-command,
  include ou chargement de plugin arbitraire accepte.
- mrhba_wp.password, mrhba_tours.password, mrhba_crm.password : secrets distincts,
  generes hors depot (32..128 caracteres A-Z/a-z/0-9/_/-). Aucun secret par argv.
- infra-db-backup.cnf : identite backup dediee, lecture sur les cinq schemas,
  SHOW VIEW/TRIGGER/EVENT et acces metadata necessaire aux routines selon la
  version installee. Pas de grant global ALL ni droits d'ecriture applicative.
- infra-restic.env : ADAPTER prive vers repository/cles existants, pas un nouveau
  repository ni une nouvelle retention. RESTIC_PASSWORD_FILE requis ; le cache
  doit etre /tmp ou sous /srv/mrhba/shared/infra-extension-v2 pour le sandbox
  du service. Ne pas modifier le fichier historique pour le rendre compatible.
- helper d'alertes existant : root non modifiable par les comptes applicatifs.
  Si son interface differe, preparer un adaptateur local root qui accepte un
  code d'evenement unique ; ne pas changer le transport SMTP existant.

Toutes les operations suivantes sont MANUELLES. Prefixe de commande commun :
`sudo python3 /usr/local/lib/mrhba/infra-extension-v2/lib/extension.py`.

```bash
sudo python3 /usr/local/lib/mrhba/infra-extension-v2/lib/extension.py prepare-host --config /etc/mrhba/infra-extension-v2/config.json --apply --authorize prepare-host
sudo python3 /usr/local/lib/mrhba/infra-extension-v2/lib/extension.py prepare-databases --config /etc/mrhba/infra-extension-v2/config.json --apply --authorize prepare-databases
sudo python3 /usr/local/lib/mrhba/infra-extension-v2/lib/extension.py render --config /etc/mrhba/infra-extension-v2/config.json --output /etc/mrhba/infra-extension-v2/candidates --apply --authorize render
sudo bash /usr/local/lib/mrhba/infra-extension-v2/bin/selinux.sh --apply --authorize-new-path-labels
```

Le binaire WP doit deja correspondre a la version configuree. Les comptes
mrhba-wp/mrhba-crm sont nologin, sans groupe supplementaire ni sudo. Aucun
chown recursif des applications existantes. Le CRM reste une reservation vide.

Les trois nouvelles DB : mrhba_wp_live, mrhba_tours_live, mrhba_crm. Leurs
comptes n'ont que SELECT/INSERT/UPDATE/DELETE sur LEUR schema, jamais *.*,
GRANT OPTION, DDL, role, proxy ou privilege croise. Les utilisateurs existants
ne sont ni reinitialises ni elargis. Une ressource existante non attribuable
ou une execution partielle incoherente exige une revue ; pas de suppression
compensatoire. Les futurs upgrades WP/plugins utilisent un compte migration
temporaire approuve, pas une elevation permanente du compte runtime.

## C. Candidats de configuration, sans activation automatique

Les fichiers rendus sont sous candidates/, jamais dans nginx/conf.d ni
systemd/system. Les noms PHP/NGINX doivent etre installes a plat sous
`/etc/mrhba/infra-extension-v2/active/` seulement apres revue operateur.
Les fichiers systemd n'ont aucun effet avant installation et enable/start
MANUELS explicitement autorises. Ne pas utiliser les configs en doublon avec
un vhost/pool existant. Sauvegarder avec hashes chaque cible avant installation.
Charger log-format.conf dans le contexte http AVANT les vhosts WordPress.
Installer l'unite d'alerte candidate avec son helper existant teste avant les
nouveaux services : OnFailure couvre aussi un timeout/OOM hors du processus
Python. Aucun de ces units ne doit etre active par simple copie du depot.

- WordPress : nouveau FPM autonome mrhba-wordpress-fpm, sans modifier OPS/API.
  Valider le binaire avec `--test --fpm-config .../active/wordpress-fpm.conf`.
  Le plafond initial est 3 workers x 256M ; service MemoryHigh=900M,
  MemoryMax=1100M. Profil provisoire, pas une preuve de tenue en charge.
- Vhost WordPress loopback : 127.0.0.1:8082 seulement, pas de nouvelle ouverture
  firewall. Pas de FastCGI cache : Woo panier/checkout/compte/session restent
  dynamiques. Les acces HTTP legacy /city-tours-booking sont bloques, sans
  empecher les includes PHP internes. Aucun cache global n'est ajoute.
- HTTPS WordPress : fichier FUTUR, a ne pas charger pendant ce lot tant que
  la racine Live n'a pas ete importee dans un chantier de migration distinct.
  Certificat valide pour apex+www, chaine complete, cle privee hors Git et
  renewal avec le client ACME deja approuve. DNS-01 si requis avant bascule,
  sous autorisation DNS specifique ; aucune commande DNS fournie/executee.
- API : candidat loopback uniquement si vhost absent ; son HTTP est refuse
  par la politique HTTPS API. Il ne constitue pas une API connectee publique.
  Si une config API fonctionne deja, la conserver. Pour le vhost public API
  manquant, reprendre le modele HTTPS deja qualifie avec root .../api/current/public,
  son certificat et son socket existants ; nouvelle activation soumise au lot
  applicatif, pas a un contournement de HTTPS dans le code.
- OPS/API 3A7 : conserver releases/chemins/.env/cles/sessions actuels. Les bindings
  HTTP prod sont geles disabled ; une ENV seule ne les active pas. Aucun worker
  provisioning, hook WP facts, bridge reel, CREATE ou regle Classic n'est active.

Tester nginx -t et systemd-analyze verify sur les seules nouvelles configs avant
reload/activation manuels approuves. Observer seulement les nouveaux chemins en
cas d'AVC. Ne jamais utiliser setenforce 0, audit2allow automatique ou un
httpd_can_network_connect global pour masquer une erreur. Le boolean DB valide
reste conserve. Aucun changement SSH/firewalld ni acces DB public.

## D. Swap de secours, facultatif

Si le budget mesure le justifie, prepare-swap --apply --authorize prepare-swap
cree un fichier 2 Gio prive et initialise uniquement son header. Un fichier
preexistant different fait STOP. Aucun swapon/swapoff, fstab ou sysctl automatique.
L'activation et la persistance sont une operation manuelle sensible apres
verification du filesystem, du budget disque et des swaps existants. Le swap
n'est ni un remplacement RAM ni un moyen d'augmenter les workers.

## E. Etendre sauvegarde et supervision

Coordonner UN horaire avec les backups existants. Ne pas modifier retention,
prune, verrouillage, repository, cles, alertes ou timer existants. Ne jamais
forcer restic unlock. Le timer candidat ne doit pas etre active parallelement
sans rapprochement des horaires ; preferer le hook du job deja present.

La commande backup explicite fait un dump unique InnoDB des 5 schemas via
--single-transaction/--routines/--events/--triggers/--hex-blob, puis un snapshot
Restic des dumps COMPLETS et fichiers. Pas de copie /var/lib/mysql a chaud.
DDL/updates applicatifs interdits pendant la prise de snapshot DB. Les fichiers
et medias restent online : aucune atomicite globale media+DB n'est pretendue.
Pour le point de bascule final, maintenance/quiescence dans le prochain chantier.

Dump incomplet ou backup exit !=0 : pas d'annonce de succes, alerte d'echec.
La copie locale privee des dumps reste conservee, sans nettoyage automatique ;
surveiller son espace et definir sa suppression manuelle apres restauration
verifiee. Les secrets ne sont sauvegardes qu'a l'interieur du Restic chiffre ;
garder la cle d'acces au repository en escrow independant hors VPS.

health verifie reserve disque, Enforcing et snapshot de CET hote/tag age <=30h,
puis appelle l'alerte existante. Brancher sur le scheduler existant seulement
apres validation. Le quota du dump preserve la reserve disque configuree.

Restauration : operation restore avec snapshot SHA64 explicite (pas latest),
--output /srv/mrhba/shared/restore-tests/infra-v2-IDENTIFIANT, parent root0700
prealablement cree, cible inexistante. restic restore --verify. Aucun import
dans la DB active. Voir RESTAURATION_ROLLBACK.md pour le drill SQL isole.

## F. Recette finale CONSOLIDEE / cloture

Executer la checklist RECETTE_ET_RAPPORT.md UNE fois sur les nouveaux elements.
Ne pas rejouer les matrices fermees infra/auth/MFA/RBAC/3A. Si une regression
reelle apparait sur un invariant modifie, cibler cette seule regression.
Le statut VPS-INFRA-EXTENSION-V2 ne peut devenir PASS qu'apres application
manuelle, comptes/DB isoles, sauvegarde ET restauration prouvees, controles
nouveaux services et absence de regression critique. Avant cela : PREPARED_ONLY.
Cette cloture autorisera la migration Live comme chantier suivant, pas dans ce lot.
