<?php

namespace App\Domaines\Registraires;

final class Disponibilite
{
    public function __construct(
        public readonly string $nom,
        public readonly bool $disponible,
        public readonly bool $premium = false,
        public readonly ?float $cout = null,
    ) {}
}
