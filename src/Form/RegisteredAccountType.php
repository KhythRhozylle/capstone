<?php

namespace App\Form;

use App\Dto\RegisteredAccountData;
use App\Entity\Campus;
use App\Repository\CampusRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/** Correct the details of a self-registered account; with `student`, also its student profile. */
class RegisteredAccountType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('firstName', TextType::class, ['label' => 'First name', 'attr' => ['maxlength' => 120, 'autocomplete' => 'off']])
            ->add('lastName', TextType::class, ['label' => 'Last name', 'required' => false, 'empty_data' => '', 'attr' => ['maxlength' => 120, 'autocomplete' => 'off']])
            ->add('email', EmailType::class, ['label' => 'Email address (used to sign in)', 'attr' => ['maxlength' => 180, 'autocomplete' => 'off']])
            ->add('campus', EntityType::class, [
                'class' => Campus::class,
                'choice_label' => 'name',
                'required' => false,
                'placeholder' => 'No campus',
                'query_builder' => static fn (CampusRepository $repository) => $repository->createQueryBuilder('c')->orderBy('c.name', \SortDirection::Ascending),
            ]);

        if ($options['student']) {
            $builder
                ->add('studentNumber', TextType::class, ['label' => 'Student number', 'attr' => ['maxlength' => 32]])
                ->add('program', TextType::class, ['label' => 'Program', 'attr' => ['maxlength' => 180]])
                ->add('college', TextType::class, ['label' => 'College', 'attr' => ['maxlength' => 180]])
                ->add('yearLevel', TextType::class, ['label' => 'Year level', 'attr' => ['maxlength' => 32]]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => RegisteredAccountData::class,
            'student' => false,
            'csrf_token_id' => 'registered_account',
            'validation_groups' => static fn ($form) => $form->getConfig()->getOption('student') ? ['Default', 'student'] : ['Default'],
        ]);
        $resolver->setAllowedTypes('student', 'bool');
    }
}
