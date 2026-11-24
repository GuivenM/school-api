<?php

declare(strict_types=1);

/** @var array<string, mixed> $r données du reçu (voir RecuPdf) */
$e = static fn (mixed $v): string => htmlspecialchars((string) $v, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
$f = static fn (int $n): string => number_format($n, 0, ',', ' ').' '.$r['devise'];
?>
<table class="entete"><tr>
    <td><strong><?= $e($r['ecole']) ?></strong><br>Année scolaire <?= $e($r['annee']) ?></td>
    <td><div class="titre">REÇU DE PAIEMENT</div><div class="numero">N° <strong><?= $e($r['numero']) ?></strong> — <?= $e($r['date']) ?></div></td>
</tr></table>
<?php if ($r['annule']) { ?><div class="annule">ANNULÉ<?= null !== $r['motifAnnulation'] ? ' — '.$e($r['motifAnnulation']) : '' ?></div><?php } ?>

<table class="infos">
    <tr><td class="lib">Élève</td><td><strong><?= $e($r['eleve']) ?></strong></td></tr>
    <tr><td class="lib">Matricule / classe</td><td><?= $e($r['matricule']) ?> — <?= $e($r['classe']) ?></td></tr>
    <tr><td class="lib">Objet du paiement</td><td><?= $e($r['libelle']) ?></td></tr>
    <tr><td class="lib">Mode de paiement</td><td><?= $e($r['mode']) ?><?= null !== $r['reference'] ? ' — réf. '.$e($r['reference']) : '' ?></td></tr>
    <?php if (null !== $r['verseur']) { ?><tr><td class="lib">Versé par</td><td><?= $e($r['verseur']) ?></td></tr><?php } ?>
</table>

<div class="montant"><?= $e($f($r['montant'])) ?></div>
<?php if (!$r['annule']) { ?>
<div class="reste">
    <?php if (null !== $r['resteLigne']) { ?>Reste à payer sur « <?= $e($r['libelle']) ?> » : <strong><?= $e($f(max(0, $r['resteLigne']))) ?></strong><br><?php } ?>
    Reste à payer sur l'ensemble de l'année : <strong><?= $e($f(max(0, $r['resteTotal']))) ?></strong>
</div>
<?php } ?>
<div class="signature">Encaissé par : <?= $e($r['encaissePar']) ?><br><br>Cachet et signature</div>
<div class="pied">Les soldes indiqués sont ceux à la date d'édition de ce document.</div>
