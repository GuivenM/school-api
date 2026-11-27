<?php

declare(strict_types=1);

namespace App\Tenant\Archive;

use App\Tenant\Entity\BulletinArchive;
use App\Tenant\Entity\Eleve;
use App\Tenant\Import\TableurException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\String\Slugger\AsciiSlugger;

/**
 * Archivage de bulletins PDF d'anciens systèmes, un par élève, année et période.
 * Dépôt en lot : le NOM du fichier porte l'identification « matricule_année_période.pdf » (2026-0001_2024-2025_T1.pdf).
 * Dépôt d'un seul fichier : l'élève, l'année et la période sont donnés à part. Aperçu puis confirmation, tout ou rien.
 */
final class ArchiveBulletins
{
    public const MAX_FICHIERS = 20;
    public const MAX_OCTETS = 10_000_000;

    private const PERIODES = [
        't1' => '1er trimestre', '1er_trimestre' => '1er trimestre', 'trimestre_1' => '1er trimestre',
        't2' => '2e trimestre', '2e_trimestre' => '2e trimestre', 'trimestre_2' => '2e trimestre',
        't3' => '3e trimestre', '3e_trimestre' => '3e trimestre', 'trimestre_3' => '3e trimestre',
        's1' => '1er semestre', '1er_semestre' => '1er semestre', 'semestre_1' => '1er semestre',
        's2' => '2e semestre', '2e_semestre' => '2e semestre', 'semestre_2' => '2e semestre',
        'annuel' => 'Annuel', 'annuelle' => 'Annuel', 'an' => 'Annuel', 'annee' => 'Annuel',
    ];

    public function __construct(
        #[Autowire(service: 'doctrine.orm.tenant_entity_manager')]
        private readonly EntityManagerInterface $em,
        private readonly DocumentsStockage $stockage,
    ) {
    }

    /**
     * @param list<UploadedFile> $fichiers
     *
     * @return array<string, mixed>
     */
    public function traiter(array $fichiers, ?Eleve $eleve, ?string $annee, ?string $periode, ?string $classe, bool $confirmer, string $deposePar): array
    {
        if ([] === $fichiers) {
            throw new TableurException('Aucun fichier reçu (champ « fichiers » ou « fichier »).', 400);
        }
        if (\count($fichiers) > self::MAX_FICHIERS) {
            throw new TableurException(sprintf('Trop de fichiers (%d maximum par envoi).', self::MAX_FICHIERS), 413);
        }

        $unique = null !== $eleve;
        if ($unique && 1 !== \count($fichiers)) {
            throw new TableurException('Avec « eleve », envoyez un seul fichier ; pour un lot, nommez les fichiers matricule_année_période.pdf.');
        }

        $repoEleves = $this->em->getRepository(Eleve::class);
        $repoArchives = $this->em->getRepository(BulletinArchive::class);
        $resultats = [];
        $aArchiver = [];
        $vus = [];
        $erreurs = 0;

        foreach ($fichiers as $fichier) {
            $nom = mb_substr($fichier->getClientOriginalName(), 0, 150);
            $messages = [];
            $cible = $eleve;
            $anneeCible = $annee;
            $periodeCible = null !== $periode ? $this->periode($periode) : null;

            if (!$fichier->isValid()) {
                $messages[] = 'fichier non reçu correctement (taille maximale du serveur dépassée ?).';
            } elseif ($fichier->getSize() > self::MAX_OCTETS) {
                $messages[] = 'fichier trop volumineux (10 Mo maximum).';
            } elseif ('pdf' !== strtolower($fichier->getClientOriginalExtension()) || '%PDF-' !== file_get_contents($fichier->getPathname(), false, null, 0, 5)) {
                $messages[] = 'ce n\'est pas un PDF.';
            }

            if (!$unique) {
                $parties = explode('_', pathinfo($nom, \PATHINFO_FILENAME), 3);
                if (3 !== \count($parties)) {
                    $messages[] = 'nom de fichier attendu : matricule_année_période.pdf (par exemple 2026-0001_2024-2025_T1.pdf).';
                } else {
                    $cible = $repoEleves->findOneBy(['matricule' => $parties[0]]);
                    if (null === $cible) {
                        $messages[] = sprintf('matricule « %s » inconnu.', $parties[0]);
                    }
                    $anneeCible = $parties[1];
                    $periodeCible = $this->periode($parties[2]);
                }
            }

            if (null === $anneeCible || 1 !== preg_match('/^(\d{4})-(\d{4})$/', $anneeCible, $m) || (int) $m[2] !== (int) $m[1] + 1) {
                $messages[] = 'année attendue au format 2024-2025.';
            }
            if (null === $periodeCible) {
                $messages[] = 'période inconnue (T1, T2, T3, S1, S2 ou annuel).';
            }

            if ([] === $messages && null !== $cible) {
                $cle = $cible->getId().'|'.$anneeCible.'|'.$periodeCible;
                if (isset($vus[$cle])) {
                    $messages[] = 'même élève, même année et même période qu\'un autre fichier de cet envoi.';
                } elseif (null !== $repoArchives->findOneBy(['eleve' => $cible, 'annee' => $anneeCible, 'periode' => $periodeCible])) {
                    $messages[] = 'un bulletin est déjà archivé pour cet élève, cette année et cette période (supprimez-le d\'abord pour le remplacer).';
                }
                $vus[$cle] = true;
            }

            if ([] === $messages) {
                $aArchiver[] = [$fichier, $cible, $anneeCible, $periodeCible, $nom];
            } else {
                ++$erreurs;
            }
            $resultats[] = [
                'fichier' => $nom,
                'eleve' => null !== $cible ? $cible->getNom().' '.$cible->getPrenoms() : null,
                'annee' => $anneeCible,
                'periode' => $periodeCible,
                'action' => [] === $messages ? 'archiver' : 'erreur',
                'messages' => $messages,
            ];
        }

        $rapport = ['confirme' => $confirmer, 'importe' => false, 'fichiers' => \count($fichiers), 'valides' => \count($aArchiver), 'erreurs' => $erreurs, 'resultats' => $resultats];
        if (!$confirmer || $erreurs > 0) {
            return $rapport;
        }

        $stockees = [];
        try {
            $this->em->wrapInTransaction(function () use ($aArchiver, $classe, $deposePar, &$stockees): void {
                foreach ($aArchiver as [$fichier, $cible, $anneeCible, $periodeCible, $nom]) {
                    $cleStockage = $this->stockage->nouvelleCle('bulletins');
                    $this->stockage->ecrire($cleStockage, $fichier->getPathname());
                    $stockees[] = $cleStockage;
                    $this->em->persist(new BulletinArchive(
                        $cible,
                        $anneeCible,
                        $periodeCible,
                        $classe,
                        $cleStockage,
                        $nom,
                        (int) $fichier->getSize(),
                        hash_file('sha256', $fichier->getPathname()),
                        $deposePar,
                    ));
                }
                $this->em->flush();
            });
        } catch (\Throwable $e) {
            foreach ($stockees as $cleStockage) {
                $this->stockage->supprimer($cleStockage);
            }
            throw $e;
        }
        $rapport['importe'] = true;

        return $rapport;
    }

