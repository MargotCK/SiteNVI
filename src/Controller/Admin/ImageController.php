<?php

namespace App\Controller\Admin;

use App\Entity\Image;
use App\Form\ImageEditType;
use App\Form\ImageUploadType;
use App\Repository\ImageRepository;
use App\Service\CloudinaryUploader;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/admin/images')]
class ImageController extends AbstractController
{
    #[Route('/', name: 'app_admin_image_index')]
    public function index(ImageRepository $imageRepository): Response
    {
        return $this->render('admin/image/index.html.twig', [
            'images' => $imageRepository->findBy(
                ['archive' => false],
                ['id' => 'DESC']
            ),
        ]);
    }

    #[Route('/archives', name: 'app_admin_image_archives', methods: ['GET'])]
    public function archives(ImageRepository $imageRepository): Response
    {
        return $this->render('admin/image/archives.html.twig', [
            'images' => $imageRepository->findBy(
                ['archive' => true],
                ['id' => 'DESC']
            ),
        ]);
    }

    #[Route('/new', name: 'app_admin_image_new')]
    public function new(
        Request $request,
        CloudinaryUploader $cloudinaryUploader,
        EntityManagerInterface $entityManager
    ): Response {
        $form = $this->createForm(ImageUploadType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $uploadedFile = $form->get('fichier')->getData();

            $result = $cloudinaryUploader->upload(
                $uploadedFile->getPathname(),
                'sitenvi/images'
            );

            $image = new Image();
            $image->setNomFichier($uploadedFile->getClientOriginalName());
            $image->setChemin($result['url']);
            $image->setPublicId($result['publicId']);
            $image->setTexteAlternatif(
                $form->get('texteAlternatif')->getData()
            );
            $image->setDateUpload(new \DateTimeImmutable());
            $image->setArchive(false);

            $entityManager->persist($image);
            $entityManager->flush();

            $this->addFlash('success', 'Image envoyée avec succès.');

            return $this->redirectToRoute('app_admin_image_index');
        }

        return $this->render('admin/image/new.html.twig', [
            'form' => $form,
        ]);
    }

    #[Route('/{id}/edit', name: 'app_admin_image_edit', methods: ['GET', 'POST'])]
    public function edit(
        Image $image,
        Request $request,
        EntityManagerInterface $entityManager
    ): Response {
        $form = $this->createForm(ImageEditType::class, $image);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $entityManager->flush();

            $this->addFlash(
                'success',
                'Texte alternatif modifié avec succès.'
            );

            return $this->redirectToRoute(
                $image->isArchive()
                    ? 'app_admin_image_archives'
                    : 'app_admin_image_index'
            );
        }

