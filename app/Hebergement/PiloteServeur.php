<?php

namespace App\Hebergement;

/** Ce que VOADIX attend d'un panneau d'hébergement. Tout échec lève ServeurException. */
interface PiloteServeur
{
    /** @return array{forfaits: array<int, string>, ips: array<int, string>} */
    public function inventaire(): array;

    /** @return array{domaine: string, suspendu: bool}|null null si le compte n'existe pas */
    public function compte(string $identifiant): ?array;

    public function creer(string $identifiant, string $motDePasse, string $email, string $domaine, string $forfait): void;

    public function suspendre(string $identifiant): void;

    public function retablir(string $identifiant): void;

    /** Où le client se connecte. */
    public function adressePanneau(): string;
}
