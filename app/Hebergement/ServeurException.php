<?php

namespace App\Hebergement;

/** Échec d'un appel au serveur, selon ce qu'il faut faire ensuite. */
class ServeurException extends \RuntimeException
{
    /** Le serveur a dit non : recommencer à l'identique échouera. */
    public const REFUS = 'refus';

    /** Pas de réponse claire : l'action a peut-être eu lieu, relire puis reprendre. */
    public const INCERTAIN = 'incertain';

    public function __construct(string $message, public readonly string $nature = self::INCERTAIN)
    {
        parent::__construct(mb_substr($message, 0, 480));
    }
}
