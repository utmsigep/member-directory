<?php

namespace App\Tests\Service;

use App\Service\DonorboxDonationService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\File\File;

class DonorboxDonationServiceTest extends KernelTestCase
{
    private DonorboxDonationService $service;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->service = static::getContainer()->get(DonorboxDonationService::class);
        $this->entityManager = static::getContainer()->get('doctrine.orm.entity_manager');
        $this->entityManager->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->entityManager->rollback();
        parent::tearDown();
    }

    public function testRun()
    {
        $this->service->run(new File(__DIR__.'/fixtures/donations-donorbox.csv'));
        $donations = array_values($this->service->getDonations());

        $this->assertCount(4, $donations);

        [$recurring, $byName, $unmatched, $existing] = $donations;

        $this->assertSame('cjenkens@example.com', $recurring->getMember()->getPrimaryEmail());
        $this->assertSame('20.05', $recurring->getAmount());
        $this->assertSame('1.18', $recurring->getProcessingFee(), 'Platform fee is rolled into the processing fee');
        $this->assertSame('18.87', $recurring->getNetAmount());
        $this->assertTrue($recurring->getIsRecurring());
        $this->assertFalse($recurring->getIsAnonymous());
        $this->assertSame('stripe', $recurring->getDonationType());
        $this->assertSame('4242', $recurring->getLastFour());
        $this->assertSame('2019-05-24', $recurring->getReceivedAt()->format('Y-m-d'));
        $this->assertNull($recurring->getDonorComment());

        $this->assertSame('Gaw', $byName->getMember()->getLastName(), 'Falls back to preferred name when email does not match');
        $this->assertSame('ach', $byName->getDonationType());
        $this->assertSame("Mail to 100 Main St\nRichmond VA 23220", $byName->getDonorComment());

        $this->assertNull($unmatched->getMember());
        $this->assertSame('Jane', $unmatched->getDonorFirstName());
        $this->assertSame('Doe', $unmatched->getDonorLastName());

        $this->assertNotNull($existing->getId());
        $this->assertNotNull($existing->getMember(), 'Existing member link is kept when the donor cannot be matched');
        $this->assertSame('Capital Campaign Pledge', $existing->getDescription());

        $warnings = $this->service->getWarningRows();
        $this->assertCount(1, $warnings);
        $this->assertSame('9000003', $warnings[0]['receiptIdentifier']);
        $this->assertSame('Jane Doe', $warnings[0]['name']);

        $errors = $this->service->getErrorRows();
        $this->assertCount(3, $errors);
        $this->assertSame(['Status: "refunded" is not importable'], $errors[0]['messages']);
        $this->assertSame(['Amount: "abc" is not a number'], $errors[1]['messages']);
        $this->assertSame(['Receipt Id: duplicate of row 2'], $errors[2]['messages']);
        $this->assertSame(8, $errors[2]['row']);
    }

    public function testMissingRequiredColumn()
    {
        $path = tempnam(sys_get_temp_dir(), 'donations');
        file_put_contents($path, "Donor Email,Amount\nfoo@example.com,10.00\n");

        try {
            $this->expectExceptionMessage('File must have a `Receipt Id` column.');
            $this->service->run(new File($path));
        } finally {
            unlink($path);
        }
    }
}
