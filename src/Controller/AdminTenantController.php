<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Tenant;
use App\Entity\TenantStatus;
use App\Tenancy\TenantProvisioner;
use App\Tenancy\TenantSwitcher;
use App\Tenant\Entity\JetonMotDePasse;
use App\Tenant\Entity\RoleUtilisateur;
use App\Tenant\Entity\Utilisateur;
use App\Tenant\JetonMotDePasseService;
use App\Tenant\MailMotDePasse;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;

final class AdminTenantController
{
    #[Route('/admin/tenants', name: 'admin_tenants', methods: ['GET'])]
    public function list(EntityManagerInterface $entityManager): JsonResponse
    {
        $tenants = [];
        foreach ($entityManager->getRepository(Tenant::class)->findBy([], ['slug' => 'ASC']) as $tenant) {
            $tenants[] = [
                'slug' => $tenant->getSlug(),
                'name' => $tenant->getName(),
                'status' => $tenant->getStatus()->value,
                'createdAt' => $tenant->getCreatedAt()->format(\DATE_ATOM),
            ];
        }

        return new JsonResponse($tenants);
    }

    /** POST {"slug": "ecole_demo", "name": "École Démo"} : crée l'école (base, utilisateur MySQL, migrations, paramètres). */
    #[Route('/admin/tenants', name: 'admin_tenant_creer', methods: ['POST'])]
    public function creer(Request $request, EntityManagerInterface $entityManager, TenantProvisioner $provisioner, LoggerInterface $logger): JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        $slug = \is_array($data) ? ($data['slug'] ?? null) : null;
        $name = \is_array($data) ? trim((string) ($data['name'] ?? '')) : '';

        if (!\is_string($slug) || 1 !== preg_match('/^[a-z][a-z0-9_]{2,27}$/', $slug)) {
            return new JsonResponse(['error' => 'Slug invalide : 3 à 28 caractères, minuscules, chiffres et "_", en commençant par une lettre.'], 422);
        }
        if ('' === $name || mb_strlen($name) > 150) {
            return new JsonResponse(['error' => 'Nom de l\'école requis (150 caractères maximum).'], 422);
        }
        if (null !== $entityManager->getRepository(Tenant::class)->findOneBy(['slug' => $slug])) {
            return new JsonResponse(['error' => 'Cette école existe déjà.'], 409);
        }

        try {
            $tenant = $provisioner->create($slug, $name);
        } catch (\Throwable $e) {
            $logger->error('Création d\'école échouée', ['tenant' => $slug, 'exception' => $e]);

            return new JsonResponse(['error' => 'La création de l\'école a échoué (voir les journaux du serveur).'], 503);
        }

