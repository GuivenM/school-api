<?php

declare(strict_types=1);

namespace App\Controller;

use App\ApiPlatform\Acces;
use App\Tenant\Entity\Evaluation;
use App\Tenant\Import\ImportNotes;
use App\Tenant\Import\TableurException;
use App\Tenant\Import\TableurLecteur;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Import des notes d'une évaluation depuis un CSV ou un Excel. Mêmes droits que la saisie : le secrétariat, ou l'enseignant
 * de la matière de l'évaluation. Aperçu par défaut ; écriture seulement avec confirmer=1.
 */
final class ImportNotesController
{
    public function __construct(
        private readonly TableurLecteur $lecteur,
        private readonly ImportNotes $import,
        private readonly AuthorizationCheckerInterface $authorization,
    ) {
    }

    /** POST multipart : fichier (csv/xlsx), confirmer (1 pour écrire). Aperçu 200 ; import 201 ; erreur en confirmation 422. */
    #[Route('/api/evaluations/{id}/notes/import', name: 'api_evaluation_notes_import', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function importer(Evaluation $evaluation, Request $request): JsonResponse
    {
        $this->verifierDroits($evaluation);

        $fichier = $request->files->get('fichier');
        if (!$fichier instanceof UploadedFile) {
            return new JsonResponse(['error' => 'Envoyez le fichier dans le champ « fichier » (multipart/form-data).'], 400);
        }
        $confirmer = \in_array(strtolower((string) $request->request->get('confirmer', '0')), ['1', 'true', 'oui'], true);

        try {
            $rapport = $this->import->executer($this->lecteur->lire($fichier), $evaluation, $confirmer);
        } catch (TableurException $e) {
            return new JsonResponse(['error' => $e->getMessage()], $e->statut());
        }

        return new JsonResponse($rapport, $confirmer ? ($rapport['importe'] ? 201 : 422) : 200);
    }

    /** Fichier à remplir : la liste des élèves en cours de la classe, avec une colonne « note » vide. */
    #[Route('/api/evaluations/{id}/notes/modele.csv', name: 'api_evaluation_notes_modele', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function modele(Evaluation $evaluation): Response
    {
        $this->verifierDroits($evaluation);

        return new Response($this->import->modele($evaluation), 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, sprintf('notes-evaluation-%d.csv', $evaluation->getId())),
        ]);
    }

    private function verifierDroits(Evaluation $evaluation): void
    {
        if (!$this->authorization->isGranted(new Expression(Acces::SAISIE_PREALABLE))
            || !$this->authorization->isGranted(new Expression(Acces::SAISIE_EVALUATION), $evaluation)) {
            throw new AccessDeniedException();
        }
    }
}
