<?php

namespace App\Tests\Controller;

use App\Entity\Member;
use App\Repository\UserRepository;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class ImportControllerTest extends WebTestCase
{
    public function testLoginRequired()
    {
        $client = static::createClient();
        $client->request('GET', '/directory/member/1-0001');
        $this->assertResponseRedirects('/login', 302);
    }

    public function testShowImport()
    {
        $client = static::createClient();
        $userRepository = static::getContainer()->get(UserRepository::class);
        $testUser = $userRepository->findOneByEmail('directory.manager@example.com');
        $client->loginUser($testUser);

        $client->request('GET', '/directory/import/');
        $this->assertResponseIsSuccessful();
        $this->assertPageTitleSame('Member Directory - Member Import');
        $this->assertSelectorTextContains('span.display-6', 'Member Import');
    }

    public function testImportWithoutCreateNew()
    {
        $client = static::createClient();
        $client->disableReboot();
        $userRepository = static::getContainer()->get(UserRepository::class);
        $client->loginUser($userRepository->findOneByEmail('directory.manager@example.com'));
        $entityManager = static::getContainer()->get('doctrine.orm.entity_manager');
        $entityManager->beginTransaction();

        try {
            $crawler = $client->request('GET', '/directory/import/');
            $form = $crawler->selectButton('Import')->form();
            $form['member_import[csv_file]']->upload(dirname(__DIR__).'/Service/fixtures/members-group-roster.csv');
            $form['member_import[create_new]']->untick();
            $form['member_import[dry_run]']->untick();
            $client->submit($form);

            $this->assertResponseRedirects();
            $this->assertMatchesRegularExpression('#/directory/import/\d+/progress$#', $client->getResponse()->headers->get('Location'));
            $client->followRedirect();
            $this->assertResponseRedirects();
            $client->followRedirect();

            $this->assertResponseIsSuccessful();
            $this->assertSelectorTextContains('.badge.text-bg-success', 'Complete');
            $this->assertSelectorTextContains('.card-header', '1 row skipped');
            $entityManager->clear();
            $this->assertNull($entityManager->getRepository(Member::class)->findOneBy(['externalIdentifier' => '0033i00000TESTAAA']));
        } finally {
            $entityManager->rollback();
        }
    }

    public function testShowImportWithoutRole()
    {
        $client = static::createClient();
        $userRepository = static::getContainer()->get(UserRepository::class);
        $testUser = $userRepository->findOneByEmail('user@example.com');
        $client->loginUser($testUser);

        $client->request('GET', '/directory/import/');
        $this->assertResponseStatusCodeSame(403);
    }
}
