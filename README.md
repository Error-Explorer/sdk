# Error Explorer — SDK

SDK open source d'[Error Explorer](https://www.error-explorer.eu) : suivi d'erreurs et détection d'attaques pour les sites web.

| Dossier | Paquet | Licence | État |
|---|---|---|---|
| [`spec/`](spec/) | protocole d'envoi, schéma JSON, cas de conformité | MIT | v1 validée |
| `php/` | `error-explorer/php` (Packagist) | MIT | à venir |
| `symfony/` | `error-explorer/symfony` (Packagist) | MIT | à venir |
| `laravel/` | `error-explorer/laravel` (Packagist) | MIT | à venir |
| `wordpress/` | extension WordPress | GPL-2.0-or-later | à venir |
| `browser/` | `@error-explorer/browser` (npm) | MIT | à venir |

Chaque SDK fait passer les cas de conformité de [`spec/conformite/`](spec/conformite/) dans sa CI. Un changement du format d'envoi commence par `spec/`.
