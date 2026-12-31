@php [$cle, $libelle, $auto, $requis, $aide] = $champ; @endphp
<div class="champ {{ ($toute ?? false) ? 'toute' : '' }}">
  <label for="{{ $cle }}">{{ $libelle }} @unless ($requis)<span class="note" style="font-weight:400">({{ __('voadix.facultatif') }})</span>@endunless @if ($aide)<small>{{ $aide }}</small>@endif</label>
  <input type="{{ ['email' => 'email', 'telephone' => 'tel', 'whatsapp' => 'tel'][$cle] ?? 'text' }}" id="{{ $cle }}" name="{{ $cle }}" value="{{ old($cle) }}" autocomplete="{{ $auto }}" @required($requis) @error($cle) aria-invalid="true" aria-describedby="err-{{ $cle }}" @enderror>
  @error($cle)<p class="erreur" id="err-{{ $cle }}">{{ $message }}</p>@enderror
</div>
