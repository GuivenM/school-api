<?php

declare(strict_types=1);

namespace App\Tenant\Audit;

use App\Tenant\Entity\JetonMotDePasse;
use App\Tenant\Entity\JournalAudit;
use App\Tenant\Entity\ResultatMatiere;
use App\Tenant\Entity\ResultatPeriode;
use App\Tenant\Entity\Sequence;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Events;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Journal d'audit des écritures de la base d'une école : créations, modifications et suppressions de toutes les entités,
 * quelle que soit l'origine (API Platform, contrôleurs, commandes). Les changements sont relevés au flush et inscrits au journal
 * dans la même transaction (une fois l'identifiant connu). Ne sont pas journalisés : le journal lui-même, les jetons, les
 * compteurs et les résultats recalculés. Les champs sensibles sont masqués.
 */
#[AsDoctrineListener(event: Events::onFlush, connection: 'tenant')]
#[AsDoctrineListener(event: Events::postPersist, connection: 'tenant')]
#[AsDoctrineListener(event: Events::postUpdate, connection: 'tenant')]
#[AsDoctrineListener(event: Events::postRemove, connection: 'tenant')]
#[AsDoctrineListener(event: Events::postFlush, connection: 'tenant')]
final class JournalAuditListener
{
    private const IGNOREES = [JournalAudit::class, JetonMotDePasse::class, Sequence::class, ResultatMatiere::class, ResultatPeriode::class];
    private const MASQUES = ['password'];
    private const LONGUEUR_MAX = 1000;

    /** @var \SplObjectStorage<object, array<string, mixed>> */
    private \SplObjectStorage $changements;
    /** @var \SplObjectStorage<object, array{id: int|string|null, changements: array<string, mixed>}> */
    private \SplObjectStorage $suppressions;

    public function __construct(
        private readonly JournalEcriture $journal,
        private readonly TokenStorageInterface $tokenStorage,
    ) {
        $this->changements = new \SplObjectStorage();
        $this->suppressions = new \SplObjectStorage();
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $this->changements = new \SplObjectStorage();
        $this->suppressions = new \SplObjectStorage();

        $em = $args->getObjectManager();
        $uow = $em->getUnitOfWork();

        foreach ($uow->getScheduledEntityInsertions() as $entite) {
            if ($this->audite($entite)) {
                $this->changements[$entite] = $this->differences($uow->getEntityChangeSet($entite), true);
            }
        }
        foreach ($uow->getScheduledEntityUpdates() as $entite) {
            if ($this->audite($entite)) {
                $differences = $this->differences($uow->getEntityChangeSet($entite), false);
                if ([] !== $differences) {
                    $this->changements[$entite] = $differences;
                }
            }
        }
        foreach ($uow->getScheduledEntityDeletions() as $entite) {
            if ($this->audite($entite)) {
                $avant = [];
                foreach ($uow->getOriginalEntityData($entite) as $champ => $valeur) {
                    $avant[$champ] = ['avant' => $this->valeurPourJournal($champ, $valeur)];
                }
                $this->suppressions[$entite] = ['id' => $this->identifiant($em, $entite), 'changements' => $avant];
            }
        }
    }

    public function postPersist(PostPersistEventArgs $args): void
    {
        $this->ecrireChangements('creation', $args->getObject(), $args->getObjectManager());
    }

    public function postUpdate(PostUpdateEventArgs $args): void
    {
        $this->ecrireChangements('modification', $args->getObject(), $args->getObjectManager());
    }

    public function postRemove(PostRemoveEventArgs $args): void
    {
        $entite = $args->getObject();
        if (!$this->suppressions->offsetExists($entite)) {
            return;
        }
        $donnees = $this->suppressions[$entite];
        $this->suppressions->offsetUnset($entite);

        $em = $args->getObjectManager();
        $this->journal->enregistrer(
            $em->getConnection(),
            'suppression',
            $this->nomEntite($em, $entite),
            \is_int($donnees['id']) ? $donnees['id'] : null,
            $donnees['changements'],
            $this->tokenStorage->getToken()?->getUser(),
        );
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        $this->changements = new \SplObjectStorage();
        $this->suppressions = new \SplObjectStorage();
    }

    private function ecrireChangements(string $evenement, object $entite, EntityManagerInterface $em): void
    {
        if (!$this->changements->offsetExists($entite)) {
            return;
        }
        $changements = $this->changements[$entite];
        $this->changements->offsetUnset($entite);

        $id = $this->identifiant($em, $entite);
        $this->journal->enregistrer(
            $em->getConnection(),
            $evenement,
            $this->nomEntite($em, $entite),
            \is_int($id) ? $id : null,
            $changements,
            $this->tokenStorage->getToken()?->getUser(),
        );
    }

    private function audite(object $entite): bool
    {
        foreach (self::IGNOREES as $classe) {
            if ($entite instanceof $classe) {
                return false;
            }
        }

        return str_starts_with($entite::class, 'App\Tenant\Entity\\') || str_contains($entite::class, '\App\Tenant\Entity\\');
    }

    /**
     * @param array<string, array{0: mixed, 1: mixed}> $changeSet
     *
     * @return array<string, mixed>
     */
    private function differences(array $changeSet, bool $creation): array
    {
        $resultat = [];
        foreach ($changeSet as $champ => [$avant, $apres]) {
            if ($creation) {
                if (null !== $apres) {
                    $resultat[$champ] = ['apres' => $this->valeurPourJournal($champ, $apres)];
                }
                continue;
            }
            if ($avant === $apres || ($avant instanceof \DateTimeInterface && $apres instanceof \DateTimeInterface && $avant == $apres)) {
                continue;
            }
            $resultat[$champ] = ['avant' => $this->valeurPourJournal($champ, $avant), 'apres' => $this->valeurPourJournal($champ, $apres)];
        }

        return $resultat;
    }

    private function valeurPourJournal(string $champ, mixed $valeur): mixed
    {
        if (\in_array($champ, self::MASQUES, true)) {
            return '***';
        }

        return $this->normaliser($valeur);
    }

    private function normaliser(mixed $valeur): mixed
    {
        if (null === $valeur || \is_bool($valeur) || \is_int($valeur) || \is_float($valeur)) {
            return $valeur;
        }
        if (\is_string($valeur)) {
            return mb_strlen($valeur) > self::LONGUEUR_MAX ? mb_substr($valeur, 0, self::LONGUEUR_MAX).'…' : $valeur;
        }
        if ($valeur instanceof \DateTimeInterface) {
            return $valeur->format(\DATE_ATOM);
        }
        if ($valeur instanceof \BackedEnum) {
            return $valeur->value;
        }
        if (\is_array($valeur)) {
            return array_map($this->normaliser(...), \array_slice($valeur, 0, 50, true));
        }
        if (\is_object($valeur) && method_exists($valeur, 'getId')) {
            return (new \ReflectionClass($valeur))->getShortName().'#'.($valeur->getId() ?? 'nouveau');
        }

        return get_debug_type($valeur);
    }

    private function identifiant(EntityManagerInterface $em, object $entite): int|string|null
    {
        $valeurs = $em->getClassMetadata($entite::class)->getIdentifierValues($entite);
        $premiere = reset($valeurs);

        return false === $premiere ? null : $premiere;
    }

    private function nomEntite(EntityManagerInterface $em, object $entite): string
    {
        return $em->getClassMetadata($entite::class)->getReflectionClass()->getShortName();
    }
}
