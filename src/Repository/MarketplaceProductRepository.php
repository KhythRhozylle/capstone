<?php

namespace App\Repository;

use App\Dto\MarketplaceQuery;
use App\Entity\MarketplaceProduct;
use App\Entity\User;
use App\Enum\MarketplaceCategory;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<MarketplaceProduct> */
class MarketplaceProductRepository extends ServiceEntityRepository
{
    public const PAGE_SIZE = 12;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MarketplaceProduct::class);
    }

    /** @return array{products: list<MarketplaceProduct>, total: int, totalPages: int, page: int} */
    public function search(MarketplaceQuery $query): array
    {
        $builder = $this->createQueryBuilder('product')
            ->join('product.seller', 'seller')->addSelect('seller')
            ->leftJoin('seller.campus', 'campus')->addSelect('campus');

        if ('' !== trim($query->q)) {
            $term = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower(trim($query->q))).'%';
            $builder->andWhere("(LOWER(product.name) LIKE :term ESCAPE '!' OR LOWER(product.description) LIKE :term ESCAPE '!')")
                ->setParameter('term', $term);
        }
        if ('' !== $query->category) {
            $builder->andWhere('product.category = :category')
                ->setParameter('category', MarketplaceCategory::from($query->category));
        }
        if ('' !== $query->minPrice) {
            $builder->andWhere('product.price >= :minimum')->setParameter('minimum', $query->minPrice);
        }
        if ('' !== $query->maxPrice) {
            $builder->andWhere('product.price <= :maximum')->setParameter('maximum', $query->maxPrice);
        }

        $total = (int) (clone $builder)->select('COUNT(product.id)')->getQuery()->getSingleScalarResult();
        $totalPages = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = min($query->page, $totalPages);
        $products = $builder->orderBy('product.createdAt', 'DESC')->addOrderBy('product.id', 'DESC')
            ->setFirstResult(($page - 1) * self::PAGE_SIZE)->setMaxResults(self::PAGE_SIZE)->getQuery()->getResult();

        return ['products' => $products, 'total' => $total, 'totalPages' => $totalPages, 'page' => $page];
    }

    /** @return list<MarketplaceProduct> */
    public function findBySeller(User $seller): array
    {
        return $this->createQueryBuilder('product')->join('product.seller', 'seller')->addSelect('seller')
            ->andWhere('product.seller = :seller')->setParameter('seller', $seller)
            ->orderBy('product.createdAt', 'DESC')->addOrderBy('product.id', 'DESC')
            ->getQuery()->getResult();
    }

}
