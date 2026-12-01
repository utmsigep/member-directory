<?php

namespace App\Tests\Service;

use App\Entity\Member;
use App\Service\CsvToMemberService;
use Doctrine\ORM\EntityManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class CsvToMemberServiceTest extends KernelTestCase
{
    protected CsvToMemberService $csvToMemberService;
    protected EntityManager $entityManager;

    public function setup(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $this->csvToMemberService = $container->get(CsvToMemberService::class);
        $this->entityManager = $container->get('doctrine.orm.entity_manager');

        $this->entityManager->beginTransaction();
    }

    public function tearDown(): void
    {
        $this->entityManager->rollback();
    }

    public function testRun()
    {
        $mockFile = new UploadedFile(dirname(__FILE__).'/fixtures/members.csv', 'members.csv', 'text/csv', null, true);
        $this->csvToMemberService->run($mockFile);
        $members = $this->csvToMemberService->getMembers();
        $errors = $this->csvToMemberService->getErrors();
        $this->assertEquals([], $errors);
        $this->assertEquals(count($members), 10);

        // Asserts that no member data was inadvertently updated
        // (except for null to an empty string)
        foreach ($members as $member) {
            $unitOfWork = $this->entityManager->getUnitOfWork();
            $unitOfWork->computeChangeSets();
            $changes = $unitOfWork->getEntityChangeSet($member);
            foreach ($changes as $key => $changeArray) {
                $this->assertEquals($changeArray[0], $changeArray[1]);
            }
        }
    }

    public function testRunWithLegacyHeadings()
    {
        $mockFile = new UploadedFile(dirname(__FILE__).'/fixtures/members-legacy-headings.csv', 'members.csv', 'text/csv', null, true);
        $this->csvToMemberService->run($mockFile);
        $members = $this->csvToMemberService->getMembers();
        $errors = $this->csvToMemberService->getErrors();
        $this->assertEquals([], $errors);
        $this->assertEquals(count($members), 10);

        // Asserts that no member data was inadvertently updated
        // (except for null to an empty string)
        foreach ($members as $member) {
            $unitOfWork = $this->entityManager->getUnitOfWork();
            $unitOfWork->computeChangeSets();
            $changes = $unitOfWork->getEntityChangeSet($member);
            foreach ($changes as $key => $changeArray) {
                $this->assertEquals($changeArray[0], $changeArray[1]);
            }
        }
    }

    public function testRunWithUpdates()
    {
        $mockFile = new UploadedFile(dirname(__FILE__).'/fixtures/members-with-updates.csv', 'members.csv', 'text/csv', null, true);
        $this->csvToMemberService->run($mockFile);
        $members = $this->csvToMemberService->getMembers();
        $errors = $this->csvToMemberService->getErrors();
        $this->assertEquals([], $errors);
        $this->assertEquals(count($members), 1);

        $unitOfWork = $this->entityManager->getUnitOfWork();
        $unitOfWork->computeChangeSets();
        $changes = $unitOfWork->getEntityChangeSet($members[1]);

        $this->assertEquals('cjenkens@example.com', $changes['primaryEmail'][0]);
        $this->assertEquals('cjenkens@example.org', $changes['primaryEmail'][1]);

        $this->assertEquals('(804) 353-1901', $changes['primaryTelephoneNumber'][0]);
        $this->assertEquals('', $changes['primaryTelephoneNumber'][1]);

        $this->assertEquals('Member', (string) $changes['status'][0]);
        $this->assertEquals('Alumnus', (string) $changes['status'][1]);

        $this->assertTrue(!isset($changes['country']), 'Country set to US, rewritten to United States');
    }

    public function testRunWithGroupRoster()
    {
        $this->runGroupRoster();
        $members = $this->csvToMemberService->getMembers();

        $this->assertSame([1, 2, 4], array_keys($members));

        $carter = $members[1];
        $this->assertNotNull($carter->getId(), 'Matched existing member by Salesforce ID');
        $this->assertSame('Cart', $carter->getPreferredName());
        $this->assertSame(1905, $carter->getClassYear());
        $this->assertSame('1882-04-09', $carter->getBirthDate()->format('Y-m-d'));
        $this->assertSame('1901-11-01', $carter->getJoinDate()->format('Y-m-d'));
        $this->assertSame('Alumnus', (string) $carter->getStatus());

        $zed = $members[4];
        $this->assertNull($zed->getId());
        $this->assertSame('0033i00000TESTAAA', $zed->getExternalIdentifier());
        $this->assertSame('1-0100', $zed->getLocalIdentifier());
        $this->assertSame(2020, $zed->getClassYear());
        $this->assertSame('United States', $zed->getMailingCountry());
    }

    public function testAddressCaseChangeDoesNotUpdate()
    {
        $this->runGroupRoster();
        $carter = $this->csvToMemberService->getMembers()[1];

        $unitOfWork = $this->entityManager->getUnitOfWork();
        $unitOfWork->computeChangeSets();
        $changes = $unitOfWork->getEntityChangeSet($carter);

        $this->assertArrayNotHasKey('mailingAddressLine1', $changes);
        $this->assertArrayNotHasKey('mailingCity', $changes);
        $this->assertArrayNotHasKey('mailingState', $changes);
        $this->assertSame('310 South Blvd', $carter->getMailingAddressLine1());
    }

    public function testPlaceholderLocalIdentifierIgnored()
    {
        $this->runGroupRoster();
        $gaw = $this->csvToMemberService->getMembers()[2];

        $this->assertSame('1-0002', $gaw->getLocalIdentifier());
        $this->assertSame('Ben', $gaw->getPreferredName());
    }

    public function testUnknownStatusDoesNotUpdate()
    {
        $this->runGroupRoster();
        $errors = $this->csvToMemberService->getErrors();

        $this->assertSame([3 => 'Row 4: status: "Resigned" does not exist'], $errors);
        $this->assertSame([[
            'row' => 4,
            'externalIdentifier' => '7faf90b45272b13e267115bdb0de7d3f',
            'localIdentifier' => '1-0003',
            'name' => 'Will Carter',
            'primaryEmail' => 'wcarter@example.org',
            'status' => 'Resigned',
            'messages' => ['status: "Resigned" does not exist'],
        ]], $this->csvToMemberService->getErrorRows());

        $carter = $this->entityManager->getRepository(Member::class)->findOneBy([
            'externalIdentifier' => '7faf90b45272b13e267115bdb0de7d3f',
        ]);
        $unitOfWork = $this->entityManager->getUnitOfWork();
        $unitOfWork->computeChangeSets();
        $this->assertSame([], $unitOfWork->getEntityChangeSet($carter));
        $this->assertNotSame('1 Changed St', $carter->getMailingAddressLine1());
    }

    private function runGroupRoster(): void
    {
        $mockFile = new UploadedFile(dirname(__FILE__).'/fixtures/members-group-roster.csv', 'members.csv', 'text/csv', null, true);
        $this->csvToMemberService->run($mockFile);
    }
}
