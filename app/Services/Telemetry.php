<?php
declare(strict_types=1);

namespace AeroFTP\Services;

/**
 * Lissage du débit par moyenne mobile exponentielle, échantillonné toutes les 500 ms :
 * R_ema(t) = α · ΔB/Δt + (1 − α) · R_ema(t − 1), α = 0.25
 */
final class Telemetry
{
    public float $rate = 0.0;
    private float $lastT;
    private int $lastBytes = 0;
    private int $total = 0;
    private bool $primed = false;

    public function __construct(private float $alpha = 0.25, private float $interval = 0.5, private ?\Closure $clock = null)
    {
        $this->lastT = $this->now();
    }

    private function now(): float
    {
        return $this->clock ? ($this->clock)() : microtime(true);
    }

    /** Ajoute des octets ; retourne true si un nouvel échantillon a été calculé. */
    public function add(int $bytes): bool
    {
        $this->total += $bytes;
        $now = $this->now();
        $dt = $now - $this->lastT;
        if ($dt < $this->interval) {
            return false;
        }
        $instant = ($this->total - $this->lastBytes) / $dt;
        $this->rate = $this->primed ? $this->alpha * $instant + (1 - $this->alpha) * $this->rate : $instant;
        $this->primed = true;
        $this->lastT = $now;
        $this->lastBytes = $this->total;
        return true;
    }

    public function eta(int $remaining): ?float
    {
        if ($remaining <= 0) {
            return 0.0;
        }
        return $this->rate > 0 ? $remaining / $this->rate : null;
    }
}
