<?php

namespace App\Form;

use App\Entity\AffecterSection;
use App\Entity\Structure;
use App\Entity\User;
use Doctrine\ORM\EntityRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\NotNull;

/**
 * Le président de section (ou le président de chambre qui a gardé le dossier)
 * choisit le greffier et le conseiller rapporteur parmi les membres de la chambre.
 */
class AffectationGreffierRapporteurType extends ApplicationType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var Structure $chambre */
        $chambre = $options['chambre'];

        $membres = fn (string $titre) => fn (EntityRepository $er) => $er->createQueryBuilder('u')
            ->where('u.titre = :titre')
            ->andWhere('u.structure = :chambre')
            // Un compte désactivé ne peut plus se connecter : il ne doit pas recevoir de dossier.
            ->andWhere('u.actif = true')
            ->setParameter('titre', $titre)
            ->setParameter('chambre', $chambre->getId()->toBinary())
            ->orderBy('u.nom', 'ASC');

        $builder
            ->add('conseillerRapporteur', EntityType::class, [
                'class' => User::class,
                'choice_label' => 'userInformations',
                'placeholder' => 'Choisissez le conseiller rapporteur',
                'label' => 'Conseiller rapporteur',
                'constraints' => [new NotNull(message: 'Choisissez le conseiller rapporteur.')],
                'query_builder' => $membres('CONSEILLER'),
            ])
            ->add('greffier', EntityType::class, [
                'class' => User::class,
                'choice_label' => 'userInformations',
                'placeholder' => 'Choisissez le greffier',
                'label' => 'Greffier',
                'constraints' => [new NotNull(message: 'Choisissez le greffier.')],
                'query_builder' => $membres('GREFFIER'),
            ])
            ->add('Motif', TextareaType::class, [
                'label' => 'Annotation',
                'required' => false,
                'attr' => ['rows' => 3, 'placeholder' => 'Annotation (facultatif)'],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => AffecterSection::class]);
        $resolver->setRequired('chambre');
        $resolver->setAllowedTypes('chambre', Structure::class);
    }
}
