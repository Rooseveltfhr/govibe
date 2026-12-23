<?php

namespace Tests\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * Un name.com en mémoire, qui garde son état comme le vrai.
 *
 * Les pannes qui comptent sont celles où l'achat a eu lieu sans que la réponse
 * arrive : `perdreReponse` achète, puis coupe la connexion.
 */
class FauxNameCom
{
    /** @var array<string, array<string, mixed>> */
    public array $domaines = [];

    /** @var array<string, string> */
    public array $transferts = [];

    /** @var array<int, array<string, mixed>> */
    public array $dns = [];

    /** @var array<int, string> Achats réellement débités */
    public array $achats = [];

    /** @var array<int, string> Noms déjà pris ailleurs */
    public array $pris = [];

    /** @var array<string, int|string> Motif d'URL => code HTTP, ou « coupure » */
    public array $pannes = [];

    public bool $perdreReponse = false;

    public bool $premium = false;

    public float $cout = 13.99;

    public float $coutRenouvellement = 21.99;

    public float $solde = 500;

    private array $idempotence = [];

    public static function brancher(): self
    {
        $faux = new self;
        Http::fake(fn (Request $r) => $faux->repondre($r));

        return $faux;
    }

    private function repondre(Request $r)
    {
        $url = $r->url();

        if (! str_contains($url, 'name.com')) {
            return Http::response([], 200);
        }

        foreach ($this->pannes as $motif => $panne) {
            if (preg_match($motif, $r->method().' '.$url)) {
                if ($panne === 'coupure') {
                    throw new ConnectionException('timeout');
                }

                return Http::response(['message' => 'erreur simulée'], $panne);
            }
        }

        $chemin = explode('/core/v1', parse_url($url, PHP_URL_PATH))[1];
        $cle = $r->method().' '.$chemin;

        if ($cle === 'GET /accountinfo/balance') {
            return Http::response(['balance' => $this->solde]);
        }

        if ($cle === 'GET /tldpricing') {
            preg_match_all('/tlds=([a-z.]+)/', $url, $m);

            return Http::response(['pricing' => array_map(fn ($t) => [
                'tld' => $t, 'duration' => 1, 'registrationPrice' => $this->cout,
                'renewalPrice' => $this->coutRenouvellement, 'transferInPrice' => $this->cout,
            ], $m[1])]);
        }

        if ($cle === 'POST /domains:checkAvailability') {
            return Http::response(['results' => array_map(fn ($n) => [
                'domainName' => $n, 'purchaseType' => 'registration',
                'purchasable' => ! in_array($n, $this->pris, true) && ! isset($this->domaines[$n]),
                'premium' => $this->premium, 'purchasePrice' => $this->cout,
            ], $r['domainNames'])]);
        }

        if ($cle === 'POST /domains') {
            $jeton = $r->header('X-Idempotency-Key')[0];

            if (! isset($this->idempotence[$jeton])) {
                $nom = $r['domain']['domainName'];
                $this->achats[] = "enregistrement {$nom}";
                $this->domaines[$nom] = [
                    'domainName' => $nom, 'expireDate' => now()->addYear()->toIso8601ZuluString(),
                    'nameservers' => ['ns1.name.com', 'ns2.name.com'], 'locked' => true,
                    'autorenewEnabled' => $r['domain']['autorenewEnabled'],
                ];
                $this->idempotence[$jeton] = $nom;
            }

            return $this->achat($this->idempotence[$jeton]);
        }

        if ($cle === 'POST /transfers') {
            $this->achats[] = "transfert {$r['domainName']}";
            $this->transferts[$r['domainName']] = 'pending_transfer';

            return $this->perdreReponse
                ? throw new ConnectionException('timeout')
                : Http::response(['order' => 77, 'totalPaid' => $this->cout, 'transfer' => ['status' => 'pending_transfer']]);
        }

        if (preg_match('#^GET /transfers/(.+)$#', $cle, $m)) {
            return isset($this->transferts[$m[1]])
                ? Http::response(['domainName' => $m[1], 'status' => $this->transferts[$m[1]]])
                : Http::response(['message' => 'Not Found'], 404);
        }

        if (preg_match('#^(\w+) /domains/([^/:]+)(.*)$#', $cle, $m)) {
            return $this->surDomaine($r, $m[1], $m[2], $m[3]);
        }

        return Http::response(['message' => "Route inconnue : {$cle}"], 500);
    }

    private function surDomaine(Request $r, string $methode, string $nom, string $suite)
    {
        if ($suite === ':getPricing') {
            return Http::response(['premium' => $this->premium, 'purchasePrice' => $this->cout,
                'renewalPrice' => $this->coutRenouvellement, 'transferPrice' => $this->cout]);
        }

        if (! isset($this->domaines[$nom])) {
            return Http::response(['message' => 'Not Found'], 404);
        }

        $d = &$this->domaines[$nom];

        switch ($methode.$suite) {
            case 'GET':
                return Http::response($d);
            case 'POST:renew':
                $this->achats[] = "renouvellement {$nom}";
                $d['expireDate'] = Carbon::parse($d['expireDate'])->addYear()->toIso8601ZuluString();

                return $this->achat($nom);
            case 'POST:disableAutorenew': $d['autorenewEnabled'] = false;
                break;
            case 'POST:setNameservers': $d['nameservers'] = $r['nameservers'];
                break;
            case 'POST:lock': $d['locked'] = true;
                break;
            case 'POST:unlock': $d['locked'] = false;
                break;
            case 'GET:getAuthCode':
                return Http::response(['authCode' => 'EPP-7f3k9']);
            case 'GET/records':
                return Http::response(['records' => array_values($this->dns)]);
            case 'POST/records':
                $id = count($this->dns) + 1;
                $this->dns[$id] = ['id' => $id] + $r->data();

                return Http::response($this->dns[$id]);
        }

        if ($methode === 'DELETE') {
            unset($this->dns[(int) basename($suite)]);

            return Http::response(null, 204);
        }

        return Http::response($d);
    }

    private function achat(string $nom)
    {
        if ($this->perdreReponse) {
            throw new ConnectionException('timeout');
        }

        return Http::response(['domain' => $this->domaines[$nom], 'order' => 4242, 'totalPaid' => $this->cout]);
    }
}
