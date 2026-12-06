<?php

namespace App\Controller;

use App\Entity\User;
use App\Repository\AnneeJudiciaireRepository;
use App\Security\Profils;
use App\Service\Statistiques\AnneesJudiciaires;
use App\Service\Statistiques\Perimetre;
use App\Service\Statistiques\TableauDeBord;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

class IndexController extends AbstractController
{
    /**
     * Tableau de bord selon le rôle : chaque profil métier voit les dossiers de son périmètre, sur l'année judiciaire
     * (de rentrée solennelle à rentrée solennelle), avec les délais comparés au manuel de procédures.
     * L'administrateur voit l'état des comptes, sans donnée juridictionnelle.
     */
    #[Route(path: '/dashboard', name: 'app_index')]
    public function index(Request $request, #[CurrentUser] User $user, AnneesJudiciaires $annees, TableauDeBord $tableauDeBord,
                          Connection $db, AnneeJudiciaireRepository $anneeJudiciaireRepository): Response
    {
        if ($perimetre = Perimetre::pour($user)) {
            $periode = $annees->choisir($request->query->get('annee'));

            return $this->render('tableau_de_bord/index.html.twig', [
                'perimetre' => $perimetre,
                'periode' => $periode,
                'periodes' => $annees->periodes(),
                'stats' => $tableauDeBord->calculer($perimetre, $periode),
            ]);
        }

        if (!$this->isGranted('ROLE_SUPER_ADMIN')) {
            return $this->render('tableau_de_bord/sans_perimetre.html.twig');
        }

        $comptes = $db->fetchAssociative(
            'SELECT COUNT(*) total, SUM(actif = 1) actifs, SUM(actif = 1 AND last_login IS NULL) jamais_connectes,
                    SUM(actif = 1 AND last_login < NOW() - INTERVAL 90 DAY) sans_connexion_90j
               FROM user'
        );
        $parProfil = [];
        foreach ($db->fetchAllAssociative('SELECT roles, actif FROM user') as $ligne) {
            $roles = array_diff(json_decode($ligne['roles'], true) ?: [], ['ROLE_USER']) ?: ['(aucun rôle)'];
            foreach ($roles as $role) {
                $libelle = $role === '(aucun rôle)' ? 'Aucun rôle' : Profils::libelle($role);
                $parProfil[$libelle] ??= ['profil' => $libelle, 'actifs' => 0, 'inactifs' => 0];
                ++$parProfil[$libelle][$ligne['actif'] ? 'actifs' : 'inactifs'];
            }
        }
        ksort($parProfil);

        return $this->render('tableau_de_bord/admin.html.twig', [
            'comptes' => array_map('intval', $comptes),
            'par_profil' => array_values($parProfil),
            'annees' => $anneeJudiciaireRepository->toutes(),
        ]);
    }
}
