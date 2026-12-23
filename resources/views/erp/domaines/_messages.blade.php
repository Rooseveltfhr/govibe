{{-- Le succès est déjà affiché par la mise en page de l'ERP. --}}
@if ($errors->any())
    <div class="mb-4 rounded-xl px-4 py-3 text-sm bg-red-50 text-red-700 border border-red-200 dark:bg-red-900/20 dark:text-red-400 dark:border-red-800">
        @foreach ($errors->all() as $erreur)<div>{{ $erreur }}</div>@endforeach
    </div>
@endif
