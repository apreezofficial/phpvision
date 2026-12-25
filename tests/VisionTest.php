<?php

declare(strict_types=1);

namespace PhpVision\Tests;

use InvalidArgumentException;
use PhpVision\Box;
use PhpVision\GrayImage;
use PhpVision\Image;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class VisionTest extends TestCase
{
    /** @param list<array{int, int, int, int, int}> $rectangles x, y, width, height and colour */
    private static function scene(int $width, int $height, array $rectangles, string $background = '#000000'): Image
    {
        $gd = Image::create($width, $height, $background)->toGd();
        foreach ($rectangles as [$x, $y, $w, $h, $color]) {
            imagefilledrectangle($gd, $x, $y, $x + $w - 1, $y + $h - 1, $color);
        }

        return Image::fromGd($gd);
    }

    /** Repeatable random texture, so there is only one right answer when searching. */
    private static function texture(int $width, int $height): GrayImage
    {
        $random = new \Random\Randomizer(new \Random\Engine\Mt19937(7));
        $pixels = [];
        for ($i = 0; $i < $width * $height; $i++) {
            $pixels[] = $random->getInt(0, 255);
        }

        return (new GrayImage($width, $height, $pixels))->blur(2);
    }

    public function testGrayWeighsColoursByBrightness(): void
    {
        $image = self::scene(4, 1, [[0, 0, 1, 1, 0xFF0000], [1, 0, 1, 1, 0x00FF00], [2, 0, 1, 1, 0x0000FF], [3, 0, 1, 1, 0xFFFFFF]]);
        self::assertSame([76, 150, 29, 255], $image->gray()->pixels);
    }

    public function testFindsObjectsWithTheirPositionAndSize(): void
    {
        $scene = self::scene(60, 40, [[5, 4, 10, 8, 0xFFFFFF], [30, 20, 30, 20, 0xFFFFFF], [25, 2, 2, 2, 0xFFFFFF]]);
        self::assertEquals(
            [new Box(5, 4, 10, 8, pixels: 80), new Box(30, 20, 30, 20, pixels: 600)],
            $scene->gray()->objects(minPixels: 10),
        );
        self::assertCount(3, $scene->gray()->objects(minPixels: 1));
    }

    public function testShapesOnOppositeSidesDoNotJoinAcrossTheBorder(): void
    {
        self::assertCount(2, self::scene(10, 6, [[0, 1, 1, 4, 0xFFFFFF], [9, 0, 1, 4, 0xFFFFFF]])->gray()->objects(1));
    }

    public function testShapesTouchingAtACornerAreOneObject(): void
    {
        self::assertCount(1, self::scene(10, 10, [[2, 5, 3, 3, 0xFFFFFF], [5, 2, 3, 3, 0xFFFFFF]])->gray()->objects(1));
    }

    public function testThresholdSeparatesTwoShades(): void
    {
        $gray = self::scene(20, 10, [[0, 0, 5, 10, 0xB4B4B4]], '#3c3c3c')->gray();
        self::assertSame(50, array_count_values($gray->threshold()->pixels)[255]);
        self::assertSame(50, array_count_values($gray->threshold(100)->pixels)[255]);
    }

    public function testMaskFindsAColour(): void
    {
        $scene = self::scene(40, 20, [[2, 2, 10, 10, 0xE01010], [20, 2, 10, 10, 0x1010E0]]);
        self::assertEquals([new Box(2, 2, 10, 10, pixels: 100)], $scene->mask('#ff0000')->objects());
    }

    public function testBlurKeepsFlatAreasFlatAndSoftensASpot(): void
    {
        self::assertSame(array_fill(0, 48, 200), (new GrayImage(8, 6, array_fill(0, 48, 200)))->blur()->pixels);

        $spot = array_fill(0, 15 * 11, 0);
        $spot[5 * 15 + 7] = 255;
        $blurred = (new GrayImage(15, 11, $spot))->blur(1)->pixels;
        self::assertSame(41, $blurred[5 * 15 + 7]);
        self::assertSame($blurred[5 * 15 + 6], $blurred[4 * 15 + 7]);
    }

    public function testEdgesAreThinAndFollowTheBorder(): void
    {
        $edges = self::scene(40, 30, [[20, 0, 20, 30, 0xFFFFFF]])->gray()->edges();
        for ($y = 1; $y < 29; $y++) {
            $row = array_keys(array_slice($edges->pixels, $y * 40, 40), 255);
            self::assertCount(1, $row);
            self::assertEqualsWithDelta(19.5, $row[0], 0.5);
        }
        self::assertNotContains(255, self::scene(20, 20, [])->gray()->edges()->pixels);
    }

    public function testWeakEdgesNeedAStrongOne(): void
    {
        $faint = self::scene(40, 30, [[20, 0, 20, 30, 0x202020]])->gray();
        self::assertNotContains(255, $faint->edges(low: 20, high: 200)->pixels);
        self::assertContains(255, $faint->edges(low: 20, high: 50)->pixels);
    }

    /** @return iterable<string, array{int, int, int, int}> */
    public static function places(): iterable
    {
        yield 'small, searched at full size' => [31, 17, 9, 9];
        yield 'large, off the shrunken grid' => [53, 38, 37, 29];
        yield 'top left corner' => [0, 0, 32, 32];
        yield 'bottom right corner' => [83, 67, 37, 23];
        yield 'the whole image' => [0, 0, 120, 90];
    }

    #[DataProvider('places')]
    public function testFindsATemplate(int $x, int $y, int $width, int $height): void
    {
        $image = self::texture(120, 90)->toImage();
        $found = $image->find($image->crop(new Box($x, $y, $width, $height)));
        self::assertNotNull($found);
        self::assertSame([$x, $y, $width, $height], [$found->x, $found->y, $found->width, $found->height]);
        self::assertEqualsWithDelta(1.0, $found->score, 1e-6);
    }

    public function testFindIgnoresBrightnessAndContrast(): void
    {
        $image = self::texture(80, 60);
        $piece = $image->toImage()->crop(new Box(30, 20, 20, 20))->gray();
        $dimmed = new GrayImage(20, 20, array_map(static fn (int $p): int => intdiv($p, 2) + 40, $piece->pixels));
        $found = $image->find($dimmed);
        self::assertSame([30, 20], [$found?->x, $found?->y]);
    }

    public function testFindReturnsNullWhenItIsNotThere(): void
    {
        $image = self::texture(80, 60);
        self::assertNull($image->find($image->toImage()->crop(new Box(30, 20, 20, 20))->gray()->invert()));
        self::assertNull(self::scene(50, 50, [])->gray()->find($image->toImage()->crop(new Box(0, 0, 20, 20))->gray()));
    }

    public function testFindRejectsAFlatTemplate(): void
    {
        $this->expectException(InvalidArgumentException::class);
        self::texture(40, 40)->find(self::scene(10, 10, [])->gray());
    }

    public function testDrawAndCropLeaveTheOriginalAlone(): void
    {
        $image = Image::create(20, 20);
        $drawn = $image->draw([new Box(5, 5, 10, 10)], '#00ff00', 1);
        self::assertSame('#00ff00', $drawn->colorAt(14, 14));
        self::assertSame('#ffffff', $drawn->colorAt(15, 15));
        self::assertSame('#ffffff', $image->colorAt(5, 5));
        $crop = $image->crop(new Box(15, 15, 10, 10));
        self::assertSame([5, 5], [$crop->width(), $crop->height()]);
    }

    public function testFitKeepsTheShapeAndNeverEnlarges(): void
    {
        $small = Image::create(400, 100)->fit(200);
        self::assertSame([200, 50], [$small->width(), $small->height()]);
        self::assertSame(30, Image::create(30, 10)->fit(200)->width());
    }

    public function testTransparentAreasBecomeWhite(): void
    {
        $gd = imagecreatetruecolor(2, 2);
        imagesavealpha($gd, true);
        imagefill($gd, 0, 0, imagecolorallocatealpha($gd, 0, 0, 0, 127));
        ob_start();
        imagepng($gd);
        self::assertSame('#ffffff', Image::fromString((string) ob_get_clean())->colorAt(0, 0));
    }

    /** @return iterable<string, array{string}> */
    public static function formats(): iterable
    {
        foreach (['png', 'jpg', 'webp', 'gif'] as $format) {
            yield $format => [$format];
        }
    }

    #[DataProvider('formats')]
    public function testSavesAndOpens(string $format): void
    {
        $path = tempnam(sys_get_temp_dir(), 'phpvision') . ".$format";
        try {
            self::scene(32, 16, [[0, 0, 16, 16, 0xFFFFFF]])->save($path);
            self::assertEquals([[0, 0, 16, 16]], array_map(
                static fn (Box $b): array => [$b->x, $b->y, $b->width, $b->height],
                Image::open($path)->gray()->objects(),
            ));
        } finally {
            @unlink($path);
            @unlink(substr($path, 0, -strlen($format) - 1));
        }
    }

    /** @return iterable<string, array{int, int, int}> where the photo's first corner ends up on a 32 by 16 picture */
    public static function orientations(): iterable
    {
        yield 'normal' => [1, 0, 0];
        yield 'mirrored' => [2, 1, 0];
        yield 'upside down' => [3, 1, 1];
        yield 'flipped' => [4, 0, 1];
        yield 'mirrored on its side' => [5, 0, 0];
        yield 'turned right' => [6, 1, 0];
        yield 'mirrored on its other side' => [7, 1, 1];
        yield 'turned left' => [8, 0, 1];
    }

    #[DataProvider('orientations')]
    public function testTurnsPhonePhotosUpright(int $orientation, int $right, int $bottom): void
    {
        if (!function_exists('exif_read_data')) {
            self::markTestSkipped('Needs the exif extension.');
        }
        $gd = self::scene(32, 16, [[0, 0, 8, 8, 0xFFFFFF]])->toGd();
        ob_start();
        imagejpeg($gd, null, 95);
        $jpeg = (string) ob_get_clean();
        $exif = "Exif\0\0MM\0*\0\0\0\x08\0\x01\x01\x12\0\x03\0\0\0\x01\0" . chr($orientation) . "\0\0\0\0\0\0";
        $image = Image::fromString("\xFF\xD8\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2));

        self::assertSame($orientation > 4 ? [16, 32] : [32, 16], [$image->width(), $image->height()]);
        $box = $image->gray()->objects()[0];
        self::assertSame([$right * ($image->width() - 8), $bottom * ($image->height() - 8)], [$box->x, $box->y]);
    }

    public function testExplainsBadInput(): void
    {
        $bad = [
            [RuntimeException::class, static fn () => Image::open('/no/such/file.png')],
            [RuntimeException::class, static fn () => Image::fromString('hello')],
            [InvalidArgumentException::class, static fn () => Image::create(5, 5, 'red')],
            [InvalidArgumentException::class, static fn () => Image::create(0, 5)],
            [InvalidArgumentException::class, static fn () => Image::create(5, 5)->fit(0)],
            [InvalidArgumentException::class, static fn () => Image::create(5, 5)->save('x.txt')],
            [InvalidArgumentException::class, static fn () => Image::create(5, 5)->crop(new Box(9, 9, 2, 2))],
            [InvalidArgumentException::class, static fn () => new GrayImage(2, 2, [0])],
        ];
        foreach ($bad as $i => [$class, $call]) {
            try {
                $call();
                self::fail("Case $i was accepted.");
            } catch (InvalidArgumentException | RuntimeException $e) {
                self::assertInstanceOf($class, $e);
            }
        }
    }
}
