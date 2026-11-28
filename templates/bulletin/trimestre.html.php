<?php

declare(strict_types=1);

/** @var array<string, mixed> $b bulletin complet */
/** @var array<string, mixed> $bloc bloc du trimestre */
/** @var bool $provisoire */
/** @var array<string, mixed> $cfg modèle, options et identité de l'école */
require_once __DIR__.'/_fonctions.php';
$e = 'bulletin_e';
$o = $cfg['options'];
$compact = 'compact' === $cfg['modele'];
$sexe = $b['eleve']['sexe'] ?? null;

// Colonnes de détail des évaluations : interrogations (moyenne), devoirs (jusqu'à 4), composition
$detail = (bool) $o['detailEvaluations'];
$nbDevoirs = 1;
if ($detail) {
    foreach ($bloc['matieres'] as $m) {
        $nbDevoirs = max($nbDevoirs, min(4, \count($m['evaluations']['devoir'] ?? [])));
    }
}
$classe = (bool) $o['moyennesClasseMatiere'];
$colsAvantMoyenne = 2 + ($detail ? 2 + $nbDevoirs : 0);
$colsApres = 1 + ($detail ? 1 : 0) + ($o['rangMatiere'] ? 1 : 0) + ($classe ? 2 : 0) + 1; // moy, [moy×coef], [rang], [faible, forte], appréciation

$appreciationMatiere = static function (array $matiere) use ($o): string {
    if (!empty($matiere['appreciation'])) {
        return (string) $matiere['appreciation'];
    }

    return $o['appreciationAutomatique'] ? bulletin_mention($matiere['moyenne'], $o['tranches']) : '';
};
$appreciationConseil = !empty($bloc['appreciation']) ? (string) $bloc['appreciation'] : ($o['appreciationAutomatique'] ? bulletin_mention($bloc['moyenne'], $o['tranches']) : '');

$dernier = $b['periodes'][\count($b['periodes']) - 1] ?? null;
$estDernier = null !== $dernier && $dernier['periode'] === $bloc['periode'];
$recap = (bool) $o['recapTrimestres'] && $estDernier && \count($b['periodes']) > 1;
$bilanClasse = (bool) $o['bilanClasse'] && !empty($bloc['classe']);

$droite = 'Classe : '.$b['classeLibelle']."\nÉlèves classés : ".$bloc['effectif'];
?>
<?php
$nom = $b['ecole'];
$titre = 'BULLETIN DE NOTES';
$ligne2 = $bloc['libelle'].' — année scolaire '.$b['anneeLibelle'];
require __DIR__.'/_entete.html.php';
?>
<?php if ($provisoire) { ?><div class="provisoire">BULLETIN PROVISOIRE — trimestre non clôturé</div><?php } ?>

<table class="eleve">
    <tr><td class="lib">Nom et prénoms</td><td><strong><?= $e($b['eleve']['nom']) ?> <?= $e($b['eleve']['prenoms']) ?></strong></td>
        <td class="lib">Matricule</td><td><?= $e($b['eleve']['matricule'] ?? '') ?></td></tr>
    <tr><td class="lib">Né(e) le</td><td><?= $e(bulletin_date($b['eleve']['dateNaissance'] ?? null)) ?></td>
        <td class="lib">Sexe</td><td><?= $e($sexe ?? '') ?></td></tr>
    <?php if (!$compact) { ?>
    <tr><td class="lib">Classe</td><td><?= $e($b['classeLibelle']) ?></td>
        <td class="lib">Effectif classé</td><td><?= $e($bloc['effectif']) ?></td></tr>
    <?php } ?>
</table>

