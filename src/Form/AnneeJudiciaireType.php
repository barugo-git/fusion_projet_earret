<?php

namespace App\Form;

use App\Entity\AnneeJudiciaire;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class AnneeJudiciaireType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('dateRentree', DateType::class, [
                'label' => 'Date de la rentrée solennelle',
                'widget' => 'single_text',
                'input' => 'datetime_immutable',
                'help' => 'L\'année judiciaire commence ce jour et finit la veille de la rentrée suivante.',
            ])
            ->add('ordonnance', TextType::class, [
                'label' => 'Ordonnance fixant le calendrier des audiences',
                'required' => false,
                'help' => 'Facultatif : numéro et date de l\'ordonnance du Président de la Cour suprême.',
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => AnneeJudiciaire::class]);
    }
}
