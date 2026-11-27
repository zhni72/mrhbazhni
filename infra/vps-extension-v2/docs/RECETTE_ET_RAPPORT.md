# Recette finale consolidee - operateur VPS

Etat initial : EXECUTION NOT STARTED. Aucun champ ci-dessous ne vaut PASS
parce que la preparation locale passe. Completer ce document en une recette
sur les nouveaux elements seulement, sans retest historique global.

| Controle nouveau/modifie | Preuve attendue | Etat VPS |
| --- | --- | --- |
| Reference livraison | commit branche + SHA256SUMS verifie | PENDING |
| Comptes WP/CRM | nologin, groupes dedies, pas sudo, droits filesystem attendus | PENDING |
| Isolation DB | trois schemas/comptes, privileges runtime minimaux, essais negatifs inter-schemas, identite backup lecture | PENDING |
| FPM WP | binaire/version choisis, modules mysqli/pdo_mysql/curl/mbstring/intl/zip/GD ou Imagick/openssl/xml selon besoins, syntaxe et demarrage autorise | PENDING |
| Nginx candidats | nginx -t, TLS valide quand active, pas de secret/backup/legacy accessible, aucun PHP execute uploads | PENDING |
| SELinux nouveau perimetre | Enforcing, labels nouveaux chemins et socket, aucun AVC nouveau non traite | PENDING |
| Capacite | pic mesure cumule, limites WP, marge RAM/disque, swap si autorise | PENDING |
| CRM | racines privees et DB reservees seulement, aucune app/service expose | PENDING |
| OPS/API | hashes/releases/configs existants conserves ; pas de binding/worker/provisioning active | PENDING |
| Backup | dump complet unique, pas de DDL pendant snapshot, Restic exit0 + snapshot hote/tag, alerte succes/echec verifiee | PENDING |
| Restauration | restore verify + import instance isolee + checks relations/donnees/media + RPO/RTO mesures | PENDING |
| Supervision | fraicheur snapshot, disque, erreur dump et erreur repository entrainent une alerte existante | PENDING |
| Staging VPS | inventaire exact, sauvegarde restauree et references verifiees avant retrait manuel | PENDING |
| Absence de regression critique | logs/etat des composants reellement impactes, pas de matrices historiques | PENDING |

```text
VPS_INFRA_EXTENSION_V2=NOT_EXECUTED
LOCAL_PREPARATION=SEE_QUALIFICATION_LOCAL_JSON
MANUAL_APPLICATION=NO
DATABASE_ISOLATION_VPS=PENDING
BACKUP_RESTORABILITY_VPS=PENDING
LIVE_MIGRATION_PERFORMED=NO
REAL_PROVISIONING_ENABLED=NO
ORGANIZED_CREATE_ENABLED=NO
WORKER_DEFAULT_STATE=DISABLED
READY_TO_AUTHORIZE_LIVE_MIGRATION=NO
```

Passage VPS-INFRA-EXTENSION-V2=PASS uniquement apres toutes preuves pertinentes
et rapport consolide signe. Une limite materielle, risque de perte ou violation
securite impose STOP ; les autres gates sont traites dans la procedure unique.
