=== Error Explorer ===
Contributors: errorexplorer
Tags: errors, security, brute force, monitoring, firewall
Requires at least: 6.0
Tested up to: 6.8
Requires PHP: 7.4
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Suivi des erreurs PHP et détection des attaques, pour les agences qui maintiennent des sites WordPress.

== Description ==

Error Explorer remonte les erreurs PHP de votre site (exceptions, erreurs fatales, avertissements) et repère les attaques : mots de passe essayés à la chaîne, scans de fichiers sensibles, injections. Les adresses bloquées depuis Error Explorer reçoivent une réponse 403 avant que WordPress ne s'exécute.

* Erreurs PHP des extensions et du thème, avec la ligne de code et la pile d'appels.
* Échecs de connexion (formulaire, XML-RPC, mots de passe d'application), pages introuvables, accès refusés : regroupés par adresse et par minute.
* Liste de blocage gardée en cache : si Error Explorer est injoignable, la dernière liste connue s'applique et le site fonctionne normalement.
* Rien n'est envoyé pendant la réponse au visiteur : l'envoi se fait après.

= Ce qui n'est jamais envoyé =

Le corps des requêtes, les mots de passe, les cookies, les jetons, l'adresse e-mail et le nom des utilisateurs (seul leur identifiant numérique part), le secret de signature. Le compte visé par un échec de connexion sert seulement à compter les comptes différents ; il n'est jamais envoyé.

= Service externe =

Cette extension envoie les erreurs et les signaux d'attaque de votre site à Error Explorer (https://ingest.error-explorer.eu), hébergé en Europe, et en reçoit la liste des adresses bloquées. Un compte Error Explorer est nécessaire. Conditions : https://www.error-explorer.eu/conditions — confidentialité : https://www.error-explorer.eu/confidentialite

== Installation ==

1. Installez et activez l'extension.
2. Dans Error Explorer, ouvrez le site puis « Clé d'envoi » : copiez l'identifiant de clé et le secret.
3. Dans WordPress, Réglages → Error Explorer : collez-les, enregistrez, puis « Tester la connexion ».

Pour garder le secret hors de la base de données, définissez-les plutôt dans wp-config.php :

`define('ERROR_EXPLORER_KEY', 'eek_…');`
`define('ERROR_EXPLORER_SECRET', 'ees_…');`

Derrière un proxy ou un CDN, renseignez ses adresses dans « Proxys de confiance », sans quoi toutes les requêtes sembleraient venir de lui.

== Changelog ==

= 0.1.0 =
* Première version : erreurs PHP, échecs de connexion, pages introuvables, accès refusés, liste de blocage.
