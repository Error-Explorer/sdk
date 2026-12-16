# Protocole d'envoi, version 1

> **Statut** : validé le 2026-12-14 (phase 0.4). Tous les choix sont acquis, y compris ceux marqués *(décidé le 2026-12-14)* dans le brouillon, devenus *(décidé le 2026-12-14)*. Restent les questions ouvertes du §11, à trancher en bêta.
> **Public** : développeurs des SDK (PHP, extension WordPress, Symfony, Laravel, navigateur) et de `ingest.`.
> **Fichiers liés** : schéma [`schema/envoi.schema.json`](schema/envoi.schema.json), cas de conformité [`conformite/cas.json`](conformite/cas.json), vérification [`conformite/verifier.py`](conformite/verifier.py).
> **Origine** : reprend le protocole v2 de l'ancien projet (frames structurées, `event_id`, renvois sans effet, troncature côté SDK) et y ajoute les événements de sécurité, la liste de blocage, la signature étendue et le dépassement de quota sans refus.

## 1. Principes

1. **Une seule source de vérité** *(décidé)* : ce document, le schéma et les cas de conformité. Chaque SDK et `ingest.` font passer les cas de conformité dans leur CI. Un changement de format commence ici.
2. **Le SDK sait, le serveur ne devine pas** : le SDK découpe les traces, filtre les données sensibles et regroupe les signaux. Le serveur n'analyse jamais de trace en texte.
3. **Le SDK ne casse jamais l'application** : aucune exception ne sort du SDK, l'envoi se fait après la réponse au visiteur, avec un délai court. Si Error Explorer est injoignable, le site fonctionne normalement.
4. **`ingest.` répond vite** *(décidé)* : il authentifie, valide, contrôle les limites, met en file et répond. Il n'a aucun accès à la base principale ; les clés lui viennent d'un cache alimenté par `api.`.
5. **Deux types d'événements** *(décidé)* : `error` (exception ou message) et `security` (signal regroupé : pages introuvables, échecs de connexion, accès refusés, requêtes bloquées).

## 2. Points d'entrée

Adresse de base : `https://ingest.error-explorer.eu` (nom de domaine de travail).

| Méthode et chemin | Rôle | Authentification |
|---|---|---|
| `POST /v1/events` | Envoi d'un lot d'événements | clé serveur signée, ou clé publique (navigateur) |
| `GET /v1/blocklist` | Liste des adresses à bloquer pour ce site | clé serveur signée uniquement |
| `GET /v1/health` | Vérification de disponibilité, renvoie `{"status":"ok"}` | aucune |

Rien d'autre n'est exposé. Les source maps arriveront après le lancement avec les SDK React et Vue.

## 3. Clés et authentification

### 3.1 Les clés d'un site *(décidé le 2026-12-14)*

| Élément | Forme | Où il vit | Secret ? |
|---|---|---|---|
| Identifiant de clé serveur | `eek_` + 22 caractères base62 | configuration du SDK serveur, envoyé à chaque requête | non : il peut apparaître dans un journal sans danger |
| Secret de signature | `ees_` + 43 caractères base62 (256 bits) | configuration du SDK serveur, **jamais envoyé** | oui |
| Clé publique | `eepk_` + 22 caractères base62 | page web (SDK navigateur) | non |

Le secret ne voyage jamais : seule la signature qu'il produit est envoyée. Une fuite de l'identifiant ou de la clé publique ne permet pas d'envoyer des événements serveur.

**Rotation** : un nouveau secret est créé depuis `app.` ; l'ancien reste accepté 14 jours, puis est refusé. Le secret est affiché une seule fois, après une nouvelle double authentification *(décidé : action sensible)*.

### 3.2 Requête signée (SDK serveur)

En-têtes :

```
X-EE-Key: eek_4Gq7Zt2mNw8xR1pLk9VbYc
X-EE-Timestamp: 1797220800
X-EE-Signature: v1=<hexadécimal>
```

