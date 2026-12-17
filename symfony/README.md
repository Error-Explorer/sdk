# error-explorer/symfony

Bundle Symfony d'[Error Explorer](https://www.error-explorer.eu) : suivi d'erreurs et détection d'attaques. Symfony 6.4 à 8, PHP 8.1 et plus. Il repose sur le SDK PHP ([`../php`](../php)), qui fait l'essentiel.

## Installation

```bash
composer require error-explorer/symfony
```

```php
// config/bundles.php
ErrorExplorer\Symfony\ErrorExplorerBundle::class => ['all' => true],
```

```yaml
# config/packages/error_explorer.yaml
error_explorer:
    key: '%env(ERROR_EXPLORER_KEY)%'
    secret: '%env(ERROR_EXPLORER_SECRET)%'
    release: '%env(default::APP_RELEASE)%'
    trusted_proxies: ['10.0.0.0/8']          # les mêmes que framework.trusted_proxies

when@test:
    error_explorer:
        enabled: false
```

La clé et le secret viennent de la page du site dans Error Explorer (« Clé d'envoi »). Le secret reste dans une variable d'environnement, jamais dans le dépôt.

## Ce que fait le bundle

| | |
|---|---|
| **Démarrage** | Le SDK s'initialise au démarrage du noyau : une adresse bloquée reçoit 403 avant le routage, et les erreurs PHP de tout le code sont vues. |
| **Exceptions HTTP** | Celles qu'attrape le noyau (`kernel.exception`), avec la route en étiquette. Les exceptions HTTP 400 à 499 ne sont pas des erreurs : la page introuvable ou l'accès refusé deviennent des signaux de sécurité. |
| **Console** | Les commandes qui échouent (`console.error`), avec le nom de la commande. |
| **Messenger** | Un message n'est remonté qu'à son échec définitif, quand plus aucun nouvel essai n'est prévu. Après chaque message, ce qu'il a produit part aussitôt et le contexte repart de zéro. |
| **Échecs de connexion** | `LoginFailureEvent` du composant Security. Le compte visé sert seulement à compter les comptes différents ; il n'est jamais envoyé. |
| **Statut décidé** | Une 404 servie par une page d'erreur personnalisée reste une 404 pour la détection. |
| **Personne connectée** | Son identifiant (`getId()`) seulement. Avec `send_pii: true`, aussi son identifiant de connexion, qui est souvent l'adresse e-mail. |
| **Fil d'Ariane SQL** | Doctrine DBAL 4 : le texte des requêtes, jamais les valeurs liées. `sql_breadcrumbs: false` pour s'en passer. |
| **Fil d'Ariane des journaux** | Monolog 3, à partir du niveau info. Seul le message part, jamais le contexte. À déclarer : `monolog.handlers.error_explorer: { type: service, id: ErrorExplorer\Symfony\Monolog\BreadcrumbHandler }`. |

## Options

| Option | Défaut | |
|---|---|---|
| `enabled` | `true` | `false` n'installe rien. |
| `key`, `secret` | — | Sans eux, rien n'est envoyé. |
| `environment` | `production` pour `prod`, `development` pour `dev`, sinon le nom de l'environnement Symfony | Les alertes ne partent que pour `production`, sauf réglage contraire. |
| `release`, `commit` | — | Version et SHA Git du code déployé, pour les régressions. |
| `trusted_proxies`, `forwarded_header` | `[]`, `x-forwarded-for` | Proxys de confiance : sans eux, derrière un proxy, toutes les requêtes semblent venir de lui. |
| `ignore_exceptions` | `[]` | Classes à ne jamais remonter, avec leurs sous-classes. |
| `send_pii` | `false` | |
| `sql_breadcrumbs` | `true` | |
| `endpoint` | adresse d'Error Explorer | À ne changer que sur indication du support. |

Les autres réglages du SDK PHP (filtre des données sensibles, limites, envoi après la réponse) s'appliquent tels quels.

## Développement

```bash
composer install
vendor/bin/phpunit
composer analyse
```
