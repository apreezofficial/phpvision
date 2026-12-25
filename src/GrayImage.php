<?php

declare(strict_types=1);

namespace PhpVision;

use InvalidArgumentException;

/** An image in shades of grey, from 0 (black) to 255 (white). Methods return new images. */
final class GrayImage
{
    /** @param list<int> $pixels row by row, starting at the top left */
    public function __construct(
        public readonly int $width,
        public readonly int $height,
        public readonly array $pixels,
    ) {
        if ($width < 1 || $height < 1 || count($pixels) !== $width * $height) {
            throw new InvalidArgumentException('The number of pixels must be width times height.');
        }
    }

    public function invert(): self
    {
        return $this->with(array_map(static fn (int $p): int => 255 - $p, $this->pixels));
    }

    /** Smooths out noise with a Gaussian blur. A larger $sigma blurs more. */
    public function blur(float $sigma = 1.4): self
    {
        if ($sigma <= 0) {
            throw new InvalidArgumentException('The blur must be greater than 0.');
        }
        $radius = (int) ceil($sigma * 3);
        $kernel = [];
        for ($i = -$radius; $i <= $radius; $i++) {
            $kernel[] = exp(-$i * $i / (2 * $sigma * $sigma));
        }
        $sum = array_sum($kernel);
        $kernel = array_map(static fn (float $k): float => $k / $sum, $kernel);

        // Blurring rows and then columns gives the same result as a square kernel, with far less work.
        $rows = self::blurRows($this->pixels, $this->width, $this->height, $kernel, $radius);
        $columns = self::blurRows($rows, $this->height, $this->width, $kernel, $radius);

        return $this->with(array_map(static fn (float $p): int => (int) round($p), $columns));
    }

    /** Turns pixels brighter than $level white and the rest black. Without a level, it picks one. */
    public function threshold(?int $level = null): self
    {
        $level ??= $this->otsuLevel();

        return $this->with(array_map(static fn (int $p): int => $p > $level ? 255 : 0, $this->pixels));
    }

    /** The level that best separates dark pixels from bright ones (Otsu's method). */
    public function otsuLevel(): int
    {
        $histogram = array_fill(0, 256, 0);
        $total = 0;
        foreach ($this->pixels as $p) {
            $histogram[$p]++;
            $total += $p;
        }
        $count = count($this->pixels);
        $best = $darkCount = $darkTotal = 0;
        $bestSpread = -1.0;
        foreach ($histogram as $level => $n) {
            $darkCount += $n;
            $darkTotal += $level * $n;
            $brightCount = $count - $darkCount;
            if ($darkCount === 0 || $brightCount === 0) {
                continue;
            }
            $gap = $darkTotal / $darkCount - ($total - $darkTotal) / $brightCount;
            $spread = (float) $darkCount * $brightCount * $gap * $gap;
            if ($spread > $bestSpread) {
                $bestSpread = $spread;
                $best = $level;
            }
        }

        return $best;
    }

