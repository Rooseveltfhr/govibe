<form class="recherche" method="GET" action="{{ $action }}" role="search">
  <input type="text" name="{{ $champ }}" value="{{ $valeur }}" maxlength="253" required placeholder="{{ $exemple }}" aria-label="{{ $libelle }}" autocapitalize="none" autocomplete="off" spellcheck="false">
  <button class="bouton">{{ $bouton }}</button>
</form>
