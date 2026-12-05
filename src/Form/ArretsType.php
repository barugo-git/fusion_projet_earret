<?php

namespace App\Form;

use App\Entity\Arrets;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class ArretsType extends ApplicationType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('numArret', TextType::class, $this->getConfiguration('Le numéro de l\'arrêt:', 'Entrez le munero de l\'arrêt'))

            ->add('dateArret', DateType::class, $this->getConfiguration('Date de l\'arrêt:', 'Saissez la date d\'arrêt',
                [
                    'widget' => 'single_text',
                ]))
            ->add('type', ChoiceType::class, $this->getConfiguration("La nature de l'arrêt:", "Séléctioonez la nature de l'arrets ",
                ['choices' => [
                    // La valeur enregistrée est le libellé lui-même (avant : 'moral' ou 'physique' pour tous les types).
                    "Affaire classée" => "Affaire classée",
                    "Arrêt d'incompétence" => "Arrêt d'incompétence",
                    "Arrêt d'irrecevabilité" => "Arrêt d'irrecevabilité",
                    "Arrêt de cassation" => "Arrêt de cassation",
                    "Arrêt de déchéance" => "Arrêt de déchéance",
                    "Arrêt de désistement" => "Arrêt de désistement",
                    "Arrêt en rectification" => "Arrêt en rectification",
                    "Arrêt de forclusion" => "Arrêt de forclusion",
                    "Arrêt sans objet" => "Arrêt sans objet",
                    "Arrêt d'annulation" => "Arrêt d'annulation",
                    "Arrêt de condamnation" => "Arrêt de condamnation",
                    "Arrêt de mise en demeure" => "Arrêt de mise en demeure",
                    "Arrêt de plein contentieux" => "Arrêt de plein contentieux",
                    "Arrêt de rejet" => "Arrêt de rejet",
                    "Contentieux électoral" => "Contentieux électoral",
                    "Cour incompétente" => "Cour incompétente",
                    "Ordonnance PCA" => "Ordonnance PCA",
                    "Ordonnance PCJ" => "Ordonnance PCJ",
                    "Ordonnance PCS" => "Ordonnance PCS",
                    "Reclassement" => "Reclassement",
                    "Recours à condamnation" => "Recours à condamnation",
                    "Recours en annulation" => "Recours en annulation",
                    "Recours en reconstitution" => "Recours en reconstitution",
                ],
                    'placeholder'=>'Choisissez la nature l\'arrêt'
                ]))

            ->add('titrage')
            ->add('resume', TextareaType::class, $this->getConfiguration("Résume de l'arrêt", "Saissez le résumé de l'arrêt", ['required' => true]))
            ->add('commentaire', TextareaType::class, $this->getConfiguration("Commentaires sur l'arrêt", "Saissez un commentaire sur l'arrets", ['required' => false]))
           ->add('arret_file', FileType::class, [
                'label' => 'Charger l\'arrêt',
                'multiple' => false,
                'mapped' => false,
                'required' => false

            ])
            ->add('forclusion_file', FileType::class, [
                'label' => 'Charger la forclusion',
                'multiple' => false,
                'mapped' => false,
                'required' => false

            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Arrets::class,
        ]);
    }
}
