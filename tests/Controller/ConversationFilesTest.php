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
use App\Workspace\WorkspaceFiles;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Uid\Uuid;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

/**
 * A conversation's files as the browser uses them: the side panel's summary, the file manager of the page's modal
 * (Live actions), the download, preview and zip routes. Files land in the test's own workspace (TestFiles).
 */
final class ConversationFilesTest extends WebTestCase
{
    use InteractsWithLiveComponents;
    use UsesConnectors;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    public function testTheHeaderCountsTheConversationFilesAndOpensTheManager(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $this->write($owner, 'notes.txt', 'à garder');
        $this->write($owner, $this->scratchOf($conversation).'brouillon.csv', 'a;b');
        $this->write($owner, $this->scratchOf($conversation).'sortie/resultat.txt', 'r');
        $this->write($owner, $this->scratchOf($conversation).'.cache/secret', 'caché');
        $this->client->loginUser($owner);

        $crawler = $this->client->request('GET', '/conversations/'.$conversation->getId());

        self::assertResponseIsSuccessful();
        // In the floating header: the files of scratch/, hidden ones never, "My files" not.
        $button = $crawler->filter('#conversation-model #files-button button.chat-files-button');
        self::assertSame('Files, 2 in this conversation', $button->attr('aria-label'), 'Its name starts with what it shows.');
        self::assertSame('2', $button->filter('.badge')->text());
        self::assertSame('Files', $button->filter('span.d-none.d-md-inline')->text(), 'The word from md, an icon alone below.');
        self::assertSame('#file-manager-modal', $button->attr('data-bs-target'));
        self::assertSame('modal', $button->attr('data-bs-toggle'));
        // Outside the drawers: an offcanvas's transform would hold the modal inside it.
        self::assertCount(1, $crawler->filter('body > * #file-manager-modal #file-manager'));
        // It opens on what the button counts, "My files" still the first place.
        self::assertSame('true', $crawler->filter('#file-manager #files-place-scratch')->attr('aria-current'));
        self::assertSame(['My files', 'This conversation'], $crawler->filter('#file-manager .file-places .nav-link')->each(static fn (Crawler $pill): string => $pill->text()));
        self::assertSame(['sortie', 'brouillon.csv'], $this->names($crawler->filter('#file-manager')));
        self::assertCount(0, $crawler->filter('aside #file-manager-modal'));
        // The whole modal is the drop zone; nothing to refresh by hand.
        self::assertCount(1, $crawler->filter('#file-manager-modal .modal-content.file-drop-target[data-controller="file-drop"]'));
        self::assertCount(0, $crawler->filter('#files-refresh'));
        self::assertCount(0, $crawler->filter('code.user-select-all'), 'The work directory\'s path is no longer shown.');
    }

    public function testWithoutFilesTheHeaderShowsNoCount(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $this->write($owner, 'notes.txt', 'à garder');
        $this->client->loginUser($owner);

        $crawler = $this->client->request('GET', '/conversations/'.$conversation->getId());

        $button = $crawler->filter('#files-button button.chat-files-button');
        self::assertSame('Files, none in this conversation', $button->attr('aria-label'));
        self::assertCount(0, $button->filter('.badge'), 'No badge at 0.');
    }

    public function testTheManagerOpensOnMyFilesThenShowsThisConversationFoldersFirst(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $this->write($owner, $this->scratchOf($conversation).'b.txt', 'b');
        $this->write($owner, $this->scratchOf($conversation).'Z-dossier/x.txt', 'x');
        $this->write($owner, 'notes.txt', 'notes');
        $this->write($owner, '.cache/secret', 'caché');
        // A real "scratch" at the account's root is hidden by the alias: never listed.
        $this->write($owner, 'scratch/masque.txt', 'masqué');
        $other = $this->conversationOf($owner);
        $this->write($owner, $this->scratchOf($other).'autre.txt', 'autre');

        // My files first.
        $manager = $this->manager($owner, $conversation, open: '');
        $crawler = $manager->render()->crawler();
        self::assertSame(['My files', 'This conversation'], $crawler->filter('.file-places .nav-link')->each(static fn (Crawler $pill): string => $pill->text()));
        self::assertSame('true', $crawler->filter('#files-place-account')->attr('aria-current'));
        self::assertSame(['notes.txt'], $this->names($crawler), 'Neither conversations/, nor hidden entries, nor a real scratch.');

        $crawler = $manager->call('open', ['path' => 'scratch'])->render()->crawler();
        self::assertSame('true', $crawler->filter('#files-place-scratch')->attr('aria-current'));
        self::assertSame(['Z-dossier', 'b.txt'], $this->names($crawler), 'Folders first.');
        self::assertSame('scratch/Z-dossier', $crawler->filter('button.file-name[data-live-action-param="open"]')->attr('data-live-path-param'));
        self::assertSame('/conversations/'.$conversation->getId().'/files/scratch/b.txt', $crawler->filter('a.file-name[download]')->attr('href'));
        // One menu per entry, named with it.
        self::assertSame('Actions for b.txt', $crawler->filter('.file-row')->eq(1)->filter('button.file-menu[data-bs-toggle="dropdown"]')->attr('aria-label'));
    }

