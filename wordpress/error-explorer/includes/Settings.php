<?php

declare(strict_types=1);

namespace ErrorExplorer\WordPress;

use ErrorExplorer\Options;
use ErrorExplorer\Storage\MemoryStore;
use ErrorExplorer\Support\Clock;
use ErrorExplorer\Transport\HttpTransport;
use ErrorExplorer\Transport\Sender;

/**
 * Réglages → Error Explorer, au format de l'administration WordPress. Réservé aux administrateurs (manage_options).
 * Le secret n'est jamais réaffiché : un champ laissé vide garde celui qui est enregistré. Une valeur définie dans
 * wp-config.php est montrée en lecture seule.
 */
final class Settings
{
    private const PAGE = 'error-explorer';
    private const TEST = 'error_explorer_test';

    public static function register(): void
    {
        add_action('admin_menu', static function (): void {
            add_options_page('Error Explorer', 'Error Explorer', 'manage_options', self::PAGE, [self::class, 'render']);
        });
        add_action('admin_init', static function (): void {
            register_setting(self::PAGE, Config::OPTION, ['type' => 'array', 'sanitize_callback' => [self::class, 'sanitize'], 'show_in_rest' => false]);
        });
        add_action('admin_post_'.self::TEST, [self::class, 'test']);
        add_filter('plugin_action_links_'.plugin_basename(ERROR_EXPLORER_PLUGIN_FILE), static function (array $links): array {
            array_unshift($links, '<a href="'.esc_url(admin_url('options-general.php?page='.self::PAGE)).'">'.esc_html__('Réglages', 'error-explorer').'</a>');

            return $links;
        });
        add_action('admin_notices', static function (): void {
            $screen = function_exists('get_current_screen') ? get_current_screen() : null;
            if (null !== $screen && 'plugins' === $screen->id && current_user_can('manage_options') && ('' === Config::get('key') || '' === Config::get('secret'))) {
                echo '<div class="notice notice-warning"><p>'.wp_kses_post(sprintf(
                    /* translators: %s: lien vers les réglages */
                    __('Error Explorer n’est pas encore relié à votre site : <a href="%s">saisissez sa clé et son secret</a>.', 'error-explorer'),
                    esc_url(admin_url('options-general.php?page='.self::PAGE)),
                )).'</p></div>';
            }
        });
    }

    /**
     * Contrôle ce qui est enregistré. Le secret vide garde l'ancien ; un format faux est refusé avec un message.
     *
     * @param mixed $input
     *
     * @return array<string, string>
     */
    public static function sanitize($input): array
    {
        $input = is_array($input) ? $input : [];
        $saved = get_option(Config::OPTION, []);
        $saved = is_array($saved) ? $saved : [];
        $text = static function (string $name) use ($input): string {
            return is_string($input[$name] ?? null) ? trim(sanitize_text_field(wp_unslash($input[$name]))) : '';
        };
        $out = [];

        $key = $text('key');
        if ('' !== $key && 1 !== preg_match('/^eek_[0-9A-Za-z]{22}$/', $key)) {
            add_settings_error(Config::OPTION, 'key', __('L’identifiant de clé commence par « eek_ » suivi de 22 lettres ou chiffres. Copiez-le depuis la page du site dans Error Explorer.', 'error-explorer'));
            $key = is_string($saved['key'] ?? null) ? $saved['key'] : '';
        }
        $out['key'] = $key;

        $secret = $text('secret');
        if ('' === $secret) {
            $secret = is_string($saved['secret'] ?? null) ? $saved['secret'] : '';
        } elseif (1 !== preg_match('/^ees_[0-9A-Za-z]{43}$/', $secret)) {
            add_settings_error(Config::OPTION, 'secret', __('Le secret commence par « ees_ » suivi de 43 lettres ou chiffres. Il n’est affiché qu’une fois dans Error Explorer : créez-en un nouveau s’il est perdu.', 'error-explorer'));
            $secret = is_string($saved['secret'] ?? null) ? $saved['secret'] : '';
        }
        $out['secret'] = $secret;

        $public = $text('public_key');
        if ('' !== $public && 1 !== preg_match('/^eepk_[0-9A-Za-z]{22}$/', $public)) {
            add_settings_error(Config::OPTION, 'public_key', __('La clé publique commence par « eepk_ » suivi de 22 lettres ou chiffres.', 'error-explorer'));
            $public = is_string($saved['public_key'] ?? null) ? $saved['public_key'] : '';
        }
        $out['public_key'] = $public;

        $environment = strtolower($text('environment'));
        $out['environment'] = 1 === preg_match('/^[a-z0-9][a-z0-9._-]{0,63}$/', $environment) ? $environment : '';
        $out['release'] = mb_substr($text('release'), 0, 200);
        $endpoint = esc_url_raw($text('endpoint'), ['https', 'http']);
        $out['endpoint'] = 1 === preg_match('#^https?://[^/?\#]+(/[^?\#]*)?$#', $endpoint) ? rtrim($endpoint, '/') : '';
        $proxies = is_string($input['trusted_proxies'] ?? null) ? sanitize_textarea_field(wp_unslash($input['trusted_proxies'])) : '';
        $out['trusted_proxies'] = implode("\n", Config::proxies($proxies));
        $out['forwarded_header'] = 'forwarded' === $text('forwarded_header') ? 'forwarded' : 'x-forwarded-for';

        return $out;
    }

