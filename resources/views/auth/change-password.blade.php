<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#ffffff">
    <meta name="color-scheme" content="light">
    <link rel="icon" type="image/png" href="/icons/icon-192.png">
    <link rel="stylesheet" href="/app/app.css?v={{ is_file(public_path('app/app.css')) ? filemtime(public_path('app/app.css')) : 0 }}">
    <link rel="stylesheet" href="/app/theme.css?v={{ is_file(public_path('app/theme.css')) ? filemtime(public_path('app/theme.css')) : 0 }}">
    <title>Changer le mot de passe — EDEN Planning</title>
</head>
<body class="auth-page">
    <main class="auth card">
        <h1>Changer le mot de passe</h1>
        <p class="muted">10 caractères minimum, avec majuscule, minuscule et chiffre.</p>

        @if ($errors->any())
            <div class="alert danger">
                @foreach ($errors->all() as $error)
                    <div>{{ $error }}</div>
                @endforeach
            </div>
        @endif

        <form method="POST" action="{{ route('password.update') }}" class="form">
            @csrf
            @method('PUT')
            <div class="field">
                <label for="current_password">Mot de passe actuel</label>
                <input id="current_password" type="password" name="current_password" required autocomplete="current-password">
            </div>
            <div class="field">
                <label for="password">Nouveau mot de passe</label>
                <input id="password" type="password" name="password" required autocomplete="new-password">
            </div>
            <div class="field">
                <label for="password_confirmation">Confirmation</label>
                <input id="password_confirmation" type="password" name="password_confirmation" required autocomplete="new-password">
            </div>
            <button type="submit" class="btn primary big">Enregistrer</button>
        </form>
    </main>
</body>
</html>