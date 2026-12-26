<x-auth-shell :titre="__('Nouveau mot de passe')">
    <form method="POST" action="{{ route('password.update') }}">
        @csrf
        <input type="hidden" name="token" value="{{ $token }}">
        <label for="email">{{ __('Adresse e-mail') }}</label>
        <input id="email" name="email" type="email" required value="{{ old('email', $email) }}">
        <label for="password">{{ __('Nouveau mot de passe') }}</label>
        <input id="password" name="password" type="password" required autocomplete="new-password">
        <label for="password_confirmation">{{ __('Confirmer') }}</label>
        <input id="password_confirmation" name="password_confirmation" type="password" required autocomplete="new-password">
        <button type="submit">{{ __('Modifier le mot de passe') }}</button>
    </form>
</x-auth-shell>
