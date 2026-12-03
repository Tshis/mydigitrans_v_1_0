<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\User;
use App\Enum\AuditAction;
use App\Service\AuditLogger;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Component\Security\Http\Event\LogoutEvent;

/**
 * Gère la présence en ligne (isOnline) et trace les connexions/déconnexions dans AuditLog.
 */
final class LoginAuditSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly EntityManagerInterface $em,
        private readonly Security $security,
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [
            LoginSuccessEvent::class => 'onLoginSuccess',
            KernelEvents::REQUEST    => ['onKernelRequest', -10],
            LogoutEvent::class       => 'onLogout',
        ];
    }


    public function onLoginSuccess(LoginSuccessEvent $event): void
    {
        $user = $event->getUser();
        if (!$user instanceof User) {
            return;
        }

        $user->setIsOnline(true);
        $user->setLastLoginAt(new \DateTimeImmutable());

        $this->auditLogger->log(
            action: AuditAction::Login,
            entityName: 'User',
            entityId: $user->getId(),
            actor: $user,
            flush: false
        );

        $this->em->flush();
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $user = $this->security->getUser();
        if (!$user instanceof User) {
            return;
        }

        // Si un administrateur a forcé la déconnexion (isOnline repassé à false en base), on expulse la session active
        if (!$user->isOnline()) {
            $request = $event->getRequest();
            $this->security->logout(false);
            if ($request->hasSession()) {
                $request->getSession()->invalidate();
            }

            return;
        }

        $now = new \DateTimeImmutable();
        $lastSeen = $user->getLastLoginAt();

        if (null === $lastSeen || $lastSeen < $now->modify('-2 minutes')) {
            $user->setLastLoginAt($now);
            $this->em->flush();
        }
    }


    public function onLogout(LogoutEvent $event): void
    {
        $user = $event->getToken()?->getUser();
        if (!$user instanceof User) {
            return;
        }

        $user->setIsOnline(false);

        $this->auditLogger->log(
            action: AuditAction::Logout,
            entityName: 'User',
            entityId: $user->getId(),
            actor: $user,
            flush: false
        );

        $this->em->flush();
    }
}
