<?php

declare(strict_types=1);

namespace App\Tests\Model;

use App\Chat\TurnProgress;
use App\Chat\TurnStatus;
use App\Entity\Connector;
use App\Entity\Conversation;
use App\Entity\EvalSeries;
use App\Entity\User;
use App\Message\OllamaModelDeletionRequested;
use App\Message\OllamaPullRequested;
use App\MessageHandler\OllamaModelDeletionHandler;
use App\MessageHandler\OllamaPullHandler;
use App\Model\Connectors;
use App\Model\OllamaDownloads;
use App\Repository\ConnectorRepository;
use App\Repository\TurnRepository;
use App\Tests\MockOllama;
use App\Tests\UsesConnectors;
use App\User\UserManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Uid\Uuid;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * An Ollama connector's model: downloaded by the worker, the connector keeps its
 * former model until the download succeeds, then the former one leaves the disk unless another connector uses it;
 * deleting a connector deletes its model the same way.
 */
final class OllamaConnectorTest extends WebTestCase
{
    use InteractsWithLiveComponents;
    use UsesConnectors;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        MockOllama::reset();
        self::getMessengerTransport('async')->reset();
    }

    public function testADownloadIsQueuedAndTheConnectorKeepsItsModelMeanwhile(): void
    {
        $key = self::ollama('qwen3:14b');
        MockOllama::$stored = ['qwen3:14b' => ['size' => 9000, 'tools' => true]];

        $this->actions()->download($this->connector($key), 'qwen3:0.6b', 'admin@example.com');

        $connector = $this->connector($key);
        self::assertSame('qwen3:14b', $connector->getModel(), 'The connector keeps working during the download.');
        self::assertSame('qwen3:0.6b', $connector->getPendingModel());
        $sent = self::getQueuedMessages('async');
        self::assertCount(1, $sent);
        self::assertEquals(new OllamaPullRequested((int) $connector->getId(), 'qwen3:0.6b'), $sent[0]->getMessage());
    }

    public function testANameWithCapitalsFromOllamasSiteIsLowercasedNotRefused(): void
    {
        $key = self::ollama('qwen3:14b');

        $this->actions()->download($this->connector($key), 'OpenLLM-France/Luciole-Instruct-1.1:8B', 'admin@example.com');

        self::assertContains('https://registry.ollama.ai/v2/openllm-france/luciole-instruct-1.1/manifests/8b', array_column(MockOllama::$requests, 'url'));
        self::assertSame('openllm-france/luciole-instruct-1.1:8b', $this->connector($key)->getPendingModel(), 'One name per model, whatever the case typed.');
        $sent = self::getQueuedMessages('async');
        self::assertCount(1, $sent);
        self::assertEquals(new OllamaPullRequested((int) $this->connector($key)->getId(), 'openllm-france/luciole-instruct-1.1:8b'), $sent[0]->getMessage());
    }

    public function testADownloadedModelReplacesTheFormerOneWhichLeavesTheDisk(): void
    {
        $key = self::ollama('qwen3:14b');
        MockOllama::$stored = ['qwen3:14b' => ['size' => 9000, 'tools' => true]];

        $this->downloadNow($key, 'qwen3:0.6b');

        $connector = $this->connector($key);
        self::assertSame('qwen3:0.6b', $connector->getModel());
        self::assertNull($connector->getPendingModel());
        self::assertNull($connector->getFailure());
        self::assertSame(['qwen3:0.6b'], $this->storedModels(), 'The former model was deleted: its space is back.');
        self::assertNull(self::getContainer()->get(OllamaDownloads::class)->progressOf((int) $connector->getId()), 'The progress is forgotten at the end.');
    }

    /**
     * Ollama keeps a model under the case it was first downloaded with, and finds it whatever the case asked.
     */
    public function testAModelStoredWithCapitalsIsTheSameModel(): void
    {
        $key = self::ollama('qwen3:14b-q4_K_M');
        $other = self::ollama('gemma4:12b');
        MockOllama::$stored = ['qwen3:14b-q4_K_M' => ['size' => 9000, 'tools' => true], 'gemma4:12b' => ['size' => 8000, 'tools' => true]];

        $this->downloadNow($key, 'qwen3:14b-q4_K_M');
        self::assertCount(0, self::getQueuedMessages('async'), 'The model it already has.');

        $this->downloadNow($other, 'qwen3:14b-Q4_K_M');
        self::assertSame('qwen3:14b-q4_k_m', $this->connector($other)->getModel());
        $this->actions()->delete($this->connector($key));

        self::assertContains('qwen3:14b-q4_K_M', $this->storedModels(), 'Still used by the other connector.');
        self::assertArrayNotHasKey('qwen3:14b-q4_K_M', $this->actions()->unusedModels());
    }

    public function testTheFormerModelWaitsForTheTurnsStillRunningOnALocalModel(): void
    {
        $key = self::ollama('qwen3:14b');
        MockOllama::$stored = ['qwen3:14b' => ['size' => 9000, 'tools' => true]];
        // A turn another worker runs on this connector: it keeps calling the model it started with.
        $conversation = new Conversation(Uuid::v7(), $this->admin(), 'Calcul', $key);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($conversation);
        $entityManager->flush();
        self::getContainer()->get(TurnRepository::class)->add($conversation, '0193d1a0-0000-7000-8000-000000000001', 'Calcul');

        $this->downloadNow($key, 'qwen3:0.6b');

        self::assertSame('qwen3:0.6b', $this->connector($key)->getModel());
        self::assertSame(['qwen3:14b', 'qwen3:0.6b'], $this->storedModels(), 'Kept while the turn runs.');
        $later = array_values(array_filter(self::getQueuedMessages('async'), static fn (Envelope $envelope): bool => $envelope->getMessage() instanceof OllamaModelDeletionRequested));
        self::assertCount(1, $later);
        self::assertEquals(new OllamaModelDeletionRequested('qwen3:14b'), $later[0]->getMessage());
        self::assertSame(Connectors::DELETION_DELAY_MS, $later[0]->last(DelayStamp::class)?->getDelay());

        // The turn ends; a minute later, the worker tries again.
        self::getContainer()->get(TurnProgress::class)->finish('0193d1a0-0000-7000-8000-000000000001', TurnStatus::Finished, from: TurnStatus::active());
        $message = $later[0]->getMessage();
        self::assertInstanceOf(OllamaModelDeletionRequested::class, $message);
        self::getContainer()->get(OllamaModelDeletionHandler::class)($message);

        self::assertSame(['qwen3:0.6b'], $this->storedModels());
    }

    public function testAModelAnotherConnectorUsesStaysOnTheDisk(): void
    {
        $key = self::ollama('qwen3:14b');
        self::ollama('qwen3:14b');
        MockOllama::$stored = ['qwen3:14b' => ['size' => 9000, 'tools' => true]];

        $this->downloadNow($key, 'qwen3:0.6b');

        self::assertSame(['qwen3:14b', 'qwen3:0.6b'], $this->storedModels());
    }

    public function testAFailedDownloadIsShownAndTheConnectorKeepsItsModel(): void
    {
        $key = self::ollama('qwen3:14b');
        MockOllama::$pull = '{"status":"pulling manifest"}'."\n".'{"error":"pull model manifest: file does not exist"}'."\n";

        $this->downloadNow($key, 'qwen3:999b');

        $connector = $this->connector($key);
        self::assertSame('qwen3:14b', $connector->getModel());
        self::assertNull($connector->getPendingModel());
        self::assertSame('pull model manifest: file does not exist', $connector->getFailure());
    }

    public function testAModelWithoutToolsIsRefusedAndDeletedAgain(): void
    {
        $key = self::addConnector(\App\Model\ConnectorType::Ollama, null);
        MockOllama::$pulledWithTools = false;

        $this->downloadNow($key, 'gemma3:1b');

        $connector = $this->connector($key);
        self::assertNull($connector->getModel(), 'Still no model: the terminal needs tools.');
        self::assertSame(Connector::NO_TOOLS, $connector->getFailure());
        self::assertSame([], MockOllama::$stored);
    }

    public function testADownloadCancelledWhileItRunsLeavesTheConnectorAloneAndItsFilesGo(): void
    {
        $key = self::ollama('qwen3:14b');
        MockOllama::$stored = ['qwen3:14b' => ['size' => 9000, 'tools' => true]];
        MockOllama::$duringPull = fn () => $this->actions()->cancelDownload($this->connector($key), 'admin@example.com');

        $this->downloadNow($key, 'qwen3:0.6b');

        $connector = $this->connector($key);
        self::assertSame('qwen3:14b', $connector->getModel());
        self::assertNull($connector->getPendingModel());
        self::assertSame(['qwen3:14b'], $this->storedModels(), 'What was downloaded for nothing left the disk; the model in use stayed.');
    }

    public function testAConnectorDeletedWhileItsModelDownloadsLeavesNothingBehind(): void
    {
        $key = self::addConnector(\App\Model\ConnectorType::Ollama, null);
        MockOllama::$duringPull = fn () => $this->actions()->delete($this->connector($key));

        $this->downloadNow($key, 'qwen3:0.6b');

        self::assertNull(self::getContainer()->get(ConnectorRepository::class)->findByKey($key));
        self::assertSame([], $this->storedModels());
    }

    public function testAFailedDownloadCancelledMeanwhileShowsNoFailure(): void
    {
        $key = self::ollama('qwen3:14b');
        MockOllama::$pull = '{"error":"pull model manifest: file does not exist"}'."\n";
        MockOllama::$duringPull = fn () => $this->actions()->cancelDownload($this->connector($key), 'admin@example.com');

        $this->downloadNow($key, 'qwen3:999b');

        self::assertNull($this->connector($key)->getFailure(), 'The admin gave up on it: no failure to show.');
    }

    public function testTheModelOfAnEvalSeriesStillToRunStaysOnTheDiskAndItsConnectorCannotBeDeleted(): void
    {
        $key = self::ollama('qwen3:14b');
        MockOllama::$stored = ['qwen3:14b' => ['size' => 9000, 'tools' => true]];
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new EvalSeries('connector-test', ['evals/fichiers.feature'], $key, 'qwen3:14b', [], 10, 30, null, null, new \DateTimeImmutable()));
        $entityManager->flush();

        $this->downloadNow($key, 'qwen3:0.6b');

        self::assertSame('qwen3:0.6b', $this->connector($key)->getModel());
        self::assertSame(['qwen3:14b', 'qwen3:0.6b'], $this->storedModels(), 'Its remaining trials still ask for qwen3:14b.');
        self::assertTrue($this->actions()->isEvaluated($this->connector($key)));

        $this->client->loginUser($this->admin());
        $crawler = $this->client->request('GET', '/admin/connectors?connector='.$key);
        $this->client->submit($crawler->filter('#connector-'.$key.' form')->form());
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertNotNull(self::getContainer()->get(ConnectorRepository::class)->findByKey($key), 'Refused while the series may still run.');
    }

    public function testADownloadReplacedBeforeTheWorkerGotToItIsSkipped(): void
    {
        $key = self::addConnector(\App\Model\ConnectorType::Ollama, null);
        $this->actions()->download($this->connector($key), 'qwen3:0.6b', 'admin@example.com');
        $this->actions()->download($this->connector($key), 'qwen3:1.7b', 'admin@example.com');

        foreach (self::getQueuedMessages('async') as $envelope) {
            $message = $envelope->getMessage();
            // A deletion put off is checked by the test that expects it.
            if ($message instanceof OllamaModelDeletionRequested) {
                continue;
            }
            self::assertInstanceOf(OllamaPullRequested::class, $message);
            self::getContainer()->get(OllamaPullHandler::class)($message);
        }

        self::assertSame('qwen3:1.7b', $this->connector($key)->getModel());
        self::assertSame(['qwen3:1.7b'], $this->storedModels(), 'The first name was never downloaded.');
    }

    public function testAnInvalidNameIsRefusedAndAShortNameGetsItsTag(): void
    {
        $key = self::addConnector(\App\Model\ConnectorType::Ollama, null);
        try {
            $this->actions()->download($this->connector($key), 'Qwen3 14B', 'admin@example.com');
            self::fail('An invalid name must be refused.');
        } catch (\InvalidArgumentException) {
        }
        self::assertSame([], self::getQueuedMessages('async'));

        $this->actions()->download($this->connector($key), 'qwen3', 'admin@example.com');
        self::assertSame('qwen3:latest', $this->connector($key)->getPendingModel(), "Ollama's own name: a connector compares names with /api/tags.");
    }

    public function testDeletingAConnectorDeletesItsModelUnlessAnotherOneUsesIt(): void
    {
        $alone = self::ollama('gemma4:12b');
        $shared = self::ollama('qwen3:14b');
        self::ollama('qwen3:14b');
        MockOllama::$stored = ['gemma4:12b' => ['size' => 8000, 'tools' => true], 'qwen3:14b' => ['size' => 9000, 'tools' => true]];

        $this->actions()->delete($this->connector($alone));
        $this->actions()->delete($this->connector($shared));

        self::assertSame(['qwen3:14b'], $this->storedModels());
    }

    public function testTheModelsPageDownloadsAModelAndShowsItsProgress(): void
    {
        $this->client->loginUser($this->admin());
        $page = $this->createLiveComponent('ConnectorList', [], $this->client);

        $page->call('addOllama');
        $connectors = self::getContainer()->get(ConnectorRepository::class)->ordered();
        self::assertCount(1, $connectors);
        $key = $connectors[0]->getKey();
        self::assertCount(1, $page->render()->crawler()->filter('#ollama-model-'.$key), 'The model form opens at once.');

        $page->set('modelName', 'Not A Name');
        $page->call('download');
        $card = $page->render()->crawler()->filter('#connector-'.$key);
        self::assertStringContainsString('Invalid name', $card->text());
        // In a live region already in the form, and the field points at it.
        self::assertStringContainsString('Invalid name', $card->filter('#ollama-model-'.$key.'-error[role="status"]')->text());
        $field = $card->filter('#ollama-model-'.$key);
        self::assertSame('true', $field->attr('aria-invalid'));
        self::assertSame('ollama-model-'.$key.'-help ollama-model-'.$key.'-error', $field->attr('aria-describedby'));

        $page->set('modelName', 'qwen3:0.6b');
        $page->call('download');
        // Taken now: the next Live requests run in a new kernel, with an empty in-memory transport.
        $sent = self::getQueuedMessages('async');
        self::assertCount(1, $sent);
        self::getContainer()->get(OllamaDownloads::class)->report((int) $key, 1_500_000_000, 3_000_000_000);
        $crawler = $page->refresh()->render()->crawler();
        self::assertStringContainsString('Downloading qwen3:0.6b', $crawler->filter('#connector-'.$key)->text());
        self::assertSame('50', $crawler->filter('#connector-'.$key.' [role="progressbar"]')->attr('aria-valuenow'));
        self::assertNotNull($crawler->filter('[data-poll]')->getNode(0), 'The page polls while a download is pending.');
        // The gigabytes in the bar's value, never in a live region re-rendered by every poll; a
        // stable status says that the download started, then how it ended.
        self::assertSame('1.5 of 3 GB', $crawler->filter('#connector-'.$key.' [role="progressbar"]')->attr('aria-valuetext'));
        $statuses = $crawler->filter('#connector-'.$key.' [role="status"]');
        self::assertSame(['Downloading qwen3:0.6b'], $statuses->each(static fn (Crawler $status): string => $status->text()));

        foreach ($sent as $envelope) {
            $message = $envelope->getMessage();
            self::assertInstanceOf(OllamaPullRequested::class, $message);
            self::getContainer()->get(OllamaPullHandler::class)($message);
        }
        self::assertSame('Model qwen3:0.6b is ready.', $page->refresh()->render()->crawler()->filter('#connector-'.$key.' .visually-hidden[role="status"]')->text());
    }

    public function testAnAdminCanStopWaitingForADownloadAWorkerRestartInterrupted(): void
    {
        $key = self::ollama('qwen3:14b');
        $this->actions()->download($this->connector($key), 'qwen3:0.6b', 'admin@example.com');
        // Taken now: the Live requests below run in a new kernel, with an empty in-memory transport.
        $message = self::getQueuedMessages('async')[0]->getMessage();
        self::assertInstanceOf(OllamaPullRequested::class, $message);
        $this->client->loginUser($this->admin());
        $page = $this->createLiveComponent('ConnectorList', [], $this->client);

        $page->call('cancelDownload', ['key' => $key]);

        $connector = $this->connector($key);
        self::assertNull($connector->getPendingModel());
        self::assertSame('qwen3:14b', $connector->getModel());
        self::getContainer()->get(OllamaPullHandler::class)($message);
        self::assertSame([], array_filter(MockOllama::$requests, static fn (array $request): bool => str_ends_with($request['url'], '/api/pull')), 'A cancelled download is not started.');
    }

    public function testTheModelsPageDeletesAStoredModelNoConnectorUsesAfterAConfirmation(): void
    {
        self::ollama('qwen3:14b');
        MockOllama::$stored = ['qwen3:14b' => ['size' => 9000, 'tools' => true], 'llama3:8b' => ['size' => 4_700_000_000, 'tools' => true]];
        $this->client->loginUser($this->admin());
        $page = $this->createLiveComponent('ConnectorList', [], $this->client);
        self::assertStringContainsString('llama3:8b', $page->render()->crawler()->text());

        $page->call('confirmDelete', ['name' => 'llama3:8b']);
        self::assertArrayHasKey('llama3:8b', MockOllama::$stored, 'Nothing deleted before the confirmation.');
        $page->call('deleteUnused', ['name' => 'llama3:8b']);
        // A connector's model is not offered for deletion, even by hand.
        $page->call('deleteUnused', ['name' => 'qwen3:14b']);

        self::assertSame(['qwen3:14b'], $this->storedModels());
    }

    /**
     * Each button that leaves with an action names where the focus goes (assets/live/focus.js):
     * "Choose the model" → its field, the form (Cancel, Download) → back to "Choose the model", else the download's
     * Cancel, else the field (refused); that Cancel → "Choose the model"; an unused model's Delete ↔ its confirmation.
     */
    public function testEveryButtonThatLeavesSaysWhereTheFocusGoes(): void
    {
        $key = self::ollama('qwen3:14b');
        MockOllama::$stored = ['qwen3:14b' => ['size' => 9000, 'tools' => true], 'llama3:8b' => ['size' => 4_700_000_000, 'tools' => true]];
        $this->client->loginUser($this->admin());
        $page = $this->createLiveComponent('ConnectorList', ['selected' => $key], $this->client);

        $card = $page->render()->crawler()->filter('#connector-'.$key);
        self::assertSame('ollama-model-'.$key, $card->filter('#choose-model-'.$key.'[data-live-action-param="edit"]')->attr('data-focus-after-render'));

        $card = $page->call('edit', ['key' => $key])->render()->crawler()->filter('#connector-'.$key);
        self::assertCount(1, $card->filter('input#ollama-model-'.$key), 'The field the button names.');
        self::assertSame(\sprintf('choose-model-%1$s cancel-download-%1$s ollama-model-%1$s', $key), $card->filter('form[data-live-action-param="download"]')->attr('data-focus-after-render'));

        self::assertCount(1, $page->call('cancelEdit')->render()->crawler()->filter('#choose-model-'.$key), 'Back where the form was opened.');

        $unused = $page->render()->crawler()->filter('button[data-live-action-param="confirmDelete"][data-live-name-param="llama3:8b"]');
        $delete = (string) $unused->attr('id');
        self::assertSame(str_replace('-delete', '-confirm', $delete), $unused->attr('data-focus-after-render'));
        $confirming = $page->call('confirmDelete', ['name' => 'llama3:8b'])->render()->crawler();
        self::assertCount(1, $confirming->filter('#'.str_replace('-delete', '-confirm', $delete).'[data-live-action-param="deleteUnused"]'));
        self::assertSame($delete, $confirming->filter('button[data-live-action-param="cancelEdit"]')->attr('data-focus-after-render'));

        $this->actions()->download($this->connector($key), 'qwen3:0.6b', 'admin@example.com');
        $card = $page->refresh()->render()->crawler()->filter('#connector-'.$key);
        self::assertSame('choose-model-'.$key, $card->filter('#cancel-download-'.$key.'[data-live-action-param="cancelDownload"]')->attr('data-focus-after-render'));
    }

    private function downloadNow(string $key, string $model): void
    {
        $this->actions()->download($this->connector($key), $model, 'admin@example.com');
        foreach (self::getQueuedMessages('async') as $envelope) {
            $message = $envelope->getMessage();
            // A deletion put off is checked by the test that expects it.
            if ($message instanceof OllamaModelDeletionRequested) {
                continue;
            }
            self::assertInstanceOf(OllamaPullRequested::class, $message);
            self::getContainer()->get(OllamaPullHandler::class)($message);
        }
    }

    private function connector(string $key): Connector
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        return self::getContainer()->get(ConnectorRepository::class)->findByKey($key) ?? throw new \LogicException('No connector '.$key);
    }

    private function actions(): Connectors
    {
        return self::getContainer()->get(Connectors::class);
    }

    private function admin(): User
    {
        $user = new User();
        $user->setEmail('admin@example.com');
        $user->setAdmin(true);
        $users = self::getContainer()->get(UserManager::class);
        $users->changePassword($user, 'un-mot-de-passe-solide');
        $users->save($user);

        return $user;
    }

    /**
     * @return list<string> the models on the fake Ollama's disk (read in a method: they change behind PHPStan's back)
     */
    private function storedModels(): array
    {
        return array_keys(MockOllama::$stored);
    }
}
