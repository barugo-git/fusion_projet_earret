<?php

namespace App\Form;

use App\Entity\Instructions;
use Symfony\Component\Form\AbstractType;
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
                'label' => 'Délai (jours)',
                'help' => 'Le nouveau délai s\'applique aux mesures prescrites ensuite, pas aux mesures en cours.',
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
