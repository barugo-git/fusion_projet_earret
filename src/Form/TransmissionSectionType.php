<?php

namespace App\Form;

use App\Entity\Section;
use App\Entity\Structure;
use App\Entity\User;
use Doctrine\ORM\EntityRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\NotNull;

/**
 * Le président de chambre transmet un dossier ouvert à une section de sa chambre,
 * en désignant le président de section qui choisira le greffier et le rapporteur.
 * Il peut se désigner lui-même pour garder le dossier.
 */
class TransmissionSectionType extends ApplicationType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var Structure $chambre */
        $chambre = $options['chambre'];
        /** @var User $presidentChambre */
        $presidentChambre = $options['president_chambre'];

        $builder
            ->add('section', EntityType::class, [
                'class' => Section::class,
                'choice_label' => 'name',
                'placeholder' => 'Sélectionner la section',
                'label' => 'Section',
                'mapped' => false,
                'constraints' => [new NotNull(message: 'Choisissez une section.')],
                'query_builder' => fn (EntityRepository $er) => $er->createQueryBuilder('s')
                    ->where('s.structure = :chambre')
                    ->setParameter('chambre', $chambre->getId()->toBinary())
                    ->orderBy('s.name', 'ASC'),
            ])
            ->add('president', EntityType::class, [
                'class' => User::class,
                'label' => 'Président de section désigné',
                // Non mappé : sinon la validation du formulaire racine applique au président choisi
                // toutes les règles de l'entité User (ex. téléphone obligatoire) et bloque la transmission.
                'mapped' => false,
                'placeholder' => 'Sélectionner le président de section',
                'constraints' => [new NotNull(message: 'Choisissez le président de section.')],
                'query_builder' => fn (EntityRepository $er) => $er->createQueryBuilder('u')
                    ->where('u.structure = :chambre AND u.roles LIKE :role AND u.actif = true')
                    ->orWhere('u.id = :moi')
                    ->setParameter('chambre', $chambre->getId()->toBinary())
                    ->setParameter('role', '%"ROLE_PRESIDENT_DE_SECTION"%')
                    ->setParameter('moi', $presidentChambre->getId()->toBinary())
                    ->orderBy('u.nom', 'ASC'),
                'choice_label' => function (User $user) use ($presidentChambre): string {
                    if ($user->getId()->equals($presidentChambre->getId())) {
                        return 'Moi-même (je garde le dossier)';
                    }
                    $section = $user->getSections(); // relation ManyToOne malgré son nom au pluriel

                    return $user->getUserInformations() . ($section ? ' — ' . $section->getName() : '');
                },
            ])
            ->add('annotation', TextareaType::class, [
                'label' => 'Annotation',
                'mapped' => false,
                'required' => false,
                'attr' => ['rows' => 3, 'placeholder' => 'Annotation du dossier (facultatif)'],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setRequired(['chambre', 'president_chambre']);
        $resolver->setAllowedTypes('chambre', Structure::class);
        $resolver->setAllowedTypes('president_chambre', User::class);
    }
}
