<?php

namespace App\Hebergement;

use App\Models\ServeurHebergement;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * DirectAdmin, par son API historique (docs.directadmin.com/developer/api).
 *
 * Elle s'utilise avec un compte Reseller ou Admin et une « login key ». Elle
 * répond 200 même quand elle refuse : c'est le champ « error » qui tranche.
 */
class DirectAdmin implements PiloteServeur
{
    public function __construct(private ServeurHebergement $serveur) {}

    public function inventaire(): array
    {
        return [
            'forfaits' => $this->liste($this->appeler('GET', 'CMD_API_PACKAGES_USER')),
            'ips' => $this->liste($this->appeler('GET', 'CMD_API_SHOW_RESELLER_IPS')),
        ];
    }

    public function compte(string $identifiant): ?array
    {
        $r = $this->appeler('GET', 'CMD_API_SHOW_USER_CONFIG', ['user' => $identifiant]);

        if ($this->erreur($r) !== null || ($r['username'] ?? null) !== $identifiant) {
            // Une erreur ne prouve pas l'absence : un droit manquant y ressemble.
            // C'est la liste des comptes qui le dit.
            if (in_array($identifiant, $this->liste($this->appeler('GET', 'CMD_API_SHOW_USERS')), true)) {
                throw new ServeurException("{$this->serveur->nom} connaît le compte {$identifiant} mais refuse de le montrer.");
            }

            return null;
        }

        return [
            'domaine' => strtolower((string) ($r['domain'] ?? '')),
            // « yes », ou « yes:motif » sur les versions récentes.
            'suspendu' => str_starts_with(strtolower((string) ($r['suspended'] ?? 'no')), 'yes'),
        ];
    }

    public function creer(string $identifiant, string $motDePasse, string $email, string $domaine, string $forfait): void
    {
        $this->exiger($this->appeler('POST', 'CMD_API_ACCOUNT_USER', [
            'action' => 'create', 'add' => 'Submit',
            'username' => $identifiant, 'email' => $email,
            'passwd' => $motDePasse, 'passwd2' => $motDePasse,
            'domain' => $domaine, 'package' => $forfait,
            'ip' => $this->serveur->ip,
            // Notre propre message part, dans la langue du client.
            'notify' => 'no',
        ]));
    }

    public function suspendre(string $identifiant): void
    {
        $this->basculer($identifiant, true);
    }

    public function retablir(string $identifiant): void
    {
        $this->basculer($identifiant, false);
    }

    public function adressePanneau(): string
    {
        return "https://{$this->serveur->hote}:{$this->serveur->port}";
    }

    /**
     * L'état est lu avant et après. Selon la version, la même commande suspend
     * ou inverse l'état : la renvoyer sans lire rouvrirait un compte suspendu.
     */
    private function basculer(string $identifiant, bool $suspendre): void
    {
        $avant = $this->compte($identifiant)
            ?? throw new ServeurException("Le compte {$identifiant} est introuvable sur le serveur.", ServeurException::REFUS);

        if ($avant['suspendu'] === $suspendre) {
            return;
        }

        $this->exiger($this->appeler('POST', 'CMD_API_SELECT_USERS', [
            'location' => 'CMD_SELECT_USERS',
            'suspend' => $suspendre ? 'Suspend' : 'Unsuspend',
            'select0' => $identifiant,
        ]));

        if (($this->compte($identifiant)['suspendu'] ?? null) !== $suspendre) {
            throw new ServeurException("Le serveur n'a pas ".($suspendre ? 'suspendu' : 'rouvert')." le compte {$identifiant}.");
        }
    }

    /** @param array<string, string> $donnees */
    private function appeler(string $methode, string $commande, array $donnees = []): array
    {
        $url = $this->adressePanneau()."/{$commande}?json=yes";

        try {
            $requete = Http::withBasicAuth($this->serveur->utilisateur, (string) $this->serveur->cle)
                // Une redirection mène à la page de connexion, jamais à la réponse.
                ->withoutRedirecting()->connectTimeout(10)->timeout(60);
            $reponse = $methode === 'GET'
                ? $requete->get($url.($donnees ? '&'.http_build_query($donnees) : ''))
                : $requete->asForm()->post($url, $donnees);
        } catch (ConnectionException) {
            throw new ServeurException("{$this->serveur->nom} ne répond pas.");
        }

        if (in_array($reponse->status(), [401, 403], true)) {
            throw new ServeurException("{$this->serveur->nom} refuse nos accès. Vérifiez l'identifiant, la login key et les commandes qu'elle autorise.");
        }

        $corps = trim($reponse->body());
        $json = json_decode($corps, true);

        if (is_array($json) && $reponse->successful()) {
            return $json;
        }

        // Une page HTML n'est pas une réponse : panne, ou écran de connexion.
        if (! $reponse->successful() || str_starts_with($corps, '<')) {
            throw new ServeurException("{$this->serveur->nom} a donné une réponse illisible (code {$reponse->status()}).");
        }

        // Anciennes versions : « error=0&text=… », avec des entités HTML.
        parse_str(html_entity_decode($corps), $valeurs);

        return $valeurs;
    }

    private function exiger(array $r): void
    {
        if (! array_key_exists('error', $r) && ! array_key_exists('success', $r)) {
            throw new ServeurException("{$this->serveur->nom} n'a pas confirmé l'action.");
        }

        if (($motif = $this->erreur($r)) !== null) {
            throw new ServeurException($motif, ServeurException::REFUS);
        }
    }

    private function erreur(array $r): ?string
    {
        $code = $r['error'] ?? 0;

        if (in_array($code, [0, '0', '', false, null], true)) {
            return null;
        }

        $textes = array_filter([$r['text'] ?? null, $r['details'] ?? null, $r['result'] ?? null, is_numeric($code) || $code === true ? null : $code], 'is_string');

        return trim(preg_replace('/\s+/', ' ', strip_tags(implode(' ', array_unique($textes))))) ?: 'Refus du serveur, sans explication.';
    }

    /** @return array<int, string> */
    private function liste(array $r): array
    {
        if (($motif = $this->erreur($r)) !== null) {
            throw new ServeurException($motif, ServeurException::REFUS);
        }

        $lignes = $r['list'] ?? $r;

        // Une forme inconnue n'est pas une liste vide.
        if (! is_array($lignes) || ! array_is_list($lignes)) {
            throw new ServeurException("{$this->serveur->nom} a donné une liste illisible.");
        }

        return array_values(array_filter($lignes, 'is_string'));
    }
}
