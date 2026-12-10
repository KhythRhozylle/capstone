<?php

namespace App\Repository;

use App\Dto\MarketplaceQuery;
use App\Entity\MarketplaceProduct;
use App\Entity\User;
use App\Enum\MarketplaceCategory;
use App\Enum\MarketplaceProductStatus;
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
            ->leftJoin('seller.campus', 'campus')->addSelect('campus')
            // Only listings approved by the Head of Student Enterprise Development are public.
            ->andWhere('product.status = :approved')->setParameter('approved', MarketplaceProductStatus::Approved);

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
        $products = $builder->orderBy('product.createdAt', \SortDirection::Descending)->addOrderBy('product.id', \SortDirection::Descending)
            ->setFirstResult(($page - 1) * self::PAGE_SIZE)->setMaxResults(self::PAGE_SIZE)->getQuery()->getResult();

        return ['products' => $products, 'total' => $total, 'totalPages' => $totalPages, 'page' => $page];
    }

    /**
     * @param bool $includeUnapproved true only when the seller views their own listings
     *
     * @return list<MarketplaceProduct>
     */
    public function findBySeller(User $seller, bool $includeUnapproved = false): array
    {
        $builder = $this->createQueryBuilder('product')->join('product.seller', 'seller')->addSelect('seller')
            ->andWhere('product.seller = :seller')->setParameter('seller', $seller);
        if (!$includeUnapproved) {
            $builder->andWhere('product.status = :approved')->setParameter('approved', MarketplaceProductStatus::Approved);
        }

        return $builder->orderBy('product.createdAt', \SortDirection::Descending)->addOrderBy('product.id', \SortDirection::Descending)->getQuery()->getResult();
    }

    /** @return array{products: list<MarketplaceProduct>, total: int, totalPages: int, page: int} */
    public function findForReview(MarketplaceProductStatus $status, int $page = 1): array
    {
        $builder = $this->createQueryBuilder('product')
            ->join('product.seller', 'seller')->addSelect('seller')
            ->leftJoin('seller.campus', 'campus')->addSelect('campus')
            ->andWhere('product.status = :status')->setParameter('status', $status);
        $total = (int) (clone $builder)->select('COUNT(product.id)')->getQuery()->getSingleScalarResult();
        $totalPages = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = max(1, min($page, $totalPages));
        // Oldest submissions first in the queue; most recent decisions first in the history.
        $builder = MarketplaceProductStatus::Pending === $status
            ? $builder->orderBy('product.updatedAt', \SortDirection::Ascending)->addOrderBy('product.id', \SortDirection::Ascending)
            : $builder->orderBy('product.reviewedAt', \SortDirection::Descending)->addOrderBy('product.id', \SortDirection::Descending);
        $products = $builder->setFirstResult(($page - 1) * self::PAGE_SIZE)->setMaxResults(self::PAGE_SIZE)->getQuery()->getResult();

        return ['products' => $products, 'total' => $total, 'totalPages' => $totalPages, 'page' => $page];
    }

    /** @return array<string, int> Listing counts keyed by status value. */
    public function countByStatus(): array
    {
        $counts = array_fill_keys(array_map(static fn (MarketplaceProductStatus $status) => $status->value, MarketplaceProductStatus::cases()), 0);
        foreach ($this->createQueryBuilder('product')->select('product.status AS status, COUNT(product.id) AS total')
            ->groupBy('product.status')->getQuery()->getArrayResult() as $row) {
            $status = $row['status'] instanceof MarketplaceProductStatus ? $row['status']->value : (string) $row['status'];
            $counts[$status] = (int) $row['total'];
        }

        return $counts;
    }
}
