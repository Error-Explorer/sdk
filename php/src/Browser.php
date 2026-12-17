<?php

declare(strict_types=1);

namespace ErrorExplorer;

/**
 * Le script navigateur (SDK `@error-explorer/browser`, embarqué dans resources/) à placer dans le <head> des pages :
 * erreurs JavaScript des visiteurs, avec la clé publique du site. Rien à héberger : le script est écrit dans la page.
 *
 *     <?= ErrorExplorer\ErrorExplorer::browserScript() ?>
 */
final class Browser
{
    public const FILE = __DIR__.'/../resources/error-explorer.min.js';

    /**
     * Les deux balises <script> : la configuration, puis le SDK. Chaîne vide sans clé publique.
     *
     * @param array<string, mixed> $config clé publique, adresse de réception, environnement, version ; et toute option du
     *                                     SDK navigateur (ignoreErrors, inAppOrigins…)
     * @param string|null          $nonce  nonce de la politique de sécurité du contenu (CSP), s'il y en a une
     */
    public static function script(array $config, ?string $nonce = null): string
    {
        $key = $config['key'] ?? null;
        if (!\is_string($key) || 1 !== preg_match('/^eepk_[0-9A-Za-z]{22}$/', $key)) {
            return '';
        }
        $code = @file_get_contents(self::FILE);
        if (false === $code || '' === $code) {
            return '';
        }
        // Jamais de « </script> » ni de commentaire HTML possible dans la configuration écrite dans la page.
        $json = json_encode(array_filter($config, static function ($v): bool {
            return null !== $v && '' !== $v;
        }), \JSON_HEX_TAG | \JSON_HEX_AMP | \JSON_HEX_APOS | \JSON_HEX_QUOT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
        if (false === $json) {
            return '';
        }
        $attr = null === $nonce || '' === $nonce ? '' : ' nonce="'.htmlspecialchars($nonce, \ENT_QUOTES | \ENT_HTML5, 'UTF-8').'"';

        return '<script'.$attr.'>window.ErrorExplorerConfig='.$json.';</script>'
            .'<script'.$attr.'>'.str_replace('</script', '<\/script', $code).'</script>';
    }
}
