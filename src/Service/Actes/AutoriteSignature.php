<?php

namespace App\Service\Actes;

use App\Entity\DelegationSignature;
use App\Entity\User;
use App\Repository\DelegationSignatureRepository;
use App\Repository\SignatureUtilisateurRepository;
use App\Repository\UserRepository;

/**
 * Qui signe les actes du greffe : le greffier en chef, ou le greffier qu'il a désigné comme intérimaire
 * pour la période en cours. Les rôles sont lus sur le compte lui-même (pas via la hiérarchie des rôles) :
 * un administrateur ne signe pas à la place du greffier en chef.
 */
class AutoriteSignature
{
    public const ROLE_GEC = 'ROLE_GREFFIER_EN_CHEF';

    public function __construct(
        private readonly DelegationSignatureRepository $delegations,
        private readonly SignatureUtilisateurRepository $signatures,
        private readonly UserRepository $users,
    ) {
    }

    public static function estGreffierEnChef(?User $user): bool
    {
        return $user !== null && \in_array(self::ROLE_GEC, $user->getRoles(), true);
    }

    public function interimEnVigueur(User $user): ?DelegationSignature
    {
        return $this->delegations->enVigueurPour($user);
    }

    public function peutSigner(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        return self::estGreffierEnChef($user) || $this->interimEnVigueur($user) !== null;
    }

    /**
     * Mention de signature : la qualité (au-dessus de la signature) et le nom (en dessous), séparés par un saut
     * de ligne, comme sur les actes papier : « Le Greffier en chef, » … « Calixte A. DOSSOU-KOKO ».
     */
    public function mention(User $signataire): string
    {
        $nom = trim((string) $signataire->getFullName());
        if (self::estGreffierEnChef($signataire)) {
            return "Le Greffier en chef,\n" . $nom;
        }

        return "Pour le Greffier en chef, P.O.\n" . $nom;
    }

    /**
     * Cachet du greffe : celui déposé par le greffier en chef qui a désigné l'intérimaire, à défaut par
     * n'importe quel greffier en chef. Chemin relatif dans le stockage privé.
     */
    public function cachet(User $signataire): ?string
    {
        $candidats = [];
        if (self::estGreffierEnChef($signataire)) {
            $candidats[] = $signataire;
        }
        if ($interim = $this->interimEnVigueur($signataire)) {
            $candidats[] = $interim->getDelegant();
        }
        foreach ($this->users->findAll() as $user) {
            if (self::estGreffierEnChef($user)) {
                $candidats[] = $user;
            }
        }
        foreach ($candidats as $user) {
            $cachet = $this->signatures->pour($user)?->getCachetFichier();
            if ($cachet) {
                return $cachet;
            }
        }

        return null;
    }

    /** Ce qui manque au signataire pour signer (message affichable), ou null. */
    public function manque(User $signataire): ?string
    {
        if (!$this->peutSigner($signataire)) {
            return 'Seuls le greffier en chef et son intérimaire en fonction signent les actes du greffe.';
        }
        if (!$this->signatures->pour($signataire)?->getSignatureFichier()) {
            return 'Déposez d\'abord l\'image de votre signature (menu « Ma signature »).';
        }
        if (!$this->cachet($signataire)) {
            return 'Le cachet du greffe n\'a pas encore été déposé par le greffier en chef (menu « Ma signature »).';
        }

        return null;
    }
}