    public function testAFolderOpensWithItsBreadcrumbAndAVanishedOneFallsBackToItsPlace(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $other = $this->conversationOf($owner);
        $this->write($owner, $this->scratchOf($conversation).'sortie/archive/a.txt', 'a');

        $manager = $this->manager($owner, $conversation);
        $crawler = $manager->call('open', ['path' => 'scratch/sortie/archive'])->render()->crawler();

        self::assertSame(['a.txt'], $this->names($crawler));
        self::assertSame(['This conversation', 'sortie', 'archive'], $crawler->filter('.file-breadcrumb .breadcrumb-item')->each(static fn (Crawler $item): string => $item->text()));
        self::assertSame('page', $crawler->filter('.file-breadcrumb .breadcrumb-item')->last()->attr('aria-current'));
        self::assertSame('scratch/sortie', $crawler->filter('.file-breadcrumb button')->eq(1)->attr('data-live-path-param'));

        // The model removed it meanwhile: the place is shown.
        new Filesystem()->remove($this->directoryOf($owner).'/'.$this->scratchOf($conversation).'sortie');
        $crawler = $manager->refresh()->render()->crawler();
        self::assertSame([], $this->names($crawler));
        self::assertSame('This conversation', $crawler->filter('.file-breadcrumb .breadcrumb-item')->text());

        // Nothing outside the scope: another conversation, out of the workspace.
        foreach (['conversations/'.$other->getId()->toRfc4122(), 'conversations', '../', '.cache'] as $path) {
            $result = $manager->call('open', ['path' => $path])->render()->crawler()->filter('#files-result')->text();
            self::assertStringContainsString('this folder no longer exists', $result, $path);
        }
    }

    public function testAnUploadLandsInTheFolderShownUnderASafeNameAndNeverOverwrites(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $this->write($owner, $this->scratchOf($conversation).'sortie/.keep', '');

        $manager = $this->manager($owner, $conversation);
        // Sent as soon as chosen, with no button: the file input runs the action itself.
        $input = $manager->render()->crawler()->filter('input.file-pick-input[type="file"]');
        self::assertSame('change->live#action', $input->attr('data-action'));
        self::assertSame('files|upload', $input->attr('data-live-action-param'));

        $manager->call('open', ['path' => 'scratch/sortie']);
        $manager->call('upload', files: [FileManager::INPUT => [$this->upload('Exposé volcans.TXT', 'lave')]]);
        $crawler = $manager->call('upload', files: [FileManager::INPUT => [$this->upload('Exposé volcans.TXT', 'cendre')]])->render()->crawler();

        $folder = $this->directoryOf($owner).'/'.$this->scratchOf($conversation).'sortie';
        // ASCII, no spaces: small models mangle accents and spaces in command arguments.
        self::assertStringEqualsFile($folder.'/Expose-volcans.txt', 'lave');
        self::assertStringEqualsFile($folder.'/Expose-volcans-2.txt', 'cendre');
        self::assertStringContainsString('Sent: scratch/sortie/Expose-volcans-2.txt', $crawler->filter('#files-result[role="status"]')->text());
        self::assertSame(['Expose-volcans-2.txt', 'Expose-volcans.txt'], $this->names($crawler), 'Listed at once, with no refresh.');

        // Into my files: switch place, then send.
        $manager->call('open', ['path' => '']);
        $manager->call('upload', files: [FileManager::INPUT => [$this->upload('carte.png', 'png')]]);
        self::assertStringEqualsFile($this->directoryOf($owner).'/carte.png', 'png');
    }

