<?php

namespace App\Services\Domaines;

use App\Domaines\NomDomaine;
use App\Domaines\Registraires\Disponibilite;
use App\Domaines\Registraires\RegistraireException;
use App\Models\CommandeDomaine;
use App\Models\Domaine;
use App\Models\TarifDomaine;
use App\Support\Marque;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

class RechercheDomaine
{
    /**
     * Cherche le nom demandé, puis le même libellé dans les autres extensions.
     *
     * @return array{demande: ?string, resultats: array<int, array{nom: string, disponible: bool, tarif: TarifDomaine}>, erreur: ?string}
     */
    public function chercher(string $saisie): array
    {
        $tarifs = TarifDomaine::enVente()->keyBy('extension');
        $exact = NomDomaine::lire($saisie, $tarifs->keys()->all());
        $libelle = $exact?->libelle ?? NomDomaine::libelleDepuis($saisie);

        // Le nom demandé en premier ; les autres suivent l'ordre du catalogue.
        $noms = $tarifs->keys()
            ->sortBy(fn ($e) => $e === $exact?->extension ? 0 : 1)
            ->map(fn ($e) => NomDomaine::creer($libelle, $e))
            ->filter()->take(50)->values();

        if ($noms->isEmpty()) {
            return ['demande' => null, 'resultats' => [], 'erreur' => $tarifs->isEmpty()
                ? Marque::courante()->mot('La recherche de domaines n\'est pas ouverte en ce moment.')
                : Marque::courante()->mot('Ce nom n\'est pas valide. Utilisez des lettres, des chiffres et des tirets.')];
        }

        try {
            $etats = $this->disponibilites($noms, $tarifs);
        } catch (RegistraireException $e) {
            Log::warning('Recherche de domaine impossible', ['motif' => $e->getMessage()]);

            return ['demande' => (string) $noms->first(), 'resultats' => [],
                'erreur' => Marque::courante()->mot('La vérification est indisponible pour le moment. Réessayez dans quelques minutes.')];
        }

        // Le registraire d'une extension est en panne : les autres se vendent.
        $illisibles = $noms->reject(fn ($n) => isset($etats[(string) $n]))->map(fn ($n) => (string) $n);
        $noms = $noms->filter(fn ($n) => isset($etats[(string) $n]))->values();
        $pris = $noms->groupBy(fn ($n) => $tarifs[$n->extension]->registraire->environnement)
            ->flatMap(fn ($lot, $env) => $this->dejaPris($lot->map(fn ($n) => (string) $n)->all(), $env))->all();

        return [
            'demande' => $exact ? (string) $exact : null,
            'resultats' => $noms->map(fn (NomDomaine $n) => [
                'nom' => (string) $n,
                'disponible' => ! in_array((string) $n, $pris, true)
                    && $this->vendable($etats[(string) $n] ?? null, $tarifs[$n->extension]),
                'tarif' => $tarifs[$n->extension],
            ])->all(),
            'erreur' => $illisibles->isEmpty() ? null
                : Marque::courante()->mot('Nous n\'avons pas pu vérifier :noms en ce moment. Réessayez dans quelques minutes.', ['noms' => $illisibles->implode(', ')]),
        ];
    }

    /** Ce nom précis peut-il être commandé maintenant ? Lève RegistraireException. */
    public function estCommandable(NomDomaine $nom, TarifDomaine $tarif): bool
    {
        if ($this->dejaPris([(string) $nom], $tarif->registraire->environnement) !== []) {
            return false;
        }

        $etats = $tarif->registraire->api()->disponibilites([(string) $nom]);

        return $this->vendable($etats[(string) $nom] ?? null, $tarif);
    }

    /**
     * Un nom « premium » coûte parfois des milliers de dollars au tarif d'un
     * nom ordinaire : il n'est jamais vendu en ligne. Même refus si le coût
     * réel dépasse le prix affiché.
     */
    public function vendable(?Disponibilite $etat, TarifDomaine $tarif): bool
    {
        return $etat !== null
            && $etat->disponible
            && ! $etat->premium
            && ($etat->cout === null || $etat->cout <= $tarif->prix('enregistrement'));
    }

    /**
     * @param  array<int, string>  $noms
     * @return array<int, string>
     */
    private function dejaPris(array $noms, string $environnement): array
    {
        return Domaine::occupant($environnement)->whereIn('nom', $noms)->pluck('nom')
            ->merge(CommandeDomaine::reservantes()->where('environnement', $environnement)->whereIn('nom', $noms)->pluck('nom'))
            ->unique()->values()->all();
    }

    /**
     * @param  Collection<int, NomDomaine>  $noms
     * @param  Collection<string, TarifDomaine>  $tarifs
     * @return array<string, Disponibilite>
     */
    private function disponibilites(Collection $noms, Collection $tarifs): array
    {
        $etats = [];
        $panne = null;

        foreach ($noms->groupBy(fn ($n) => $tarifs[$n->extension]->registraire_id) as $id => $lot) {
            $liste = $lot->map(fn ($n) => (string) $n)->all();
            $cle = 'domaines:recherche:'.$id.':'.md5(implode(',', $liste));

            // Tableaux simples en cache : une classe sérialisée casserait les
            // entrées existantes au prochain déploiement.
            $donnees = Cache::get($cle);

            if ($donnees === null) {
                $registraire = $tarifs[$lot->first()->extension]->registraire;

                try {
                    // Le quota est celui d'une API : un registre manuel n'en a pas.
                    if (! $registraire->estManuel()
                        && ! RateLimiter::attempt('domaines:recherche', config('domaines.recherches_par_heure'), fn () => true, 3600)) {
                        throw new RegistraireException('Quota horaire de recherche atteint.', RegistraireException::TEMPORAIRE);
                    }

                    $reponse = $registraire->api()->disponibilites($liste);
                } catch (RegistraireException $e) {
                    Log::warning('Recherche de domaine impossible', ['motif' => $e->getMessage()]);
                    $panne = $e;

                    continue;
                }

                $donnees = array_map(
                    fn (Disponibilite $d) => [$d->nom, $d->disponible, $d->premium, $d->cout],
                    array_values($reponse),
                );
                Cache::put($cle, $donnees, 60);
            }

            foreach ($donnees as $d) {
                $etats[$d[0]] = new Disponibilite(...$d);
            }
        }

        if ($etats === [] && $panne) {
            throw $panne;
        }

        return $etats;
    }
}
