@extends('erp.layouts.app')
@section('title', 'Tarifs des domaines')
@section('page-title', 'Tarifs et registraire')
@section('page-subtitle', 'Prix de vente pour 12 mois, coûts réels et connexion au registraire')

@section('content')
@include('erp.domaines._messages')
<a href="{{ route('erp.domaines.index') }}" class="text-sm text-gray-400 hover:text-red-500 mb-4 inline-block"><i class="bi bi-arrow-left"></i> Noms de domaine</a>
@php $champ = 'border border-gray-200 rounded-xl px-3 py-2 text-sm dark:bg-slate-700 dark:border-slate-600 dark:text-gray-200'; @endphp

@foreach ($registraires as $r)
    <div class="content-card mb-6">
        <div class="flex flex-wrap gap-3 items-center justify-between px-5 py-4 border-b border-gray-100 dark:border-slate-700">
            <span class="font-semibold text-gray-800 dark:text-gray-100">{{ $r->nom }}
                @if (! $r->estManuel())<span class="text-xs font-normal {{ $r->soldeBas() ? 'text-red-500' : 'text-gray-400' }}">
                    {{ $r->solde !== null ? 'Solde : '.number_format((float) $r->solde, 2, ',', ' ').' USD, lu le '.$r->solde_verifie_le?->format('d/m/Y H:i') : 'Solde jamais lu' }}</span>@endif</span>
            @unless ($r->estManuel())<form method="POST" action="{{ route('erp.domaines.registraires.actualiser', $r) }}">@csrf
                <button class="inline-flex items-center gap-1 rounded-xl border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:border-gray-400 dark:border-slate-600 dark:text-gray-200"><i class="bi bi-arrow-repeat"></i> Tester et actualiser les coûts</button></form>@endunless
        </div>
        <form method="POST" action="{{ route('erp.domaines.registraires.configurer', $r) }}" class="p-5 grid gap-4 sm:grid-cols-2 text-sm" autocomplete="off">
            @csrf @method('PUT')
            @unless ($r->estManuel())
            <label class="block text-gray-600 dark:text-gray-300">Mode
                <select name="environnement" class="{{ $champ }} w-full mt-1">
                    <option value="test" @selected($r->environnement === 'test')>Test (aucun domaine réel)</option>
                    <option value="production" @selected($r->environnement === 'production')>Production</option>
                </select></label>
            <label class="block text-gray-600 dark:text-gray-300">Alerter l'équipe quand le solde atteint (USD)
                <input type="number" step="0.01" min="0" name="solde_alerte" value="{{ $r->solde_alerte }}" class="{{ $champ }} w-full mt-1"></label>
            @foreach ($champs($r) as $cle => $libelle)
                <label class="block text-gray-600 dark:text-gray-300">{{ $libelle }}
                    <input type="{{ $cle === 'jeton' ? 'password' : 'text' }}" name="identifiants[{{ $cle }}]" autocomplete="new-password" class="{{ $champ }} w-full mt-1"
                           placeholder="{{ $r->apercu($cle) ? 'Enregistré : '.$r->apercu($cle).' (vide = inchangé)' : 'Non renseigné' }}"></label>
            @endforeach
            @endunless
            <label class="flex items-center gap-2 text-gray-700 dark:text-gray-200"><input type="checkbox" name="actif" value="1" @checked($r->actif)> Activer ce registraire</label>
            <p class="text-xs text-gray-400 sm:col-span-2">@if ($r->estManuel()) Ce registre n'a pas d'API : chaque commande réglée vous est confiée. Saisissez vos coûts dans le tableau ci-dessous. @else Changer de mode efface les clés enregistrées et ferme la vente jusqu'à la relecture des coûts. En mode test, rien n'est proposé au public. @endif</p>
            <div><button class="btn-primary text-sm">Enregistrer</button></div>
        </form>
    </div>
@endforeach

