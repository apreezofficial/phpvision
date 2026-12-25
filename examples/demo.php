<?php

// Draws a picture, then finds things in it. Run with: composer demo

declare(strict_types=1);

use PhpVision\Image;

require __DIR__ . '/../vendor/autoload.php';

$output = __DIR__ . '/../output';
if (!is_dir($output)) {
    mkdir($output);
}

$gd = Image::create(480, 270, '#f4f1ea')->toGd();
imagefilledellipse($gd, 90, 90, 100, 100, 0xD9483B);
imagefilledrectangle($gd, 190, 40, 290, 140, 0x2F6DB5);
imagefilledpolygon($gd, [390, 35, 445, 140, 335, 140], 0x3B9A5B);
imagefilledellipse($gd, 150, 205, 150, 60, 0xE0A030);
imagefilledellipse($gd, 360, 205, 70, 70, 0xD9483B);
$photo = Image::fromGd($gd);
$photo->save("$output/photo.png");

$objects = $photo->gray()->threshold()->invert()->objects();
$photo->draw($objects, '#111111')->save("$output/objects.png");
printf("Objects: %d\n", count($objects));

$red = $photo->mask('#d9483b')->objects();
$photo->draw($red, '#111111')->save("$output/red.png");
printf("Red objects: %d\n", count($red));

$photo->gray()->edges()->save("$output/edges.png");

$piece = $photo->crop($objects[1]);
$found = $photo->find($piece);
printf("Found the piece at %d, %d with a score of %.2f\n", $found->x, $found->y, $found->score);

echo "Pictures saved in output/\n";
