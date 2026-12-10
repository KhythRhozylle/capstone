<?php

namespace App\Tests\Support;

use App\Entity\MarketplaceProduct;
use App\Entity\SasDirectorate;
use App\Entity\SasUnit;
use App\Entity\User;
use App\Service\MarketplaceApprovals;
use App\Service\MarketplaceReviewers;
use Doctrine\ORM\EntityManagerInterface;

/** Creates the Head of Student Enterprise Development and approves listings the way the app does. */
trait MarketplaceApprovalHelpers
{
    private function enterpriseHead(string $email = 'studententerprise@example.test'): User
    {
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        if ($existing = $manager->getRepository(User::class)->findOneBy(['email' => $email])) {
            return $existing;
        }
        $unit = $manager->getRepository(SasUnit::class)->findOneBy(['code' => MarketplaceReviewers::UNIT_CODE]);
        if (null === $unit) {
            $directorate = $manager->getRepository(SasDirectorate::class)->findOneBy(['code' => 'SWS']) ?? new SasDirectorate('SWS', 'Student Welfare Services');
            $manager->persist($directorate);
            $unit = new SasUnit(MarketplaceReviewers::UNIT_CODE, 'Student Enterprise Development', $directorate);
            $manager->persist($unit);
        }
        $head = (new User())->setEmail($email)->setFirstName('Enterprise')->setLastName('Head')
            ->setRoles(['ROLE_UNIT_HEAD', 'ROLE_STAFF'])->setPassword('private-test-password')->setStaffUnit($unit);
        $manager->persist($head);
        $manager->flush();

        return $head;
    }

    private function approveListing(MarketplaceProduct $product): MarketplaceProduct
    {
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $product = $manager->find(MarketplaceProduct::class, $product->getId());
        self::getContainer()->get(MarketplaceApprovals::class)->approve($this->enterpriseHead(), $product);

        return $product;
    }
}
