<?php
/**
 * Plugin Name:       Error Explorer
 * Plugin URI:        https://www.error-explorer.eu
 * Description:       Suivi des erreurs PHP et détection des attaques (force brute, scans, injections) ; applique la liste de blocage décidée dans Error Explorer.
 * Version:           0.1.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Error Explorer
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       error-explorer
 *
 * @package ErrorExplorer\WordPress
 */

defined('ABSPATH') || exit;

define('ERROR_EXPLORER_PLUGIN_VERSION', '0.1.0');
define('ERROR_EXPLORER_PLUGIN_FILE', __FILE__);

// Le SDK PHP est embarqué (lib/) : un site WordPress n'a pas Composer. Si l'application le charge déjà par Composer,
// c'est cette version qui sert.
if (!class_exists('ErrorExplorer\\ErrorExplorer')) {
    spl_autoload_register(static function (string $class): void {
        if (0 !== strpos($class, 'ErrorExplorer\\') || 0 === strpos($class, 'ErrorExplorer\\WordPress\\')) {
            return;
        }
        $file = __DIR__.'/lib/'.str_replace('\\', '/', substr($class, strlen('ErrorExplorer\\'))).'.php';
        if (is_file($file)) {
            require $file;
        }
    });
}
spl_autoload_register(static function (string $class): void {
    if (0 === strpos($class, 'ErrorExplorer\\WordPress\\')) {
        $file = __DIR__.'/includes/'.substr($class, strlen('ErrorExplorer\\WordPress\\')).'.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

// Le plus tôt possible : avant le thème et le traitement de la requête, pour qu'une adresse bloquée reçoive son 403
// sans que WordPress ne s'exécute, et que les erreurs des autres extensions soient vues.
ErrorExplorer\WordPress\Plugin::boot();
