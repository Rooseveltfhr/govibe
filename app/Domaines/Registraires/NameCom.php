<?php

namespace App\Domaines\Registraires;

use App\Models\Registraire;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * name.com, API Core v1 (spécification OpenAPI 1.36).
 *
 * Deux particularités de cette API commandent tout le reste : la création d'un
 * domaine accepte une clé d'idempotence, mais ni le renouvellement ni le
 * transfert n'en ont. Un renouvellement renvoyé après un délai dépassé
 * achèterait donc une seconde année.
 */
class NameCom implements RegistrairePilote
{
    public function __construct(private Registraire $registraire) {}

    public static function cle(): string
    {
        return 'namecom';
    }

    public static function automatique(): bool
    {
        return true;
    }

    public static function champsRequis(): array
    {
        return [
            'utilisateur' => 'Nom d\'utilisateur API (finit par -test en mode test)',
            'jeton' => 'Jeton API',
        ];
    }

    public function solde(): float
    {
        return (float) $this->appeler('GET', '/accountinfo/balance')->json('balance');
    }

    public function disponibilites(array $noms): array
    {
        if ($noms === []) {
            return [];
        }

        $reponse = $this->appeler('POST', '/domains:checkAvailability', [
            'domainNames' => array_values($noms),
            // Écarte les noms en revente ou expirants : leur prix change sans
            // cesse et la livraison dépend d'un tiers.
            'purchaseType' => 'registration',
        ]);

        $resultats = [];

        foreach ($reponse->json('results') ?? [] as $r) {
            $nom = strtolower((string) ($r['domainName'] ?? ''));

            $resultats[$nom] = new Disponibilite(
                $nom,
                ($r['purchasable'] ?? false) === true
                    && ($r['purchaseType'] ?? 'registration') === 'registration',
                (bool) ($r['premium'] ?? false),
                isset($r['purchasePrice']) ? (float) $r['purchasePrice'] : null,
            );
        }

        return $resultats;
    }

    public function couts(array $extensions): array
    {
        $couts = [];

        foreach (array_chunk(array_values($extensions), 25) as $lot) {
            // L'API attend « tlds=com&tlds=net », et non la forme « tlds[0]= »
            // que produirait http_build_query.
            $requete = implode('&', array_map(fn ($e) => 'tlds='.rawurlencode($e), $lot));
            $reponse = $this->appeler('GET', '/tldpricing?perPage=25&duration=1&'.$requete);

            foreach ($reponse->json('pricing') ?? [] as $p) {
                $couts[strtolower((string) $p['tld'])] = [
                    'enregistrement' => $this->prix($p['registrationPrice'] ?? null),
                    'renouvellement' => $this->prix($p['renewalPrice'] ?? null),
                    'transfert' => $this->prix($p['transferInPrice'] ?? null),
                ];
            }
        }

        return $couts;
    }

    public function coutsPour(string $nom, int $annees): array
    {
        $r = $this->appeler('GET', "/domains/{$nom}:getPricing?years={$annees}")->json();

        return [
            'premium' => (bool) ($r['premium'] ?? false),
            'enregistrement' => $this->prix($r['purchasePrice'] ?? null),
            'renouvellement' => $this->prix($r['renewalPrice'] ?? null),
            'transfert' => $this->prix($r['transferPrice'] ?? null),
        ];
    }

    public function trouver(string $nom): ?InfoDomaine
    {
        $reponse = $this->appeler('GET', "/domains/{$nom}", accepter: [404]);

        return $reponse->status() === 404 ? null : $this->info($reponse->json());
    }

    public function enregistrer(string $nom, int $annees, array $titulaire, string $cleIdempotence): ResultatAchat
    {
        return $this->achat($this->appeler('POST', '/domains', [
            'domain' => [
                'domainName' => $nom,
                // Le renouvellement se fait quand le client a payé, jamais
                // tout seul sur le solde de GOVIBE.
                'autorenewEnabled' => false,
                'privacyEnabled' => true,
                'contacts' => $this->contacts($titulaire),
            ],
            'years' => $annees,
        ], ['X-Idempotency-Key' => $cleIdempotence]));
    }

    public function renouveler(string $nom, int $annees): ResultatAchat
    {
        return $this->achat($this->appeler('POST', "/domains/{$nom}:renew", ['years' => $annees]));
    }

    public function transferer(string $nom, string $code, array $titulaire): ResultatAchat
    {
        return $this->achat($this->appeler('POST', '/transfers', [
            'domainName' => $nom,
            'authCode' => $code,
            'privacyEnabled' => true,
            'contacts' => $this->contacts($titulaire),
        ]));
    }

    public function etatTransfert(string $nom): ?string
    {
        $reponse = $this->appeler('GET', "/transfers/{$nom}", accepter: [404]);

        if ($reponse->status() === 404) {
            return null;
        }

        return match ($reponse->json('status')) {
            'completed' => 'termine',
            'failed', 'canceled', 'canceled_pending_refund' => 'echoue',
            'pending_new_auth_code', 'pending_unlock', 'rejected' => 'action_requise',
            default => 'en_cours',
        };
    }

    public function couperRenouvellementAuto(string $nom): void
    {
        $this->appeler('POST', "/domains/{$nom}:disableAutorenew", []);
    }

    public function definirServeurs(string $nom, array $serveurs): void
    {
        $this->appeler('POST', "/domains/{$nom}:setNameservers", ['nameservers' => array_values($serveurs)]);
    }

