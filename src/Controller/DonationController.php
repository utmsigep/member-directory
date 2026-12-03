<?php

namespace App\Controller;

use App\Entity\Donation;
use App\Entity\ImportJob;
use App\Entity\Member;
use App\Entity\User;
use App\Form\DonationImportType;
use App\Form\DonationType;
use App\Message\ImportDonations;
use App\Repository\DonationRepository;
use App\Service\ChartService;
use App\Service\DonorboxDonationService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_DONATION_MANAGER')]
#[Route(path: '/donations')]
class DonationController extends AbstractController
{
    protected $session;

    protected $startDate;

    protected $endDate;

    public function __construct(RequestStack $requestStack)
    {
        $this->session = $requestStack->getSession();
        $this->startDate = new \DateTime($this->session->get('donation_start_date', DonationRepository::DEFAULT_START_DATE));
        $this->endDate = new \DateTime($this->session->get('donation_end_date', DonationRepository::DEFAULT_END_DATE));
    }

    #[Route(path: '/', name: 'donation_index', methods: ['GET'])]
    public function index(DonationRepository $donationRepository, ChartService $chartService, Request $request): Response
    {
        $this->handleDateRequest($request);
        $donationRepository->setDateRange($this->startDate, $this->endDate);
        $donations = $donationRepository->findAll();
        $donationsByMonth = $donationRepository->getTotalDonationsByMonth();
        $totals = $donationRepository->getTotalDonations();

        return $this->render('donation/index.html.twig', [
            'donations' => $donations,
            'totals' => $totals,
            'start_date' => $this->startDate,
            'end_date' => $this->endDate,
            'chart_data' => $chartService->buildDonationColumnChartData($donationsByMonth),
        ]);
    }

    #[Route(path: '/donors', name: 'donation_donors', methods: ['GET'])]
    public function donors(DonationRepository $donationRepository, Request $request): Response
    {
        $this->handleDateRequest($request);
        $donationRepository->setDateRange($this->startDate, $this->endDate);
        $donors = $donationRepository->getTotalDonationsByMember();
        $totals = $donationRepository->getTotalDonations();

        return $this->render('donation/donors.html.twig', [
            'donors' => $donors,
            'totals' => $totals,
            'start_date' => $this->startDate,
            'end_date' => $this->endDate,
        ]);
    }

    #[Route(path: '/campaigns', name: 'donation_campaigns', methods: ['GET'])]
    public function campaigns(DonationRepository $donationRepository, Request $request): Response
    {
        $this->handleDateRequest($request);
        $donationRepository->setDateRange($this->startDate, $this->endDate);
        $campaigns = $donationRepository->getTotalDonationsByCampaign();
        $totals = $donationRepository->getTotalDonations();

        return $this->render('donation/campaigns.html.twig', [
            'campaigns' => $campaigns,
            'totals' => $totals,
            'start_date' => $this->startDate,
            'end_date' => $this->endDate,
        ]);
    }

    #[Route(path: '/new', name: 'donation_new', methods: ['GET', 'POST'])]
    public function new(#[CurrentUser] User $currentUser, Request $request, EntityManagerInterface $entityManager): Response
    {
        $donation = new Donation();
        if ($request->query->get('member')) {
            $member = $entityManager->getRepository(Member::class)->findOneBy(['localIdentifier' => $request->query->get('member')]);
            $donation->setMember($member);
        }
        $form = $this->createForm(DonationType::class, $donation, ['timezone' => $currentUser->getTimezone()]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $entityManager->persist($donation);
            $entityManager->flush();
            $this->addFlash('success', sprintf('%s created!', $donation));

            return $this->redirectToRoute('donation_index');
        }

        return $this->render('donation/new.html.twig', [
            'donation' => $donation,
            'form' => $form->createView(),
        ]);
    }

    #[Route(path: '/donorbox-import', name: 'donorbox_import')]
    public function donorboxImport(
        Request $request,
        DonorboxDonationService $donorboxDonationService,
        EntityManagerInterface $entityManager,
        MessageBusInterface $bus,
        #[Autowire('%kernel.project_dir%/var/imports')] string $importDirectory,
    ): Response {
        $form = $this->createForm(DonationImportType::class, null);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $file = $form['csv_file']->getData();
            $user = $this->getUser();

            $job = new ImportJob();
            $job->setType(ImportJob::TYPE_DONATION);
            $job->setDryRun((bool) $form['dry_run']->getData());
            $job->setOriginalFilename($file->getClientOriginalName());
            $job->setCreatedBy($user instanceof User ? $user : null);
            $entityManager->persist($job);
            $entityManager->flush();

            $stored = $file->move($importDirectory, sprintf('%d.csv', $job->getId()));
            $job->setStoredPath($stored->getPathname());
            $entityManager->flush();

            $bus->dispatch(new ImportDonations($job->getId()));

            return $this->redirectToRoute('donation_import_progress', ['id' => $job->getId()]);
        }

        return $this->render('donation/import.html.twig', [
            'form' => $form->createView(),
            'allowedProperties' => $donorboxDonationService->getAllowedHeaders(),
        ]);
    }

