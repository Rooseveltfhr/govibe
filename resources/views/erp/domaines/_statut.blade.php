@php
    $couleur = match ($statut) {
        'livree', 'actif' => 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400',
        'a_verifier', 'suspendu' => 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400',
        'annulee', 'annule', 'sorti' => 'bg-gray-100 text-gray-600 dark:bg-slate-700 dark:text-gray-300',
        'paiement_attente' => 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400',
        default => 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400',
    };
@endphp
<span class="text-xs font-bold rounded-lg px-2 py-1 {{ $couleur }}">{{ $libelle }}</span>
