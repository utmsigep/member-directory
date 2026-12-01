<?php

namespace App\Service;

use App\Entity\Member;
use App\Entity\MemberStatus;
use Doctrine\ORM\EntityManagerInterface;
use League\Csv\Reader as CsvReader;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Validator\ValidatorInterface;

class CsvToMemberService
{
    public const COLUMN_MAPPINGS = [
        'localIdentifier' => [
            'Local Identifier',
            'Local ID',
            'Chapter Number',
            'Chapter ID',
            'Brother Id',
            'Sister Id',
        ],
        'externalIdentifier' => [
            'External Identifier',
            'External ID',
            'National Number',
            'National ID',
            'Salesforce ID',
        ],
        'prefix' => [
            'Prefix',
            'Salutation',
        ],
        'firstName' => [
            'First Name',
            'First',
        ],
        'middleName' => [
            'Middle Name',
            'Middle',
            'Middle Initial',
            'Middle Initials',
            'MI',
        ],
        'preferredName' => [
            'Preferred Name',
            'Preferred First Name',
            'Preferred',
            'Nickname',
            'Nick',
        ],
        'lastName' => [
            'Last Name',
            'Last',
            'Surname',
        ],
        'suffix' => [
            'Suffix',
        ],
        'status' => [
            'Status',
            'Status Code',
            'Member Status',
            'Member Status Code',
        ],
        'birthDate' => [
            'Birth Date',
            'Birthdate',
            'Birthday',
            'Birth',
            'Birthday Date',
            'Date of Birth',
        ],
        'joinDate' => [
            'Join Date',
            'Join',
            'Joined',
            'SigEp Joined Date',
            'SigEp Join Date',
        ],
        'classYear' => [
            'Class Year',
            'Class',
            'Graduation Year',
            'Year',
            'Alum Date',
        ],
        'isDeceased' => [
            'Is Deceased',
            'Is Deceased?',
            'Deceased',
            'Deceased?',
        ],
        'employer' => [
            'Employer',
            'Employer Name',
        ],
        'jobTitle' => [
            'Job Title',
            'Job',
            'Title',
        ],
        'occupation' => [
            'Occupation',
            'Occupation Name',
            'Industry',
        ],
        'primaryEmail' => [
            'Primary Email',
            'Email',
            'Email Address',
            'E-mail',
            'E-mail Address',
        ],
        'primaryTelephoneNumber' => [
            'Primary Telephone Number',
            'Telephone',
            'Telephone Number',
            'Phone',
            'Phone Number',
            'Mobile',
            'Mobile Number',
            'Cell',
            'Cell Number',
        ],
        'mailingAddress' => [
            'Mailing Address',
            'Street Address',
            'Address',
            'Primary Address',
        ],
        'mailingAddressLine1' => [
            'Mailing Address Line 1',
            'Address Line 1',
            'Address 1',
            'Line 1',
            'Primary Street',
        ],
        'mailingAddressLine2' => [
            'Mailing Address Line 2',
            'Address Line 2',
            'Address 2',
            'Line 2',
        ],
        'mailingCity' => [
            'Mailing City',
            'City',
            'Primary City',
        ],
        'mailingState' => [
            'Mailing State',
            'State',
            'Province',
            'Province/State',
            'State/Province',
            'Primary State',
        ],
        'mailingPostalCode' => [
            'Mailing Postal Code',
            'Postal Code',
            'Postal',
            'Zip',
            'Zip Code',
            'Zip/Postal Code',
            'Postal Code/Zip',
            'Postal/Zip Code',
            'Primary Zip',
        ],
        'mailingCountry' => [
            'Mailing Country',
            'Country',
            'Country/Region',
            'Primary Country',
        ],
        'mailingLatitude' => [
            'Mailing Latitude',
            'Latitude',
            'Lat',
        ],
        'mailingLongitude' => [
            'Mailing Longitude',
            'Longitude',
            'Long',
            'Lng',
        ],
        'isLost' => [
            'Is Lost',
            'Lost',
            'Lost?',
        ],
        'isLocalDoNotContact' => [
            'Is Do Not Contact',
            'Do Not Contact',
            'Do Not Contact?',
        ],
        'directoryNotes' => [
            'Directory Notes',
            'Notes',
            'Note',
        ],
    ];

    protected $entityManager;

    protected $validator;

    protected $memberStatusMap;

    protected $members = [];

    protected $errors = [];

    protected $errorRecords = [];

