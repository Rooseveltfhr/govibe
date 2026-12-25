<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Sert à un agent un fichier envoyé par un inconnu, sans jamais l'exécuter. */
class PieceJointe
{
    private const AFFICHABLES = [
        'image/jpeg', 'image/png', 'image/webp', 'image/heic', 'image/heif', 'application/pdf',
    ];

    /**
     * Le type enregistré a pu être choisi par l'expéditeur : servi tel quel, un
     * « text/html » ferait exécuter son script dans la session de l'agent.
     * Seuls les types affichables sans risque s'ouvrent en ligne.
     */
    public static function servir(string $chemin, ?string $nom, ?string $type): StreamedResponse
    {
        $affichable = in_array($type, self::AFFICHABLES, true);

        return Storage::response(
            $chemin,
            $nom ?: basename($chemin),
            [
                'Content-Type' => $affichable ? $type : 'application/octet-stream',
                'X-Content-Type-Options' => 'nosniff',
            ],
            $affichable ? 'inline' : 'attachment',
        );
    }
}
