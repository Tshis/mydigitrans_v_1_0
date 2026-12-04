<?php

namespace App\Controller\web\public;

use App\Entity\User;
use App\Enum\UserType;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

final class LoginController extends AbstractController
{
    #[Route('/login', name: 'security_login_index')]
    public function index(AuthenticationUtils $authenticationUtils): Response
    {
        $user = $this->getUser();

        if ($user instanceof User) {
            $route = match ($user->getUserType()) {
                UserType::Platform => 'admin_platform_dashboard',
                UserType::Agency   => 'admin_agency_dashboard',
                UserType::Partner  => 'admin_partner_dashboard_index',
                default            => null,
            };

            if (null !== $route) {
                return $this->redirectToRoute($route);
            }
        }

        $error = $authenticationUtils->getLastAuthenticationError();
        $lastUsername = $authenticationUtils->getLastUsername();

        return $this->render('public/security/login/index.html.twig', [
            'page'          => 'login',
            'last_username' => $lastUsername,
            'error'         => $error,
        ]);
    }



    #[Route('/logout', name: 'security_login_logout')]
    public function logout(): Response
    {
        throw new \LogicException('This method can be blank - it will be intercepted by the logout key on your firewall.');

        return $this->render('public/security/login/index.html.twig', [
            'page' => 'login',
            'error' => []
        ]);
    } //logout


    #[Route('/logout-check', name: 'security_login_logout_check', methods: ['GET'])]
    public function logoutCheck(\Doctrine\ORM\EntityManagerInterface $em): Response
    {
        $user = $this->getUser();
        if ($user instanceof User) {
            $openSession = $em->getRepository(\App\Entity\CashSession::class)->findOneBy([
                'openedBy' => $user,
                'status'   => \App\Enum\CashSessionStatus::Opened,
            ]);

            if (null !== $openSession) {
                $this->addFlash(
                    'error',
                    sprintf(
                        'Déconnexion impossible : vous devez d\'abord clôturer votre session de caisse sur le guichet [%s].',
                        $openSession->getCashRegister()?->getName() ?? 'Caisse'
                    )
                );

                return $this->redirectToRoute('admin_agency_cashier_session_closing');
            }
        }

        return $this->redirectToRoute('security_login_logout');
    } //logoutCheck
}
