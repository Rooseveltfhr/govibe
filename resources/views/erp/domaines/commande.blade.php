@extends('erp.layouts.app')
@section('title', 'Commande '.$commande->reference)
@section('page-title', $commande->nom)
@section('page-subtitle', $commande->type_libelle.' — '.$commande->reference)

@section('content')
@include('erp.domaines._messages')
<a href="{{ route('erp.domaines.index') }}" class="text-sm text-gray-400 hover:text-red-500 mb-4 inline-block"><i class="bi bi-arrow-left"></i> Noms de domaine</a>

@php
    $h = fn ($v) => number_format((float) $v, 2, ',', ' ');
    $lignes = [
        'Client' => $commande->nom_complet.($commande->entreprise ? ' — '.$commande->entreprise : ''),
        'E-mail' => $commande->email,
        'WhatsApp' => $commande->whatsapp,
        'Site' => \App\Support\Marque::de($commande)->nom().' ('.strtoupper($commande->langue ?? 'fr').')',
        'Reçue le' => $commande->created_at->format('d/m/Y à H:i'),
        'Prix' => $h($commande->montant_ttc).' '.$commande->devise,
        'À régler' => $commande->montant_affiche.' par '.$commande->passerelle_nom,
        'Coût réel' => $commande->cout_reel !== null ? $h($commande->cout_reel).' USD' : null,
        'Registraire' => $commande->registraire->nom.' ('.$commande->environnement.')',
        'Commande chez le registraire' => $commande->reference_registraire,
        'Achat envoyé le' => $commande->appel_lance_le?->format('d/m/Y à H:i:s'),
        'Tentatives' => $commande->tentatives ?: null,
    ];
@endphp

