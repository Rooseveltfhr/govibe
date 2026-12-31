<?php

namespace App\Domaines\Registraires;

use App\Domaines\SondeDns;
use App\Models\Registraire;

/**
 * Registre sans API : un agent y enregistre les noms lui-même (« .ht »).
 *
 * Rien n'est jamais acheté d'ici. La commande réglée va droit à l'équipe, qui
 * la livre en indiquant l'échéance donnée par le registre.
 */
class Manuel implements RegistrairePilote
{
    public function __construct(private Registraire $registraire) {}

    public static function cle(): string
    {
        return 'manuel';
    }

    public static function automatique(): bool
    {
        return false;
    }

    public static function champsRequis(): array
    {
        return [];
    }

    /** Écarte les noms manifestement pris. Les autres restent à confirmer. */
    public function disponibilites(array $noms): array
    {
        $sonde = app(SondeDns::class);
        $etats = [];

        foreach ($noms as $nom) {
            $etats[$nom] = new Disponibilite($nom, ! $sonde->estDelegue($nom));
        }

        return $etats;
    }

    public function solde(): float
    {
        $this->refuser();
    }

    public function couts(array $extensions): array
    {
        $this->refuser();
    }

    public function coutsPour(string $nom, int $annees): array
    {
        $this->refuser();
    }

    public function trouver(string $nom): ?InfoDomaine
    {
        $this->refuser();
    }

    public function enregistrer(string $nom, int $annees, array $titulaire, string $cleIdempotence): ResultatAchat
    {
        $this->refuser();
    }

    public function renouveler(string $nom, int $annees): ResultatAchat
    {
        $this->refuser();
    }

    public function transferer(string $nom, string $code, array $titulaire): ResultatAchat
    {
        $this->refuser();
    }

    public function etatTransfert(string $nom): ?string
    {
        $this->refuser();
    }

    public function couperRenouvellementAuto(string $nom): void
    {
        // Ce registre ne renouvelle rien sans qu'un agent le demande.
    }

    public function definirServeurs(string $nom, array $serveurs): void
    {
        $this->refuser();
    }

    public function verrouiller(string $nom): void
    {
        $this->refuser();
    }

    public function deverrouiller(string $nom): void
    {
        $this->refuser();
    }

    public function codeTransfert(string $nom): string
    {
        $this->refuser();
    }

    public function enregistrementsDns(string $nom): array
    {
        $this->refuser();
    }

    public function ajouterDns(string $nom, array $donnees): void
    {
        $this->refuser();
    }

    public function supprimerDns(string $nom, int $id): void
    {
        $this->refuser();
    }

    private function refuser(): never
    {
        throw new RegistraireException(
            "{$this->registraire->nom} se gère à la main : cette opération n'existe pas en ligne.",
            RegistraireException::REFUS,
        );
    }
}