    /**
     * Finds thin white outlines on black (Canny edge detection).
     *
     * Edges stronger than $high are kept, along with any edges stronger than $low that touch them.
     */
    public function edges(float $low = 50, float $high = 100, float $blur = 1.4): self
    {
        if ($low > $high) {
            throw new InvalidArgumentException('The low limit cannot be above the high limit.');
        }
        $p = ($blur > 0 ? $this->blur($blur) : $this)->pixels;
        $w = $this->width;
        $size = count($p);
        $strength = array_fill(0, $size, 0.0);
        $step = array_fill(0, $size, 1);

        // Sobel: how quickly the brightness changes at each pixel, and in which direction.
        for ($y = 1; $y < $this->height - 1; $y++) {
            for ($i = $y * $w + 1, $end = $i + $w - 2; $i < $end; $i++) {
                $a = $p[$i - $w - 1];
                $b = $p[$i - $w + 1];
                $c = $p[$i + $w - 1];
                $d = $p[$i + $w + 1];
                $gx = $b + 2 * $p[$i + 1] + $d - $a - 2 * $p[$i - 1] - $c;
                $gy = $c + 2 * $p[$i + $w] + $d - $a - 2 * $p[$i - $w] - $b;
                $strength[$i] = sqrt($gx * $gx + $gy * $gy);
                $ax = abs($gx);
                $ay = abs($gy);
                // 0.414 is tan(22.5 degrees), the border between straight and diagonal.
                $step[$i] = match (true) {
                    $ay <= 0.414 * $ax => 1,
                    $ax <= 0.414 * $ay => $w,
                    ($gx > 0) === ($gy > 0) => $w + 1,
                    default => $w - 1,
                };
            }
        }

        // Keep only the peak across each edge, so outlines are one pixel wide.
        $weak = [];
        $stack = [];
        for ($i = $w; $i < $size - $w; $i++) {
            $s = $strength[$i];
            if ($s > $low && $s > $strength[$i - $step[$i]] && $s >= $strength[$i + $step[$i]]) {
                $weak[$i] = true;
                if ($s > $high) {
                    $stack[] = $i;
                }
            }
        }

        // Follow each strong edge along the weaker pixels it touches.
        $out = array_fill(0, $size, 0);
        while ($stack) {
            $i = array_pop($stack);
            if (!isset($weak[$i])) {
                continue;
            }
            unset($weak[$i]);
            $out[$i] = 255;
            array_push($stack, $i - $w - 1, $i - $w, $i - $w + 1, $i - 1, $i + 1, $i + $w - 1, $i + $w, $i + $w + 1);
        }

        return $this->with($out);
    }

    /**
     * Finds each separate bright shape on a dark background, from top to bottom.
     *
     * Pixels of 128 and over count as bright. Shapes that touch, even at a corner, count as one.
     *
     * @return list<Box>
     */
    public function objects(int $minPixels = 20): array
    {
        $w = $this->width;
        $todo = array_filter($this->pixels, static fn (int $p): bool => $p > 127);
        $boxes = [];
        foreach ($todo as $start => $_) {
            if (!isset($todo[$start])) {
                continue;
            }
            unset($todo[$start]);
            $stack = [$start];
            $count = 0;
            $left = $right = $start % $w;
            $top = $bottom = intdiv($start, $w);
            while ($stack) {
                $i = array_pop($stack);
                $x = $i % $w;
                $y = intdiv($i, $w);
                $count++;
                $left = min($left, $x);
                $right = max($right, $x);
                $bottom = max($bottom, $y);
                for ($dx = $x > 0 ? -1 : 0, $end = $x < $w - 1 ? 1 : 0; $dx <= $end; $dx++) {
                    foreach ([$i - $w + $dx, $i + $dx, $i + $w + $dx] as $next) {
                        if (isset($todo[$next])) {
                            unset($todo[$next]);
                            $stack[] = $next;
                        }
                    }
                }
            }
            if ($count >= $minPixels) {
                $boxes[] = new Box($left, $top, $right - $left + 1, $bottom - $top + 1, pixels: $count);
            }
        }

        return $boxes;
    }

    /**
     * Finds the place that looks most like a smaller image, or null if nothing scores $minScore.
     *
     * Changes in brightness and contrast are fine. The size and rotation must be the same.
     */
    public function find(self $template, float $minScore = 0.8): ?Box
    {
        if ($template->width > $this->width || $template->height > $this->height) {
            throw new InvalidArgumentException('The image to find is larger than the image to search.');
        }
        if (min($template->pixels) === max($template->pixels)) {
            throw new InvalidArgumentException('The image to find is one flat colour, so it could be anywhere.');
        }

        // Search a shrunken copy first, then check the best places at full size.
        $scale = max(1, intdiv(min($template->width, $template->height), 8));
        $small = $scale > 1 ? $template->shrink($scale) : $template;
        while ($scale > 1 && min($small->pixels) === max($small->pixels)) {
            $scale = intdiv($scale, 2);
            $small = $scale > 1 ? $template->shrink($scale) : $template;
        }
        $image = $scale > 1 ? $this->shrink($scale) : $this;
        $places = $image->match($small, 0, 0, $image->width - $small->width, $image->height - $small->height, 8);

        if ($scale > 1) {
            $refined = [];
            foreach ($places as [, $x, $y]) {
                array_push($refined, ...$this->match(
                    $template,
                    max(0, ($x - 1) * $scale),
                    max(0, ($y - 1) * $scale),
                    min($this->width - $template->width, ($x + 1) * $scale),
                    min($this->height - $template->height, ($y + 1) * $scale),
                    1,
                ));
            }
            rsort($refined);
            $places = $refined;
        }
        if (!$places || $places[0][0] < $minScore) {
            return null;
        }
        [$score, $x, $y] = $places[0];

        return new Box($x, $y, $template->width, $template->height, score: $score);
    }

