# @error-explorer/browser

SDK navigateur d'[Error Explorer](https://www.error-explorer.eu) : les erreurs JavaScript des visiteurs. Sans dépendance, 6,5 Ko compressé. Version simple : ni paquets React ou Vue, ni source maps pour l'instant.

## Installation

**Avec le SDK PHP, Symfony, Laravel ou WordPress**, rien à héberger : le script est fourni.

| | Dans le `<head>` |
|---|---|
| SDK PHP | `<?= ErrorExplorer\ErrorExplorer::browserScript() ?>`, avec l'option `public_key` à l'initialisation |
| Symfony | `{{ error_explorer_script() }}`, avec `error_explorer.public_key` |
| Laravel | `@errorExplorer`, avec `ERROR_EXPLORER_PUBLIC_KEY` |
| WordPress | rien : la clé publique se saisit dans Réglages → Error Explorer |

Avec une politique de sécurité du contenu (CSP), passez le nonce : `browserScript([], $nonce)`, `error_explorer_script(csp_nonce('script'))`, `@errorExplorer($nonce)`. La politique doit aussi autoriser `connect-src https://ingest.error-explorer.eu`.

**Sinon**, depuis npm :

```js
import * as ErrorExplorer from '@error-explorer/browser'

ErrorExplorer.init({ key: 'eepk_…', release: 'boutique@2.3.1' })
```

La clé publique (`eepk_…`) vient de la page du site dans Error Explorer. Elle est visible dans le code des pages et ce n'est pas un secret. Le domaine de la page doit figurer parmi ceux du site : un envoi venu d'ailleurs est refusé.

## Ce qu'il fait

| | |
|---|---|
| **Erreurs** | Non rattrapées (`error`), promesses rejetées sans gestionnaire, captures manuelles ; chaîne des causes (`error.cause`). Les « Script error. » d'autres origines, vides de tout détail, sont écartées. |
| **Pile d'appels** | Chrome, Edge, Firefox, Safari. Seuls les scripts de la page (et des origines `inAppOrigins`) sont « votre code » ; jamais les extensions du navigateur. |
| **Fil d'Ariane** | Clics (élément et libellé, jamais une valeur saisie), navigation, requêtes `fetch` et XHR, console. 50 étapes par défaut. |
| **Contexte** | Famille et version du navigateur et du système, type d'appareil ; jamais le user agent complet ni l'adresse IP. Une session anonyme (identifiant aléatoire, renouvelé après 30 minutes d'inactivité) compte les visiteurs touchés. |
| **Données sensibles** | Même filtre que les SDK serveur : clés sensibles, paramètres d'adresse, numéros de carte, jetons `Bearer`, clés d'API préfixées. |
| **Sobriété** | Une même erreur n'est remontée qu'une fois toutes les 2 s, 10 événements par minute au plus, envois regroupés sur une seconde. À la fermeture de la page, ce qui attend part par `sendBeacon`. |
| **Réseau** | 401 coupe l'envoi pour la page, 429 attend `Retry-After`, une panne est réessayée après 1, 2, 4, 8 puis 16 s. Aucune exception ne sort du SDK. |

Les erreurs du navigateur ne déclenchent jamais seules un incident de sécurité : ce canal est falsifiable.

## API

`init(options)`, `captureException(error)`, `captureMessage(message, level)`, `addBreadcrumb(crumb)`, `setUser({ id })`, `setTag(key, value)`, `setExtra(key, value)`, `setContext(name, data)`, `flush()`.

Options : `key`, `endpoint`, `environment` (`production`), `release`, `sendPii` (email et nom d'utilisateur), `ignoreErrors`, `denyUrls`, `allowUrls`, `inAppOrigins`, `sensitiveKeys`, `captureConsoleErrors` (désactivé), `breadcrumbs` (`false`, ou `{ click, navigation, fetch, xhr, console }`), `maxBreadcrumbs`, `beforeSend`, `debug`.

## Développement

```bash
npm ci
npm test            # chaque envoi produit est validé par le schéma du protocole (spec/schema)
npm run build       # dist/, et la copie embarquée par le SDK PHP (php/resources/)
```
