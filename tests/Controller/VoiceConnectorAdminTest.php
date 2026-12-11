<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Connector;
use App\Entity\User;
use App\Model\ConnectorType;
use App\Model\ModelCatalog;
use App\Model\VoiceConnectors;
use App\Repository\ConnectorRepository;
use App\Tests\MockOllama;
use App\Tests\UsesConnectors;
use App\User\UserManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * The voice connectors on the page "Models": always there with their default model,
 * turned off but never deleted, their model, provider and default voice chosen among OpenRouter's; never a chat model.
 */
final class VoiceConnectorAdminTest extends WebTestCase
{
    use InteractsWithLiveComponents;
    use UsesConnectors;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        MockOllama::reset();
    }

    private function login(bool $admin = true): void
    {
        $user = new User();
        $user->setEmail($admin ? 'admin@example.com' : 'paul@example.com');
        $user->setAdmin($admin);
        $users = self::getContainer()->get(UserManager::class);
        $users->changePassword($user, 'un-mot-de-passe-solide');
        $users->save($user);
        $this->client->loginUser($user);
    }

    private function voice(ConnectorType $type): Connector
    {
        $connector = self::getContainer()->get(ConnectorRepository::class)->voice($type);
        self::assertInstanceOf(Connector::class, $connector);
        self::getContainer()->get(EntityManagerInterface::class)->refresh($connector);

        return $connector;
    }

    public function testTheVoiceSectionShowsBothVoiceConnectorsWithTheirDefaultModelAndNoDeleteButton(): void
    {
        $this->login();

        self::assertCount(0, $this->client->request('GET', '/admin/connectors')->filter('[id^="voice-connector-"]'), 'A section of their own.');
        $crawler = $this->client->request('GET', '/admin/voice');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h1', 'Voice');
        $speech = $crawler->filter('#voice-connector-speech');
        self::assertStringContainsString('Speech', $speech->text());
        self::assertStringContainsString('mistralai/voxtral-mini-tts-3-0 · mistral/eu', $speech->text());
        self::assertStringContainsString('voice: fr_marie_neutral', $speech->text());
        self::assertStringContainsString('mistralai/voxtral-mini-transcribe-3-0 · mistral/eu', $crawler->filter('#voice-connector-transcription')->text());
        self::assertCount(0, $crawler->filter('#voice-connector-speech form[action*="/delete"], #voice-connector-transcription form[action*="/delete"]'), 'Turned off, never deleted.');
        self::assertCount(2, $crawler->filter('[id^="voice-connector-"] button[data-live-action-param="toggle"]'));
        self::assertSame(VoiceConnectors::CREATED_BY, $this->voice(ConnectorType::Speech)->getUpdatedBy());
    }

    public function testAFirstUseWaitsForACreationInProgressElsewhere(): void
    {
        // Another process creating the speech connector (the site, the worker): its lock, held one second.
        $elsewhere = self::getContainer()->get(LockFactory::class)->createLock('voice-connector-speech', ttl: 1.0, autoRelease: false);
        self::assertTrue($elsewhere->acquire());
        $start = hrtime(true);

        $connectors = self::getContainer()->get(VoiceConnectors::class);
        $connectors->get(ConnectorType::Speech);
        $connectors->get(ConnectorType::Speech);

        self::assertGreaterThan(0.9, (hrtime(true) - $start) / 1e9, 'It waited for the lock.');
        $rows = self::getContainer()->get(EntityManagerInterface::class)->getRepository(Connector::class)->findBy(['type' => ConnectorType::Speech]);
        self::assertCount(1, $rows);
    }

    public function testAVoiceConnectorIsNeverAChatModelNorDeleted(): void
    {
        $chat = self::openRouter();
        $speech = self::getContainer()->get(VoiceConnectors::class)->get(ConnectorType::Speech);
        $this->login();

        self::assertSame([$chat], self::getContainer()->get(ModelCatalog::class)->names(), 'Never offered in a conversation, an eval or the console.');
        self::assertNull(self::getContainer()->get(ConnectorRepository::class)->findByKey($speech->getKey()));

        // A forged POST with a valid token (taken from a chat connector's button): the page has no such button.
        $token = $this->client->request('GET', '/admin/connectors?connector='.$chat)->filter('#connector-'.$chat.' form input[name="_token"]')->attr('value');
        $this->client->request('POST', '/admin/connectors/'.$speech->getKey().'/delete', ['_token' => $token]);
        self::assertResponseStatusCodeSame(404);
        self::assertSame('mistralai/voxtral-mini-tts-3-0', $this->voice(ConnectorType::Speech)->getModel());
    }

    public function testAdminTurnsTheTranscriptionOffAndOnAgain(): void
    {
        $this->login();
        $component = $this->createLiveComponent('VoiceConnectorList', [], $this->client);

        $component->call('toggle', ['type' => 'transcription', 'enabled' => false]);
        self::assertFalse($this->voice(ConnectorType::Transcription)->isEnabled());
        self::assertTrue($this->voice(ConnectorType::Speech)->isEnabled(), 'Each one has its own switch.');
        $card = $component->render()->crawler()->filter('#voice-connector-transcription');
        self::assertStringContainsString('Disabled', $card->text());
        // Still there after its action, under the same id: it names itself so the focus comes back to it, Chrome
        // having taken it off the button disabled while the action ran (assets/live/focus.js).
        self::assertSame('voice-toggle-transcription', $card->filter('#voice-toggle-transcription[data-live-enabled-param="1"]')->attr('data-focus-after-render'));

        $component->call('toggle', ['type' => 'transcription', 'enabled' => true]);
        self::assertTrue($this->voice(ConnectorType::Transcription)->isEnabled());
        self::assertSame('admin@example.com', $this->voice(ConnectorType::Transcription)->getUpdatedBy());
    }

    public function testAdminChoosesAnotherVoiceThenAnotherProviderKeepsAVoiceItPublishes(): void
    {
        $this->login();
        $component = $this->createLiveComponent('VoiceConnectorList', [], $this->client);

        $component->call('edit', ['type' => 'speech']);
        $form = $component->render()->crawler()->filter('#voice-connector-speech form');
        self::assertSame(['fr_marie_happy', 'fr_marie_neutral'], $form->filter('#voice-voice-speech option')->extract(['value']), 'Sorted.');
        $component->set('voice', 'fr_marie_happy');
        $component->call('save');

        $speech = $this->voice(ConnectorType::Speech);
        self::assertSame(['mistralai/voxtral-mini-tts-3-0', ['mistral/eu'], 'fr_marie_happy', 'admin@example.com'], [$speech->getModel(), $speech->getProviders(), $speech->getVoice(), $speech->getUpdatedBy()]);
        self::assertCount(0, $component->render()->crawler()->filter('#voice-connector-speech form'), 'The form closes once saved.');

        // The ZDR endpoint does not publish "fr_marie_happy": the form falls back to a voice it does.
        $component->call('edit', ['type' => 'speech']);
        $component->set('provider', 'mistral/zdr');
        self::assertSame(['fr_marie_neutral'], $component->render()->crawler()->filter('#voice-voice-speech option[selected]')->extract(['value']));
    }

    public function testAnotherModelResetsTheProviderAndAProviderWithoutAListTakesAnyVoiceId(): void
    {
        $this->login();
        $component = $this->createLiveComponent('VoiceConnectorList', [], $this->client);
        $component->call('edit', ['type' => 'speech']);

        $component->set('model', 'example/free-voice');
        $form = $component->render()->crawler()->filter('#voice-connector-speech form');
        self::assertSame(['example-cloud'], $form->filter('#voice-provider-speech option[selected]')->extract(['value']));
        self::assertSame('', $form->filter('input#voice-voice-speech')->attr('value'), 'No list published: the voice id is typed.');
        $component->set('voice', 'narrator-2');
        $component->call('save');

        self::assertSame(['example/free-voice', ['example-cloud'], 'narrator-2'], [$this->voice(ConnectorType::Speech)->getModel(), $this->voice(ConnectorType::Speech)->getProviders(), $this->voice(ConnectorType::Speech)->getVoice()]);
    }

    public function testAVoiceTheProviderDoesNotPublishIsRefused(): void
    {
        $this->login();
        $component = $this->createLiveComponent('VoiceConnectorList', [], $this->client);
        $component->call('edit', ['type' => 'speech']);

        $component->set('voice', 'en_paul_neutral');
        $component->call('save');

        self::assertSame('fr_marie_neutral', $this->voice(ConnectorType::Speech)->getVoice());
        $card = $component->render()->crawler()->filter('#voice-connector-speech');
        // In a live region already in the form, and the model's field points at it.
        self::assertStringContainsString("not in OpenRouter's catalogue", $card->filter('#voice-refused-speech[role="status"]')->text());
        self::assertStringContainsString('voice-refused-speech', (string) $card->filter('select#voice-model-speech[aria-invalid="true"]')->attr('aria-describedby'));
    }

    /**
     * "Choose the model" leaves for the form's first field, the form (Save, Cancel) gives the focus
     * back to it, or to the model when refused (assets/live/focus.js).
     */
    public function testTheFormSaysWhereTheFocusGoesWhenItOpensAndCloses(): void
    {
        $this->login();
        $component = $this->createLiveComponent('VoiceConnectorList', [], $this->client);
        self::assertSame('voice-model-speech', $component->render()->crawler()->filter('#voice-edit-speech[data-live-action-param="edit"]')->attr('data-focus-after-render'));

        $card = $component->call('edit', ['type' => 'speech'])->render()->crawler()->filter('#voice-connector-speech');
        self::assertCount(1, $card->filter('select#voice-model-speech'));
        self::assertSame('voice-edit-speech voice-model-speech', $card->filter('form[data-live-action-param="save"]')->attr('data-focus-after-render'));

        self::assertCount(1, $component->call('cancelEdit')->render()->crawler()->filter('#voice-edit-speech'), 'Back where the form was opened.');
    }

    public function testTheTranscriptionModelIsChosenWithoutAVoice(): void
    {
        $this->login();
        $component = $this->createLiveComponent('VoiceConnectorList', [], $this->client);
        $component->call('edit', ['type' => 'transcription']);
        self::assertCount(0, $component->render()->crawler()->filter('#voice-voice-transcription'));

        $component->call('save');

        $transcription = $this->voice(ConnectorType::Transcription);
        self::assertSame(['mistralai/voxtral-mini-transcribe-3-0', null, 'admin@example.com'], [$transcription->getModel(), $transcription->getVoice(), $transcription->getUpdatedBy()]);
    }

    public function testTheFormShowsEachModelsPriceAndEachProvidersOwn(): void
    {
        $this->login();
        $component = $this->createLiveComponent('VoiceConnectorList', [], $this->client);

        $component->call('edit', ['type' => 'speech']);
        $form = $component->render()->crawler()->filter('#voice-connector-speech form');

        self::assertSame([
            'Example: Free Voice · 0.5 $/M tokens in, 9 $/M out · example/free-voice',
            'Mistral: Voxtral TTS 3 · ≈ 0.013 $/min · mistralai/voxtral-mini-tts-3-0',
        ], $form->filter('#voice-model-speech option')->each(static fn ($option): string => $option->text()));
        self::assertSame([
            "Mistral · mistral/eu · ≈ 0.013 $/min (the model's price: none published for this provider)",
            'Mistral · mistral/zdr · ≈ 0.016 $/min',
        ], $form->filter('#voice-provider-speech option')->each(static fn ($option): string => $option->text()), 'Each provider its own price, else the model\'s, said so.');
        self::assertStringContainsString('1,000 characters read per minute', $form->text());

        $component->call('cancelEdit');
        $component->call('edit', ['type' => 'transcription']);
        self::assertSame([
            'Example: Hourly Transcribe · ≈ 0.006 $/min · example/hourly-transcribe',
            'Mistral: Voxtral Mini Transcribe 3 · ≈ 0.0035 $/min · mistralai/voxtral-mini-transcribe-3-0',
        ], $component->render()->crawler()->filter('#voice-model-transcription option')->each(static fn ($option): string => $option->text()));
    }

    public function testOpenRouterDownShowsAWarningInsteadOfTheForm(): void
    {
        MockOllama::$openRouterVoiceModels = null;
        $this->login();
        $component = $this->createLiveComponent('VoiceConnectorList', [], $this->client);

        $component->call('edit', ['type' => 'speech']);

        self::assertStringContainsString('OpenRouter does not answer', $component->render()->crawler()->filter('#voice-connector-speech')->text());
    }

    public function testOnlyAnAdminChangesAVoiceConnector(): void
    {
        $this->login(admin: false);
        $component = $this->createLiveComponent('VoiceConnectorList', [], $this->client);

        $this->expectException(AccessDeniedException::class);
        $component->call('toggle', ['type' => 'speech', 'enabled' => false]);
    }
}
