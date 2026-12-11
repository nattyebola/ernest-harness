<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Chat\TurnProgress;
use App\Entity\Connector;
use App\Entity\Conversation;
use App\Entity\User;
use App\Model\ConnectorBackends;
use App\Model\ConnectorType;
use App\Model\ModelAvailability;
use App\Model\ModelCatalog;
use App\Repository\UserRepository;
use App\Tests\MockOllama;
use App\Tests\UsesConnectors;
use App\User\UserManager;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * The connectors and the two switches seen from the browser: global (section "Connectors") and per user (account page).
 */
final class ModelAdminTest extends WebTestCase
{
    use InteractsWithLiveComponents;
    use UsesConnectors;

    private KernelBrowser $client;
    private string $local;
    private string $gemma;
    private string $paid;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        MockOllama::reset();
        $this->local = self::ollama();
        $this->gemma = self::ollama('gemma4:12b');
        $this->paid = self::openRouter();
    }

    private function user(string $email, bool $admin = false): User
    {
        $user = new User();
        $user->setEmail($email);
        $user->setAdmin($admin);
        $users = self::getContainer()->get(UserManager::class);
        $users->changePassword($user, 'un-mot-de-passe-solide');
        $users->save($user);

        return $user;
    }

    public function testOnlyAdminsReachTheModelsPage(): void
    {
        $this->client->loginUser($this->user('paul@example.com'));
        $this->client->request('GET', '/admin/connectors');
        self::assertResponseStatusCodeSame(403);
    }

    /**
     * A compact list of the connectors, and below it the panel of the selected one, its key in the URL; without a
     * choice, the default connector's.
     */
    public function testTheModelsPageListsTheConnectorsAndShowsTheSelectedOnesPanel(): void
    {
        $empty = self::addConnector(ConnectorType::OpenRouter, null);
        $this->client->loginUser($this->user('admin@example.com', admin: true));

        $crawler = $this->client->request('GET', '/admin/connectors');

        self::assertResponseIsSuccessful();
        $items = $crawler->filter('.list-group > a.list-group-item');
        self::assertSame(['connector-item-'.$this->local, 'connector-item-'.$this->gemma, 'connector-item-'.$this->paid, 'connector-item-'.$empty], $items->extract(['id']));
        self::assertSame('/admin/connectors?connector='.$this->gemma, $items->eq(1)->attr('href'), 'A real link, handled in place by Live.');
        self::assertSame('select', $items->eq(1)->attr('data-live-action-param'));
        self::assertStringContainsString('qwen/qwen4-max · alibaba', $crawler->filter('#connector-item-'.$this->paid)->text());
        self::assertStringContainsString('no model yet', $crawler->filter('#connector-item-'.$empty)->text());
        // No panel before a line is chosen, a line inviting to choose one instead.
        self::assertCount(0, $crawler->filter('.list-group > a[aria-current="true"]'), 'No choice: no line is current.');
        self::assertCount(0, $crawler->filter('section.card[id^="connector-"]'));
        self::assertSelectorTextContains('p.admin-form', 'Choose a connector in the list to see its details.');

        $crawler = $this->client->request('GET', '/admin/connectors?connector='.$this->paid);
        self::assertSame([$this->paid], $crawler->filter('.list-group > a[aria-current="true"].active')->extract(['data-live-key-param']));
        self::assertSame(['connector-'.$this->paid], $crawler->filter('section.card[id^="connector-"]')->extract(['id']), 'One panel, the selected connector\'s.');
        self::assertCount(1, $crawler->filter('#connector-'.$this->paid.' a[href="/admin/openrouter?connector='.$this->paid.'"]'), 'An OpenRouter model is chosen on the OpenRouter page.');

        $crawler = $this->client->request('GET', '/admin/connectors?connector='.$this->local);
        self::assertSame([$this->local], $crawler->filter('.list-group > a[aria-current="true"]')->extract(['data-live-key-param']));
        self::assertStringContainsString('Loaded in VRAM', $crawler->filter('#connector-'.$this->local)->text());
        self::assertCount(1, $crawler->filter('#connector-'.$this->local.' a[href="/admin/evals/new?connector='.$this->local.'"]'));
        self::assertCount(1, $crawler->filter('#connector-'.$this->local.' a[href="/admin/system-prompt/'.$this->local.'"]'), 'Its prompt, in the section "System prompt".');

        $crawler = $this->client->request('GET', '/admin/connectors?connector='.$empty);
        self::assertCount(0, $crawler->filter('#connector-'.$empty.' button[data-live-action-param="toggle"]'), 'Nothing to switch without a model.');

        self::assertCount(0, $this->client->request('GET', '/admin/connectors?connector=999999')->filter('section.card[id^="connector-"]'), 'An unknown key: no panel.');

        $rendered = $this->createLiveComponent('ConnectorList', [], $this->client)->call('select', ['key' => $this->gemma])->render()->crawler();
        self::assertCount(1, $rendered->filter('#connector-'.$this->gemma));
        self::assertCount(0, $rendered->filter('#connector-'.$this->paid));
    }

    public function testAdminDisablesTheLocalModelWhichFreesTheGpu(): void
    {
        $this->client->loginUser($this->user('admin@example.com', admin: true));
        $crawler = $this->client->request('GET', '/admin/connectors?connector='.$this->local);
        self::assertResponseIsSuccessful();

        self::assertCount(1, $crawler->filter('button[data-live-action-param="toggle"][data-live-key-param="'.$this->local.'"][data-live-enabled-param="0"]'));

        MockOllama::$loaded = [];
        $rendered = $this->createLiveComponent('ConnectorList', ['selected' => $this->local], $this->client)
            ->call('toggle', ['key' => $this->local, 'enabled' => '0'])
            ->render()->crawler();

        self::assertFalse(self::getContainer()->get(ModelAvailability::class)->isEnabled($this->local));
        $unload = array_values(array_filter(MockOllama::$requests, static fn (array $r): bool => str_ends_with($r['url'], '/api/generate')));
        self::assertCount(1, $unload, 'The model is unloaded right away.');
        self::assertStringContainsString('Not in VRAM', $rendered->filter('#connector-'.$this->local)->text());
        self::assertCount(1, $rendered->filter('button[data-live-key-param="'.$this->local.'"][data-live-enabled-param="1"]'), 'Now offered to turn back on.');
        self::assertTrue(self::getContainer()->get(ModelAvailability::class)->isEnabled($this->gemma), 'Only that connector.');
    }

    /**
     * A button that stays after its action names itself as where the focus goes back (assets/live/focus.js): Chrome
     * takes the focus off a button disabled while its action runs (data-loading). "Make default" leaves once done:
     * to the card's "Disable".
     */
    public function testButtonsThatStayAfterTheirActionGetTheFocusBack(): void
    {
        $this->client->loginUser($this->user('admin@example.com', admin: true));
        $page = $this->createLiveComponent('ConnectorList', ['selected' => $this->local], $this->client);

        $card = $page->render()->crawler()->filter('#connector-'.$this->local);
        $toggle = 'toggle-connector-'.$this->local;
        self::assertSame($toggle, $card->filter('#'.$toggle.'[data-live-action-param="toggle"]')->attr('data-focus-after-render'));
        $makeDefault = 'make-default-'.$this->local;
        self::assertSame($makeDefault.' '.$toggle, $card->filter('#'.$makeDefault.'[data-live-action-param="makeDefault"]')->attr('data-focus-after-render'));
        self::assertSame('connector-panel-title', $page->render()->crawler()->filter('#add-ollama[data-live-action-param="addOllama"]')->attr('data-focus-after-render'), 'The menu closed: to the new connector\'s panel.');
        self::assertSame('-1', $page->render()->crawler()->filter('h2#connector-panel-title')->attr('tabindex'));

        $card = $page->call('toggle', ['key' => $this->local, 'enabled' => '0'])->render()->crawler()->filter('#connector-'.$this->local);
        self::assertCount(1, $card->filter('#'.$toggle.'[data-live-enabled-param="1"]'), 'Still there, same id: it gets the focus back.');

        $card = $page->call('makeDefault', ['key' => $this->gemma])->render()->crawler()->filter('#connector-'.$this->gemma);
        self::assertCount(0, $card->filter('#make-default-'.$this->gemma), 'Gone once done…');
        self::assertCount(1, $card->filter('#toggle-connector-'.$this->gemma), '…the focus goes to its second target.');
    }

    /**
     * A type whose service does not answer cannot be added (greyed out, with a note saying
     * why), and its connectors stay listed, marked unavailable, still manageable.
     */
    public function testAStoppedOllamaGreysOutTheLocalConnectorsOnly(): void
    {
        MockOllama::$ollamaDown = true;
        $this->client->loginUser($this->user('admin@example.com', admin: true));
        $page = $this->createLiveComponent('ConnectorList', ['selected' => $this->local], $this->client);
        $crawler = $page->render()->crawler();

        $addOllama = $crawler->filter('#add-ollama');
        self::assertNotNull($addOllama->attr('disabled'));
        self::assertNull($addOllama->attr('data-action'));
        self::assertSame('backend-down-ollama', $addOllama->attr('aria-describedby'));
        self::assertStringContainsString('Ollama does not answer', $crawler->filter('#backend-down-ollama')->text());
        self::assertNull($crawler->filter('#add-openrouter')->attr('disabled'), 'OpenRouter is not concerned.');
        self::assertSame('addOpenRouter', $crawler->filter('#add-openrouter')->attr('data-live-action-param'));
        self::assertCount(0, $crawler->filter('#backend-down-openrouter'));

        self::assertSame('Unavailable', $crawler->filter('#connector-item-'.$this->local.' .badge.text-bg-warning')->text());
        self::assertCount(0, $crawler->filter('#connector-item-'.$this->paid.' .badge.text-bg-warning'));
        $panel = $crawler->filter('#connector-'.$this->local);
        self::assertStringContainsString('Ollama does not answer', $panel->filter('.alert-warning')->text());
        self::assertCount(0, $panel->filter('#choose-model-'.$this->local), 'No download while Ollama is stopped.');
        self::assertCount(0, $panel->filter('a[href*="/admin/evals/new"]'));
        self::assertCount(1, $panel->filter('#toggle-connector-'.$this->local), 'Still turned off or on.');

        $this->expectException(BadRequestHttpException::class);
        $page->call('addOllama');
    }

    /**
     * The admin's choice stands while its service is down: the badge does not move to the connector standing in.
     */
    public function testTheChosenDefaultKeepsItsBadgeWhileItsServiceIsDown(): void
    {
        MockOllama::$ollamaDown = true;
        $this->client->loginUser($this->user('admin@example.com', admin: true));

        $crawler = $this->createLiveComponent('ConnectorList', ['selected' => $this->local], $this->client)->call('makeDefault', ['key' => $this->local])->render()->crawler();

        self::assertCount(1, $crawler->filter('#connector-'.$this->local.' .badge.text-bg-primary'));
        self::assertCount(0, $crawler->filter('#make-default-'.$this->local));
        self::assertCount(0, $crawler->filter('#connector-item-'.$this->paid.' .badge.text-bg-light'));
    }

    public function testWithoutAnOpenRouterKeyTheOpenRouterConnectorsAreGreyedOut(): void
    {
        $container = self::getContainer();
        $container->set(ConnectorBackends::class, new ConnectorBackends($container->get(HttpClientInterface::class), $container->get('backends.cache'), new NullLogger(), ''));
        $this->client->disableReboot();
        $this->client->loginUser($this->user('admin@example.com', admin: true));
        $crawler = $this->createLiveComponent('ConnectorList', ['selected' => $this->paid], $this->client)->render()->crawler();

        self::assertNotNull($crawler->filter('#add-openrouter')->attr('disabled'));
        self::assertSame('backend-down-openrouter', $crawler->filter('#add-openrouter')->attr('aria-describedby'));
        self::assertStringContainsString('OPENROUTER_API_KEY', $crawler->filter('#backend-down-openrouter')->text());
        self::assertSame('addOllama', $crawler->filter('#add-ollama')->attr('data-live-action-param'));
        self::assertSame('Unavailable', $crawler->filter('#connector-item-'.$this->paid.' .badge.text-bg-warning')->text());
        self::assertCount(0, $crawler->filter('#connector-item-'.$this->local.' .badge.text-bg-warning'));
    }

    /**
     * Users see the pseudonym only, the admin sees it with the technical name.
     */
    public function testAdminGivesAModelAPseudonymWhichUsersSeeInsteadOfItsName(): void
    {
        $this->client->loginUser($this->user('admin@example.com', admin: true));
        $page = $this->createLiveComponent('ConnectorList', [], $this->client);

        $card = $page->call('name', ['key' => $this->local])->render()->crawler()->filter('#connector-'.$this->local);
        $field = $card->filter('form[data-live-action-param="saveName"] input#pseudonym-field-'.$this->local.'[maxlength="40"]');
        self::assertCount(1, $field);
        self::assertSame('Pseudonym shown to users', $card->filter('label[for="pseudonym-field-'.$this->local.'"]')->text());
        self::assertCount(0, $card->filter('#pseudonym-'.$this->local), 'The button leaves while its form is open…');
        self::assertSame('pseudonym-'.$this->local.' pseudonym-field-'.$this->local, $card->filter('form[data-live-action-param="saveName"]')->attr('data-focus-after-render'), '…and gets the focus back once it closes.');

        $card = $page->set('pseudonym', 'Robot malin')->call('saveName')->render()->crawler()->filter('#connector-'.$this->local);
        self::assertCount(0, $card->filter('form[data-live-action-param="saveName"]'));
        self::assertSame('Robot malin', $card->filter('strong')->text());
        self::assertStringContainsString('(qwen3:14b)', $card->text(), 'The admin still sees the technical name.');

        // Another connector cannot take it: the form stays, the field says why.
        $card = $page->call('name', ['key' => $this->gemma])->set('pseudonym', 'ROBOT MALIN')->call('saveName')->render()->crawler()->filter('#connector-'.$this->gemma);
        $field = $card->filter('#pseudonym-field-'.$this->gemma.'.is-invalid[aria-invalid="true"]');
        self::assertCount(1, $field);
        self::assertSame('Another connector already has this pseudonym.', $card->filter('#pseudonym-field-'.$this->gemma.'-error[role="status"]')->text());
        self::assertStringContainsString('pseudonym-field-'.$this->gemma.'-error', (string) $field->attr('aria-describedby'));

        // The user sees the pseudonym in the composer, never the technical name.
        $this->client->loginUser($this->user('paul@example.com'));
        $crawler = $this->client->request('GET', '/');
        self::assertSame('Robot malin', $crawler->filter('#message_connector .composer-agent-label')->text());
        self::assertSame(['Robot malin', 'gemma4:12b'], $crawler->filter('.composer-agent-menu .dropdown-item')->each(static fn (Crawler $item): string => trim($item->text())));
        self::assertStringNotContainsString('qwen3:14b', $crawler->filter('.composer')->text());

        // And in a conversation's header.
        $paul = self::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['email' => 'paul@example.com']);
        self::assertInstanceOf(User::class, $paul);
        $conversation = new Conversation(Uuid::v7(), $paul, 'Question', $this->local);
        self::getContainer()->get(EntityManagerInterface::class)->persist($conversation);
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $crawler = $this->client->request('GET', '/conversations/'.$conversation->getId());
        self::assertSame('Robot malin', $crawler->filter('.chat-header-model')->text());
        self::assertSame('Robot malin', $crawler->filter('.chat-header-chip')->attr('data-bs-title'));
    }

    public function testOnlyAnAdminCanToggleAModel(): void
    {
        $this->client->loginUser($this->user('paul@example.com'));

        // Live requests go to /_components, outside the /admin access rule: the component checks the role itself.
        $this->expectException(AccessDeniedException::class);
        try {
            $this->createLiveComponent('ConnectorList', [], $this->client)->call('toggle', ['key' => $this->local, 'enabled' => '0']);
        } finally {
            self::assertTrue(self::getContainer()->get(ModelAvailability::class)->isEnabled($this->local));
        }
    }

    public function testAddingAnOpenRouterConnectorLeadsToItsModelChoice(): void
    {
        $this->client->loginUser($this->user('admin@example.com', admin: true));

        $this->createLiveComponent('ConnectorList', [], $this->client)->call('addOpenRouter');

        $connectors = self::getContainer()->get(EntityManagerInterface::class)->getRepository(Connector::class)->findBy([], ['id' => 'DESC'], 1);
        self::assertCount(1, $connectors);
        self::assertSame([ConnectorType::OpenRouter, null, 'admin@example.com'], [$connectors[0]->getType(), $connectors[0]->getModel(), $connectors[0]->getUpdatedBy()]);
        self::assertResponseRedirects('/admin/openrouter?connector='.$connectors[0]->getKey());
        self::assertFalse(self::getContainer()->get(ModelCatalog::class)->has($connectors[0]->getKey()), 'Offered to nobody until its model is chosen.');
    }

    public function testDeletingAConnectorKeepsItsConversationsWhichThenAskForAnotherModel(): void
    {
        $paul = $this->user('paul@example.com');
        $conversation = new Conversation(Uuid::v7(), $paul, 'Question', $this->local);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($conversation);
        $entityManager->flush();
        $this->client->loginUser($this->user('admin@example.com', admin: true));
        $crawler = $this->client->request('GET', '/admin/connectors?connector='.$this->local);
        $form = $crawler->filter('#connector-'.$this->local.' form[action$="/delete"]');
        self::assertStringContainsString('1 conversation uses it', (string) $form->attr('data-turbo-confirm'));

        // A forged request without the token: refused (an invalid CSRF token sends back to the login page).
        $this->client->request('POST', (string) $form->attr('action'), ['_token' => 'quelconque']);
        self::assertResponseRedirects('/login');
        self::assertTrue(self::getContainer()->get(ModelCatalog::class)->has($this->local));

        $this->client->loginUser($this->user('root@example.com', admin: true));
        $form = $this->client->request('GET', '/admin/connectors?connector='.$this->local)->filter('#connector-'.$this->local.' form[action$="/delete"]');
        $this->client->request('POST', (string) $form->attr('action'), ['_token' => $form->filter('input[name="_token"]')->attr('value')]);
        self::assertResponseRedirects('/admin/connectors');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-success', 'Connector deleted');
        self::assertFalse(self::getContainer()->get(ModelCatalog::class)->has($this->local));

        $reloaded = self::getContainer()->get(EntityManagerInterface::class)->find(Conversation::class, $conversation->getId());
        self::assertInstanceOf(Conversation::class, $reloaded);
        self::assertSame($this->local, $reloaded->getConnector(), 'The conversation keeps its history and the key.');
        $this->client->loginUser($paul);
        $this->client->request('GET', '/conversations/'.$conversation->getId());
        self::assertSelectorTextContains('#conversation-model', 'removed model');
        // Only gemma4:12b is left to this account: named, nothing to choose.
        self::assertSelectorTextContains('.composer-agent > data#message_connector', 'gemma4:12b', 'Another model is asked for.');
    }

    public function testAConnectorWithATurnRunningIsNotDeleted(): void
    {
        $conversation = new Conversation(Uuid::v7(), $this->user('paul@example.com'), 'Question', $this->paid);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($conversation);
        $entityManager->flush();
        self::getContainer()->get(TurnProgress::class)->start($conversation, '0193d1a0-0000-7000-8000-000000000001', 'Question');
        $this->client->loginUser($this->user('admin@example.com', admin: true));
        $crawler = $this->client->request('GET', '/admin/connectors?connector='.$this->paid);
        $form = $crawler->filter('#connector-'.$this->paid.' form[action$="/delete"]');

        $this->client->request('POST', (string) $form->attr('action'), ['_token' => $form->filter('input[name="_token"]')->attr('value')]);

        self::assertResponseRedirects('/admin/connectors');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-warning', 'This connector is used by a running conversation');
        self::assertTrue(self::getContainer()->get(ModelCatalog::class)->has($this->paid));
    }

    public function testAdminGrantsAPaidModelToAUser(): void
    {
        $paul = $this->user('paul@example.com');
        $this->client->loginUser($this->user('admin@example.com', admin: true));

        $crawler = $this->client->request('GET', '/admin/users/'.$paul->getId().'/edit');
        $checked = $crawler->filter('input[name="user_admin[models][]"]:checked')->extract(['value']);
        self::assertSame([$this->local, $this->gemma], $checked, 'By default: local ones checked, the paid one not.');
        self::assertStringContainsString('qwen/qwen4-max · alibaba', $crawler->filter('label[for="user_admin_models_2"]')->text(), 'Labelled by its model and provider.');

        $this->createLiveComponent('UserForm', ['initialFormData' => $paul], $this->client)
            ->submitForm(['user_admin' => ['models' => [$this->local, $this->gemma, $this->paid]]], 'save');
        self::assertResponseRedirects('/admin/users');

        $paul = self::getContainer()->get(UserRepository::class)->findOneByEmail('paul@example.com');
        self::assertInstanceOf(User::class, $paul);
        self::assertSame([$this->local, $this->gemma, $this->paid], self::getContainer()->get(ModelAvailability::class)->availableFor($paul));
    }

    public function testNewConversationOnlyOffersTheModelsAvailableToTheUser(): void
    {
        $this->client->loginUser($this->user('paul@example.com'));
        $crawler = $this->client->request('GET', '/');

        // A Bootstrap dropdown, never a native <select> (its open list is the browser's, no theme reaches it).
        self::assertCount(0, $crawler->filter('.composer select'));
        $toggle = $crawler->filter('.composer-agent.dropup > button#message_connector.dropdown-toggle[data-bs-toggle="dropdown"][aria-expanded="false"]');
        self::assertCount(1, $toggle);
        self::assertSame('qwen3:14b', $toggle->filter('.composer-agent-label')->text(), 'No default model for this account: the first one, as a select would.');
        self::assertSame('Model: qwen3:14b', $toggle->attr('aria-label'));
        self::assertSame($this->local, $toggle->attr('value'), 'The microphone prices a question at this model.');
        self::assertSame('connector', $toggle->attr('data-microphone-target'));

        $items = $crawler->filter('.composer-agent > ul.dropdown-menu[aria-label="Model"] > li > button.dropdown-item[type="button"]');
        self::assertSame([$this->local, $this->gemma], $items->extract(['data-value']));
        self::assertSame(['qwen3:14b', 'gemma4:12b'], $items->each(static fn (Crawler $item): string => trim($item->text())));
        self::assertSame(['message[connector]', 'message[connector]'], $items->extract(['data-model']), 'Each item sets the Live form\'s field.');
        self::assertSame(['live#update', 'live#update'], $items->extract(['data-action']));
        self::assertCount(1, $items->filter('.active[aria-current="true"][data-value="'.$this->local.'"]'), 'The chosen one, said and checked.');
        self::assertCount(1, $items->filter('.composer-agent-check > svg'));

        // A hand-forged value is refused by the form (ConversationControllerTest::testAHandForgedModelIsRefusedAndCreatesNothing).
    }

    public function testChoosingAnotherModelInTheComposerStartsTheConversationWithIt(): void
    {
        $this->client->loginUser($this->user('paul@example.com'));
        $component = $this->createLiveComponent('NewConversation', [], $this->client);

        // What an item does (live#update): the field changes, the composer is rendered again with its name. Nothing sent.
        $rendered = $component->set('message.connector', $this->gemma)->render()->crawler();
        self::assertSame('gemma4:12b', $rendered->filter('#message_connector .composer-agent-label')->text());
        self::assertSame('Model: gemma4:12b', $rendered->filter('#message_connector')->attr('aria-label'));
        self::assertSame($this->gemma, $rendered->filter('#message_connector')->attr('value'));
        self::assertSame([$this->gemma], $rendered->filter('.composer-agent-menu .dropdown-item[aria-current="true"]')->extract(['data-value']));
        self::assertCount(0, self::getContainer()->get(EntityManagerInterface::class)->getRepository(Conversation::class)->findAll(), 'Choosing a model sends nothing.');

        $component->submitForm(['message' => ['text' => 'Bonjour']], 'send');
        self::assertResponseRedirects();
        $conversations = self::getContainer()->get(EntityManagerInterface::class)->getRepository(Conversation::class)->findAll();
        self::assertCount(1, $conversations);
        self::assertSame($this->gemma, $conversations[0]->getConnector());
    }

    public function testASingleModelIsNamedWithoutADropdownAndStillSent(): void
    {
        $availability = self::getContainer()->get(ModelAvailability::class);
        $availability->setEnabled($this->gemma, false, 'admin@example.com');
        $this->client->loginUser($this->user('paul@example.com'));

        // No choice to make: the name as quiet text where the dropdown would be, nothing focusable.
        $crawler = $this->client->request('GET', '/');
        $name = $crawler->filter('.composer-agent > data#message_connector.composer-agent-name');
        self::assertCount(1, $name);
        self::assertSame('qwen3:14b', $name->filter('.composer-agent-label')->text());
        self::assertSame('Model: qwen3:14b', $name->filter('.visually-hidden')->text(), 'Said with what it is.');
        self::assertSame($this->local, $name->attr('value'), 'The microphone prices a question at this model.');
        self::assertSame('connector', $name->attr('data-microphone-target'));
        self::assertCount(0, $crawler->filter('.composer-agent button, .composer-agent .dropdown-menu, .composer-agent [tabindex], .composer select'));

        // Sent with that model (Live's form values hold the only choice), and still validated.
        $this->createLiveComponent('NewConversation', [], $this->client)->submitForm(['message' => ['text' => 'Bonjour']], 'send');
        self::assertResponseRedirects();
        $conversations = self::getContainer()->get(EntityManagerInterface::class)->getRepository(Conversation::class)->findAll();
        self::assertCount(1, $conversations);
        self::assertSame($this->local, $conversations[0]->getConnector());

        $component = $this->createLiveComponent('NewConversation', [], $this->client);
        $this->client->catchExceptions(true);
        $component->submitForm(['message' => ['connector' => $this->gemma, 'text' => 'Bonjour']], 'send');
        self::assertResponseStatusCodeSame(422);
        self::assertCount(1, self::getContainer()->get(EntityManagerInterface::class)->getRepository(Conversation::class)->findAll(), 'A disabled model is refused.');
    }

    public function testASingleReplacementModelIsNamedOnAConversationWhoseModelIsGone(): void
    {
        $paul = $this->user('paul@example.com');
        $availability = self::getContainer()->get(ModelAvailability::class);
        $availability->setAllowedFor($paul, [$this->local, $this->paid]);
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $conversation = new Conversation(Uuid::v7(), $paul, 'Question', $this->local);
        self::getContainer()->get(EntityManagerInterface::class)->persist($conversation);
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $availability->setEnabled($this->local, false, 'admin@example.com');
        $availability->setEnabled($this->gemma, false, 'admin@example.com');

        $this->client->loginUser($paul);
        $crawler = $this->client->request('GET', '/conversations/'.$conversation->getId());
        self::assertSame($this->paid, $crawler->filter('data#message_connector')->attr('value'));
        self::assertCount(0, $crawler->filter('.composer-agent .dropdown-menu'));

        $this->createLiveComponent('ConversationView', ['conversationId' => $conversation->getId()->toRfc4122()], $this->client)
            ->submitForm(['message' => ['text' => 'On continue ?']], 'send');
        self::assertResponseIsSuccessful();
        $reloaded = self::getContainer()->get(EntityManagerInterface::class)->find(Conversation::class, $conversation->getId());
        self::assertInstanceOf(Conversation::class, $reloaded);
        self::assertSame($this->paid, $reloaded->getConnector(), 'Switched to the only one offered.');
    }

    public function testConversationOnADisabledModelWarnsAndSwitchesToTheChosenOne(): void
    {
        $paul = $this->user('paul@example.com');
        $availability = self::getContainer()->get(ModelAvailability::class);
        $availability->setAllowedFor($paul, [$this->local, $this->gemma, $this->paid]);
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $conversation = new Conversation(Uuid::v7(), $paul, 'Question', $this->local);
        self::getContainer()->get(EntityManagerInterface::class)->persist($conversation);
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $availability->setEnabled($this->local, false, 'admin@example.com');

        $this->client->loginUser($paul);
        $crawler = $this->client->request('GET', '/conversations/'.$conversation->getId());
        self::assertSelectorExists('#conversation-model + #model-unavailable.alert-warning', 'Under the floating header, not in it.');
        self::assertSelectorTextContains('#model-unavailable', 'qwen3:14b');
        self::assertSame([$this->gemma, $this->paid], $crawler->filter('.composer-agent-menu .dropdown-item')->extract(['data-value']));
        self::assertSame('gemma4:12b', $crawler->filter('#message_connector .composer-agent-label')->text(), 'The first available one until another is chosen.');
        self::assertSame([$this->gemma], $crawler->filter('.composer-agent-menu .dropdown-item[aria-current="true"]')->extract(['data-value']));

        // Another one chosen in the dropdown (live#update), then the "send" LiveAction of ConversationView.
        $view = $this->createLiveComponent('ConversationView', ['conversationId' => $conversation->getId()->toRfc4122()], $this->client);
        $rendered = $view->set('message.connector', $this->paid)->render()->crawler();
        self::assertSame([$this->paid], $rendered->filter('.composer-agent-menu .dropdown-item[aria-current="true"]')->extract(['data-value']));
        self::assertStringContainsString('qwen/qwen4-max', $rendered->filter('#message_connector')->attr('aria-label') ?? '');
        $view->submitForm(['message' => ['text' => 'On continue ?']], 'send');
        self::assertResponseIsSuccessful();

        $reloaded = self::getContainer()->get(EntityManagerInterface::class)->find(Conversation::class, $conversation->getId());
        self::assertInstanceOf(Conversation::class, $reloaded);
        self::assertSame($this->paid, $reloaded->getConnector());
    }

    public function testUserWithoutAnyModelIsToldSo(): void
    {
        $availability = self::getContainer()->get(ModelAvailability::class);
        $availability->setEnabled($this->local, false, 'admin@example.com');
        $availability->setEnabled($this->gemma, false, 'admin@example.com');
        $this->client->loginUser($this->user('paul@example.com'));

        $this->client->request('GET', '/');
        self::assertSelectorNotExists('#message_connector');
        self::assertSelectorTextContains('.chat-new', 'No model is available');
    }
}