    public function __construct(EntityManagerInterface $entityManager, ValidatorInterface $validator)
    {
        $this->entityManager = $entityManager;
        $this->validator = $validator;
    }

    public function getMembers()
    {
        return $this->members;
    }

    public function getErrors()
    {
        $consolidated = [];
        foreach ($this->errors as $i => $rowErrors) {
            $rowNumber = $i + 1;
            $consolidated[$i] = "Row {$rowNumber}: ".join('; ', $rowErrors);
        }

        return $consolidated;
    }

    public function getErrorRows(): array
    {
        $rows = [];
        foreach ($this->errors as $i => $messages) {
            $record = $this->errorRecords[$i] ?? [];
            $rows[] = [
                'row' => $i + 1,
                'externalIdentifier' => $this->findMappedValue('externalIdentifier', $record),
                'localIdentifier' => $this->findMappedValue('localIdentifier', $record),
                'name' => trim(($this->findMappedValue('preferredName', $record) ?: $this->findMappedValue('firstName', $record)).' '.$this->findMappedValue('lastName', $record)),
                'primaryEmail' => $this->findMappedValue('primaryEmail', $record),
                'status' => $this->findMappedValue('status', $record),
                'messages' => $messages,
            ];
        }

        return $rows;
    }

    public function run(File $file, ?callable $onProgress = null)
    {
        if ($file instanceof UploadedFile && !$file->isValid()) {
            throw new \Exception('Uploaded file is invalid.');
        }

        $this->loadMemberStatusMapping();

        // Parse loaded file
        $csv = CsvReader::createFromPath($file->getPath().DIRECTORY_SEPARATOR.$file->getFileName(), 'r');
        $csv->setHeaderOffset(0);
        $total = count($csv);
        $processed = 0;

        // Main import loop
        foreach ($csv->getRecords() as $i => $csvRecord) {
            if ($onProgress) {
                $onProgress($processed++, $total);
            }
            $status = $this->findMappedValue('status', $csvRecord);
            if (null !== $status && !isset($this->memberStatusMap[$status])) {
                $this->errors[$i][] = sprintf('status: "%s" does not exist', $status);
                $this->errorRecords[$i] = $csvRecord;
                continue;
            }

            $externalIdentifier = $this->findMappedValue('externalIdentifier', $csvRecord);
            $localIdentifier = $this->findMappedValue('localIdentifier', $csvRecord);
            if (null !== $localIdentifier && $this->isPlaceholderLocalIdentifier($localIdentifier)) {
                $localIdentifier = null;
            }
            $firstName = $this->findMappedValue('firstName', $csvRecord);
            $lastName = $this->findMappedValue('lastName', $csvRecord);
            $primaryEmail = $this->findMappedValue('primaryEmail', $csvRecord);

            // Locate existing member record or create new
            $member = null;
            if ($externalIdentifier) {
                $member = $this->entityManager->getRepository(Member::class)->findOneBy([
                    'externalIdentifier' => $externalIdentifier,
                ]);
            }
            if (null === $member && $localIdentifier) {
                $member = $this->entityManager->getRepository(Member::class)->findOneBy([
                    'localIdentifier' => $localIdentifier,
                ]);
            }
            if (null === $member && $primaryEmail) {
                $member = $this->entityManager->getRepository(Member::class)->findOneBy([
                    'primaryEmail' => $primaryEmail,
                ]);
            }
            if (null === $member && $firstName && $lastName) {
                $member = $this->entityManager->getRepository(Member::class)->findOneBy([
                    'firstName' => $firstName,
                    'lastName' => $lastName,
                ]);
            }
            if (null === $member && $firstName && $lastName) {
                $member = $this->entityManager->getRepository(Member::class)->findOneBy([
                    'preferredName' => $firstName,
                    'lastName' => $lastName,
                ]);
            }
            if (null === $member) {
                $member = new Member();
            }

            // Populate fields if set
            if (null !== $this->findMappedValue('externalIdentifier', $csvRecord)) {
                $member->setExternalIdentifier($this->findMappedValue('externalIdentifier', $csvRecord));
            }
            if (null !== $localIdentifier) {
                $member->setLocalIdentifier($localIdentifier);
            }
            if (null !== $this->findMappedValue('prefix', $csvRecord)) {
                $member->setPrefix($this->findMappedValue('prefix', $csvRecord));
            }
            if (null !== $this->findMappedValue('firstName', $csvRecord)) {
                $member->setFirstName($this->findMappedValue('firstName', $csvRecord));
            }
            if (null !== $this->findMappedValue('preferredName', $csvRecord)) {
                $member->setPreferredName($this->findMappedValue('preferredName', $csvRecord));
            }
            if (null !== $this->findMappedValue('middleName', $csvRecord)) {
                $member->setMiddleName($this->findMappedValue('middleName', $csvRecord));
            }
            if (null !== $this->findMappedValue('lastName', $csvRecord)) {
                $member->setLastName($this->findMappedValue('lastName', $csvRecord));
            }
            if (null !== $this->findMappedValue('suffix', $csvRecord)) {
                $member->setSuffix($this->findMappedValue('suffix', $csvRecord));
            }
            if ($this->findMappedValue('birthDate', $csvRecord) && strtotime($this->findMappedValue('birthDate', $csvRecord))) {
                $member->setBirthDate(new \DateTime($this->findMappedValue('birthDate', $csvRecord)));
            }
            if ($this->findMappedValue('joinDate', $csvRecord) && strtotime($this->findMappedValue('joinDate', $csvRecord))) {
                $member->setJoinDate(new \DateTime($this->findMappedValue('joinDate', $csvRecord)));
            }
            if (null !== $this->findMappedValue('classYear', $csvRecord) && '' !== $this->findMappedValue('classYear', $csvRecord)) {
                if (0 === (int) $this->findMappedValue('classYear', $csvRecord)) {
                    $this->errors[$i][] = sprintf(
                        'Invalid class year: %s',
                        $this->findMappedValue('classYear', $csvRecord)
                    );
                } else {
                    $classYear = $this->findMappedValue('classYear', $csvRecord);
                    if (preg_match('/^\d{1,2}\/\d{1,2}\/\d{4}$/', $classYear)) {
                        $classYear = explode('/', $classYear);
                        $classYear = $classYear[2];
                    }
                    $member->setClassYear((int) $classYear);
                }
            }
            if (null !== $this->findMappedValue('employer', $csvRecord)) {
                $member->setEmployer($this->findMappedValue('employer', $csvRecord));
            }
            if (null !== $this->findMappedValue('jobTitle', $csvRecord)) {
                $member->setJobTitle($this->findMappedValue('jobTitle', $csvRecord));
            }
            if (null !== $this->findMappedValue('occupation', $csvRecord)) {
                $member->setOccupation($this->findMappedValue('occupation', $csvRecord));
            }
            if (null !== $this->findMappedValue('primaryEmail', $csvRecord)) {
                $member->setPrimaryEmail($this->findMappedValue('primaryEmail', $csvRecord));
            }
            if (null !== $this->findMappedValue('primaryTelephoneNumber', $csvRecord)) {
                $member->setPrimaryTelephoneNumber($this->findMappedValue('primaryTelephoneNumber', $csvRecord));
            }
            if (null !== $this->findMappedValue('mailingAddress', $csvRecord)) {
                $mailingAddress = explode("\n", $this->findMappedValue('mailingAddress', $csvRecord));
                $this->setMailingField($member, 'AddressLine1', $mailingAddress[0]);
                $this->setMailingField($member, 'AddressLine2', isset($mailingAddress[1]) ? $mailingAddress[1] : '');
            } else {
                if (null !== $this->findMappedValue('mailingAddressLine1', $csvRecord)) {
                    $this->setMailingField($member, 'AddressLine1', $this->findMappedValue('mailingAddressLine1', $csvRecord));
                }
                if (null !== $this->findMappedValue('mailingAddressLine2', $csvRecord)) {
                    $this->setMailingField($member, 'AddressLine2', $this->findMappedValue('mailingAddressLine2', $csvRecord));
                }
            }
            if (null !== $this->findMappedValue('mailingCity', $csvRecord)) {
                $this->setMailingField($member, 'City', $this->findMappedValue('mailingCity', $csvRecord));
            }
            if (null !== $this->findMappedValue('mailingState', $csvRecord)) {
                $this->setMailingField($member, 'State', $this->findMappedValue('mailingState', $csvRecord));
            }
            if (null !== $this->findMappedValue('mailingPostalCode', $csvRecord)) {
                $this->setMailingField($member, 'PostalCode', $this->findMappedValue('mailingPostalCode', $csvRecord));
            }
            if (null !== $this->findMappedValue('mailingCountry', $csvRecord)) {
                $mailingCountry = $this->findMappedValue('mailingCountry', $csvRecord);
                switch ($mailingCountry) {
                    case 'United States of America':
                    case 'United States':
                    case 'USA':
                    case 'US':
                        $mailingCountry = 'United States';
                        break;
                    case 'Canada':
                    case 'CA':
                        $mailingCountry = 'Canada';
                        break;
                    case 'Mexico':
                    case 'MX':
                        $mailingCountry = 'Mexico';
                        break;
                }
                $this->setMailingField($member, 'Country', $mailingCountry);
            }
            if (null !== $this->findMappedValue('mailingLatitude', $csvRecord) && is_float($this->findMappedValue('mailingLatitude', $csvRecord))) {
                $member->setMailingLatitude($this->findMappedValue('mailingLatitude', $csvRecord));
            }
            if (null !== $this->findMappedValue('mailingLongitude', $csvRecord) && is_float($this->findMappedValue('mailingLongitude', $csvRecord))) {
                $member->setMailingLongitude($this->findMappedValue('mailingLongitude', $csvRecord));
            }
            if (null !== $this->findMappedValue('isDeceased', $csvRecord)) {
                $member->setIsDeceased($this->formatBoolean($this->findMappedValue('isDeceased', $csvRecord)));
            }
            if (null !== $this->findMappedValue('isLost', $csvRecord)) {
                $member->setIsLost($this->formatBoolean($this->findMappedValue('isLost', $csvRecord)));
            }
            if ($this->findMappedValue('isLocalDoNotContact', $csvRecord)) {
                $member->setIsLocalDoNotContact($this->formatBoolean($this->findMappedValue('isLocalDoNotContact', $csvRecord)));
            }
            if (null !== $this->findMappedValue('directoryNotes', $csvRecord)) {
                $member->setDirectoryNotes($this->findMappedValue('directoryNotes', $csvRecord));
            }
            if (null !== $status) {
                $member->setStatus($this->memberStatusMap[$status]);
            }
            // If elements empty, populate
            if (!$member->getPreferredName()) {
                $member->setPreferredName($member->getFirstName());
            }

            // Validate records
            foreach ($this->validator->validate($member) as $error) {
                $this->errors[$i][] = sprintf(
                    '%s: %s',
                    $error->getPropertyPath(),
                    $error->getMessage()
                );
            }

            // Discard changes to managed entities so a later flush() doesn't save a failed row
            if (isset($this->errors[$i])) {
                $this->errorRecords[$i] = $csvRecord;
                if ($this->entityManager->contains($member)) {
                    $this->entityManager->detach($member);
                }
                continue;
            }

            $this->members[$i] = $member;
        }

        if ($onProgress) {
            $onProgress($total, $total);
        }
    }

