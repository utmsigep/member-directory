<?php

namespace App\MessageHandler;

use App\Entity\ImportJob;
use App\Message\ImportDonations;
use App\Service\DonorboxDonationService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class ImportDonationsHandler extends AbstractImportHandler
{
    public function __construct(
        EntityManagerInterface $entityManager,
        private DonorboxDonationService $donorboxDonationService,
    ) {
        parent::__construct($entityManager);
    }

    public function __invoke(ImportDonations $message): void
    {
        $this->handle($message->importJobId);
    }

    protected function parse(File $file, callable $onProgress): void
    {
        $this->donorboxDonationService->run($file, $onProgress);
    }

    protected function persistNew(ImportJob $job): void
    {
        foreach ($this->donorboxDonationService->getDonations() as $donation) {
            if (null === $donation->getId()) {
                $this->entityManager->persist($donation);
            }
        }
    }

    protected function buildResults(ImportJob $job): array
    {
        $this->entityManager->getUnitOfWork()->computeChangeSets();

        $created = [];
        $updated = [];
        $unchanged = 0;
        foreach ($this->donorboxDonationService->getDonations() as $donation) {
            $row = [
                'id' => $donation->getId(),
                'receiptIdentifier' => $donation->getReceiptIdentifier(),
                'receivedAt' => $this->normalize($donation->getReceivedAt()),
                'donor' => $donation->getMember()?->getDisplayName()
                    ?? trim($donation->getDonorFirstName().' '.$donation->getDonorLastName()),
                'memberLocalIdentifier' => $donation->getMember()?->getLocalIdentifier(),
                'campaign' => $donation->getCampaign(),
                'description' => $donation->getDescription(),
                'amount' => $donation->getAmount(),
                'processingFee' => $donation->getProcessingFee(),
                'netAmount' => $donation->getNetAmount(),
                'isRecurring' => $donation->getIsRecurring(),
            ];
            if (null === $donation->getId()) {
                $created[] = $row;
                continue;
            }
            $changes = $this->getChangeSet($donation, ['transactionPayload']);
            if ($changes) {
                $updated[] = $row + ['changes' => $changes];
            } else {
                ++$unchanged;
            }
        }

        return [
            'created' => $created,
            'updated' => $updated,
            'unchanged' => $unchanged,
            'warnings' => $this->donorboxDonationService->getWarningRows(),
            'errors' => $this->donorboxDonationService->getErrorRows(),
        ];
    }
}
