<?php

declare(strict_types=1);

namespace App\Tenant\Import;

use App\Tenant\Entity\AnneeScolaire;
use App\Tenant\Entity\Classe;
use App\Tenant\Entity\Eleve;
use App\Tenant\Entity\Inscription;
use App\Tenant\Entity\Sexe;
use App\Tenant\Entity\StatutInscription;
use App\Tenant\Entity\TypeInscription;
use App\Tenant\MatriculeGenerator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\String\Slugger\AsciiSlugger;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Import d'élèves (et de leur inscription dans une année) depuis un tableau lu par TableurLecteur.
 *
 * Colonnes : nom, prenoms, sexe, date_naissance (obligatoires) ; lieu_naissance, adresse, matricule, classe, type, provenance.
 * Tout ou rien : en confirmation, une seule ligne invalide empêche toute écriture. Un élève déjà connu (mêmes nom, prénoms et
 * date de naissance) n'est pas recréé : avec une année, il est simplement inscrit (réinscription), sauf s'il l'est déjà.
 */
final class ImportEleves
{
    public const COLONNES = ['nom', 'prenoms', 'sexe', 'date_naissance', 'lieu_naissance', 'adresse', 'matricule', 'classe', 'type', 'provenance'];

    private const ALIAS = [
        'nom' => ['nom', 'nom_de_famille', 'nom_eleve'],
        'prenoms' => ['prenoms', 'prenom', 'prenom_s'],
        'sexe' => ['sexe', 'genre'],
        'date_naissance' => ['date_naissance', 'date_de_naissance', 'naissance', 'ne_le', 'ne_e_le'],
        'lieu_naissance' => ['lieu_naissance', 'lieu_de_naissance', 'ne_a', 'ne_e_a'],
        'adresse' => ['adresse', 'domicile'],
        'matricule' => ['matricule', 'numero_matricule'],
        'classe' => ['classe', 'classe_demandee'],
        'type' => ['type', 'type_inscription'],
        'provenance' => ['provenance', 'etablissement_precedent', 'ecole_precedente'],
    ];

    private const OBLIGATOIRES = ['nom', 'prenoms', 'sexe', 'date_naissance'];

    public function __construct(
        #[Autowire(service: 'doctrine.orm.tenant_entity_manager')]
        private readonly EntityManagerInterface $em,
        private readonly ValidatorInterface $validator,
        private readonly MatriculeGenerator $matricules,
    ) {
    }

