<?php

namespace App\Domaines\Registraires;

/**
 * Échec d'un appel au registraire, classé selon ce qu'on SAIT de l'argent.
 *
 * C'est la seule question qui compte après un achat : a-t-il eu lieu ?
 */
class RegistraireException extends \RuntimeException
{
    /** Refusé : rien n'a été acheté, et recommencer à l'identique échouera. */
    public const REFUS = 'refus';

    /** Pas traité (débit limité) : rien n'a été acheté, réessayer plus tard. */
    public const TEMPORAIRE = 'temporaire';

    /** Aucune réponse exploitable : l'achat a peut-être eu lieu. */
    public const INCERTAIN = 'incertain';

    public function __construct(
        string $message,
        public readonly string $nature,
        public readonly ?int $codeHttp = null,
    ) {
        parent::__construct($message);
    }
}
