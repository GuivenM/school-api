<?php

declare(strict_types=1);

namespace App\Controller;

use App\Tenant\Entity\JetonMotDePasse;
use App\Tenant\Entity\Parametre;
use App\Tenant\Entity\Utilisateur;
use App\Tenant\JetonMotDePasseService;
use App\Tenant\MailMotDePasse;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

/** Page publique : l'utilisateur n'a pas encore de jeton de connexion, l'école vient de l'en-tête X-Tenant. */
final class MotDePasseController
{
    /** POST {"token": "...", "password": "..."} avec l'en-tête X-Tenant */
    #[Route('/api/mot-de-passe/definir', name: 'api_mot_de_passe_definir', methods: ['POST'])]
    public function definir(Request $request, JetonMotDePasseService $jetons): Response
    {
        $data = json_decode($request->getContent(), true);
        $token = \is_array($data) ? ($data['token'] ?? null) : null;
        $password = \is_array($data) ? ($data['password'] ?? null) : null;

        if (!\is_string($token) || !\is_string($password) || '' === $token) {
            return new JsonResponse(['error' => 'Jeton et mot de passe requis.'], 400);
        }
        if (mb_strlen($password) < 10 || mb_strlen($password) > 4096) {
            return new JsonResponse(['error' => 'Le mot de passe doit contenir au moins 10 caractères.'], 422);
        }
        if (!$jetons->definirMotDePasse($token, $password)) {
            return new JsonResponse(['error' => 'Lien invalide ou expiré.'], 400);
        }

        return new Response(null, 204);
    }

    /**
     * POST {"email": "..."} avec l'en-tête X-Tenant. Réponse identique que le compte existe ou non (pas d'énumération des comptes).
     * Limité par IP (429 au-delà).
     */
    #[Route('/api/mot-de-passe/demande', name: 'api_mot_de_passe_demande', methods: ['POST'])]
    public function demande(
        Request $request,
        JetonMotDePasseService $jetons,
        MailMotDePasse $mail,
        #[Autowire(service: 'doctrine.orm.tenant_entity_manager')]
        EntityManagerInterface $tenantEntityManager,
        #[Autowire(service: 'limiter.mot_de_passe_demande')]
        RateLimiterFactory $limiter,
        #[Autowire('%env(APP_FRONTEND_URL)%')]
        string $frontendUrl,
    ): Response {
        $limite = $limiter->create($request->getClientIp() ?? 'inconnue')->consume();
        if (!$limite->isAccepted()) {
            $attente = max(1, $limite->getRetryAfter()->getTimestamp() - time());

            return new JsonResponse(['error' => 'Trop de demandes, réessayez plus tard.'], 429, ['Retry-After' => (string) $attente]);
        }

        $data = json_decode($request->getContent(), true);
        $email = \is_array($data) ? mb_strtolower(trim((string) ($data['email'] ?? ''))) : '';
        if (false === filter_var($email, \FILTER_VALIDATE_EMAIL)) {
            return new JsonResponse(['error' => 'Email invalide.'], 422);
        }

        $utilisateur = $tenantEntityManager->getRepository(Utilisateur::class)->findOneBy(['email' => $email]);
        if (null !== $utilisateur && $utilisateur->isActif()) {
            $slug = (string) $request->headers->get('X-Tenant');
            $token = $jetons->emettre($utilisateur, JetonMotDePasse::REINITIALISATION, '+1 hour');
            $mail->reinitialisation(
                $email,
                $tenantEntityManager->find(Parametre::class, 'nom_ecole')?->getValeur() ?: $slug,
                sprintf('%s/definir-mot-de-passe?ecole=%s&token=%s', rtrim($frontendUrl, '/'), $slug, $token),
            );
        }

        return new JsonResponse(['message' => 'Si ce compte existe, un email vient d\'être envoyé.'], 202);
    }
}
