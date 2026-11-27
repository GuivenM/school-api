<?php

declare(strict_types=1);

namespace App\Tenant\Import;

use App\Tenant\Entity\Evaluation;
use App\Tenant\Entity\Inscription;
use App\Tenant\Entity\Note;
use App\Tenant\Entity\StatutInscription;
use App\Tenant\Entity\StatutNote;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\String\Slugger\AsciiSlugger;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Import des notes d'UNE évaluation : l'élève est identifié par son matricule (de préférence) ou par nom + prénoms dans la classe
 * de l'évaluation. Cellule « note » : un nombre (virgule ou point), ABS (absent), DISP (dispensé), NE (non évalué), ou vide (ignorée).
 * Tout ou rien, comme la saisie en lot ; une note existante pour le même élève est remplacée.
 */
final class ImportNotes
{
    private const ALIAS = [
        'matricule' => ['matricule', 'numero_matricule', 'n_matricule'],
        'nom' => ['nom', 'nom_de_famille', 'nom_eleve'],
        'prenoms' => ['prenoms', 'prenom', 'prenom_s'],
        'note' => ['note', 'notes', 'valeur', 'resultat'],
    ];

    private const STATUTS = [
        'abs' => StatutNote::Absent, 'absent' => StatutNote::Absent, 'absente' => StatutNote::Absent, 'absent_e' => StatutNote::Absent,
        'disp' => StatutNote::Dispense, 'dispense' => StatutNote::Dispense, 'dispensee' => StatutNote::Dispense, 'dispense_e' => StatutNote::Dispense,
        'ne' => StatutNote::NonEvalue, 'nn' => StatutNote::NonEvalue, 'non_evalue' => StatutNote::NonEvalue, 'non_note' => StatutNote::NonEvalue,
    ];

    public function __construct(
        #[Autowire(service: 'doctrine.orm.tenant_entity_manager')]
        private readonly EntityManagerInterface $em,
        private readonly ValidatorInterface $validator,
    ) {
    }

    /** Fichier CSV à remplir : un élève par ligne (élèves en cours de la classe), colonne « note » vide. */
    public function modele(Evaluation $evaluation): string
    {
        $flux = fopen('php://memory', 'r+');
        fwrite($flux, "\xEF\xBB\xBF");
        fputcsv($flux, ['matricule', 'nom', 'prenoms', 'note'], ';', '"', '');
        foreach ($this->inscriptionsDeLaClasse($evaluation) as $inscription) {
            if (StatutInscription::EnCours !== $inscription->getStatut()) {
                continue;
            }
            $eleve = $inscription->getEleve();
            fputcsv($flux, [$this->proteger($eleve->getMatricule() ?? ''), $this->proteger($eleve->getNom()), $this->proteger($eleve->getPrenoms()), ''], ';', '"', '');
        }
        rewind($flux);
        $contenu = (string) stream_get_contents($flux);
        fclose($flux);

        return $contenu;
    }

