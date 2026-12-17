<?php

declare(strict_types=1);

namespace ErrorExplorer\Symfony\Twig;

use ErrorExplorer\ErrorExplorer;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `{{ error_explorer_script() }}` dans le <head> du gabarit de base : le SDK navigateur, avec la clé publique du site
 * (option public_key). Avec une politique CSP : `{{ error_explorer_script(csp_nonce('script')) }}`.
 */
final class ErrorExplorerExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [
            new TwigFunction('error_explorer_script', static fn (?string $nonce = null): string => ErrorExplorer::browserScript([], $nonce), ['is_safe' => ['html']]),
        ];
    }
}