        return new JsonResponse($this->vue($tenant), 201);
    }

    /**
     * POST {"email": "...", "nom": "...", "prenoms": "..."} : crée le compte directeur de l'école (sans mot de passe utilisable)
     * et envoie par email (et renvoie dans la réponse) le lien d'invitation à usage unique, valable 7 jours. Rappeler la route émet un nouveau lien tant que
     * le directeur n'a pas défini son mot de passe ; ensuite elle répond 409 (le super-admin ne reprend jamais un compte actif).
     */
    #[Route('/admin/tenants/{slug}/invitation', name: 'admin_tenant_invitation', methods: ['POST'], requirements: ['slug' => '[a-z0-9_]+'])]
    public function inviter(
        string $slug,
        Request $request,
        EntityManagerInterface $entityManager,
        #[Autowire(service: 'doctrine.orm.tenant_entity_manager')]
        EntityManagerInterface $tenantEntityManager,
        TenantSwitcher $switcher,
        JetonMotDePasseService $jetons,
        MailMotDePasse $mail,
        UserPasswordHasherInterface $hasher,
        #[Autowire('%env(APP_FRONTEND_URL)%')]
        string $frontendUrl,
    ): JsonResponse {
        $tenant = $entityManager->getRepository(Tenant::class)->findOneBy(['slug' => $slug]);
        if (null === $tenant) {
            return new JsonResponse(['error' => 'École inconnue.'], 404);
        }
        if (TenantStatus::Active !== $tenant->getStatus()) {
            return new JsonResponse(['error' => 'L\'école n\'est pas active.'], 409);
        }

        $data = json_decode($request->getContent(), true);
        $email = \is_array($data) ? mb_strtolower(trim((string) ($data['email'] ?? ''))) : '';
        if (false === filter_var($email, \FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 180) {
            return new JsonResponse(['error' => 'Email invalide.'], 422);
        }
        $nom = \is_array($data) && \is_string($data['nom'] ?? null) ? mb_substr(trim($data['nom']), 0, 100) : null;
        $prenoms = \is_array($data) && \is_string($data['prenoms'] ?? null) ? mb_substr(trim($data['prenoms']), 0, 150) : null;

        try {
            $switcher->switchTo($tenant);

            $utilisateur = $tenantEntityManager->getRepository(Utilisateur::class)->findOneBy(['email' => $email]);
            if (null === $utilisateur) {
                $utilisateur = new Utilisateur($email, RoleUtilisateur::Directeur);
                $utilisateur->setIdentite('' === $nom ? null : $nom, '' === $prenoms ? null : $prenoms);
                $utilisateur->setPassword($hasher->hashPassword($utilisateur, bin2hex(random_bytes(32))));
                $tenantEntityManager->persist($utilisateur);
                $tenantEntityManager->flush();
            } elseif (RoleUtilisateur::Directeur !== $utilisateur->getRole() || !$jetons->aEteInvite($utilisateur) || $jetons->aDejaServi($utilisateur)) {
                return new JsonResponse(['error' => 'Ce compte existe déjà : une invitation ne peut plus être émise.'], 409);
            }

            $token = $jetons->emettre($utilisateur, JetonMotDePasse::INVITATION);
        } finally {
            $switcher->clear();
        }

        $lien = sprintf('%s/definir-mot-de-passe?ecole=%s&token=%s', rtrim($frontendUrl, '/'), $tenant->getSlug(), $token);

        return new JsonResponse([
            'tenant' => $tenant->getSlug(),
            'email' => $email,
            'lien' => $lien,
            'emailEnvoye' => $mail->invitation($email, '' === $nom ? null : $nom, $tenant->getName(), $lien),
            'expireDans' => '7 jours',
        ], 201);
    }

    /** Coupe l'accès de l'école (connexion et jetons en cours). Les données sont conservées. */
    #[Route('/admin/tenants/{slug}/suspendre', name: 'admin_tenant_suspendre', methods: ['POST'], requirements: ['slug' => '[a-z0-9_]+'])]
    public function suspendre(string $slug, EntityManagerInterface $entityManager): JsonResponse
    {
        $tenant = $entityManager->getRepository(Tenant::class)->findOneBy(['slug' => $slug]);
        if (null === $tenant) {
            return new JsonResponse(['error' => 'École inconnue.'], 404);
        }
        if (TenantStatus::Provisioning === $tenant->getStatus()) {
            return new JsonResponse(['error' => 'L\'école est en cours de création.'], 409);
        }

        $tenant->suspend();
        $entityManager->flush();

        return new JsonResponse($this->vue($tenant));
    }

    #[Route('/admin/tenants/{slug}/reactiver', name: 'admin_tenant_reactiver', methods: ['POST'], requirements: ['slug' => '[a-z0-9_]+'])]
    public function reactiver(string $slug, EntityManagerInterface $entityManager): JsonResponse
    {
        $tenant = $entityManager->getRepository(Tenant::class)->findOneBy(['slug' => $slug]);
        if (null === $tenant) {
            return new JsonResponse(['error' => 'École inconnue.'], 404);
        }
        if (TenantStatus::Suspended !== $tenant->getStatus()) {
            return new JsonResponse(['error' => 'Seule une école suspendue peut être réactivée.'], 409);
        }

        $tenant->activate();
        $entityManager->flush();

        return new JsonResponse($this->vue($tenant));
    }

    /** @return array{slug: string, name: string, status: string, createdAt: string} */
    private function vue(Tenant $tenant): array
    {
        return [
            'slug' => $tenant->getSlug(),
            'name' => $tenant->getName(),
            'status' => $tenant->getStatus()->value,
            'createdAt' => $tenant->getCreatedAt()->format(\DATE_ATOM),
        ];
    }
}
