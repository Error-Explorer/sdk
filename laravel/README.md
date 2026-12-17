# error-explorer/laravel

Paquet Laravel d'[Error Explorer](https://www.error-explorer.eu) : suivi d'erreurs et détection d'attaques. Laravel 12 et 13, PHP 8.2 et plus. Il repose sur le SDK PHP ([`../php`](../php)), qui fait l'essentiel.

## Installation

```bash
composer require error-explorer/laravel
```

Le fournisseur est découvert automatiquement. Dans `.env` :

```dotenv
ERROR_EXPLORER_KEY=eek_…
ERROR_EXPLORER_SECRET=ees_…
ERROR_EXPLORER_RELEASE=boutique@2.3.1
ERROR_EXPLORER_TRUSTED_PROXIES=10.0.0.0/8      # derrière un proxy ou un CDN : les mêmes que TrustProxies
```

La clé et le secret viennent de la page du site dans Error Explorer (« Clé d'envoi »). Pour régler le reste : `php artisan vendor:publish --tag=error-explorer-config`. Dans les tests : `ERROR_EXPLORER_ENABLED=false`.

## Ce que fait le paquet

| | |
|---|---|
| **Démarrage** | Le SDK s'initialise à l'enregistrement du fournisseur : une adresse bloquée reçoit 403 avant le routage. |
| **Exceptions** | Celles que Laravel rapporte, en respectant `dontReport`. Les exceptions HTTP (404, 403…) et la validation ne sont pas des erreurs : la page introuvable et l'accès refusé deviennent des signaux de sécurité. Le mécanisme dit d'où vient l'erreur : `http`, `console` ou `queue`. La route est ajoutée en étiquette. |
| **Files** | Chaque tâche repart d'un contexte vide, avec son nom en étiquette. Ce qu'elle a produit part dès sa fin. |
| **Échecs de connexion** | Événement `Failed` du système d'authentification. Le compte visé sert seulement à compter les comptes différents ; il n'est jamais envoyé. |
| **Statut décidé** | Une 404 servie par une page d'erreur personnalisée reste une 404 pour la détection. |
| **Personne connectée** | Son identifiant seulement. Avec `ERROR_EXPLORER_SEND_PII=true`, aussi son adresse e-mail. |
| **Fil d'Ariane** | Requêtes SQL (le texte seulement, jamais les valeurs liées) et journaux à partir du niveau info (le message seulement, jamais le contexte). Les deux se coupent dans la configuration. |

Les autres réglages du SDK PHP (filtre des données sensibles, limites, envoi après la réponse) s'appliquent tels quels.

## Développement

```bash
composer install
vendor/bin/phpunit
composer analyse
```
