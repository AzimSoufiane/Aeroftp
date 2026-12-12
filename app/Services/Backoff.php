<?php
declare(strict_types=1);

namespace AeroFTP\Services;

/** Backoff exponentiel plafonné avec gigue de ±20 %. */
final class Backoff
{
    public function __construct(private float $base = 2.0, private float $max = 300.0, private float $jitter = 0.2)
    {
    }

    public function delay(int $attempt): float
    {
        $raw = min($this->max, $this->base * 2 ** max(0, $attempt - 1));
        if ($this->jitter > 0) {
            $raw *= 1 + (mt_rand(-1000, 1000) / 1000) * $this->jitter;
        }
        return max(0.0, $raw);
    }
}
