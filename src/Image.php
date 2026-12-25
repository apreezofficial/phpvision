<?php

declare(strict_types=1);

namespace PhpVision;

use GdImage;
use InvalidArgumentException;
use RuntimeException;

/** A colour image. Every method returns a new image and leaves this one unchanged. */
final class Image
{
    private function __construct(private readonly GdImage $gd)
    {
    }

    public static function open(string $path): self
    {
        $bytes = is_file($path) ? file_get_contents($path) : false;
        if ($bytes === false) {
            throw new RuntimeException("Cannot read image file: $path");
        }

        return self::fromString($bytes);
    }

    /** Reads the contents of an image file in any format GD supports, such as JPEG, PNG or WebP. */
    public static function fromString(string $bytes): self
    {
        $gd = @imagecreatefromstring($bytes);
        if ($gd === false) {
            throw new RuntimeException('This is not an image that GD can read.');
        }

        return self::fromGd(self::upright($gd, $bytes));
    }

    /** Copies a GD image. Transparent areas become white. */
    public static function fromGd(GdImage $gd): self
    {
        $copy = self::blank(imagesx($gd), imagesy($gd), 0xFFFFFF);
        imagecopy($copy, $gd, 0, 0, 0, 0, imagesx($gd), imagesy($gd));

        return new self($copy);
    }

    public static function create(int $width, int $height, string $color = '#ffffff'): self
    {
        return new self(self::blank($width, $height, self::rgb($color)));
    }

    public function width(): int
    {
        return imagesx($this->gd);
    }

    public function height(): int
    {
        return imagesy($this->gd);
    }

    /** The colour of one pixel, such as "#ff8800". */
    public function colorAt(int $x, int $y): string
    {
        if ($x < 0 || $y < 0 || $x >= $this->width() || $y >= $this->height()) {
            throw new InvalidArgumentException("There is no pixel at $x, $y.");
        }

        return sprintf('#%06x', imagecolorat($this->gd, $x, $y));
    }

    public function resize(int $width, int $height): self
    {
        $copy = self::blank($width, $height, 0);
        imagecopyresampled($copy, $this->gd, 0, 0, 0, 0, $width, $height, $this->width(), $this->height());

        return new self($copy);
    }

    /** Shrinks the image so its longest side is at most $size. Smaller images keep their size. */
    public function fit(int $size): self
    {
        $scale = min(1, $size / max($this->width(), $this->height()));

        return $this->resize(
            $size < 1 ? 0 : max(1, (int) round($this->width() * $scale)),
            $size < 1 ? 0 : max(1, (int) round($this->height() * $scale)),
        );
    }

    /** Cuts out a rectangle. Any part outside the image is dropped. */
    public function crop(Box $box): self
    {
        $x = max(0, $box->x);
        $y = max(0, $box->y);
        $width = min($this->width(), $box->x + $box->width) - $x;
        $height = min($this->height(), $box->y + $box->height) - $y;
        if ($width < 1 || $height < 1) {
            throw new InvalidArgumentException('The box is outside the image.');
        }
        $copy = self::blank($width, $height, 0);
        imagecopy($copy, $this->gd, 0, 0, $x, $y, $width, $height);

        return new self($copy);
    }

    /** Converts to shades of grey, weighted by how bright each colour looks to people. */
    public function gray(): GrayImage
    {
        return $this->mapPixels(
            static fn (int $r, int $g, int $b): int => intdiv(299 * $r + 587 * $g + 114 * $b + 500, 1000),
        );
    }

    /**
     * Turns pixels close to a colour white and everything else black.
     *
     * @param float $tolerance distance in RGB space: 0 is an exact match, about 442 matches everything
     */
    public function mask(string $color, float $tolerance = 60): GrayImage
    {
        $rgb = self::rgb($color);
        [$red, $green, $blue] = [$rgb >> 16, $rgb >> 8 & 255, $rgb & 255];
        $limit = $tolerance ** 2;

        return $this->mapPixels(
            static fn (int $r, int $g, int $b): int
                => ($r - $red) ** 2 + ($g - $green) ** 2 + ($b - $blue) ** 2 <= $limit ? 255 : 0,
        );
    }

