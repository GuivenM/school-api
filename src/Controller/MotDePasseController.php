<?php

declare(strict_types=1);

namespace App\Controller;

use App\Tenant\JetonMotDePasseService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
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
}
