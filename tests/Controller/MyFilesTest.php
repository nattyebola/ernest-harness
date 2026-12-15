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
use Symfony\Component\Uid\Uuid;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

/**
 * The "My files" page (/files): the account's files outside any conversation, in the same file manager, and its own
 * download, preview and zip routes.
 */
final class MyFilesTest extends WebTestCase
{
    use InteractsWithLiveComponents;
    use UsesConnectors;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    public function testThePageIsReachedFromTheMenuAndShowsMyFilesOnly(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $this->write($owner, 'notes.txt', 'n');
        $this->write($owner, 'photos/a.png', 'png');
        $this->write($owner, 'conversations/'.$conversation->getId()->toRfc4122().'/brouillon.txt', 'b');
        $this->client->loginUser($owner);

        $crawler = $this->client->request('GET', '/files');

        self::assertResponseIsSuccessful();
        self::assertSame('My files', $crawler->filter('h1')->text());
        self::assertSame('/files', $crawler->filter('nav a[href="/files"]')->attr('href'));
        self::assertSame('page', $crawler->filter('nav a[href="/files"]')->attr('aria-current'));
        self::assertSame(['photos', 'notes.txt'], $crawler->filter('#file-manager .file-row .file-name')->each(static fn (Crawler $name): string => $name->text()));
        self::assertCount(0, $crawler->filter('#file-manager .file-places'), 'One place: no pills.');
        self::assertCount(1, $crawler->filter('.card.file-drop-target[data-controller="file-drop"] #file-manager'), 'The whole card is the drop zone.');
        self::assertSame('/files/download/notes.txt', $crawler->filter('#file-manager a.file-name[download]')->attr('href'));
    }

    public function testThePageNeedsAnAccount(): void
    {
        $this->client->request('GET', '/files');

        self::assertResponseRedirects('/login');
    }

    public function testFilesAreManagedThereWithoutAConversation(): void
    {
        $owner = $this->user('marie@example.com');
        $root = $this->directoryOf($owner);
        $this->client->loginUser($owner);
        $manager = $this->createLiveComponent('FileManager', [], $this->client);

        $manager->call('newFolder');
        $manager->set('folderName', 'Exposés');
        $manager->call('createFolder');
        $manager->call('open', ['path' => 'Exposes']);
        $crawler = $manager->call('upload', files: [FileManager::INPUT => [$this->upload('volcans.txt', 'lave')]])->render()->crawler();
        self::assertStringEqualsFile($root.'/Exposes/volcans.txt', 'lave');
        self::assertStringContainsString('Sent: Exposes/volcans.txt', $crawler->filter('#files-result')->text());
        self::assertCount(0, $crawler->filter('[data-live-action-param="keepFile"]'), 'Already in my files.');

        // "scratch" means nothing here.
        self::assertStringContainsString('this folder no longer exists', $manager->call('open', ['path' => 'scratch'])->render()->crawler()->filter('#files-result')->text());

        $manager->call('zip', ['path' => 'Exposes']);
        $url = (string) $this->client->getResponse()->headers->get('X-Live-Download-Url');
        self::assertSame('/files/zip?path=Exposes', $url);
        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSame('attachment; filename=Exposes.zip', $this->client->getResponse()->headers->get('Content-Disposition'));
    }

    public function testTheRoutesServeMyFilesOnly(): void
    {
        $marie = $this->user('marie@example.com');
        $conversation = $this->conversationOf($marie);
        $this->write($marie, 'notes.txt', 'n');
        $this->write($marie, 'plan.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=', true));
        $this->write($marie, 'conversations/'.$conversation->getId()->toRfc4122().'/brouillon.txt', 'b');
        $paul = $this->user('paul@example.com');
        $this->write($paul, 'paul.txt', 'p');
        $this->client->loginUser($marie);

        $this->client->request('GET', '/files/download/notes.txt');
        self::assertResponseIsSuccessful();
        self::assertSame('attachment; filename=notes.txt', $this->client->getResponse()->headers->get('Content-Disposition'));
        $this->client->request('GET', '/files/preview/plan.png');
        self::assertSame('image/png', $this->client->getResponse()->headers->get('Content-Type'));

