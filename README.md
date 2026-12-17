# Error Explorer — SDK

SDK open source d'[Error Explorer](https://www.error-explorer.eu) : suivi d'erreurs et détection d'attaques pour les sites web.

| Dossier | Paquet | Licence | État |
|---|---|---|---|
| [`spec/`](spec/) | protocole d'envoi, schéma JSON, cas de conformité | MIT | v1 validée |
| [`php/`](php/) | `error-explorer/php` (Packagist) | MIT | 0.1.0, PHP 7.4 à 8.5 |
| [`symfony/`](symfony/) | `error-explorer/symfony` (Packagist) | MIT | 0.1.0, Symfony 6.4 à 8, PHP 8.1+ |
| [`laravel/`](laravel/) | `error-explorer/laravel` (Packagist) | MIT | 0.1.0, Laravel 12 et 13, PHP 8.2+ |
| [`wordpress/`](wordpress/) | extension WordPress | GPL-2.0-or-later | 0.1.0, WordPress 6.0+, PHP 7.4 à 8.5 |
| [`browser/`](browser/) | `@error-explorer/browser` (npm) | MIT | 0.1.0, sans dépendance |

Chaque SDK fait passer les cas de conformité de [`spec/conformite/`](spec/conformite/) dans sa CI. Un changement du format d'envoi commence par `spec/`.
