<?php

namespace App\Form;

use App\Entity\AvocatBarreau;
use App\Entity\ConseillerPartie;
use App\Repository\AvocatBarreauRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;

class ConseillerPartieType extends  ApplicationType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            // Annuaire du barreau : le libellé ne montre que le nom et le cabinet (page publique),
            // les coordonnées sont recopiées côté serveur.
            ->add('avocatBarreau', EntityType::class, [
                'class' => AvocatBarreau::class,
                'label' => 'Avocat (annuaire du barreau)',
                'required' => false,
                'placeholder' => '— Avocat non listé : saisir ses coordonnées —',
                'choice_label' => 'libelle',
                'query_builder' => fn (AvocatBarreauRepository $repository) => $repository->actifsQueryBuilder(),
                'attr' => ['class' => 'form-select avocat-annuaire'],
            ])
            ->add('nomCabinet',TextType::class,$this->getConfiguration('Nom du cabinet du conseil :','Saisissez du cabinet ',['required'=>false]))
            ->add('nomAvocat',TextType::class,$this->getConfiguration('Nom du conseil :','Saisissez le nom du conseil ',['required'=>false]))
            ->add('prenomAvocat',TextType::class,$this->getConfiguration('Prénom du conseil  :','Saisissez le prenom du conseil ',['required'=>false]))
            ->add('telephone',TextType::class,$this->getConfiguration('Téléphone du conseil  :','Saisissez le numéro de téléphone du conseil ',['required'=>false]))
            ->add('email',TextType::class,$this->getConfiguration('Email du conseil  :','Saisissez le prenom du conseil ',['required'=>false]))
            ->add('adresseAvocat',TextType::class,$this->getConfiguration('Adresse du conseil  :','Saisissez l\'adresse du conseil ',['required'=>false]))
            // Après la saisie : un avocat choisi dans l'annuaire remplace les champs libres.
            ->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event) {
                $conseiller = $event->getData();
                if ($conseiller instanceof ConseillerPartie) {
                    $conseiller->appliquerAnnuaire();
                }
            })
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => ConseillerPartie::class,
        ]);
    }
}
