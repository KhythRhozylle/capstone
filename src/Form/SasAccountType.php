<?php

namespace App\Form;

use App\Dto\SasAccountData;
use App\Entity\Campus;
use App\Entity\SasUnit;
use App\Enum\AccountStatus;
use App\Enum\SasPosition;
use App\Repository\CampusRepository;
use App\Repository\SasDirectorateRepository;
use App\Repository\SasUnitRepository;
use App\Service\SasPositions;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/** Add or edit an SAS staff account: personal details, office and position, administrator access and status. */
class SasAccountType extends AbstractType
{
    public function __construct(private readonly SasPositions $positions, private readonly SasDirectorateRepository $directorates)
    {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $directorates = ['Office of the VPSAS' => SasPositions::VPSAS_OFFICE];
        foreach ($this->directorates->findBy([], ['id' => 'ASC']) as $directorate) {
            $directorates[$directorate->getName()] = $directorate->getCode();
        }
        /** @var SasAccountData|null $data */
        $data = $builder->getData();
        $current = null === $data?->unit ? null : (SasPositions::directorateCode($data->unit) ?? SasPositions::VPSAS_OFFICE);

        $builder
            ->add('firstName', TextType::class, ['label' => 'First name', 'attr' => ['maxlength' => 120, 'autocomplete' => 'off']])
            ->add('lastName', TextType::class, ['label' => 'Last name', 'required' => false, 'empty_data' => '', 'attr' => ['maxlength' => 120, 'autocomplete' => 'off']])
            ->add('email', EmailType::class, ['label' => 'Email address (used to sign in)', 'attr' => ['maxlength' => 180, 'autocomplete' => 'off']])
            ->add('campus', EntityType::class, [
                'class' => Campus::class,
                'choice_label' => 'name',
                'placeholder' => 'Choose a campus',
                'query_builder' => static fn (CampusRepository $repository) => $repository->createQueryBuilder('c')->orderBy('c.name', \SortDirection::Ascending),
            ])
            // Only narrows the office list; the directorate itself always comes from the chosen office.
            ->add('directorate', ChoiceType::class, [
                'label' => 'Directorate',
                'mapped' => false,
                'required' => false,
                'choices' => $directorates,
                'placeholder' => 'All directorates',
                'data' => $current,
                'attr' => ['data-sas-account-form-target' => 'directorate', 'data-action' => 'sas-account-form#filterOffices'],
            ])
            ->add('unit', EntityType::class, [
                'label' => 'Office / unit',
                'class' => SasUnit::class,
                'placeholder' => 'Choose the office',
                'query_builder' => static fn (SasUnitRepository $repository) => $repository->createQueryBuilder('u')->join('u.directorate', 'd')->orderBy('d.id', \SortDirection::Ascending)->addOrderBy('u.name', \SortDirection::Ascending),
                'choice_label' => static fn (SasUnit $unit): string => $unit->getName(),
                'group_by' => static fn (SasUnit $unit): string => SasPositions::isVpsasOffice($unit) ? 'Office of the VPSAS' : $unit->getDirectorate()->getName(),
                'choice_attr' => fn (SasUnit $unit): array => [
                    'data-directorate' => SasPositions::directorateCode($unit) ?? SasPositions::VPSAS_OFFICE,
                    'data-positions' => implode(',', array_map(static fn (SasPosition $p) => $p->value, $this->positions->positionsFor($unit))),
                ],
                'attr' => ['data-sas-account-form-target' => 'office', 'data-action' => 'sas-account-form#filterPositions'],
            ])
            ->add('position', EnumType::class, [
                'label' => 'Position / designation',
                'class' => SasPosition::class,
                'choices' => SasPosition::assignable(),
                'choice_label' => static fn (SasPosition $position): string => $position->label(),
                'placeholder' => 'Choose the position',
                'help' => 'The position decides which workspace the account opens and what it can do there.',
                'attr' => ['data-sas-account-form-target' => 'position'],
            ])
            ->add('admin', CheckboxType::class, [
                'label' => 'Administrator (can manage SAS accounts)',
                'required' => false,
            ]);

        if (!$options['editing']) {
            $builder
                ->add('status', EnumType::class, [
                    'label' => 'Account status',
                    'class' => AccountStatus::class,
                    'choices' => [AccountStatus::Active, AccountStatus::Inactive],
                    'choice_label' => static fn (AccountStatus $status): string => $status->label(),
                ])
                ->add('temporaryPassword', TextType::class, [
                    'label' => 'Temporary password',
                    'required' => false,
                    'help' => 'Leave blank to generate one. It is shown once, and must be changed at the first sign-in.',
                    'attr' => ['autocomplete' => 'new-password', 'maxlength' => 4096],
                ]);
            if ($options['adoptable']) {
                $builder->add('adoptExisting', CheckboxType::class, ['label' => 'Bring this existing account into SAS (keeps the person\'s own password)', 'required' => false]);
            }
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => SasAccountData::class, 'editing' => false, 'adoptable' => false, 'csrf_token_id' => 'sas_account']);
        $resolver->setAllowedTypes('editing', 'bool');
        $resolver->setAllowedTypes('adoptable', 'bool');
    }
}
