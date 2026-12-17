<?php

declare(strict_types=1);

namespace ErrorExplorer\WordPress;

use ErrorExplorer\ErrorExplorer;

/**
 * Branche le SDK PHP sur WordPress. Le SDK fait l'essentiel : erreurs et exceptions, erreurs fatales, pages
 * introuvables (404) et accès refusés (401, 403), liste de blocage appliquée avant WordPress. L'extension ajoute ce que
 * seul WordPress sait : les échecs de connexion (formulaire, XML-RPC, mots de passe d'application), les pages
 * introuvables qu'il redirige, la personne connectée (son identifiant seulement), la version de WordPress et du thème.
 */
final class Plugin
{
    public static function boot(): void
    {
        if (is_admin()) {
            Settings::register();
        }
        if ('' === Config::get('key') || '' === Config::get('secret')) {
            // Pas encore configurée : le site reste tel quel ; la page de réglages invite à le faire.
            return;
        }
        ErrorExplorer::init(Config::sdkOptions());

        // Échecs de connexion : le compte visé sert seulement à compter les comptes différents (BF-03), jamais envoyé.
        add_action('wp_login_failed', static function ($username): void {
            ErrorExplorer::authFailure(is_string($username) ? $username : null);
        });
        add_action('application_password_failed_authentication', static function (): void {
            ErrorExplorer::authFailure(null);
        });
        // WordPress juge une page introuvable puis redirige souvent vers une adresse voisine (« /.env » → « /.env/ », 301) :
        // un scanner ne verrait jamais de 404. Le signal suit le jugement de WordPress, pris avant sa redirection.
        add_action('template_redirect', static function (): void {
            if (is_404()) {
                ErrorExplorer::setResponseStatus(404);
            }
        }, 0);
        add_action('set_current_user', static function (): void {
            $id = get_current_user_id();
            ErrorExplorer::setUser($id > 0 ? ['id' => (string) $id] : null);
        });
        add_action('after_setup_theme', static function (): void {
            $version = (string) get_bloginfo('version');
            ErrorExplorer::setTag('wordpress', $version);
            $theme = wp_get_theme();
            ErrorExplorer::setContext('wordpress', [
                'version' => $version,
                'theme' => $theme->get_stylesheet().' '.$theme->get('Version'),
                'multisite' => is_multisite(),
            ]);
        });
    }
}
