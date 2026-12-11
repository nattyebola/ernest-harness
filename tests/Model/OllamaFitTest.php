<?php

declare(strict_types=1);

namespace App\Tests\Model;

use App\Entity\User;
use App\Model\Connectors;
use App\Model\GpuMemory;
use App\Model\OllamaFit;
use App\Model\OllamaMemory;
use App\Model\OllamaModels;
use App\Model\OllamaRegistry;
use App\Model\VramCheck;
use App\Repository\ConnectorRepository;
use App\Tests\Isolation\TestFiles;
use App\Tests\MockOllama;
use App\Tests\UsesConnectors;
use App\User\UserManager;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * The VRAM rule of the Ollama connectors: a model is downloaded only if it fits alone in
 * the VRAM Ollama may use. The test GPU (tests/fixtures/gpu) has 16 GB, 3 GB taken by other programs; a model needs
 * its size × 1.2 + 2 GiB.
 */
final class OllamaFitTest extends WebTestCase
{
    use InteractsWithLiveComponents;
    use UsesConnectors;

    private const int GIB_2 = 2 * 1024 * 1024 * 1024;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        MockOllama::reset();
        MockOllama::$loaded = [];
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $transport->reset();
    }

    public function testTheGpuMemoryIsReadFromTheDriversSysfs(): void
    {
        self::assertSame(['total' => 16_000_000_000, 'used' => 3_000_000_000], self::getContainer()->get(GpuMemory::class)->vram());
        self::assertNull(new GpuMemory('/nonexistent/card*/device')->vram(), 'No readable GPU: unknown, never zero.');
    }

    public function testAModelThatFitsIsAllowedWithItsFigures(): void
    {
        MockOllama::$registry = ['qwen3:0.6b' => 522_640_096];

        $check = self::getContainer()->get(OllamaFit::class)->check('qwen3:0.6b');

        self::assertSame(VramCheck::FITS, $check->verdict);
        self::assertSame(522_641_796, $check->size, 'Every layer counts (model, template…).');
        self::assertSame((int) ceil(522_641_796 * 1.2) + self::GIB_2, $check->need);
        self::assertSame(13_000_000_000, $check->available);
    }

    public function testAModelTooBigIsRefusedAndNothingIsDownloaded(): void
    {
        MockOllama::$registry = ['qwen3:32b' => 20_000_000_000];
        $key = self::ollama('qwen3:14b');
        $connector = self::getContainer()->get(ConnectorRepository::class)->findByKey($key) ?? throw new \LogicException();

        $check = self::getContainer()->get(Connectors::class)->download($connector, 'qwen3:32b', 'admin@example.com');

        self::assertSame(VramCheck::TOO_BIG, $check->verdict);
        self::assertFalse($check->allows());
        self::assertNull($connector->getPendingModel());
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        self::assertSame([], $transport->getSent());
    }

    public function testTheModelsOllamaHoldsCountAsFreeSinceItUnloadsThemForAnotherOne(): void
    {
        // 10 GB → 14.1 GB needed: more than 13 GB, less than 13 + the 2.5 GB of the model loaded now.
        MockOllama::$registry = ['gemma4:12b' => 10_000_000_000];
        self::assertSame(VramCheck::TOO_BIG, self::getContainer()->get(OllamaFit::class)->check('gemma4:12b')->verdict);

        MockOllama::$loaded = ['qwen3:0.6b'];
        MockOllama::$loadedVram = ['qwen3:0.6b' => 2_500_000_000];
        $check = self::getContainer()->get(OllamaFit::class)->check('gemma4:12b');

        self::assertSame(VramCheck::FITS, $check->verdict);
        self::assertSame(15_500_000_000, $check->available);
    }

    public function testAnUnknownModelOrASilentRegistryIsRefused(): void
    {
        MockOllama::$registry = [];
        self::assertSame(VramCheck::UNKNOWN_MODEL, self::getContainer()->get(OllamaFit::class)->check('nosuchmodel:1b')->verdict);

        MockOllama::$registryDown = true;
        $check = self::getContainer()->get(OllamaFit::class)->check('qwen3:0.6b');
        self::assertSame(VramCheck::REGISTRY_UNREACHABLE, $check->verdict);
        self::assertFalse($check->allows());
    }

    public function testWithoutAReadableGpuTheRuleCannotApplyAndTheDownloadIsAllowed(): void
    {
        $container = self::getContainer();
        $fit = new OllamaFit(new GpuMemory('/nonexistent/card*/device'), $container->get(OllamaMemory::class), $container->get(OllamaRegistry::class), ['ratio' => 1.2, 'overhead_mib' => 2048]);

        $check = $fit->check('qwen3:14b');

        self::assertSame(VramCheck::GPU_UNKNOWN, $check->verdict);
        self::assertTrue($check->allows());
    }

    public function testTheRegistryIsAskedAtTheRightAddressForEveryKindOfName(): void
    {
        $registry = self::getContainer()->get(OllamaRegistry::class);
        $registry->sizeOf('qwen3');
        $registry->sizeOf('someone/tiny:q4');
        $registry->sizeOf('hf.co/someone/tiny-gguf:Q4_K_M');

        $urls = array_column(MockOllama::$requests, 'url');
        self::assertContains('https://registry.ollama.ai/v2/library/qwen3/manifests/latest', $urls);
        self::assertContains('https://registry.ollama.ai/v2/someone/tiny/manifests/q4', $urls);
        self::assertContains('https://hf.co/v2/someone/tiny-gguf/manifests/Q4_K_M', $urls, "A Hugging Face model: its own registry, its quantization's capitals kept.");
    }

    public function testTheLibraryLinkFiltersOnTheGpusTotalVramNotWhatIsFreeNow(): void
    {
        $container = self::getContainer();
        $fit = fn (?int $total): OllamaFit => new OllamaFit($this->gpu($total), $container->get(OllamaMemory::class), $container->get(OllamaRegistry::class), ['ratio' => 1.2, 'overhead_mib' => 2048]);

        // The test GPU has 16 GB, 3 GB of them taken: still the 16 GB bucket.
        self::assertSame('https://ollama.com/search?c=tools&c=local&s=16', $container->get(OllamaFit::class)->libraryUrl());
        self::assertSame('https://ollama.com/search?c=tools&c=local&s=16', $fit(17_095_983_104)->libraryUrl(), 'The RX 9070 XT.');
        self::assertSame('https://ollama.com/search?c=tools&c=local&s=8', $fit(12_000_000_000)->libraryUrl());
        self::assertSame('https://ollama.com/search?c=tools&c=local&s=64', $fit(80_000_000_000)->libraryUrl());
        self::assertSame('https://ollama.com/search?c=tools&c=local', $fit(6_000_000_000)->libraryUrl(), 'Under 8 GB: no bucket fits, no size filter.');
        self::assertSame('https://ollama.com/search?c=tools&c=local', $fit(null)->libraryUrl(), 'No readable GPU.');
    }

    public function testANameCannotMakeTheHarnessCallAnyHost(): void
    {
        foreach (['127.0.0.1/a/b', '169.254.169.254/latest/meta', 'php/a/b', 'mercure/x/y:latest', 'evil.example/a/b'] as $name) {
            self::assertFalse(OllamaModels::isValidName($name), $name);
            self::assertFalse(self::getContainer()->get(OllamaRegistry::class)->sizeOf($name), $name);
        }
        self::assertSame([], MockOllama::$requests, 'Nothing was sent anywhere.');
        self::assertFalse(OllamaModels::isValidName('Qwen3:14b'), "Ollama's library is lowercase.");
        self::assertTrue(OllamaModels::isValidName('hf.co/bartowski/Llama-3.2-3B-Instruct-GGUF:Q4_K_M'));
        self::assertTrue(OllamaModels::isValidName('huggingface.co/someone/tiny'));
    }

    public function testTheModelsPageShowsTheVramAndWhyAModelIsRefused(): void
    {
        MockOllama::$registry = ['qwen3:32b' => 20_000_000_000];
        $this->client->loginUser($this->admin());
        $page = $this->createLiveComponent('ConnectorList', [], $this->client);
        self::assertStringContainsString('VRAM Ollama may use: 13 GB', $page->render()->crawler()->text());

        $page->call('addOllama');
        $page->set('modelName', 'qwen3:32b');
        $page->call('download');

        $text = $page->render()->crawler()->text();
        self::assertStringContainsString('Too big for the GPU: it needs about 26.1 GB of VRAM, Ollama may use 13 GB.', $text);
        self::assertSame('https://ollama.com/search?c=tools&c=local&s=16', $page->render()->crawler()->selectLink('Browse the compatible Ollama models (tools, downloadable, sized for the GPU)')->attr('href'));
    }

    /**
     * A GPU with this total VRAM (none: null), in a directory of its own.
     */
    private function gpu(?int $total): GpuMemory
    {
        if (null === $total) {
            return new GpuMemory('/nonexistent/card*/device');
        }
        $directory = TestFiles::directory().'/gpu-'.$total.'/card0/device';
        new Filesystem()->dumpFile($directory.'/mem_info_vram_total', $total."\n");
        new Filesystem()->dumpFile($directory.'/mem_info_vram_used', "0\n");

        return new GpuMemory(\dirname($directory, 2).'/card*/device');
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
}
