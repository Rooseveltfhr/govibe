<?php

namespace Tests\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/** Un DirectAdmin en mémoire, qui garde ses comptes comme le vrai. */
class FauxDirectAdmin
{
    /** @var array<string, array<string, string>> */
    public array $comptes = [];

    /** @var array<int, string> */
    public array $forfaits = ['start', 'business'];

    /** @var array<int, string> Commandes d'écriture reçues */
    public array $ecritures = [];

    /** Panne : « coupure », « acces », « page », ou un refus. */
    public ?string $panne = null;

    /** L'action a lieu, la réponse se perd. */
    public bool $perdreReponse = false;

    /** La clé n'a pas le droit de lire un compte. */
    public bool $lectureRefusee = false;

    public ?\Closure $aLecture = null;

    /** Ce qui se passe ailleurs pendant une création. */
    public ?\Closure $pendant = null;

    public static function brancher(): self
    {
        $faux = new self;
        Http::fake(['serveur.exemple.com:2222/*' => fn (Request $r) => $faux->repondre($r)]);

        return $faux;
    }

    private function repondre(Request $r)
    {
        if ($this->panne === 'coupure') {
            throw new ConnectionException('coupure');
        }

        if ($this->panne === 'acces' || ! $r->hasHeader('Authorization', 'Basic '.base64_encode('voadix:cle-secrete'))) {
            return Http::response('<html>login</html>', 401);
        }

        if ($this->panne === 'page') {
            return Http::response('<html>entretien</html>');
        }

        $commande = basename(parse_url($r->url(), PHP_URL_PATH));
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
        $d = $r->data();
        $this->aLecture && ($this->aLecture)();

        if ($r->method() === 'POST') {
            $this->ecritures[] = $commande;
        }

        if ($r->method() === 'POST' && $this->panne) {
            return $this->refus($this->panne);
        }

        $reponse = match ($commande) {
            'CMD_API_PACKAGES_USER' => Http::response(['list' => $this->forfaits]),
            'CMD_API_SHOW_RESELLER_IPS' => Http::response('list[]=203.0.113.7'),
            'CMD_API_SHOW_USERS' => Http::response(['list' => array_keys($this->comptes)]),
            'CMD_API_SHOW_USER_CONFIG' => $this->lectureRefusee ? $this->refus('Permission denied') : (isset($this->comptes[$q['user']])
                ? Http::response($this->comptes[$q['user']]) : $this->refus('Unable to show user')),
            'CMD_API_ACCOUNT_USER' => $this->creer($d),
            'CMD_API_SELECT_USERS' => $this->basculer($d),
        };

        if ($r->method() === 'POST' && $this->perdreReponse) {
            $this->perdreReponse = false;
            throw new ConnectionException('réponse perdue');
        }

        return $reponse;
    }

    private function creer(array $d)
    {
        if (isset($this->comptes[$d['username']]) || in_array($d['domain'], array_column($this->comptes, 'domain'), true)) {
            return $this->refus('That user or domain already exists');
        }

        if (! in_array($d['package'], $this->forfaits, true) || $d['passwd'] !== $d['passwd2'] || ! preg_match('/^[a-z][a-z0-9]{3,7}$/', $d['username'])) {
            return $this->refus('Cannot create account');
        }

        $this->comptes[$d['username']] = ['username' => $d['username'], 'domain' => $d['domain'], 'package' => $d['package'], 'suspended' => 'no', 'passwd' => $d['passwd']];

        $this->pendant && ($this->pendant)();

        return Http::response(['error' => '0', 'text' => 'Account Created', 'details' => '']);
    }

    /** Comme les anciennes versions : la commande inverse l'état. */
    private function basculer(array $d)
    {
        $u = &$this->comptes[$d['select0']];
        $u['suspended'] = $u['suspended'] === 'yes' ? 'no' : 'yes';

        return Http::response('error=0&text=Success&details=');
    }

    private function refus(string $texte)
    {
        return Http::response(['error' => '1', 'text' => 'Error', 'details' => $texte]);
    }
}
