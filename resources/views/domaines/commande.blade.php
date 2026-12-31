@extends('layouts.public')
@section('title', ($type === 'transfert' ? 'Transférer ' : 'Enregistrer ').$nom.' | GOVIBE Innovation Hub')
@section('head') @include('domaines._style') @endsection

@section('content')
@php
  $f = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, ',', ' '), '0'), ',');
  $champs = [
      ['prenom', 'Prénom', 'given-name', true, null],
      ['nom_famille', 'Nom', 'family-name', true, null],
      ['organisation', 'Entreprise ou organisation', 'organization', false, 'Laissez vide si le domaine est à titre personnel'],
      ['email', 'Adresse e-mail', 'email', true, 'Le registraire y envoie un lien à confirmer'],
      ['telephone', 'Téléphone WhatsApp', 'tel', true, 'Avec l\'indicatif, par exemple +509'],
      ['adresse', 'Adresse', 'street-address', true, null],
      ['ville', 'Ville', 'address-level2', true, null],
      ['region', 'Département ou État', 'address-level1', true, null],
      ['code_postal', 'Code postal', 'postal-code', true, 'En Haïti : HT suivi de 4 chiffres'],
  ];
@endphp
<div class="dm">
  <section class="dm-tete">
    <div class="dm-wrap">
      <a href="{{ route('domaines.recherche', ['q' => $nom]) }}">Retour à la recherche</a>
      <h1 style="margin-top:10px">{{ $nom }}</h1>
      <p>{{ $type === 'transfert' ? 'Transfert vers GOVIBE, avec 12 mois ajoutés dans la plupart des cas' : 'Enregistrement pour 12 mois' }}</p>
    </div>
  </section>

  <section class="dm-corps">
    <form class="dm-wrap dm-deux" method="POST" action="{{ route('domaines.store') }}" enctype="multipart/form-data">
      @csrf
      <input type="hidden" name="nom" value="{{ $nom }}">
      <input type="hidden" name="type" value="{{ $type }}">

      <div>
        @if ($errors->any())
          <div class="dm-alerte" role="alert"><strong>La commande n'a pas été enregistrée.</strong>
            {{ $errors->first('nom') ?: 'Corrigez les champs signalés ci-dessous.' }}</div>
        @endif

        @if ($type === 'transfert')
          <div class="dm-bloc">
            <h2>Autorisation de transfert</h2>
            <div class="dm-champ">
              <label for="code_transfert">Code de transfert
                <span class="dm-aide">Demandez-le à votre registraire actuel (« code EPP » ou « auth code ») après avoir déverrouillé le domaine. Un domaine enregistré ou transféré depuis moins de 60 jours ne peut pas bouger.</span></label>
              <input type="text" id="code_transfert" name="code_transfert" required maxlength="255" autocomplete="off" spellcheck="false">
              @error('code_transfert')<p class="dm-err">{{ $message }}</p>@enderror
            </div>
          </div>
        @endif

        <div class="dm-bloc">
          <h2>Le titulaire du domaine</h2>
          <p class="dm-aide" style="margin:-8px 0 14px">Le domaine appartient à la personne indiquée ici. Ces données sont transmises au registraire et masquées du public.</p>
          <div class="dm-grille">
            <div class="dm-champ dm-large">
              <label for="pays">Pays</label>
              <select id="pays" name="pays" autocomplete="country" required>
                @foreach (config('domaines.pays') as $code => $libelle)
                  <option value="{{ $code }}" @selected(old('pays', 'HT') === $code)>{{ $libelle }}</option>
                @endforeach
              </select>
              @error('pays')<p class="dm-err">{{ $message }}</p>@enderror
            </div>
            @foreach ($champs as [$cle, $libelle, $auto, $requis, $aide])
              <div class="dm-champ {{ in_array($cle, ['organisation', 'adresse']) ? 'dm-large' : '' }}">
                <label for="{{ $cle }}">{{ $libelle }} @unless ($requis)<span style="font-weight:400">(facultatif)</span>@endunless
                  @if ($aide)<span class="dm-aide">{{ $aide }}</span>@endif</label>
                <input type="{{ ['email' => 'email', 'telephone' => 'tel'][$cle] ?? 'text' }}" id="{{ $cle }}" name="{{ $cle }}"
                       value="{{ old($cle) }}" autocomplete="{{ $auto }}" @required($requis)>
                @error($cle)<p class="dm-err">{{ $message }}</p>@enderror
              </div>
            @endforeach
          </div>
        </div>

        <div class="dm-bloc">
          <h2>Le paiement</h2>
          @include('domaines._paiement', ['devise' => $tarif->devise])
        </div>
      </div>

      <aside class="dm-cote">
        <div class="dm-bloc">
          <h2>Votre commande</h2>
          <div class="dm-ligne"><span>{{ \App\Models\CommandeDomaine::types()[$type] }}</span><strong>{{ $nom }}</strong></div>
          <div class="dm-ligne"><span>Durée</span><strong>12 mois</strong></div>
          <div class="dm-ligne"><span>Prix</span><strong>{{ $f($montants['ht']) }} {{ $tarif->devise }}</strong></div>
          @if ($montants['taxe'] > 0)
            <div class="dm-ligne"><span>Taxe ({{ $f($tarif->tca_taux) }} %)</span><strong>{{ $f($montants['taxe']) }} {{ $tarif->devise }}</strong></div>
          @endif
          <div class="dm-ligne dm-total"><span>À payer</span><strong>{{ $f($montants['ttc']) }} {{ $tarif->devise }}</strong></div>
          <p class="dm-aide">Ensuite {{ $f($tarif->montants('renouvellement')['ttc']) }} {{ $tarif->devise }} par an, seulement si vous renouvelez : rien n'est prélevé automatiquement.</p>
          @if ($tarif->registraire->estManuel())
            <p class="dm-aide" style="margin-top:10px">Notre équipe fait cette opération elle-même auprès du registre .{{ $tarif->extension }}.
              {{ $type === 'enregistrement' ? 'Si le nom est déjà pris, nous vous proposons un autre nom ou nous vous remboursons.' : '' }}</p>
          @endif
          <label style="display:flex;gap:9px;font-size:13px;margin-top:14px;line-height:1.5">
            <input type="checkbox" name="conditions" value="1" required style="margin-top:3px">
            <span>Ces informations sont exactes. Je comprends qu'un domaine enregistré n'est pas remboursable.</span>
          </label>
          @error('conditions')<p class="dm-err">{{ $message }}</p>@enderror
          <button type="submit" class="dm-bouton" @disabled(empty($moyens))>Commander</button>
        </div>
      </aside>
    </form>
  </section>
</div>
@endsection
