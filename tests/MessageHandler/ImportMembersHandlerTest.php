<?php

namespace App\Tests\MessageHandler;

use App\Entity\ImportJob;
use App\Entity\Member;
use App\Message\ImportMembers;
use App\MessageHandler\ImportMembersHandler;
use App\Service\GeocoderService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class ImportMembersHandlerTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private ImportMembersHandler $handler;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = static::getContainer()->get('doctrine.orm.entity_manager');
        $this->handler = static::getContainer()->get(ImportMembersHandler::class);
        $this->entityManager->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->entityManager->rollback();
        parent::tearDown();
    }

    public function testDryRunStoresResultsWithoutSavingMembers()
    {
        $path = tempnam(sys_get_temp_dir(), 'import');
        copy(dirname(__DIR__).'/Service/fixtures/members-group-roster.csv', $path);
        $jobId = $this->createJob($path, true);

        ($this->handler)(new ImportMembers($jobId));

        $this->entityManager->clear();
        $job = $this->entityManager->find(ImportJob::class, $jobId);
        $this->assertSame(ImportJob::STATUS_COMPLETE, $job->getStatus());
        $this->assertSame(4, $job->getTotalRows());
        $this->assertSame(4, $job->getProcessedRows());
        $this->assertNull($job->getStoredPath());
        $this->assertFileDoesNotExist($path);

        $results = $job->getResults();
        $this->assertCount(2, $results['updated']);
        $this->assertCount(1, $results['created']);
        $this->assertCount(1, $results['errors']);
        $this->assertSame(['Carter', 'Cart'], $results['updated'][0]['changes']['preferredName']);
        $this->assertSame([1902, 1905], $results['updated'][0]['changes']['classYear']);

        $carter = $this->entityManager->getRepository(Member::class)->findOneBy(['localIdentifier' => '1-0001']);
        $this->assertSame('Carter', $carter->getPreferredName());
        $this->assertNull($this->entityManager->getRepository(Member::class)->findOneBy(['externalIdentifier' => '0033i00000TESTAAA']));
    }

    public function testImportOnlyGeocodesChangedAddresses()
    {
        $geocodedStreets = [];
        $httpClient = new MockHttpClient(function ($method, $url, $options) use (&$geocodedStreets) {
            parse_str(parse_url($url, PHP_URL_QUERY), $query);
            $geocodedStreets[] = trim($query['street']);

            return new MockResponse(json_encode(['result' => ['addressMatches' => [['coordinates' => ['x' => -77.4, 'y' => 37.5]]]]]));
        });
        static::getContainer()->get(GeocoderService::class)->setHttpClient($httpClient);

        $path = tempnam(sys_get_temp_dir(), 'import');
        copy(dirname(__DIR__).'/Service/fixtures/members-group-roster.csv', $path);
        $jobId = $this->createJob($path, false);

        ($this->handler)(new ImportMembers($jobId));

        $this->assertSame(['100 Main St'], $geocodedStreets, 'Only the new member is geocoded; case-only address changes are not');
        $this->entityManager->clear();
        $this->assertSame(ImportJob::STATUS_COMPLETE, $this->entityManager->find(ImportJob::class, $jobId)->getStatus());
        $this->assertNotNull($this->entityManager->getRepository(Member::class)->findOneBy(['externalIdentifier' => '0033i00000TESTAAA']));
    }

    public function testMissingFileMarksJobFailed()
    {
        $jobId = $this->createJob('/nonexistent/import.csv', false);

        try {
            ($this->handler)(new ImportMembers($jobId));
            $this->fail('Expected exception');
        } catch (UnrecoverableMessageHandlingException) {
        }

        $this->entityManager->clear();
        $job = $this->entityManager->find(ImportJob::class, $jobId);
        $this->assertSame(ImportJob::STATUS_FAILED, $job->getStatus());
        $this->assertNotEmpty($job->getFailureMessage());
    }

    private function createJob(string $path, bool $dryRun): int
    {
        $job = (new ImportJob())
            ->setOriginalFilename('roster.csv')
            ->setStoredPath($path)
            ->setDryRun($dryRun);
        $this->entityManager->persist($job);
        $this->entityManager->flush();

        return $job->getId();
    }
}
