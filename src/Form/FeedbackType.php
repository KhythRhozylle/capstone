<?php

namespace App\Form;

use App\Entity\Feedback;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/** Satisfaction survey about one finished appointment or document request. */
class FeedbackType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('answers', SatisfactionAnswersType::class)
            ->add('comment', TextareaType::class, [
                'label' => 'Comments or suggestions (optional)',
                'required' => false,
                'attr' => ['rows' => 3, 'maxlength' => 1000, 'placeholder' => 'Tell us what went well or what we can improve.'],
            ])
            ->add('anonymous', FeedbackIdentityType::class);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => Feedback::class]);
    }
}
