<?php

namespace App\Form;

use App\Enum\DocumentType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\OptionsResolver\OptionsResolver;

class DocumentTypeSuggestionType extends AbstractType
{
    public function buildView(FormView $view, FormInterface $form, array $options): void
    {
        $view->vars['document_type_suggestions'] = array_values(array_map(
            static fn (DocumentType $type): string => $type->label(),
            array_filter(DocumentType::cases(), static fn (DocumentType $type): bool => DocumentType::Other !== $type),
        ));
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'empty_data' => '',
            'attr' => ['maxlength' => 255, 'autocomplete' => 'off'],
        ]);
    }

    public function getParent(): string
    {
        return TextType::class;
    }
}
