<?php

namespace App\Service;

class CodeGenerator
{
    /**
     * Caractères des codes de suivi : majuscules et chiffres, sans ceux qu'on confond à l'oral ou à
     * la lecture (0/O, 1/I/L), pour que le greffe puisse dicter le code au téléphone.
     */
    private const ALPHABET_SUIVI = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    private const LONGUEUR_SUIVI = 8;

    public function Generator($longueur = 7)
    {
        $caracteres = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
        $code_aleatoire = '';
        for ($i = 0; $i < $longueur; $i++) {
            $code_aleatoire .= $caracteres[random_int(0, strlen($caracteres) - 1)];
        }

        return $code_aleatoire;
    }

    /** Code de suivi d'une partie : 8 caractères tirés au sort de façon sûre (random_int). */
    public function codeSuivi(): string
    {
        $code = '';
        for ($i = 0; $i < self::LONGUEUR_SUIVI; $i++) {
            $code .= self::ALPHABET_SUIVI[random_int(0, strlen(self::ALPHABET_SUIVI) - 1)];
        }

        return $code;
    }

    /** Saisie d'un code : espaces et tirets ignorés, casse indifférente. */
    public static function normaliser(string $saisie): string
    {
        return strtoupper(preg_replace('/[\s\-]+/', '', $saisie));
    }

    /** Affichage d'un code du nouveau format par groupes de quatre (ex. K7QM-4TRZ) ; les anciens codes restent tels quels. */
    public static function formater(?string $code): ?string
    {
        if ($code !== null && preg_match('/^[' . self::ALPHABET_SUIVI . ']{' . self::LONGUEUR_SUIVI . '}$/', $code)) {
            return substr($code, 0, 4) . '-' . substr($code, 4);
        }

        return $code;
    }
}
