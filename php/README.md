# error-explorer/php

SDK PHP d'[Error Explorer](https://www.error-explorer.eu) : suivi d'erreurs et détection d'attaques. PHP 7.4 à 8.5, sans dépendance. Il sert de base aux SDK Symfony, Laravel et à l'extension WordPress.

## Installation

```bash
composer require error-explorer/php
```

Le plus tôt possible, avant le reste de l'application (première ligne du contrôleur frontal) :

```php
require __DIR__.'/vendor/autoload.php';

ErrorExplorer\ErrorExplorer::init([
    'key' => 'eek_4Gq7Zt2mNw8xR1pLk9VbYc',                // identifiant de clé, visible dans app.
    'secret' => getenv('ERROR_EXPLORER_SECRET'),          // jamais dans le dépôt
    'release' => 'boutique@2.3.1',
    'environment' => 'production',
]);
```

C'est tout : les exceptions non attrapées, les erreurs PHP (avertissements, notices, erreurs fatales, dépassement de mémoire), les pages introuvables et les accès refusés remontent seuls.

## Ce que fait le SDK

| | |
|---|---|
| **Erreurs** | Exceptions non attrapées avec leurs causes, erreurs PHP selon `error_reporting()` (l'opérateur `@` est respecté), erreurs fatales relevées à l'arrêt. Le comportement de PHP ne change pas : journal, affichage et réponse 500 restent les mêmes, et les gestionnaires déjà installés sont appelés. |
| **Envoi** | Après la réponse au visiteur (`fastcgi_finish_request`), en un seul lot signé (HMAC-SHA256), compressé au-delà de 1 Ko. Une tentative plus un renvoi. Délais : 2 s pour se connecter, 5 s en tout. En ligne de commande, envoi immédiat et renvois après 1, 2, 4, 8 puis 16 s. |
| **Signaux de sécurité** | Réponses 404, 401 et 403, échecs de connexion, requêtes bloquées : regroupés par adresse sur une minute (APCu, sinon fichier verrouillé dans le dossier temporaire). |
| **Liste de blocage** | Les adresses bloquées depuis Error Explorer reçoivent une réponse 403 avant que l'application ne s'exécute. La liste est gardée en cache et rafraîchie après la réponse, au plus une fois par minute. Injoignable, la dernière liste connue s'applique ; une adresse privée ou de bouclage n'est jamais bloquée. |
| **Sûreté** | Aucune exception ne sort du SDK. Si Error Explorer est injoignable, le site fonctionne normalement. Une même erreur n'est remontée qu'une fois par minute ; 100 événements au plus par requête. |

## Ce qui n'est jamais envoyé

- Le corps des requêtes, les variables locales, les arguments des fonctions.
- Les en-têtes `Authorization`, `Cookie`, `Set-Cookie`, `Proxy-Authorization`, `X-EE-*` et ceux qui recopient l'adresse du visiteur (`X-Forwarded-For`…).
- La valeur de toute clé dont le nom contient (casse et séparateurs ignorés : `X-Api-Key` vaut `api_key`) `password`, `passwd`, `pwd`, `secret`, `token`, `api_key`, `apikey`, `auth`, `authorization`, `cookie`, `session`, `csrf`, `credit`, `card`, `iban` ou `cvv`, remplacée par `[Filtered]` dans l'adresse, la requête, les données libres, les contextes et le fil d'Ariane. Les identifiants d'une adresse (`https://utilisateur:motdepasse@…`) aussi.
- L'adresse e-mail et le nom de l'utilisateur, sauf avec `send_pii`.
- Le secret de signature : seule la signature voyage.

## Enrichir les événements

```php
use ErrorExplorer\ErrorExplorer;

ErrorExplorer::setUser(['id' => (string) $client->id()]);
ErrorExplorer::setTag('boutique', 'centre-ville');
ErrorExplorer::setContext('panier', ['articles' => 3]);
ErrorExplorer::addBreadcrumb(['type' => 'query', 'category' => 'sql', 'message' => 'SELECT … FROM produit']);

try {
    $paiement->valider();
} catch (PaiementRefuse $e) {
    ErrorExplorer::captureException($e);   // erreur gérée, remontée quand même
}

ErrorExplorer::captureMessage('Stock épuisé pour la baguette tradition', 'warning');
```

Échec de connexion (mot de passe faux, compte inconnu, double authentification ratée) :

```php
ErrorExplorer::authFailure($identifiantSaisi);   // sert seulement à compter les comptes différents, jamais envoyé
```

Les erreurs JavaScript des visiteurs remontent aussi avec le SDK navigateur, fourni : ajoutez l'option `public_key` (clé publique `eepk_…` du site) à l'initialisation, puis cette ligne dans le `<head>` des pages. Le script est écrit dans la page, rien à héberger.

```php
<?= ErrorExplorer\ErrorExplorer::browserScript() ?>
```

Si l'application juge une page introuvable mais répond autrement (redirection vers une adresse voisine, page d'accueil servie à la place), indiquez le statut qu'elle a décidé : le signal suit celui-ci.

