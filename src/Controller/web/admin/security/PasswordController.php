<?php

declare(strict_types=1);

namespace App\Controller\web\admin\security;

use App\Entity\User;
use App\Enum\AuditAction;
use App\Service\AuditLogger;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

final class PasswordController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly AuditLogger $auditLogger,
        private readonly TokenStorageInterface $tokenStorage,
    ) {}

    #[Route('/admin/password/{code}/reset', name: 'admin_password_reset')]
    public function reset(): Response
    {
        return $this->render('admin/password/reset.html.twig', [
            'page' => 'agent',
        ]);
    }

    #[Route('/admin/password/change', name: 'admin_password_change', methods: ['GET', 'POST'])]
    public function change(Request $request): Response
    {
        $this->denyAccessUnlessGranted('IS_AUTHENTICATED_FULLY');

        $sessionUser = $this->getUser();
        $user = ($sessionUser instanceof User && null !== $sessionUser->getId())
            ? ($this->em->find(User::class, (int) $sessionUser->getId()) ?? $sessionUser)
            : $sessionUser;

        if (!$user instanceof User) {
            throw $this->createAccessDeniedException('Session utilisateur invalide.');
        }

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('change_password', (string) $request->request->get('_token'))) {
                throw new BadRequestHttpException('Jeton CSRF invalide.');
            }

            $currentPassword = (string) $request->request->get('current_password', '');
            $newPassword = (string) $request->request->get('new_password', '');
            $confirmPassword = (string) $request->request->get('confirm_password', '');

            if (!$this->passwordHasher->isPasswordValid($user, $currentPassword)) {
                $this->addFlash('error', 'Le mot de passe actuel saisi est incorrect.');

                return $this->redirectToRoute('admin_password_change');
            }

            if (mb_strlen($newPassword) < 8) {
                $this->addFlash('error', 'Le nouveau mot de passe doit contenir au moins 8 caractères.');

                return $this->redirectToRoute('admin_password_change');
            }

            if ($newPassword !== $confirmPassword) {
                $this->addFlash('error', 'La confirmation du nouveau mot de passe ne correspond pas.');

                return $this->redirectToRoute('admin_password_change');
            }

            if ($currentPassword === $newPassword) {
                $this->addFlash('error', 'Le nouveau mot de passe doit être différent de l\'ancien.');

                return $this->redirectToRoute('admin_password_change');
            }

            $user->setPassword($this->passwordHasher->hashPassword($user, $newPassword));

            $this->auditLogger->log(
                action: AuditAction::Update,
                entityName: 'User',
                entityId: $user->getId(),
                newValues: ['security_event' => 'password_changed'],
                actor: $user,
                flush: false,
            );

            $this->em->flush();

            // Rafraîchit le jeton de session avec le nouveau hash pour éviter toute déconnexion immédiate
            $token = new UsernamePasswordToken($user, 'main', $user->getRoles());
            $this->tokenStorage->setToken($token);
            $request->getSession()->set('_security_main', serialize($token));

            $this->addFlash('success', 'Votre mot de passe a été modifié avec succès.');

            return $this->redirectToRoute('admin_password_change');
        }

        return $this->render('admin/password/change.html.twig', [
            'page' => 'setting',
        ]);
    }
}
