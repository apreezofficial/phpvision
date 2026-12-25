# phpvision

A computer vision library written in PHP. It finds shapes, colours, edges and matching pictures using only PHP and its GD extension.

| Objects | Edges |
|---|---|
| ![Five shapes, each with a box around it](docs/objects.png) | ![White outlines of the same shapes on black](docs/edges.png) |

## Install

You need PHP 8.2 or newer with GD. The library is not on Packagist yet, so tell Composer where to find it:

```bash
composer config repositories.phpvision vcs https://github.com/apreezofficial/phpvision
composer require apreezofficial/phpvision:dev-main
```

## Use it

```php
use PhpVision\Image;

$photo = Image::open('photo.jpg')->fit(1000);

// Count dark objects on a light background and draw a box around each one
$objects = $photo->gray()->blur()->threshold()->invert()->objects(minPixels: 50);
echo count($objects);
$photo->draw($objects)->save('objects.png');

// Find everything close to a colour
$red = $photo->mask('#d9483b', tolerance: 60)->objects();

// Trace outlines
$photo->gray()->edges()->save('edges.png');

// Find a smaller picture inside a bigger one
$found = Image::open('screenshot.png')->find(Image::open('button.png'));
if ($found) {
    echo "Found at $found->x, $found->y (score $found->score)";
}
```

`objects()` looks for bright shapes on a dark background, so use `invert()` when yours are dark. Each result is a `Box` with `x`, `y`, `width`, `height` and `center()`.

| On a colour `Image` | On a `GrayImage` |
|---|---|
| `open` `fromString` `fromGd` `create` | `blur` `threshold` `otsuLevel` `invert` |
| `resize` `fit` `crop` `colorAt` | `edges` `objects` `find` |
| `gray` `mask` `find` | `toImage` `save` |
| `draw` `save` `toGd` | |

## Limits

- It finds shapes, colours and exact pictures. It does not recognise faces, text or kinds of objects, which needs a trained model.
- `find()` needs the same size and rotation in both pictures.
- Use `fit()` on large photos first. Every pixel takes memory, and a full-size phone photo can go past PHP's usual 128 MB limit.

## Development

```bash
composer install
composer test
composer demo
```

The demo draws a picture, finds things in it, and saves the results in `output/`.
