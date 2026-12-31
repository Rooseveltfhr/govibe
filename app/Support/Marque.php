<?php

namespace App\Support;

use App\Models\Plan;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * La marque et la langue dans lesquelles on parle au client.
 *
 * Les contrôleurs et services sont communs à GOVIBE et VOADIX : ils demandent
 * ici leurs vues, leurs adresses et leurs phrases. Le français écrit dans le
 * code reste la référence ; GOVIBE le reçoit tel quel.
 */
final class Marque
{
    public function __construct(
        public readonly string $cle = 'govibe',
        public readonly string $langue = 'fr',
    ) {}

    /** Celle de la requête en cours. */
    public static function courante(): self
    {
        $marque = app()->bound('request') ? request()->attributes->get('marque') : null;

        return $marque ?? new self;
    }

    /** Celle sous laquelle une commande a été passée : une tâche de fond n'a pas de requête. */
    public static function de(?Model $commande): self
    {
        return new self($commande?->marque ?? 'govibe', $commande?->langue ?? 'fr');
    }

    public function activer(): void
    {
        request()->attributes->set('marque', $this);

        if ($this->estVoadix()) {
            app()->setLocale($this->langue);
        }
    }

    public function estVoadix(): bool
    {
        // Sans domaine configuré, ses adresses n'existent pas : on retombe sur
        // GOVIBE plutôt que d'échouer à construire un lien.
        return $this->cle === 'voadix' && filled(config('voadix.domaine'));
    }

    public function nom(): string
    {
        return $this->estVoadix() ? 'VOADIX' : 'GOVIBE';
    }

    /** @param array<string, string|int> $valeurs */
    public function mot(string $francais, array $valeurs = []): string
    {
        $phrase = $this->estVoadix()
            ? trans('voadix.messages', [], $this->langue)[$francais] ?? $francais
            : $francais;

        return strtr($phrase, collect($valeurs + ['marque' => $this->nom()])
            ->mapWithKeys(fn ($v, $k) => [':'.$k => (string) $v])->all());
    }

    public function vue(string $nom): string
    {
        return $this->estVoadix() ? 'voadix.'.$nom : $nom;
    }

    public function lien(string $route, mixed $parametres = []): string
    {
        return $this->estVoadix()
            ? route("voadix.{$this->langue}.{$route}", $parametres)
            : self::lienGovibe($route, $parametres);
    }

    /** L'adresse de GOVIBE, où vit l'ERP des deux marques. */
    public static function racineGovibe(): string
    {
        return 'https://'.(config('govibe.domaine_app') ?: config('govibe.domaine_vitrine'));
    }

    /**
     * Lien vers une page de GOVIBE, l'ERP surtout. Pendant une requête VOADIX, route()
     * prendrait l'hôte VOADIX, où ces pages n'existent pas.
     */
    public static function lienGovibe(string $route, mixed $parametres = []): string
    {
        return filled(config('voadix.domaine')) && request()->getHost() === config('voadix.domaine')
            ? self::racineGovibe().route($route, $parametres, false)
            : route($route, $parametres);
    }

    /** La page commerciale d'un service. */
    public function lienService(string $service): string
    {
        if (! $this->estVoadix()) {
            return self::lienGovibe('abonnements.service', Plan::segments()[$service]);
        }

        $adresse = self::adresse($service);

        return match ($adresse) {
            null => $this->lien('home'),
            'domains' => $this->lien('domaines.recherche'),
            default => $this->lien('service', $adresse),
        };
    }

    /** Adresse VOADIX d'un service, ou null s'il n'y est pas vendu. */
    public static function adresse(string $service): ?string
    {
        foreach (config('voadix.familles') as $services) {
            if ($adresse = array_search($service, $services, true)) {
                return $adresse;
            }
        }

        return null;
    }

    public function whatsapp(?string $texte = null): string
    {
        $numero = preg_replace('/\D+/', '', (string) config($this->estVoadix() ? 'voadix.whatsapp' : 'govibe.whatsapp_verification'));

        return "https://wa.me/{$numero}".($texte ? '?text='.rawurlencode($texte) : '');
    }

    /** Les services que vend cette marque : ce que son espace client montre. */
    public function services(): array
    {
        return $this->estVoadix()
            ? collect(config('voadix.familles'))->collapse()->values()->all()
            : array_keys(Plan::services());
    }

    /** « 1 250,50 USD » : la devise est écrite, « $ » étant ambigu en Haïti. */
    public function prix(float|string|null $montant, string $devise): string
    {
        [$decimale, $millier] = ['en' => ['.', ','], 'es' => [',', '.']][$this->langue] ?? [',', "\u{202F}"];
        $montant = (float) $montant;

        return number_format($montant, floor($montant) == $montant ? 0 : 2, $decimale, $millier).' '.$devise;
    }

    /** Mois en toutes lettres hors du français : 03/04 ne se lit pas pareil partout. */
    public function date(?Carbon $date): ?string
    {
        return $this->estVoadix() ? $date?->locale($this->langue)->isoFormat('LL') : $date?->format('d/m/Y');
    }
}
