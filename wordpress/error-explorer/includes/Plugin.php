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
    /**
     * SDK navigateur (erreurs JavaScript des visiteurs), en tête de page et mis en cache par le navigateur : le fichier
     * de l'extension, précédé de sa configuration (clé publique, adresse de réception, environnement, version).
     */
    public static function browserScript(): void
    {
        $options = Config::sdkOptions();
        $config = array_filter([
            'key' => Config::get('public_key'),
            'endpoint' => $options['endpoint'] ?? null,
            'environment' => $options['environment'] ?? null,
            'release' => $options['release'] ?? null,
        ], static function ($v): bool {
            return is_string($v) && '' !== $v;
        });
        $json = wp_json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);
        if (false === $json || !is_file(plugin_dir_path(ERROR_EXPLORER_PLUGIN_FILE).'assets/error-explorer.min.js')) {
            return;
        }
        wp_enqueue_script('error-explorer', plugins_url('assets/error-explorer.min.js', ERROR_EXPLORER_PLUGIN_FILE), [], ERROR_EXPLORER_PLUGIN_VERSION, ['in_footer' => false]);
        wp_add_inline_script('error-explorer', 'window.ErrorExplorerConfig='.$json.';', 'before');
    }

    public static function boot(): void
    {
        if (is_admin()) {
            Settings::register();
        }
        if ('' !== Config::get('public_key')) {
            add_action('wp_enqueue_scripts', [self::class, 'browserScript'], 1);
            add_action('login_enqueue_scripts', [self::class, 'browserScript'], 1);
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
