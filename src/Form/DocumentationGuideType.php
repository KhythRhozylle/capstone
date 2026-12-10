<?php

namespace App\Form;

use App\Entity\DocumentationGuide;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class DocumentationGuideType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('title', TextType::class, ['empty_data' => '', 'attr' => ['maxlength' => 180]])
            ->add('body', TextareaType::class, [
                'label' => 'Guide content',
                'empty_data' => '',
                'attr' => ['rows' => 16],
                'help' => 'Write the instructions students should follow. To add a link, paste its address (for example https://forms.gle/…); readers can click it to open the page. Saving publishes this content to all students.',
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => DocumentationGuide::class]);
    }
}
