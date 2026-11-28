<?php

declare(strict_types=1);

/**
 * @var array<string, mixed> $d  fiche de classe (FichesClasse::donnees)
 * @var array<string, mixed> $id identité de l'école
 */
require_once __DIR__.'/../bulletin/_fonctions.php';
$e = 'bulletin_e';
$totaux = 'periode' === $d['type'];
$titre = 'FICHE DE RETRAIT DES BULLETINS';
$ligne2 = $d['periode'].' — Classe '.$d['classe'].' — année scolaire '.$d['annee'].' — '.$d['effectif'].' élève(s) classé(s)';
require __DIR__.'/_entete.html.php';
?>
<?php if ($d['provisoire']) { ?><div class="provisoire">FICHE PROVISOIRE — résultats non clôturés</div><?php } ?>

<table class="fiche retrait">
    <thead><tr>
        <th>N°</th><th>Nom et prénoms</th><th>Matricule</th>
        <?php if ($totaux) { ?><th>Total</th><th>Coef.</th><?php } ?>
        <th>Moyenne /20</th><th>Rang</th><th class="date">Date de retrait</th><th class="signature">Signature du parent ou tuteur</th>
    </tr></thead>
    <tbody>
    <?php foreach ($d['lignes'] as $i => $ligne) { ?>
        <tr>
            <td class="centre"><?= $i + 1 ?></td>
            <td><?= $e($ligne['eleve']['nom']) ?> <?= $e($ligne['eleve']['prenoms']) ?></td>
            <td><?= $e($ligne['eleve']['matricule'] ?? '') ?></td>
            <?php if ($totaux) { ?>
                <td class="num"><?= $e(bulletin_nombre($ligne['total'])) ?></td>
                <td class="num"><?= $e(null === $ligne['coefficients'] ? '—' : bulletin_coef($ligne['coefficients'])) ?></td>
            <?php } ?>
            <td class="num"><strong><?= $e(bulletin_nombre($ligne['moyenne'])) ?></strong></td>
            <td class="centre"><?= $e(bulletin_rang($ligne['rang'])) ?></td>
            <td></td><td></td>
        </tr>
    <?php } ?>
    </tbody>
</table>
<div class="pied">Fiche à conserver par l'établissement · notes sur 20 · le rang est calculé sur les élèves ayant une moyenne</div>
