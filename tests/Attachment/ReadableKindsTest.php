<?php

declare(strict_types=1);

namespace App\Tests\Attachment;

use App\Attachment\Attachment;
use App\Attachment\ReadableKinds;
use App\Model\ModelChoice;
use App\Tests\MockOllama;
use App\Tests\UsesConnectors;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * What a model reads of the attachments when it is called through its connector: the context estimate and the guards
 * follow AttachmentsInputProcessor, which only runs for OpenRouter's agent.
 */
final class ReadableKindsTest extends KernelTestCase
{
    use UsesConnectors;

    protected function setUp(): void
    {
        self::bootKernel();
        MockOllama::reset();
        MockOllama::$openRouterModels = [...MockOllama::OPEN_ROUTER_MODELS, [
            'id' => 'example/eyes', 'name' => 'Example: Eyes', 'created' => 1795000000, 'context_length' => 200000,
            'architecture' => ['input_modalities' => ['text', 'image', 'file'], 'output_modalities' => ['text']],
            'pricing' => ['prompt' => '0.000001', 'completion' => '0.000005'],
            'supported_parameters' => ['tools'],
        ]];
    }

    protected function tearDown(): void
    {
        self::getContainer()->get(ModelChoice::class)->reset();
        MockOllama::reset();
        parent::tearDown();
    }

    public function testAModelReadsAttachmentsOnlyThroughAnOpenRouterConnector(): void
    {
        $kinds = self::getContainer()->get(ReadableKinds::class);
        self::openRouter('example/eyes', ['example-cloud']);
        self::ollama();

        self::assertSame([Attachment::IMAGE, Attachment::PDF], $kinds->ofCalledModel('example/eyes'));
        self::assertSame([], $kinds->ofCalledModel('qwen3:14b'), 'A local model only gets the names.');
        self::assertSame([], $kinds->ofCalledModel(null));
    }
}
