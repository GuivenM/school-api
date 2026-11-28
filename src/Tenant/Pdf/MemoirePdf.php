<?php

declare(strict_types=1);

namespace App\Tenant\Pdf;

/**
 * Dompdf consomme beaucoup de mémoire (une page de bulletin avec logo, un lot de classe...). Les 128 Mo par défaut de PHP ne
 * suffisent pas : on relève la limite pour la génération d'un PDF (jamais en dessous de ce qui est déjà configuré).
 */
final class MemoirePdf
{
    private const MINIMUM_OCTETS = 512 * 1024 * 1024;

    private function __construct()
    {
    }

    public static function preparer(): void
    {
        $actuelle = self::octets((string) \ini_get('memory_limit'));
        if (-1 !== $actuelle && $actuelle < self::MINIMUM_OCTETS) {
            @\ini_set('memory_limit', '512M'); // sans effet si l'hébergeur l'interdit : voir docs/exploitation-pdf.md
        }
        @\set_time_limit(120);
    }

    private static function octets(string $valeur): int
    {
        $valeur = trim($valeur);
        if ('' === $valeur) {
            return 0;
        }
        $nombre = (int) $valeur;
        return match (strtolower(substr($valeur, -1))) {
            'g' => $nombre * 1024 * 1024 * 1024,
            'm' => $nombre * 1024 * 1024,
            'k' => $nombre * 1024,
            default => $nombre,
        };
    }
}
