<?php

namespace App\Form;

use App\Entity\Campus;
use App\Entity\OfficeDocumentColumn;
use App\Entity\OfficeDocumentRecord;
use App\Entity\OfficeDocumentStatus;
use App\Repository\OfficeDocumentStatusRepository;
use App\Repository\CampusRepository;
use App\Entity\User;
use App\Service\OfficeProfileContext;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\MoneyType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

class OfficeDocumentRecordType extends AbstractType
{
    public function __construct(private readonly Security $security, private readonly OfficeProfileContext $profiles, private readonly \App\Repository\OfficeDocumentColumnRepository $columns, private readonly OfficeDocumentStatusRepository $statuses)
    {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $official = $this->security->getUser();
        $actorName = $official instanceof User ? $this->profiles->actorName($official) : '';
        $record = $builder->getData();
        $receivedBy = null === $record->getId() ? $actorName : $record->getReceivedBy();
        $releasedBy = $record->getReleasedBy();
        $builder->setAttribute('actor_name', $actorName);
        $builder->setAttribute('new_record', null === $record->getId());
        $builder->addEventListener(FormEvents::PRE_SUBMIT, function (FormEvent $event) use ($actorName, $receivedBy, $releasedBy): void {
            $data = $event->getData();
            if (!is_array($data)) {
                return;
            }
            $data['receivedBy'] = $receivedBy;
            $status = isset($data['status']) && ctype_digit((string) $data['status']) ? $this->statuses->find((int) $data['status']) : null;
            $releasing = !empty($data['releasedAt']) || (bool) $status?->isReleasing();
            $data['releasedBy'] = $releasedBy ?: ($releasing ? $actorName : '');
            $event->setData($data);
        });
        $builder
            ->add('campus', EntityType::class, [
                'class' => Campus::class,
                'choice_label' => 'name',
                'query_builder' => static fn (CampusRepository $repository) => $repository->createQueryBuilder('c')->orderBy('c.name', \SortDirection::Ascending),
                'placeholder' => '',
            ])
            ->add('particular', TextareaType::class, ['label' => 'Particular', 'empty_data' => '', 'attr' => ['rows' => 3, 'maxlength' => 2000]])
            ->add('amount', MoneyType::class, ['currency' => 'PHP', 'input' => 'string', 'scale' => 2, 'empty_data' => '0', 'attr' => ['inputmode' => 'decimal']])
            ->add('receivedAt', DateType::class, ['label' => 'Date received', 'widget' => 'single_text', 'input' => 'datetime_immutable'])
            ->add('receivedBy', TextType::class, ['label' => 'Received by', 'empty_data' => '', 'attr' => ['maxlength' => 180, 'readonly' => true]])
            ->add('releasedAt', DateType::class, ['label' => 'Date released', 'widget' => 'single_text', 'input' => 'datetime_immutable', 'required' => false])
            ->add('releasedBy', TextType::class, ['label' => 'Released by', 'required' => false, 'attr' => ['maxlength' => 180, 'readonly' => true]])
            ->add('status', EntityType::class, [
                'class' => OfficeDocumentStatus::class,
                'choice_label' => 'label',
                'choice_attr' => static fn (OfficeDocumentStatus $status): array => ['data-bg' => $status->getColor(), 'data-fg' => $status->getTextColor()],
                'query_builder' => static fn (OfficeDocumentStatusRepository $repository) => $repository->createQueryBuilder('s')->orderBy('s.id', \SortDirection::Ascending),
                'placeholder' => null === $record->getId() ? '' : false,
            ]);
        $columns = $this->columns->forSheet($record->getSheet());
        foreach ($columns as $column) {
            [$type, $fieldOptions] = $this->columnField($column, (string) ($record->getExtraData()[$column->getId()] ?? ''));
            $builder->add('column_'.$column->getId(), $type, $fieldOptions);
        }
        $builder->addEventListener(FormEvents::POST_SUBMIT, static function (FormEvent $event) use ($columns, $record): void {
            $values = $record->getExtraData();
            foreach ($columns as $column) {
                $values[$column->getId()] = $event->getForm()->get('column_'.$column->getId())->getData() ?? '';
            }
            $record->setExtraData($values);
        });
    }

    /** @return array{0: class-string, 1: array<string, mixed>} */
    private function columnField(OfficeDocumentColumn $column, string $current): array
    {
        $base = ['label' => $column->getLabel(), 'mapped' => false, 'required' => false];
        switch ($column->getType()) {
            case OfficeDocumentColumn::TYPE_DROPDOWN:
                // Keep a value whose option was later removed, so editing the row never wipes it silently.
                $choices = $column->getOptions();
                if ('' !== $current && !in_array($current, $choices, true)) {
                    $choices[] = $current;
                }

                return [ChoiceType::class, $base + ['choices' => array_combine($choices, $choices), 'placeholder' => '', 'data' => '' === $current ? null : $current]];
            case OfficeDocumentColumn::TYPE_DATE:
                return [DateType::class, $base + ['widget' => 'single_text', 'input' => 'string', 'data' => preg_match('/^\d{4}-\d{2}-\d{2}$/D', $current) ? $current : null]];
            case OfficeDocumentColumn::TYPE_AMOUNT:
                return [MoneyType::class, $base + ['currency' => 'PHP', 'input' => 'string', 'scale' => 2, 'data' => is_numeric($current) ? $current : null, 'invalid_message' => 'Enter a valid amount in pesos.', 'attr' => ['inputmode' => 'decimal'], 'constraints' => [new Assert\Range(min: 0, max: 9999999999.99, notInRangeMessage: 'Enter an amount between 0 and 9,999,999,999.99.')]]];
            default:
                return [TextType::class, $base + ['data' => $current, 'constraints' => [new Assert\Length(max: 2000)], 'attr' => ['maxlength' => 2000]]];
        }
    }

    public function buildView(FormView $view, FormInterface $form, array $options): void
    {
        $attributes = $view->vars['attr'];
        $attributes['data-controller'] = trim(($attributes['data-controller'] ?? '').' office-document-identity');
        $attributes['data-action'] = trim(($attributes['data-action'] ?? '').' change@document->office-document-identity#update office-profile:changed@window->office-document-identity#profileChanged');
        $attributes['data-office-document-identity-actor-value'] = $form->getConfig()->getAttribute('actor_name');
        $attributes['data-office-document-identity-new-value'] = $form->getConfig()->getAttribute('new_record') ? 'true' : 'false';
        $view->vars['attr'] = $attributes;
        // A new row starts empty: the amount stays blank until the official types one.
        if (!$form->isSubmitted() && $form->getConfig()->getAttribute('new_record') && isset($view['amount'])) {
            $view['amount']->vars['value'] = '';
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => OfficeDocumentRecord::class, 'csrf_token_id' => 'office_document_record']);
    }
}