La signature est un HMAC-SHA256, avec le secret pour clé, de la **chaîne canonique** :

```
<timestamp> "\n" <MÉTHODE> "\n" <chemin> "\n" <corps tel qu'envoyé>
```

- `timestamp` : secondes Unix, la même valeur que `X-EE-Timestamp`.
- `MÉTHODE` en majuscules, `chemin` sans le domaine ni la requête (`/v1/events`).
- Corps : les octets exacts envoyés, **après compression** s'il y en a une. Pour un `GET`, chaîne vide.
- Le préfixe `v1=` permettra de changer d'algorithme sans casser les SDK existants.

Contrôles de `ingest.`, dans cet ordre :
1. l'identifiant de clé existe et le site est actif ;
2. l'horodatage est à moins de **300 s** de l'heure du serveur ;
3. la signature correspond au secret courant ou au précédent, encore dans sa période de grâce ; la comparaison est faite en temps constant ;
4. le couple identifiant et signature n'a pas déjà été vu dans les 300 dernières secondes *(décidé le 2026-12-14 : anti-rejeu en Valkey)*.

Inclure la méthode et le chemin empêche de rejouer une requête signée sur un autre point d'entrée.

### 3.3 Requête du navigateur (clé publique)

```
X-EE-Key: eepk_8hT2mWq4Lz7Nc1Rv5XbKj
Origin: https://boulangerie-martin.fr
```

- Acceptée seulement si `Origin` figure dans les domaines autorisés du site *(décidé)*. Le contrôle CORS est strict : pas de joker.
- Pas de signature : un navigateur ne peut pas garder de secret.
- Seuls les événements `error` sont acceptés. Un événement `security` envoyé avec une clé publique est refusé (`403`) : un navigateur ne voit ni les 404 ni les échecs de connexion du serveur, et ce canal est falsifiable.
- Les événements du navigateur sont marqués **peu fiables** : ils ne déclenchent jamais seuls un incident de sécurité *(décidé)*.
- Limite de débit plus basse que pour une clé serveur (§7).
- **Envoi à la fermeture de la page** *(décidé le 2026-12-16)* : `navigator.sendBeacon` ne peut poser aucun en-tête et n'envoie sans pré-vérification CORS que du `text/plain`. Pour ce seul cas, `POST /v1/events?key=eepk_…` est accepté, sans `X-EE-Key`, avec `Content-Type: text/plain` (le corps reste l'enveloppe JSON). Trois limites :
  - seule une clé publique est lue dans l'adresse ; un identifiant `eek_` y est refusé (`401`), puisqu'il ne doit jamais apparaître dans une adresse, et `text/plain` n'est accepté qu'avec cette clé ;
  - le contrôle d'`Origin` est le même ;
  - les événements `security` restent refusés (`403`).
  La clé publique apparaît alors dans les journaux d'accès, ce qui est sans conséquence : elle est déjà lisible dans le code de toute page du site.

## 4. L'envoi d'un lot : `POST /v1/events`

### 4.1 Requête

```
POST /v1/events
Content-Type: application/json
Content-Encoding: gzip           (facultatif)
X-EE-Key, X-EE-Timestamp, X-EE-Signature   (ou X-EE-Key + Origin pour le navigateur)
```

Le corps est une **enveloppe** qui porte de 1 à 100 événements :

```json
{
  "v": 1,
  "sent_at": "2026-12-14T02:26:04.118Z",
  "sdk": { "name": "error-explorer/symfony", "version": "1.0.0", "integrations": ["doctrine", "messenger"] },
  "events": [ { "type": "error", "...": "..." }, { "type": "security", "...": "..." } ]
}
```

| Champ | Type | Obligatoire | Règle |
|---|---|---|---|
| `v` | entier | oui | `1`. Toute autre valeur : `400`. |
| `sent_at` | chaîne | oui | Heure d'envoi, RFC 3339 UTC avec millisecondes. Sert à recaler les horloges des événements. |
| `sdk` | objet | oui | `name` (`error-explorer/php`, `error-explorer/wordpress`, `error-explorer/symfony`, `error-explorer/laravel`, `error-explorer/browser`), `version` (semver), `integrations` (liste de chaînes, facultatif). |
| `events` | tableau | oui | 1 à 100 événements, mélange possible des deux types. |

