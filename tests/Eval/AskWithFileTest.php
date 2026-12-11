<?php

declare(strict_types=1);

namespace App\Tests\Eval;

use App\Attachment\Attachment;
use App\Eval\Step\AskWithFile;
use App\Eval\Trial;
use App\Model\ModelChoice;
use App\Tests\MockOllama;
use App\Tests\UsesConnectors;
use App\Workspace\Workspace;
use App\Workspace\WorkspaceScope;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Uid\Uuid;

/**
 * "je demande "…" en joignant "…"" (evals/pieces-jointes.feature): the file of evals/ is joined as the composer joins
 * it, copied into scratch/, a photo reduced, named in the question and described in its metadata.
 */
final class AskWithFileTest extends KernelTestCase
{
    use UsesConnectors;

    private Trial $trial;

    protected function setUp(): void
    {
        self::bootKernel();
        MockOllama::reset();
        $id = Uuid::v7();
        $this->trial = new Trial(1, $id, self::getContainer()->get(Workspace::class)->conversationDirectoryOf(null, $id), self::openRouter(), 'fr', 'Europe/Paris');
        new Filesystem()->mkdir($this->trial->directory);
        self::getContainer()->get(WorkspaceScope::class)->enter(null, $id);
    }

    protected function tearDown(): void
    {
        self::getContainer()->get(WorkspaceScope::class)->reset();
        self::getContainer()->get(ModelChoice::class)->reset();
        MockOllama::reset();
        parent::tearDown();
    }

    public function testThePhotoIsCopiedReducedAndJoinedToTheQuestion(): void
    {
        $this->step()->run($this->trial, ['question' => 'Combien mesure le mont Brumaral ?', 'file' => 'donnees/cours/lecon.jpg'], null);

        $size = getimagesize($this->trial->path('lecon.jpg'));
        self::assertIsArray($size);
        self::assertSame([1200, 1600], [$size[0], $size[1]], 'Turned upright and reduced, as a photo sent from the composer.');
        $question = $this->store()->load($this->trial->conversationId)->getMessages()[0];
        self::assertInstanceOf(UserMessage::class, $question);
        self::assertStringContainsString('scratch/lecon.jpg', (string) $question->asText(), 'Named at the end of the question.');
        $attachments = Attachment::of($question);
        self::assertCount(1, $attachments);
        self::assertSame(['scratch/lecon.jpg', 'image/jpeg'], [$attachments[0]->path, $attachments[0]->mediaType]);
        self::assertCount(1, $this->trial->turns());
    }

    public function testAFileOutsideEvalsIsAnErrorOfTheFile(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->step()->run($this->trial, ['question' => 'Lis-le.', 'file' => '../.env'], null);
    }

    private function step(): AskWithFile
    {
        MockOllama::$openRouterChat = [MockOllama::openRouterStream('Il mesure 3 412 mètres.', 0.001)];

        return self::getContainer()->get(AskWithFile::class);
    }

    private function store(): MessageStoreInterface
    {
        return self::getContainer()->get(MessageStoreInterface::class);
    }
}
