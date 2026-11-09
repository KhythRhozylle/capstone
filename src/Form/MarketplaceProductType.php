<?php

namespace App\Form;

use App\Entity\MarketplaceProduct;
use App\Enum\MarketplaceCategory;
use App\Service\MarketplaceImageStorage;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

class MarketplaceProductType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var MarketplaceProduct $product */
        $product = $options['data'];
        $existing = $product->getImages();
        $builder
            ->add('name', TextType::class, ['label' => 'Product name', 'empty_data' => '', 'attr' => ['maxlength' => 160]])
            ->add('price', TextType::class, ['label' => 'Selling price (₱)', 'empty_data' => '', 'attr' => ['inputmode' => 'decimal', 'placeholder' => '0.00'], 'help' => 'Enter a price from ₱0.00 to ₱99,999,999.99.'])
            ->add('category', EnumType::class, ['class' => MarketplaceCategory::class, 'choice_label' => static fn (MarketplaceCategory $category): string => $category->label(), 'placeholder' => 'Choose a category'])
            ->add('description', TextareaType::class, ['label' => 'Product description', 'empty_data' => '', 'attr' => ['maxlength' => 10000]])
            ->add('images', FileType::class, [
                'label' => $existing ? 'Add product photos' : 'Product photos', 'mapped' => false, 'multiple' => true, 'required' => !$existing,
                'help' => 'Keep 1–6 photos. JPEG, PNG or WebP, up to 5 MB each and 6000 × 6000 pixels.',
                'constraints' => [new Assert\Count(max: 6), new Assert\All([MarketplaceImageStorage::imageConstraint()])],
            ]);
        if ($existing) {
            $builder->add('removeImages', ChoiceType::class, [
                'label' => 'Remove current photos', 'mapped' => false, 'required' => false, 'multiple' => true, 'expanded' => true,
                'choices' => array_combine(array_map(static fn (int $number): string => 'Remove photo '.$number, range(1, count($existing))), $existing),
            ]);
        }
        $builder->addEventListener(FormEvents::POST_SUBMIT, static function (FormEvent $event) use ($existing): void {
            $form = $event->getForm();
            $uploads = $form->get('images')->getData() ?? [];
            $removed = $form->has('removeImages') ? ($form->get('removeImages')->getData() ?? []) : [];
            $count = count(array_diff($existing, is_array($removed) ? $removed : [])) + count(is_array($uploads) ? $uploads : []);
            if ($count < 1 || $count > 6) {
                $form->get('images')->addError(new FormError('Your listing must have between 1 and 6 photos.'));
            }
        });
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => MarketplaceProduct::class]);
    }
}

