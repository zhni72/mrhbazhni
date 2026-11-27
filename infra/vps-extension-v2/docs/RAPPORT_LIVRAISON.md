# Rapport consolide - preparation VPS-INFRA-EXTENSION-V2

Date : 2026-11-27. Source de verite : zhni72/mrhbazhni.
Baseline lue : 9fe30bcabedff9a43342071ec2ba62e8d7ff60de.
Livraison sur branche dediee, sans modification de main ni deploiement.

## Composants conserves

Aucun fichier OPS, API, WordPress/Tours, auth/MFA/RBAC ou migration historique
n'est modifie. Aucun vendor/lockfile/package 3A7 n'est reconstruit. Aucune
connexion VPS, cPanel Live/Staging, DB distante ou changement DNS n'est realise.
Les composants deja PASS inchanges ne sont pas reaudites/retestes.

## Ajouts livres en un lot

1. Preparation idempotente et create-only des comptes/chemins WP Live et CRM.
2. Trois schemas MariaDB et comptes runtime locaux sans droits croises/DDL ;
   jamais d'ALTER/reset d'un principal existant ni DROP compensatoire.
3. Onze templates inactifs Nginx/FPM/systemd : pool WP isole, candidats
   loopback/HTTPS futur, guard legacy/uploads/secrets, log sans query/body,
   sauvegarde/alerte candidates. Aucun start/enable/reload automatique.
4. Labels SELinux nouveaux chemins seulement, Enforcing conserve ; swap
   2 Gio facultatif prepare sans activation/persistance.
5. Backup coherent InnoDB en une commande pour cinq schemas, sortie en streaming
   a memoire et disque bornes, refus de dump incomplet puis snapshot Restic.
   Aucune modification retention/prune/unlock ou repository existant.
6. Health/alertes a integrer au transport/scheduler existants ; OnFailure
   candidat couvre les arrets hors Python. Restore vers cible privee neuve,
   aucun import dans une DB active.
7. Architecture CRM multi-organisation reservee, sans app ni schema metier ;
   procedure d'import/bascule Live future et plan de retrait staging VPS apres
   identification/sauvegarde/restauration, sans script de suppression.
8. Procedure unique manuelle, rollback, checklist finale VPS et references
   officielles NIST/OWASP/IETF/AlmaLinux/SELinux/Nginx/PHP/MariaDB/WP/Symfony/Restic.

## Qualification ciblee locale

Resultat final, runtimes digest-pinned et preuves : QUALIFICATION_LOCAL.json.
Recette : 26 tests unitaires, 12 assertions SQL reelles MariaDB 11.8, syntaxe
Nginx + sept controles HTTP, syntaxe du pool PHP-FPM 8.3 et scripts shell,
scan secrets et absence de mutation des sources pendant la QA.
Les premiers passages ont corrige un mock de lecture de configuration et deux
problemes de harness Windows/bootstrap DB : chemins POSIX et readiness par
SELECT authentifie TCP au lieu de ping. Aucun de ces essais n'a accede au VPS.
La revue a aussi borne la lecture du footer du dump a 2 Kio, sans charger tout
le dump en memoire, et ajoute l'alerte systemd d'echec.

Le test SQL injecte uniquement les ports credential/transport Docker dans
db_prepare ; il execute ses vrais CREATE/GRANT/queries de verification sur
un serveur ephemere. Ce n'est pas un test d'integration sur les DB du VPS.
Les routines Restic/backup sont testees avec ports simules : ni repository
existant ni restaurabilite des vraies donnees ne sont revendiques PASS.
SELinux effectif, systemd, ACME, ressources et compatibilite WP exacte restent
des controles manuels sur les NOUVEAUX elements lors de la recette finale.

## Prerequis d'application restant a renseigner

Ce ne sont pas des validations micro-lot mais les donnees d'entree du lot
manuel : binaire/version WP FPM, socket API si necessaire, noms des DB OPS/API,
option files locaux et secrets externes, adapter du repository/alertes existants,
horaire compatible et sauvegarde restauree, volumes reels/RAM disponible,
inventaire staging VPS exact et disposition des certificats avant bascule.
Une sauvegarde prealable indisponible, un manque de capacite ou une violation
d'isolation devient STOP. L'incident Restic historique n'est pas reaudite ici.

## Verdict de livraison, pas de cloture infrastructure

```text
LOCAL_DELIVERY=PREPARED
TARGETED_LOCAL_RECIPE=SEE_QUALIFICATION_LOCAL_JSON
APPLICATION_FILES_CHANGED=0
VPS_ACCESSED=NO
REMOTE_DATABASE_ACCESSED=NO
PRODUCTION_CHANGED=NO
SERVICES_ACTIVATED=0
REAL_PROVISIONING_ENABLED=NO
ORGANIZED_CREATE_ENABLED=NO
WORKER_DEFAULT_STATE=DISABLED
CRM_APPLICATION_DEPLOYED=NO
WORDPRESS_STAGING_DEPLOYED=NO
LIVE_MIGRATION_PERFORMED=NO
VPS_INFRA_EXTENSION_V2=NOT_EXECUTED
READY_TO_AUTHORIZE_LIVE_MIGRATION=NO
```

Le PASS VPS-INFRA-EXTENSION-V2 exige l'application manuelle et les preuves de
RECETTE_ET_RAPPORT.md, notamment isolation et restaurabilite reelles. Aucun
PASS anticipe ni autorisation implicite de migration Live ou provisioning.
