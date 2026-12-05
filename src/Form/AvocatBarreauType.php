<?php

namespace App\Form;

use App\Entity\AvocatBarreau;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class AvocatBarreauType extends ApplicationType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('numeroInscription', TextType::class, $this->getConfiguration('N° d\'inscription au tableau', 'Ex. : 123', ['required' => false]))
            ->add('nom', TextType::class, $this->getConfiguration('Nom', 'Nom de famille'))
            ->add('prenoms', TextType::class, $this->getConfiguration('Prénoms', 'Prénoms', ['required' => false]))
            ->add('cabinet', TextType::class, $this->getConfiguration('Cabinet', 'Nom du cabinet ou de la SCP', ['required' => false]))
            ->add('email', EmailType::class, $this->getConfiguration('Email', 'adresse@exemple.bj', ['required' => false]))
            ->add('telephone', TextType::class, $this->getConfiguration('Téléphone', '+229 …', ['required' => false]))
            ->add('adresse', TextType::class, $this->getConfiguration('Adresse', 'Adresse du cabinet', ['required' => false]))
            ->add('actif', CheckboxType::class, [
                'label' => 'Inscrit au tableau (proposé au dépôt des recours)',
                'required' => false,
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => AvocatBarreau::class]);
    }
}
