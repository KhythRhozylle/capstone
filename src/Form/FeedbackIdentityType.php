<?php

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\OptionsResolver\OptionsResolver;

/** Whether the office sees the sender's name or "Anonymous". */
class FeedbackIdentityType extends AbstractType
{
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'label' => 'Show my name to the office?',
            'expanded' => true,
            'choices' => [
                'Show my name' => false,
                'Hide my name (send anonymously)' => true,
            ],
            'placeholder' => false,
            'help' => 'Anonymous feedback still counts in the office’s ratings; the office only sees “Anonymous”.',
        ]);
    }

    public function getParent(): string
    {
        return ChoiceType::class;
    }
}
