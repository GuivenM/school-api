<?php

declare(strict_types=1);

namespace App\Tenant\Finance;

use App\Tenant\Entity\AnneeScolaire;
use App\Tenant\Entity\Classe;
use App\Tenant\Entity\Frais;
use App\Tenant\Entity\Inscription;
use App\Tenant\Entity\Paiement;
use App\Tenant\Entity\Parametre;
use App\Tenant\Entity\Remise;
use App\Tenant\Entity\StatutPaiement;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Ce que doit, a payé et reste devoir un élève. Montants en francs CFA entiers.
 * du = frais qui concernent l'élève (année + niveau) − remises ; payé = paiements valides ; reste = du − payé
 * (négatif = trop-perçu, par exemple après l'ajout d'une remise sur une ligne déjà payée).
 */
final class SituationFinanciere
{
    public function __construct(
        #[Autowire(service: 'doctrine.orm.tenant_entity_manager')]
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function devise(): string
    {
        return $this->em->find(Parametre::class, 'devise')?->getValeur() ?: 'FCFA';
    }

    /** @return array<string, mixed> */
    public function pour(Inscription $inscription): array
    {
        $niveau = $inscription->getClasse()->getNiveau();

        /** @var list<Frais> $baremes */
        $baremes = $this->em->createQuery(
            'SELECT f FROM '.Frais::class.' f WHERE f.annee = :annee AND (f.niveau IS NULL OR f.niveau = :niveau) ORDER BY f.echeance ASC, f.id ASC'
        )->setParameter('annee', $inscription->getAnnee())->setParameter('niveau', $niveau)->getResult();

        $remises = $this->sommesParFrais(Remise::class, 'r', $inscription, false);
        $payes = $this->sommesParFrais(Paiement::class, 'p', $inscription, true);

        $aujourdhui = new \DateTimeImmutable('today');
        $lignes = [];
        $total = ['montant' => 0, 'remise' => 0, 'du' => 0, 'paye' => 0, 'reste' => 0];
        foreach ($baremes as $frais) {
            $remise = $remises[$frais->getId()] ?? 0;
            $paye = $payes[$frais->getId()] ?? 0;
            $du = $frais->getMontant() - $remise;
            $reste = $du - $paye;

            $lignes[] = [
                'frais' => $frais->getId(),
                'libelle' => $frais->getLibelle(),
                'echeance' => $frais->getEcheance()?->format('Y-m-d'),
                'montant' => $frais->getMontant(),
                'remise' => $remise,
                'du' => $du,
                'paye' => $paye,
                'reste' => $reste,
                'enRetard' => $reste > 0 && null !== $frais->getEcheance() && $frais->getEcheance() < $aujourdhui,
            ];
            $total['montant'] += $frais->getMontant();
            $total['remise'] += $remise;
            $total['du'] += $du;
            $total['paye'] += $paye;
            $total['reste'] += $reste;
        }

        return [
            'inscription' => $inscription->getId(),
            'devise' => $this->devise(),
            'lignes' => $lignes,
            'total' => $total,
        ];
    }

    /**
     * Élèves de l'année qui ont un reste à payer, du plus gros au plus petit (filtre facultatif sur une classe).
     *
     * @return array<string, mixed>
     */
    public function impayes(AnneeScolaire $annee, ?Classe $classe): array
    {
        $dql = 'SELECT i, e, c, n FROM '.Inscription::class.' i JOIN i.eleve e JOIN i.classe c JOIN c.niveau n WHERE i.annee = :annee';
        if (null !== $classe) {
            $dql .= ' AND i.classe = :classe';
        }
        $query = $this->em->createQuery($dql.' ORDER BY e.nom ASC, e.prenoms ASC, i.id ASC')->setParameter('annee', $annee);
        if (null !== $classe) {
            $query->setParameter('classe', $classe);
        }
        /** @var list<Inscription> $inscriptions */
        $inscriptions = $query->getResult();

        /** @var list<Frais> $baremes */
        $baremes = $this->em->createQuery('SELECT f FROM '.Frais::class.' f WHERE f.annee = :annee')->setParameter('annee', $annee)->getResult();

        $remises = $this->sommesParInscription(Remise::class, 'r', $annee, false);
        $payes = $this->sommesParInscription(Paiement::class, 'p', $annee, true);

        $lignes = [];
        $totaux = ['du' => 0, 'paye' => 0, 'reste' => 0];
        foreach ($inscriptions as $i) {
            $niveau = $i->getClasse()->getNiveau();
            $du = 0;
            foreach ($baremes as $frais) {
                if ($frais->concerne($niveau)) {
                    $du += $frais->getMontant();
                }
            }
            $du -= $remises[$i->getId()] ?? 0;
            $paye = $payes[$i->getId()] ?? 0;
            $reste = $du - $paye;

            $totaux['du'] += $du;
            $totaux['paye'] += $paye;
            if ($reste > 0) {
                $totaux['reste'] += $reste;
                $lignes[] = [
                    'inscription' => $i->getId(),
                    'eleve' => ['id' => $i->getEleve()->getId(), 'nom' => $i->getEleve()->getNom(), 'prenoms' => $i->getEleve()->getPrenoms(), 'matricule' => $i->getEleve()->getMatricule()],
                    'classe' => ['id' => $i->getClasse()->getId(), 'libelle' => $i->getClasse()->getLibelle()],
                    'statut' => $i->getStatut()->value,
                    'du' => $du,
                    'paye' => $paye,
                    'reste' => $reste,
                ];
            }
        }
        usort($lignes, static fn (array $a, array $b): int => [$b['reste'], $a['eleve']['nom']] <=> [$a['reste'], $b['eleve']['nom']]);

        return ['annee' => $annee->getId(), 'devise' => $this->devise(), 'effectif' => \count($inscriptions), 'effectifImpayes' => \count($lignes), 'totaux' => $totaux, 'eleves' => $lignes];
    }

    /** @return array<string, mixed> */
    public function vuePaiement(Paiement $p): array
    {
        return [
            'id' => $p->getId(),
            'numero' => $p->getNumero(),
            'inscription' => $p->getInscription()->getId(),
            'frais' => $p->getFrais()->getId(),
            'libelle' => $p->getFrais()->getLibelle(),
            'montant' => $p->getMontant(),
            'mode' => $p->getMode()->value,
            'reference' => $p->getReference(),
            'verseur' => $p->getVerseur(),
            'datePaiement' => $p->getDatePaiement()->format('Y-m-d'),
            'statut' => $p->getStatut()->value,
            'motifAnnulation' => $p->getMotifAnnulation(),
            'encaissePar' => $p->getEncaissePar(),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function paiements(Inscription $inscription, bool $valides): array
    {
        $dql = 'SELECT p, f FROM '.Paiement::class.' p JOIN p.frais f WHERE p.inscription = :i';
        if ($valides) {
            $dql .= ' AND p.statut = :valide';
        }
        $query = $this->em->createQuery($dql.' ORDER BY p.datePaiement DESC, p.id DESC')->setParameter('i', $inscription);
        if ($valides) {
            $query->setParameter('valide', StatutPaiement::Valide->value);
        }

        return array_map($this->vuePaiement(...), $query->getResult());
    }

    /** @return array<int, int> montant cumulé par ligne de frais */
    private function sommesParFrais(string $entite, string $alias, Inscription $inscription, bool $seulementValides): array
    {
        $dql = sprintf('SELECT IDENTITY(%1$s.frais) AS frais, SUM(%1$s.montant) AS total FROM %2$s %1$s WHERE %1$s.inscription = :i', $alias, $entite);
        if ($seulementValides) {
            $dql .= sprintf(' AND %s.statut = :valide', $alias);
        }
        $query = $this->em->createQuery($dql.sprintf(' GROUP BY %s.frais', $alias))->setParameter('i', $inscription);
        if ($seulementValides) {
            $query->setParameter('valide', StatutPaiement::Valide->value);
        }

        $sommes = [];
        foreach ($query->getArrayResult() as $ligne) {
            $sommes[(int) $ligne['frais']] = (int) $ligne['total'];
        }

        return $sommes;
    }

    /** @return array<int, int> montant cumulé par inscription de l'année */
    private function sommesParInscription(string $entite, string $alias, AnneeScolaire $annee, bool $seulementValides): array
    {
        $dql = sprintf('SELECT IDENTITY(%1$s.inscription) AS inscription, SUM(%1$s.montant) AS total FROM %2$s %1$s JOIN %1$s.inscription i WHERE i.annee = :annee', $alias, $entite);
        if ($seulementValides) {
            $dql .= sprintf(' AND %s.statut = :valide', $alias);
        }
        $query = $this->em->createQuery($dql.sprintf(' GROUP BY %s.inscription', $alias))->setParameter('annee', $annee);
        if ($seulementValides) {
            $query->setParameter('valide', StatutPaiement::Valide->value);
        }

        $sommes = [];
        foreach ($query->getArrayResult() as $ligne) {
            $sommes[(int) $ligne['inscription']] = (int) $ligne['total'];
        }

        return $sommes;
    }
}
