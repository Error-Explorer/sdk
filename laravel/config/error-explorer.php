<?php

// Error Explorer : la clé et le secret viennent de la page du site (« Clé d'envoi »). Le secret reste dans .env.
return [
    'enabled' => env('ERROR_EXPLORER_ENABLED', true),
    'key' => env('ERROR_EXPLORER_KEY', ''),
    'secret' => env('ERROR_EXPLORER_SECRET', ''),
    // Clé publique (eepk_…) du SDK navigateur : @errorExplorer dans le <head> de la mise en page.
    'public_key' => env('ERROR_EXPLORER_PUBLIC_KEY'),
    // Par défaut : celui de Laravel (APP_ENV), « production » pour « prod ».
    'environment' => env('ERROR_EXPLORER_ENVIRONMENT'),
    'release' => env('ERROR_EXPLORER_RELEASE'),
    'commit' => env('ERROR_EXPLORER_COMMIT'),
    // Adresses ou plages des proxys de confiance, séparées par des virgules : les mêmes que TrustProxies.
    'trusted_proxies' => env('ERROR_EXPLORER_TRUSTED_PROXIES', ''),
    'forwarded_header' => env('ERROR_EXPLORER_FORWARDED_HEADER', 'x-forwarded-for'),
    // Envoie aussi l'adresse e-mail de la personne connectée.
    'send_pii' => env('ERROR_EXPLORER_SEND_PII', false),
    // Requêtes SQL (sans leurs valeurs) et journaux (sans leur contexte) dans le fil d'Ariane.
    'sql_breadcrumbs' => true,
    'log_breadcrumbs' => true,
    'endpoint' => env('ERROR_EXPLORER_ENDPOINT'),
];
