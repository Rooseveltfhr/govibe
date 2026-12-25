<?php

namespace App\Domaines\Registraires;

use App\Models\Registraire;

/**
 * Contrat d'un registraire. Toute méthode peut lever RegistraireException.
 */
interface RegistrairePilote
{
    public function __construct(Registraire $registraire);

    public static function cle(): string;

    /** Faux quand un agent fait lui-même les achats chez le registraire. */
    public static function automatique(): bool;

    /** @return array<string, string> Champ => libellé */
    public static function champsRequis(): array;

    /** Solde du compte revendeur, en USD. */
    public function solde(): float;

    /**
     * @param  array<int, string>  $noms  50 au maximum
     * @return array<string, Disponibilite> Indexé par nom
     */
    public function disponibilites(array $noms): array;

    /**
     * Coûts annuels par extension.
     *
     * @param  array<int, string>  $extensions
     * @return array<string, array{enregistrement: ?float, renouvellement: ?float, transfert: ?float}>
     */
    public function couts(array $extensions): array;

    /** @return array{premium: bool, enregistrement: ?float, renouvellement: ?float, transfert: ?float} */
    public function coutsPour(string $nom, int $annees): array;

    /** Null quand le domaine n'est pas dans notre compte. */
    public function trouver(string $nom): ?InfoDomaine;

    /**
     * Rejouer avec la même clé ne doit pas acheter deux fois.
     *
     * @param  array<string, ?string>  $titulaire
     */
    public function enregistrer(string $nom, int $annees, array $titulaire, string $cleIdempotence): ResultatAchat;

    /** NON idempotent : l'appelant ne doit jamais le rejouer sans avoir relu l'échéance. */
    public function renouveler(string $nom, int $annees): ResultatAchat;

    /**
     * NON idempotent : l'appelant relit l'état du transfert avant de rejouer.
     *
     * @param  array<string, ?string>  $titulaire
     */
    public function transferer(string $nom, string $code, array $titulaire): ResultatAchat;

    /** en_cours · termine · echoue · action_requise, ou null si aucun transfert n'existe. */
    public function etatTransfert(string $nom): ?string;

    public function couperRenouvellementAuto(string $nom): void;

    /** @param array<int, string> $serveurs */
    public function definirServeurs(string $nom, array $serveurs): void;

    public function verrouiller(string $nom): void;

    public function deverrouiller(string $nom): void;

    public function codeTransfert(string $nom): string;

    /** @return array<int, array{id: int, type: string, hote: string, valeur: string, ttl: int, priorite: ?int}> */
    public function enregistrementsDns(string $nom): array;

    /** @param array{type: string, hote: string, valeur: string, ttl: int, priorite: ?int} $donnees */
    public function ajouterDns(string $nom, array $donnees): void;

    public function supprimerDns(string $nom, int $id): void;
}