Regrouper les événements en lots réduit le nombre de requêtes. Un SDK qui n'a qu'un événement envoie un lot d'un seul.

### 4.2 Champs communs à tous les événements

| Champ | Type | Obligatoire | Règle |
|---|---|---|---|
| `type` | chaîne | oui | `error` ou `security`. |
| `event_id` | chaîne | oui | 32 caractères hexadécimaux en minuscules (UUID v4 sans tirets), créé par le SDK. Un renvoi garde le même `event_id`. |
| `timestamp` | chaîne | oui | Moment de l'événement, RFC 3339 UTC avec millisecondes. Accepté jusqu'à **24 h dans le passé** (renvois, journaux relus par l'extension WordPress) et **5 min dans le futur** *(décidé le 2026-12-14)*. |
| `environment` | chaîne | non | Minuscules, 1 à 64 caractères ; `production` par défaut. Les alertes ne partent que pour `production` sauf réglage contraire *(décidé)*. |
| `release` | chaîne | non | Version de l'application, format libre mais stable (`boutique@2.3.1`). Indispensable pour les régressions et « ignorer jusqu'à la prochaine release ». |
| `commit` | chaîne | non | SHA Git complet (40 caractères hexadécimaux). Sert à lire le code au commit qui a planté. |
| `server_name` | chaîne | non | Nom de la machine, 1 à 128 caractères. |

### 4.3 Événement `error`

Repris du protocole v2 de l'ancien projet, avec deux changements : l'adresse du visiteur passe dans `request.ip`, et le corps de requête n'est jamais envoyé.

| Champ | Type | Obligatoire | Règle |
|---|---|---|---|
| `level` | chaîne | oui | `fatal`, `error`, `warning`, `info`, `debug`. |
| `platform` | chaîne | oui | `php` ou `javascript` en V1 ; `node` et `python` après le lancement. |
| `message` | chaîne | si pas d'`exceptions` | ≤ 10 000 caractères. |
| `exceptions` | tableau | si pas de `message` | Chaîne des exceptions, de celle levée (index 0) vers ses causes ; 1 à 10. |
| `request` | objet | non | §4.5. |
| `user` | objet | non | `id` (chaîne) seulement, sauf option explicite `send_pii` qui autorise `email` et `username`. |
| `contexts` | objet | non | `runtime`, `os`, `browser`, `device`, `framework`, `session` (identifiant anonyme créé par le SDK, jamais le cookie de session). |
| `breadcrumbs` | tableau | non | ≤ 100, du plus ancien au plus récent. `timestamp` et `type` obligatoires ; `type` parmi `navigation`, `click`, `input`, `http`, `query`, `log`, `console`, `default`. Pour `input`, jamais la valeur saisie. |
| `tags` | objet | non | Chaînes uniquement, ≤ 50 entrées, clé ≤ 32 caractères, valeur ≤ 200. Indexées et filtrables. |
| `extra` | objet | non | Données libres non indexées, profondeur ≤ 5. |
| `fingerprint` | tableau de chaînes | non | Regroupement imposé par l'application ; `"{{ default }}"` insère l'empreinte calculée par le serveur. |

**Exception** : `type` (obligatoire, nom complet de la classe), `value` (message, ≤ 10 000 caractères), `mechanism` (`type` : `kernel.exception`, `error_handler`, `shutdown`, `onerror`, `unhandledrejection`, `console`, `messenger`, `manual`… ; `handled` : booléen), `stacktrace.frames`.

**Frame**, de celle où l'erreur a été levée vers le point d'entrée :

| Champ | Type | Règle |
|---|---|---|
| `filename` | chaîne | Relatif à la racine du projet quand le SDK la connaît (`src/Repository/ProductRepository.php`), sinon URL du script. Au moins `filename` ou `function`. |
| `abs_path` | chaîne | Chemin absolu ou URL complète. |
| `function` | chaîne ou `null` | Sans la classe. `null` pour du code de premier niveau. |
| `module` | chaîne | Classe (PHP) ou module. |
| `lineno`, `colno` | entiers ≥ 1 | |
| `in_app` | booléen, **obligatoire** | `false` pour `vendor/`, `node_modules/`, `wp-includes/`, `wp-admin/` et la bibliothèque standard. Base du regroupement. |
| `pre_context`, `post_context` | tableaux de chaînes | ≤ 5 lignes chacun, ≤ 300 caractères par ligne. |
| `context_line` | chaîne | La ligne `lineno`, ≤ 300 caractères. |

Les variables locales ne sont jamais transmises.

### 4.4 Événement `security`

Un événement `security` est un **signal regroupé** : le SDK compte, pendant une fenêtre courte, les occurrences d'un même signal venant d'une même adresse, puis envoie un seul événement *(décidé : « 340 × 404 en 1 min depuis telle adresse »)*.

```json
{
  "type": "security",
  "event_id": "9f0c3b2a7d6e4f1a8b5c0d9e2f7a6b31",
  "timestamp": "2026-12-14T02:22:00.000Z",
  "environment": "production",
  "signal": "not_found",
  "ip": "45.146.164.110",
  "count": 340,
  "window": { "start": "2026-12-14T02:22:00.000Z", "end": "2026-12-14T02:23:00.000Z" },
  "samples": [
    { "at": "2026-12-14T02:22:30.412Z", "method": "GET", "path": "/.env", "status": 404, "user_agent": "Mozilla/5.0 zgrab/0.x" },
    { "at": "2026-12-14T02:22:31.077Z", "method": "GET", "path": "/phpmyadmin/", "status": 404 }
  ],
  "distinct_paths": 212,
  "source": "live"
}
```

| Champ | Type | Obligatoire | Règle |
|---|---|---|---|
| `signal` | chaîne | oui | Voir le tableau suivant. |
| `ip` | chaîne | oui | Adresse IPv4 ou IPv6 du client, déterminée selon §6.3. |
| `count` | entier | oui | ≥ 1. Nombre d'occurrences dans la fenêtre. |
| `window` | objet | oui | `start` et `end` (RFC 3339). Durée ≤ 300 s ; `timestamp` = `window.start`. |
| `samples` | tableau | oui | 1 à 10 exemples distincts : `at`, `method`, `path` (≤ 2 000 caractères) obligatoires ; `query` (objet filtré selon §6.1), `status` (entier), `user_agent` (≤ 512 caractères) facultatifs. |
| `distinct_paths` | entier | non | Nombre de chemins différents dans la fenêtre (distingue un scan d'un lien cassé). |
| `distinct_accounts` | entier | non | Pour `auth_failure` : nombre d'identifiants différents essayés (distingue une force brute sur un compte d'un essai de listes). Jamais les identifiants eux-mêmes. |
| `source` | chaîne | non | `live` (par défaut) ou `log` : relu dans les journaux de l'hébergement par l'extension WordPress *(décidé : premier contact)*. |

| `signal` | Quand le SDK le produit |
|---|---|
| `not_found` | Réponse 404 de l'application. |
| `auth_failure` | Échec d'une connexion : mot de passe faux, compte inconnu, 2FA ratée. Remonté par l'intégration (événement de sécurité Symfony, `wp_login_failed`, événement `Failed` de Laravel). |
| `access_denied` | Réponse 401 ou 403 de l'application, accès refusé à une ressource. |
| `blocked` | Requête refusée par le SDK lui-même parce que l'adresse est dans la liste de blocage (§5). |

**Regroupement côté SDK** *(décidé le 2026-12-14)* :
- clé de regroupement : `signal` + `ip` ; fenêtre fixe de 60 s ;
- le SDK envoie à la fin de la fenêtre, ou dès 1 000 occurrences ;
- un processus PHP ne vit que le temps d'une requête : le regroupement passe par APCu quand il est disponible, sinon par un fichier verrouillé dans le dossier temporaire. Sans l'un ni l'autre, le SDK envoie chaque occurrence avec `count: 1` et c'est le serveur qui regroupe. Le serveur accepte donc les deux formes.

Les données d'une erreur provoquée par une attaque (le `SQLSTATE` de l'injection) arrivent par un événement `error` ordinaire, avec `request.ip` : c'est le serveur qui fait le lien avec le signal et marque l'erreur « suspecte ».

