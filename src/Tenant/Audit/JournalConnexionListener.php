<?php

declare(strict_types=1);

namespace App\Tenant\Audit;

use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/** Connexions réussies et échouées des comptes d'une école (route /api/login). Les mots de passe ne sont jamais lus ni enregistrés. */
final class JournalConnexionListener
{
    private const PAREFEU = 'api_login';

    public function __construct(
        private readonly JournalEcriture $journal,
        #[Autowire(service: 'doctrine.orm.tenant_entity_manager')]
        private readonly EntityManagerInterface $tenantEntityManager,
    ) {
    }

    #[AsEventListener(event: LoginSuccessEvent::class)]
    public function succes(LoginSuccessEvent $event): void
    {
        if (self::PAREFEU !== $event->getFirewallName()) {
            return;
        }

        $this->journal->enregistrer($this->tenantEntityManager->getConnection(), 'connexion', null, null, [], $event->getUser());
    }

    #[AsEventListener(event: LoginFailureEvent::class)]
    public function echec(LoginFailureEvent $event): void
    {
        if (self::PAREFEU !== $event->getFirewallName()) {
            return;
        }

        $corps = json_decode($event->getRequest()->getContent(), true);
        $email = \is_array($corps) && \is_string($corps['email'] ?? null) ? mb_substr(trim($corps['email']), 0, 180) : null;

        $this->journal->enregistrer(
            $this->tenantEntityManager->getConnection(),
            'echec_connexion',
            null,
            null,
            ['motif' => (new \ReflectionClass($event->getException()))->getShortName()],
            null,
            $email,
        );
    }
}