    /**
     * @param array{entetes: list<string>, lignes: list<array{numero: int, valeurs: list<string>}>} $tableau
     *
     * @return array<string, mixed>
     */
    public function executer(array $tableau, Evaluation $evaluation, bool $confirmer): array
    {
        [$index, $ignorees] = $this->indexColonnes($tableau['entetes']);
        if (!isset($index['note'])) {
            throw new TableurException('Colonne manquante : note. Colonnes attendues : matricule (ou nom et prenoms), note.');
        }
        if (!isset($index['matricule']) && !(isset($index['nom']) && isset($index['prenoms']))) {
            throw new TableurException('Il faut une colonne « matricule », ou les colonnes « nom » et « prenoms », pour identifier les élèves.');
        }

        $parMatricule = [];
        $parNom = [];
        foreach ($this->inscriptionsDeLaClasse($evaluation) as $inscription) {
            $eleve = $inscription->getEleve();
            if (null !== $eleve->getMatricule()) {
                $parMatricule[mb_strtolower($eleve->getMatricule())] = $inscription;
            }
            $parNom[$this->cle($eleve->getNom()).'|'.$this->cle($eleve->getPrenoms())][] = $inscription;
        }

        $repository = $this->em->getRepository(Note::class);
        $erreurs = [];
        $notes = [];
        $apercu = [];
        $vus = [];
        $resume = ['creees' => 0, 'remplacees' => 0, 'absents' => 0, 'dispenses' => 0, 'nonEvalues' => 0, 'sansNote' => 0];

        foreach ($tableau['lignes'] as $ligne) {
            $numero = $ligne['numero'];
            $d = [];
            foreach ($index as $colonne => $position) {
                $d[$colonne] = trim($ligne['valeurs'][$position] ?? '');
            }
            $messages = [];

            $inscription = null;
            $matricule = $d['matricule'] ?? '';
            if ('' !== $matricule) {
                $inscription = $parMatricule[mb_strtolower($matricule)] ?? null;
                if (null === $inscription) {
                    $messages[] = sprintf('matricule : « %s » ne correspond à aucun élève de cette classe.', $matricule);
                }
            } else {
                $candidats = $parNom[$this->cle($d['nom'] ?? '').'|'.$this->cle($d['prenoms'] ?? '')] ?? [];
                if (1 === \count($candidats)) {
                    $inscription = $candidats[0];
                } elseif ([] === $candidats) {
                    $messages[] = 'élève introuvable dans cette classe (vérifiez nom et prénoms, ou utilisez le matricule).';
                } else {
                    $messages[] = 'plusieurs élèves portent ce nom et ces prénoms : utilisez le matricule.';
                }
            }

            $brut = $d['note'];
            if ('' === $brut) {
                // Cellule vide : élève pas encore noté, ignoré (même si l'élève est inconnu, rien n'est à saisir).
                ++$resume['sansNote'];
                if (\count($apercu) < 20) {
                    $apercu[] = ['ligne' => $numero, 'eleve' => $this->nomAffiche($inscription, $d), 'statut' => null, 'valeur' => null, 'action' => 'ignoree'];
                }
                continue;
            }

            $statut = StatutNote::Saisie;
            $valeur = null;
            $cle = $this->cle($brut);
            if (isset(self::STATUTS[$cle])) {
                $statut = self::STATUTS[$cle];
            } else {
                $nombre = str_replace(',', '.', str_replace(' ', '', $brut));
                if (is_numeric($nombre)) {
                    $valeur = (float) $nombre;
                } else {
                    $messages[] = sprintf('note : « %s » non reconnue (nombre, ABS, DISP ou NE).', $brut);
                }
            }

            if (null !== $inscription && [] === $messages) {
                if (isset($vus[$inscription->getId()])) {
                    $messages[] = sprintf('cet élève apparaît déjà à la ligne %d.', $vus[$inscription->getId()]);
                }
                $vus[$inscription->getId()] ??= $numero;
            }

            $action = null;
            if (null !== $inscription && [] === $messages) {
                $existante = $repository->findOneBy(['evaluation' => $evaluation, 'inscription' => $inscription]);
                $action = null === $existante ? 'creer' : 'remplacer';
                $note = $existante ?? new Note();
                $note->setEvaluation($evaluation);
                $note->setInscription($inscription);
                $note->setStatut($statut);
                $note->setValeur($valeur);
                foreach ($this->validator->validate($note) as $violation) {
                    $messages[] = $violation->getPropertyPath().' : '.$violation->getMessage();
                }
                if ([] === $messages) {
                    $notes[] = $note;
                    'creer' === $action ? ++$resume['creees'] : ++$resume['remplacees'];
                    match ($statut) {
                        StatutNote::Absent => ++$resume['absents'],
                        StatutNote::Dispense => ++$resume['dispenses'],
                        StatutNote::NonEvalue => ++$resume['nonEvalues'],
                        default => null,
                    };
                }
            }

            if ([] !== $messages) {
                $erreurs[] = ['ligne' => $numero, 'messages' => $messages];
            }
            if (\count($apercu) < 20) {
                $apercu[] = ['ligne' => $numero, 'eleve' => $this->nomAffiche($inscription, $d), 'statut' => $statut->value, 'valeur' => $valeur, 'action' => [] === $messages ? $action : 'erreur'];
            }
        }

        $rapport = [
            'evaluation' => $evaluation->getId(),
            'confirme' => $confirmer,
            'importe' => false,
            'lignes' => \count($tableau['lignes']),
            'valides' => \count($notes),
            'colonnesIgnorees' => $ignorees,
            'erreurs' => $erreurs,
            'resume' => $resume,
            'apercu' => $apercu,
        ];
        if (!$confirmer || [] !== $erreurs) {
            return $rapport;
        }

        foreach ($notes as $note) {
            $this->em->persist($note);
        }
        $this->em->flush();
        $rapport['importe'] = true;

        return $rapport;
    }

    /** @return list<Inscription> */
    private function inscriptionsDeLaClasse(Evaluation $evaluation): array
    {
        /** @var list<Inscription> $liste */
        $liste = $this->em->createQuery(
            'SELECT i, e FROM '.Inscription::class.' i JOIN i.eleve e WHERE i.classe = :classe ORDER BY e.nom ASC, e.prenoms ASC, i.id ASC'
        )->setParameter('classe', $evaluation->getClasseMatiere()->getClasse())->getResult();

        return $liste;
    }

    /** @param array<string, string> $d */
    private function nomAffiche(?Inscription $inscription, array $d): string
    {
        if (null !== $inscription) {
            return $inscription->getEleve()->getNom().' '.$inscription->getEleve()->getPrenoms();
        }

        return trim(($d['nom'] ?? '').' '.($d['prenoms'] ?? '')) ?: ($d['matricule'] ?? '');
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

    private function cle(string $texte): string
    {
        return (new AsciiSlugger())->slug(trim($texte), '_')->lower()->toString();
    }

    /** Évite qu'Excel interprète une cellule comme une formule. */
    private function proteger(string $texte): string
    {
        return '' !== $texte && str_contains('=+-@', $texte[0]) ? "'".$texte : $texte;
    }
}
