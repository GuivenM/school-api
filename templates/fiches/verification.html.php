<?php

declare(strict_types=1);

/**
 * @var array<string, mixed> $d  fiche de classe (FichesClasse::donnees)
 * @var array<string, mixed> $id identité de l'école
 */
require_once __DIR__.'/../bulletin/_fonctions.php';
$e = 'bulletin_e';
$totaux = 'periode' === $d['type'];
$titre = 'FICHE DE VÉRIFICATION DES MOYENNES';
$ligne2 = $d['periode'].' — Classe '.$d['classe'].' — année scolaire '.$d['annee'].' — '.$d['effectif'].' élève(s) classé(s)';
require __DIR__.'/_entete.html.php';
$colonnesStats = $d['statsColonnes'];
?>
<?php if ($d['provisoire']) { ?><div class="provisoire">FICHE PROVISOIRE — résultats non clôturés : à contrôler avant la clôture</div><?php } ?>

<table class="fiche verification">
    <thead><tr>
        <th>N°</th><th>Nom et prénoms</th>
        <?php foreach ($d['colonnes'] as $colonne) { ?>
            <th class="centre"><?= $e($colonne['libelle']) ?><?php if (null !== $colonne['coefficient']) { ?><br><span class="coef">coef. <?= $e(bulletin_coef($colonne['coefficient'])) ?></span><?php } ?></th>
        <?php } ?>
        <?php if ($totaux) { ?><th>Total</th><th>Coef.</th><?php } ?>
        <th>Moy. /20</th><th>Rang</th>
    </tr></thead>
    <tbody>
    <?php foreach ($d['lignes'] as $i => $ligne) { ?>
        <tr>
            <td class="centre"><?= $i + 1 ?></td>
            <td><?= $e($ligne['eleve']['nom']) ?> <?= $e($ligne['eleve']['prenoms']) ?></td>
            <?php foreach ($d['colonnes'] as $colonne) { ?><td class="num"><?= $e(bulletin_nombre($ligne['valeurs'][$colonne['id']] ?? null)) ?></td><?php } ?>
            <?php if ($totaux) { ?>
                <td class="num"><?= $e(bulletin_nombre($ligne['total'])) ?></td>
                <td class="num"><?= $e(null === $ligne['coefficients'] ? '—' : bulletin_coef($ligne['coefficients'])) ?></td>
            <?php } ?>
            <td class="num"><strong><?= $e(bulletin_nombre($ligne['moyenne'])) ?></strong></td>
            <td class="centre"><?= $e(bulletin_rang($ligne['rang'])) ?></td>
        </tr>
    <?php } ?>
    <?php foreach (['moyenne' => 'Moyenne de la classe', 'max' => 'Plus forte', 'min' => 'Plus faible'] as $cle => $libelle) { ?>
        <tr class="stats">
            <td colspan="2"><?= $e($libelle) ?></td>
            <?php foreach ($d['colonnes'] as $colonne) { ?><td class="num"><?= $e(bulletin_nombre($colonnesStats[$colonne['id']][$cle] ?? null)) ?></td><?php } ?>
            <?php if ($totaux) { ?><td></td><td></td><?php } ?>
            <td class="num"><?php
                $generale = $d['stats'] ?? null;
                echo $e(bulletin_nombre(null === $generale ? null : match ($cle) { 'moyenne' => $generale['moyenne'], 'max' => $generale['forte'], default => $generale['faible'] }));
            ?></td>
            <td></td>
        </tr>
    <?php } ?>
    </tbody>
</table>
<div class="pied">Moyennes sur 20 · une case vide signifie « pas de note » · total = somme des moyennes pondérées par les coefficients</div>