### 4.5 Contexte de requête (événement `error`)

| Champ | Type | Règle |
|---|---|---|
| `method` | chaîne | En majuscules. |
| `url` | chaîne | URL complète ; les valeurs des paramètres sensibles remplacées par `[Filtered]`. |
| `query` | objet | Paramètres de requête, filtrés (§6.1). **Les autres valeurs sont envoyées telles quelles** : c'est là que se voit une injection. |
| `headers` | objet | Filtrés (§6.1). |
| `ip` | chaîne | Adresse du client (§6.3). Absent pour le SDK navigateur. |

## 5. La liste de blocage : `GET /v1/blocklist` *(décidé le 2026-12-14)*

Le SDK serveur et l'extension WordPress refusent les requêtes des adresses bloquées **avant** que l'application ne s'exécute.

### 5.1 Échange

```
GET /v1/blocklist
X-EE-Key, X-EE-Timestamp, X-EE-Signature      (corps vide dans la chaîne signée)
If-None-Match: "bl-7f3a9c"                     (facultatif)
```

| Réponse | Corps |
|---|---|
| `200` | `{"v":1,"version":"bl-7f3a9c","refresh_after":60,"entries":[{"ip":"45.146.164.110","until":"2026-12-21T02:40:00Z"},{"cidr":"203.0.113.0/24","until":null}]}` |
| `304` | Rien : la liste n'a pas changé. |
| `401`, `403` | Comme pour `/v1/events`. |

