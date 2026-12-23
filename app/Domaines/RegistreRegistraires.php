<?php

namespace App\Domaines;

use App\Domaines\Registraires\RegistrairePilote;
use App\Models\Registraire;

class RegistreRegistraires
{
    /** @return array<string, class-string<RegistrairePilote>> */
    public function classes(): array
    {
        $classes = [];

        foreach (config('domaines.pilotes', []) as $classe) {
            $classes[$classe::cle()] = $classe;
        }

        return $classes;
    }

    /** @return array<string, string> */
    public function champsRequis(string $cle): array
    {
        $classe = $this->classes()[$cle] ?? null;

        return $classe ? $classe::champsRequis() : [];
    }

    public function pour(Registraire $registraire): RegistrairePilote
    {
        $classe = $this->classes()[$registraire->pilote] ?? null;

        if (! $classe) {
            throw new \LogicException("Aucun pilote pour le registraire « {$registraire->pilote} ».");
        }

        return new $classe($registraire);
    }
}
