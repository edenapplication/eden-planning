<?php

// Usage : php tools/make-icons.php
if (! extension_loaded('gd')) {
    fwrite(STDERR, "L'extension GD est absente : activez extension=gd dans php.ini.\n");
    exit(1);
}

$dir = __DIR__ . '/../public/icons';

if (! is_dir($dir)) {
    mkdir($dir, 0777, true);
}

function drawIcon(int $size, float $radiusRatio)
{
    $scale = 4; // dessin en grand puis réduction : bords lisses
    $big = $size * $scale;
    $img = imagecreatetruecolor($big, $big);

    $blue = imagecolorallocate($img, 29, 78, 216);
    $red = imagecolorallocate($img, 220, 38, 38);
    $white = imagecolorallocate($img, 255, 255, 255);

    imagefilledrectangle($img, 0, 0, $big, $big, $blue);

    $cx = $big / 2;
    $cy = $big / 2;
    $r = $big * $radiusRatio;

    imagefilledellipse($img, (int) $cx, (int) $cy, (int) ($r * 2), (int) ($r * 2), $white);

    // Coche rouge
    imagesetthickness($img, max(2, (int) ($r * 0.22)));
    $p1 = [(int) ($cx - 0.50 * $r), (int) ($cy + 0.02 * $r)];
    $p2 = [(int) ($cx - 0.12 * $r), (int) ($cy + 0.40 * $r)];
    $p3 = [(int) ($cx + 0.52 * $r), (int) ($cy - 0.38 * $r)];
    imageline($img, $p1[0], $p1[1], $p2[0], $p2[1], $red);
    imageline($img, $p2[0], $p2[1], $p3[0], $p3[1], $red);

    $out = imagecreatetruecolor($size, $size);
    imagecopyresampled($out, $img, 0, 0, 0, 0, $size, $size, $big, $big);

    return $out;
}

$targets = [
    'icon-192.png' => [192, 0.30],
    'icon-512.png' => [512, 0.30],
    'icon-maskable-512.png' => [512, 0.22], // marge de sécurité pour les masques ronds d'Android
    'apple-touch-icon.png' => [180, 0.30],
];

foreach ($targets as $file => [$size, $ratio]) {
    imagepng(drawIcon($size, $ratio), "{$dir}/{$file}");
    echo "Créé : public/icons/{$file}\n";
}