<?php

declare(strict_types=1);

namespace PhpVision;

/** A rectangle around something found in an image. */
final readonly class Box
{
    /**
     * @param int|null   $pixels how many pixels the object covers, when it came from objects()
     * @param float|null $score  how good the match is, up to 1.0, when it came from find()
     */
    public function __construct(
        public int $x,
        public int $y,
        public int $width,
        public int $height,
        public ?int $pixels = null,
        public ?float $score = null,
    ) {
    }

    /** @return array{float, float} the x and y of the middle */
    public function center(): array
    {
        return [$this->x + $this->width / 2, $this->y + $this->height / 2];
    }
}
