<?php

namespace App\Form;

use App\Dto\OfficeFeedbackData;
use App\Entity\SasUnit;
use App\Repository\SasUnitRepository;
use App\Service\SasPositions;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/** Feedback about the service of an SAS office, chosen from the list of offices. */
class OfficeFeedbackType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('unit', EntityType::class, [
                'label' => 'SAS office',
                'class' => SasUnit::class,
                'placeholder' => 'Choose the office you are rating',
                'query_builder' => static fn (SasUnitRepository $units) => $units->createQueryBuilder('u')->join('u.directorate', 'd')->orderBy('d.id', \SortDirection::Ascending)->addOrderBy('u.name', \SortDirection::Ascending),
                'choice_label' => static fn (SasUnit $unit): string => $unit->getName(),
                'group_by' => static fn (SasUnit $unit): string => SasPositions::isVpsasOffice($unit) ? 'Office of the VPSAS' : $unit->getDirectorate()->getName(),
            ])
            ->add('answers', SatisfactionAnswersType::class)
            ->add('comment', TextareaType::class, [
                'label' => 'Comments or suggestions (optional)',
                'required' => false,
                'attr' => ['rows' => 4, 'maxlength' => 1000, 'placeholder' => 'Tell us what went well or what the office can improve.'],
            ])
            ->add('anonymous', FeedbackIdentityType::class);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => OfficeFeedbackData::class, 'csrf_token_id' => 'office_feedback']);
    }
}
