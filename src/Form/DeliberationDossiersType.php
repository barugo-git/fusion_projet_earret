<?php

namespace App\Form;

use App\Entity\DeliberationDossiers;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\LessThanOrEqual;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/** Mise en délibéré (ou prorogation du délibéré) : date de l'audience et date annoncée du prononcé. */
class DeliberationDossiersType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('datetime', DateType::class, [
                'label' => $options['prorogation'] ? 'Date de la décision de prorogation' : 'Date de l\'audience (mise en délibéré)',
                'widget' => 'single_text',
                'constraints' => [
                    new NotNull(message: 'Indiquez la date.'),
                    new LessThanOrEqual('today', message: 'Cette date ne peut pas être dans le futur.'),
                ],
            ])
            ->add('prononcePrevuLe', DateType::class, [
                'label' => 'Prononcé de l\'arrêt prévu le',
                'widget' => 'single_text',
                'input' => 'datetime_immutable',
                'help' => 'Date annoncée à l\'audience. La minute signée est à déposer dans les 7 jours suivant le prononcé (manuel 4.1.2, 4.3).',
                'constraints' => [new NotNull(message: 'Indiquez la date annoncée du prononcé.')],
            ])
            ->add('avisDeliberation', TextareaType::class, [
                'label' => 'Observations (facultatif)',
                'required' => false,
                'empty_data' => '',
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => DeliberationDossiers::class,
            'prorogation' => false,
            'constraints' => [new Callback(static function (DeliberationDossiers $d, ExecutionContextInterface $context): void {
                if ($d->getDatetime() && $d->getPrononcePrevuLe()
                    && $d->getPrononcePrevuLe() < \DateTimeImmutable::createFromInterface($d->getDatetime())->setTime(0, 0)) {
                    $context->buildViolation('Le prononcé ne peut pas précéder la mise en délibéré.')
                        ->atPath('prononcePrevuLe')->addViolation();
                }
            })],
        ]);
        $resolver->setAllowedTypes('prorogation', 'bool');
    }
}
