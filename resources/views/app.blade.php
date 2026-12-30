@php
    $build = \App\Support\AppBuild::id();

    $modules = [
        'main' => 'main.js', 'api' => 'api.js', 'ui' => 'ui.js', 'push' => 'push.js', 'voice' => 'voice.js',
        'alerts' => 'alerts.js', 'updater' => 'updater.js', 'loader' => 'loader.js', 'countdown' => 'countdown.js',
        'notif-sync' => 'notif-sync.js',
    ];
    foreach ([
        'home', 'tasks', 'task', 'notifications', 'settings', 'agenda', 'new-task', 'admin', 'events', 'event',
        'stats', 'reports', 'report', 'admin-home', 'admin-templates', 'admin-audit',
    ] as $view) {
        $modules["view/{$view}"] = "views/{$view}.js";
    }

    // Carte d'import : chaque module est versionné par sa date de modification (pas de cache périmé)
    $imports = [];
    foreach ($modules as $name => $file) {
        $path = public_path("app/{$file}");
        if (is_file($path)) {
            $imports[$name] = "/app/{$file}?v=" . filemtime($path);
        }
    }

    $stamp = fn (string $file) => is_file(public_path("app/{$file}")) ? filemtime(public_path("app/{$file}")) : 0;
@endphp
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="app-build" content="{{ $build }}">
    <meta name="theme-color" content="#ffffff">
    <meta name="color-scheme" content="light">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="EDEN Planning">
    <link rel="manifest" href="/manifest.webmanifest">
    <link rel="icon" type="image/png" href="/icons/icon-192.png">
    <link rel="apple-touch-icon" href="/icons/apple-touch-icon.png">
    <link rel="stylesheet" href="/app/app.css?v={{ $stamp('app.css') }}">
    <link rel="stylesheet" href="/app/extra.css?v={{ $stamp('extra.css') }}">
    <link rel="stylesheet" href="/app/events.css?v={{ $stamp('events.css') }}">
    <link rel="stylesheet" href="/app/stats.css?v={{ $stamp('stats.css') }}">
    <link rel="stylesheet" href="/app/reports.css?v={{ $stamp('reports.css') }}">
    <link rel="stylesheet" href="/app/finitions.css?v={{ $stamp('finitions.css') }}">
    <link rel="stylesheet" href="/app/theme.css?v={{ $stamp('theme.css') }}">
    <link rel="stylesheet" href="/app/ux.css?v={{ $stamp('ux.css') }}">
    <title>EDEN Planning</title>
    <script>
        // Les écrans passent parfois des listes ou des valeurs vides à append / replaceChildren :
        // on les aplatit et on les ignore, au lieu d'afficher « null » ou « [object HTMLDivElement] ».
        (function () {
            ['replaceChildren', 'append', 'prepend'].forEach(function (name) {
                var native = Element.prototype[name];

                Element.prototype[name] = function () {
                    var nodes = Array.prototype.slice.call(arguments).flat(Infinity).filter(function (n) {
                        return n !== null && n !== undefined && n !== false;
                    });

                    return native.apply(this, nodes);
                };
            });
        })();
    </script>
</head>
<body>
    <div id="offline" class="offline" hidden>Hors connexion : dernières données enregistrées, actions désactivées.</div>

    <header class="topbar">
        <a id="back" class="icon-btn" href="#/" hidden aria-label="Retour" data-icon="back"></a>
        <h1 id="title">EDEN Planning</h1>
        <a id="stats" class="btn small" href="#/statistiques">Stats</a>
        <a id="reports" class="btn small" href="#/rapports">Rapports</a>
        <a id="admin" class="btn small" href="#/admin" hidden>Admin</a>
        <a id="gear" class="icon-btn" href="#/reglages" aria-label="Réglages" data-icon="sliders"></a>
    </header>

    <main id="view" class="view" tabindex="-1"></main>
    <nav id="tabbar" class="tabbar" aria-label="Navigation principale"></nav>
    <div id="toasts" class="toasts" aria-live="polite"></div>

    <noscript><p style="padding:24px">JavaScript est nécessaire pour utiliser EDEN Planning.</p></noscript>

    <script type="importmap">{!! json_encode(['imports' => $imports], JSON_UNESCAPED_SLASHES) !!}</script>
    <script type="module">import 'main';</script>
    <script type="module">import 'updater';</script>
    <script type="module">import 'notif-sync';</script>
</body>
</html>