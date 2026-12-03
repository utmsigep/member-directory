<?php

namespace App\Service;

use App\Entity\Donation;
use App\Entity\Member;
use Doctrine\ORM\EntityManagerInterface;
use League\Csv\Reader as CsvReader;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Validator\ValidatorInterface;

class DonorboxDonationService
{
    public const COLUMN_MAPPINGS = [
        'receiptIdentifier' => ['Receipt Id', 'Receipt ID'],
        'receivedAt' => ['Donated At'],
        'status' => ['Status'],
        'donorEmail' => ['Donor Email', 'Email'],
        'donorFirstName' => ["Donor's First Name", 'Donor First Name', 'First Name'],
        'donorLastName' => ["Donor's Last Name", 'Donor Last Name', 'Last Name'],
        'name' => ['Name'],
        'campaign' => ['Campaign'],
        'description' => ['Amount Description'],
        'amount' => ['Amount'],
        'currency' => ['Currency'],
        'processingFee' => ['Processing Fee'],
        'platformFee' => ['Platform Fee'],
        'totalFee' => ['Total Fee'],
        'netAmount' => ['Net Amount'],
        'donorComment' => ['Donor Comment'],
        'internalNotes' => ['Internal Notes'],
        'donationType' => ['Payment Method', 'Donation Type'],
        'cardType' => ['Card Type'],
        'lastFour' => ['Last 4 Digits', 'Last4'],
        'isAnonymous' => ['Make Donation Anonymous'],
        'isRecurring' => ['Recurring Donation'],
    ];

    private const IMPORTABLE_STATUSES = ['paid'];

    /** @var Donation[] */
    protected array $donations = [];

    protected array $errors = [];

    protected array $warnings = [];

    protected array $rowRecords = [];

    public function __construct(
        protected EntityManagerInterface $entityManager,
        protected ValidatorInterface $validator,
    ) {
    }

    public function getDonations(): array
    {
        return $this->donations;
    }

    public function getErrorRows(): array
    {
        return $this->buildRows($this->errors);
    }

    public function getWarningRows(): array
    {
        return $this->buildRows($this->warnings);
    }

    public function run(File $file, ?callable $onProgress = null): void
    {
        if ($file instanceof UploadedFile && !$file->isValid()) {
            throw new \Exception('Uploaded file is invalid.');
        }

        $csv = CsvReader::from($file->getPathname());
        $csv->setHeaderOffset(0);

        $header = $csv->getHeader();
        foreach (['receiptIdentifier', 'amount'] as $required) {
            if (!array_intersect(self::COLUMN_MAPPINGS[$required], $header)) {
                throw new \Exception(sprintf('File must have a `%s` column.', self::COLUMN_MAPPINGS[$required][0]));
            }
        }

        $total = count($csv);
        $processed = 0;
        $seenReceipts = [];
        $repository = $this->entityManager->getRepository(Donation::class);

        foreach ($csv->getRecords() as $i => $csvRecord) {
            if ($onProgress) {
                $onProgress($processed++, $total);
            }
            $this->rowRecords[$i] = $csvRecord;

            $receiptIdentifier = $this->findMappedValue('receiptIdentifier', $csvRecord);
            if (!$receiptIdentifier) {
                $this->errors[$i][] = 'Receipt Id: missing';
                continue;
            }
            if (isset($seenReceipts[$receiptIdentifier])) {
                $this->errors[$i][] = sprintf('Receipt Id: duplicate of row %d', $seenReceipts[$receiptIdentifier] + 1);
                continue;
            }
            $seenReceipts[$receiptIdentifier] = $i;
            $status = $this->findMappedValue('status', $csvRecord);
            if ($status && !in_array(strtolower($status), self::IMPORTABLE_STATUSES, true)) {
                $this->errors[$i][] = sprintf('Status: "%s" is not importable', $status);
                continue;
            }
            $amount = $this->formatCurrency($this->findMappedValue('amount', $csvRecord));
            if (null === $amount) {
                $this->errors[$i][] = sprintf('Amount: "%s" is not a number', $this->findMappedValue('amount', $csvRecord));
                continue;
            }
            $receivedAt = null;
            if ($this->findMappedValue('receivedAt', $csvRecord)) {
                try {
                    $receivedAt = new \DateTimeImmutable($this->findMappedValue('receivedAt', $csvRecord));
                } catch (\Exception) {
                    $this->errors[$i][] = sprintf('Donated At: "%s" is not a valid date', $this->findMappedValue('receivedAt', $csvRecord));
                    continue;
                }
            }

            $donation = $repository->findOneBy(['receiptIdentifier' => $receiptIdentifier]) ?? new Donation();
            $donation->setReceiptIdentifier($receiptIdentifier);

            $member = $this->findMember($csvRecord);
            if ($member) {
                $donation->setMember($member);
            } elseif (!$donation->getMember()) {
                $this->warnings[$i][] = 'No matching member; saved with donor name only';
                $donation->setDonorFirstName($this->findMappedValue('donorFirstName', $csvRecord));
                $donation->setDonorLastName($this->findMappedValue('donorLastName', $csvRecord));
            }

            // Compare by date so re-imports don't churn on time zone differences
            if ($receivedAt && (null === $donation->getId() || $donation->getReceivedAt()->format('Y-m-d') !== $receivedAt->format('Y-m-d'))) {
                $donation->setReceivedAt($receivedAt);
            }

            // Roll the Donorbox platform fee into the processing fee rather than tracking it separately
            $fee = $this->formatCurrency($this->findMappedValue('totalFee', $csvRecord))
                ?? number_format(
                    (float) $this->formatCurrency($this->findMappedValue('processingFee', $csvRecord))
                    + (float) $this->formatCurrency($this->findMappedValue('platformFee', $csvRecord)),
                    2, '.', ''
                );
            $netAmount = $this->formatCurrency($this->findMappedValue('netAmount', $csvRecord))
                ?? number_format((float) $amount - (float) $fee, 2, '.', '');

            $donation->setAmount($amount);
            $donation->setProcessingFee($fee);
            $donation->setNetAmount($netAmount);

            if ($this->findMappedValue('campaign', $csvRecord)) {
                $donation->setCampaign($this->findMappedValue('campaign', $csvRecord));
            }
            if ($this->findMappedValue('currency', $csvRecord)) {
                $donation->setCurrency($this->findMappedValue('currency', $csvRecord));
            }
            if ($this->findMappedValue('donationType', $csvRecord)) {
                $donation->setDonationType($this->findMappedValue('donationType', $csvRecord));
            }
            foreach (['description', 'donorComment', 'internalNotes', 'cardType', 'lastFour'] as $field) {
                $value = $this->findMappedValue($field, $csvRecord);
                if (null !== $value) {
                    $donation->{'set'.ucfirst($field)}('' === $value ? null : $value);
                }
            }
            foreach (['isAnonymous', 'isRecurring'] as $field) {
                $value = $this->findMappedValue($field, $csvRecord);
                if (null !== $value || null === $donation->{'get'.ucfirst($field)}()) {
                    $donation->{'set'.ucfirst($field)}($this->formatBoolean($value));
                }
            }
            $donation->setTransactionPayload($csvRecord);

            foreach ($this->validator->validate($donation) as $error) {
                $this->errors[$i][] = sprintf('%s: %s', $error->getPropertyPath(), $error->getMessage());
            }

            // Discard changes to managed entities so a later flush() doesn't save a failed row
            if (isset($this->errors[$i])) {
                unset($this->warnings[$i]);
                if ($this->entityManager->contains($donation)) {
                    $this->entityManager->detach($donation);
                }
                continue;
            }

            $this->donations[$i] = $donation;
        }

        if ($onProgress) {
            $onProgress($total, $total);
        }
    }

