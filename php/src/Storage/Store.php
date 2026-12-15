<?php

declare(strict_types=1);

namespace ErrorExplorer\Storage;

/**
 * Mémoire partagée entre les requêtes d'un même site : regroupement des signaux (§4.4), liste de blocage (§5)
 * et suspension des envois (§7). Un processus PHP ne vit que le temps d'une requête.
 *
 * @internal
 */
interface Store
{
    /** @return array<mixed>|null */
    public function get(string $key): ?array;

    /**
     * Lit, transforme et réécrit la valeur sous verrou ; $update reçoit null si rien n'est stocké et rend null
     * pour effacer. Rend false si le verrou n'a pas été obtenu à temps ou si le stockage est indisponible :
     * l'appelant se rabat alors sur un comportement sans mémoire.
     *
     * @param callable(array<mixed>|null): (array<mixed>|null) $update
     */
    public function update(string $key, callable $update): bool;

    public function isAvailable(): bool;
}
