# Extension WordPress d'Error Explorer

Suivi des erreurs PHP et détection des attaques pour WordPress 6.0 et plus, PHP 7.4 à 8.5. Elle repose sur le SDK PHP ([`../php`](../php)), embarqué dans `lib/` à la construction : un site WordPress n'a pas Composer.

## Ce qu'elle ajoute au SDK PHP

| | |
|---|---|
| **Échecs de connexion** | Formulaire, XML-RPC, mots de passe d'application (`wp_login_failed`, `application_password_failed_authentication`). Le compte visé sert seulement à compter les comptes différents, il n'est jamais envoyé. |
| **Pages introuvables redirigées** | WordPress juge parfois une page introuvable puis redirige vers une page voisine : le signal suit son jugement (`ErrorExplorer::setResponseStatus(404)`), pas la redirection. |
| **Personne connectée** | Son identifiant numérique seulement. |
| **Contexte** | Version de WordPress, thème, multisite. Le cœur (`wp-includes`, `wp-admin`) n'est pas compté comme « votre code ». |
| **Réglages** | Réglages → Error Explorer : clé, secret (jamais réaffiché), environnement, version, proxys de confiance, test de connexion. Une constante de `wp-config.php` l'emporte toujours. |

Le reste vient du SDK : erreurs et erreurs fatales, pages introuvables et accès refusés, liste de blocage appliquée avant WordPress, envoi après la réponse.

## Configuration par `wp-config.php` (recommandée pour le secret)

```php
define('ERROR_EXPLORER_KEY', 'eek_…');
define('ERROR_EXPLORER_SECRET', 'ees_…');
define('ERROR_EXPLORER_TRUSTED_PROXIES', '10.0.0.0/8');   // derrière un proxy ou un CDN
// Facultatif : ERROR_EXPLORER_ENVIRONMENT, ERROR_EXPLORER_RELEASE, ERROR_EXPLORER_FORWARDED_HEADER, ERROR_EXPLORER_ENDPOINT
```

Avec les liens « simples » (réglage des permaliens), WordPress répond la page d'accueil à toute adresse : les scans de fichiers sensibles ne donnent aucune 404 et passent inaperçus. La page de réglages le signale.

## Construire et vérifier

```bash
./build.sh                       # dist/error-explorer-<version>.zip, SDK PHP copié dans error-explorer/lib/
composer install && composer analyse
```

Vérifiée de bout en bout le 2026-12-17 sur WordPress 6.8 (PHP 8.3) branché sur la plateforme locale : erreur d'extension, échecs de connexion (BF-01), scan de 120 fichiers sensibles (SCAN-01, SCAN-02), adresse bloquée refusée en 403 après le rafraîchissement de la liste, test de connexion.