    /**
     * @param array{entetes: list<string>, lignes: list<array{numero: int, valeurs: list<string>}>} $tableau
     *
     * @return array<string, mixed> rapport (aperçu ou résultat de l'import)
     */
    public function executer(array $tableau, ?AnneeScolaire $annee, ?Classe $classeDefaut, TypeInscription $typeDefaut, bool $confirmer): array
    {
        [$index, $ignorees] = $this->indexColonnes($tableau['entetes']);
        $requises = self::OBLIGATOIRES;
        if (null !== $annee && null === $classeDefaut) {
            $requises[] = 'classe';
        }
        $manquantes = array_values(array_diff($requises, array_keys($index)));
        if ([] !== $manquantes) {
            throw new TableurException('Colonnes manquantes : '.implode(', ', $manquantes).'. Colonnes attendues : '.implode(', ', self::COLONNES).'.');
        }

        $classes = [];
        if (null !== $annee) {
            /** @var list<Classe> $liste */
            $liste = $this->em->getRepository(Classe::class)->findBy(['annee' => $annee]);
            foreach ($liste as $classe) {
                $classes[$this->cle($classe->getLibelle())] = $classe;
            }
        }

        $erreurs = [];
        $operations = [];
        $apercu = [];
        $vus = [];
        $resume = ['nouveauxEleves' => 0, 'elevesExistants' => 0, 'inscriptions' => 0];

        foreach ($tableau['lignes'] as $ligne) {
            $numero = $ligne['numero'];
            $d = [];
            foreach ($index as $colonne => $position) {
                $d[$colonne] = trim($ligne['valeurs'][$position] ?? '');
            }
            $messages = [];

            $sexe = $this->sexe($d['sexe'] ?? '');
            if (null === $sexe) {
                $messages[] = 'sexe : valeur « '.($d['sexe'] ?? '').' » non reconnue (M ou F).';
            }
            $naissance = $this->date($d['date_naissance'] ?? '');
            if (null === $naissance) {
                $messages[] = 'date_naissance : date « '.($d['date_naissance'] ?? '').' » non reconnue (JJ/MM/AAAA ou AAAA-MM-JJ).';
            }
            if ('' === ($d['nom'] ?? '') || '' === ($d['prenoms'] ?? '')) {
                $messages[] = 'nom et prenoms sont obligatoires.';
            }

            $classe = $classeDefaut;
            if (null !== $annee && '' !== ($d['classe'] ?? '')) {
                $classe = $classes[$this->cle($d['classe'])] ?? null;
                if (null === $classe) {
                    $messages[] = 'classe : « '.$d['classe'].' » n\'existe pas dans cette année scolaire.';
                }
            } elseif (null !== $annee && null === $classe) {
                $messages[] = 'classe : obligatoire.';
            }

            $type = $typeDefaut;
            if ('' !== ($d['type'] ?? '')) {
                $type = TypeInscription::tryFrom($this->cle($d['type']));
                if (null === $type) {
                    $messages[] = 'type : « '.$d['type'].' » inconnu ('.implode(', ', array_map(static fn (TypeInscription $t): string => $t->value, TypeInscription::cases())).').';
                }
            }

            if ([] === $messages) {
                $doublon = $this->cle($d['nom']).'|'.$this->cle($d['prenoms']).'|'.$naissance->format('Y-m-d');
                if (isset($vus[$doublon])) {
                    $messages[] = sprintf('doublon de la ligne %d dans le fichier.', $vus[$doublon]);
                }
                $vus[$doublon] ??= $numero;
                if ('' !== ($d['matricule'] ?? '')) {
                    $cleMatricule = 'M|'.mb_strtolower($d['matricule']);
                    if (isset($vus[$cleMatricule])) {
                        $messages[] = sprintf('matricule déjà utilisé à la ligne %d.', $vus[$cleMatricule]);
                    }
                    $vus[$cleMatricule] ??= $numero;
                }
            }

            $eleve = null;
            $inscription = null;
            $action = null;
            if ([] === $messages) {
                $existant = $this->em->getRepository(Eleve::class)->findOneBy(['nom' => $d['nom'], 'prenoms' => $d['prenoms'], 'dateNaissance' => $naissance]);
                if (null !== $existant) {
                    if (null === $annee) {
                        $messages[] = 'cet élève existe déjà (mêmes nom, prénoms et date de naissance).';
                    }
                    $eleve = $existant;
                    $action = 'inscrire_existant';
                } else {
                    $eleve = new Eleve();
                    $eleve->setNom($d['nom']);
                    $eleve->setPrenoms($d['prenoms']);
                    $eleve->setSexe($sexe);
                    $eleve->setDateNaissance($naissance);
                    $eleve->setLieuNaissance('' === ($d['lieu_naissance'] ?? '') ? null : $d['lieu_naissance']);
                    $eleve->setAdresse('' === ($d['adresse'] ?? '') ? null : $d['adresse']);
                    $eleve->setMatricule('' === ($d['matricule'] ?? '') ? null : $d['matricule']);
                    $action = 'creer';
                    $messages = [...$messages, ...$this->violations($this->validator->validate($eleve))];
                }

                if (null !== $annee && null !== $classe && [] === $messages) {
                    $inscription = new Inscription();
                    $inscription->setEleve($eleve);
                    $inscription->setAnnee($annee);
                    $inscription->setClasse($classe);
                    $inscription->setType($type);
                    $inscription->setStatut(StatutInscription::EnCours);
                    $inscription->setProvenance('' === ($d['provenance'] ?? '') ? null : mb_substr($d['provenance'], 0, 255));
                    // Un élève pas encore enregistré n'a pas d'identifiant : le contrôle d'unicité (élève, année) ne peut pas
                    // s'exécuter et il est sans objet. La classe (de l'année) et l'élève actif sont garantis plus haut.
                    if (null !== $eleve->getId()) {
                        $messages = [...$messages, ...$this->violations($this->validator->validate($inscription))];
                    }
                }
            }

            if ([] !== $messages) {
                $erreurs[] = ['ligne' => $numero, 'messages' => $messages];
            } else {
                $operations[] = [$eleve, $inscription, $action];
                'creer' === $action ? ++$resume['nouveauxEleves'] : ++$resume['elevesExistants'];
                null !== $inscription && ++$resume['inscriptions'];
            }
            if (\count($apercu) < 20) {
                $apercu[] = ['ligne' => $numero, 'nom' => $d['nom'] ?? '', 'prenoms' => $d['prenoms'] ?? '', 'sexe' => $sexe?->value, 'dateNaissance' => $naissance?->format('Y-m-d'), 'classe' => $classe?->getLibelle(), 'action' => [] === $messages ? $action : 'erreur'];
            }
        }

        $rapport = [
            'confirme' => $confirmer,
            'importe' => false,
            'lignes' => \count($tableau['lignes']),
            'valides' => \count($operations),
            'colonnesIgnorees' => $ignorees,
            'erreurs' => $erreurs,
            'resume' => $resume,
            'apercu' => $apercu,
            'avertissements' => [],
        ];
        if (!$confirmer || [] !== $erreurs) {
            return $rapport;
        }

        $classesTouchees = $this->em->wrapInTransaction(function () use ($operations, $annee): array {
            $touchees = [];
            foreach ($operations as [$eleve, $inscription, $action]) {
                if ('creer' === $action) {
                    if (null === $eleve->getMatricule() && null !== $annee && null !== $inscription) {
                        $eleve->setMatricule($this->matricules->generer($annee));
                    }
                    $this->em->persist($eleve);
                }
                if (null !== $inscription) {
                    if (null === $eleve->getMatricule() && null !== $annee) {
                        $eleve->setMatricule($this->matricules->generer($annee));
                    }
                    $this->em->persist($inscription);
                    $touchees[$inscription->getClasse()->getId()] = $inscription->getClasse();
                }
                // Un flush par ligne : le générateur de matricules voit ainsi les élèves déjà importés.
                $this->em->flush();
            }

            return $touchees;
        });

        foreach ($classesTouchees as $classe) {
            $max = $classe->getEffectifMax();
            if (null === $max) {
                continue;
            }
            $effectif = (int) $this->em->getRepository(Inscription::class)->createQueryBuilder('i')
                ->select('COUNT(i.id)')->where('i.classe = :c')->andWhere('i.statut = :s')
                ->setParameter('c', $classe)->setParameter('s', StatutInscription::EnCours)->getQuery()->getSingleScalarResult();
            if ($effectif > $max) {
                $rapport['avertissements'][] = sprintf('%s : effectif maximum dépassé (%d élèves pour %d places).', $classe->getLibelle(), $effectif, $max);
            }
        }
        $rapport['importe'] = true;

        return $rapport;
    }

    /** @return array{0: array<string, int>, 1: list<string>} colonne canonique => position, et colonnes ignorées */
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

    private function cle(string $texte): string
    {
        return (new AsciiSlugger())->slug(trim($texte), '_')->lower()->toString();
    }

    private function sexe(string $valeur): ?Sexe
    {
        return match ($this->cle($valeur)) {
            'm', 'masculin', 'garcon', 'g', 'h', 'homme' => Sexe::Masculin,
            'f', 'feminin', 'fille' => Sexe::Feminin,
            default => null,
        };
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

    /** @return list<string> */
    private function violations(iterable $violations): array
    {
        $messages = [];
        foreach ($violations as $violation) {
            $messages[] = $violation->getPropertyPath().' : '.$violation->getMessage();
        }

        return $messages;
    }
}