    public function toImage(): Image
    {
        $gd = imagecreatetruecolor($this->width, $this->height);
        foreach ($this->pixels as $i => $p) {
            imagesetpixel($gd, $i % $this->width, intdiv($i, $this->width), $p * 0x010101);
        }

        return Image::fromGd($gd);
    }

    public function save(string $path): void
    {
        $this->toImage()->save($path);
    }

    /** @param list<int> $pixels */
    private function with(array $pixels): self
    {
        return new self($this->width, $this->height, $pixels);
    }

    /** Averages each $scale by $scale square into one pixel. Leftover rows and columns are dropped. */
    private function shrink(int $scale): self
    {
        $width = intdiv($this->width, $scale);
        $height = intdiv($this->height, $scale);
        $area = $scale * $scale;
        $pixels = [];
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $sum = 0;
                for ($dy = 0; $dy < $scale; $dy++) {
                    $row = ($y * $scale + $dy) * $this->width + $x * $scale;
                    for ($dx = 0; $dx < $scale; $dx++) {
                        $sum += $this->pixels[$row + $dx];
                    }
                }
                $pixels[] = intdiv($sum, $area);
            }
        }

        return new self($width, $height, $pixels);
    }

    /**
     * Scores the template at every position in a range (normalised cross-correlation).
     *
     * @return list<array{float, int, int}> the best places as score, x and y, best first
     */
    private function match(self $template, int $left, int $top, int $right, int $bottom, int $keep): array
    {
        $p = $this->pixels;
        $n = count($template->pixels);
        $mean = array_sum($template->pixels) / $n;
        $rows = array_chunk(array_map(static fn (int $t): float => $t - $mean, $template->pixels), $template->width);
        $templateEnergy = 0.0;
        foreach ($rows as $row) {
            foreach ($row as $t) {
                $templateEnergy += $t * $t;
            }
        }

        $best = [];
        for ($y = $top; $y <= $bottom; $y++) {
            for ($x = $left; $x <= $right; $x++) {
                $sum = $squares = 0;
                $cross = 0.0;
                $start = $y * $this->width + $x;
                foreach ($rows as $row) {
                    foreach ($row as $dx => $t) {
                        $v = $p[$start + $dx];
                        $sum += $v;
                        $squares += $v * $v;
                        $cross += $v * $t;
                    }
                    $start += $this->width;
                }
                $energy = $squares - $sum * $sum / $n;
                if ($energy < 1e-6) {
                    continue; // One flat colour, so there is nothing to compare.
                }
                $score = $cross / sqrt($energy * $templateEnergy);
                if (count($best) < $keep || $score > $best[count($best) - 1][0]) {
                    $best[] = [$score, $x, $y];
                    rsort($best);
                    $best = array_slice($best, 0, $keep);
                }
            }
        }

        return $best;
    }

    /**
     * Blurs along each row and returns the result turned on its side, ready for the other direction.
     *
     * @param list<int|float> $pixels
     * @param list<float>     $kernel
     * @return list<float>
     */
    private static function blurRows(array $pixels, int $width, int $height, array $kernel, int $radius): array
    {
        $rows = [];
        for ($y = 0; $y < $height; $y++) {
            $row = array_slice($pixels, $y * $width, $width);
            // Repeat the outer pixels so the borders do not turn dark.
            $rows[] = [...array_fill(0, $radius, $row[0]), ...$row, ...array_fill(0, $radius, $row[$width - 1])];
        }
        $out = [];
        for ($x = 0; $x < $width; $x++) {
            foreach ($rows as $row) {
                $sum = 0.0;
                foreach ($kernel as $k => $weight) {
                    $sum += $row[$x + $k] * $weight;
                }
                $out[] = $sum;
            }
        }

        return $out;
    }
}
