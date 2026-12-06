<?php

namespace App\Twig;

use App\Entity\Acte;
use App\Entity\User;
use App\Repository\ActeRepository;
use App\Service\Actes\AutoriteSignature;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/** Menus : le greffier en chef et son intérimaire en fonction voient les actes à signer. */
class ActesExtension extends AbstractExtension
{
    private ?bool $peutSigner = null;

    public function __construct(
        private readonly Security $security,
        private readonly AutoriteSignature $autorite,
        private readonly ActeRepository $actes,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('peut_signer_actes', $this->peutSignerActes(...)),
            new TwigFunction('nombre_actes_a_signer', $this->nombreActesASigner(...)),
        ];
    }

    public function peutSignerActes(): bool
    {
        if ($this->peutSigner === null) {
            $user = $this->security->getUser();
            $this->peutSigner = $user instanceof User && $this->autorite->peutSigner($user);
        }

        return $this->peutSigner;
    }

    public function nombreActesASigner(): int
    {
        return $this->peutSignerActes() ? $this->actes->count(['statut' => Acte::STATUT_A_SIGNER]) : 0;
    }
}
