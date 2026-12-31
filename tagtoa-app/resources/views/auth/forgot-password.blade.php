<x-auth-shell :titre="__('Mot de passe oublié')">
    <form method="POST" action="{{ route('password.email') }}">
        @csrf
        <label for="email">{{ __('Adresse e-mail') }}</label>
        <input id="email" name="email" type="email" required autofocus value="{{ old('email') }}">
        <button type="submit">{{ __('Envoyer le lien') }}</button>
    </form>
</x-auth-shell>
