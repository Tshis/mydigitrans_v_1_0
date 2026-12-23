<?php

declare(strict_types=1);

namespace App\Controller\web\public;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\PasswordResetMailer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;

final class PasswordController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {}

    #[Route('/password/forgot', name: 'security_password_forgot', methods: ['GET', 'POST'])]
    public function forgot(
        Request $request,
        UserRepository $userRepository,
        PasswordResetMailer $mailer,
    ): Response {
        $error = null;
        $success = false;

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('forgot_password', (string) $request->request->get('_token'))) {
                throw new BadRequestHttpException('Jeton CSRF invalide.');
            }

            $email = mb_strtolower(trim((string) $request->request->get('email', '')));
            $user = '' !== $email ? $userRepository->findOneBy(['email' => $email]) : null;

            if ($user instanceof User && $user->isActive()) {
                $userRoles = [];
                foreach ($user->getUserRoles() as $userRole) {
                    if (null === $userRole->getRevokedAt() && null !== $userRole->getRole()) {
                        $userRoles[] = $userRole->getRole()->getCode();
                    }
                }

                $allowedRoles = ['ROLE_SUPER_ADMIN', 'ROLE_AGENCY_ADMIN', 'ROLE_PARTNER'];
                if ([] !== array_intersect($allowedRoles, $userRoles)) {
                    try {
                        $newCode = $this->uniqueUserCode();
                        $user->setCode($newCode);
                        $this->em->flush();

                        $mailer->sendResetLink($user, $newCode);
                        $success = true;
                    } catch (\Throwable) {
                        $error = 'Une erreur est survenue lors de la sécurisation de votre demande.';
                    }
                } else {
                    $error = 'Veuillez contacter votre administrateur, cette interface est réservée.';
                }
            } else {
                $error = 'Aucun compte actif associé à cette adresse e-mail.';
            }
        }

        return $this->render('public/security/password/forgot.html.twig', [
            'page'    => 'login',
            'error'   => $error,
            'success' => $success,
        ]);
    }

    #[Route('/password/reset/{code}', name: 'security_password_reset', methods: ['GET', 'POST'])]
    public function reset(
        string $code,
        Request $request,
        UserRepository $userRepository,
        UserPasswordHasherInterface $passwordHasher,
    ): Response {
        $user = $userRepository->findOneBy(['code' => $code]);

        if (!$user instanceof User || !$user->isActive()) {
            $this->addFlash('error', 'Ce lien de réinitialisation est invalide ou a déjà été utilisé.');

            return $this->redirectToRoute('security_password_forgot');
        }

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('reset_password', (string) $request->request->get('_token'))) {
                throw new BadRequestHttpException('Jeton CSRF invalide.');
            }

            $password = (string) $request->request->get('password', '');
            $confirm = (string) $request->request->get('password_confirm', '');

            if (mb_strlen($password) < 8) {
                $this->addFlash('error', 'Le nouveau mot de passe doit contenir au moins 8 caractères.');
            } elseif ($password !== $confirm) {
                $this->addFlash('error', 'Les mots de passe saisis ne correspondent pas.');
            } else {
                $user->setPassword($passwordHasher->hashPassword($user, $password));
                $user->setCode($this->uniqueUserCode());
                $user->setIsOnline(false);
                $this->em->flush();

                $this->addFlash('success', 'Votre mot de passe a été modifié avec succès.');

                return $this->redirectToRoute('security_login_index');
            }
        }

        return $this->render('public/security/password/reset.html.twig', [
            'page' => 'login',
            'code' => $code,
        ]);
    }

    /**
     * Génère un code utilisateur unique au format USR-XXXXXXXX.
     */
    private function uniqueUserCode(): string
    {
        $alphabet = 'ABCDEFGHJKMNPQRSTVWXYZ23456789';
        $repository = $this->em->getRepository(User::class);

        for ($attempt = 0; $attempt < 15; ++$attempt) {
            $code = 'USR-';
            for ($i = 0; $i < 8; ++$i) {
                $code .= $alphabet[random_int(0, \strlen($alphabet) - 1)];
            }

            if (null === $repository->findOneBy(['code' => $code])) {
                return $code;
            }
        }

        throw new \RuntimeException('Impossible de générer un code utilisateur unique.');
    }
}