    public function verrouiller(string $nom): void
    {
        $this->appeler('POST', "/domains/{$nom}:lock", []);
    }

    public function deverrouiller(string $nom): void
    {
        $this->appeler('POST', "/domains/{$nom}:unlock", []);
    }

    public function codeTransfert(string $nom): string
    {
        return (string) $this->appeler('GET', "/domains/{$nom}:getAuthCode")->json('authCode');
    }

    public function enregistrementsDns(string $nom): array
    {
        $lignes = $this->appeler('GET', "/domains/{$nom}/records?perPage=500")->json('records') ?? [];

        return array_map(fn ($r) => [
            'id' => (int) $r['id'],
            'type' => (string) ($r['type'] ?? ''),
            'hote' => filled($r['host'] ?? null) ? $r['host'] : '@',
            'valeur' => (string) ($r['answer'] ?? ''),
            'ttl' => (int) ($r['ttl'] ?? 300),
            'priorite' => isset($r['priority']) ? (int) $r['priority'] : null,
        ], $lignes);
    }

    public function ajouterDns(string $nom, array $donnees): void
    {
        $corps = [
            'type' => $donnees['type'],
            'host' => $donnees['hote'] === '@' ? '' : $donnees['hote'],
            'answer' => $donnees['valeur'],
            'ttl' => $donnees['ttl'],
        ];

        if ($donnees['type'] === 'MX') {
            $corps['priority'] = (int) $donnees['priorite'];
        }

        $this->appeler('POST', "/domains/{$nom}/records", $corps);
    }

    public function supprimerDns(string $nom, int $id): void
    {
        $this->appeler('DELETE', "/domains/{$nom}/records/{$id}");
    }

    // ── Interne ──────────────────────────────────────────

    /**
     * @param  array<string, string>  $entetes
     * @param  array<int, int>  $accepter  Codes d'erreur que l'appelant interprète
     */
    private function appeler(
        string $methode,
        string $chemin,
        ?array $corps = null,
        array $entetes = [],
        array $accepter = [],
    ): Response {
        $cles = $this->registraire->identifiants ?? [];

        $requete = Http::withBasicAuth($cles['utilisateur'] ?? '', $cles['jeton'] ?? '')
            ->acceptJson()
            ->withHeaders($entetes)
            ->connectTimeout(10)
            ->timeout(45);

        if ($corps !== null) {
            // (object) : une action sans paramètre exige « {} », et PHP
            // sérialiserait un tableau vide en « [] ».
            $requete = $requete->withBody(json_encode((object) $corps, JSON_THROW_ON_ERROR), 'application/json');
        }

        try {
            $reponse = $requete->send($methode, $this->base().'/core/v1'.$chemin);
        } catch (ConnectionException) {
            throw new RegistraireException('name.com ne répond pas.', RegistraireException::INCERTAIN);
        }

        if ($reponse->successful() || in_array($reponse->status(), $accepter, true)) {
            return $reponse;
        }

        $detail = trim($reponse->json('message').' '.(is_string($reponse->json('details')) ? $reponse->json('details') : ''));

        throw new RegistraireException(
            mb_substr("name.com ({$reponse->status()}) : ".($detail ?: 'erreur sans détail'), 0, 400),
            match (true) {
                $reponse->status() === 429 => RegistraireException::TEMPORAIRE,
                $reponse->serverError() => RegistraireException::INCERTAIN,
                default => RegistraireException::REFUS,
            },
            $reponse->status(),
        );
    }

    private function base(): string
    {
        return rtrim(config($this->registraire->environnement === 'production'
            ? 'domaines.namecom.base_production'
            : 'domaines.namecom.base_test'), '/');
    }

    private function prix(mixed $valeur): ?float
    {
        return $valeur === null ? null : (float) $valeur;
    }

    private function achat(Response $reponse): ResultatAchat
    {
        $domaine = $reponse->json('domain');

        return new ResultatAchat(
            $reponse->json('order') !== null ? (string) $reponse->json('order') : null,
            $this->prix($reponse->json('totalPaid')),
            is_array($domaine) ? $this->info($domaine) : null,
        );
    }

    private function info(array $d): InfoDomaine
    {
        return new InfoDomaine(
            strtolower((string) ($d['domainName'] ?? '')),
            filled($d['expireDate'] ?? null) ? Carbon::parse($d['expireDate'])->utc() : null,
            array_values($d['nameservers'] ?? []),
            (bool) ($d['locked'] ?? false),
            (bool) ($d['autorenewEnabled'] ?? false),
        );
    }

    /**
     * Le client est titulaire dans les quatre rôles : un rôle omis prendrait
     * les coordonnées de GOVIBE, et le domaine doit lui appartenir.
     */
    private function contacts(array $t): array
    {
        $contact = array_filter([
            'firstName' => $t['prenom'],
            'lastName' => $t['nom'],
            'companyName' => $t['organisation'] ?? null,
            'address1' => $t['adresse'],
            'city' => $t['ville'],
            'state' => $t['region'],
            'zip' => $t['code_postal'],
            'country' => $t['pays'],
            'email' => $t['email'],
            'phone' => $t['telephone'],
        ], 'filled');

        return array_fill_keys(['registrant', 'admin', 'tech', 'billing'], $contact);
    }
}