        return $this->render('admin/image/edit.html.twig', [
            'image' => $image,
            'form' => $form,
        ]);
    }

    #[Route('/{id}/delete', name: 'app_admin_image_delete', methods: ['POST'])]
    public function delete(
        Image $image,
        Request $request,
        CloudinaryUploader $cloudinaryUploader,
        EntityManagerInterface $entityManager,
        LoggerInterface $logger
    ): Response {
        // Retour vers la page d'origine
        $redirectRoute = $image->isArchive()
            ? 'app_admin_image_archives'
            : 'app_admin_image_index';

        // Protection CSRF
        if (!$this->isCsrfTokenValid(
            'delete_image_' . $image->getId(),
            $request->request->get('_token')
        )) {
            throw $this->createAccessDeniedException(
                'Jeton de sécurité invalide.'
            );
        }

        // Protection permanente de l'image Boutique
        if (
            $image->getNomFichier() ===
            'nous-vous-iles-boutiques-en-ligne-livres-poupees-madras.png'
        ) {
            $this->addFlash(
                'danger',
                'Impossible de supprimer cette image : elle est protégée sur la page Boutique.'
            );

            return $this->redirectToRoute($redirectRoute);
        }

        // Vérification des relations Doctrine
        if (
            !$image->getOffres()->isEmpty() ||
            !$image->getContenuEditorials()->isEmpty() ||
            !$image->getCarrousels()->isEmpty()
        ) {
            $this->addFlash(
                'danger',
                'Impossible de supprimer cette image : elle est encore utilisée sur le site.'
            );

            return $this->redirectToRoute($redirectRoute);
        }

        // Vérification de l'identifiant Cloudinary
        $publicId = $image->getPublicId();

        if ($publicId === null || trim($publicId) === '') {
            $this->addFlash(
                'danger',
                'Impossible de supprimer cette image : identifiant Cloudinary manquant.'
            );

            return $this->redirectToRoute($redirectRoute);
        }

        $imageId = $image->getId();
        $nomFichier = $image->getNomFichier();

        // Journalisation avant suppression
        $logger->warning(
            'Début suppression définitive image NVI',
            [
                'image_id' => $imageId,
                'nom_fichier' => $nomFichier,
                'cloudinary_public_id' => $publicId,
            ]
        );

        // Suppression sur Cloudinary
        try {
            $suppressionCloudinary = $cloudinaryUploader->delete($publicId);

            if (!$suppressionCloudinary) {
                $logger->error(
                    'Suppression Cloudinary non confirmée',
                    [
                        'image_id' => $imageId,
                        'public_id' => $publicId,
                    ]
                );

                $this->addFlash(
                    'danger',
                    'La suppression Cloudinary n’a pas été confirmée. Aucune suppression en base n’a été demandée.'
                );

                return $this->redirectToRoute($redirectRoute);
            }
        } catch (\Throwable $exception) {
            $logger->error(
                'Erreur lors de la suppression Cloudinary',
                [
                    'image_id' => $imageId,
                    'public_id' => $publicId,
                    'exception' => $exception,
                ]
            );

            $this->addFlash(
                'danger',
                'Erreur Cloudinary. Vérifiez les journaux avant de réessayer.'
            );

            return $this->redirectToRoute($redirectRoute);
        }

        // Suppression de l'enregistrement Doctrine
        try {
            $entityManager->remove($image);
            $entityManager->flush();
        } catch (\Throwable $exception) {
            $logger->critical(
                'Cloudinary supprimé mais suppression Doctrine échouée',
                [
                    'image_id' => $imageId,
                    'nom_fichier' => $nomFichier,
                    'public_id' => $publicId,
                    'exception' => $exception,
                ]
            );

            $this->addFlash(
                'danger',
                'Le fichier Cloudinary a été supprimé, mais la suppression en base a échoué. Ne recommencez pas : une intervention technique est nécessaire.'
            );

            return $this->redirectToRoute($redirectRoute);
        }

        // Confirmation dans les journaux
        $logger->info(
            'Image NVI supprimée définitivement',
            [
                'image_id' => $imageId,
                'nom_fichier' => $nomFichier,
                'public_id' => $publicId,
            ]
        );

        $this->addFlash(
            'success',
            'Image supprimée définitivement de Cloudinary et de la base de données.'
        );

        return $this->redirectToRoute($redirectRoute);
    }

    #[Route('/{id}/archive', name: 'app_admin_image_archive', methods: ['POST'])]
    public function archive(
        Image $image,
        Request $request,
        EntityManagerInterface $entityManager
    ): Response {
        if (!$this->isCsrfTokenValid(
            'archive_image_' . $image->getId(),
            $request->request->get('_token')
        )) {
            throw $this->createAccessDeniedException(
                'Jeton de sécurité invalide.'
            );
        }

        if ($image->isArchive()) {
            $this->addFlash(
                'danger',
                'Cette image est déjà archivée.'
            );

            return $this->redirectToRoute('app_admin_image_archives');
        }

        // Protection du flyer Boutique
        if (
            $image->getNomFichier() ===
            'nous-vous-iles-boutiques-en-ligne-livres-poupees-madras.png'
        ) {
            $this->addFlash(
                'danger',
                'Impossible d’archiver cette image : elle est protégée sur la page Boutique.'
            );

            return $this->redirectToRoute('app_admin_image_index');
        }

        // L'archivage conserve les relations avec le carrousel
        $image->setArchive(true);
        $entityManager->flush();

        $this->addFlash(
            'success',
            'Image archivée avec succès.'
        );

        return $this->redirectToRoute('app_admin_image_index');
    }

    #[Route('/{id}/restore', name: 'app_admin_image_restore', methods: ['POST'])]
    public function restore(
        Image $image,
        Request $request,
        EntityManagerInterface $entityManager
    ): Response {
        if (!$this->isCsrfTokenValid(
            'restore_image_' . $image->getId(),
            $request->request->get('_token')
        )) {
            throw $this->createAccessDeniedException(
                'Jeton de sécurité invalide.'
            );
        }

        if (!$image->isArchive()) {
            $this->addFlash(
                'danger',
                'Cette image est déjà active.'
            );

            return $this->redirectToRoute('app_admin_image_index');
        }

        $image->setArchive(false);
        $entityManager->flush();

        $this->addFlash(
            'success',
            'Image restaurée avec succès.'
        );

        return $this->redirectToRoute('app_admin_image_archives');
    }

    // Ancienne route de préparation conservée pour compatibilité
    #[Route('/{id}/prepare-delete', name: 'app_admin_image_prepare_delete', methods: ['POST'])]
    public function prepareDelete(
        Image $image,
        Request $request,
        LoggerInterface $logger
    ): Response {
        if (!$this->isCsrfTokenValid(
            'prepare_delete_image_' . $image->getId(),
            $request->request->get('_token')
        )) {
            throw $this->createAccessDeniedException(
                'Jeton de sécurité invalide.'
            );
        }

        if (!$image->isArchive()) {
            $this->addFlash(
                'danger',
                'Seules les images archivées peuvent être préparées pour une suppression définitive.'
            );

            return $this->redirectToRoute('app_admin_image_index');
        }

        if (
            !$image->getOffres()->isEmpty() ||
            !$image->getContenuEditorials()->isEmpty() ||
            !$image->getCarrousels()->isEmpty() ||
            $image->getNomFichier() ===
            'nous-vous-iles-boutiques-en-ligne-livres-poupees-madras.png'
        ) {
            $this->addFlash(
                'danger',
                'Impossible de préparer la suppression : cette image est utilisée ou protégée.'
            );

            return $this->redirectToRoute('app_admin_image_archives');
        }

        $logger->warning(
            'Préparation de suppression image NVI',
            [
                'image_id' => $image->getId(),
                'nom_fichier' => $image->getNomFichier(),
                'cloudinary_public_id' => $image->getPublicId(),
                'cloudinary_url' => $image->getChemin(),
            ]
        );

        $this->addFlash(
            'success',
            'Préparation enregistrée. Aucune image n’a été supprimée.'
        );

        return $this->redirectToRoute('app_admin_image_archives');
    }
}

