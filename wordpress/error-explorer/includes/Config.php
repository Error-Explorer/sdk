<?php

declare(strict_types=1);

namespace ErrorExplorer\WordPress;

/**
 * Réglages de l'extension. Une constante de wp-config.php l'emporte toujours sur la page de réglages : c'est la place
 * recommandée du secret, hors de la base de données.
 *
 *     define('ERROR_EXPLORER_KEY', 'eek_…');
 *     define('ERROR_EXPLORER_SECRET', 'ees_…');
 */
final class Config
{
    public const OPTION = 'error_explorer';

    /** Réglage => constante de wp-config.php. */
    public const CONSTANTS = [
        'key' => 'ERROR_EXPLORER_KEY',
        'secret' => 'ERROR_EXPLORER_SECRET',
        'public_key' => 'ERROR_EXPLORER_PUBLIC_KEY',
        'endpoint' => 'ERROR_EXPLORER_ENDPOINT',
        'environment' => 'ERROR_EXPLORER_ENVIRONMENT',
        'release' => 'ERROR_EXPLORER_RELEASE',
        'trusted_proxies' => 'ERROR_EXPLORER_TRUSTED_PROXIES',
        'forwarded_header' => 'ERROR_EXPLORER_FORWARDED_HEADER',
    ];

    /** Valeur d'un réglage : la constante si elle est définie, sinon la page de réglages, sinon ''. */
    public static function get(string $name): string
    {
        if (self::fromConstant($name)) {
            $value = constant(self::CONSTANTS[$name]);

            return is_scalar($value) ? trim((string) $value) : '';
        }
        $saved = get_option(self::OPTION, []);

        return is_array($saved) && is_string($saved[$name] ?? null) ? trim($saved[$name]) : '';
    }

    public static function fromConstant(string $name): bool
    {
        return isset(self::CONSTANTS[$name]) && defined(self::CONSTANTS[$name]);
    }

    /**
     * Options passées au SDK PHP.
     *
     * @return array<string, mixed>
     */
    public static function sdkOptions(): array
    {
        $environment = self::get('environment');
        $options = [
            'key' => self::get('key'),
            'secret' => self::get('secret'),
            // wp_get_environment_type() : production, staging, development ou local (WP_ENVIRONMENT_TYPE).
            'environment' => '' !== $environment ? $environment : (function_exists('wp_get_environment_type') ? wp_get_environment_type() : 'production'),
            'project_root' => rtrim(ABSPATH, '/'),
            // Le cœur de WordPress n'est pas « votre code » : les extensions et le thème le sont.
            'in_app_exclude' => ['wp-includes', 'wp-admin', 'vendor'],
            'trusted_proxies' => self::proxies(self::get('trusted_proxies')),
            'forwarded_header' => 'forwarded' === self::get('forwarded_header') ? 'forwarded' : 'x-forwarded-for',
            'sdk_name' => 'error-explorer/wordpress',
            'sdk_version' => ERROR_EXPLORER_PLUGIN_VERSION,
            'storage_dir' => self::storageDir(),
        ];
        foreach (['endpoint', 'release', 'public_key'] as $name) {
            if ('' !== self::get($name)) {
                $options[$name] = self::get($name);
            }
        }

        return $options;
    }

    /**
     * Adresses ou plages des proxys de confiance (une par ligne, ou séparées par des virgules).
     *
     * @return list<string>
     */
    public static function proxies(string $text): array
    {
        $out = [];
        foreach (preg_split('/[\s,]+/', $text) ?: [] as $item) {
            $item = trim($item);
            $address = explode('/', $item)[0];
            if ('' !== $item && false !== filter_var($address, FILTER_VALIDATE_IP)) {
                $out[] = $item;
            }
        }

        return array_values(array_unique($out));
    }

    /** Dossier des signaux regroupés et de la liste de blocage, quand APCu manque : hors de la racine web si possible. */
    private static function storageDir(): ?string
    {
        if (defined('WP_CONTENT_DIR') && is_dir(WP_CONTENT_DIR) && is_writable(WP_CONTENT_DIR)) {
            $dir = WP_CONTENT_DIR.'/error-explorer';
            if (is_dir($dir) || @mkdir($dir, 0700)) {
                if (!is_file($dir.'/.htaccess')) {
                    @file_put_contents($dir.'/.htaccess', "Require all denied\nDeny from all\n");
                }
                if (!is_file($dir.'/index.php')) {
                    @file_put_contents($dir.'/index.php', "<?php\n// Silence.\n");
                }

                return $dir;
            }
        }

        return null;
    }
}
