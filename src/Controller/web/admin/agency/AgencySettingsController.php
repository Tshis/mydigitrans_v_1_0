<?php

declare(strict_types=1);

namespace App\Controller\web\admin\agency;

use App\Entity\Agency;
use App\Entity\CurrencyAgency;
use App\Entity\User;
use App\Enum\AuditAction;
use App\Enum\FeeType;
use App\Form\agency\AgencySettingsType;
use App\Service\AuditLogger;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\String\Slugger\SluggerInterface;

final class AgencySettingsController extends AbstractController
{
    #[Route('/admin/agency/settings', name: 'admin_agency_settings', methods: ['GET', 'POST'])]
    public function index(
        Request $request,
        EntityManagerInterface $em,
        SluggerInterface $slugger,
        AuditLogger $auditLogger
    ): Response {

        $this->denyAccessUnlessGranted('ROLE_AGENCY_ADMIN', message: 'Accès non autorisé.');

        $user = $this->getUser();
        if (!$user instanceof User || !$user->getAgency() instanceof Agency) {
            throw $this->createAccessDeniedException('Accès réservé à une agence.');
        }



        $agency = $user->getAgency();
        $baseRel = $em->getRepository(CurrencyAgency::class)->findOneBy([
            'agency'   => $agency,
            'isBase'   => true,
            'isActive' => true,
        ]);
        $baseCode = (string) ($baseRel?->getCurrency()?->getCode() ?? $agency->getDefaultCurrency()?->getCode() ?? 'CDF');

        $oldValues = [
            'name'                 => $agency->getName(),
            'cancellationFeeType'  => $agency->getCancellationFeeType()->value,
            'cancellationFeeValue' => $agency->getCancellationFeeValue(),
        ];

        $form = $this->createForm(AgencySettingsType::class, $agency, [
            'base_currency_code' => $baseCode,
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $val = (float) $agency->getCancellationFeeValue();
            if (FeeType::Percent === $agency->getCancellationFeeType() && $val > 100.0) {
                $this->addFlash('error', 'Une pénalité en pourcentage ne peut pas dépasser 100 %.');

                return $this->redirectToRoute('admin_agency_settings');
            }

            /** @var UploadedFile|null $logoFile */
            $logoFile = $form->get('logoFile')->getData();
            if ($logoFile instanceof UploadedFile) {
                $safeName = $slugger->slug((string) $agency->getCode())->lower();
                $newFilename = sprintf('%s-%s.%s', $safeName, bin2hex(random_bytes(4)), $logoFile->guessExtension() ?? 'png');
                $targetDir = $this->getParameter('kernel.project_dir') . '/public/uploads/agencies';
                if (!is_dir($targetDir)) {
                    mkdir($targetDir, 0775, true);
                }
                $logoFile->move($targetDir, $newFilename);
                $agency->setLogo('/uploads/agencies/' . $newFilename);
            }

            $agency->setUpdatedBy($user);

            $auditLogger->log(
                action: AuditAction::Update,
                entityName: 'Agency',
                entityId: $agency->getId(),
                oldValues: $oldValues,
                newValues: [
                    'name'                 => $agency->getName(),
                    'cancellationFeeType'  => $agency->getCancellationFeeType()->value,
                    'cancellationFeeValue' => $agency->getCancellationFeeValue(),
                    'logo'                 => $agency->getLogo(),
                ],
                actor: $user,
                flush: false
            );

            $em->flush();
            $this->addFlash('success', 'Les paramètres et règles de pénalité de votre agence ont été enregistrés.');

            return $this->redirectToRoute('admin_agency_settings');
        }

        return $this->render('admin/agency/settings/index.html.twig', [
            'page'      => 'settings',
            'agency'    => $agency,
            'base_code' => $baseCode,
            'form'      => $form->createView(),
        ]);
    }
}
