<?php

declare(strict_types=1);

namespace App\Tenant\Bulletin;

/** Format effectif d'un bulletin : un modèle et ses options (modèle de départ + surcharges de l'école). */
final class FormatBulletin
{
    /** @param array<string, mixed> $options */
    public function __construct(public readonly string $modele, public readonly array $options)
    {
    }

    /** @param array<string, mixed> $surcharges */
    public static function pour(string $modele, array $surcharges = []): self
    {
        $modele = ModelesBulletin::existe($modele) ? $modele : ModelesBulletin::DEFAUT;

        return new self($modele, [...ModelesBulletin::modeles()[$modele]['options'], ...$surcharges]);
    }

    public function option(string $cle): mixed
    {
        return $this->options[$cle] ?? null;
    }

    public function actif(string $cle): bool
    {
        return true === ($this->options[$cle] ?? false);
    }
}