<div class="content-card">
    <div class="flex flex-wrap gap-3 items-center justify-between px-5 py-4 border-b border-gray-100 dark:border-slate-700">
        <span class="font-semibold text-gray-800 dark:text-gray-100">Extensions (USD, 12 mois, hors taxe)</span>
        <form method="POST" action="{{ route('erp.domaines.tarifs.store') }}" class="flex gap-2">
            @csrf
            <input name="extension" required placeholder="net" aria-label="Nouvelle extension" class="{{ $champ }} w-28">
            <select name="registraire_id" aria-label="Registraire" class="{{ $champ }}">@foreach ($registraires as $r)<option value="{{ $r->id }}">{{ $r->nom }}</option>@endforeach</select>
            <button class="inline-flex items-center gap-1 rounded-xl border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:border-gray-400 dark:border-slate-600 dark:text-gray-200">Ajouter</button>
        </form>
    </div>
    <p class="px-5 pt-4 text-sm text-gray-500 dark:text-gray-400">Remplissez <strong>+ frais</strong> pour vendre au coût du fournisseur plus vos frais : le prix se recalcule seul quand le coût change. Laissez vide pour garder un prix fixe.</p>
    <div class="overflow-x-auto">
        <table class="w-full text-sm">
            <thead><tr class="text-xs text-gray-400 border-b border-gray-100 dark:border-slate-700">
                <th class="px-5 py-3 text-left font-semibold">Extension</th>
                <th class="px-3 py-3 text-left font-semibold">Enregistrement</th><th class="px-3 py-3 text-left font-semibold">Renouvellement</th>
                <th class="px-3 py-3 text-left font-semibold">Transfert</th><th class="px-3 py-3 text-left font-semibold">Taxe %</th>
                <th class="px-3 py-3 text-left font-semibold">Ordre</th><th class="px-3 py-3 text-left font-semibold">En vente</th><th></th></tr></thead>
            <tbody class="divide-y divide-gray-50 dark:divide-slate-700/60">
                @foreach ($tarifs as $t)
                    @php $form = 'tarif-'.$t->id; @endphp
                    <tr>
                        <td class="px-5 py-3 font-bold text-gray-800 dark:text-gray-100">.{{ $t->extension }}
                            @if ($t->obstacle())<div class="text-xs font-normal text-amber-600">{{ $t->obstacle() }}</div>@endif</td>
                        @foreach (['enregistrement', 'renouvellement', 'transfert'] as $type)
                            <td class="px-3 py-3">
                                <input form="{{ $form }}" type="number" step="0.01" min="0.01" name="prix_{{ $type }}" value="{{ $t->prix($type) }}" aria-label="Prix {{ $type }} .{{ $t->extension }}" class="{{ $champ }} w-24">
                                <input form="{{ $form }}" type="number" step="0.01" min="0" name="frais_{{ $type }}" value="{{ $t->getAttribute('frais_'.$type) }}" placeholder="+ frais" aria-label="Frais GOVIBE {{ $type }} .{{ $t->extension }}" class="{{ $champ }} w-24 mt-1">
                                <div class="text-xs mt-1 tabular-nums {{ ($t->marge($type) ?? 0) < 0 ? 'text-red-500 font-bold' : 'text-gray-400' }}">
                                    @if ($t->registraire->estManuel())<input form="{{ $form }}" type="number" step="0.01" min="0" name="cout_{{ $type }}" value="{{ $t->cout($type) }}" placeholder="coût" aria-label="Coût {{ $type }} .{{ $t->extension }}" class="{{ $champ }} w-24">
                                    @else coût {{ $t->cout($type) ?? 'inconnu' }}@endif@if ($t->marge($type) !== null), marge {{ $t->marge($type) }}@endif</div>
                            </td>
                        @endforeach
                        <td class="px-3 py-3"><input form="{{ $form }}" type="number" step="0.01" min="0" max="100" name="tca_taux" value="{{ $t->tca_taux }}" aria-label="Taxe" class="{{ $champ }} w-20"></td>
                        <td class="px-3 py-3"><input form="{{ $form }}" type="number" min="0" name="ordre" value="{{ $t->ordre }}" aria-label="Ordre" class="{{ $champ }} w-16"></td>
                        <td class="px-3 py-3"><input form="{{ $form }}" type="checkbox" name="actif" value="1" @checked($t->actif) aria-label="En vente"></td>
                        <td class="px-3 py-3"><form id="{{ $form }}" method="POST" action="{{ route('erp.domaines.tarifs.update', $t) }}">@csrf @method('PUT')
                            <button class="inline-flex items-center gap-1 rounded-xl border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:border-gray-400 dark:border-slate-600 dark:text-gray-200">Enregistrer</button></form></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
@endsection
