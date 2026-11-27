<?php

declare(strict_types=1);

namespace App\Controller;

use App\ApiPlatform\Acces;
use App\Tenant\Archive\ArchiveBulletins;
use App\Tenant\Entity\BulletinArchive;
use App\Tenant\Entity\Eleve;
use App\Tenant\Entity\Utilisateur;
use App\Tenant\Import\TableurException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Bulletins PDF archivés (anciens systèmes) : dépôt et consultation par le secrétariat ; suppression par le directeur. */
final class BulletinArchiveController
{
    public function __construct(
        private readonly ArchiveBulletins $archives,
        #[Autowire(service: 'doctrine.orm.tenant_entity_manager')]
        private readonly EntityManagerInterface $tenantEntityManager,
    ) {
    }

    /**
     * POST multipart.
     *  - Lot : « fichiers[] » (20 PDF de 10 Mo au plus), chaque fichier nommé matricule_année_période.pdf (2026-0001_2024-2025_T1.pdf ;
     *    périodes T1 T2 T3 S1 S2 annuel).
     *  - Un seul fichier : « fichier » + « eleve » (identifiant ou matricule) + « annee » (2024-2025) + « periode » + « classe » (facultatif).
     * « confirmer=1 » pour archiver ; sinon aperçu. Aperçu 200 ; archivé 201 ; erreur en confirmation 422 (rien n'est archivé).
     */
    #[Route('/api/bulletins-archives', name: 'api_bulletins_archives_deposer', methods: ['POST'])]
    #[IsGranted(new Expression(Acces::ECRITURE))]
    public function deposer(Request $request, #[CurrentUser] Utilisateur $utilisateur): JsonResponse
    {
        $envoyes = $request->files->get('fichiers', []);
        $envoyes = \is_array($envoyes) ? $envoyes : [$envoyes];
        if (($seul = $request->files->get('fichier')) instanceof UploadedFile) {
            $envoyes[] = $seul;
        }
        $fichiers = array_values(array_filter($envoyes, static fn (mixed $f): bool => $f instanceof UploadedFile));

        $eleve = null;
        $reference = trim((string) $request->request->get('eleve', ''));
        if ('' !== $reference) {
            $eleve = ctype_digit($reference)
                ? $this->tenantEntityManager->find(Eleve::class, (int) $reference)
                : $this->tenantEntityManager->getRepository(Eleve::class)->findOneBy(['matricule' => $reference]);
            if (null === $eleve) {
                return new JsonResponse(['error' => 'Élève introuvable (identifiant ou matricule).'], 422);
            }
        }
        $classe = trim((string) $request->request->get('classe', ''));
        $confirmer = \in_array(strtolower((string) $request->request->get('confirmer', '0')), ['1', 'true', 'oui'], true);

        try {
            $rapport = $this->archives->traiter(
                $fichiers,
                $eleve,
                '' === trim((string) $request->request->get('annee', '')) ? null : trim((string) $request->request->get('annee')),
                '' === trim((string) $request->request->get('periode', '')) ? null : trim((string) $request->request->get('periode')),
                '' === $classe ? null : mb_substr($classe, 0, 100),
                $confirmer,
                $utilisateur->getUserIdentifier(),
            );
        } catch (TableurException $e) {
            return new JsonResponse(['error' => $e->getMessage()], $e->statut());
        }

        return new JsonResponse($rapport, $confirmer ? ($rapport['importe'] ? 201 : 422) : 200);
    }

    #[Route('/api/eleves/{id}/bulletins-archives', name: 'api_eleve_bulletins_archives', methods: ['GET'], requirements: ['id' => '\d+'])]
    #[IsGranted(new Expression(Acces::ECRITURE))]
    public function liste(Eleve $eleve): JsonResponse
    {
        return new JsonResponse($this->archives->liste($eleve));
    }

    #[Route('/api/bulletins-archives/{id}/fichier', name: 'api_bulletins_archives_fichier', methods: ['GET'], requirements: ['id' => '\d+'])]
    #[IsGranted(new Expression(Acces::ECRITURE))]
    public function fichier(BulletinArchive $archive): Response
    {
        return $this->archives->reponse($archive);
    }

    /** Directeur seul : supprime le bulletin archivé et son fichier (pour le remplacer par une version corrigée, par exemple). */
    #[Route('/api/bulletins-archives/{id}', name: 'api_bulletins_archives_supprimer', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    #[IsGranted(new Expression(Acces::ADMINISTRATION))]
    public function supprimer(BulletinArchive $archive): Response
    {
        $this->archives->supprimer($archive);

        return new Response(null, 204);
    }
}
