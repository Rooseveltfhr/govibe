{{--
    Choix du moyen de paiement, partagé par la boutique et le portail.
    Reçoit $moyens, $montants, $devise.
--}}
@php $f = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, ',', ' '), '0'), ','); @endphp
@if (empty($moyens))
  <div class="dm-alerte" style="margin:0">Aucun moyen de paiement n'est disponible en ligne en ce moment. Contactez-nous.</div>
@else
  {{-- Le total affiché, pour ne jamais enregistrer un autre prix que celui que le client a vu. --}}
  <input type="hidden" name="montant_vu" value="{{ $montants['ttc'] }}">
  @error('montant_vu')<div class="dm-alerte" role="alert">{{ $message }}</div>@enderror
  <fieldset class="dm-champ" style="border:0;padding:0;margin:0">
    <legend>Par quel moyen payez-vous ?</legend>
    <div class="dm-moyens">
      @foreach ($moyens as $m)
        @php $p = $m['passerelle']; @endphp
        <label class="dm-moyen">
          <input type="radio" name="moyen_paiement" value="{{ $p->code }}" required
                 data-manuel="{{ $p->estApi() ? '0' : '1' }}" @checked(old('moyen_paiement') === $p->code)>
          <span>{{ $p->nom }}<small>{{ $f($m['montant']) }} {{ $m['devise'] }}</small></span>
        </label>
      @endforeach
    </div>
    @error('moyen_paiement')<p class="dm-err">{{ $message }}</p>@enderror
  </fieldset>

  @foreach ($moyens as $m)
    @php $p = $m['passerelle']; @endphp
    <div class="dm-panneau" data-panneau="{{ $p->code }}" hidden>
      @if ($p->estApi())
        Vous serez redirigé vers {{ $p->nom }} pour régler {{ $f($m['montant']) }} {{ $m['devise'] }}.
      @else
        <div class="dm-ligne"><span>À envoyer</span><strong>{{ $f($m['montant']) }} {{ $m['devise'] }}</strong></div>
        @if ($p->titulaire)<div class="dm-ligne"><span>Au nom de</span><strong>{{ $p->titulaire }}</strong></div>@endif
        @if ($p->valeur_a_copier)<div class="dm-ligne"><span>Numéro ou adresse</span><strong>{{ $p->valeur_a_copier }}</strong></div>@endif
        @if ($p->lien_paiement)<a href="{{ $p->lien_paiement }}" target="_blank" rel="noopener">Ouvrir la page de paiement {{ $p->nom }}</a>@endif
        @if ($p->qr_code_url)<img src="{{ $p->qr_code_url }}" alt="QR code {{ $p->nom }}" loading="lazy">@endif
        @if ($p->instructions)<div style="white-space:pre-line;margin-top:8px">{{ $p->instructions }}</div>@endif
      @endif
    </div>
  @endforeach

  <div class="dm-champ" id="dmPreuve" style="margin-top:14px" hidden>
    <label for="preuve">Capture de votre paiement
      <span class="dm-aide">JPG, PNG, WEBP, HEIC ou PDF, 8 Mo maximum</span></label>
    <input type="file" name="preuve" id="preuve" accept="image/*,application/pdf">
    @error('preuve')<p class="dm-err">{{ $message }}</p>@enderror
  </div>

  <script>
  (function () {
    var preuve = document.getElementById('preuve');
    var form = preuve.form;
    function montrer() {
      var c = form.querySelector('input[name=moyen_paiement]:checked');
      if (!c) return;
      form.querySelectorAll('[data-panneau]').forEach(function (p) { p.hidden = p.dataset.panneau !== c.value; });
      var manuel = c.dataset.manuel === '1';
      document.getElementById('dmPreuve').hidden = !manuel;
      preuve.required = manuel;
      if (!manuel) preuve.value = '';
    }
    form.addEventListener('change', function (e) { if (e.target.name === 'moyen_paiement') montrer(); });
    form.addEventListener('submit', function () {
      var b = form.querySelector('button[type=submit]');
      if (b) { b.disabled = true; b.textContent = 'Envoi en cours…'; }
    });
    // Au retour par le bouton « précédent », la page revient avec le bouton figé.
    window.addEventListener('pageshow', function (e) { if (e.persisted) location.reload(); });
    montrer();
  })();
  </script>
@endif
