<?php

namespace App\Form;

use App\Entity\DocumentRequest;
use App\Entity\SasUnit;
use App\Repository\SasUnitRepository;
use App\Service\StudentServiceCatalog;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class DocumentRequestType extends AbstractType
{
    public function __construct(private readonly StudentServiceCatalog $catalog)
    {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $officeNames = $this->catalog->officeNames();
        $builder
            ->add('unit', EntityType::class, [
                'class' => SasUnit::class,
                'choice_label' => static fn (SasUnit $unit): string => $officeNames[$unit->getCode()],
                'query_builder' => static fn (SasUnitRepository $repo) => $repo->createQueryBuilder('u')
                    ->andWhere('u.code IN (:officeCodes)')
                    ->setParameter('officeCodes', array_keys($officeNames))
                    ->orderBy('u.name', \SortDirection::Ascending),
                'label' => 'Issuing SAS unit',
            ])
            ->add('documentType', DocumentTypeSuggestionType::class, ['property_path' => 'documentTypeName'])
            ->add('purpose', TextareaType::class, ['attr' => ['rows' => 4]]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => DocumentRequest::class]);
    }
}
