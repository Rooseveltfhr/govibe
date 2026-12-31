<?php

namespace App\Support;

use App\Models\PasserellePaiement;
use Illuminate\Support\Str;

/**
 * Les moyens de paiement annoncés aux visiteurs, avec leur logo.
 *
 * Seuls ceux qui servent vraiment à la commande sont annoncés : un logo Visa
 * sans compte pour encaisser les cartes ferait partir le client au moment de
 * payer. Le logo est reconnu dans le nom donné dans l'ERP, donc une passerelle
 * « Visa / Mastercard » fait paraître les deux.
 */
final class LogosPaiement
{
    /** Dans l'ordre d'affichage : les cartes d'abord. */
    private const MOTS = [
        'visa' => ['visa'],
        'mastercard' => ['mastercard'],
        'amex' => ['amex', 'american express'],
        'jcb' => ['jcb'],
        'unionpay' => ['unionpay'],
        'paypal' => ['paypal'],
        'moncash' => ['moncash'],
        'natcash' => ['natcash'],
        'bitcoin' => ['bitcoin', 'btc'],
        'ethereum' => ['ethereum', 'eth'],
        'virement' => [],
    ];

    private const NOMS = [
        'moncash' => 'MonCash', 'natcash' => 'NatCash', 'visa' => 'Visa', 'mastercard' => 'Mastercard',
        'amex' => 'American Express', 'jcb' => 'JCB', 'unionpay' => 'UnionPay', 'paypal' => 'PayPal',
        'bitcoin' => 'Bitcoin', 'ethereum' => 'Ethereum',
    ];

    /**
     * @return array<int, array{nom: string, logo: ?string}> un logo nul s'affiche en toutes lettres
     */
    public static function annonces(): array
    {
        $logos = [];
        $sansLogo = [];

        foreach (PasserellePaiement::public()->get()->reject->est_incomplete as $passerelle) {
            $trouves = self::reconnaitre($passerelle);
            $logos = [...$logos, ...$trouves];

            if ($trouves === []) {
                $sansLogo[] = $passerelle->nom;
            }
        }

        return [
            ...collect(self::MOTS)->keys()->intersect($logos)->map(fn ($cle) => [
                'nom' => self::NOMS[$cle] ?? __('voadix.virement'),
                'logo' => $cle,
            ])->values()->all(),
            ...collect($sansLogo)->unique()->map(fn ($nom) => ['nom' => $nom, 'logo' => null])->values()->all(),
        ];
    }

    /** @return array<int, string> */
    private static function reconnaitre(PasserellePaiement $passerelle): array
    {
        if ($passerelle->type === 'banque') {
            return ['virement'];
        }

        // Entouré d'espaces : « eth » ne doit pas se lire dans un autre mot.
        $nom = ' '.Str::of($passerelle->nom)->ascii()->lower()->replaceMatches('/[^a-z0-9]+/', ' ')->trim().' ';

        return collect(self::MOTS)
            ->filter(fn ($mots) => collect($mots)->contains(fn ($mot) => str_contains($nom, " $mot ")))
            ->keys()->all();
    }
}