    public function testAFileOverTheLimitsIsRefusedWithAMessage(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $path = new Filesystem()->tempnam(TestFiles::directory(), 'upload');
        $overPhp = new UploadedFile($path, 'gros.pdf', null, \UPLOAD_ERR_INI_SIZE, true);
        $sparse = new Filesystem()->tempnam(TestFiles::directory(), 'upload');
        // Sparse file: 21 MB on paper, nothing written to the disk (ftruncate: Filesystem cannot size a file).
        $handle = fopen($sparse, 'r+');
        self::assertNotFalse($handle);
        ftruncate($handle, 21 * 1024 * 1024);
        fclose($handle);

        $crawler = $this->manager($owner, $conversation)->call('upload', files: [FileManager::INPUT => [$overPhp, new UploadedFile($sparse, 'video.mp4', null, null, true)]])->render()->crawler();

        $result = $crawler->filter('#files-result[role="status"]')->text();
        self::assertStringContainsString('gros.pdf: too large (maximum 20M).', $result);
        self::assertStringContainsString('video.mp4: too large (maximum 20M).', $result);
        self::assertSame('true', $crawler->filter('input.file-pick-input[type="file"]')->attr('aria-invalid'));
        self::assertStringContainsString('files-result', (string) $crawler->filter('input.file-pick-input[type="file"]')->attr('aria-describedby'), 'The input points at why.');
        self::assertFileDoesNotExist($this->directoryOf($owner).'/'.$this->scratchOf($conversation).'gros.pdf');
    }

    public function testTheManagerOfAnotherUsersConversationIsRefused(): void
    {
        $marie = $this->user('marie@example.com');
        $conversation = $this->conversationOf($marie);
        $this->write($marie, 'notes.txt', 'à Marie');
        $paul = $this->user('paul@example.com');

        // The props are signed, but the check must not rely on that alone: Paul replays Marie's manager.
        // A refused call leaves no component to call again: one per attempt, rendered for Marie, then called by Paul
        // (the Live test client rethrows exceptions).
        foreach ([['open', ['path' => ''], []], ['upload', [], [FileManager::INPUT => [$this->upload('intrus.txt', 'x')]]]] as [$action, $arguments, $files]) {
            $manager = $this->manager($marie, $conversation);
            $manager->render();
            $this->client->loginUser($paul);
            $this->client->catchExceptions(true);
            $manager->call($action, $arguments, $files);
            self::assertResponseStatusCodeSame(403, $action);
        }
        self::assertFileDoesNotExist($this->directoryOf($marie).'/'.$this->scratchOf($conversation).'intrus.txt');
    }