- La liste est déjà **calculée pour le site** : elle contient les blocages de ce site, de son client et de toute l'organisation.
- `until` vaut `null` pour un blocage « jusqu'à levée ».
- 10 000 entrées au plus ; au-delà, `ingest.` garde les plus récentes et le signale dans `app.`.

### 5.2 Comportement du SDK

1. Il garde la liste en cache local (APCu ou fichier pour PHP) avec sa `version`.
2. Il la rafraîchit au plus tous les `refresh_after` secondes, **après** avoir répondu au visiteur, jamais pendant.
3. À chaque requête entrante, il compare l'adresse du client (§6.3) à la liste. Si elle y figure et que `until` n'est pas passé :
   - il répond `403`, avec un corps minimal et sans détail ;
   - il compte un signal `blocked` ;
   - l'application ne s'exécute pas.
4. **Si la liste est injoignable**, il garde la dernière liste connue et continue d'en appliquer les entrées encore valides. Sans liste connue, il ne bloque rien : le site continue de fonctionner *(décidé)*.
5. Il ne bloque jamais d'adresse de bouclage ou privée (`127.0.0.0/8`, `::1`, `10.0.0.0/8`, `172.16.0.0/12`, `192.168.0.0/16`), même si elle figure dans la liste : protection contre une erreur de configuration des proxys.

## 6. Données sensibles et adresse du client

### 6.1 Filtrage dans le SDK

Avant l'envoi, le SDK remplace par `[Filtered]` la valeur de toute clé dont le nom contient, sans tenir compte de la casse ni des séparateurs (`X-Api-Key`, `api.key` et `apiKey` valent `api_key`) : `password`, `passwd`, `pwd`, `secret`, `token`, `api_key`, `apikey`, `auth`, `authorization`, `cookie`, `session`, `csrf`, `credit`, `card`, `iban`, `cvv`. Le filtrage s'applique à `request.query`, `request.headers`, `request.url`, `samples[].query`, `extra`, `contexts` et `breadcrumbs[].data`.

