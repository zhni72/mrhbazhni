# Restauration, retour arriere et frontiere migration Live

## Preuve de restauration avant PASS infrastructure

1. Capturer le snapshot ID SHA64, hote, tag, heure, taille et les schemas inclus.
   Verifier le retour backup=0 et son alerte ; aucun dump .partial ne doit etre
   utilise. Un restic check existant reussi n'est pas une preuve d'import DB.
2. Restic restore --verify dans une NOUVELLE cible privee root0700 sous
   /srv/mrhba/shared/restore-tests/infra-v2-ID. Jamais dans apps/current ni un
   repertoire live. Pas de latest implicite ni ecrasement.
3. Importer le dump dans une instance MariaDB 11.8 SCRATCH isolee, pas la DB du
   VPS actif. Le dump contient USE/noms de schemas : un simple argument DB cible
   ne le remappe PAS. Ne pas remplacer les noms par sed global. Tester les memes
   noms dans une instance vide sans reseau applicatif ni scheduler d'events actif.
4. Verifier schemas/tables/triggers/vues/routines/events, comptes exclus du dump
   applicatif, encodage, rows/counts/checksums pertinents et FK/indexes. Verifier
   les relations commandes HPOS/meta/reservations/guides/notifications, references
   produits/media et liens Tours ; pas d'email, paiement ou webhook sortant.
5. Medias : controle de hashes/quantites et chargement depuis restauration
   scratch sans publication, sans acces client et sans secrets realises en QA.
6. Mesurer RTO et comparer le dernier point restaure a l'objectif RPO approuve.
   Le seuil de fraicheur health=30h est un seuil d'alerte technique, pas une
   garantie RPO commerciale. Les commandes Woo live peuvent exiger un RPO plus
   court ou un mecanisme additionnel a definir avant bascule.
7. Conserver la preuve signee/horodatee et l'identite de l'operateur. Aucun
   nettoyage automatique des dumps, snapshots, scratch ou credentials dans ce lot.

## Rollback infrastructure

- Ne pas desactiver SELinux/firewalld/SSH, ne pas toucher aux sessions/cles OPS.
- Arreter uniquement les NOUVEAUX units/timers qui ont effectivement ete actives
  sous autorisation et en conserver l'etat avant/apres. Ne jamais stopper un
  backup existant ni forcer un unlock Restic.
- Nginx/FPM : restaurer seulement les fichiers cibles sauvegardes, tester la
  syntaxe puis reload manuel approuve. Ne pas remplacer globalement conf.d ou
  php-fpm.d, ni toucher aux configs OPS/API encore fonctionnelles.
- Code applicatif : conserver les releases/symlinks precedents. Le lot n'en
  cree ni n'en rebascule aucun. Les outils inactifs peuvent rester installes.
- DB/users : pas de DROP compensatoire, pas d'ALTER/reset de mot de passe existant.
  Laisser les schemas vides inutilises si le lot s'arrete. Une revocation de
  droits ou suppression est une operation manuelle distincte apres attribution
  prouvee et sauvegarde ; jamais une routine automatique.
- SELinux : retirer seulement une regle NOUVELLE clairement attribuee au lot,
  apres sauvegarde de la liste -C et absence de dependance, puis restorecon cible.
  Ne pas purger l'ensemble des custom rules. Les booleans historiques restent.
- Swap : ne pas swapoff en charge pour nettoyer. Desactivation/suppression
  eventuelles uniquement apres verification memoire et autorisation distincte.

## Migration Live : chantier SUIVANT, pas ce deploiement infrastructure

Preparation sans modification du Live/cPanel : inventaire de version PHP,
fichiers complets hors Git (core, themes, plugins, uploads, configs), deux dumps
complets WP et Tours, routines/triggers/events et leurs engines, tailles/hashes.
Conserver tous IDs Woo/produits/users/media/tours et references croisees. Pas
de sanitisation d'une DB Live ni de changement d'ID pendant la migration.

Tester l'import sur cible isolee en bloquant email/cron/jobs/webhooks sortants.
Ne pas connecter cette copie aux credentials PayPal/Woo live. Une substitution
d'URL serialisee eventuelle doit utiliser un outil compatible WordPress, jamais
un sed SQL. Externaliser les deux credentials et garder le charset/prefixes.
Transcrire les protections .htaccess en Nginx : ces fichiers ne sont pas executes
par Nginx, dont notamment le blocage du moteur legacy et l'execution PHP uploads.

La bascule finale exige une fenetre avec ecritures Woo/Tours gelees sur l'ancien
site, dernier dump coherent + delta medias + validation, nouvelle copie unique
inscriptible, certificat valide avant trafic, tests hosts/resolve sans modifier
la delegation. Modifier uniquement A/AAAA web approuves ; traiter un AAAA ancien
explicitement pour eviter le trafic scinde. Baisser TTL a l'avance selon
autorisation, conserver MX/SPF/DKIM/DMARC, DNSSEC et NS intacts.

Apres des ecritures sur la nouvelle cible, une simple restauration DNS vers
l'ancienne DB peut perdre des commandes : stopper les ecritures et reconcilier
les donnees avant toute inversion. Ne jamais permettre deux copies live
inscriptibles simultanement. Les checks PayPal/webhooks et mails finaux seront
un lot applicatif controle, pas un paiement de recette infrastructure.
