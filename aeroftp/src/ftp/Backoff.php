<?php
declare(strict_types=1);

namespace AeroFTP;

/** Attente exponentielle plafonnée, avec une gigue de ±20 % (les workers ne reviennent pas tous ensemble). */
final class Backoff
{
    public function __construct(private float $base = 2.0, private float $max = 300.0, private float $jitter = 0.2)
    {
    }

    public function delay(int $attempt): float
    {
        $raw = min($this->max, $this->base * 2 ** max(0, $attempt - 1));
        return $raw * (1 + (random_int(-1000, 1000) / 1000) * $this->jitter);
    }
}
