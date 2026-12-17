<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Conversation;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Tests\AssertsIcons;
use App\Tests\UsesConnectors;
use App\User\UserManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

final class FrontTest extends WebTestCase
{
    use AssertsIcons;
    use InteractsWithLiveComponents;
    use UsesConnectors;

    private string $local;
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->local = self::ollama();
    }

    private function createUser(string $email, string $locale = 'en', bool $admin = false): User
    {
        $user = new User();
        $user->setEmail($email);
        $user->setLocale($locale);
        $user->setTimezone('Europe/Paris');
        $user->setAdmin($admin);
        $users = self::getContainer()->get(UserManager::class);
        $users->changePassword($user, 'un-mot-de-passe-solide');
        $users->save($user);

        return $user;
    }

    public function testAnonymousVisitorIsSentToLoginInHisBrowserLanguage(): void
    {
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/login');

        $this->client->request('GET', '/login', server: ['HTTP_ACCEPT_LANGUAGE' => 'fr-FR,fr;q=0.9']);
        self::assertSelectorTextContains('h1', 'Connexion');

        $this->client->request('GET', '/login', server: ['HTTP_ACCEPT_LANGUAGE' => 'en-US,en;q=0.9']);
        self::assertSelectorTextContains('h1', 'Sign in');
    }

    public function testLoginUsesTheProfileLanguageOverTheBrowserOne(): void
    {
        $this->createUser('marie@example.com', 'fr');

        $crawler = $this->client->request('GET', '/login', server: ['HTTP_ACCEPT_LANGUAGE' => 'en']);
        $this->client->submit($crawler->selectButton('Sign in')->form(['_username' => 'marie@example.com', '_password' => 'un-mot-de-passe-solide']));
        self::assertResponseRedirects();
        $this->client->followRedirect();

        // Browser in English, profile in French: the profile wins.
        $this->client->request('GET', '/', server: ['HTTP_ACCEPT_LANGUAGE' => 'en']);
        self::assertSelectorTextContains('nav', 'Se déconnecter');
    }

    public function testWrongPasswordShowsATranslatedError(): void
    {
        $this->createUser('marie@example.com');

        // Like a browser: the header comes with every request, redirects included.
        $this->client->setServerParameter('HTTP_ACCEPT_LANGUAGE', 'fr');
        $crawler = $this->client->request('GET', '/login');
        $this->client->submit($crawler->selectButton('Se connecter')->form(['_username' => 'marie@example.com', '_password' => 'mauvais']));
        $this->client->followRedirect();

        self::assertSelectorTextContains('.alert-danger', 'Identifiants invalides');
    }

    public function testHomeListsOnlyTheUserOwnConversations(): void
    {
        $marie = $this->createUser('marie@example.com');
        $paul = $this->createUser('paul@example.com');
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new Conversation(Uuid::v7(), $marie, 'Question de Marie', $this->local));
        $entityManager->persist(new Conversation(Uuid::v7(), $paul, 'Question de Paul', $this->local));
        $entityManager->flush();

        $this->client->loginUser($marie);
        $this->client->request('GET', '/');

        self::assertSelectorTextContains('#conversation-list', 'Question de Marie');
        self::assertSelectorTextNotContains('#conversation-list', 'Question de Paul');
        self::assertSelectorTextContains('#conversation-list', 'today at ', 'A date as one would say it.');
        self::assertSelectorNotExists('#conversation-list [aria-current="page"]', 'A new conversation: none is marked as open.');
        self::assertSelectorNotExists('.chat-panel-right', 'No right panel.');
        self::assertSelectorNotExists('#context-status, #files-button', 'No context nor files before the first message.');
    }

    public function testTheConversationPageMarksTheOpenOneAndFoldsThePanelsFromTheCookie(): void
    {
        $marie = $this->createUser('marie@example.com');
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $open = new Conversation(Uuid::v7(), $marie, 'Ouverte', $this->local);
        $entityManager->persist($open);
        $entityManager->persist(new Conversation(Uuid::v7(), $marie, 'Autre', $this->local));
        $entityManager->flush();
        $this->client->loginUser($marie);

        $crawler = $this->client->request('GET', '/conversations/'.$open->getId());
        self::assertSelectorTextSame('#conversation-list [aria-current="page"]', 'Ouverte');
        self::assertSelectorNotExists('.chat-panel.folded');
        self::assertSelectorExists('[data-controller="panels"][data-panels-cookie-value="chat_panels"]');
        // Two fold buttons, from xl: at the top of the open panel, and in the floating header,
        // shown by CSS only once the panel is folded. A sidebar, open (inset) or folded, CSS showing one of the two by
        // aria-expanded. The button keeps its name, the icons are decoration. No right panel.
        self::assertSelectorExists('#conversation > #conversation-model.chat-header', 'A direct child of the column: sticky only within its parent.');
        foreach (['#conversations .d-none.d-xl-flex button.chat-panel-toggle-panel', '#conversation-model button.chat-panel-toggle-header'] as $where) {
            $fold = $crawler->filter($where.'[data-action="panels#toggle"][data-panels-side-param="left"][aria-controls="conversations"][aria-expanded="true"]');
            self::assertCount(1, $fold, $where);
            self::assertNotEmpty($fold->attr('aria-label'));
            self::assertSame('', trim($fold->text()));
            self::assertIcon('bi:layout-sidebar-inset', $fold->filter('svg.chat-panel-open'));
            self::assertIcon('bi:layout-sidebar', $fold->filter('svg.chat-panel-closed'));
        }
        self::assertSelectorNotExists('.chat-panel-right, #details, .chat-panel-toggle[data-panels-side-param="right"]');
        // Bootstrap's display utilities are !important: on a panel body they would beat the folding rule.
        self::assertSelectorNotExists('.chat-panel-body.d-flex, .chat-panel-body.d-block, .chat-panel-body.d-grid');
        // Turbo scrolls to the anchor: switching conversations opens on the latest messages.
        self::assertSelectorExists(\sprintf('#conversation-list a[href="/conversations/%s#latest"]', $open->getId()));
        self::assertSelectorExists('#conversation #message-form + #latest', 'After the docked composer: a sticky element is always "in view", the browser would not scroll to it.');
        // The thread grows under the docked composer: follow_controller.js keeps its end in view, on the Live root.
        self::assertSelectorExists('#conversation[data-controller~="follow"][data-controller~="live"]');
        self::assertSelectorExists('#conversation[data-action~="submit->follow#sent"][data-action~="click->follow#folded"]');

        // Written by panels_controller.js; read server-side so that the page renders already folded.
        $this->client->getCookieJar()->set(new Cookie('chat_panels', 'left'));
        $this->client->request('GET', '/conversations/'.$open->getId());
        self::assertSelectorExists('.chat-panel-left.folded');
        self::assertSelectorCount(1, '#conversation-model .chat-panel-toggle-header[aria-expanded="false"]');

        // The new conversation page unfolds the conversations panel too.
        $this->client->request('GET', '/');
        self::assertSelectorExists('.chat-main button.chat-panel-toggle-header[data-panels-side-param="left"][aria-expanded="false"]');
        self::assertSelectorNotExists('.chat-panel-toggle[data-panels-side-param="right"]', 'No details panel there.');

        // Any other value folds nothing.
        $this->client->getCookieJar()->set(new Cookie('chat_panels', '<script>'));
        $this->client->request('GET', '/conversations/'.$open->getId());
        self::assertSelectorNotExists('.chat-panel.folded');
    }

    /**
     * One framed composer: text, then attach (bottom left) and send (bottom right); docked at the bottom of a
     * conversation, centred on the new conversation page.
     */
    public function testTheComposerHoldsTheAttachAndSendButtons(): void
    {
        $marie = $this->createUser('marie@example.com');
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $open = new Conversation(Uuid::v7(), $marie, 'Ouverte', $this->local);
        $entityManager->persist($open);
        $entityManager->flush();
        $this->client->loginUser($marie);

        $crawler = $this->client->request('GET', '/conversations/'.$open->getId());
        self::assertSelectorExists('#message-form.composer-dock .composer');
        $composer = $crawler->filter('#message-form .composer');
        self::assertCount(1, $composer->filter('form#message-form-0 textarea[name="message[text]"]'));
        // Live binds any named field inside the form: the attachments input must stay outside it.
        self::assertCount(0, $composer->filter('form input[type="file"]'));
        self::assertCount(1, $composer->filter('input[type="file"]#attachments-0 + label.composer-attach[for="attachments-0"]'), 'The label is the visible button of the hidden input.');
        self::assertCount(1, $composer->filter('[data-skip-morph][data-controller="attachments"][data-attachments-input-value="attachments-0"] > ul[data-attachments-target="list"]'));
        self::assertCount(1, $composer->filter('button.composer-send[type="submit"][form="message-form-0"]'));
        // Icon buttons: the icon is decoration, the name is a visually hidden text.
        self::assertIcon('bi:paperclip', $composer->filter('label.composer-attach > svg'));
        self::assertSame('Attach files to the message', $composer->filter('label.composer-attach > .visually-hidden')->text());
        self::assertIcon('bi:arrow-up', $composer->filter('button.composer-send > svg'));
        self::assertSame('Send', $composer->filter('button.composer-send > .visually-hidden')->text());
        self::assertSame('', trim($composer->filter('.composer-status[role="status"]')->text()), 'No turn running: no "thinking" badge.');

        $this->client->request('GET', '/');
        // A Bootstrap dropdown with several models (ModelAdminTest), the name alone with one, as here.
        self::assertSelectorExists('.chat-new .composer form .composer-agent > #message_connector', 'The model is shown in the composer\'s bottom bar.');
        self::assertSelectorNotExists('.composer select', 'Never a native select: its open list is drawn by the browser.');
        self::assertSelectorNotExists('.composer-dock', 'An empty page: centred, not docked.');
    }

    public function testDeleteButtonAsksTurboToConfirmInABootstrapModal(): void
    {
        $marie = $this->createUser('marie@example.com', admin: true);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new Conversation(Uuid::v7(), $marie, 'Question de Marie', $this->local));
        $entityManager->flush();

        $this->client->loginUser($marie);
        $crawler = $this->client->request('GET', '/');

        $form = $crawler->filter('form[action^="/conversations/"][action$="/delete"]');
        self::assertCount(1, $form);
        self::assertStringContainsString('Question de Marie', (string) $form->attr('data-turbo-confirm'));
        self::assertCount(1, $form->filter('input[name="_token"][data-controller="csrf-protection"]'));
        // One cross per row, each named after its conversation; the modal's button only says "Delete", under the question that names it.
        self::assertSame('Delete “Question de Marie”', $form->filter('button.btn-delete-compact')->attr('aria-label'));
        self::assertIcon('bi:x-lg', $form->filter('button.btn-delete-compact > svg'));
        // Asked by assets/turbo/confirm.js in the theme's modal, never the browser's confirm(); a red accept button.
        self::assertSame('btn-danger', $form->attr('data-confirm-button'));
        self::assertSame('Delete', $form->attr('data-confirm-label'));
        $modal = $crawler->filter('#confirm-modal.modal');
        self::assertCount(1, $modal);
        self::assertCount(1, $modal->filter('[data-confirm-message]#confirm-modal-message'));
        self::assertSame('Cancel', trim($modal->filter('[data-bs-dismiss="modal"]')->text()));
        self::assertSame('Confirm', $modal->filter('[data-confirm-accept]')->attr('data-confirm-accept'));

        // No deleting one's own account: the component's button is disabled.
        $this->client->request('GET', '/admin/users');
        self::assertSelectorExists('form[data-turbo-confirm] button[disabled]');
    }

    /**
     * A skip link first, to the page's own content (on a conversation page, the thread,
     * past the conversations column); the main menu named, its robot decoration; the languages marked in their own
     * language; the current password offered by password managers.
     */
    public function testEveryPageStartsWithASkipLinkToItsContent(): void
    {
        $marie = $this->createUser('marie@example.com');
        $this->client->loginUser($marie);

        $crawler = $this->client->request('GET', '/');
        $skip = $crawler->filter('body > a.skip-link.visually-hidden-focusable')->first();
        self::assertSame('#content', $skip->attr('href'));
        self::assertSame('Skip to content', $skip->text());
        self::assertSame($skip->getNode(0), $crawler->filter('body > *')->getNode(0), 'The first stop of the keyboard.');
        self::assertCount(1, $crawler->filter('#content'));
        self::assertCount(1, $crawler->filter('.chat-layout > .chat-main#content'), 'Past the conversations column.');
        self::assertSame('Main menu', $crawler->filter('nav.navbar')->attr('aria-label'));
        self::assertIcon('bi:robot', $crawler->filter('.navbar-brand > svg'));
        self::assertSame('Ernest', trim($crawler->filter('.navbar-brand')->text()), 'The robot is decoration: the name is the text.');

        $crawler = $this->client->request('GET', '/profile');
        self::assertCount(1, $crawler->filter('main#content'));
        self::assertSame(['en', 'fr'], $crawler->filter('select#profile_locale option')->each(static fn (Crawler $option): string => (string) $option->attr('lang')));
        // Laid out like the admin forms: labels on the left from md, small fields, the form named by the page's title.
        self::assertCount(1, $crawler->filter('.admin-form .row > label.col-md-4.col-form-label-sm[for="profile_theme"] + .col-md-8 > select#profile_theme.form-select-sm'));
        self::assertCount(1, $crawler->filter('form[aria-labelledby="profile-preferences-title"]'));
        self::assertCount(1, $crawler->filter('h1#profile-preferences-title'));

        $crawler = $this->client->request('GET', '/profile/password');
        self::assertSame('current-password', $crawler->filter('input[name="change_password[currentPassword]"]')->attr('autocomplete'));
        self::assertCount(1, $crawler->filter('.admin-form .row > label.col-md-4[for="change_password_currentPassword"] + .col-md-8 > input.form-control-sm'));
        self::assertCount(1, $crawler->filter('form[aria-labelledby="profile-password-title"]'));
        self::assertCount(1, $crawler->filter('h1#profile-password-title'));
    }

    /**
     * "My preferences" in two sections, their menu on the left like the administration's (layout/sections.html.twig),
     * one URL each; the site's menu keeps "My preferences" current on both.
     */
    public function testMyPreferencesHaveASectionsMenu(): void
    {
        $this->client->loginUser($this->createUser('marie@example.com'));
        $sections = ['/profile' => 'General', '/profile/password' => 'Password'];
        foreach (array_keys($sections) as $page) {
            $crawler = $this->client->request('GET', $page);
            self::assertResponseIsSuccessful($page);
            $links = $crawler->filter('nav#profile-nav.offcanvas-lg.offcanvas-start ul.nav.nav-pills.flex-column a.nav-link');
            self::assertSame(array_keys($sections), $links->each(static fn (Crawler $link): string => (string) $link->attr('href')));
            self::assertSame(array_values($sections), $links->each(static fn (Crawler $link): string => trim($link->text())));
            self::assertIcon('bi:sliders', $links->eq(0)->filter('svg'));
            self::assertIcon('bi:key', $links->eq(1)->filter('svg'));
            self::assertSame($page, $crawler->filter('#profile-nav a[aria-current="page"]')->attr('href'));
            self::assertSame('My preferences · '.$sections[$page], trim($crawler->filter('button.sections-nav-toggle[data-bs-target="#profile-nav"]')->text()));
            self::assertSame('/profile', $crawler->filter('#nav a.nav-link.active[aria-current]')->attr('href'), 'The site\'s menu: My preferences.');
        }
    }

    public function testMessageFieldSendsOnCtrlEnter(): void
    {
        $this->client->loginUser($this->createUser('marie@example.com'));
        $this->client->request('GET', '/');

        self::assertSelectorExists('textarea[data-controller="submit-shortcut"][data-action="keydown->submit-shortcut#submit"]');
    }

    public function testOnlyAdminsManageUsers(): void
    {
        $this->client->loginUser($this->createUser('paul@example.com'));
        $this->client->request('GET', '/admin/users');
        self::assertResponseStatusCodeSame(403);

        $this->client->loginUser($this->createUser('admin@example.com', admin: true));
        $this->client->request('GET', '/admin/users/new');
        self::assertSelectorExists('input[name="user_admin[plainPassword]"]:not([required])', 'Optional: left blank, the account chooses its own through a reset link.');
        $this->createLiveComponent('UserForm', [], $this->client)->submitForm(['user_admin' => [
            'email' => 'Nouveau@Example.com',
            'locale' => 'fr',
            'timezone' => 'America/Toronto',
            'plainPassword' => 'un-autre-mot-de-passe',
        ]], 'save');

        $created = self::getContainer()->get(UserRepository::class)->findOneByEmail('nouveau@example.com');
        self::assertNotNull($created, 'The email is normalised to lower case.');
        self::assertResponseRedirects('/admin/users/'.$created->getId().'/edit', null, 'A new account lands on its page, where its reset link is created.');
        self::assertSame('fr', $created->getLocale());
        self::assertNotSame('un-autre-mot-de-passe', $created->getPassword(), 'The password is hashed.');
    }

    public function testAdminFormRejectsShortPasswordWith422(): void
    {
        $this->client->loginUser($this->createUser('admin@example.com', admin: true));
        $form = $this->createLiveComponent('UserForm', [], $this->client);
        // After createLiveComponent(), which turns exception catching off: the 422 is the response under test.
        $this->client->catchExceptions(true);
        $form->submitForm(['user_admin' => ['email' => 'x@example.com', 'plainPassword' => 'court']], 'save');

        // 422: Live re-renders the form with its errors.
        self::assertResponseStatusCodeSame(422);
        self::assertNull(self::getContainer()->get(UserRepository::class)->findOneByEmail('x@example.com'));
    }

    /**
     * Everything through Bootstrap: the browser never draws its validation bubbles; the
     * server refuses an empty field and the form shows it in Bootstrap's is-invalid / invalid-feedback.
     */
    public function testTheBrowserNeverValidatesAndAnEmptyFieldComesBackInBootstrap(): void
    {
        $crawler = $this->client->request('GET', '/login');
        self::assertCount(1, $crawler->filter('form:has(#username)[novalidate]'));
        // An empty login is refused by the authenticator, in the page's alert.
        $this->client->submit($crawler->filter('form:has(#username)')->form(['_username' => '', '_password' => '']));
        $crawler = $this->client->followRedirect();
        self::assertSelectorExists('.alert.alert-danger#login-error');
        // Both fields point at the error (it does not say which one is wrong); the identifier
        // is the account's username for a password manager.
        foreach (['username', 'password'] as $field) {
            self::assertCount(1, $crawler->filter('#'.$field.'[aria-invalid="true"][aria-describedby="login-error"]'), $field);
        }
        self::assertSame('username', $crawler->filter('#username')->attr('autocomplete'));
        self::assertSame('current-password', $crawler->filter('#password')->attr('autocomplete'));

        $this->client->loginUser($this->createUser('admin@example.com', admin: true));
        foreach (['/admin/users/new', '/profile/password', '/'] as $page) {
            $crawler = $this->client->request('GET', $page);
            $forms = $crawler->filter('form:has([required], [min], [max], [pattern])');
            self::assertGreaterThan(0, $forms->count(), $page);
            // reduce(), not filter(): filter() also searches descendants, and form_widget() repeats the root's attr
            // on its <div>.
            self::assertCount($forms->count(), $forms->reduce(static fn (Crawler $form): bool => null !== $form->attr('novalidate')), $page.': every form with a constraint the browser would check.');
        }

        $form = $this->createLiveComponent('UserForm', [], $this->client);
        $this->client->catchExceptions(true);
        $form->submitForm(['user_admin' => ['email' => '', 'plainPassword' => '']], 'save');
        self::assertResponseStatusCodeSame(422);
        $html = new Crawler((string) $this->client->getResponse()->getContent());
        self::assertCount(1, $html->filter('input[name="user_admin[email]"].is-invalid'), 'The empty email, flagged by the server.');
        self::assertCount(0, $html->filter('input[name="user_admin[plainPassword]"].is-invalid'), 'A blank password is allowed (reset link).');
        self::assertGreaterThanOrEqual(1, $html->filter('.invalid-feedback')->count());
    }

    /**
     * With assets/live/focus.js, a refused save takes the focus to the first field in error, in each Live
     * form that opts in with data-focus-invalid on its root.
     */
    public function testARefusedFormSendsTheFocusToItsFirstFieldInError(): void
    {
        $this->client->loginUser($this->createUser('admin@example.com', admin: true));
        $pages = ['/profile' => ['ProfileForm'], '/profile/password' => ['PasswordForm'], '/admin/users/new' => ['UserForm'], '/admin/quotas' => ['SharingForm']];
        foreach ($pages as $page => $components) {
            $crawler = $this->client->request('GET', $page);
            self::assertSame($components, $crawler->filter('[data-focus-invalid]')->each(static fn (Crawler $root): string => (string) $root->attr('data-live-name-value')), $page);
        }

        $form = $this->createLiveComponent('UserForm', [], $this->client);
        $this->client->catchExceptions(true);
        $form->submitForm(['user_admin' => ['email' => '', 'plainPassword' => '']], 'save');
        self::assertResponseStatusCodeSame(422);
        $root = new Crawler((string) $this->client->getResponse()->getContent())->filter('[data-live-name-value="UserForm"]');
        self::assertSame('', $root->attr('data-focus-invalid'), 'The refused render keeps the opt-in.');
        self::assertSame('user_admin[email]', $root->filter('[aria-invalid="true"]')->first()->attr('name'), 'The first field in error, where the focus goes.');
    }

    public function testProfileChangesLanguageAndTimezone(): void
    {
        $this->client->loginUser($this->createUser('marie@example.com'));
        $this->createLiveComponent('ProfileForm', [], $this->client)
            ->submitForm(['profile' => ['locale' => 'fr', 'timezone' => 'Asia/Tokyo']], 'save');
        self::assertResponseRedirects('/profile');

        $this->client->followRedirect();
        self::assertSelectorTextContains('h1', 'Général');
        self::assertSelectorTextContains('.alert-success', 'Préférences enregistrées.');
        // The browser follows the redirect with a plain page load, not a Turbo visit: a new theme would make Turbo
        // reload the page whole after the visit had used up the flash.
        self::assertSelectorExists('[data-controller~="live"][data-turbo="false"] form[aria-labelledby="profile-preferences-title"]');
        self::assertSame('Asia/Tokyo', self::getContainer()->get(UserRepository::class)->findOneByEmail('marie@example.com')?->getTimezone());
    }

    public function testEachAccountChoosesItsThemeInItsPreferencesAndTheDefaultFollowsTheSystem(): void
    {
        $crawler = $this->client->request('GET', '/login');
        self::assertSame(['(prefers-color-scheme: light)' => 'flatly', '(prefers-color-scheme: dark)' => 'darkly'], $this->themeLinks($crawler), 'A visitor: the default, Flatly or Darkly after the system.');
        self::assertNull($crawler->filter('html')->attr('data-bs-theme'), 'Its mode is set in the browser, after the system…');
        self::assertNull($crawler->filter('nav.navbar')->attr('data-bs-theme'));
        self::assertNotNull($crawler->filter('nav.navbar')->attr('data-theme-follows-system'), '…the navbar\'s too.');
        self::assertSame('light dark', $crawler->filter('meta[name="color-scheme"]')->attr('content'), 'Both schemes, known before the stylesheets.');
        $script = $crawler->filter('head script[nonce]:not([type])');
        self::assertCount(1, $script, 'One classic script (beside the import map), allowed by the response\'s nonce.');
        self::assertStringContainsString("matchMedia('(prefers-color-scheme: dark)')", $script->text());
        self::assertStringContainsString("addEventListener('change'", $script->text(), 'It follows the system when it switches.');

        $this->client->loginUser($this->createUser('marie@example.com'));
        $crawler = $this->client->request('GET', '/profile');
        self::assertCount(27, $crawler->filter('select#profile_theme option'), 'The default, then the 26 themes.');
        self::assertSame('', $crawler->filter('select#profile_theme option')->first()->attr('value'), 'The default first, an empty choice…');
        self::assertCount(0, $crawler->filter('select#profile_theme option[selected]'), '…shown while the account has no theme.');
        self::assertSame(['(prefers-color-scheme: light)' => 'flatly', '(prefers-color-scheme: dark)' => 'darkly'], $this->themeLinks($crawler));

        $crawler = $this->chooseTheme('minty');
        self::assertSame(['all' => 'minty'], $this->themeLinks($crawler), 'A chosen theme replaces the default.');
        self::assertSame('minty', $crawler->filter('select#profile_theme option[selected]')->attr('value'));
        self::assertSame('light', $crawler->filter('html')->attr('data-bs-theme'));
        self::assertSame('light', $crawler->filter('meta[name="color-scheme"]')->attr('content'));
        self::assertCount(0, $crawler->filter('head script:not([type])'), 'A chosen theme needs no script.');

        // A dark theme is shown in the color mode it was built for, its navbar too.
        $page = $this->chooseTheme('darkly');
        self::assertSame('dark', $page->filter('html')->attr('data-bs-theme'));
        self::assertSame('dark', $page->filter('nav.navbar')->attr('data-bs-theme'), 'A navbar declares its own mode: its links would stay dark.');
        self::assertSame('dark', $page->filter('meta[name="color-scheme"]')->attr('content'), 'The canvas is dark before the stylesheet arrives.');

        // Back to the default.
        $this->chooseTheme('');
        self::assertNull(self::getContainer()->get(UserRepository::class)->findOneByEmail('marie@example.com')?->getTheme());

        // Another account keeps its own.
        $this->chooseTheme('slate');
        $this->client->loginUser($this->createUser('paul@example.com'));
        self::assertSame(['(prefers-color-scheme: light)' => 'flatly', '(prefers-color-scheme: dark)' => 'darkly'], $this->themeLinks($this->client->request('GET', '/profile')));
    }

    public function testAThemeOutsideTheListIsRefused(): void
    {
        $this->client->loginUser($this->createUser('marie@example.com'));
        $form = $this->createLiveComponent('ProfileForm', [], $this->client);
        $this->client->catchExceptions(true);
        $form->submitForm(['profile' => ['locale' => 'en', 'timezone' => 'Europe/Paris', 'theme' => 'inconnu']], 'save');

        self::assertResponseStatusCodeSame(422);
        self::assertNull(self::getContainer()->get(UserRepository::class)->findOneByEmail('marie@example.com')?->getTheme());
    }

    /**
     * A re-render (typing, before "Save") writes the typed values into the signed-in User, unvalidated: nothing in the
     * render may flush them (a tripwire rather than a DTO).
     */
    public function testARenderBeforeSaveStoresNothing(): void
    {
        $this->client->loginUser($this->createUser('marie@example.com'));
        $this->createLiveComponent('ProfileForm', [], $this->client)
            ->submitForm(['profile' => ['locale' => 'fr', 'timezone' => 'Asia/Tokyo', 'theme' => 'minty']]);
        self::assertResponseIsSuccessful();

        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $user = self::getContainer()->get(UserRepository::class)->findOneByEmail('marie@example.com');
        self::assertInstanceOf(User::class, $user);
        self::assertSame(['Europe/Paris', null], [$user->getTimezone(), $user->getTheme()], 'Stored by "Save" only.');
    }

    /**
     * Saves the signed-in account's preferences with a theme ('' for the default), as the profile page does, and
     * returns the page it then loads.
     */
    private function chooseTheme(string $theme): Crawler
    {
        $this->createLiveComponent('ProfileForm', [], $this->client)
            ->submitForm(['profile' => ['locale' => 'en', 'timezone' => 'Europe/Paris', 'theme' => $theme]], 'save');
        self::assertResponseRedirects('/profile');

        return $this->client->followRedirect();
    }

    /**
     * The theme stylesheets of a page: media query => theme.
     *
     * @return array<string, string>
     */
    private function themeLinks(Crawler $page): array
    {
        $links = [];
        $page->filter('head link[rel="stylesheet"][data-turbo-track="reload"]')->each(static function (Crawler $link) use (&$links): void {
            self::assertSame(1, preg_match('~/bootswatch/dist/([a-z]+)/~', (string) $link->attr('href'), $match));
            $links[(string) $link->attr('media')] = $match[1];
        });

        return $links;
    }

    /**
     * Mobile first: one menu, a drawer below xl (phones and tablets) and a horizontal bar above, with My files,
     * My preferences, Administration (administrators only) and Log out; nothing to choose in it. Conversations stays in
     * the bar at every width, outside the drawer.
     */
    public function testTheMenuOffersTheSameEntriesEverywhereAndAdministrationToAdminsOnly(): void
    {
        $this->client->request('GET', '/login');
        self::assertSelectorNotExists('nav.navbar .navbar-toggler', 'A visitor: no menu.');
        self::assertSelectorNotExists('#conversations');

        $this->client->loginUser($this->createUser('paul@example.com'));
        $crawler = $this->client->request('GET', '/profile');
        self::assertSelectorExists('nav.navbar.navbar-expand-xl .navbar-toggler[data-bs-toggle="offcanvas"][data-bs-target="#nav"]');
        self::assertSelectorExists('#nav.offcanvas');
        self::assertSame(['My files', 'My preferences', 'Log out'], $this->menu($crawler));
        // Icon and text, in the drawer and in the bar alike (the same links): the icon is decoration.
        foreach (['bi:folder2-open', 'bi:sliders', 'bi:box-arrow-right'] as $i => $icon) {
            self::assertIcon($icon, $this->menuEntries($crawler)->eq($i)->filter('svg'));
        }
        self::assertSelectorTextContains('#nav-title', 'paul@example.com', 'Who is signed in, at the top of the drawer.');
        self::assertSelectorExists('#nav a[href="/profile"][aria-current="page"]');
        self::assertSelectorNotExists('nav.navbar .dropdown-menu .dropdown-item[lang], nav.navbar select', 'Language and theme are preferences, not in the menu.');
        // Away from the conversation pages, the list is a drawer of its own, opened from the bar, not from the menu's drawer.
        $conversations = $crawler->filter('nav.navbar .container > .navbar-nav:not(.d-xl-none) > button.nav-link[data-bs-toggle="offcanvas"][data-bs-target="#conversations"]');
        self::assertSame('Conversations', trim($conversations->text()));
        self::assertIcon('bi:chat-left-text', $conversations->filter('svg'));
        self::assertSelectorNotExists('#nav [data-bs-target="#conversations"]');
        self::assertSelectorExists('aside#conversations.offcanvas.offcanvas-start #conversation-list');

        $this->client->loginUser($this->createUser('admin@example.com', admin: true));
        $crawler = $this->client->request('GET', '/admin/connectors');
        self::assertSame(['My files', 'My preferences', 'Administration', 'Log out'], $this->menu($crawler));
        // "Administration" is a link to the administration, whose sections are its own menu.
        self::assertSelectorNotExists('#nav .dropdown-menu');
        self::assertSelectorExists('#nav a[href="/admin"][aria-current="true"].active');
        self::assertIcon('bi:shield-lock', $this->menuEntries($crawler)->eq(2)->filter('svg'));
    }

    /**
     * The administration: one layout, the sections' menu on the left; below lg a drawer opened by a button that names
     * the current section.
     */
    public function testTheAdministrationHasASectionMenu(): void
    {
        $this->client->request('GET', '/admin');
        self::assertResponseRedirects('/login');

        $this->client->loginUser($this->createUser('admin@example.com', admin: true));
        $this->client->request('GET', '/admin');
        self::assertResponseRedirects('/admin/users', 302, 'The first section.');

        $sections = ['/admin/users' => 'Users', '/admin/connectors' => 'Connectors', '/admin/voice' => 'Voice', '/admin/openrouter' => 'OpenRouter', '/admin/quotas' => 'Token quotas', '/admin/system-prompt' => 'System prompt', '/admin/library' => 'Library', '/admin/evals' => 'Evals', '/admin/failures' => 'Failures'];
        $icons = ['bi:people', 'bi:cpu', 'bi:mic-fill', 'bi:cloud', 'bi:pie-chart', 'bi:chat-left-text', 'bi:book', 'bi:clipboard-check', 'bi:exclamation-triangle'];
        foreach (array_keys($sections) as $page) {
            $crawler = $this->client->request('GET', $page);
            self::assertResponseIsSuccessful($page);
            $links = $crawler->filter('nav#admin-nav.offcanvas-lg.offcanvas-start ul.nav.nav-pills.flex-column a.nav-link');
            self::assertSame(array_keys($sections), $links->each(static fn (Crawler $link): string => (string) $link->attr('href')));
            self::assertSame(array_values($sections), $links->each(static fn (Crawler $link): string => trim($link->text())));
            foreach ($icons as $i => $icon) {
                self::assertIcon($icon, $links->eq($i)->filter('svg'));
            }
            $current = $crawler->filter('#admin-nav a[aria-current="page"]');
            self::assertCount(1, $current, $page);
            self::assertSame($page, $current->attr('href'));
            self::assertStringContainsString('active', (string) $current->attr('class'), 'Bootstrap\'s active pill, and bold: not the color alone.');
            self::assertStringContainsString('fw-semibold', (string) $current->attr('class'));
            self::assertSame('Administration · '.$sections[$page], trim($crawler->filter('button.sections-nav-toggle.d-lg-none[data-bs-toggle="offcanvas"][data-bs-target="#admin-nav"]')->text()), 'Below lg, the drawer\'s button names the section.');
        }

        // A sub-page keeps its section current, its link leading back to it.
        $crawler = $this->client->request('GET', '/admin/users/new');
        self::assertSelectorNotExists('#admin-nav a[aria-current="page"]');
        self::assertSame('/admin/users', $crawler->filter('#admin-nav a[aria-current="true"]')->attr('href'));

        // Its forms (form/admin_layout.html.twig, option 2): the label in a column on the left from md, small fields,
        // the buttons under the fields' column, not wider than .admin-form.
        self::assertCount(1, $crawler->filter('.admin-form .row > label.col-md-4.col-form-label.col-form-label-sm[for="user_admin_email"] + .col-md-8 > input#user_admin_email.form-control.form-control-sm'));
        self::assertCount(1, $crawler->filter('.row > .col-md-8 > select#user_admin_locale.form-select.form-select-sm'));
        self::assertCount(1, $crawler->filter('.admin-form .row > .col-md-8.offset-md-4 button.btn-primary'));
        $this->client->request('GET', '/admin/quotas');
        self::assertSelectorExists('.admin-form label.col-md-4[for="sharing_monthlyDollars"] + .col-md-8 .input-group.input-group-sm > input.form-control-sm');
    }

    /**
     * The menu's top entries, in order.
     *
     * @return list<string>
     */
    private function menu(Crawler $page): array
    {
        return $this->menuEntries($page)->each(static fn (Crawler $entry): string => trim($entry->text()));
    }

    private function menuEntries(Crawler $page): Crawler
    {
        return $page->filter('#nav .navbar-nav > .nav-item > .nav-link, #nav .navbar-nav > .nav-item > form > .nav-link');
    }

    /**
     * Below xl, the conversation page's side panel is a drawer (offcanvas-xl) opened from the site bar; from xl, a column of
     * the page.
     */
    public function testTheConversationPanelIsADrawerBelowXl(): void
    {
        $marie = $this->createUser('marie@example.com');
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $conversation = new Conversation(Uuid::v7(), $marie, 'Ouverte', $this->local);
        $entityManager->persist($conversation);
        $entityManager->flush();
        $this->client->loginUser($marie);

        $crawler = $this->client->request('GET', '/conversations/'.$conversation->getId());
        self::assertSelectorCount(1, '#conversations', 'The left column is the drawer: the layout drops the one of other pages.');
        self::assertSelectorExists('aside#conversations.chat-panel-left.offcanvas-xl.offcanvas-start #conversation-list');
        self::assertSelectorExists('nav.navbar .container > .navbar-nav.d-xl-none > button[data-bs-target="#conversations"]', 'From xl the list is on the page: no button.');
        // The model from md, tablets included (on a phone the composer shows it).
        self::assertSelectorExists('#conversation-model small.chat-header-model.d-none.d-md-inline');
        // Below md, a chip named by the model, its tooltip shown on a tap too (data-tooltip-tap), just before the conversations.
        $chip = $crawler->filter('#conversation-model button.chat-header-chip.d-md-none[data-tooltip-tap]');
        self::assertSame('tooltip', $chip->attr('data-bs-toggle'));
        self::assertNotEmpty($chip->attr('data-bs-title'));
        self::assertSame('Model: '.$chip->attr('data-bs-title'), $chip->attr('aria-label'));
        self::assertIcon('bi:cpu', $chip->filter('svg'));
        self::assertSelectorExists('#conversation-model button.chat-header-chip + button.chat-header-menu');
        // Delete: a bin right after the rename pencil, an icon alone named by its tooltip and aria-label.
        $delete = $crawler->filter('#conversation-title #conversation-rename + form[action$="/delete"] button.btn-delete-compact');
        self::assertCount(1, $delete);
        self::assertSame('Delete', $delete->attr('aria-label'));
        self::assertSame('Delete', $delete->attr('data-bs-title'));
        self::assertIcon('bi:trash', $delete->filter('svg'));
        self::assertSame('', trim($delete->text()));
        // The conversations, then the site's menu, in the header once the site bar has scrolled away (CSS,
        // html.site-nav-away): the menu at every width, the conversations below xl (from xl they are a column).
        $buttons = $crawler->filter('#conversation-model button.chat-header-menu');
        self::assertCount(2, $buttons);
        self::assertSame('#conversations', $buttons->eq(0)->attr('data-bs-target'));
        self::assertStringContainsString('d-xl-none', (string) $buttons->eq(0)->attr('class'));
        self::assertStringNotContainsString('d-xl-none', (string) $buttons->eq(1)->attr('class'), 'On a desktop too.');
        self::assertSame('offcanvas', $buttons->eq(0)->attr('data-bs-toggle'));
        self::assertSame('Conversations', $buttons->eq(0)->attr('aria-label'));
        self::assertIcon('bi:chat-left-text', $buttons->eq(0)->filter('svg'));
        $menu = $buttons->eq(1);
        self::assertSame('#nav', $menu->attr('data-bs-target'));
        self::assertSame('offcanvas', $menu->attr('data-bs-toggle'));
        self::assertNotEmpty($menu->attr('aria-label'));
        self::assertIcon('bi:list', $menu->filter('svg'));
        // Then "Files" closes the row, at every width.
        self::assertSelectorExists('#conversation-model button.chat-header-menu + #files-button button.chat-files-button[data-bs-target="#file-manager-modal"]');
    }

    public function testAVisitorChoosesTheLanguageUnderTheLoginForm(): void
    {
        $crawler = $this->client->request('GET', '/login');
        self::assertSame(['/locale/en', '/locale/fr'], $crawler->filter('main form[action^="/locale/"]')->each(static fn (Crawler $form): string => (string) $form->attr('action')));
        self::assertSelectorExists('main form[action="/locale/en"] button[aria-current="true"]');
    }

    public function testPasswordChangeNeedsTheCurrentOneAndNeverEchoesIt(): void
    {
        $this->client->loginUser($this->createUser('marie@example.com'));
        $form = $this->createLiveComponent('PasswordForm', [], $this->client);
        $this->client->catchExceptions(true);

        $form->submitForm(['change_password' => ['currentPassword' => 'pas-le-bon', 'newPassword' => ['first' => 'nouveau-mot-de-passe', 'second' => 'nouveau-mot-de-passe']]], 'change');
        self::assertResponseStatusCodeSame(422);
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('pas-le-bon', $html, 'Neither in the fields nor in the Live props.');
        self::assertStringNotContainsString('nouveau-mot-de-passe', $html);

        $form->submitForm(['change_password' => ['currentPassword' => 'un-mot-de-passe-solide', 'newPassword' => ['first' => 'nouveau-mot-de-passe', 'second' => 'nouveau-mot-de-passe']]], 'change');
        self::assertResponseRedirects('/profile/password');
        $user = self::getContainer()->get(UserRepository::class)->findOneByEmail('marie@example.com');
        self::assertNotNull($user);
        self::assertTrue(self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($user, 'nouveau-mot-de-passe'));
    }

    public function testLocaleSwitchWithoutCsrfTokenChangesNothing(): void
    {
        $this->client->setServerParameter('HTTP_ACCEPT_LANGUAGE', 'en');
        $this->client->request('POST', '/locale/fr');

        // Invalid token: refused (403), language unchanged.
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/login');
        self::assertSelectorTextContains('h1', 'Sign in');
    }

    /**
     * Regression: a stateless CSRF field written by hand, without data-controller="csrf-protection",
     * made login fail ("Jeton CSRF invalide") as soon as the session had seen a double submit.
     */
    public function testEveryCsrfFieldCarriesTheProtectionController(): void
    {
        $this->client->request('GET', '/login');
        self::assertSelectorNotExists('input[type="hidden"][name$="token"]:not([data-controller="csrf-protection"])');

        $this->client->loginUser($this->createUser('marie@example.com'));
        $this->client->request('GET', '/');
        self::assertSelectorExists('input[name="_csrf_token"][data-controller="csrf-protection"]', 'Logout');
        self::assertSelectorNotExists('input[type="hidden"][name$="token"]:not([data-controller="csrf-protection"])');
    }
}
