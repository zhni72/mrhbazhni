# VPS-INFRA-EXTENSION-V2 - MRHBAZHNI

Livraison consolidee de PREPARATION LOCALE. Deploiement exclusivement manuel.
Le VPS, cPanel Live/Staging et les DB distantes ne sont pas accedes par l'agent.
Les trois arbres applicatifs et les packages 3A7 restent hors modification.

## Contenu

- `lib/extension.py` : plan sans mutation par defaut, preparation ciblage hote,
  comptes/chemins, trois DB isolees, rendu inactif et swap prepare non active.
- `lib/backup.py` : dump complet controle, snapshot Restic additif, health et
  restore prive sans import dans une DB active ; aucune retention/prune modifiee.
- `templates/` : candidats Nginx/FPM/systemd, sans secret ni activation.
- `bin/` : installation create-only, nouveaux labels SELinux, inventaire staging.
- `tests/` : recette locale ciblee de ce seul nouveau code et des templates.
- [Architecture](docs/ARCHITECTURE.md), [procedure unique](docs/APPLICATION_MANUELLE.md),
  [restauration/rollback](docs/RESTAURATION_ROLLBACK.md),
  [recette finale VPS](docs/RECETTE_ET_RAPPORT.md).

## Simulation

```bash
python3 -B infra/vps-extension-v2/lib/extension.py prepare-host
python3 -B infra/vps-extension-v2/lib/extension.py prepare-databases
bash infra/vps-extension-v2/bin/install-tooling.sh
bash infra/vps-extension-v2/bin/selinux.sh
```

Aucun fichier secret requis pour une simulation. Pour appliquer : racine root,
hote exact, configuration root0600, --apply et --authorize operation identique.
Aucun transport SSH/SCP, DNS, service start, migration applicative ou suppression
staging n'est code dans ces outils. Un fichier existant different fait refuser,
pas ecraser ; la reprise apres une creation partielle peut exiger une revue.

## Sources officielles et controles relies

References consultees le 2026-11-27. C'est une correspondance de conception,
pas une certification de conformite ni un audit legal.

| Source | Application au lot |
| --- | --- |
| [NIST SP 800-34r1](https://csrc.nist.gov/pubs/sp/800/34/r1/upd1/final) | plan changement/retour et preuve de restauration avant cloture |
| [OWASP Multi Tenant Security](https://cheatsheetseries.owasp.org/cheatsheets/Multi_Tenant_Security_Cheat_Sheet.html) | contrat CRM tenant/contexte/acces/fichiers/jobs/isolation |
| [RHEL9 SELinux](https://docs.redhat.com/en/documentation/red_hat_enterprise_linux/9/html/using_selinux/configuring-selinux-for-applications-and-services-with-non-standard-configurations_using-selinux) | fcontext persistants et restorecon cibles, Enforcing conserve |
| [AlmaLinux documentation](https://wiki.almalinux.org/) | baseline AlmaLinux conservee ; aucun changement de distribution |
| [NGINX FastCGI](https://nginx.org/en/docs/http/ngx_http_fastcgi_module.html) / [HTTPS](https://nginx.org/en/docs/http/configuring_https_servers.html) | parametres/script reel, socket distinct, certificat/cle hors Git |
| [PHP-FPM](https://www.php.net/manual/en/install.fpm.configuration.php) | pool et limites dedies, environnement nettoye |
| [MariaDB mariadb-dump](https://mariadb.com/docs/server/clients-and-utilities/backup-restore-and-import-clients/mariadb-dump) | snapshot InnoDB, routines/events/triggers explicites, pas de DDL concurrent |
| [WordPress requirements](https://wordpress.org/about/requirements/) | choix PHP >=8.3 et compatibilite des plugins a confirmer avant import |
| [Symfony deployment](https://symfony.com/doc/7.4/deployment.html) | releases/vendor/secrets et document root public separes, packages existants conserves |
| [Restic backup](https://restic.readthedocs.io/en/stable/040_backup.html) / [restore](https://restic.readthedocs.io/en/stable/050_restore.html) | ne pas accepter une entree tronquee ; restore cible privee + verification |
| [IETF DNS RFC1034](https://www.rfc-editor.org/info/rfc1034/) / [TLS references](https://www.rfc-editor.org/info/rfc8446/) | bascule DNS web separee, pas de modification MX/DNSSEC/NS ; TLS fort via politique Nginx validee |

## Statut

LOCAL_PREPARATION : voir docs/QUALIFICATION_LOCAL.json.
VPS-INFRA-EXTENSION-V2 : **NOT EXECUTED**, pas PASS avant application manuelle
et recette restauree. La migration WordPress Live reste un chantier suivant.
