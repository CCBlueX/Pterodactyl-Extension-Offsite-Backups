<?php

declare(strict_types=1);

namespace OffsiteBackups\Formats;

final readonly class Contents
{
    public function __construct(public int $files, public int $bytes, public int $newest) {}

    public function lacks(self $other): bool
    {
        return $other->files > $this->files || $other->bytes > $this->bytes || $other->newest > $this->newest;
    }
}