```php
ErrorExplorer::setResponseStatus(404);
```

Dans un worker ou une tâche longue, `ErrorExplorer::flush()` envoie ce qui attend.

## Options

| Option | Défaut | Rôle |
|---|---|---|
| `key`, `secret` | — | Identifiant de clé (`eek_…`) et secret (`ees_…`) du site. Sans eux, le SDK ne fait rien. |
| `endpoint` | `https://ingest.error-explorer.eu` | Adresse de réception. |
| `environment` | `production` | Minuscules ; les alertes ne partent que pour `production` sauf réglage contraire. |
| `release` | — | Version de l'application, indispensable pour les régressions. |
| `commit` | — | SHA Git complet du code déployé. |
| `server_name` | nom de la machine | |
| `project_root` | racine du projet Composer | Les chemins des frames lui sont relatifs ; `vendor/` n'appartient pas à l'application. |
| `in_app_exclude` | `[]` | Dossiers à exclure de l'application en plus de `vendor/`, `node_modules/`, `wp-includes/`, `wp-admin/`. |
| `trusted_proxies` | `[]` | Adresses ou plages CIDR des proxys dont on lit `X-Forwarded-For`. Sans elles, l'adresse de la connexion fait foi : un visiteur ne peut ni se faire passer pour un autre ni faire bloquer un innocent. |
| `forwarded_header` | `x-forwarded-for` | En-tête posé par ces proxys : `x-forwarded-for` ou `forwarded`. L'autre n'est jamais lu : un visiteur pourrait l'avoir forgé. |
| `send_pii` | `false` | Envoie aussi l'e-mail et le nom de l'utilisateur. |
| `sensitive_keys` | `[]` | Clés à filtrer en plus de la liste du protocole. |
| `error_types` | `E_ALL` sauf dépréciations | Types d'erreurs PHP remontés, dans la limite de `error_reporting()`. |
| `context_lines` | `5` | Lignes de code autour de chaque frame (0 à 5). |
| `security` | `true` | Signaux de sécurité. |
| `blocklist` | `true` | Applique la liste de blocage. |
| `storage` | `auto` | Mémoire partagée : `auto` (APCu, sinon fichier), `apcu`, `file` ou `none` (chaque signal part seul). |
| `storage_dir` | dossier temporaire | Dossier du fichier verrouillé, réservé à l'utilisateur PHP. |
| `before_send` | — | `function (array $event): ?array` : modifie un événement `error`, ou l'écarte en rendant `null`. |
| `register_handlers` | `true` | Installe les gestionnaires d'erreurs, d'exceptions et d'arrêt. |
| `finish_request` | `true` | Ferme la connexion avec le visiteur avant d'envoyer. |
| `timeout`, `connect_timeout` | `5`, `2` | Délais d'envoi en secondes. |
| `logger` | `error_log` | Journal local du SDK (clé refusée, envoi impossible), au plus une fois par heure pour un même message. |

## Développement

```bash
composer install
composer test        # tests unitaires, essais des gestionnaires en sous-processus, conformité au protocole
composer analyse     # PHPStan, niveau maximal pour le code du SDK
```

La conformité vérifie que tout ce que produit le SDK respecte le schéma de [`spec/`](../spec/) et que la signature est celle des cas de conformité. La CI fait passer les tests de PHP 7.4 à 8.5.

Licence MIT.
