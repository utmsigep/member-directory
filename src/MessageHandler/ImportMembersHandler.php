<?php

namespace App\MessageHandler;

use App\Entity\ImportJob;
use App\Message\ImportMembers;
use App\Service\CsvToMemberService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

#[AsMessageHandler]
final class ImportMembersHandler
{
    private const PROGRESS_INTERVAL = 25;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private CsvToMemberService $csvToMemberService,
    ) {
    }

    public function __invoke(ImportMembers $message): void
    {
        $job = $this->entityManager->find(ImportJob::class, $message->importJobId);
        if (null === $job || ImportJob::STATUS_QUEUED !== $job->getStatus()) {
            return;
        }
        $jobId = $job->getId();
        $storedPath = $job->getStoredPath();
        $dryRun = $job->isDryRun();
        $createNew = $job->isCreateNew();

        try {
            $this->updateProgress($jobId, ['status' => ImportJob::STATUS_PROCESSING]);
            $this->csvToMemberService->run(new File($storedPath), function (int $processed, int $total) use ($jobId) {
                if (0 === $processed % self::PROGRESS_INTERVAL || $processed === $total) {
                    $this->updateProgress($jobId, ['processed_rows' => $processed, 'total_rows' => $total]);
                }
            });

            $results = $this->buildResults($createNew);

            if ($dryRun) {
                $this->entityManager->clear();
            } else {
                $this->updateProgress($jobId, ['status' => ImportJob::STATUS_SAVING]);
                if ($createNew) {
                    foreach ($this->csvToMemberService->getMembers() as $member) {
                        if (null === $member->getId()) {
                            $this->entityManager->persist($member);
                        }
                    }
                }
                $this->entityManager->flush();
                $this->entityManager->clear();
            }

            $job = $this->entityManager->find(ImportJob::class, $jobId);
            $job->setStatus(ImportJob::STATUS_COMPLETE);
            $job->setResults($results);
        } catch (\Throwable $e) {
            // A failed flush closes the entity manager, so record the failure through DBAL
            $this->updateProgress($jobId, [
                'status' => ImportJob::STATUS_FAILED,
                'failure_message' => $e->getMessage(),
                'stored_path' => null,
            ]);
            $this->removeFile($storedPath);

            throw new UnrecoverableMessageHandlingException($e->getMessage(), 0, $e);
        }

        $job->setStoredPath(null);
        $job->setProcessedRows($job->getTotalRows());
        $this->entityManager->flush();
        $this->removeFile($storedPath);
    }

    private function removeFile(?string $storedPath): void
    {
        if ($storedPath && is_file($storedPath)) {
            unlink($storedPath);
        }
    }

    private function updateProgress(int $jobId, array $fields): void
    {
        $this->entityManager->getConnection()->update('import_job', $fields, ['id' => $jobId]);
    }

    private function buildResults(bool $createNew): array
    {
        $unitOfWork = $this->entityManager->getUnitOfWork();
        $unitOfWork->computeChangeSets();

        $updated = [];
        $created = [];
        foreach ($this->csvToMemberService->getMembers() as $member) {
            if (null !== $member->getId()) {
                $changes = [];
                foreach ($unitOfWork->getEntityChangeSet($member) as $field => $change) {
                    if (is_array($change)) {
                        $changes[$field] = [$this->normalize($change[0]), $this->normalize($change[1])];
                    }
                }
                $updated[] = [
                    'localIdentifier' => $member->getLocalIdentifier(),
                    'displayName' => $member->getDisplayName(),
                    'status' => (string) $member->getStatus(),
                    'changes' => $changes,
                ];
            } elseif ($createNew) {
                $created[] = [
                    'displayName' => $member->getDisplayName(),
                    'externalIdentifier' => $member->getExternalIdentifier(),
                    'localIdentifier' => $member->getLocalIdentifier(),
                    'firstName' => $member->getFirstName(),
                    'preferredName' => $member->getPreferredName(),
                    'middleName' => $member->getMiddleName(),
                    'lastName' => $member->getLastName(),
                    'mailingAddressLine1' => $member->getMailingAddressLine1(),
                    'mailingAddressLine2' => $member->getMailingAddressLine2(),
                    'mailingCity' => $member->getMailingCity(),
                    'mailingState' => $member->getMailingState(),
                    'mailingPostalCode' => $member->getMailingPostalCode(),
                    'mailingCountry' => $member->getMailingCountry(),
                    'employer' => $member->getEmployer(),
                    'jobTitle' => $member->getJobTitle(),
                    'occupation' => $member->getOccupation(),
                    'primaryEmail' => $member->getPrimaryEmail(),
                    'primaryTelephoneNumber' => $member->getPrimaryTelephoneNumber(),
                    'classYear' => $member->getClassYear(),
                    'birthDate' => $this->normalize($member->getBirthDate()),
                    'joinDate' => $this->normalize($member->getJoinDate()),
                    'status' => (string) $member->getStatus(),
                ];
            }
        }

        return [
            'updated' => $updated,
            'created' => $created,
            'errors' => $this->csvToMemberService->getErrorRows(),
        ];
    }

    private function normalize(mixed $value): mixed
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        if ($value instanceof \Stringable) {
            return (string) $value;
        }
        if (is_iterable($value)) {
            return array_map(fn ($v) => $this->normalize($v), is_array($value) ? $value : iterator_to_array($value));
        }

        return $value;
    }
}
