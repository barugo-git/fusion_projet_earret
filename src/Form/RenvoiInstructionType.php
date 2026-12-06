<?php

namespace App\Form;

use App\Entity\RenvoiInstruction;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class RenvoiInstructionType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('dateDecision', DateType::class, [
                'label' => 'Date de la décision de renvoi',
                'widget' => 'single_text',
                'input' => 'datetime_immutable',
            ])
            ->add('demandePar', ChoiceType::class, [
                'label' => 'Renvoi demandé par',
                'choices' => RenvoiInstruction::DEMANDE_PAR,
                'expanded' => true,
                'placeholder' => false,
            ])
            ->add('piecesNonRecues', TextType::class, [
                'label' => 'Pièce(s) non reçue(s)',
                'help' => 'Par exemple : mémoire en défense du 12/10/2026.',
                'attr' => ['maxlength' => 255],
            ])
            ->add('motif', TextareaType::class, [
                'label' => 'Observations de la formation (facultatif)',
                'required' => false,
                'attr' => ['rows' => 3],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => RenvoiInstruction::class,
        ]);
    }
}
