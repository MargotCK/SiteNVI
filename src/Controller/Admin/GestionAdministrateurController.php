<?php

namespace App\Controller\Admin;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use App\Repository\UserRepository;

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
}