    public function getAllowedHeaders(): array
    {
        foreach (self::COLUMN_MAPPINGS as $columnMapping) {
            $allowed[] = $columnMapping[0];
        }

        return $allowed;
    }

    private function formatBoolean($bool): bool
    {
        if (is_numeric($bool)) {
            return '1' == $bool;
        }

        if (is_string($bool)) {
            $bool = strtoupper($bool);
            switch ($bool) {
                case 'Y':
                case 'YES':
                case 'ACTIVE':
                case 'TRUE':
                case 'T':
                case 'CHECKED':
                    return true;
                default:
                    return false;
            }
        }

        return (bool) $bool;
    }

    private function loadMemberStatusMapping()
    {
        $memberStatuses = $this->entityManager->getRepository(MemberStatus::class)->findBy([]);
        foreach ($memberStatuses as $memberStatus) {
            $this->memberStatusMap[$memberStatus->getCode()] = $memberStatus;
            $this->memberStatusMap[$memberStatus->getLabel()] = $memberStatus;
        }
    }

    public function findMappedValue($key, $csvRow)
    {
        if (isset($csvRow[$key])) {
            return trim($csvRow[$key]);
        }
        foreach (self::COLUMN_MAPPINGS[$key] ?? [] as $mappedValue) {
            if (isset($csvRow[$mappedValue])) {
                return trim($csvRow[$mappedValue]);
            }
        }

        return null;
    }

    private function setMailingField(Member $member, string $field, ?string $value): void
    {
        $current = $member->{'getMailing'.$field}();
        if (mb_strtolower(trim($current ?? '')) === mb_strtolower(trim($value ?? ''))) {
            return;
        }
        $member->{'setMailing'.$field}($value);
    }

    private function isPlaceholderLocalIdentifier(string $localIdentifier): bool
    {
        return 1 === preg_match('/-0+$/', $localIdentifier);
    }
}
