<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Chat\TurnOutcome;
use App\Entity\EvalSeries;
use App\Entity\EvalTrial;
use App\Entity\ModelCall;
use App\Entity\SystemPrompt;
use App\Entity\SystemPromptSetting;
use App\Entity\TurnMetrics;
use App\Entity\User;
use App\Eval\EvalCatalog;
use App\Eval\EvalFeature;
use App\Eval\Transcripts;
use App\Message\EvalTrialRequested;
use App\Model\ModelAvailability;
use App\Tests\AssertsIcons;
use App\Tests\Eval\ClosesSeries;
use App\Tests\MockOllama;
use App\Tests\UsesConnectors;
use App\User\UserManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Uid\Uuid;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * Eval series from the admin, as the browser uses it: queued from the Models or OpenRouter page (EvalLauncher),
 * listed (EvalSeriesList: search, filter, sort, pages), followed and cancelled from their page and read there
 * (EvalSeriesView: scenarios opened in place, transcripts, comparison), deleted several at once from the list, and
 * shown in the OpenRouter listing.
 */
final class EvalAdminTest extends WebTestCase
{
    use AssertsIcons;
    use ClosesSeries;
    use InteractsWithLiveComponents;
    use UsesConnectors;

    private KernelBrowser $client;
    private string $local;
    private string $paid;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        MockOllama::reset();
        $this->local = self::ollama();
        $this->paid = self::openRouter();
    }

    public function testOnlyAdminsReachTheEvals(): void
    {
        $this->client->loginUser($this->user('paul@example.com'));

        $this->client->request('GET', '/admin/evals');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/admin/evals/new?connector='.$this->local);
        self::assertResponseStatusCodeSame(403);
    }

    public function testWithoutAConnectorTheFirstOpenRouterOneIsEvaluated(): void
    {
        $this->client->loginUser($this->user('admin@example.com', admin: true));

        $this->client->request('GET', '/admin/evals/new');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('form.card', 'Connector #'.$this->paid.', model qwen/qwen4-max');
    }

    public function testADisabledConnectorIsNotQueued(): void
    {
        self::getContainer()->get(ModelAvailability::class)->setEnabled($this->local, false, 'admin@example.com');
        $this->client->loginUser($this->user('admin@example.com', admin: true));
        $launcher = $this->createLiveComponent('EvalLauncher', ['connector' => $this->local], $this->client);

        $launcher->set('files', ['evals/sobriete.feature'])->call('launch');

        self::assertSame(0, $this->entityManager()->getRepository(EvalSeries::class)->count([]));
        self::assertSame([], self::getQueuedMessages('background'));
    }

    public function testALocalSeriesIsQueuedOneMessagePerTrialRunsFirst(): void
    {
        $this->client->loginUser($this->user('admin@example.com', admin: true));
        $launcher = $this->createLiveComponent('EvalLauncher', ['connector' => $this->local], $this->client);
        self::assertStringContainsString('local model: free', $launcher->render()->toString(), 'No cost cap for a local model.');

        $launcher->set('files', ['evals/sobriete.feature', 'evals/fichiers.feature'])->set('runs', 2)->call('launch');

        $series = $this->entityManager()->getRepository(EvalSeries::class)->findAll();
        self::assertCount(1, $series);
        self::assertSame([$this->local, 'qwen3:14b', 16, null, EvalSeries::QUEUED], [$series[0]->getConnector(), $series[0]->getModel(), $series[0]->getTrialsTotal(), $series[0]->getMaxCost(), $series[0]->getStatus()]);
        $sent = self::getQueuedMessages('background');
        self::assertCount(16, $sent, '(6 + 2 scenarios) × 2 runs.');
        $messages = array_map(static function (\Symfony\Component\Messenger\Envelope $envelope): EvalTrialRequested {
            $message = $envelope->getMessage();
            self::assertInstanceOf(EvalTrialRequested::class, $message);

            return $message;
        }, $sent);
        self::assertSame([1, 1, 1, 1, 1, 1, 1, 1, 2], array_map(static fn (EvalTrialRequested $message): int => $message->number, \array_slice($messages, 0, 9)), 'Run 1 of every scenario first.');
    }

    public function testTheAdditionalInstructionsAreLeftOutUnlessTicked(): void
    {
        $this->client->loginUser($this->user('admin@example.com', admin: true));
        $launch = function (bool $additions): EvalSeries {
            $launcher = $this->createLiveComponent('EvalLauncher', ['connector' => $this->local], $this->client);
            $box = $launcher->render()->crawler()->filter('#eval-additions');
            self::assertCount(1, $box);
            self::assertNull($box->attr('checked'), 'Unticked by default: series stay comparable.');
            $launcher->set('files', ['evals/identite.feature'])->set('additions', $additions)->call('launch');

            return $this->entityManager()->getRepository(EvalSeries::class)->findOneBy([], ['id' => 'DESC']) ?? throw new \LogicException('No series.');
        };
        $launcher = $this->createLiveComponent('EvalLauncher', ['connector' => $this->local], $this->client);
        self::assertCount(0, $launcher->render()->crawler()->filter('#eval-additions'), 'No instructions, no box.');
        $setting = new SystemPromptSetting(new \DateTimeImmutable(), 'admin@example.com');
        $setting->add(['fr' => 'Demande la classe.', 'en' => ''], new \DateTimeImmutable(), 'admin@example.com');
        $this->entityManager()->persist($setting);
        $this->entityManager()->flush();

        $without = $launch(false);
        self::assertSame([], $without->getAdditions());
        self::assertStringNotContainsString('with additional instructions', $this->client->request('GET', '/admin/evals/'.$without->getId())->text());

        $with = $launch(true);
        self::assertSame(['fr' => SystemPrompt::hashOf('Demande la classe.')], $with->getAdditions());
        self::assertSame($without->getSystemPrompts(), $with->getSystemPrompts(), 'The same prompt under them.');
        self::assertStringContainsString('with additional instructions', $this->client->request('GET', '/admin/evals/'.$with->getId())->text());
    }

    public function testTheFilesAreSelectedTogetherOrByLanguage(): void
    {
        $this->client->loginUser($this->user('admin@example.com', admin: true));
        $launcher = $this->createLiveComponent('EvalLauncher', ['connector' => $this->local], $this->client);
        $files = self::getContainer()->get(EvalCatalog::class)->all();
        $french = array_keys(array_filter($files, static fn (EvalFeature $feature): bool => 'fr' === $feature->language));
        self::assertNotSame([], $french);
        self::assertLessThan(\count($files), \count($french));
        $checked = static fn (): array => $launcher->render()->crawler()->filter('input[data-model="files[]"][checked]')->each(static fn (Crawler $input): ?string => $input->attr('value'));

        self::assertSame(['All', 'English', 'French', 'None'], $launcher->render()->crawler()->filter('fieldset button[type="button"]')->each(static fn (Crawler $button): string => $button->text()));

        $launcher->call('select');
        self::assertSame(array_keys($files), $checked());

        $launcher->call('select', ['language' => 'fr']);
        self::assertSame($french, $checked(), 'A language replaces the selection.');

        $launcher->call('clear');
        self::assertSame([], $checked());
        self::assertNotNull($launcher->render()->crawler()->filter('button[type="submit"]')->attr('disabled'));
    }

    public function testAPaidSeriesNeedsACapAndKeepsItsModelAndProvider(): void
    {
        $this->client->loginUser($this->user('admin@example.com', admin: true));
        $launcher = $this->createLiveComponent('EvalLauncher', ['connector' => $this->paid, 'model' => 'example/small-coder', 'provider' => 'example'], $this->client);
        $launcher->set('files', ['evals/sobriete.feature']);

        $html = $launcher->call('launch')->render()->toString();
        self::assertStringContainsString('A paid model needs a cost cap', $html, 'Never run before, no estimate: the admin must type a cap.');
        // Said in a live region already on the page; the cap's field points at it.
        $crawler = $launcher->render()->crawler();
        self::assertStringContainsString('A paid model needs a cost cap', $crawler->filter('#eval-error[role="status"]')->text());
        self::assertSame('eval-error', $crawler->filter('#eval-cap[aria-invalid="true"]')->attr('aria-describedby'));
        self::assertSame(0, $this->entityManager()->getRepository(EvalSeries::class)->count([]));

        $launcher->set('maxCost', '0,50')->call('launch');

        $series = $this->entityManager()->getRepository(EvalSeries::class)->findAll();
        self::assertCount(1, $series);
        self::assertSame(['example/small-coder', ['example'], 0.5, 60], [$series[0]->getModel(), $series[0]->getProviders(), $series[0]->getMaxCost(), $series[0]->getTrialsTotal()]);
    }

    public function testASeriesIsFollowedInTheListAndCancelledFromItsPage(): void
    {
        $series = $this->series();
        $this->client->loginUser($this->user('admin@example.com', admin: true));
        $list = $this->createLiveComponent('EvalSeriesList', [], $this->client);
        self::assertStringContainsString('data-poll', $list->render()->toString(), 'Refreshed while a series is queued.');
        self::assertCount(0, $list->render()->crawler()->filter('button[data-live-action-param="cancel"]'), 'Cancelled from its own page.');
        self::assertStringContainsString('queued', $list->render()->crawler()->filter('tbody th .badge')->text(), 'A series not done says so.');

        $view = $this->createLiveComponent('EvalSeriesView', ['series' => $series], $this->client);
        self::assertStringContainsString('data-poll', $view->render()->toString());
        // "Cancel" leaves once done: it names where the focus goes then (assets/live/focus.js), inside the component.
        $crawler = $view->render()->crawler();
        self::assertSame('eval-series-facts', $crawler->filter('button[data-live-action-param="cancel"]')->attr('data-focus-after-render'));
        self::assertSame('-1', $crawler->filter('#eval-series-facts')->attr('tabindex'), 'The facts take the focus.');
        $view->call('cancel');

        self::assertSame(EvalSeries::CANCELLED, $this->entityManager()->getRepository(EvalSeries::class)->find($series->getId())?->getStatus());
        $rendered = $view->render();
        self::assertStringNotContainsString('data-poll', $rendered->toString());
        self::assertCount(0, $rendered->crawler()->filter('button[data-live-action-param="cancel"]'));
        self::assertStringNotContainsString('data-poll', $this->createLiveComponent('EvalSeriesList', [], $this->client)->render()->toString());
    }

    /**
     * Finished series are ticked in the list and deleted together, after a confirmation in place,
     * with their trials, transcripts and turn measures; what they cost stays, a running series cannot be ticked.
     */
    public function testFinishedSeriesAreDeletedTogetherFromTheList(): void
    {
        $entityManager = $this->entityManager();
        $transcripts = self::getContainer()->get(Transcripts::class);
        $done = [];
        foreach (['old-a', 'old-b'] as $label) {
            $series = new EvalSeries($label, ['evals/sobriete.feature'], $this->paid, 'qwen/qwen4-max', [], 1, 1, null, null, new \DateTimeImmutable('-1 day'));
            $entityManager->persist($series);
            $conversation = Uuid::v7();
            $entityManager->persist(new EvalTrial($label, 'evals/sobriete.feature', 'Un calcul simple', 1, $this->paid, 'qwen/qwen4-max', $conversation, 'ok', [], new \DateTimeImmutable(), 1000));
            $entityManager->persist(new TurnMetrics(new \DateTimeImmutable(), 1000, $this->paid, 'qwen/qwen4-max', TurnOutcome::ANSWERED, 1, 0, [], conversationId: $conversation));
            $entityManager->persist(new ModelCall(createdAt: new \DateTimeImmutable(), model: 'qwen/qwen4-max', cost: 0.01, conversationId: $conversation));
            new Filesystem()->dumpFile($transcripts->pathOf($label, 'Un calcul simple', 1), "## user\n7 × 12 ?\n");
            $done[] = $series;
        }
        $kept = new EvalSeries('kept', ['evals/sobriete.feature'], $this->paid, 'qwen/qwen4-max', [], 1, 1, null, null, new \DateTimeImmutable('-2 days'));
        $running = $this->series();
        self::closeSeries(EvalSeries::DONE, ...[...$done, $kept]);

        $this->client->loginUser($this->user('admin@example.com', admin: true));
        $list = $this->createLiveComponent('EvalSeriesList', [], $this->client);
        $crawler = $list->render()->crawler();
        self::assertNotNull($crawler->filter('#eval-select-'.$running->getId())->attr('disabled'), 'A running series is cancelled first.');
        self::assertCount(0, $crawler->filter('#eval-selection'), 'Nothing ticked, no bar.');

        $list->call('selectPage');
        self::assertStringContainsString('3 series selected', $list->render()->crawler()->filter('#eval-selection')->text(), 'The header ticks the finished series of the page…');
        $list->call('selectPage');
        self::assertCount(0, $list->render()->crawler()->filter('#eval-selection'), '…and unticks them.');

        $list->set('selected', [(string) $done[0]->getId(), (string) $done[1]->getId(), (string) $running->getId()]);
        $crawler = $list->render()->crawler();
        self::assertStringContainsString('2 series selected', $crawler->filter('#eval-selection')->text(), 'The running one does not count.');
        self::assertSame('eval-delete-confirm', $crawler->filter('#eval-delete')->attr('data-focus-after-render'));

        $list->call('askDelete');
        $crawler = $list->render()->crawler();
        self::assertStringContainsString('cannot be undone', $crawler->filter('#eval-delete-warning')->text());
        self::assertSame(2, $entityManager->getRepository(EvalSeries::class)->count(['label' => ['old-a', 'old-b']]), 'Nothing deleted before the confirmation.');
        $list->call('cancelDelete');
        self::assertCount(1, $list->render()->crawler()->filter('#eval-delete'), 'Cancel brings "Delete" back, the selection kept.');

        $list->call('askDelete');
        $list->call('delete');
        $crawler = $list->render()->crawler();
        self::assertStringContainsString('2 series deleted.', $crawler->text());
        self::assertEqualsCanonicalizing(['kept', 'series-admin'], $this->labels($crawler), 'The others stay.');
        self::assertCount(0, $crawler->filter('#eval-selection'), 'The selection is emptied.');

        $entityManager->clear();
        self::assertSame(0, $entityManager->getRepository(EvalSeries::class)->count(['label' => ['old-a', 'old-b']]));
        self::assertSame(0, $entityManager->getRepository(EvalTrial::class)->count(['label' => ['old-a', 'old-b']]), 'Their trials…');
        self::assertSame(0, $entityManager->getRepository(TurnMetrics::class)->count([]), '…their turn measures…');
        self::assertDirectoryDoesNotExist($transcripts->directoryOf('old-a'), '…and their transcripts go.');
        self::assertSame(2, $entityManager->getRepository(ModelCall::class)->count([]), 'What they cost stays.');
        self::assertNotNull($entityManager->getRepository(EvalSeries::class)->find($running->getId()), 'A running series stays.');
    }

    /**
     * 15 series a page, a search, a model filter, the column headers sort both ways.
     */
    public function testTheListIsSearchedFilteredSortedAndPaged(): void
    {
        self::closeSeries(EvalSeries::DONE, ...array_map(
            fn (int $n): EvalSeries => new EvalSeries(\sprintf('serie-%02d', $n), ['evals/sobriete.feature'], $this->paid, 0 === $n % 2 ? 'qwen/qwen4-max' : 'anthropic/claude-haiku-5.5', [], 1, 1, null, 1, new \DateTimeImmutable(\sprintf('-%d hours', $n))),
            range(1, 17),
        ));
        $this->client->loginUser($this->user('admin@example.com', admin: true));
        $list = $this->createLiveComponent('EvalSeriesList', [], $this->client);

        $crawler = $list->render()->crawler();
        self::assertSame(\array_map(static fn (int $n): string => \sprintf('serie-%02d', $n), range(1, 15)), $this->labels($crawler), 'Newest first, 15 a page.');
        self::assertCount(0, $crawler->filter('tbody .badge'), 'A done series shows no state.');
        self::assertSame('descending', $crawler->filter('th[aria-sort]')->attr('aria-sort'));
        self::assertSame(['serie-16', 'serie-17'], $this->labels($list->call('goTo', ['page' => 2])->render()->crawler()));

        $crawler = $list->call('sortBy', ['column' => 'label'])->render()->crawler();
        self::assertSame('serie-01', $this->labels($crawler)[0], 'A header sorts in its own direction, page 1 again.');
        self::assertSame('serie-17', $this->labels($list->call('sortBy', ['column' => 'label'])->render()->crawler())[0], 'Pressed again, the other way.');

        $list->set('model', 'qwen/qwen4-max');
        self::assertCount(8, $this->labels($list->render()->crawler()));
        $list->set('query', 'serie-1');
        self::assertSame(['serie-16', 'serie-14', 'serie-12', 'serie-10'], $this->labels($list->render()->crawler()));
        self::assertStringContainsString('4 series, sorted by series (descending), page 1 of 1.', $list->render()->crawler()->filter('[role="status"]')->text());
    }

    public function testEachSeriesShowsItsOwnCostSoFar(): void
    {
        $paid = $this->series();
        $other = new EvalSeries('series-other', ['evals/sobriete.feature'], $this->paid, 'qwen/qwen4-max', ['alibaba'], 1, 3, null, null, new \DateTimeImmutable('-1 hour'));
        $this->entityManager()->persist($other);
        foreach ([[$paid, [0.01, 0.02]], [$other, [0.5]], [$paid, [0.03]]] as $number => [$series, $calls]) {
            $conversation = Uuid::v7();
            $this->entityManager()->persist(new EvalTrial($series->getLabel(), 'evals/sobriete.feature', 'Un calcul simple, sans LaTeX', $number + 1, $this->paid, 'qwen/qwen4-max', $conversation, 'ok', [], new \DateTimeImmutable(), 1000));
            foreach ($calls as $cost) {
                $this->entityManager()->persist(new ModelCall(createdAt: new \DateTimeImmutable(), model: 'qwen/qwen4-max', cost: $cost, conversationId: $conversation));
            }
        }
        $this->entityManager()->flush();
        $this->client->loginUser($this->user('admin@example.com', admin: true));

        $rows = $this->createLiveComponent('EvalSeriesList', [], $this->client)->render()->crawler()->filter('tbody tr');

        self::assertStringContainsString('$0.06', $rows->eq(0)->text(), 'series-admin: its three calls, not the other series\' one.');
        self::assertStringContainsString('$0.50', $rows->eq(1)->text());
    }

    public function testAConsoleSeriesIsListedNewestFirst(): void
    {
        $this->entityManager()->persist(new EvalSeries('series-admin', ['evals/sobriete.feature'], $this->paid, 'qwen/qwen4-max', ['alibaba'], 1, 3, 1.0, 42, new \DateTimeImmutable()));
        // Run from the console (eval:run): no account; rebuilt from its trials, it may have a later id than newer ones.
        $console = new EvalSeries('ref-console', ['evals/fichiers.feature'], $this->local, 'qwen3:14b', [], 10, 20, null, null, new \DateTimeImmutable('-1 day'));
        self::closeSeries(EvalSeries::DONE, $console);
        $this->client->loginUser($this->user('admin@example.com', admin: true));

        $html = $this->createLiveComponent('EvalSeriesList', [], $this->client)->render()->toString();

        self::assertStringContainsString('ref-console', $html, 'Its label tells console series apart.');
        self::assertSame(1, substr_count($html, '>console<'), 'Only the series without an account is marked "console".');
        self::assertLessThan(strpos($html, 'ref-console'), strpos($html, 'series-admin'), 'Newest first, by date.');
    }

    public function testTheResultsOfASeriesAndATranscript(): void
    {
        $series = $this->series();
        $scenario = 'La date est déjà dans le contexte';
        $failed = new EvalTrial($series->getLabel(), 'evals/sobriete.feature', $scenario, 1, $this->paid, 'qwen/qwen4-max', Uuid::v7(), 'wrong', [['phrase' => "Alors l'agent n'a lancé aucune commande", 'verdict' => 'wrong', 'detail' => '1 commands']], new \DateTimeImmutable(), 2000);
        $this->entityManager()->persist($failed);
        $this->entityManager()->persist(new EvalTrial($series->getLabel(), 'evals/sobriete.feature', $scenario, 2, $this->paid, 'qwen/qwen4-max', Uuid::v7(), 'ok', [], new \DateTimeImmutable(), 2000));
        $this->entityManager()->flush();
        new Filesystem()->dumpFile(self::getContainer()->get(Transcripts::class)->pathOf($series->getLabel(), $scenario, 1), "## user\nQuelle date ?\n");
        $this->client->loginUser($this->user('admin@example.com', admin: true));

        $crawler = $this->client->request('GET', '/admin/evals/'.$series->getId());
        self::assertResponseIsSuccessful();
        $toggle = $crawler->filter('tbody th button[aria-expanded="false"]');
        self::assertSame($scenario, trim($toggle->text()), 'One line per scenario, its trials closed.');
        self::assertSame('1/2', trim(explode('(', $crawler->filter('tbody tr')->eq(0)->filter('td')->eq(1)->text())[0]));
        self::assertCount(2, $crawler->filter('.eval-trials[aria-hidden="true"] .eval-trial'), 'Its trials as squares, said in words next to them.');
        self::assertCount(1, $crawler->filter('.eval-trial-wrong'));

        $view = $this->createLiveComponent('EvalSeriesView', ['series' => $series], $this->client);
        $opened = $view->call('toggle', ['scenario' => $scenario])->render()->crawler();
        self::assertSame('true', $opened->filter('tbody th button')->attr('aria-expanded'));
        $trials = $opened->filter('#'.$opened->filter('tbody th button')->attr('aria-controls'));
        self::assertStringContainsString('(1 commands)', $trials->text(), 'The failed trial and its checks…');
        self::assertStringNotContainsString('Trial 2', $trials->text(), '…the passed one on demand.');
        self::assertSame('failed', $trials->filter('div > .visually-hidden')->text(), 'The cross is said in words.');
        self::assertIcon('bi:x-lg', $trials->filter('div > .visually-hidden')->siblings()->filter('svg'));
        self::assertStringContainsString('Trial 2', $view->call('showAll')->render()->crawler()->filter('#'.$opened->filter('tbody th button')->attr('aria-controls'))->text());

        $this->client->request('GET', (string) $trials->selectLink('Transcript')->attr('href'));
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'text/plain; charset=utf-8');
        self::assertStringContainsString('Quelle date ?', (string) $this->client->getResponse()->getContent());
    }

    public function testATrialWithAnExtraFigurePassesWithItsTag(): void
    {
        $series = $this->series();
        $scenario = 'Brut annuel extrapolé, fichiers texte';
        $checks = [['phrase' => 'Alors la réponse donne le brut annuel extrapolé, à 2 € près', 'verdict' => 'extra', 'detail' => 'expected 43881.14, found 43881.14, also 42401.28']];
        $this->entityManager()->persist(new EvalTrial($series->getLabel(), 'evals/bulletins.feature', $scenario, 1, $this->paid, 'qwen/qwen4-max', Uuid::v7(), 'extra', $checks, new \DateTimeImmutable(), 2000));
        $this->entityManager()->persist(new EvalTrial($series->getLabel(), 'evals/bulletins.feature', $scenario, 2, $this->paid, 'qwen/qwen4-max', Uuid::v7(), 'ok', [], new \DateTimeImmutable(), 2000));
        $this->entityManager()->flush();
        $this->client->loginUser($this->user('admin@example.com', admin: true));

        $crawler = $this->client->request('GET', '/admin/evals/'.$series->getId());
        self::assertResponseIsSuccessful();
        $rate = $crawler->filter('tbody tr')->eq(0)->filter('td')->eq(1);
        self::assertSame('2/2', trim(explode('(', $rate->text())[0]), 'Passed, like an OK trial.');
        self::assertSame('1 extra', $rate->filter('.badge')->text(), 'The tag, said in words next to the squares.');
        self::assertCount(1, $crawler->filter('.eval-trial-extra'));

        $view = $this->createLiveComponent('EvalSeriesView', ['series' => $series], $this->client);
        $opened = $view->call('toggle', ['scenario' => $scenario])->render()->crawler();
        $id = '#'.$opened->filter('tbody th button')->attr('aria-controls');
        self::assertStringContainsString('Every trial of this scenario passed.', $opened->filter($id)->text(), 'Not opened among the failures.');
        $all = $view->call('showAll')->render()->crawler()->filter($id);
        self::assertSame(['passed', 'extra', 'passed'], $all->filter('.badge')->each(static fn (Crawler $badge): string => $badge->text()));
        self::assertStringContainsString('also 42401.28', $all->text());
        self::assertSame('passed', $all->filter('div.ms-3 > .visually-hidden')->text(), 'Its check passed.');
    }

    public function testASeriesIsComparedWithAnotherInItsTable(): void
    {
        $series = $this->series();
        $other = new EvalSeries('series-before', ['evals/sobriete.feature'], $this->local, 'qwen3:14b', [], 10, 10, null, null, new \DateTimeImmutable('-1 day'));
        $this->entityManager()->persist($other);
        foreach (range(1, 10) as $n) {
            $this->entityManager()->persist(new EvalTrial($series->getLabel(), 'evals/sobriete.feature', 'Un calcul simple', $n, $this->paid, 'qwen/qwen4-max', Uuid::v7(), 'ok', [], new \DateTimeImmutable(), 1000));
            $this->entityManager()->persist(new EvalTrial($other->getLabel(), 'evals/sobriete.feature', 'Un calcul simple', $n, $this->local, 'qwen3:14b', Uuid::v7(), 'wrong', [], new \DateTimeImmutable(), 1000));
        }
        $this->entityManager()->flush();
        $this->client->loginUser($this->user('admin@example.com', admin: true));

        $crawler = $this->client->request('GET', '/admin/evals/'.$series->getId().'?compare=series-before');
        self::assertSame('series-before', $crawler->filter('select#eval-compare option[selected]')->attr('value'));
        self::assertStringContainsString('Compared', $crawler->filter('thead')->text(), 'The other series gets its column…');
        self::assertStringContainsString('qwen3:14b', $crawler->filter('.card-footer')->text(), '…named in the band.');
        $cells = $crawler->filter('tbody tr')->eq(0)->filter('td');
        self::assertStringStartsWith('10/10', trim($cells->eq(1)->text()));
        self::assertStringStartsWith('0/10', trim($cells->eq(2)->text()));
        self::assertSame('real', trim($cells->eq(3)->text()), '…and whether the two differ.');

        $view = $this->createLiveComponent('EvalSeriesView', ['series' => $series], $this->client);
        self::assertStringNotContainsString('Compared', $view->render()->crawler()->filter('thead')->text(), 'Without a comparison, one rate.');
    }

    public function testAnEvaluatedModelShowsItInTheOpenRouterListing(): void
    {
        $series = $this->series();
        $this->entityManager()->persist(new EvalTrial($series->getLabel(), 'evals/sobriete.feature', 'Un calcul simple, sans LaTeX', 1, $this->paid, 'qwen/qwen4-max', Uuid::v7(), 'ok', [], new \DateTimeImmutable(), 1000));
        $this->entityManager()->flush();
        $this->client->loginUser($this->user('admin@example.com', admin: true));

        $this->client->request('GET', '/admin/openrouter');
        self::assertSelectorTextNotContains('#openrouter-qwen-qwen4-max', 'scored', 'A series still queued has no score yet.');

        self::closeSeries(EvalSeries::DONE, $series);
        $this->client->request('GET', '/admin/openrouter');
        self::assertSelectorTextContains('#openrouter-qwen-qwen4-max', 'scored 100% on 1 scenario');
        $catalog = $this->createLiveComponent('OpenRouterCatalog', [], $this->client);
        $html = $catalog->call('toggle', ['id' => 'qwen/qwen4-max'])->render()->toString();
        self::assertStringContainsString('/admin/evals/new?connector='.$this->paid.'&amp;model=qwen/qwen4-max&amp;provider=', $html, 'Each provider can be evaluated.');

        $this->client->request('GET', '/admin/connectors?connector='.$this->local);
        self::assertSelectorExists('a[href="/admin/evals/new?connector='.$this->local.'"]');
    }

    private function series(): EvalSeries
    {
        $series = new EvalSeries('series-admin', ['evals/sobriete.feature'], $this->paid, 'qwen/qwen4-max', ['alibaba'], 1, 3, 1.0, null, new \DateTimeImmutable());
        $this->entityManager()->persist($series);
        $this->entityManager()->flush();

        return $series;
    }

    /**
     * @return list<string> the series' labels in the list, in order
     */
    private function labels(Crawler $crawler): array
    {
        return $crawler->filter('tbody th a')->each(static fn (Crawler $link): string => $link->text());
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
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
}