<div class="grid gap-5 lg:grid-cols-2">
    <div class="content-card p-5 text-sm space-y-2.5">
        <div class="mb-3">@include('erp.domaines._statut', ['statut' => $commande->statut, 'libelle' => $commande->statut_libelle])</div>
        @foreach (array_filter($lignes) as $label => $valeur)
            <div class="flex justify-between gap-3"><span class="text-gray-400">{{ $label }}</span>
                <span class="text-gray-800 dark:text-gray-100 font-medium text-right break-all">{{ $valeur }}</span></div>
        @endforeach
        <div class="flex flex-wrap gap-4 pt-3">
            @if ($commande->client)<a class="text-red-500 underline" href="{{ route('erp.crm.clients.show', $commande->client) }}">Fiche client</a>@endif
            @if ($commande->paiement)<a class="text-red-500 underline" href="{{ route('erp.transactions.show', $commande->paiement) }}">Transaction</a>@endif
            @if ($commande->preuve)<a class="text-red-500 underline" href="{{ route('erp.preuves.show', $commande->preuve) }}">Preuve de paiement</a>@endif
        </div>
    </div>

    <div class="flex flex-col gap-5">
        @if ($commande->motif)
            <div class="content-card p-5 text-sm"><p class="font-semibold text-gray-800 dark:text-gray-100 mb-1">Motif</p>
                <p class="text-gray-600 dark:text-gray-300 break-words">{{ $commande->motif }}</p></div>
        @endif

        @if ($commande->statut === 'paiement_attente' && $commande->mode_paiement !== 'api')
            <div class="content-card p-5 text-sm text-gray-600 dark:text-gray-300">Contrôlez la preuve, puis approuvez la transaction : l'achat du domaine part alors automatiquement.</div>
        @endif

        @if (in_array($commande->statut, ['a_verifier', 'transfert_en_cours']))
            {{-- Payée après son annulation, une commande manuelle n'a pas encore de facture : seule la relance la crée. --}}
            @unless ($commande->registraire->estManuel() && $commande->invoice_id)
            <form method="POST" action="{{ route('erp.domaines.relancer', $commande) }}" class="content-card p-5 text-sm space-y-3">
                @csrf
                <p class="font-semibold text-gray-800 dark:text-gray-100">Relancer</p>
                @if ($commande->appel_lance_le)
                    <p class="text-gray-600 dark:text-gray-300">L'achat a déjà été envoyé sans confirmation. Relancer relit d'abord l'état chez {{ $commande->registraire->nom }}, sans racheter.</p>
                    <label class="flex gap-2 text-gray-700 dark:text-gray-200"><input type="checkbox" name="achat_exclu" value="1" class="mt-1">
                        <span>J'ai vérifié sur {{ $commande->registraire->nom }} que cet achat n'a <strong>pas</strong> été débité. L'envoyer à nouveau.</span></label>
                @endif
                @if ($commande->type === 'transfert')
                    <label class="block text-gray-600 dark:text-gray-300">Nouveau code de transfert, si l'ancien est refusé
                        <input name="code_transfert" maxlength="255" autocomplete="off" class="w-full mt-1 border border-gray-200 rounded-xl px-3 py-2 dark:bg-slate-700 dark:border-slate-600 dark:text-gray-200"></label>
                @endif
                <button class="btn-primary text-sm">Relancer</button>
            </form>
            @endunless
            @if ($commande->invoice_id)
                <form method="POST" action="{{ route('erp.domaines.rattacher', $commande) }}" class="content-card p-5 text-sm space-y-3">
                    @csrf
                    @if ($commande->registraire->estManuel())
                        <p class="font-semibold text-gray-800 dark:text-gray-100">Livrer au client</p>
                        <p class="text-gray-600 dark:text-gray-300">Faites d'abord l'opération chez {{ $commande->registraire->nom }}, puis recopiez l'échéance obtenue.</p>
                        <dl class="text-gray-600 dark:text-gray-300 space-y-1">
                            @foreach (array_filter($commande->titulaire ?? []) as $cle => $valeur)
                                <div class="flex justify-between gap-3"><dt class="text-gray-400">{{ ucfirst(str_replace('_', ' ', $cle)) }}</dt><dd class="text-right break-all">{{ $valeur }}</dd></div>
                            @endforeach
                            @if ($commande->code_transfert)<div class="flex justify-between gap-3"><dt class="text-gray-400">Code de transfert</dt><dd class="text-right break-all">{{ $commande->code_transfert }}</dd></div>@endif
                        </dl>
                        <label class="block text-gray-600 dark:text-gray-300">Échéance
                            <input type="date" name="expire_le" required value="{{ old('expire_le') }}" min="{{ now()->addDay()->toDateString() }}" class="w-full mt-1 border border-gray-200 rounded-xl px-3 py-2 dark:bg-slate-700 dark:border-slate-600 dark:text-gray-200"></label>
                        <label class="block text-gray-600 dark:text-gray-300">Coût payé (USD)
                            <input type="number" step="0.01" min="0" name="cout_reel" value="{{ old('cout_reel') }}" class="w-full mt-1 border border-gray-200 rounded-xl px-3 py-2 dark:bg-slate-700 dark:border-slate-600 dark:text-gray-200"></label>
                    @else
                    <p class="font-semibold text-gray-800 dark:text-gray-100">Achat fait à la main</p>
                    <p class="text-gray-600 dark:text-gray-300">Si vous avez fait l'opération vous-même sur {{ $commande->registraire->nom }}, l'état réel est relu là-bas puis la commande est livrée au client.</p>
                    @endif
                    <button class="inline-flex items-center rounded-xl border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:border-gray-400 dark:border-slate-600 dark:text-gray-200">{{ $commande->registraire->estManuel() ? 'Livrer' : 'Vérifier et livrer' }}</button>
                </form>
            @endif
        @endif

        @if (in_array($commande->statut, ['a_verifier', 'paiement_attente', 'transfert_en_cours']))
            <form method="POST" action="{{ route('erp.domaines.annuler', $commande) }}" class="content-card p-5 text-sm space-y-3"
                  onsubmit="return confirm('Annuler cette commande ?')">
                @csrf
                <label class="font-semibold text-gray-800 dark:text-gray-100 block" for="motif">Annuler la commande</label>
                <input id="motif" name="motif" required maxlength="500" placeholder="Motif"
                       class="w-full border border-gray-200 rounded-xl px-3 py-2 dark:bg-slate-700 dark:border-slate-600 dark:text-gray-200">
                <button class="inline-flex items-center gap-1 rounded-xl border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:border-gray-400 dark:border-slate-600 dark:text-gray-200">Annuler la commande</button>
            </form>
        @endif

        <div class="content-card p-5 text-sm">
            <p class="font-semibold text-gray-800 dark:text-gray-100 mb-2">Journal</p>
            @foreach ($commande->evenements as $e)
                <div class="flex justify-between gap-3 py-1 text-gray-600 dark:text-gray-300">
                    <span>{{ str_replace('_', ' ', ucfirst($e->type)) }}{{ $e->user ? ' — '.$e->user->name : '' }}</span>
                    <span class="text-gray-400 tabular-nums">{{ $e->created_at->format('d/m/Y H:i') }}</span></div>
            @endforeach
        </div>
    </div>
</div>
@endsection
