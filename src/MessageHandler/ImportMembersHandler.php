<?php

namespace App\MessageHandler;

use App\Entity\ImportJob;
use App\Message\ImportMembers;
use App\Service\CsvToMemberService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class ImportMembersHandler extends AbstractImportHandler
{
    public function __construct(
        EntityManagerInterface $entityManager,
        private CsvToMemberService $csvToMemberService,
    ) {
        parent::__construct($entityManager);
    }

    public function __invoke(ImportMembers $message): void
    {
        $this->handle($message->importJobId);
    }

    protected function parse(File $file, callable $onProgress): void
    {
        $this->csvToMemberService->run($file, $onProgress);
    }

    protected function persistNew(ImportJob $job): void
    {
        if (!$job->isCreateNew()) {
            return;
        }
        foreach ($this->csvToMemberService->getMembers() as $member) {
            if (null === $member->getId()) {
                $this->entityManager->persist($member);
            }
        }
    }

    protected function buildResults(ImportJob $job): array
    {
        $this->entityManager->getUnitOfWork()->computeChangeSets();

        $updated = [];
        $created = [];
        foreach ($this->csvToMemberService->getMembers() as $member) {
            if (null !== $member->getId()) {
                $updated[] = [
                    'localIdentifier' => $member->getLocalIdentifier(),
                    'displayName' => $member->getDisplayName(),
                    'status' => (string) $member->getStatus(),
                    'changes' => $this->getChangeSet($member),
                ];
            } elseif ($job->isCreateNew()) {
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
}
