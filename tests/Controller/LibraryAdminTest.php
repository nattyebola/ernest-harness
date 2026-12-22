<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Conversation;
use App\Entity\User;
use App\Repository\TurnRepository;
use App\Tests\Isolation\TestFiles;
use App\Tests\UsesConnectors;
use App\Twig\Components\FileManager;
use App\User\UserManager;
use App\Workspace\Workspace;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Uid\Uuid;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * The admin section "Library": the admins' documents, managed as files, and those shipped with Ernest, read-only
 * whatever the request says; nothing of it for the other accounts.
 */
final class LibraryAdminTest extends WebTestCase
{
    use InteractsWithLiveComponents;
    use UsesConnectors;

    private KernelBrowser $client;
    private Filesystem $fs;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->fs = new Filesystem();
    }

    public function testNothingOfTheLibraryIsForANonAdmin(): void
    {
        $this->fs->dumpFile($this->admins().'/programme.md', 'p');
        $this->client->loginUser($this->user('lea@example.test', admin: false));

        foreach (['/admin/library', '/admin/library/admin/download/programme.md', '/admin/library/admin/preview/programme.md', '/admin/library/admin/zip'] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseStatusCodeSame(403, $url);
        }
        self::assertStringNotContainsString('programme.md', $this->client->request('GET', '/files')->text());

        // A signed "library" prop replayed by an account that is no longer an admin.
        $this->expectException(AccessDeniedException::class);
        $this->createLiveComponent('FileManager', ['library' => true], $this->client)->refresh();
    }

    public function testAnAdminManagesTheDocumentsEvenDuringTurns(): void
    {
        $admin = $this->user('admin@example.test', admin: true);
        $this->client->loginUser($admin);
        // "My files" would wait for its end: an account is often at work, the library does not.
        $conversation = new Conversation(Uuid::v7(), $admin, 'Question', self::ollama());
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($conversation);
        $entityManager->flush();
        self::getContainer()->get(TurnRepository::class)->add($conversation, '0193d1a0-0000-7000-8000-000000000001', 'Question');

        $page = $this->client->request('GET', '/admin/library');
        self::assertResponseIsSuccessful();
        self::assertSame('Library', $page->filter('h1')->text());
        self::assertCount(0, $page->filter('.file-places'), 'No document shipped: the admins\' shelf alone, without tabs.');
        self::assertCount(1, $page->filter('.card.file-drop-target[data-controller="file-drop"] #file-manager input.file-pick-input'));

        $manager = $this->createLiveComponent('FileManager', ['library' => true], $this->client);
        $manager->call('newFolder');
        $manager->set('folderName', 'Programmes');
        $manager->call('createFolder');
        $manager->call('open', ['path' => 'Programmes']);
        $manager->call('upload', files: [FileManager::INPUT => [$this->upload('Cycle 3.md', 'fractions')]]);
        self::assertStringEqualsFile($this->admins().'/Programmes/Cycle-3.md', 'fractions');

        $manager->call('editName', ['path' => 'Programmes/Cycle-3.md']);
        $manager->set('newName', 'cycle-3-maths.md');
        $row = $manager->call('rename')->render()->crawler()->filter('.file-row');
        self::assertSame('/admin/library/admin/download/Programmes/cycle-3-maths.md', $row->filter('a.file-name')->attr('href'));

        $manager->call('askDelete', ['path' => 'Programmes']);
        $manager->call('delete');
        self::assertDirectoryDoesNotExist($this->admins().'/Programmes');

        // Last: any other request of the client ends the component's test.
        $this->fs->dumpFile($this->admins().'/a.md', 'a');
        $manager->call('zip', ['path' => '']);
        $url = (string) $this->client->getResponse()->headers->get('X-Live-Download-Url');
        self::assertSame('/admin/library/admin/zip?path=', $url);
        $this->client->request('GET', $url);
        self::assertSame('attachment; filename=library.zip', $this->client->getResponse()->headers->get('Content-Disposition'));
        $this->client->request('GET', '/admin/library/admin/download/a.md');
        self::assertSame('attachment; filename=a.md', $this->client->getResponse()->headers->get('Content-Disposition'));
    }

    public function testTheShippedDocumentsAreReadOnlyWhateverIsAsked(): void
    {
        $shipped = TestFiles::directory().'/library';
        $this->fs->dumpFile($shipped.'/rendus/cartes.md', 'cartes');
        $this->client->loginUser($this->user('admin@example.test', admin: true));
        $manager = $this->createLiveComponent('FileManager', ['library' => true], $this->client);

        $tabs = $manager->render()->crawler()->filter('.file-places button');
        self::assertSame(['Added by the admins', 'Shipped with Ernest'], $tabs->each(static fn (Crawler $tab): string => trim($tab->text())));
        self::assertSame('ernest', $tabs->eq(1)->attr('data-live-shelf-param'));

        $manager->call('open', ['path' => '', 'shelf' => 'ernest']);
        $crawler = $manager->call('open', ['path' => 'rendus'])->render()->crawler();
        self::assertSame(['cartes.md'], $crawler->filter('.file-name')->each(static fn (Crawler $name): string => $name->text()), 'The shelf stays while its folders are opened.');
        self::assertCount(0, $crawler->filter('input.file-pick-input, #files-new-folder, [data-live-action-param="editName"], [data-live-action-param="askMove"], [data-live-action-param="askDelete"]'));
        self::assertStringNotContainsString('Ernest is working', $crawler->text(), 'Never changeable is not "wait".');

        $manager->call('upload', files: [FileManager::INPUT => [$this->upload('pirate.md', 'x')]]);
        $manager->call('newFolder');
        $manager->set('folderName', 'pirate');
        $manager->call('createFolder');
        $manager->call('editName', ['path' => 'rendus/cartes.md']);
        $manager->set('newName', 'pirate.md');
        $manager->call('rename');
        $manager->call('askMove', ['path' => 'rendus/cartes.md']);
        $manager->set('moveTarget', '');
        $manager->call('move');
        $manager->call('askDelete', ['path' => 'rendus/cartes.md']);
        $crawler = $manager->call('delete')->render()->crawler();

        self::assertStringContainsString('These files are read-only.', $crawler->filter('#files-result')->text());
        self::assertStringEqualsFile($shipped.'/rendus/cartes.md', 'cartes');
        self::assertSame(['cartes.md'], array_values(array_diff((array) scandir($shipped.'/rendus'), ['.', '..'])));
        self::assertSame(['rendus'], array_values(array_diff((array) scandir($shipped), ['.', '..'])));

        $this->client->request('GET', '/admin/library/ernest/download/rendus/cartes.md');
        self::assertResponseIsSuccessful();
    }

    public function testAShippedShelfGoneMeanwhileLeadsBackToTheAdmins(): void
    {
        $shipped = TestFiles::directory().'/library';
        $this->fs->dumpFile($shipped.'/a.md', 'a');
        $this->fs->dumpFile($this->admins().'/b.md', 'b');
        $this->client->loginUser($this->user('admin@example.test', admin: true));
        $manager = $this->createLiveComponent('FileManager', ['library' => true], $this->client);
        $manager->call('open', ['path' => '', 'shelf' => 'ernest']);
        $names = static fn (Crawler $page): array => $page->filter('.file-name')->each(static fn (Crawler $name): string => $name->text());
        self::assertSame(['a.md'], $names($manager->render()->crawler()));

        $this->fs->remove($shipped);
        self::assertSame(['b.md'], $names($manager->refresh()->render()->crawler()));

        // The tab of an older page.
        $crawler = $manager->call('open', ['path' => '', 'shelf' => 'ernest'])->render()->crawler();
        self::assertSame(['b.md'], $names($crawler));
        self::assertCount(1, $crawler->filter('#files-result'));
    }

    public function testTheRoutesStayInsideTheirShelf(): void
    {
        $this->fs->dumpFile(\dirname($this->admins()).'/users/7/secret.txt', 's');
        $this->client->loginUser($this->user('admin@example.test', admin: true));

        foreach (['/admin/library/admin/download/../users/7/secret.txt', '/admin/library/admin/download/absent.md', '/admin/library/ernest/download/a.md', '/admin/library/ernest/zip', '/admin/library/autre/zip'] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseStatusCodeSame(404, $url);
        }
    }

    private function admins(): string
    {
        return self::getContainer()->get(Workspace::class)->library();
    }

    private function upload(string $clientName, string $content): UploadedFile
    {
        $file = $this->fs->tempnam(TestFiles::directory(), 'upload');
        $this->fs->dumpFile($file, $content);

        return new UploadedFile($file, $clientName, test: true);
    }

    private function user(string $email, bool $admin): User
    {
        $user = new User();
        $user->setEmail($email);
        $user->setLocale('en');
        $user->setAdmin($admin);
        $users = self::getContainer()->get(UserManager::class);
        $users->changePassword($user, 'a-strong-password');
        $users->save($user);

        return $user;
    }
}