    /** Teste la clé et le secret : requête signée de la liste de blocage, la plus légère qui les vérifie. */
    public static function test(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Vous n’avez pas le droit de faire cela.', 'error-explorer'), 403);
        }
        check_admin_referer(self::TEST);
        set_transient(self::TEST.'_'.get_current_user_id(), self::check(), 60);
        wp_safe_redirect(admin_url('options-general.php?page='.self::PAGE));
        exit;
    }

    /** @return array{ok: bool, message: string} */
    public static function check(): array
    {
        $options = Options::fromArray(Config::sdkOptions());
        if (!$options->isEnabled()) {
            return ['ok' => false, 'message' => __('La clé ou le secret manque, ou n’a pas le bon format.', 'error-explorer')];
        }
        $sender = new Sender($options, new HttpTransport(3.0, 8.0, 'error-explorer-wordpress/'.ERROR_EXPLORER_PLUGIN_VERSION), new MemoryStore(), new Clock(), static function (): void {
        });
        $response = $sender->get('/v1/blocklist', null);
        if (null !== $response && (200 === $response->status || 304 === $response->status)) {
            $list = json_decode($response->body, true);
            $count = is_array($list) && is_array($list['entries'] ?? null) ? count($list['entries']) : 0;

            return ['ok' => true, 'message' => 0 === $count
                ? __('Connexion vérifiée : clé et secret acceptés. Aucune adresse n’est bloquée pour ce site.', 'error-explorer')
                : sprintf(
                    /* translators: %d: nombre d'adresses bloquées (au moins 1) */
                    _n('Connexion vérifiée : clé et secret acceptés. %d adresse est bloquée pour ce site.', 'Connexion vérifiée : clé et secret acceptés. %d adresses sont bloquées pour ce site.', $count, 'error-explorer'),
                    $count,
                )];
        }

        $status = null === $response ? 0 : $response->status;

        return ['ok' => false, 'message' => 401 === $status
            ? __('Clé ou secret refusé. Vérifiez qu’ils viennent du même site, et que le secret n’a pas été remplacé depuis.', 'error-explorer')
            : (429 === $status
                ? __('Trop d’essais : patientez une minute.', 'error-explorer')
                : (0 === $status
                    ? __('Error Explorer est injoignable depuis ce serveur (pare-feu sortant, DNS ou adresse de réception). Le site fonctionne normalement en attendant.', 'error-explorer')
                    /* translators: %d: code HTTP */
                    : sprintf(__('Réponse inattendue d’Error Explorer (code %d).', 'error-explorer'), $status)))];
    }

    public static function render(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $result = get_transient(self::TEST.'_'.get_current_user_id());
        if (is_array($result)) {
            delete_transient(self::TEST.'_'.get_current_user_id());
        }
        $configured = '' !== Config::get('key') && '' !== Config::get('secret');
        $field = static function (string $name, string $label, string $help, string $type = 'text'): void {
            $locked = Config::fromConstant($name);
            $value = 'secret' === $name ? '' : Config::get($name);
            $id = 'error-explorer-'.$name;
            echo '<tr><th scope="row"><label for="'.esc_attr($id).'">'.esc_html($label).'</label></th><td>';
            if ('textarea' === $type) {
                echo '<textarea id="'.esc_attr($id).'" name="'.esc_attr(Config::OPTION.'['.$name.']').'" rows="3" class="large-text code"'.($locked ? ' disabled' : '').'>'.esc_textarea($value).'</textarea>';
            } else {
                $placeholder = 'secret' === $name && '' !== Config::get('secret') ? ($locked ? '••••••••' : __('Enregistré', 'error-explorer')) : '';
                echo '<input id="'.esc_attr($id).'" type="'.esc_attr($type).'" name="'.esc_attr(Config::OPTION.'['.$name.']').'" value="'.esc_attr($value).'" placeholder="'.esc_attr($placeholder).'" class="regular-text code" autocomplete="off" spellcheck="false"'.($locked ? ' disabled' : '').'>';
            }
            if ($locked) {
                /* translators: %s: nom de la constante */
                echo '<p class="description">'.esc_html(sprintf(__('Défini dans wp-config.php (%s) : modifiez-le là-bas.', 'error-explorer'), Config::CONSTANTS[$name])).'</p>';
            }
            echo '<p class="description">'.wp_kses_post($help).'</p></td></tr>';
        };
        ?>
        <div class="wrap">
            <h1>Error Explorer</h1>
            <p><?php esc_html_e('Suivi des erreurs PHP et détection des attaques de ce site. Les adresses bloquées depuis Error Explorer reçoivent une réponse 403 avant que WordPress ne s’exécute. Si Error Explorer est injoignable, le site fonctionne normalement.', 'error-explorer'); ?></p>
            <?php if (is_array($result)) : ?>
                <div class="notice <?php echo $result['ok'] ? 'notice-success' : 'notice-error'; ?>"><p><?php echo esc_html(is_string($result['message'] ?? null) ? $result['message'] : ''); ?></p></div>
            <?php endif; ?>
            <?php settings_errors(Config::OPTION); ?>

            <h2><?php esc_html_e('État', 'error-explorer'); ?></h2>
            <table class="widefat striped" style="max-width: 760px">
                <tbody>
                    <tr><td style="width: 220px"><?php esc_html_e('Connexion', 'error-explorer'); ?></td><td><?php echo $configured ? esc_html__('Clé et secret saisis : les erreurs et les attaques sont envoyées.', 'error-explorer') : '<strong>'.esc_html__('Pas encore configurée : rien n’est envoyé.', 'error-explorer').'</strong>'; ?></td></tr>
                    <tr><td><?php esc_html_e('Environnement', 'error-explorer'); ?></td><td><code><?php $environment = Config::sdkOptions()['environment'] ?? ''; echo esc_html(is_string($environment) ? $environment : ''); ?></code></td></tr>
                    <?php if ('' === get_option('permalink_structure', '')) : ?>
                        <tr><td><?php esc_html_e('Pages introuvables', 'error-explorer'); ?></td><td><strong><?php esc_html_e('Non détectées :', 'error-explorer'); ?></strong> <?php echo wp_kses_post(sprintf(
                            /* translators: %s: lien vers les réglages des permaliens */
                            __('avec les liens « simples », WordPress répond la page d’accueil à toute adresse, et les scans de fichiers sensibles passent inaperçus. <a href="%s">Choisissez une autre structure de liens</a>.', 'error-explorer'),
                            esc_url(admin_url('options-permalink.php')),
                        )); ?></td></tr>
                    <?php endif; ?>
                    <tr><td><?php esc_html_e('Mémoire partagée (APCu)', 'error-explorer'); ?></td><td><?php echo function_exists('apcu_enabled') && apcu_enabled() ? esc_html__('Disponible', 'error-explorer') : esc_html__('Absente : les signaux sont regroupés dans wp-content/error-explorer, protégé du web.', 'error-explorer'); ?></td></tr>
                </tbody>
            </table>
            <?php if ($configured) : ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-top: 12px">
                    <input type="hidden" name="action" value="<?php echo esc_attr(self::TEST); ?>">
                    <?php wp_nonce_field(self::TEST); ?>
                    <?php submit_button(__('Tester la connexion', 'error-explorer'), 'secondary', 'submit', false); ?>
                </form>
            <?php endif; ?>

            <form method="post" action="options.php">
                <?php settings_fields(self::PAGE); ?>
                <h2><?php esc_html_e('Clé du site', 'error-explorer'); ?></h2>
                <p><?php esc_html_e('Dans Error Explorer, ouvrez le site puis « Clé d’envoi ». Pour garder le secret hors de la base de données, définissez plutôt ERROR_EXPLORER_KEY et ERROR_EXPLORER_SECRET dans wp-config.php.', 'error-explorer'); ?></p>
                <table class="form-table" role="presentation"><tbody>
                    <?php
                    $field('key', __('Identifiant de clé', 'error-explorer'), __('Commence par <code>eek_</code>.', 'error-explorer'));
        $field('secret', __('Secret', 'error-explorer'), __('Commence par <code>ees_</code>. Il n’est jamais réaffiché ici : laissez le champ vide pour garder celui qui est enregistré.', 'error-explorer'), 'password');
        $field('public_key', __('Clé publique', 'error-explorer'), __('Commence par <code>eepk_</code>. Facultative : avec elle, les erreurs JavaScript des visiteurs remontent aussi. Elle est visible dans le code des pages : ce n’est pas un secret.', 'error-explorer'));
        ?>
                </tbody></table>

                <h2><?php esc_html_e('Options', 'error-explorer'); ?></h2>
                <table class="form-table" role="presentation"><tbody>
                    <?php
        $field('environment', __('Environnement', 'error-explorer'), __('Laissez vide pour reprendre celui de WordPress (WP_ENVIRONMENT_TYPE). Les alertes ne partent que pour <code>production</code>, sauf réglage contraire dans Error Explorer.', 'error-explorer'));
        $field('release', __('Version du site', 'error-explorer'), __('Facultatif. Une erreur résolue qui revient dans une version plus récente est signalée comme régression.', 'error-explorer'));
        $field('trusted_proxies', __('Proxys de confiance', 'error-explorer'), __('Adresses ou plages de votre proxy ou de votre CDN, une par ligne. Sans elles, l’adresse du visiteur est celle de la connexion : derrière un proxy, toutes les requêtes sembleraient venir de lui. N’ajoutez jamais une plage que vous ne contrôlez pas : un visiteur pourrait se faire passer pour un autre.', 'error-explorer'), 'textarea');
        $header = Config::get('forwarded_header');
        ?>
                    <tr><th scope="row"><label for="error-explorer-forwarded_header"><?php esc_html_e('En-tête du proxy', 'error-explorer'); ?></label></th><td>
                        <select id="error-explorer-forwarded_header" name="<?php echo esc_attr(Config::OPTION.'[forwarded_header]'); ?>"<?php echo Config::fromConstant('forwarded_header') ? ' disabled' : ''; ?>>
                            <option value="x-forwarded-for"<?php selected('forwarded' !== $header); ?>>X-Forwarded-For</option>
                            <option value="forwarded"<?php selected('forwarded' === $header); ?>>Forwarded</option>
                        </select>
                        <p class="description"><?php esc_html_e('Celui que pose votre proxy. L’autre n’est jamais lu.', 'error-explorer'); ?></p>
                    </td></tr>
                    <?php $field('endpoint', __('Adresse de réception', 'error-explorer'), __('À laisser vide, sauf indication du support.', 'error-explorer'), 'url'); ?>
                </tbody></table>
                <?php submit_button(); ?>
            </form>
        </div>
        <?php
    }
}
