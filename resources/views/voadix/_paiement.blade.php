{{-- Choix du moyen de paiement. Reçoit $moyens, $montants. --}}
@php $m = \App\Support\Marque::courante(); @endphp
<div class="bloc">
  <h2>{{ __('voadix.paiement') }}</h2>
  @if (empty($moyens))
    <div class="alerte" style="margin:1rem 0 0">{{ __('voadix.aucun_moyen') }} <a href="{{ $m->whatsapp(__('voadix.bonjour')) }}" target="_blank" rel="noopener">WhatsApp</a></div>
  @else
    <input type="hidden" name="montant_vu" value="{{ $montants['ttc'] }}">
    @error('montant_vu')<div class="alerte" role="alert" style="margin-top:1rem">{{ $message }}</div>@enderror
    <fieldset class="champ"><legend>{{ __('voadix.moyen') }}</legend><div class="moyen-choix">
      @foreach ($moyens as $x)
        <label class="moyen"><input type="radio" name="moyen_paiement" value="{{ $x['passerelle']->code }}" required data-manuel="{{ $x['passerelle']->estApi() ? 0 : 1 }}" @checked(old('moyen_paiement') === $x['passerelle']->code)>
          <span>{{ $x['passerelle']->nom }}<small>{{ $m->prix($x['montant'], $x['devise']) }}</small></span></label>
      @endforeach
    </div>@error('moyen_paiement')<p class="erreur">{{ $message }}</p>@enderror</fieldset>
    @foreach ($moyens as $x)
      @php $p = $x['passerelle']; $total = $m->prix($x['montant'], $x['devise']); @endphp
      <div class="panneau" data-panneau="{{ $p->code }}" hidden>
        @if ($p->estApi())
          {{ __('voadix.redirige', ['nom' => $p->nom, 'montant' => $total]) }}
        @else
          <div class="ligne"><span>{{ __('voadix.a_envoyer') }}</span><strong>{{ $total }}</strong></div>
          @if ($p->titulaire)<div class="ligne"><span>{{ __('voadix.au_nom') }}</span><strong>{{ $p->titulaire }}</strong></div>@endif
          @if ($p->valeur_a_copier)<div class="ligne"><span>{{ __('voadix.numero') }}</span><strong>{{ $p->valeur_a_copier }}</strong></div>@endif
          @if ($p->lien_paiement)<a href="{{ $p->lien_paiement }}" target="_blank" rel="noopener">{{ __('voadix.ouvrir_paiement', ['nom' => $p->nom]) }}</a>@endif
          @if ($p->qr_code_url)<img src="{{ $p->qr_code_url }}" alt="QR {{ $p->nom }}" loading="lazy">@endif
          @if ($p->instructions)<p style="white-space:pre-line;margin-top:.6rem">{{ $m->mot((string) $p->instructions) }}</p>@endif
        @endif
      </div>
    @endforeach
    <div class="champ" id="champPreuve" hidden>
      <label for="preuve">{{ __('voadix.preuve') }}<small>{{ __('voadix.preuve_aide') }}</small></label>
      <input type="file" name="preuve" id="preuve" accept="image/*,application/pdf">
      @error('preuve')<p class="erreur">{{ $message }}</p>@enderror
    </div>
    <script>
    (function () {
      var preuve = document.getElementById('preuve'), form = preuve.form;
      function montrer() {
        var c = form.querySelector('input[name=moyen_paiement]:checked');
        if (!c) return;
        form.querySelectorAll('[data-panneau]').forEach(function (p) { p.hidden = p.dataset.panneau !== c.value; });
        var manuel = c.dataset.manuel === '1';
        document.getElementById('champPreuve').hidden = !manuel;
        preuve.required = manuel;
        if (!manuel) preuve.value = '';
      }
      form.addEventListener('change', function (e) { if (e.target.name === 'moyen_paiement') montrer(); });
      form.addEventListener('submit', function (e) { var b = e.submitter; if (b) { b.disabled = true; b.textContent = @json(__('voadix.envoi')); } });
      window.addEventListener('pageshow', function (e) { if (e.persisted) location.reload(); });
      montrer();
    })();
    </script>
  @endif
</div>
