<?php

namespace App\Form;

use App\Entity\Dossier;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Constraints\NotNull;

/** Dépôt du mémoire en défense : par le greffe (date de dépôt saisie) ou par le défendeur en ligne (date du jour). */
class MemoireEnDefenseDossierType extends ApplicationType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        if ($options['greffe']) {
            $builder->add('dateMemoireEnDefense', DateType::class, $this->getConfiguration(
                'Date de dépôt du mémoire en défense',
                'Saisissez la date de dépôt du mémoire',
                ['widget' => 'single_text'],
            ));
        }
        $builder->add('document', FileType::class, [
            'label' => 'Mémoire en défense (PDF, 5 Mo au plus)',
            'multiple' => false,
            'mapped' => false,
            'required' => true,
            'constraints' => [
                new NotNull(['message' => 'Joignez le mémoire en défense.']),
                new File([
                    'maxSize' => '5M',
                    'mimeTypes' => ['application/pdf', 'application/x-pdf'],
                    'mimeTypesMessage' => 'Le mémoire doit être un fichier PDF.',
                ]),
            ],
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Dossier::class,
            'greffe' => true,
        ]);
        $resolver->setAllowedTypes('greffe', 'bool');
    }
}