Exception *(décidée le 2026-12-16)* : le nom du contexte `contexts.session` (identifiant anonyme créé par le SDK, §4.3) n'est pas filtré ; les clés qu'il contient le sont normalement (`contexts.session.id` est gardé, `contexts.session.token` filtré). L'exception ne vaut que pour ce nom, à cette place : `extra.session` ou `contexts.app.session` restent filtrés.

Les en-têtes `Authorization`, `Cookie`, `Set-Cookie`, `Proxy-Authorization` et les en-têtes `X-EE-*` ne sont jamais envoyés, même filtrés. La liste de clés est complétable dans la configuration du SDK.

### 6.2 Second filet côté serveur

Le traitement (pas `ingest.`) applique le même filtre une seconde fois, avec la même exception, pour les clés qui auraient échappé au SDK. Il ne modifie rien d'autre : pas de nettoyage HTML, l'échappement se fait à l'affichage.

### 6.3 Adresse du client *(décidé le 2026-12-14)*

- Par défaut, le SDK prend l'adresse de la connexion (`REMOTE_ADDR`).
- Il ne lit `X-Forwarded-For` ou `Forwarded` **que** si l'adresse de la connexion appartient à la liste `trusted_proxies` de sa configuration. Il prend alors la première adresse de droite à gauche qui n'est pas un proxy de confiance.
- Il lit un seul de ces deux en-têtes, celui que la configuration désigne (`X-Forwarded-For` par défaut), jamais l'autre : un proxy qui pose l'un laisse souvent passer l'autre tel que le visiteur l'a forgé.
- Sans cette règle, n'importe quel attaquant pourrait se faire passer pour une autre adresse, ou faire bloquer celle d'un innocent.
- Conservation : l'adresse complète est gardée 7 jours pour la détection, puis tronquée (dernier octet en IPv4, 80 derniers bits en IPv6), **sauf** si elle est liée à un incident ; elle reste alors complète tant que l'incident est conservé. C'est ce que montre la fiche erreur (« complète, liée à un incident »).

## 7. Réponses de `POST /v1/events`

| Code | Cas | Ce que fait le SDK |
|---|---|---|
| `202` | Lot reçu. Corps : `{"accepted":12,"duplicates":1,"rejected":[{"index":4,"errors":[...]}]}` | Rien. Les événements rejetés sont journalisés une fois en local, sans renvoi. |
| `400` | Enveloppe illisible ou invalide (JSON, `v`, `sent_at`, `sdk`, `events` vide ou > 100). Corps : `{"errors":[{"path":"/v","code":"const","message":"v doit valoir 1"}]}` | Ne pas renvoyer. |
| `401` | Clé inconnue, signature fausse, horodatage hors fenêtre, rejeu | Ne pas renvoyer ; suspendre l'envoi jusqu'au redémarrage et le signaler une fois en local. |
| `403` | Site désactivé, origine non autorisée, événement `security` avec une clé publique | Ne pas renvoyer. |
| `413` | Corps > 1 Mo compressé ou > 5 Mo décompressé | Couper le lot en deux et renvoyer. |
| `415` | Autre chose que `application/json` (ou `text/plain` avec `?key=eepk_…`, §3.3), ou compression autre que `gzip` | Ne pas renvoyer. |
| `429` | **Limite de débit** uniquement. En-tête `Retry-After` (secondes) | Suspendre tous les envois pendant `Retry-After`. |
| `5xx`, délai dépassé | Panne | Renvoyer selon §8. |

**Validation par événement** : un événement invalide n'empêche pas les autres d'être acceptés. Il apparaît dans `rejected`, avec son index dans le lot.

