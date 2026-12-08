<?php

namespace App\Security;

use App\Entity\Dossier;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Accès des parties (sans compte) à leur dossier, ouvert par la saisie d'un code de suivi valide
 * sur la page de suivi et conservé en session.
 *
 * Avant : les pages publiques de dépôt (consignation, mémoire ampliatif) acceptaient un dépôt de
 * quiconque connaissait l'adresse, et la page de suivi s'ouvrait aussi avec la référence du dossier,
 * qui est publique.
 */
class AccesPartie
{
    public const REQUERANT = 'requerant';
    public const DEFENDEUR = 'defendeur';

    private const CLE_SESSION = 'acces_partie';
    private const ESSAIS_MAX = 10;
    private const FENETRE_SECONDES = 900;

    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly CacheItemPoolInterface $cache,
    ) {
    }

    public function ouvrir(Dossier $dossier, string $qualite): void
    {
        $session = $this->requestStack->getSession();
        $acces = $session->get(self::CLE_SESSION, []);
        $acces[(string) $dossier->getId()] = $qualite;
        $session->set(self::CLE_SESSION, $acces);
    }

    /** Qualité (requérant, défendeur) sous laquelle la session accède au dossier, ou null. */
    public function qualite(Dossier $dossier): ?string
    {
        $session = $this->requestStack->getSession();

        return $session->get(self::CLE_SESSION, [])[(string) $dossier->getId()] ?? null;
    }

    /** @return list<string> identifiants des dossiers que la session a ouverts avec un code de suivi */
    public function dossiersOuverts(): array
    {
        $requete = $this->requestStack->getCurrentRequest();
        if (!$requete?->hasPreviousSession()) {
            return [];
        }

        return array_map('strval', array_keys($requete->getSession()->get(self::CLE_SESSION, [])));
    }

    /** Freine l'essai de codes au hasard : au plus 10 codes erronés par adresse IP et par quart d'heure. */
    public function tropDEssais(): bool
    {
        return ($this->compteur()->get()['echecs'] ?? 0) >= self::ESSAIS_MAX;
    }

    public function noterEchec(): void
    {
        $item = $this->compteur();
        $valeur = $item->get() ?? ['echecs' => 0, 'debut' => time()];
        $valeur['echecs']++;
        $item->set($valeur);
        // L'échéance est fixée à chaque enregistrement, sinon le cache la perdrait.
        $item->expiresAt((new \DateTimeImmutable())->setTimestamp($valeur['debut'] + self::FENETRE_SECONDES));
        $this->cache->save($item);
    }

    private function compteur(): \Psr\Cache\CacheItemInterface
    {
        $ip = $this->requestStack->getCurrentRequest()?->getClientIp() ?? 'inconnue';

        return $this->cache->getItem('acces_partie_echecs_' . hash('sha256', $ip));
    }
}