    public function testADownloadIsAlwaysAnAttachmentNeverRenderedByTheBrowser(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $this->write($owner, $this->scratchOf($conversation).'page.html', '<script>alert(1)</script>');
        $this->client->loginUser($owner);

        $this->client->request('GET', '/conversations/'.$conversation->getId().'/files/scratch/page.html');

        self::assertResponseIsSuccessful();
        $response = $this->client->getResponse();
        self::assertInstanceOf(BinaryFileResponse::class, $response);
        self::assertSame('attachment; filename=page.html', $response->headers->get('Content-Disposition'));
        self::assertSame('application/octet-stream', $response->headers->get('Content-Type'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        // Its own CSP, never replaced by the site's (nelmio_security.yaml adds one only to a response without), which
        // adds the other headers.
        self::assertSame("sandbox; default-src 'none'", $response->headers->get('Content-Security-Policy'));
        self::assertSame('DENY', $response->headers->get('X-Frame-Options'));
        self::assertSame('same-origin', $response->headers->get('Cross-Origin-Opener-Policy'));
    }

    public function testADownloadNeverLeavesTheConversationsFiles(): void
    {
        $marie = $this->user('marie@example.com');
        $first = $this->conversationOf($marie);
        $second = $this->conversationOf($marie);
        $this->write($marie, $this->scratchOf($second).'autre.txt', 'autre conversation');
        $this->write($marie, 'sous-dossier/a.txt', 'a');
        $paul = $this->user('paul@example.com');
        $this->write($paul, 'paul.txt', 'à Paul');
        $this->client->loginUser($marie);

        $refused = [
            $this->scratchOf($second).'autre.txt', // another conversation
            '../'.$paul->getId().'/paul.txt',      // another account
            '../../../.env.test',                    // out of the workspace
            'sous-dossier',                          // a directory
            'absent.txt',
        ];
        foreach ($refused as $path) {
            $this->client->request('GET', '/conversations/'.$first->getId().'/files/'.$path);
            self::assertResponseStatusCodeSame(404, $path);
        }

        // Paul cannot download from Marie's conversation, even a file that exists.
        $this->client->loginUser($paul);
        $this->client->request('GET', '/conversations/'.$first->getId().'/files/sous-dossier/a.txt');
        self::assertResponseStatusCodeSame(403);
    }

    public function testAnImageIsPreviewedFoldedAndLazy(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $this->write($owner, $this->scratchOf($conversation).'plan.png', $this->png());
        $this->write($owner, $this->scratchOf($conversation).'notes.txt', 'texte');

        $previews = $this->manager($owner, $conversation)->render()->crawler()->filter('details.files-preview');

        self::assertCount(1, $previews, 'Only the image gets a preview.');
        self::assertNull($previews->attr('open'), 'Folded: nothing is loaded until the user opens it.');
        self::assertStringStartsWith('files-preview-', (string) $previews->attr('id'));
        $image = $previews->filter('img');
        self::assertSame('/conversations/'.$conversation->getId().'/preview/scratch/plan.png', $image->attr('src'));
        self::assertSame('lazy', $image->attr('loading'));
        // Every summary says "Preview", the file's name (visually hidden) tells them apart.
        self::assertSame('Preview plan.png', $previews->filter('summary')->text());
    }

    public function testAPreviewServesARealImageInlineAndRunsNothing(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $this->write($owner, $this->scratchOf($conversation).'plan.png', $this->png());
        $this->client->loginUser($owner);

        $this->client->request('GET', '/conversations/'.$conversation->getId().'/preview/scratch/plan.png');

        self::assertResponseIsSuccessful();
        $response = $this->client->getResponse();
        self::assertInstanceOf(BinaryFileResponse::class, $response);
        self::assertSame('image/png', $response->headers->get('Content-Type'));
        self::assertSame('inline; filename=plan.png', $response->headers->get('Content-Disposition'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        self::assertSame("sandbox; default-src 'none'", $response->headers->get('Content-Security-Policy'));
        self::assertNotNull($response->getEtag());
        self::assertTrue($response->headers->hasCacheControlDirective('no-cache'));
        self::assertFalse($response->headers->hasCacheControlDirective('public'));
    }

    public function testAPreviewReadsTheContentNotTheName(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $scratch = $this->scratchOf($conversation);
        $this->write($owner, $scratch.'dessin.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $this->write($owner, $scratch.'faux.png', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $this->write($owner, $scratch.'page.jpg', '<html><script>alert(1)</script></html>');
        $this->write($owner, 'sous-dossier/a.png', $this->png());
        $paul = $this->user('paul@example.com');
        $this->client->loginUser($owner);

        foreach (['scratch/dessin.svg', 'scratch/faux.png', 'scratch/page.jpg', '../'.$paul->getId().'/x.png', 'sous-dossier'] as $path) {
            $this->client->request('GET', '/conversations/'.$conversation->getId().'/preview/'.$path);
            self::assertResponseStatusCodeSame(404, $path);
        }

        // An account image is previewed (same places as the download), but never for someone else.
        $this->client->request('GET', '/conversations/'.$conversation->getId().'/preview/sous-dossier/a.png');
        self::assertResponseIsSuccessful();
        $this->client->loginUser($paul);
        $this->client->request('GET', '/conversations/'.$conversation->getId().'/preview/sous-dossier/a.png');
        self::assertResponseStatusCodeSame(403);
    }

    public function testEachEntryHasItsMenu(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $this->write($owner, $this->scratchOf($conversation).'brouillon.csv', 'a;b');
        $this->write($owner, $this->scratchOf($conversation).'sortie/b.txt', 'b');

        $manager = $this->manager($owner, $conversation);
        $rows = $manager->render()->crawler()->filter('.file-row');

        $actions = static fn (Crawler $row): array => $row->filter('.dropdown-menu [data-live-action-param]')->each(static fn (Crawler $item): string => (string) $item->attr('data-live-action-param'));
        self::assertSame(['zip', 'editName', 'askMove', 'askDelete'], $actions($rows->eq(0)), 'A folder: zip, rename, move, delete.');
        self::assertSame(['editName', 'askMove', 'keepFile', 'askDelete'], $actions($rows->eq(1)), 'A scratch/ file: and keep.');
        self::assertSame('/conversations/'.$conversation->getId().'/files/scratch/brouillon.csv', $rows->eq(1)->filter('.dropdown-menu a[download]')->attr('href'));
        // Fixed positioning: the scrolling modal never clips the menu.
        self::assertSame('{"strategy":"fixed"}', $rows->eq(1)->filter('button.file-menu')->attr('data-bs-popper-config'));

        $this->write($owner, 'notes.txt', 'n');
        $manager->call('open', ['path' => '']);
        self::assertSame(['editName', 'askMove', 'askDelete'], $actions($manager->render()->crawler()->filter('.file-row')->eq(0)), 'My files are already kept.');
    }

    public function testAFolderIsCreatedRenamedMovedIntoAndDeletedWithItsContent(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $root = $this->directoryOf($owner);
        $this->write($owner, 'notes.txt', 'notes');
        $manager = $this->manager($owner, $conversation);
        $manager->call('open', ['path' => '']);

        // Created under an upload's name rules.
        $field = $manager->call('newFolder')->render()->crawler()->filter('#files-folder-name');
        self::assertSame('folderName', str_replace('norender|', '', (string) $field->attr('data-model')));
        $manager->set('folderName', '  Mes photos été ');
        $crawler = $manager->call('createFolder')->render()->crawler();
        self::assertDirectoryExists($root.'/Mes-photos-ete');
        self::assertStringContainsString('Folder created: Mes-photos-ete', $crawler->filter('#files-result')->text());
        self::assertCount(0, $crawler->filter('#files-folder-name'), 'Closed once created.');
        self::assertSame(['Mes-photos-ete', 'notes.txt'], $this->names($crawler), 'Listed at once, with no refresh.');

        // Refused names keep the field open and say why: reserved at the root, taken, nothing usable.
        $manager->call('newFolder');
        foreach (['conversations' => 'conversations is reserved here', 'scratch' => 'scratch is reserved here', 'Mes photos été' => 'already exists here', '¡¿!' => 'at least one letter or digit'] as $name => $why) {
            $manager->set('folderName', $name);
            $crawler = $manager->call('createFolder')->render()->crawler();
            self::assertSame('true', $crawler->filter('#files-folder-name')->attr('aria-invalid'), $name);
            self::assertStringContainsString($why, $crawler->filter('#files-name-error')->text(), $name);
        }
        self::assertDirectoryDoesNotExist($root.'/scratch', 'Hidden by the alias in every conversation.');
        $manager->call('cancel');

        // Renamed like a file.
        $manager->call('editName', ['path' => 'Mes-photos-ete']);
        $manager->set('newName', 'Vacances');
        $manager->call('rename');
        self::assertDirectoryExists($root.'/Vacances');
        self::assertDirectoryDoesNotExist($root.'/Mes-photos-ete');

        // A file moved into it, under its name ("-2" when taken).
        $this->write($owner, 'Vacances/notes.txt', 'déjà là');
        $select = $manager->call('askMove', ['path' => 'notes.txt'])->render()->crawler()->filter('#files-move-target option');
        self::assertSame(['', 'Vacances'], $select->each(static fn (Crawler $option): string => (string) $option->attr('value')), 'Every folder of the place.');
        self::assertSame(['My files', 'My files / Vacances'], $select->each(static fn (Crawler $option): string => $option->text()), 'By its whole path.');
        $manager->set('moveTarget', 'Vacances');
        $crawler = $manager->call('move')->render()->crawler();
        self::assertStringContainsString('Moved: Vacances/notes-2.txt', $crawler->filter('#files-result')->text());
        self::assertStringEqualsFile($root.'/Vacances/notes-2.txt', 'notes');
        self::assertStringEqualsFile($root.'/Vacances/notes.txt', 'déjà là');

        // A folder never goes inside itself, nor to another place.
        $this->write($owner, 'Vacances/plage/sable.txt', 's');
        $manager->call('askMove', ['path' => 'Vacances']);
        $manager->set('moveTarget', 'Vacances/plage');
        self::assertStringContainsString('a folder cannot go inside itself', $manager->call('move')->render()->crawler()->filter('#files-result')->text());
        $manager->call('askMove', ['path' => 'Vacances']);
        $manager->set('moveTarget', 'scratch');
        self::assertStringContainsString('moves stay within the same place', $manager->call('move')->render()->crawler()->filter('#files-result')->text());
        self::assertDirectoryExists($root.'/Vacances/plage');

        // Deleted with its content, once confirmed in its row, which says how many files go.
        $question = $manager->call('askDelete', ['path' => 'Vacances'])->render()->crawler()->filter('#files-delete-question')->text();
        self::assertSame('Delete the folder Vacances and the 3 files in it for good? It cannot be undone.', $question);
        self::assertDirectoryExists($root.'/Vacances', 'Nothing before the confirmation.');
        $crawler = $manager->call('delete')->render()->crawler();
        self::assertDirectoryDoesNotExist($root.'/Vacances');
        self::assertStringContainsString('Deleted: Vacances', $crawler->filter('#files-result')->text());
        self::assertFileExists($root.'/'.$this->scratchOf($conversation), 'Never the place itself.');
    }

    public function testMoveNamesEachFolderByItsWholePathAndShortensOnlyALongOne(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $this->write($owner, $this->scratchOf($conversation).'a.txt', 'a');
        $this->write($owner, $this->scratchOf($conversation).'sortie/archive/.keep', '');
        $this->write($owner, $this->scratchOf($conversation).'exposes-de-sciences/les-volcans-actifs/photos/.keep', '');

        $options = $this->manager($owner, $conversation)->call('askMove', ['path' => 'scratch/a.txt'])->render()->crawler()->filter('#files-move-target option');

        self::assertSame([
            'This conversation',
            'This conversation / exposes-de-sciences',
            'This conversation / … / les-volcans-actifs',
            'This conversation / … / photos',
            'This conversation / sortie',
            'This conversation / sortie / archive',
        ], $options->each(static fn (Crawler $option): string => $option->text()));
        self::assertSame('scratch/exposes-de-sciences/les-volcans-actifs/photos', $options->eq(3)->attr('value'));
    }

    public function testADeletedFileLeavesItsFolderAndCancelChangesNothing(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $scratch = $this->directoryOf($owner).'/'.$this->scratchOf($conversation);
        $this->write($owner, $this->scratchOf($conversation).'sortie/a.txt', 'a');
        $manager = $this->manager($owner, $conversation);
        $manager->call('open', ['path' => 'scratch/sortie']);

        $manager->call('askDelete', ['path' => 'scratch/sortie/a.txt']);
        self::assertCount(0, $manager->call('cancel')->render()->crawler()->filter('#files-delete-question'));
        self::assertFileExists($scratch.'/sortie/a.txt');

        $question = $manager->call('askDelete', ['path' => 'scratch/sortie/a.txt'])->render()->crawler()->filter('#files-delete-question')->text();
        self::assertSame('Delete a.txt for good? It cannot be undone.', $question);
        $manager->call('delete');
        self::assertFileDoesNotExist($scratch.'/sortie/a.txt');
        // Folders are seen now: emptied, it stays, like on a computer.
        self::assertDirectoryExists($scratch.'/sortie');
    }

    public function testNothingIsChangedThroughALink(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $root = $this->directoryOf($owner);
        $scratch = $root.'/'.$this->scratchOf($conversation);
        $this->write($owner, 'notes.txt', 'à garder');
        $this->write($owner, $this->scratchOf($conversation).'sortie/b.txt', 'b');
        $filesystem = new Filesystem();
        $filesystem->symlink($root.'/notes.txt', $scratch.'/lien.txt');
        $filesystem->symlink($root, $scratch.'/sortie/compte');
        $manager = $this->manager($owner, $conversation);

        // A link is not listed, but a forged action names it: deleting through it would delete notes.txt.
        self::assertSame(['sortie'], $this->names($manager->render()->crawler()));
        $manager->call('askDelete', ['path' => 'scratch/lien.txt']);
        $manager->call('delete');
        self::assertFileExists($root.'/notes.txt');
        self::assertTrue(is_link($scratch.'/lien.txt'));
        $manager->call('editName', ['path' => 'scratch/sortie/compte']);
        $manager->set('newName', 'x');
        $manager->call('rename');
        self::assertTrue(is_link($scratch.'/sortie/compte'));

        // A folder holding a link: the link goes, never what it points to.
        $manager->call('askDelete', ['path' => 'scratch/sortie']);
        $manager->call('delete');
        self::assertDirectoryDoesNotExist($scratch.'/sortie');
        self::assertFileExists($root.'/notes.txt');
    }

    public function testNothingChangesWhileATurnRuns(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $other = $this->conversationOf($owner);
        $this->write($owner, $this->scratchOf($conversation).'brouillon.txt', 'b');
        $this->write($owner, 'notes.txt', 'n');
        // Before the first request: it reboots the kernel, which detaches the entities created here.
        self::getContainer()->get(TurnRepository::class)->add($other, '0193d1a0-0000-7000-8000-000000000001', 'Question');
        $manager = $this->manager($owner, $conversation);

        // My files: any of the account's turns may be reading them.
        $manager->call('open', ['path' => '']);
        $crawler = $manager->render()->crawler();
        self::assertStringContainsString('Ernest is working in one of your conversations', $crawler->text());
        self::assertCount(3, $crawler->filter('.dropdown-menu button[disabled]'), 'Rename, move, delete.');
        self::assertNotNull($crawler->filter('#files-new-folder')->attr('disabled'));
        $manager->call('askDelete', ['path' => 'notes.txt']);
        self::assertStringContainsString('Ernest is working', $manager->call('delete')->render()->crawler()->filter('#files-result')->text());
        self::assertFileExists($this->directoryOf($owner).'/notes.txt', 'The server refuses too.');

        // This conversation's files: only its own turns.
        $manager->call('open', ['path' => 'scratch']);
        self::assertCount(0, $manager->render()->crawler()->filter('.dropdown-menu button[disabled]'));
        // Through the entity manager of now: the requests above rebooted the kernel, $conversation is detached.
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $current = $entityManager->find(Conversation::class, $conversation->getId());
        self::assertNotNull($current);
        self::getContainer()->get(TurnRepository::class)->add($current, '0193d1a0-0000-7000-8000-000000000002', 'Question');
        $manager->call('editName', ['path' => 'scratch/brouillon.txt']);
        $manager->set('newName', 'final.txt');
        $manager->call('rename');
        self::assertFileExists($this->directoryOf($owner).'/'.$this->scratchOf($conversation).'brouillon.txt');
        // Keeping changes my files: refused too.
        self::assertStringContainsString('Ernest is working', $manager->call('keepFile', ['path' => 'scratch/brouillon.txt'])->render()->crawler()->filter('#files-result')->text());
        self::assertFileDoesNotExist($this->directoryOf($owner).'/brouillon.txt');
        // Sending never replaces anything: allowed.
        $manager->call('upload', files: [FileManager::INPUT => [$this->upload('ajout.txt', 'a')]]);
        self::assertFileExists($this->directoryOf($owner).'/'.$this->scratchOf($conversation).'ajout.txt');
    }

    public function testKeepCopiesAScratchFileToMyFilesUnderASafeNameNeverOverwriting(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $this->write($owner, $this->scratchOf($conversation).'sortie/Résumé final.TXT', 'nouveau');
        $this->write($owner, 'Resume-final.txt', 'ancien');
        $manager = $this->manager($owner, $conversation);
        $manager->call('open', ['path' => 'scratch/sortie']);

        $crawler = $manager->call('keepFile', ['path' => 'scratch/sortie/Résumé final.TXT'])->render()->crawler();

        self::assertStringContainsString('Kept in my files: Resume-final-2.txt', $crawler->filter('#files-result[role="status"]')->text());
        self::assertStringEqualsFile($this->directoryOf($owner).'/Resume-final-2.txt', 'nouveau');
        self::assertStringEqualsFile($this->directoryOf($owner).'/Resume-final.txt', 'ancien');
        self::assertFileExists($this->directoryOf($owner).'/'.$this->scratchOf($conversation).'sortie/Résumé final.TXT', 'A copy: the model\'s paths stay right.');
    }

    public function testRenameUsesASafeNameAndNeverOverwrites(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $this->write($owner, 'notes.txt', 'notes');
        $this->write($owner, 'plan.txt', 'plan');
        $root = $this->directoryOf($owner);
        $manager = $this->manager($owner, $conversation);
        $manager->call('open', ['path' => '']);

        $field = $manager->call('editName', ['path' => 'notes.txt'])->render()->crawler()->filter('#files-new-name');
        self::assertSame('notes.txt', $field->attr('value'), 'Filled with the current name.');
        self::assertSame('done', $field->attr('enterkeyhint'));
        self::assertSame('off', $field->attr('autocorrect'));

        // Taken: refused, the field stays open and says why.
        $manager->set('newName', 'plan.txt');
        $crawler = $manager->call('rename')->render()->crawler();
        self::assertSame('true', $crawler->filter('#files-new-name')->attr('aria-invalid'));
        self::assertSame('plan.txt already exists here: choose another name.', $crawler->filter('#files-name-error')->text());
        self::assertStringEqualsFile($root.'/plan.txt', 'plan');

        $manager->set('newName', '¡¿!');
        self::assertSame('Type a name with at least one letter or digit.', $manager->call('rename')->render()->crawler()->filter('#files-name-error')->text());

        $manager->set('newName', '  Exposé des volcans.MD ');
        $crawler = $manager->call('rename')->render()->crawler();
        self::assertCount(0, $crawler->filter('#files-new-name'), 'Closed once renamed.');
        self::assertStringContainsString('Renamed: Expose-des-volcans.md', $crawler->filter('#files-result')->text());
        self::assertStringEqualsFile($root.'/Expose-des-volcans.md', 'notes');
        self::assertFileDoesNotExist($root.'/notes.txt');

        // Cancel leaves everything as it was.
        $manager->call('editName', ['path' => 'plan.txt']);
        $manager->set('newName', 'autre.txt');
        self::assertCount(0, $manager->call('cancel')->render()->crawler()->filter('#files-new-name'));
        self::assertFileExists($root.'/plan.txt');
    }

    public function testAZipHoldsTheVisibleFilesOfTheFolderAndIsCheckedFirst(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $other = $this->conversationOf($owner);
        $this->write($owner, 'notes.txt', 'notes');
        $this->write($owner, 'photos/plage/a.png', $this->png());
        $this->write($owner, 'photos/.cache/secret', 'caché');
        $this->write($owner, $this->scratchOf($other).'autre.txt', 'autre conversation');
        new Filesystem()->symlink($this->directoryOf($this->user('paul@example.com')), $this->directoryOf($owner).'/photos/paul');
        $manager = $this->manager($owner, $conversation);
        $manager->call('open', ['path' => '']);

        // The action checks, then the browser downloads from the route (the Live calls first: a GET leaves no component).
        $manager->call('zip');
        $url = (string) $this->client->getResponse()->headers->get('X-Live-Download-Url');
        self::assertSame('/conversations/'.$conversation->getId().'/zip?path=', $url);
        $manager->call('zip', ['path' => 'photos']);
        $folderUrl = (string) $this->client->getResponse()->headers->get('X-Live-Download-Url');

        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSame('application/zip', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertSame('attachment; filename=my-files.zip', $this->client->getResponse()->headers->get('Content-Disposition'));
        self::assertSame("sandbox; default-src 'none'", $this->client->getResponse()->headers->get('Content-Security-Policy'));
        self::assertSame(['notes.txt', 'photos/', 'photos/plage/', 'photos/plage/a.png'], $this->entriesOf($this->client->getInternalResponse()->getContent()), 'No conversations/, no hidden entry, no link.');

        // A folder's zip holds the folder itself.
        $this->client->request('GET', $folderUrl);
        self::assertSame('attachment; filename=photos.zip', $this->client->getResponse()->headers->get('Content-Disposition'));
        self::assertSame(['photos/plage/', 'photos/plage/a.png'], $this->entriesOf($this->client->getInternalResponse()->getContent()));

        // This conversation's files.
        $this->write($owner, $this->scratchOf($conversation).'brouillon.txt', 'b');
        $this->client->request('GET', '/conversations/'.$conversation->getId().'/zip?path=scratch');
        self::assertSame('attachment; filename=this-conversation.zip', $this->client->getResponse()->headers->get('Content-Disposition'));
        self::assertSame(['brouillon.txt'], $this->entriesOf($this->client->getInternalResponse()->getContent()));
    }

    public function testAZipTooLargeOrEmptyIsRefusedBeforeItsFirstByte(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner);
        $this->write($owner, 'video/a.mp4', '');
        // Sparse: over the limit on paper, nothing written to the disk.
        $handle = fopen($this->directoryOf($owner).'/video/a.mp4', 'r+');
        self::assertNotFalse($handle);
        ftruncate($handle, WorkspaceFiles::MAX_ZIP_BYTES + 1);
        fclose($handle);
        $this->write($owner, 'vide/.keep', '');
        $manager = $this->manager($owner, $conversation);

        $manager->call('zip', ['path' => 'video']);
        self::assertNull($this->client->getResponse()->headers->get('X-Live-Download-Url'));
        self::assertStringContainsString('More than 500 MB: too large for a zip', $manager->render()->crawler()->filter('#files-result')->text());
        $manager->call('zip', ['path' => 'vide']);
        self::assertStringContainsString('Nothing to zip: this folder is empty.', $manager->render()->crawler()->filter('#files-result')->text());

        // The route checks too (the Live test client rethrows exceptions).
        $this->client->catchExceptions(true);
        $this->client->request('GET', '/conversations/'.$conversation->getId().'/zip?path=video');
        self::assertResponseStatusCodeSame(404);

        // Another account's conversation: refused.
        $this->client->loginUser($this->user('paul@example.com'));
        $this->client->request('GET', '/conversations/'.$conversation->getId().'/zip?path=vide');
        self::assertResponseStatusCodeSame(403);
    }

    /**
     * @return list<string>
     */
    private function names(Crawler $crawler): array
    {
        return $crawler->filter('.file-row .file-name')->each(static fn (Crawler $name): string => $name->text());
    }

    /**
     * @return list<string>
     */
    private function entriesOf(string $zip): array
    {
        $path = new Filesystem()->tempnam(TestFiles::directory(), 'zip');
        new Filesystem()->dumpFile($path, $zip);
        $archive = new \ZipArchive();
        self::assertTrue($archive->open($path));
        $entries = [];
        for ($i = 0; $i < $archive->numFiles; ++$i) {
            $entries[] = (string) $archive->getNameIndex($i);
        }
        $archive->close();
        sort($entries);

        return $entries;
    }

    private function scratchOf(Conversation $conversation): string
    {
        return 'conversations/'.$conversation->getId()->toRfc4122().'/';
    }

    /** A real 1x1 PNG: the preview reads the type from the content. */
    private function png(): string
    {
        return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=', true);
    }

    /**
     * The manager of the conversation's modal, opened on this conversation's files (it opens on my files).
     */
    private function manager(User $owner, Conversation $conversation, string $open = 'scratch'): TestLiveComponent
    {
        $this->client->loginUser($owner);
        $manager = $this->createLiveComponent('FileManager', ['conversationId' => $conversation->getId()->toRfc4122()], $this->client);

        return '' === $open ? $manager : $manager->call('open', ['path' => $open]);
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
