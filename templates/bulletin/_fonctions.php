<?php

declare(strict_types=1);

/** Aides de mise en forme partagées par les gabarits (échappement HTML obligatoire pour toute donnée affichée). */
if (!function_exists('bulletin_e')) {
    function bulletin_e(mixed $valeur): string
    {
        return htmlspecialchars((string) $valeur, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
    }

    function bulletin_nombre(?float $valeur): string
    {
        return null === $valeur ? '—' : number_format($valeur, 2, ',', ' ');
    }

    function bulletin_coef(float $coefficient): string
    {
        return rtrim(rtrim(number_format($coefficient, 2, ',', ''), '0'), ',');
    }

    function bulletin_rang(?int $rang, ?int $effectif = null): string
    {
        if (null === $rang) {
            return '—';
        }

        return null === $effectif ? (1 === $rang ? '1er' : $rang.'e') : (1 === $rang ? '1er' : $rang.'e').' / '.$effectif;
    }

    /** Rang en toutes lettres : 1er / 1ère (selon le sexe), puis 2e, 3e... */
    function bulletin_rang_long(?int $rang, ?string $sexe = null): string
    {
        if (null === $rang) {
            return '—';
        }

        return 1 === $rang ? ('F' === $sexe ? '1ère' : '1er') : $rang.'e';
    }

    /** Mention automatique d'une moyenne selon les tranches de l'école (la tranche la plus haute dont le minimum est atteint). */
    function bulletin_mention(?float $moyenne, array $tranches): string
    {
        if (null === $moyenne) {
            return '';
        }
        $mention = '';
        foreach ($tranches as $tranche) {
            if ($moyenne >= $tranche['min']) {
                $mention = $tranche['libelle'];
            }
        }

        return $mention;
    }

    /** Cellule de détail d'une évaluation : nombre (virgule), ou texte (ABS, DISP, NE) ; vide si absente. */
    function bulletin_cellule(mixed $valeur): string
    {
        if (null === $valeur || '' === $valeur) {
            return '';
        }

        return \is_string($valeur) ? $valeur : number_format((float) $valeur, 2, ',', ' ');
    }

    /** Moyenne des valeurs numériques d'une liste (null s'il n'y en a pas). */
    function bulletin_moyenne_liste(array $valeurs): ?float
    {
        $nombres = array_filter($valeurs, static fn (mixed $v): bool => \is_int($v) || \is_float($v));

        return [] === $nombres ? null : round(array_sum($nombres) / \count($nombres), 2);
    }

    function bulletin_date(?string $iso): string
    {
        return null === $iso ? '' : (new DateTimeImmutable($iso))->format('d/m/Y');
    }
}
