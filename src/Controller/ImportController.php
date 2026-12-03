<?php

namespace App\Controller;

use App\Entity\ImportJob;
use App\Entity\User;
use App\Form\MemberImportType;
use App\Message\ImportMembers;
use App\Service\CsvToMemberService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_DIRECTORY_MANAGER')]
#[Route(path: '/directory/import')]
class ImportController extends AbstractController
{
    #[Route(path: '/', name: 'import')]
    public function import(
        Request $request,
        CsvToMemberService $csvToMemberService,
        EntityManagerInterface $entityManager,
        MessageBusInterface $bus,
        #[Autowire('%kernel.project_dir%/var/imports')] string $importDirectory,
    ) {
        $form = $this->createForm(MemberImportType::class, null);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $file = $form['csv_file']->getData();
            $user = $this->getUser();

            $job = new ImportJob();
            $job->setDryRun((bool) $form['dry_run']->getData());
            $job->setCreateNew((bool) $form['create_new']->getData());
            $job->setOriginalFilename($file->getClientOriginalName());
            $job->setCreatedBy($user instanceof User ? $user : null);
            $entityManager->persist($job);
            $entityManager->flush();

            $stored = $file->move($importDirectory, sprintf('%d.csv', $job->getId()));
            $job->setStoredPath($stored->getPathname());
            $entityManager->flush();

            $bus->dispatch(new ImportMembers($job->getId()));

            return $this->redirectToRoute('import_progress', ['id' => $job->getId()]);
        }

        return $this->render('member/import.html.twig', [
            'form' => $form->createView(),
            'allowedProperties' => $csvToMemberService->getAllowedHeaders(),
        ]);
    }

    #[Route(path: '/{id<\d+>}/progress', name: 'import_progress')]
    public function progress(ImportJob $job)
    {
        $this->assertMemberJob($job);
        if ($job->isFinished()) {
            return $this->redirectToRoute('import_show', ['id' => $job->getId()]);
        }

        return $this->render('import/progress.html.twig', [
            'job' => $job,
            'title' => 'Member Import',
            'statusUrl' => $this->generateUrl('import_status', ['id' => $job->getId()]),
            'savingLabel' => 'Saving changes and geocoding addresses…',
        ]);
    }

    #[Route(path: '/{id<\d+>}/status', name: 'import_status')]
    public function status(ImportJob $job): JsonResponse
    {
        $this->assertMemberJob($job);

        return $this->json([
            'status' => $job->getStatus(),
            'processedRows' => $job->getProcessedRows(),
            'totalRows' => $job->getTotalRows(),
            'finished' => $job->isFinished(),
            'resultUrl' => $this->generateUrl('import_show', ['id' => $job->getId()]),
        ]);
    }

    #[Route(path: '/{id<\d+>}', name: 'import_show')]
    public function show(ImportJob $job)
    {
        $this->assertMemberJob($job);
        if (!$job->isFinished()) {
            return $this->redirectToRoute('import_progress', ['id' => $job->getId()]);
        }

        return $this->render('import/show.html.twig', ['job' => $job]);
    }

    private function assertMemberJob(ImportJob $job): void
    {
        if (ImportJob::TYPE_MEMBER !== $job->getType()) {
            throw $this->createNotFoundException();
        }
    }
}