    #[Route(path: '/import/{id<\d+>}/progress', name: 'donation_import_progress')]
    public function importProgress(ImportJob $job): Response
    {
        $this->assertDonationJob($job);
        if ($job->isFinished()) {
            return $this->redirectToRoute('donation_import_show', ['id' => $job->getId()]);
        }

        return $this->render('import/progress.html.twig', [
            'job' => $job,
            'title' => 'Donation Import',
            'statusUrl' => $this->generateUrl('donation_import_status', ['id' => $job->getId()]),
            'savingLabel' => 'Saving donations…',
        ]);
    }

    #[Route(path: '/import/{id<\d+>}/status', name: 'donation_import_status')]
    public function importStatus(ImportJob $job): JsonResponse
    {
        $this->assertDonationJob($job);

        return $this->json([
            'status' => $job->getStatus(),
            'processedRows' => $job->getProcessedRows(),
            'totalRows' => $job->getTotalRows(),
            'finished' => $job->isFinished(),
            'resultUrl' => $this->generateUrl('donation_import_show', ['id' => $job->getId()]),
        ]);
    }

    #[Route(path: '/import/{id<\d+>}', name: 'donation_import_show')]
    public function importShow(ImportJob $job): Response
    {
        $this->assertDonationJob($job);
        if (!$job->isFinished()) {
            return $this->redirectToRoute('donation_import_progress', ['id' => $job->getId()]);
        }

        return $this->render('donation/import_show.html.twig', ['job' => $job]);
    }

    #[Route(path: '/{id}', name: 'donation_show', methods: ['GET'])]
    public function show(Donation $donation): Response
    {
        return $this->render('donation/show.html.twig', [
            'donation' => $donation,
        ]);
    }

    #[Route(path: '/{id}/edit', name: 'donation_edit', methods: ['GET', 'POST'])]
    public function edit(#[CurrentUser] User $currentUser, Request $request, Donation $donation, EntityManagerInterface $entityManager): Response
    {
        $form = $this->createForm(DonationType::class, $donation, ['timezone' => $currentUser->getTimezone()]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $entityManager->flush();
            $this->addFlash('success', sprintf('%s updated!', $donation));

            return $this->redirectToRoute('donation_index');
        }

        return $this->render('donation/edit.html.twig', [
            'donation' => $donation,
            'form' => $form->createView(),
        ]);
    }

    #[Route(path: '/{id}', name: 'donation_delete', methods: ['POST'])]
    public function delete(Request $request, Donation $donation, EntityManagerInterface $entityManager): Response
    {
        if ($this->isCsrfTokenValid('delete'.$donation->getId(), $request->request->get('_token'))) {
            $entityManager->remove($donation);
            $entityManager->flush();
            $this->addFlash('success', sprintf('%s deleted!', $donation));
        }

        return $this->redirectToRoute('donation_index');
    }

    private function assertDonationJob(ImportJob $job): void
    {
        if (ImportJob::TYPE_DONATION !== $job->getType()) {
            throw $this->createNotFoundException();
        }
    }

    private function handleDateRequest(Request $request)
    {
        if ($request->query->get('reset')) {
            $this->startDate = new \DateTime(DonationRepository::DEFAULT_START_DATE);
            $this->session->set('donation_start_date', $this->startDate->format('Y-m-d'));
            $this->endDate = new \DateTime(DonationRepository::DEFAULT_END_DATE);
            $this->session->set('donation_end_date', $this->endDate->format('Y-m-d'));
            $this->addFlash('info', 'Reset to default dates.');

            return;
        }
        if ($request->query->get('start_date')) {
            try {
                $this->startDate = new \DateTime($request->query->get('start_date'));
                $this->session->set('donation_start_date', $this->startDate->format('Y-m-d'));
            } catch (\Exception $e) {
                $this->addFlash('error', 'Invalid start date provided.');

                return;
            }
        }
        if ($request->query->get('end_date')) {
            try {
                $this->endDate = new \DateTime($request->query->get('end_date'));
                $this->session->set('donation_end_date', $this->endDate->format('Y-m-d'));
            } catch (\Exception $e) {
                $this->addFlash('error', 'Invalid end date provided.');

                return;
            }
        }

        if ($this->startDate > $this->endDate) {
            $this->addFlash('error', 'Start date cannot be after end date.');
        }
    }
}
