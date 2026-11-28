<?php

declare(strict_types=1);

/**
 * En-tête commun des bulletins.
 *
 * @var array<string, mixed> $cfg      modèle, options et identité de l'école (ParametresEcole::configurationPdf)
 * @var string               $titre    « BULLETIN DE NOTES », « BULLETIN ANNUEL »...
 * @var string               $ligne2   sous-titre (trimestre et année)
 * @var string               $droite   bloc de droite du modèle compact (classe, effectif), en texte brut
 * @var string               $nom      nom de l'école
 */
require_once __DIR__.'/_fonctions.php';
$e = 'bulletin_e';
$id = $cfg['identite'];
$o = $cfg['options'];
$logo = $o['enteteLogo'] && null !== $id['logoUri'] ? '<img class="logo" src="'.$id['logoUri'].'" alt="">' : '';
?>
<?php if ('compact' === $cfg['modele']) { ?>
<table class="entete"><tr>
    <td class="gauche"><?= $logo ?><strong><?= $e($nom) ?></strong></td>
    <td class="centre">
        <div class="titre"><?= $e($titre) ?></div>
        <div><?= $e($ligne2) ?></div>
    </td>
    <td class="droite"><?= nl2br($e($droite)) ?></td>
</tr></table>
<?php } else { ?>
<table class="entete-inst"><tr>
    <td class="logo-cell"><?= $logo ?></td>
    <td class="inst">
        <?php if ($o['entetePays'] && !empty($id['pays'])) { ?><div class="pays"><?= $e($id['pays']) ?></div><?php } ?>
        <div class="nom-ecole"><?= $e($nom) ?></div>
        <?php if ($o['enteteCoordonnees']) { ?>
            <?php if (!empty($id['adresse'])) { ?><div class="coord"><?= $e($id['adresse']) ?></div><?php } ?>
            <?php if (!empty($id['telephone']) || !empty($id['email'])) { ?><div class="coord"><?= $e(implode(' · ', array_filter([$id['telephone'] ?? null, $id['email'] ?? null]))) ?></div><?php } ?>
        <?php } ?>
        <?php if (!empty($id['slogan'])) { ?><div class="slogan"><?= $e($id['slogan']) ?></div><?php } ?>
    </td>
    <td class="logo-cell"></td>
</tr></table>
<div class="titre-inst"><?= $e($titre) ?></div>
<div class="sous-titre"><?= $e($ligne2) ?></div>
<?php } ?>
