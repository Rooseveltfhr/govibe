<?php

namespace App\Domaines\Registraires;

final class ResultatAchat
{
    public function __construct(
        public readonly ?string $reference,
        public readonly ?float $cout,
        public readonly ?InfoDomaine $domaine = null,
    ) {}
}
