<?php

namespace App\Tests\MessageHandler;

use App\Entity\Donation;
use App\Entity\ImportJob;
use App\Message\ImportDonations;
use App\MessageHandler\ImportDonationsHandler;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class ImportDonationsHandlerTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private ImportDonationsHandler $handler;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = static::getContainer()->get('doctrine.orm.entity_manager');
        $this->handler = static::getContainer()->get(ImportDonationsHandler::class);
        $this->entityManager->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->entityManager->rollback();
        parent::tearDown();
    }

    public function testDryRunStoresResultsWithoutSaving()
    {
        $jobId = $this->createJob(true);

        ($this->handler)(new ImportDonations($jobId));

        $this->entityManager->clear();
        $job = $this->entityManager->find(ImportJob::class, $jobId);
        $this->assertSame(ImportJob::STATUS_COMPLETE, $job->getStatus());
        $this->assertSame(7, $job->getTotalRows());

        $results = $job->getResults();
        $this->assertCount(3, $results['created']);
        $this->assertCount(1, $results['updated']);
        $this->assertSame(0, $results['unchanged']);
        $this->assertCount(1, $results['warnings']);
        $this->assertCount(3, $results['errors']);
        $this->assertSame(
            ['Capital Campaign Contribution', 'Capital Campaign Pledge'],
            $results['updated'][0]['changes']['description']
        );
        $this->assertArrayNotHasKey('transactionPayload', $results['updated'][0]['changes']);

        $repository = $this->entityManager->getRepository(Donation::class);
        $this->assertNull($repository->findOneBy(['receiptIdentifier' => '9000001']));
        $this->assertSame('Capital Campaign Contribution', $repository->findOneBy(['receiptIdentifier' => '11011901-001'])->getDescription());
    }

    public function testImportSavesAndReimportIsUnchanged()
    {
        ($this->handler)(new ImportDonations($this->createJob(false)));

        $this->entityManager->clear();
        $repository = $this->entityManager->getRepository(Donation::class);
        $saved = $repository->findOneBy(['receiptIdentifier' => '9000003']);
        $this->assertSame('Jane', $saved->getDonorFirstName());
        $this->assertSame('Capital Campaign Pledge', $repository->findOneBy(['receiptIdentifier' => '11011901-001'])->getDescription());
        $this->assertNull($repository->findOneBy(['receiptIdentifier' => '9000004']));

        $jobId = $this->createJob(true);
        ($this->handler)(new ImportDonations($jobId));

        $this->entityManager->clear();
        $results = $this->entityManager->find(ImportJob::class, $jobId)->getResults();
        $this->assertCount(0, $results['created']);
        $this->assertCount(0, $results['updated']);
        $this->assertSame(4, $results['unchanged']);
        $this->assertCount(1, $results['warnings'], 'Unmatched donations are reported until a member is linked');
    }

    private function createJob(bool $dryRun): int
    {
        $path = tempnam(sys_get_temp_dir(), 'import');
        copy(dirname(__DIR__).'/Service/fixtures/donations-donorbox.csv', $path);
        $job = (new ImportJob())
            ->setType(ImportJob::TYPE_DONATION)
            ->setOriginalFilename('donations.csv')
            ->setStoredPath($path)
            ->setDryRun($dryRun);
        $this->entityManager->persist($job);
        $this->entityManager->flush();

        return $job->getId();
    }
}
