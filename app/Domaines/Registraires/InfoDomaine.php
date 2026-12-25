<?php

namespace App\Domaines\Registraires;

use Illuminate\Support\Carbon;

/** L'état d'un domaine tel que le registraire le connaît. */
final class InfoDomaine
{
    /** @param array<int, string> $serveurs */
    public function __construct(
        public readonly string $nom,
        public readonly ?Carbon $expireLe,
        public readonly array $serveurs = [],
        public readonly bool $verrouille = true,
        public readonly bool $renouvellementAuto = false,
    ) {}
}
