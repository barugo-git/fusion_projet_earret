<?php

namespace App\Form;

use App\Entity\Audience;
use App\Entity\Dossier;
use App\Entity\MesuresInstructions;
use Doctrine\ORM\EntityRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\Core\Type\TimeType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Security\Core\User\UserInterface;

class AudienceType extends  ApplicationType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        // Récupérer l'utilisateur connecté depuis les options du formulaire
        /** @var UserInterface|null $user */
        $user = $options['user'];
       // dd($user);
        $builder
            ->add('dateAudience',DateType::class,$this->getConfiguration('Date de programmation de l\'audience:','Saissez la date programmation de l\'audience',
                [
                    'widget' => 'single_text',
                ]))
            ->add('heureAudience',TimeType::class,$this->getConfiguration('Heure de programmation de l\'audience:','Saissez la date programmation de l\'audience',
                [
                    'input'  => 'datetime',
                    'widget' => 'choice',

                ]))
            ->add('dossiers', EntityType::class, [
                'class' => Dossier::class,
                'choice_label' =>'referenceDossier',
                'placeholder' => 'Sélectionner les dossiers à soumettre lors de l\'audience',
                'label' => 'Dossiers à soumettre lors de l\'audience',
                'query_builder' => function (EntityRepository $er) use ($user) {
                    if ($user) {
                        // Mise au rôle (manuel de procédures, partie IV) : le rapport est déposé et le
                        // Parquet général a rendu ses conclusions (intervention obligatoire, 4.1.1).
                        // - Chambre administrative (4.2) : les conclusions du PG suffisent.
                        // - Chambre judiciaire (4.3) : les conclusions doivent en plus avoir été
                        //   communiquées aux parties (mesure 'AVIS DEUX PARTIES' exécutée par le greffe).
                        // - Cassation en matière administrative (4.4.1) : jugée par la chambre administrative
                        //   mais selon la procédure de la chambre judiciaire, donc communication obligatoire.
                        // L'ancien état 'PRET POUR AUDIENCE' n'était posé nulle part : la liste restait vide.
                        $communicationFaite = 'SELECT m.id FROM ' . MesuresInstructions::class . ' m'
                            . ' WHERE m.dossier = d AND m.nature = :avisParties AND m.etat = :contacte';
                        $procedureJudiciaire = '(chambre.codeStructure = :cj OR objet.name = :cassation)';

                        return $er->createQueryBuilder('d')
                            ->innerJoin('d.userDossiers', 'ud')
                            ->innerJoin('d.structure', 'chambre')
                            ->leftJoin('d.objet', 'objet')
                            ->where('d.finMesuresInstruction = true')
                            ->andWhere('ud.user = :userId')
                            ->andWhere(
                                '(chambre.codeStructure = :ca AND (objet.id IS NULL OR objet.name <> :cassation) AND d.etatDossier IN (:etatsCA))'
                                // Procédure judiciaire : le rapport final suit la communication (4.3), il doit être déposé.
                                . ' OR (' . $procedureJudiciaire . ' AND d.etatDossier = :avisGreffe AND d.rapportCR IS NOT NULL AND EXISTS(' . $communicationFaite . '))'
                            )
                            ->setParameter('userId', $user->getId()->toBinary())
                            ->setParameter('ca', 'CA')
                            ->setParameter('cj', 'CJ')
                            ->setParameter('cassation', Dossier::OBJET_CASSATION)
                            ->setParameter('etatsCA', ['CONCLUSION DISPONIBLE', 'AVIS GREFFE'])
                            ->setParameter('avisGreffe', 'AVIS GREFFE')
                            ->setParameter('avisParties', Dossier::NATURE_COMMUNICATION_CONCLUSIONS)
                            ->setParameter('contacte', 'CONTACTE');
                    } else {
                        // Gérer le cas où l'utilisateur est null (peut-être une authentification requise)
                        return $er->createQueryBuilder('d')
                            ->where('1 = 0'); // Retourner une requête qui ne correspond à rien
                    }
                },
                'required' => false,
                'multiple' => true,
                'expanded' => true
            ])
            ->add('avisAudience',TextareaType::class,$this->getConfiguration('Avis d\'audience :','Saissez l\'avis de l\'audience',['required'=>false]))
            ->add('commentaire',TextareaType::class,$this->getConfiguration('Commentaire :','Saissez un commentaire sur l\audience',['required'=>false]))
//            ->add('dossiers',EntityType::class,[
//                'class' => Dossier::class,
//                'choice_label' =>'intituleObjet',
//                'placeholder'=>'Sélectionner la catégorie parente',
//                'required'=>false,
//                'multiple'=>true,
//                'expanded'=>true
//            ])
//            ->add('date')
//
//            ->add('dateDate')
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Audience::class,
            // Ajouter l'option 'user' pour passer l'utilisateur connecté
            'user' => null,
        ]);
    }
}