<table class="notes<?= $detail ? ' detail' : '' ?>">
    <thead><tr>
        <th>Matières</th><th>Coef.</th>
        <?php if ($detail) { ?>
            <th>Interro.</th>
            <?php for ($d = 1; $d <= $nbDevoirs; ++$d) { ?><th>Dev. <?= $d ?></th><?php } ?>
            <th>Compo.</th>
        <?php } ?>
        <th>Moy. /20</th>
        <?php if ($detail) { ?><th>Moy.×Coef</th><?php } ?>
        <?php if ($o['rangMatiere']) { ?><th>Rang</th><?php } ?>
        <?php if ($classe) { ?><th>Moy. faible</th><th>Moy. forte</th><?php } ?>
        <th>Appréciation</th>
    </tr></thead>
    <tbody>
    <?php foreach ($bloc['matieres'] as $matiere) { ?>
        <tr>
            <td><?= $e($matiere['libelle']) ?></td>
            <td class="num"><?= $e(bulletin_coef((float) $matiere['coefficient'])) ?></td>
            <?php if ($detail) {
                $ev = $matiere['evaluations'] ?? ['interrogation' => [], 'devoir' => [], 'composition' => []];
                $compo = $ev['composition'];
                ?>
                <td class="num"><?= $e(bulletin_cellule(bulletin_moyenne_liste($ev['interrogation']))) ?></td>
                <?php for ($d = 0; $d < $nbDevoirs; ++$d) { ?><td class="num"><?= $e(bulletin_cellule($ev['devoir'][$d] ?? null)) ?></td><?php } ?>
                <td class="num"><?= $e(bulletin_cellule(1 === \count($compo) ? $compo[0] : bulletin_moyenne_liste($compo))) ?></td>
            <?php } ?>
            <td class="num"><strong><?= $e(bulletin_nombre($matiere['moyenne'])) ?></strong></td>
            <?php if ($detail) { ?><td class="num"><?= $e(null === $matiere['moyenne'] ? '—' : bulletin_nombre($matiere['moyenne'] * (float) $matiere['coefficient'])) ?></td><?php } ?>
            <?php if ($o['rangMatiere']) { ?><td class="num"><?= $e(bulletin_rang($matiere['rang'])) ?></td><?php } ?>
            <?php if ($classe) { ?>
                <td class="num"><?= $e(bulletin_nombre($matiere['min'] ?? null)) ?></td>
                <td class="num"><?= $e(bulletin_nombre($matiere['max'] ?? null)) ?></td>
            <?php } ?>
            <td class="appr"><?= $e($appreciationMatiere($matiere)) ?></td>
        </tr>
    <?php } ?>
        <tr class="total">
            <td colspan="<?= $colsAvantMoyenne ?>">MOYENNE GÉNÉRALE</td>
            <td class="num"><?= $e(bulletin_nombre($bloc['moyenne'])) ?> / 20</td>
            <td class="num" colspan="<?= $colsApres - 1 ?>">Rang : <?= $e(bulletin_rang($bloc['rang'], $bloc['effectif'])) ?></td>
        </tr>
    </tbody>
</table>

<?php if ($bilanClasse || $recap) { ?>
<table class="bilans"><tr>
    <td>
        <div class="t">Bilan de l'élève</div>
        Moyenne du trimestre : <strong><?= $e(bulletin_nombre($bloc['moyenne'])) ?> / 20</strong><br>
        Rang : <strong><?= $e(bulletin_rang_long($bloc['rang'], $sexe)) ?></strong> sur <?= $e($bloc['effectif']) ?>
    </td>
    <?php if ($recap) { ?>
    <td>
        <div class="t">Récapitulatif de l'année</div>
        <?php foreach ($b['periodes'] as $p) { ?><?= $e($p['libelle']) ?> : <strong><?= $e(bulletin_nombre($p['moyenne'])) ?></strong><br><?php } ?>
        <?php if (null !== $b['moyenneAnnuelle']) { ?>Moyenne annuelle : <strong><?= $e(bulletin_nombre($b['moyenneAnnuelle'])) ?> / 20</strong><?php } ?>
    </td>
    <?php } ?>
    <?php if ($bilanClasse) { ?>
    <td>
        <div class="t">Bilan de la classe</div>
        Moyenne la plus forte : <strong><?= $e(bulletin_nombre($bloc['classe']['forte'])) ?></strong><br>
        Moyenne la plus faible : <strong><?= $e(bulletin_nombre($bloc['classe']['faible'])) ?></strong><br>
        Moyenne de la classe : <strong><?= $e(bulletin_nombre($bloc['classe']['moyenne'])) ?></strong>
    </td>
    <?php } ?>
</tr></table>
<?php } ?>

<?php if ($o['distinctions']) { ?>
<table class="distinctions"><tr>
    <td class="liste">
        <div class="t">Distinctions et sanctions</div>
        <?php foreach (['Félicitations', 'Encouragements', 'Tableau d\'honneur', 'Avertissement', 'Blâme'] as $mention) { ?>
            <span class="case">☐</span> <?= $e($mention) ?><br>
        <?php } ?>
    </td>
    <td class="conseil">
        <div class="t">Appréciation du conseil de classe</div>
        <?= $e($appreciationConseil) ?>
    </td>
</tr></table>
<?php } else { ?>
<div class="boite"><div class="t">Appréciation du conseil de classe</div><?= $e($appreciationConseil) ?></div>
<?php } ?>

<table class="signatures"><tr>
    <?php foreach ($o['signatures'] as $signature) { ?><td><?= $e($signature) ?></td><?php } ?>
</tr></table>
<div class="pied">
    <?php if ($detail) { ?>Interro. : moyenne des interrogations · Compo. : composition · ABS : absent · DISP : dispensé · NE : non évalué · <?php } ?>
    Notes sur 20 · moyenne de matière = moyenne simple des évaluations · moyenne générale pondérée par les coefficients
</div>
