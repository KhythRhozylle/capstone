<?php

namespace App\Form;

use App\Enum\FeedbackQuestion;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/** The satisfaction questions, each answered on the 1 (very poor) to 5 (excellent) scale. */
class SatisfactionAnswersType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $choices = [];
        foreach (FeedbackQuestion::SCALE as $value => $meaning) {
            $choices[$value.' – '.$meaning] = $value;
        }
        foreach (FeedbackQuestion::cases() as $question) {
            $builder->add($question->value, ChoiceType::class, [
                'label' => $question->label(),
                'expanded' => true,
                'choices' => array_reverse($choices, true),
                'placeholder' => false,
                'required' => true,
                'constraints' => [new Assert\NotNull(message: 'Please rate: '.$question->short().'.')],
                'attr' => ['class' => 'satisfaction-scale'],
            ]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['label' => false, 'error_bubbling' => false]);
    }
}
