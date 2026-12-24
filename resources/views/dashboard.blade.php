<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Tableau de bord — EDEN Planning</title>
</head>
<body>
    <h1>Bonjour {{ auth()->user()->full_name }}</h1>

    @if (session('status'))
        <p>{{ session('status') }}</p>
    @endif

    <p>Interface des tâches : Phase 3.</p>

    <form method="POST" action="{{ route('logout') }}">
        @csrf
        <button type="submit">Se déconnecter</button>
    </form>
</body>
</html>