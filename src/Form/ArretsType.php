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
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Constraints\NotNull;

class ArretsType extends ApplicationType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('numArret', TextType::class, $this->getConfiguration('Le numéro de l\'arrêt:', 'Entrez le munero de l\'arrêt'))

            // Point de départ du délai de notification (15 jours).
            ->add('dateArret', DateType::class, $this->getConfiguration('Date de l\'arrêt:', 'Saissez la date d\'arrêt',
                [
                    'widget' => 'single_text',
                    'constraints' => [new NotNull(message: 'Indiquez la date de l\'arrêt.')],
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
            // L'arrêt est notifié aux parties dès son dépôt : le fichier est obligatoire (il manquait souvent).
            ->add('arret_file', FileType::class, [
                'label' => 'Arrêt signé (PDF)',
                'mapped' => false,
                'required' => true,
                'constraints' => [
                    new NotNull(message: 'Joignez l\'arrêt signé.'),
                    new File(maxSize: '20M', mimeTypes: ['application/pdf'], mimeTypesMessage: 'L\'arrêt doit être un fichier PDF.'),
                ],
            ])
            ->add('forclusion_file', FileType::class, [
                'label' => 'Forclusion (PDF, facultatif)',
                'mapped' => false,
                'required' => false,
                'constraints' => [
                    new File(maxSize: '20M', mimeTypes: ['application/pdf'], mimeTypesMessage: 'La forclusion doit être un fichier PDF.'),
                ],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Arrets::class,
        ]);
    }
}
