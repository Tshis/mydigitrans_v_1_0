<?php

declare(strict_types=1);

namespace App\Controller\web\admin\agency;

use App\Dto\admin\agency\TripPlanningData;
use App\Entity\Trip;
use App\Entity\User;
use App\Enum\TripStatus;
use App\Exception\TripPlanningException;
use App\Form\agency\TripPlanningType;
use App\Service\AgencyTripListing;
use App\Service\TripOperationService;
use App\Service\TripPlanningService;
use Dompdf\Dompdf;
use Dompdf\Options;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\PngWriter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class TripController extends AbstractController
{
    public function __construct(
        private readonly TripOperationService $tripOperationService,
        private readonly \Doctrine\ORM\EntityManagerInterface $em,
    ) {}



    /**
     * LISTE DES VOYAGES : statistiques et filtres (date exacte, ligne autocomplete, état opérationnel).
     */
    #[Route('/admin/agency/trips', name: 'admin_agency_trip_index', methods: ['GET'])]
    public function index(Request $request, AgencyTripListing $listing): Response
    {
        $this->denyAccessUnlessGranted('trip.view');
        $user = $this->agencyUser();
        $agency = $user->getAgency();
        $branch = AgencyTripListing::scopeBranch($user);
        $now = new \DateTimeImmutable();

        $routeFilterForm = $this->createFormBuilder(null, ['method' => 'GET', 'csrf_protection' => false])
            ->add('filter_route', \App\Form\agency\AgencyRouteAutocompleteField::class, [
                'label'    => 'Filtrer par Ligne / Itinéraire',
                'required' => false,
            ])
            ->getForm();
        $routeFilterForm->handleRequest($request);

        /** @var \App\Entity\Route|null $selectedRoute */
        $selectedRoute = $routeFilterForm->get('filter_route')->getData();

        $filters = [
            'date'   => $this->parseDate($request->query->get('filter_date')),
            'route'  => $selectedRoute?->getId(),
            'status' => \array_key_exists((string) $request->query->get('filter_status'), AgencyTripListing::STATUS_FILTERS)
                ? (string) $request->query->get('filter_status')
                : null,
        ];

        return $this->render('admin/agency/trip/index.html.twig', [
            'page'              => 'trip',
            'stats'             => $listing->stats($agency, $branch, $now),
            'trips'             => $listing->search($agency, $branch, $filters, $now),
            'route_filter_form' => $routeFilterForm->createView(),
            'filters'           => [
                'date'   => $filters['date']?->format('Y-m-d') ?? '',
                'route'  => $filters['route'],
                'status' => $filters['status'] ?? '',
            ],
        ]);
    }


    /**
     * PLANIFICATION D'UN VOYAGE : crée le voyage et, en cascade, tous les sièges du bus.
     */
    #[Route('/admin/agency/trip/add', name: 'admin_agency_trip_add', methods: ['GET', 'POST'])]
    public function add(Request $request, TripPlanningService $planner): Response
    {
        $this->denyAccessUnlessGranted('trip.write');
        $user = $this->agencyUser();

        $data = new TripPlanningData();
        $today = new \DateTimeImmutable('today');
        $data->departureDate = $today;
        $data->departureTime = new \DateTimeImmutable('1970-01-01 06:00');
        $data->arrivalDate = $today;
        $data->arrivalTime = new \DateTimeImmutable('1970-01-01 18:00');

        $form = $this->createForm(TripPlanningType::class, $data, ['agency' => $user->getAgency()]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $trip = $planner->plan($data, $user);

                $this->addFlash('success', sprintf('Le voyage %s est planifié : les places sont ouvertes à la vente.', $trip->getCode()));

                return $this->redirectToRoute('admin_agency_trip_show', ['code' => $trip->getCode()]);
            } catch (TripPlanningException $e) {
                foreach ($e->getErrors() as $field => $message) {
                    $target = $form->has($field) ? $form->get($field) : $form;
                    $target->addError(new FormError($message));
                }
            }
        }

        return $this->render('admin/agency/trip/add.html.twig', [
            'page' => 'trip',
            'form' => $form->createView(),
        ], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    /**
     * FICHE OPÉRATIONNELLE DU VOYAGE : détails, workflow et manifeste nominatif réel.
     */
    #[Route('/admin/agency/trip/show/{code}', name: 'admin_agency_trip_show', methods: ['GET'])]
    public function show(string $code): Response
    {
        $this->denyAccessUnlessGranted('trip.view');
        $trip = $this->requireAgencyTrip($code);

        return $this->render('admin/agency/trip/show.html.twig', [
            'page' => 'trip',
        ] + $this->tripOperationService->getTripDetails($trip));
    }

    /**
     * TRANSITION DU STATUT OPÉRATIONNEL DU VOYAGE (Embarquement, Départ, Arrivée, Annulation).
     */
    #[Route('/admin/agency/trip/{code}/status', name: 'admin_agency_trip_status', methods: ['POST'])]
    public function updateStatus(string $code, Request $request): Response
    {
        $this->denyAccessUnlessGranted('trip.write');
        $user = $this->agencyUser();
        $trip = $this->requireAgencyTrip($code);

        if (!$this->isCsrfTokenValid('trip_status_' . $trip->getCode(), (string) $request->request->get('_token'))) {
            throw new BadRequestHttpException('Jeton CSRF invalide.');
        }

        $targetValue = (string) $request->request->get('target_status', '');
        $targetStatus = TripStatus::tryFrom($targetValue);

        if (!$targetStatus instanceof TripStatus) {
            $this->addFlash('error', 'Statut de voyage invalide.');
            return $this->redirectToRoute('admin_agency_trip_show', ['code' => $trip->getCode()]);
        }

        try {
            $reason = trim((string) $request->request->get('cancel_reason', '')) ?: null;
            $this->tripOperationService->transitionStatus($trip, $targetStatus, $user, $reason);
            $this->addFlash('success', 'Le statut du voyage a été mis à jour.');
        } catch (\DomainException $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->redirectToRoute('admin_agency_trip_show', ['code' => $trip->getCode()]);
    }


    #[Route('/admin/agency/trip/search/', name: 'admin_agency_trip_search', methods: ['GET'])]
    public function search(Request $request): Response
    {
        return $this->redirectToRoute('admin_agency_trip_index', $request->query->all());
    }

    /**
     * MANIFESTE PDF : COMPILATION ET EXPORT DE LA FEUILLE DE ROUTE RÉELLE VIA DOMPDF.
     */
    #[Route('/admin/agency/trips/{code}/manifest-pdf', name: 'admin_agency_trip_manifest_pdf', methods: ['GET'])]
    public function generateManifestPdf(string $code): Response
    {
        $this->denyAccessUnlessGranted('trip.view');
        $user = $this->agencyUser();
        $tripEntity = $this->requireAgencyTrip($code);
        $details = $this->tripOperationService->getTripDetails($tripEntity);

        $pdfOptions = new Options();
        $pdfOptions->set('defaultFont', 'Arial');
        $pdfOptions->set('isHtml5ParserEnabled', true);
        $pdfOptions->set('isRemoteEnabled', true);

        $dompdf = new Dompdf($pdfOptions);

        $html = $this->renderView('admin/agency/trip/manifest_pdf.html.twig', [
            'agency_name'     => (string) $user->getAgency()?->getName(),
            'trip'            => $details['trip'],
            'passengers_list' => $details['passengers_list'],
        ]);

        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        $pdfOutput = $dompdf->output();
        $filename = sprintf('Manifeste_%s.pdf', $details['trip']['tripNumber']);

        return new Response($pdfOutput, 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => sprintf('attachment; filename="%s"', $filename),
        ]);
    }

    #[Route('/admin/agency/trips/{code}/direct-purchase', name: 'admin_agency_trip_direct_purchase', methods: ['GET'])]
    public function directPurchase(
        string $code,
        \App\Service\AgencyReservationService $reservationService,
        \App\Service\AgencyCashierService $cashierService
    ): Response {
        $this->denyAccessUnlessGranted('ticket.write');
        $user = $this->agencyUser();
        $tripEntity = $this->requireAgencyTrip($code);

        $activeSession = $cashierService->findCurrentSessionForCashier($user);
        $hasOpenedSession = null !== $activeSession && \App\Enum\CashSessionStatus::Opened === $activeSession->getStatus();

        $viewData = $reservationService->buildCreateViewData($tripEntity);
        $stops = $viewData['stops'];

        $bookingData = new \App\Dto\public\line\BookingData();
        $bookingData->seats = [null];
        if ([] !== $stops) {
            $bookingData->departureStop = (string) reset($stops)->getId();
            $bookingData->arrivalStop   = (string) end($stops)->getId();
        }

        $form = $this->createForm(\App\Form\BookingType::class, $bookingData, [
            'action'          => $this->generateUrl('admin_agency_trip_direct_purchase_process', ['code' => $tripEntity->getCode()]),
            'method'          => 'POST',
            'csrf_protection' => false,
        ]);

        return $this->render('admin/agency/trip/direct_purchase.html.twig', $viewData + [
            'page'               => 'trip',
            'form'               => $form->createView(),
            'has_opened_session' => $hasOpenedSession,
            'active_currencies'  => $cashierService->getAgencyActiveCurrencies($user->getAgency()),
        ]);
    }

    #[Route('/admin/agency/trips/{code}/direct-purchase/process', name: 'admin_agency_trip_direct_purchase_process', methods: ['POST'])]
    public function processDirectPurchase(
        string $code,
        Request $request,
        \App\Service\AgencyReservationService $reservationService,
        \App\Service\AgencyCashierService $cashierService
    ): Response {
        $this->denyAccessUnlessGranted('ticket.write');
        $user = $this->agencyUser();
        $tripEntity = $this->requireAgencyTrip($code);

        if (!$this->isCsrfTokenValid('direct_purchase_' . $tripEntity->getCode(), (string) $request->request->get('_token'))) {
            throw new BadRequestHttpException('Jeton CSRF invalide.');
        }

        $viewData = $reservationService->buildCreateViewData($tripEntity);
        $stops = $viewData['stops'];

        $bookingData = new \App\Dto\public\line\BookingData();
        $bookingData->seats = [null];
        if ([] !== $stops) {
            $bookingData->departureStop = (string) reset($stops)->getId();
            $bookingData->arrivalStop   = (string) end($stops)->getId();
        }

        $form = $this->createForm(\App\Form\BookingType::class, $bookingData, [
            'csrf_protection' => false,
        ]);
        $form->handleRequest($request);

        // Extraction robuste : soit depuis BookingData, soit depuis les checkbox/inputs du seatmap
        $bookingInput = $request->request->all('booking');
        $rawSeats = array_filter((array) ($bookingData->seats ?? []));
        if ([] === $rawSeats) {
            $rawSeats = (array) ($bookingInput['seats'] ?? $request->request->all('seats') ?? []);
        }
        $seatLabels = array_values(array_filter(array_map('trim', array_map('strval', $rawSeats))));

        try {
            $result = $cashierService->processDirectTripPurchase(
                trip: $tripEntity,
                departureStopId: $request->request->getInt('departure_stop_id'),
                arrivalStopId: $request->request->getInt('arrival_stop_id'),
                seatLabels: $seatLabels,
                passengerName: (string) ($bookingData->fullName ?: ($bookingInput['fullName'] ?? '')),
                passengerPhone: (string) ($bookingData->phone ?: ($bookingInput['phone'] ?? '')),
                capturedCurrencyId: $request->request->getInt('received_currency_id'),
                amountTendered: (float) $request->request->get('amount_tendered', 0),
                cashier: $user
            );

            $this->addFlash('success', sprintf(
                'Vente directe enregistrée (%d billet(s) émis) et encaissée en caisse.',
                \count($result['tickets'])
            ));

            return $this->redirectToRoute('admin_agency_cashier_show_payment', [
                'id'          => $result['payment']->getId(),
                'printTicket' => 1,
            ]);
        } catch (\DomainException $e) {
            $this->addFlash('error', $e->getMessage());

            return $this->redirectToRoute('admin_agency_trip_direct_purchase', ['code' => $tripEntity->getCode()]);
        }
    }



    #[Route('/admin/agency/trips/ticket/{id}/print', name: 'admin_agency_trip_ticket_print', methods: ['GET'])]
    public function printTicketPdf(int $id): Response
    {
        $this->denyAccessUnlessGranted('ticket.print');
        $ticket = [
            'id'              => $id,
            'number'          => 'TKT-202610-0084',
            'passenger_name'  => 'Jean Mukendi',
            'passenger_phone' => '+243 812 345 678',
            'route'           => 'Kinshasa ➔ Kikwit via Kenge',
            'departure_stop'  => 'Kinshasa (Gare Centrale)',
            'arrival_stop'    => 'Kikwit (Terminus)',
            'departure_date'  => new \DateTime('now'),
            'departure_time'  => '14h30',
            'bus_plate'       => '2432AB01 (Yutong)',
            'seat_number'     => '05',
            'fare_category'   => 'Standard',
            'amount'          => 45.00,
            'currency_code'   => 'USD',
            'security_hash'   => 'MDT-TKT-202610-0888-SECURE',
        ];
        $qrCode = new QrCode(
            data: $ticket['security_hash'],
            encoding: new Encoding('UTF-8'),
            size: 150,
            margin: 0
        );
        $writer = new PngWriter();
        $qrBase64 = null;
        try {
            $result = $writer->write($qrCode);
            $qrBase64 = $result->getDataUri();
        } catch (\Exception) {
            $qrBase64 = null;
        }
        $pdfOptions = new Options();
        $pdfOptions->set('defaultFont', 'Arial');
        $pdfOptions->set('isHtml5ParserEnabled', true);
        $dompdf = new Dompdf($pdfOptions);
        $html = $this->renderView('admin/agency/ticket/ticket_pdf.html.twig', [
            'agency_name' => (string) $this->agencyUser()->getAgency()?->getName(),
            'ticket'      => $ticket,
            'qr_base64'   => $qrBase64,
        ]);
        $dompdf->loadHtml($html);
        $dompdf->setPaper([0, 0, 250.00, 737.00], 'portrait');
        $dompdf->render();
        return new Response($dompdf->output(), 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'inline; filename="Ticket.pdf"',
        ]);
    }
    private function requireAgencyTrip(string $code): Trip
    {
        $trip = $this->tripOperationService->findAgencyTripByCode($this->agencyUser()->getAgency(), $code);
        if (!$trip instanceof Trip) {
            throw $this->createNotFoundException('Voyage introuvable dans votre agence.');
        }
        return $trip;
    }

    private function agencyUser(): User
    {
        $this->denyAccessUnlessGranted('IS_AUTHENTICATED_FULLY');
        $sessionUser = $this->getUser();
        $user = ($sessionUser instanceof User && null !== $sessionUser->getId())
            ? ($this->em->find(User::class, (int) $sessionUser->getId()) ?? $sessionUser)
            : $sessionUser;


        if (!$user instanceof User || null === $user->getAgency()) {
            throw $this->createAccessDeniedException('Aucune agence n\'est associée à ce compte.');
        }

        return $user;
    }


    private function parseDate(mixed $value): ?\DateTimeImmutable
    {
        if (!\is_string($value) || '' === $value) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return false === $date ? null : $date;
    }
}
