<?php

declare(strict_types=1);

namespace App\Controller;

use App\ApiPlatform\Acces;
use App\Tenant\AccesClasses;
use App\Tenant\Entity\Classe;
use App\Tenant\Entity\Periode;
use App\Tenant\Fiches\FichesClasse;
use App\Tenant\Fiches\FichesExport;
use App\Tenant\Fiches\FichesPdf;
use App\Tenant\Import\TableurException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\String\Slugger\AsciiSlugger;

/**
 * Fiches de classe : retrait des bulletins (émargement) et vérification des moyennes, en PDF, CSV et Excel.
 * Mêmes droits que la lecture des notes : secrétariat et directeur partout, enseignant sur ses classes.
 * ?periode=<id> pour un trimestre ; sans « periode », la fiche annuelle (une colonne par trimestre).
 */
#[IsGranted(new Expression(Acces::NOTES_LECTURE))]
final class FichesClasseController
{
    public function __construct(
        private readonly FichesClasse $fiches,
        private readonly FichesPdf $pdf,
        private readonly FichesExport $export,
        private readonly AccesClasses $acces,
        #[Autowire(service: 'doctrine.orm.tenant_entity_manager')]
        private readonly EntityManagerInterface $tenantEntityManager,
    ) {
    }

    /** ?periode=<id>&ordre=alphabetique|rang */
    #[Route('/api/classes/{id}/fiche-retrait.pdf', name: 'api_classe_fiche_retrait', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function retrait(Classe $classe, Request $request): Response
    {
        return $this->repondre($classe, $request, 'retrait', fn (array $fiche): Response => $this->fichier($this->pdf->retrait($fiche), 'application/pdf', 'pdf', 'fiche-retrait', $fiche, true));
    }

    /** ?periode=<id> */
    #[Route('/api/classes/{id}/fiche-verification.pdf', name: 'api_classe_fiche_verification', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function verification(Classe $classe, Request $request): Response
    {
        return $this->repondre($classe, $request, 'verification', fn (array $fiche): Response => $this->fichier($this->pdf->verification($fiche), 'application/pdf', 'pdf', 'fiche-verification', $fiche, true));
    }

    #[Route('/api/classes/{id}/fiche-verification.csv', name: 'api_classe_fiche_verification_csv', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function verificationCsv(Classe $classe, Request $request): Response
    {
        return $this->repondre($classe, $request, 'verification', fn (array $fiche): Response => $this->fichier($this->export->csv($fiche), 'text/csv; charset=utf-8', 'csv', 'fiche-verification', $fiche, false));
    }

    /** Un onglet de synthèse, et pour un trimestre un onglet par matière avec le détail des évaluations. */
    #[Route('/api/classes/{id}/fiche-verification.xlsx', name: 'api_classe_fiche_verification_xlsx', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function verificationXlsx(Classe $classe, Request $request): Response
    {
        return $this->repondre($classe, $request, 'verification', function (array $fiche) use ($classe, $request): Response {
            $periode = $this->periode($classe, $request);
            $contenu = $this->export->xlsx($fiche, $periode instanceof Periode ? $this->fiches->detailsMatieres($classe, $periode) : null);

            return $this->fichier($contenu, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'xlsx', 'fiche-verification', $fiche, false);
        });
    }

    /** @param callable(array<string, mixed>): Response $rendu */
    private function repondre(Classe $classe, Request $request, string $fiche, callable $rendu): Response
    {
        if (!$this->acces->peutLire($classe)) {
            return new JsonResponse(['error' => 'Accès refusé : cette classe n\'est pas la vôtre.'], 403);
        }
        $periode = $this->periode($classe, $request);
        if ($periode instanceof JsonResponse) {
            return $periode;
        }
        $ordre = (string) $request->query->get('ordre', 'alphabetique');
        if (!\in_array($ordre, ['alphabetique', 'rang'], true)) {
            return new JsonResponse(['error' => 'ordre : « alphabetique » ou « rang ».'], 422);
        }

        try {
            return $rendu($this->fiches->donnees($classe, $periode, $ordre));
        } catch (TableurException $e) {
            return new JsonResponse(['error' => $e->getMessage()], $e->statut());
        }
    }

    /** @return Periode|JsonResponse|null null = fiche annuelle */
    private function periode(Classe $classe, Request $request): Periode|JsonResponse|null
    {
        if (!$request->query->has('periode')) {
            return null;
        }
        $periode = $this->tenantEntityManager->find(Periode::class, $request->query->getInt('periode'));
        if (null === $periode || $periode->getAnnee()?->getId() !== $classe->getAnnee()?->getId()) {
            return new JsonResponse(['error' => 'Période inconnue ou d\'une autre année scolaire que la classe.'], 400);
        }

        return $periode;
    }

    /** @param array<string, mixed> $fiche */
    private function fichier(string $contenu, string $type, string $extension, string $prefixe, array $fiche, bool $enLigne): Response
    {
        $nom = (new AsciiSlugger())->slug(sprintf('%s-%s-%s', $prefixe, $fiche['classe'], $fiche['periode']))->lower()->toString().'.'.$extension;

        return new Response($contenu, 200, [
            'Content-Type' => $type,
            'Content-Disposition' => HeaderUtils::makeDisposition($enLigne ? HeaderUtils::DISPOSITION_INLINE : HeaderUtils::DISPOSITION_ATTACHMENT, $nom),
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
