<?php

declare(strict_types=1);

namespace App\Tenant\Import;

use App\Tenant\Entity\AnneeScolaire;
use App\Tenant\Entity\Frais;
use App\Tenant\Entity\Niveau;
use App\Tenant\Entity\Paiement;
use App\Tenant\Entity\StatutPaiement;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\String\Slugger\AsciiSlugger;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Import du barème d'une année : une ligne = libellé, montant (FCFA entier), niveau (vide = tous), échéance (facultative).
 * Une ligne qui existe déjà (même année, même niveau, même libellé) est mise à jour si le montant ou l'échéance changent.
 * Tout ou rien.
 */
final class ImportFrais
{
    public const COLONNES = ['libelle', 'montant', 'niveau', 'echeance'];

    private const ALIAS = [
        'libelle' => ['libelle', 'frais', 'designation', 'intitule', 'rubrique'],
        'montant' => ['montant', 'tarif', 'prix', 'montant_fcfa'],
        'niveau' => ['niveau', 'classe', 'niveau_concerne'],
        'echeance' => ['echeance', 'date_echeance', 'date_limite', 'a_payer_avant'],
    ];

    public function __construct(
        #[Autowire(service: 'doctrine.orm.tenant_entity_manager')]
        private readonly EntityManagerInterface $em,
        private readonly ValidatorInterface $validator,
    ) {
    }

    /**
     * @param array{entetes: list<string>, lignes: list<array{numero: int, valeurs: list<string>}>} $tableau
     *
     * @return array<string, mixed>
     */
    public function executer(array $tableau, AnneeScolaire $annee, bool $confirmer): array
    {
        [$index, $ignorees] = $this->indexColonnes($tableau['entetes']);
        $manquantes = array_values(array_diff(['libelle', 'montant'], array_keys($index)));
        if ([] !== $manquantes) {
            throw new TableurException('Colonnes manquantes : '.implode(', ', $manquantes).'. Colonnes attendues : '.implode(', ', self::COLONNES).'.');
        }

        $niveaux = [];
        /** @var list<Niveau> $liste */
        $liste = $this->em->getRepository(Niveau::class)->findAll();
        foreach ($liste as $niveau) {
            $niveaux[$this->cle($niveau->getLibelle())] = $niveau;
            $niveaux[$this->cle($niveau->getCode())] = $niveau;
        }

        $existants = [];
        /** @var list<Frais> $baremes */
        $baremes = $this->em->getRepository(Frais::class)->findBy(['annee' => $annee]);
        foreach ($baremes as $frais) {
            $existants[$this->cleLigne($frais->getNiveau()?->getId(), $frais->getLibelle())] = $frais;
        }

        $erreurs = [];
        $operations = [];
        $apercu = [];
        $vus = [];
        $avertissements = [];
        $resume = ['creees' => 0, 'misesAJour' => 0, 'inchangees' => 0];

        foreach ($tableau['lignes'] as $ligne) {
            $numero = $ligne['numero'];
            $d = [];
            foreach ($index as $colonne => $position) {
                $d[$colonne] = trim($ligne['valeurs'][$position] ?? '');
            }
            $messages = [];

            if ('' === $d['libelle']) {
                $messages[] = 'libelle : obligatoire.';
            }
            $montant = $this->montant($d['montant']);
            if (null === $montant) {
                $messages[] = sprintf('montant : « %s » non reconnu (entier en francs CFA, par exemple 150000 ou 150 000).', $d['montant']);
            }

            $niveau = null;
            $brutNiveau = $d['niveau'] ?? '';
            if ('' !== $brutNiveau && !\in_array($this->cle($brutNiveau), ['tous', 'toutes', 'tous_niveaux', 'tout'], true)) {
                $niveau = $niveaux[$this->cle($brutNiveau)] ?? null;
                if (null === $niveau) {
                    $messages[] = sprintf('niveau : « %s » inconnu (libellé ou code d\'un niveau, ou vide pour tous).', $brutNiveau);
                }
            }

            $echeance = null;
            if ('' !== ($d['echeance'] ?? '')) {
                $echeance = $this->date($d['echeance']);
                if (null === $echeance) {
                    $messages[] = sprintf('echeance : date « %s » non reconnue (JJ/MM/AAAA ou AAAA-MM-JJ).', $d['echeance']);
                }
            }

            $action = null;
            if ([] === $messages) {
                $cle = $this->cleLigne($niveau?->getId(), $d['libelle']);
                if (isset($vus[$cle])) {
                    $messages[] = sprintf('doublon de la ligne %d (même libellé et même niveau).', $vus[$cle]);
                }
                $vus[$cle] ??= $numero;
            }

            $frais = null;
            if ([] === $messages) {
                $frais = $existants[$this->cleLigne($niveau?->getId(), $d['libelle'])] ?? null;
                if (null === $frais) {
                    $frais = new Frais();
                    $frais->setAnnee($annee);
                    $frais->setNiveau($niveau);
                    $frais->setLibelle($d['libelle']);
                    $action = 'creer';
                } elseif ($frais->getMontant() === $montant && $frais->getEcheance()?->format('Y-m-d') === $echeance?->format('Y-m-d')) {
                    $action = 'inchangee';
                } else {
                    $action = 'mettre_a_jour';
                    if ($frais->getMontant() !== $montant && $this->nombrePaiements($frais) > 0) {
                        $avertissements[] = sprintf('Ligne %d « %s » : %d paiement(s) déjà enregistré(s) sur cette ligne ; vérifiez la situation des élèves après le changement de montant.', $numero, $frais->getLibelle(), $this->nombrePaiements($frais));
                    }
                }

                if ('inchangee' !== $action) {
                    // La modification est appliquée à l'objet géré seulement en confirmation (voir plus bas) ; on valide une copie.
                    $candidat = 'creer' === $action ? $frais : clone $frais;
                    $candidat->setMontant($montant);
                    $candidat->setEcheance($echeance);
                    foreach ($this->validator->validate($candidat) as $violation) {
                        $messages[] = $violation->getPropertyPath().' : '.$violation->getMessage();
                    }
                }
            }

            if ([] !== $messages) {
                $erreurs[] = ['ligne' => $numero, 'messages' => $messages];
            } else {
                $operations[] = [$frais, $action, $montant, $echeance];
                match ($action) {
                    'creer' => ++$resume['creees'],
                    'mettre_a_jour' => ++$resume['misesAJour'],
                    default => ++$resume['inchangees'],
                };
            }
            if (\count($apercu) < 20) {
                $apercu[] = ['ligne' => $numero, 'libelle' => $d['libelle'], 'niveau' => $niveau?->getLibelle(), 'montant' => $montant, 'echeance' => $echeance?->format('Y-m-d'), 'action' => [] === $messages ? $action : 'erreur'];
            }
        }

        $rapport = [
            'annee' => $annee->getId(),
            'confirme' => $confirmer,
            'importe' => false,
            'lignes' => \count($tableau['lignes']),
            'valides' => \count($operations),
            'colonnesIgnorees' => $ignorees,
            'erreurs' => $erreurs,
            'resume' => $resume,
            'apercu' => $apercu,
            'avertissements' => $avertissements,
        ];
        if (!$confirmer || [] !== $erreurs) {
            return $rapport;
        }

        foreach ($operations as [$frais, $action, $montant, $echeance]) {
            if ('inchangee' === $action) {
                continue;
            }
            $frais->setMontant($montant);
            $frais->setEcheance($echeance);
            if ('creer' === $action) {
                $this->em->persist($frais);
            }
        }
        $this->em->flush();
        $rapport['importe'] = true;

        return $rapport;
    }

