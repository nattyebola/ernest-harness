<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Conversation;
use App\Entity\User;
use App\Tests\AssertsIcons;
use App\Tests\UsesConnectors;
use App\Twig\Components\ConversationList;
use App\User\UserManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Uid\Uuid;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

/**
 * Renaming a conversation in its header (ConversationTitle), as the browser does it: the page, then the Live actions.
 */
final class ConversationTitleTest extends WebTestCase
{
    use AssertsIcons;
    use InteractsWithLiveComponents;
    use UsesConnectors;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    public function testTheHeaderShowsTheTitleWithARenameButton(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner, 'Combien de fichiers ?');
        $this->client->loginUser($owner);

        $crawler = $this->client->request('GET', '/conversations/'.$conversation->getId());

        self::assertResponseIsSuccessful();
        self::assertSame('Combien de fichiers ?', $crawler->filter('#conversation-title h1')->text());
        self::assertSelectorExists('#conversation-title button[data-live-action-param="edit"][aria-label="Rename"]');
        self::assertIcon('bi:pencil', $crawler->filter('#conversation-title button[data-live-action-param="edit"] > svg'));
        self::assertSelectorNotExists('#conversation-title input[name="conversation_title[title]"]');
    }

    public function testTheOwnerRenamesAndTheListFollows(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner, 'Combien de fichiers ?');
        $title = $this->title($owner, $conversation);

        $title->call('edit');
        $field = $title->render()->crawler()->filter('input[name="conversation_title[title]"]');
        self::assertSame('Combien de fichiers ?', $field->attr('value'), 'The field starts from the current title.');
        self::assertSame('120', $field->attr('maxlength'));

        $title->submitForm(['conversation_title' => ['title' => '  Exposé sur les volcans  ']], 'rename');

        $html = $title->render();
        self::assertSame('Exposé sur les volcans', $html->crawler()->filter('h1')->text(), 'Trimmed, saved, the field closed.');
        self::assertCount(0, $html->crawler()->filter('input[name="conversation_title[title]"]'));
        self::assertStringContainsString(ConversationList::RENAMED, (string) $html, 'The left panel is told to re-render.');
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $stored = self::getContainer()->get(EntityManagerInterface::class)->find(Conversation::class, $conversation->getId());
        self::assertSame('Exposé sur les volcans', $stored?->getTitle());
        self::assertSame($conversation->getUpdatedAt()->format('Y-m-d H:i:s'), $stored->getUpdatedAt()->format('Y-m-d H:i:s'), 'A rename does not move the conversation up the list.');

        $list = $this->createLiveComponent('ConversationList', ['currentId' => $conversation->getId()->toRfc4122()], $this->client);
        self::assertStringContainsString('Exposé sur les volcans', (string) $list->emit(ConversationList::RENAMED)->render());
    }

    public function testABlankOrTooLongTitleIsRefusedAndTheFieldStaysOpen(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner, 'Combien de fichiers ?');
        $title = $this->title($owner, $conversation);
        $title->call('edit');
        // After createLiveComponent(), which turns exception catching off: the 422 is the response under test.
        $this->client->catchExceptions(true);

        foreach (['   ', str_repeat('a', 121)] as $refused) {
            $title->submitForm(['conversation_title' => ['title' => $refused]], 'rename');

            self::assertSame(422, $this->client->getResponse()->getStatusCode(), 'Refused: '.\strlen($refused).' characters.');
            $crawler = new Crawler((string) $this->client->getResponse()->getContent());
            self::assertCount(1, $crawler->filter('input[name="conversation_title[title]"].is-invalid'), 'Live re-renders the open field with its error.');
        }

        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertSame('Combien de fichiers ?', self::getContainer()->get(EntityManagerInterface::class)->find(Conversation::class, $conversation->getId())?->getTitle());
    }

    /**
     * With assets/live/focus.js, the open field's form gives the focus back to the pencil once it closes
     * (Save, Cancel); a refused title takes it to the field in error.
     */
    public function testTheFocusGoesBackToThePencilOrToTheRefusedField(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner, 'Combien de fichiers ?');
        $title = $this->title($owner, $conversation);
        $root = $title->render()->crawler()->filter('[data-live-name-value="ConversationTitle"]');
        self::assertSame('', $root->attr('data-focus-invalid'));
        self::assertCount(1, $root->filter('button#conversation-rename[data-live-action-param="edit"]'));

        $form = $title->call('edit')->render()->crawler()->filter('form[data-live-action-param="rename"]');
        self::assertSame('conversation-rename', $form->attr('data-focus-after-render'), 'Save and Cancel are inside it.');
        self::assertCount(1, $form->filter('button[data-live-action-param="cancel"]'));

        $this->client->catchExceptions(true);
        $title->submitForm(['conversation_title' => ['title' => '   ']], 'rename');
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        $refused = new Crawler((string) $this->client->getResponse()->getContent());
        $root = $refused->filter('[data-live-name-value="ConversationTitle"]');
        self::assertSame('', $root->attr('data-focus-invalid'));
        self::assertSame('conversation_title[title]', $root->filter('[aria-invalid="true"]')->first()->attr('name'), 'The first field in error is the title.');
    }

    public function testCancelClosesTheFieldWithoutRenaming(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner, 'Combien de fichiers ?');
        $title = $this->title($owner, $conversation);

        $title->call('edit')->call('cancel');

        self::assertSame('Combien de fichiers ?', $title->render()->crawler()->filter('h1')->text());
        self::assertCount(0, $title->render()->crawler()->filter('input[name="conversation_title[title]"]'));
    }

    public function testEscapeInTheFieldCancelsTheEditInsteadOfStoppingTheTurn(): void
    {
        $owner = $this->user('marie@example.com');
        $conversation = $this->conversationOf($owner, 'Combien de fichiers ?');
        $title = $this->title($owner, $conversation);

        $crawler = $title->call('edit')->render()->crawler();
        $field = $crawler->filter('input[name="conversation_title[title]"]');
        self::assertCount(0, $crawler->filter('form[action$="/delete"]'), 'No delete while the title is edited.');

        // Stimulus' key filter calls Live's own "cancel" action; ":prevent" marks the key handled, which the page's
        // Escape → Stop shortcut leaves alone (stop_shortcut_controller.js checks defaultPrevented).
        self::assertSame('keydown.esc->live#action:prevent', $field->attr('data-action'));
        self::assertSame('cancel', $field->attr('data-live-action-param'));
        self::assertSame('submit-shortcut', $field->attr('data-controller'), 'Still focused when the field appears.');
    }

    public function testAnotherAccountCannotRename(): void
    {
        $conversation = $this->conversationOf($this->user('marie@example.com'), 'Combien de fichiers ?');
        $intruder = $this->user('paul@example.com');
        $this->client->loginUser($intruder);

        $this->expectExceptionMessageMatches('/403|Access Denied/i');
        $this->createLiveComponent('ConversationTitle', ['conversationId' => $conversation->getId()->toRfc4122()], $this->client)
            ->submitForm(['conversation_title' => ['title' => 'Piraté']], 'rename');
    }

    private function title(User $owner, Conversation $conversation): TestLiveComponent
    {
        $this->client->loginUser($owner);

        return $this->createLiveComponent('ConversationTitle', ['conversationId' => $conversation->getId()->toRfc4122()], $this->client);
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

    private function conversationOf(User $owner, string $title): Conversation
    {
        $conversation = new Conversation(Uuid::v7(), $owner, $title, self::ollama());
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($conversation);
        $entityManager->flush();

        return $conversation;
    }
}