    public function getAllowedHeaders(): array
    {
        return array_map(fn (array $headers) => $headers[0], array_values(self::COLUMN_MAPPINGS));
    }

    public function findMappedValue(string $key, array $csvRow): ?string
    {
        foreach (self::COLUMN_MAPPINGS[$key] ?? [] as $header) {
            if (isset($csvRow[$header])) {
                return trim($csvRow[$header]);
            }
        }

        return null;
    }

    private function findMember(array $csvRecord): ?Member
    {
        $repository = $this->entityManager->getRepository(Member::class);
        $email = $this->findMappedValue('donorEmail', $csvRecord);
        $firstName = $this->findMappedValue('donorFirstName', $csvRecord);
        $lastName = $this->findMappedValue('donorLastName', $csvRecord);

        if ($email && $member = $repository->findOneBy(['primaryEmail' => $email])) {
            return $member;
        }
        if ($firstName && $lastName) {
            return $repository->findOneBy(['firstName' => $firstName, 'lastName' => $lastName])
                ?? $repository->findOneBy(['preferredName' => $firstName, 'lastName' => $lastName]);
        }

        return null;
    }

    private function buildRows(array $messagesByRow): array
    {
        $rows = [];
        foreach ($messagesByRow as $i => $messages) {
            $record = $this->rowRecords[$i] ?? [];
            $rows[] = [
                'row' => $i + 1,
                'receiptIdentifier' => $this->findMappedValue('receiptIdentifier', $record),
                'receivedAt' => $this->findMappedValue('receivedAt', $record),
                'name' => $this->findMappedValue('name', $record)
                    ?: trim($this->findMappedValue('donorFirstName', $record).' '.$this->findMappedValue('donorLastName', $record)),
                'email' => $this->findMappedValue('donorEmail', $record),
                'amount' => $this->findMappedValue('amount', $record),
                'messages' => $messages,
            ];
        }

        return $rows;
    }

    private function formatCurrency(?string $value): ?string
    {
        $value = preg_replace('/[^0-9.\-]/', '', $value ?? '');
        if (!is_numeric($value)) {
            return null;
        }

        return number_format((float) $value, 2, '.', '');
    }

    private function formatBoolean(?string $value): bool
    {
        return in_array(strtoupper((string) $value), ['1', 'Y', 'YES', 'TRUE', 'T', 'CHECKED'], true);
    }
}
