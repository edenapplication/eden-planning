<?php

namespace App\Support;

/**
 * Identifiant de la version déployée : il change dès qu'un fichier de l'interface est modifié.
 * L'application ouverte le compare à celui du serveur pour savoir qu'elle doit se recharger.
 */
final class AppBuild
{
    private static ?string $id = null;

    public static function id(): string
    {
        if (self::$id !== null) {
            return self::$id;
        }

        $files = array_merge(
            glob(public_path('app/*.js')) ?: [],
            glob(public_path('app/*.css')) ?: [],
            glob(public_path('app/views/*.js')) ?: [],
            [public_path('sw.js'), public_path('manifest.webmanifest'), resource_path('views/app.blade.php')],
        );

        sort($files);

        $parts = [];

        foreach ($files as $file) {
            if (is_file($file)) {
                $parts[] = str_replace(base_path(), '', $file) . ':' . filemtime($file) . ':' . filesize($file);
            }
        }

        return self::$id = substr(md5(implode('|', $parts)), 0, 12);
    }
}