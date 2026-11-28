<?php

declare(strict_types=1);

/**
 * @var array<string, mixed> $id    identité de l'école (ParametresEcole::identitePdf)
 * @var string               $titre
 * @var string               $ligne2
 */
require_once __DIR__.'/../bulletin/_fonctions.php';
$e = 'bulletin_e';
$logo = null !== ($id['logoUri'] ?? null) ? '<img class="logo" src="'.$id['logoUri'].'" alt="">' : '';
?>
<table class="entete"><tr>
    <td class="logo-cell"><?= $logo ?></td>
    <td>
        <?php if (!empty($id['pays'])) { ?><div class="pays"><?= $e($id['pays']) ?></div><?php } ?>
        <div class="nom-ecole"><?= $e($id['nom']) ?></div>
        <?php if (!empty($id['adresse'])) { ?><div class="coord"><?= $e($id['adresse']) ?></div><?php } ?>
        <?php if (!empty($id['telephone']) || !empty($id['email'])) { ?><div class="coord"><?= $e(implode(' · ', array_filter([$id['telephone'] ?? null, $id['email'] ?? null]))) ?></div><?php } ?>
        <?php if (!empty($id['slogan'])) { ?><div class="slogan"><?= $e($id['slogan']) ?></div><?php } ?>
    </td>
    <td class="logo-cell"></td>
</tr></table>
<div class="titre"><?= $e($titre) ?></div>
<div class="sous-titre"><?= $e($ligne2) ?></div>