        foreach ([
            '/files/download/scratch/brouillon.txt',
            '/files/download/conversations/'.$conversation->getId()->toRfc4122().'/brouillon.txt',
            '/files/download/../'.$paul->getId().'/paul.txt',
            '/files/preview/notes.txt',
            '/files/zip?path=conversations',
            '/files/zip?path=scratch',
        ] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseStatusCodeSame(404, $url);
        }

        // Paul's zip holds Paul's files.
        $this->client->loginUser($paul);
        $this->client->request('GET', '/files/zip');
        self::assertSame('attachment; filename=my-files.zip', $this->client->getResponse()->headers->get('Content-Disposition'));
        $zip = new Filesystem()->tempnam(TestFiles::directory(), 'zip');
        new Filesystem()->dumpFile($zip, $this->client->getInternalResponse()->getContent());
        $archive = new \ZipArchive();
        self::assertTrue($archive->open($zip));
        self::assertSame(1, $archive->numFiles);
        self::assertSame('paul.txt', $archive->getNameIndex(0));
        $archive->close();
    }

    public function testTheZipHoldsEveryFolderOfMineButOnlyFiles(): void
    {
        $paul = $this->user('paul@example.com');
        $this->write($paul, 'photos/scratch/vague.txt', 'v');
        $this->write($paul, 'a\\b.txt', 'b');
        $root = $this->directoryOf($paul);
        if (\function_exists('posix_mkfifo')) {
            // Opening a FIFO to zip it would wait forever.
            self::assertTrue(posix_mkfifo($root.'/tube', 0o600));
        }
        $this->client->loginUser($paul);

        $this->client->request('GET', '/files/download/a%5Cb.txt');
        self::assertResponseIsSuccessful();
        self::assertSame("attachment; filename=a-b.txt; filename*=utf-8''a_b.txt", $this->client->getResponse()->headers->get('Content-Disposition'));

        $this->client->request('GET', '/files/zip');
        $zip = new Filesystem()->tempnam(TestFiles::directory(), 'zip');
        new Filesystem()->dumpFile($zip, $this->client->getInternalResponse()->getContent());
        $archive = new \ZipArchive();
        self::assertTrue($archive->open($zip));
        $names = [];
        for ($index = 0; $index < $archive->numFiles; ++$index) {
            $names[] = $archive->getNameIndex($index);
        }
        $archive->close();
        sort($names);
        self::assertSame(['a_b.txt', 'photos/', 'photos/scratch/', 'photos/scratch/vague.txt'], $names, 'A "scratch" below the root is the user\'s own folder.');
    }

    public function testMyFilesWaitForTheEndOfAnyTurnOfTheAccount(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        self::getContainer()->get(TurnRepository::class)->add($conversation, '0193d1a0-0000-7000-8000-000000000001', 'Question');
        $this->write($owner, 'notes.txt', 'n');

        $manager = $this->manager($owner);
        $manager->call('askDelete', ['path' => 'notes.txt']);
        $crawler = $manager->call('delete')->render()->crawler();

        self::assertStringContainsString('Ernest is working in one of your conversations', $crawler->text());
        self::assertFileExists($this->directoryOf($owner).'/notes.txt');
    }

    private function manager(User $owner): TestLiveComponent
    {
        $this->client->loginUser($owner);

        return $this->createLiveComponent('FileManager', [], $this->client);
    }

    private function upload(string $clientName, string $content): UploadedFile
    {
        $path = new Filesystem()->tempnam(TestFiles::directory(), 'upload');
        new Filesystem()->dumpFile($path, $content);

        return new UploadedFile($path, $clientName, null, null, true);
    }

    private function write(User $owner, string $relativePath, string $content): void
    {
        new Filesystem()->dumpFile($this->directoryOf($owner).'/'.$relativePath, $content);
    }

    private function directoryOf(User $owner): string
    {
        $directory = self::getContainer()->get(Workspace::class)->directoryOf($owner);
        new Filesystem()->mkdir($directory);

        return $directory;
    }

    private function user(string $email): User
    {
        $user = new User();
        $user->setEmail($email);
        $user->setLocale('en');
        $users = self::getContainer()->get(UserManager::class);
        $users->changePassword($user, 'un-mot-de-passe-solide');
        $users->save($user);

        return $user;
    }

    private function conversationOf(User $owner): Conversation
    {
        $conversation = new Conversation(Uuid::v7(), $owner, 'Question', self::ollama());
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($conversation);
        $entityManager->flush();

        return $conversation;
    }
}
