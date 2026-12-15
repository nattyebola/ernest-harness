<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use App\Repository\ConnectorRepository;
use App\Repository\SystemPromptSettingRepository;
use App\Tests\UsesConnectors;
use App\User\UserManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * The pages that override the system prompt: "System prompt" (global, with the default) and a
 * connector's own, listed in the same section (without the default). Languages in tabs.
 */
final class SystemPromptAdminTest extends WebTestCase
{
    use InteractsWithLiveComponents;
    use UsesConnectors;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    public function testThePagesAreForAdminsOnly(): void
    {
        $connector = self::ollama();
        $this->client->loginUser($this->user('lea@example.test', admin: false));

        $this->client->request('GET', '/admin/system-prompt');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/admin/system-prompt/'.$connector);
        self::assertResponseStatusCodeSame(403);
    }

    public function testTheGlobalPageShowsTheDefaultAndHidesTheTextsUntilTicked(): void
    {
        $this->client->loginUser($this->user('admin@example.test', admin: true));

        $crawler = $this->client->request('GET', '/admin/system-prompt');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'System prompt');
        $defaults = $crawler->filter('figure[lang]');
        self::assertSame(['en', 'fr'], $defaults->each(static fn ($figure): ?string => $figure->attr('lang')));
        self::assertStringContainsString('Tu es Ernest, un assistant fichiers/code.', $defaults->eq(1)->text(), 'The default, in each language.');
        // The languages are Bootstrap tabs in one frame, the page's language selected.
        $tabs = $crawler->filter('[role="tablist"][aria-labelledby="default-prompt-title"] > button.nav-link[role="tab"][type="button"][data-bs-toggle="tab"]');
        self::assertSame(['English', 'Français'], $tabs->each(static fn ($tab): string => $tab->text()));
        self::assertSame(['true', 'false'], $tabs->extract(['aria-selected']));
        self::assertSame(['default-prompt-en', 'default-prompt-fr'], $defaults->extract(['id']));
        self::assertSame(['tab-pane mb-0 active show', 'tab-pane mb-0'], $defaults->extract(['class']), 'Only the selected one shows.');
        self::assertSame(['default-prompt-tab-en', 'default-prompt-tab-fr'], $defaults->extract(['aria-labelledby']));
        $texts = $crawler->filter('#system-prompt-texts [role="tablist"] > button[role="tab"]');
        self::assertSame(['#system-prompt-pane-en', '#system-prompt-pane-fr'], $texts->extract(['data-bs-target']));
        self::assertCount(1, $crawler->filter('#system-prompt-pane-fr[role="tabpanel"][aria-labelledby="system-prompt-tab-fr"] label.visually-hidden[for="system_prompt_texts_fr"] + textarea#system_prompt_texts_fr'), 'Each text in its tab, still labelled.');
        self::assertSame('system-prompt-texts', $crawler->filter('#system_prompt_overridden')->attr('aria-controls'));
        self::assertNotNull($crawler->filter('#system-prompt-texts')->attr('hidden'), 'Unticked: the texts are hidden.');
        self::assertSame('/admin/system-prompt', $crawler->filter('#admin-nav a[aria-current="page"]')->attr('href'), 'In the admin menu.');
    }

    public function testAnAdminOverridesTheGlobalPromptInOneLanguage(): void
    {
        $this->client->loginUser($this->user('admin@example.test', admin: true));

        $this->createLiveComponent('SystemPromptForm', [], $this->client)
            ->submitForm(['system_prompt' => ['overridden' => '1', 'texts' => ['en' => '', 'fr' => 'Réponds en trois phrases au plus.']]], 'save');

        self::assertResponseRedirects('/admin/system-prompt');
        $setting = self::getContainer()->get(SystemPromptSettingRepository::class)->current();
        self::assertNotNull($setting);
        self::assertTrue($setting->getSystemPrompt()->isOverridden());
        self::assertSame('Réponds en trois phrases au plus.', $setting->getSystemPrompt()->textFor('fr'));
        self::assertNull($setting->getSystemPrompt()->textFor('en'), 'English keeps the default.');
        self::assertSame('admin@example.test', $setting->getUpdatedBy());
    }

    public function testAnAdminAddsInstructionsWithoutOverridingThePrompt(): void
    {
        $this->client->loginUser($this->user('admin@example.test', admin: true));

        $this->createLiveComponent('SystemPromptForm', [], $this->client)
            ->submitForm(['system_prompt' => ['additions' => ['en' => '', 'fr' => 'Vérifie le niveau.'], 'texts' => ['en' => '', 'fr' => '']]], 'save');

        self::assertResponseRedirects('/admin/system-prompt');
        $setting = self::getContainer()->get(SystemPromptSettingRepository::class)->current();
        self::assertNotNull($setting);
        self::assertFalse($setting->getSystemPrompt()->isOverridden());
        self::assertSame('Vérifie le niveau.', $setting->additionFor('fr'));
        self::assertNull($setting->additionFor('en'));

        $page = $this->client->request('GET', '/admin/system-prompt');
        self::assertSame('Vérifie le niveau.', $page->filter('#system-prompt-additions-pane-fr[role="tabpanel"] textarea[aria-describedby="system-prompt-additions-help"]')->text());
        self::assertCount(0, $this->client->request('GET', '/admin/system-prompt/'.self::ollama())->filter('#system-prompt-additions-title'), 'For every connector: not on a connector\'s page.');
    }

    public function testTickedWithoutAnyTextIsRefused(): void
    {
        $this->client->loginUser($this->user('admin@example.test', admin: true));

        $form = $this->createLiveComponent('SystemPromptForm', [], $this->client);
        // After createLiveComponent(), which turns exception catching off: the 422 is the response under test.
        $this->client->catchExceptions(true);
        $form->submitForm(['system_prompt' => ['overridden' => '1', 'texts' => ['en' => ' ', 'fr' => '']]], 'save');

        self::assertResponseStatusCodeSame(422);
        self::assertAnySelectorTextContains('.invalid-feedback', 'Write a text in one language at least');
        self::assertSelectorNotExists('#system-prompt-texts[hidden]', 'Ticked: the texts show.');
        self::assertSelectorCount(2, 'textarea[aria-invalid="true"][aria-describedby~="system-prompt-error"]', 'Each text marked and described by the error: the focus goes to the first.');
        self::assertNull(self::getContainer()->get(SystemPromptSettingRepository::class)->current(), 'Nothing saved.');
    }

    public function testAConnectorHasItsOwnPromptListedInTheSystemPromptSection(): void
    {
        $connector = self::ollama();
        $this->client->loginUser($this->user('admin@example.test', admin: true));

        $section = $this->client->request('GET', '/admin/system-prompt');
        $link = $section->filter('#connector-prompt-'.$connector.' a[href="/admin/system-prompt/'.$connector.'"]');
        self::assertCount(1, $link, 'Every chat connector is listed under the global prompt.');
        self::assertStringContainsString('Prompt above', $section->filter('#connector-prompt-'.$connector)->text());
        $page = $this->client->click($link->link());
        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter('figure[lang]'), 'No reminder of the default on a connector\'s page.');
        self::assertStringContainsString('English: the default prompt.', $page->filter('#system-prompt-help')->text());
        self::assertSame('/admin/system-prompt', $page->filter('#admin-nav a[aria-current="true"]')->attr('href'), 'A sub-page of the section: its link leads back to it.');
        self::assertSame(['English', 'Français'], $page->filter('#system-prompt-texts [role="tab"]')->each(static fn ($tab): string => $tab->text()), 'Its override in tabs too.');

        $this->createLiveComponent('SystemPromptForm', ['connector' => $connector], $this->client)
            ->submitForm(['system_prompt' => ['overridden' => '1', 'texts' => ['en' => 'Answer in three sentences at most.', 'fr' => '']]], 'save');

        self::assertResponseRedirects('/admin/system-prompt/'.$connector);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertSame('Answer in three sentences at most.', self::getContainer()->get(ConnectorRepository::class)->findByKey($connector)?->getSystemPrompt()->textFor('en'));
        self::assertStringContainsString('Own prompt', $this->client->request('GET', '/admin/system-prompt')->filter('#connector-prompt-'.$connector)->text());
        $card = $this->client->request('GET', '/admin/connectors?connector='.$connector)->filter('#connector-'.$connector);
        self::assertCount(1, $card->filter('a[href="/admin/system-prompt/'.$connector.'"]'), 'Its card says it has its own, and leads to it.');
    }

    public function testAnUnknownConnectorHasNoPromptPage(): void
    {
        $this->client->loginUser($this->user('admin@example.test', admin: true));

        $this->client->request('GET', '/admin/system-prompt/999999');

        self::assertResponseStatusCodeSame(404);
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
