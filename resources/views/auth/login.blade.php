<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#ffffff">
    <meta name="color-scheme" content="light">
    <link rel="manifest" href="/manifest.webmanifest">
    <link rel="icon" type="image/png" href="/icons/icon-192.png">
    <link rel="stylesheet" href="/app/app.css?v={{ is_file(public_path('app/app.css')) ? filemtime(public_path('app/app.css')) : 0 }}">
    <link rel="stylesheet" href="/app/theme.css?v={{ is_file(public_path('app/theme.css')) ? filemtime(public_path('app/theme.css')) : 0 }}">
    <title>Connexion — EDEN Planning</title>
</head>
<body class="auth-page">
    <main class="auth card">
        <h1>EDEN <span class="accent">Planning</span></h1>
        <p class="muted">Connectez-vous pour accéder à vos tâches.</p>

        @if ($errors->any())
            <div class="alert danger">
                @foreach ($errors->all() as $error)
                    <div>{{ $error }}</div>
                @endforeach
            </div>
        @endif

        <form method="POST" action="{{ route('login.store') }}" class="form">
            @csrf
            <div class="field">
                <label for="login">Identifiant</label>
                <input id="login" name="login" value="{{ old('login') }}" required autofocus autocomplete="username" autocapitalize="none">
            </div>
            <div class="field">
                <label for="password">Mot de passe</label>
                <input id="password" type="password" name="password" required autocomplete="current-password">
            </div>
            <button type="submit" class="btn primary big">Se connecter</button>
        </form>
    </main>
</body>
</html>