    /** Finds where a smaller image appears in this one. See GrayImage::find(). */
    public function find(self $template, float $minScore = 0.8): ?Box
    {
        return $this->gray()->find($template->gray(), $minScore);
    }

    /**
     * Draws the outline of each box.
     *
     * @param iterable<Box> $boxes
     */
    public function draw(iterable $boxes, string $color = '#ff0000', int $thickness = 2): self
    {
        $image = self::fromGd($this->gd);
        $rgb = self::rgb($color);
        foreach ($boxes as $box) {
            for ($i = 0; $i < $thickness; $i++) {
                imagerectangle(
                    $image->gd,
                    $box->x - $i,
                    $box->y - $i,
                    $box->x + $box->width - 1 + $i,
                    $box->y + $box->height - 1 + $i,
                    $rgb,
                );
            }
        }

        return $image;
    }

    /** Saves in the format given by the file name: png, jpg, webp or gif. */
    public function save(string $path): void
    {
        $saved = match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'png' => imagepng($this->gd, $path),
            'jpg', 'jpeg' => imagejpeg($this->gd, $path, 90),
            'webp' => imagewebp($this->gd, $path, 90),
            'gif' => imagegif($this->gd, $path),
            default => throw new InvalidArgumentException("Use a .png, .jpg, .webp or .gif file name, not: $path"),
        };
        if (!$saved) {
            throw new RuntimeException("Cannot save image: $path");
        }
    }

    /** A copy to use with PHP's own image functions. */
    public function toGd(): GdImage
    {
        return self::fromGd($this->gd)->gd;
    }

    /** @param callable(int, int, int): int $value */
    private function mapPixels(callable $value): GrayImage
    {
        $width = $this->width();
        $height = $this->height();
        $pixels = [];
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $rgb = imagecolorat($this->gd, $x, $y);
                $pixels[] = $value($rgb >> 16 & 255, $rgb >> 8 & 255, $rgb & 255);
            }
        }

        return new GrayImage($width, $height, $pixels);
    }

    private static function blank(int $width, int $height, int $rgb): GdImage
    {
        if ($width < 1 || $height < 1) {
            throw new InvalidArgumentException('An image must be at least 1 by 1 pixels.');
        }
        $gd = imagecreatetruecolor($width, $height)
            ?: throw new RuntimeException("Cannot create an image of $width by $height pixels.");
        imagefilledrectangle($gd, 0, 0, $width, $height, $rgb);

        return $gd;
    }

    private static function rgb(string $color): int
    {
        if (!preg_match('/^#[0-9a-f]{6}$/iD', $color)) {
            throw new InvalidArgumentException("Write colours like #ff8800, not: $color");
        }

        return (int) hexdec(substr($color, 1));
    }

    /** Phones often store photos sideways with a note saying how to turn them. This applies the note. */
    private static function upright(GdImage $gd, string $bytes): GdImage
    {
        if (!function_exists('exif_read_data') || !str_starts_with($bytes, "\xFF\xD8")) {
            return $gd;
        }
        $stream = fopen('php://memory', 'w+b');
        fwrite($stream, $bytes);
        rewind($stream);
        $orientation = (@exif_read_data($stream) ?: [])['Orientation'] ?? 1;
        fclose($stream);

        // GD turns images anticlockwise.
        $angle = [3 => 180, 4 => 180, 5 => 270, 6 => 270, 7 => 90, 8 => 90][$orientation] ?? 0;
        if ($angle) {
            $gd = imagerotate($gd, $angle, 0) ?: throw new RuntimeException('Cannot turn the photo upright.');
        }
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($gd, IMG_FLIP_HORIZONTAL);
        }

        return $gd;
    }
}