**Champs inconnus** : `ingest.` les ignore et le signale par un avertissement (`"warnings":[{"path":"/events/0/foo","code":"unknown_field"}]`) au lieu de refuser. Un SDK plus récent que le serveur continue ainsi de fonctionner *(décidé le 2026-12-14)*.

**Doublons** : un `event_id` déjà reçu dans les 24 h est compté dans `duplicates` et n'est pas traité une seconde fois.

**Dépassement de quota** *(décidé)* : jamais de refus.
- Les événements de sécurité sont toujours acceptés.
- Au-delà du quota d'erreurs, tout est compté, mais seules les premières occurrences de chaque erreur sont stockées.
- La réponse reste `202`, avec l'en-tête informatif `X-EE-Quota: exceeded`. C'est `app.` qui prévient le client, pas le SDK.

**Limites de débit** *(décidé le 2026-12-14, valeurs à régler en bêta)* :

| Clé | Limite |
|---|---|
| Clé serveur | 50 requêtes par seconde par site, rafale de 200 |
| Clé publique | 10 requêtes par seconde par site et 1 par seconde par adresse de visiteur |
| Toutes | 1 000 requêtes par minute par adresse IP d'émission, avant authentification |

## 8. Renvois et coupure

- Délai d'envoi : 2 s pour se connecter, 5 s au total.
- PHP : l'envoi se fait après la réponse au visiteur (`fastcgi_finish_request()` ou fonction d'arrêt), une tentative plus **un** renvoi après 1 s. Un processus PHP ne survit pas à la requête ; il n'y a donc pas de file en mémoire.
- Processus longs (workers Messenger, files Laravel, navigateur) : file en mémoire de **100 événements ou 1 Mo**, renvois après 1, 2, 4, 8 puis 16 s, avec le même `event_id`. Quand la file est pleine, les plus anciens sont abandonnés et comptés ; le compte part dans `extra.dropped` de l'événement suivant *(décidé : « les SDK gardent les événements en mémoire, limite fixe, et réessaient »)*.
- Navigateur : `navigator.sendBeacon` à la fermeture de la page, avec la clé publique dans l'adresse (§3.3).
- Après un `429`, le SDK respecte `Retry-After` pour tout le processus.

## 9. Limites et troncature (côté SDK)

Le SDK tronque **avant** l'envoi, pour qu'un événement ne soit jamais rejeté pour sa taille.

| Élément | Limite | Règle |
|---|---|---|
| Événements par lot | 100 | Envoyer plusieurs lots. |
| Corps | 1 Mo compressé | Couper le lot. |
| Frames par exception | 100 | Garder les 50 premières et les 50 dernières. |
| Exceptions chaînées | 10 | Garder les premières. |
| Breadcrumbs | 100 | Garder les plus récents. |
| Lignes de contexte | 300 caractères | Couper, suffixe `…`. |
| `message`, `exceptions[].value` | 10 000 caractères | Couper, suffixe `…`. |
| `samples` d'un signal | 10 | Garder des chemins différents. |
| Profondeur de `extra`, `contexts` | 5 niveaux | `"[Depth exceeded]"` au-delà. |

## 10. Évolution du protocole

- Ajout d'un champ facultatif : même version. Les serveurs l'ignorent tant qu'ils ne le connaissent pas (§7).
- Champ rendu obligatoire, sens changé, champ retiré : nouvelle version (`"v": 2` et `/v2/`). `ingest.` accepte les deux versions pendant au moins 12 mois, puis le tableau de bord signale les sites qui envoient encore l'ancienne.
- Toute modification passe d'abord par ce document, le schéma et les cas de conformité, dans la même demande de fusion.

## 11. Questions ouvertes

1. Nom de domaine définitif d'`ingest.`
2. Durée de 7 jours avant troncature des adresses : à valider avec la politique de confidentialité.
3. Limites de débit : à mesurer pendant la bêta.
4. Regroupement PHP sans APCu : vérifier sur les hébergements mutualisés courants (OVH, o2switch, Hostinger) que le fichier verrouillé tient la charge d'un scan.
