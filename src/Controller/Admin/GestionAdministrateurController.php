<?php

namespace App\Controller\Admin;

use App\Entity\User;
use App\Form\AdministrateurType;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_SUPER_ADMIN')]
#[Route('/admin/gestion-administrateurs', name: 'app_admin_gestion_')]
final class GestionAdministrateurController extends AbstractController
{
    #[Route('', name: 'index', methods: ['GET'])]
    public function index(UserRepository $userRepository): Response
    {
        $utilisateurs = $userRepository->findAll();

        $administrateurs = array_filter(
            $utilisateurs,
            fn ($user) =>
                in_array('ROLE_ADMIN', $user->getRoles(), true)
                || in_array('ROLE_SUPER_ADMIN', $user->getRoles(), true)
        );

        return $this->render('admin/gestion_administrateur/index.html.twig', [
            'administrateurs' => $administrateurs,
        ]);
    }

    
    #[Route('/ajouter', name: 'ajouter', methods: ['GET', 'POST'])]
    public function ajouter(
        Request $request,
        EntityManagerInterface $entityManager,
        UserPasswordHasherInterface $passwordHasher,
        UserRepository $userRepository
    ): Response {
        $administrateur = new User();

        $form = $this->createForm(
            AdministrateurType::class,
            $administrateur
        );

        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {

            // Vérifier que l'email n'est pas déjà utilisé
            $email = $administrateur->getEmail();

            $utilisateurExistant = $userRepository->findOneBy([
                'email' => $email,
            ]);

            if ($utilisateurExistant !== null) {
                $this->addFlash(
                    'danger',
                    'Cette adresse email est déjà utilisée.'
                );
            } else {

                // Attribuer le rôle Admin
                $administrateur->setRoles(['ROLE_ADMIN']);

                // Activer le compte
                $administrateur->setActif(true);

                // Date de création automatique
                $administrateur->setDateCreation(
                    new \DateTimeImmutable()
                );

                // Hacher le mot de passe
                $plainPassword = $form
                    ->get('plainPassword')
                    ->getData();

                $hashedPassword = $passwordHasher->hashPassword(
                    $administrateur,
                    $plainPassword
                );

                $administrateur->setPassword($hashedPassword);

                // Enregistrer dans MySQL
                $entityManager->persist($administrateur);
                $entityManager->flush();

                $this->addFlash(
                    'success',
                    'Administrateur ajouté avec succès.'
                );

                return $this->redirectToRoute(
                    'app_admin_gestion_index'
                );
            }
        }

        return $this->render(
            'admin/gestion_administrateur/ajouter.html.twig',
            [
                'form' => $form->createView(),
            ]
        );
    }
    
    #[Route('/{id}/changer-statut', name: 'changer_statut', methods: ['POST'])]
    public function changerStatut(
        User $administrateur,
        Request $request,
        EntityManagerInterface $entityManager
    ): Response {
        // Vérifier le jeton CSRF
        if (!$this->isCsrfTokenValid(
            'changer_statut_' . $administrateur->getId(),
            $request->getPayload()->getString('_token')
        )) {
            throw $this->createAccessDeniedException(
                'Jeton de sécurité invalide.'
            );
        }

        // Empêcher la modification de son propre statut
        if ($this->getUser() === $administrateur) {
            throw $this->createAccessDeniedException(
                'Vous ne pouvez pas désactiver votre propre compte.'
            );
        }

        // Protéger les comptes Super Admin
        if (in_array(
            'ROLE_SUPER_ADMIN',
            $administrateur->getRoles(),
            true
        )) {
            throw $this->createAccessDeniedException(
                'Le statut d’un Super Admin ne peut pas être modifié ici.'
            );
        }

        // Vérifier que le compte appartient à un administrateur
        if (!in_array(
            'ROLE_ADMIN',
            $administrateur->getRoles(),
            true
        )) {
            throw $this->createNotFoundException(
                'Administrateur introuvable.'
            );
        }

        // Inverser le statut actuel
        $administrateur->setActif(
            !$administrateur->isActif()
        );

        $administrateur->setDateModification(
            new \DateTime()
        );

        // Enregistrer dans MySQL
        $entityManager->flush();

        $this->addFlash(
            'success',
            'Le statut de l’administrateur a été mis à jour.'
        );

        return $this->redirectToRoute(
            'app_admin_gestion_index'
        );
    }
}
