<?php

namespace App\Command;

use App\Service\FichiersTeleverses;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Déplace les fichiers téléversés de public/uploads (adresse directe, sans contrôle) vers le stockage privé
 * (var/uploads), en gardant les sous-dossiers. À lancer une fois au déploiement de la protection des fichiers.
 * Restent publics : le logo (public/uploads/logo.jpg) et les photos de profil (public/uploads/profile_photos).
 * Sans --executer, la commande affiche seulement ce qu'elle ferait. Elle ne remplace jamais un fichier existant.
 */
#[AsCommand(name: 'app:fichiers:proteger', description: 'Déplace les fichiers téléversés de public/uploads vers le stockage privé')]
class ProtegerFichiersCommand extends Command
{
    private const RESTENT_PUBLICS = ['logo.jpg'];

    public function __construct(
        #[Autowire('%kernel.project_dir%/public/uploads')]
        private readonly string $source,
        #[Autowire('%upload_directory%')]
        private readonly string $destination,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('executer', null, InputOption::VALUE_NONE, 'Déplacer réellement les fichiers (sinon : simulation)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $executer = (bool) $input->getOption('executer');
        if (realpath($this->source) !== false && realpath($this->source) === realpath($this->destination)) {
            $io->error('Le stockage privé (upload_directory) pointe encore vers public/uploads : rien à faire.');

            return Command::FAILURE;
        }
        $io->title($executer ? 'Déplacement des fichiers vers le stockage privé' : 'Simulation (ajoutez --executer pour déplacer)');
        $io->text(['De : ' . $this->source, 'Vers : ' . $this->destination]);

        $deplaces = $existants = $erreurs = 0;
        foreach (FichiersTeleverses::SOUS_DOSSIERS as $sousDossier) {
            $de = $this->source . ($sousDossier === '' ? '' : '/' . $sousDossier);
            $vers = $this->destination . ($sousDossier === '' ? '' : '/' . $sousDossier);
            if (!is_dir($de)) {
                continue;
            }
            foreach (new \DirectoryIterator($de) as $fichier) {
                if (!$fichier->isFile() || ($sousDossier === '' && in_array($fichier->getFilename(), self::RESTENT_PUBLICS, true))) {
                    continue;
                }
                $relatif = ($sousDossier === '' ? '' : $sousDossier . '/') . $fichier->getFilename();
                if (file_exists($vers . '/' . $fichier->getFilename())) {
                    $io->warning('Déjà présent dans le stockage privé, laissé en place : ' . $relatif);
                    ++$existants;
                    continue;
                }
                if (!$executer) {
                    $io->writeln('  à déplacer : ' . $relatif);
                    ++$deplaces;
                    continue;
                }
                if ((!is_dir($vers) && !mkdir($vers, 0750, true) && !is_dir($vers)) || !rename($fichier->getPathname(), $vers . '/' . $fichier->getFilename())) {
                    $io->error('Échec du déplacement : ' . $relatif);
                    ++$erreurs;
                    continue;
                }
                ++$deplaces;
            }
        }

        $io->success(sprintf('%d fichier(s) %s, %d déjà présent(s), %d erreur(s).', $deplaces, $executer ? 'déplacé(s)' : 'à déplacer', $existants, $erreurs));

        return $erreurs ? Command::FAILURE : Command::SUCCESS;
    }
}
