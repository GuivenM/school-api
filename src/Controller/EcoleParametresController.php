<?php

declare(strict_types=1);

namespace App\Controller;

use App\ApiPlatform\Acces;
use App\Tenant\Bulletin\FormatBulletin;
use App\Tenant\Bulletin\ModelesBulletin;
use App\Tenant\Calcul\BulletinPdf;
use App\Tenant\Ecole\ParametresEcole;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Identité de l'école et format des bulletins. Lecture : personnel ; modification, logo et aperçu : directeur.
 */
final class EcoleParametresController
{
    public function __construct(
        private readonly ParametresEcole $parametres,
        private readonly BulletinPdf $pdf,
    ) {
    }

    #[Route('/api/ecole/parametres', name: 'api_ecole_parametres', methods: ['GET'])]
    #[IsGranted(new Expression(Acces::PERSONNEL))]
    public function lire(): JsonResponse
    {
        return new JsonResponse($this->vue());
    }

    /**
     * PATCH {"identite": {"nom", "pays", "adresse", "telephone", "email", "slogan"}, "bulletin": {"modele": "classique", "options": {...}}}
     * Tout est facultatif. « options » remplace les surcharges précédentes ({} = réglages d'origine du modèle). Rien n'est
     * enregistré si une valeur est invalide (422 avec la liste des erreurs).
     */
    #[Route('/api/ecole/parametres', name: 'api_ecole_parametres_modifier', methods: ['PATCH'])]
    #[IsGranted(new Expression(Acces::ADMINISTRATION))]
    public function modifier(Request $request): JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        if (!\is_array($data)) {
            return new JsonResponse(['error' => 'Corps JSON attendu.'], 400);
        }

        $identite = $data['identite'] ?? null;
        $bulletin = $data['bulletin'] ?? null;
        $modele = \is_array($bulletin) ? ($bulletin['modele'] ?? null) : null;
        $options = \is_array($bulletin) ? ($bulletin['options'] ?? null) : null;
        if ((null !== $identite && !\is_array($identite)) || (null !== $bulletin && !\is_array($bulletin)) || (null !== $modele && !\is_string($modele)) || (null !== $options && !\is_array($options))) {
            return new JsonResponse(['error' => 'Structure invalide : identite et bulletin sont des objets, modele un texte, options un objet.'], 422);
        }

        // Validation complète avant la moindre écriture : on teste identité et bulletin sans enregistrer, puis on applique.
        $erreurs = [];
        if (null !== $options) {
            $erreurs = [...$erreurs, ...ModelesBulletin::valider($options)[1]];
        }
        if (null !== $modele && !ModelesBulletin::existe($modele)) {
            $erreurs[] = sprintf('modele : « %s » inconnu (%s).', $modele, implode(', ', array_keys(ModelesBulletin::modeles())));
        }
        if ([] !== $erreurs) {
            return new JsonResponse(['error' => 'Paramètres invalides.', 'erreurs' => $erreurs], 422);
        }

        if (null !== $identite) {
            $erreurs = $this->parametres->modifierIdentite($identite);
            if ([] !== $erreurs) {
                return new JsonResponse(['error' => 'Paramètres invalides.', 'erreurs' => $erreurs], 422);
            }
        }
        if (null !== $modele || null !== $options) {
            $erreurs = $this->parametres->modifierBulletin($modele, $options);
            if ([] !== $erreurs) {
                return new JsonResponse(['error' => 'Paramètres invalides.', 'erreurs' => $erreurs], 422);
            }
        }

        return new JsonResponse($this->vue());
    }

    /** POST multipart « logo » : PNG ou JPEG, 500 Ko et 2000 × 2000 pixels au plus (POST car PHP ne lit pas le multipart d'un PUT). */
    #[Route('/api/ecole/logo', name: 'api_ecole_logo_definir', methods: ['POST'])]
    #[IsGranted(new Expression(Acces::ADMINISTRATION))]
    public function definirLogo(Request $request): JsonResponse
    {
        $logo = $request->files->get('logo');
        if (!$logo instanceof UploadedFile) {
            return new JsonResponse(['error' => 'Envoyez l\'image dans le champ « logo » (multipart/form-data).'], 400);
        }
        $erreurs = $this->parametres->definirLogo($logo);
        if ([] !== $erreurs) {
            return new JsonResponse(['error' => $erreurs[0]], 422);
        }

        return new JsonResponse(['logo' => true]);
    }

    #[Route('/api/ecole/logo', name: 'api_ecole_logo_supprimer', methods: ['DELETE'])]
    #[IsGranted(new Expression(Acces::ADMINISTRATION))]
    public function supprimerLogo(): Response
    {
        $this->parametres->supprimerLogo();

        return new Response(null, 204);
    }

    #[Route('/api/ecole/logo', name: 'api_ecole_logo_lire', methods: ['GET'])]
    #[IsGranted(new Expression(Acces::PERSONNEL))]
    public function lireLogo(): Response
    {
        $logo = $this->parametres->logoContenu();
        if (null === $logo) {
            return new JsonResponse(['error' => 'Aucun logo.'], 404);
        }

        return new Response($logo['contenu'], 200, ['Content-Type' => $logo['type'], 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, max-age=300']);
    }

    /**
     * POST {"modele": "detaille", "options": {...}} : aperçu PDF d'un bulletin FICTIF, sans rien enregistrer.
     * Sans corps : le format actuel de l'école. Avec « modele » seul : les réglages d'origine de ce modèle.
     */
    #[Route('/api/ecole/bulletin/apercu', name: 'api_ecole_bulletin_apercu', methods: ['POST'])]
    #[IsGranted(new Expression(Acces::ADMINISTRATION))]
    public function apercu(Request $request): Response
    {
        $data = json_decode($request->getContent() ?: '{}', true);
        $data = \is_array($data) ? $data : [];
        $modele = $data['modele'] ?? null;
        $options = $data['options'] ?? null;
        if ((null !== $modele && !\is_string($modele)) || (null !== $options && !\is_array($options))) {
            return new JsonResponse(['error' => 'modele (texte) et options (objet) attendus.'], 422);
        }
        if (null !== $modele && !ModelesBulletin::existe($modele)) {
            return new JsonResponse(['error' => 'Modèle inconnu : '.implode(', ', array_keys(ModelesBulletin::modeles())).'.'], 422);
        }

        $surcharges = [];
        if (null !== $options) {
            [$surcharges, $erreurs] = ModelesBulletin::valider($options);
            if ([] !== $erreurs) {
                return new JsonResponse(['error' => 'Options invalides.', 'erreurs' => $erreurs], 422);
            }
        }

        $actuel = $this->parametres->formatBulletin();
        if (null === $modele && null === $options) {
            $format = $actuel;
        } else {
            $modele ??= $actuel->modele;
            $format = FormatBulletin::pour($modele, null === $options && $modele === $actuel->modele ? $this->parametres->surcharges() : $surcharges);
        }

        return new Response($this->pdf->apercu($format), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="apercu-bulletin.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** @return array<string, mixed> */
    private function vue(): array
    {
        $format = $this->parametres->formatBulletin();

        return [
            'identite' => $this->parametres->identite(),
            'bulletin' => [
                'modele' => $format->modele,
                'options' => $format->options,
                'surcharges' => $this->parametres->surcharges(),
                'modeles' => ModelesBulletin::modeles(),
            ],
        ];
    }
}
