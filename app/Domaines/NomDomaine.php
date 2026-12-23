<?php

namespace App\Domaines;

use Illuminate\Support\Str;

/**
 * Un nom de domaine valide : un libellé et une extension que GOVIBE vend.
 *
 * Tout ce qui part vers le registraire passe par ici. Le nom entre dans l'URL
 * de l'API : le construire à partir d'une saisie non contrôlée permettrait de
 * viser une autre ressource du compte.
 */
final class NomDomaine
{
    private function __construct(
        public readonly string $libelle,
        public readonly string $extension,
    ) {}

    public function __toString(): string
    {
        return $this->libelle.'.'.$this->extension;
    }

    /** Null si le libellé est invalide. */
    public static function creer(string $libelle, string $extension): ?self
    {
        // « xn-- » est réservé aux noms accentués encodés, que le registraire
        // n'accepte qu'avec une déclaration de langue : non pris en charge.
        if (! preg_match('/^(?!..--)[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $libelle)) {
            return null;
        }

        return new self($libelle, $extension);
    }

    /**
     * Lit un nom complet, dont l'extension fait partie de celles proposées.
     *
     * @param  array<int, string>  $extensions
     */
    public static function lire(string $saisie, array $extensions): ?self
    {
        $saisie = self::nettoyer($saisie);

        // La plus longue d'abord : « exemple.com.do » ne doit pas être compris
        // comme une extension « do ».
        usort($extensions, fn ($a, $b) => strlen($b) <=> strlen($a));

        foreach ($extensions as $extension) {
            if (str_ends_with($saisie, '.'.$extension)) {
                return self::creer(substr($saisie, 0, -strlen($extension) - 1), $extension);
            }
        }

        return null;
    }

    /** Le libellé à essayer avec chaque extension : « Boutik Marie » → boutikmarie. */
    public static function libelleDepuis(string $saisie): string
    {
        $libelle = preg_replace('/[^a-z0-9-]/', '', explode('.', self::nettoyer($saisie))[0]);

        return trim(substr($libelle, 0, 63), '-');
    }

    /** Sans protocole, sans www, sans chemin, sans accent, en minuscules. */
    private static function nettoyer(string $saisie): string
    {
        $saisie = mb_strtolower(trim(mb_substr($saisie, 0, 300)));
        $saisie = preg_replace('#^[a-z][a-z0-9+.\-]*://#', '', $saisie);
        $saisie = preg_split('#[/?\#:]#', $saisie)[0];
        $saisie = preg_replace('/^www\./', '', $saisie);

        return strtolower(trim(Str::ascii($saisie), " .\t"));
    }
}
