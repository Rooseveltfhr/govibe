@extends('erp.layouts.app')
@section('title', 'Hébergement')
@section('page-title', 'Hébergement')
@section('page-subtitle', 'Serveurs DirectAdmin et comptes des clients')

@section('content')
@include('erp.domaines._messages')
@php
    $champ = 'border border-gray-200 rounded-xl px-3 py-2 text-sm dark:bg-slate-700 dark:border-slate-600 dark:text-gray-200';
    $second = 'inline-flex items-center gap-1 rounded-xl border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:border-gray-400 dark:border-slate-600 dark:text-gray-200';
@endphp

@if ($plans->isEmpty())
    <div class="mb-4 rounded-xl px-4 py-3 text-sm bg-amber-50 text-amber-700 border border-amber-200 dark:bg-amber-900/20 dark:text-amber-400 dark:border-amber-800">
        Aucun plan n'est relié à un forfait DirectAdmin : rien ne se crée tout seul. <a href="{{ route('erp.abonnements.plans') }}" class="underline">Ouvrir le catalogue</a>
    </div>
@endif

<div class="content-card mb-6">
    <div class="flex flex-wrap gap-3 items-center justify-between px-5 py-4 border-b border-gray-100 dark:border-slate-700">
        <span class="font-semibold text-gray-800 dark:text-gray-100">Comptes</span>
        <form method="GET" class="flex gap-2">
            <select name="statut" aria-label="Statut" class="{{ $champ }}"><option value="">Tous les statuts</option>
                @foreach (\App\Models\CompteHebergement::statuts() as $v => $l)<option value="{{ $v }}" @selected(request('statut') === $v)>{{ $l }}</option>@endforeach</select>
            <button class="{{ $second }}">Filtrer</button>
        </form>
    </div>
    <div class="overflow-x-auto"><table class="w-full text-sm">
        <thead><tr class="border-b border-gray-100 dark:border-slate-700 text-xs text-gray-400">
            <th class="px-5 py-3 text-left font-semibold">Domaine</th><th class="px-4 py-3 text-left font-semibold">Client</th>
            <th class="px-4 py-3 text-left font-semibold">Serveur</th><th class="px-4 py-3 text-left font-semibold">Statut</th><th class="px-4 py-3"></th></tr></thead>
        <tbody class="divide-y divide-gray-50 dark:divide-slate-700/60">
            @forelse ($comptes as $c)
                <tr>
                    <td class="px-5 py-3 font-semibold text-gray-800 dark:text-gray-100">{{ $c->domaine ?: 'À préciser' }}<div class="text-xs font-normal text-gray-400">{{ $c->identifiant }}, forfait {{ $c->forfait }}</div></td>
                    <td class="px-4 py-3 text-gray-700 dark:text-gray-200">{{ $c->abonnement?->client?->name ?? $c->commande?->nom_complet }}
                        <div class="text-xs">@if ($c->abonnement)<a class="text-red-500" href="{{ route('erp.abonnements.show', $c->abonnement) }}">{{ $c->abonnement->reference }}</a>@elseif ($c->commande)<a class="text-red-500" href="{{ route('erp.commandes.show', $c->commande) }}">{{ $c->commande->reference }}</a>@endif</div></td>
                    <td class="px-4 py-3 text-gray-700 dark:text-gray-200">{{ $c->serveur->nom }}</td>
                    <td class="px-4 py-3">@include('erp.domaines._statut', ['statut' => $c->statut, 'libelle' => $c->statut_libelle])
                        @if ($c->motif)<div class="text-xs text-gray-500 dark:text-gray-400 mt-1 max-w-xs">{{ $c->motif }}</div>@endif
                        @if ($c->prochaine_tentative_le)<div class="text-xs text-gray-400 mt-1">Nouvel essai le {{ $c->prochaine_tentative_le->format('d/m/Y H:i') }}</div>@endif</td>
                    <td class="px-4 py-3">
                        @if ($c->cree_le && $c->mot_de_passe)
                            <form method="POST" action="{{ route('erp.hebergement.renvoyer', $c) }}" class="text-right mb-2">@csrf<button class="{{ $second }}">Renvoyer les accès</button></form>
                        @endif
                        @if ($c->statut === 'a_verifier' || $c->prochaine_tentative_le)
                            <div class="flex flex-wrap gap-2 justify-end">
                                <form method="POST" action="{{ route('erp.hebergement.relancer', $c) }}" class="flex gap-2">@csrf
                                    @unless ($c->cree_le)<input name="domaine" value="{{ $c->domaine }}" required maxlength="190" aria-label="Domaine" class="{{ $champ }} w-44">@endunless
                                    <button class="btn-primary text-sm">Réessayer</button></form>
                                @unless ($c->cree_le)<form method="POST" action="{{ route('erp.hebergement.annuler', $c) }}" onsubmit="return confirm('Annuler la création de ce compte ?')">@csrf<button class="{{ $second }}">Annuler</button></form>@endunless
                            </div>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="5" class="px-5 py-10 text-center text-gray-400">Aucun compte.</td></tr>
            @endforelse
        </tbody>
    </table></div>
    @if ($comptes->hasPages())<div class="px-5 py-4">{{ $comptes->links() }}</div>@endif