    /** @return list<array<string, mixed>> */
    public function liste(Eleve $eleve): array
    {
        /** @var list<BulletinArchive> $archives */
        $archives = $this->em->getRepository(BulletinArchive::class)->findBy(['eleve' => $eleve], ['annee' => 'DESC', 'periode' => 'ASC']);

        return array_map(static fn (BulletinArchive $a): array => [
            'id' => $a->getId(),
            'annee' => $a->getAnnee(),
            'periode' => $a->getPeriode(),
            'classe' => $a->getClasse(),
            'nomOriginal' => $a->getNomOriginal(),
            'taille' => $a->getTaille(),
            'deposeLe' => $a->getCreatedAt()->format(\DATE_ATOM),
        ], $archives);
    }

    public function reponse(BulletinArchive $archive): StreamedResponse
    {
        $flux = $this->stockage->lire($archive->getFichier());
        $nom = (new AsciiSlugger())->slug(sprintf('bulletin-%s-%s-%s', $archive->getEleve()->getNom(), $archive->getAnnee(), $archive->getPeriode()))->lower()->toString().'.pdf';

        $reponse = new StreamedResponse(static function () use ($flux): void {
            stream_copy_to_stream($flux, fopen('php://output', 'wb'));
            fclose($flux);
        }, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Length' => (string) $archive->getTaille(),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
        $reponse->headers->set('Content-Disposition', HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_INLINE, $nom));

        return $reponse;
    }

    /** Supprime la ligne puis le fichier (après validation en base : un échec de suppression de fichier laisse au pire un orphelin). */
    public function supprimer(BulletinArchive $archive): void
    {
        $cle = $archive->getFichier();
        $this->em->remove($archive);
        $this->em->flush();
        $this->stockage->supprimer($cle);
    }

    private function periode(string $texte): ?string
    {
        return self::PERIODES[(new AsciiSlugger())->slug(trim($texte), '_')->lower()->toString()] ?? null;
    }
}
