<?php
// src/Form/platform/RelevanceFilter.php

declare(strict_types=1);

namespace App\Form;

use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\QueryBuilder;

final class RelevanceFilter
{
    /**
     * Recherche LIKE sur plusieurs champs, classée par pertinence
     * (exact, puis commence par, puis contient) sur le 1er champ.
     *
     * @param non-empty-list<string> $fields
     */
    public static function create(array $fields): \Closure
    {
        return static function (QueryBuilder $qb, string $query, EntityRepository $repo) use ($fields): void {
            $query = mb_strtolower(trim($query));
            if ('' === $query) {
                return; // preload : l'ordre du query_builder s'applique
            }

            $alias = $qb->getRootAliases()[0];
            $likes = array_map(
                static fn(string $f): string => sprintf('LOWER(%s.%s) LIKE :q', $alias, $f),
                $fields
            );
            $primary = sprintf('LOWER(%s.%s)', $alias, $fields[0]);

            $qb->andWhere('(' . implode(' OR ', $likes) . ')')
                ->setParameter('q', '%' . $query . '%')
                ->setParameter('exact', $query)
                ->setParameter('starts', $query . '%')
                ->addSelect(sprintf(
                    'CASE WHEN %1$s = :exact THEN 0 WHEN %1$s LIKE :starts THEN 1 ELSE 2 END AS HIDDEN relevance',
                    $primary
                ))
                ->orderBy('relevance', 'ASC')
                ->addOrderBy($alias . '.' . $fields[0], 'ASC');
        };
    }
}