</div>

@foreach ($serveurs->push(null) as $s)
    <div class="content-card mb-6">
        <div class="flex flex-wrap gap-3 items-center justify-between px-5 py-4 border-b border-gray-100 dark:border-slate-700">
            <span class="font-semibold text-gray-800 dark:text-gray-100">{{ $s?->nom ?? 'Ajouter un serveur' }}
                @if ($s)<span class="text-xs font-normal text-gray-400">{{ $s->comptes_count }}{{ $s->capacite ? ' / '.$s->capacite : '' }} comptes, {{ $s->actif ? 'ouvert' : 'fermé' }}, {{ $s->teste_le ? 'testé le '.$s->teste_le->format('d/m/Y H:i') : 'jamais testé' }}</span>@endif</span>
            @if ($s)<form method="POST" action="{{ route('erp.hebergement.serveurs.tester', $s) }}">@csrf<button class="{{ $second }}"><i class="bi bi-arrow-repeat"></i> Tester la connexion</button></form>@endif
        </div>
        <form method="POST" action="{{ $s ? route('erp.hebergement.serveurs.update', $s) : route('erp.hebergement.serveurs.store') }}" class="p-5 grid gap-4 sm:grid-cols-2 text-sm" autocomplete="off">
            @csrf @if ($s) @method('PUT') @endif
            @foreach (['nom' => ['Nom pour l\'équipe', 'InterServer 1'], 'hote' => ['Adresse du serveur, sans https://', 'serveur.exemple.com'], 'utilisateur' => ['Compte Reseller ou Admin', ''],
                'ip' => ['Adresse IP des sites', ''], 'ns1' => ['Serveur de noms 1', 'ns1.exemple.com'], 'ns2' => ['Serveur de noms 2', 'ns2.exemple.com']] as $cle => [$libelle, $exemple])
                <label class="block text-gray-600 dark:text-gray-300">{{ $libelle }}
                    <input name="{{ $cle }}" value="{{ $s?->getAttribute($cle) }}" placeholder="{{ $exemple }}" required class="{{ $champ }} w-full mt-1"></label>
            @endforeach
            <label class="block text-gray-600 dark:text-gray-300">Login key
                <input type="password" name="cle" autocomplete="new-password" placeholder="{{ $s?->cle ? 'Enregistrée (vide = inchangée)' : 'Non renseignée' }}" class="{{ $champ }} w-full mt-1"></label>
            <label class="block text-gray-600 dark:text-gray-300">Port
                <select name="port" class="{{ $champ }} w-full mt-1"><option value="2222">2222</option><option value="443" @selected($s?->port === 443)>443</option></select></label>
            <label class="block text-gray-600 dark:text-gray-300">Comptes au maximum <span class="text-xs text-gray-400">(vide = sans limite)</span>
                <input type="number" min="1" name="capacite" value="{{ $s?->capacite }}" class="{{ $champ }} w-full mt-1"></label>
            <label class="flex items-center gap-2 text-gray-700 dark:text-gray-200"><input type="checkbox" name="actif" value="1" @checked($s?->actif)> Y créer les nouveaux comptes</label>
            <p class="text-xs text-gray-400 sm:col-span-2">Dans DirectAdmin, créez une login key limitée à l'adresse IP de ce site et à ces commandes : CMD_API_ACCOUNT_USER, CMD_API_SELECT_USERS, CMD_API_SHOW_USER_CONFIG, CMD_API_SHOW_USERS, CMD_API_PACKAGES_USER, CMD_API_SHOW_RESELLER_IPS. Changer l'adresse, le port ou le compte demande de saisir la clé de nouveau.</p>
            <div><button class="btn-primary text-sm">Enregistrer</button></div>
        </form>
    </div>
@endforeach
@endsection
