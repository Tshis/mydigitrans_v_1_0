<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

class UserChecker implements UserCheckerInterface
{
    public function checkPreAuth(UserInterface $user): void
    {
        if (!$user instanceof User) {
            return;
        }

        if (!$user->isActive()) {
            throw new CustomUserMessageAccountStatusException('Votre compte est désactivé. Contactez votre administrateur.');
        }

        // Exemption : les Admins d'agence et Super Admins ne sont jamais bloqués par une session existante
        $roles = $user->getRoles();
        if (\in_array('ROLE_AGENCY_ADMIN', $roles, true) || \in_array('ROLE_SUPER_ADMIN', $roles, true)) {
            return;
        }

        if ($user->isOnline()) {
            $lastActivity = $user->getLastLoginAt();
            $isStale = null === $lastActivity || $lastActivity < new \DateTimeImmutable('-3 minutes');

            if (!$isStale) {
                throw new CustomUserMessageAccountStatusException('Ce compte est déjà connecté sur un autre appareil. Déconnectez l\'autre session ou patientez 3 minutes.');
            }
        }
    }

    public function checkPostAuth(UserInterface $user, ?TokenInterface $token = null): void {}
}