    public function modele(): string
    {
        return "\xEF\xBB\xBF".implode(';', self::COLONNES)."\r\n"
            ."Inscription;50000;;\r\n"
            ."Scolarité;150000;Sixième;31/10/2026\r\n";
    }

    private function nombrePaiements(Frais $frais): int
    {
        return (int) $this->em->createQuery('SELECT COUNT(p.id) FROM '.Paiement::class.' p WHERE p.frais = :f AND p.statut = :s')
            ->setParameter('f', $frais)->setParameter('s', StatutPaiement::Valide->value)->getSingleScalarResult();
    }

    /** Entier en francs CFA : « 150000 », « 150 000 », « 150.000 », « 150 000 FCFA » ; pas de centimes. */
    private function montant(string $texte): ?int
    {
        $texte = preg_replace('/\s+|\x{00A0}|\x{202F}/u', '', $texte) ?? '';
        $texte = preg_replace('/(fcfa|cfa|xof|f)$/i', '', $texte) ?? '';
        if (1 === preg_match('/^\d{1,3}([.,]\d{3})+$/', $texte)) {
            $texte = str_replace(['.', ','], '', $texte);
        } elseif (1 === preg_match('/^(\d+)[.,]0+$/', $texte, $m)) {
            $texte = $m[1];
        }

        return 1 === preg_match('/^\d{1,10}$/', $texte) ? (int) $texte : null;
    }

    private function date(string $valeur): ?\DateTimeImmutable
    {
        foreach (['Y-m-d', 'd/m/Y', 'd-m-Y', 'd.m.Y'] as $format) {
            $date = \DateTimeImmutable::createFromFormat('!'.$format, $valeur);
            if (false !== $date && $date->format($format) === $valeur && (int) $date->format('Y') >= 1900) {
                return $date;
            }
        }

        return null;
    }

    /** @return array{0: array<string, int>, 1: list<string>} */
    private function indexColonnes(array $entetes): array
    {
        $index = [];
        $ignorees = [];
        foreach ($entetes as $position => $entete) {
            $cle = $this->cle($entete);
            $trouvee = null;
            foreach (self::ALIAS as $canonique => $alias) {
                if (\in_array($cle, $alias, true)) {
                    $trouvee = $canonique;
                    break;
                }
            }
            if (null === $trouvee || isset($index[$trouvee])) {
                if ('' !== $entete) {
                    $ignorees[] = $entete;
                }
                continue;
            }
            $index[$trouvee] = $position;
        }

        return [$index, $ignorees];
    }

    private function cleLigne(?int $niveauId, string $libelle): string
    {
        return ($niveauId ?? 0).'|'.$this->cle($libelle);
    }

    private function cle(string $texte): string
    {
        return (new AsciiSlugger())->slug(trim($texte), '_')->lower()->toString();
    }
}
