<?php
/**
 * Suppression de l'extension : ses réglages et son dossier de travail partent avec elle.
 *
 * @package ErrorExplorer\WordPress
 */

defined('WP_UNINSTALL_PLUGIN') || exit;

delete_option('error_explorer');
$error_explorer_dir = WP_CONTENT_DIR.'/error-explorer';
if (is_dir($error_explorer_dir)) {
    foreach (glob($error_explorer_dir.'/{,.}*', GLOB_BRACE) ?: [] as $error_explorer_file) {
        if (is_file($error_explorer_file)) {
            unlink($error_explorer_file);
        }
    }
    @rmdir($error_explorer_dir);
}
