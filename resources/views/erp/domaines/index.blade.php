@extends('erp.layouts.app')
@section('title', 'Noms de domaine')
@section('page-title', 'Noms de domaine')
@section('page-subtitle', 'Commandes, domaines gérés et échéances')

@section('content')
@include('erp.domaines._messages')

@foreach ($registraires as $r)
    @if (! $r->vendAuPublic())
        <div class="mb-4 rounded-xl px-4 py-3 text-sm bg-amber-50 text-amber-700 border border-amber-200 dark:bg-amber-900/20 dark:text-amber-400 dark:border-amber-800">
            {{ $r->nom }} : la vente au public est fermée
            ({{ ! $r->estConfigure() ? 'clés API manquantes' : (! $r->actif ? 'registraire désactivé' : 'mode test') }}).
            <a href="{{ route('erp.domaines.tarifs') }}" class="underline">Ouvrir les réglages</a>
        </div>
    @endif
@endforeach

<div class="grid gap-4 mb-6 sm:grid-cols-3">
    @foreach ([
        ['Domaines gérés', $stats['domaines'], route('erp.domaines.index')],
        ['Commandes à vérifier', $stats['a_verifier'], route('erp.domaines.index', ['statut' => 'a_verifier'])],
        ['Échéances sous 30 jours', $stats['echeances'], route('erp.domaines.index')],
    ] as [$label, $val, $lien])
        <a href="{{ $lien }}" class="stat-card block">
            <p class="text-gray-400 text-xs mb-1">{{ $label }}</p>
            <p class="text-2xl font-extrabold text-gray-800 dark:text-white tabular-nums">{{ $val }}</p>
        </a>
    @endforeach
</div>

<div class="content-card mb-6">
    <div class="flex flex-wrap gap-3 items-center justify-between px-5 py-4 border-b border-gray-100 dark:border-slate-700">
        <form method="GET" class="flex flex-wrap gap-2">
            <input type="text" name="q" value="{{ request('q') }}" placeholder="Domaine, référence, e-mail" aria-label="Rechercher"
                   class="px-4 py-2 border border-gray-200 rounded-xl text-sm w-64 dark:bg-slate-700 dark:border-slate-600 dark:text-gray-200">
            <select name="statut" aria-label="Statut" class="border border-gray-200 rounded-xl px-3 py-2 text-sm dark:bg-slate-700 dark:border-slate-600 dark:text-gray-200">
                <option value="">Tous les statuts</option>
                @foreach (\App\Models\CommandeDomaine::statuts() as $v => $l)<option value="{{ $v }}" @selected(request('statut') === $v)>{{ $l }}</option>@endforeach
            </select>
            <button type="submit" class="btn-primary text-sm">Filtrer</button>
        </form>
        <a href="{{ route('erp.domaines.tarifs') }}" class="inline-flex items-center gap-1 rounded-xl border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:border-gray-400 dark:border-slate-600 dark:text-gray-200"><i class="bi bi-tags"></i> Tarifs et registraire</a>
    </div>
    <div class="overflow-x-auto">
        <table class="w-full text-sm">
            <thead><tr class="border-b border-gray-100 dark:border-slate-700 text-xs text-gray-400">
                <th class="px-5 py-3 text-left font-semibold">Commande</th><th class="px-4 py-3 text-left font-semibold">Domaine</th>
                <th class="px-4 py-3 text-left font-semibold">Client</th><th class="px-4 py-3 text-right font-semibold">Montant</th>
                <th class="px-4 py-3 text-left font-semibold">Statut</th><th class="px-4 py-3 text-left font-semibold">Reçue le</th></tr></thead>
            <tbody class="divide-y divide-gray-50 dark:divide-slate-700/60">
                @forelse ($commandes as $c)
                    <tr>
                        <td class="px-5 py-3"><a href="{{ route('erp.domaines.commande', $c) }}" class="font-semibold text-red-500">{{ $c->reference }}</a>
                            <div class="text-xs text-gray-400">{{ $c->type_libelle }}</div></td>
                        <td class="px-4 py-3 text-gray-700 dark:text-gray-200">{{ $c->nom }}</td>
                        <td class="px-4 py-3 text-gray-700 dark:text-gray-200">{{ $c->entreprise ?: $c->nom_complet }}<div class="text-xs text-gray-400">{{ $c->email }}</div></td>
                        <td class="px-4 py-3 text-right tabular-nums text-gray-700 dark:text-gray-200">{{ $c->montant_affiche }}</td>
                        <td class="px-4 py-3">@include('erp.domaines._statut', ['statut' => $c->statut, 'libelle' => $c->statut_libelle])</td>
                        <td class="px-4 py-3 text-xs text-gray-500 dark:text-gray-400">{{ $c->created_at->format('d/m/Y H:i') }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="px-5 py-10 text-center text-gray-400">Aucune commande.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($commandes->hasPages())<div class="px-5 py-4">{{ $commandes->links() }}</div>@endif
</div>

<div class="content-card">
    <div class="px-5 py-4 border-b border-gray-100 dark:border-slate-700 font-semibold text-gray-800 dark:text-gray-100">Domaines, par échéance</div>
    <div class="overflow-x-auto">
        <table class="w-full text-sm">
            <tbody class="divide-y divide-gray-50 dark:divide-slate-700/60">
                @forelse ($domaines as $d)
                    <tr>
                        <td class="px-5 py-3 font-semibold text-gray-800 dark:text-gray-100">{{ $d->nom }}@if ($d->environnement === 'test')<span class="text-xs text-amber-600 font-normal"> (test)</span>@endif</td>
                        <td class="px-4 py-3"><a class="text-red-500" href="{{ route('erp.crm.clients.show', $d->client) }}">{{ $d->client->name }}</a></td>
                        <td class="px-4 py-3 text-gray-700 dark:text-gray-200 tabular-nums">{{ $d->expire_le?->format('d/m/Y') ?? 'Inconnue' }}</td>
                        <td class="px-4 py-3">@include('erp.domaines._statut', ['statut' => $d->estExpire() ? 'a_verifier' : $d->statut, 'libelle' => $d->statut_libelle])
                            @if ($d->registraire->estManuel())
                                <details class="mt-2 text-xs text-gray-600 dark:text-gray-300"><summary class="cursor-pointer">Corriger</summary>
                                    <form method="POST" action="{{ route('erp.domaines.corriger', $d) }}" class="mt-2 space-y-2">@csrf @method('PUT')
                                        <label class="block">Échéance <input type="date" name="expire_le" required value="{{ $d->expire_le?->toDateString() }}" class="border border-gray-200 rounded-lg px-2 py-1 dark:bg-slate-700 dark:border-slate-600"></label>
                                        <label class="flex items-center gap-2"><input type="checkbox" name="sorti" value="1" @checked($d->statut === 'sorti')> N'est plus chez GOVIBE : le nom peut être revendu</label>
                                        <button class="text-red-500 font-semibold">Enregistrer</button></form></details>
                            @endif</td>
                    </tr>
                @empty
                    <tr><td class="px-5 py-10 text-center text-gray-400">Aucun domaine géré pour le moment.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($domaines->hasPages())<div class="px-5 py-4">{{ $domaines->links() }}</div>@endif
</div>
@endsection
