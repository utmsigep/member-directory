<?php

namespace App\MessageHandler;

use App\Entity\ImportJob;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

abstract class AbstractImportHandler
{
    private const PROGRESS_INTERVAL = 25;

    public function __construct(protected EntityManagerInterface $entityManager)
    {
    }

    abstract protected function parse(File $file, callable $onProgress): void;

    abstract protected function buildResults(ImportJob $job): array;

    abstract protected function persistNew(ImportJob $job): void;

    protected function handle(int $importJobId): void
    {
        $job = $this->entityManager->find(ImportJob::class, $importJobId);
        if (null === $job || ImportJob::STATUS_QUEUED !== $job->getStatus()) {
            return;
        }
        $jobId = $job->getId();
        $storedPath = $job->getStoredPath();

        try {
            $this->updateProgress($jobId, ['status' => ImportJob::STATUS_PROCESSING]);
            $this->parse(new File($storedPath), function (int $processed, int $total) use ($jobId) {
                if (0 === $processed % self::PROGRESS_INTERVAL || $processed === $total) {
                    $this->updateProgress($jobId, ['processed_rows' => $processed, 'total_rows' => $total]);
                }
            });

            $results = $this->buildResults($job);

            if (!$job->isDryRun()) {
                $this->updateProgress($jobId, ['status' => ImportJob::STATUS_SAVING]);
                $this->persistNew($job);
                $this->entityManager->flush();
            }
            $this->entityManager->clear();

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

    protected function getChangeSet(object $entity, array $ignoredFields = []): array
    {
        $changes = [];
        foreach ($this->entityManager->getUnitOfWork()->getEntityChangeSet($entity) as $field => $change) {
            if (is_array($change) && !in_array($field, $ignoredFields, true)) {
                $changes[$field] = [$this->normalize($change[0]), $this->normalize($change[1])];
            }
        }

        return $changes;
    }

    protected function normalize(mixed $value): mixed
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
}
