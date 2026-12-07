<?php

namespace App\Form;

use App\Entity\Instructions;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class InstructionsType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var Instructions|null $instruction */
        $instruction = $options['data'] ?? null;
        $systeme = $instruction?->isSysteme() ?? false;

        $builder
            // Mesure enchaînée par la plateforme : le libellé est sa clé, il ne se modifie pas.
            ->add('libelle', null, [
                'disabled' => $systeme,
                'help' => $systeme ? 'Mesure utilisée par la plateforme : seuls le délai et l\'activation se modifient.' : null,
            ])
            ->add('delais', null, [
                'label' => 'Délai',
                'help' => 'Le nouveau délai s\'applique aux mesures prescrites ensuite, pas aux mesures en cours.',
            ])
            ->add('uniteDelai', ChoiceType::class, [
                'label' => 'Unité du délai',
                'choices' => ['Jours' => Instructions::UNITE_JOURS, 'Mois du calendrier' => Instructions::UNITE_MOIS],
                'help' => 'En mois, le délai expire le même quantième du mois d\'arrivée (6 décembre + 2 mois = 6 février).',
            ])
            ->add('active')
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Instructions::class,
        ]);
    }
}
