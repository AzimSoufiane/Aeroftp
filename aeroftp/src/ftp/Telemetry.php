<?php
declare(strict_types=1);

namespace AeroFTP;

/**
 * Lissage du débit par moyenne mobile exponentielle, échantillonné toutes les 500 ms :
 * R(t) = α · ΔB/Δt + (1 − α) · R(t − 1), α = 0,25
 */
final class Telemetry
{
    public float $rate = 0.0;
    private float $last;
    private int $pending = 0;
    private bool $primed = false;

    public function __construct(private float $alpha = 0.25, private float $interval = 0.5, private ?\Closure $clock = null)
    {
        $this->last = $this->now();
    }

    private function now(): float
    {
        return $this->clock ? ($this->clock)() : hrtime(true) / 1e9;
    }

    /** Ajoute des octets ; retourne true si un nouvel échantillon a été calculé. */
    public function add(int $bytes): bool
    {
        $this->pending += $bytes;
        $now = $this->now();
        $dt = $now - $this->last;
        if ($dt < $this->interval) {
            return false;
        }
        $instant = $this->pending / $dt;
        $this->rate = $this->primed ? $this->alpha * $instant + (1 - $this->alpha) * $this->rate : $instant;
        $this->primed = true;
        $this->last = $now;
        $this->pending = 0;
        return true;
    }

    /** Secondes restantes, ou null si le débit est nul. */
    public function eta(int $remaining): ?int
    {
        return $remaining <= 0 ? 0 : ($this->rate >= 1 ? (int) ceil($remaining / $this->rate) : null);
    }
}
