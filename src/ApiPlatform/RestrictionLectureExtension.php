<?php

declare(strict_types=1);

namespace App\ApiPlatform;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Extension\QueryItemExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use App\Tenant\AccesClasses;
use App\Tenant\Entity\Evaluation;
use App\Tenant\Entity\Note;
use Doctrine\ORM\QueryBuilder;

/**
 * Lecture des notes et des évaluations limitée aux classes de l'utilisateur (voir AccesClasses) : les collections ne listent
 * que ces classes, et une fiche hors périmètre répond 404 (son existence n'est pas révélée).
 */
final class RestrictionLectureExtension implements QueryCollectionExtensionInterface, QueryItemExtensionInterface
{
    public function __construct(private readonly AccesClasses $acces)
    {
    }

    public function applyToCollection(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        $this->restreindre($queryBuilder, $queryNameGenerator, $resourceClass);
    }

    public function applyToItem(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, array $identifiers, ?Operation $operation = null, array $context = []): void
    {
        $this->restreindre($queryBuilder, $queryNameGenerator, $resourceClass);
    }

    private function restreindre(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass): void
    {
        if (!\in_array($resourceClass, [Note::class, Evaluation::class], true)) {
            return;
        }

        $ids = $this->acces->classesAutorisees();
        if (null === $ids) {
            return;
        }
        if ([] === $ids) {
            $queryBuilder->andWhere('1 = 0');

            return;
        }

        $chemin = $queryBuilder->getRootAliases()[0];
        if (Note::class === $resourceClass) {
            $evaluation = $queryNameGenerator->generateJoinAlias('evaluation');
            $queryBuilder->innerJoin($chemin.'.evaluation', $evaluation);
            $chemin = $evaluation;
        }

        $classeMatiere = $queryNameGenerator->generateJoinAlias('classeMatiere');
        $parametre = $queryNameGenerator->generateParameterName('classes');
        $queryBuilder
            ->innerJoin($chemin.'.classeMatiere', $classeMatiere)
            ->andWhere(sprintf('IDENTITY(%s.classe) IN (:%s)', $classeMatiere, $parametre))
            ->setParameter($parametre, $ids);
    }
}
