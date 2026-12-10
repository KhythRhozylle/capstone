<?php

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\RepeatedType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Security\Core\Validator\Constraints\UserPassword;
use Symfony\Component\Validator\Constraints as Assert;

/** Replaces the signed-in user's password (also used to replace a temporary password at first sign-in). */
class ChangePasswordType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('currentPassword', PasswordType::class, [
                'label' => $options['temporary'] ? 'Temporary password' : 'Current password',
                'mapped' => false,
                'attr' => ['autocomplete' => 'current-password'],
                'constraints' => [new Assert\NotBlank(message: 'Enter your current password.'), new UserPassword(message: 'The current password is incorrect.')],
            ])
            ->add('newPassword', RepeatedType::class, [
                'type' => PasswordType::class,
                'mapped' => false,
                'invalid_message' => 'The new passwords do not match.',
                'first_options' => ['label' => 'New password', 'attr' => ['autocomplete' => 'new-password'], 'help' => 'At least 10 characters, with a letter and a number. Avoid common words.'],
                'second_options' => ['label' => 'Confirm new password', 'attr' => ['autocomplete' => 'new-password']],
                'constraints' => [
                    new Assert\NotBlank(message: 'Enter a new password.'),
                    new Assert\Length(min: 10, max: 4096, minMessage: 'Use at least {{ limit }} characters.'),
                    new Assert\Regex(pattern: '/\pL/u', message: 'Include at least one letter.'),
                    new Assert\Regex(pattern: '/\d/', message: 'Include at least one number.'),
                    new Assert\PasswordStrength(minScore: Assert\PasswordStrength::STRENGTH_MEDIUM, message: 'This password is too easy to guess. Make it longer or less predictable.'),
                ],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['temporary' => false, 'csrf_token_id' => 'change_password']);
        $resolver->setAllowedTypes('temporary', 'bool');
    }
}
